/**
 * Meta Pixel + Google Analytics 4. IDs come from Admin > Settings; nothing loads until an ID is saved, and never on /admin.
 * Only product ids, values and order numbers are sent - never names, phone numbers, emails or addresses.
 */
let pixel = null, ga = null;
const addScript = (src) => { const s = document.createElement('script'); s.async = true; s.src = src; document.head.appendChild(s); };

export function initTracking(cfg) {
  if (cfg?.meta_pixel_id && !pixel) {
    pixel = cfg.meta_pixel_id;
    const n = window.fbq = function (...a) { n.callMethod ? n.callMethod(...a) : n.queue.push(a); };
    if (!window._fbq) window._fbq = n;
    n.push = n; n.loaded = true; n.version = '2.0'; n.queue = [];
    n.disablePushState = true; // we send our own PageView on every route change
    addScript('https://connect.facebook.net/en_US/fbevents.js');
    window.fbq('set', 'autoConfig', false, pixel); // do not let the pixel read buttons / form fields by itself
    window.fbq('init', pixel);
  }
  if (cfg?.ga4_id && !ga) {
    ga = cfg.ga4_id;
    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { window.dataLayer.push(arguments); };
    window.gtag('js', new Date()); window.gtag('config', ga, { send_page_view: false });
    addScript('https://www.googletagmanager.com/gtag/js?id=' + ga);
  }
}

const rs = (paise) => Math.round(paise || 0) / 100;
/** items: [{ id, title, price(paise), qty }] */
function send(meta, google, items, paise, extra = {}, eventId) {
  const value = rs(paise);
  try {
    if (pixel) window.fbq('track', meta, { value, currency: 'INR', content_type: 'product', content_ids: items.map(i => String(i.id)), contents: items.map(i => ({ id: String(i.id), quantity: i.qty || 1 })) }, eventId ? { eventID: eventId } : undefined);
    if (ga) window.gtag('event', google, { value, currency: 'INR', items: items.map(i => ({ item_id: String(i.id), item_name: i.title, price: rs(i.price), quantity: i.qty || 1 })), ...extra });
  } catch { /* tracking must never break shopping */ }
}
export const trackPage = (path) => { try { if (pixel) window.fbq('track', 'PageView'); if (ga) window.gtag('event', 'page_view', { page_location: window.location.origin + path }); } catch { /* ignore */ } };
export const trackView = (p) => send('ViewContent', 'view_item', [{ ...p, qty: 1 }], p.price);
export const trackAdd = (p) => send('AddToCart', 'add_to_cart', [{ ...p, qty: 1 }], p.price);
export const trackCheckout = (lines, total) => send('InitiateCheckout', 'begin_checkout', lines, total);
export const trackContact = () => { try { if (pixel) window.fbq('track', 'Contact'); if (ga) window.gtag('event', 'contact_whatsapp'); } catch { /* ignore */ } };
/** Counted once per order number, even if the page is refreshed or the customer goes back. */
export function trackPurchase(orderNo, lines, total) {
  if (!pixel && !ga) return;
  const k = 'aasma_px_' + orderNo;
  try { if (localStorage.getItem(k)) return; localStorage.setItem(k, '1'); } catch { /* private mode */ }
  send('Purchase', 'purchase', lines, total, { transaction_id: orderNo }, orderNo);
}
