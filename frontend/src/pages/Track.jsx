import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../api.js';
import { useApp } from '../store.jsx';
import { usePageTitle } from '../components/Common.jsx';

/** Guests can reopen their order on any device with the order number + delivery mobile number. */
export default function Track() {
  usePageTitle('Track Order');
  const nav = useNavigate(); const [sp] = useSearchParams(); const { setUser } = useApp();
  const [no, setNo] = useState(sp.get('order') || ''); const [phone, setPhone] = useState('');
  const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
  const submit = async (e) => {
    e.preventDefault(); setErr(''); setBusy(true);
    try { const r = await api('/orders/track', { method: 'POST', body: { order_no: no.trim(), phone } }); setUser(r.user); nav('/orders/' + r.order_no); }
    catch (ex) { setErr(ex.message); } finally { setBusy(false); }
  };
  return (
    <div className="container"><div className="page-narrow" style={{ maxWidth: 460 }}>
      <h1>Track Order</h1>
      <p className="muted">Enter the order number and the mobile number used for delivery.</p>
      <form onSubmit={submit} style={{ marginTop: 16 }}>
        <div className="field"><label htmlFor="t-no">Order number</label><input id="t-no" className="input" value={no} onChange={e => setNo(e.target.value.toUpperCase())} maxLength={24} required autoCapitalize="characters" /></div>
        <div className="field"><label htmlFor="t-ph">Mobile number</label><input id="t-ph" className="input" value={phone} onChange={e => setPhone(e.target.value.replace(/[^\d+ ]/g, ''))} inputMode="tel" maxLength={14} required /></div>
        {err && <div className="err-text" role="alert" style={{ marginBottom: 10 }}>{err}</div>}
        <button className="btn pink block" disabled={busy}>{busy ? 'Checking…' : 'Track order'}</button>
      </form>
      <p className="muted small" style={{ marginTop: 14 }}>Have an account? <Link className="link" to="/orders">See all your orders</Link></p>
    </div></div>
  );
}
