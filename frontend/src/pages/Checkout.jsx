import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api, inr, uuid } from '../api.js';
import { useApp } from '../store.jsx';
import { trackCheckout, trackPurchase } from '../tracking.js';
import { Spinner, usePageTitle } from '../components/Common.jsx';
import { usePricing } from './Bag.jsx';
import AddressForm from '../components/AddressForm.jsx';

function loadRazorpay() {
  return new Promise((resolve, reject) => {
    if (window.Razorpay) return resolve();
    const s = document.createElement('script'); s.src = 'https://checkout.razorpay.com/v1/checkout.js';
    s.onload = resolve; s.onerror = () => reject(new Error('Could not load payment gateway. Check your connection.'));
    document.body.appendChild(s);
  });
}

export default function Checkout() {
  usePageTitle('Checkout');
  const nav = useNavigate();
  const { user, onLoggedIn, bag, clearBag, toast, cfg } = useApp();
  const { data, loading, coupon, refresh } = usePricing();
  const [addrs, setAddrs] = useState(null);
  const [sel, setSel] = useState(null);
  const [adding, setAdding] = useState(false);
  const [paying, setPaying] = useState(false);
  const [msg, setMsg] = useState('');
  const [method, setMethod] = useState('online'); // 'online' | 'cod'
  const [walletBal, setWalletBal] = useState(0);
  const [useWallet, setUseWallet] = useState(false);
  // One idempotency key per (cart, address, coupon). Re-clicking "Pay" can NEVER create a second order/charge.
  const idem = useRef({ sig: '', key: '' });
  const busy = useRef(false);

  const loadAddrs = useCallback(async () => {
    const r = await api('/addresses'); setAddrs(r.items);
    if (!r.items.length) setAdding(true); // first order: open the form straight away
    setSel(s => s && r.items.some(a => a.id === s) ? s : (r.items.find(a => a.is_default) || r.items[0])?.id || null);
  }, []);
  useEffect(() => { if (user) { loadAddrs().catch(() => setAddrs([])); api('/wallet').then(w => setWalletBal(w.balance)).catch(() => {}); } }, [user]); // eslint-disable-line

  const counted = useRef(false);
  useEffect(() => { if (cfg && data?.lines?.length && !counted.current) { counted.current = true; trackCheckout(data.lines.map(l => ({ ...l, id: l.product_id })), data.total); } }, [cfg, data]);

  if (user === undefined || loading || (user && addrs === null)) return <Spinner />;
  if (!bag.length || !data.lines.length) return <div className="empty container"><h3>Your bag is empty</h3><Link to="/" className="btn pink" style={{ display: 'inline-flex' }}>Continue shopping</Link></div>;
  const bad = data.issues.length > 0 || data.lines.some(l => !l.available);
  const cod = data.cod || { enabled: false, fee: 0, max: 0 };
  const codOk = cod.enabled && data.total + cod.fee <= cod.max;
  const effMethod = method === 'cod' && codOk ? 'cod' : 'online';
  const wFull = useWallet && walletBal >= data.total && data.total >= 100; // wallet alone pays for the whole order
  const grand0 = wFull ? data.total : data.total + (effMethod === 'cod' ? cod.fee : 0);
  const wUsed = useWallet ? Math.min(walletBal, grand0) : 0;
  const grand = grand0 - wUsed; // what is still to be paid (online / on delivery)
  const payMode = wFull ? 'wallet' : effMethod;

  const bought = (orderNo) => trackPurchase(orderNo, data.lines.map(l => ({ ...l, id: l.product_id })), grand0);
  const pay = async () => {
    if (busy.current) return; // hard guard against double click
    if (!sel) return toast('Please select a delivery address', 'err');
    busy.current = true; setPaying(true); setMsg('Preparing secure payment…');
    try {
      if (payMode !== 'wallet' && payMode !== 'cod') await loadRazorpay();
      const sig = JSON.stringify([bag, sel, coupon, effMethod, useWallet]);
      if (idem.current.sig !== sig) idem.current = { sig, key: uuid() };
      const o = await api('/checkout/create', { method: 'POST', body: { items: bag, coupon, address_id: sel, idempotency_key: idem.current.key, payment_method: effMethod, use_wallet: useWallet } });
      if (o.cod) { bought(o.order_no); clearBag(); nav('/order-success/' + o.order_no + '?cod=1', { replace: true }); return; }
      if (o.already_paid) { bought(o.order_no); clearBag(); nav('/order-success/' + o.order_no, { replace: true }); return; }

      await new Promise((resolve) => {
        const rz = new window.Razorpay({
          key: o.key_id, amount: o.amount, currency: o.currency, order_id: o.rzp_order_id, name: 'AASMA', description: 'Order ' + o.order_no,
          image: window.location.origin + '/img/logo/aasma-logo.png', prefill: { name: o.prefill.name, contact: o.prefill.contact, email: user.contact_email || undefined },
          theme: { color: '#4f9400' }, retry: { enabled: true, max_count: 3 }, timeout: 900,
          modal: { escape: false, confirm_close: true, ondismiss: () => { setMsg(''); resolve(); } },
          handler: async (resp) => {
            setMsg('Confirming your payment… please do not close or refresh this page');
            try {
              const v = await verifyWithRetry(o.order_no, resp);
              bought(v.order_no); clearBag(); nav('/order-success/' + v.order_no, { replace: true });
            } catch (e) {
              // Money may have been taken: never let the user pay again blindly. Send them to the order page, which polls.
              toast(e.message, 'err'); nav('/orders/' + o.order_no, { replace: true });
            }
            resolve();
          },
        });
        rz.on('payment.failed', (r) => { toast(r.error?.description || 'Payment failed. You can retry.', 'err'); });
        rz.open();
      });
    } catch (e) {
      if (e.status === 409 && e.data?.issues) { toast(e.message, 'err'); refresh(); } else toast(e.message, 'err');
    } finally { busy.current = false; setPaying(false); }
  };

  async function verifyWithRetry(orderNo, resp) {
    let last;
    for (let i = 0; i < 4; i++) {
      try { return await api('/checkout/verify', { method: 'POST', body: { order_no: orderNo, razorpay_order_id: resp.razorpay_order_id, razorpay_payment_id: resp.razorpay_payment_id, razorpay_signature: resp.razorpay_signature } }); }
      catch (e) { last = e; if (e.status && e.status < 500 && e.status !== 0) throw e; await new Promise(r => setTimeout(r, 1500 * (i + 1))); }
    }
    throw last;
  }

  return (
    <div className="container">
      <div className="stepper"><Link to="/bag" className="on">Bag</Link><i /><span className="on">Address & Payment</span><i /><span>Done</span></div>
      <div className="bag">
        <div>
          {!user && <div className="panel">
            <div className="row-head"><h3 style={{ textTransform: 'uppercase', fontSize: 15 }}>Delivery Details</h3><Link className="link" to="/login?next=/checkout">Have an account? LOGIN</Link></div>
            <AddressForm guest onDone={(id, u) => { setSel(id); onLoggedIn(u); }} />
          </div>}
          {user && <><div className="row-head"><h3 style={{ textTransform: 'uppercase', fontSize: 15 }}>Select Delivery Address</h3>{!adding && <button className="link" onClick={() => setAdding(true)}>+ ADD NEW ADDRESS</button>}</div>
          {adding && <div className="panel"><AddressForm onDone={async (id) => { setAdding(false); await loadAddrs(); if (id) setSel(id); }} onCancel={() => setAdding(false)} /></div>}
          {(addrs || []).map(a => (
            <label key={a.id} className={'addr' + (sel === a.id ? ' sel-a' : '')}>
              <input type="radio" name="addr" checked={sel === a.id} onChange={() => setSel(a.id)} />
              <div><div className="bold">{a.name}<span className="tag">{a.type}</span></div>
                <div>{a.line1}{a.line2 ? ', ' + a.line2 : ''}</div><div>{a.city}, {a.state} - {a.pincode}</div><div className="muted">Mobile: {a.phone}</div></div>
            </label>
          ))}
          {!addrs?.length && !adding && <div className="panel muted">No saved address yet. Add one to continue.</div>}</>}
          {walletBal > 0 && <div className="panel" style={{ marginTop: 18, background: '#f0fbf7' }}>
            <label style={{ display: 'flex', gap: 10, alignItems: 'center', cursor: 'pointer' }}>
              <input type="checkbox" checked={useWallet} onChange={e => setUseWallet(e.target.checked)} />
              <div><div className="bold">Use AASMA wallet balance ({inr(walletBal)})</div><div className="muted small">{useWallet ? (wFull ? 'Your wallet pays for the whole order.' : `${inr(wUsed)} will be used; pay the rest below.`) : 'Store credit from your returns. Apply it to this order.'}</div></div>
            </label></div>}
          <div className="panel" style={{ marginTop: walletBal > 0 ? 0 : 18, ...(wFull || !user ? { display: 'none' } : {}) }}>
            <h5>Payment method</h5>
            <label className={'addr' + (effMethod === 'online' ? ' sel-a' : '')} style={{ marginBottom: 10 }}>
              <input type="radio" name="pm" checked={effMethod === 'online'} onChange={() => setMethod('online')} />
              <div><div className="bold">Pay online</div><div className="muted small">UPI, cards, netbanking, wallets - secured by Razorpay</div></div>
            </label>
            <label className={'addr' + (effMethod === 'cod' ? ' sel-a' : '')} style={{ marginBottom: 0, opacity: codOk ? 1 : .55, cursor: codOk ? 'pointer' : 'not-allowed' }}>
              <input type="radio" name="pm" disabled={!codOk} checked={effMethod === 'cod'} onChange={() => setMethod('cod')} />
              <div><div className="bold">Cash on Delivery{cod.fee > 0 ? ` (+${inr(cod.fee)} fee)` : ''}</div>
                <div className="muted small">{!cod.enabled ? 'Not available right now' : codOk ? 'Pay in cash or UPI to the delivery partner when your order arrives' : `Available only for orders up to ${inr(cod.max)}`}</div></div>
            </label>
          </div>
          <div className="panel">
            <h5>Items ({data.lines.length})</h5>
            {data.lines.map(l => <div key={l.variant_id} className="oline" style={{ marginBottom: 10 }}><img src={l.image} alt="" /><div><div className="bold">{l.brand}</div><div className="muted">{l.title}</div><div className="small">Size {l.size}{l.sleeve ? ' · ' + l.sleeve : ''} · Qty {l.qty}</div><b>{inr(l.price * l.qty)}</b></div></div>)}
          </div>
        </div>
        <aside>
          <div className="panel"><h5>Price Details</h5>
            <div className="price-row"><span>Total MRP</span><span>{inr(data.mrp_total)}</span></div>
            {data.mrp_total > data.subtotal && <div className="price-row"><span>Discount on MRP</span><span className="green">-{inr(data.mrp_total - data.subtotal)}</span></div>}
            {data.discount > 0 && <div className="price-row"><span>Coupon ({data.coupon?.code})</span><span className="green">-{inr(data.discount)}</span></div>}
            <div className="price-row"><span>Delivery Fee</span>{data.shipping_fee ? <span>{inr(data.shipping_fee)}</span> : <span className="green">FREE</span>}</div>
            {payMode === 'cod' && cod.fee > 0 && <div className="price-row"><span>Cash on Delivery fee</span><span>{inr(cod.fee)}</span></div>}
            {wUsed > 0 && <div className="price-row"><span>AASMA wallet</span><span className="green">-{inr(wUsed)}</span></div>}
            <div className="price-row total"><span>{payMode === 'cod' ? 'Amount to pay on delivery' : payMode === 'wallet' ? 'Paid from wallet' : 'Total Amount'}</span><span>{inr(payMode === 'wallet' ? wUsed : grand)}</span></div>
          </div>
          {bad && <div className="err-text bold" style={{ marginBottom: 10 }}>Some items need attention. <Link to="/bag" className="link">Review bag</Link></div>}
          {user && <button className="btn pink block" disabled={paying || bad || !sel} onClick={pay}>{paying ? 'Please wait…' : payMode === 'wallet' ? 'Place order (pay with wallet)' : payMode === 'cod' ? 'Place order (Cash on Delivery)' : `Pay ${inr(grand)}`}</button>}
          {!user && <p className="muted small center">Fill in your delivery details to choose Cash on Delivery or online payment. No login or OTP needed.</p>}
          {msg && <p className="center bold" style={{ marginTop: 10 }}>{msg}</p>}
          <p className="muted small center" style={{ marginTop: 12 }}>🔒 Payments are secured by Razorpay. Do not refresh or press back while paying - if money is deducted we will confirm or refund it automatically.</p>
        </aside>
      </div>
    </div>
  );
}
