# Bloom Retail: practical task (PHP 8 / Yii2 / MySQL)

Local environment in Docker: **PHP 8.3 + Apache + Yii2** backend and **MySQL 8.4**.
Docker is the only thing you need to install. You don't need PHP, Composer or MySQL on your machine.

## Requirements

- Docker Desktop (Windows / macOS) or Docker Engine + Compose plugin (Linux)
- Free ports `8080` (API) and `3307` (MySQL). You can change them, see [Configuration](#configuration).

Check:

```bash
docker --version
docker compose version
```

## Run

```bash
# 1. Get the code (git clone ... or unzip the archive), then go into the folder
cd bloom-tech-task

# 2. Build and start
docker compose up -d --build

# 3. Check it is alive
curl http://localhost:8080/health
# {"ok":true,"db":true,"php":"8.3.x","yii":"2.0.x"}
```

The first start takes 1–3 minutes (image build + MySQL init). On every start the `app` container:

1. waits until MySQL is healthy,
2. runs `composer install`,
3. applies migrations (`php yii migrate`),
4. inserts demo orders (`php yii seed`),
5. starts Apache.

Stop: `docker compose down`. Stop and **delete the DB data**: `docker compose down -v`.

## What's inside

| Service | URL / port | Notes |
|---|---|---|
| `app` | http://localhost:8080 | Yii2, PHP 8.3, Apache. Code from `./backend` is mounted live, so edits apply without a rebuild |
| `db` | `localhost:3307` | MySQL 8.4, utf8mb4, timezone Asia/Tashkent |

Databases:

| Database | Purpose | Tables |
|---|---|---|
| `bloom` | Yii2 app (task B1) | `orders` (+ migrations) |
| `b2_sales` | Task B2 (SQL report) | `products`, `orders`, `order_items`, with the data from the task |

Demo orders in `bloom.orders`:

| number | total_tiyin | status | Use |
|---|---|---|---|
| `B-000123` | 14 999 000 | new | matches the Demo Pay webhook example |
| `B-000124` | 5 000 000 | paid | already paid |
| `B-000125` | 2 500 000 | canceled | canceled |

DB credentials (from a host client such as DBeaver, TablePlus or DataGrip): host `127.0.0.1`, port `3307`, user `bloom` / `bloom` (root: `root` / `root`).

## Useful commands

```bash
# Logs
docker compose logs -f app
docker compose exec app tail -f runtime/logs/app.log

# Yii console
docker compose exec app php yii                       # list commands
docker compose exec app php yii migrate               # apply migrations
docker compose exec app php yii migrate/down 1        # roll back the last migration
docker compose exec app php yii migrate/create name   # new migration
docker compose exec app php yii seed/reset            # reset demo orders to their initial state

# MySQL shell
docker compose exec db mysql -ubloom -pbloom bloom
docker compose exec db mysql -ubloom -pbloom b2_sales

# Run an SQL file against the B2 database
docker compose exec -T db mysql -ubloom -pbloom --default-character-set=utf8mb4 --table b2_sales < b2/query.sql

# Shell inside the PHP container
docker compose exec app bash
```

### B3: ProductCard.vue (Vue 3 + Tailwind)

The B3 service runs on Node 22 in Docker. It is not started by a plain `docker compose up`.

```bash
# Demo page: http://localhost:5173
docker compose --profile b3 up -d b3

# Tests (Vitest)
docker compose run --rm b3 sh -c "npm ci && npm test"

# Stop the demo
docker compose --profile b3 stop b3
```

## Configuration

All settings have defaults in `docker-compose.yml`, so nothing has to be configured.
To override them, copy `.env.example` to `.env` and edit it:

```bash
cp .env.example .env
```

| Variable | Default | Meaning |
|---|---|---|
| `APP_PORT` | `8080` | host port for the API |
| `DB_HOST_PORT` | `3307` | host port for MySQL |
| `DB_NAME` / `DB_USER` / `DB_PASSWORD` | `bloom` | app database and user |
| `DB_ROOT_PASSWORD` | `root` | MySQL root password |
| `DEMO_PAY_SECRET` | `test-secret-123` | Demo Pay webhook signing secret (read by the app from `Yii::$app->params['demoPay']['secret']`) |
| `B3_PORT` | `5173` | host port for the B3 demo page |

After changing `.env`, run `docker compose up -d` again.

## Project layout

```
.
├── docker-compose.yml
├── .env.example
├── answers.md            # explanations and checks for Part B
├── b1/                   # B1: payment_transaction migration, webhook controller, checks
├── b2/                   # B2: report query, EXPLAIN benchmark script
├── b3/                   # B3: ProductCard.vue + tests and demo page (Vite)
├── docker/
│   ├── php/              # Dockerfile, Apache vhost, php.ini, entrypoint
│   └── mysql/init/       # SQL run on the first DB start (creates b2_sales)
└── backend/              # Yii2 application (loads b1/ via the @b1 alias)
    ├── config/           # web.php, console.php, db.php, params.php
    ├── controllers/      # HTTP controllers
    ├── commands/         # console commands (seed)
    ├── migrations/
    ├── runtime/          # logs, cache (not in git)
    └── web/index.php     # entry point
```

## Troubleshooting

- **`port is already allocated`**: set another `APP_PORT` / `DB_HOST_PORT` in `.env`.
- **Start from a clean DB**: `docker compose down -v && docker compose up -d --build`.
  Scripts in `docker/mysql/init` run only when the DB volume is empty.
- **`app` exits right after start**: `docker compose logs app` shows the migration or composer error.
- **Windows**: keep the project on a local drive. Line endings are handled by `.gitattributes` and the Dockerfile.
