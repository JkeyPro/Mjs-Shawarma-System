# MJ's Shawarma System

MJ's Shawarma is a React/Vite customer and staff application backed by a Laravel REST API, PostgreSQL/PostGIS, and Docker Compose. It includes customer ordering and tracking, checkout and delivery coverage, cashier POS operations, receipts and payments, manager inventory/catalog/staff workflows, refunds, reports, and role-based authentication.

## Repository contents

The repository contains the application source of truth:

- `frontend/` — React 19, JSX, Vite, Axios, Leaflet, and staff/customer workspaces.
- `backend/` — Laravel 13 API, Sanctum authentication, services, models, controllers, Blade receipt/report views, migrations, seeder, and PHPUnit tests.
- `docker/` and `docker-compose.yml` — PHP, PostGIS, development frontend, migration, and test containers.
- `.github/workflows/ci.yml` — frontend lint/build, PHP checks, Compose validation, and PostgreSQL/PostGIS tests.
- `docs/` — requirements, database design, import samples, and UI design references.

Do not commit local environment files, credentials, dependency directories, build output, logs, or database volumes. The ignore rules already exclude these files while keeping all source code, migrations, lockfiles, documentation, and CI configuration tracked.

## Requirements

- Docker Desktop with Docker Compose
- Node.js 20.19+ or 22.12+ when running the frontend outside Docker
- Git

The normal backend workflow runs PHP and Composer inside Docker; PHP and Composer are not required on the host.

## First-time setup with Docker

From PowerShell at the repository root:

```powershell
Copy-Item .env.example .env
```

Edit `.env` and set unique local values for:

```text
POSTGRES_PASSWORD
SHAWARMA_APP_PASSWORD
SHAWARMA_MIGRATOR_PASSWORD
SHAWARMA_TEST_PASSWORD
APP_KEY
```

Generate a key using Docker and copy the output into the root `.env` as `APP_KEY`:

```powershell
docker run --rm php:8.4-cli php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"
```

Start PostgreSQL/PostGIS and the Laravel API:

```powershell
docker compose up --build db backend
```

In a second terminal, run the migrations using the dedicated migration role:

```powershell
docker compose --profile migration run --rm backend-migrate
```

The first database initialization creates the application, migration, and test roles, the `shawarma_test` database, and the PostGIS extensions. Existing Docker volumes are preserved; initialization scripts only run when the database volume is created for the first time.

The API is available at `http://localhost:8000`.

## Frontend setup

The recommended local development workflow runs Vite on the host:

```powershell
Set-Location frontend
Copy-Item .env.example .env.local
npm ci
npm run dev
```

Open `http://localhost:5173`. Vite proxies `/api` and `/sanctum` to the Laravel API, so browser requests remain same-origin for Sanctum cookies.

The frontend can also run in Docker:

```powershell
docker compose up --build frontend
```

Use either the host Vite workflow or the Docker frontend workflow, not both on port `5173`.

## Database and seed data

Apply schema changes through the migration container:

```powershell
docker compose --profile migration run --rm backend-migrate
```

The current `DatabaseSeeder` creates only the Laravel example user. It does not create a complete operational catalog, staff setup, or production data. Run it only when that example record is wanted:

```powershell
docker compose exec backend php artisan db:seed --force
```

Product catalog imports can use the clean sample at `docs/sample-product-import.csv`. Manager product imports also support the legacy recipe-oriented CSV format shown in `docs/messy-product-import.csv`.

## GitHub Actions CI

The workflow in `.github/workflows/ci.yml` runs on pushes to `main`, `develop`, and `feature/**`, on pull requests targeting `main` or `develop`, and when manually dispatched. It cancels an older in-progress run for the same branch or pull request.

The pipeline includes:

- Frontend dependency installation with `npm ci`, Oxlint, and a production Vite build.
- Composer manifest/lock validation, dependency installation, PHP syntax checks, Laravel Pint, route registration, and configuration-cache validation.
- Docker Compose validation with CI-only credentials.
- An isolated PostgreSQL 16/PostGIS test database named `shawarma_test`, guarded migrations, and the complete PostgreSQL PHPUnit suite.

No production database, repository secrets, API keys, or deployment credentials are used by CI. Workflow permissions are limited to read-only repository contents.

To review results, open the repository's **Actions** tab or open the checks shown on a pull request. A pull request should not be merged until all required checks are green. If CI fails, open the failed job, expand the failing step, reproduce the command locally using the setup instructions below, and push a focused fix to the same branch.

The frontend currently has no `test` script, so CI runs its configured lint and build checks. Backend integration tests run against PostgreSQL/PostGIS rather than a developer or production database.

## Tests and checks

Frontend checks:

```powershell
Set-Location frontend
npm ci
npm run lint
npm run build
```

Backend syntax, formatting, and route checks are run by CI. With the backend dependencies available:

```powershell
Set-Location backend
vendor/bin/pint --test
php artisan route:list --json > $null
```

Run the guarded PostgreSQL/PostGIS suite against the dedicated test database. This command creates the schema in `shawarma_test` before running PHPUnit:

```powershell
Set-Location ..
docker compose --profile test run --build --rm backend-test sh -lc 'php tests/Support/require_pgsql_test_database.php && php artisan migrate --force --no-interaction && ./vendor/bin/phpunit --configuration=phpunit.pgsql.xml'
```

The CI workflow performs the safety check, migrates `shawarma_test`, and then runs PHPUnit. Do not point the test suite at the development database.

## Useful commands

```powershell
# Start services in the background
docker compose up --build -d db backend

# View service status
docker compose ps

# Stop services; the named database volume is retained
docker compose down
```

The database is exposed locally on `127.0.0.1:5432`. The API uses PostgreSQL/PostGIS through Docker. Routing provider credentials, when needed, belong only in local/backend environment configuration and must never be committed.

## Team handoff

1. Clone the repository and check out the shared feature branch or the branch agreed by the team.
2. Copy `.env.example` to `.env` and create unique local secrets.
3. Start `db` and `backend`, then run the migration profile.
4. Copy `frontend/.env.example` to `frontend/.env.local`, run `npm ci`, and start Vite.
5. Use the PostgreSQL test profile for backend tests and `npm run lint`/`npm run build` for frontend verification.

Never commit `.env`, `frontend/.env.local`, API keys, passwords, `vendor/`, `node_modules/`, `dist/`, logs, or generated test output.
