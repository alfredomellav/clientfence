// Simulated site platform for development: verifies the HMAC, answers each event id once, hands out one-use editor links.
//   node mock-midware.mjs [port] [secret]     serve on http://127.0.0.1:port
//   node mock-midware.mjs --vector            print the signature of a fixed vector (compare with PHP's Midware::sign)
import http from 'node:http';
import crypto from 'node:crypto';

const sign = (secret, ts, body) => 'sha256=' + crypto.createHmac('sha256', secret).update(`${ts}.${body}`).digest('hex');

if (process.argv[2] === '--vector') {
  console.log(sign('secret', 1700000000, '{"a":1}'));
  process.exit(0);
}

const port = Number(process.argv[2] ?? 8099);
const secret = process.argv[3] ?? 'dev-secret';
const seen = new Map(); // event id -> first payload
const links = new Set();

http.createServer((req, res) => {
  let body = '';
  req.on('data', (c) => (body += c));
  req.on('end', () => {
    const ts = Number(req.headers['x-cf-timestamp']);
    const sig = String(req.headers['x-cf-signature'] ?? '');
    const ok = Math.abs(Date.now() / 1000 - ts) <= 300 && sig.length === 71 &&
      crypto.timingSafeEqual(Buffer.from(sig), Buffer.from(sign(secret, ts, body)));
    const send = (code, obj) => { res.writeHead(code, { 'content-type': 'application/json' }); res.end(JSON.stringify(obj)); };
    if (req.method !== 'POST' || !ok) return send(401, { error: 'bad signature' });
    const data = JSON.parse(body || '{}');
    if (req.url === '/integraciones/clientfence/eventos') {
      const id = String(req.headers['x-cf-event-id']);
      const dup = seen.has(id);
      if (!dup) seen.set(id, data);
      console.log(dup ? 'duplicate' : 'event', id, data.event, data.state);
      return send(200, { ok: true, duplicate: dup });
    }
    if (req.url === '/integraciones/clientfence/sso') {
      const token = crypto.randomBytes(16).toString('hex');
      links.add(token);
      return send(200, { url: `http://127.0.0.1:${port}/editor/${token}` });
    }
    send(404, {});
  });
}).listen(port, '127.0.0.1', () => console.log(`mock midware on ${port}`));
