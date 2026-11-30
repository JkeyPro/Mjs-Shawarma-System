# MJ's Shawarma System

React JavaScript/JSX frontend and Laravel REST API with PostgreSQL/PostGIS,
customer and staff workflows, point-of-sale operations, and Manager workspaces.

## Requirements

- Docker Desktop with Docker Compose
- Node.js 20.19+ or 22.12+

The Laravel setup runs in a PHP Docker image, so Composer and PHP do not need to
be installed on the host.

## First-time setup (PowerShell)

1. Copy the local database settings:

   ```powershell
   Copy-Item .env.example .env
   ```

   Set distinct, non-empty local passwords for `POSTGRES_PASSWORD`,
   `SHAWARMA_APP_PASSWORD`, `SHAWARMA_MIGRATOR_PASSWORD`, and
   `SHAWARMA_TEST_PASSWORD`. Keep these values in the ignored `.env` file and
   never commit them.

2. Generate a fresh Laravel project in `backend/`:

   ```powershell
   docker compose --profile setup run --build --rm laravel-setup
   ```

   Run this once, while `backend/` is empty.

3. Start the API and PostGIS database:

   ```powershell
   docker compose up --build db backend
   ```

4. Generate the application key, then run migrations through the dedicated
   migration user:

   ```powershell
   docker compose exec backend php artisan key:generate
   docker compose --profile migration run --rm backend-migrate
   ```

   On a new database volume, initialization creates the application, migration,
   and test roles plus the separate `shawarma_test` database. It enables PostGIS
   in both databases. Existing volumes are not reinitialized.

5. In a separate terminal, start the frontend:

   ```powershell
   Set-Location frontend
   Copy-Item .env.example .env.local
   npm install
   npm run dev
   ```

   Open the Vite address printed in the terminal (normally
   `http://localhost:5173`). The Laravel API is at `http://localhost:8000`.

The database is available on port `5432`. PostGIS is enabled when the database
volume is first created.

## Useful commands

Run Laravel migrations from another terminal:

```powershell
docker compose --profile migration run --rm backend-migrate
```

Run the PostgreSQL test suite only against the dedicated test database:

```powershell
docker compose --profile test run --rm backend-test
```

Stop the services with `Ctrl+C`. To start them detached, use
`docker compose up --build -d db backend`, then stop them with
`docker compose down`. The named database volume preserves data between runs.

## Project layout

```text
frontend/                 React, JavaScript/JSX, Vite, and Axios
backend/                  Laravel project (created by the setup command)
docker/php/               PHP image used by Laravel
docker/postgres/           PostGIS initialization
docker/nginx/              Production Nginx configuration
docker-compose.yml         Local API and database services
```

The frontend talks to the API through the Axios client in `frontend/src/api/`.
Sanctum uses same-site browser sessions. Redis is intentionally omitted until
the app needs it. The Nginx configuration is a starting point only; production
TLS, deployment orchestration, secrets management, monitoring, and tested
backup/recovery procedures still require deployment-specific setup.
