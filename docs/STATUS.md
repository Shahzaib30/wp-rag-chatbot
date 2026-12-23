# Project status

The backend (plan 1 of 3) is implemented and reviewed on the `backend` branch; it is not merged or pushed. Updated 2026-12-23.

## Done

- Design: `docs/superpowers/specs/2026-12-17-wp-rag-chatbot-design.md`. Includes the launch assumptions the owner accepted.
- `.gitignore`, which keeps `.env` out of git.
- Models chosen by the owner on 2026-12-23: `Qwen/Qwen3-Embedding-0.6B-Q` for embeddings (vector size 1024) and `Xenova/ms-marco-MiniLM-L-6-v2` reranking the top 20 candidates. The design is updated.
- Checked: the DeepSeek key in `.env` works, `deepseek-flash` is available, and DeepSeek has no embeddings endpoint.
- The backend, on the `backend` branch, under `backend/`: API, indexing worker, CLI, database migration, Docker image. How to run it is in `backend/README.md`.

## Verified (2026-12-23)

- `uv run ruff check .` and `ruff format --check .`: clean.
- `uv run pytest`, against a real PostgreSQL: 762 passed, 3 slow tests deselected.
- `uv run pytest -m slow`, with the real embedding and reranking models: 3 passed.
- `docker build`: the image (800 MB) imports the app, worker and CLI. As its non-root user it cleaned a page, ran the migration and the CLI on a scratch database, started the API (ready, API docs off, health check healthy) and started the worker. A first start began downloading models into an empty volume; the download was not waited for.
- After the final review's fixes the image was rebuilt: it imports the app, worker and CLI, and cleans a page. The other image checks above were made before them.
- With real uvicorn: a second API process is refused at startup, and a 62 KB path no longer delays other requests.
- DeepSeek, with `deepseek-flash` and thinking disabled: the real answer prompt over two short passages gave a cited answer to a question they answer, and the no-answer signal to one they do not. Two questions only; the answer-quality set is part of plan 3. The automated tests never call it.

## Known gaps

- Reranking quality outside English is unproven.
- The rerank threshold is untuned until the answer-quality set in plan 3.
- One manual disconnect test against a real server is still owed.
- Page text hidden through CSS classes or off-screen positioning is not detected.
- A heading element that wraps all of a page's content loses that text.
- Cold model download into an empty volume not yet verified end to end.
- An email address directly preceded by more than 64 unbroken word characters (for example in text without spaces) is not masked.
- The API exits at startup if PostgreSQL is unreachable, so production needs a restart policy or start order (plan 3).

## Benchmark results (2026-12-23)

Run with `docs/research/model_benchmark.py` on 4 threads of the 12-core development machine, not the target server. Times are median seconds. "Full" passages are 1,600 characters, about one chunk. "Short" passages are cut to 700 characters.

| Embedding model | Vector size | One question | 8 chunks | Peak memory |
|---|---|---|---|---|
| Qwen/Qwen3-Embedding-0.6B-Q | 1024 | 0.413 | 9.873 | 1.88 GB |
| sentence-transformers/paraphrase-multilingual-mpnet-base-v2 | 768 | 0.014 | 1.621 | 1.97 GB |

| Reranker | 8 full | 12 full | 20 full | 30 full | 12 short | 20 short | 30 short | Peak memory |
|---|---|---|---|---|---|---|---|---|
| BAAI/bge-reranker-v2-m3-int8 | 3.586 | 5.469 | 9.338 | 14.332 | 2.365 | 3.910 | 5.672 | 1.26 GB |
| BAAI/bge-reranker-base | 2.378 | 3.355 | 8.143 | 9.372 | 1.234 | 2.007 | 2.961 | 1.96 GB |
| Xenova/ms-marco-MiniLM-L-6-v2 (English only) | 0.407 | 0.607 | 1.008 | 1.509 | 0.225 | 0.380 | 0.574 | 0.30 GB |

The design's starting reranker, bge-reranker-v2-m3-int8, cannot meet the 1.5 second budget at any candidate count tested. Models are cached in `~/.cache/wprag-models` (3.8 GB).

## Next steps

1. Decide how to integrate the `backend` branch (merge to `main`, or open a pull request).
2. Write and build plan 2 (the WordPress plugin), against `backend/API.md`.
3. Write and build plan 3 (demo, browser tests, CI and production setup).
