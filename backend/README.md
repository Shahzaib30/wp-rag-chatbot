# wprag backend

The API and indexing worker of the WordPress RAG chatbot. Python 3.11, PostgreSQL with pgvector.
The HTTP API is described in [API.md](API.md).

## Run exactly one API process

**One container, one uvicorn worker.** The limits on concurrent chats are counted in the
process's memory, so every extra process or replica multiplies them. Keep `--workers 1`, do not
scale the API service, and leave `WEB_CONCURRENCY` unset (the app refuses to start when it is set
to anything but 1).

The API also holds a lock in PostgreSQL while it runs. A second worker or replica on the same database
stops at startup with "Another API process is running on this database". So when upgrading, stop the
old container before starting the new one. The lock belongs to one database connection: if that is
lost, as when PostgreSQL restarts, the API runs on without it until its own next start. It must be a
direct connection, not a pooler in transaction mode.

Always pass `--workers 1`: without it uvicorn takes the worker count from `WEB_CONCURRENCY` and
keeps restarting the workers that refuse, instead of exiting.

## Tests

Tests run against a real, throwaway PostgreSQL on 127.0.0.1:54329. Each run resets it.

```bash
cd backend
docker compose -f docker-compose.test.yml up -d --wait
uv run pytest
uv run ruff check . && uv run ruff format --check .
WPRAG_MODEL_CACHE_DIR=~/.cache/wprag-models uv run pytest -m slow   # real models, downloads them if absent
```

No test calls DeepSeek.

## Environment

| Variable | Needed by | Default | Meaning |
|---|---|---|---|
| `WPRAG_DATABASE_URL` | API, worker, CLI, migrations | required | `postgresql+asyncpg://wprag_app:...` |
| `WPRAG_OWNER_DATABASE_URL` | migrations | none | Owner connection. Migrations refuse to run without it |
| `WPRAG_APP_DB_PASSWORD` | migrations | none | Password given to `wprag_app` when the migration creates it |
| `WPRAG_MASTER_KEY` | all | required | Fernet key that encrypts the sites' secrets |
| `WPRAG_OPERATOR_TOKEN` | API | none | Bearer token of the operator API, at least 32 characters |
| `DEEPSEEK_API_KEY` | API | none | Key for the answer model |
| `WPRAG_LLM_BASE_URL` | API | `https://api.deepseek.com` | Any OpenAI-compatible service |
| `WPRAG_LLM_MODEL` | API | `deepseek-flash` | |
| `WPRAG_LLM_EXTRA_BODY` | API | `{"thinking": {"type": "disabled"}}` | JSON added to each model request |
| `WPRAG_MODEL_CACHE_DIR` | API, worker | `/models` | Where models are kept |
| `WPRAG_EMBEDDING_MODEL` | API, worker | `Qwen/Qwen3-Embedding-0.6B-Q` | 1024 dimensions |
| `WPRAG_RERANK_MODEL` | API | `Xenova/ms-marco-MiniLM-L-6-v2` | |
| `WPRAG_RERANK_CANDIDATES` | API | `20` | |
| `WPRAG_RERANK_KEEP` | API | `6` | |
| `WPRAG_RERANK_THRESHOLD` | API | `0.0` | Not tuned yet |
| `WPRAG_MAX_MESSAGE_CHARS` | API | `1000` | |
| `WPRAG_MAX_INGEST_BYTES` | API | `5000000` | |

"All" is the API, worker, CLI and migrations. The API refuses to start without a usable
`DEEPSEEK_API_KEY`, `WPRAG_MASTER_KEY` and `WPRAG_OPERATOR_TOKEN`.

**Do not give the API or the worker `WPRAG_OWNER_DATABASE_URL`.** The owner is not bound by row-level
security, so whoever gets hold of that URL can read every site.

An operator token: `python -c "import secrets; print(secrets.token_urlsafe(32))"`. A Fernet key:
`python -c "from cryptography.fernet import Fernet; print(Fernet.generate_key().decode())"`.

**Tracing stays off.** LangGraph can send every run, chat text included, to LangSmith. The code turns
that off for each chat whatever the environment says, and the image also sets
`LANGSMITH_TRACING=false` and `LANGCHAIN_TRACING_V2=false`.

## Commands

```bash
docker build -t wprag-backend .
```

Put the variables in env files that stay out of git: `backend.env` for the API, worker and CLI, and
`migrations.env` with `WPRAG_OWNER_DATABASE_URL` and `WPRAG_APP_DB_PASSWORD` for the migrations alone.

**Migrations**, before the first start and after each upgrade:

```bash
docker run --rm --env-file backend.env --env-file migrations.env wprag-backend alembic upgrade head
```

`WPRAG_OWNER_DATABASE_URL` must name a superuser or a role with `BYPASSRLS`: it owns the tables and
the function through which the worker claims jobs across sites. The API and the worker connect
with `WPRAG_DATABASE_URL` as `wprag_app`, which row-level security limits to one site at a time.

**API** (the image's default command):

```bash
docker run -d --env-file backend.env -v wprag-models:/models -p 127.0.0.1:8000:8000 wprag-backend
```

which runs
`uvicorn wprag.api.app:build_app --factory --host 0.0.0.0 --port 8000 --workers 1 --no-access-log`.
`build_app` is a factory, so importing `wprag.api.app` loads nothing and needs no environment. Keep
`--no-access-log`: the app writes its own access line, and uvicorn's would include query strings.
`/docs`, `/redoc` and `/openapi.json` are off.

The models load before the server accepts requests, and a first start downloads them into
`/models`. Until then `/healthz` and `/readyz` do not answer. `/readyz` also checks the database.

**Worker:**

```bash
docker run -d --env-file backend.env -v wprag-models:/models --no-healthcheck wprag-backend python -m wprag.worker
```

The image's health check asks the API's port, hence `--no-healthcheck`. The worker cleans each
page in a child process that may use up to 1 GiB, so allow that much memory on top of the loaded
model for every page being cleaned (one per worker).

**CLI:**

```bash
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli create-site --name "Shop" --origin https://shop.example
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli list-sites
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli update-site <site_id> --origin https://shop.example --monthly-message-cap 10000
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli issue-key <site_id>
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli revoke-key <site_id> <kid>
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli delete-site <site_id>
```

A key is printed once, when it is issued. `update-site --help` lists what can be changed; `--origin`
replaces all the site's origins, so repeat it for each one.

Containers need a route to PostgreSQL: put them on its Docker network and use its service name in
the database URLs. The production setup is part of plan 3.
