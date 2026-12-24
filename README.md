# PHP AI Chatbot

An AI assistant using React, Core PHP, OpenAI Responses API and PHP MCP server.

## Requirements
- Docker (Docker Desktop with WSL2 on Windows). The backend needs PHP with the
  [OpenSwoole](https://openswoole.com) extension, which has no Windows build, so
  it runs in the container defined in `backend/Dockerfile`. OpenSwoole is a C
  extension: Composer cannot install it.
- Node.js LTS and npm
- Existing `sg-mcp` server running locally

## 1. Configure backend
`backend/.env`, and add:
- `OPENAI_API_KEY`
- `OPENAI_MODEL`
- `MCP_BEARER_TOKEN`

Optional: `OPENAI_WS_URL` (default `wss://api.openai.com/v1/responses`).

`docker-compose.yml` sets `SERVER_ADDRESS` and `MCP_URL` for the container; variables set
there win over the same keys in `.env`.


## 2. Start your existing MCP server
Start `sg-mcp` on the host.

From inside the container it is reached at `http://host.docker.internal:8000`. To use another
address, set `DOCKER_MCP_URL` in `backend/.env`.

## 3. Start the PHP backend
From this project's `backend` folder:

```powershell
docker compose up --build
```

This is a long-running WebSocket server on `127.0.0.1:8001`. The code is mounted into the
container, so after changing `.env` or PHP code run `docker compose restart`. Rebuild
(`--build`) only after changing the `Dockerfile`.

To use a different PHP or OpenSwoole version, pass build args, e.g.
`docker compose build --build-arg PHP_VERSION=8.4 --build-arg OPENSWOOLE_VERSION=25.2.0`.

## 4. Start React
Open another terminal in `frontend`:

```powershell
npm install
npm run dev
```

## Notes
- The backend first discovers tools from MCP server, then exposes them to OpenAI as function tools.
- OpenAI requests tool execution; PHP performs the actual MCP call locally and sends the result back to OpenAI.
- Activity blocks are application status messages.
- **Mid-turn steering:** while an answer is being written, type a message and press **Steer**. The browser keeps one WebSocket to `server.php`, which keeps one WebSocket to OpenAI per turn and passes the message on as `response.steer`. Requires a GPT-6 model.
- **Asynchronous:** `server.php` is one process, but each browser connection runs in its own
  OpenSwoole coroutine. Runtime hooks (`HOOK_ALL`) make the plain PHP socket calls and
  `curl` coroutine-aware, so while one user's MCP tool or OpenAI connection is waiting,
  other users keep streaming. Within one session, browser messages and OpenAI events are
  handled one at a time, in order.
