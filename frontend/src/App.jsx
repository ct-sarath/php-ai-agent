import { useRef, useState } from 'react';
import ReactMarkdown from 'react-markdown';
import remarkGfm from 'remark-gfm';

function BrainIcon() {
  return <svg className="brain-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"
    strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
    <path d="M12 5a3 3 0 1 0-5.997.125 4 4 0 0 0-2.526 5.77 4 4 0 0 0 .556 6.588A4 4 0 1 0 12 18Z" />
    <path d="M12 5a3 3 0 1 1 5.997.125 4 4 0 0 1 2.526 5.77 4 4 0 0 1-.556 6.588A4 4 0 1 1 12 18Z" />
    <path className="synapse" d="M15 13a4.5 4.5 0 0 1-3-4 4.5 4.5 0 0 1-3 4" />
    <path className="synapse" d="M17.599 6.5a3 3 0 0 0 .399-1.375" />
    <path className="synapse" d="M6.003 5.125A3 3 0 0 0 6.401 6.5" />
    <path className="synapse" d="M3.477 10.896a4 4 0 0 1 .585-.396" />
    <path className="synapse" d="M19.938 10.5a4 4 0 0 1 .585.396" />
    <path className="synapse" d="M6 18a4 4 0 0 1-1.967-.516" />
    <path className="synapse" d="M19.967 17.484A4 4 0 0 1 18 18" />
  </svg>;
}

function ThinkingIndicator({ withBrain }) {
  return <div className="thinking">
    {withBrain && <span className="brain-badge active"><BrainIcon /></span>}
    <span className="thinking-text">Thinking</span>
    <span className="thinking-dots"><i></i><i></i><i></i></span>
  </div>;
}

const STEER_LABELS = { sending: 'Sending…', accepted: 'Added', failed: 'Not applied' };

export default function App() {
  const [message, setMessage] = useState('');
  const [messages, setMessages] = useState([]);
  const [busy, setBusy] = useState(false);
  const socketRef = useRef(null);

  // Apply a change to the latest assistant message.
  function updateLast(change) {
    setMessages(current => {
      const next = [...current];
      const lastIndex = next.length - 1;
      next[lastIndex] = { ...next[lastIndex], ...change(next[lastIndex]) };
      return next;
    });
  }

  function handleEvent(eventName, data) {
    if (eventName === 'activity') updateLast(last => ({ activities: [...last.activities, data] }));
    if (eventName === 'token') updateLast(last => ({ text: last.text + data.text }));
    if (eventName === 'error') updateLast(last => ({
      text: last.text + `\n\nError: ${data.message}`,
      steers: (last.steers ?? []).map(steer => steer.status === 'sending' ? { ...steer, status: 'failed' } : steer)
    }));
    if (eventName === 'steer') updateLast(last => ({
      steers: (last.steers ?? []).map(steer => steer.id === data.id ? { ...steer, status: data.status, error: data.message } : steer)
    }));
    if (eventName === 'done' || eventName === 'error') setBusy(false);
  }

  // One WebSocket to the PHP backend, opened on first use and reused for every turn.
  function getSocket() {
    const existing = socketRef.current;
    if (existing && existing.readyState <= WebSocket.OPEN) return existing;

    const protocol = location.protocol === 'https:' ? 'wss' : 'ws';
    const socket = new WebSocket(`${protocol}://${location.host}/api/chat`);
    socket.onmessage = e => {
      const { event: eventName, data } = JSON.parse(e.data);
      if (eventName === 'done' || eventName === 'error') socket.turnActive = false;
      handleEvent(eventName, data);
    };
    socket.onclose = () => {
      if (socketRef.current === socket) socketRef.current = null;
      if (socket.turnActive) handleEvent('error', { message: 'Could not connect to the PHP backend.' });
    };
    // Give up if the backend does not answer the WebSocket handshake.
    setTimeout(() => { if (socket.readyState === WebSocket.CONNECTING) socket.close(); }, 10000);
    socketRef.current = socket;
    return socket;
  }

  function send(payload) {
    const socket = getSocket();
    if (payload.type === 'chat') socket.turnActive = true;
    const data = JSON.stringify(payload);
    if (socket.readyState === WebSocket.OPEN) socket.send(data);
    else socket.addEventListener('open', () => socket.send(data), { once: true });
  }

  function sendMessage(event) {
    event.preventDefault();
    const text = message.trim();
    if (!text) return;
    setMessage('');

    // While an answer is being written, a new message steers it instead of starting a new one.
    if (busy) {
      const id = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
      updateLast(last => ({ steers: [...(last.steers ?? []), { id, text, status: 'sending' }] }));
      send({ type: 'steer', id, message: text });
      return;
    }

    const assistant = { role: 'assistant', text: '', activities: [], steers: [] };
    setMessages(current => [...current, { role: 'user', text }, assistant]);
    setBusy(true);
    send({ type: 'chat', message: text });
  }

  return <main className="page">
    <header><div className="logo">AI</div><div><h1>AI Assistant</h1></div></header>
    <section className="conversation">
      {messages.length === 0 && <div className="welcome"><h2>How can I help?</h2><p>Ask a question.</p></div>}
      {messages.map((item, index) => {
        const isLive = busy && item.role === 'assistant' && index === messages.length - 1;
        const isThinking = isLive && !item.text;
        return <article className={`message ${item.role}`} key={index}>
        <div className="role">{item.role === 'user' ? 'You' : 'Assistant'}</div>
        {item.activities?.length > 0 && <details className="activities" open={isLive}>
          <summary>{isThinking ? 'Thinking' : 'Thought process'} · {item.activities.length} {item.activities.length === 1 ? 'step' : 'steps'}</summary>
          {item.activities.map((activity, i) => {
            const active = isThinking && i === item.activities.length - 1;
            return <div className={`activity ${active ? 'active' : 'done'}`} key={i}>
              <span className={`brain-badge ${active ? 'active' : 'done'}`}><BrainIcon /></span>
              <div><strong>{activity.title}</strong><p>{activity.description}</p></div>
            </div>;
          })}
        </details>}
        {item.steers?.map(steer => <div className={`steer ${steer.status}`} key={steer.id} title={steer.error || ''}>
          <span className="steer-text">↳ {steer.text}</span>
          <span className="steer-status">{STEER_LABELS[steer.status]}</span>
        </div>)}
        {
          item.text &&
          <div className="answer">
            <ReactMarkdown remarkPlugins={[remarkGfm]}>
              {item.text}
            </ReactMarkdown>
          </div>
        }
        {isThinking && <ThinkingIndicator withBrain={!item.activities?.length} />}
      </article>;
      })}
    </section>
    <form className="composer" onSubmit={sendMessage}>
      <textarea value={message} onChange={e => setMessage(e.target.value)} placeholder={busy ? 'Add to your request while it works…' : 'Ask anything…'} rows="2" onKeyDown={e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(e); } }} />
      <button disabled={!message.trim()}>{busy ? (message.trim() ? 'Steer' : 'Thinking…') : 'Send'}</button>
    </form>
  </main>;
}
