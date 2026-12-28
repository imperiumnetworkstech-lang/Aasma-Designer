import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { inr } from '../api.js';
import { useApp } from '../store.jsx';

export const Icon = {
  search: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="11" cy="11" r="7" /><path d="M20 20l-4-4" /></svg>,
  user: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="8" r="4" /><path d="M4 21c0-4 4-6 8-6s8 2 8 6" /></svg>,
  heart: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 21s-8-5.5-8-11a4.5 4.5 0 018-2.8A4.5 4.5 0 0120 10c0 5.5-8 11-8 11z" /></svg>,
  heartOn: <svg viewBox="0 0 24 24" fill="#4f9400" stroke="#4f9400" strokeWidth="2"><path d="M12 21s-8-5.5-8-11a4.5 4.5 0 018-2.8A4.5 4.5 0 0120 10c0 5.5-8 11-8 11z" /></svg>,
  bag: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M5 8h14l-1 13H6L5 8z" /><path d="M9 8V6a3 3 0 016 0v2" /></svg>,
  menu: <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" strokeWidth="2"><path d="M3 6h18M3 12h18M3 18h18" /></svg>,
};

export function Spinner() { return <div className="spinner" aria-label="Loading" />; }

export function Toasts() {
  const { toasts } = useApp();
  return <div className="toasts" role="status">{toasts.map(t => <div key={t.id} className={'toast ' + t.kind}>{t.msg}</div>)}</div>;
}

export function Modal({ onClose, children, className = '' }) {
  useEffect(() => {
    const h = (e) => e.key === 'Escape' && onClose();
    document.addEventListener('keydown', h); document.body.style.overflow = 'hidden';
    return () => { document.removeEventListener('keydown', h); document.body.style.overflow = ''; };
  }, [onClose]);
  return (
    <div className="modal-bg" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div className={'modal ' + className} role="dialog" aria-modal="true"><button className="x" onClick={onClose} aria-label="Close">×</button>{children}</div>
    </div>
  );
}

export function Stars({ value }) { return <span>{value.toFixed(1)}</span>; }

export function ProductCard({ p }) {
  const { wish, toggleWish } = useApp();
  const on = wish.has(p.id);
  const [img1, img2] = p.images;
  return (
    <Link to={`/p/${p.slug}`} className="pcard">
      <div className="pimg">
        {img1 ? <img src={img1} alt={p.title} loading="lazy" onError={(e) => { e.currentTarget.style.visibility = 'hidden'; }} /> : null}
        {img2 ? <img className="second" src={img2} alt="" loading="lazy" onError={(e) => { e.currentTarget.style.visibility = 'hidden'; }} /> : null}
        {!p.in_stock && <div className="oos">OUT OF STOCK</div>}
        {p.rating_count > 0 && <div className="rating-chip">{p.rating.toFixed(1)} <i>★</i><em>{p.rating_count}</em></div>}
      </div>
      <div className="pinfo">
        <div className="pbrand">{p.brand}</div>
        <div className="ptitle">{p.title}</div>
        <div className="pprice"><b>{inr(p.price)}</b>{p.mrp > p.price && <><s>{inr(p.mrp)}</s><span className="off">({p.discount_percent}% OFF)</span></>}</div>
      </div>
      <div className="hover-panel" onClick={(e) => { e.preventDefault(); }}>
        <button className={'wish-btn' + (on ? ' on' : '')} onClick={(e) => { e.preventDefault(); e.stopPropagation(); toggleWish(p.id); }}>
          <span style={{ width: 16, height: 16, display: 'inline-block' }}>{on ? Icon.heartOn : Icon.heart}</span> {on ? 'Wishlisted' : 'Wishlist'}
        </button>
        {p.sizes.length > 0 && <div className="sizes-hint">Sizes: {p.sizes.join(', ')}</div>}
      </div>
    </Link>
  );
}

export function Carousel({ slides }) {
  const [i, setI] = useState(0);
  const timer = useRef();
  useEffect(() => {
    if (slides.length < 2) return;
    timer.current = setInterval(() => setI(x => (x + 1) % slides.length), 5000);
    return () => clearInterval(timer.current);
  }, [slides.length]);
  if (!slides.length) return null;
  const go = (n) => { clearInterval(timer.current); setI((n + slides.length) % slides.length); };
  return (
    <div className="carousel">
      <div className="carousel-track" style={{ transform: `translateX(-${i * 100}%)` }}>
        {slides.map((s, n) => {
          const img = <img src={s.image} alt={s.title} loading={n ? 'lazy' : 'eager'} />;
          return <div className="carousel-slide" key={s.id}>{s.link ? <Link to={s.link}>{img}</Link> : img}</div>;
        })}
      </div>
      {slides.length > 1 && <>
        <button className="c-btn l" onClick={() => go(i - 1)} aria-label="Previous">‹</button>
        <button className="c-btn r" onClick={() => go(i + 1)} aria-label="Next">›</button>
        <div className="dots">{slides.map((_, n) => <button key={n} className={'dot' + (n === i ? ' on' : '')} onClick={() => go(n)} aria-label={'Slide ' + (n + 1)} />)}</div>
      </>}
    </div>
  );
}

export function Pager({ page, pages, onChange }) {
  if (pages <= 1) return null;
  const list = []; for (let n = 1; n <= pages; n++) if (n === 1 || n === pages || Math.abs(n - page) <= 2) list.push(n);
  return <div className="pager">{list.map((n, k) => <button key={n} className={n === page ? 'on' : ''} onClick={() => onChange(n)}>{list[k - 1] && n - list[k - 1] > 1 ? '… ' : ''}{n}</button>)}</div>;
}

export function ProductSkeletons({ n = 8 }) {
  return <div className="grid">{Array.from({ length: n }).map((_, i) => <div key={i}><div className="skeleton" style={{ aspectRatio: '3/4' }} /><div className="skeleton" style={{ height: 14, margin: '10px 0 6px', width: '60%' }} /><div className="skeleton" style={{ height: 12, width: '40%' }} /></div>)}</div>;
}

const DEFAULT_TITLE = 'AASMA - Elegance in every thread | Online Ethnic Wear Shopping';
const DEFAULT_DESC = 'Shop kurta sets, anarkalis and brocade collections online at AASMA. Easy returns across India.';
const PRIVATE_PATHS = ['/bag', '/checkout', '/orders', '/order-success', '/account', '/login', '/wishlist', '/search', '/admin'];
function setMeta(attr, key, content) {
  let el = document.head.querySelector(`meta[${attr}="${key}"]`);
  if (!content) { if (el) el.remove(); return; }
  if (!el) { el = document.createElement('meta'); el.setAttribute(attr, key); document.head.appendChild(el); }
  el.setAttribute('content', content);
}
/** Per-page SEO: title, description, canonical, Open Graph / Twitter tags, robots and JSON-LD. Private pages are always noindex. */
export function useSeo({ title, description, image, type = 'website', jsonLd } = {}) {
  const ld = jsonLd ? JSON.stringify(jsonLd) : '';
  useEffect(() => {
    const path = window.location.pathname;
    const fullTitle = title ? `${title} | AASMA` : DEFAULT_TITLE;
    const desc = (description || DEFAULT_DESC).replace(/\s+/g, ' ').trim().slice(0, 300);
    const url = window.location.origin + path;
    const img = image ? (image.startsWith('http') ? image : window.location.origin + image) : window.location.origin + '/img/logo/aasma-logo.png';
    document.title = fullTitle;
    setMeta('name', 'description', desc);
    setMeta('name', 'robots', PRIVATE_PATHS.some(p => path === p || path.startsWith(p + '/')) ? 'noindex,nofollow' : 'index,follow,max-image-preview:large');
    let can = document.head.querySelector('link[rel="canonical"]');
    if (!can) { can = document.createElement('link'); can.rel = 'canonical'; document.head.appendChild(can); }
    can.href = url;
    setMeta('property', 'og:title', fullTitle); setMeta('property', 'og:description', desc); setMeta('property', 'og:url', url);
    setMeta('property', 'og:image', img); setMeta('property', 'og:type', type); setMeta('property', 'og:site_name', 'AASMA');
    setMeta('name', 'twitter:card', 'summary_large_image'); setMeta('name', 'twitter:title', fullTitle); setMeta('name', 'twitter:description', desc); setMeta('name', 'twitter:image', img);
    let s = document.getElementById('seo-jsonld');
    if (ld) { if (!s) { s = document.createElement('script'); s.id = 'seo-jsonld'; s.type = 'application/ld+json'; document.head.appendChild(s); } s.textContent = ld; } else if (s) s.remove();
  }, [title, description, image, type, ld]);
}
export function usePageTitle(t) { useSeo({ title: t }); }
