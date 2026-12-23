# PHP AI Chatbot

A small local chatbot using React, Core PHP, OpenAI Responses API and PHP MCP server.

## Requirements
- PHP 8.4 with `curl` enabled
- Node.js LTS and npm
- Existing `sg-mcp` server running locally

## 1. Configure backend
`backend/.env`, and add:
- `OPENAI_API_KEY`
- `OPENAI_MODEL`
- `MCP_BEARER_TOKEN`


## 2. Start your existing MCP server
Start `sg-mcp`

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

## Notes
- The backend first discovers tools from MCP server, then exposes them to OpenAI as function tools.
- OpenAI requests tool execution; PHP performs the actual MCP call locally and sends the result back to OpenAI.
- Activity blocks are application status messages.
