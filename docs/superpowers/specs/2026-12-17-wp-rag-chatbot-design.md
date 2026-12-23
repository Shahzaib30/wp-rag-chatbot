# WordPress RAG chatbot: design

Date: 2026-12-17
Status: approved 2026-12-17. The owner said "start" after being offered the defaults in section 1.1

Labels used below: **[Decided]** was decided by the project owner. **[Call]** was decided by the designer and can be changed by the owner. Anything unlabelled comes straight from the original request.

## 1. Intent

A site owner installs a WordPress plugin, pastes in a backend address and API key, and clicks "Index my site". Visitors then get a chat widget that answers from that site's own pages, streams its replies, and links to the pages it used. One backend serves many sites.

**[Decided]** This is a professional product for real sites, not a portfolio piece. Where a shortcut would do for a demo but fail on a live customer site, take the production route.

### Done when

On the local demo, a person can install the plugin, index the sample pages, ask a question in the widget, and get a streamed answer with source links.

### 1.1 Launch assumptions

Offered as defaults and accepted by the owner on 2026-12-17:

- **Hosting**: one 4-core, 8 GB server run by the owner, for up to about 20 small sites and a few simultaneous chats. The project includes a production Docker setup with HTTPS, backups and a deployment guide. Carrying out the deployment is not included.
- **Languages**: multilingual models, with answer quality tested in English only for now. Languages written without spaces, such as Chinese and Japanese, are not supported for keyword search yet.
- **Distribution**: a private zip with a built-in updater, written to WordPress.org's rules so it can be published there later. The public name is "WP RAG Chatbot", slug `wp-rag-chatbot`, prefix `wprag`.

### Goals

- Answers come only from the site's indexed content, with sources, or the bot says it doesn't know.
- One site can never see another site's content, conversations or usage.
- A busy chat never ties up the WordPress server.
- Editing, unpublishing or deleting a page is reflected in answers without manual work.

### Non-goals for this version

- Billing, plans, self-service sign-up, or a web dashboard for the backend operator.
- Viewing conversations inside WordPress admin. The backend exposes them by API.
- Human handoff or live chat.
- Indexing PDFs, media files, comments, or WooCommerce fields such as price and stock. A filter hook lets developers add text.
- Network-wide WordPress multisite management. Activating per site works.

### Anti-goals: these make it a failure even if it runs

- Confident answers that the pages don't support.
- The API key appearing in page source, browser traffic or logs.
- Private, draft or password-protected content appearing in an answer.
- Slowing down page loads or the post editor.

## 2. Approaches considered

| Approach | Trade-off |
|---|---|
| **A. Direct streaming with one-time passes. Chosen [Decided]** | WordPress issues a signed, short-lived, single-use pass per message, and the browser streams from the backend. No PHP worker is held and WordPress-side buffering can't break streaming. The backend needs a public HTTPS address. |
| B. Everything through WordPress | One address and a private backend, but each open reply holds a PHP worker, and some hosts buffer the stream. |
| C. Direct, falling back to the proxy | Works in the most places, but doubles the security-sensitive code. |

## 3. System shape

~~~
Visitor's browser                WordPress + plugin             Backend
  | open chat: GET session ------> |                              |
  | <------- nonce, visitor cookie |                              |
  | send: POST pass (nonce) -----> | rate limit, sign pass        |
  | <------------------ pass       |                              |
  | POST /v1/chat (pass, message) ------------------------------> | check pass, run graph
  | <=============== SSE: tokens, sources, done ================= |
                                   | POST /v1/ingest (API key) -> | queue
                                   | GET /v1/index/status ------> | worker embeds
~~~

Repository layout **[Call]**:

~~~
plugin/wp-rag-chatbot/   PHP plugin, widget JS and CSS, no build step
backend/                 FastAPI app, worker, migrations, tests
demo/                    sample content, setup scripts
e2e/                     browser tests
docker-compose.yml
~~~

## 4. Credentials and passes [Call]

- An API key looks like `wprag_<key id>_<32 random bytes>`. The backend stores only a SHA-256 hash of the secret. Keys can be revoked, and a site can have two active keys so they can be rotated without downtime.
- The pass-signing key is derived on both sides: HMAC-SHA256(API key secret, "chat-pass-v1"). The owner therefore pastes in only one credential. The backend stores the derived key encrypted with its own master secret from the environment.
- A pass is an HMAC-SHA256 signed token holding the key id, a unique id, the visitor id, the conversation id, the issue time and an expiry of 60 seconds. The algorithm is fixed, never read from the token.
- The backend records each pass id under a unique constraint, so a second use fails. Expired ids are purged by the worker.
- Conversations belong to the visitor id in the pass. The backend loads history from its own database and never accepts history from the browser.
- Each site has a list of allowed origins, set when the site is created. Chat requests from other origins are refused.
- In WordPress, the key can be set in settings or through a `WPRAG_API_KEY` constant in wp-config.php. The settings page shows only its last four characters. The key saved in settings sits in the options table unencrypted, which the help text states.

## 5. Plugin

Requires PHP 8.1+ and WordPress 6.8+ **[Call]**. No Composer dependencies at runtime. Follows WordPress coding standards, checked by PHPCS. All strings are translatable.

### 5.1 Settings

Backend URL, API key, widget color, greeting, position (left or right), and which public post types to index. Also **[Call]**: a "Test connection" button, widget on/off, number of messages before the lead form, whether the lead form can be skipped (default yes), the "I don't know" text, the privacy notice text, visitor rate limits, and whether uninstalling deletes data (default no).

An optional `WPRAG_INTERNAL_BACKEND_URL` constant gives WordPress a different server-to-server address from the one browsers use. The Docker demo needs it.

### 5.2 Indexing

- "Index my site" queues every published post of the selected types. Batches of up to 20 are sent while the settings page is open, and WP-Cron continues if it is closed. A lock prevents two runs from overlapping.
- The queue is a custom table with post id, action, attempts, next attempt time and last error. Failures retry with growing delays, then show as failed with a "Retry" button.
- Saving a post only adds it to the queue, so the editor never waits on the backend.
- A post is removed from the index when it is trashed, deleted, unpublished, made private, given a password, or its type is deselected.
- Content is sent as rendered HTML, so blocks and shortcodes are expanded, along with title, permalink, type, language and modified date. The `wprag_document` filter lets developers change or skip a document.
- The end of a full index run sends the complete list of valid ids, and the backend removes anything else for that site.
- Status shows indexed, waiting and failed counts, last sync time, and failed posts with reasons.

### 5.3 Chat widget

Vanilla JS and CSS, loaded deferred, in a Shadow DOM so themes can't break it. No request is made until the visitor opens it.

~~~
 +--------------------------------+
 | Ask Northwind             [x]  |
 |--------------------------------|
 | Hi! Ask me about our site.     |
 |             Do you ship to EU? |
 | Yes. Orders to the EU arrive   |
 | in 3-5 working days [1].       |
 | Sources                        |
 |  1 Shipping and delivery       |
 |--------------------------------|
 | [ Type your question...    > ] |
 | AI answers can be wrong. Privacy |
 +--------------------------------+                    ( o )
~~~

- Full screen on small phones, a panel elsewhere. Works by keyboard and screen reader, respects reduced motion and right-to-left languages, and picks readable text against any chosen color.
- Model text is inserted as text with a small safe subset of formatting. No HTML from the model is ever rendered. Links appear only for sources returned by the backend.
- Stop and retry buttons. Plain messages for rate limits, an unreachable backend and an exhausted quota.
- The conversation survives page navigation for the browser session.

### 5.4 Leads

After N answered messages (default 3) the widget shows a name and email form with a consent checkbox. Leads are stored as a non-public custom post type, visible to administrators, with the page URL, time and conversation id. They export as CSV, with values that spreadsheets would treat as formulas neutralized. Names and emails from the form stay in WordPress and are never sent to the backend. Leads are covered by WordPress's personal data export and erase tools. Both also cover the linked backend conversation **[Call]**: export includes it and erase deletes it. If the backend is unreachable, the deletion is queued and retried, and the tool reports it as pending.

### 5.5 Security

- Admin actions check `manage_options` and a nonce. Input is sanitized and output escaped.
- Visitor endpoints use a nonce fetched when the chat opens, not printed in the page, so page caching can't serve a stale one. A nonce doesn't identify an anonymous visitor, so rate limiting is the real control.
- Rate limits count per visitor cookie and per hashed IP address, in a custom table with atomic updates. Defaults: 10 messages a minute and 100 a day. Only the direct connection address is trusted unless the owner lists their proxy addresses.
- The visitor cookie is random, HttpOnly and set only when the chat opens.

## 6. Backend

Python 3.11, FastAPI, LangGraph, PostgreSQL with pgvector. The API and the indexing worker are separate processes from one image. Schema changes use Alembic migrations.

### 6.1 Data

Tables: sites, api_keys, documents, chunks, ingest_jobs, conversations, messages, usage_daily, used_passes. Every tenant table carries a site id. Queries filter on it, and PostgreSQL row-level security enforces it again using a non-owner database role **[Call]**.

### 6.2 Endpoints

| Endpoint | Auth | Purpose |
|---|---|---|
| POST /v1/ingest | API key | Upsert or delete up to 20 documents. Returns 202 |
| POST /v1/ingest/finish | API key | Send valid ids, remove the rest |
| GET /v1/index/status | API key | Counts and per-document errors |
| POST /v1/chat | One-time pass | SSE stream |
| GET /v1/ping | API key | Connection test |
| PUT /v1/site/settings | API key | The plugin sends the "I don't know" text and site language **[Call]** |
| GET and DELETE /v1/conversations/{id} | API key | Personal data export and erasure, own site only |
| DELETE /v1/site-data | API key | Delete all of this site's content and conversations |
| POST /v1/admin/sites, and keys under it | Operator token | Create sites, issue and revoke keys |
| GET /v1/admin/sites/{id}/usage | Operator token | Messages, tokens and unanswered count by day |
| GET /v1/admin/sites/{id}/conversations, and /{conversation id} | Operator token | Paged history |
| GET /healthz, /readyz | None | Health checks |

The admin endpoints also have a command-line equivalent for creating sites and keys.

### 6.3 Ingest

Ingest is queued in PostgreSQL because embedding a batch on CPU can outlast a PHP request. The worker then:

1. Skips documents whose content hash hasn't changed.
2. Cleans the HTML: removes scripts, styles, forms, navigation, hidden elements and invisible characters.
3. Splits by heading into chunks of about 400 tokens with 60 overlapping, keeping the title and heading path with each.
4. Embeds the chunks and swaps old for new in one transaction, so a page is never half-indexed.

Source URLs must match the site's allowed origins.

### 6.4 Chat graph

~~~
guard_input -> contextualize -> retrieve -> rerank -> guard_context -> generate -> verify
     |                                                   |
     +-> refuse                                          +-> don't know
~~~

- **guard_input**: length limit, injection filter, greetings answered without retrieval.
- **contextualize**: only when there is history, rewrites a follow-up as a standalone question.
- **retrieve**: top 30 by vector and top 30 by PostgreSQL full-text search, merged by reciprocal rank fusion. Full-text search uses the site's language where PostgreSQL supports it, otherwise the plain configuration.
- **rerank**: a cross-encoder scores the top 20 merged candidates and keeps the best 6. If none clears the threshold, the site's "I don't know" text is returned without calling the model.
- **generate**: passages are passed as numbered, untrusted data. The model answers in the visitor's language with [n] markers, or returns a fixed signal if the passages don't contain the answer. The start of the output is held briefly to catch that signal.
- **verify**: checks that each [n] exists. Only cited sources are sent. An answer with no valid citation is replaced with the "I don't know" text.

Stream events: `meta`, `token`, `replace`, `sources`, `done`, `error`, plus heartbeats. If the visitor disconnects, the model call is cancelled.

Vector search is exact within a site, not approximate **[Call]**. Sites are expected to have thousands of chunks, not millions, so this gives full recall and avoids one tenant affecting another's results. Revisit above roughly 50,000 chunks on one site.

### 6.5 Models

- **Answers**: DeepSeek **[Decided]**, through the key in `.env`. Default model `deepseek-flash` with thinking mode off **[Call]**, through a small provider interface that works with any OpenAI-compatible service.
- **Embeddings and reranking**: DeepSeek has no embeddings endpoint (checked 2026-12-17, 404), so both run locally on CPU with the fastembed library **[Call]**. **[Decided 2026-12-23]** Embeddings use `Qwen/Qwen3-Embedding-0.6B-Q` (multilingual, 1024 dimensions, Apache-2.0). Reranking uses `Xenova/ms-marco-MiniLM-L-6-v2`, which is trained on English only, on the top 20 merged candidates.
- **Why**: measured on 4 threads, a question embeds in 0.41 seconds and 20 full-size passages rerank in 1.01 seconds, about 1.42 seconds against the 1.5 second budget. The multilingual rerankers tested (`BAAI/bge-reranker-v2-m3-int8`, `BAAI/bge-reranker-base`) took 2.4 seconds or more for 8 passages. Results are in `docs/STATUS.md`.
- **Consequences**: the vector size is 1024 and changing the embedding model needs a re-index, so each chunk records its embedding model. The reranker and its candidate count are configuration and can change without a re-index. If the server is slower than the test machine, lower the candidate count first. Reranking quality in languages other than English is unproven. Indexing takes about 1.2 seconds per chunk.
- **Cost**: at peak prices on 2026-12-17 ($0.30 input and $1.20 output per million tokens), an answer with 4,000 input and 300 output tokens costs about $0.0016, or $1.60 per 1,000 answers. Rewriting follow-ups adds a little.

### 6.6 Guardrails and privacy

- The injection filter runs on visitor input and on retrieved text. High-confidence input attacks get a polite refusal. Suspicious sentences in page text are removed from the prompt, not the whole page, so an article about the topic still works.
- No filter catches everything, so the model is given no tools, no secrets and no other site's data.
- Application logs never contain message text. A masking filter also removes emails, phone numbers, card numbers, keys and passes from everything logged.
- Emails, phone numbers and card numbers in visitor messages are masked before storage and before they go to DeepSeek. Page content isn't masked, because "what's your email address?" must work.
- Conversations are deleted after 90 days by default, configurable per site. They can be deleted sooner through the erase tool. Uninstalling with "delete data" on asks the backend to delete the site's data before the key is discarded. If that call fails, the operator can delete the site with an admin command.
- Visitor questions and page excerpts are processed by DeepSeek, which is understood to store data in China. The plugin's readme and suggested privacy policy text say so.

### 6.7 Limits

Per-site monthly message cap, per-site concurrent chats, 1,000 characters per message, and request size limits. Reaching the cap returns a clear error that the widget explains.

## 7. Local demo

One command starts MySQL, WordPress, PostgreSQL with pgvector, migrations, the API and the worker. Ports bind to 127.0.0.1 only. Setup installs WordPress with about 12 pages and posts for a fictional shop (shipping, returns, sizing, opening hours, and so on) and creates a demo site and key on the backend.

**[Call]** The plugin is available but not activated, because installing it is part of the finish line. The setup output prints the admin login, backend URL and API key to paste in. A packaging script also builds an installable zip. Generated secrets go in a separate ignored file, and the existing `.env` is never modified.

## 8. Quality checks

- **Backend**: pytest against real PostgreSQL. Must cover tenant isolation, pass replay, expiry and tampering, revoked keys, and the full chat graph with a fake model.
- **Plugin**: PHPCS with WordPress standards, plus PHPUnit for queue, passes, rate limits, capabilities and CSV export.
- **Answer quality**: about 30 questions over the demo content, including follow-ups, unanswerable questions and injection attempts. This set also tunes the rerank threshold.
- **Browser**: a full run of the finish line on desktop and phone sizes with a fake model, plus one manual run with the real DeepSeek key.
- **CI**: GitHub Actions runs everything except the real-key test.
- **Target [Call]**: first words within 3 seconds for a typical question on the demo machine.

## 9. Left to the builder

Internal module structure, exact table columns, injection patterns, prompt wording, widget details within the sketch, retry timings and test tooling.
