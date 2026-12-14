# MJ's Shawarma System

React JavaScript/JSX frontend and Laravel REST API with PostgreSQL/PostGIS,
customer and staff workflows, point-of-sale operations, and Manager workspaces.

## Requirements

- Docker Desktop with Docker Compose
- Node.js 20.19+ or 22.12+

The Laravel setup runs in a PHP Docker image, so Composer and PHP do not need to
be installed on the host.

## First-time setup (PowerShell)

Start Docker Desktop and wait until it reports that it is running. Then, from
the project folder:

```powershell
powershell -ExecutionPolicy Bypass -File .\setup.ps1
```

The script:

1. Creates `.env` with random local passwords and an `APP_KEY`. An existing
   `.env` is kept. The file is git-ignored; never commit it.
2. Builds and starts the PostGIS database and the Laravel API
   (`docker compose up -d --build db backend`).
3. Runs the migrations.
4. Creates the default staff accounts (`php artisan db:seed`).
5. Creates `frontend/.env.local` and runs `npm install`.

It is safe to run again. Then start the website:

```powershell
cd frontend
npm run dev
```

Open `http://localhost:5173`. The Laravel API is at `http://localhost:8000`.

### Default staff accounts

Accounts live in the database, not in git, so every new clone or new database
volume gets them from the seeder:

| Role    | Email                      | Password        |
| ------- | -------------------------- | --------------- |
| Manager | `manager@mjshawarma.local` | `Manager@12345` |
| Cashier | `cashier@mjshawarma.local` | `Cashier@12345` |

These are local development accounts only; the seeder refuses to run in
production.

### Manual setup

The same steps without the script:

```powershell
Copy-Item .env.example .env
# Fill in distinct, non-empty values for every password in .env, and set
# APP_KEY to "base64:" followed by 32 random bytes in Base64.
docker compose up -d --build db backend
docker compose --profile migration run --rm backend-migrate
docker compose --profile migration run --rm backend-migrate php artisan db:seed --force
Set-Location frontend
Copy-Item .env.example .env.local
npm install
npm run dev
```

Do not run the `laravel-setup` profile or `php artisan key:generate`: the
Laravel project already exists in `backend/`, and the API reads `APP_KEY` from
the root `.env`.

On a new database volume, initialization creates the application, migration,
and test roles plus the separate `shawarma_test` database. It enables PostGIS
in both databases. Existing volumes are not reinitialized, so if you change the
passwords in `.env` later, remove the volume with `docker compose down -v`
(this deletes the local data) and run the setup again.

The database is available on port `5432`. If Docker reports that the port is
not available, run `netstat -ano | findstr :5432` and stop whatever is using it
(often a PostgreSQL service installed on Windows).

### Daily use

```powershell
docker compose up -d db backend   # start the database and API
cd frontend; npm run dev          # start the website
docker compose down               # stop the database and API (data is kept)
```

## Useful commands

Run Laravel migrations from another terminal:

```powershell
docker compose --profile migration run --rm backend-migrate
```

Run the PostgreSQL test suite only against the dedicated test database:

```powershell
docker compose --profile test run --rm backend-test
```

## Project layout

```text
frontend/                 React, JavaScript/JSX, Vite, and Axios
backend/                  Laravel project
docker/php/               PHP image used by Laravel
docker/postgres/           PostGIS initialization
docker/nginx/              Production Nginx configuration
docker-compose.yml         Local API and database services
setup.ps1                  One-command first-time setup
```

The frontend talks to the API through the Axios client in `frontend/src/api/`.
Sanctum uses same-site browser sessions. Redis is intentionally omitted until
the app needs it. The Nginx configuration is a starting point only; production
TLS, deployment orchestration, secrets management, monitoring, and tested
backup/recovery procedures still require deployment-specific setup.
