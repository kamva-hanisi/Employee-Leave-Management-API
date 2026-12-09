import React from 'react';

export const workdayLabels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

export function Panel({ title, children, className = '' }) {
    return <section className={'panel ' + className}>
        <h2>{title}</h2>
        {children}
    </section>;
}

export function Remote({ state, children }) {
    if (state.error) return <p className="feedback error" role="alert">{state.error}</p>;
    if (!state.data) return <p className="muted" role="status">Loading…</p>;
    return <div aria-busy={state.loading}>{children(state.data)}</div>;
}

export function Table({ columns, children, empty }) {
    if (!React.Children.count(children)) return <p className="empty">{empty}</p>;
    return <div className="table-wrap">
        <table>
            <thead><tr>{columns.map((column) => <th key={column} scope="col">{column}</th>)}</tr></thead>
            <tbody>{children}</tbody>
        </table>
    </div>;
}

export function Pages({ meta, setPage }) {
    if (!meta || meta.last_page <= 1) return null;
    return <nav aria-label="Result pages" className="pagination">
        <button disabled={meta.current_page === 1} onClick={() => setPage(meta.current_page - 1)}>Previous</button>
        <span>Page {meta.current_page} of {meta.last_page}</span>
        <button disabled={meta.current_page >= meta.last_page} onClick={() => setPage(meta.current_page + 1)}>Next</button>
    </nav>;
}

export function Status({ value }) {
    return <span className={'badge ' + value}>{value}</span>;
}

export function Field({ label, children }) {
    return <label className="field"><span>{label}</span>{children}</label>;
}

export function buttonText(busy, label) {
    return busy ? 'Saving…' : label;
}
