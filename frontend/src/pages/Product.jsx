import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { SLEEVES, api, inr } from '../api.js';
import { useApp } from '../store.jsx';
import { trackAdd, trackView } from '../tracking.js';
import { Icon, Modal, ProductCard, Spinner, useSeo } from '../components/Common.jsx';

export default function Product() {
  const { slug } = useParams();
  const nav = useNavigate();
  const { addToBag, wish, toggleWish, toast, cfg, freeText } = useApp();
  const [d, setD] = useState(null);
  const [err, setErr] = useState(null);
  const [size, setSize] = useState(null);
  const [sleeve, setSleeve] = useState(null);
  const [need, setNeed] = useState(false);
  const [chart, setChart] = useState(false);
  const [zoom, setZoom] = useState(null);
  const [share, setShare] = useState(false);
  const [pin, setPin] = useState(() => { try { return localStorage.getItem('aasma_pin') || ''; } catch { return ''; } });
  const [pinRes, setPinRes] = useState(null);
  const sp = d?.product;
  const origin = typeof window !== 'undefined' ? window.location.origin : '';
  const abs = (u) => (u && !u.startsWith('http') ? origin + u : u);
  useSeo(sp ? {
    title: `${sp.title} - Rs. ${Math.round(sp.price / 100)}`,
    description: `${sp.title} by ${sp.brand}. ${(sp.description || '').slice(0, 150)} Rs. ${Math.round(sp.price / 100)}${sp.discount_percent ? ` (${sp.discount_percent}% off)` : ''}. Easy returns.`,
    image: sp.images?.[0], type: 'product',
    jsonLd: {
      '@context': 'https://schema.org', '@type': 'Product', name: sp.title, image: (sp.images || []).map(abs), description: sp.description || sp.title,
      sku: String(sp.id), brand: { '@type': 'Brand', name: sp.brand }, color: sp.color || undefined,
      ...(sp.rating_count > 0 ? { aggregateRating: { '@type': 'AggregateRating', ratingValue: sp.rating, reviewCount: sp.rating_count } } : {}),
      offers: { '@type': 'Offer', url: origin + '/p/' + sp.slug, priceCurrency: 'INR', price: (sp.price / 100).toFixed(2), itemCondition: 'https://schema.org/NewCondition',
        availability: sp.in_stock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock' },
    },
  } : { title: err ? 'Product not found' : 'Loading…' });

  useEffect(() => { setD(null); setSize(null); setSleeve(null); setErr(null); api('/products/' + slug).then(setD).catch(e => setErr(e.message)); }, [slug]);
  useEffect(() => { if (cfg && sp) trackView(sp); }, [sp?.id, !!cfg]); // eslint-disable-line
  if (err) return <div className="empty container"><h3>{err}</h3><Link to="/" className="btn pink">Continue shopping</Link></div>;
  if (!d) return <Spinner />;
  const p = d.product;
  const sleeves = SLEEVES.filter(sl => p.variants.some(x => x.sleeve === sl)); // sleeve options this dress is offered in
  const hasSleeves = sleeves.length > 0;
  const shown = hasSleeves ? p.variants.filter(x => x.sleeve === sleeve) : p.variants; // sizes for the chosen sleeve
  const v = hasSleeves ? p.variants.find(x => x.size === size && x.sleeve === sleeve) : p.variants.find(x => x.size === size);
  const inStock = p.variants.some(x => x.stock > 0);
  const on = wish.has(p.id);
  const codHere = cfg?.cod?.enabled && p.price + cfg.cod.fee <= cfg.cod.max;

  const add = (goBag) => {
    if (hasSleeves && !sleeve) { setNeed(true); toast('Please select a sleeve type', 'err'); return; }
    if (!v) { setNeed(true); toast('Please select a size', 'err'); return; }
    addToBag(v.id, 1); trackAdd(p); toast('Added to bag');
    if (goBag) nav('/bag');
  };
  const checkPin = async () => {
    if (!/^[1-9]\d{5}$/.test(pin)) return setPinRes({ ok: false, message: 'Enter a valid 6-digit pincode' });
    try { localStorage.setItem('aasma_pin', pin); } catch { /* ignore */ }
    setPinRes({ loading: true });
    try { const r = await api('/pincode/' + pin); setPinRes({ ok: r.serviceable, message: r.serviceable === null ? r.message : r.message + (r.serviceable && r.city ? ` - ${r.city}` : '') + (r.serviceable && r.cod && codHere ? ' · Cash on Delivery available' : '') }); }
    catch (e) { setPinRes({ ok: false, message: e.message }); }
  };
  const shareUrl = `${origin}/p/${p.slug}`;
  const shareText = `Look at this: ${p.title}${p.color ? ` (${p.color})` : ''} - ${inr(p.price)} on AASMA`;
  const doShare = async () => {
    if (navigator.share) { // phones: the system share sheet (WhatsApp, Instagram, SMS...)
      try { await navigator.share({ title: p.title, text: shareText, url: shareUrl }); return; }
      catch (e) { if (e.name === 'AbortError') return; }
    }
    setShare(true);
  };
  const copyLink = async () => {
    try { await navigator.clipboard.writeText(shareUrl); toast('Link copied'); setShare(false); }
    catch { toast('Could not copy. Select the link and copy it.', 'err'); }
  };
  const total = Object.values(p.rating_distribution || {}).reduce((a, b) => a + b, 0);

  return (
    <div className="container">
      <div className="crumbs"><Link to="/">Home</Link> / <Link to={`/shop/${p.category.slug}`}>{p.category.name}</Link> / <b>{p.title}</b></div>
      <div className="pdp">
        <div className="gallery">{p.images.map((src, i) => <img key={i} src={src} alt={`${p.title} ${i + 1}`} onClick={() => setZoom(src)} loading={i ? 'lazy' : 'eager'} />)}{p.video && <video src={p.video} poster={p.images[0]} controls playsInline preload="metadata" aria-label={`${p.title} video`} />}</div>
        <div>
          <h1 className="pd-brand">{p.brand}</h1>
          <h2 className="pd-title">{p.title}</h2>
          {p.rating_count > 0 && <div className="pd-rating">{p.rating.toFixed(1)} <i>★</i><span>{p.rating_count} Ratings</span></div>}
          <div className="pd-price"><b>{inr(p.price)}</b>{p.mrp > p.price && <><span>MRP <s>{inr(p.mrp)}</s></span><span className="off">({p.discount_percent}% OFF)</span></>}</div>
          <div className="tax">inclusive of all taxes</div>
          <button type="button" className="share-btn" onClick={doShare}>
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><circle cx="18" cy="5" r="3" /><circle cx="6" cy="12" r="3" /><circle cx="18" cy="19" r="3" /><path d="m8.6 13.5 6.8 4M15.4 6.5l-6.8 4" /></svg>
            Share with friends
          </button>

          {p.colors?.length > 1 && <div className="pd-sec" style={{ borderTop: 0, paddingTop: 0 }}>
            <h4>Colour: <span style={{ textTransform: 'none', fontWeight: 400 }}>{p.color}</span></h4>
            <div className="swatches">{p.colors.map(c => (
              <Link key={c.slug} to={`/p/${c.slug}`} className={'swatch-img' + (c.current ? ' sel' : '') + (!c.in_stock ? ' out' : '')} title={c.color + (c.in_stock ? '' : ' (sold out)')}>
                {c.image && <img src={c.image} alt={c.color} loading="lazy" />}<span>{c.color}</span>
              </Link>))}</div>
          </div>}

          {hasSleeves && <>
            <div className="size-head"><span>Select Sleeve</span></div>
            <div className="sizes">{sleeves.map(sl => {
              const any = p.variants.some(x => x.sleeve === sl && x.stock > 0);
              return <button key={sl} className={'size' + (sleeve === sl ? ' sel' : '') + (!any ? ' out' : '')} style={{ width: 'auto', minWidth: 64, padding: '0 14px', borderRadius: 24 }} disabled={!any}
                onClick={() => { setSleeve(sl); setNeed(false); if (size && !p.variants.some(x => x.sleeve === sl && x.size === size && x.stock > 0)) setSize(null); }} aria-pressed={sleeve === sl}>{sl}</button>;
            })}</div>
          </>}
          {p.variants.length > 0 && (!hasSleeves || sleeve) && <>
            <div className="size-head"><span>Select Size</span><button onClick={() => setChart(true)}>Size Chart ›</button></div>
            <div className="sizes">{shown.map(x => (
              <button key={x.id} className={'size' + (size === x.size ? ' sel' : '') + (x.stock <= 0 ? ' out' : '')} disabled={x.stock <= 0} onClick={() => { setSize(x.size); setNeed(false); }} aria-pressed={size === x.size}>{x.size}</button>
            ))}</div>
            {need && <div className="err-text" style={{ fontSize: 13 }}>{hasSleeves && !sleeve ? 'Please select a sleeve type' : 'Please select a size'}</div>}
            {v && v.stock > 0 && v.stock <= 5 && <div className="low">Only {v.stock} left!</div>}
          </>}
          <div className="pd-actions">
            <button className="btn pink" disabled={!inStock} onClick={() => add(true)}><span style={{ width: 20, height: 20 }}>{Icon.bag}</span> {inStock ? 'Add to bag' : 'Sold out'}</button>
            <button className={'btn ghost' + (on ? ' on' : '')} onClick={() => toggleWish(p.id)}><span style={{ width: 18, height: 18 }}>{on ? Icon.heartOn : Icon.heart}</span> Wishlist</button>
          </div>

          {inStock && (codHere || freeText) && <div className="pd-perks">{codHere && <span><b>Cash on Delivery</b> available</span>}{freeText && <span>{freeText}</span>}</div>}

          <div className="pd-sec">
            <h4>Delivery Options</h4>
            <div className="pin-box"><input value={pin} onChange={e => setPin(e.target.value.replace(/\D/g, '').slice(0, 6))} placeholder="Enter pincode" inputMode="numeric" onKeyDown={e => e.key === 'Enter' && checkPin()} /><button onClick={checkPin}>{pinRes?.loading ? '…' : 'Check'}</button></div>
            {pinRes && !pinRes.loading && <div className={'pin-msg ' + (pinRes.ok ? 'ok' : 'bad')}>{pinRes.message}</div>}
            <p className="muted small" style={{ marginTop: 8 }}>Enter your pincode to check delivery{codHere ? ' and Cash on Delivery' : ''}</p>
            <ul className="offers" style={{ marginTop: 12 }}><li>100% Original Products</li>{freeText && <li>{freeText}</li>}<li>Easy 7 days return & exchange available</li></ul>
          </div>
          <div className="pd-sec">
            <h4>Best Offers</h4>
            <ul className="offers"><li><b>Best Price: {inr(p.price)}</b></li><li>Applicable on: Orders above ₹999 (only on first order)</li><li>Coupon code: <b style={{ color: 'var(--brand)' }}>WELCOME10</b></li></ul>
          </div>
          {p.description && <div className="pd-sec"><h4>Product Details</h4><p style={{ lineHeight: 1.7, whiteSpace: 'pre-line' }}>{p.description}</p></div>}
          {p.details.length > 0 && <div className="pd-sec"><h4>Specifications</h4><div className="spec">{p.details.map((x, i) => <div key={i}><span>{x.k}</span><b>{x.v}</b></div>)}</div></div>}
          <div className="pd-sec">
            <h4>Ratings & Reviews</h4>
            {p.rating_count > 0 ? (
              <div style={{ display: 'flex', gap: 30, flexWrap: 'wrap', alignItems: 'center' }}>
                <div><div style={{ fontSize: 40, fontWeight: 300, color: 'var(--dark)' }}>{p.rating.toFixed(1)} <span style={{ color: 'var(--teal)' }}>★</span></div><div className="muted">{p.rating_count} Verified Buyers</div></div>
                <div className="bars" style={{ minWidth: 220 }}>{[5, 4, 3, 2, 1].map(s => <div key={s}><span style={{ width: 24 }}>{s}★</span><span className="bg"><i style={{ width: total ? (p.rating_distribution[s] / total * 100) + '%' : 0 }} /></span><span className="muted small" style={{ width: 24 }}>{p.rating_distribution[s]}</span></div>)}</div>
              </div>
            ) : <p className="muted">No reviews yet. Buy this product and be the first to review it!</p>}
            {p.reviews.map((r, i) => <div className="rev" key={i}><span className="stars">{r.rating} ★</span> <b>{r.title}</b><p>{r.body}</p><div className="muted small">{r.name} | {new Date(r.created_at.replace(' ', 'T') + 'Z').toLocaleDateString('en-IN')} | Verified Buyer</div></div>)}
          </div>
        </div>
      </div>
      {d.similar.length > 0 && <section className="section"><div className="row-head"><h2 style={{ fontSize: 20 }}>SIMILAR PRODUCTS</h2></div><div className="hrow">{d.similar.map(s => <ProductCard key={s.id} p={s} />)}</div></section>}
      {chart && <Modal onClose={() => setChart(false)}><img src={p.size_chart} alt="Size chart" style={{ maxHeight: '90vh', margin: '0 auto' }} /></Modal>}
      {share && <Modal onClose={() => setShare(false)}><div className="share-box">
        <h3>Share with friends</h3>
        <input className="input" readOnly value={shareUrl} onFocus={e => e.target.select()} aria-label="Product link" />
        <a className="btn pink block" href={`https://wa.me/?text=${encodeURIComponent(`${shareText}
${shareUrl}`)}`} target="_blank" rel="noopener noreferrer">WhatsApp</a>
        <button type="button" className="btn ghost block" onClick={copyLink}>Copy link</button>
      </div></Modal>}
      {zoom && <Modal onClose={() => setZoom(null)}><img src={zoom} alt="" style={{ maxHeight: '92vh' }} /></Modal>}
    </div>
  );
}
