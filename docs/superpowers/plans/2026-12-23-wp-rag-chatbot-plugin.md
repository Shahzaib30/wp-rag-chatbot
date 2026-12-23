# WP RAG Chatbot Plugin Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The WordPress plugin: settings, indexing queue, one-time chat passes, the chat widget, leads and privacy tools, talking to the backend built in plan 1.

**Architecture:** A PHP plugin in `plugin/wp-rag-chatbot/` with no runtime dependencies and no build step. PHP owns the API key, signs passes, rate-limits visitors and sends pages to the backend from a queue table. The browser widget (vanilla JS in a Shadow DOM) gets a pass from WordPress and streams the answer straight from the backend.

**Tech Stack:** PHP 8.1+, WordPress 6.8+, MySQL custom tables through `dbDelta`, WP REST API, WP-Cron, vanilla JS and CSS. Development only: `@wordpress/env` (Docker) for a WordPress with its test library, PHPUnit 9.6 with `yoast/phpunit-polyfills`, PHPCS with `wp-coding-standards/wpcs` 3 and `phpcompatibility/phpcompatibility-wp`, Node's built-in test runner for the widget's pure code.

**Spec:** `docs/superpowers/specs/2026-12-17-wp-rag-chatbot-design.md` (sections 1, 3, 4, 5 and the plugin line of 8). The HTTP contract is `backend/API.md`; where it and the spec differ, `backend/API.md` is right.

## Global Constraints

- Plugin name "WP RAG Chatbot", slug and text domain `wp-rag-chatbot`, prefix `wprag` (options, tables, hooks, REST namespace `wprag/v1`), PHP namespace `WPRAG`.
- Requires PHP 8.1 and WordPress 6.8. No Composer packages at runtime; `vendor/` and `node_modules/` are never shipped or committed.
- WordPress coding standards, checked by PHPCS. Every user-facing string is translatable with the `wp-rag-chatbot` text domain. Input is sanitized, output escaped, every SQL statement prepared.
- The API key never appears in page source, a REST or AJAX response, a log line, an error message or a URL. Only its last four characters are ever shown. Requests to the backend never follow redirects.
- Admin actions check `manage_options` and a nonce.
- Content is rendered for indexing as a logged-out visitor. Only published, password-free posts of the selected public post types are ever sent.
- Saving a post makes no HTTP request. The public page makes no request to WordPress's REST API or the backend until the visitor opens the chat.
- Text from the backend (tokens, source titles) is inserted with `textContent`, never as HTML. Links are made only for sources the backend returned, and only for `http:` or `https:` URLs.
- Names and emails from the lead form are never sent to the backend.
- Works when activated on single sites of a multisite network: tables use the blog's prefix and are created on demand.
- Commit messages have no `Co-Authored-By` line and no other attribution line.
- The repository's `.env` is never read, changed or committed.

## Review Focus

1. A shortcode or block shows members-only text to administrators, and the batch runs from the administrator's browser: the document sent must be what a logged-out visitor sees (Task 6).
2. A page cache stores REST responses: `/session` and `/pass` must send `Cache-Control: no-store` and must not work from a cached nonce for another visitor (Task 8).
3. A post with a pending upsert is given a password, made private or trashed before the batch runs: a delete must be sent, never the upsert (Tasks 5 and 6).
4. One post is larger than the backend's 5,000,000-byte limit or is refused as invalid: it is marked failed alone and the rest of the queue still goes out (Task 6).
5. The stream ends with neither `done` nor `error`, or the model's text holds `<img onerror>`: the visitor sees a failure message with Retry, and the markup shows as plain characters (Tasks 9 and 10).

---

### Task 1: Plugin skeleton, tooling and tables

**Files:**
- Create: `plugin/wp-rag-chatbot/wp-rag-chatbot.php` (header, constants `WPRAG_VERSION` = `0.1.0`, `WPRAG_FILE`, `WPRAG_DIR`; autoloader; hooks)
- Create: `plugin/wp-rag-chatbot/includes/class-plugin.php`, `includes/class-schema.php`, `uninstall.php` (empty guard for now)
- Create: `plugin/wp-rag-chatbot/composer.json` (dev only), `phpcs.xml.dist`, `phpunit.xml.dist`, `tests/bootstrap.php`, `tests/test-schema.php`, `.distignore`
- Create: `plugin/.wp-env.json` (core latest, `phpVersion` `8.1`, plugin `./wp-rag-chatbot`), `plugin/package.json` (dev dependency `@wordpress/env`; scripts `env:start`, `test:php`, `lint:php`, `test:js`), `plugin/README.md` (how to run the checks)
- Modify: `.gitignore` (`vendor/`, `node_modules/`)

**Interfaces:**
- Produces: autoloading of `WPRAG\Foo_Bar` from `includes/class-foo-bar.php`; `WPRAG\Plugin::boot(): void` (called on `plugins_loaded`; later tasks register their hooks inside it); `WPRAG\Schema::DB_VERSION` (int), `Schema::install(): void`, `Schema::maybe_upgrade(): void` (runs `install` when option `wprag_db_version` differs), `Schema::table( string $name ): string` (returns the prefixed name for `queue`, `rate`, `erasures`), `Schema::drop(): void`.
- Tables, all `{$wpdb->prefix}wprag_*`, InnoDB:
  - `queue`: `post_id` BIGINT UNSIGNED PRIMARY KEY, `action` VARCHAR(10), `status` VARCHAR(10), `attempts` TINYINT UNSIGNED default 0, `next_attempt_at` DATETIME, `last_error` VARCHAR(255) default empty, `updated_at` DATETIME; index on (`status`, `next_attempt_at`).
  - `rate`: `bucket` CHAR(64), `window_start` INT UNSIGNED, `hits` INT UNSIGNED, PRIMARY KEY (`bucket`, `window_start`).
  - `erasures`: `conversation_id` CHAR(36) PRIMARY KEY, `attempts` TINYINT UNSIGNED default 0, `next_attempt_at` DATETIME, `created_at` DATETIME.
- Test commands every later task uses, run from `plugin/`: `npm run test:php -- --filter <name>` (runs PHPUnit inside the wp-env `tests-cli` container with the plugin directory as the working directory), `npm run lint:php`, `npm run test:js`.

- [ ] **Step 1: Tooling.** Write the files above. `composer install` runs inside the wp-env container (or `docker run --rm -v "$PWD":/app composer:2` if the container has no Composer). `npm run env:start` must bring WordPress up; record the ports in `plugin/README.md`.
- [ ] **Step 2: Write the failing tests** in `tests/test-schema.php`:

~~~php
public function test_install_creates_three_tables() {
	\WPRAG\Schema::install();
	foreach ( array( 'queue', 'rate', 'erasures' ) as $name ) {
		$this->assertSame( \WPRAG\Schema::table( $name ), $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', \WPRAG\Schema::table( $name ) ) ) );
	}
	$this->assertSame( \WPRAG\Schema::DB_VERSION, (int) get_option( 'wprag_db_version' ) );
}
public function test_maybe_upgrade_installs_when_version_is_missing() { /* delete option, drop tables, call maybe_upgrade, tables exist */ }
public function test_install_twice_is_harmless() { /* second call leaves a queue row in place */ }
~~~

(The WordPress test library turns `CREATE TABLE` into temporary tables; `SHOW TABLES` does not list those, so the bootstrap removes the `query` filters `_create_temporary_tables` and `_drop_temporary_tables` for this plugin's tests and `tearDown` truncates the three tables.)

- [ ] **Step 3: Run** `npm run test:php -- --filter Schema`. Expected: FAIL, class `WPRAG\Schema` not found.
- [ ] **Step 4: Implement** the autoloader, `Plugin::boot()` (calls `Schema::maybe_upgrade()`), `Schema`, and `register_activation_hook` calling `Schema::install()`.
- [ ] **Step 5: Run** the tests (PASS) and `npm run lint:php` (no errors).
- [ ] **Step 6: Commit** `feat(plugin): skeleton, tooling and tables`.

### Task 2: Options, API key and passes

**Files:**
- Create: `includes/class-options.php`, `includes/class-api-key.php`, `includes/class-passes.php`
- Test: `tests/test-options.php`, `tests/test-passes.php`

**Interfaces:**
- Produces:
  - `Options::OPTION` = `wprag_settings` (one array option, autoload off for nothing: autoload on, the key is stored separately in `wprag_api_key` with autoload off).
  - `Options::defaults(): array` with exactly: `backend_url` '', `enabled` false, `color` `#1f6feb`, `greeting` "Hi! Ask me about our site.", `position` `right`, `post_types` `['page','post']`, `lead_after` 3, `lead_skippable` true, `dont_know_text` "Sorry, I could not find that on this site.", `privacy_text` "AI answers can be wrong.", `privacy_url` '', `rate_visitor_minute` 10, `rate_visitor_day` 100, `rate_ip_minute` 30, `rate_ip_day` 300, `trusted_proxies` `[]`, `delete_on_uninstall` false.
  - `Options::get( string $name ): mixed`, `Options::all(): array`, `Options::sanitize( array $input ): array` (rules below), `Options::update( array $values ): void`.
  - `Options::api_key(): string` (the `WPRAG_API_KEY` constant if defined and not empty, else option `wprag_api_key`), `Options::key_source(): string` (`constant`, `option` or `none`), `Options::key_hint(): string` (last four characters, or '' when there is no key), `Options::set_api_key( string $key ): bool` (false and no change unless `Api_Key::parse` accepts it).
  - `Options::backend_url(): string` (what browsers use), `Options::internal_url(): string` (constant `WPRAG_INTERNAL_BACKEND_URL` if defined, else `backend_url`), `Options::is_configured(): bool` (URL and a parseable key).
  - `Api_Key::parse( string $key ): ?array` returns `['kid' => ..., 'secret' => ...]` only for `^wprag_[0-9a-f]{12}_[0-9a-f]{64}$`.
  - `Passes::pass_key( string $secret ): string` (32 raw bytes), `Passes::issue( string $kid, string $pass_key, string $vid, string $cid, ?int $now = null, ?string $jti = null ): string`, `Passes::uuid4(): string`, `Passes::is_uuid( string $value ): bool`.
- Sanitize rules: `backend_url` trimmed, no trailing slash, must be `https://` with a host, or `http://` when the host is `localhost`, `127.0.0.1` or constant `WPRAG_ALLOW_HTTP` is true, no user, password, query or fragment, otherwise ''; `color` must match `^#[0-9a-fA-F]{6}$` else the default; `position` `left` or `right`; `post_types` limited to `get_post_types( ['public' => true] )` without `attachment`; `lead_after` 0 to 50 (0 turns the form off); rate limits 1 to 100000; `greeting` at most 300 characters, `dont_know_text` 1 to 500, `privacy_text` at most 300, all through `sanitize_text_field`; `privacy_url` through `esc_url_raw`; `trusted_proxies` a list of valid IPv4/IPv6 addresses or CIDR ranges, invalid lines dropped.

- [ ] **Step 1: Write the failing tests.** In `tests/test-passes.php` use the worked example of `backend/API.md` verbatim:

~~~php
const KEY = 'wprag_0123456789ab_00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';
public function test_pass_key_matches_the_backend_vector() {
	$parsed = \WPRAG\Api_Key::parse( self::KEY );
	$this->assertSame( '5cd78db1e2bdd230c422ca5dab7a9227bad8e921ad49bf7ed764c8105634001e', bin2hex( \WPRAG\Passes::pass_key( $parsed['secret'] ) ) );
}
public function test_pass_matches_the_backend_vector() {
	$parsed = \WPRAG\Api_Key::parse( self::KEY );
	$pass   = \WPRAG\Passes::issue( '0123456789ab', \WPRAG\Passes::pass_key( $parsed['secret'] ), '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333', 1800000000, '11111111-1111-4111-8111-111111111111' );
	$this->assertSame( 'eyJraWQiOiIwMTIzNDU2Nzg5YWIiLCJqdGkiOiIxMTExMTExMS0xMTExLTQxMTEtODExMS0xMTExMTExMTExMTEiLCJ2aWQiOiIyMjIyMjIyMi0yMjIyLTQyMjItODIyMi0yMjIyMjIyMjIyMjIiLCJjaWQiOiIzMzMzMzMzMy0zMzMzLTQzMzMtODMzMy0zMzMzMzMzMzMzMzMiLCJpYXQiOjE4MDAwMDAwMDAsImV4cCI6MTgwMDAwMDA2MH0.envUCF--eIVqWgflFK7Mvd-O8NN-n0tGoJ8IRXvUjC8', $pass );
}
public function test_each_pass_has_a_new_jti_and_expires_60_seconds_after_iat() {}
public function test_parse_refuses_upper_case_short_and_padded_keys() {}
~~~

In `tests/test-options.php`: defaults are returned when nothing is saved; the constant wins over the option (define it in a separate-process test); `key_hint` is the last four characters; `set_api_key( 'nonsense' )` returns false and stores nothing; `sanitize` turns `http://example.com` into '' and keeps `http://localhost:8000` and `https://api.example.com`; `https://user:pw@api.example.com` becomes ''; `color` `red` becomes `#1f6feb`; `post_types` drops `attachment` and unknown types; `trusted_proxies` keeps `10.0.0.0/8` and `::1` and drops `banana`.
- [ ] **Step 2: Run** `npm run test:php -- --filter 'Passes|Options'`. Expected: FAIL, classes not found.
- [ ] **Step 3: Implement.** The JSON is `wp_json_encode` of the six fields in the order kid, jti, vid, cid, iat, exp with `JSON_UNESCAPED_SLASHES`; base64url has no padding; the HMAC key for `pass_key` is the 64 ASCII characters of the secret.
- [ ] **Step 4: Run** the tests (PASS) and lint.
- [ ] **Step 5: Commit** `feat(plugin): options, key parsing and pass signing`.

### Task 3: Backend client

**Files:**
- Create: `includes/class-client.php`
- Test: `tests/test-client.php` (fakes HTTP with the `pre_http_request` filter)

**Interfaces:**
- Consumes: `Options::internal_url()`, `Options::api_key()`, `Options::is_configured()`.
- Produces: `Client::from_options(): Client|\WP_Error` (`wprag_not_configured`), `new Client( string $base_url, string $api_key )`, and these methods, each returning the decoded body as an array (an empty array for 204) or a `\WP_Error`:
  - `ping()` GET `/v1/ping`; `put_settings( array $fields )` PUT `/v1/site/settings`; `ingest( array $documents )` POST `/v1/ingest`; `finish( array $valid_ids )` POST `/v1/ingest/finish`; `status()` GET `/v1/index/status`; `get_conversation( string $cid )`; `delete_conversation( string $cid )`; `delete_site_data()`.
- Error codes: the backend's own `code` when the body has the error shape (for example `invalid_key`, `too_large`, `invalid_request`); `wprag_unreachable` for a transport failure or a 5xx without the shape; `wprag_bad_response` for anything else. Error data is `['status' => int]`. Error messages never contain the key or the request body.
- Request rules: `wp_remote_request` with `timeout` 15 (60 for `ingest` and `finish`), `redirection` 0, `Authorization: Bearer <key>`, `Content-Type: application/json`, `User-Agent: wp-rag-chatbot/<version>` with nothing else in it. `Client::is_retryable( \WP_Error $error ): bool` is true for `wprag_unreachable`, `internal_error`, `too_many_chats` and status 429 or 5xx.

- [ ] **Step 1: Write the failing tests:** each method sends the right verb, path and bearer header (capture the request in the filter); `ingest` sends `{"documents":[...]}` and returns `queued` and `rejected`; a 401 with the error shape gives `WP_Error` code `invalid_key` and data status 401; a `WP_Error` from the transport gives `wprag_unreachable`; a 200 with HTML gives `wprag_bad_response`; a 302 is not followed and gives `wprag_bad_response`; no error message contains the key (`assertStringNotContainsString` over code, message and data); `from_options` gives `wprag_not_configured` without a key; `is_retryable` is true for 503 and false for `invalid_request`.
- [ ] **Step 2: Run** `npm run test:php -- --filter Client`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** tests (PASS) and lint.
- [ ] **Step 5: Commit** `feat(plugin): backend client`.

### Task 4: Settings page

**Files:**
- Create: `includes/class-admin.php`, `admin/settings.css`, `admin/settings.js`
- Test: `tests/test-admin.php`

**Interfaces:**
- Consumes: `Options`, `Client`.
- Produces: top-level menu "RAG Chatbot" (slug `wprag`, capability `manage_options`); `Admin::render_settings(): void`; form handled through `admin-post.php` action `wprag_save_settings` with nonce `wprag_save_settings`; AJAX action `wprag_test_connection` (nonce `wprag_admin`) returning `{ok: true, site: "..."}` or `{ok: false, code: "...", message: "..."}` where the message is the plugin's own translated text for the code, not the backend's.
- Behaviour: the key field is a password input that is always rendered empty with the hint "Saved key ends in abcd"; an empty submission keeps the saved key; when the `WPRAG_API_KEY` constant is used the field is disabled and says so. Help text states that a key saved here is stored unencrypted in the options table. After a successful save with a configured backend, `Client::put_settings( ['dont_know_text' => ..., 'language' => get_locale()] )` is called, and a failure shows a warning notice but keeps the save. `settings.js` and `settings.css` load only on this page.

- [ ] **Step 1: Write the failing tests:** saving without the capability dies with 403 (use `WPDieException`); saving with a bad nonce dies; a valid save stores sanitized values; an empty key field keeps the old key; a malformed key shows an error notice and keeps the old key; the rendered page contains the last four characters and does **not** contain the rest of the key; the AJAX handler refuses a subscriber; the AJAX handler returns `ok` and the site name when the faked backend answers `{"site":"Shop"}`, and `code` `invalid_key` for a 401; a save calls `PUT /v1/site/settings` with `dont_know_text` and `language`.
- [ ] **Step 2: Run** `npm run test:php -- --filter Admin`. Expected: FAIL.
- [ ] **Step 3: Implement.** One screen with sections: Connection, Widget, Indexing (post types only here; the run controls come in Task 7), Leads, Limits, Privacy and data.
- [ ] **Step 4: Run** tests (PASS) and lint.
- [ ] **Step 5: Commit** `feat(plugin): settings page and connection test`.

### Task 5: Queue and post hooks

**Files:**
- Create: `includes/class-queue.php`, `includes/class-post-watcher.php`
- Test: `tests/test-queue.php`, `tests/test-post-watcher.php`

**Interfaces:**
- Consumes: `Schema::table( 'queue' )`, `Options::get( 'post_types' )`.
- Produces:
  - `Queue::enqueue( int $post_id, string $action ): void`. `$action` is `upsert` or `delete`. One row per post: an existing row is overwritten with the new action, status `pending`, attempts 0, `next_attempt_at` now, error cleared. A `delete` for a post with no row and that was never sent is still stored (the backend treats unknown deletes as harmless).
  - `Queue::enqueue_all( array $post_types ): int` (one `INSERT ... SELECT ... ON DUPLICATE KEY UPDATE` over published, password-free posts; returns the number of posts).
  - `Queue::due( int $limit = 20 ): array` of rows (`post_id`, `action`, `attempts`) with status `pending` and `next_attempt_at <= UTC now`, oldest `updated_at` first, deletes before upserts.
  - `Queue::mark_sent( array $post_ids ): void` (upserts become status `sent`; deletes are removed), `Queue::mark_retry( array $post_ids, string $error ): void` (attempts + 1; delays 60, 300, 1800, 7200 seconds; the fifth failure sets status `failed`), `Queue::mark_failed( int $post_id, string $error ): void`, `Queue::retry_failed( ?int $post_id = null ): int`, `Queue::counts(): array` (`pending`, `sent`, `failed`), `Queue::failed( int $limit = 50 ): array`, `Queue::valid_ids(): array` (strings; every row whose action is `upsert`, whatever its status), `Queue::forget_all(): void`.
  - `Post_Watcher::is_indexable( \WP_Post $post ): bool`: status `publish`, empty `post_password`, type in the selected types and registered as public, not a revision or autosave.
  - `Post_Watcher::sync( int $post_id ): void`: enqueue `upsert` if indexable; otherwise enqueue `delete` if the queue has a row for it.
  - Hooks: `wp_after_insert_post` → `sync`; `deleted_post` and `trashed_post` → `delete` if a row exists; when option `wprag_settings` changes and a post type was deselected, enqueue `delete` for every row whose post has that type.

- [ ] **Step 1: Write the failing tests.**

~~~php
public function test_saving_a_published_page_queues_an_upsert_and_makes_no_http_request() {
	add_filter( 'pre_http_request', function () { $this->fail( 'HTTP during save' ); } );
	$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
	$this->assertSame( 'upsert', $this->row( $id )->action );
}
public function test_a_pending_upsert_becomes_a_delete_when_a_password_is_set() {}
public function test_private_draft_and_trashed_posts_are_deleted_if_known_and_ignored_if_not() {}
public function test_deselecting_a_post_type_queues_deletes_for_its_posts() {}
public function test_fifth_failure_marks_the_row_failed() {}
public function test_due_returns_deletes_first_and_skips_future_retries() {}
public function test_valid_ids_lists_upserts_of_every_status_as_strings() {}
public function test_enqueue_all_skips_drafts_and_password_posts() {}
public function test_revisions_and_unselected_types_are_ignored() {}
~~~

- [ ] **Step 2: Run** `npm run test:php -- --filter 'Queue|Post_Watcher'`. Expected: FAIL.
- [ ] **Step 3: Implement.** Times are stored in UTC.
- [ ] **Step 4: Run** tests (PASS) and lint.
- [ ] **Step 5: Commit** `feat(plugin): index queue and post hooks`.

### Task 6: Building and sending documents

**Files:**
- Create: `includes/class-document.php`, `includes/class-indexer.php`
- Test: `tests/test-document.php`, `tests/test-indexer.php`

**Interfaces:**
- Consumes: `Queue`, `Post_Watcher::is_indexable`, `Client`.
- Produces:
  - `Document::build( \WP_Post $post ): ?array` returning `['id' => (string) ID, 'action' => 'upsert', 'title' => ..., 'url' => get_permalink, 'type' => post_type, 'language' => get_locale(), 'modified' => ISO 8601 UTC with Z, 'html' => ...]`, passed through `apply_filters( 'wprag_document', $document, $post )`; a filter returning `null` or `false` skips the post. The title is the raw title with tags stripped. The HTML is `apply_filters( 'the_content', $post->post_content )` rendered with the current user set to 0, the global `$post` set up, and both restored afterwards even if rendering throws.
  - `Indexer::run_batch(): array` returning `['sent' => int, 'failed' => int, 'remaining' => int, 'error' => ?string]`.
  - `Indexer::start_full_run(): int` (calls `Queue::enqueue_all`, stores option `wprag_full_run` = `['started' => time()]`, schedules the cron event; returns the count), `Indexer::maybe_finish_run(): void`.
  - Cron: event `wprag_index_tick` on a custom 1-minute schedule, registered while the queue has pending rows or a full run is open, cleared on deactivation.
- `run_batch` rules:
  1. Take the lock: `add_option( 'wprag_index_lock', time(), '', false )`; if it exists and is younger than 300 seconds return at once with `error` `locked`, if older replace it. Always release in `finally`.
  2. Take `Queue::due( 20 )`. For each upsert row, load the post; if it is gone or no longer indexable, send a `delete` instead; if `Document::build` returns null, send a `delete` and drop the row after success.
  3. Keep the encoded body at or under 4,500,000 bytes: a single document over that is `mark_failed` with `too_large` and left out; otherwise documents that do not fit wait for the next batch.
  4. `Client::ingest`. On success: `mark_sent` for `queued` ids, `mark_failed` with the reason for `rejected` ids. On `invalid_request` or `too_large` for a batch of more than one: send each document alone in this same run and mark the refused ones failed with the code. On a retryable error: `mark_retry` for all with the error code. On `invalid_key` or `wprag_not_configured`: change nothing and return the code as `error`.
  5. `maybe_finish_run`: when a full run is open and `Queue::counts()['pending']` is 0, call `Client::finish( Queue::valid_ids() )` and delete the option. Skip the call (and delete the option) when there are more than 50,000 ids. Never call it with an empty list unless the queue table holds no upsert rows at all **and** the run enqueued 0 posts.

- [ ] **Step 1: Write the failing tests.**

~~~php
public function test_document_is_rendered_as_a_logged_out_visitor() {
	add_shortcode( 'members', fn() => is_user_logged_in() ? 'SECRET' : 'public text' );
	wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	$doc = \WPRAG\Document::build( get_post( self::factory()->post->create( array( 'post_content' => '[members]', 'post_status' => 'publish' ) ) ) );
	$this->assertStringContainsString( 'public text', $doc['html'] );
	$this->assertStringNotContainsString( 'SECRET', $doc['html'] );
	$this->assertTrue( is_user_logged_in() );
}
public function test_document_has_string_id_permalink_type_locale_and_utc_modified() {}
public function test_filter_can_change_or_skip_a_document() {}
public function test_batch_sends_at_most_20_and_marks_them_sent() {}
public function test_a_post_that_got_a_password_since_queueing_is_sent_as_a_delete() {}
public function test_rejected_documents_are_failed_with_the_reason_and_others_sent() {}
public function test_a_refused_batch_is_resent_one_by_one() {}
public function test_an_oversized_document_fails_alone() {}
public function test_unreachable_backend_schedules_retries_and_keeps_rows() {}
public function test_invalid_key_changes_no_rows() {}
public function test_second_run_while_locked_does_nothing_and_a_stale_lock_is_replaced() {}
public function test_full_run_sends_finish_with_every_upsert_id_once_the_queue_is_empty() {}
public function test_finish_is_not_sent_while_rows_are_pending_or_over_50000_ids() {}
~~~

- [ ] **Step 2: Run** `npm run test:php -- --filter 'Document|Indexer'`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** tests (PASS) and lint.
- [ ] **Step 5: Commit** `feat(plugin): document building and batch sending`.

### Task 7: Index controls and status

**Files:**
- Modify: `includes/class-admin.php`, `admin/settings.js`, `admin/settings.css`
- Test: `tests/test-admin-index.php`

**Interfaces:**
- Consumes: `Indexer`, `Queue`, `Client::status()`.
- Produces: AJAX actions, all requiring `manage_options` and nonce `wprag_admin`: `wprag_index_start` (starts a full run; returns `{queued: n}`), `wprag_index_tick` (runs one `Indexer::run_batch()` and returns its result plus `Queue::counts()`), `wprag_index_status` (returns local counts, the backend's `status()` or its error code, and the failed rows with post title, edit link and reason), `wprag_index_retry` (optional `post_id`).
- Page: an "Index my site" button, a progress line "Sent 40 of 120", the backend's indexed, waiting and failed counts and last sync time, a table of failures from both sides with a "Retry" button each and a "Retry all" button. While pending rows exist and the page is open, `settings.js` calls `wprag_index_tick` again as soon as the last call returns, waiting 5 seconds after an error or `locked`. Reasons are shown through a map from code to translated text, with the raw code as fallback, always escaped.

- [ ] **Step 1: Write the failing tests:** each action refuses a subscriber and a bad nonce; `wprag_index_start` queues every published page and returns the count; `wprag_index_tick` sends a batch (faked backend) and returns `remaining`; `wprag_index_status` returns the backend counts, and returns `backend: {error: "wprag_unreachable"}` with local counts when the backend is down; `wprag_index_retry` puts failed rows back to pending; no response contains the API key.
- [ ] **Step 2: Run** `npm run test:php -- --filter Admin_Index`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** tests (PASS) and lint.
- [ ] **Step 5: Commit** `feat(plugin): index controls and status`.

### Task 8: Visitor endpoints, cookie and rate limits

**Files:**
- Create: `includes/class-visitor.php`, `includes/class-rate-limiter.php`, `includes/class-rest.php`
- Test: `tests/test-rate-limiter.php`, `tests/test-visitor.php`, `tests/test-rest.php`

**Interfaces:**
- Consumes: `Options`, `Passes`, `Api_Key`, `Schema::table( 'rate' )`.
- Produces:
  - `Visitor::COOKIE` = `wprag_vid`. `Visitor::id(): ?string` (the cookie if it is a UUID), `Visitor::ensure(): string` (sets a new UUID v4 cookie when absent: HttpOnly, SameSite=Lax, Secure when `is_ssl()`, path `COOKIEPATH`, 30 days), `Visitor::ip(): string` (`REMOTE_ADDR`, unless it is in `trusted_proxies`, in which case the right-most address of `X-Forwarded-For` that is not itself a trusted proxy), `Visitor::ip_hash(): string` (`hash_hmac( 'sha256', ip, wp_salt( 'nonce' ) )`).
  - `Rate_Limiter::hit( string $bucket, int $limit, int $window_seconds ): bool`: one `INSERT ... ON DUPLICATE KEY UPDATE hits = hits + 1` on (`sha256( bucket )`, start of the current window), then reads the count; true while the count is at most `$limit`. `Rate_Limiter::retry_after( int $window_seconds ): int`. `Rate_Limiter::purge(): void` deletes windows older than two days, on the daily cron event `wprag_daily`.
  - REST routes in `wprag/v1`, public (`permission_callback` `__return_true`), every response with `Cache-Control: no-store, private`:
    - `GET /session`: calls `Visitor::ensure()`, returns `{"nonce": "..."}`. The nonce is `wp_create_nonce( 'wprag_chat' )` made visitor-specific through the `nonce_user_logged_out` filter, which returns the visitor id for the action `wprag_chat`.
    - `POST /pass` with header `X-WPRAG-Nonce` and JSON `{"cid": "<uuid or absent>"}`: returns `{"pass": "...", "cid": "...", "chat_url": "<backend_url>/v1/chat"}`.
  - Errors, as `WP_Error` with these codes and statuses: `wprag_disabled` 503 (widget off or not configured), `wprag_no_session` 403 (no valid cookie), `wprag_bad_nonce` 403, `wprag_bad_request` 400 (a `cid` that is not a UUID), `wprag_rate_limited` 429 with data `retry_after` and a `Retry-After` header.
  - `/pass` counts four buckets, in this order, stopping at the first refusal: visitor per minute, visitor per day, IP per minute, IP per day, with the limits from the options. `/session` counts one bucket: IP, 60 per minute.

- [ ] **Step 1: Write the failing tests.**

~~~php
public function test_hit_allows_up_to_the_limit_then_refuses() {}
public function test_windows_are_separate_and_purge_removes_old_ones() {}
public function test_ip_ignores_forwarded_header_unless_the_peer_is_a_trusted_proxy() {}
public function test_ip_takes_the_rightmost_untrusted_forwarded_address() {}
public function test_session_sets_an_httponly_cookie_and_sends_no_store() {}
public function test_pass_needs_cookie_and_matching_nonce() {
	// nonce made for visitor A is refused with visitor B's cookie
}
public function test_pass_verifies_against_the_derived_key_and_carries_vid_and_cid() {}
public function test_pass_keeps_a_given_cid_and_refuses_a_malformed_one() {}
public function test_eleventh_pass_in_a_minute_is_429_with_retry_after() {}
public function test_ip_limit_applies_across_different_cookies() {}
public function test_responses_never_contain_the_api_key_or_the_pass_key() {}
public function test_disabled_or_unconfigured_plugin_gives_503() {}
~~~

- [ ] **Step 2: Run** `npm run test:php -- --filter 'Rate_Limiter|Visitor|Rest'`. Expected: FAIL.
- [ ] **Step 3: Implement.** Cookie setting goes through one method that tests can replace (headers are already sent under PHPUnit).
- [ ] **Step 4: Run** tests (PASS) and lint.
- [ ] **Step 5: Commit** `feat(plugin): visitor session, passes and rate limits`.

### Task 9: Widget core (no DOM)

**Files:**
- Create: `plugin/wp-rag-chatbot/assets/widget-core.js`
- Test: `plugin/tests-js/widget-core.test.js` (`node --test`)

**Interfaces:**
- Produces: one global `WPRAGCore` (and `module.exports` when `module` exists), with:
  - `createSseParser( onEvent )` returning `{ push( text ), end() }`; calls `onEvent( name, data )` with the parsed JSON for each complete event; ignores comment lines such as `: hb`; accepts `\n` and `\r\n`; survives an event split across any chunk boundary; ignores an event whose data is not JSON.
  - `createAnswer()` returning an object with `apply( name, data )` and `state`: `{ text, sources, status }` where status is `streaming`, `done` or `error`, plus `errorCode`. `token` appends, `replace` sets the text and clears the sources, `sources` stores the list, `done` and `error` set the status. `finish()` called while still `streaming` sets status `error` with code `stream_ended`.
  - `formatAnswer( text, sources )` returning a plain array describing blocks, never HTML: `[{ type: 'p' | 'li', parts: [{ type: 'text' | 'strong' | 'code' | 'cite', text, n }] }]`. Supported: paragraphs split on blank lines, lines starting with `- ` or `* ` as list items, `**bold**`, backtick code, and `[n]` as `cite` only when `n` is the number of a returned source; everything else, including `[1,000]`, `<b>` and `[text](url)`, stays text.
  - `readableTextColor( hex )` returning `#000000` or `#ffffff`, whichever has the higher WCAG contrast ratio against `hex`.
  - `safeUrl( url )` returning the URL when its protocol is `http:` or `https:`, else `null`.
  - `messageFor( code, strings )` mapping `rate_limited`, `quota_exceeded`, `too_many_chats`, `message_too_long`, `unreachable`, `stream_ended`, `model_unavailable` and anything else (`generic`) to the visitor texts in `strings`.
  - `createStore( storage, key )` with `load()` and `save( state )` for `{ cid, messages: [{ role, text, sources }], answered, lead }`; `load` returns a fresh state when the stored JSON is missing, malformed or over 200 messages (it keeps the last 200).

- [ ] **Step 1: Write the failing tests:** the parser yields `meta, token, token, sources, done` from the example stream of `backend/API.md` fed one character at a time; a heartbeat between events is ignored; `createAnswer` handles answered, fixed-reply (`replace` clears sources) and failed orders, and `finish()` without `done` gives `stream_ended`; `formatAnswer( '<img src=x onerror=alert(1)> **hi** [1] [2] [1,000]', [{ n: 1 }] )` gives one paragraph whose parts are text (holding the literal tag), strong, a cite with `n` 1, and text holding `[2] [1,000]`; list lines become `li`; `readableTextColor( '#ffffff' )` is `#000000` and of `#1f6feb` is `#ffffff`; `safeUrl( 'javascript:alert(1)' )` is null; the store survives malformed JSON.
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL, module not found.
- [ ] **Step 3: Implement** as one IIFE, ES2019, no dependencies.
- [ ] **Step 4: Run** `npm run test:js`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(plugin): widget core`.

### Task 10: Widget interface

**Files:**
- Create: `assets/widget.js`, `assets/widget.css`, `includes/class-widget.php`
- Test: `tests/test-widget.php`, `plugin/tests-js/widget-dom.test.js` (only if it needs no new dependency; otherwise the browser tests of plan 3 cover the DOM)

**Interfaces:**
- Consumes: `WPRAGCore`, REST `GET /session` and `POST /pass`, `POST <chat_url>` per `backend/API.md`.
- Produces:
  - `Widget::enqueue(): void` on `wp_enqueue_scripts`, front end only, when `enabled` and `Options::is_configured()`: registers `widget-core.js` and `widget.js` in the footer with strategy `defer` and version `WPRAG_VERSION`, and prints the configuration with `wp_add_inline_script( ..., 'before' )` as `window.wpragConfig`: `restUrl`, `cssUrl`, `title` (site name), `color`, `greeting`, `position`, `privacyText`, `privacyUrl`, `leadAfter`, `leadSkippable`, `locale`, `isRtl`, `strings` (every visitor-facing text, translated). The configuration holds no nonce, no key and no visitor id. Filter `wprag_show_widget` (bool, default true) lets a theme hide it.
  - In the page: one host element `<div id="wprag-root">` appended to `body` with an open shadow root holding a launcher button. The launcher's few styles are set from JS; `widget.css` is added to the shadow root as a `<link>` on first open.
- Behaviour:
  - Opening: build the panel, call `GET /session` (credentials `same-origin`), restore the stored conversation from `sessionStorage`, focus the input. Closing returns focus to the launcher. Escape closes. Focus stays inside the open panel.
  - Sending: `POST /pass` with the nonce and the stored `cid`; then `fetch( chat_url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: { pass, message }, signal } )` with no credentials; read the body with a stream reader and a `TextDecoder` into `createSseParser`. On `wprag_bad_nonce` or `wprag_no_session`, fetch `/session` once and retry once.
  - The answer is rendered from `formatAnswer` with `createElement` and `textContent` only; a `cite` is a button that moves focus to its source; sources are a numbered list of links with `rel="noopener noreferrer nofollow"` and `target="_blank"`, built only when `safeUrl` accepts the URL, every `n` kept.
  - While streaming the send button is a Stop button (aborts the fetch and keeps the partial text, marked as stopped). A failed answer shows the message from `messageFor` and a Retry button that sends the same question again with a new pass. A network failure of the chat request, a non-200 without a readable code, and a stream that ends without `done` are `unreachable`, `generic` and `stream_ended`.
  - The message input is a `textarea` limited to 1,000 characters; Enter sends, Shift+Enter makes a new line; sending is disabled while empty or streaming.
  - Accessibility: the panel is `role="dialog"` with `aria-label`; the message list is `role="log"` with `aria-live="polite"`, updated at most once a second while streaming and once at the end; all controls are buttons with names; visible focus rings; `prefers-reduced-motion` removes transitions; `dir="rtl"` when `isRtl`, with logical CSS properties; text on the chosen color uses `readableTextColor`.
  - Layout: a panel 380 by 600 CSS pixels at the chosen corner; full screen at widths of 480 pixels or less, using `100dvh`.
  - After each change the conversation is saved through `createStore`, so it survives page navigation in the session.

- [ ] **Step 1: Write the failing tests** in `tests/test-widget.php`: nothing is enqueued when disabled or unconfigured, in the admin, or when `wprag_show_widget` returns false; when enabled both scripts are enqueued with `defer`; the inline configuration contains the REST URL and the greeting and does **not** contain the API key, the string `nonce` as a key, or `wprag_vid`; a greeting of `</script><script>alert(1)</script>` is printed safely (the output contains no second `<script` opener from it).
- [ ] **Step 2: Run** `npm run test:php -- --filter Widget`. Expected: FAIL.
- [ ] **Step 3: Implement** the PHP, then `widget.js` and `widget.css`.
- [ ] **Step 4: Run** PHP tests, `npm run test:js` and lint (PASS). Then check by hand in the wp-env site with the widget enabled and a backend URL that does not answer: the launcher shows, the panel opens, keyboard works, sending shows the unreachable message with Retry, and the browser's network panel shows no REST or backend request before the launcher is pressed. Record what you checked in the report.
- [ ] **Step 5: Commit** `feat(plugin): chat widget`.

### Task 11: Leads

**Files:**
- Create: `includes/class-leads.php`
- Modify: `includes/class-rest.php` (route), `assets/widget.js` and `assets/widget.css` (form), `includes/class-admin.php` (export button)
- Test: `tests/test-leads.php`

**Interfaces:**
- Consumes: `Visitor`, `Rate_Limiter`, the `wprag_chat` nonce, `Passes::is_uuid`.
- Produces:
  - Post type `wprag_lead`: not public, not queryable, excluded from search, no REST exposure, `show_ui` true under the plugin's menu, every capability mapped to `manage_options`, creation from the admin screen off. Meta: `_wprag_name`, `_wprag_email`, `_wprag_page_url`, `_wprag_conversation_id`, `_wprag_consent_at`. The title is the email. List columns: name, email, page, date.
  - `Leads::create( array $fields ): int|\WP_Error`.
  - REST `POST /wprag/v1/lead` with the `X-WPRAG-Nonce` header and JSON `{ name, email, consent, page_url, cid }`: 201 `{"ok": true}`. Rules: cookie and nonce as for `/pass`; `consent` must be exactly `true`; `name` 1 to 100 characters; `email` passes `is_email` and is at most 254 characters; `page_url` must be on this site's host, else it is stored empty; `cid` a UUID or empty. Errors `wprag_bad_request` 400 with data `field`. Limits: 5 an hour per visitor and 20 an hour per IP.
  - `Leads::csv_rows(): iterable` and admin-post action `wprag_export_leads` (capability and nonce `wprag_export_leads`) that streams `wprag-leads-YYYY-MM-DD.csv` with columns Name, Email, Page, Conversation, Date (UTC). `Leads::csv_cell( string $value ): string` prefixes a single quote to any value whose first character is `=`, `+`, `-`, `@`, a tab or a carriage return.
  - Widget: after `leadAfter` answers that ended with `done` (stored as `answered`), and if no lead was sent or skipped in this session, a form appears in the message list: name, email, a required consent checkbox with the privacy text and link, Send, and "No thanks" when `leadSkippable`. If it cannot be skipped the message input is disabled until it is sent. Nothing from the form goes to the backend.

- [ ] **Step 1: Write the failing tests:** the post type is not public and not in REST; a subscriber cannot read leads; `POST /lead` stores name, email, page URL, conversation id and consent time; consent false, a bad email, a 101-character name each give 400 with the field; a page URL on another host is stored empty; the sixth lead in an hour from one visitor is 429; the faked backend receives no request at all during a lead post; export refuses a subscriber and a bad nonce; `csv_cell( '=HYPERLINK("x")' )` starts with a single quote, as do `+1`, `-1`, `@a` and a value starting with a tab, while `Anna` is unchanged; the CSV has the header row and one row per lead.
- [ ] **Step 2: Run** `npm run test:php -- --filter Leads`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** tests (PASS), `npm run test:js` and lint.
- [ ] **Step 5: Commit** `feat(plugin): lead form, storage and CSV export`.

### Task 12: Privacy tools and uninstall

**Files:**
- Create: `includes/class-privacy.php`
- Modify: `uninstall.php`, `includes/class-plugin.php` (deactivation clears cron events)
- Test: `tests/test-privacy.php`, `tests/test-uninstall.php`

**Interfaces:**
- Consumes: `Leads`, `Client::get_conversation`, `Client::delete_conversation`, `Client::delete_site_data`, `Schema::table( 'erasures' )`, `Schema::drop()`.
- Produces:
  - Exporter "WP RAG Chatbot" (`wp_privacy_personal_data_exporters`): for each lead with the email, one item in group "Chatbot leads" (name, email, page, date) and, when the lead has a conversation id and the backend answers, one item in group "Chatbot conversations" with each message's time, role and text. A backend failure adds the line "The conversation could not be fetched" instead and does not fail the export.
  - Eraser (`wp_privacy_personal_data_erasers`): for each lead with the email, call `delete_conversation`; on success or no conversation delete the lead (`wp_delete_post( $id, true )`); on a retryable failure insert the conversation id into `erasures`, still delete the lead, and report `items_retained` true with the message "A conversation is queued for deletion on the chat service". Pages of 50 leads.
  - `Privacy::retry_erasures(): void` on the daily cron event `wprag_daily`: tries each due row; removes it on 204; otherwise attempts + 1 with the next try a day later; rows stay until they succeed.
  - `wp_add_privacy_policy_content` with a short suggested text naming what is stored where (cookie, conversations on the chat service, leads in WordPress).
  - `uninstall.php`: always clears cron events; only when `delete_on_uninstall` is on: best-effort `delete_site_data()`, then deletes every lead, the options `wprag_settings`, `wprag_api_key`, `wprag_db_version`, `wprag_full_run`, `wprag_index_lock`, and drops the three tables. On multisite it does this for each site where the plugin's options exist.

- [ ] **Step 1: Write the failing tests:** export returns the lead and the conversation's messages; export with the backend down still returns the lead and the "could not be fetched" line; erase deletes the lead and calls DELETE for its conversation; erase with the backend down deletes the lead, queues the id and reports retained; `retry_erasures` removes the row after a 204 and keeps it after a failure; uninstall with the option off leaves options, leads and tables; with it on, removes all of them and calls `DELETE /v1/site-data`; uninstall completes when the backend is unreachable.
- [ ] **Step 2: Run** `npm run test:php -- --filter 'Privacy|Uninstall'`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** tests (PASS) and lint.
- [ ] **Step 5: Commit** `feat(plugin): privacy export, erasure and uninstall`.

### Task 13: Updater, readme, translations template and full check

**Files:**
- Create: `includes/class-updater.php`, `plugin/wp-rag-chatbot/readme.txt`, `languages/wp-rag-chatbot.pot`
- Modify: `includes/class-plugin.php`, `plugin/README.md`, `docs/STATUS.md`
- Test: `tests/test-updater.php`

**Interfaces:**
- Produces: `Updater`, active only when the constant `WPRAG_UPDATE_URL` is defined as an `https://` URL. It fetches a JSON manifest `{ "version", "download_url", "requires", "requires_php", "tested", "changelog" }` at most every 12 hours (site transient `wprag_update_manifest`), and through `pre_set_site_transient_update_plugins` offers the update when `version` is newer than `WPRAG_VERSION` and `download_url` is `https://` on the same host as the manifest; `plugins_api` supplies the details window. Anything malformed means no update and no error shown. The whole feature lives in this one file and one line of `Plugin::boot()`, and `.distignore`-style notes in `plugin/README.md` say to leave both out of a WordPress.org build, which forbids custom updaters.
- `readme.txt` in WordPress.org format: description, installation (paste URL and key, Test connection, Index my site), FAQ (where data goes, the cookie, the unencrypted key and the `WPRAG_API_KEY` constant, `WPRAG_INTERNAL_BACKEND_URL`, `WPRAG_ALLOW_HTTP`, `WPRAG_UPDATE_URL`, the `wprag_document` and `wprag_show_widget` filters with one example each, trusted proxies), an "External services" section naming the backend and what is sent to it, changelog 0.1.0.

- [ ] **Step 1: Write the failing tests:** without the constant no filter is added; a newer manifest version adds the plugin to `response` with the package URL; the same or an older version does not; a `download_url` on another host or over `http` is ignored; malformed JSON is ignored; the manifest is fetched once for two checks inside 12 hours.
- [ ] **Step 2: Run** `npm run test:php -- --filter Updater`. Expected: FAIL.
- [ ] **Step 3: Implement** the updater and write `readme.txt`. Generate the template with `wp i18n make-pot` inside the wp-env CLI container.
- [ ] **Step 4: Full check.** From `plugin/`: `npm run lint:php` (clean), `npm run test:php` (all pass; note the count), `npm run test:js` (all pass). Repeat `npm run test:php` with `phpVersion` set to `8.3` and set it back. Then in the wp-env site: activate the plugin with `WP_DEBUG` on and confirm the debug log has no notice from it; confirm `git ls-files` lists nothing under `vendor/` or `node_modules/`; search the plugin for the strings `error_log`, `var_dump` and `print_r` (none outside tests).
- [ ] **Step 5: Update `docs/STATUS.md`:** the plugin (plan 2 of 3) is implemented; what was verified, with your own counts; known gaps: the plugin has not yet been run against the real backend (plan 3's demo does that), the widget's DOM behaviour is covered only by hand checks until plan 3's browser tests, no update server exists yet. Next step: plan 3.
- [ ] **Step 6: Commit** `feat(plugin): updater, readme and translation template`.
