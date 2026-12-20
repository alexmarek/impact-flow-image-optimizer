# Impact Flow Image Optimizer

A small upload-time image policy for Impact Flow client sites. It uses
WordPress's own image editor and attachment metadata rather than a remote
service or a replacement media library.

**Status:** `0.2.1` — new uploads, plus an explicit, restorable tool for existing media.

## What it does

- Caps new raster uploads at 2560px on the longest edge by default.
- Converts JPEG and, by default, PNG derivatives to WebP when the active
  WordPress image editor supports it. PNG conversion can be disabled for sites
  dominated by lossless screenshots or line art. SVG and animated GIF files
  are left in their source format.
- Applies conservative, configurable JPEG, WebP and AVIF quality values.
- Enables progressive JPEG output and strips camera metadata from generated
  files by default.
- Keeps the source upload and WordPress attachment record recoverable.
- Optimises existing media on request, with restore (see *Existing media*).
- Adds an **Image health** column to the Media Library list view. It reports
  the format actually served (WebP or AVIF only when the full size and every
  size use it, otherwise *Mixed formats* or the original format), the saving
  per image, and distinguishes meaningful alternative text, confirmed
  decoration, and images still needing an editorial decision.
- Adds the effective configuration and output support to **Tools → Site
  Health**.

The plugin does not fabricate alternative text. Empty alt text is correct for
decorative images, so the Media Library reports **Alt text: review** instead of
treating every empty value as an error.

## Requirements

- WordPress 6.7+
- PHP 8.1+
- A WordPress image editor with WebP support for the recommended default

WordPress 7.1 applies the same image filters during its browser-side media
processing. Earlier supported releases apply them through the server image
editor.

## Install

1. Copy this directory to
   `wp-content/plugins/impact-flow-image-optimizer`.
2. Activate **Impact Flow Image Optimizer** under **Plugins**.
3. Review the defaults under **Settings → Media**.
4. Check **Tools → Site Health** for modern-format support.

## Default policy

| Setting | Default | Reason |
|---|---:|---|
| Maximum dimension | 2560px | Matches WordPress's established large-image threshold and supports large hero use without retaining camera-sized derivatives. |
| JPEG derivatives | WebP | Broad browser and WordPress support with a meaningful reduction for photographic content. |
| PNG conversion | On | Generates modern derivatives while retaining transparency; can be disabled for lossless-oriented libraries. |
| JPEG quality | 82 | Balanced photographic output. |
| WebP quality | 82 | Conservative enough for client imagery and large crops. |
| AVIF quality | 70 | Available as an explicit option when the host supports it. |
| Progressive JPEG | On | Improves perceived loading when JPEG output remains. |
| Strip camera metadata | On | Removes avoidable weight and private camera/location data from generated files. |

Automatic PNG conversion can be a regression for already-small lossless
graphics, text-heavy screenshots or line art. It is therefore exposed as a
site-level switch rather than hard-coded behavior.

## Existing media

Nothing runs on activation, upgrade or page view. You start the work yourself,
and it converts an existing image the way a new upload is converted, through
the WordPress image editor on your own server. No image leaves the server.

- **Media → Optimise images** shows a dry-run summary (to optimise, already
  fine, optimised here with the total saved, no saving possible, failed, not
  supported), then processes one image at a time with Pause and Resume, a
  progress bar, the saving so far and a list of failures. State lives on the
  server, so you can close the tab and come back.
- **Media Library, list view:** the *Image health* column shows the format and
  saving per image. Row actions **Optimise** and **Restore original** work on
  one image. The bulk action **Optimise images** opens the screen with just the
  selected images (administrators only).
- **WP-CLI:**

  ```sh
  wp ifio status
  wp ifio optimise --all --dry-run
  wp ifio optimise --all --limit=100
  wp ifio optimise 123 456
  wp ifio optimise --all --retry-failed
  wp ifio restore 123
  wp ifio restore --all
  ```

  On multisite, add `--url=` to choose the subsite. `optimize` is accepted as
  an alias for `optimise`.

Originals are kept, so **disk use grows**. Keep a site backup before the first
run. An image is only replaced when the result is smaller, or when it was larger
than the maximum dimension; otherwise it is left as it was and recorded as *no
saving possible*. Images edited in WordPress keep
their edits. GIF, SVG, animated WebP/AVIF, APNG and missing files are left
alone.

Image URLs saved in post content are not rewritten in the database. They are
swapped for the current files when the page is rendered, using the backup
record. If you deactivate the plugin, old content URLs point at the old files
again and keep working. Attachments that were converted keep serving their
WebP files after deactivation. To undo everything, restore first (`wp ifio restore --all`,
or **Restore original** per image in the Media Library), then deactivate. Uninstalling removes settings but
keeps restore records and the decorative-image flags.

**Colour profiles.** With GD, the colour profile of a converted image is lost.
Wide-gamut photos, such as those from recent iPhones, can look duller. Imagick
keeps the profile and is recommended; **Tools → Site Health** says which editor
is active. While GD is active the tool leaves images with non-sRGB or CMYK
profiles alone.

**Private metadata.** Converted files have EXIF, IPTC and XMP stripped, but the
kept original still contains them, including GPS data, and stays publicly
reachable by anyone who knows its URL.

## Development

```sh
composer install
composer test
```

`composer test` runs PHP syntax checks, the standalone regression tests
(image policy, legacy URLs, admin screen and REST) and the WordPress VIP coding
standard. CI also runs `node --check assets/admin.js`. The integration test
creates and removes its own images on a local WordPress site and is run
separately:

```sh
wp eval-file tests/2026-12-20-existing-media-integration.php
```

Runtime code has no Composer dependency.

## Compatibility contract

- Attachment IDs and WordPress attachment fields remain unchanged.
- Source uploads remain available through WordPress's normal original-image
  handling. Existing files are never overwritten or deleted by the optimiser.
- Restoring an image puts its previous metadata back.
- Unsupported output formats fall back to the source format.
- Other plugins' format mappings are preserved except for the JPEG mapping
  selected here.
- Deactivation returns new uploads to WordPress core behaviour, and old content
  URLs to the old files. Converted attachments keep serving WebP.

## Licence

GPL-2.0-or-later. © Alex Marek (Infinity Seeker).
