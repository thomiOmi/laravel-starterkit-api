# Media Operations Runbook

Operational guide for monitoring and maintaining the Media module in staging and production. Covers structured logs, queue retry behavior, scheduled cleanup, and the common failure paths.

## Structured logs

All Media lifecycle logs use structured context keys so they can be queried by log aggregation. The default channel is the application log channel (`LOG_CHANNEL`).

| Level | Message | Context keys | Source |
|-------|---------|--------------|--------|
| info | `Media conversion skipped: media not found.` | `media_id`, `conversion` | `GenerateConversionJob` |
| info | `Media conversion skipped: media was replaced.` | `media_id`, `conversion` | `GenerateConversionJob` (superseded version; its result is ignored) |
| info | `Responsive image generation skipped: media not found.` | `media_id` | `GenerateResponsiveImagesJob` |
| info | `Responsive images skipped: media was replaced.` | `media_id` | `GenerateResponsiveImagesAction` (superseded version; generated files are removed) |
| error | `Media conversion job failed.` | `media_id`, `conversion`, `error` | `GenerateConversionJob` (unexpected exception; the job is re-thrown for retry) |
| error | `Responsive image generation job failed.` | `media_id`, `conversion`, `error` | `GenerateResponsiveImagesJob` (unexpected exception; the job is re-thrown for retry) |
| warning | `Media conversion failed.` | `media_id`, `conversion`, `error` | `ConversionService` (deterministic per-conversion failure; flag recorded, no retry) |
| warning | `Media responsive image generation failed.` | `media_id`, `conversion`, `error` | `GenerateResponsiveImagesAction` (per-width failure; siblings are optional) |
| warning | `Media orphan files detected.` | `count`, `destructive`, `files` | `media:cleanup` |
| warning | `Media expired derived files detected.` | `count`, `destructive`, `files`, `disks` | `media:cleanup --prune-derived` |
| exception (503 at the HTTP layer) | `Media malware scanning is disabled: NullScanner is bound...` | _(none)_ | `MediaManager::scanner()` outside local and testing with a no-op scanner |
| warning | `Media records with missing files.` | `count`, `media_ids` | `media:cleanup` |
| warning | `Media replacement cleanup incomplete.` | `media_id`, `old_disk`, `paths` | `UploadMediaAction` (single-file replacement; leftover files are orphans for `media:cleanup`) |
| warning | `Media replacement cleanup failed.` | `media_id`, `old_disk`, `error` | `UploadMediaAction` (single-file replacement; the new file and row are kept) |
| warning | `Media download failed.` | `url`, `error` or `status` | `DefaultDownloader` |

Useful filters:

- Failed processing: message `Media conversion failed.` (deterministic, flag recorded) or level `error` job failures with `media_id`.
- Single media investigation: context `media_id` across all levels.

After a single-file replacement, a superseded job can leave derivative files behind. They are not referenced by the media row and `media:cleanup` reports them as orphans, so no manual tracking is needed.

## Processing state

No aggregate status is stored. The state is derived when needed.

- `generated_conversions`: per-conversion flag. Key presence means the conversion was attempted. `true` means the file exists.
- Complete flag set with no false value: processed.
- Complete flag set with a false value: failed. `MediaProcessingFailed` is dispatched.
- Incomplete flag set: still in progress.
- Exception details: the queue's `failed_jobs` table.
- Derived report: `ProcessingReportService::report($media, $plannedNames)` returns the `MediaProcessingStatus` enum plus the failed names.

Inspect a stuck item:

```bash
php artisan tinker --execute 'echo \Modules\Media\Models\Media::query()->where("generated_conversions", "like", "%false%")->pluck("id")->implode("\n");'
```

Reprocess after fixing the root cause:

```bash
php artisan media:reprocess --id=01H...           # sync
php artisan media:reprocess --collection=avatars --queued
php artisan media:reprocess --conversion=thumbnail
```

## Queue retry policy

`GenerateConversionJob` and `GenerateResponsiveImagesJob` carry an explicit retry policy:

| Property | Value | Rationale |
|----------|-------|-----------|
| `$tries` | `3` | Transient storage/image failures recover; permanent failures fail fast. |
| `$timeout` | `60` | Hard ceiling per attempt; must stay below queue `retry_after` (90s default in `config/queue.php`). |
| `$backoff` | `[10, 30]` | 10s before attempt 2, 30s before attempt 3. |

Notes:

- Deterministic generation failures (undecodable source, unsupported format) are caught by the generator, recorded as a false `generated_conversions` flag, and do not consume retries. Only unexpected throwables release the job with backoff.
- Keep `$timeout` strictly less than the connection `retry_after`, otherwise the connection re-delivers the job while it is still running (double execution).
- After `$tries` is exhausted the job is written to `failed_jobs` (`QUEUE_FAILED_DRIVER`, default `database-uuids`) and the media row stays `failed`.
- Queue conversion is the default (`media.queue.conversions_by_default`, env `MEDIA_QUEUE_CONVERSIONS_BY_DEFAULT=true`); set it to `false` to run conversions inline during upload. Per-conversion `queued()`/`nonQueued()`/`deferred()` definitions and a per-upload `onQueue()` override take precedence over the default. Connection and queue name come from `media.queue.connection` / `media.queue.name`.

Worker:

```bash
php artisan queue:work --queue=default
# or the project's dev stack
composer dev
```

Inspect failures:

```bash
php artisan queue:failed
php artisan queue:retry all   # or a specific UUID
```

## Scheduled cleanup

`routes/console.php` schedules a daily dry-run:

```text
media:cleanup  daily at 03:00  (withoutOverlapping)
```

Default behavior is report-only: orphan files under known media paths are listed, nothing is deleted. `conversions/derived/` is excluded from orphan detection because derived variants are regenerable cache; prune that cache explicitly with `--prune-derived` (older than 30 days by default, configurable with `--derived-max-age-days`). Derived files older than the cutoff are reported as `Media expired derived files detected.` and deleted only with `--force --prune-derived`, or with `--force-prune-derived`, which deletes expired derived files while orphans stay report-only. The shipped schedule (`routes/console.php`) already runs the daily cleanup with `--prune-derived --force-prune-derived`, so on-demand modifier variants cannot fill the disk unbounded unless an adopter removes that flag.

Manual runs:

```bash
php artisan media:cleanup --dry-run   # same as scheduled default
php artisan media:cleanup             # dry-run (no --force)
php artisan media:cleanup --force     # actually delete listed orphans
php artisan media:cleanup --force --prune-derived --derived-max-age-days=30
```

Promote the scheduled job to destructive deletion only after reviewing the report (for example, after a successful deployment that intentionally removed media). Prefer an explicit one-off `--force` run over changing the schedule.

The command also reports DB rows whose source file is missing (`Media records with missing files.`). Restore the file from backup or delete the row; do not leave missing sources unattended.

Verify the schedule:

```bash
php artisan schedule:list
```

## Health checks

| Check | Command / signal | Healthy |
|-------|------------------|---------|
| Schema | `php artisan migrate:status` | All migrations run |
| Queue backlog | `php artisan queue:monitor default --max=1000` (the Media job uses the `default` queue unless the upload names another one) or jobs table depth | No sustained growth |
| Failed jobs | `php artisan queue:failed` | Empty or triaged |
| Failed media | `generated_conversions` entries with a false flag | Empty or triaged |
| Orphans | `php artisan media:cleanup --dry-run` | `No orphan files found.` |
| Scheduler | `php artisan schedule:list` | `media:cleanup` present, daily 03:00 |
| Storage link | `php artisan storage:link` | Public media URLs resolve |

## Incident playbook

### Uploads return 201 but media never becomes processed

1. Confirm queue mode: `config('media.queue.conversions_by_default')` / `MEDIA_QUEUE_CONVERSIONS_BY_DEFAULT`, plus the per-conversion mode in the owner's definition.
2. Check worker is running for the configured queue name.
3. Search logs for `Media conversion failed.` or the job error messages with the `media_id`.
4. Check `failed_jobs` for the exception message.
5. Fix root cause (disk credentials, missing source, image driver), then `media:reprocess`.

### Spike in `Media conversion failed.` warnings

1. Filter by `conversion` name to see if one definition is bad.
2. Check available disk/memory on the worker (GD/Imagick decode limits).
3. Compare with `media.limits.image.*` limits and the configured conversion dimensions.
4. Reprocess the affected collection after correcting the definition.

### Orphan report grows every day

1. Run `media:cleanup --dry-run` and review `files`.
2. Causes: interrupted uploads, single-file replacement races, manual disk edits.
3. If confirmed safe, run `media:cleanup --force` once.
4. If orphans keep reappearing, trace the upload path before deleting again.

### Jobs stuck in `processing`

1. `timeout` (60s) should release the job; if the worker died hard, `retry_after` (90s) re-delivers.
2. Check worker logs and `failed_jobs`.
3. Force status back through reprocess after clearing the stuck worker.

## Security and resource notes

- Signed media URLs are bearer credentials until they expire. Never log them or share them outside the requesting client. The default lifetime is `media.urls.temporary_lifetime` (10 minutes), and `?expires=` is capped at 1440 minutes (`MediaShowRequest`).
- The default malware scanner is a no-op (`NullScanner`). Outside local and testing uploads are refused with it, so configure a real `MediaScanner` in every shared environment, including staging.
- Image decoding is memory heavy. Keep the web and worker `memory_limit` above one maximum-size decode, watch `Media conversion failed.` warnings for decode limits, and keep `media.limits.image.max_pixels` (16000000 by default) aligned with that budget.

## Related docs

- [Media Module README](../README.md)
- ADRs: [0030 Custom Media Module](../../../docs/adr/0030-custom-media-module.md), [0032 Signed Media Events and Cached Variants](../../../docs/adr/0032-signed-media-events-cached-variants.md), [0036 Media Polymorphic Squash](../../../docs/adr/0036-media-polymorphic-squash.md)
- [Architecture](../../../docs/architecture.md)
