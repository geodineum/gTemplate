# Changelog

All notable changes to this project are documented here. The format follows Keep a Changelog.

## [2.0.0] - 2026-10-17

### Breaking: the one topology

- A site declares itself by name (shape and axis words) on the one topology.
- Registration docs and the contract twin drop the numeric-dimension wording.

### Changed since 2.0.0

- Form mail passes a gate: injection probes are dropped; 3 per hour and 10 per day per visitor, 40 per hour per site; a content filter drops random-text submissions.
- `[gform]` submissions route through COMMS: email forms as `contact`, polls, feedback and other forms as record-only `poll`, `feedback`, `signal`; a `newsletter` flag mirrors the address to `{site_id}:newsletter:{environment}`.
- The environment comes from gCore's active environment first, then the registration file and `WP_ENVIRONMENT_TYPE`, defaulting to `production`.
- The full-page cache payload is HMAC-bound and keeps the render's CSP and HSTS headers for gCore's early cache; new `geodineum cache clear` and `geodineum cache stats`.
- New filter `gtemplate_csp_worker_src`; the registration config in ValKey is ignored when older than `wp-config-geodineum.yaml`.
