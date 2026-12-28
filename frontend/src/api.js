export async function api(path, { method = 'GET', body, form, signal } = {}) {
  const opts = { method, credentials: 'same-origin', headers: { 'X-Requested-With': 'asma' }, signal };
  if (form) opts.body = form;
  else if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
  let res;
  try { res = await fetch('/api' + path, opts); } catch (e) { if (e.name === 'AbortError') throw e; throw new ApiError('Network error. Check your connection.', 0); }
  if (res.status === 304) return { notModified: true };
  let data = null;
  try { data = await res.json(); } catch { /* empty */ }
  if (!res.ok) throw new ApiError(data?.error || 'Something went wrong', res.status, data);
  return data;
}
export class ApiError extends Error {
  constructor(message, status, data) { super(message); this.status = status; this.data = data; }
}

export const inr = (paise) => '₹' + Math.round((paise || 0) / 100).toLocaleString('en-IN');
export const inr2 = (paise) => '₹' + ((paise || 0) / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
export const fmtDate = (s, withTime = false) => {
  if (!s) return '';
  const d = new Date(s.replace(' ', 'T') + 'Z'); // server sends UTC
  return d.toLocaleString('en-IN', { timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', year: 'numeric', ...(withTime ? { hour: 'numeric', minute: '2-digit' } : {}) });
};
export const STATUS_LABEL = {
  pending_payment: 'Awaiting payment', confirmed: 'Confirmed', packed: 'Packed', shipped: 'Shipped', out_for_delivery: 'Out for delivery',
  delivered: 'Delivered', cancelled: 'Cancelled', rto: 'Returning to seller', returned: 'Returned',
};
export const RETURN_LABEL = {
  requested: 'Return requested', pickup_scheduled: 'Pickup scheduled', picked_up: 'Picked up', in_transit: 'On its way to AASMA',
  received: 'Received at AASMA', refunded: 'Refunded', failed: 'Pickup being arranged', cancelled: 'Cancelled',
};
export const RETURN_REASONS = ['Size too small', 'Size too large', 'Product is damaged or defective', 'Wrong item received', 'Quality not as expected', 'Does not match the photos or description', 'Changed my mind'];
export const SLEEVES = ['Sleeveless', 'Short Sleeves', '3/4 Sleeves', 'Full Sleeves'];
export const uuid =() => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 3 | 8)).toString(16); }));
