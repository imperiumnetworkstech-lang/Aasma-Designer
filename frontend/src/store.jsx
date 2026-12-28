import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { api, inr } from './api.js';
import { initTracking } from './tracking.js';

const Ctx = createContext(null);
export const useApp = () => useContext(Ctx);

const BAG_KEY = 'aasma_bag_v1';
const readBag = () => { try { const b = JSON.parse(localStorage.getItem(BAG_KEY) || '[]'); return Array.isArray(b) ? b : []; } catch { return []; } };

export function AppProvider({ children }) {
  const [user, setUser] = useState(undefined); // undefined = loading, null = guest
  const [bag, setBag] = useState(readBag);      // [{variant_id, qty}]
  const [wish, setWish] = useState(new Set());
  const [toasts, setToasts] = useState([]);
  const [cfg, setCfg] = useState(null); // public store settings (free delivery amount, COD, WhatsApp, tracking ids)
  const nav = useNavigate();
  const loc = useLocation();

  const toast = useCallback((msg, kind = '') => {
    const id = Math.random();
    setToasts(t => [...t, { id, msg, kind }]);
    setTimeout(() => setToasts(t => t.filter(x => x.id !== id)), 3200);
  }, []);

  useEffect(() => { try { localStorage.setItem(BAG_KEY, JSON.stringify(bag)); } catch { /* private mode */ } }, [bag]);
  useEffect(() => { // sync bag between tabs
    const h = (e) => { if (e.key === BAG_KEY) setBag(readBag()); };
    window.addEventListener('storage', h); return () => window.removeEventListener('storage', h);
  }, []);

  const loadWish = useCallback(async () => {
    try { const r = await api('/wishlist/ids'); setWish(new Set(r.ids)); } catch { /* ignore */ }
  }, []);
  useEffect(() => {
    api('/auth/me').then(r => { setUser(r.user); if (r.user) loadWish(); }).catch(() => setUser(null));
  }, [loadWish]);

  useEffect(() => { api('/store/config').then(c => { if (!window.location.pathname.startsWith('/admin')) initTracking(c); setCfg(c); }).catch(() => setCfg({})); }, []);
  // One wording everywhere, always from the same setting the bag uses.
  const freeText = cfg?.free_shipping_min > 0 ? 'Free delivery on orders above ' + inr(cfg.free_shipping_min) : cfg?.free_shipping_min === 0 ? 'Free delivery on all orders' : '';

  const goLogin = useCallback((next, mode) => {
    const n = next || (loc.pathname + loc.search);
    nav('/login?next=' + encodeURIComponent(n) + (mode ? '&mode=' + mode : ''));
  }, [nav, loc.pathname, loc.search]);

  const requireLogin = useCallback((then, next) => {
    if (user) { then?.(); return true; }
    goLogin(next); return false;
  }, [user, goLogin]);

  const onLoggedIn = useCallback((u) => { setUser(u); loadWish(); }, [loadWish]);

  const logout = useCallback(async () => {
    await api('/auth/logout', { method: 'POST' }).catch(() => {});
    setUser(null); setWish(new Set()); toast('Logged out');
  }, [toast]);

  const addToBag = useCallback((variant_id, qty = 1) => {
    setBag(b => {
      const i = b.findIndex(x => x.variant_id === variant_id);
      if (i >= 0) { const n = [...b]; n[i] = { ...n[i], qty: Math.min(5, n[i].qty + qty) }; return n; }
      return [...b, { variant_id, qty }];
    });
  }, []);
  const setQty = useCallback((variant_id, qty) => setBag(b => b.map(x => x.variant_id === variant_id ? { ...x, qty: Math.max(1, Math.min(5, qty)) } : x)), []);
  const removeFromBag = useCallback((variant_id) => setBag(b => b.filter(x => x.variant_id !== variant_id)), []);
  const clearBag = useCallback(() => setBag([]), []);
  const swapVariant = useCallback((oldId, newId) => setBag(b => {
    const rest = b.filter(x => x.variant_id !== oldId);
    const old = b.find(x => x.variant_id === oldId);
    if (rest.some(x => x.variant_id === newId)) return rest;
    return [...rest, { variant_id: newId, qty: old?.qty || 1 }];
  }), []);

  const toggleWish = useCallback((productId) => {
    requireLogin(async () => {
      const on = wish.has(productId);
      setWish(s => { const n = new Set(s); on ? n.delete(productId) : n.add(productId); return n; });
      try { await api('/wishlist/' + productId, { method: on ? 'DELETE' : 'POST' }); toast(on ? 'Removed from wishlist' : 'Added to wishlist'); }
      catch (e) { loadWish(); toast(e.message, 'err'); }
    });
  }, [wish, requireLogin, toast, loadWish]);

  const bagCount = useMemo(() => bag.reduce((a, b) => a + b.qty, 0), [bag]);

  const value = { cfg, freeText, user, setUser, bag, bagCount, wish, toasts, toast, goLogin, requireLogin, onLoggedIn, logout,
    addToBag, setQty, removeFromBag, clearBag, swapVariant, toggleWish };
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}
