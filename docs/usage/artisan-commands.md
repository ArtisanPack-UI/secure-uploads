---
title: Artisan Commands
---

# Artisan Commands

Two maintenance commands. Only `security:scan-quarantine` is meant for the scheduler: `security:cleanup-files` asks for confirmation, so it deletes nothing when it runs unattended.

## `security:cleanup-files`

Removes old uploaded files that aren't attached to a record from disk and database.

```bash
php artisan security:cleanup-files
php artisan security:cleanup-files --days=30
php artisan security:cleanup-files --dry-run
```

| Option | Default | Notes |
|---|---|---|
| `--days={n}` | 30 | Delete files older than this many days |
| `--dry-run` | false | Print what would be deleted without deleting |
| `--include-attached` | false | Also delete files that are attached to a record |
| `--only-infected` | false | Delete only infected files, attached or not |

Infected and quarantined files are kept unless you pass `--only-infected`, which deletes the infected ones.

> **Warning:** "Attached" means attached through `HasSecureFiles`. If you call `store()` yourself and keep the identifier in your own column, the command can't tell that the file is in use and will delete it. Run it with `--dry-run` first.

Deletion fires no events — pair with your own pruning audit if you need a trail.

## `security:scan-quarantine`

Scans files that are waiting for a scan, and retries the ones that couldn't be scanned. It stops with an error when no real scanner is configured.

```bash
php artisan security:scan-quarantine
php artisan security:scan-quarantine --limit=200
```

| Option | Default | Notes |
|---|---|---|
| `--limit={n}` | 100 | Maximum files to process per run |
| `--delete-infected` | false | Delete infected files straight away |

For each pending file:

1. Runs the configured scanner.
2. On clean: sets `scan_status = clean`, and signed URLs start to work. A file that was put in quarantine with `quarantine()` stays refused until someone removes its `quarantined_at` marker.
3. On infected: sets `scan_status = infected`, fires `MalwareDetected`. Signed URLs stay refused.
4. On no answer yet: keeps `scan_status = pending`. A later run asks again.
5. On scanner error: sets `scan_status = error`. A later run retries.

Schedule frequently in async mode:

```php
$schedule->command('security:scan-quarantine')->everyFiveMinutes();
```

The frequency should match how quickly your users expect their uploads to become available. In sync mode (`async = false`), older files are refused until they are scanned. After you switch scanning on, run it until no file is `pending` or `error`: each run takes at most `--limit` files. If some stay on `error`, look into why the scanner fails.

VirusTotal can still be working on a file when an upload in sync mode stops waiting for it. That file stays `pending`, so keep the command on a schedule with VirusTotal in sync mode too.

## When to use which

- `cleanup-files` — by hand, to free disk space + DB rows from orphaned uploads.
- `scan-quarantine` — on a schedule when `malwareScanning.async = true`, `failOnScanError = false` or the driver is `virustotal`, and until nothing is left after you switch scanning on.
