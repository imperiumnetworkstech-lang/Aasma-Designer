import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api, inr } from '../api.js';
import { useApp } from '../store.jsx';
import { Spinner, usePageTitle } from '../components/Common.jsx';

export const getCoupon = () => { try { return sessionStorage.getItem('aasma_coupon') || ''; } catch { return ''; } };
export const putCoupon = (c) => { try { c ? sessionStorage.setItem('aasma_coupon', c) : sessionStorage.removeItem('aasma_coupon'); } catch { /* ignore */ } };

/** Prices come ONLY from the server; the client never computes totals itself. */
export function usePricing() {
  const { bag } = useApp();
  const [coupon, setCouponState] = useState(getCoupon());
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const key = JSON.stringify(bag) + '|' + coupon;
  const refresh = useCallback(async () => {
    if (!bag.length) { setData({ lines: [], issues: [], total: 0 }); setLoading(false); return; }
    try { setData(await api('/cart/price', { method: 'POST', body: { items: bag, coupon } })); } catch { /* keep old */ } finally { setLoading(false); }
  }, [key]); // eslint-disable-line
  useEffect(() => { refresh(); }, [refresh]);
  const setCoupon = (c) => { putCoupon(c); setCouponState(c); };
  return { data, loading, coupon, setCoupon, refresh };
}

export default function Bag() {
  usePageTitle('Shopping Bag');
  const nav = useNavigate();
  const { bag, setQty, removeFromBag, swapVariant, toast } = useApp();
  const { data, loading, coupon, setCoupon } = usePricing();
  const [code, setCode] = useState(coupon);
  const [sizes, setSizes] = useState({}); // product_id -> variants
  const [edit, setEdit] = useState(null);

  useEffect(() => { if (data?.coupon_error && coupon) { toast(data.coupon_error, 'err'); setCoupon(''); setCode(''); } }, [data?.coupon_error]); // eslint-disable-line
  if (loading) return <Spinner />;
  if (!bag.length) return (
    <div className="empty container"><svg width="90" height="90" viewBox="0 0 24 24" fill="none" stroke="#d4d5d9" strokeWidth="1.2"><path d="M5 8h14l-1 13H6L5 8z" /><path d="M9 8V6a3 3 0 016 0v2" /></svg>
      <h3>Hey, it feels so light!</h3><p className="muted">There is nothing in your bag. Let's add some items.</p><Link to="/" className="btn pink" style={{ display: 'inline-flex' }}>Continue shopping</Link></div>
  );
  const lines = data.lines; const issueOf = (id) => data.issues.find(i => i.variant_id === id);
  const blocked = lines.some(l => !l.available) || data.issues.some(i => i.issue === 'unavailable');
  const openEdit = async (l) => {
    setEdit(l.variant_id);
    if (!sizes[l.product_id]) { try { const r = await api('/products/' + l.slug); setSizes(s => ({ ...s, [l.product_id]: r.product.variants })); } catch { /* ignore */ } }
  };
  const apply = () => { if (code.trim()) setCoupon(code.trim().toUpperCase()); };
  const savings = data.mrp_total - data.subtotal;

  return (
    <div className="container">
      <div className="stepper"><span className="on">Bag</span><i /><span>Address</span><i /><span>Payment</span></div>
      <div className="bag">
        <div>
          {data.issues.some(i => i.issue === 'unavailable') && <div className="panel" style={{ background: '#fff5f5' }}>Some items in your bag are no longer available and were removed from the list below.</div>}
          {lines.map(l => {
            const is = issueOf(l.variant_id);
            return (
              <div className={'bag-item' + (!l.available ? ' bad' : '')} key={l.variant_id}>
                <Link to={`/p/${l.slug}`}><img src={l.image} alt={l.title} /></Link>
                <div style={{ flex: 1 }}>
                  <div className="bold" style={{ fontSize: 16, color: 'var(--dark)' }}>{l.brand}</div>
                  <div className="muted">{l.title}</div>
                  <div className="sel-row">
                    <span className="sel" onClick={() => openEdit(l)} style={{ cursor: 'pointer' }}>Size: {l.size}{l.sleeve ? ' · ' + l.sleeve : ''} ▾</span>
                    <span className="sel">Qty: <button onClick={() => setQty(l.variant_id, l.qty - 1)} disabled={l.qty <= 1} aria-label="Decrease">−</button>{l.qty}<button onClick={() => setQty(l.variant_id, l.qty + 1)} disabled={l.qty >= Math.min(5, l.stock)} aria-label="Increase">+</button></span>
                  </div>
                  {edit === l.variant_id && sizes[l.product_id] && (
                    <div className="sizes" style={{ margin: '8px 0' }}>{sizes[l.product_id].filter(s => (s.sleeve || '') === (l.sleeve || '')).map(s => <button key={s.id} className={'size' + (s.id === l.variant_id ? ' sel' : '') + (s.stock <= 0 ? ' out' : '')} style={{ width: 42, height: 42 }} disabled={s.stock <= 0} onClick={() => { swapVariant(l.variant_id, s.id); setEdit(null); }}>{s.size}</button>)}</div>
                  )}
                  <div className="pprice"><b>{inr(l.price * l.qty)}</b>{l.mrp > l.price && <><s>{inr(l.mrp * l.qty)}</s><span className="off">({Math.round((l.mrp - l.price) * 100 / l.mrp)}% OFF)</span></>}</div>
                  {is?.issue === 'out_of_stock' && <div className="err-text bold">Out of stock - remove to continue</div>}
                  {is?.issue === 'low_stock' && <div className="err-text bold">Only {is.stock} left - quantity adjusted</div>}
                </div>
                <button className="rm" onClick={() => removeFromBag(l.variant_id)} aria-label="Remove">×</button>
              </div>
            );
          })}
          {lines.length === 0 && <div className="panel">Your bag items are unavailable.</div>}
        </div>
        <aside>
          <div className="panel"><h5>Coupons</h5>
            {data.coupon ? <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}><div><b className="green">{data.coupon.code} applied</b><div className="muted small">{data.coupon.title}</div></div><button className="link" onClick={() => { setCoupon(''); setCode(''); }}>REMOVE</button></div> : (
              <div className="coupon-in"><input className="input" value={code} onChange={e => setCode(e.target.value.toUpperCase())} placeholder="Enter coupon code" onKeyDown={e => e.key === 'Enter' && apply()} maxLength={40} /><button onClick={apply}>Apply</button></div>
            )}
          </div>
          <div className="panel"><h5>Price Details ({lines.reduce((a, l) => a + (l.available ? l.qty : 0), 0)} Items)</h5>
            <div className="price-row"><span>Total MRP</span><span>{inr(data.mrp_total)}</span></div>
            {savings > 0 && <div className="price-row"><span>Discount on MRP</span><span className="green">-{inr(savings)}</span></div>}
            {data.discount > 0 && <div className="price-row"><span>Coupon Discount</span><span className="green">-{inr(data.discount)}</span></div>}
            <div className="price-row"><span>Delivery Fee</span>{data.shipping_fee ? <span>{inr(data.shipping_fee)}</span> : <span className="green">FREE</span>}</div>
            {data.shipping_fee > 0 && <div className="muted small">Add {inr(data.free_shipping_min - (data.subtotal - data.discount))} more for free delivery</div>}
            <div className="price-row total"><span>Total Amount</span><span>{inr(data.total)}</span></div>
          </div>
          <button className="btn pink block" disabled={blocked || data.total <= 0} onClick={() => nav('/checkout')}>Place Order</button>
        </aside>
      </div>
    </div>
  );
}
