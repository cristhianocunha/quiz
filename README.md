# Quiz Ao Vivo — ADS

Quiz multiplayer ao vivo (estilo game show): o professor cria a sala e projeta o PIN; os alunos entram pelo celular e respondem às 12 perguntas.

Origem: HTML gerado no Canvas do Gemini (primeiro commit deste repositório, baixado em 2026-12-05). Lá o tempo real usava o Firebase do próprio Canvas, que não existe fora dele.

## O que mudou em relação ao original

- `assets/realtime.js` imita as funções do Firebase que o jogo usa (`doc`, `collection`, `getDoc`, `setDoc`, `updateDoc`, `deleteDoc`, `onSnapshot`...) e conversa com o `api.php` por polling em lote (~0,8 s).
- `api.php` guarda salas, jogadores e respostas em arquivos JSON no diretório temporário do servidor. Salas paradas há 12 h são apagadas.
- Os tempos do jogo usam a hora do servidor (`serverNow()`), não o relógio de cada celular, para a pontuação por velocidade ser justa.
- O resto do `index.html` (visual, perguntas, sons) é o original.

## Requisitos

Docker com Compose. Sem banco de dados e sem build de front-end. Também roda em qualquer PHP 8.1+ com Apache ou Nginx, na raiz de um domínio ou numa subpasta.

## Deploy na VPS (Dokploy) — quiz.cristhianocunha.top

1. No DNS, registro A `quiz` → IP da VPS.
2. No Dokploy, crie um serviço **Docker Compose** apontando para este repositório (branch `main`).
3. Em **Domains**: Host `quiz.cristhianocunha.top`, Path `/`, **Container Port `80`**, HTTPS ligado (Let's Encrypt).
4. Deploy. Depois de cada push, faça redeploy (ou ligue o deploy automático pelo webhook do GitHub).

O compose não publica porta no host: o Traefik do Dokploy fala direto com o container. O container roda somente leitura. As salas ficam em memória (`/tmp`, tmpfs) e somem a cada redeploy, então não atualize durante uma aula.

## Rodar localmente

```bash
php -S 127.0.0.1:8791   # http://127.0.0.1:8791/
```

Abra em duas janelas (uma anônima): uma como professor, outra como aluno.

## Quizzes

Cada quiz é um arquivo em `quizzes/`. O professor escolhe o quiz ao criar a sala, e os alunos recebem o quiz da sala automaticamente.

| Quiz | Arquivo | Link direto |
|------|---------|-------------|
| Tecnologias para Produtividade Acadêmica (ADS) | `quizzes/ads-produtividade.json` | `/?quiz=ads-produtividade` |
| Curiosidades de Paris | `quizzes/paris.json` | `/?quiz=paris` |
| Curiosidades de Roma | `quizzes/roma.json` | `/?quiz=roma` |

O link direto pula a lista: "Sou Professor" já cria a sala com aquele quiz.

### Criar um quiz novo

1. Copie um arquivo existente para `quizzes/<id>.json`. O `<id>` usa só letras minúsculas, números e hífen.
2. Preencha `id`, `badge` (selo curto no topo), `title`, `subtitle`, `topics` e as `questions`.
3. Em cada pergunta: `category`, `question`, `options` (4 alternativas), `correct` (índice da certa: 0 = A, 1 = B, 2 = C, 3 = D) e `explanation` (aparece depois da resposta).
4. Acrescente o `<id>` em `quizzes/index.json` (a ordem dali é a ordem da lista).
5. Commit, push e redeploy no Dokploy.
