# 🚜 Farm Chatbot Demo

A small full-stack AI chatbot that:

- Only answers **farming / agriculture** questions — anything else returns `i only answer farm questions`
- **Remembers past chats** by persisting every conversation in MongoDB (keyed by a session id)
- Uses **OpenRouter → Gemini 2.5** for the model
- **React (Vite)** frontend + **Node/Express** backend

```
AiDemo/
├── server/   # Express API + MongoDB (Mongoose) + OpenRouter client
├── client/   # React (Vite) chat UI
└── docker-compose.yml   # one-command local MongoDB
```

## How the pieces work

- **Memory** — each browser gets a random `sessionId` (saved in `localStorage`). Every message + reply is appended to a `Conversation` document in MongoDB. On each request the recent history is replayed to the model, so it has context. Reloading the page reloads the chat.
- **Farm-only filter** — enforced via the system prompt in `server/src/services/openrouter.js`. Non-farm messages get the exact string `i only answer farm questions`.

## Setup

### 1. Add your OpenRouter API key

Edit `server/.env` and set `OPENROUTER_API_KEY` (get one at https://openrouter.ai/keys).

### 2. Start MongoDB

Easiest (Docker, already installed on this machine):

```bash
docker compose up -d
```

The default `MONGODB_URI` in `.env` already points at this. (Alternatively use a free MongoDB Atlas cluster and paste its connection string into `.env`.)

### 3. Run the backend

```bash
cd server
npm install   # already run during setup
npm run dev   # http://localhost:3001
```

### 4. Run the frontend (separate terminal)

```bash
cd client
npm install   # already run during setup
npm run dev   # http://localhost:5173
```

Open http://localhost:5173 and start chatting.

## API

| Method | Endpoint                | Body                       | Description                     |
| ------ | ----------------------- | -------------------------- | ------------------------------- |
| POST   | `/api/chat`             | `{ sessionId, message }`   | Send a message, get a reply     |
| GET    | `/api/chat/:sessionId`  | —                          | Load a past conversation        |
| GET    | `/api/health`           | —                          | Health check                    |

## Tweaks

- **Model**: change `OPENROUTER_MODEL` in `.env` (`google/gemini-2.5-pro` for higher quality).
- **What counts as a farm question / the refusal text**: edit `SYSTEM_PROMPT` and `REFUSAL` in `server/src/services/openrouter.js`.
- **How much history is sent to the model**: `HISTORY_LIMIT` in `server/src/routes/chat.js`.
