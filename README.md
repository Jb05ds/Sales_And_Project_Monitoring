# Sales and Project Monitoring

A Laravel + Vue system for managing client projects, sales performance, project approvals, reports, and analytics.

## Features

- Email/password login
- Manager and agent roles
- Agent project ownership and manager-wide visibility
- Project creation, editing, approval, rejection, and status history
- Automatic project size and duration calculations
- Late-project detection
- Dashboard sales totals and monthly targets
- Sales, status, late-project, and agent reports
- Filter-aware `.xlsx` report downloads and print-to-PDF reports
- Sales, status, agent, size, win-rate, and duration charts
- Responsive professional interface

## Tech Stack

- Laravel 12
- Vue 3
- Chart.js and Vue Chart.js
- PhpSpreadsheet for `.xlsx` report files
- MySQL
- Vite and Tailwind CSS

## Requirements

- PHP 8.2+
- Composer
- Node.js and npm
- MySQL
- XAMPP or another compatible local server

## Local Setup

1. Install dependencies:

   ```bash
   composer install
   npm install
   ```

2. Configure `.env` for your local MySQL database. The development database used by this project is:

   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=sales_and_project_monitoring
   DB_USERNAME=root
   DB_PASSWORD=
   ```

3. Generate the application key and run migrations:

   ```bash
   php artisan key:generate
   php artisan migrate
   ```

4. Seed the practice users, projects, and targets:

   ```bash
   php artisan db:seed
   ```

5. Build frontend assets:

   ```bash
   npm run build
   ```

6. Start the application:

   ```bash
   php artisan serve
   ```

   Open `http://127.0.0.1:8000`.

## Login Credentials

All seeded accounts use the password `password`.

| Role | Name | Email |
|---|---|---|
| Manager | Project Manager | `manager@example.com` |
| Agent | Agent A | `agent.a@example.com` |
| Agent | Agent B | `agent.b@example.com` |
| Agent | Agent C | `agent.c@example.com` |

If a demo login returns “Invalid email or password,” the database may not have been seeded yet. From the project root, run:

```bash
php artisan db:seed --force
php artisan optimize:clear
```

Then reload the page and try again. Seeding resets the demo account passwords to `password`.

The app refreshes its CSRF token after login and logout because Laravel rotates the session token during authentication. Keep the browser session active when creating or editing projects.

## Project Workflow

1. A project begins as an inquiry. The agent can submit it as **For approval**.
2. Agents can only maintain their own projects; managers can create projects and assign them to an agent.
3. The manager's dashboard and Approvals page show proposals waiting for review. Approval requires a planned start date and deadline; a proposed schedule before the server's current calendar date is shifted forward to keep approval valid. Rejection requires remarks.
4. The system records the approval date. Approved projects count as sales in the month they were approved.
5. After approval, changing progress to 1-99 sets status to Ongoing; 100 sets it to Completed.
6. Size is calculated from price, duration from start date and deadline (inclusive), and late status/days are calculated from the deadline and current status. None are stored as manually editable values.
7. Project date fields retain their selected calendar day in API responses and when opening project edits.
7. Project field changes are saved to project history with the acting user and time.

The database stores project name, client, description, price, workflow status, approval/start/deadline dates, progress, agent, and remarks. Project size, duration, overdue days, sales totals, and analytics are computed from those saved records.

Project dates are treated as calendar dates and displayed without browser-timezone conversion, so the selected day remains the same after saving.

## Reports and Analytics

Managers can view all agents' records; agents are restricted to their own. The four reports are sales, project status, late projects, and agent performance (sales count, total sales, win rate, and late projects). Date, size, status, and agent filters apply to report rows and totals. Use **Download Excel (.xlsx)** for a workbook or **Export PDF** and choose **Save as PDF** in the browser print dialog.

Analytics uses the same date range across charts and agent metrics. Clicking a bar or agent performance row opens the underlying project list. To update approved-project progress, select its **Edit progress** control in the project list, move the slider, then save; the project status follows the progress value.

## Testing

Run the Laravel test suite:

```bash
php artisan test
```

Build the frontend assets:

```bash
npm run build
```

## Development

- Work is maintained on the `development` branch.
- Do not run `migrate:fresh`, `migrate:refresh`, or `migrate:reset` on existing development data.
