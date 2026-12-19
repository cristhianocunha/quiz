# Quiz Ao Vivo — ADS

Quiz multiplayer ao vivo (estilo game show): o admin cria a sala e projeta o QR code e o PIN; os participantes entram pelo celular e respondem às perguntas.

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
4. Deploy. Depois disso, cada push no `main` atualiza o site automaticamente.

O compose não publica porta no host: o Traefik do Dokploy fala direto com o container. O container roda somente leitura. As salas ficam em memória (`/tmp`, tmpfs) e somem a cada redeploy, então não atualize durante uma aula.

## Rodar localmente

```bash
php -S 127.0.0.1:8791   # http://127.0.0.1:8791/
```

Abra em duas janelas (uma anônima): uma como admin, outra como participante.

## Quizzes

Cada quiz é um arquivo em `quizzes/`. O admin escolhe o quiz ao criar a sala, e os participantes recebem o quiz da sala automaticamente.

| Categoria | Quiz | Arquivo e link direto |
|-----------|------|-----------------------|
| Cursos | Tecnologias para Produtividade Acadêmica (ADS) | `ads-produtividade` |
| História e Geografia | Curiosidades de Geografia e Capitais | `geografia-capitais` |
| História e Geografia | História do Maranhão | `historia-maranhao` |
| História e Geografia | Curiosidades da História do Brasil | `historia-brasil` |
| Curiosidades | Curiosidades de Paris | `paris` |
| Curiosidades | Curiosidades de Roma | `roma` |
| Curiosidades | Curiosidades do Rio de Janeiro | `rio-de-janeiro` |

O arquivo de cada quiz é `quizzes/<id>.json` e o link direto é `/?quiz=<id>`.

O link direto pula a lista: "Sou Admin" já cria a sala com aquele quiz.

## Entrar pelo QR code

Na sala de espera, o admin vê um QR code ao lado do PIN. Ele abre `/?pin=<PIN>`: a tela de entrada já vem com a sala preenchida e só pede o nome. Se a sala não existir mais, o campo de PIN volta a aparecer. O QR é gerado no navegador pela biblioteca `qrcode-generator` (MIT), carregada do jsdelivr.

### Criar um quiz novo

1. Copie um arquivo existente para `quizzes/<id>.json`. O `<id>` usa só letras minúsculas, números e hífen.
2. Preencha `id`, `badge` (selo curto no topo), `title`, `subtitle`, `topics` e as `questions`.
3. Em cada pergunta: `category`, `question`, `options` (4 alternativas), `correct` (índice da certa: 0 = A, 1 = B, 2 = C, 3 = D) e `explanation` (aparece depois da resposta).
4. Em `quizzes/index.json`, acrescente o `<id>` na lista `quizzes` da categoria. A ordem do arquivo é a ordem na tela.
5. Commit e push no `main`. O deploy é automático e apaga as salas abertas, então não faça push durante uma aula.

### Categorias

Ficam em `quizzes/index.json`. Cada uma tem `name`, `icon` (emoji) e `quizzes` (lista de ids). Para criar uma categoria, acrescente um bloco; para mudar um quiz de categoria, mova o id. Um id solto, fora de qualquer categoria, aparece em "Outros".
