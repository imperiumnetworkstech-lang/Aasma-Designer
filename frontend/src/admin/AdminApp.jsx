import { useCallback, useEffect, useState } from 'react';
import { NavLink, Route, Routes, useNavigate } from 'react-router-dom';
import { api, fmtDate, inr } from '../api.js';
import ProductsAdmin from './Products.jsx';
import { OrdersAdmin, OrderAdmin, ReturnsAdmin, BillAdmin } from './Orders.jsx';
import { BannersAdmin, CategoriesAdmin, CouponsAdmin, CustomersAdmin, ReviewsAdmin, SettingsAdmin } from './Others.jsx';

export const AdminCtx = { toast: (m) => alert(m) };

function Login({ onLogin }) {
  const [f, setF] = useState({ email: '', password: '' }); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
  const submit = async (e) => {
    e.preventDefault(); setBusy(true); setErr('');
    try { const r = await api('/admin/login', { method: 'POST', body: f }); onLogin(r.admin); } catch (ex) { setErr(ex.message); } finally { setBusy(false); }
  };
  return (
    <form className="login-adm" onSubmit={submit}>
      <img src="/img/logo/aasma-logo.png" alt="AASMA" style={{ height: 90, margin: '0 auto 10px' }} />
      <h3 style={{ textAlign: 'center', marginBottom: 18 }}>Admin sign in</h3>
      <div className="field"><label>Email</label><input className="input" type="email" value={f.email} onChange={e => setF({ ...f, email: e.target.value })} autoComplete="username" required /></div>
      <div className="field"><label>Password</label><input className="input" type="password" value={f.password} onChange={e => setF({ ...f, password: e.target.value })} autoComplete="current-password" required /></div>
      {err && <div className="err-text" style={{ marginBottom: 10 }}>{err}</div>}
      <button className="btn pink block" disabled={busy}>{busy ? 'Signing in…' : 'Sign in'}</button>
    </form>
  );
}

function Dashboard() {
  const [d, setD] = useState(null);
  const load = useCallback(() => api('/admin/dashboard').then(setD).catch(() => {}), []);
  useEffect(() => { load(); const t = setInterval(() => !document.hidden && load(), 20000); return () => clearInterval(t); }, [load]); // live refresh
  if (!d) return <div className="spinner" />;
  const max = Math.max(1, ...d.series.map(s => s.revenue));
  const S = ({ label, v, sub }) => <div className="stat"><span>{label}</span><b>{v}</b>{sub && <small>{sub}</small>}</div>;
  return (
    <>
      <div className="adm-top"><h1>Dashboard</h1><span className="live">LIVE · refreshes every 20s</span></div>
      <div className="cards">
        <S label="Today" v={inr(d.stats.today.revenue)} sub={`${d.stats.today.orders} orders`} />
        <S label="Last 7 days" v={inr(d.stats.week.revenue)} sub={`${d.stats.week.orders} orders`} />
        <S label="Last 30 days" v={inr(d.stats.month.revenue)} sub={`${d.stats.month.orders} orders`} />
        <S label="All time" v={inr(d.stats.total.revenue)} sub={`${d.stats.total.orders} paid orders`} />
        <S label="Customers" v={d.customers} />
        <S label="Products" v={d.products} />
      </div>
      {(d.shipment_problems > 0 || d.pending_reviews > 0 || d.refund_attention > 0) && (
        <div className="card" style={{ borderLeft: '4px solid var(--brand)' }}><h3>Needs attention</h3>
          {d.shipment_problems > 0 && <p>⚠ {d.shipment_problems} shipment(s) could not be created at Delhivery - open Orders and press "Retry shipment".</p>}
          {d.refund_attention > 0 && <p>⚠ {d.refund_attention} refund(s) pending - will retry automatically; check Razorpay if it persists.</p>}
          {d.pending_reviews > 0 && <p>★ {d.pending_reviews} review(s) waiting for moderation.</p>}
        </div>
      )}
      <div className="two">
        <div className="card"><h3>Revenue - last 14 days</h3>
          <div className="bars-chart">{d.series.map(s => <div key={s.d} style={{ height: (s.revenue / max * 100) + '%' }} data-tip={`${s.d}: ${inr(s.revenue)} (${s.orders})`} />)}{!d.series.length && <span className="muted">No sales yet</span>}</div></div>
        <div className="card"><h3>Orders by status</h3>
          <table className="t"><tbody>{Object.entries(d.by_status).map(([k, v]) => <tr key={k}><td style={{ textTransform: 'capitalize' }}>{k.replace(/_/g, ' ')}</td><td><b>{v}</b></td></tr>)}</tbody></table></div>
      </div>
      <div className="two">
        <div className="card"><h3>Top selling products</h3><table className="t"><tbody>{d.top_products.map((p, i) => <tr key={i}><td>{p.title}</td><td>{p.units} sold</td><td>{inr(p.revenue)}</td></tr>)}{!d.top_products.length && <tr><td className="muted">No data yet</td></tr>}</tbody></table></div>
        <div className="card"><h3>Low stock</h3><table className="t"><tbody>{d.low_stock.map((p, i) => <tr key={i}><td>{p.title}</td><td>Size {p.size}</td><td><b style={{ color: p.stock ? 'var(--accent)' : 'var(--red)' }}>{p.stock} left</b></td></tr>)}{!d.low_stock.length && <tr><td className="muted">All stocked up</td></tr>}</tbody></table></div>
      </div>
    </>
  );
}

const NAV = [['', 'Dashboard'], ['orders', 'Orders'], ['returns', 'Returns'], ['products', 'Products'], ['categories', 'Categories'], ['coupons', 'Coupons & Offers'], ['banners', 'Banners'], ['reviews', 'Reviews'], ['customers', 'Customers'], ['settings', 'Settings']];

export default function AdminApp() {
  const [admin, setAdmin] = useState(undefined);
  const nav = useNavigate();
  useEffect(() => { document.title = 'AASMA Admin'; api('/admin/me').then(r => setAdmin(r.admin)).catch(() => setAdmin(null)); }, []);
  if (admin === undefined) return <div className="spinner" />;
  if (!admin) return <Login onLogin={setAdmin} />;
  const logout = async () => { await api('/admin/logout', { method: 'POST' }); setAdmin(null); nav('/admin'); };
  return (
    <div className="adm">
      <aside className="adm-side">
        <div className="brand">AASMA</div>
        {NAV.map(([to, l]) => <NavLink key={to} to={'/admin' + (to ? '/' + to : '')} end={!to} className={({ isActive }) => isActive ? 'active' : ''}>{l}</NavLink>)}
        <div style={{ padding: '18px 20px', fontSize: 12 }}>{admin.email}<br /><button onClick={logout} style={{ color: '#c6e59a', marginTop: 6, fontWeight: 700 }}>Logout</button><br /><a href="/" target="_blank" rel="noreferrer" style={{ padding: 0, marginTop: 8, color: '#fff' }}>View store ↗</a></div>
      </aside>
      <main className="adm-main">
        <Routes>
          <Route index element={<Dashboard />} />
          <Route path="orders" element={<OrdersAdmin />} />
          <Route path="orders/:no" element={<OrderAdmin />} />
          <Route path="orders/:no/bill" element={<BillAdmin />} />
          <Route path="returns" element={<ReturnsAdmin />} />
          <Route path="products/*" element={<ProductsAdmin />} />
          <Route path="categories" element={<CategoriesAdmin />} />
          <Route path="coupons" element={<CouponsAdmin />} />
          <Route path="banners" element={<BannersAdmin />} />
          <Route path="reviews" element={<ReviewsAdmin />} />
          <Route path="customers" element={<CustomersAdmin />} />
          <Route path="settings" element={<SettingsAdmin />} />
        </Routes>
      </main>
    </div>
  );
}
