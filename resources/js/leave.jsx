import React, { useEffect, useState } from 'react';
import { dateRange, useRemote, withQuery } from './client';
import { Field, Pages, Panel, Remote, Status, Table, buttonText } from './components';

const requestStatuses = ['pending', 'approved', 'rejected', 'withdrawn', 'cancelled'];
const blankRequest = { leave_type_id: '', start_date: '', end_date: '', reason: '' };

export function Overview({ api, revision }) {
    const state = useRemote(api, '/overview', revision);

    return <Remote state={state}>{(data) => <>
        <div className="metric-grid">
            {[
                ['Requests', data.requests], ['Pending', data.pending], ['Approved', data.approved],
                ['Awaiting your review', data.awaiting_review], ['Active employees', data.employees], ['Active leave types', data.leave_types],
            ]
                .filter(([, value]) => value !== null).map(([label, value]) => <div className="metric" key={label}><span>{label}</span><strong>{value}</strong></div>)}
        </div>
        <Panel title="Recent requests">
            <RequestTable rows={data.recent} />
        </Panel>
    </>}</Remote>;
}

export function Balances({ api, revision }) {
    const [year, setYear] = useState(new Date().getFullYear());
    const state = useRemote(api, '/balances?year=' + year, revision);

    return <Panel title={'Leave allowance for ' + year}>
        <div className="toolbar">
            <button type="button" onClick={() => setYear(year - 1)} disabled={year <= 1900}>Previous year</button>
            <button type="button" onClick={() => setYear(year + 1)} disabled={year >= 2200}>Next year</button>
        </div>
        <p className="muted">Pending requests reserve days until they’re decided or withdrawn.</p>
        <Remote state={state}>{({ data }) => <Table columns={['Leave type', 'Allowance', 'Approved', 'Pending', 'Available']} empty="No leave balances are available.">
            {data.map((type) => <tr key={type.id}>
                <th scope="row">{type.name}{!type.active && <small>Archived</small>}</th>
                <td>{type.allowance ?? 'Unlimited'}</td><td>{type.approved}</td><td>{type.pending}</td><td>{type.available ?? 'Unlimited'}</td>
            </tr>)}
        </Table>}</Remote>
    </Panel>;
}

export function LeaveRequests({ mode, user, api, revision, mutate, busy }) {
    const [page, setPage] = useState(1);
    const [filterDraft, setFilterDraft] = useState({});
    const [filters, setFilters] = useState({});
    const [form, setForm] = useState(null);
    const [selected, setSelected] = useState(null);
    const [exportError, setExportError] = useState('');
    const [exporting, setExporting] = useState(false);

    const scope = ['mine', 'approvals'].includes(mode) ? mode : undefined;
    const list = useRemote(api, withQuery('/leave-requests', { ...filters, scope, page }), revision);
    const options = useRemote(api, mode !== 'approvals' ? '/options' : null, revision);
    const employeeOptions = useRemote(api, mode === 'reports' ? '/employees/options' : null, revision);
    const detail = useRemote(api, selected ? '/leave-requests/' + selected : null, revision);
    const lastPage = list.data?.meta.last_page;

    useEffect(() => {
        if (lastPage && page > lastPage) setPage(lastPage);
    }, [lastPage, page]);

    function filter(event) {
        event.preventDefault();
        setFilters(filterDraft);
        setPage(1);
    }

    async function exportReport() {
        setExportError('');
        setExporting(true);
        try {
            const blob = await api(withQuery('/leave-requests/export', filters), { download: true });
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = 'leave-report.csv';
            document.body.append(link);
            link.click();
            link.remove();
            window.setTimeout(() => URL.revokeObjectURL(url), 1000);
        } catch (error) {
            setExportError(error.message);
        } finally {
            setExporting(false);
        }
    }

    return <div className="stack">
        {mode === 'mine' && <div>
            <button className="primary" disabled={!user.employee} onClick={() => { setForm(blankRequest); setSelected(null); }}>Apply for leave</button>
        </div>}
        {form && <RequestForm key={form.id || 'new'} initial={form} api={api} revision={revision} options={options} close={() => setForm(null)} mutate={mutate} busy={busy} />}
        <Panel title={{ mine: 'Request history', approvals: 'Pending review', team: 'Team leave history', reports: 'Leave records' }[mode]}>
            <form className="filters" onSubmit={filter}>
                {mode !== 'mine' && <Field label="Employee name"><input type="search" value={filterDraft.employee_name || ''} onChange={(event) => setFilterDraft({ ...filterDraft, employee_name: event.target.value })} /></Field>}
                {mode !== 'approvals' && <Field label="Status">
                    <select value={filterDraft.status || ''} onChange={(event) => setFilterDraft({ ...filterDraft, status: event.target.value })}>
                        <option value="">All statuses</option>
                        {requestStatuses.map((status) => <option value={status} key={status}>{status}</option>)}
                    </select>
                </Field>}
                {mode === 'reports' && <>
                    <Field label="Department"><select value={filterDraft.department || ''} onChange={(event) => setFilterDraft({ ...filterDraft, department: event.target.value })}>
                        <option value="">All departments</option>
                        {employeeOptions.data?.departments.map((department) => <option key={department}>{department}</option>)}
                    </select></Field>
                    <Field label="Leave type"><select value={filterDraft.leave_type_id || ''} onChange={(event) => setFilterDraft({ ...filterDraft, leave_type_id: event.target.value })}>
                        <option value="">All leave types</option>
                        {options.data?.leave_types.map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}
                    </select></Field>
                    <Field label="From"><input type="date" value={filterDraft.from || ''} onChange={(event) => setFilterDraft({ ...filterDraft, from: event.target.value })} /></Field>
                    <Field label="To"><input type="date" min={filterDraft.from} value={filterDraft.to || ''} onChange={(event) => setFilterDraft({ ...filterDraft, to: event.target.value })} /></Field>
                </>}
                <button type="submit">Apply filters</button>
            </form>
            {mode === 'reports' && <div className="toolbar">
                <button onClick={exportReport} disabled={exporting || list.loading || Boolean(list.error)}>{exporting ? 'Exporting…' : 'Export current results as CSV'}</button>
                {(employeeOptions.error || options.error || exportError) && <p className="feedback error" role="alert">{employeeOptions.error || options.error || exportError}</p>}
            </div>}
            <Remote state={list}>{({ data, meta }) => <>
                <RequestTable rows={data} select={(id) => { setSelected(id); setForm(null); }} />
                <Pages meta={meta} setPage={setPage} />
            </>}</Remote>
        </Panel>
        {selected && <Panel title={'Request #' + selected}>
            <Remote state={detail}>{({ data }) => <RequestDetail key={data.id} leave={data} user={user} mutate={mutate} busy={busy}
                edit={() => { setForm({ id: data.id, leave_type_id: data.leave_type.id, start_date: data.start_date, end_date: data.end_date, reason: data.reason }); setSelected(null); }} />}</Remote>
            <button className="link-button" onClick={() => setSelected(null)}>Close details</button>
        </Panel>}
    </div>;
}

function RequestTable({ rows, select }) {
    const columns = ['Employee', 'Leave type', 'Dates', 'Days', 'Status'];
    return <Table columns={select ? [...columns, 'Details'] : columns} empty="No requests match this view.">
        {rows.map((leave) => <tr key={leave.id}>
            <th scope="row">{leave.employee.user.name}<small>{leave.employee.department}</small></th>
            <td>{leave.leave_type.name}</td><td>{dateRange(leave.start_date, leave.end_date)}</td><td>{leave.days}</td>
            <td><Status value={leave.status} /></td>
            {select && <td><button type="button" aria-label={'View request ' + leave.id} onClick={() => select(leave.id)}>View</button></td>}
        </tr>)}
    </Table>;
}

function RequestForm({ initial, api, revision, options, close, mutate, busy }) {
    const [form, setForm] = useState(initial);
    const validDates = form.start_date && form.end_date && form.end_date >= form.start_date;
    const preview = useRemote(api, validDates ? withQuery('/leave-requests/preview', { start_date: form.start_date, end_date: form.end_date }) : null, revision);

    function field(key) {
        return { value: form[key], onChange: (event) => setForm({ ...form, [key]: event.target.value }) };
    }

    async function submit(event) {
        event.preventDefault();
        const { id, ...values } = form;
        const saved = await mutate(id ? '/leave-requests/' + id : '/leave-requests', id ? 'PATCH' : 'POST', values, id ? 'Leave request updated.' : 'Leave request submitted.');
        if (saved) close();
    }

    return <Panel title={initial.id ? 'Edit leave request' : 'New leave request'}>
        <form className="form-stack" onSubmit={submit}>
            <Remote state={options}>{({ leave_types }) => <Field label="Leave type">
                <select {...field('leave_type_id')} required>
                    <option value="">Select leave type</option>
                    {leave_types.filter((type) => type.active).map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}
                </select>
            </Field>}</Remote>
            <div className="form-grid">
                <Field label="Start date"><input {...field('start_date')} type="date" required /></Field>
                <Field label="End date"><input {...field('end_date')} type="date" min={form.start_date || undefined} required /></Field>
            </div>
            {validDates && <Remote state={preview}>{({ days }) => <p className="muted">{days} working {days === 1 ? 'day' : 'days'}</p>}</Remote>}
            <Field label="Reason"><textarea {...field('reason')} rows="3" maxLength="2000" required /></Field>
            <div className="toolbar">
                <button className="primary" disabled={busy || options.loading || Boolean(options.error) || !form.leave_type_id}>{buttonText(busy, 'Save request')}</button>
                <button type="button" onClick={close}>Cancel</button>
            </div>
        </form>
    </Panel>;
}

function RequestDetail({ leave, user, mutate, busy, edit }) {
    const [action, setAction] = useState('');
    const [note, setNote] = useState('');
    const own = leave.employee.user.id === user.id;
    const pending = leave.status === 'pending';
    const canReview = !own && (user.role === 'hr' || user.role === 'manager');
    const actions = own && pending ? ['withdrawn'] : canReview && pending ? ['approved', 'rejected'] : canReview && leave.status === 'approved' ? ['cancelled'] : [];
    const verbs = { approved: 'Approve', rejected: 'Reject', withdrawn: 'Withdraw', cancelled: 'Cancel approved leave' };

    async function submit(event) {
        event.preventDefault();
        if (await mutate('/leave-requests/' + leave.id + '/status', 'PATCH', { status: action, note }, 'Request ' + action + '.')) {
            setAction('');
            setNote('');
        }
    }

    return <div className="stack">
        <div className="detail-header">
            <div><strong>{leave.employee.user.name} · {leave.leave_type.name}</strong><p className="muted">{dateRange(leave.start_date, leave.end_date)} · {leave.days} working days</p></div>
            <Status value={leave.status} />
        </div>
        <div><h3>Reason for leave</h3><p className="preserve-text">{leave.reason}</p></div>
        <div>
            <h3>Request history</h3>
            {leave.events.length === 0 ? <p className="muted">This request predates activity tracking.</p> : <ol className="activity">
                {leave.events.map((item) => <li key={item.id}>
                    <strong className="capitalize">{item.action}</strong> by {item.actor || 'Former user'}
                    <small>{new Date(item.at).toLocaleString()}</small>
                    {item.note && <p className="preserve-text">{item.note}</p>}
                </li>)}
            </ol>}
        </div>
        <div className="toolbar">
            {own && pending && <button onClick={edit}>Edit request</button>}
            {actions.map((status) => <button key={status} type="button" onClick={() => { setAction(status); setNote(''); }}>{verbs[status]}</button>)}
        </div>
        {action && actions.includes(action) && <form className="form-stack action-form" onSubmit={submit}>
            <Field label={['rejected', 'cancelled'].includes(action) ? 'Reason' : 'Note (optional)'}>
                <textarea value={note} onChange={(event) => setNote(event.target.value)} required={['rejected', 'cancelled'].includes(action)} maxLength="2000" rows="3" />
            </Field>
            <div className="toolbar">
                <button className="primary" disabled={busy}>Confirm {verbs[action].toLowerCase()}</button>
                <button type="button" onClick={() => { setAction(''); setNote(''); }}>Back</button>
            </div>
        </form>}
    </div>;
}
