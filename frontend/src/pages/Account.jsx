import { useEffect, useState } from 'react';
import { Link, Navigate } from 'react-router-dom';
import { api, inr } from '../api.js';
import { useApp } from '../store.jsx';
import { ProductCard, ProductSkeletons, Spinner, usePageTitle } from '../components/Common.jsx';
import AddressForm from '../components/AddressForm.jsx';
import { useGuard } from './Orders.jsx';

export function Wishlist() {
  usePageTitle('Wishlist');
  const user = useGuard(); const { wish } = useApp();
  const [items, setItems] = useState(null);
  useEffect(() => { if (user) api('/wishlist').then(r => setItems(r.items)).catch(() => setItems([])); }, [user]);
  if (user === null) return <div className="empty container"><h3>Please login to see your wishlist</h3></div>;
  if (!items) return <div className="container"><ProductSkeletons n={4} /></div>;
  const shown = items.filter(p => wish.has(p.id));
  return (
    <div className="container" style={{ padding: '24px 40px' }}>
      <h2 style={{ marginBottom: 18 }}>My Wishlist <span className="muted" style={{ fontWeight: 400, fontSize: 16 }}>{shown.length} items</span></h2>
      {shown.length ? <div className="grid">{shown.map(p => <ProductCard key={p.id} p={p} />)}</div> : <div className="empty"><h3>YOUR WISHLIST IS EMPTY</h3><p className="muted">Add items that you like to your wishlist and review them anytime.</p><Link to="/" className="btn pink" style={{ display: 'inline-flex' }}>Continue shopping</Link></div>}
    </div>
  );
}

export function Account() {
  usePageTitle('My Profile');
  const user = useGuard(); const { setUser, toast } = useApp();
  const [f, setF] = useState({ name: '', gender: '', phone: '' });
  const [editing, setEditing] = useState(false);
  const [addrs, setAddrs] = useState(null); const [edit, setEdit] = useState(null);
  const [loy, setLoy] = useState(null);
  const [wal, setWal] = useState(null);
  useEffect(() => { if (user) { setF({ name: user.name || '', gender: user.gender || '', phone: user.phone || '' }); loadA(); api('/loyalty').then(setLoy).catch(() => setLoy({ balance: 0, history: [] })); api('/wallet').then(setWal).catch(() => setWal({ balance: 0, history: [] })); } }, [user?.id]); // eslint-disable-line
  const loadA = () => api('/addresses').then(r => setAddrs(r.items)).catch(() => setAddrs([]));
  if (user === null) return <div className="empty container"><h3>Please login</h3></div>;
  if (user?.is_guest) return <Navigate to="/login?next=/account&mode=signup" replace />; // guests have no profile yet; signing in keeps their orders
  if (!user || !addrs) return <Spinner />;

  const saveProfile = async (e) => {
    e.preventDefault();
    if (f.name.trim().length < 2) return toast('Enter your full name', 'err');
    try { const r = await api('/auth/profile', { method: 'PUT', body: { name: f.name.trim(), gender: f.gender || null, phone: f.phone } }); setUser(r.user); setEditing(false); toast('Profile updated'); } catch (ex) { toast(ex.message, 'err'); }
  };
  const del = async (id) => { if (!window.confirm('Delete this address?')) return; await api('/addresses/' + id, { method: 'DELETE' }); loadA(); };
  const Row = ({ k, v }) => <div className="prow"><span className="muted">{k}</span><b>{v || '—'}</b></div>;

  return (
    <div className="container"><div className="acct">
      <nav className="acct-nav"><Link to="/orders">Orders</Link><Link to="/wishlist">Wishlist</Link><a className="active">Profile & Addresses</a></nav>
      <div>
        <div className="loyal" style={{ background: 'linear-gradient(135deg,#14958f,#0b6b67)' }}>
          <div><div className="small" style={{ opacity: .85, letterSpacing: '.1em' }}>AASMA WALLET</div><div className="loyal-pts">{inr(wal ? wal.balance : 0)}</div></div>
          <div className="small" style={{ maxWidth: 300, opacity: .9 }}>Store credit from your returns. Choose "Use wallet balance" at checkout to spend it on your next order.</div>
        </div>
        {wal?.history.length > 0 && <div className="card"><h3>Wallet history</h3><table className="t"><tbody>{wal.history.map((h, i) => <tr key={i}><td>{h.reason}</td><td className="muted small">{new Date(h.created_at.replace(' ', 'T') + 'Z').toLocaleDateString('en-IN')}</td><td style={{ textAlign: 'right' }}><b className={h.amount > 0 ? 'green' : ''} style={h.amount < 0 ? { color: 'var(--red)' } : undefined}>{h.amount > 0 ? '+' : '-'}{inr(Math.abs(h.amount))}</b></td></tr>)}</tbody></table></div>}
        <div className="loyal">
          <div><div className="small" style={{ opacity: .85, letterSpacing: '.1em' }}>AASMA LOYALTY POINTS</div><div className="loyal-pts">{loy ? loy.balance : user.loyalty_points || 0}</div></div>
          <div className="small" style={{ maxWidth: 300, opacity: .9 }}>Points are credited to your account by AASMA as rewards. Your latest activity is listed below.</div>
        </div>
        {loy?.history.length > 0 && <div className="card"><h3>Points history</h3><table className="t"><tbody>{loy.history.map((h, i) => <tr key={i}><td>{h.reason}</td><td className="muted small">{new Date(h.created_at.replace(' ', 'T') + 'Z').toLocaleDateString('en-IN')}</td><td style={{ textAlign: 'right' }}><b className={h.points > 0 ? 'green' : ''} style={h.points < 0 ? { color: 'var(--red)' } : undefined}>{h.points > 0 ? '+' : ''}{h.points}</b></td></tr>)}</tbody></table></div>}

        <div className="card">
          <div className="row-head"><h3 style={{ margin: 0 }}>Profile Details</h3>{!editing && <button className="link" onClick={() => setEditing(true)}>EDIT</button>}</div>
          {!editing ? <div style={{ maxWidth: 480 }}>
            <Row k="Full name" v={user.name} />
            <Row k="Email" v={user.email && <>{user.email} {user.email_verified && <span className="green small">✓ verified</span>}</>} />
            <Row k="Mobile" v={user.phone && <>{user.phone} {!user.phone_verified && <span className="muted small">(not verified)</span>}</>} />
            <Row k="Gender" v={user.gender && user.gender[0].toUpperCase() + user.gender.slice(1)} />
          </div> : (
            <form onSubmit={saveProfile} style={{ maxWidth: 420 }}>
              <div className="field"><label>Full name</label><input className="input" value={f.name} onChange={e => setF({ ...f, name: e.target.value })} required maxLength={120} /></div>
              <div className="field"><label>Email {user.email_verified && <span className="green">✓ verified</span>}</label><input className="input" value={user.email || ''} disabled /><div className="muted small">Email can't be changed here. Contact support if you need to change it.</div></div>
              <div className="field"><label>Mobile number</label><input className="input" value={f.phone} onChange={e => setF({ ...f, phone: e.target.value.replace(/[^\d+ ]/g, '') })} inputMode="tel" maxLength={14} /></div>
              <div className="field"><label>Gender</label><select className="input" value={f.gender} onChange={e => setF({ ...f, gender: e.target.value })}><option value="">Prefer not to say</option><option value="female">Female</option><option value="male">Male</option><option value="other">Other</option></select></div>
              <div style={{ display: 'flex', gap: 10 }}><button className="btn pink" style={{ height: 44 }}>Save changes</button><button type="button" className="btn ghost" style={{ height: 44, flex: 'none' }} onClick={() => setEditing(false)}>Cancel</button></div>
            </form>)}
        </div>

        <div className="card"><div className="row-head"><h3 style={{ margin: 0 }}>Saved Addresses</h3>{!edit && <button className="link" onClick={() => setEdit({})}>+ ADD NEW ADDRESS</button>}</div>
          {edit && <AddressForm initial={edit.id ? edit : undefined} onDone={() => { setEdit(null); loadA(); }} onCancel={() => setEdit(null)} />}
          {!edit && addrs.map(a => <div className="addr" key={a.id} style={{ cursor: 'default' }}><div style={{ flex: 1 }}><div className="bold">{a.name}<span className="tag">{a.type}</span>{a.is_default ? <span className="tag">Default</span> : null}</div><div>{a.line1}{a.line2 ? ', ' + a.line2 : ''}</div><div>{a.city}, {a.state} - {a.pincode}</div><div className="muted">Mobile: {a.phone}</div></div><div><button className="link" onClick={() => setEdit(a)}>EDIT</button> · <button className="link" onClick={() => del(a.id)}>REMOVE</button></div></div>)}
          {!edit && !addrs.length && <p className="muted">No addresses saved yet.</p>}
        </div>
      </div>
    </div></div>
  );
}

const PAGES = {
  contact: ['Contact Us', ['For order, payment or delivery help, email us at the support address shown in your order confirmation, or reach us through the details below.', 'Please include your order number so we can help you faster. We usually respond within 24 hours on working days.']],
  shipping: ['Shipping Policy', ['We ship across India through Delhivery. Orders are packed within 1-2 working days and delivery typically takes 3-7 working days depending on your location.', 'Delivery is free on orders above the free-shipping threshold shown in your bag; a small delivery fee applies otherwise. You can track your order live from the Orders page once it is dispatched.']],
  returns: ['Returns & Refunds', ['If you receive a wrong, damaged or defective item, contact us within 48 hours of delivery with photos and your order number.', 'Approved refunds are sent to your original payment method within 5-7 working days. Orders cancelled before dispatch are refunded automatically.']],
  privacy: ['Privacy Policy', ['We collect your name, contact details, delivery address and order history only to process orders, deliver parcels, send OTPs and provide support.', 'Payments are handled by Razorpay; we never see or store your card or UPI details. We share delivery details only with our courier partner. We do not sell your data.', 'We may use Google Analytics and Meta Pixel to understand which pages and ads bring visitors. They use cookies and receive the pages viewed, products and order values, but not your name, phone number, email or address.']],
  terms: ['Terms of Use', ['By using AASMA you agree to provide accurate information, keep your login OTP confidential and use the site lawfully.', 'Prices, offers and availability may change without notice. Orders are confirmed only after successful payment. Please replace this text with your final legal terms before launch.']],
};
export function StaticPage({ slug }) {
  const [t, paras] = PAGES[slug] || ['Page not found', ['This page does not exist.']];
  usePageTitle(t);
  return <div className="container"><div className="page-narrow"><h1>{t}</h1>{paras.map((p, i) => <p key={i}>{p}</p>)}</div></div>;
}
