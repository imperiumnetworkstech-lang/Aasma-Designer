import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { api, fmtDate, inr, RETURN_LABEL, STATUS_LABEL } from '../api.js';

export function ReturnsAdmin() {
  const [d, setD] = useState(null); const [status, setStatus] = useState('');
  const load = useCallback(() => api('/admin/returns?status=' + status).then(setD).catch(() => {}), [status]);
  useEffect(() => { load(); const t = setInterval(() => !document.hidden && load(), 15000); return () => clearInterval(t); }, [load]);
  return (
    <>
      <div className="adm-top"><h1>Returns</h1><span className="live">LIVE</span></div>
      <div className="tabs">{['', 'requested', 'failed', 'pickup_scheduled', 'picked_up', 'in_transit', 'received', 'refunded', 'cancelled'].map(s => <button key={s} className={status === s ? 'on' : ''} onClick={() => setStatus(s)}>{s ? RETURN_LABEL[s] : 'All'}</button>)}</div>
      <div className="card">{!d ? <div className="spinner" /> : <div className="tbl-wrap"><table className="t"><thead><tr><th>Requested</th><th>Order</th><th>Customer</th><th>Reason</th><th>Status</th><th>Delhivery</th></tr></thead><tbody>
        {d.items.map(r => <tr key={r.id}><td>{fmtDate(r.created_at, true)}</td><td><Link className="link" to={'/admin/orders/' + r.order_no}>{r.order_no}</Link></td><td>{r.ship_name}</td><td>{r.reason}</td>
          <td><b>{RETURN_LABEL[r.status]}</b></td><td>{r.waybill ? <span className="green">AWB {r.waybill}</span> : r.last_error ? <span style={{ color: 'var(--red)' }}>{r.last_error}</span> : <span className="muted">-</span>}</td></tr>)}
        {!d.items.length && <tr><td colSpan="6" className="muted">No returns</td></tr>}</tbody></table></div>}</div>
    </>
  );
}

function ReturnAdmin({ r, order, reload }) {
  const [busy, setBusy] = useState(false); const [amt, setAmt] = useState(String(r.refund_amount / 100)); const [restock, setRestock] = useState(true);
  const act = async (path, body = {}, msg) => {
    if (msg && !window.confirm(msg)) return;
    setBusy(true); try { const res = await api(`/admin/returns/${r.id}/${path}`, { method: 'POST', body }); if (res.manual) alert('Recorded. Make sure you have sent the money to UPI ID ' + res.upi_id + '.'); await reload(); } catch (e) { alert(e.message); } finally { setBusy(false); }
  };
  return (
    <div style={{ borderTop: '1px solid var(--border)', paddingTop: 12, marginTop: 12 }}>
      <b>Return #{r.id} · {RETURN_LABEL[r.status]}</b> <span className="muted small">{fmtDate(r.created_at, true)} · {r.reason}</span>
      {r.comment && <div className="small">“{r.comment}”</div>}
      <div className="small"><b>Refund to: {r.resolution === 'upi' ? 'UPI ' + r.upi_id : 'AASMA wallet (store credit)'}</b></div>
      <div className="small">{r.items.map(i => `${i.title} (${i.size}) × ${i.qty}`).join(', ')}</div>
      <div className="small muted">Pickup: {r.pickup.name}, {r.pickup.line1}{r.pickup.line2 ? ', ' + r.pickup.line2 : ''}, {r.pickup.city} - {r.pickup.pincode}, {r.pickup.phone}</div>
      {r.waybill && <div className="small">AWB {r.waybill} · <a className="link" href={r.track_url} target="_blank" rel="noreferrer">Track</a>{r.courier_status ? ' · ' + r.courier_status : ''}</div>}
      {r.last_error && <div className="small" style={{ color: 'var(--red)' }}>{r.last_error}</div>}
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 8, alignItems: 'center' }}>
        {['failed', 'requested'].includes(r.status) && <button className="abtn" disabled={busy} onClick={() => act('retry')}>Book Delhivery pickup</button>}
        {['pickup_scheduled', 'picked_up', 'in_transit'].includes(r.status) && <button className="abtn sec" disabled={busy} onClick={() => act('sync')}>Sync tracking</button>}
        {['requested', 'failed', 'pickup_scheduled', 'picked_up', 'in_transit'].includes(r.status) && <button className="abtn sec" disabled={busy} onClick={() => act('received', {}, 'Mark this return as physically received at the warehouse?')}>Mark received</button>}
        {['requested', 'pickup_scheduled'].includes(r.status) && <button className="abtn red" disabled={busy} onClick={() => act('cancel', {}, 'Cancel this return and its Delhivery pickup?')}>Cancel return</button>}
        {r.status === 'received' && <>
          <span className="small">Refund ₹</span><input className="input" style={{ width: 100 }} type="number" min="0" value={amt} onChange={e => setAmt(e.target.value)} />
          <label className="small"><input type="checkbox" checked={restock} onChange={e => setRestock(e.target.checked)} /> Put back in stock</label>
          <button className="abtn" disabled={busy} onClick={() => act('refund', { amount: Math.round(Number(amt) * 100), restock }, r.resolution === 'upi' ? `Confirm you have SENT ₹${amt} to UPI ID ${r.upi_id}? Do the UPI payment first, then confirm here.` : `Add ₹${amt} to the customer's AASMA wallet?`)}>{r.resolution === 'upi' ? 'I have paid via UPI' : 'Credit to wallet'}</button></>}
        {r.status === 'refunded' && <span className="green small">Refunded {inr(r.refund_amount)}</span>}
      </div>
    </div>
  );
}

const FILTERS = ['', 'pending_payment', 'confirmed', 'packed', 'shipped', 'out_for_delivery', 'delivered', 'cancelled', 'rto'];

export function OrdersAdmin() {
  const [d, setD] = useState(null); const [status, setStatus] = useState(''); const [q, setQ] = useState(''); const [page, setPage] = useState(1);
  const load = useCallback(() => api(`/admin/orders?status=${status}&q=${encodeURIComponent(q)}&page=${page}`).then(setD).catch(() => {}), [status, q, page]);
  useEffect(() => { load(); const t = setInterval(() => !document.hidden && load(), 15000); return () => clearInterval(t); }, [load]); // live updates
  return (
    <>
      <div className="adm-top"><h1>Orders</h1><span className="live">LIVE</span></div>
      <div className="tabs">{FILTERS.map(s => <button key={s} className={status === s ? 'on' : ''} onClick={() => { setStatus(s); setPage(1); }}>{s ? STATUS_LABEL[s] : 'All'}</button>)}</div>
      <div className="card">
        <input className="input" style={{ maxWidth: 320, marginBottom: 12 }} placeholder="Search order no / name / phone" value={q} onChange={e => { setQ(e.target.value); setPage(1); }} />
        {!d ? <div className="spinner" /> : <div className="tbl-wrap"><table className="t"><thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Total</th><th>Payment</th><th>Status</th><th>Delhivery</th></tr></thead><tbody>
          {d.items.map(o => <tr key={o.id}><td><Link className="link" to={'/admin/orders/' + o.order_no}>{o.order_no}</Link></td><td>{fmtDate(o.placed_at || o.created_at, true)}</td><td>{o.ship_name}<div className="muted small">{o.ship_city}</div></td><td><b>{inr(o.total)}</b>{o.wallet_used > 0 && <div className="small green">wallet -{inr(o.wallet_used)}</div>}</td><td>{o.payment_method === 'cod' ? <b>COD</b> : 'Online'} · {o.payment_status.replace('_', ' ')}</td>
            <td><span className={'status-pill st-' + o.status}>{STATUS_LABEL[o.status]}</span></td>
            <td>{o.waybill ? <span className="green">AWB {o.waybill}</span> : o.shipment_status === 'failed' ? <b style={{ color: 'var(--red)' }}>FAILED</b> : o.shipment_status === 'queued' ? <span className="muted">queued…</span> : '-'}</td></tr>)}
          {!d.items.length && <tr><td colSpan="7" className="muted">No orders found</td></tr>}</tbody></table></div>}
        {d && d.pages > 1 && <div className="pager"><button disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</button><button className="on">{page}/{d.pages}</button><button disabled={page >= d.pages} onClick={() => setPage(page + 1)}>›</button></div>}
      </div>
    </>
  );
}

export function OrderAdmin() {
  const { no } = useParams(); const [o, setO] = useState(null); const [busy, setBusy] = useState(false); const [note, setNote] = useState('');
  const load = useCallback(() => api('/admin/orders/' + no).then(setO), [no]);
  useEffect(() => { load(); const t = setInterval(() => !document.hidden && load(), 15000); return () => clearInterval(t); }, [load]);
  if (!o) return <div className="spinner" />;
  const act = async (path, confirmMsg) => {
    if (confirmMsg && !window.confirm(confirmMsg)) return;
    setBusy(true); try { const r = await api(`/admin/orders/${no}/${path}`, { method: 'POST', body: {} }); if (path === 'sync') alert(r.courier ? `Delhivery says: "${r.courier}"\nOrder status here: ${r.order_status}` : 'Delhivery returned no tracking for this AWB (it may have been cancelled or deleted there). If you cancelled it, use "Cancel & refund" below.'); await load(); } catch (e) { alert(e.message); } finally { setBusy(false); }
  };
  const s = o.shipment;
  return (
    <>
      <div className="adm-top"><h1>Order #{o.order_no}</h1><Link to="/admin/orders" className="abtn sec">← All orders</Link></div>
      <div className="cards">
        <div className="stat"><span>Status</span><b style={{ fontSize: 18 }}>{STATUS_LABEL[o.status]}</b></div>
        <div className="stat"><span>Payment</span><b style={{ fontSize: 18 }}>{o.payment_method === 'cod' ? 'COD · ' : 'Online · '}{o.payment_status.replace('_', ' ')}</b></div>
        <div className="stat"><span>Total</span><b>{inr(o.total)}</b>{o.wallet_used > 0 && <small>incl. {inr(o.wallet_used)} paid from customer wallet</small>}</div>
        {o.payment_method === 'cod' && <div className="stat"><span>Collect on delivery</span><b>{inr(Math.max(0, o.total - (o.wallet_used || 0)))}</b><small>sent to Delhivery as the COD amount</small></div>}
        {o.delivered_at && <div className="stat"><span>Delivered</span><b style={{ fontSize: 16 }}>{fmtDate(o.delivered_at, true)}</b><small>Return window {o.return_window.open ? 'open until ' + fmtDate(o.return_window.deadline) : 'closed'}</small></div>}
        <div className="stat"><span>Delhivery</span><b style={{ fontSize: 16 }}>{s?.waybill || (s?.status ? s.status : 'not created')}</b>{s?.courier_status && <small>Delhivery status: {s.courier_status}</small>}{s?.last_error && <small style={{ color: 'var(--red)' }}>{s.last_error}</small>}</div>
      </div>
      {o.status === 'packed' && /not picked|not received from client/i.test(s?.courier_status || '') && <div className="card" style={{ borderLeft: '4px solid var(--yellow)', background: '#fffbe6' }}><b>Delhivery shows this parcel as "{s.courier_status}".</b> Delhivery reports the same status when a pickup was missed <i>and</i> when the shipment was cancelled in their dashboard, so AASMA cannot tell which. If you cancelled it at Delhivery (or do not want to ship it), press <b>Cancel &amp; refund</b> below to cancel it here too. Otherwise press <b>Send for pickup</b>.</div>}
      <div className="card"><h3>Actions</h3><div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        {['paid', 'cod_pending'].includes(o.payment_status) && !s?.waybill && <button className="abtn" disabled={busy} onClick={() => act('retry-shipment')}>Create / retry Delhivery shipment</button>}
        {s?.waybill && ['confirmed', 'packed'].includes(o.status) && <button className="abtn" disabled={busy} onClick={() => act('request-pickup', o.pickup_requested ? 'A pickup was already requested for this order. Request again?' : 'Ask Delhivery to send a rider to pick up this parcel?')}>{o.pickup_requested ? '✓ Pickup requested (request again)' : 'Send for pickup'}</button>}
        {o.status !== 'pending_payment' && <Link className="abtn sec" to={'/admin/orders/' + o.order_no + '/bill'}>Print bill</Link>}
        {s?.waybill && <button className="abtn sec" disabled={busy} onClick={() => act('sync')}>Sync tracking now</button>}
        {o.can_cancel && <button className="abtn red" disabled={busy} onClick={() => act('cancel', o.payment_method === 'cod' ? 'Cancel this COD order and its Delhivery shipment?' : 'Cancel this order, cancel the Delhivery shipment and refund the customer?')}>{o.payment_method === 'cod' ? 'Cancel order' : 'Cancel & refund'}</button>}
        {o.status === 'rto' && o.payment_method === 'online' && o.payment_status === 'paid' && <button className="abtn red" disabled={busy} onClick={() => act('refund-retry', 'Refund this customer (parcel was undelivered and is back with you) and put the stock back?')}>Refund customer (undelivered)</button>}
        {o.payment_status === 'refund_pending' && <button className="abtn" disabled={busy} onClick={() => act('refund-retry')}>Retry refund</button>}
      </div></div>
      <div className="two">
        <div className="card"><h3>Customer & address</h3><div className="bold">{o.address.name}</div><div>{o.address.line1}{o.address.line2 ? ', ' + o.address.line2 : ''}</div><div>{o.address.city}, {o.address.state} - {o.address.pincode}</div><div>Mobile: {o.address.phone}</div><div className="muted">{o.customer.email || o.customer.phone ? <>Account: {o.customer.email || ''} {o.customer.phone || ''}</> : <b>Guest checkout (mobile not verified)</b>}</div></div>
        <div className="card"><h3>Payments</h3><table className="t"><tbody>{o.payments.map(p => <tr key={p.rzp_payment_id}><td>{p.rzp_payment_id}</td><td>{inr(p.amount)}</td><td>{p.status}{p.note ? ` (${p.note})` : ''}</td></tr>)}{!o.payments.length && <tr><td className="muted">No payments</td></tr>}</tbody></table></div>
      </div>
      <div className="card"><h3>Items</h3><table className="t"><tbody>{o.items.map((i, k) => <tr key={k}><td><img className="thumb" src={i.image} alt="" /></td><td><b>{i.title}</b><div className="muted small">Size {i.size}</div></td><td>Qty {i.qty}</td><td>{inr(i.price * i.qty)}</td></tr>)}</tbody></table></div>
      {o.returns?.length > 0 && <div className="card"><h3>Returns</h3>{o.returns.map(r => <ReturnAdmin key={r.id} r={r} order={o} reload={load} />)}</div>}
      <div className="card"><h3>Timeline</h3>
        <div className="track">{[...o.events].reverse().map((e, i) => <div key={i} className={'track-step done' + (i === 0 ? ' latest' : '')}><div className="bold">{e.message}</div><div className="muted small">{fmtDate(e.occurred_at, true)} · {e.source}{e.location ? ' · ' + e.location : ''}</div></div>)}</div>
        <div style={{ display: 'flex', gap: 8, marginTop: 8 }}><input className="input" placeholder="Add internal note (visible in timeline)" value={note} onChange={e => setNote(e.target.value)} maxLength={255} /><button className="abtn" disabled={!note.trim()} onClick={async () => { await api(`/admin/orders/${no}/note`, { method: 'POST', body: { message: note } }); setNote(''); load(); }}>Add</button></div></div>
    </>
  );
}

/* ---------- printable tax invoice (GST-inclusive prices, split into taxable value + CGST/SGST or IGST) ---------- */
export function BillAdmin() {
  const { no } = useParams(); const [o, setO] = useState(null); const [err, setErr] = useState('');
  useEffect(() => { api('/admin/orders/' + no + '/invoice').then(setO).catch(e => setErr(e.message)); }, [no]);
  if (err) return <div className="card" style={{ color: 'var(--red)' }}>{err} <Link className="link" to={'/admin/orders/' + no}>Back</Link></div>;
  if (!o) return <div className="spinner" />;
  const sl = o.seller || {}; const ratio = o.subtotal > 0 ? (o.subtotal - o.discount) / o.subtotal : 1;
  const intra = sl.state && o.address.state && sl.state.trim().toLowerCase() === o.address.state.trim().toLowerCase();
  const lines = o.items.map(i => {
    const gross = i.price * i.qty, net = Math.round(gross * ratio), g = Number(i.gst) || 0, taxable = Math.round(net / (1 + g / 100));
    return { ...i, gross, net, taxable, tax: net - taxable, g };
  });
  const taxable = lines.reduce((a, l) => a + l.taxable, 0), tax = lines.reduce((a, l) => a + l.tax, 0), itemsNet = lines.reduce((a, l) => a + l.net, 0);
  const cod = o.payment_method === 'cod', due = Math.max(0, o.total - o.wallet_used);
  const dt = o.placed_at || o.created_at;
  return (
    <>
      <div className="adm-top no-print"><h1>Bill · #{o.order_no}</h1><div style={{ display: 'flex', gap: 8 }}><Link to={'/admin/orders/' + no} className="abtn sec">← Back</Link><button className="abtn" onClick={() => window.print()}>Print / Save as PDF</button></div></div>
      <div className="bill">
        <div className="bill-head">
          <div><img src="/img/logo/aasma-logo.png" alt="AASMA" style={{ height: 54 }} /><div className="bold" style={{ fontSize: 16, marginTop: 6 }}>{sl.name}</div>
            <div className="small">{[sl.address, sl.city, sl.state, sl.pin].filter(Boolean).join(', ')}</div>
            <div className="small">{[sl.phone && 'Ph: ' + sl.phone, sl.email].filter(Boolean).join(' · ')}</div>
            {sl.gstin && <div className="small bold">GSTIN: {sl.gstin}</div>}</div>
          <div style={{ textAlign: 'right' }}><div className="bill-title">TAX INVOICE</div><div className="small">Invoice / Order no: <b>{o.order_no}</b></div><div className="small">Date: <b>{fmtDate(dt)}</b></div>{o.waybill && <div className="small">AWB: <b>{o.waybill}</b></div>}
            <div className="small">Payment: <b>{cod ? 'Cash on Delivery' : 'Paid online'}</b></div></div>
        </div>
        <div className="bill-addr"><div><div className="small muted">BILL TO / SHIP TO</div><div className="bold">{o.address.name}</div><div>{o.address.line1}{o.address.line2 ? ', ' + o.address.line2 : ''}</div><div>{o.address.city}, {o.address.state} - {o.address.pincode}</div><div>Mobile: {o.address.phone}</div></div></div>
        <table className="bill-t"><thead><tr><th>#</th><th>Item</th><th>HSN</th><th>Qty</th><th>Rate (incl. tax)</th><th>Taxable value</th><th>GST</th><th>Amount</th></tr></thead>
          <tbody>{lines.map((l, k) => <tr key={k}><td>{k + 1}</td><td><b>{l.title}</b><div className="small muted">{[l.color, l.size && 'Size ' + l.size].filter(Boolean).join(' · ')}</div></td><td>{l.hsn}</td><td>{l.qty}</td><td>{inr(l.price)}</td><td>{inr(l.taxable)}</td><td>{l.g}%</td><td>{inr(l.net)}</td></tr>)}</tbody></table>
        <div className="bill-sum">
          <div className="price-row"><span>Items total (MRP price)</span><span>{inr(o.subtotal)}</span></div>
          {o.discount > 0 && <div className="price-row"><span>Discount {o.coupon_code ? `(${o.coupon_code})` : ''}</span><span>-{inr(o.discount)}</span></div>}
          <div className="price-row"><span>Taxable value</span><span>{inr(taxable)}</span></div>
          {intra ? <><div className="price-row"><span>CGST</span><span>{inr(Math.floor(tax / 2))}</span></div><div className="price-row"><span>SGST</span><span>{inr(tax - Math.floor(tax / 2))}</span></div></> : <div className="price-row"><span>IGST</span><span>{inr(tax)}</span></div>}
          <div className="price-row"><span>Delivery</span><span>{o.shipping_fee ? inr(o.shipping_fee) : 'FREE'}</span></div>
          {o.cod_fee > 0 && <div className="price-row"><span>Cash on Delivery fee</span><span>{inr(o.cod_fee)}</span></div>}
          <div className="price-row total"><span>Invoice total</span><span>{inr(o.total)}</span></div>
          {o.wallet_used > 0 && <div className="price-row"><span>Paid from AASMA wallet</span><span>-{inr(o.wallet_used)}</span></div>}
          <div className="price-row total"><span>{cod ? 'Amount to collect on delivery' : 'Paid online'}</span><span>{inr(cod ? due : due)}</span></div>
          {Math.abs(itemsNet + o.shipping_fee + o.cod_fee - o.total) > 5 && <div className="small muted no-print">Note: line totals differ slightly from the invoice total because of rounding.</div>}
        </div>
        <div className="bill-foot small muted">Prices include GST. Returns are accepted within the return window after delivery as per our Returns Policy. This is a computer generated invoice and needs no signature. Thank you for shopping with {sl.name}!</div>
      </div>
    </>
  );
}
