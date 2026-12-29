# Alpha changelog

This changelog records user-visible changes in Alpha-channel builds. Alpha
entries are build-specific because the Alpha channel may publish several
immutable builds on the same Sagnis version train.

## Unreleased

Changes intended for the next Alpha build belong here until that build is
published. Move them into a dated build section before release.

### Fixed

- Fresh SQLite installs (including WordPress Playground) now load the network
  schema and population dependencies explicitly, preserving the administrator
  role option and capabilities under the padded site-1 table prefix.
- Multisite constants restore reliably from persisted configuration and the
  database network marker across workers and restarts without test- or
  launcher-injected Multisite constants.

## 1.0.0-build.20261228121011 — 2026-12-28

### Added

- One-site Multisite foundation for fresh installs.
- Padded site-table layouts, scoped plugin activation policy, mixed-address
  routing, canonical URLs, redirects, and cookie isolation.

### Changed

- Hardened database setup and early bootstrap behavior.
- Native MySQL/MariaDB activates the Multisite foundation during setup.
- Playground/SQLite activates the foundation after schema creation.

### Maintained

- Ed25519-signed native updates with manual ZIP and SHA-256 fallback.
- Exact-channel update subscriptions, rollback protections, and opt-in
  (off-by-default) Sagnis automatic updates.

## 1.0.0-build.20261225121135 — 2026-12-25

### Changed

- Alpha 5 default hardening disabled Post via Email, Update Services, new
  comments, pingbacks, trackbacks, Quick Draft, and random-content redirects
  by default.
- Added the Sodium backend Site Health check.

## 1.0.0-build.20261223233242 — 2026-12-23

### Added

- Signed release manifests and channel pointers.
- Verified native update, rollback, offline verification, and
  `sodium_compat` fallback support.

## 1.0.0-build.20261223202905 — 2026-12-23

### Added

- First published Alpha package with manual verified ZIP and SHA-256 updates.

### Note

- This historical build predates signed native updates for installed clients.
  Its manifest was backfilled only so newer signed clients can verify and
  roll back to the immutable artifact.
