import { useEffect, useRef, useState } from 'react';
import { Link, Route, Routes, useNavigate, useParams } from 'react-router-dom';
import { api, inr } from '../api.js';
import PhotoSorter from './PhotoSorter.jsx';

const SLEEVE_OPTIONS = ['Sleeveless', 'Short Sleeves', '3/4 Sleeves', 'Full Sleeves'];
const SIZE_PRESETS = ['XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL'];

function List() {
  const [d, setD] = useState(null); const [q, setQ] = useState(''); const [page, setPage] = useState(1);
  const load = () => api(`/admin/products?q=${encodeURIComponent(q)}&page=${page}`).then(setD);
  useEffect(() => { load(); }, [page]); // eslint-disable-line
  const del = async (p) => { if (!window.confirm(`Permanently delete "${p.title}" (${p.color || 'no colour'}) and its photos? This cannot be undone. Past orders keep their own record of the item.`)) return; try { await api('/admin/products/' + p.id, { method: 'DELETE' }); load(); } catch (e) { alert(e.message); } };
  return (
    <>
      <div className="adm-top"><h1>Products</h1><Link to="/admin/products/new" className="abtn">+ Add product</Link></div>
      <div className="card">
        <form onSubmit={e => { e.preventDefault(); setPage(1); load(); }} style={{ marginBottom: 14, display: 'flex', gap: 8 }}><input className="input" style={{ maxWidth: 320 }} placeholder="Search products" value={q} onChange={e => setQ(e.target.value)} /><button className="abtn sec">Search</button></form>
        {!d ? <div className="spinner" /> : <div className="tbl-wrap"><table className="t"><thead><tr><th></th><th>Product</th><th>Colour</th><th>Category</th><th>Price</th><th>Stock</th><th>Status</th><th></th></tr></thead><tbody>
          {d.items.map(p => <tr key={p.id}><td>{p.image && <img className="thumb" src={p.image} alt="" />}</td><td><b>{p.title}</b><div className="muted small">Design {p.style_code}</div></td><td>{p.color || '—'}</td><td>{p.category}</td><td>{inr(p.price)} <s className="muted">{inr(p.mrp)}</s></td><td>{p.stock}</td><td>{p.is_active ? <span className="green">Live</span> : <span className="muted">Hidden</span>}{p.is_featured ? ' ★' : ''}</td>
            <td style={{ whiteSpace: 'nowrap' }}><Link className="abtn sec sm" to={'/admin/products/' + p.id}>Edit (all colours)</Link> <button className="abtn red sm" onClick={() => del(p)}>Delete</button></td></tr>)}
          {!d.items.length && <tr><td colSpan="8" className="muted">No products yet. Click "Add product".</td></tr>}</tbody></table></div>}
        {d && d.pages > 1 && <div className="pager"><button disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</button><button className="on">{page}/{d.pages}</button><button disabled={page >= d.pages} onClick={() => setPage(page + 1)}>›</button></div>}
      </div>
    </>
  );
}

const newColour = (sizes) => ({ color: '', images: [], video: '', is_active: true, variants: [...new Set(sizes || SIZE_PRESETS.slice(1, 6))].map(s => ({ size: s, sleeve: '', sku: '', stock: 0 })) });
const EMPTY = { title: '', category_id: '', brand: 'AASMA', description: '', details: 'Fabric: \nCare: Dry clean only\nFit: Regular\nSleeve: ', gender: 'women', mrp: '', price: '', gst_percent: 5, hsn_code: '6204', weight_grams: 500, size_chart: '', is_active: true, is_featured: false };

function Form() {
  const { id } = useParams(); const nav = useNavigate(); const chartRef = useRef(); const fileRef = useRef(); const vidRef = useRef();
  const [f, setF] = useState(id === 'new' ? EMPTY : null);
  const [colours, setColours] = useState(id === 'new' ? [newColour()] : null);
  const [styleCode, setStyleCode] = useState(null);
  const [tab, setTab] = useState(0);
  const [vidBusy, setVidBusy] = useState(false); // hooks must stay above the early return below
  const [cats, setCats] = useState([]); const [busy, setBusy] = useState(false); const [err, setErr] = useState('');

  useEffect(() => {
    api('/admin/categories').then(r => setCats(r.items));
    if (id === 'new') return;
    (async () => {
      const r = await api('/admin/products/' + id); const p = r.product;
      const shared = (x) => ({ ...x, mrp: x.mrp / 100, price: x.price / 100, is_active: !!+x.is_active, is_featured: !!+x.is_featured, size_chart: x.size_chart || '', description: x.description || '', details: x.details || '' });
      if (p.style_code) {
        const d = await api('/admin/designs/' + p.style_code);
        setF({ ...shared(d.shared), is_active: d.colours.some(c => c.is_active) }); setStyleCode(d.style_code);
        setColours(d.colours.map(c => ({ ...c, color: c.color || '', video: c.video || '' })));
        setTab(Math.max(0, d.colours.findIndex(c => c.id === +id)));
      } else { setF(shared(p)); setColours([{ id: p.id, color: p.color || '', images: p.images, video: p.video || '', is_active: !!+p.is_active, variants: p.variants }]); }
    })();
  }, [id]);
  if (!f || !colours) return <div className="spinner" />;

  const set = (k, v) => setF(x => ({ ...x, [k]: v }));
  const cur = colours[tab] || colours[0];
  const setCur = (patch) => setColours(cs => cs.map((c, i) => i === tab ? { ...c, ...patch } : c));
  const activeSleeves = SLEEVE_OPTIONS.filter(sl => cur.variants.some(v => v.sleeve === sl));
  const sizeList = [...new Set(cur.variants.map(v => v.size).filter(Boolean))];
  const toggleSleeve = (sl) => {
    if (activeSleeves.includes(sl)) { // turn off: last one goes back to plain sizes, otherwise its rows are removed
      setCur({ variants: activeSleeves.length === 1 ? cur.variants.map(v => v.sleeve === sl ? { ...v, sleeve: '' } : v) : cur.variants.filter(v => v.sleeve !== sl) });
    } else if (!activeSleeves.length) { // first sleeve: existing sizes (and their stock) become this sleeve
      setCur({ variants: cur.variants.map(v => ({ ...v, sleeve: sl })) });
    } else { // another sleeve: same sizes, stock 0 to fill in
      setCur({ variants: [...cur.variants, ...sizeList.map(sz => ({ size: sz, sleeve: sl, sku: '', stock: 0 }))] });
    }
  };
  const addSize = (sz) => setCur({ variants: [...cur.variants, ...(activeSleeves.length ? activeSleeves : ['']).map(sl => ({ size: sz, sleeve: sl, sku: '', stock: 0 }))] });
  const setVar = (i, k, v) => setCur({ variants: cur.variants.map((r, n) => n === i ? { ...r, [k]: v } : r) });
  const upload = async (files, kind = 'products') => {
    const urls = [];
    for (const file of files) { const form = new FormData(); form.append('file', file); form.append('kind', kind); try { urls.push((await api('/admin/upload', { method: 'POST', form })).url); } catch (e) { setErr(e.message); } }
    return urls;
  };
  const uploadVideo = async (file) => {
    if (!file) return; setErr(''); setVidBusy(true);
    try { const form = new FormData(); form.append('file', file); const r = await api('/admin/upload-video', { method: 'POST', form }); setCur({ video: r.url }); }
    catch (e) { setErr(e.message); } finally { setVidBusy(false); }
  };
  const addColour = () => { setColours(cs => [...cs, newColour(cur.variants.map(v => v.size))]); setTab(colours.length); };
  const removeColour = (i) => {
    if (colours.length === 1) return alert('A product needs at least one colour.');
    if (!window.confirm(`Remove colour "${colours[i].color || 'this colour'}"? It will be hidden from the store.`)) return;
    setColours(cs => cs.filter((_, n) => n !== i)); setTab(0);
  };

  const save = async (e) => {
    e.preventDefault(); setErr('');
    const missing = colours.findIndex(c => !c.color.trim());
    if (missing >= 0) { setTab(missing); return setErr('Give every colour a name (e.g. Maroon, Navy Blue).'); }
    const noImg = colours.findIndex(c => !c.images.length);
    if (noImg >= 0) { setTab(noImg); return setErr(`Upload at least one photo for the colour "${colours[noImg].color}".`); }
    setBusy(true);
    try {
      const body = { ...f, mrp: Math.round(Number(f.mrp) * 100), price: Math.round(Number(f.price) * 100), category_id: Number(f.category_id), weight_grams: Number(f.weight_grams), gst_percent: Number(f.gst_percent),
        colours: colours.map(c => ({ id: c.id, color: c.color.trim(), images: c.images, video: c.video || '', is_active: !!f.is_active, variants: c.variants.filter(v => v.size.trim()).map(v => ({ ...v, stock: Number(v.stock) || 0 })) })) };
      if (styleCode) await api('/admin/designs/' + styleCode, { method: 'PUT', body }); else await api('/admin/designs', { method: 'POST', body });
      nav('/admin/products');
    } catch (ex) { setErr(ex.message); window.scrollTo(0, 0); } finally { setBusy(false); }
  };
  const rootCats = cats.filter(c => !c.parent_id);
  const off = f.mrp && f.price ? Math.round((f.mrp - f.price) * 100 / f.mrp) : 0;

  return (
    <form onSubmit={save}>
      <div className="adm-top"><h1>{id === 'new' ? 'Add product' : 'Edit product'}</h1><div style={{ display: 'flex', gap: 8 }}><Link to="/admin/products" className="abtn sec">Cancel</Link><button className="abtn" disabled={busy}>{busy ? 'Saving…' : 'Save product'}</button></div></div>
      {err && <div className="card" style={{ borderLeft: '4px solid var(--red)', color: 'var(--red)' }}>{err}</div>}

      <div className="card"><h3>Basic details <span className="muted small">(shared by all colours)</span></h3>
        <div className="form-grid">
          <div className="field full"><label>Title *</label><input className="input" value={f.title} onChange={e => set('title', e.target.value)} required maxLength={200} placeholder="e.g. Women Brocade Kurta Set" /></div>
          <div className="field"><label>Category *</label><select className="input" value={f.category_id} onChange={e => set('category_id', e.target.value)} required><option value="">Select category</option>
            {rootCats.map(r => <optgroup key={r.id} label={r.name}><option value={r.id}>{r.name} (all)</option>{cats.filter(c => c.parent_id === r.id).map(c => <option key={c.id} value={c.id}>{c.name}</option>)}</optgroup>)}</select></div>
          <div className="field"><label>Brand</label><input className="input" value={f.brand} onChange={e => set('brand', e.target.value)} /></div>
          <div className="field"><label>Gender</label><select className="input" value={f.gender} onChange={e => set('gender', e.target.value)}>{['women', 'men', 'kids', 'unisex'].map(g => <option key={g}>{g}</option>)}</select></div>
          <div className="field full"><label>Description</label><textarea className="input" rows={4} value={f.description} onChange={e => set('description', e.target.value)} /></div>
          <div className="field full"><label>Specifications (one per line, "Name: value")</label><textarea className="input" rows={5} value={f.details} onChange={e => set('details', e.target.value)} /></div>
        </div></div>

      <div className="card"><h3>Pricing & shipping</h3>
        <div className="form-grid">
          <div className="field"><label>MRP (₹) *</label><input className="input" type="number" min="1" step="1" value={f.mrp} onChange={e => set('mrp', e.target.value)} required /></div>
          <div className="field"><label>Selling price (₹) * {off > 0 && <span className="green">{off}% OFF</span>}</label><input className="input" type="number" min="1" step="1" value={f.price} onChange={e => set('price', e.target.value)} required /></div>
          <div className="field"><label>GST %</label><input className="input" type="number" step="0.5" value={f.gst_percent} onChange={e => set('gst_percent', e.target.value)} /></div>
          <div className="field"><label>HSN code</label><input className="input" value={f.hsn_code} onChange={e => set('hsn_code', e.target.value)} /></div>
          <div className="field"><label>Packed weight (grams)</label><input className="input" type="number" min="50" value={f.weight_grams} onChange={e => set('weight_grams', e.target.value)} /></div>
        </div></div>

      <div className="card"><h3>Colours available <span className="muted small">(customers pick a colour on the product page; each colour has its own photos and stock)</span></h3>
        <div className="tabs">
          {colours.map((c, i) => <button type="button" key={i} className={tab === i ? 'on' : ''} onClick={() => setTab(i)}>{c.color.trim() || `Colour ${i + 1}`}{c.images.length ? '' : ' ⚠'}</button>)}
          <button type="button" onClick={addColour} style={{ borderStyle: 'dashed', color: 'var(--brand)', fontWeight: 700 }}>+ Add colour</button>
        </div>
        <div className="field" style={{ maxWidth: 360 }}><label>Colour name * (one colour only, e.g. Maroon)</label>
          <div style={{ display: 'flex', gap: 8 }}><input className="input" value={cur.color} onChange={e => setCur({ color: e.target.value })} placeholder="Maroon" maxLength={60} />
            {colours.length > 1 && <button type="button" className="abtn red sm" onClick={() => removeColour(tab)}>Remove</button>}</div></div>
        {/,|&|\band\b/i.test(cur.color) && <div className="err-text" style={{ marginBottom: 10 }}>This looks like more than one colour. Put one colour per tab and use “+ Add colour” for the others.</div>}

        <div className="field"><label>Photos for {cur.color.trim() || 'this colour'} <span className="muted">(drag to change the order; the first photo is the main one. On a phone, press and hold, then drag. Press “Save product” when done.)</span></label>
          <PhotoSorter key={tab} images={cur.images} onChange={images => setCur({ images })}>
            <div className="drop" onClick={() => fileRef.current.click()}>+ Upload</div>
            <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp" multiple hidden onChange={async e => { const el = e.target; const u = await upload([...el.files]); el.value = ''; setColours(cs => cs.map((c, i) => i === tab ? { ...c, images: [...c.images, ...u] } : c)); /* latest list: photos may have been re-ordered while uploading */ }} />
          </PhotoSorter></div>

        <div className="field"><label>Video for {cur.color.trim() || 'this colour'} <span className="muted">(optional, MP4 / WebM / MOV, up to 40 MB; shown after the photos)</span></label>
          <div style={{ display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap' }}>
            {cur.video && <video src={cur.video} controls muted playsInline preload="metadata" style={{ height: 150, borderRadius: 6, background: '#000' }} />}
            <button type="button" className="abtn sec sm" disabled={vidBusy} onClick={() => vidRef.current.click()}>{vidBusy ? 'Uploading…' : cur.video ? 'Replace video' : '+ Upload video'}</button>
            {cur.video && <button type="button" className="abtn sec sm" onClick={() => setCur({ video: '' })}>Remove video</button>}
            <input ref={vidRef} type="file" accept="video/mp4,video/webm,video/quicktime" hidden onChange={e => { uploadVideo(e.target.files[0]); e.target.value = ''; }} />
          </div></div>

        <div className="field"><label>Sleeve options (optional) - customers pick one, just like a size</label>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 6 }}>{SLEEVE_OPTIONS.map(sl => <button type="button" key={sl} className={'abtn sm' + (activeSleeves.includes(sl) ? '' : ' sec')} onClick={() => toggleSleeve(sl)}>{activeSleeves.includes(sl) ? '✓ ' : '+ '}{sl}</button>)}</div>
          <div className="muted small">Each sleeve keeps its own stock for every size. Leave all off if this dress has one sleeve style.</div></div>
        <div className="field"><label>Sizes & stock for {cur.color.trim() || 'this colour'}</label>
          {cur.variants.map((v, i) => <div className="vrow" key={i}><input className="input" placeholder="Size" value={v.size} onChange={e => setVar(i, 'size', e.target.value.toUpperCase())} maxLength={20} />{activeSleeves.length > 0 && <span className="small bold" style={{ alignSelf: 'center', whiteSpace: 'nowrap' }}>{v.sleeve}</span>}<input className="input" placeholder="SKU (optional)" value={v.sku || ''} onChange={e => setVar(i, 'sku', e.target.value)} /><input className="input" type="number" min="0" placeholder="Stock" value={v.stock} onChange={e => setVar(i, 'stock', e.target.value)} /><button type="button" onClick={() => setCur({ variants: cur.variants.filter((_, n) => n !== i) })} aria-label="Remove size">✕</button></div>)}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>{SIZE_PRESETS.filter(s => !cur.variants.some(v => v.size === s)).map(s => <button type="button" key={s} className="abtn sec sm" onClick={() => addSize(s)}>+ {s}</button>)}<button type="button" className="abtn sec sm" onClick={() => setCur({ variants: [...cur.variants, ...(activeSleeves.length ? activeSleeves : ['']).map(sl => ({ size: '', sleeve: sl, sku: '', stock: 0 }))] })}>+ Custom size</button></div></div>
      </div>

      <div className="card"><h3>Size chart & visibility</h3>
        <div className="field"><label>Size chart image (optional - defaults to the AASMA women's chart)</label>
          <div style={{ display: 'flex', gap: 10, alignItems: 'center' }}>{f.size_chart && <img src={f.size_chart} alt="" style={{ height: 60 }} />}<button type="button" className="abtn sec sm" onClick={() => chartRef.current.click()}>Upload chart</button>{f.size_chart && <button type="button" className="abtn sec sm" onClick={() => set('size_chart', '')}>Use default</button>}</div>
          <input ref={chartRef} type="file" accept="image/*" hidden onChange={async e => { const [u] = await upload([...e.target.files], 'charts'); if (u) set('size_chart', u); e.target.value = ''; }} /></div>
        <label style={{ display: 'block', marginBottom: 8 }}><input type="checkbox" checked={f.is_active} onChange={e => set('is_active', e.target.checked)} /> Visible on store</label>
        <label><input type="checkbox" checked={f.is_featured} onChange={e => set('is_featured', e.target.checked)} /> Featured ("Best of AASMA" on home page)</label></div>
    </form>
  );
}

export default function ProductsAdmin() {
  return <Routes><Route index element={<List />} /><Route path=":id" element={<Form />} /></Routes>;
}
