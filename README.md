# PHP AI Chatbot

A small local chatbot using React, Core PHP, OpenAI Responses API and your existing PHP MCP server.

## Requirements
- PHP 8.1+ with `curl` enabled
- Node.js LTS and npm
- Your existing `sg-mcp` server running locally

## 1. Configure backend
Open `backend/.env.example`, copy it to `backend/.env`, and add:
- `OPENAI_API_KEY`
- `OPENAI_MODEL`
- `MCP_BEARER_TOKEN`

Do not put the OpenAI key in the React app or commit `.env`.

## 2. Start your existing MCP server
Start `sg-mcp` exactly as you normally do. This project does not copy or recreate it.

The default MCP URL is `http://127.0.0.1:8000`.

## 3. Start the PHP backend
From this project's `backend` folder:

```powershell
php -S 127.0.0.1:8001 router.php
```

## 4. Start React
Open another terminal in `frontend`:

```powershell
npm install
npm run dev
```

Open the URL printed by Vite (normally http://127.0.0.1:5173).

## Notes
- The backend first discovers tools from your MCP server, then exposes them to OpenAI as function tools.
- OpenAI requests tool execution; PHP performs the actual MCP call locally and sends the result back to OpenAI.
- Activity blocks are application status messages, not private model reasoning.
- This is a local development starter. Before production, add user authentication, authorization, rate limits, persistent conversation storage, request limits and stronger error/log handling.
- MCP Streamable HTTP session behavior can vary by server implementation. If initialization or tool calls fail, check the response headers and MCP protocol version used by your installed `mcp/sdk`.
