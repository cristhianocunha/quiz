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

## Deploy na VPS (quiz.cristhianocunha.top)

```bash
git clone git@github.com:cristhianocunha/quiz.git ~/quiz && cd ~/quiz
cp .env.example .env          # opcional: troca porta/endereço
docker compose up -d --build  # escuta em 127.0.0.1:8090
```

Atualizar depois de um push:

```bash
cd ~/quiz && git pull && docker compose up -d --build
```

O container só escuta em `127.0.0.1:8090`. O servidor web da VPS (com HTTPS) encaminha o subdomínio para lá. Exemplo com Nginx:

```nginx
server {
    server_name quiz.cristhianocunha.top;
    location / {
        proxy_pass http://127.0.0.1:8090;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

Exemplo com Apache (`a2enmod proxy proxy_http`):

```apache
<VirtualHost *:80>
    ServerName quiz.cristhianocunha.top
    ProxyPreserveHost On
    ProxyPass        / http://127.0.0.1:8090/
    ProxyPassReverse / http://127.0.0.1:8090/
</VirtualHost>
```

HTTPS: `certbot --nginx -d quiz.cristhianocunha.top` (ou `--apache`). Antes, crie no DNS um registro A `quiz` → IP da VPS.

O container roda somente leitura. As salas ficam em memória (`/tmp`, tmpfs) e somem quando ele é recriado, então não atualize durante uma aula.

## Rodar localmente

```bash
docker compose up -d --build   # http://127.0.0.1:8090/
# ou, sem Docker:
php -S 127.0.0.1:8791
```

Abra em duas janelas (uma anônima): uma como professor, outra como aluno.

## Editar perguntas

Elas ficam no array `QUESTIONS` em `index.html` (campo `correct` = índice da alternativa certa, começando em 0).
