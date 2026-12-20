# Audit and existing-media plan (0.2.0)

## Audit of 0.1.0

Checked against WordPress 7.1.4 core source and with real images on
`impact-flow.local` (PHP 8.2, GD). The upload pipeline works: every converted
full-size image in the test library is smaller than its source (1 MB to 373 KB).

| # | Finding | Evidence | 0.2.0 |
|---|---|---|---|
| 1 | Fatal error on WordPress 6.7, which the plugin claims to support. Core passes the third `wp_editor_set_quality` argument only since 6.8; `filter_quality()` requires it. | Two-argument call throws `ArgumentCountError` | Fix |
| 2 | Strict parameter types turn another plugin's `null` filter value into a fatal error during upload. | Code reading | Fix |
| 3 | Existing media cannot be optimised. Pandemia has 277 of 327 images in JPEG. | 2026-12-13 plugin audit | Build |
| 4 | With GD, colour profiles are lost although the docs say they are kept. Wide-gamut photos (iPhone P3) look duller. | P3 JPEG has no ICC profile after conversion | Correct docs, warn in Site Health, skip such images in the new tool |
| 5 | PNG to WebP can grow flat graphics. | 608 B PNG became 804 B WebP | New tool keeps the original if there is no saving |
| 6 | Admin texts contradict the behaviour ("PNG files are left unchanged"). Some labels are escaped twice. | Code reading | Fix |
| 7 | The health column calls an image "WebP" if any one size is WebP. 22 test images have three JPEG sizes left. | Library read | Fix |
| 8 | No uninstall routine. | No `uninstall.php` | Add |
| 9 | Tests cover the policy only, never a real image. | `tests/` | Add integration test |

## Comparison with the market

From the wordpress.org pages, read 2026-12-20.

| | Ours 0.1.0 | Smush free | EWWW free | Converter for Media | ShortPixel | Imagify |
|---|---|---|---|---|---|---|
| Existing media in bulk | No | Yes | Yes | Yes | 100 credits/month | 20 MB/month |
| Processing | Local | Remote API | Local, or API | Local | Remote | Remote |
| WebP | Free | Pro | Free | Free | Yes | Free |
| AVIF | Free | Pro | Paid CDN | Pro | Yes | Free |
| Restore originals | Manual | Yes | Converted only | Originals untouched | Yes | Yes |
| Keeps file if no saving | No | Not stated | Yes | Not stated | Not stated | Not stated |
| Per-image savings | No | Yes | Yes | Library totals | Yes | Yes |
| WP-CLI | No | Not stated | Yes | Yes | Yes | Restore only |

Our advantage is local processing: no account, quota or image leaving the server
(relevant for GDPR and medical clients). The gaps that matter are bulk,
restore, "only if smaller", savings figures and WP-CLI. 0.2.0 closes these.

Deliberately not copied: lazy loading (core does it), CDN, output buffering and
`.htaccess` rewriting, theme-folder compression.

## Design

Convert through core, so an existing image ends up exactly like a new upload.
Never overwrite or delete an existing file. Old URLs therefore keep working
everywhere, and restoring means putting the old metadata back.

Image URLs saved in post content are not rewritten in the database. They are
swapped at render time from the backup record. Deactivating the plugin simply
serves the old files again for those.

### Rules

1. **Never overwrite.** If any target name exists (owned or not), work from a
   temporary copy with a free stem (`foo-opt`, `foo-opt-2`), then point
   `original_image` at the true source and delete the copy.
2. **Source.** The untouched original, except for images edited in WordPress
   (`_wp_attachment_backup_sizes` present): then the current attached file, so
   the edit is kept.
3. **Backup first.** `_ifio_backup` is written with state `processing` before
   any conversion.
4. **Verify.** Core swallows editor errors. Check every new file exists, is not
   empty and has the expected MIME type. Otherwise roll back.
5. **Only if smaller.** Compare the full size plus sizes present both before
   and after. No saving and not oversized: roll back and record `skipped`.
6. **One at a time.** Per-image lock, a shutdown handler for fatal errors, and
   recovery of stale `processing` records.
7. **Shared files.** Attachments with the same `_wp_attached_file` (Polylang
   media translation) are converted and restored together.
8. **Leave alone:** GIF, SVG, animated WebP/AVIF, APNG, missing files; with GD
   also CMYK and non-sRGB profiles.
9. **Clean up.** Deleting an attachment also deletes its backup files unless
   another attachment references them.
10. Nothing runs on activation, upgrade or page view.

### Surfaces

- **Media → Optimise images:** counts (dry run), start/pause, progress, savings, failures.
- **Media Library list:** state and saving per image, Optimise/Restore row actions.
- **WP-CLI:** `wp ifio status`, `wp ifio optimise`, `wp ifio restore`.

## Later

- Option to remove redundant originals (Pandemia uploads total 2.0 GB). It is
  destructive, so it needs its own decision.
- "Only if smaller" for new uploads.
- Release and update channel for the plugin.
