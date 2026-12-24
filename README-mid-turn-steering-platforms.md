# Mid-Turn Instruction Handling: OpenAI, Claude and Grok

This document summarises how each provider can handle a new instruction while an AI response is in progress.

## 1. OpenAI — WebSocket and `response.steer`

OpenAI supports sending a steering instruction to an active response over the same WebSocket connection. This project implements it in `backend/src/AgentSession.php`, opening one OpenAI WebSocket per turn. Steering requires a GPT-6 model.

**Flow**

1. The user submits the prompt. The backend sends `response.create`.
2. OpenAI returns `response.created`. The backend keeps its response ID.
3. The user sends another instruction while the response is running. The backend sends `response.steer` on the same socket, targeting that ID.
4. OpenAI replies with `response.steer.accepted` (or `response.steer.failed`).
5. OpenAI finishes the current output item and creates a successor response with the instruction included. The current response ends with `response.incomplete` (reason `steered`) or `response.completed`. The backend keeps reading events and does **not** send another `response.create` to apply the steer.

**Start a response** (fields are top-level, not nested under `response`)

```php
$this->openai->sendJson([
    'type' => 'response.create',
    'model' => $this->config['model'],
    'previous_response_id' => $previousResponseId, // omitted on the first request
    'input' => $input,
    'tools' => $this->tools,
    'instructions' => self::INSTRUCTIONS,
]);
```

**Send a new instruction during the response**

```php
$this->openai->sendJson([
    'type' => 'response.steer',
    'previous_response_id' => $this->responseId,
    'input' => $newInstruction,
]);
```

**Edge cases handled in the code**

- An instruction sent before `response.created` is held, then sent once the response ID is known.
- An instruction sent between responses (for example, while tools run) is added as a normal user message to the next `response.create`.
- If the response ends with tool calls, the backend runs them and sends `response.create` with their results. Accepted steers are not repeated in it.
- On `response.steer.failed`, the user sees that the instruction was not applied.

## 2. Claude — Managed Agents with HTTP and SSE

Claude Managed Agents uses session events. A message can be sent while the agent is running: it is queued and handled after the current work. `user.interrupt` jumps the queue: the agent stops at the next safe point and the session goes idle. In multi-agent sessions, workflow runs that are already open may keep going.

Requests go to `https://api.anthropic.com` with the headers `x-api-key`, `anthropic-version: 2026-10-21` and `anthropic-beta: managed-agents-2026-04-01`.

**Send a message to the session**

```http
POST /v1/sessions/{session_id}/events
```

```json
{
  "events": [
    { "type": "user.message", "content": [{ "type": "text", "text": "Please also include the latest figures." }] }
  ]
}
```

**Interrupt the current work** (same endpoint)

```json
{ "events": [{ "type": "user.interrupt" }] }
```

**Receive events:** `GET /v1/sessions/{session_id}/events/stream` (SSE). Open it before sending events: it has no replay. Use `GET /v1/sessions/{session_id}/events` for history.

## 3. Grok — HTTP/SSE or WebSocket

Grok's Responses API streams over HTTP with SSE, or over a persistent WebSocket. Neither has a documented steer, interrupt or cancel. To apply a new instruction, the application starts a follow-up response that continues from the previous one with `previous_response_id`. The docs don't say whether closing a stream or socket cancels a response already running on the server.

**HTTP**

```http
POST https://api.grok.com/v1/responses
Authorization: Bearer YOUR_API_KEY
Content-Type: application/json
```

```json
{
  "model": "YOUR_MODEL",
  "input": "Please also include the latest figures.",
  "previous_response_id": "PREVIOUS_RESPONSE_ID",
  "stream": true
}
```

The stream ends with `data: [DONE]`. Stored responses can be continued by ID for 30 days.

**WebSocket** (`wss://api.grok.com/v1/responses`, same `Authorization` header). Fields are top-level, not nested under `response`:

```json
{
  "type": "response.create",
  "model": "YOUR_MODEL",
  "input": [{ "role": "user", "content": "Please also include the latest figures." }],
  "previous_response_id": "PREVIOUS_RESPONSE_ID"
}
```

One connection runs turns one at a time: a `response.create` sent while a response is running is queued, not run alongside it. A connection lasts at most 59 minutes.

## Quick comparison

| Provider | Connection/API approach | How a new instruction is handled |
|---|---|---|
| OpenAI | Responses API over WebSocket | `response.steer` on the active response; OpenAI continues automatically |
| Claude | Managed Agents over HTTP + SSE | Send a `user.message` (queued); `user.interrupt` to stop |
| Grok | Responses API over HTTP + SSE or WebSocket | Application starts a follow-up response; no steer or cancel |

## Official documentation

- [OpenAI — WebSocket mode](https://platform.openai.com/docs/guides/websocket)
- [OpenAI — Responses API reference](https://platform.openai.com/docs/api-reference/responses)
- [Anthropic — Managed Agents events and streaming](https://platform.claude.com/docs/en/managed-agents/events-and-streaming)
- [xAI — Responses API reference](https://docs.grok.com/developers/rest-api-reference/inference/responses)
- [xAI — Generate text](https://docs.grok.com/developers/model-capabilities/text/generate-text)
- [xAI — WebSocket mode](https://docs.grok.com/developers/advanced-api-usage/websocket-mode)
