import { useState } from 'react';
import ReactMarkdown from 'react-markdown';
import remarkGfm from 'remark-gfm';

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
      {messages.map((item, index) => <article className={`message ${item.role}`} key={index}>
        <div className="role">{item.role === 'user' ? 'You' : 'Assistant'}</div>
        {item.activities?.length > 0 && <details className="activities" open={busy && index === messages.length - 1}>
          <summary>Activity · {item.activities.length} updates</summary>
          {item.activities.map((activity, i) => <div className="activity" key={i}>
            <span className={`dot ${activity.status}`}></span>
            <div><strong>{activity.title}</strong><p>{activity.description}</p></div>
          </div>)}
        </details>}
        {
          item.text &&
          <div className="answer">
            <ReactMarkdown remarkPlugins={[remarkGfm]}>
              {item.text}
            </ReactMarkdown>
          </div>
        }
        {item.role === 'assistant' && !item.text && busy && <p className="muted">Working…</p>}
      </article>)}
    </section>
    <form className="composer" onSubmit={sendMessage}>
      <textarea value={message} onChange={e => setMessage(e.target.value)} placeholder="Ask anything…" rows="2" disabled={busy} onKeyDown={e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(e); } }} />
      <button disabled={busy || !message.trim()}>{busy ? 'Working…' : 'Send'}</button>
    </form>
  </main>;
}
