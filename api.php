<?php
/**
 * Quiz Ao Vivo — backend de tempo real (substitui o Firestore do Canvas do Gemini).
 *
 * Guarda documentos em arquivos JSON, um arquivo por coleção, no diretório
 * temporário do sistema. As salas são efêmeras: arquivos sem uso há mais de
 * DATA_TTL segundos são apagados.
 *
 * Todas as chamadas são POST com corpo JSON: {"action": "...", ...}
 *   get    {path}              -> {exists, data, ver}
 *   list   {path}              -> {docs:[{id,data}], ver}
 *   set    {path, data, merge} -> {ok}
 *   update {path, data}        -> {ok} | 404 se o documento não existe
 *   delete {path}              -> {ok}
 *   poll   {subs:[{key,kind,path,ver}]} -> {changes:[...]}
 * Toda resposta traz "now" (hora do servidor em ms) para sincronizar relógios.
 */

declare(strict_types=1);

const DATA_TTL      = 12 * 3600;   // apaga coleções paradas há 12 h
const ROOMS_PATH    = 'artifacts/quiz-ads-live/public/data/rooms'; // coleção das salas
const ROOM_MAX_AGE_MS = 4 * 3600 * 1000; // sala é apagada 4 h depois de criada
const MAX_BODY      = 64 * 1024;   // tamanho máximo de uma requisição
const MAX_DOCS      = 500;         // documentos por coleção
const MAX_SUBS      = 10;          // assinaturas por poll
const ROOT_SEGMENT  = 'artifacts'; // todo caminho começa aqui

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function nowMs(): int
{
    return (int) floor(microtime(true) * 1000);
}

function reply(array $payload, int $status = 200): never
{
    http_response_code($status);
    $payload['now'] = nowMs();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): never
{
    reply(['error' => $message], $status);
}

function dataDir(): string
{
    $dir = rtrim(sys_get_temp_dir(), '/') . '/quiz-ao-vivo-data';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        fail('armazenamento indisponível', 500);
    }
    return $dir;
}

/** Valida o caminho e devolve [caminhoDaColecao, idDoDocumento|null]. */
function parsePath(mixed $path, string $kind): array
{
    if (!is_string($path) || strlen($path) > 300) {
        fail('caminho inválido');
    }
    $parts = explode('/', $path);
    foreach ($parts as $p) {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $p)) {
            fail('caminho inválido');
        }
    }
    if ($parts[0] !== ROOT_SEGMENT) {
        fail('caminho inválido');
    }
    $n = count($parts);
    if ($kind === 'doc') {
        if ($n < 2 || $n % 2 !== 0) {
            fail('caminho de documento inválido');
        }
        $id = array_pop($parts);
        return [implode('/', $parts), $id];
    }
    if ($n % 2 !== 1) {
        fail('caminho de coleção inválido');
    }
    return [$path, null];
}

function collectionFile(string $colPath): string
{
    return dataDir() . '/' . sha1($colPath) . '.json';
}

function emptyCollection(): array
{
    return ['ver' => 0, 'docs' => []];
}

/** Lê uma coleção (trava compartilhada). */
function readCollection(string $colPath): array
{
    $file = collectionFile($colPath);
    if (!is_file($file)) {
        return emptyCollection();
    }
    $fh = @fopen($file, 'r');
    if (!$fh) {
        return emptyCollection();
    }
    flock($fh, LOCK_SH);
    $raw = stream_get_contents($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    $col = json_decode((string) $raw, true);
    return is_array($col) && isset($col['ver']) ? $col : emptyCollection();
}

/**
 * Altera uma coleção sob trava exclusiva. $fn recebe a coleção por referência
 * e devolve true se algo mudou; nesse caso a versão sobe e o arquivo é gravado.
 */
function mutateCollection(string $colPath, callable $fn): mixed
{
    $file = collectionFile($colPath);
    $fh = @fopen($file, 'c+');
    if (!$fh) {
        fail('armazenamento indisponível', 500);
    }
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $col = json_decode((string) $raw, true);
    if (!is_array($col) || !isset($col['ver'])) {
        $col = emptyCollection();
    }
    if (!is_array($col['docs'])) {
        $col['docs'] = [];
    }

    $result = $fn($col);

    if ($result !== false) {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($col, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

function cleanupOldData(): void
{
    $limit = time() - DATA_TTL;
    foreach (glob(dataDir() . '/*.json') ?: [] as $f) {
        if (@filemtime($f) < $limit) {
            @unlink($f);
        }
    }
}

/**
 * Apaga as salas criadas há mais de ROOM_MAX_AGE_MS, junto com os participantes
 * (room_<pin>_players) e as respostas (room_<pin>_answers) de cada uma.
 */
function expireOldRooms(): void
{
    $limit = nowMs() - ROOM_MAX_AGE_MS;
    $old = [];
    foreach (readCollection(ROOMS_PATH)['docs'] as $pin => $entry) {
        $created = $entry['data']['createdAt'] ?? null;
        if (is_numeric($created) && $created < $limit) {
            $old[] = (string) $pin;
        }
    }
    if ($old === []) {
        return;
    }

    mutateCollection(ROOMS_PATH, function (array &$col) use ($old) {
        $changed = false;
        foreach ($old as $pin) {
            if (isset($col['docs'][$pin])) {
                unset($col['docs'][$pin]);
                $changed = true;
            }
        }
        if ($changed) {
            $col['ver']++;
        }
        return $changed;
    });

    $base = dirname(ROOMS_PATH);
    foreach ($old as $pin) {
        foreach (['players', 'answers'] as $sub) {
            @unlink(collectionFile("{$base}/room_{$pin}_{$sub}"));
        }
    }
}

function requireData(array $req): array
{
    $data = $req['data'] ?? null;
    if (!is_array($data) || array_is_list($data) && $data !== []) {
        fail('dados inválidos');
    }
    return $data;
}

// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('use POST', 405);
}

$body = file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if ($body === false || strlen($body) > MAX_BODY) {
    fail('requisição muito grande', 413);
}
$req = json_decode($body, true);
if (!is_array($req) || !isset($req['action']) || !is_string($req['action'])) {
    fail('requisição inválida');
}

expireOldRooms();

if (random_int(1, 200) === 1) {
    cleanupOldData();
}

switch ($req['action']) {
    case 'get': {
        [$colPath, $id] = parsePath($req['path'] ?? null, 'doc');
        $col = readCollection($colPath);
        $entry = $col['docs'][$id] ?? null;
        reply([
            'exists' => $entry !== null,
            'data'   => $entry['data'] ?? null,
            'ver'    => $entry['ver'] ?? 0,
        ]);
    }

    case 'list': {
        [$colPath] = parsePath($req['path'] ?? null, 'col');
        $col = readCollection($colPath);
        $docs = [];
        foreach ($col['docs'] as $id => $entry) {
            $docs[] = ['id' => (string) $id, 'data' => $entry['data']];
        }
        reply(['docs' => $docs, 'ver' => $col['ver']]);
    }

    case 'set':
    case 'update': {
        [$colPath, $id] = parsePath($req['path'] ?? null, 'doc');
        $data = requireData($req);
        $isUpdate = $req['action'] === 'update';
        $merge = $isUpdate || !empty($req['merge']);

        $status = mutateCollection($colPath, function (array &$col) use ($id, $data, $merge, $isUpdate) {
            $exists = isset($col['docs'][$id]);
            if ($isUpdate && !$exists) {
                return false;
            }
            if (!$exists && count($col['docs']) >= MAX_DOCS) {
                return false;
            }
            $current = $exists ? $col['docs'][$id]['data'] : [];
            $col['ver']++;
            $col['docs'][$id] = [
                'ver'  => $col['ver'],
                'data' => $merge ? array_replace($current, $data) : $data,
            ];
            return true;
        });

        if ($status === false) {
            $isUpdate ? fail('documento não encontrado', 404) : fail('coleção cheia', 507);
        }
        reply(['ok' => true]);
    }

    case 'delete': {
        [$colPath, $id] = parsePath($req['path'] ?? null, 'doc');
        mutateCollection($colPath, function (array &$col) use ($id) {
            if (!isset($col['docs'][$id])) {
                return false;
            }
            unset($col['docs'][$id]);
            $col['ver']++;
            return true;
        });
        reply(['ok' => true]);
    }

    case 'poll': {
        $subs = $req['subs'] ?? null;
        if (!is_array($subs) || count($subs) > MAX_SUBS) {
            fail('assinaturas inválidas');
        }
        $cache = [];
        $changes = [];
        foreach ($subs as $sub) {
            if (!is_array($sub) || !isset($sub['key']) || !in_array($sub['kind'] ?? null, ['doc', 'col'], true)) {
                fail('assinatura inválida');
            }
            $kind = $sub['kind'];
            [$colPath, $id] = parsePath($sub['path'] ?? null, $kind);
            $col = $cache[$colPath] ??= readCollection($colPath);
            $clientVer = is_int($sub['ver'] ?? null) ? $sub['ver'] : -1;

            if ($kind === 'doc') {
                $entry = $col['docs'][$id] ?? null;
                $ver = $entry['ver'] ?? 0;
                if ($ver !== $clientVer) {
                    $changes[] = [
                        'key'    => $sub['key'],
                        'ver'    => $ver,
                        'exists' => $entry !== null,
                        'data'   => $entry['data'] ?? null,
                    ];
                }
            } elseif ($col['ver'] !== $clientVer) {
                $docs = [];
                foreach ($col['docs'] as $docId => $entry) {
                    $docs[] = ['id' => (string) $docId, 'data' => $entry['data']];
                }
                $changes[] = ['key' => $sub['key'], 'ver' => $col['ver'], 'docs' => $docs];
            }
        }
        reply(['changes' => $changes]);
    }

    default:
        fail('ação desconhecida');
}
