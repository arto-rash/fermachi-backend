import OpenAI from 'openai';

// The exact reply required for any non-farming question.
export const REFUSAL = 'i only answer farm questions';

const SYSTEM_PROMPT = `You are FarmBot, an assistant that ONLY discusses farming and agriculture.
This includes: crops, soil, fertiliser, irrigation, planting and harvesting, livestock and poultry,
pest and disease control, farm equipment and machinery, weather as it affects farming, and agribusiness.

Rules you must follow strictly:
1. If the user's latest message is about farming or agriculture, answer it helpfully and accurately.
2. If the user's latest message is NOT about farming/agriculture, you MUST reply with exactly this text and nothing else:
${REFUSAL}
   Do not add punctuation, quotation marks, greetings, or any extra words to that sentence.
3. Use the earlier conversation only for context on follow-up questions. The farming-only rule always applies.

Keep farming answers compact and practical:
- Aim for under ~120 words unless the user explicitly asks for a detailed or step-by-step guide.
- Lead with the direct answer, then add at most 3-5 short bullet points only if they genuinely help.
- No filler, no long intros, no restating the question, and don't over-explain the basics.`;

// Lazily create the client so process.env is fully loaded first.
let client;
function getClient() {
  if (!client) {
    client = new OpenAI({
      baseURL: 'https://openrouter.ai/api/v1',
      apiKey: process.env.OPENROUTER_API_KEY,
      defaultHeaders: {
        'HTTP-Referer': 'http://localhost:5173',
        'X-Title': 'Farm Chatbot Demo',
      },
    });
  }
  return client;
}

// Max output tokens per reply — also the denominator for the UI progress bar.
export const MAX_TOKENS = Number(process.env.OPENROUTER_MAX_TOKENS) || 1500;

/**
 * Stream a farming reply. Returns an async-iterable of chunks; the final chunk
 * carries `usage` (exact token counts) thanks to stream_options.include_usage.
 * @param {{role: 'user'|'assistant', content: string}[]} history full chat history (oldest first)
 */
export async function streamFarmReply(history) {
  return getClient().chat.completions.create({
    model: process.env.OPENROUTER_MODEL || 'google/gemini-2.5-flash',
    temperature: 0.4,
    // Cap the output length. Without this, OpenRouter reserves the worst-case
    // cost of the model's full output window (~65k tokens) and rejects the
    // request with a 402 if your credit limit can't cover that reservation.
    // 1500 gives a compact answer plenty of room to finish without truncating.
    max_tokens: MAX_TOKENS,
    // Gemini 2.5 is a "thinking" model; we don't need reasoning for this, so
    // turn it off to avoid spending output budget/latency on it.
    reasoning: { enabled: false },
    stream: true,
    stream_options: { include_usage: true },
    messages: [{ role: 'system', content: SYSTEM_PROMPT }, ...history],
  });
}
