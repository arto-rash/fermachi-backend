import { useEffect, useRef, useState } from 'react';
import ReactMarkdown from 'react-markdown';
import remarkGfm from 'remark-gfm';
import './App.css';

// Persist a session id so the conversation is remembered across page reloads.
function getSessionId() {
  let id = localStorage.getItem('farm-session-id');
  if (!id) {
    id = crypto.randomUUID();
    localStorage.setItem('farm-session-id', id);
  }
  return id;
}

export default function App() {
  const [sessionId, setSessionId] = useState(getSessionId);
  const [messages, setMessages] = useState([]);
  const [input, setInput] = useState('');
  const [loading, setLoading] = useState(false);
  const [credit, setCredit] = useState(null); // { usage, limit, remaining }
  const bottomRef = useRef(null);

  // Authoritative credit usage from OpenRouter. Its figure can lag a moment
  // behind a just-finished request, so we never let it drop the displayed value
  // below what we've already counted optimistically.
  function refreshCredit() {
    fetch('/api/usage', { cache: 'no-store' })
      .then((r) => r.json())
      .then((d) => {
        if (typeof d.usage !== 'number') return;
        setCredit((prev) => ({ ...d, usage: Math.max(prev?.usage ?? 0, d.usage) }));
      })
      .catch(() => {});
  }

  // Load past messages + current credit usage on mount.
  useEffect(() => {
    fetch(`/api/chat/${sessionId}`)
      .then((r) => r.json())
      .then((data) => setMessages(data.messages || []))
      .catch(() => {});
    refreshCredit();
  }, [sessionId]);

  // Keep the latest message in view.
  useEffect(() => {
    bottomRef.current?.scrollIntoView({ behavior: 'smooth' });
  }, [messages, loading]);

  // Replace the text of the last (assistant) message.
  function setLastAssistant(content) {
    setMessages((m) => {
      const copy = [...m];
      copy[copy.length - 1] = { role: 'assistant', content };
      return copy;
    });
  }

  async function sendMessage(e) {
    e.preventDefault();
    const text = input.trim();
    if (!text || loading) return;

    setInput('');
    setLoading(true);
    // Add the user message and an empty assistant bubble we'll stream into.
    setMessages((m) => [...m, { role: 'user', content: text }, { role: 'assistant', content: '' }]);

    try {
      const res = await fetch('/api/chat', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ sessionId, message: text }),
      });

      const reader = res.body.getReader();
      const decoder = new TextDecoder();
      let buffer = '';
      let assistant = '';

      while (true) {
        const { value, done } = await reader.read();
        if (done) break;
        buffer += decoder.decode(value, { stream: true });

        // SSE events are separated by a blank line.
        const parts = buffer.split('\n\n');
        buffer = parts.pop(); // keep any incomplete trailing event

        for (const part of parts) {
          const dataLine = part.split('\n').find((l) => l.startsWith('data:'));
          if (!dataLine) continue;
          const evt = JSON.parse(dataLine.slice(5).trim());

          if (evt.type === 'delta') {
            assistant += evt.content;
            setLastAssistant(assistant);
          } else if (evt.type === 'done') {
            setLastAssistant(evt.reply);
            // Bump the meter immediately using this reply's actual cost.
            const cost = evt.usage?.cost;
            if (typeof cost === 'number') {
              setCredit((prev) => (prev ? { ...prev, usage: prev.usage + cost } : prev));
            }
          } else if (evt.type === 'error') {
            setLastAssistant(evt.error || 'Something went wrong.');
          }
        }
      }
    } catch {
      setLastAssistant('Network error — is the server running on :3001?');
    } finally {
      setLoading(false);
      // Reconcile with OpenRouter's authoritative figure once it catches up.
      refreshCredit();
      setTimeout(refreshCredit, 4000);
    }
  }

  function newChat() {
    const id = crypto.randomUUID();
    localStorage.setItem('farm-session-id', id);
    setSessionId(id);
    setMessages([]);
  }

  const hasLimit = credit && typeof credit.limit === 'number' && credit.limit > 0;
  const creditPct = hasLimit ? Math.min(100, (credit.usage / credit.limit) * 100) : 0;

  return (
    <div className="app">
      <header className="header">
        <h1>🚜 Farm Chatbot</h1>
        <button className="new-chat" onClick={newChat}>+ New chat</button>
      </header>

      {credit && (
        <div className="credit-meter" title="Total OpenRouter credit used on this key">
          <div className="credit-row">
            <span>Credit used</span>
            <span>{hasLimit ? `${creditPct.toFixed(1)}%` : '—'}</span>
          </div>
          {hasLimit && (
            <div className="credit-track">
              <div
                className={`credit-fill ${creditPct >= 90 ? 'warn' : ''}`}
                style={{ width: `${creditPct}%` }}
              />
            </div>
          )}
        </div>
      )}

      <main className="chat">
        {messages.length === 0 && (
          <div className="empty">
            <p>Ask me anything about farming 🌾</p>
            <p className="hint">Try: “What’s the best soil for growing tomatoes?”</p>
          </div>
        )}

        {messages.map((m, i) => {
          const isLast = i === messages.length - 1;
          const typing = m.role === 'assistant' && m.content === '' && loading && isLast;
          return (
            <div key={i} className={`bubble ${m.role}`}>
              {typing ? (
                <span className="typing">…</span>
              ) : m.role === 'assistant' ? (
                <ReactMarkdown remarkPlugins={[remarkGfm]}>{m.content}</ReactMarkdown>
              ) : (
                m.content
              )}
            </div>
          );
        })}
        <div ref={bottomRef} />
      </main>

      <form className="composer" onSubmit={sendMessage}>
        <input
          value={input}
          onChange={(e) => setInput(e.target.value)}
          placeholder="Ask a farm question…"
          autoFocus
        />
        <button type="submit" disabled={loading || !input.trim()}>Send</button>
      </form>
    </div>
  );
}
