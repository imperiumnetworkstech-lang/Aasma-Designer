import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { api, fmtDate, inr, RETURN_LABEL, RETURN_REASONS, STATUS_LABEL } from '../api.js';
import { useApp } from '../store.jsx';
import { Modal, Spinner, usePageTitle } from '../components/Common.jsx';

export function useGuard() {
  const { user, requireLogin } = useApp();
  useEffect(() => { if (user === null) requireLogin(); }, [user]); // eslint-disable-line
  return user;
}

export function OrderList() {
  usePageTitle('My Orders');
  const user = useGuard();
  const [items, setItems] = useState(null);
  useEffect(() => { if (user) api('/orders').then(r => setItems(r.items)).catch(() => setItems([])); }, [user]);
  if (user === null) return <div className="empty container"><h3>Please login to view your orders</h3></div>;
  if (!items) return <Spinner />;
  return (
    <div className="container page-narrow" style={{ maxWidth: 1000 }}>
      <h1>My Orders</h1>
      {!items.length && <div className="empty"><h3>No orders yet</h3><Link to="/" className="btn pink" style={{ display: 'inline-flex' }}>Start shopping</Link></div>}
      {items.map(o => (
        <div className="order-card" key={o.order_no}>
          <div className="order-head"><div><div className="bold">Order #{o.order_no}</div><div className="muted small">Placed on {fmtDate(o.placed_at || o.created_at)}</div></div>
            <div><span className={'status-pill st-' + o.status}>{STATUS_LABEL[o.status]}</span> <b style={{ marginLeft: 12 }}>{inr(o.wallet_used > 0 && o.wallet_used < o.total ? o.total - o.wallet_used : o.total)}</b>{o.wallet_used > 0 && <span className="small green" style={{ marginLeft: 8 }}>{o.wallet_used >= o.total ? 'paid from wallet' : 'after wallet ' + inr(o.wallet_used)}</span>}</div></div>
          <div className="order-lines">{o.items.map((i, k) => <div className="oline" key={k}><img src={i.image} alt="" /><div><div className="bold">{i.brand}</div><div className="muted">{i.title}</div><div className="small">Size {i.size} · Qty {i.qty}</div></div></div>)}</div>
          <div style={{ padding: '0 16px 14px' }}><Link to={'/orders/' + o.order_no} className="link">TRACK / VIEW DETAILS ›</Link></div>
        </div>
      ))}
    </div>
  );
}

const STEPS = [['confirmed', 'Confirmed'], ['packed', 'Packed'], ['shipped', 'Shipped'], ['out_for_delivery', 'Out for delivery'], ['delivered', 'Delivered']];

export function OrderDetail() {
  const { no } = useParams();
  const user = useGuard();
  const { toast } = useApp();
  const [o, setO] = useState(null);
  const [err, setErr] = useState('');
  const etag = useRef(null);
  const [review, setReview] = useState(null);
  const [returning, setReturning] = useState(false);
  usePageTitle('Order ' + no);

  // Real-time tracking: poll every 8s (only while the tab is visible) using ETag so unchanged polls cost almost nothing.
  const load = useCallback(async () => {
    try {
      const res = await fetch('/api/orders/' + no, { credentials: 'same-origin', headers: { 'X-Requested-With': 'asma', ...(etag.current ? { 'If-None-Match': etag.current } : {}) } });
      if (res.status === 304) return;
      const data = await res.json();
      if (!res.ok) { setErr(data.error || 'Order not found'); return; }
      etag.current = res.headers.get('ETag'); setO(data); setErr('');
    } catch { /* offline: keep showing last data */ }
  }, [no]);
  useEffect(() => {
    if (!user) return;
    load();
    const t = setInterval(() => { if (!document.hidden) load(); }, 8000);
    const vis = () => { if (!document.hidden) load(); };
    document.addEventListener('visibilitychange', vis);
    return () => { clearInterval(t); document.removeEventListener('visibilitychange', vis); };
  }, [user, load]);

  if (user === null) return <div className="empty container"><h3>Please login to view this order</h3><Link to={'/track?order=' + no} className="link">Ordered as a guest? Track it here</Link></div>;
  if (err) return <div className="empty container"><h3>{err}</h3><Link to="/orders" className="btn pink" style={{ display: 'inline-flex' }}>My orders</Link></div>;
  if (!o) return <Spinner />;

  const cancelled = ['cancelled', 'rto', 'returned'].includes(o.status);
  const idx = STEPS.findIndex(s => s[0] === o.status);
  const reached = new Set((o.events || []).map(e => e.status));
  const trail = cancelled ? STEPS.filter(([k]) => reached.has(k)) : []; // the stages this order really went through before it was cancelled
  const cancel = async () => {
    if (!window.confirm(o.payment_method === 'cod' ? 'Cancel this order?' : 'Cancel this order? Your payment will be refunded to the original payment method.')) return;
    try { await api(`/orders/${no}/cancel`, { method: 'POST' }); toast(o.payment_method === 'cod' ? 'Order cancelled.' : 'Order cancelled. Refund initiated.'); etag.current = null; load(); } catch (e) { toast(e.message, 'err'); }
  };

  return (
    <div className="container page-narrow" style={{ maxWidth: 1000 }}>
      <div className="row-head"><h1 style={{ margin: 0 }}>Order #{o.order_no}</h1><span className="live">LIVE</span></div>
      <p className="muted">Placed on {fmtDate(o.placed_at || o.created_at, true)} · <span className={'status-pill st-' + o.status}>{STATUS_LABEL[o.status]}</span></p>
      {o.status === 'pending_payment' && <div className="panel" style={{ background: '#fffbe6' }}>We are waiting for your payment confirmation. If money was deducted, this page will update automatically - or it will be refunded within 5-7 days. Please do not pay again.</div>}
      {!cancelled && o.status !== 'pending_payment' && <div className="progress">{STEPS.map(([k, l], i) => <div key={k} className={'p' + (i <= idx ? ' on' : '')}>{l}</div>)}</div>}
      {cancelled && <div className="progress">{[...(trail.length ? trail : [['placed', 'Order placed']]).map(([k, l]) => [k, l, 'on']), [o.status, o.status === 'rto' ? 'Returning to seller' : STATUS_LABEL[o.status], 'bad']].map(([k, l, c]) => <div key={k} className={'p ' + c}>{c === 'bad' ? '✕ ' : ''}{l}</div>)}</div>}
      {o.delivered_at && o.status === 'delivered' && <div className="panel" style={{ background: '#f0fbf7' }}>
        Delivered on <b>{fmtDate(o.delivered_at, true)}</b>.{' '}
        {o.return_window.open
          ? <>You can return items within <b>{o.return_window.days} days</b> of delivery - <b>{Math.max(1, Math.ceil(o.return_window.seconds_left / 86400))} day(s) left</b> (until {fmtDate(o.return_window.deadline)}).</>
          : <>The {o.return_window.days}-day return window closed on {fmtDate(o.return_window.deadline)}.</>}
        {o.can_return && <div style={{ marginTop: 10 }}><button className="btn pink" style={{ flex: 'none', height: 40 }} onClick={() => setReturning(true)}>Return items</button></div>}
      </div>}
      {o.returns?.map(r => <ReturnCard key={r.id} r={r} onChange={() => { etag.current = null; load(); }} />)}
      {cancelled && <div className="panel" style={{ background: '#fff5f5' }}><b>{STATUS_LABEL[o.status]}.</b> {o.payment_status === 'refunded' || o.payment_status === 'refund_pending' ? 'Your refund will reach your account in 5-7 working days.' : ''}</div>}

      <div className="two" style={{ marginTop: 18 }}>
        <div className="card">
          <h3>Tracking</h3>
          {o.shipment && <p style={{ marginBottom: 12 }}>Shipped with <b>{o.shipment.courier}</b> · AWB <b>{o.shipment.waybill}</b> · <a className="link" href={o.shipment.track_url} target="_blank" rel="noreferrer">Track on Delhivery ›</a></p>}
          <div className="track">{[...o.events].filter(e => !(e.status === 'pending_payment' && o.status !== 'pending_payment')).reverse().map((e, i) => (
            <div key={i} className={'track-step done' + (i === 0 ? ' latest' : '')}><div className="bold">{e.message}</div><div className="muted small">{fmtDate(e.occurred_at, true)}{e.location ? ' · ' + e.location : ''}</div></div>
          ))}</div>
        </div>
        <div>
          <div className="card"><h3>Delivery address</h3><div className="bold">{o.address.name}</div><div>{o.address.line1}{o.address.line2 ? ', ' + o.address.line2 : ''}</div><div>{o.address.city}, {o.address.state} - {o.address.pincode}</div><div className="muted">Mobile: {o.address.phone}</div></div>
          <div className="card"><h3>Payment summary</h3>
            <div className="price-row"><span>Subtotal</span><span>{inr(o.subtotal)}</span></div>
            {o.discount > 0 && <div className="price-row"><span>Discount {o.coupon_code && `(${o.coupon_code})`}</span><span className="green">-{inr(o.discount)}</span></div>}
            <div className="price-row"><span>Delivery</span><span>{o.shipping_fee ? inr(o.shipping_fee) : 'FREE'}</span></div>
            {o.cod_fee > 0 && <div className="price-row"><span>Cash on Delivery fee</span><span>{inr(o.cod_fee)}</span></div>}
            {o.wallet_used > 0 && <div className="price-row"><span>Order total</span><span>{inr(o.total)}</span></div>}
            {o.wallet_used > 0 && <div className="price-row"><span>Paid from AASMA wallet</span><span className="green">-{inr(o.wallet_used)}</span></div>}
            <div className="price-row total"><span>{o.payment_method === 'cod' && o.wallet_used < o.total ? (o.payment_status === 'cod_collected' ? 'Paid on delivery' : 'Amount to pay on delivery') : o.wallet_used >= o.total ? 'Total paid (from wallet)' : 'Total paid'}</span><span>{inr(o.wallet_used >= o.total ? o.total : o.total - (o.wallet_used || 0))}</span></div>
          </div>
        </div>
      </div>
      <div className="card"><h3>Items</h3>{o.items.map((i, k) => (
        <div className="oline" key={k} style={{ marginBottom: 12 }}>{i.slug ? <Link to={`/p/${i.slug}`}><img src={i.image} alt="" /></Link> : <img src={i.image} alt="" />}
          <div style={{ flex: 1 }}><div className="bold">{i.brand}</div><div className="muted">{i.title}</div><div className="small">Size {i.size} · Qty {i.qty}</div><b>{inr(i.price * i.qty)}</b></div>
          {o.reviewable && i.slug && !o.reviewed_product_ids.includes(i.product_id) && <button className="btn ghost" style={{ height: 38, flex: 'none' }} onClick={() => setReview(i)}>★ Rate & review</button>}
        </div>
      ))}</div>
      {o.can_cancel && <button className="btn ghost" style={{ flex: 'none', color: '#d32f2f' }} onClick={cancel}>Cancel order</button>}
      {review && <ReviewModal item={review} onClose={() => setReview(null)} onDone={() => { setReview(null); etag.current = null; load(); }} />}
      {returning && <ReturnModal order={o} onClose={() => setReturning(false)} onDone={() => { setReturning(false); etag.current = null; load(); }} />}
    </div>
  );
}

const RETURN_STEPS = [['requested', 'Requested'], ['pickup_scheduled', 'Pickup scheduled'], ['picked_up', 'Picked up'], ['in_transit', 'On its way'], ['received', 'Received'], ['refunded', 'Refunded']];

function ReturnCard({ r, onChange }) {
  const { toast } = useApp();
  const idx = RETURN_STEPS.findIndex(s => s[0] === r.status);
  const cancel = async () => {
    if (!window.confirm('Cancel this return request?')) return;
    try { await api(`/returns/${r.id}/cancel`, { method: 'POST' }); toast('Return cancelled'); onChange(); } catch (e) { toast(e.message, 'err'); }
  };
  const dead = r.status === 'cancelled';
  return (
    <div className="card" style={{ marginTop: 14 }}>
      <div className="row-head"><h3 style={{ margin: 0 }}>Return #{r.id}</h3><span className={'status-pill st-' + (dead ? 'cancelled' : r.status === 'refunded' ? 'delivered' : 'shipped')}>{RETURN_LABEL[r.status]}</span></div>
      <p className="muted small" style={{ margin: '6px 0' }}>{r.items.map(i => `${i.title} (${i.size}) × ${i.qty}`).join(', ')} · {r.reason}</p>
      {!dead && r.status !== 'failed' && <div className="progress">{RETURN_STEPS.map(([k, l], i) => <div key={k} className={'p' + (i <= idx ? ' on' : '')}>{l}</div>)}</div>}
      <p className="small">Pickup from: {r.pickup.line1}{r.pickup.line2 ? ', ' + r.pickup.line2 : ''}, {r.pickup.city} - {r.pickup.pincode}</p>
      {r.status === 'failed' && <p className="small">We could not book the pickup automatically. Our team has been notified and will arrange it and contact you.</p>}
      {r.waybill && <p className="small">Delhivery AWB <b>{r.waybill}</b> · <a className="link" href={r.track_url} target="_blank" rel="noreferrer">Track pickup ›</a></p>}
      {r.status === 'pickup_scheduled' && <p className="small muted">Please pack the item(s) with original tags. The courier will collect them from the address above and bring them back to AASMA.</p>}
      <p className="small muted">Refund to: <b>{r.resolution === 'upi' ? 'UPI ' + r.upi_id : 'AASMA wallet'}</b></p>
      {r.status === 'received' && <p className="small">We have your item(s). Your refund will be processed after a quick quality check.</p>}
      {r.status === 'refunded' && <p className="small green">{r.resolution === 'upi' ? `${inr(r.refund_amount)} sent to your UPI ID.` : `${inr(r.refund_amount)} added to your AASMA wallet.`}</p>}
      {r.can_cancel && <button className="btn ghost" style={{ flex: 'none', height: 36, color: '#d32f2f', marginTop: 6 }} onClick={cancel}>Cancel return</button>}
    </div>
  );
}

function ReturnModal({ order, onClose, onDone }) {
  const { toast } = useApp();
  const [qty, setQty] = useState({}); // order_item_id -> qty to return
  const [reason, setReason] = useState(''); const [comment, setComment] = useState('');
  const [resolution, setResolution] = useState('wallet'); const [upi, setUpi] = useState('');
  const [addrs, setAddrs] = useState([]); const [addr, setAddr] = useState(''); const [busy, setBusy] = useState(false);
  useEffect(() => { api('/addresses').then(r => setAddrs(r.items || [])).catch(() => {}); }, []);
  const picked = Object.entries(qty).filter(([, q]) => q > 0);
  const submit = async () => {
    if (!picked.length) { toast('Select at least one item', 'err'); return; }
    if (!reason) { toast('Please choose a reason', 'err'); return; }
    if (resolution === 'upi' && !/^[A-Za-z0-9._-]{2,64}@[A-Za-z][A-Za-z0-9]{1,30}$/.test(upi.trim())) { toast('Enter a valid UPI ID, e.g. name@okaxis', 'err'); return; }
    setBusy(true);
    try {
      await api(`/orders/${order.order_no}/return`, { method: 'POST', body: { items: picked.map(([id, q]) => ({ order_item_id: Number(id), qty: q })), reason, comment, resolution, upi_id: resolution === 'upi' ? upi.trim() : undefined, address_id: addr ? Number(addr) : undefined } });
      toast('Return requested. Delhivery will collect the item(s) from you.'); onDone();
    } catch (e) { toast(e.message, 'err'); } finally { setBusy(false); }
  };
  return (
    <Modal onClose={onClose}><div style={{ padding: 28, width: 480, maxWidth: '100%', maxHeight: '85vh', overflowY: 'auto' }}>
      <h3 style={{ marginBottom: 12 }}>Return items</h3>
      {order.returnable_items.map(i => (
        <div className="oline" key={i.id} style={{ marginBottom: 10, alignItems: 'center' }}>
          <input type="checkbox" checked={(qty[i.id] || 0) > 0} onChange={e => setQty({ ...qty, [i.id]: e.target.checked ? 1 : 0 })} style={{ marginRight: 8 }} />
          <img src={i.image} alt="" style={{ width: 48 }} />
          <div style={{ flex: 1 }}><div className="bold small">{i.title}</div><div className="small muted">Size {i.size} · {inr(i.price)}</div></div>
          {(qty[i.id] || 0) > 0 && i.qty_left > 1 && <select className="input" style={{ width: 70 }} value={qty[i.id]} onChange={e => setQty({ ...qty, [i.id]: Number(e.target.value) })}>{Array.from({ length: i.qty_left }, (_, k) => <option key={k + 1} value={k + 1}>{k + 1}</option>)}</select>}
        </div>
      ))}
      <div className="field"><select className="input" value={reason} onChange={e => setReason(e.target.value)}><option value="">Reason for return…</option>{RETURN_REASONS.map(r => <option key={r}>{r}</option>)}</select></div>
      <div className="field"><textarea className="input" rows={3} maxLength={500} placeholder="Anything else we should know? (optional)" value={comment} onChange={e => setComment(e.target.value)} /></div>
      <div className="field"><label className="small muted">How would you like your refund?</label>
        <label className={'addr' + (resolution === 'wallet' ? ' sel-a' : '')} style={{ marginBottom: 8 }}><input type="radio" name="res" checked={resolution === 'wallet'} onChange={() => setResolution('wallet')} />
          <div><div className="bold">AASMA wallet credit</div><div className="muted small">Added to your wallet as soon as we receive the item. Use it on your next order.</div></div></label>
        <label className={'addr' + (resolution === 'upi' ? ' sel-a' : '')} style={{ marginBottom: 8 }}><input type="radio" name="res" checked={resolution === 'upi'} onChange={() => setResolution('upi')} />
          <div style={{ flex: 1 }}><div className="bold">Refund to my UPI ID</div><div className="muted small">We send the money to your UPI after the item is received and checked.</div>
            {resolution === 'upi' && <input className="input" style={{ marginTop: 8 }} placeholder="yourname@okaxis" value={upi} onChange={e => setUpi(e.target.value)} maxLength={80} />}</div></label>
      </div>
      <div className="field"><label className="small muted">Pickup address</label>
        <select className="input" value={addr} onChange={e => setAddr(e.target.value)}>
          <option value="">Same as delivery address ({order.address.line1}, {order.address.city})</option>
          {addrs.map(a => <option key={a.id} value={a.id}>{a.name}, {a.line1}, {a.city} - {a.pincode}</option>)}
        </select></div>
      <p className="small muted">Delhivery will collect from this address and deliver the parcel back to AASMA. Your refund is processed after we receive and check the item(s).</p>
      <button className="btn pink block" disabled={busy} onClick={submit}>{busy ? 'Requesting…' : 'Request return'}</button>
    </div></Modal>
  );
}

function ReviewModal({ item, onClose, onDone }) {
  const { toast } = useApp();
  const [r, setR] = useState(5); const [title, setTitle] = useState(''); const [body, setBody] = useState(''); const [busy, setBusy] = useState(false);
  const submit = async () => {
    setBusy(true);
    try { const res = await api(`/products/${item.product_id}/reviews`, { method: 'POST', body: { rating: r, title, body } }); toast(res.status === 'approved' ? 'Thanks for your review!' : 'Thanks! Your review will appear after moderation.'); onDone(); }
    catch (e) { toast(e.message, 'err'); } finally { setBusy(false); }
  };
  return (
    <Modal onClose={onClose}><div style={{ padding: 28, width: 420, maxWidth: '100%' }}>
      <h3 style={{ marginBottom: 6 }}>Rate this product</h3><p className="muted" style={{ marginBottom: 12 }}>{item.title}</p>
      <div style={{ fontSize: 32, marginBottom: 10 }}>{[1, 2, 3, 4, 5].map(n => <button key={n} onClick={() => setR(n)} style={{ color: n <= r ? '#14958f' : '#d4d5d9', fontSize: 32 }} aria-label={n + ' stars'}>★</button>)}</div>
      <div className="field"><input className="input" placeholder="Headline" value={title} onChange={e => setTitle(e.target.value)} maxLength={120} /></div>
      <div className="field"><textarea className="input" rows={4} placeholder="Tell others about fit, fabric and quality" value={body} onChange={e => setBody(e.target.value)} maxLength={2000} /></div>
      <button className="btn pink block" disabled={busy} onClick={submit}>{busy ? 'Submitting…' : 'Submit review'}</button>
    </div></Modal>
  );
}

export function OrderSuccess() {
  const { no } = useParams();
  const { user } = useApp(); const guest = user?.is_guest;
  const [sp] = useSearchParams(); const isCod = sp.get('cod') === '1';
  usePageTitle('Order placed');
  const pieces = useMemo(() => {
    const colors = ['#4f9400', '#8dc63f', '#f5b301', '#ff7a59', '#e8478b', '#2fa3c7', '#ffffff'];
    return Array.from({ length: 56 }, (_, i) => ({
      '--x': (Math.random() * 100).toFixed(1) + '%', '--w': (6 + Math.random() * 6).toFixed(0) + 'px', '--h': (8 + Math.random() * 10).toFixed(0) + 'px',
      '--c': colors[i % colors.length], '--r': Math.random() > .5 ? '50%' : '2px', '--d': (2.4 + Math.random() * 2).toFixed(2) + 's',
      '--t': (0.5 + Math.random() * 0.9).toFixed(2) + 's', '--dx': (Math.random() * 160 - 80).toFixed(0) + 'px', '--rot': (Math.random() * 720 - 360).toFixed(0) + 'deg',
    }));
  }, []);
  const steps = [['✓', 'Confirmed', true], ['📦', 'Packed'], ['🚚', 'Shipped'], ['🏠', 'Delivered']];
  return (
    <div className="success">
      <div className="confetti" aria-hidden="true">{pieces.map((s, i) => <i key={i} style={s} />)}</div>
      <div className="success-card" role="status">
        <div className="tick-wrap"><div className="tick"><svg viewBox="0 0 24 24" fill="none" stroke="#fff" strokeWidth="2.6" strokeLinecap="round" strokeLinejoin="round"><path d="M5.5 12.8l4.4 4.4L18.8 7.6" /></svg></div></div>
        <h1>Thank you! Your order is placed</h1>
        <p className="lead">{isCod ? 'Please keep the amount ready - you will pay in cash or UPI when it is delivered. ' : 'Payment received. '}{guest && isCod ? 'Our team may call you to confirm before we ship it. ' : ''}{user?.contact_email ? "We've emailed you the details and will notify you at every step until it reaches you." : 'Please save your order number. You can track it any time with your mobile number.'}</p>
        <div className="order-chip">ORDER #{no}</div>
        <div className="s-steps" aria-label="What happens next">{steps.map(([ic, label, on]) => <div key={label} className={'s-step' + (on ? ' on' : '')}><i>{ic}</i>{label}</div>)}</div>
        <div className="s-actions"><Link to={'/orders/' + no} className="btn pink">Track order</Link><Link to="/" className="btn ghost">Continue shopping</Link></div>
      </div>
    </div>
  );
}
