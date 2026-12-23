import { useState } from 'react';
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

export default function App() {
  const [message, setMessage] = useState('');
  const [messages, setMessages] = useState([]);
  const [busy, setBusy] = useState(false);

  async function sendMessage(event) {
    event.preventDefault();
    const text = message.trim();
    if (!text || busy) return;

    const assistant = { role: 'assistant', text: '', activities: [] };
    setMessages(current => [...current, { role: 'user', text }, assistant]);
    setMessage('');
    setBusy(true);

    try {
      const response = await fetch('/api/chat', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message: text })
      });
      if (!response.ok || !response.body) throw new Error('Could not connect to the PHP backend.');

      const reader = response.body.getReader();
      const decoder = new TextDecoder();
      let buffer = '';
      while (true) {
        const { value, done } = await reader.read();
        if (done) break;
        buffer += decoder.decode(value, { stream: true });
        const blocks = buffer.split('\n\n');
        buffer = blocks.pop();
        for (const block of blocks) {
          const eventName = block.match(/^event: (.+)$/m)?.[1];
          const dataLine = block.match(/^data: (.+)$/m)?.[1];
          if (!dataLine) continue;
          const data = JSON.parse(dataLine);
          setMessages(current => {
            const next = [...current];
            const lastIndex = next.length - 1;

            if (eventName === 'activity') {
              next[lastIndex] = {
                ...next[lastIndex],
                activities: [
                  ...next[lastIndex].activities,
                  data
                ]
              };
            }

            if (eventName === 'token') {
              next[lastIndex] = {
                ...next[lastIndex],
                text: next[lastIndex].text + data.text
              };
            }

            if (eventName === 'error') {
              next[lastIndex] = {
                ...next[lastIndex],
                text: next[lastIndex].text + `\n\nError: ${data.message}`
              };
            }

            return next;
          });
          // setMessages(current => {
          //   const next = [...current];
          //   const last = { ...next[next.length - 1] };
          //   if (eventName === 'activity') last.activities = [...last.activities, data];
          //   if (eventName === 'token') last.text += data.text;
          //   if (eventName === 'error') last.text += `\n\nError: ${data.message}`;
          //   next[next.length - 1] = last;
          //   return next;
          // });
        }
      }
    } catch (error) {
      setMessages(current => {
        const next = [...current];
        next[next.length - 1] = { ...next[next.length - 1], text: `Error: ${error.message}` };
        return next;
      });
    } finally {
      setBusy(false);
    }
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
      <textarea value={message} onChange={e => setMessage(e.target.value)} placeholder="Ask anything…" rows="2" disabled={busy} onKeyDown={e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(e); } }} />
      <button disabled={busy || !message.trim()}>{busy ? 'Thinking…' : 'Send'}</button>
    </form>
  </main>;
}
