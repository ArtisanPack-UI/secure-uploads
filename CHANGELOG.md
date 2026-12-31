# ArtisanPack UI — Secure Uploads Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.2] - 2026-12-31

### Upgrading

If malware scanning is enabled, signed URLs now refuse every file that hasn't been scanned, including files from before scanning was switched on and files whose scan failed. Run `php artisan security:scan-quarantine --limit=1000` right after upgrading, and again until no file is `pending` or `error`. Sites that don't scan aren't affected, except that infected and quarantined files are refused there too.

If scanning was enabled with the `null` driver, files were marked `clean` without being scanned. They can't be told apart from scanned ones, so set `scan_status` back to `pending` for files from that time, and scan them again with a real scanner.

With VirusTotal, 1.0.1 could also mark a file `clean` before any engine had analyzed it. These can't be told apart either. Set `scan_status` back to `pending` for the files you scanned with VirusTotal, and scan them again. Signed URLs refuse them until then, and the scan counts against your VirusTotal quota.

### Security

- Signed URLs no longer serve files that are infected (451), or that are quarantined, waiting for a scan or couldn't be scanned (423).
- `store()` and `attachSecureFile()` now refuse a file when the scanner is down or fails and `failOnScanError` is on, as documented. They used to store and serve it. A file is now scanned before it is written to the disk.
- `validate.upload` now checks files in fields that are nested more than one level deep.
- `validate.upload` and `scan.upload` now check every file when two field names have the same path, such as `files[a.b]` and `files[a][b]`.
- With scanning enabled but no scanner chosen, files are no longer marked `clean`, `scan.upload` no longer marks the request as passed, and `security:scan-quarantine` stops with an error.
- ClamAV: a find is no longer recorded as an error when `clamscan` also prints a warning, or as clean when the path contains `: OK`.
- VirusTotal: a file that no engine has analyzed yet is `pending` instead of `clean`, and results cached by earlier versions are no longer used.
- `scan.upload` no longer treats an unfinished scan as passed.
- Served files have `X-Content-Type-Options: nosniff`.

### Fixed

- ClamAV: when the daemon can't open a file, for example because it runs as another user, it is sent the contents instead. Files over the daemon's `StreamMaxLength` still can't be scanned this way.
- `security:cleanup-files` no longer deletes files that are attached to a record. Pass `--include-attached` for that. Infected and quarantined files are kept unless you pass `--only-infected`.
- `security:scan-quarantine` scans new files before it retries failed ones, can scan files on cloud disks, and carries on when a scanner throws.
- VirusTotal: errors and unfinished scans are no longer cached for a day, and `timeout` and `detectionThreshold` from the config are used.
- The docs described options and steps that don't exist: `--older-than`, `--disk`, `--driver`, a per-call `async` option, and moving files in and out of quarantine during async scans.

## [1.0.1] - 2026-06-14

### Changed

- Widened `illuminate/support` constraint to `^10.0|^11.0|^12.0|^13.0` to support Laravel 13. ([#14](https://github.com/ArtisanPack-UI/secure-uploads/issues/14))
- Widened `symfony/mime` constraint to `^6.0|^7.0|^8.0`. Laravel 13 requires `symfony/mime ^8.1`; this was the hard blocker. ([#14](https://github.com/ArtisanPack-UI/secure-uploads/issues/14))
- Replaced the single CI test job with a Laravel × PHP matrix (L10/11/12/13 × PHP 8.2/8.3/8.4, excluding L13 + PHP 8.2) so every supported framework version is continuously exercised. ([#14](https://github.com/ArtisanPack-UI/secure-uploads/issues/14))

## [1.0.0] - 2026-05-18

### Added

- Initial release of the standalone Secure Uploads package, extracted from `artisanpack-ui/security` 1.x as part of the Security 2.0 package split.
- `FileValidationService` (451 lines) covering MIME sniffing against actual file content, magic-byte verification, extension allowlists / blocklists, per-type + absolute size limits, double-extension trick detection, null-byte trick detection, EXIF stripping for images, and a `withMediaLibraryDefaults()` preset.
- `SafeFilename` and `SecureFile` validation rules, both drop-in for Form Requests.
- Pluggable malware scanning via the `MalwareScannerInterface`:
    - `ClamAvScanner` — Unix-socket-first with binary fallback, configurable socket path / binary path / timeout
    - `VirusTotalScanner` — full API integration plus by-hash short-circuit (`scanByHash`) to skip re-uploading known files
    - `NullScanner` — no-op for dev and CI
- `SecureFileStorageService` (344 lines) — `store`, `retrieve`, `delete`, `generateSecureUrl`, `exists`, `getContents`, `getModel`, `getPendingScanFiles`, `quarantine`.
- `SecureFileController` with bundled routes (`/secure-file/{identifier}` and `/secure-file/{identifier}/download`) protected by Laravel's `signed` middleware.
- `HasSecureFiles` Eloquent concern — `secureFiles()` morphMany, `attachSecureFile`, `attachSecureFiles`, `detachSecureFile`, `detachAllSecureFiles`, `secureFilesOfType`, `secureImages`, `secureDocuments`, `primarySecureFile`, `hasSecureFiles`, `secureFilesTotalSize`.
- `SecureUploadedFile` Eloquent model + `create_secure_files_table` migration.
- `FileUploadRateLimiter` service wrapping Laravel's `RateLimiter`.
- Middleware aliases — `validate.upload`, `scan.upload`.
- Events — `FileUploaded`, `FileUploadRejected`, `FileServed`, `MalwareDetected` (subscribed to by `artisanpack-ui/security-analytics` for audit trail).
- Artisan commands — `security:cleanup-files` (purge expired / old files), `security:scan-quarantine` (process the quarantine queue).
- Value objects — `RequestContext`, `ScanResult`, `StoredFile`, `ValidationResult` for typed pipeline returns.
- Quarantine workflow: when `malwareScanning.async = true`, uploads are quarantined until `security:scan-quarantine` runs.
- Configurable scanner driver via `SECURE_UPLOADS_MALWARE_DRIVER` env var (`null` / `clamav` / `virustotal`).

### Changed

- (none — initial release)

### Removed

- This package contains the file upload security content previously bundled in `artisanpack-ui/security` 1.x. See the [`artisanpack-ui/security` UPGRADE guide](https://github.com/ArtisanPack-UI/security/blob/main/UPGRADE.md) for migration instructions from 1.x. The 1.x `SecureFile` and `PasswordPolicy` rules split — `SecureFile` lives here, `PasswordPolicy` moved to `artisanpack-ui/security-auth`.
