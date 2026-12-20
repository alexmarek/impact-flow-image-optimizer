=== Impact Flow Image Optimizer ===
Contributors: alexmarek
Tags: images, webp, avif, performance, accessibility
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A conservative image policy for fast, accessible Impact Flow client sites: new uploads and, on request, existing media with restore.

== Description ==

Impact Flow Image Optimizer configures WordPress's native image pipeline for
new uploads. It caps oversized images, creates modern JPEG derivatives when
supported, applies format-aware quality values, and exposes image health in the
Media Library and Site Health.

The source upload and WordPress attachment record remain recoverable. PNG
derivative conversion can be enabled or disabled, and attachment details
distinguish decorative images from missing alternative-text decisions.

= Existing media =

Nothing runs automatically. Under Media > Optimise images you see a dry-run
summary and start the work yourself, one image at a time, with pause and resume.
In the Media Library list view each image has Optimise and Restore original row
actions, and there is a bulk action. WP-CLI: `wp ifio status`, `wp ifio optimise`
and `wp ifio restore`, with `--dry-run`, `--all`, `--limit`, `--retry-failed`
and, on multisite, `--url=`. `optimize` works as an alias.

Originals are kept, so disk use grows. Keep a site backup before the first run.
An image is only replaced when the result is smaller, or when it was larger than
the maximum dimension. Image URLs in post content
are not rewritten in the database; they are swapped when the page is rendered.
If you deactivate the plugin, old content URLs point at the old files again,
while converted attachments keep serving WebP. Restore first if you want to
undo everything. Uninstalling keeps restore records and decorative-image flags.

= Colour profiles =

With GD the colour profile of a converted image is lost, so wide-gamut photos
can look duller. Imagick keeps it and is recommended. Site Health shows the
active editor.

= Private metadata =

Converted files have EXIF, IPTC and XMP removed, but the kept original still
contains them, including GPS data, and stays publicly reachable by anyone who
knows its URL.

== Installation ==

1. Upload the plugin directory to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins screen.
3. Review Settings > Media and Tools > Site Health.

== Changelog ==

= 0.2.1 =
* Fix existing images failing with 'The "large" size could not be created' when the site's image sizes had changed since the upload.
* Compare only files of the same dimensions when working out savings.

= 0.2.0 =
* Add Media > Optimise images: dry-run summary, resumable one-at-a-time processing, savings and failures, and restore of every image.
* Add Optimise and Restore original row actions and a bulk action to the Media Library list view.
* Add WP-CLI commands `wp ifio status`, `optimise` and `restore`.
* Keep originals, never overwrite files, keep an image only when it is smaller, and swap old URLs in content at render time.
* Image health column now shows the format actually served and the saving per image.
* Site Health recommends Imagick when GD would drop colour profiles, and shows the active image editor.
* Fix a fatal error on WordPress 6.7 and on filter values of an unexpected type.
* Correct settings texts that contradicted the behaviour and labels that were escaped twice.
* Add an uninstall routine.

= 0.1.0 =
* Add upload dimension, output format, quality, progressive encoding and metadata policies.
* Add Media Library image-health feedback.
* Add Site Health capability reporting.
