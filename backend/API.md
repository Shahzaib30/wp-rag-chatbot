# wprag HTTP API

The reference for clients of the backend, above all the WordPress plugin. It describes what the code
does. Where the plan or the design says otherwise, this document is right.

- [Conventions](#conventions)
- [API keys](#api-keys)
- [Chat passes](#chat-passes)
- [Endpoints for the plugin's server side](#endpoints-for-the-plugins-server-side)
- [Chat](#chat)
- [Operator endpoints](#operator-endpoints)
- [Health](#health)
- [Error codes](#error-codes)
- [Notes for clients](#notes-for-clients)

## Conventions

- Requests and responses are JSON in UTF-8, except the chat stream. Paths have no trailing slash.
- Times are ISO 8601 with an offset, such as `2026-12-23T15:01:38.508879+00:00`. Days are in UTC.
- Unknown fields in a request body are refused with `invalid_request`, except by `POST /v1/chat`, which
  ignores them.
- A 204 response has no body.
- Every other response that is not 2xx has this shape:

  ```json
  {"error": {"code": "invalid_key", "message": "Missing or invalid key"}}
  ```

  Decide by `code`. `message` is English text for a log or an administrator and may change. A
  proxy in front of the API, or the HTTP server itself when a request is malformed, can answer
  without this shape.
- Any request whose `Content-Length` is over 5,000,000 bytes (`WPRAG_MAX_INGEST_BYTES`) is refused with
  413 `too_large` before anything else is checked.
- On authenticated endpoints the credential is checked before the body is read, so a bad key gives 401
  whatever the body is.

## API keys

```
wprag_<kid>_<secret>
```

`kid` is 12 lowercase hexadecimal characters and names the key. It is not secret. `secret` is 64
lowercase hexadecimal characters. Send the whole key:

```
Authorization: Bearer wprag_<kid>_<secret>
```

A key is shown once, when it is issued. A site has at most two active keys, so a key is rotated by
issuing the second, changing the plugin, then revoking the first. A missing, malformed, unknown or
revoked key gives 401 `invalid_key`, always with the same message.

The key belongs on the WordPress server. It must never reach a browser.

## Chat passes

A browser talks to `POST /v1/chat` directly, with a pass that WordPress signs. One pass is good for one
message.

**Pass key.** Derived from the API key once, and usable for nothing but signing passes:

```
pass_key = HMAC-SHA256(key = secret, message = "chat-pass-v1")
```

The HMAC key is the 64 ASCII characters of `secret`, not the 32 bytes they spell in hexadecimal. The
result is used as 32 raw bytes, not as hexadecimal.

**Pass.**

```
payload   = base64url(JSON)
signature = base64url(HMAC-SHA256(key = pass_key, message = payload))
pass      = payload + "." + signature
```

base64url uses `-` and `_` in place of `+` and `/`, and has no `=` padding. The signature covers the ASCII
characters of `payload` as sent, so the order of the fields in the JSON does not matter. The JSON is
compact and has exactly these six fields:

| Field | Type | Meaning |
|---|---|---|
| `kid` | string | The `kid` of the API key the pass key was derived from |
| `jti` | string, UUID | Identifies this pass. New and random for each pass |
| `vid` | string, UUID | The visitor |
| `cid` | string, UUID | The conversation. A new one starts a conversation |
| `iat` | integer | When the pass was made, in Unix seconds |
| `exp` | integer | When it ends, in Unix seconds. At most `iat` + 60 |

The algorithm is fixed and is not named in the pass. A pass is accepted while
`iat - 30 <= now <= exp` by the backend's clock.

### Worked example

Made by the code, for use as a test vector. A test in this repository checks it. The key is an example
and opens nothing.

API key:

```
wprag_0123456789ab_00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff
```

Pass key, shown in hexadecimal:

```
5cd78db1e2bdd230c422ca5dab7a9227bad8e921ad49bf7ed764c8105634001e
```

JSON:

```
{"kid":"0123456789ab","jti":"11111111-1111-4111-8111-111111111111","vid":"22222222-2222-4222-8222-222222222222","cid":"33333333-3333-4333-8333-333333333333","iat":1800000000,"exp":1800000060}
```

Pass:

```
eyJraWQiOiIwMTIzNDU2Nzg5YWIiLCJqdGkiOiIxMTExMTExMS0xMTExLTQxMTEtODExMS0xMTExMTExMTExMTEiLCJ2aWQiOiIyMjIyMjIyMi0yMjIyLTQyMjItODIyMi0yMjIyMjIyMjIyMjIiLCJjaWQiOiIzMzMzMzMzMy0zMzMzLTQzMzMtODMzMy0zMzMzMzMzMzMzMzMiLCJpYXQiOjE4MDAwMDAwMDAsImV4cCI6MTgwMDAwMDA2MH0.envUCF--eIVqWgflFK7Mvd-O8NN-n0tGoJ8IRXvUjC8
```

## Endpoints for the plugin's server side

All need the API key. They send no CORS headers: call them from PHP, not from a browser. Besides the
errors listed, each can give 401 `invalid_key` and 500 `internal_error`.

### GET /v1/ping

Tests the connection and the key. 200:

```json
{"site": "Shop"}
```

### PUT /v1/site/settings

Changes the settings that are edited in WordPress. Send one or both fields. Body at most 64 KB.

```json
{"dont_know_text": "Sorry, I could not find that on this site.", "language": "en"}
```

| Field | Rule |
|---|---|
| `dont_know_text` | 1 to 500 characters after trimming |
| `language` | 2 to 10 characters, such as `en` or `de_DE`. The first two choose the word stemming |

200, with both fields as they now are:

```json
{"dont_know_text": "Sorry, I could not find that on this site.", "language": "en"}
```

Errors: 413 `too_large`, 422 `invalid_request`.

### POST /v1/ingest

Queues 1 to 20 pages to index or remove. Body at most 5,000,000 bytes.

```json
{
  "documents": [
    {
      "id": "42",
      "action": "upsert",
      "title": "Shipping",
      "url": "https://shop.test/shipping",
      "type": "page",
      "language": "en",
      "modified": "2026-12-01T10:00:00Z",
      "html": "<h1>Shipping</h1><p>Orders to the EU arrive in 3-5 working days.</p>"
    },
    {"id": "43", "action": "delete"}
  ]
}
```

| Field | Rule |
|---|---|
| `id` | String of 1 to 64 characters: the post id. A JSON number is refused |
| `action` | `upsert` or `delete` |
| `title`, `url`, `html` | Strings, needed for an upsert |
| `type`, `language` | Strings, optional. Without a language the site's is used |
| `modified` | ISO 8601 time, optional |

A delete needs only `id` and `action`. 202:

```json
{"queued": ["42", "43"], "rejected": [{"id": "44", "reason": "url_not_allowed"}]}
```

The others in the batch are queued when one is in `rejected`. Reasons:

| Reason | Meaning |
|---|---|
| `missing_fields` | An upsert without `title`, `url` or `html` |
| `url_not_allowed` | The URL is not on one of the site's allowed origins, or holds a user name or password |

Errors, which refuse the whole batch: 413 `too_large`, 422 `invalid_request`.

### POST /v1/ingest/finish

Ends a full index run: every document of the site whose id is not listed is removed, and queued upserts
of unlisted ids are dropped. At most 50,000 ids, in a body of at most 5,000,000 bytes.

```json
{"valid_ids": ["42", "57"]}
```

200, with the number of documents removed:

```json
{"removed": 1}
```

Errors: 413 `too_large`, 422 `invalid_request`.

### GET /v1/index/status

200:

```json
{
  "indexed": 12,
  "waiting": 0,
  "failed": 1,
  "last_sync": "2026-12-23T15:01:38.727534+00:00",
  "errors": [{"id": "9", "title": "Broken", "error": "embedding failed (RuntimeError)"}]
}
```

`indexed` and `failed` count documents. `waiting` counts jobs that are queued, running or waiting to be
retried, deletes included. `last_sync` is when a page was last indexed, or `null`. `errors` lists at most
50 failed documents. The error is a short category and never quotes the page.

### GET /v1/conversations/{conversation_id}

A conversation for a personal data export. The id is the `cid` of its passes. 200:

```json
{
  "id": "61160268-7772-4fa3-a7eb-b5082c84ed20",
  "visitor_id": "94e9a980-4995-41ff-a4be-d7900cb1e3f5",
  "created_at": "2026-12-23T15:01:38.803498+00:00",
  "messages": [
    {
      "role": "user",
      "content": "How long does EU shipping take?",
      "sources": [],
      "created_at": "2026-12-23T15:01:38.803498+00:00"
    },
    {
      "role": "assistant",
      "content": "Orders to the EU arrive in 3-5 days [1].",
      "sources": [{"n": 1, "title": "Shipping", "url": "https://shop.test/shipping"}],
      "created_at": "2026-12-23T15:01:38.856159+00:00"
    }
  ]
}
```

Messages are oldest first. 404 `not_found` if there is none, also for an id that is not a UUID.

### DELETE /v1/conversations/{conversation_id}

Erases a conversation and its messages. 204, also when there is none, so an erasure can be repeated.
404 `not_found` for an id that is not a UUID.

### DELETE /v1/site-data

Deletes the site's pages, queued jobs and conversations, as when the plugin is uninstalled. The site,
its keys and its usage counts stay. 204.

## Chat

### POST /v1/chat

Called by the visitor's browser. The pass is the only credential, and the `Origin` header must be one of
the site's allowed origins. Body at most 16 KB.

```json
{"pass": "<payload>.<signature>", "message": "How long does EU shipping take?"}
```

The message has 1 to 1,000 characters (`WPRAG_MAX_MESSAGE_CHARS`) after trimming. Emails, phone numbers
and card numbers in it are masked before it is stored or answered.

A request is checked in this order, and the first failure is the answer:

| Check | Status and code |
|---|---|
| Body size | 413 `too_large` |
| Body is JSON with a `pass` and a `message`, both strings | 422 `invalid_request` |
| Pass: form, signature, times, active key | 401 `invalid_pass` |
| Origin | 403 `origin_not_allowed` |
| Message is not empty | 422 `invalid_request` |
| Message length | 422 `message_too_long` |
| The conversation belongs to this `vid` | 403 `forbidden` |
| The site's messages for this calendar month, in UTC | 429 `quota_exceeded` |
| The site's running chats | 429 `too_many_chats`, with `Retry-After: 5` |
| The pass is unused | 409 `pass_used` |

None of these uses up the pass or counts a message. Once all have passed, the message is accepted: it
is stored and counted, the pass is spent, and the answer is 200 with `text/event-stream`.

### Stream events

Each event has one `event:` line, one `data:` line of JSON and an empty line:

```
event: meta
data: {"conversation_id": "61160268-7772-4fa3-a7eb-b5082c84ed20", "message_id": "2817bcd6-341e-49c0-8f8b-afc48f4ae962"}

event: token
data: {"text": "Orders to the EU "}

event: token
data: {"text": "arrive in 3-5 days [1]."}

event: sources
data: {"sources": [{"n": 1, "title": "Shipping", "url": "https://shop.test/shipping"}]}

event: done
data: {}

```

| Event | Data | Meaning |
|---|---|---|
| `meta` | `conversation_id`, `message_id` | Always first. The `cid`, and the id of the visitor's stored message |
| `token` | `text` | Add this to the answer |
| `replace` | `text` | Show this instead of everything shown so far. It has no sources |
| `sources` | `sources`: list of `n`, `title`, `url` | The pages cited, by the `n` in the text's `[n]` |
| `done` | none | The answer is complete and stored |
| `error` | `code`, `message` | The answer failed: `model_unavailable` or `internal_error` |

The orders that occur are:

- answered: `meta`, `token` (one or more), `sources`, `done`;
- a fixed reply (greeting, refusal or the "I don't know" text): `meta`, `token` (none or more),
  `replace`, `done`;
- failed: `error` at any point after `meta`, and nothing after it.

After 15 seconds of silence the comment line `: hb` is sent, and again every 15 seconds. Ignore it.

### OPTIONS /v1/chat

The CORS preflight. 204, allowing `POST` and `content-type` from any origin for 600 seconds. The POST
checks the origin.

## Operator endpoints

These need `Authorization: Bearer <WPRAG_OPERATOR_TOKEN>`. Site keys are refused. They are not for the
plugin. Besides the errors listed, each can give 401 `invalid_key`, 422 `invalid_request` (also for a
malformed site id in the path; a malformed conversation id gives 404 `not_found`) and 500 `internal_error`, and those with a site id 404 `not_found`.

### POST /v1/admin/sites

Creates a site. Only `name` and `allowed_origins` are needed. Body at most 64 KB.

| Field | Rule | Default |
|---|---|---|
| `name` | 1 to 200 characters | |
| `allowed_origins` | 1 to 20 of `http(s)://host` or `http(s)://host:port`, no path or wildcard | |
| `language` | 2 to 10 characters | `en` |
| `dont_know_text` | 1 to 500 characters | `Sorry, I could not find that on this site.` |
| `monthly_message_cap` | 0 or more | 5000 |
| `max_concurrent_chats` | 1 or more | 5 |
| `retention_days` | 1 or more | 90 |

201:

```json
{
  "id": "16b1f0e9-102d-45eb-9854-97810632a7af",
  "name": "Shop",
  "allowed_origins": ["https://shop.test"],
  "language": "en",
  "dont_know_text": "Sorry, I could not find that on this site.",
  "monthly_message_cap": 5000,
  "max_concurrent_chats": 5,
  "retention_days": 90
}
```

Origins are stored as a browser sends them: in lower case and without a default port.

Errors: 413 `too_large`.

### GET /v1/admin/sites

Every site, oldest first, with the ids of its active keys. 200:

```json
{
  "sites": [
    {
      "id": "16b1f0e9-102d-45eb-9854-97810632a7af",
      "name": "Shop",
      "allowed_origins": ["https://shop.test"],
      "created_at": "2026-12-23T15:01:38.508879+00:00",
      "active_keys": ["4f9eb0682f6d"]
    }
  ]
}
```

### PATCH /v1/admin/sites/{site_id}

Changes any of the fields of `POST /v1/admin/sites`, under the same rules. Send at least one; those left
out, or `null`, stay as they are. `allowed_origins` replaces the whole list. 200, with the site as it now is,
in the shape that creating it returns.

Errors: 413 `too_large`.

### DELETE /v1/admin/sites/{site_id}

Deletes the site and everything it holds. 204.

### POST /v1/admin/sites/{site_id}/keys

Issues a key. It is shown only here. 201:

```json
{"key": "wprag_<kid>_<secret>", "kid": "4f9eb0682f6d"}
```

Errors: 409 `key_limit` if the site has two active keys.

### DELETE /v1/admin/sites/{site_id}/keys/{kid}

Revokes a key at once, and with it every pass signed from it. 204, also if it was revoked before.

### GET /v1/admin/sites/{site_id}/usage?from=2026-12-01&to=2026-12-23

Both days are included. `to` is today unless given, `from` is 29 days before `to`, and at most 366 days may be
asked for. Days without any use are left out. 200:

```json
{"days": [{"day": "2026-12-23", "messages": 2, "input_tokens": 10, "output_tokens": 5, "unanswered": 0}]}
```

### GET /v1/admin/sites/{site_id}/conversations?limit=50&before=...

Newest first. `limit` is 1 to 200, by default 50. 200:

```json
{
  "conversations": [
    {
      "id": "864cc39f-020c-45f1-bb06-a6099a2bc2ba",
      "created_at": "2026-12-23T15:01:38.934781+00:00",
      "last_message_at": "2026-12-23T15:01:38.934781+00:00",
      "message_count": 2
    }
  ],
  "next_before": "2026-12-23T15:01:38.934781+00:00"
}
```

Send `next_before` back as `before` for the next page. It is `null` on the last one. URL-encode it, or its
`+` arrives as a space and the request is refused.

### GET /v1/admin/sites/{site_id}/conversations/{conversation_id}

The same shape as `GET /v1/conversations/{conversation_id}`.

## Health

No authentication.

- `GET /healthz`: 200 `{"status": "ok"}` while the process runs.
- `GET /readyz`: 200 `{"status": "ready"}` when the models are loaded and the database answers, otherwise
  503 `not_ready`. While the models load at startup, the port does not answer at all.

## Error codes

| Code | Status | Meaning |
|---|---|---|
| `invalid_key` | 401 | Missing or wrong API key or operator token |
| `invalid_pass` | 401 | Malformed, wrongly signed, expired or early pass, or its key is revoked |
| `origin_not_allowed` | 403 | The browser's origin is not one of the site's |
| `forbidden` | 403 | The conversation belongs to another visitor |
| `not_found` | 404 | No such path, site, key or conversation |
| `pass_used` | 409 | The pass has been used |
| `key_limit` | 409 | The site has two active keys |
| `too_large` | 413 | The body is over the endpoint's limit |
| `invalid_request` | 422 | The request does not follow the rules above. With status 405: wrong method |
| `message_too_long` | 422 | The message is over the limit |
| `quota_exceeded` | 429 | The site has used its messages for this month |
| `too_many_chats` | 429 | The site has too many chats running. Try again in 5 seconds |
| `internal_error` | 500, or in the stream | A fault of the backend |
| `not_ready` | 503 | Only from `/readyz` |
| `model_unavailable` | only in the stream | The answer model failed or timed out |

## Notes for clients

### Showing an answer

- **Insert the text of `token` and `replace` as text, never as HTML.** It is written by a model from page
  content, and can hold any markup. The same goes for the `title` of a source.
- **A stream can end with neither `done` nor `error`**, when a connection or the backend stops. Treat
  that as a failure.
- **Sources are not de-duplicated by URL.** Two numbers can name the same page, because each stands for
  a passage. Keep every `n`, since the text can refer to each.
- Square brackets that are not a source's number, such as `[S, M]` or `[1,000]`, are part of the text.
- `meta.message_id` is the id of the visitor's stored message, not of the answer.

### Passes and counting

- **A message counts when it is accepted**, that is, when the stream starts. It is refunded only if the
  stream ends with `model_unavailable` or `internal_error`. A visitor who presses Stop or closes the page
  has used a message. Greetings, refusals and "I don't know" replies count too.
- An accepted message spends its pass whatever comes of it, so a retry needs a new pass. After an error
  status the same pass still works until it expires, except after `invalid_pass` and `pass_used`.
- **Clock tolerance is 30 seconds on `iat` and none on `exp`.** A WordPress clock that is more than 30
  seconds fast has every pass refused. A slow one shortens each pass by as much as it is slow, and past 60
  seconds none works. `invalid_pass` on every message usually means a wrong clock.
- A conversation belongs to the first `vid` that used its `cid`. Keep both for as long as the
  conversation.

### Errors in the browser

- **`origin_not_allowed` has no CORS headers**, so the widget sees a network failure and no code. Nor does the
  refusal of a body over 5,000,000 bytes. Every other chat error can be read, `invalid_pass`,
  `invalid_request` and `too_large` included.
- Scripts cannot read `Retry-After` across origins. It is always 5 seconds.
- `https://shop.test` and `https://www.shop.test` are different origins. If both serve the site, both must
  be allowed.

### Indexing

- **One invalid document fails the whole batch with 422**: a wrong type, an unknown field or an empty id.
  Only `missing_fields` and `url_not_allowed` are reported for each document.
- **An empty `valid_ids` removes every document of the site.** Do not send the list if it could not be
  built in full.
- 202 means queued. Follow the work with `GET /v1/index/status`.
- Jobs for one page run in the order they were sent. Otherwise deletes run before upserts, across all
  sites, so a removed page does not wait behind a large index run.
- A page that fails is tried three times, after 30 seconds and then 5 minutes, before it is listed as
  failed. To try again, send it again.
- **After an edit whose re-index failed, the old text stays answerable** until the failure is resolved,
  also text that the edit removed. To take text away for certain, send a `delete`.
  It waits for the page's own earlier jobs, which takes some minutes if one of them is being retried.
- Re-sending an unchanged page is cheap: it is recognised and not embedded again.
- Pages keep the URL they were sent with. After a domain move, have the operator change the site's
  allowed origins, then send every page again.
- **Keyword search uses the site's language for the question and the page's own for the page.** Where the
  two differ, words are stemmed differently and the keyword half of the search can miss them. The half
  that compares meaning is not affected. Leave `language` out, or set the site's to match most pages.

### Paging

- **URL-encode the `before` cursor**, as its offset holds a `+`.
