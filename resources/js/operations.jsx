import React, { useState } from 'react';
import { dateLabel, dateRange, useRemote, withQuery } from './client';
import { Field, Pages, Panel, Remote, Table, buttonText, workdayLabels } from './components';

const blankEmployee = { name: '', email: '', department: '', phone: '', role: 'employee', manager_id: '', workdays: [1, 2, 3, 4, 5] };
const blankPolicy = { name: '', annual_days: '', active: true };
const roles = { employee: 'Employee', manager: 'Manager', hr: 'HR' };

export function Staff({ user, api, revision, mutate, busy }) {
    const [search, setSearch] = useState('');
    const [activeSearch, setActiveSearch] = useState('');
    const [page, setPage] = useState(1);
    const [form, setForm] = useState(null);
    const staff = useRemote(api, withQuery('/employees', { search: activeSearch, page }), revision);
    const options = useRemote(api, '/employees/options', revision);

    function edit(employee) {
        setForm({ ...employee, ...employee.user, id: employee.id, manager_id: employee.manager_id ?? '' });
    }

    async function save(event) {
        event.preventDefault();
        const { id, name, email, role, department, phone, manager_id, workdays } = form;
        const values = { name, email, role, department, phone, manager_id: manager_id || null, workdays };
        const done = await mutate(id ? '/employees/' + id : '/employees', id ? 'PATCH' : 'POST', values,
            (result) => id ? 'Employee updated.' : result.invitation_sent ? 'Employee added and invitation sent.' : 'Employee added. Use Send password link to retry the invitation.');
        if (done) { setForm(null); if (!id) setPage(1); }
    }

    async function archive(employee) {
        if (window.confirm('Archive ' + employee.user.name + ' and revoke their access?')) {
            await mutate('/employees/' + employee.id, 'DELETE', undefined, 'Employee archived. Their leave history is retained.');
        }
    }

    function change(key) {
        return { value: form[key] ?? '', onChange: (event) => setForm({ ...form, [key]: event.target.value }) };
    }

    return <div className="stack">
        <div><button className="primary" onClick={() => setForm(blankEmployee)}>Invite employee</button></div>
        {form && <Panel title={form.id ? 'Edit employee' : 'Invite employee'}>
            <form className="form-stack" onSubmit={save}>
                <div className="form-grid">
                    <Field label="Name"><input {...change('name')} maxLength="255" required /></Field>
                    <Field label="Work email"><input type="email" {...change('email')} maxLength="255" readOnly={Boolean(form.id)} required /></Field>
                    <Field label="Department"><input {...change('department')} maxLength="255" required /></Field>
                    <Field label="Phone (optional)"><input type="tel" {...change('phone')} maxLength="30" /></Field>
                    <Field label="Role"><select {...change('role')} disabled={user.employee?.id === form.id && Boolean(form.id)}>
                        {Object.entries(roles).map(([id, label]) => <option value={id} key={id}>{label}</option>)}
                    </select></Field>
                    <Field label="Reports to"><select {...change('manager_id')} disabled={!options.data}>
                        <option value="">Unassigned</option>
                        {form.manager_id && options.data && !options.data.managers.some((manager) => manager.id === Number(form.manager_id)) &&
                            <option value={form.manager_id}>{form.manager || 'Assigned manager'} (archived)</option>}
                        {options.data?.managers.filter((manager) => manager.id !== form.id).map((manager) => <option value={manager.id} key={manager.id}>{manager.name}</option>)}
                    </select></Field>
                </div>
                {options.error && <p className="feedback error" role="alert">{options.error}</p>}
                <fieldset>
                    <legend>Working days</legend>
                    <div className="toolbar">
                        {workdayLabels.map((day, index) => {
                            const number = index + 1;
                            return <label className="checkbox" key={day}>
                                <input type="checkbox" checked={form.workdays.includes(number)} onChange={(event) => setForm({
                                    ...form, workdays: event.target.checked ? [...form.workdays, number] : form.workdays.filter((value) => value !== number),
                                })} />{day}
                            </label>;
                        })}
                    </div>
                </fieldset>
                <div className="toolbar">
                    <button className="primary" disabled={busy || !options.data || !form.workdays.length}>{buttonText(busy, form.id ? 'Save employee' : 'Send invitation')}</button>
                    <button type="button" onClick={() => setForm(null)}>Cancel</button>
                </div>
            </form>
        </Panel>}
        <Panel title="Employee directory">
            <form className="filters" onSubmit={(event) => { event.preventDefault(); setPage(1); setActiveSearch(search); }}>
                <Field label="Search by name or email"><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} /></Field>
                <button>Search</button>
            </form>
            <Remote state={staff}>{({ data, meta }) => <>
                <Table columns={['Employee', 'Department', 'Role', 'Manager', 'Status', 'Actions']} empty="No employees match your search.">
                    {data.map((employee) => <tr key={employee.id}>
                        <th scope="row">{employee.user.name}<small>{employee.user.email}</small></th>
                        <td>{employee.department}</td><td>{roles[employee.user.role]}</td><td>{employee.manager || 'Unassigned'}</td>
                        <td>{employee.user.active ? 'Active' : 'Archived'}</td>
                        <td><div className="toolbar">
                            <button disabled={busy} onClick={() => edit(employee)}>Edit</button>
                            {employee.user.active && employee.user.id !== user.id && <>
                                <button disabled={busy} onClick={() => mutate('/employees/' + employee.id + '/invite', 'POST', undefined, 'Password setup link sent.')}>Send password link</button>
                                <button disabled={busy} onClick={() => archive(employee)}>Archive</button>
                            </>}
                            {!employee.user.active && <button disabled={busy} onClick={() => mutate('/employees/' + employee.id + '/restore', 'POST', undefined, 'Employee restored.')}>Restore</button>}
                        </div></td>
                    </tr>)}
                </Table>
                <Pages meta={meta} setPage={setPage} />
            </>}</Remote>
        </Panel>
    </div>;
}

export function Policies({ api, revision, mutate, busy }) {
    const [page, setPage] = useState(1);
    const [form, setForm] = useState(null);
    const [holiday, setHoliday] = useState({ date: '', name: '' });
    const types = useRemote(api, '/leave-types?page=' + page, revision);
    const holidays = useRemote(api, '/holidays', revision);

    async function savePolicy(event) {
        event.preventDefault();
        const { id, name, annual_days, active } = form;
        const values = { name, annual_days: annual_days === '' ? null : Number(annual_days), active };
        if (await mutate(id ? '/leave-types/' + id : '/leave-types', id ? 'PATCH' : 'POST', values, 'Leave policy saved.')) setForm(null);
    }

    async function saveHoliday(event) {
        event.preventDefault();
        if (await mutate('/holidays', 'POST', holiday, 'Holiday added.')) setHoliday({ date: '', name: '' });
    }

    return <div className="stack">
        <Panel title="Leave types and allowances">
            <p className="muted">Allowances apply per calendar year. Leave the allowance blank for a type with no limit.</p>
            <div className="toolbar"><button className="primary" onClick={() => setForm(blankPolicy)}>Add leave type</button></div>
            {form && <form className="form-stack action-form" onSubmit={savePolicy}>
                <div className="form-grid">
                    <Field label="Name"><input value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} maxLength="255" required /></Field>
                    <Field label="Annual allowance in days"><input type="number" min="0" max="366" value={form.annual_days} onChange={(event) => setForm({ ...form, annual_days: event.target.value })} /></Field>
                </div>
                <label className="checkbox"><input type="checkbox" checked={form.active} onChange={(event) => setForm({ ...form, active: event.target.checked })} /> Available for new requests</label>
                <div className="toolbar"><button className="primary" disabled={busy}>{buttonText(busy, 'Save leave type')}</button><button type="button" onClick={() => setForm(null)}>Cancel</button></div>
            </form>}
            <Remote state={types}>{({ data, meta }) => <>
                <Table columns={['Leave type', 'Annual days', 'Status', 'Actions']} empty="No leave types have been configured.">
                    {data.map((type) => <tr key={type.id}>
                        <th scope="row">{type.name}</th><td>{type.annual_days ?? 'Unlimited'}</td><td>{type.active ? 'Active' : 'Archived'}</td>
                        <td><button aria-label={'Edit ' + type.name} onClick={() => setForm({ ...type, annual_days: type.annual_days ?? '' })}>Edit</button></td>
                    </tr>)}
                </Table>
                <Pages meta={meta} setPage={setPage} />
            </>}</Remote>
        </Panel>
        <Panel title="Public holidays">
            <p className="muted">Holiday changes apply when working days are calculated for new or edited requests.</p>
            <form className="filters" onSubmit={saveHoliday}>
                <Field label="Holiday date"><input type="date" value={holiday.date} onChange={(event) => setHoliday({ ...holiday, date: event.target.value })} required /></Field>
                <Field label="Holiday name"><input value={holiday.name} onChange={(event) => setHoliday({ ...holiday, name: event.target.value })} maxLength="255" required /></Field>
                <button disabled={busy}>Add holiday</button>
            </form>
            <Remote state={holidays}>{({ data }) => <Table columns={['Date', 'Holiday', 'Actions']} empty="No holidays have been added.">
                {data.map((item) => <tr key={item.id}>
                    <td>{dateLabel(item.date)}</td><th scope="row">{item.name}</th>
                    <td><button aria-label={'Remove ' + item.name} disabled={busy} onClick={() => {
                        if (window.confirm('Remove ' + item.name + ' from the holiday calendar?')) mutate('/holidays/' + item.id, 'DELETE', undefined, 'Holiday removed.');
                    }}>Remove</button></td>
                </tr>)}
            </Table>}</Remote>
        </Panel>
    </div>;
}

function toDateKey(date) {
    return date.toISOString().slice(0, 10);
}

export function Calendar({ api, revision }) {
    const [month, setMonth] = useState(() => {
        const now = new Date();
        return new Date(Date.UTC(now.getFullYear(), now.getMonth(), 1));
    });
    const [selected, setSelected] = useState(null);
    const year = month.getUTCFullYear();
    const index = month.getUTCMonth();
    const last = new Date(Date.UTC(year, index + 1, 0));
    const state = useRemote(api, withQuery('/calendar', { from: toDateKey(month), to: toDateKey(last) }), revision);
    const monthLabel = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(month);

    function move(offset) {
        setMonth(new Date(Date.UTC(year, index + offset, 1)));
        setSelected(null);
    }

    function dayLeaves(leaves, date) {
        return leaves.filter((leave) => leave.start_date <= date && leave.end_date >= date);
    }

    return <Panel title={monthLabel}>
        <div className="toolbar"><button onClick={() => move(-1)}>Previous month</button><button onClick={() => move(1)}>Next month</button></div>
        <Remote state={state}>{({ data, holidays }) => {
            const offset = (month.getUTCDay() + 6) % 7;
            const days = Array.from({ length: last.getUTCDate() }, (_, i) => toDateKey(new Date(Date.UTC(year, index, i + 1))));
            const filtered = selected ? dayLeaves(data, selected) : data;
            return <>
                <div className="calendar" aria-label={monthLabel}>
                    {workdayLabels.map((label) => <span className="calendar-weekday" key={label}>{label}</span>)}
                    {Array.from({ length: offset }, (_, i) => <span aria-hidden="true" key={'empty' + i} />)}
                    {days.map((date, i) => {
                        const count = dayLeaves(data, date).length;
                        const holiday = holidays.find((entry) => entry.date === date);
                        return <button type="button" aria-pressed={selected === date} aria-label={dateLabel(date) + ', ' + count + ' away' + (holiday ? ', ' + holiday.name : '')}
                            onClick={() => setSelected(selected === date ? null : date)} className="calendar-day" key={date}>
                            <strong>{i + 1}</strong>
                            {holiday && <span className="holiday-dot" title={holiday.name}>{holiday.name}</span>}
                            {count > 0 && <span className="away-count">{count} away</span>}
                        </button>;
                    })}
                </div>
                <h3>{selected ? dateLabel(selected) : 'Approved absences this month'}</h3>
                <Table columns={['Employee', 'Department', 'Dates']} empty="No approved absences in this view.">
                    {filtered.map((leave) => <tr key={leave.id}><th scope="row">{leave.employee}</th><td>{leave.department}</td><td>{dateRange(leave.start_date, leave.end_date)}</td></tr>)}
                </Table>
                {holidays.length > 0 && <ul className="holiday-list">{holidays.map((holiday) => <li key={holiday.id}>{dateLabel(holiday.date)} · {holiday.name}</li>)}</ul>}
            </>;
        }}</Remote>
    </Panel>;
}

export function Notifications({ state, mutate, busy }) {
    return <Panel title="Activity">
        <Remote state={state}>{({ unread, data }) => <>
            <div className="toolbar"><button disabled={busy || !unread} onClick={() => mutate('/notifications/read', 'PATCH', undefined, 'Notifications marked as read.')}>Mark all as read</button></div>
            {data.length === 0 ? <p className="empty">You have no notifications.</p> : <ul className="activity">
                {data.map((item) => <li key={item.id} className={item.read_at ? '' : 'unread'}>
                    <strong className="capitalize">{item.data.action}</strong> · {item.data.employee} · Request #{item.data.request_id}
                    {!item.read_at && <span className="new-label">Unread</span>}
                    <small>{new Date(item.created_at).toLocaleString()}</small>
                </li>)}
            </ul>}
        </>}</Remote>
    </Panel>;
}
