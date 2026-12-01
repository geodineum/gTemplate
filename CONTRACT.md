# gTemplate — Integration Contract

**Role:** WordPress parent theme providing gCore framework wiring, gNode-Client connectivity, 3-tier face rendering, REST API, and multi-manager integration for the Geodineum ecosystem.

gTemplate is a PHP parent theme (73 files under `inc/`; `functions.php` is a thin loader for the 9-phase bootstrap) running on the gCore MU-plugin (installed by the Geodineum installer; `composer.json` requires `geodineum/gcore`). It is the sole theme-level producer of form COMMS messages and of `[gform]` capture streams (`{site_id}:forms:*`), and declares the site by name on the constellation's one topology.

---

## 1. PROVIDES

Interfaces other components (child themes, operators, gNode daemon, Geodineum-COMMS) may rely on.

### 1.1 REST API

| Endpoint | Signature | Evidence |
|---|---|---|
| Contact form submit | `POST /wp-json/{namespace}/contact/submit` `{ name, email, subject?, message, ... }` → validation errors: JSON `{ success: false, error: string }`; delivery outcome: `text/html` fragment (see §4.2) | `forms.php` `gtemplate_rest_submit_contact_form` |
| CSRF token | `GET /wp-json/{namespace}/csrf-token` → `{ success: true, token: string, expires_in: int }` | `forms.php` `gtemplate_rest_get_csrf_token` |
| Generic form submit (`[gform]`) | `POST /wp-json/{namespace}/form/submit` `{ form_id, consent, _form_load_time, _js_challenge, ...fields }` → `{ success: bool, message?: string, error?: string }`; statuses 400 (missing form id, timing, JS challenge, consent, no fields, bad `deliver=email` input), 429 (rate limit), 500 (not stored), 502 (`deliver=email` not queued) | `forms.php` `gtemplate_rest_submit_form` |

> **Not exhaustive.** The three endpoints above are the **primary form-producer surface**. gTemplate registers 35 REST routes in total (`inc/rest/**`, `inc/integrations/**`, `inc/email-to-post.php`); the table below lists the public frontend ones and the next table the rest.

**Public frontend endpoints:**

| Endpoint | Method | Access | Evidence |
|---|---|---|---|
| `/wp-json/{namespace}/ai/chat` | POST | **public** (`__return_true`; per-IP rate-limit in handler) | `inc/integrations/content/shortcode.php` |
| `/wp-json/{namespace}/ai/generate` | POST | capability-gated (`current_user_can('edit_posts')`) | `inc/integrations/content/shortcode.php` |
| `/wp-json/{namespace}/render` | POST | **public** (`__return_true`) | `inc/rest/resources/render.php` |
| `/wp-json/{namespace}/render-all` | GET | **public** (`__return_true`) | `inc/rest/resources/render.php` |
| `/wp-json/{namespace}/page/{id}` | GET | **public** (`__return_true`) | `inc/rest/resources/pages.php` |
| `/wp-json/{namespace}/post/{id}` | GET | **public** (`__return_true`) | `inc/rest/resources/posts.php` |
| `/wp-json/{namespace}/bundle/post/{id}` | GET | **public** (`__return_true`) | `inc/rest/resources/posts.php` |
| `/wp-json/{namespace}/template/{name}` | GET | **public** (`__return_true`) | `inc/integrations/content/shortcode.php` |
| `/wp-json/{namespace}/cookie-consent` | GET / POST | GET **public**; POST nonce-gated (`gtemplate_rest_verify_nonce`) | `inc/integrations/features/cookie.php` |
| `/wp-json/{namespace}/language` | GET / POST | GET **public**; POST nonce-gated (`gtemplate_rest_verify_nonce`) | `inc/integrations/content/translate.php` |

**Other routes:**

| Endpoint | Method | Access | Evidence |
|---|---|---|---|
| `/face/{id}` | GET | **public** | `inc/rest/resources/faces.php` |
| `/face-configs`, `/face-config/{id}` | GET | `manage_options` or header `X-Gnode-Shared-Secret` (`gtemplate_face_configs_authorize`) | `inc/rest/resources/faces.php` |
| `/manifest` | GET | **public** | `inc/integrations/features/manifest.php` |
| `/versions` | GET | **public** | `inc/integrations/features/version.php` |
| `/versions/{group}` | POST | `manage_options` | `inc/integrations/features/version.php` |
| `/analytics/hit`, `/analytics/click` | POST | **public** | `inc/integrations/features/analytics-beacon.php` |
| `/llm-context`, `/llm-context/{id}` | GET | **public** | `inc/integrations/features/llm-seo.php` |
| `/llm-context/{id}/regenerate` | POST | `edit_posts` | `inc/integrations/features/llm-seo.php` |
| `/config`, `/config/{category}` | GET | `manage_options` | `inc/integrations/gnode/config.php` |
| `/config/{category}`, `/config/seed` | POST | `manage_options` | `inc/integrations/gnode/config.php` |
| `/cache/stats` | GET | `manage_options` | `inc/integrations/gnode/keybased.php` |
| `/cache/invalidate`, `/bundle/invalidate` | POST | `manage_options` | `inc/integrations/gnode/keybased.php` |
| `/bundle/version` | GET | **public** | `inc/integrations/gnode/keybased.php` |
| `/resources/stats` | GET | `manage_options` | `inc/integrations/gnode/resource.php` |
| `/resources/invalidate` | POST | `manage_options` | `inc/integrations/gnode/resource.php` |
| `/email-to-post` | POST | webhook: HMAC-SHA256 signature + timestamp (`gtemplate_verify_email_webhook`) | `inc/email-to-post.php` |
| `/email-to-post/status` | GET | `manage_options` | `inc/email-to-post.php` |

The two `email-to-post` routes use the literal namespace `gtemplate/v1` and ignore `gtemplate_rest_namespace`.

`{namespace}` is filterable via `gtemplate_rest_namespace` (see FILTER_REGISTRY.md).

### 1.2 COMMS stream production

Every mail-sending form and every `[gform]` submission is routed to the COMMS stream through `gtemplate_queue_comms` (`forms.php`): email-intent forms ship type `contact`, channel `email`, priority 3; non-email `[gform]` submissions ship type `poll` (form ids `poll_launchpad`, `poll_discovery`), `feedback` (form id `feedback`) or `signal` (any other), channel `record` (record-only, never emailed), priority 5.

- **Stream key:** `{site_id}:gnode:comms:{environment}` — literal braces (Redis Cluster hash-tag). `site_id` from `gtemplate_get_site_id()`; `environment` from `gtemplate_detect_environment()`. (`forms.php` `gtemplate_queue_comms`)
- **XADD format:** `XADD {site_id}:gnode:comms:{environment} * [ id, type, timestamp, site_id, environment, priority, sender(JSON), content(JSON), metadata(JSON), dispatch(JSON) ]` (`forms.php` `gtemplate_queue_comms`)

Field table — see §4.

### 1.3 Forms capture stream production (`[gform]`)

Every `[gform]` submission accepted by `POST /form/submit` is XADD'd to a per-form ValKey stream. This is the audience-data surface the dashboard mines.

- **Stream key:** `{site_id}:forms:{form_id}` — literal braces (hash-tag); `form_id` sanitized to `[a-z0-9_-]`, default `default`. (`forms.php` `gtemplate_rest_submit_form`)
- **XADD format:** `XADD {site_id}:forms:{form_id} * [ form_id, ts, iso, fp, uri, ua, consent, fields(JSON) ]` (`forms.php` `gtemplate_rest_submit_form`)
- **Rate-limit key:** `{site_id}:forms:rl:{fp}` — INCR + 3600s EXPIRE, max 20 submissions/hour/fingerprint; over the limit returns 429.
- **Retention:** producer-side `XTRIM ~5000` per stream.
- **Privacy:** `fp` is `substr(sha256(ip|ua|site_id), 0, 24)` — the forms stream never stores the raw IP; consent is mandatory (rejected 400 without it). Mail-delivered submissions carry the raw IP in COMMS `sender.ip` (§4.1).

Field table — see §4.3.

**Newsletter stream.** A `[gform]` that posts `newsletter` = `1|true|yes|on` with a valid `email` or `your_email` field also XADDs `{site_id}:newsletter:{environment}` `[ email, name, ts, iso, form_id, fp ]` (best-effort, after the forms-stream write succeeded).

### 1.4 PHP helpers / config

| Function | Signature | Evidence |
|---|---|---|
| `gtemplate_get_registration_config()` | → array `{ site_id, service, capabilities (axis words), metadata{environment,theme}, valkey{user,password_file} }` | `inc/bootstrap/gcore-init.php` |
| `gtemplate_get_site_id()` | → string; order: `GCORE_SITE_ID` env/`$_SERVER` (`^[a-z0-9_]+$`), registration `site_id`, site domain with `.` and `-` → `_` | `inc/helpers/init-helpers.php` |
| `gtemplate_detect_environment()` | → DTAP enum; order: gCore `gcore_site_active_environment()` (ValKey `active_environment`), registration `metadata.environment`, `WP_ENVIRONMENT_TYPE` map, else `production` | `inc/helpers/init-helpers.php` |
| `gtemplate_gnode_keybased()` | → keybased client exposing `getStorage()->xadd(...)` | `inc/rendering/helpers.php` |

### 1.5 Theme filter/action contract (for child themes)

Public hooks documented in `FILTER_REGISTRY.md` (prefix `gtemplate_*`):

- **Filters:** `gtemplate_face_count`, `gtemplate_rest_namespace`, `gtemplate_content_sources`, `gtemplate_template_variables`, `gtemplate_dynamic_css`, `gtemplate_js_config`
- **Actions:** `gtemplate_before_layout`, `gtemplate_after_layout`, `gtemplate_render_navigation`
- **Security-sensitive (environment gate / access control):**
  - `gtemplate_environment_gate_grant_access` — filter, default `false`, arg `string $environment`; return `true` to grant a visitor entry to a **gated non-prod environment** without a site-wide ViewKey cookie (`inc/environment-gate.php` `gtemplate_environment_gate_grant_access`).
  - `gtemplate_gate_exempt_paths` — filter, default `['/sw.js','/manifest.json','/manifest.webmanifest']`; request paths **exempted from the ViewKey gate** (served to all visitors, incl. unauthenticated) (`inc/environment-gate.php`).

Evidence: `FILTER_REGISTRY.md`.

### 1.6 Topology registration (→ gNode daemon)

The theme does not register the site: `geodineum register` does (identity, topology entity, placement, intent), and activating or switching themes changes nothing there. `wp <prefix> register` only prints a pointer to `sudo geodineum register`. Config keys the theme writes (all literal-brace `{site_id}`; `inc/registration.php` `sync_config_to_valkey`): `{site_id}:config:registration` (§4.4), `{site_id}:config:version:registration` (sha256 of version, site_id, service, capabilities, metadata) and `{site_id}:config:managers:{Manager}` (JSON of each manager YAML), all with TTL `registration.valkey_config_ttl` (default 86400 s). The `{site_id}:config:{category}` hashes (`ratelimit`, `cache`, `security`, `features`) are runtime config written through the `GNODE_CONFIG_*` Lua functions; schema at `inc/integrations/gnode/config.php`. `gNodeConfigLoader` also reads `{site_id}:constellation:site_config` and `{site_id}:constellation:generation`.

### 1.7 Full-page cache

Anonymous GET HTML is cached in ValKey through `FCALL GNODE_CACHE_SET` / `GNODE_CACHE_GET` (`inc/sync/full-page-cache.php`).

- **Key:** `{site_id}:cache:page:{md5(path + sorted query)}` (literal braces; `utm_source`, `utm_medium`, `utm_campaign`, `fbclid`, `gclid`, `ref` are left out of the key). TTL 3600 s.
- **Payload:** JSON `{ html, cached_at, url, hmac, headers }`. `hmac` is HMAC-SHA256 over html, `cached_at` and url with the per-site secret in the WP option `gtemplate_page_cache_hmac_secret`; a mismatch is not served. `headers` keeps only the render's `Content-Security-Policy` and `Strict-Transport-Security` lines, for gCore's early page cache (`gcore-mu/early-page-cache.php`), which serves the entry before WordPress loads.
- **Response headers:** `X-Cache: HIT|MISS`, `X-Cache-Age`.
- **Not cached:** non-GET, admin, logged-in users, preview, search, 404, query params `preview`, `customize_changeset_uuid`, `wp-preview`, `alpha`, cookies `wordpress_logged_in*`, `comment_author*`, `gcore_viewkey`, `gan_access`, `geodine_alpha_door`, `__Host-geodine_alpha`.
- **Off:** constant `GTEMPLATE_DISABLE_PAGE_CACHE` or `GTEMPLATE_FREE_TIER`.
- **Purge:** `save_post`, `customize_save_after`, the event `gtemplate_full_cache_clear_event`, and `geodineum cache clear <site_id>`.

The bundle cache (`inc/sync/bundle-cache.php`) also writes through `GNODE_CACHE_SET`; its entries are written with TTL 0, which gNode's `GNODE_CACHE_SET` turns into its 3600 s default.

### 1.8 Mail gate

Every form that mails passes `gtemplate_comms_mail_gate` (`forms.php`) before COMMS: text matching an injection probe (SQL/JNDI/script patterns) is dropped, then ValKey counters limit a visitor to 3 per hour and 10 per day (visitor = salted sha256 of the client address) and the site to 40 per hour, at `{site_id}:forms:rl:mail:{who}:h`, `{site_id}:forms:rl:mail:{who}:d`, `{site_id}:forms:rl:mail:site:h`. A dropped message returns success to the visitor. The limits are hardcoded; without ValKey only the probe check runs. A content filter (`gtemplate_spam_verdict`) additionally drops email-delivered submissions showing two of: random mixed-case body, subject or name, dotted-gmail sender; it also returns success.

### 1.9 CLI and configuration

- **Geodineum CLI** (`geodeploy.yaml`, `scripts/cli/`): `geodineum template contract`, `geodineum cache clear <site_id>`, `geodineum cache stats [site_id]`.
- **WP-CLI** `wp <theme_prefix>` (default `gtemplate`): `register` (pointer), `status`, `config`, `sync-config`, `runtime-get`, `runtime-set`, `runtime-list`, `viewkey`, `environment`, `aio-generate`, `aio-regenerate-all`, `aio-status`, `aio-show`, `aio-clear`, `aio-llms-preview` (`inc/cli/class-gtemplate-cli.php`, `inc/cli/commands/`).
- **Constants:** `GTEMPLATE_FREE_TIER`, `GTEMPLATE_DEBUG`, `GTEMPLATE_DISABLE_PAGE_CACHE`, `GTEMPLATE_FACE_COUNT`, `GTEMPLATE_TRUST_PROXY` (also env `GTEMPLATE_TRUST_PROXY=1`: trust `X-Forwarded-For` / `X-Real-IP` for the rate-limit and fingerprint identity).
- **Environment:** `GCORE_SITE_ID`, `VALKEY_HOST` (default `127.0.0.1`), `VALKEY_PORT` (default `47445`).
- **Config files, in order:** `ABSPATH/wp-config-geodineum.yaml`, `registration.local.yaml`, `registration.yaml` (`inc/gNodeConfigLoader.php` `getConfigLocations`).
- **Shortcodes:** `gbtn` / `geo_button`, `gform`, `gtemplate_template`, `gtemplate_face`, `gtemplate_bundle`, `gtemplate_htmx`, `gtemplate_lazy_face`, `gtemplate_ai`, `gtemplate_ai_summary`, `gtemplate_ai_chat`, `gtemplate_language_switcher`.
- **Environment gate:** non-production environments are gated; WP-logged-in users pass; a visitor holding the `gcore_viewkey` cookie (config `security.viewkey`, `viewkey_expiry`) passes.
- **Disk Tera fallback** (`templates/faces/`): `blog-list`, `contact-form`, `dashboard`, `gallery`, `home`, `single-post`.

---

## 2. CONSUMES / REQUIRES

| Need | Expected format | From component | Evidence |
|---|---|---|---|
| gNode-Client service | `getService('gnode_client')`: class method `queueCommsMessage(type, sender, content, metadata, priority, channels) → string\|false` (used when the method exists; it is not on `gNodeClientInterface`), `get`, `set`, `setex`, `fcall`; `getStorage() → StorageInterface` (the only interface method used) | gCore MU-plugin / gNode-Client | `forms.php` `gtemplate_queue_comms` |
| ValKey stream-key pattern | `{site_id}:gnode:comms:{environment}` with literal braces (hash-tag) | Geodineum-COMMS | `forms.php` `gtemplate_queue_comms` |
| COMMS message contract | Scalar `id,type,timestamp,site_id,environment,priority` + JSON `sender,content,metadata,dispatch` (see §4) | Geodineum-COMMS | `forms.php` `gtemplate_queue_comms`; `Geodineum-COMMS/CONTRACT.md` §4.1 |
| Registration config schema | YAML: `version, site_id, service{type,shape,update_mode}, capabilities{axis words}, metadata{environment,theme,type,domain}, valkey{user,password_file}, managers{}` | Operator provision | `registration.yaml`, `inc/gNodeConfigLoader.php` |
| WP environment mapping | `WP_ENVIRONMENT_TYPE`: development→testing, local→testing, staging→staging, acceptance→acceptance, production→production | WordPress | `inc/helpers/init-helpers.php` `gtemplate_detect_environment` |
| ValKey credentials | ValKey at `VALKEY_HOST`:`VALKEY_PORT` (defaults `127.0.0.1`:`47445`); ACL user from registration `valkey.user` + `valkey.password_file` | gCore managed | `inc/gNodeConfigLoader.php` `getValKeyCredentials` |
| gNode functions | `GNODE_CACHE_GET`, `GNODE_CACHE_SET` (page and bundle cache), `GNODE_CONFIG_*` (runtime config) | gNode | `inc/sync/full-page-cache.php`, `inc/sync/bundle-cache.php`, `inc/integrations/gnode/config.php` |
| gCore CommsManager | Service `CommsManager`: `initialize({site_id, node_id, use_gnode, gnode_client})`, `getRecentMessages(siteId, env, count)`, `getStats`, `getSiteSettings`, `saveSiteSettings`, `testChannel`, `getDaemonStatus` | gCore | `inc/integrations/managers/comms.php` |

Also consumes from gCore via service locator: `getService('gnode_client')`, `getService('CommsManager')`, `getService('TopologyManager')`, and, when present, `getService('SecurityManager')` (CSRF token generation in `gtemplate_generate_csrf_token`, page access checks in `inc/rest/resources/pages.php`), `gcore_site_active_environment()`. (cross_deps)

---

## 3. DELIVERY PATHS

Contact-form submission uses graceful degradation, no single point of failure:

All three paths sit behind the mail gate (§1.8); a gate drop returns success without delivery.

1. **PRIMARY** — `$gNodeClient->queueCommsMessage(type, sender, content, metadata, priority, channels)` → message id (`forms.php` `gtemplate_queue_comms`; skipped when the client lacks the method)
2. **FALLBACK** — direct ValKey: `gtemplate_gnode_keybased()->getStorage()->xadd(key, '*', fields)` → entry id (same function)
3. **FINAL FALLBACK** — WordPress `wp_mail()` to the admin email (contact form only, `gtemplate_rest_submit_contact_form`); `[gform]` `deliver=email` has no `wp_mail` path and answers 502 when neither XADD path succeeds.

Both XADD paths intend the identical message shape; no contract guarantees byte-identical output across the two.

---

## 4. WIRE FORMATS

### 4.1 COMMS stream message

**Stream:** `{site_id}:gnode:comms:{environment}` (literal braces).
**Source:** `forms.php` `gtemplate_queue_comms` (direct-XADD path). **Daemon consumes:** `Geodineum-COMMS/CONTRACT.md` §4.1.

| Field | Type | Required | Notes |
|---|---|---|---|
| `id` | UUID, scalar | recommended | |
| `type` | scalar: `contact` (email forms), `poll`, `feedback`, `signal` (record-only `[gform]`) | yes | COMMS stores any string |
| `timestamp` | ISO-8601, scalar | recommended | |
| `site_id` | string, scalar | optional | COMMS derives from stream key, not body |
| `environment` | DTAP, scalar | yes | **drives non-prod send gate**; top-level field is authoritative |
| `priority` | scalar string of int 1-5 | optional | 3 contact, 5 record-only |
| `sender` | JSON `{name, email, ip, user_agent}` | optional | `ip` is the raw client address (mail-delivered forms) |
| `content` | JSON `{subject, body, attachments}` | yes | `attachments` is `[]`; record-only `body` is the JSON of the submitted fields |
| `metadata` | JSON `{form_type, source_url, face_id, environment}` | optional | `metadata.environment` is informational only |
| `dispatch` | JSON `{channels:[...], status:'pending', attempts:0, last_attempt:null, next_retry:null}` | optional | `channels` = `['email']` for contact, `['record']` for polls, feedback, signals |

All non-scalar fields are `json_encode`'d strings on the wire.

### 4.2 REST contact submit

**`POST /wp-json/{namespace}/contact/submit`** (`forms.php` `gtemplate_rest_submit_contact_form`)

Request: `name`(text, req), `email`(email, req), `subject`(text, opt), `message`(textarea, req), `_form_load_time`(int), `_js_challenge`(string), `source_url`(url), `face_id`(int), honeypot fields.
Response — anti-spam/validation failures: JSON `{ success: false, error: string }` (honeypot hits get a decoy `{ success: true, message }`). Delivery outcomes bypass the JSON shape: success echoes a `text/html` fragment (`<div class="form-success">…`) and exits; total delivery failure echoes `<div class="form-error">…` with status 500. A content-filter drop returns JSON `{ success: true, message }`.

Anti-spam: honeypot fields (`website_url`, `phone_number_2`, `company_fax`), form timing > 3s, JS challenge prefix `gcore_`, content filter and mail gate (§1.8). The same honeypot, timing and JS checks apply to `[gform]`.

### 4.3 Forms capture stream entry (`[gform]`)

**Stream:** `{site_id}:forms:{form_id}` (literal braces). **Source:** `forms.php` `gtemplate_rest_submit_form`.

| Field | Type | Notes |
|---|---|---|
| `form_id` | string `[a-z0-9_-]` | sanitized; `default` when `[gform]` has no `id` |
| `ts` | unix epoch, string | server time at capture |
| `iso` | ISO-8601 | `current_time('c')` |
| `fp` | 24-hex string | `substr(sha256(ip\|ua\|site_id), 0, 24)` — the raw IP is not stored here |
| `uri` | URL | source page (`source_url` param or referer) |
| `ua` | string | user agent, truncated to 200 chars |
| `consent` | `"1"` | consent is mandatory; submissions without it are rejected 400 |
| `fields` | JSON object | visitor-supplied fields only — control/honeypot fields stripped (`form_id`, `_gform_id`, `_form_load_time`, `_js_challenge`, `_gf_nonce`, `consent`, `_consent`, `source_url`, `deliver`, `_deliver`, honeypots) |

Request extras: `form_id` or `_gform_id` (missing → 400), `consent` or `_consent`, `deliver` or `_deliver` = `email` (opt-in COMMS email; needs a valid `email` or `your_email` field and a message of at least 10 characters), `newsletter`.

Consumers must tolerate producer-side `XTRIM ~5000` retention and the rate-limit companion key `{site_id}:forms:rl:{fp}` (INCR, 3600s TTL, max 20/h).

### 4.4 Registration config key

**Key:** `{site_id}:config:registration` (ValKey `GET`/`SETEX`, TTL `registration.valkey_config_ttl`, default 86400 s). **Content:** the JSON-encoded registration config — `version, site_id, service, capabilities (axis words), metadata, valkey, managers`, and `_source_mtime` (the file time of `wp-config-geodineum.yaml` it was read from; a copy whose time differs from the file's is not used, so an edit to the file takes effect on the next request). **Source:** `inc/registration.php`.

### 4.5 Filter registry

`FILTER_REGISTRY.md` — public hooks per §1.5.

---

## 5. PUBLIC TYPES

- `gNodeClientInterface` (`gCore\gNode`) — `getStorage()` (`queueCommsMessage()` is a `gNodeClient` class method, not an interface method)
- `WP_REST_Request`, `WP_REST_Response` — WordPress REST framework
- `StorageInterface` — `xadd`, `incr`, `expire`, `xtrim` abstraction used for streams and counters
- Registration config array: `{version, site_id, service{type,shape,update_mode}, capabilities{axis words}, metadata{type,theme,environment,domain}, valkey{user,password_file}, managers{}}`
- COMMS message entry (post-XADD): `{id, type, timestamp, site_id, environment, priority, sender, content, metadata, dispatch}`
- Full-page cache entry: `{html, cached_at, url, hmac, headers}` (§1.7)

---

## 6. EXAMPLE — direct ValKey XADD path

```php
// forms.php gtemplate_queue_comms, direct XADD path (shape)
$site_id     = gtemplate_get_site_id();
$environment = gtemplate_detect_environment();        // DTAP enum
$key         = "{{$site_id}}:gnode:comms:{$environment}"; // literal braces

$entryId = gtemplate_gnode_keybased()->getStorage()->xadd($key, '*', [
    'id'          => wp_generate_uuid4(),
    'type'        => 'contact',
    'timestamp'   => current_time('c'),
    'site_id'     => $site_id,
    'environment' => $environment,                     // top-level: drives gate
    'priority'    => '3',
    'sender'      => json_encode(['name' => $name, 'email' => $email]),
    'content'     => json_encode(['subject' => $subject, 'body' => $message]),
    'metadata'    => json_encode(['form_type' => 'contact', 'environment' => $environment]),
    'dispatch'    => json_encode(['channels' => ['email'], 'status' => 'pending', 'attempts' => 0, 'last_attempt' => null, 'next_retry' => null]),
]);
```

---

## 7. ADHERENCE

Known observations and cross-component status involving gTemplate.

**Wire adherence (verified ADHERES):** The direct-XADD path (`gtemplate_queue_comms`) builds the brace-literal `{site_id}:gnode:comms:{environment}` key with top-level scalar fields plus `json_encode`'d `sender/content/metadata/dispatch`, matching Geodineum-COMMS `parse_message` (`src/consumer/stream_reader.rs`). The non-prod-gating field — **top-level scalar `environment`, not nested `metadata.environment`** — is stamped by gTemplate and read directly by the consumer. The environment always comes from `gtemplate_detect_environment()` (default `production`); it is never defaulted to `staging`.

**Internal observations (within gTemplate):**

1. **Double-stamped environment.** `gtemplate_queue_comms` stamps both `environment` and `metadata.environment`. Per `Geodineum-COMMS/CONTRACT.md` §3, only top-level `environment` drives the daemon's non-prod send gate; `metadata.environment` is informational. Harmless but redundant.
2. **Dual-path drift risk.** `gtemplate_queue_comms` builds the message once through the gNode-Client and once by direct XADD; no test guarantees identical messages. Drift if one path is updated without the other.
3. **Registration-lookup trust.** `inc/registration.php` trusts that `{site_id}:config:registration` was written with literal braces; no validation that the key exists or matches format.
4. **CommsManager non-prod flag.** `inc/integrations/managers/comms.php` initializes with a `use_gnode` boolean but does not expose the daemon's `--allow-nonprod-send` flag, blocking non-prod real sends even when the daemon permits them.
5. **gNodeClient multi-assignment.** `inc/bootstrap/gcore-init.php` assigns the one `gnode_client` service to the client, keybased-client and storage globals, assuming a single interface without runtime type validation.
6. **Inconsistent status.** The contact success path echoes HTML and exits with implicit 200; the error path uses `status_header(500)`.
7. **Fixed limits.** The mail gate (3/h, 10/day per visitor, 40/h per site) and the `[gform]` limit (20/h per fingerprint) are hardcoded; the REST routes have no per-endpoint tunables.
8. **CSRF token is verified on form routes.** `GET /csrf-token` issues a fresh token (`wp_create_nonce('gcore_form_submit')`, `Cache-Control: private, no-store, max-age=0`), and both `POST /contact/submit` and `POST /form/submit` verify it (`X-CSRF-Token` header or `_csrf_token` param, returning `403` `invalid_csrf` when missing or invalid). Both `contact-form.js` and `[gform]` fetch the token at send time so cached pages stay working.

**Limitations relevant to consumers:**
- Direct-XADD fallback bypasses gNode-Client batching/retries; a failed XADD is logged but lost (no retry queue).
- `[gform]` capture has no fallback path: if ValKey storage is unreachable the submission is rejected 500 — nothing is queued or mailed. Record-only COMMS delivery after capture is best-effort.
- `[gform]` rate-limit enforcement is best-effort: a ValKey error during INCR is swallowed and the submission proceeds. The mail gate is likewise best-effort without ValKey.
- Free-tier mode (`GTEMPLATE_FREE_TIER` constant) silently disables all gNode comms with no operator warning on submit.
- gNode-Client is assumed but not validated at runtime; `queueCommsMessage` is used only when the method exists.
- Stream retention for `{site_id}:gnode:comms:{environment}` relies on daemon cleanup, not ValKey TTL or gTemplate-side controls.
- gNodeConfigLoader validates every APCu hit against the ValKey constellation generation counter (`isGenerationFresh`), which `geodineum env set`, `geodineum config set` and every web-tier deploy bump; only when ValKey is unreachable does it trust APCu until the 300 s TTL.
