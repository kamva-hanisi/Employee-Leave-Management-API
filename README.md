# LeaveDesk

LeaveDesk is an employee leave portal with a Laravel API and a React frontend.

## Start locally

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
npm run build
php artisan serve
```

On PowerShell, use `Copy-Item .env.example .env` in place of `cp`. Configure a database in `.env` first. For SQLite, create an empty `database/database.sqlite` file if it does not exist and set `DB_CONNECTION=sqlite` with the other `DB_*` overrides removed. MySQL and PostgreSQL are also supported.

Set `APP_URL=http://127.0.0.1:8000` for the integrated local app. Create or promote the first HR account after migrating.

```bash
php artisan leave:hr hr@example.com --name="HR Administrator"
```

Open the password setup link and sign in at the configured app URL. With the local `log` mailer, the message is written to `storage/logs/laravel.log`. Configure a real mail transport before inviting staff. The optional seeder adds leave types without demo accounts. HR can set the actual allowances, work schedules, managers, and holidays through the interface.

## Staff workflows

- Employees can apply for their own leave, edit or withdraw a pending request, check their balances, and see the decisions and notes on their requests.
- Managers can review requests from direct reports and cancel approved leave for their team with a reason. HR can review and cancel across the organization. Reviewers cannot decide their own requests.
- HR can invite, archive, and restore staff, manage approver assignments and working days, set leave allowances and public holidays, and export filtered reports as CSV.
- The calendar shows approved absences and public holidays. Staff can see absences in their own department, managers can also see their direct reports, and HR can see all departments. Leave reasons stay in the request details.
- Request activity produces in-app notifications. Invitations and password recovery use email.

Allowances apply per leave type and calendar year. A blank allowance allows unlimited days. Pending requests reserve days, approved requests consume them, and rejected, withdrawn, or cancelled requests release them. New and edited requests use the employee’s work schedule and the current holiday list. Existing requests created before day counts were recorded are estimated on a Monday-to-Friday basis. HR should verify these estimates against historical records before relying on them for payroll.

## Deploy

Run `php artisan migrate --force` against the existing database. Staff accounts created before roles were introduced start as employees. Use `php artisan leave:hr` to establish HR access after the upgrade. Record manager assignments, allowances, work schedules, and public holidays before opening the portal to staff.

For a single host, run `npm run build` and serve Laravel from its `public` directory. For separate hosting, run `npm run build:frontend` and deploy `dist` with `VITE_API_BASE_URL` set to the Laravel origin. Set Laravel’s `FRONTEND_URL` to the complete public frontend URL, including the repository path if using GitHub Pages. Keep `APP_URL` pointed at the Laravel host. Configure the API host’s CORS policy for the frontend origin and set a production mail transport. GitHub Pages builds use the repository variable `VITE_API_BASE_URL`.

## Verify

```bash
npm run build
npm run build:frontend
php artisan test
```

The feature suite uses an in-memory SQLite database and an array mail transport. Enable the PHP PDO SQLite extension locally to run it.
