# Tests – aiprovider_ragflow

**Plugin version:** `2026113001` (release `0.7.2`) — update this line whenever the tests or the plugin
version change.

PHPUnit tests for this plugin. They run automatically in the bundled **moodle-plugin-ci** GitHub Actions
workflow; to run them locally, use `vendor/bin/phpunit` from a configured Moodle root (see the
[Moodle PHPUnit docs](https://moodledev.io/general/development/tools/phpunit)).

This file records **what the tests verify**, in **execution order** (PHPUnit runs the methods top-to-bottom
as defined in each class). Keep it in sync when tests are added, reordered or changed.

## Coverage

### `helper_test.php` — download token / URL helpers (`\aiprovider_ragflow\helper`)

| # | Test | Verifies |
|---|---|---|
| 1 | `test_sign_download_is_deterministic_and_bound` | `sign_download()` is a deterministic sha256 HMAC bound to provider + dataset + document + user + expiry — changing any field changes the signature. |
| 2 | `test_proxy_url_structure_and_signature` | `proxy_url()` returns `''` for invalid input, otherwise builds a signed `download.php` URL whose `sig` verifies against `sign_download()` for the embedded `expiry`. |
| 3 | `test_context_download_url_is_tokenless` | `context_download_url()` carries `contextid`/`action`/`dataset`/`document` and **no** signature (the durable, per-click-authorised link), and guards empty ids. |
| 4 | `test_token_ttl_default_configured_and_floor` | `token_ttl()` returns the default (60 s), honours a configured value (30 s), and floors it at the minimum (15 s). |
| 5 | `test_action_download_context_guards` | rejects unknown actions and returns `null` when no provider is configured (no RAGflow call is made). |
| 6 | `test_metadata_link` | `metadata_link()` builds a Moodle `mod/<type>/view.php?id=<id>` URL from full module metadata (trailing wwwroot slash trimmed), else falls back to `file_url`, then `page_url`, then `''`. |
| 7 | `test_create_chat_payload` | `create_chat()` sends our prompt with quoting **on** and `llm_setting` in the current format, plus the former `prompt` format (mocked HTTP). |

### `chat_engine_test.php` — metadata filter & error classifier (`\aiprovider_ragflow\chat_engine`)

| # | Test | Verifies |
|---|---|---|
| 1 | `test_metadata_no_filter_sources` | data source **Whole knowledge base** and **This course** apply **no** metadata filter. |
| 2 | `test_metadata_external_sharing_filter` | **External Moodle** gates on `external_sharing = 1`. |
| 3 | `test_metadata_thismoodle_course_scope` | **This Moodle** scopes to the current course via the configured course-metadata field + the site URL (`moodle_url`). |
| 4 | `test_metadata_thismoodle_without_course` | **This Moodle** outside a real course (site context) applies no filter. |
| 5 | `test_classify_error` | maps raw failure text to a stable, coarse error type (`modelmissing` / `embedding_contextwindow` / `embedding` / `http_5xx` / `http_4xx` / `network` / `unexpected`), **including the exact detail strings the session/stateless helpers now emit** (`HTTP 502`, `request exception: …`, `RAGflow code 102: embedding …`). |
| 6 | `test_model_missing_message` | a missing model yields the fix for `viewerrordetails` holders, a neutral line for others, and nothing for other causes. |
| 7 | `test_strip_markers` | `strip_markers()` removes inline `[ID:n]` citation markers (also `[ID: n]`) and trims. |
| 8 | `test_scope_key` | the per-user memory scope key is `<component>-<userid>`. |
| 9 | `test_language_directive` | `language_directive()` asks the assistant to answer in the current Moodle language, naming the ISO code. |
| 10 | `test_strip_source_enumeration` | removes an inline "ID n …" source list (and its dangling label), leaves a plain answer untouched, and never strips the whole answer away. |
| 11 | `test_strip_prompt_augmentation` | a restored user turn is reduced to the original question — the leading "answer in language X" directive and the injected memory-facts block (up to the MEMORY delimiter) are removed; a plain question is unchanged. |
| 12 | `test_cited_sources` | builds the numbered source list from the answer's `[ID:n]` citations and appends one `Sources:` line of `[[n]]` sentinels, in first-cited order, deduped; a cited chunk is kept regardless of similarity (**no floor** — e.g. an image), and a citation to a missing chunk loses its marker. |
| 13 | `test_cited_sources_none_without_citations` | a reply that cites nothing (no `[ID:n]` markers — e.g. a *"no answer found"* reply) returns **no sources at all** even when candidate chunks are available, and appends no `Sources:` line — the guarantee that a not-found answer never shows a source. |
| 14 | `test_is_no_hit_answer` | recognises RAGflow's stock "no relevant content" replies (case-insensitive) so their sources are suppressed even when the assistant declined yet still cited a chunk; a real answer (even one that cites a source) is never treated as a no-hit reply. |

### `external/search_test.php` — search result shaping (`\aiprovider_ragflow\external\search`)

| # | Test | Verifies |
|---|---|---|
| 1 | `test_is_media` | `is_media()` recognises image/media file extensions (case-insensitive); text files (`.pdf`, `.txt`, no extension) are not media. |
| 2 | `test_rank_and_group_floor_and_dedup` | `rank_and_group()` ranks by relevance, keeps one entry per document, and drops text below the minimum-relevance floor. |
| 3 | `test_rank_and_group_cliff_and_cap` | the relevance "cliff" cuts a weak tail (score below `cliff × top`), and the result cap bounds the count. |
| 4 | `test_rank_and_group_media_group` | an image survives the **lower media floor** and is placed in its own group **after** the text results. |
| 5 | `test_block_config_defaults_and_clamps` | `block_config()` returns defaults for id 0 / a missing instance; for a real block instance it reads the config, **clamps** the quality knobs to sane ranges (out-of-range → bound, non-numeric → default), **trims + de-duplicates** dataset ids, and falls back an empty course field to `course_id`. |

### `local/health/checker_test.php` — reference classifiers (`\aiprovider_ragflow\local\health\checker`)

| # | Test | Verifies |
|---|---|---|
| 1 | `test_classify_assistant` | ok (bound) / degraded (`kb_not_bound`) / missing (`assistant_not_found`) / not-configured / **unverified** (per error kind: `api_timeout` / `api_unauthorized` / `api_unreachable`) — **missing is never conflated with unverified**. |
| 2 | `test_classify_kb` | ok / `kb_empty` (0 docs) / `kb_not_parsed` (0 chunks) / missing / unverified. |
| 3 | `test_classify_memory` | ok / missing / unverified / not-configured (memories have no degraded state). |
| 4 | `test_stale_option_label` | a missing reference reads "no longer in RAGflow", an unverified one "could not be verified" — never the same — both abbreviating the id to 8 chars + ellipsis. |

### `local/health/reference_status_test.php` — runtime allow/deny gate (`\aiprovider_ragflow\local\health\reference_status`)

| # | Test | Verifies |
|---|---|---|
| 1 | `test_is_ok` | `is_ok()` is true only for the OK state. |
| 2 | `test_is_usable` | `is_usable()` allows ok / degraded / **unverified** and blocks missing / not-configured — the runtime side of "missing ≠ unverified". |
| 3 | `test_constructor_defaults` | the constructor keeps the given fields and defaults `checkedat` to now, `fromcache` to false. |

### `process_generate_text_test.php` — model sent by a text action (`\aiprovider_ragflow\abstract_processor`)

| # | Test | Verifies |
|---|---|---|
| 1 | `test_model_is_read_live_from_assistant` | the request carries the assistant's **current** llm_id (trimmed), not the stored one, and the lookup happens only once per action (mocked HTTP). |
| 2 | `test_missing_model_is_reported_clearly` | RAGflow's "llm_id doesn't exist" error yields the clear `error:modelmissing` message. |
| 3 | `test_model_falls_back_to_stored` | a failed lookup (HTTP 503) falls back to the stored llm_id (trimmed). |

### `local/access_test.php` — authorisation of blocks, placements and documents (`\aiprovider_ragflow\local\access`)

Mocked RAGflow; tests needing the Tutor or Helpdesk plugin are skipped when it is not installed.

| # | Test | Verifies |
|---|---|---|
| 1 | `test_chat_foreign_block_denied` | per document source (whole KB, this Moodle, this course, external): another course's Tutor cannot be used, whatever page context is supplied; the own one answers. |
| 2 | `test_chat_own_block_allowed` | the own course's Tutor works on its page and, if shown there, on activity pages. |
| 3 | `test_chat_page_must_show_block` | a block cannot be combined with a page it is not shown on (both courses accessible). |
| 4 | `test_chat_requires_use_capability` | the Tutor's `:use` is checked on the block. |
| 5 | `test_chat_shared_kb_needs_course` | a site-wide Tutor on a shared Moodle KB works in an accessible course only, never unscoped. |
| 6 | `test_chat_rejects_other_blocks` | a search block is not a chat block. |
| 7 | `test_download_search_block` | no link through another course's search block (own, foreign or system page context), through the own one with the system context, or without `moodle/block:view`. |
| 8 | `test_download_tutor_block` | no link through another course's Tutor (own, foreign or system page context). |
| 9 | `test_download_document_scope` | the document must belong to the dataset and the block's course scope. |
| 10 | `test_dashboard_block_is_personal` | a block on another user's Dashboard is out of reach, the own one works. |
| 11 | `test_search_scope` | another course's search block is denied; a site-wide course-scoped block is scoped by the page. |
| 12 | `test_placement` | placement calls need an installed placement and its system-level capability. |
| 13 | `test_action_document` | durable links need access to the content's context and the document's course and activity; no guests. |

## No Behat feature (by design)

The provider has **no end-user UI of its own** — its user-facing surfaces are the chat / search widgets
rendered by the consuming plugins (`block_ragflowtutor`, `block_ragflowsearch`, `aiplacement_ragflowhelpdesk`),
whose acceptance behaviour is smoke-tested in those plugins' `tests/behat`. The provider's own logic is
covered by the unit tests above, so a separate Behat feature here would only duplicate a version-specific
admin-navigation path.

## Deliberately not covered here (needs integration)

- Live RAGflow API paths (retrieval, chat completions, dataset/document listing) — require a running
  RAGflow tenant, so they are not exercised in unit tests. This includes the **error-cause propagation**
  through `post()` / `session_complete()` / `create_session()` (HTTP status, transport exception, RAGflow
  `{code, message}`); the string→`errortype` contract is unit-tested via `test_classify_error`, and the
  live path is verified manually (e.g. an unreachable RAGflow surfaces `HTTP 502`).
- The server-side capability gate (`aiprovider/ragflow:viewerrordetails`) in `chat_generate` — an
  integration surface (needs a role-assigned non-admin user + context), better suited to Behat.
- `download.php` end-to-end authorisation (login + context access + dataset-in-assistant) — better suited
  to a Behat/integration test than a unit test.
