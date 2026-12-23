# PHP AI Chatbot

An AI assistant using React, Core PHP, OpenAI Responses API and PHP MCP server.

## Requirements
- PHP 8.6.1 with `curl` enabled
- Node.js LTS and npm
- Existing `sg-mcp` server running locally

## 1. Configure backend
`backend/.env`, and add:
- `OPENAI_API_KEY`
- `OPENAI_MODEL`
- `MCP_BEARER_TOKEN`

Optional: `OPENAI_WS_URL` (default `wss://api.openai.com/v1/responses`) and `SERVER_ADDRESS` (default `127.0.0.1:8001`).


## 2. Start your existing MCP server
Start `sg-mcp`

The default MCP URL is `http://127.0.0.1:8000`.

## 3. Start the PHP backend
From this project's `backend` folder:

```powershell
php server.php
```

This is a long-running WebSocket server. Restart it after changing `.env` or PHP code.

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
- `server.php` is a single process: while an MCP tool runs, other connected users wait for it to finish.
