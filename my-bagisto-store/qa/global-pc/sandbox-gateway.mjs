import { createHmac, randomUUID, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';

// 仅由隔离验收进程导入。结果由合成场景主动提供，永不自动记为成功。
const canonical = value => JSON.stringify(value, (_, v) => v && typeof v === 'object' && !Array.isArray(v)
  ? Object.fromEntries(Object.entries(v).sort(([a], [b]) => a < b ? -1 : a > b ? 1 : 0)) : v);
const seconds = () => String(Math.floor(Date.now() / 1000));
const iso = () => new Date().toISOString().replace(/\.\d{3}Z$/, 'Z');

export async function sandboxGateway({ key, account, market, merchant }) {
  if (typeof key !== 'string' || key.length < 32 || !/^test-[a-z0-9-]+$/.test(market) || !account || !merchant) {
    throw Error('Synthetic credentials required');
  }
  const orders = new Map(), requests = [];
  const mac = (kind, ts, nonce, body) => createHmac('sha256', key)
    .update(['sandbox.v1', 'INTL', kind, account, ts, nonce, body].join('\n')).digest('hex');
  function envelope(doc, purpose, nonce = randomUUID()) {
    const time = seconds(), raw = canonical(doc);
    return { raw, headers: { 'Content-Type': 'application/json', 'X-Settlement-Time': time, 'X-Settlement-Nonce': nonce,
      'X-Settlement-Signature': mac(purpose, time, nonce, raw) } };
  }
  function event(row, status, tx) {
    const { region, account, market, merchant, merchant_order_no, amount, operation, original_tx } = row;
    return { region, account, market, merchant, merchant_order_no, amount, operation, original_tx, status,
      tx: tx || null, occurred_at: iso(), event_id: randomUUID() };
  }
  const server = createServer(async (req, res) => {
    try {
      if (req.method !== 'POST' || !/^\/sandbox\/v1\/(query|create|refund)$/.test(req.url)) throw Error();
      const purpose = req.url.split('/').pop();
      let body = '';
      for await (const chunk of req) { body += chunk; if (body.length > 16384) throw Error(); }
      const ts = req.headers['x-settlement-time'], nonce = req.headers['x-settlement-nonce'];
      const sig = req.headers['x-settlement-signature'];
      if (!/^\d{10}$/.test(ts) || Math.abs(+seconds() - Number(ts)) > 180 || !nonce || !/^[0-9a-f]{64}$/.test(sig)
        || !timingSafeEqual(Buffer.from(sig), Buffer.from(mac(purpose, ts, nonce, body)))) throw Error();
      const doc = JSON.parse(body), id = doc.merchant_order_no;
      if (doc.account !== account || doc.merchant !== merchant || doc.market !== market
        || doc.region !== 'INTL' || !/^I[a-f0-9]{32}$/.test(id) || canonical(doc) !== body) throw Error();
      const current = orders.get(id);
      if (current && current.body !== body) throw Error();
      requests.push({ id, purpose });
      if (!current && purpose !== 'query') orders.set(id, { body, receipt: event(doc, 'pending') });
      const receipt = orders.get(id)?.receipt || event(doc, 'unknown');
      const { headers, raw } = envelope(receipt, 'response', nonce);
      res.writeHead(200, headers);
      res.end(raw);
    } catch {
      res.writeHead(400);
      res.end();
    }
  });
  await new Promise((ok, fail) => { server.once('error', fail); server.listen(0, '127.0.0.1', ok); });
  return {
    port: server.address().port, requests,
    settle(id, status, tx = null) {
      if (!orders.has(id) || !['success', 'failed', 'expired', 'unknown'].includes(status)
        || (status === 'success' && !tx)) throw Error('Missing synthetic outcome');
      const row = orders.get(id);
      row.receipt = event(row.receipt, status, tx);
      return envelope(row.receipt, 'hook');
    },
    hook(id, overrides = {}) {
      if (!orders.has(id)) throw Error('Unknown synthetic merchant number');
      return envelope({ ...orders.get(id).receipt, ...overrides }, 'hook');
    },
    close: () => new Promise((ok, fail) => server.close(error => error ? fail(error) : ok())),
  };
}
