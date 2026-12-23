# wprag backend

The API and indexing worker of the WordPress RAG chatbot. Python 3.11, PostgreSQL with pgvector.

## Run exactly one API process

**One container, one uvicorn worker.** The limits on concurrent chats are counted in the
process's memory, so every extra process or replica multiplies them. Keep `--workers 1`, do not
scale the API service, and leave `WEB_CONCURRENCY` unset (the app refuses to start when it is set
to anything but 1). The app cannot detect `--workers 2` or a second replica.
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
| `WPRAG_OWNER_DATABASE_URL` | all | required | Owner connection, used only by migrations |
| `WPRAG_APP_DB_PASSWORD` | migrations | none | Password given to `wprag_app` when the migration creates it |
| `WPRAG_MASTER_KEY` | all | required | Fernet key that encrypts the sites' secrets |
| `WPRAG_OPERATOR_TOKEN` | all | required | Bearer token of the operator API |
| `DEEPSEEK_API_KEY` | API | empty | Key for the answer model |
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

"All" includes the API, worker, CLI and migrations: each loads the same settings, so each needs
every required variable.

A Fernet key: `python -c "from cryptography.fernet import Fernet; print(Fernet.generate_key().decode())"`.

**Tracing must stay off.** LangGraph can send every run, chat text included, to LangSmith. The
image sets `LANGSMITH_TRACING=false` and `LANGCHAIN_TRACING_V2=false`. Do not override them, and set
both when running outside the image.

## Commands

```bash
docker build -t wprag-backend .
```

Put the variables in an env file that stays out of git.

**Migrations**, before the first start and after each upgrade:

```bash
docker run --rm --env-file backend.env wprag-backend alembic upgrade head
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
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli issue-key <site_id>
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli revoke-key <site_id> <kid>
docker run --rm --env-file backend.env wprag-backend python -m wprag.cli delete-site <site_id>
```

A key is printed once, when it is issued.

Containers need a route to PostgreSQL: put them on its Docker network and use its service name in
the database URLs. The production setup is part of plan 3.
