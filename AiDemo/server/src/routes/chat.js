import express from 'express';
import { Conversation } from '../models/Conversation.js';
import { streamFarmReply, MAX_TOKENS, REFUSAL } from '../services/openrouter.js';

const router = express.Router();

// Only the last N messages are sent to the model, to keep token usage bounded.
const HISTORY_LIMIT = 20;

// POST /api/chat  -> stream the reply token-by-token over Server-Sent Events.
// Events emitted: {type:'start',maxTokens} -> {type:'delta',content} (many) ->
// {type:'done',reply,usage} OR {type:'error',error}.
router.post('/chat', async (req, res) => {
  const { sessionId, message } = req.body ?? {};
  if (!sessionId || typeof message !== 'string' || !message.trim()) {
    return res.status(400).json({ error: 'sessionId and a non-empty message are required' });
  }

  res.setHeader('Content-Type', 'text/event-stream');
  res.setHeader('Cache-Control', 'no-cache');
  res.setHeader('Connection', 'keep-alive');
  res.setHeader('X-Accel-Buffering', 'no'); // disable proxy buffering of the stream
  res.flushHeaders?.();

  const send = (obj) => res.write(`data: ${JSON.stringify(obj)}\n\n`);

  try {
    // Load existing memory for this session (or start a new one).
    let convo = await Conversation.findOne({ sessionId });
    if (!convo) convo = new Conversation({ sessionId, messages: [] });

    convo.messages.push({ role: 'user', content: message.trim() });

    // Send the recent history so the bot "remembers" the conversation.
    const history = convo.messages
      .slice(-HISTORY_LIMIT)
      .map(({ role, content }) => ({ role, content }));

    send({ type: 'start', maxTokens: MAX_TOKENS });

    const stream = await streamFarmReply(history);
    let full = '';
    let usage = null;
    for await (const chunk of stream) {
      const delta = chunk.choices?.[0]?.delta?.content || '';
      if (delta) {
        full += delta;
        send({ type: 'delta', content: delta });
      }
      if (chunk.usage) usage = chunk.usage; // arrives on the final chunk
    }

    const reply = full.trim() || REFUSAL;
    convo.messages.push({ role: 'assistant', content: reply });
    await convo.save();

    send({ type: 'done', reply, usage });
    res.end();
  } catch (err) {
    console.error('POST /api/chat failed:', err.message);
    send({ type: 'error', error: 'Something went wrong talking to the model.' });
    res.end();
  }
});

// GET /api/usage  -> current OpenRouter key spend vs limit (for the credit meter).
// Proxied here so the API key never reaches the browser.
router.get('/usage', async (_req, res) => {
  try {
    const r = await fetch('https://openrouter.ai/api/v1/key', {
      headers: { Authorization: `Bearer ${process.env.OPENROUTER_API_KEY}` },
    });
    if (!r.ok) throw new Error(`OpenRouter responded ${r.status}`);
    const { data } = await r.json();
    res.json({
      usage: data?.usage ?? 0, // dollars spent on this key
      limit: data?.limit ?? null, // dollar limit, or null if uncapped
      remaining: data?.limit_remaining ?? null,
    });
  } catch (err) {
    console.error('GET /api/usage failed:', err.message);
    res.status(502).json({ error: 'Could not fetch usage from OpenRouter.' });
  }
});

// GET /api/chat/:sessionId  -> load a past conversation
router.get('/chat/:sessionId', async (req, res) => {
  try {
    const convo = await Conversation.findOne({ sessionId: req.params.sessionId });
    res.json({ sessionId: req.params.sessionId, messages: convo?.messages ?? [] });
  } catch (err) {
    console.error('GET /api/chat failed:', err.message);
    res.status(500).json({ error: 'Could not load conversation.' });
  }
});

export default router;
