import { useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../api.js';
import { useApp } from '../store.jsx';
import { trackContact, trackPage } from '../tracking.js';
import { Icon, Modal, Toasts } from './Common.jsx';

function SearchBox({ mobile }) {
  const nav = useNavigate(); const [sp] = useSearchParams();
  const [q, setQ] = useState(sp.get('q') || '');
  const go = (e) => { e.preventDefault(); if (q.trim()) nav('/search?q=' + encodeURIComponent(q.trim())); };
  return (
    <form className="search" onSubmit={go} role="search">
      <span style={{ width: 18, height: 18, color: '#696e79' }}>{Icon.search}</span>
      <input value={q} onChange={e => setQ(e.target.value)} placeholder="Search for kurta sets, anarkali, brocade…" aria-label="Search" maxLength={60} />
    </form>
  );
}

function Header({ cats }) {
  const { user, bagCount, wish, logout, goLogin } = useApp();
  const [menu, setMenu] = useState(false);
  const [profile, setProfile] = useState(false);
  const loc = useLocation();
  useEffect(() => { setMenu(false); setProfile(false); }, [loc.pathname]);
  const nav = useNavigate();
  return (
    <>
      <header className="header">
        <div className="header-in">
          <button className="burger" onClick={() => setMenu(true)} aria-label="Menu">{Icon.menu}</button>
          <Link to="/" className="logo" aria-label="AASMA home"><img src="/img/logo/aasma-logo.png" alt="AASMA" /></Link>
          <nav className="nav">
            {cats.map(c => (
              <div className="nav-item" key={c.id}>
                <Link to={`/shop/${c.slug}`} style={{ display: 'flex', alignItems: 'center', height: '100%' }}>{c.name}</Link>
                {c.children.length > 0 && (
                  <div className="mega">
                    <div><h4>{c.name}</h4>{c.children.map(k => <Link key={k.id} to={`/shop/${k.slug}`}>{k.name}</Link>)}<Link to={`/shop/${c.slug}`} className="link">View all</Link></div>
                  </div>
                )}
              </div>
            ))}
          </nav>
          <SearchBox />
          <div className="header-actions" style={{ marginLeft: 'auto' }}>
            <div className="h-act" style={{ cursor: 'pointer' }} onClick={() => user && !user.is_guest ? nav('/account') : goLogin()} onMouseEnter={() => user && !user.is_guest && setProfile(true)} onMouseLeave={() => setProfile(false)}>
              {Icon.user}<span>Profile</span>
              {profile && user && !user.is_guest && (
                <div style={{ position: 'absolute', top: 78, right: 0, width: 230, background: '#fff', boxShadow: '0 8px 16px rgba(0,0,0,.15)', padding: 16, textAlign: 'left', zIndex: 70, fontWeight: 400 }}>
                  <div className="bold" style={{ fontSize: 15 }}>Hello {user.name || 'there'}</div>
                  <div className="muted small" style={{ marginBottom: 10 }}>{user.email || user.phone}</div>
                  <hr style={{ border: 0, borderTop: '1px solid #eee' }} />
                  <Link to="/orders" style={{ display: 'block', padding: '8px 0' }}>Orders</Link>
                  <Link to="/wishlist" style={{ display: 'block', padding: '8px 0' }}>Wishlist</Link>
                  <Link to="/account" style={{ display: 'block', padding: '8px 0' }}>Profile & Addresses</Link>
                  <Link to="/account" style={{ display: 'block', padding: '8px 0' }}>Loyalty points: <b style={{ color: 'var(--brand)' }}>{user.loyalty_points || 0}</b></Link>
                  <hr style={{ border: 0, borderTop: '1px solid #eee' }} />
                  <button onClick={() => { logout(); nav('/'); }} style={{ padding: '8px 0', fontWeight: 400 }}>Logout</button>
                </div>
              )}
            </div>
            <Link to="/wishlist" className="h-act" onClick={(e) => { if (!user) { e.preventDefault(); goLogin(); } }}>{Icon.heart}<span>Wishlist</span>{wish.size > 0 && <i className="badge">{wish.size}</i>}</Link>
            <Link to="/bag" className="h-act">{Icon.bag}<span>Bag</span>{bagCount > 0 && <i className="badge">{bagCount}</i>}</Link>
          </div>
        </div>
      </header>
      <div className="mobile-search"><SearchBox mobile /></div>
      {menu && <>
        <div className="drawer-bg" onClick={() => setMenu(false)} />
        <aside className="drawer">
          <img src="/img/logo/aasma-logo.png" alt="AASMA" style={{ height: 70, margin: '0 auto 10px' }} />
          {cats.map(c => c.children.length ? (
            <details key={c.id}><summary>{c.name}</summary><Link to={`/shop/${c.slug}`}>All {c.name}</Link>{c.children.map(k => <Link key={k.id} to={`/shop/${k.slug}`}>{k.name}</Link>)}</details>
          ) : <Link key={c.id} to={`/shop/${c.slug}`}>{c.name}</Link>)}
          <Link to="/orders">My Orders</Link><Link to="/track">Track Order</Link><Link to="/wishlist">Wishlist</Link><Link to="/account">Account</Link>
          {user && !user.is_guest ? <a href="#logout" onClick={(e) => { e.preventDefault(); logout(); }}>Logout</a> : <a href="#login" onClick={(e) => { e.preventDefault(); setMenu(false); goLogin(); }}>Login / Signup</a>}
        </aside>
      </>}
    </>
  );
}

function Footer() {
  return (
    <footer className="footer"><div className="container">
      <div className="f-cols">
        <div><img src="/img/logo/aasma-logo.png" alt="AASMA" style={{ height: 90, width: 190, objectFit: 'cover' }} /><p className="muted" style={{ marginTop: 8 }}>Elegance in every thread. Handpicked ethnic wear delivered to your door.</p></div>
        <div><h6>Shop</h6><Link to="/shop/kurta-sets">Kurta Sets</Link><Link to="/shop/anarkali">Anarkali</Link><Link to="/shop/brocade">Brocade Collection</Link><Link to="/shop/new-arrivals">New Arrivals</Link></div>
        <div><h6>Customer Policies</h6><Link to="/track">Track Order</Link><Link to="/page/contact">Contact Us</Link><Link to="/page/shipping">Shipping Policy</Link><Link to="/page/returns">Returns & Refunds</Link><Link to="/page/privacy">Privacy Policy</Link><Link to="/page/terms">Terms of Use</Link></div>
        <div><h6>Safe & Secure</h6><p className="muted">100% secure payments via Razorpay (UPI, cards, netbanking, wallets). Delivered by Delhivery with live tracking.</p></div>
      </div>
      <div className="f-bottom"><span>© {new Date().getFullYear()} AASMA. All rights reserved.</span><span>In case of any concern, <Link to="/page/contact" className="link">contact us</Link></span></div>
    </div></footer>
  );
}

function WhatsAppButton() {
  const { cfg } = useApp(); const loc = useLocation();
  if (!cfg?.whatsapp) return null;
  const onProduct = loc.pathname.startsWith('/p/');
  const text = onProduct ? `Hi AASMA, I want to know about this: ${window.location.origin}${loc.pathname}` : 'Hi AASMA, I need help with an order or product.';
  return (
    <a className={'wa-fab' + (onProduct ? ' up' : '')} href={`https://wa.me/${cfg.whatsapp}?text=${encodeURIComponent(text)}`} target="_blank" rel="noopener noreferrer" onClick={trackContact} aria-label="Chat with us on WhatsApp">
      <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M3.5 20.5l1.3-4.4A8.5 8.5 0 1 1 8 19.3z" /><path d="M9 9.2c0 3 2.8 5.8 5.8 5.8l1.2-1.6-2-1-.9.8c-1-.5-1.8-1.3-2.3-2.3l.8-.9-1-2z" /></svg>
      <span>Chat with us</span>
    </a>
  );
}

export default function Layout() {
  const { cfg, freeText } = useApp();
  const [cats, setCats] = useState([]);
  const loc = useLocation();
  useEffect(() => { api('/categories').then(r => setCats(r.categories)).catch(() => {}); }, []);
  useEffect(() => { window.scrollTo(0, 0); }, [loc.pathname]);
  useEffect(() => { if (cfg) trackPage(loc.pathname); }, [loc.pathname, !!cfg]); // eslint-disable-line
  return (
    <>
      <div className="promo-bar">{!cfg ? '\u00a0' : cfg.promo_text || <>{freeText && freeText.toUpperCase() + ' · '}{cfg.cod?.enabled ? 'CASH ON DELIVERY · ' : ''}EASY RETURNS</>}</div>
      <Header cats={cats} />
      <main style={{ minHeight: '60vh' }}><Outlet /></main>
      <Footer />
      <WhatsAppButton />
      <Toasts />
    </>
  );
}
