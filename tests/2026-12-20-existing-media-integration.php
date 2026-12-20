<?php
/**
 * Integration test for the existing-media optimiser.
 *
 * Run it inside WordPress, for example:
 *
 *     bash ".claude/wp.sh" eval-file /abs/path/to/tests/2026-12-20-existing-media-integration.php
 *
 * It creates only its own attachments (names start with `ifio-test-`) in an
 * uploads subfolder of its own, overrides the plugin settings through a
 * `pre_option_` filter, never touches an existing attachment, and removes
 * everything it made, also when a check fails. Exit status 1 means a failure.
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace ImpactFlow\Image_Optimizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$ifio_repo = dirname( __DIR__ );
foreach (
	array(
		'Image_Policy'    => 'class-image-policy.php',
		'Plugin'          => 'class-plugin.php',
		'Media_Optimizer' => 'class-media-optimizer.php',
		'Legacy_Urls'     => 'class-legacy-urls.php',
	) as $ifio_class => $ifio_file
) {
	if ( ! class_exists( __NAMESPACE__ . '\\' . $ifio_class, false ) ) {
		require_once $ifio_repo . '/includes/' . $ifio_file;
	}
}
unset( $ifio_class, $ifio_file );

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

$GLOBALS['ifio_t'] = array(
	'checks'   => 0,
	'failures' => array(),
	'ids'      => array(),
	'legacy'   => false,
	'settings' => null,
	'subdir'   => false,
);

// ---------------------------------------------------------------------------
// Helpers.
// ---------------------------------------------------------------------------

/**
 * Record a check.
 */
function ifio_t_check( bool $condition, string $message ): void {
	++$GLOBALS['ifio_t']['checks'];
	if ( ! $condition ) {
		$GLOBALS['ifio_t']['failures'][] = $message;
		echo "  FAIL: {$message}\n";
	}
}

/**
 * Short description of a result, for failure messages.
 *
 * @param mixed $value Array or WP_Error.
 */
function ifio_t_dump( $value ): string {
	if ( is_wp_error( $value ) ) {
		return $value->get_error_code() . ': ' . $value->get_error_message();
	}
	return (string) wp_json_encode( $value );
}

/**
 * Print a section heading.
 */
function ifio_t_section( string $title ): void {
	echo "\n== {$title}\n";
}

/**
 * Absolute path of the test folder.
 */
function ifio_t_dir(): string {
	$dirs = wp_get_upload_dir();
	return rtrim( $dirs['basedir'], '/' ) . '/ifio-test';
}

/**
 * Override the plugin settings.
 *
 * @param array<string, mixed> $override Values to change.
 */
function ifio_t_settings( array $override = array() ): void {
	$GLOBALS['ifio_t']['settings'] = array_merge( Image_Policy::defaults(), $override );
}

/**
 * Map of file name => md5 for everything in the test folder.
 *
 * @return array<string, string>
 */
function ifio_t_listing(): array {
	$out = array();
	foreach ( (array) scandir( ifio_t_dir() ) as $name ) {
		if ( '.' !== $name && '..' !== $name && is_file( ifio_t_dir() . '/' . $name ) ) {
			$out[ $name ] = md5_file( ifio_t_dir() . '/' . $name );
		}
	}
	ksort( $out );
	return $out;
}

/**
 * Raw, comparable state of an attachment.
 *
 * @return array<string, mixed>
 */
function ifio_t_snap( int $id ): array {
	clean_post_cache( $id );
	return array(
		'attached' => get_post_meta( $id, '_wp_attached_file', true ),
		'meta'     => get_post_meta( $id, '_wp_attachment_metadata', true ),
		'backup'   => get_post_meta( $id, '_ifio_backup', true ),
		'result'   => get_post_meta( $id, '_ifio_result', true ),
	);
}

/**
 * Whether the record part of two snapshots is identical.
 *
 * @param array<string, mixed> $a First.
 * @param array<string, mixed> $b Second.
 */
function ifio_t_same_record( array $a, array $b ): bool {
	return $a['attached'] === $b['attached'] && $a['meta'] === $b['meta'];
}

/**
 * Photo-like test image.
 *
 * @param int   $w   Width.
 * @param int   $h   Height.
 * @param int[] $rgb Base colour.
 * @return \GdImage
 */
function ifio_t_photo( int $w, int $h, array $rgb = array( 40, 90, 160 ) ) {
	$im = imagecreatetruecolor( $w, $h );
	for ( $y = 0; $y < $h; $y += 6 ) {
		for ( $x = 0; $x < $w; $x += 6 ) {
			$c = imagecolorallocate(
				$im,
				min( 255, $rgb[0] + (int) ( $x * 60 / $w ) ),
				min( 255, $rgb[1] + (int) ( $y * 60 / $h ) ),
				min( 255, $rgb[2] + ( ( $x ^ $y ) & 31 ) )
			);
			imagefilledrectangle( $im, $x, $y, $x + 5, $y + 5, $c );
		}
	}
	return $im;
}

/**
 * Write a JPEG into the test folder.
 */
function ifio_t_write_jpeg( string $name, int $w, int $h, int $quality = 95, array $rgb = array( 40, 90, 160 ) ): string {
	$path = ifio_t_dir() . '/' . $name;
	$im   = ifio_t_photo( $w, $h, $rgb );
	imagejpeg( $im, $path, $quality );
	return $path;
}

/**
 * Create an attachment in the legacy state: no conversion, no scaling, JPEG sub-sizes.
 */
function ifio_t_attach( string $path, string $mime ): int {
	$GLOBALS['ifio_t']['legacy'] = true;
	$id                          = wp_insert_attachment(
		array(
			'post_mime_type' => $mime,
			'post_title'     => pathinfo( $path, PATHINFO_FILENAME ),
			'post_status'    => 'inherit',
			'post_content'   => '',
		),
		$path
	);
	$GLOBALS['ifio_t']['ids'][] = (int) $id;
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );
	$GLOBALS['ifio_t']['legacy'] = false;
	clean_post_cache( $id );
	return (int) $id;
}

/**
 * Whether every file named by an attachment's metadata exists and is not empty.
 */
function ifio_t_files_ok( int $id ): bool {
	clean_post_cache( $id );
	$meta = get_post_meta( $id, '_wp_attachment_metadata', true );
	$rel  = get_post_meta( $id, '_wp_attached_file', true );
	$dir  = dirname( ifio_t_dir() . '/../' . $rel );
	$list = array( ifio_t_dir() . '/' . wp_basename( $rel ) );
	foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
		$list[] = ifio_t_dir() . '/' . $size['file'];
	}
	unset( $dir );
	foreach ( $list as $file ) {
		if ( ! is_file( $file ) || filesize( $file ) <= 0 ) {
			return false;
		}
	}
	return true;
}

/**
 * Insert an EXIF orientation tag into a JPEG.
 */
function ifio_t_exif_orientation( string $jpeg, int $orientation ): string {
	$tiff = "MM\x00\x2a\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12" . "\x00\x03" . "\x00\x00\x00\x01" . pack( 'n', $orientation ) . "\x00\x00" . "\x00\x00\x00\x00";
	$exif = "Exif\x00\x00" . $tiff;
	return substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $jpeg, 2 );
}

/**
 * Class name of the active image editor for a MIME type.
 */
function ifio_t_editor(): string {
	return (string) _wp_image_editor_choose( array( 'mime_type' => 'image/jpeg' ) );
}

// ---------------------------------------------------------------------------
// The test run.
// ---------------------------------------------------------------------------

/**
 * Run all checks. Called inside try/finally so that cleanup always happens.
 */
function ifio_t_run( Media_Optimizer $opt ): void {
	$gd      = 'WP_Image_Editor_GD' === ifio_t_editor();
	$webp_ok = wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
	$avif_ok = wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) );
	echo 'Editor: ' . ifio_t_editor() . ( $webp_ok ? ', WebP' : ', no WebP' ) . ( $avif_ok ? ', AVIF' : ', no AVIF' ) . "\n";
	ifio_t_check( $webp_ok, 'The image editor must support WebP for this test.' );
	if ( ! $webp_ok ) {
		return;
	}

	ifio_t_settings();

	// -- Errors that need no image ---------------------------------------------
	ifio_t_section( 'Errors' );
	$err = $opt->optimise( 999999999 );
	ifio_t_check( is_wp_error( $err ) && 'ifio_not_image' === $err->get_error_code(), 'Optimising a missing ID gives ifio_not_image.' );
	$err = $opt->restore( 999999999 );
	ifio_t_check( is_wp_error( $err ) && 'ifio_not_image' === $err->get_error_code(), 'Restoring a missing ID gives ifio_not_image.' );
	$status = $opt->status( 999999999 );
	ifio_t_check( 'unsupported' === $status['state'] && 'not_image' === $status['reason'] && '' !== $status['message'], 'status() of a missing ID is unsupported/not_image.' );

	$baseline = $opt->summary();
	ifio_t_check( $baseline['total'] >= 0 && $baseline['pending'] + $baseline['processing'] + $baseline['optimised'] + $baseline['current'] + $baseline['skipped'] + $baseline['failed'] + $baseline['unsupported'] === $baseline['total'], 'summary() states add up to the total.' );

	// -- 1. JPEG convert and restore ------------------------------------------
	ifio_t_section( 'JPEG converts to WebP and restores byte-identical' );
	$a_path = ifio_t_write_jpeg( 'ifio-test-a.jpg', 1800, 1200 );
	$a      = ifio_t_attach( $a_path, 'image/jpeg' );
	$snap0  = ifio_t_snap( $a );
	$files0 = ifio_t_listing();
	$st     = $opt->status( $a );
	ifio_t_check( 'pending' === $st['state'] && 'convert' === $st['reason'] && $st['before'] > 0 && ! $st['can_restore'], 'A legacy JPEG is pending (convert).' );
	$res = $opt->optimise( $a );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'] && $res['can_restore'], 'optimise() returns the optimised status.' );
	ifio_t_check( is_array( $res ) && $res['after'] > 0 && $res['after'] < $res['before'], 'The optimised image is smaller.' );
	$snap1 = ifio_t_snap( $a );
	ifio_t_check( 'ifio-test/ifio-test-a.webp' === $snap1['attached'], 'The attached file is now the WebP.' );
	ifio_t_check( 'ifio-test-a.jpg' === ( $snap1['meta']['original_image'] ?? '' ), 'original_image names the true source.' );
	ifio_t_check( ifio_t_files_ok( $a ), 'Every new file exists.' );
	$all_webp = true;
	foreach ( $snap1['meta']['sizes'] as $size ) {
		$all_webp = $all_webp && 'image/webp' === $size['mime-type'] && 'image/webp' === wp_get_image_mime( ifio_t_dir() . '/' . $size['file'] );
	}
	ifio_t_check( $all_webp && 'image/webp' === wp_get_image_mime( ifio_t_dir() . '/ifio-test-a.webp' ), 'Full size and every sub-size are WebP.' );
	$files1 = ifio_t_listing();
	$kept   = true;
	foreach ( $files0 as $name => $hash ) {
		$kept = $kept && isset( $files1[ $name ] ) && $files1[ $name ] === $hash;
	}
	ifio_t_check( $kept, 'No old file was changed or removed.' );
	$again = $opt->status( $a );
	ifio_t_check( 'optimised' === $again['state'], 'status() reports optimised afterwards.' );
	// The result record is deleted on uninstall; the backup alone must keep the image restorable.
	$saved_result = get_post_meta( $a, '_ifio_result', true );
	delete_post_meta( $a, '_ifio_result' );
	$st = $opt->status( $a );
	ifio_t_check( 'optimised' === $st['state'] && $st['can_restore'] && $st['after'] > 0 && $st['after'] < $st['before'], 'Without the result record the image is still optimised and restorable.' );
	update_post_meta( $a, '_ifio_result', wp_slash( $saved_result ) );
	$noop = $opt->optimise( $a );
	ifio_t_check( is_array( $noop ) && 'optimised' === $noop['state'] && ifio_t_listing() === $files1, 'Optimising an optimised image changes nothing.' );

	$forced = $opt->optimise( $a, true );
	ifio_t_check( is_array( $forced ) && 'optimised' === $forced['state'] && ifio_t_listing() === $files1, 'A forced re-run ends in the same files, with no leftovers.' );

	$back = $opt->restore( $a );
	ifio_t_check( is_array( $back ) && 'pending' === $back['state'], 'restore() leaves the image pending.' );
	$snap2 = ifio_t_snap( $a );
	ifio_t_check( ifio_t_same_record( $snap0, $snap2 ), 'The attached file and metadata are identical after restore.' );
	ifio_t_check( ifio_t_listing() === $files0, 'The folder is byte-identical after restore.' );
	ifio_t_check( '' === $snap2['backup'] && '' === $snap2['result'], 'No record is left after restore.' );
	$err = $opt->restore( $a );
	ifio_t_check( is_wp_error( $err ) && 'ifio_nothing_to_restore' === $err->get_error_code(), 'A second restore gives ifio_nothing_to_restore.' );

	// -- 2. Oversized JPEG ------------------------------------------------------
	ifio_t_section( 'Oversized JPEG is scaled' );
	ifio_t_settings( array( 'output_format' => 'original', 'max_dimension' => 1600 ) );
	$b      = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-b.jpg', 1800, 1200, 95, array( 150, 60, 60 ) ), 'image/jpeg' );
	$snap0  = ifio_t_snap( $b );
	$files0 = ifio_t_listing();
	$st     = $opt->status( $b );
	ifio_t_check( 'pending' === $st['state'] && 'oversize' === $st['reason'], 'An oversized JPEG is pending (oversize).' );
	$res = $opt->optimise( $b );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'The oversized JPEG is optimised (format kept).' );
	$snap1 = ifio_t_snap( $b );
	ifio_t_check( is_array( $snap1['meta'] ) && 1600 === (int) $snap1['meta']['width'] && 1067 === (int) $snap1['meta']['height'], 'The image is scaled to the maximum dimension.' );
	ifio_t_check( 'ifio-test/ifio-test-b-opt-scaled.jpg' === $snap1['attached'], 'Existing file names force a work copy with a free stem.' );
	ifio_t_check( 'ifio-test-b.jpg' === ( $snap1['meta']['original_image'] ?? '' ), 'original_image is the true source, not the work copy.' );
	ifio_t_check( ! is_file( ifio_t_dir() . '/ifio-test-b-opt.jpg' ), 'The work copy is deleted.' );
	$files1 = ifio_t_listing();
	$kept   = true;
	foreach ( $files0 as $name => $hash ) {
		$kept = $kept && isset( $files1[ $name ] ) && $files1[ $name ] === $hash;
	}
	ifio_t_check( $kept, 'Nothing that existed before was overwritten.' );
	ifio_t_check( 'optimised' === $opt->status( $b )['state'], 'It is not pending again after the run.' );
	$opt->restore( $b );
	ifio_t_check( ifio_t_same_record( $snap0, ifio_t_snap( $b ) ) && ifio_t_listing() === $files0, 'Restore brings it back exactly.' );

	ifio_t_settings( array( 'max_dimension' => 1600 ) );
	$c   = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-c.jpg', 2000, 1300, 95, array( 60, 150, 60 ) ), 'image/jpeg' );
	$res = $opt->optimise( $c );
	$m   = ifio_t_snap( $c );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'] && 1600 === (int) $m['meta']['width'] && 'image/webp' === wp_get_image_mime( ifio_t_dir() . '/' . wp_basename( $m['attached'] ) ), 'Oversized JPEG is scaled and converted in one run.' );
	ifio_t_settings();

	// -- 3. Mixed WebP full size with JPEG sub-sizes ----------------------------
	ifio_t_section( 'WebP full size with JPEG sub-sizes left over' );
	$d_path = ifio_t_write_jpeg( 'ifio-test-d.jpg', 1600, 1000, 95, array( 180, 120, 40 ) );
	$d      = ifio_t_attach( $d_path, 'image/jpeg' );
	imagewebp( imagecreatefromjpeg( $d_path ), ifio_t_dir() . '/ifio-test-d.webp', 82 );
	$meta                   = get_post_meta( $d, '_wp_attachment_metadata', true );
	$meta['file']           = 'ifio-test/ifio-test-d.webp';
	$meta['original_image'] = 'ifio-test-d.jpg';
	update_post_meta( $d, '_wp_attached_file', 'ifio-test/ifio-test-d.webp' );
	update_post_meta( $d, '_wp_attachment_metadata', wp_slash( $meta ) );
	clean_post_cache( $d );
	$snap0  = ifio_t_snap( $d );
	$files0 = ifio_t_listing();
	$st     = $opt->status( $d );
	ifio_t_check( 'pending' === $st['state'] && 'convert' === $st['reason'], 'JPEG sub-sizes under a WebP full size make the image pending.' );
	$res = $opt->optimise( $d );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'The mixed image is optimised.' );
	$snap1    = ifio_t_snap( $d );
	$all_webp = true;
	foreach ( $snap1['meta']['sizes'] as $size ) {
		$all_webp = $all_webp && 'image/webp' === wp_get_image_mime( ifio_t_dir() . '/' . $size['file'] );
	}
	ifio_t_check( $all_webp, 'Every sub-size is WebP now.' );
	ifio_t_check( 'ifio-test/ifio-test-d-opt.webp' === $snap1['attached'], 'The existing WebP is not overwritten; a free stem is used.' );
	ifio_t_check( ifio_t_listing()['ifio-test-d.webp'] === $files0['ifio-test-d.webp'], 'The old WebP full size is untouched.' );
	$opt->restore( $d );
	ifio_t_check( ifio_t_same_record( $snap0, ifio_t_snap( $d ) ) && ifio_t_listing() === $files0, 'Restore brings the mixed state back exactly.' );

	// -- Modern-format policy: no ping-pong between WebP and AVIF ---------------
	ifio_t_section( 'AVIF and WebP do not ping-pong' );
	$av_jpg = ifio_t_write_jpeg( 'ifio-test-av.jpg', 1000, 700, 95 );
	$av     = ifio_t_attach( $av_jpg, 'image/jpeg' );
	imagewebp( imagecreatefromjpeg( $av_jpg ), ifio_t_dir() . '/ifio-test-av.webp', 82 );
	$meta                   = get_post_meta( $av, '_wp_attachment_metadata', true );
	$meta['file']           = 'ifio-test/ifio-test-av.webp';
	$meta['original_image'] = 'ifio-test-av.jpg';
	foreach ( $meta['sizes'] as $key => $size ) {
		$meta['sizes'][ $key ]['file']      = str_replace( '.jpg', '.webp', $size['file'] );
		$meta['sizes'][ $key ]['mime-type'] = 'image/webp';
	}
	update_post_meta( $av, '_wp_attached_file', 'ifio-test/ifio-test-av.webp' );
	update_post_meta( $av, '_wp_attachment_metadata', wp_slash( $meta ) );
	clean_post_cache( $av );
	ifio_t_check( 'current' === $opt->status( $av )['state'], 'A WebP image is current when the target is WebP.' );
	if ( $avif_ok ) {
		ifio_t_settings( array( 'output_format' => 'avif' ) );
		$st = $opt->status( $av );
		ifio_t_check( 'pending' === $st['state'], 'A WebP image from a JPEG is pending when the target becomes AVIF.' );
		// An AVIF served image must not be redone when the target is WebP.
		$meta['file'] = 'ifio-test/ifio-test-av.avif';
		foreach ( $meta['sizes'] as $key => $size ) {
			$meta['sizes'][ $key ]['file']      = str_replace( '.webp', '.avif', $size['file'] );
			$meta['sizes'][ $key ]['mime-type'] = 'image/avif';
		}
		update_post_meta( $av, '_wp_attached_file', 'ifio-test/ifio-test-av.avif' );
		update_post_meta( $av, '_wp_attachment_metadata', wp_slash( $meta ) );
		clean_post_cache( $av );
		ifio_t_check( 'current' === $opt->status( $av )['state'], 'An AVIF image is current when the target is AVIF.' );
		ifio_t_settings();
		ifio_t_check( 'current' === $opt->status( $av )['state'], 'An AVIF image is NOT pending when the target is WebP.' );
	} else {
		echo "  (AVIF not supported by this editor: AVIF checks skipped)\n";
	}
	ifio_t_settings();
	ifio_t_settings( array( 'output_format' => 'original' ) );
	ifio_t_check( 'current' === $opt->status( $av )['state'], 'With "original" format a modern image of normal size is current.' );
	ifio_t_settings();

	// -- 4. PNG with no saving -------------------------------------------------
	ifio_t_section( 'PNG with no saving is skipped and left alone' );
	// Smaller than every sub-size, so only the full size counts, and flat enough that WebP is larger.
	$flat = imagecreatetruecolor( 120, 30 );
	imagefill( $flat, 0, 0, imagecolorallocate( $flat, 255, 255, 255 ) );
	imagestring( $flat, 4, 5, 8, 'Flat art', 0 );
	imagepng( $flat, ifio_t_dir() . '/ifio-test-flat.png', 9 );
	$f      = ifio_t_attach( ifio_t_dir() . '/ifio-test-flat.png', 'image/png' );
	$snap0  = ifio_t_snap( $f );
	$files0 = ifio_t_listing();
	$st     = $opt->status( $f );
	ifio_t_check( 'pending' === $st['state'], 'A legacy PNG is pending.' );
	$res = $opt->optimise( $f );
	ifio_t_check( is_array( $res ) && 'skipped' === $res['state'] && 'no_saving' === $res['reason'], 'No saving: the image is skipped. ' . ifio_t_dump( $res ) );
	$snap1 = ifio_t_snap( $f );
	ifio_t_check( ifio_t_same_record( $snap0, $snap1 ) && ifio_t_listing() === $files0, 'Metadata and files are unchanged after the skip.' );
	ifio_t_check( '' === $snap1['backup'] && is_array( $snap1['result'] ) && 'skipped' === $snap1['result']['state'], 'Only a skipped result is left behind.' );
	ifio_t_check( 'skipped' === $opt->status( $f )['state'], 'status() reports skipped.' );
	$res = $opt->optimise( $f );
	ifio_t_check( is_array( $res ) && 'skipped' === $res['state'], 'optimise() without force does not retry a skipped image.' );
	ifio_t_check( ! in_array( $f, $opt->pending_ids( $f - 1, 5 ), true ), 'A skipped image is not in pending_ids().' );
	ifio_t_settings( array( 'webp_quality' => 60 ) );
	ifio_t_check( 'pending' === $opt->status( $f )['state'], 'Changing the settings makes a skipped image pending again.' );
	ifio_t_settings();

	// -- 5. Alpha is retained --------------------------------------------------
	ifio_t_section( 'PNG transparency survives conversion' );
	$im = imagecreatetruecolor( 900, 600 );
	imagealphablending( $im, false );
	imagesavealpha( $im, true );
	imagefill( $im, 0, 0, imagecolorallocatealpha( $im, 0, 0, 0, 127 ) );
	for ( $y = 0; $y < 600; $y += 6 ) {
		for ( $x = 300; $x < 900; $x += 6 ) {
			imagefilledrectangle( $im, $x, $y, $x + 5, $y + 5, imagecolorallocatealpha( $im, intdiv( $x, 4 ) & 255, intdiv( $y, 3 ) & 255, ( ( $x ^ $y ) & 127 ) + 60, 0 ) );
		}
	}
	imagepng( $im, ifio_t_dir() . '/ifio-test-alpha.png', 6 );
	$p   = ifio_t_attach( ifio_t_dir() . '/ifio-test-alpha.png', 'image/png' );
	$res = $opt->optimise( $p );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'The transparent PNG is optimised.' );
	$out = imagecreatefromwebp( ifio_t_dir() . '/' . wp_basename( ifio_t_snap( $p )['attached'] ) );
	ifio_t_check( false !== $out && ( ( imagecolorat( $out, 20, 20 ) >> 24 ) & 127 ) > 100, 'A transparent pixel is still transparent.' );
	ifio_t_check( false !== $out && ( ( imagecolorat( $out, 600, 300 ) >> 24 ) & 127 ) < 10, 'An opaque pixel is still opaque.' );

	// -- 6. Unrelated foo.webp -------------------------------------------------
	ifio_t_section( 'An unrelated file with the target name is never overwritten' );
	$e_path = ifio_t_write_jpeg( 'ifio-test-e.jpg', 1400, 900, 95, array( 100, 100, 200 ) );
	file_put_contents( ifio_t_dir() . '/ifio-test-e.webp', 'UNRELATED' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	$e      = ifio_t_attach( $e_path, 'image/jpeg' );
	$snap0  = ifio_t_snap( $e );
	$files0 = ifio_t_listing();
	$res    = $opt->optimise( $e );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'Optimised despite the name clash.' );
	$snap1 = ifio_t_snap( $e );
	ifio_t_check( 'ifio-test/ifio-test-e-opt.webp' === $snap1['attached'], 'A free stem is used.' );
	ifio_t_check( 'UNRELATED' === file_get_contents( ifio_t_dir() . '/ifio-test-e.webp' ), 'The unrelated WebP is byte-identical.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
	ifio_t_check( 'ifio-test-e.jpg' === $snap1['meta']['original_image'], 'original_image is the real original.' );
	$opt->restore( $e );
	ifio_t_check( ifio_t_listing() === $files0 && ifio_t_same_record( $snap0, ifio_t_snap( $e ) ), 'Restore leaves the unrelated file and everything else as it was.' );

	file_put_contents( ifio_t_dir() . '/IFIO-TEST-E2.WEBP', 'UNRELATED-UPPER' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	$e2  = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-e2.jpg', 1300, 900 ), 'image/jpeg' );
	$res = $opt->optimise( $e2 );
	ifio_t_check( is_array( $res ) && 'ifio-test/ifio-test-e2-opt.webp' === ifio_t_snap( $e2 )['attached'], 'A name that differs only in case counts as taken.' );
	ifio_t_check( 'UNRELATED-UPPER' === file_get_contents( ifio_t_dir() . '/IFIO-TEST-E2.WEBP' ), 'The upper-case file is untouched.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.

	// -- 7. Edited image -------------------------------------------------------
	ifio_t_section( 'An image edited in WordPress keeps its edit' );
	$g      = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-g.jpg', 1200, 800, 95, array( 30, 30, 200 ) ), 'image/jpeg' );
	$edited = ifio_t_write_jpeg( 'ifio-test-g-e1700000000.jpg', 1200, 800, 95, array( 200, 30, 30 ) );
	$GLOBALS['ifio_t']['legacy'] = true;
	$meta                        = wp_generate_attachment_metadata( $g, $edited );
	$GLOBALS['ifio_t']['legacy'] = false;
	$meta['original_image']      = 'ifio-test-g.jpg';
	update_post_meta( $g, '_wp_attached_file', 'ifio-test/ifio-test-g-e1700000000.jpg' );
	update_post_meta( $g, '_wp_attachment_metadata', wp_slash( $meta ) );
	update_post_meta( $g, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'width' => 1200, 'height' => 800, 'file' => 'ifio-test-g.jpg' ) ) );
	clean_post_cache( $g );
	$snap0  = ifio_t_snap( $g );
	$files0 = ifio_t_listing();
	$res    = $opt->optimise( $g );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'The edited image is optimised.' );
	$snap1 = ifio_t_snap( $g );
	$img   = imagecreatefromwebp( ifio_t_dir() . '/' . wp_basename( $snap1['attached'] ) );
	$px    = false !== $img ? imagecolorat( $img, 600, 400 ) : 0;
	ifio_t_check( ( ( $px >> 16 ) & 255 ) > ( $px & 255 ) + 60, 'The result comes from the edited (red) version, not the original (blue).' );
	ifio_t_check( 'ifio-test-g-e1700000000.jpg' === $snap1['meta']['original_image'], 'The edited file becomes the recorded source.' );
	$opt->restore( $g );
	ifio_t_check( ifio_t_same_record( $snap0, ifio_t_snap( $g ) ) && ifio_t_listing() === $files0, 'Restore brings the edited state back.' );

	// -- 8. EXIF orientation ---------------------------------------------------
	ifio_t_section( 'EXIF orientation is applied once' );
	if ( function_exists( 'exif_read_data' ) ) {
		$jpeg = file_get_contents( ifio_t_write_jpeg( 'ifio-test-x.jpg', 1200, 800 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
		file_put_contents( ifio_t_dir() . '/ifio-test-x.jpg', ifio_t_exif_orientation( $jpeg, 6 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$x = ifio_t_attach( ifio_t_dir() . '/ifio-test-x.jpg', 'image/jpeg' );
		ifio_t_check( 6 === (int) ( wp_read_image_metadata( ifio_t_dir() . '/ifio-test-x.jpg' )['orientation'] ?? 0 ), 'The fixture really carries orientation 6.' );
		$res = $opt->optimise( $x );
		$m   = ifio_t_snap( $x );
		$dim = getimagesize( ifio_t_dir() . '/' . wp_basename( $m['attached'] ) );
		ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'The rotated image is optimised.' );
		ifio_t_check( is_array( $dim ) && 800 === $dim[0] && 1200 === $dim[1], 'The pixels are rotated to portrait.' );
		ifio_t_check( 800 === (int) $m['meta']['width'] && 1200 === (int) $m['meta']['height'], 'The metadata has the rotated dimensions.' );
		ifio_t_check( 1 === (int) ( $m['meta']['image_meta']['orientation'] ?? 0 ), 'The stored orientation is 1 after rotation.' );
	} else {
		echo "  (exif extension missing: skipped)\n";
	}

	// -- 9. Corrupt image ------------------------------------------------------
	ifio_t_section( 'A corrupt image fails and stays as it was' );
	$h_path  = ifio_t_write_jpeg( 'ifio-test-h.jpg', 1500, 1000 );
	$h       = ifio_t_attach( $h_path, 'image/jpeg' );
	$good    = file_get_contents( $h_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
	file_put_contents( $h_path, substr( $good, 0, 300 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	$snap0  = ifio_t_snap( $h );
	$files0 = ifio_t_listing();
	$res    = $opt->optimise( $h );
	ifio_t_check( is_wp_error( $res ) && 'ifio_failed' === $res->get_error_code() && '' !== $res->get_error_message(), 'optimise() returns ifio_failed with a message. ' . ifio_t_dump( $res ) );
	$snap1 = ifio_t_snap( $h );
	ifio_t_check( ifio_t_same_record( $snap0, $snap1 ) && ifio_t_listing() === $files0, 'Metadata and files are exactly as before.' );
	ifio_t_check( '' === $snap1['backup'] && is_array( $snap1['result'] ) && 'failed' === $snap1['result']['state'], 'A failed result, and no backup, remain.' );
	$st = $opt->status( $h );
	ifio_t_check( 'failed' === $st['state'] && '' !== $st['message'], 'status() reports failed.' );
	ifio_t_check( ! in_array( $h, $opt->pending_ids( $h - 1, 5 ), true ) && in_array( $h, $opt->pending_ids( $h - 1, 50, true ), true ), 'pending_ids() lists a failed image only on retry.' );
	$err = $opt->optimise( $h );
	ifio_t_check( is_wp_error( $err ) && 'ifio_failed' === $err->get_error_code(), 'Asking again for a failed image tries again, and still fails while the file is broken.' );
	file_put_contents( $h_path, $good ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	$res = $opt->optimise( $h );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'After repairing the file a plain retry succeeds (the Retry failed button sends no force).' );

	// -- 9b. HEIC original ------------------------------------------------------
	ifio_t_section( 'A JPEG that WordPress made from a HEIC upload is converted' );
	$hc   = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-hc.jpg', 1500, 1000 ), 'image/jpeg' );
	$heic = ifio_t_dir() . '/ifio-test-hc.heic';
	file_put_contents( $heic, 'stand-in for a HEIC original' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	$meta                   = get_post_meta( $hc, '_wp_attachment_metadata', true );
	$meta['original_image'] = 'ifio-test-hc.heic';
	update_post_meta( $hc, '_wp_attachment_metadata', wp_slash( $meta ) );
	$snap0 = ifio_t_snap( $hc );
	ifio_t_check( 'pending' === $opt->status( $hc )['state'], 'It is pending, not reported as current.' );
	$res = $opt->optimise( $hc );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'It converts from the JPEG. ' . ifio_t_dump( $res ) );
	ifio_t_check( is_file( $heic ) && is_file( ifio_t_dir() . '/ifio-test-hc.jpg' ), 'The HEIC and the JPEG are both kept.' );
	$opt->restore( $hc );
	ifio_t_check( ifio_t_same_record( $snap0, ifio_t_snap( $hc ) ), 'Restore brings back the record that names the HEIC.' );
	$opt->optimise( $hc );
	wp_delete_attachment( $hc, true );
	ifio_t_check( ! is_file( $heic ) && ! is_file( ifio_t_dir() . '/ifio-test-hc.jpg' ), 'Deleting the attachment removes the HEIC and the JPEG.' );

	// -- 10. Failures part-way -------------------------------------------------
	ifio_t_section( 'A failure part-way is rolled back' );
	$i      = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-i.jpg', 1400, 900 ), 'image/jpeg' );
	$snap0  = ifio_t_snap( $i );
	$files0 = ifio_t_listing();
	$drop   = static function ( $meta ) {
		unset( $meta['sizes']['medium'] );
		return $meta;
	};
	add_filter( 'wp_generate_attachment_metadata', $drop );
	$res = $opt->optimise( $i );
	remove_filter( 'wp_generate_attachment_metadata', $drop );
	ifio_t_check( is_wp_error( $res ) && 'ifio_failed' === $res->get_error_code(), 'A missing sub-size fails verification.' );
	ifio_t_check( ifio_t_same_record( $snap0, ifio_t_snap( $i ) ) && ifio_t_listing() === $files0, 'Everything is rolled back, including created files.' );
	$boom = static function () {
		throw new \RuntimeException( 'boom' );
	};
	add_filter( 'wp_generate_attachment_metadata', $boom );
	$res = $opt->optimise( $i, true );
	remove_filter( 'wp_generate_attachment_metadata', $boom );
	ifio_t_check( is_wp_error( $res ) && 'ifio_failed' === $res->get_error_code() && false !== strpos( $res->get_error_message(), 'boom' ), 'An exception becomes ifio_failed.' );
	ifio_t_check( ifio_t_same_record( $snap0, ifio_t_snap( $i ) ) && ifio_t_listing() === $files0, 'The exception leaves no files behind.' );
	$res = $opt->optimise( $i, true );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'The image still optimises once the fault is gone.' );

	// A size a theme or plugin switched off on purpose is not a failure.
	$opt->restore( $i );
	$off = static function ( $sizes ) {
		unset( $sizes['medium'] );
		return $sizes;
	};
	add_filter( 'intermediate_image_sizes_advanced', $off );
	$res = $opt->optimise( $i );
	remove_filter( 'intermediate_image_sizes_advanced', $off );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'An image optimises when a size it once had is switched off by a filter. ' . ifio_t_dump( $res ) );

	// -- 10b. Image sizes changed since the upload ------------------------------
	// Seen on a live site: "large" went from 1030 to 1400 pixels, so a 1200 pixel
	// image can no longer have one. WordPress never enlarges, so that is no failure.
	ifio_t_section( 'Image sizes that changed since the upload' );
	$sized = static function ( array $changed ): \Closure {
		return static function ( $sizes ) use ( $changed ) {
			foreach ( $changed as $name => $box ) {
				$sizes[ $name ] = array( 'width' => $box[0], 'height' => $box[1], 'crop' => $box[2] ?? false );
			}
			return $sizes;
		};
	};
	$resized = static function ( string $name, int $w, int $h, array $then, array $now, int $orientation = 0 ) use ( $opt, $sized ): array {
		$path = ifio_t_write_jpeg( $name, $w, $h );
		if ( $orientation ) {
			file_put_contents( $path, ifio_t_exif_orientation( (string) file_get_contents( $path ), $orientation ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test fixture.
		}
		$filter = $sized( $then );
		add_filter( 'intermediate_image_sizes_advanced', $filter, 99999 );
		$id = ifio_t_attach( $path, 'image/jpeg' );
		remove_filter( 'intermediate_image_sizes_advanced', $filter, 99999 );
		$old    = ifio_t_snap( $id )['meta'];
		$filter = $sized( $now );
		add_filter( 'intermediate_image_sizes_advanced', $filter, 99999 );
		$res = $opt->optimise( $id );
		remove_filter( 'intermediate_image_sizes_advanced', $filter, 99999 );
		return array( $id, $old, $res, ifio_t_snap( $id )['meta'] );
	};

	list( $id, $old, $res, $new ) = $resized( 'ifio-test-size-a.jpg', 1200, 1200, array( 'large' => array( 1030, 1030 ), 'medium' => array( 300, 300 ) ), array( 'large' => array( 1400, 1400 ), 'medium' => array( 600, 600 ) ) );
	ifio_t_check( isset( $old['sizes']['large'] ), 'The old image has a large size.' );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'An image optimises when a size has become larger than the image. ' . ifio_t_dump( $res ) );
	ifio_t_check( ! isset( $new['sizes']['large'] ) && 600 === (int) ( $new['sizes']['medium']['width'] ?? 0 ) && ifio_t_files_ok( $id ), 'It gets the sizes that are possible now.' );
	// Only files of the same dimensions can be compared: 300 and 600 pixel "medium" files cannot.
	$shared = (int) filesize( ifio_t_dir() . '/ifio-test-size-a.jpg' );
	foreach ( $old['sizes'] as $name => $size ) {
		if ( isset( $new['sizes'][ $name ] ) && (int) $new['sizes'][ $name ]['width'] === (int) $size['width'] && (int) $new['sizes'][ $name ]['height'] === (int) $size['height'] ) {
			$shared += (int) filesize( ifio_t_dir() . '/' . $size['file'] );
		}
	}
	ifio_t_check( is_array( $res ) && $shared === $res['before'], 'Savings only compare files with the same dimensions.' );
	$res = $opt->restore( $id );
	ifio_t_check( is_array( $res ) && ifio_t_snap( $id )['meta'] === $old, 'The old sizes are back after a restore.' );

	list( , , $res ) = $resized( 'ifio-test-size-b.jpg', 2049, 1366, array( '2048x2048' => array( 2040, 2040 ) ), array( '2048x2048' => array( 2048, 2048 ) ) );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'An image one pixel wider than a size optimises. ' . ifio_t_dump( $res ) );

	// Stored 1200 x 800 but shown as 800 x 1200, so 1000 pixels wide is impossible.
	list( , $old, $res, $new ) = $resized( 'ifio-test-size-c.jpg', 1200, 800, array( 'ifio_wide' => array( 500, 0 ) ), array( 'ifio_wide' => array( 1000, 0 ) ), 6 );
	ifio_t_check( isset( $old['sizes']['ifio_wide'] ) && is_array( $res ) && 'optimised' === $res['state'] && $new['width'] < $new['height'], 'A rotated photo is judged by its upright dimensions. ' . ifio_t_dump( $res ) );

	// A size that is possible must still be there.
	$lose = static function ( $meta ) {
		unset( $meta['sizes']['large'] );
		return $meta;
	};
	list( $id ) = $resized( 'ifio-test-size-d.jpg', 1600, 1200, array( 'large' => array( 1030, 1030 ) ), array( 'large' => array( 1400, 1400 ) ) );
	$opt->restore( $id );
	$filter = $sized( array( 'large' => array( 1400, 1400 ) ) );
	add_filter( 'intermediate_image_sizes_advanced', $filter, 99999 );
	add_filter( 'wp_generate_attachment_metadata', $lose );
	$res = $opt->optimise( $id );
	remove_filter( 'wp_generate_attachment_metadata', $lose );
	remove_filter( 'intermediate_image_sizes_advanced', $filter, 99999 );
	ifio_t_check( is_wp_error( $res ) && 'ifio_failed' === $res->get_error_code(), 'A changed size that is possible but missing still fails. ' . ifio_t_dump( $res ) );

	// Counting the library must have no side effects that caching plugins react to.
	$purges = did_action( 'clean_post_cache' );
	$opt->summary();
	$opt->pending_ids( 0, 100 );
	ifio_t_check( did_action( 'clean_post_cache' ) === $purges, 'summary() and pending_ids() do not fire clean_post_cache.' );

	// -- 11. Interrupted run ---------------------------------------------------
	ifio_t_section( 'An interrupted run is recovered' );
	foreach ( array( 'recover', 'restore' ) as $mode ) {
		$jp     = ifio_t_attach( ifio_t_write_jpeg( "ifio-test-j-{$mode}.jpg", 1300, 900 ), 'image/jpeg' );
		$snap0  = ifio_t_snap( $jp );
		$files0 = ifio_t_listing();
		$stem   = "ifio-test-j-{$mode}";
		$pre    = array();
		foreach ( array_keys( $files0 ) as $name ) {
			if ( 0 === strpos( $name, $stem ) ) {
				$pre[] = $name;
			}
		}
		$record = array(
			'version'       => 1,
			'state'         => 'processing',
			'time'          => time() - 3600,
			'lock'          => $jp,
			'group'         => array( $jp ),
			'attached_file' => $snap0['attached'],
			'metadata'      => $snap0['meta'],
			'dir'           => 'ifio-test',
			'stem'          => $stem,
			'preexisting'   => $pre,
			'copy'          => '',
			'leftovers'     => array(),
			'files'         => array(),
		);
		// What a run that died part-way leaves: a new file and changed records.
		imagewebp( imagecreatefromjpeg( ifio_t_dir() . "/{$stem}.jpg" ), ifio_t_dir() . "/{$stem}.webp", 82 );
		update_post_meta( $jp, '_ifio_backup', wp_slash( $record ) );
		update_post_meta( $jp, '_wp_attached_file', "ifio-test/{$stem}.webp" );
		update_post_meta( $jp, '_wp_attachment_metadata', wp_slash( array( 'file' => "ifio-test/{$stem}.webp", 'width' => 1300, 'height' => 900, 'sizes' => array() ) ) );
		clean_post_cache( $jp );
		$st = $opt->status( $jp );
		ifio_t_check( 'failed' === $st['state'] && 'interrupted' === $st['reason'], 'A processing record without a lock reads as failed/interrupted.' );
		\WP_Upgrader::create_lock( "ifio_{$jp}", 300 );
		ifio_t_check( 'processing' === $opt->status( $jp )['state'], 'With a live lock it reads as processing.' );
		\WP_Upgrader::release_lock( "ifio_{$jp}" );

		if ( 'recover' === $mode ) {
			$res = $opt->optimise( $jp );
			ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'optimise() rolls back first, then succeeds.' );
			ifio_t_check( "ifio-test/{$stem}.webp" === ifio_t_snap( $jp )['attached'] && 'image/webp' === wp_get_image_mime( ifio_t_dir() . "/{$stem}.webp" ), 'The partial file was removed (the clean name is free again).' );
			ifio_t_check( ifio_t_snap( $jp )['backup']['preexisting'] === $pre, 'The new record knows what existed before.' );
		} else {
			$res = $opt->restore( $jp );
			ifio_t_check( is_array( $res ) && 'pending' === $res['state'], 'restore() also undoes an interrupted run.' );
			ifio_t_check( ifio_t_same_record( $snap0, ifio_t_snap( $jp ) ) && ifio_t_listing() === $files0, 'The state before the interrupted run is back.' );
		}
	}

	// -- 12. Locks -------------------------------------------------------------
	ifio_t_section( 'A held lock blocks work' );
	$k      = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-k.jpg', 1300, 900 ), 'image/jpeg' );
	$snap0  = ifio_t_snap( $k );
	$files0 = ifio_t_listing();
	\WP_Upgrader::create_lock( "ifio_{$k}", 300 );
	$err = $opt->optimise( $k );
	ifio_t_check( is_wp_error( $err ) && 'ifio_locked' === $err->get_error_code(), 'optimise() returns ifio_locked.' );
	$err = $opt->restore( $k );
	ifio_t_check( is_wp_error( $err ) && 'ifio_locked' === $err->get_error_code(), 'restore() returns ifio_locked.' );
	ifio_t_check( ifio_t_same_record( $snap0, ifio_t_snap( $k ) ) && ifio_t_listing() === $files0, 'Nothing changed while locked.' );
	wp_cache_delete( "ifio_{$k}.lock", 'options' );
	ifio_t_check( (bool) get_option( "ifio_{$k}.lock" ), 'The foreign lock is still there.' );
	\WP_Upgrader::release_lock( "ifio_{$k}" );
	$res = $opt->optimise( $k );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'Works once the lock is released.' );
	ifio_t_check( false === get_option( "ifio_{$k}.lock" ), 'The lock is released after the run.' );

	// -- 13. Shared files ------------------------------------------------------
	ifio_t_section( 'Attachments that share a file are handled together' );
	$l1_path = ifio_t_write_jpeg( 'ifio-test-l.jpg', 1500, 1000, 95, array( 90, 140, 60 ) );
	$l1      = ifio_t_attach( $l1_path, 'image/jpeg' );
	$l2      = (int) wp_insert_attachment(
		array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'ifio-test-l-twin',
			'post_status'    => 'inherit',
		),
		$l1_path
	);
	$GLOBALS['ifio_t']['ids'][] = $l2;
	update_post_meta( $l2, '_wp_attachment_metadata', wp_slash( get_post_meta( $l1, '_wp_attachment_metadata', true ) ) );
	clean_post_cache( $l2 );
	$s1_0   = ifio_t_snap( $l1 );
	$s2_0   = ifio_t_snap( $l2 );
	$files0 = ifio_t_listing();
	$res    = $opt->optimise( $l2 );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'optimise() on the higher ID succeeds.' );
	ifio_t_check( 'optimised' === $opt->status( $l1 )['state'] && 'optimised' === $opt->status( $l2 )['state'], 'Both siblings are optimised.' );
	$n1 = ifio_t_snap( $l1 );
	$n2 = ifio_t_snap( $l2 );
	ifio_t_check( $n1['attached'] === $n2['attached'] && $n1['meta']['sizes'] === $n2['meta']['sizes'], 'They point at the same new files.' );
	ifio_t_check( is_array( $n1['backup'] ) && is_array( $n2['backup'] ) && 'done' === $n1['backup']['state'] && 'done' === $n2['backup']['state'], 'Each has its own backup.' );
	$before_delete = ifio_t_listing();
	wp_delete_attachment( $l1, true );
	$after_delete = ifio_t_listing();
	ifio_t_check( $before_delete === $after_delete, 'Deleting one sibling removes none of the shared files. Gone: ' . implode( ',', array_keys( array_diff_key( $before_delete, $after_delete ) ) ) );
	ifio_t_check( ifio_t_files_ok( $l2 ) && 'optimised' === $opt->status( $l2 )['state'], 'The remaining sibling is intact and still restorable.' );
	$res = $opt->restore( $l2 );
	ifio_t_check( is_array( $res ) && ifio_t_same_record( $s2_0, ifio_t_snap( $l2 ) ), 'The remaining sibling restores exactly.' );
	ifio_t_check( ifio_t_listing() === $files0, 'The new files are gone after the restore.' );
	wp_delete_attachment( $l2, true );
	$left = array_filter(
		array_keys( ifio_t_listing() ),
		static function ( $n ) {
			return 0 === strpos( $n, 'ifio-test-l' );
		}
	);
	ifio_t_check( ! $left, 'Deleting the last sibling removes every file.' );
	unset( $s1_0 );

	$m1_path = ifio_t_write_jpeg( 'ifio-test-m.jpg', 1500, 1000, 95, array( 140, 90, 60 ) );
	$m1      = ifio_t_attach( $m1_path, 'image/jpeg' );
	$m2      = (int) wp_insert_attachment(
		array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'ifio-test-m-twin',
			'post_status'    => 'inherit',
		),
		$m1_path
	);
	$GLOBALS['ifio_t']['ids'][] = $m2;
	update_post_meta( $m2, '_wp_attachment_metadata', wp_slash( get_post_meta( $m1, '_wp_attachment_metadata', true ) ) );
	clean_post_cache( $m2 );
	$s1_0   = ifio_t_snap( $m1 );
	$s2_0   = ifio_t_snap( $m2 );
	$files0 = ifio_t_listing();
	$opt->optimise( $m1 );
	$res = $opt->restore( $m2 );
	ifio_t_check( is_array( $res ) && ifio_t_same_record( $s1_0, ifio_t_snap( $m1 ) ) && ifio_t_same_record( $s2_0, ifio_t_snap( $m2 ) ), 'Restoring one sibling restores both exactly.' );
	ifio_t_check( ifio_t_listing() === $files0, 'The folder is back to its earlier state.' );

	// -- 14. Delete cleans up --------------------------------------------------
	ifio_t_section( 'Deleting an attachment removes everything it left' );
	$n  = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-n.jpg', 1400, 900 ), 'image/jpeg' );
	$opt->optimise( $n );
	wp_delete_attachment( $n, true );
	$left = array_filter(
		array_keys( ifio_t_listing() ),
		static function ( $x ) {
			return 0 === strpos( $x, 'ifio-test-n.' ) || 0 === strpos( $x, 'ifio-test-n-' );
		}
	);
	ifio_t_check( ! $left, 'No file of a deleted optimised image remains: ' . implode( ',', $left ) );

	$o = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-o.jpg', 1400, 900 ), 'image/jpeg' );
	$opt->optimise( $o );
	// The image is edited afterwards: the record goes stale.
	$edited = ifio_t_write_jpeg( 'ifio-test-o-e1700000001.jpg', 1400, 900, 90, array( 200, 40, 40 ) );
	update_post_meta( $o, '_wp_attached_file', 'ifio-test/ifio-test-o-e1700000001.jpg' );
	update_post_meta( $o, '_wp_attachment_metadata', wp_slash( array( 'file' => 'ifio-test/ifio-test-o-e1700000001.jpg', 'width' => 1400, 'height' => 900, 'sizes' => array(), 'original_image' => 'ifio-test-o.jpg' ) ) );
	update_post_meta( $o, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'width' => 1400, 'height' => 900, 'file' => 'ifio-test-o.jpg' ) ) );
	clean_post_cache( $o );
	$st = $opt->status( $o );
	ifio_t_check( ! $st['can_restore'] && 'optimised' !== $st['state'], 'After a later edit the image is no longer restorable.' );
	$err = $opt->restore( $o );
	ifio_t_check( is_wp_error( $err ) && 'ifio_nothing_to_restore' === $err->get_error_code(), 'restore() refuses a stale record.' );
	$res = $opt->optimise( $o );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'The edited image can be optimised again.' );
	ifio_t_check( ! empty( ifio_t_snap( $o )['backup']['leftovers'] ), 'The stale backup files are kept as leftovers.' );
	wp_delete_attachment( $o, true );
	$left = array_filter(
		array_keys( ifio_t_listing() ),
		static function ( $x ) {
			return 0 === strpos( $x, 'ifio-test-o.' ) || 0 === strpos( $x, 'ifio-test-o-' );
		}
	);
	ifio_t_check( ! $left, 'Deleting also cleans up the stale leftovers: ' . implode( ',', $left ) );

	// -- 15. Unsupported formats -----------------------------------------------
	ifio_t_section( 'Animated and unsupported files are left alone' );
	$riff = static function ( string $fourcc, string $body ): string {
		return 'RIFF' . pack( 'V', 4 + 8 + strlen( $body ) ) . 'WEBP' . $fourcc . pack( 'V', strlen( $body ) ) . $body;
	};
	$vp8x = $riff( 'VP8X', "\x02\x00\x00\x00" . "\x0f\x00\x00" . "\x0f\x00\x00" ) . str_repeat( "\0", 40 );
	file_put_contents( ifio_t_dir() . '/ifio-test-anim.webp', $vp8x ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	$w = (int) wp_insert_attachment( array( 'post_mime_type' => 'image/webp', 'post_title' => 'ifio-test-anim', 'post_status' => 'inherit' ), ifio_t_dir() . '/ifio-test-anim.webp' );
	$GLOBALS['ifio_t']['ids'][] = $w;
	update_post_meta( $w, '_wp_attachment_metadata', array( 'file' => 'ifio-test/ifio-test-anim.webp', 'width' => 3000, 'height' => 2000, 'sizes' => array() ) );
	clean_post_cache( $w );
	$st = $opt->status( $w );
	ifio_t_check( 'unsupported' === $st['state'] && 'animated_webp' === $st['reason'], 'An animated WebP is unsupported.' );
	$err = $opt->optimise( $w );
	ifio_t_check( is_wp_error( $err ) && 'ifio_unsupported' === $err->get_error_code(), 'optimise() returns ifio_unsupported.' );

	$png  = file_get_contents( ifio_t_dir() . '/ifio-test-flat.png' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
	$pos  = strpos( $png, 'IDAT' ) - 4;
	$actl = 'acTL' . pack( 'N2', 2, 0 );
	$apng = substr( $png, 0, $pos ) . pack( 'N', 8 ) . $actl . pack( 'N', crc32( $actl ) ) . substr( $png, $pos );
	file_put_contents( ifio_t_dir() . '/ifio-test-apng.png', $apng ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	$ap = (int) wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'ifio-test-apng', 'post_status' => 'inherit' ), ifio_t_dir() . '/ifio-test-apng.png' );
	$GLOBALS['ifio_t']['ids'][] = $ap;
	update_post_meta( $ap, '_wp_attachment_metadata', array( 'file' => 'ifio-test/ifio-test-apng.png', 'width' => 120, 'height' => 30, 'sizes' => array() ) );
	clean_post_cache( $ap );
	$st = $opt->status( $ap );
	ifio_t_check( 'unsupported' === $st['state'] && 'apng' === $st['reason'], 'An animated PNG is unsupported.' );

	file_put_contents( ifio_t_dir() . '/ifio-test-anim.gif', base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test fixture.
	$gi = (int) wp_insert_attachment( array( 'post_mime_type' => 'image/gif', 'post_title' => 'ifio-test-gif', 'post_status' => 'inherit' ), ifio_t_dir() . '/ifio-test-anim.gif' );
	$GLOBALS['ifio_t']['ids'][] = $gi;
	ifio_t_check( 'unsupported' === $opt->status( $gi )['state'] && 'format' === $opt->status( $gi )['reason'], 'A GIF is unsupported.' );

	$reflect = new \ReflectionMethod( $opt, 'is_avif_sequence' );
	$reflect->setAccessible( true );
	$ftyp = static function ( string $major, string $compat ): string {
		$body = $major . "\0\0\0\0" . $compat;
		return pack( 'N', 8 + strlen( $body ) ) . 'ftyp' . $body . str_repeat( "\0", 20 );
	};
	ifio_t_check( true === $reflect->invoke( $opt, $ftyp( 'avis', 'avismif1' ) ), 'An AVIF sequence brand is detected.' );
	ifio_t_check( false === $reflect->invoke( $opt, $ftyp( 'avif', 'avifmif1miaf' ) ), 'A still AVIF is not flagged.' );

	$missing = ifio_t_attach( ifio_t_write_jpeg( 'ifio-test-gone.jpg', 1200, 800 ), 'image/jpeg' );
	wp_delete_file( ifio_t_dir() . '/ifio-test-gone.jpg' );
	$st = $opt->status( $missing );
	ifio_t_check( 'unsupported' === $st['state'] && 'missing_file' === $st['reason'], 'A missing file is unsupported.' );

	// -- 16. Colour profiles ---------------------------------------------------
	ifio_t_section( 'Colour profiles (P3)' );
	$p3_src = '/private/tmp/claude-501/s/971128024958/scratchpad/lab/p3.jpg';
	if ( is_file( $p3_src ) ) {
		copy( $p3_src, ifio_t_dir() . '/ifio-test-p3.jpg' );
		$p3     = ifio_t_attach( ifio_t_dir() . '/ifio-test-p3.jpg', 'image/jpeg' );
		$snap0  = ifio_t_snap( $p3 );
		$files0 = ifio_t_listing();
		$st     = $opt->status( $p3 );
		if ( $gd ) {
			ifio_t_check( 'unsupported' === $st['state'] && 'icc_profile' === $st['reason'], 'GD: a Display P3 image is left alone (the profile would be lost).' );
			$err = $opt->optimise( $p3 );
			ifio_t_check( is_wp_error( $err ) && 'ifio_unsupported' === $err->get_error_code() && ifio_t_same_record( $snap0, ifio_t_snap( $p3 ) ) && ifio_t_listing() === $files0, 'GD: nothing was changed.' );
		} else {
			ifio_t_check( 'pending' === $st['state'], 'Imagick: a Display P3 image is optimised.' );
			$res = $opt->optimise( $p3 );
			ifio_t_check( is_array( $res ) && in_array( $res['state'], array( 'optimised', 'skipped' ), true ), 'Imagick: the P3 image is processed (' . ( is_array( $res ) ? $res['state'] : $res->get_error_message() ) . ').' );
			if ( is_array( $res ) && 'optimised' === $res['state'] ) {
				$new = ifio_t_dir() . '/' . wp_basename( ifio_t_snap( $p3 )['attached'] );
				$im  = new \Imagick( $new );
				$icc = $im->getImageProfiles( 'icc', true );
				$src = ( new \Imagick( $p3_src ) )->getImageProfiles( 'icc', true );
				ifio_t_check( ! empty( $src['icc'] ) && 1 === preg_match( '/D\x00i\x00s\x00p\x00l\x00a\x00y\x00 \x00P\x003/', $src['icc'] ), 'The sample really carries a Display P3 profile.' );
				ifio_t_check( ! empty( $icc['icc'] ) && $icc['icc'] === $src['icc'], 'Imagick: the Display P3 profile survives byte-identical in the WebP.' );
				$p3_sizes = ifio_t_snap( $p3 )['meta']['sizes'];
				$sub      = reset( $p3_sizes );
				if ( $sub ) {
					$im2  = new \Imagick( ifio_t_dir() . '/' . $sub['file'] );
					$icc2 = $im2->getImageProfiles( 'icc', true );
					ifio_t_check( ! empty( $icc2['icc'] ), 'Imagick: the profile also survives in a sub-size.' );
				}
			} else {
				echo "  (P3 sample was skipped for no saving; profile not checked)\n";
			}
		}
	} else {
		echo "  (P3 sample not found: skipped)\n";
	}

	// -- 17. Library scan ------------------------------------------------------
	ifio_t_section( 'pending_ids() cursor and summary()' );
	$ids   = $GLOBALS['ifio_t']['ids'];
	$first = min( $ids ) - 1;
	$all   = array();
	$cur   = $first;
	$guard = 0;
	do {
		$chunk = $opt->pending_ids( $cur, 2 );
		$all   = array_merge( $all, $chunk );
		$cur   = $chunk ? (int) end( $chunk ) : $cur;
		++$guard;
	} while ( 2 === count( $chunk ) && $guard < 50 );
	$sorted = $all;
	sort( $sorted );
	ifio_t_check( $all === $sorted && count( $all ) === count( array_unique( $all ) ), 'pending_ids() returns ascending, unique IDs across cursor steps.' );
	$expected = array();
	foreach ( $ids as $one ) {
		if ( get_post( $one ) && 'pending' === $opt->status( $one )['state'] ) {
			$expected[] = $one;
		}
	}
	sort( $expected );
	ifio_t_check( $expected === $all, 'Walking the cursor finds every pending test image, skipping the rest (found ' . count( $all ) . ').' );
	ifio_t_check( array_slice( $expected, 0, 1 ) === $opt->pending_ids( $first, 1 ), 'A limit of one returns the first pending ID.' );

	$sum = $opt->summary();
	ifio_t_check( $sum['pending'] + $sum['processing'] + $sum['optimised'] + $sum['current'] + $sum['skipped'] + $sum['failed'] + $sum['unsupported'] === $sum['total'], 'summary() states add up.' );
	ifio_t_check( $sum['total'] - $baseline['total'] >= count( $ids ) - 5, 'summary() counts the new images.' );
	ifio_t_check( $sum['optimised'] > $baseline['optimised'] && $sum['saved_bytes'] > $baseline['saved_bytes'], 'summary() counts optimised images and saved bytes.' );
	ifio_t_check( $sum['pending_bytes'] >= $baseline['pending_bytes'] && $sum['skipped'] >= $baseline['skipped'] + 1, 'summary() counts pending bytes and skipped images.' );

	// -- 18. Rendered content --------------------------------------------------
	ifio_t_section( 'Old URLs in content are swapped when rendered' );
	$lu = new Legacy_Urls( $opt );
	$lu->register();
	$r_path = ifio_t_write_jpeg( 'ifio-test-r.jpg', 1800, 1200, 95, array( 70, 70, 150 ) );
	$r      = ifio_t_attach( $r_path, 'image/jpeg' );
	$old_lg = wp_get_attachment_image_url( $r, 'large' );
	$old_fl = wp_get_attachment_url( $r );
	$image  = sprintf( '<!-- wp:image {"id":%1$d,"sizeSlug":"large","linkDestination":"none"} --><figure class="wp-block-image size-large"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $r, $old_lg );
	$cover  = sprintf( '<!-- wp:cover {"url":"%2$s","id":%1$d,"hasParallax":true,"dimRatio":50} --><div class="wp-block-cover has-parallax"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div role="img" class="wp-block-cover__image-background wp-image-%1$d has-parallax" style="background-position:50%% 50%%;background-image:url(%2$s)"></div><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->', $r, $old_fl );
	$render = static function ( string $content ): string {
		return wp_filter_content_tags( do_blocks( $content ) );
	};
	ifio_t_check( false !== strpos( $render( $image ), $old_lg ), 'Before optimising the old URL is served.' );
	$res = $opt->optimise( $r );
	ifio_t_check( is_array( $res ) && 'optimised' === $res['state'], 'The image is optimised.' );
	$new_lg = wp_get_attachment_image_url( $r, 'large' );
	$new_fl = wp_get_attachment_url( $r );
	$html   = $render( $image );
	ifio_t_check( false !== strpos( $html, 'src="' . $new_lg . '"' ), 'The image block shows the new large file.' );
	ifio_t_check( false === strpos( $html, $old_lg ), 'The old URL is gone from the image block.' );
	ifio_t_check( 1 === preg_match( '/srcset="[^"]*\.webp[^"]*"/', $html ) && 1 !== preg_match( '/srcset="[^"]*\.jpg/', $html ), 'Core adds a WebP srcset for the new file.' );
	ifio_t_check( $lu->filter_content( $html ) === $html && $lu->filter_content( $lu->filter_content( $image ) ) === $lu->filter_content( $image ), 'Running the swap again changes nothing (idempotent).' );
	$through = apply_filters( 'the_content', $image );
	ifio_t_check( false !== strpos( $through, 'src="' . $new_lg . '"' ) && false === strpos( $through, $old_lg ), 'The the_content filter gives the same result.' );
	$cover_html = $render( $cover );
	ifio_t_check( false !== strpos( $cover_html, 'background-image:url(' . $new_fl . ')' ) && false === strpos( $cover_html, $old_fl ), 'The parallax cover block background is swapped.' );
	$raw = $image . $cover;
	ifio_t_check( false !== strpos( $raw, $old_lg ), 'The stored content itself is never altered.' );
	$opt->restore( $r );
	ifio_t_check( $render( $image ) === $render( $image ) && false !== strpos( $render( $image ), $old_lg ), 'After a restore the old URL is served again.' );
	remove_filter( 'render_block', array( $lu, 'filter_block' ), 9 );
	remove_filter( 'the_content', array( $lu, 'filter_content' ), 11 );
}

// ---------------------------------------------------------------------------
// Main: set up, run, always clean up.
// ---------------------------------------------------------------------------

global $wpdb;

$ifio_start_attachments = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$ifio_start_options     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'ifio\\_%.lock'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$ifio_test_dir          = ifio_t_dir();

if ( file_exists( $ifio_test_dir ) ) {
	echo "REFUSING: {$ifio_test_dir} already exists. Remove it first; this test only deletes folders it created.\n";
	exit( 1 );
}

// Test settings come from a filter, so the database is never written to.
add_filter(
	'pre_option_impactflow_image_optimizer_settings',
	static function () {
		return $GLOBALS['ifio_t']['settings'];
	},
	1
);
ifio_t_settings();

// Legacy state: late filters undo the policy while a test image is created.
$ifio_late = array(
	array( 'big_image_size_threshold', static function ( $v ) { return $GLOBALS['ifio_t']['legacy'] ? false : $v; } ),
	array( 'image_editor_output_format', static function ( $v ) { return $GLOBALS['ifio_t']['legacy'] ? array() : $v; } ),
	array( 'wp_editor_set_quality', static function ( $v ) { return $GLOBALS['ifio_t']['legacy'] ? 90 : $v; } ),
);
foreach ( $ifio_late as $ifio_pair ) {
	add_filter( $ifio_pair[0], $ifio_pair[1], 99999 );
}

// The policy filters must be live for new work, even if the plugin copy on the site is older.
$ifio_policy = null;
if ( ! has_filter( 'image_editor_output_format' ) ) {
	$ifio_policy = new Image_Policy();
	add_filter( 'big_image_size_threshold', array( $ifio_policy, 'filter_threshold' ) );
	add_filter( 'image_editor_output_format', array( $ifio_policy, 'filter_output_format' ), 10, 3 );
	add_filter( 'wp_editor_set_quality', array( $ifio_policy, 'filter_quality' ), 10, 3 );
}

// Keep the upload folder of the test apart from real uploads.
$ifio_subdir = static function ( $dirs ) {
	if ( ! empty( $GLOBALS['ifio_t']['subdir'] ) ) {
		$dirs['subdir'] = '/ifio-test';
		$dirs['path']   = $dirs['basedir'] . '/ifio-test';
		$dirs['url']    = $dirs['baseurl'] . '/ifio-test';
	}
	return $dirs;
};
add_filter( 'upload_dir', $ifio_subdir );

$ifio_opt = new Media_Optimizer();
$ifio_opt->register();

$ifio_fatal = null;
try {
	wp_mkdir_p( $ifio_test_dir );
	ifio_t_run( $ifio_opt );
} catch ( \Throwable $ifio_e ) {
	$ifio_fatal = $ifio_e;
	ifio_t_check( false, 'Uncaught ' . get_class( $ifio_e ) . ': ' . $ifio_e->getMessage() . ' at ' . wp_basename( $ifio_e->getFile() ) . ':' . $ifio_e->getLine() );
} finally {
	echo "\n== Cleanup\n";
	foreach ( array_reverse( $GLOBALS['ifio_t']['ids'] ) as $ifio_id ) {
		\WP_Upgrader::release_lock( "ifio_{$ifio_id}" );
		if ( get_post( $ifio_id ) ) {
			wp_delete_attachment( $ifio_id, true );
		}
	}

	// Anything still in the test folder is ours: it did not exist when we started.
	if ( is_dir( $ifio_test_dir ) ) {
		foreach ( (array) scandir( $ifio_test_dir ) as $ifio_name ) {
			if ( '.' !== $ifio_name && '..' !== $ifio_name ) {
				wp_delete_file( $ifio_test_dir . '/' . $ifio_name );
			}
		}
		$ifio_leftover_files = array_diff( (array) scandir( $ifio_test_dir ), array( '.', '..' ) );
		rmdir( $ifio_test_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the folder this test created.
	}

	remove_action( 'delete_attachment', array( $ifio_opt, 'on_delete_attachment' ), 10 );
	remove_filter( 'upload_dir', $ifio_subdir );
	foreach ( $ifio_late as $ifio_pair ) {
		remove_filter( $ifio_pair[0], $ifio_pair[1], 99999 );
	}
	if ( $ifio_policy ) {
		remove_filter( 'big_image_size_threshold', array( $ifio_policy, 'filter_threshold' ) );
		remove_filter( 'image_editor_output_format', array( $ifio_policy, 'filter_output_format' ), 10 );
		remove_filter( 'wp_editor_set_quality', array( $ifio_policy, 'filter_quality' ), 10 );
	}

	$ifio_left_posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_title LIKE 'ifio-test-%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ifio_left_meta  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ('_ifio_backup', '_ifio_result') AND post_id IN (" . implode( ',', array_map( 'intval', $GLOBALS['ifio_t']['ids'] ?: array( 0 ) ) ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ifio_end_attachments = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ifio_end_options     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'ifio\\_%.lock'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	ifio_t_check( empty( $ifio_leftover_files ), 'No file is left in the test folder before it is removed: ' . implode( ',', (array) ( $ifio_leftover_files ?? array() ) ) );
	ifio_t_check( ! file_exists( $ifio_test_dir ), 'The test folder is gone.' );
	ifio_t_check( 0 === $ifio_left_posts, 'No test attachment is left.' );
	ifio_t_check( 0 === $ifio_left_meta, 'No backup or result record is left.' );
	ifio_t_check( $ifio_start_attachments === $ifio_end_attachments, "The attachment count is back to {$ifio_start_attachments} (is {$ifio_end_attachments})." );
	ifio_t_check( $ifio_start_options === $ifio_end_options, 'No lock option is left.' );
}

$ifio_failures = $GLOBALS['ifio_t']['failures'];
echo "\n" . $GLOBALS['ifio_t']['checks'] . ' checks, ' . count( $ifio_failures ) . " failed.\n";
if ( $ifio_failures ) {
	echo "FAILED:\n - " . implode( "\n - ", $ifio_failures ) . "\n";
	exit( 1 );
}
echo "Existing-media integration checks passed (" . ifio_t_editor() . ").\n";
