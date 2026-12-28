import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, inr } from '../api.js';
import { useApp } from '../store.jsx';
import { Carousel, ProductCard, ProductSkeletons, useSeo } from '../components/Common.jsx';

function Row({ title, items, to }) {
  if (!items?.length) return null;
  return (
    <section className="section container">
      <div className="row-head"><h2 className="section-title" style={{ margin: 0, textAlign: 'left', fontSize: 20 }}>{title}</h2>{to && <Link to={to}>View all ›</Link>}</div>
      <div className="hrow">{items.map(p => <ProductCard key={p.id} p={p} />)}</div>
    </section>
  );
}

export default function Home() {
  useSeo({ jsonLd: [
    { '@context': 'https://schema.org', '@type': 'Organization', name: 'AASMA', url: window.location.origin, logo: window.location.origin + '/img/logo/aasma-logo.png' },
    { '@context': 'https://schema.org', '@type': 'WebSite', name: 'AASMA', url: window.location.origin, potentialAction: { '@type': 'SearchAction', target: window.location.origin + '/search?q={search_term_string}', 'query-input': 'required name=search_term_string' } },
  ] });
  const { cfg, freeText } = useApp();
  const [d, setD] = useState(null);
  useEffect(() => { api('/home').then(setD).catch(() => setD({ banners: [], new: [], featured: [], deals: [], categories: [], coupons: [], settings: {} })); }, []);
  if (!d) return <div className="container"><ProductSkeletons /></div>;
  const hero = d.banners.filter(b => b.position === 'hero');
  const tiles = d.categories.flatMap(c => c.children.length ? c.children : [c]);
  return (
    <>
      <Carousel slides={hero} />
      {d.coupons.length > 0 && (
        <section className="section container">
          <h2 className="section-title">Best Offers For You</h2>
          <div className="coupon-strip">{d.coupons.map(c => (
            <div key={c.code} className="coupon-card"><b>{c.code}</b><div>{c.title}</div>{c.min_order > 0 && <div className="muted small">On orders above {inr(c.min_order)}</div>}</div>
          ))}</div>
        </section>
      )}
      {tiles.length > 0 && (
        <section className="section container">
          <h2 className="section-title">Shop By Category</h2>
          <div className="cat-grid">{tiles.map(c => <Link key={c.id} to={`/shop/${c.slug}`} className={'cat-tile' + (c.image ? ' has-img' : '')}>{c.image && <img src={c.image} alt="" loading="lazy" onError={(e) => { e.currentTarget.style.display = 'none'; e.currentTarget.parentElement.classList.remove('has-img'); }} />}<span>{c.name}</span></Link>)}</div>
        </section>
      )}
      <Row title="Deals Of The Day" items={d.deals} to="/search?sort=discount" />
      <Row title="New Arrivals" items={d.new} to="/shop/new-arrivals" />
      <Row title="Best Of AASMA" items={d.featured} />
      {!d.new.length && <div className="empty container"><h3>Our collection is being curated</h3><p className="muted">Fresh styles are arriving soon. Please check back shortly.</p></div>}
      <section className="section container">
        <div className="trust">
          <div><b>{cfg?.cod?.enabled ? 'Cash on Delivery' : 'Secure Payments'}</b>{cfg?.cod?.enabled ? 'Or pay online by UPI and cards' : 'UPI, cards, netbanking via Razorpay'}</div>
          <div><b>Live Order Tracking</b>Track your parcel in real time</div>
          <div><b>Free Delivery</b>{freeText.replace(/^Free delivery o/, 'O') || 'See your bag for details'}</div>
          <div><b>Easy Returns</b>Hassle free returns on eligible items</div>
        </div>
      </section>
    </>
  );
}
