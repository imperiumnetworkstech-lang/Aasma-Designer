import { useCallback, useEffect, useRef, useState } from 'react';
import { api, fmtDate, inr } from '../api.js';

function useList(path) {
  const [items, setItems] = useState(null);
  const load = useCallback(() => api(path).then(r => setItems(r.items)).catch(() => setItems([])), [path]);
  useEffect(() => { load(); }, [load]);
  return [items, load];
}
async function upload(file, kind) { const form = new FormData(); form.append('file', file); form.append('kind', kind); return (await api('/admin/upload', { method: 'POST', form })).url; }
const Field = ({ label, children, full }) => <div className={'field' + (full ? ' full' : '')}><label>{label}</label>{children}</div>;

/* ---------- Categories ---------- */
export function CategoriesAdmin() {
  const [items, load] = useList('/admin/categories');
  const [f, setF] = useState(null); const ref = useRef();
  if (!items) return <div className="spinner" />;
  const save = async (e) => {
    e.preventDefault();
    try { const body = { ...f, parent_id: f.parent_id || null, sort_order: Number(f.sort_order) || 0 }; f.id ? await api('/admin/categories/' + f.id, { method: 'PUT', body }) : await api('/admin/categories', { method: 'POST', body }); setF(null); load(); } catch (ex) { alert(ex.message); }
  };
  const del = async (c) => { if (!window.confirm('Delete ' + c.name + '?')) return; try { await api('/admin/categories/' + c.id, { method: 'DELETE' }); load(); } catch (e) { alert(e.message); } };
  return (
    <>
      <div className="adm-top"><h1>Categories</h1><button className="abtn" onClick={() => setF({ name: '', parent_id: '', image: '', size_chart: '', sort_order: 0, is_active: true })}>+ Add category</button></div>
      {f && <form className="card" onSubmit={save}><h3>{f.id ? 'Edit' : 'New'} category</h3><div className="form-grid">
        <Field label="Name *"><input className="input" required value={f.name} onChange={e => setF({ ...f, name: e.target.value })} /></Field>
        <Field label="Parent (leave empty for top-level menu item)"><select className="input" value={f.parent_id || ''} onChange={e => setF({ ...f, parent_id: e.target.value })}><option value="">- none (top level) -</option>{items.filter(c => !c.parent_id && c.id !== f.id).map(c => <option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
        <Field label="Sort order"><input className="input" type="number" value={f.sort_order} onChange={e => setF({ ...f, sort_order: e.target.value })} /></Field>
        <Field label="Tile photo shown behind the name on the home page (square, ~800×800 looks best)"><div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>{f.image && <img src={f.image} alt="" style={{ height: 72, width: 72, objectFit: 'cover', borderRadius: 4 }} />}<button type="button" className="abtn sm" onClick={() => ref.current.click()}>{f.image ? 'Change photo' : 'Upload photo'}</button>{f.image && <button type="button" className="abtn sec sm" onClick={() => setF({ ...f, image: '' })}>Remove</button>}</div><input ref={ref} type="file" accept="image/*" hidden onChange={async e => { try { setF({ ...f, image: await upload(e.target.files[0], 'categories') }); } catch (x) { alert(x.message); } e.target.value = ''; }} /></Field>
      </div><label><input type="checkbox" checked={!!+f.is_active} onChange={e => setF({ ...f, is_active: e.target.checked })} /> Active</label><div style={{ marginTop: 12, display: 'flex', gap: 8 }}><button className="abtn">Save</button><button type="button" className="abtn sec" onClick={() => setF(null)}>Cancel</button></div></form>}
      <div className="card tbl-wrap"><table className="t"><thead><tr><th>Photo</th><th>Name</th><th>Slug</th><th>Products</th><th>Active</th><th></th></tr></thead><tbody>
        {items.map(c => <tr key={c.id}><td>{c.image ? <img src={c.image} alt="" style={{ width: 44, height: 44, objectFit: 'cover', borderRadius: 4 }} /> : <span className="muted small">none</span>}</td><td>{c.parent_id ? '↳ ' : ''}<b>{c.name}</b></td><td className="muted">/shop/{c.slug}</td><td>{c.product_count}</td><td>{+c.is_active ? '✓' : '—'}</td><td><button className="abtn sec sm" onClick={() => setF(c)}>Edit / add photo</button> <button className="abtn red sm" onClick={() => del(c)}>Delete</button></td></tr>)}</tbody></table></div>
    </>
  );
}

/* ---------- Coupons ---------- */
const toLocal = (s) => s ? new Date(s.replace(' ', 'T') + 'Z').toLocaleString('sv-SE', { timeZone: 'Asia/Kolkata' }).slice(0, 16).replace(' ', 'T') : '';
export function CouponsAdmin() {
  const [items, load] = useList('/admin/coupons'); const [f, setF] = useState(null);
  if (!items) return <div className="spinner" />;
  const blank = { code: '', title: '', type: 'percent', value: 10, max_discount: '', min_order: '', usage_limit: '', per_user_limit: 1, first_order_only: false, starts_at: '', ends_at: '', is_active: true };
  const edit = (c) => setF({ ...c, value: c.type === 'flat' ? c.value / 100 : c.value, max_discount: c.max_discount ? c.max_discount / 100 : '', min_order: c.min_order ? c.min_order / 100 : '', usage_limit: c.usage_limit ?? '', first_order_only: !!+c.first_order_only, is_active: !!+c.is_active, starts_at: toLocal(c.starts_at), ends_at: toLocal(c.ends_at) });
  const save = async (e) => {
    e.preventDefault();
    const body = { ...f, value: f.type === 'flat' ? Math.round(f.value * 100) : Number(f.value), max_discount: f.max_discount === '' ? null : Math.round(f.max_discount * 100), min_order: f.min_order === '' ? 0 : Math.round(f.min_order * 100), usage_limit: f.usage_limit === '' ? null : Number(f.usage_limit) };
    try { f.id ? await api('/admin/coupons/' + f.id, { method: 'PUT', body }) : await api('/admin/coupons', { method: 'POST', body }); setF(null); load(); } catch (ex) { alert(ex.message); }
  };
  const del = async (c) => { if (window.confirm('Delete coupon ' + c.code + '?')) { await api('/admin/coupons/' + c.id, { method: 'DELETE' }); load(); } };
  return (
    <>
      <div className="adm-top"><h1>Coupons & Offers</h1><button className="abtn" onClick={() => setF(blank)}>+ Create coupon</button></div>
      {f && <form className="card" onSubmit={save}><h3>{f.id ? 'Edit' : 'New'} coupon</h3><div className="form-grid">
        <Field label="Code *"><input className="input" required value={f.code} onChange={e => setF({ ...f, code: e.target.value.toUpperCase() })} maxLength={40} /></Field>
        <Field label="Description shown to customers *"><input className="input" required value={f.title} onChange={e => setF({ ...f, title: e.target.value })} /></Field>
        <Field label="Type"><select className="input" value={f.type} onChange={e => setF({ ...f, type: e.target.value })}><option value="percent">Percentage off</option><option value="flat">Flat ₹ off</option></select></Field>
        <Field label={f.type === 'percent' ? 'Percent (1-100)' : 'Amount (₹)'}><input className="input" type="number" min="1" required value={f.value} onChange={e => setF({ ...f, value: e.target.value })} /></Field>
        {f.type === 'percent' && <Field label="Max discount cap (₹, optional)"><input className="input" type="number" min="0" value={f.max_discount} onChange={e => setF({ ...f, max_discount: e.target.value })} /></Field>}
        <Field label="Minimum order (₹)"><input className="input" type="number" min="0" value={f.min_order} onChange={e => setF({ ...f, min_order: e.target.value })} /></Field>
        <Field label="Total usage limit (blank = unlimited)"><input className="input" type="number" min="0" value={f.usage_limit} onChange={e => setF({ ...f, usage_limit: e.target.value })} /></Field>
        <Field label="Uses per customer"><input className="input" type="number" min="1" value={f.per_user_limit} onChange={e => setF({ ...f, per_user_limit: e.target.value })} /></Field>
        <Field label="Starts (IST)"><input className="input" type="datetime-local" value={f.starts_at} onChange={e => setF({ ...f, starts_at: e.target.value })} /></Field>
        <Field label="Ends (IST)"><input className="input" type="datetime-local" value={f.ends_at} onChange={e => setF({ ...f, ends_at: e.target.value })} /></Field>
      </div><label style={{ marginRight: 20 }}><input type="checkbox" checked={f.first_order_only} onChange={e => setF({ ...f, first_order_only: e.target.checked })} /> First order only</label><label><input type="checkbox" checked={f.is_active} onChange={e => setF({ ...f, is_active: e.target.checked })} /> Active</label>
        <div style={{ marginTop: 12, display: 'flex', gap: 8 }}><button className="abtn">Save</button><button type="button" className="abtn sec" onClick={() => setF(null)}>Cancel</button></div></form>}
      <div className="card tbl-wrap"><table className="t"><thead><tr><th>Code</th><th>Offer</th><th>Min order</th><th>Used</th><th>Validity</th><th>Active</th><th></th></tr></thead><tbody>
        {items.map(c => <tr key={c.id}><td><b>{c.code}</b></td><td>{c.title}<div className="muted small">{c.type === 'percent' ? c.value + '%' : inr(c.value)}{c.max_discount ? ` up to ${inr(c.max_discount)}` : ''}{+c.first_order_only ? ' · first order' : ''}</div></td><td>{c.min_order ? inr(c.min_order) : '-'}</td><td>{c.used_count}{c.usage_limit ? ' / ' + c.usage_limit : ''}</td><td className="small">{c.starts_at ? fmtDate(c.starts_at) : 'now'} → {c.ends_at ? fmtDate(c.ends_at) : 'no end'}</td><td>{+c.is_active ? '✓' : '—'}</td><td><button className="abtn sec sm" onClick={() => edit(c)}>Edit</button> <button className="abtn red sm" onClick={() => del(c)}>Delete</button></td></tr>)}</tbody></table></div>
    </>
  );
}

/* ---------- Banners ---------- */
export function BannersAdmin() {
  const [items, load] = useList('/admin/banners'); const [f, setF] = useState(null); const ref = useRef();
  if (!items) return <div className="spinner" />;
  const save = async (e) => {
    e.preventDefault(); if (!f.image) return alert('Upload a banner image');
    const body = { ...f, link: f.link || null, sort_order: Number(f.sort_order) || 0 };
    try { f.id ? await api('/admin/banners/' + f.id, { method: 'PUT', body }) : await api('/admin/banners', { method: 'POST', body }); setF(null); load(); } catch (ex) { alert(ex.message); }
  };
  return (
    <>
      <div className="adm-top"><h1>Banners</h1><button className="abtn" onClick={() => setF({ title: '', image: '', link: '', position: 'hero', sort_order: 0, is_active: true })}>+ Add banner</button></div>
      {f && <form className="card" onSubmit={save}><div className="form-grid">
        <Field label="Title *"><input className="input" required value={f.title} onChange={e => setF({ ...f, title: e.target.value })} /></Field>
        <Field label="Link (path on your site, e.g. /shop/anarkali)"><input className="input" value={f.link || ''} onChange={e => setF({ ...f, link: e.target.value })} /></Field>
        <Field label="Sort order"><input className="input" type="number" value={f.sort_order} onChange={e => setF({ ...f, sort_order: e.target.value })} /></Field>
        <Field label="Image (recommended 2:1, e.g. 2400×1200)"><div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>{f.image && <img src={f.image} alt="" style={{ height: 50 }} />}<button type="button" className="abtn sec sm" onClick={() => ref.current.click()}>Upload</button></div><input ref={ref} type="file" accept="image/*" hidden onChange={async e => { try { setF({ ...f, image: await upload(e.target.files[0], 'banners') }); } catch (x) { alert(x.message); } }} /></Field>
      </div><label><input type="checkbox" checked={!!+f.is_active} onChange={e => setF({ ...f, is_active: e.target.checked })} /> Active</label><div style={{ marginTop: 12, display: 'flex', gap: 8 }}><button className="abtn">Save</button><button type="button" className="abtn sec" onClick={() => setF(null)}>Cancel</button></div></form>}
      <div className="card tbl-wrap"><table className="t"><tbody>{items.map(b => <tr key={b.id}><td><img src={b.image} alt="" style={{ height: 56, borderRadius: 4 }} /></td><td><b>{b.title}</b><div className="muted small">{b.link}</div></td><td>{+b.is_active ? '✓ live' : 'hidden'}</td><td><button className="abtn sec sm" onClick={() => setF(b)}>Edit</button> <button className="abtn red sm" onClick={async () => { if (window.confirm('Delete banner?')) { await api('/admin/banners/' + b.id, { method: 'DELETE' }); load(); } }}>Delete</button></td></tr>)}</tbody></table></div>
    </>
  );
}

/* ---------- Reviews ---------- */
export function ReviewsAdmin() {
  const [status, setStatus] = useState('pending'); const [items, load] = useList('/admin/reviews?status=' + status);
  const set = async (id, s) => { await api('/admin/reviews/' + id, { method: 'POST', body: { status: s } }); load(); };
  return (
    <>
      <div className="adm-top"><h1>Reviews</h1></div>
      <div className="tabs">{['pending', 'approved', 'rejected'].map(s => <button key={s} className={status === s ? 'on' : ''} onClick={() => setStatus(s)} style={{ textTransform: 'capitalize' }}>{s}</button>)}</div>
      {!items ? <div className="spinner" /> : <div className="card">{items.map(r => <div className="rev" key={r.id}><span className="stars">{r.rating} ★</span> <b>{r.title}</b> <span className="muted small">on {r.product} by {r.customer} · {fmtDate(r.created_at)}</span><p>{r.body}</p>
        <div style={{ display: 'flex', gap: 8 }}>{status !== 'approved' && <button className="abtn sm" onClick={() => set(r.id, 'approved')}>Approve</button>}{status !== 'rejected' && <button className="abtn red sm" onClick={() => set(r.id, 'rejected')}>Reject</button>}</div></div>)}{!items.length && <p className="muted">Nothing here.</p>}</div>}
    </>
  );
}

/* ---------- Customers ---------- */
export function CustomersAdmin() {
  const [q, setQ] = useState(''); const [d, setD] = useState(null);
  const load = useCallback(() => api('/admin/customers?q=' + encodeURIComponent(q)).then(setD), [q]);
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  const points = async (c) => {
    const v = window.prompt(`Points for ${c.name || c.email || c.phone} (current balance ${c.loyalty_points}).\nEnter a number: 100 to ADD, -50 to REMOVE.`);
    if (v === null || v.trim() === '' || !/^-?\d+$/.test(v.trim())) return;
    const reason = window.prompt('Reason (shown to the customer), e.g. "Festive bonus"');
    if (!reason || !reason.trim()) return;
    try { const r = await api(`/admin/customers/${c.id}/points`, { method: 'POST', body: { points: Number(v), reason: reason.trim() } }); alert('New balance: ' + r.balance); load(); } catch (e) { alert(e.message); }
  };
  const wallet = async (c) => {
    const v = window.prompt(`Wallet for ${c.name || c.email || c.phone} (current balance ₹${(c.wallet_balance / 100).toFixed(2)}).\nEnter rupees: 500 to ADD credit, -200 to REMOVE.`);
    if (v === null || v.trim() === '' || !/^-?\d+(\.\d{1,2})?$/.test(v.trim()) || Number(v) === 0) return;
    const reason = window.prompt('Reason (shown to the customer), e.g. "Goodwill credit" or "Exchange adjustment"');
    if (!reason || !reason.trim()) return;
    if (!window.confirm(`${Number(v) > 0 ? 'Add' : 'Remove'} ₹${Math.abs(Number(v))} ${Number(v) > 0 ? 'to' : 'from'} this customer's wallet?`)) return;
    try { const r = await api(`/admin/customers/${c.id}/wallet`, { method: 'POST', body: { amount: Math.round(Number(v) * 100), reason: reason.trim() } }); alert('New wallet balance: ₹' + (r.balance / 100).toFixed(2)); load(); } catch (e) { alert(e.message); }
  };
  const block = async (c) => { if (!window.confirm((+c.is_blocked ? 'Unblock ' : 'Block ') + (c.name || c.email || c.phone) + '?')) return; await api(`/admin/customers/${c.id}/block`, { method: 'POST', body: { blocked: !+c.is_blocked } }); load(); };
  return (
    <>
      <div className="adm-top"><h1>Customers</h1></div>
      <div className="card"><input className="input" style={{ maxWidth: 320, marginBottom: 12 }} placeholder="Search name / email / phone" value={q} onChange={e => setQ(e.target.value)} />
        {!d ? <div className="spinner" /> : <div className="tbl-wrap"><table className="t"><thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Orders</th><th>Spent</th><th>Points</th><th>Wallet</th><th>Joined</th><th></th></tr></thead><tbody>
          {d.items.map(c => <tr key={c.id}><td>{c.name || '—'}</td><td>{c.email || '—'}</td><td>{c.phone || '—'}</td><td>{c.orders}</td><td>{inr(c.spent)}</td><td><b style={{ color: 'var(--brand)' }}>{c.loyalty_points}</b></td><td><b>{inr(c.wallet_balance)}</b></td><td>{fmtDate(c.created_at)}</td><td style={{ whiteSpace: 'nowrap' }}><button className="abtn sm" onClick={() => points(c)}>± Points</button> <button className="abtn sm" onClick={() => wallet(c)}>± Wallet</button> <button className={'abtn sm ' + (+c.is_blocked ? '' : 'sec')} onClick={() => block(c)}>{+c.is_blocked ? 'Unblock' : 'Block'}</button></td></tr>)}</tbody></table></div>}</div>
    </>
  );
}

/* ---------- Settings ---------- */
export function SettingsAdmin() {
  const [s, setS] = useState(null);
  const [diag, setDiag] = useState(null); // hooks must stay above the early return below
  useEffect(() => { api('/admin/settings').then(r => setS(r.settings)); }, []);
  if (!s) return <div className="spinner" />;
  // 0 is a valid value (e.g. free delivery), so only fall back to the saved value when the box was never touched or left empty
  const toPaise = (k) => (s[k + '_rs'] === undefined || s[k + '_rs'] === '' ? s[k] : Math.round(Number(s[k + '_rs']) * 100));
  const rsd = (k, d) => s[k + '_rs'] ?? (s[k] !== undefined ? Number(s[k]) / 100 : d);
  const save = async (e) => {
    e.preventDefault();
    try { await api('/admin/settings', { method: 'PUT', body: { ...s, free_shipping_min: toPaise('free_shipping_min'), shipping_fee: toPaise('shipping_fee'), cod_max_amount: toPaise('cod_max_amount'), cod_fee: toPaise('cod_fee'), cod_enabled: s.cod_enabled === '0' ? '0' : '1' } }); alert('Saved'); } catch (ex) { alert(ex.message); }
  };
  const testDelhivery = async () => { setDiag({ loading: true }); try { setDiag(await api('/admin/diagnostics/delhivery')); } catch (e) { setDiag({ ok: false, hint: e.message }); } };
  const rs = (k) => s[k + '_rs'] ?? (Number(s[k]) / 100);
  return (
    <>
      <div className="adm-top"><h1>Settings</h1></div>
      <form className="card" onSubmit={save} style={{ maxWidth: 560 }}>
        <Field label="Green strip at the top of the website"><input className="input" maxLength={200} value={s.promo_text || ''} onChange={e => setS({ ...s, promo_text: e.target.value })} placeholder="e.g. NEW YEAR SALE: 20% OFF · FREE DELIVERY" />
          <div className="muted small" style={{ marginTop: 4 }}>Shown exactly as typed. Leave empty to show the delivery, COD and returns message automatically from the settings below.</div></Field>
        <Field label="Free delivery above (₹)"><input className="input" type="number" min="0" value={rs('free_shipping_min')} onChange={e => setS({ ...s, free_shipping_min_rs: e.target.value })} /></Field>
        <Field label="Delivery fee below that (₹)"><input className="input" type="number" min="0" value={rs('shipping_fee')} onChange={e => setS({ ...s, shipping_fee_rs: e.target.value })} /></Field>
        <div style={{ borderTop: '1px solid var(--border)', margin: '14px 0', paddingTop: 14 }}>
          <b>Cash on Delivery</b>
          <label style={{ display: 'block', margin: '10px 0' }}><input type="checkbox" checked={s.cod_enabled !== '0'} onChange={e => setS({ ...s, cod_enabled: e.target.checked ? '1' : '0' })} /> Offer Cash on Delivery at checkout</label>
          <Field label="Maximum COD order value (₹)"><input className="input" type="number" min="0" value={rsd('cod_max_amount', 5000)} onChange={e => setS({ ...s, cod_max_amount_rs: e.target.value })} /></Field>
          <Field label="COD handling fee (₹, 0 = no fee)"><input className="input" type="number" min="0" value={rsd('cod_fee', 0)} onChange={e => setS({ ...s, cod_fee_rs: e.target.value })} /></Field>
        </div>
        <Field label="Return window (days after delivery, 0 = no returns)"><input className="input" type="number" min="0" max="60" value={s.return_window_days ?? 7} onChange={e => setS({ ...s, return_window_days: e.target.value })} /></Field>
        <Field label="Support email"><input className="input" type="email" value={s.support_email || ''} onChange={e => setS({ ...s, support_email: e.target.value })} /></Field>
        <Field label="Support phone"><input className="input" value={s.support_phone || ''} onChange={e => setS({ ...s, support_phone: e.target.value })} /></Field>
        <div style={{ borderTop: '1px solid var(--border)', margin: '14px 0', paddingTop: 14 }}>
          <b>Leads & ad tracking</b>
          <Field label="WhatsApp number (10 digits, empty = use support phone)"><input className="input" inputMode="numeric" maxLength={10} value={s.whatsapp_number || ''} onChange={e => setS({ ...s, whatsapp_number: e.target.value.replace(/\D/g, '') })} /></Field>
          <Field label="Meta Pixel ID (numbers only, from Meta Events Manager)"><input className="input" inputMode="numeric" maxLength={20} value={s.meta_pixel_id || ''} onChange={e => setS({ ...s, meta_pixel_id: e.target.value.replace(/\D/g, '') })} /></Field>
          <Field label="Google Analytics ID (starts with G-)"><input className="input" maxLength={22} value={s.ga4_id || ''} onChange={e => setS({ ...s, ga4_id: e.target.value.trim().toUpperCase() })} /></Field>
        </div>
        <label style={{ display: 'block', margin: '8px 0 16px' }}><input type="checkbox" checked={s.auto_approve_reviews === '1'} onChange={e => setS({ ...s, auto_approve_reviews: e.target.checked ? '1' : '0' })} /> Auto-approve verified-buyer reviews (otherwise you moderate each one)</label>
        <button className="abtn">Save settings</button>
      </form>
      <div className="card" style={{ maxWidth: 560 }}>
        <h3>Delhivery connection</h3>
        <p className="muted small" style={{ marginBottom: 10 }}>Checks that the server can talk to Delhivery with the token in your env file (the token is never shown).</p>
        <button type="button" className="abtn sec" onClick={testDelhivery} disabled={diag?.loading}>{diag?.loading ? 'Testing…' : 'Test Delhivery connection'}</button>
        {diag && !diag.loading && <div style={{ marginTop: 12, fontSize: 13, lineHeight: 1.7 }}>
          <div style={{ fontWeight: 700, color: diag.ok ? 'var(--green)' : 'var(--red)' }}>{diag.ok ? '✓ Connected' : '✗ Not working'}</div>
          {diag.hint && <div>{diag.hint}</div>}
          {diag.env !== undefined && <div className="muted">Environment: <b>{diag.env}</b> · Token set: <b>{diag.token_set ? 'yes' : 'no'}</b> · Pickup name set: <b>{diag.pickup_name_set ? 'yes' : 'no'}</b>{diag.http_status !== undefined && <> · HTTP: <b>{diag.http_status}</b></>}</div>}
          {diag.curl_error && <div className="muted">Network error: {diag.curl_error}</div>}
          {!diag.ok && diag.response_start && <div className="muted">Delhivery said: {diag.response_start}</div>}
        </div>}
      </div>
    </>
  );
}
