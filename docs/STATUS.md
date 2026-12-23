# Project status

Resumed 2026-12-23. No product code exists yet.

## Done

- Design: `docs/superpowers/specs/2026-12-17-wp-rag-chatbot-design.md`. Includes the launch assumptions the owner accepted.
- `.gitignore`, which keeps `.env` out of git.
- Models chosen by the owner on 2026-12-23: `Qwen/Qwen3-Embedding-0.6B-Q` for embeddings (vector size 1024) and `Xenova/ms-marco-MiniLM-L-6-v2` reranking the top 20 candidates. The design is updated.
- Checked: the DeepSeek key in `.env` works, `deepseek-flash` is available, and DeepSeek has no embeddings endpoint.

## Not finished

- **Implementation plans.** The backend plan is written and awaits review. The plugin and demo plans are not written.
- **Git.** Nothing has been committed. The repository has no commits.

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

1. Review the backend plan, `docs/superpowers/plans/2026-12-23-wp-rag-chatbot-backend.md`, then build it. It is plan 1 of 3.
2. Write and build plan 2 (the WordPress plugin), then plan 3 (demo, browser tests, CI and production setup).
