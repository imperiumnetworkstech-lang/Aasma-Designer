import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../api.js';
import { useApp } from '../store.jsx';
import { usePageTitle } from '../components/Common.jsx';

const safeNext = (n) => (n && n.startsWith('/') && !n.startsWith('//') && !n.startsWith('/login') ? n : '/');
const EMAIL_RE = /^\S+@\S+\.\S+$/;
const msgOf = (e, fallback) => (typeof e === 'string' ? e : e?.message || e?.data?.message || e?.error || fallback);

const Ico = ({ d, size = 18 }) => <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{d}</svg>;
const I = {
  lock: <><rect x="4" y="11" width="16" height="10" rx="2" /><path d="M8 11V7a4 4 0 0 1 8 0v4" /></>,
  shield: <path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z" />,
  box: <><path d="M3 7l9-4 9 4-9 4z" /><path d="M3 7v10l9 4 9-4V7" /></>,
  heart: <path d="M12 21s-8-5.5-8-11a4.5 4.5 0 0 1 8-2.5A4.5 4.5 0 0 1 20 10c0 5.5-8 11-8 11z" />,
  wallet: <><rect x="3" y="6" width="18" height="14" rx="2" /><path d="M16 13h2M3 10h18" /></>,
  user: <><circle cx="12" cy="8" r="4" /><path d="M4 21c1-4 4-6 8-6s7 2 8 6" /></>,
  phone: <><rect x="7" y="2" width="10" height="20" rx="2" /><path d="M11 18h2" /></>,
  mail: <><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M3 7l9 6 9-6" /></>,
};

function GoogleButton({ clientId, onCredential }) {
  const box = useRef(null);
  useEffect(() => {
    if (!clientId) return;
    const init = () => {
      if (!window.google?.accounts?.id || !box.current) return;
      window.google.accounts.id.initialize({ client_id: clientId, callback: (r) => onCredential(r.credential) });
      window.google.accounts.id.renderButton(box.current, { theme: 'outline', size: 'large', text: 'continue_with', shape: 'pill', width: 336 });
    };
    if (window.google?.accounts?.id) return init();
    const s = document.createElement('script'); s.src = 'https://accounts.google.com/gsi/client'; s.async = true; s.defer = true; s.onload = init;
    document.head.appendChild(s);
  }, [clientId]); // eslint-disable-line
  return <div ref={box} style={{ display: 'flex', justifyContent: 'center', minHeight: 44 }} />;
}

/** Loads the MSG91 OTP widget with its own screens switched off, so we can use our own design (window.sendOtp / verifyOtp / retryOtp). */
function useMsg91(cfg) {
  const [ready, setReady] = useState(false);
  useEffect(() => {
    if (!cfg) return;
    if (window.sendOtp && window.verifyOtp) { setReady(true); return; }
    window.configuration = { widgetId: cfg.widgetId, tokenAuth: cfg.tokenAuth, exposeMethods: true, captchaRenderId: 'msg91-captcha', success: () => {}, failure: () => {} };
    const s = document.createElement('script'); s.src = 'https://verify.msg91.com/otp-provider.js'; s.async = true;
    let timer;
    s.onload = () => {
      try { window.initSendOTP(window.configuration); } catch { return; }
      timer = setInterval(() => { if (window.sendOtp && window.verifyOtp) { clearInterval(timer); setReady(true); } }, 150);
      setTimeout(() => clearInterval(timer), 12000);
    };
    document.head.appendChild(s);
    return () => clearInterval(timer);
  }, [cfg]);
  return ready;
}

export default function Login() {
  usePageTitle('Login or Sign up');
  const { user, onLoggedIn, toast } = useApp();
  const nav = useNavigate();
  const [sp] = useSearchParams();
  const next = safeNext(sp.get('next'));
  const [mode, setMode] = useState(sp.get('mode') === 'signup' ? 'signup' : 'login');
  const [via, setVia] = useState('email');
  const [f, setF] = useState({ name: '', phone: '', email: '' });
  const [otp, setOtp] = useState('');
  const [sent, setSent] = useState(false);
  const [errs, setErrs] = useState({});
  const [busy, setBusy] = useState(false);
  const [wait, setWait] = useState(0);
  const [gid, setGid] = useState(null);
  const [m91, setM91] = useState(null);
  const m91ready = useMsg91(m91);

  useEffect(() => { if (user && !user.is_guest) nav(next, { replace: true }); }, [user]); // eslint-disable-line
  useEffect(() => { api('/auth/config').then(r => { setGid(r.google_client_id); if (r.msg91) { setM91(r.msg91); setVia('mobile'); } }).catch(() => {}); }, []);
  useEffect(() => { if (wait <= 0) return; const t = setTimeout(() => setWait(w => w - 1), 1000); return () => clearTimeout(t); }, [wait]);

  const mobile = via === 'mobile';
  const phone10 = f.phone.replace(/\D/g, '').slice(-10);
  const set = (k, v) => { setF(x => ({ ...x, [k]: v })); setErrs(e => ({ ...e, [k]: '', form: '' })); };
  const tokenRef = useRef(null); // MSG91 access token once the code was accepted (so a retry never asks MSG91 to verify the same code twice)
  const reset = () => { tokenRef.current = null; setSent(false); setOtp(''); setErrs({}); };
  const switchMode = (m) => { setMode(m); reset(); };
  const switchVia = (v) => { setVia(v); reset(); };

  const validate = () => {
    const e = {};
    if (mode === 'signup' && f.name.trim().length < 2) e.name = 'Enter your full name';
    if (mobile || mode === 'signup') { if (!/^[6-9]\d{9}$/.test(phone10)) e.phone = 'Enter a valid 10-digit mobile number'; }
    if (!mobile) { if (!EMAIL_RE.test(f.email.trim())) e.email = 'Enter a valid email address'; }
    else if (f.email.trim() && !EMAIL_RE.test(f.email.trim())) e.email = 'Enter a valid email address or leave it empty';
    setErrs(e); return !Object.keys(e).length;
  };

  const sendOtp = async (ev) => {
    ev?.preventDefault(); if (!validate()) return;
    if (mobile) {
      if (!m91ready) return setErrs({ form: 'Mobile OTP is still loading. Please wait a moment and try again.' });
      setBusy(true);
      try {
        await api('/auth/mobile/check', { method: 'POST', body: { phone: phone10, email: f.email.trim(), mode } }); // right account? checked before an SMS is spent
      } catch (ex) { setErrs(ex.data?.need_email ? { email: ex.message } : { form: ex.message }); setBusy(false); return; }
      try {
        const doSend = () => new Promise((res, rej) => window.sendOtp('91' + phone10, res, rej));
        const doRetry = () => new Promise((res, rej) => window.retryOtp(null, res, rej));
        tokenRef.current = null;
        if (sent) await doRetry(); else await doSend();
        setSent(true); setWait(45); setOtp(''); toast('OTP sent to +91 ' + phone10);
      } catch (ex) { setErrs({ form: msgOf(ex, 'Could not send the OTP. Please try again.') }); } finally { setBusy(false); }
      return;
    }
    setBusy(true);
    try {
      const r = await api('/auth/otp/send', { method: 'POST', body: { identifier: f.email.trim(), mode } });
      setSent(true); setWait(45); setOtp('');
      toast(r.dev_otp ? 'Dev OTP: ' + r.dev_otp : 'OTP sent to ' + f.email.trim());
    } catch (ex) { setErrs({ form: ex.message }); } finally { setBusy(false); }
  };

  const submit = async (ev) => {
    ev.preventDefault();
    if (!sent) return sendOtp();
    if (!(mobile ? /^\d{4,6}$/ : /^\d{6}$/).test(otp)) return setErrs({ otp: mobile ? 'Enter the OTP you received' : 'Enter the 6-digit OTP' }); // MSG91 widgets can be set to 4-6 digit codes
    setBusy(true);
    try {
      if (mobile) {
        let token = tokenRef.current;
        if (!token) {
          const data = await new Promise((res, rej) => window.verifyOtp(otp, res, rej));
          token = data?.message || data?.token || data?.access_token;
          if (!token) throw new Error('Could not verify the OTP. Please try again.');
          tokenRef.current = token;
        }
        const body = { access_token: token, phone: phone10, email: f.email.trim(), mode };
        if (mode === 'signup') body.name = f.name.trim();
        const r = await api('/auth/msg91', { method: 'POST', body });
        toast(mode === 'signup' ? 'Welcome to AASMA!' : 'Logged in successfully'); onLoggedIn(r.user);
      } else {
        const body = { identifier: f.email.trim(), code: otp, mode };
        if (mode === 'signup') { body.name = f.name.trim(); body.phone = phone10; }
        const r = await api('/auth/otp/verify', { method: 'POST', body });
        toast(mode === 'signup' ? 'Welcome to AASMA!' : 'Logged in successfully'); onLoggedIn(r.user);
      }
    } catch (ex) {
      const m = msgOf(ex, 'Incorrect OTP');
      if (/already used|different mobile/i.test(m)) tokenRef.current = null; // that token is spent: ask for a fresh code
      setErrs({ otp: /already verified/i.test(m) ? 'This code was already used. Press "Resend code" to get a new one.' : m });
    } finally { setBusy(false); }
  };

  const google = async (credential) => {
    try { const r = await api('/auth/google', { method: 'POST', body: { credential } }); toast('Logged in with Google'); onLoggedIn(r.user); }
    catch (ex) { setErrs({ form: ex.message }); }
  };

  const target = mobile ? '+91 ' + phone10 : f.email.trim();
  return (
    <div className="auth-wrap">
      <div className="auth-shell">
        <aside className="auth-side">
          <img className="auth-logo" src="/img/logo/aasma-logo.png" alt="AASMA" />
          <h1>{mode === 'signup' ? 'Join the AASMA family' : 'Welcome back'}</h1>
          <p>Beautiful ethnic wear, delivered to your door. Sign in to pick up where you left off.</p>
          <ul>
            <li><Ico d={I.box} /> Track every order and return</li>
            <li><Ico d={I.heart} /> Save favourites to your wishlist</li>
            <li><Ico d={I.wallet} /> Use your AASMA wallet balance</li>
            <li><Ico d={I.shield} /> No password to remember or leak</li>
          </ul>
        </aside>

        <div className="auth-card">
          <div className="auth-tabs" role="tablist">
            <button className={mode === 'login' ? 'on' : ''} onClick={() => switchMode('login')} type="button" role="tab" aria-selected={mode === 'login'}>Login</button>
            <button className={mode === 'signup' ? 'on' : ''} onClick={() => switchMode('signup')} type="button" role="tab" aria-selected={mode === 'signup'}>Sign up</button>
          </div>
          <form className="auth-body" onSubmit={submit} noValidate>
            <h2>{mode === 'signup' ? 'Create your account' : 'Login to your account'}</h2>
            <p className="auth-sub">{sent ? `We sent a ${mobile ? '' : '6-digit '}code to ${target}. It expires in 10 minutes.` : mode === 'signup' ? 'It takes less than a minute.' : `We will send you a one-time code${mobile ? ' by SMS' : ' by email'}. No password needed.`}</p>
            {m91 && <div className="via-tabs" role="tablist">
              <button type="button" className={mobile ? 'on' : ''} onClick={() => switchVia('mobile')} disabled={busy}><Ico d={I.phone} size={15} /> Mobile OTP</button>
              <button type="button" className={!mobile ? 'on' : ''} onClick={() => switchVia('email')} disabled={busy}><Ico d={I.mail} size={15} /> Email OTP</button>
            </div>}
            {mode === 'signup' && <div className="field"><label>Full name</label><div className={'ifield' + (errs.name ? ' err' : '')}><Ico d={I.user} /><input value={f.name} onChange={e => set('name', e.target.value)} autoComplete="name" maxLength={120} disabled={sent} placeholder="As on your ID" /></div>{errs.name && <div className="err-text">{errs.name}</div>}</div>}
            {(mobile || mode === 'signup') && <div className="field"><label>Mobile number</label><div className={'ifield' + (errs.phone ? ' err' : '')}><Ico d={I.phone} />{mobile && <span className="cc">+91</span>}<input value={f.phone} onChange={e => set('phone', e.target.value.replace(/[^\d+ ]/g, ''))} inputMode="tel" autoComplete="tel" maxLength={14} placeholder="10-digit mobile" disabled={sent} />
              {sent && mobile && <button type="button" className="link" onClick={reset}>Change</button>}</div>{errs.phone && <div className="err-text">{errs.phone}</div>}</div>}
            <div className="field"><label>Email address{!mobile ? '' : mode === 'signup' ? ' (optional, for order updates)' : ' of your account'}</label>
              <div className={'ifield' + (errs.email ? ' err' : '')}><Ico d={I.mail} />
                <input type="email" value={f.email} onChange={e => set('email', e.target.value)} autoComplete="email" maxLength={190} disabled={sent} placeholder="you@example.com" autoCapitalize="none" spellCheck={false} />
                {sent && !mobile && <button type="button" className="link" onClick={reset}>Change</button>}
              </div>
              {errs.email && <div className="err-text">{errs.email}</div>}
              {mobile && mode === 'login' && !sent && !errs.email && <div className="muted small" style={{ marginTop: 6 }}>Opens the right account if you have more than one on this number. Signed up without an email? Leave it empty.</div>}
            </div>
            {m91 && <div id="msg91-captcha" />}
            {sent && <div className="field"><label>One-time code</label>
              <input className={'input otp-input' + (errs.otp ? ' err' : '')} value={otp} onChange={e => { setOtp(e.target.value.replace(/\D/g, '').slice(0, 6)); setErrs({}); }} inputMode="numeric" autoComplete="one-time-code" maxLength={6} placeholder="••••••" autoFocus aria-label="One-time code" />
              {errs.otp && <div className="err-text">{errs.otp}</div>}
              <div className="small muted" style={{ marginTop: 8 }}>{wait > 0 ? `Resend code in ${wait}s` : <button type="button" className="link" onClick={sendOtp}>Resend code</button>}</div>
            </div>}
            {errs.form && <div className="auth-alert" role="alert">{errs.form} {errs.form.includes('sign up') && <button type="button" className="link" onClick={() => switchMode('signup')}>Sign up</button>}{errs.form.includes('login instead') && <button type="button" className="link" onClick={() => switchMode('login')}>Login</button>}</div>}
            <button className="btn pink block auth-go" disabled={busy || (mobile && m91 && !m91ready)}>
              {busy ? 'Please wait…' : !sent ? (mode === 'login' ? 'Send code' : 'Verify & continue') : mode === 'signup' ? 'Create account & sign in' : 'Sign in'}
            </button>
            {gid && <>
              <div className="or"><span>OR</span></div>
              <GoogleButton clientId={gid} onCredential={google} />
            </>}
            <div className="auth-secure"><Ico d={I.lock} size={14} /> Secured with a one-time code and an encrypted connection</div>
            <p className="muted small center" style={{ marginTop: 12 }}>By continuing, you agree to our <Link to="/page/terms" className="link">Terms of Use</Link> & <Link to="/page/privacy" className="link">Privacy Policy</Link></p>
          </form>
        </div>
      </div>
    </div>
  );
}
