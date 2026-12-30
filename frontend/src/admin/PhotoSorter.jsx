import { useEffect, useLayoutEffect, useRef, useState } from 'react';

const HOLD_MS = 180; // touch: press and hold to pick a photo up, so a normal swipe still scrolls the page
const move = (list, from, to) => { const n = [...list]; n.splice(to, 0, ...n.splice(from, 1)); return n; };

/**
 * Photo tiles that can be dragged into any order (mouse, pen or touch; arrow keys when a tile is focused).
 * While dragging nothing re-renders: tiles are only moved with CSS transforms, and the new order is reported once on drop.
 */
export default function PhotoSorter({ images, onChange, children }) {
  const grid = useRef(null);
  const drag = useRef(null);
  const latest = useRef(null); latest.current = { images, onChange };
  const [lifted, setLifted] = useState(-1);

  const tiles = () => [...grid.current.querySelectorAll('.im')];
  const place = (el, x, y, smooth) => { el.style.transition = smooth ? 'transform .2s cubic-bezier(.2,.8,.3,1)' : 'none'; el.style.transform = x || y ? `translate3d(${x}px,${y}px,0)` : ''; };

  const stop = () => {
    const d = drag.current; if (!d) return;
    clearTimeout(d.hold); clearTimeout(d.settle); cancelAnimationFrame(d.raf); d.off(); drag.current = null; setLifted(-1);
  };
  // New order rendered (or photos added / removed / colour switched): drop every temporary offset in the same frame.
  const key = images.join('|');
  useLayoutEffect(() => { stop(); tiles().forEach(el => place(el, 0, 0, false)); }, [key]); // eslint-disable-line
  useEffect(() => stop, []); // eslint-disable-line

  const down = (e, i) => {
    if (drag.current || e.button > 0 || !e.isPrimary || e.target.closest('button') || images.length < 2) return;
    const touch = e.pointerType === 'touch';
    const d = drag.current = { from: i, to: i, on: false, x0: e.clientX, y0: e.clientY, x: e.clientX, y: e.clientY };

    const lift = () => {
      d.on = true; d.els = tiles(); d.el = d.els[i];
      d.sx = window.scrollX; d.sy = window.scrollY; d.x0 = d.x; d.y0 = d.y;
      d.slots = d.els.map(el => { const r = el.getBoundingClientRect(); return { x: r.left + d.sx, y: r.top + d.sy, w: r.width, h: r.height }; });
      setLifted(i); if (touch) navigator.vibrate?.(12);
      d.raf = requestAnimationFrame(frame);
    };
    const frame = () => {
      const edge = 70; // near the top / bottom of the screen: scroll the page along
      const v = d.y < edge ? d.y - edge : d.y > window.innerHeight - edge ? d.y - window.innerHeight + edge : 0;
      if (v) { window.scrollBy({ top: v / 5, behavior: 'instant' }); step(); }
      d.raf = requestAnimationFrame(frame);
    };
    const step = () => { // photo follows the pointer, the others make room
      const dx = d.x - d.x0 + window.scrollX - d.sx, dy = d.y - d.y0 + window.scrollY - d.sy;
      place(d.el, dx, dy, false);
      const s = d.slots[d.from], cx = s.x + s.w / 2 + dx, cy = s.y + s.h / 2 + dy;
      let to = d.to, best = Infinity;
      d.slots.forEach((q, n) => { const dist = Math.hypot(q.x + q.w / 2 - cx, q.y + q.h / 2 - cy) - (n === d.to ? 8 : 0); if (dist < best) { best = dist; to = n; } }); // 8px in favour of the current slot stops flicker
      if (to !== d.to) {
        d.to = to;
        d.els.forEach((el, n) => {
          if (n === d.from) return;
          const m = d.from < to && n > d.from && n <= to ? n - 1 : d.from > to && n >= to && n < d.from ? n + 1 : n;
          place(el, d.slots[m].x - d.slots[n].x, d.slots[m].y - d.slots[n].y, true);
        });
      }
    };
    const onMove = (ev) => {
      if (ev.pointerId !== e.pointerId || d.done) return;
      d.x = ev.clientX; d.y = ev.clientY;
      if (d.on) return step();
      const far = Math.hypot(d.x - d.x0, d.y - d.y0);
      if (touch) { if (far > 10) stop(); } else if (far > 4) { const { x0, y0 } = d; lift(); d.x0 = x0; d.y0 = y0; step(); }
    };
    const finish = (cancel) => {
      if (d.done) return;
      if (!d.on) return stop();
      d.done = true; cancelAnimationFrame(d.raf);
      if (cancel) { d.to = d.from; d.els.forEach((el, n) => n !== d.from && place(el, 0, 0, true)); }
      const a = d.slots[d.from], b = d.slots[d.to];
      place(d.el, b.x - a.x, b.y - a.y, true); // glide into the free place, then hand over the new order
      d.settle = setTimeout(() => {
        const { images: now, onChange: report } = latest.current;
        if (d.to === d.from) { stop(); tiles().forEach(el => place(el, 0, 0, false)); } else report(move(now, d.from, d.to));
      }, 200);
    };
    const up = (ev) => { if (ev.pointerId === e.pointerId) finish(false); };
    const cancel = (ev) => { if (ev.pointerId === e.pointerId) finish(true); };
    const esc = (ev) => { if (ev.key === 'Escape') finish(true); };
    const still = (ev) => { if (d.on) ev.preventDefault(); }; // stop the page scrolling / the photo menu once a photo is lifted
    const wins = [['pointermove', onMove], ['pointerup', up], ['pointercancel', cancel], ['keydown', esc], ['contextmenu', still]];
    wins.forEach(([n, fn]) => window.addEventListener(n, fn));
    const node = e.currentTarget; node.addEventListener('touchmove', still, { passive: false });
    d.off = () => { wins.forEach(([n, fn]) => window.removeEventListener(n, fn)); node.removeEventListener('touchmove', still); };
    if (touch) d.hold = setTimeout(lift, HOLD_MS);
  };

  const keys = (e, i) => {
    const to = e.key === 'ArrowLeft' ? i - 1 : e.key === 'ArrowRight' ? i + 1 : -1;
    if (e.target !== e.currentTarget || drag.current || to < 0 || to >= images.length) return;
    e.preventDefault(); onChange(move(images, i, to));
  };

  return (
    <div className={'img-grid sorter' + (lifted >= 0 ? ' sorting' : '')} ref={grid}>
      {images.map((u, i) => (
        <div key={u} className={'im' + (lifted === i ? ' lifted' : '')} tabIndex={0} role="group" aria-label={`Photo ${i + 1} of ${images.length}${i ? '' : ', main photo'}. Use the left and right arrow keys to move it.`}
          onPointerDown={e => down(e, i)} onKeyDown={e => keys(e, i)}>
          <img src={u} alt="" draggable={false} />
          <span className="im-no">{i ? i + 1 : 'Main'}</span>
          <button type="button" onClick={() => onChange(images.filter(x => x !== u))} aria-label={`Remove photo ${i + 1}`}>×</button>
        </div>))}
      {children}
    </div>
  );
}
