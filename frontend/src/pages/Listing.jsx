import { useEffect, useMemo, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { api } from '../api.js';
import { Pager, ProductCard, ProductSkeletons, useSeo } from '../components/Common.jsx';

const SORTS = [['popular', 'Recommended'], ['new', "What's New"], ['discount', 'Better Discount'], ['price_desc', 'Price: High to Low'], ['price_asc', 'Price: Low to High'], ['rating', 'Customer Rating']];
const PRICES = [['0-999', 'Under ₹1,000'], ['1000-1999', '₹1,000 - ₹1,999'], ['2000-3999', '₹2,000 - ₹3,999'], ['4000-', '₹4,000 & above']];
const DISCOUNTS = [10, 20, 30, 40, 50, 60];
const COLORS = { red: '#d32f2f', pink: '#ff3f6c', blue: '#1e88e5', navy: '#1a237e', green: '#2e7d32', yellow: '#fdd835', black: '#111', white: '#fff', maroon: '#800000', purple: '#7b1fa2', orange: '#fb8c00', grey: '#9e9e9e', beige: '#d7c4a3', gold: '#d4af37', brown: '#6d4c41', multi: 'linear-gradient(135deg,red,yellow,green,blue)' };

export default function Listing({ search }) {
  const { slug } = useParams();
  const [sp, setSp] = useSearchParams();
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [open, setOpen] = useState(false);
  const qs = sp.toString();
  const q = sp.get('q');
  const catName = data?.category?.name;
  useSeo(search ? { title: q ? `Search: ${q}` : 'Search' } : {
    title: catName ? `Buy ${catName} Online` : 'Shop',
    description: catName ? `Shop ${catName} online at AASMA - latest designs, great prices and easy returns.` : undefined,
    image: data?.items?.[0]?.images?.[0],
  });

  useEffect(() => {
    const ctl = new AbortController(); setLoading(true);
    const p = new URLSearchParams(sp); if (slug) p.set('category', slug);
    api('/products?' + p.toString(), { signal: ctl.signal }).then(d => { setData(d); setLoading(false); }).catch(e => { if (e.name !== 'AbortError') { setData({ items: [], total: 0, pages: 0, facets: {} }); setLoading(false); } });
    return () => ctl.abort();
  }, [qs, slug]); // eslint-disable-line

  const list = (k) => (sp.get(k) ? sp.get(k).split(',') : []);
  const set = (k, v) => { const n = new URLSearchParams(sp); v === null || v === '' || (Array.isArray(v) && !v.length) ? n.delete(k) : n.set(k, Array.isArray(v) ? v.join(',') : v); n.delete('page'); setSp(n, { replace: true }); };
  const toggle = (k, v) => { const c = list(k); set(k, c.includes(v) ? c.filter(x => x !== v) : [...c, v]); };
  const priceVal = sp.get('min') || sp.get('max') ? `${sp.get('min') || 0}-${sp.get('max') || ''}` : '';
  const setPrice = (v) => { const n = new URLSearchParams(sp); n.delete('page'); if (!v || v === priceVal) { n.delete('min'); n.delete('max'); } else { const [a, b] = v.split('-'); a ? n.set('min', a) : n.delete('min'); b ? n.set('max', b) : n.delete('max'); } setSp(n, { replace: true }); };

  const f = data?.facets || {};
  const active = useMemo(() => {
    const a = []; for (const k of ['size', 'color', 'brand']) list(k).forEach(v => a.push([k, v, v]));
    if (priceVal) a.push(['price', priceVal, PRICES.find(p => p[0] === priceVal)?.[1] || `₹${sp.get('min') || 0} - ${sp.get('max') || ''}`]);
    if (sp.get('discount')) a.push(['discount', sp.get('discount'), sp.get('discount') + '% and above']);
    if (sp.get('rating')) a.push(['rating', sp.get('rating'), sp.get('rating') + '★ & above']);
    return a;
  }, [qs]); // eslint-disable-line
  const remove = ([k, v]) => k === 'price' ? setPrice(null) : k === 'discount' || k === 'rating' ? set(k, null) : toggle(k, v);
  const clear = () => setSp(sp.get('q') ? { q: sp.get('q') } : {}, { replace: true });
  const page = Number(sp.get('page') || 1);

  return (
    <div className="container">
      <div className="crumbs"><Link to="/">Home</Link> / <b>{search ? `Search: ${q}` : data?.category?.name || slug}</b> {data && <span className="muted"> - {data.total} items</span>}</div>
      <div className="listing">
        <aside className={'filters' + (open ? ' open' : '')}>
          <div className="f-head"><span>Filters</span><span>{active.length > 0 && <button onClick={clear}>Clear all</button>} <button className="filter-toggle" style={{ display: open ? 'inline' : 'none' }} onClick={() => setOpen(false)}>✕ Close</button></span></div>
          <div className="f-group"><h5>Price</h5>{PRICES.map(([v, l]) => <label className="f-opt" key={v}><input type="checkbox" checked={priceVal === v} onChange={() => setPrice(v)} />{l}</label>)}</div>
          {f.sizes?.length > 0 && <div className="f-group"><h5>Size</h5>{f.sizes.map(s => <label className="f-opt" key={s}><input type="checkbox" checked={list('size').includes(s)} onChange={() => toggle('size', s)} />{s}</label>)}</div>}
          {f.colors?.length > 0 && <div className="f-group"><h5>Color</h5>{f.colors.map(c => <label className="f-opt" key={c}><input type="checkbox" checked={list('color').includes(c)} onChange={() => toggle('color', c)} /><span className="swatch" style={{ background: COLORS[c.toLowerCase()] || '#ddd' }} />{c}</label>)}</div>}
          {f.brands?.length > 1 && <div className="f-group"><h5>Brand</h5>{f.brands.map(c => <label className="f-opt" key={c}><input type="checkbox" checked={list('brand').includes(c)} onChange={() => toggle('brand', c)} />{c}</label>)}</div>}
          <div className="f-group"><h5>Discount Range</h5>{DISCOUNTS.map(d => <label className="f-opt" key={d}><input type="radio" name="disc" checked={sp.get('discount') === String(d)} onChange={() => set('discount', String(d))} />{d}% and above</label>)}</div>
          <div className="f-group"><h5>Customer Rating</h5>{[4, 3].map(r => <label className="f-opt" key={r}><input type="radio" name="rate" checked={sp.get('rating') === String(r)} onChange={() => set('rating', String(r))} />{r}★ & above</label>)}</div>
          <button className="btn pink block filter-toggle" style={{ marginTop: 14 }} onClick={() => setOpen(false)}>Show results</button>
        </aside>
        <section className="results">
          <div className="sortbar">
            <button className="filter-toggle" onClick={() => setOpen(true)}>Filters {active.length ? `(${active.length})` : ''}</button>
            <span />
            <label>Sort by: <select value={sp.get('sort') || 'popular'} onChange={e => set('sort', e.target.value)}>{SORTS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select></label>
          </div>
          {active.length > 0 && <div className="chips">{active.map(a => <span className="chip" key={a[0] + a[1]}>{a[2]}<button onClick={() => remove(a)} aria-label="Remove filter">✕</button></span>)}</div>}
          {loading ? <ProductSkeletons /> : data.items.length ? <div className="grid">{data.items.map(p => <ProductCard key={p.id} p={p} />)}</div> : (
            <div className="empty"><h3>No products found</h3><p className="muted">Try changing or clearing your filters.</p>{active.length > 0 && <button className="btn pink" onClick={clear}>Clear filters</button>}</div>
          )}
          {data && <Pager page={page} pages={data.pages} onChange={(n) => { const x = new URLSearchParams(sp); x.set('page', n); setSp(x); window.scrollTo(0, 0); }} />}
        </section>
      </div>
    </div>
  );
}
