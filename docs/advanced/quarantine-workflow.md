---
title: Quarantine Workflow
---

# Quarantine Workflow

When `malwareScanning.async = true`, uploads don't wait for the scanner. Files are stored with a pending DB row, signed URLs refuse to serve them, and a background worker drains the queue. This page walks the full flow.

## When to use it

| Choose async when... | Choose sync when... |
|---|---|
| Scanning is slow (VirusTotal, large files, in-process antivirus) | Scanning is fast (ClamAV socket on the same host) |
| User-facing latency matters — you want the upload request to finish in <100 ms | Users expect immediate "your file is safe" feedback |
| Your worker fleet can run the scan cron | You don't have a queue / scheduler set up |
| Scanner quotas / costs make per-request scanning impractical | Scanner cost is irrelevant |

## The flow

```text
Upload arrives
   │
   ▼
Validate (sync)
   │
   ├── invalid → reject (no DB row, no file written)
   │
   ▼
Write file to its normal storage location
   │
   ▼
Create SecureUploadedFile with scan_status = 'pending'
   │
   ▼
Fire FileUploaded, return StoredFile to caller (request completes here)

  ── time passes ──

Scheduler fires security:scan-quarantine
   │
   ▼
Pick up files with scan_status = 'pending' (up to --limit)
   │
   ▼
For each:
   ├── Run scanner
   │
   ├── Clean    → set scan_status = 'clean'
   │            → signed URLs start to work
   │
   ├── Infected → set scan_status = 'infected'
   │            → fire MalwareDetected
   │            → signed URLs stay refused
   │
   ├── Pending  → the scanner has no answer yet
   │            → a later run asks again
   │
   └── Error    → set scan_status = 'error'
                → a later run retries
```

## Caller-side considerations

Async means the caller can't immediately tell users "your file is safe." Options:

- **Optimistic UI.** Show the file as "pending review" until the scan finishes. Poll `SecureUploadedFile::scan_status` or push an update via Laravel Echo when the worker updates the row.
- **Don't link from rendered content.** Don't render `<img src="signed-url">` for a file until `scan_status = 'clean'` — otherwise users see a broken image when the controller refuses to serve a pending file.
- **The signed routes refuse files that aren't cleared.** Both return 451 for an infected file, and 423 for one that is quarantined, waiting for a scan, or couldn't be scanned (unless `failOnScanError` is `false`). Sites that don't scan keep serving their files as before.
- **Your own code isn't covered.** `getContents()`, `retrieve()` and direct disk access don't check `scan_status`. Check it yourself, and keep these files on a private disk.

## Worker-side considerations

The `security:scan-quarantine` command is intentionally simple — pick N files, scan each, update status. Operational notes:

- **Schedule frequency** should be tighter than user expectations. Every 5 minutes is reasonable for end-user uploads; every minute for higher SLAs. Don't run more often than the scanner driver can handle.
- **`--limit`** defaults to 100. Bump it for higher throughput, drop it for very slow scanners. Tune empirically.
- **Concurrency.** The command is single-threaded. Workers don't claim files, so two runs at the same time scan the same ones. Schedule it with `withoutOverlapping()`.
- **Retries.** Files in `scan_status = 'error'` are retried on the next run. New files go first, then the ones that were tried longest ago. There's no retry limit — if your scanner is broken, the queue keeps growing. Monitor both statuses and alert. `getPendingScanFiles()` returns only pending files, so count them yourself:

  ```php
  SecureUploadedFile::whereIn('scan_status', ['pending', 'error'])->count();
  ```

## Recovering from a backlog

If the queue is growing faster than the worker can drain:

1. **Run it more often.** Every minute, with `withoutOverlapping()`.
2. **Increase `--limit`.** Process more per run.
3. **Switch driver temporarily.** If VirusTotal quotas are the bottleneck, switch to ClamAV (or vice versa) until the backlog clears.
4. **Drain selectively.** Bypass the command and call `SecureFileStorageService::quarantine()` directly to take known-bad uploads out of circulation without scanning.

## Recovering an infected file (false positive)

```php
$file = SecureUploadedFile::find($id);
$file->update([
    'scan_status' => 'clean',
    'metadata'    => collect($file->metadata)->except('quarantined_at')->all(),
]);
```

Be sure before doing this — overriding a positive scan result is a security decision worth a paper trail.
