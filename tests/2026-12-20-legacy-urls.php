<?php
/**
 * Standalone checks for the legacy-URL mapping (no WordPress needed).
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace ImpactFlow\Image_Optimizer;

define( 'ABSPATH', __DIR__ );

require_once dirname( __DIR__ ) . '/includes/class-legacy-urls.php';

/**
 * Fail with a useful message.
 */
function ifio_url_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Assert that a URL maps to an expected value, and that mapping again changes nothing.
 */
function ifio_url_expect( string $expected, string $url, array $old, array $new, string $message, string $base = '' ): void {
	$got = Legacy_Urls::map_url( $url, $old, $new, $base );
	ifio_url_assert( $expected === $got, "{$message} (expected {$expected}, got {$got})" );
	ifio_url_assert( $got === Legacy_Urls::map_url( $got, $old, $new, $base ), "{$message}: mapping twice must change nothing" );
}

$old = array(
	'file'           => '2026/01/photo-scaled.jpg',
	'width'          => 2560,
	'height'         => 1440,
	'original_image' => 'photo.jpg',
	'sizes'          => array(
		'thumbnail' => array( 'file' => 'photo-150x150.jpg', 'width' => 150, 'height' => 150, 'mime-type' => 'image/jpeg' ),
		'medium'    => array( 'file' => 'photo-300x169.jpg', 'width' => 300, 'height' => 169, 'mime-type' => 'image/jpeg' ),
		'large'     => array( 'file' => 'photo-1024x576.jpg', 'width' => 1024, 'height' => 576, 'mime-type' => 'image/jpeg' ),
		'odd'       => array( 'file' => 'photo-777x433.jpg', 'width' => 777, 'height' => 433, 'mime-type' => 'image/jpeg' ),
	),
);
$new = array(
	'file'           => '2026/01/photo-opt-scaled.webp',
	'width'          => 2560,
	'height'         => 1440,
	'original_image' => 'photo.jpg',
	'sizes'          => array(
		'thumbnail' => array( 'file' => 'photo-opt-150x150.webp', 'width' => 150, 'height' => 150, 'mime-type' => 'image/webp' ),
		'medium'    => array( 'file' => 'photo-opt-300x168.webp', 'width' => 300, 'height' => 168, 'mime-type' => 'image/webp' ),
		'large'     => array( 'file' => 'photo-opt-1024x576.webp', 'width' => 1024, 'height' => 576, 'mime-type' => 'image/webp' ),
	),
);

$dir = 'https://example.test/wp-content/uploads/2026/01/';

ifio_url_expect( $dir . 'photo-opt-scaled.webp', $dir . 'photo-scaled.jpg', $old, $new, 'The old full size maps to the new full size' );
ifio_url_expect( $dir . 'photo-opt-scaled.webp', $dir . 'photo.jpg', $old, $new, 'The old original maps to the new full size' );
ifio_url_expect( $dir . 'photo-opt-150x150.webp', $dir . 'photo-150x150.jpg', $old, $new, 'A sub-size maps to the same dimensions' );
ifio_url_expect( $dir . 'photo-opt-300x168.webp', $dir . 'photo-300x169.jpg', $old, $new, 'A sub-size maps within one pixel' );
ifio_url_expect( $dir . 'photo-777x433.jpg', $dir . 'photo-777x433.jpg', $old, $new, 'A sub-size without a match stays' );
ifio_url_expect( $dir . 'photo-opt-scaled.webp?ver=3#top', $dir . 'photo-scaled.jpg?ver=3#top', $old, $new, 'Query string and fragment are kept' );
ifio_url_expect( 'http://other.test/wp-content/uploads/2026/01/photo-opt-scaled.webp', 'http://other.test/wp-content/uploads/2026/01/photo-scaled.jpg', $old, $new, 'Another host and http are tolerated' );
ifio_url_expect( '//cdn.test/uploads/2026/01/photo-opt-scaled.webp', '//cdn.test/uploads/2026/01/photo-scaled.jpg', $old, $new, 'A protocol-relative URL keeps its prefix' );
ifio_url_expect( '/wp-content/uploads/2026/01/photo-opt-scaled.webp', '/wp-content/uploads/2026/01/photo-scaled.jpg', $old, $new, 'A root-relative URL is mapped' );
ifio_url_expect( '2026/01/photo-opt-scaled.webp', '2026/01/photo-scaled.jpg', $old, $new, 'A plain relative path is mapped' );
ifio_url_expect( 'https://example.test/media/2026/01/photo-opt-scaled.webp', 'https://example.test/media/2026/01/photo-scaled.jpg', $old, $new, 'A CDN-style prefix is kept' );

ifio_url_expect( 'https://example.test/wp-content/uploads/2025/12/photo-scaled.jpg', 'https://example.test/wp-content/uploads/2025/12/photo-scaled.jpg', $old, $new, 'The same name in another directory is not touched' );
ifio_url_expect( $dir . 'xphoto-scaled.jpg', $dir . 'xphoto-scaled.jpg', $old, $new, 'A longer file name that merely ends alike is not touched' );
ifio_url_expect( $dir . 'photo-opt-scaled.webp', $dir . 'photo-opt-scaled.webp', $old, $new, 'A URL that is already new is not touched' );
ifio_url_expect( 'https://example.test/uploads/2026/01/photo-scaled.jpg', 'https://example.test/uploads/2026/01/photo-scaled.jpg', $old, $new, 'A path outside the uploads base is not touched', '/wp-content/uploads' );
ifio_url_expect( $dir . 'photo-opt-scaled.webp', $dir . 'photo-scaled.jpg', $old, $new, 'A path inside the uploads base is mapped', '/wp-content/uploads' );
ifio_url_expect( 'not a url at all', 'not a url at all', $old, $new, 'Garbage is returned as it is' );
ifio_url_expect( '', '', $old, $new, 'An empty URL is returned as it is' );
ifio_url_assert( 'x.jpg' === Legacy_Urls::map_url( 'x.jpg', array(), $new ), 'Empty old metadata must not map anything.' );

// A percent-encoded name is compared decoded and written back encoded.
$old_space = array( 'file' => '2026/01/my photo.jpg', 'sizes' => array() );
$new_space = array( 'file' => '2026/01/my photo.webp', 'sizes' => array() );
ifio_url_expect( 'https://example.test/uploads/2026/01/my%20photo.webp', 'https://example.test/uploads/2026/01/my%20photo.jpg', $old_space, $new_space, 'An encoded name is matched' );

// A new size file that the old record shares a name with must not loop or change.
$same = array( 'file' => '2026/01/a.webp', 'sizes' => array() );
ifio_url_expect( $dir . 'a.webp', $dir . 'a.webp', $same, $same, 'Identical old and new metadata map nothing' );

// srcset: every candidate is mapped, descriptors survive, unknown candidates stay.
$srcset = $dir . 'photo-300x169.jpg 300w, ' . $dir . 'photo-1024x576.jpg 1024w, ' . $dir . 'photo-777x433.jpg 777w, ' . $dir . 'photo-scaled.jpg 2560w';
$want   = $dir . 'photo-opt-300x168.webp 300w, ' . $dir . 'photo-opt-1024x576.webp 1024w, ' . $dir . 'photo-777x433.jpg 777w, ' . $dir . 'photo-opt-scaled.webp 2560w';
ifio_url_assert( $want === Legacy_Urls::map_srcset( $srcset, $old, $new ), 'srcset candidates should be mapped one by one.' );
ifio_url_assert( $want === Legacy_Urls::map_srcset( $want, $old, $new ), 'Mapping a srcset twice must change nothing.' );

echo "Legacy URL mapping checks passed.\n";
