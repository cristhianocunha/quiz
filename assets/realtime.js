// Quiz Ao Vivo — camada de tempo real compatível com o subconjunto do
// Firebase (app/auth/firestore) que o jogo usa, falando com o api.php
// da mesma pasta. As assinaturas (onSnapshot) são atendidas por polling
// em lote: uma única requisição por ciclo, com todas as assinaturas ativas.

const POLL_MS = 800;          // intervalo com a aba visível
const POLL_HIDDEN_MS = 3000;  // intervalo com a aba em segundo plano
const RETRY_MS = 2000;        // espera após erro de rede

let endpoint = 'api.php';
let clockOffset = 0;          // hora do servidor - hora local (ms)
let clockSynced = false;
let online = true;
const statusListeners = new Set();

// ----------------------------------------------------------------- relógio

/** Hora do servidor em ms: use no lugar de Date.now() para tempos do jogo. */
export function serverNow() {
  return Date.now() + clockOffset;
}

function updateClock(serverMs, sentAt) {
  if (typeof serverMs !== 'number') return;
  const receivedAt = Date.now();
  const rtt = receivedAt - sentAt;
  const offset = serverMs + rtt / 2 - receivedAt;
  // Suaviza para não pular o cronômetro a cada resposta.
  clockOffset = clockSynced ? clockOffset * 0.8 + offset * 0.2 : offset;
  clockSynced = true;
}

// ----------------------------------------------------------------- conexão

export function onConnectionChange(fn) {
  statusListeners.add(fn);
  fn(online);
  return () => statusListeners.delete(fn);
}

function setOnline(value) {
  if (online === value) return;
  online = value;
  statusListeners.forEach(fn => { try { fn(value); } catch (e) { console.error(e); } });
}

class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.status = status;
  }
}

async function call(action, payload = {}) {
  const sentAt = Date.now();
  let res;
  try {
    res = await fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action, ...payload }),
      cache: 'no-store'
    });
  } catch (err) {
    setOnline(false);
    throw new ApiError('Sem conexão com o servidor', 0);
  }
  let body = null;
  try { body = await res.json(); } catch (e) { /* resposta não JSON */ }
  setOnline(true);
  if (body) updateClock(body.now, sentAt);
  if (!res.ok) throw new ApiError(body?.error || `Erro ${res.status}`, res.status);
  return body;
}

// ----------------------------------------------------------------- app/auth

export function initializeApp(config = {}) {
  if (config.endpoint) endpoint = config.endpoint;
  return { config };
}

function randomId(len = 20) {
  const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
  const bytes = crypto.getRandomValues(new Uint8Array(len));
  return Array.from(bytes, b => chars[b % chars.length]).join('');
}

export function getAuth() {
  return { currentUser: null };
}

/** Identidade anônima persistente no navegador, como no Firebase. */
export async function signInAnonymously(auth) {
  let uid = null;
  try { uid = localStorage.getItem('quiz_uid'); } catch (e) { /* modo privado */ }
  if (!uid) {
    uid = randomId();
    try { localStorage.setItem('quiz_uid', uid); } catch (e) { /* ignora */ }
  }
  // Confere se o servidor responde, para mostrar o status correto.
  await call('poll', { subs: [] });
  auth.currentUser = { uid, isAnonymous: true };
  return { user: auth.currentUser };
}

export async function signInWithCustomToken(auth) {
  return signInAnonymously(auth);
}

// ----------------------------------------------------------------- firestore

export function getFirestore() {
  return {};
}

function joinPath(segments) {
  return segments.map(String).join('/');
}

export function doc(db, ...segments) {
  const path = joinPath(segments);
  return { type: 'document', path, id: segments[segments.length - 1] };
}

export function collection(db, ...segments) {
  const path = joinPath(segments);
  return { type: 'collection', path, id: segments[segments.length - 1] };
}

const clone = (v) => (v == null ? v : JSON.parse(JSON.stringify(v)));

function docSnapshot(ref, exists, data) {
  return {
    id: ref.id,
    ref,
    exists: () => exists,
    data: () => (exists ? clone(data) : undefined)
  };
}

function querySnapshot(colRef, docs) {
  const snaps = docs.map(d => docSnapshot(doc(null, colRef.path, d.id), true, d.data));
  return {
    docs: snaps,
    size: snaps.length,
    empty: snaps.length === 0,
    forEach: (fn) => snaps.forEach(fn)
  };
}

export async function getDoc(ref) {
  const r = await call('get', { path: ref.path });
  return docSnapshot(ref, r.exists, r.data);
}

export async function getDocs(colRef) {
  const r = await call('list', { path: colRef.path });
  return querySnapshot(colRef, r.docs);
}

export async function setDoc(ref, data, options = {}) {
  await call('set', { path: ref.path, data, merge: !!options.merge });
  pollSoon();
}

export async function updateDoc(ref, data) {
  await call('update', { path: ref.path, data });
  pollSoon();
}

export async function deleteDoc(ref) {
  await call('delete', { path: ref.path });
  pollSoon();
}

// ----------------------------------------------------------------- onSnapshot

const subscriptions = new Map();
let nextKey = 1;
let pollTimer = null;
let polling = false;
let pollAgain = false;

export function onSnapshot(ref, onNext, onError) {
  const key = String(nextKey++);
  subscriptions.set(key, {
    kind: ref.type === 'collection' ? 'col' : 'doc',
    ref,
    ver: -1,
    onNext,
    onError
  });
  pollSoon();
  return () => subscriptions.delete(key);
}

function pollSoon() {
  if (polling) { pollAgain = true; return; }
  clearTimeout(pollTimer);
  pollTimer = setTimeout(poll, 0);
}

function scheduleNext(ms) {
  clearTimeout(pollTimer);
  if (subscriptions.size === 0) return;
  pollTimer = setTimeout(poll, ms);
}

async function poll() {
  if (subscriptions.size === 0) return;
  polling = true;
  pollAgain = false;

  const batch = [...subscriptions.entries()];
  let delay = document.hidden ? POLL_HIDDEN_MS : POLL_MS;
  try {
    const r = await call('poll', {
      subs: batch.map(([key, s]) => ({ key, kind: s.kind, path: s.ref.path, ver: s.ver }))
    });
    for (const change of r.changes || []) {
      const s = subscriptions.get(change.key);
      if (!s) continue; // cancelada durante a requisição
      s.ver = change.ver;
      const snap = s.kind === 'col'
        ? querySnapshot(s.ref, change.docs || [])
        : docSnapshot(s.ref, change.exists, change.data);
      try { s.onNext(snap); } catch (err) { console.error(err); }
    }
  } catch (err) {
    delay = RETRY_MS;
    for (const [key, s] of batch) {
      if (subscriptions.has(key) && s.onError) {
        try { s.onError(err); } catch (e) { console.error(e); }
      }
    }
  } finally {
    polling = false;
  }

  if (pollAgain) pollSoon();
  else scheduleNext(delay);
}

document.addEventListener('visibilitychange', () => {
  if (!document.hidden) pollSoon();
});
