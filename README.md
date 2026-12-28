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
- CSV/Excel-compatible exports and browser PDF/print
- Sales, status, agent, size, win-rate, and duration charts
- Responsive professional interface

## Tech Stack

- Laravel 12
- Vue 3
- Chart.js and Vue Chart.js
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

1. A project begins as an inquiry or for approval.
2. Agents maintain their own projects.
3. Managers approve or reject projects.
4. Approved projects count as sales in the month they were approved.
5. Progress changes after approval move projects into Ongoing or Completed.
6. Status and progress changes are saved to project history.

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
