# gTemplate :: CONTRACT primer (SCN)

> one-line: SCN primer — TRUTH = code on disk, this file is a point-in-time compression. Companion: CONTRACT.md (authoritative).

## ::ROLE

WordPress parent theme = web-tier producer in the Geodineum ecosystem. gNode = Sun · ValKey = backend. Stateless/state-aware via `{site_id}`-prefixed ValKey keys + COMMS streams. Sole theme-level producer of form COMMS messages AND of `[gform]` capture streams `{site_id}:forms:*`. Wired into gCore via MU-plugin service locator.

## ::ANCHOR

- COMMS stream key: `{site_id}:gnode:comms:{environment}` (literal braces = hash-tag) · `forms.php` `gtemplate_queue_comms`
- Forms capture key: `{site_id}:forms:{form_id}` (literal braces; `form_id` sanitized `[a-z0-9_-]`, required) · `forms.php` `gtemplate_rest_submit_form`
- Newsletter stream: `{site_id}:newsletter:{environment}` `[email,name,ts,iso,form_id,fp]` when `newsletter`=1|true|yes|on + valid `email|your_email`
- Config keys: `{site_id}:config:registration` (GET/SETEX JSON, TTL `registration.valkey_config_ttl` default 86400; `_source_mtime` = the YAML's file time, a copy with another time is not used) · `{site_id}:config:version:registration` (sha256) · `{site_id}:config:managers:{Manager}` (JSON) · `inc/registration.php`
- Page cache key: `{site_id}:cache:page:{md5(path+sorted query)}` TTL 3600, payload `{html,cached_at,url,hmac,headers}` HMAC-SHA256 (WP option `gtemplate_page_cache_hmac_secret`), `headers` = only CSP + HSTS · `FCALL GNODE_CACHE_GET|GNODE_CACHE_SET` · `inc/sync/full-page-cache.php`; served early by gCore `early-page-cache.php`
- REST (35 routes; PRIMARY form surface): `POST /wp-json/{namespace}/contact/submit` | `GET .../csrf-token` | `POST .../form/submit` ([gform]; 400 missing id/timing/JS/consent/no fields/bad deliver input · 429 rate · 500 not stored · 502 deliver=email not queued)
- REST public frontend: `POST /ai/chat` public (per-IP RL in handler) | `POST /ai/generate` cap(`edit_posts`) | `POST /render` · `GET /render-all` · `GET /page/{id}` · `GET /post/{id}` · `GET /bundle/post/{id}` · `GET /template/{name}` public | `/cookie-consent` + `/language` GET public / POST nonce(`gtemplate_rest_verify_nonce`)
- REST other: public `GET /face/{id}`, `/manifest`, `/versions`, `/llm-context[/{id}]`, `/bundle/version`; `POST /analytics/hit|click` public · `GET /face-configs`, `/face-config/{id}` = `manage_options` or header `X-Gnode-Shared-Secret` · `POST /versions/{group}`, `GET|POST /config*`, `POST /config/seed`, `/cache/*`, `/bundle/invalidate`, `/resources/*` = `manage_options` · `POST /llm-context/{id}/regenerate` = `edit_posts` · `POST /email-to-post` HMAC webhook + `GET /email-to-post/status` (`manage_options`), literal ns `gtemplate/v1`
- COMMS XADD fields: `id,type,timestamp,site_id,environment,priority,sender,content,metadata,dispatch` (scalar + json_encode'd; priority = string) · type `contact` (channel `email`, prio 3) | `poll|feedback|signal` (channel `record`, prio 5)
- Forms XADD fields: `form_id,ts,iso,fp,uri,ua,consent,fields(JSON)`
- PRIMARY send: `$gNodeClient->queueCommsMessage(type,sender,content,metadata,priority,channels)→string|false` (when method exists; NOT on `gNodeClientInterface`)
- FALLBACK send: `gtemplate_gnode_keybased()->getStorage()->xadd(key,'*',fields)→entryId`
- FINAL send: `wp_mail()` (contact form only)
- Mail gate `gtemplate_comms_mail_gate`: injection-probe drop · 3/h + 10/day per visitor (salted hash) · 40/h per site · keys `{site_id}:forms:rl:mail:{who}:h|:d`, `:mail:site:h` · drop = success · `gtemplate_spam_verdict` (2 signals) also silent success
- Helpers: `gtemplate_get_site_id()` (GCORE_SITE_ID → registration → domain) · `gtemplate_detect_environment()` (gCore `gcore_site_active_environment()` → registration `metadata.environment` → `WP_ENVIRONMENT_TYPE` map → `production`) · `gtemplate_get_registration_config()` · `gtemplate_gnode_keybased()`
- Filter contract: `FILTER_REGISTRY.md` (prefix `gtemplate_*`)
- ValKey: `VALKEY_HOST` (127.0.0.1) : `VALKEY_PORT` (47445), creds from `valkey.user`+`valkey.password_file` · `gNodeConfigLoader.php`
- CLI: `geodineum template contract` · `geodineum cache clear <site_id>` · `geodineum cache stats [site_id]` · `wp <prefix>` register(pointer)|status|config|sync-config|runtime-get|runtime-set|runtime-list|viewkey|environment|aio-*
- Constants: `GTEMPLATE_FREE_TIER` `GTEMPLATE_DEBUG` `GTEMPLATE_DISABLE_PAGE_CACHE` `GTEMPLATE_FACE_COUNT` `GTEMPLATE_TRUST_PROXY` (+env) · env `GCORE_SITE_ID`

## ::ARCHITECTURE

PHP parent theme (73 files under `inc/`; `functions.php` = 23-line thin loader). 9-phase autoload bootstrap (`inc/bootstrap/autoload.php`): 1 constants · 2 Composer · 3 config loader · 4 environment gate · 5 helpers · 6 gCore init · 7 rendering · 8 assets · 9 integrations/REST/CLI.
Design: **graceful degradation** gNode→ValKey→wp_mail (contact path; no single point of failure — [gform] capture is ValKey-only, fails 500). **Environment-gated** non-prod comms via top-level scalar `environment` field. **Filter-hook public contract** (`FILTER_REGISTRY.md`) for child-theme parameterization. **Per-site isolation** via `{site_id}` key prefix. gNodeConfigLoader = 4-tier config cache: in-mem → APCu+constellation-generation-check → ValKey → YAML (search: `ABSPATH/wp-config-geodineum.yaml`, `registration.local.yaml`, `registration.yaml`). 3-tier face rendering bundle→gNode-Tera→PHP; parent-shipped disk-fallback Tera templates in `templates/faces/` (blog-list, contact-form, dashboard, gallery, home, single-post). Full-page cache + bundle cache via `GNODE_CACHE_*` (bundle written TTL 0 → gNode default 3600 s). Shortcodes: `gbtn|geo_button`, `gform`, `gtemplate_template|face|bundle|htmx|lazy_face|ai|ai_summary|ai_chat|language_switcher`. Env gate: non-prod gated; logged-in WP users and `gcore_viewkey` holders pass. Structured errors via `gtemplate_track_error()` → gCore ErrorManager | `error_log()` fallback.

## ::IO

INPUTS:
- ← Operator: `registration.yaml` | `wp-config-geodineum.yaml` → site_id, environment, valkey creds, service reg · `inc/gNodeConfigLoader.php`
- ← ValKey GET `{site_id}:config:registration` (JSON config) · `registration.php`; `{site_id}:constellation:site_config|generation`
- ← gCore MU-plugin services: `gnode_client`, `CommsManager`, `TopologyManager`, optional `SecurityManager`; `gcore_site_active_environment()`
- ← WordPress: `WP_REST_Request`, options, posts/pages, nonces, `wp_mail()`, `wp_generate_uuid4()`, `WP_ENVIRONMENT_TYPE`
- ← HTTP: `POST .../contact/submit` | `POST .../form/submit` ([gform]: `form_id, consent, _form_load_time, _js_challenge, deliver?, newsletter?, ...fields`)

OUTPUTS:
- → Geodineum-COMMS: `XADD {site_id}:gnode:comms:{environment} *` top-level scalar `id/type/timestamp/site_id/environment/priority` + json_encode'd `sender/content/metadata/dispatch` · `sender.ip` = raw client address for mail-delivered forms
- → Dashboard/consumers: `XADD {site_id}:forms:{form_id} *` `[form_id, ts, iso, fp, uri, ua, consent, fields(JSON)]` + `XTRIM ~5000` — audience-data surface; `fp` hashed, forms stream never stores raw IP
- → Mailing list: `XADD {site_id}:newsletter:{environment} *`
- → gNode daemon: registration is `geodineum register`, NOT the theme (no activation/switch hooks; `wp <prefix> register` prints a pointer) · config keys written via `SETEX`/`SET` (see ::ANCHOR); `{site_id}:config:{category}` hashes via `GNODE_CONFIG_*` Lua · schema `config.php`
- → HTTP: [gform]+validation = JSON `{success:bool, message?|error?}` · contact delivery outcome = `text/html` fragment + exit (200 success, 500 error)
- → Child themes: filter/action hooks

## ::CONTRACT

PROVIDES:
- REST contact-submit + csrf-token + form-submit endpoints (namespace via `gtemplate_rest_namespace`, default `gtemplate/v1`) + 32 further routes (::ANCHOR)
- COMMS stream messages on `{site_id}:gnode:comms:{environment}` (field shape per CONTRACT.md §4.1)
- Forms capture stream `{site_id}:forms:{form_id}` (field shape per CONTRACT.md §4.3): `fp` = `substr(sha256(ip|ua|site_id),0,24)` hashed fingerprint | consent mandatory (400 without) | rate-limit key `{site_id}:forms:rl:{fp}` INCR+3600s TTL, max 20/h (429) | retention `XTRIM ~5000`
- Full-page cache + mail gate (CONTRACT.md §1.7, §1.8)
- PHP helpers: `gtemplate_get_site_id/detect_environment/get_registration_config/gnode_keybased`
- Child-theme hooks (`FILTER_REGISTRY.md`): filters `gtemplate_face_count|rest_namespace|content_sources|template_variables|dynamic_css|js_config` · actions `gtemplate_before_layout|after_layout|render_navigation`
- SECURITY filters (env gate / access control): `gtemplate_environment_gate_grant_access` (default `false`, arg `$environment`) grants entry to gated non-prod env w/o ViewKey cookie | `gtemplate_gate_exempt_paths` (default `[/sw.js,/manifest.json,/manifest.webmanifest]`) exempts paths from ViewKey gate, served to all incl. unauth
- 3-tier rendering dispatch: bundle → gNode Tera → PHP fallback

CONSUMES:
- gCore `gnode_client` service: class method `queueCommsMessage(...)→string|false` (used if present; not on `gNodeClientInterface`), `get/set/setex/fcall`, `getStorage()→StorageInterface` (only interface method used)
- gNode functions `GNODE_CACHE_GET`, `GNODE_CACHE_SET`, `GNODE_CONFIG_*`
- gCore `CommsManager`: `initialize({site_id, node_id, use_gnode, gnode_client})`, `getRecentMessages`, `getStats`, `getSiteSettings`, `saveSiteSettings`, `testChannel`, `getDaemonStatus` · `comms.php`
- Geodineum-COMMS wire contract: brace-literal key + scalar/JSON field split (`Geodineum-COMMS/CONTRACT.md` §4.1)
- Operator registration config (YAML: service shape + capabilities as axis words)
- WP env map (fallback after gCore + registration): development→testing · local→testing · staging→staging · acceptance→acceptance · production→production
- ValKey ACL @ `VALKEY_HOST:VALKEY_PORT`

## ::USECASES

- Contact-form submit + multi-layer anti-spam (honeypot/timing>3s/JS-challenge `gcore_`/content filter/mail gate) → COMMS daemon (email/Telegram/SMS)
- `[gform]` generic data capture → per-form stream `{site}:forms:<id>` (dashboard audience mining); `deliver=email` adds COMMS email, polls/feedback/signals add record-only COMMS; shortcode POSTs to `/form/submit` via `rest_url()` — endpoint NOT hardcoded
- CSRF token refresh for cached/static pages (token not verified by the form routes)
- 3-tier face rendering (bundle cache → gNode Tera → PHP; disk Tera fallback `templates/faces/`)
- Anonymous full-page cache (HMAC-bound, early-served by gCore)
- site declared on the one topology via TopologyManager
- Non-prod visibility gating via ViewKey splash (environment-aware)
- Config distribution across constellation via `{site_id}:config:*`
- Parent-theme public contract for child themes (filter hooks)

## ::LIMITATIONS

- Direct-XADD fallback bypasses gNode-Client batching/retry; failed XADD = logged + LOST (no retry queue)
- [gform] capture has NO fallback: ValKey unreachable → 500, nothing queued/mailed; record-only COMMS delivery is best-effort
- [gform] rate-limit best-effort: INCR error swallowed, submission proceeds; mail gate runs probe-check only without ValKey
- dual-path XADD (gNode-Client | direct) has no contract guaranteeing identical output → drift risk
- env double-stamped (`environment` + `metadata.environment`); only top-level drives gate, nested informational
- contact success/failure = HTML fragment + exit (implicit 200 / `status_header(500)`), not JSON
- `queueCommsMessage` used only if the method exists; client not runtime-validated
- `GTEMPLATE_FREE_TIER` silently disables all gNode comms, no operator warning on submit
- CSRF token (`GET /csrf-token`, WP nonce) is issued but NOT verified by contact/form submit
- limits hardcoded: mail gate 3/h + 10/day visitor, 40/h site; [gform] 20/h; no per-endpoint tunables
- registration lookup trusts brace-literal key exists/matches, no validation
- APCu hit validated against ValKey constellation generation (bumped by env set / config set / web-tier deploy); ValKey unreachable → trusts APCu until 300 s TTL
- comms stream retention = daemon cleanup policy only (no ValKey TTL / theme-side control); forms streams = producer XTRIM ~5000 only
- CommsManager init exposes `use_gnode` bool but NOT daemon `--allow-nonprod-send` flag → blocks non-prod real sends even when daemon permits
- gNodeClient dual-assigned as client/keybased/storage globals; single interface assumed, no runtime type validation · `gcore-init.php`

## ::GRAPH

- DEPENDS_ON: gCore MU-plugin (gnode_client, CommsManager, TopologyManager, optional SecurityManager) · ValKey · WordPress core · Operator registration config
- PROVIDES_TO: Geodineum-COMMS (XADD producer) · dashboard/analytics (forms capture streams `{site}:forms:*`) · gNode daemon (topology reg + config keys) · child themes (filter hooks) · HTTP clients (REST)
- ADHERES_TO: COMMS message contract of Geodineum-COMMS (§4.1; `parse_message` in `stream_reader.rs`) — field-by-field match incl. top-level scalar `environment` gate field
- ISOLATED_FROM: child themes e.g. gCube (sibling producers, independent; no direct gTemplate↔sibling calls — only shared COMMS+gNode contracts)

## ::LATENT

- "brace-literal `{site_id}:gnode:comms:{environment}` hash-tag stream key"
- "per-form capture stream `{site_id}:forms:{form_id}` — form_id sanitized, fields JSON, fp hashed never raw IP"
- "top-level scalar `environment` drives non-prod send gate, NOT `metadata.environment`"
- "graceful degradation: queueCommsMessage → direct XADD → wp_mail (contact only; gform = ValKey or 500)"
- "environment from gtemplate_detect_environment(), never defaulted to staging"
- "mail gate: probe drop, 3/h + 10/day per visitor, 40/h per site"
- "gCore MU-plugin service locator: gnode_client / CommsManager / TopologyManager"
- "9-phase autoload bootstrap, 4-tier config cache (mem/APCu/ValKey/YAML)"
- "site declared on the one topology by name (daemon encodes)"
- "FILTER_REGISTRY.md gtemplate_* child-theme public hook contract"
- "[gform] consent mandatory + 20/h/fingerprint rate limit + XTRIM ~5000 retention"
- "full-page cache {site_id}:cache:page:{md5}, HMAC payload, CSP+HSTS kept"
- "disk-fallback Tera templates live in templates/faces/"
