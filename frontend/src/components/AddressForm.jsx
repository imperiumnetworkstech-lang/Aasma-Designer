import { useState } from 'react';
import { api } from '../api.js';
import { useApp } from '../store.jsx';

const STATES = ['Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka', 'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal', 'Delhi', 'Jammu and Kashmir', 'Ladakh', 'Chandigarh', 'Puducherry', 'Andaman and Nicobar Islands', 'Dadra and Nagar Haveli and Daman and Diu', 'Lakshadweep'];

/* Defined OUTSIDE the form component so React keeps the same input mounted while typing (otherwise focus is lost after every letter). */
function F({ k, label, full, f, set, errs, ...p }) {
  return (
    <div className={'field' + (full ? ' full' : '')}><label>{label}</label><input className={'input' + (errs[k] ? ' err' : '')} value={f[k] || ''} onChange={e => set(k, e.target.value)} {...p} />{errs[k] && <div className="err-text">{errs[k]}</div>}</div>
  );
}

/** guest: creates the guest session + address in one step (no login, no OTP); onDone then receives (addressId, user). */
export default function AddressForm({ initial, onDone, onCancel, guest }) {
  const { toast, user } = useApp();
  // new address: start from what the customer already told us when creating the account
  const [f, setF] = useState(initial || { name: user?.name || '', phone: user?.phone || '', pincode: '', line1: '', line2: '', city: '', state: '', type: 'home', is_default: false });
  const [errs, setErrs] = useState({});
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF(x => ({ ...x, [k]: v }));

  const pinLookup = async (pin) => { // auto-fill city/state from Delhivery serviceability data
    if (!/^[1-9]\d{5}$/.test(pin)) return;
    try { const r = await api('/pincode/' + pin); if (r.city) set('city', r.city); } catch { /* optional */ }
  };
  const validate = () => {
    const e = {};
    if (!f.name.trim()) e.name = 'Enter your name';
    if (!/^[6-9]\d{9}$/.test(f.phone.replace(/\D/g, '').slice(-10))) e.phone = 'Enter a valid 10-digit mobile number';
    if (!/^[1-9]\d{5}$/.test(f.pincode)) e.pincode = 'Enter a valid 6-digit pincode';
    if (!f.line1.trim()) e.line1 = 'Enter address';
    if (!f.city.trim()) e.city = 'Enter city';
    if (!f.state) e.state = 'Select state';
    if (guest && f.email?.trim() && !/^\S+@\S+\.\S+$/.test(f.email.trim())) e.email = 'Enter a valid email or leave it empty';
    setErrs(e); return !Object.keys(e).length;
  };
  const save = async (ev) => {
    ev.preventDefault(); if (!validate()) return; setBusy(true);
    try {
      const body = { ...f, phone: f.phone.replace(/\D/g, '').slice(-10) };
      if (guest) { const r = await api('/auth/guest', { method: 'POST', body }); await onDone(r.address_id, r.user); return; }
      if (initial?.id) { await api('/addresses/' + initial.id, { method: 'PUT', body }); onDone(initial.id); }
      else { const r = await api('/addresses', { method: 'POST', body }); onDone(r.id); }
      toast('Address saved');
    } catch (ex) { toast(ex.message, 'err'); } finally { setBusy(false); }
  };
  return (
    <form onSubmit={save} noValidate>
      <div className="form-grid">
        <F f={f} set={set} errs={errs} k="name" label="Full name" maxLength={120} autoComplete="name" />
        <F f={f} set={set} errs={errs} k="phone" label="Mobile number" inputMode="numeric" maxLength={13} autoComplete="tel" />
        {!guest && !initial && user?.contact_email && <div className="field full"><label>Email (order updates are sent here)</label><input className="input" value={user.contact_email} disabled /></div>}
        <F f={f} set={set} errs={errs} k="pincode" label="Pincode" inputMode="numeric" maxLength={6} onChange={e => { const v = e.target.value.replace(/\D/g, ''); set('pincode', v); pinLookup(v); }} autoComplete="postal-code" />
        <F f={f} set={set} errs={errs} k="city" label="City / District" maxLength={100} />
        <F f={f} set={set} errs={errs} k="line1" label="Address (house no, building, street, area)" full maxLength={255} autoComplete="address-line1" />
        <F f={f} set={set} errs={errs} k="line2" label="Landmark (optional)" full maxLength={255} />
        <div className="field"><label>State</label><select className={'input' + (errs.state ? ' err' : '')} value={f.state} onChange={e => set('state', e.target.value)}><option value="">Select state</option>{STATES.map(s => <option key={s}>{s}</option>)}</select>{errs.state && <div className="err-text">{errs.state}</div>}</div>
        <div className="field"><label>Address type</label><div style={{ display: 'flex', gap: 14, paddingTop: 10 }}>{['home', 'work', 'other'].map(t => <label key={t} style={{ textTransform: 'capitalize', fontWeight: 600 }}><input type="radio" checked={f.type === t} onChange={() => set('type', t)} /> {t}</label>)}</div></div>
      </div>
      {guest && <div className="form-grid"><F f={f} set={set} errs={errs} k="email" label="Email (optional, for order updates)" full type="email" maxLength={190} autoComplete="email" /></div>}
      {!guest && <label style={{ display: 'block', margin: '4px 0 14px' }}><input type="checkbox" checked={!!f.is_default} onChange={e => set('is_default', e.target.checked)} /> Make this my default address</label>}
      <div style={{ display: 'flex', gap: 10 }}><button className="btn pink" disabled={busy} style={{ height: 44 }}>{busy ? 'Saving…' : guest ? 'Continue to payment' : 'Save address'}</button>{onCancel && <button type="button" className="btn ghost" style={{ height: 44, flex: 'none' }} onClick={onCancel}>Cancel</button>}</div>
    </form>
  );
}
