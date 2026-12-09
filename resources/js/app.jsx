import '../sass/app.scss';
import React, { useCallback, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { request, useRemote } from './client';
import { Field, Panel, Remote } from './components';
import { Balances, LeaveRequests, Overview } from './leave';
import { Calendar, Notifications, Policies, Staff } from './operations';

const sessionKey = 'leaveDeskSession';

const navigation = [
    ['overview', 'Overview'],
    ['mine', 'My requests'],
    ['balances', 'My balances'],
    ['approvals', 'Approvals', ['manager', 'hr']],
    ['team', 'Team requests', ['manager']],
    ['calendar', 'Team calendar'],
    ['notifications', 'Notifications'],
    ['staff', 'Employees', ['hr']],
    ['policies', 'Leave policies', ['hr']],
    ['reports', 'Reports', ['hr']],
];

function readResetLink() {
    const params = new URLSearchParams(window.location.search);
    const token = params.get('reset_token');
    if (!token) return null;

    const email = params.get('email') || '';
    params.delete('reset_token');
    params.delete('email');
    const search = params.toString();
    window.history.replaceState(null, '', window.location.pathname + (search ? '?' + search : '') + window.location.hash);

    return { token, email };
}

const resetLink = readResetLink();

function Auth({ onLogin, initialError }) {
    const [mode, setMode] = useState(resetLink ? 'reset' : 'login');
    const [notice, setNotice] = useState(initialError);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);

    async function submit(event) {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(event.currentTarget));
        const endpoint = { login: '/login', forgot: '/forgot-password', reset: '/reset-password' }[mode];
        if (mode === 'reset') values.token = resetLink.token;
        setError('');
        setNotice('');
        setBusy(true);
        try {
            const result = await request(endpoint, { method: 'POST', values });
            if (mode === 'login') onLogin(result);
            else {
                setNotice(result.message);
                if (mode === 'reset') setMode('login');
            }
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    return <main className="auth-layout">
        <section className="auth-brand">
            <Brand />
            <h1>Manage time away from work.</h1>
            <p>Request leave, track your balance, and see who’s away.</p>
        </section>
        <section className="auth-panel">
            <h2>{{ login: 'Sign in', forgot: 'Recover your account', reset: 'Set your password' }[mode]}</h2>
            {mode === 'forgot' && <p className="muted">Enter your work email to receive a password link.</p>}
            <form key={mode} className="form-stack" onSubmit={submit}>
                <Field label="Work email"><input name="email" type="email" autoComplete="username" defaultValue={resetLink?.email || ''} required /></Field>
                {mode !== 'forgot' && <Field label="Password">
                    <input name="password" type="password" autoComplete={mode === 'reset' ? 'new-password' : 'current-password'} minLength={mode === 'reset' ? 12 : undefined} required />
                </Field>}
                {mode === 'reset' && <Field label="Confirm password"><input name="password_confirmation" type="password" autoComplete="new-password" minLength="12" required /></Field>}
                {error && <p className="feedback error" role="alert">{error}</p>}
                {notice && <p className="feedback" role="status">{notice}</p>}
                <button className="primary" disabled={busy}>{{ login: 'Sign in', forgot: 'Send password link', reset: 'Set password' }[mode]}</button>
            </form>
            <button className="link-button" onClick={() => { setMode(mode === 'login' ? 'forgot' : 'login'); setError(''); setNotice(''); }}>
                {mode === 'login' ? 'Forgot your password?' : 'Back to sign in'}
            </button>
        </section>
    </main>;
}

function Brand() {
    return <div className="brand"><span className="brand-icon" aria-hidden="true">L</span><strong>LeaveDesk</strong></div>;
}

function Workspace({ user, api, logout }) {
    const [section, setSection] = useState(() => window.location.hash.slice(1) || 'overview');
    const [revision, setRevision] = useState(0);
    const [notice, setNotice] = useState(null);
    const [busy, setBusy] = useState(false);
    const links = navigation.filter(([, , roles]) => !roles || roles.includes(user.role));
    const activeSection = links.some(([key]) => section === key) ? section : 'overview';
    const inbox = useRemote(api, '/notifications', revision);

    useEffect(() => {
        const onNavigation = () => setSection(window.location.hash.slice(1) || 'overview');
        window.addEventListener('hashchange', onNavigation);
        return () => window.removeEventListener('hashchange', onNavigation);
    }, []);

    useEffect(() => {
        if (activeSection !== 'notifications') return;
        const refresh = () => setRevision((value) => value + 1);
        refresh();
        const timer = window.setInterval(refresh, 30000);
        return () => window.clearInterval(timer);
    }, [activeSection]);

    async function mutate(path, method, values, success) {
        setBusy(true);
        setNotice(null);
        try {
            const result = await api(path, { method, values });
            setRevision((value) => value + 1);
            const message = typeof success === 'function' ? success(result) : success;
            if (message) setNotice({ message });
            return true;
        } catch (error) {
            setNotice({ message: error.message, error: true });
            return false;
        } finally {
            setBusy(false);
        }
    }

    const props = { user, api, revision, mutate, busy };
    const title = links.find(([key]) => key === activeSection)[1];

    return <div className="layout">
        <a className="skip-link" href="#main-content" onClick={(event) => { event.preventDefault(); document.getElementById('main-content').focus(); }}>Skip to content</a>
        <aside className="sidebar">
            <Brand />
            <nav aria-label="Workspace">
                {links.map(([key, label]) => <a aria-current={activeSection === key ? 'page' : undefined} key={key} href={'#' + key}>
                    {label}{key === 'notifications' && inbox.data?.unread > 0 && <span className="count">{inbox.data.unread}</span>}
                </a>)}
            </nav>
            <div className="account">
                <div><strong>{user.name}</strong><span>{user.role === 'hr' ? 'HR' : user.role}</span></div>
                <button onClick={logout}>Sign out</button>
            </div>
        </aside>
        <main id="main-content" className="workspace" tabIndex="-1">
            <header className="page-header"><h1>{title}</h1></header>
            {notice && <div className={'feedback page-feedback' + (notice.error ? ' error' : '')} role={notice.error ? 'alert' : 'status'}>
                {notice.message}<button aria-label="Dismiss message" onClick={() => setNotice(null)}>×</button>
            </div>}
            {activeSection === 'overview' && <Overview {...props} />}
            {['mine', 'approvals', 'team', 'reports'].includes(activeSection) && <LeaveRequests key={activeSection} mode={activeSection} {...props} />}
            {activeSection === 'balances' && <Balances {...props} />}
            {activeSection === 'calendar' && <Calendar {...props} />}
            {activeSection === 'notifications' && <Notifications state={inbox} {...props} />}
            {activeSection === 'staff' && <Staff {...props} />}
            {activeSection === 'policies' && <Policies {...props} />}
        </main>
    </div>;
}

function App() {
    const [session, setSession] = useState(() => ({ token: resetLink ? null : sessionStorage.getItem(sessionKey), user: null }));
    const [sessionError, setSessionError] = useState('');
    const token = session.token;
    const api = useCallback(async (path, options) => {
        try {
            return await request(path, { ...options, token });
        } catch (error) {
            if (error.status === 401) {
                sessionStorage.removeItem(sessionKey);
                setSession({ token: null, user: null });
                setSessionError('Please sign in again.');
            }
            throw error;
        }
    }, [token]);

    const profile = useRemote(api, token && !session.user ? '/me' : null, 0);
    const user = session.user || profile.data?.user;

    function signIn(result) {
        sessionStorage.setItem(sessionKey, result.token);
        setSession(result);
    }

    async function signOut() {
        try {
            await api('/logout', { method: 'POST' });
        } finally {
            sessionStorage.removeItem(sessionKey);
            setSession({ token: null, user: null });
            setSessionError('');
        }
    }

    if (!token) return <Auth onLogin={signIn} initialError={sessionError} />;
    if (!user) return <main className="workspace"><Panel title="LeaveDesk">
        <Remote state={profile}>{() => null}</Remote>
        {profile.error && <button onClick={() => { sessionStorage.removeItem(sessionKey); setSession({ token: null, user: null }); }}>Back to sign in</button>}
    </Panel></main>;
    return <Workspace user={user} api={api} logout={signOut} />;
}

createRoot(document.getElementById('app')).render(<App />);
