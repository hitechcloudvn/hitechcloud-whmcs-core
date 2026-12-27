# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.1] - 2026-12-27

### Fixed
- `DomainRegistrar::isLocked()` now reads `registrar_lock`, the key the User API actually returns from `GET /domain/@id/reglock` (`{"success": true, "registrar_lock": ...}`). Before, only `reglock`/`lock`/`locked`/`status` were read, so the lock state came back unknown (`GetRegistrarLock` returned an empty value). Older shapes are still accepted; empty or unrecognised values give "unknown" instead of "unlocked".

## [0.1.0] - 2026-12-27

### Added
- First release: HiTechCloud Reseller core for WHMCS.
- Addon `modules/addons/hitechcloud`: environment (production / OTE), encrypted API token or password + 2FA login, product and price import with markup, daily sync of status, next due date and prices, module log with masked secrets.
