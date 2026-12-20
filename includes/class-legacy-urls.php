<?php
/**
 * Render-time URL swap for images optimised after they were inserted.
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace ImpactFlow\Image_Optimizer;

/**
 * Points old image URLs in post content at the optimised files.
 *
 * The optimiser never rewrites stored content. Instead, when a block or the
 * content is rendered, the URL of an image that was optimised (it carries the
 * `wp-image-{ID}` class) is swapped for the matching new file. Deactivating the
 * plugin simply serves the old files again, which still exist.
 */
final class Legacy_Urls {
	/**
	 * Media optimiser, used to find valid backup records.
	 *
	 * @var Media_Optimizer
	 */
	private Media_Optimizer $optimizer;

	/**
	 * Set up dependencies.
	 *
	 * @param Media_Optimizer|null $optimizer Optimiser (a new one by default).
	 */
	public function __construct( ?Media_Optimizer $optimizer = null ) {
		$this->optimizer = $optimizer ?? new Media_Optimizer();
	}

	/**
	 * Register hooks.
	 *
	 * Priority 9 and 11 run before `wp_filter_content_tags` (12), so core adds
	 * `srcset` for the new file afterwards.
	 */
	public function register(): void {
		add_filter( 'render_block', array( $this, 'filter_block' ), 9, 1 );
		add_filter( 'the_content', array( $this, 'filter_content' ), 11, 1 );
	}

	/**
	 * Filter callback for `render_block`.
	 *
	 * @param mixed $block_content Rendered block HTML.
	 * @return mixed
	 */
	public function filter_block( $block_content ) {
		return $this->filter_content( $block_content );
	}

	/**
	 * Swap URLs in a piece of HTML. Safe to run more than once.
	 *
	 * @param mixed $content HTML.
	 * @return mixed
	 */
	public function filter_content( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, 'wp-image-' ) ) {
			return $content;
		}

		if ( is_admin() && ! wp_doing_ajax() ) {
			return $content;
		}

		// First pass: which attachments does the markup mention?
		$ids       = array();
		$processor = new \WP_HTML_Tag_Processor( $content );
		while ( $processor->next_tag() ) {
			$id = self::image_id( $processor->get_attribute( 'class' ) );
			if ( $id ) {
				$ids[ $id ] = true;
			}
		}
		if ( ! $ids ) {
			return $content;
		}

		// Only attachments with a valid backup need a swap.
		$ids = array_keys( $ids );
		update_meta_cache( 'post', $ids );
		$maps = array();
		foreach ( $ids as $id ) {
			$backup = $this->optimizer->active_backup( $id );
			if ( ! $backup || ! is_array( $backup['metadata'] ?? null ) ) {
				continue;
			}
			$new = get_post_meta( $id, '_wp_attachment_metadata', true );
			if ( is_array( $new ) && ! empty( $new['file'] ) ) {
				$maps[ $id ] = array( $backup['metadata'], $new );
			}
		}
		if ( ! $maps ) {
			return $content;
		}

		$uploads = wp_get_upload_dir();
		$base    = wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		$base    = is_string( $base ) ? $base : '';

		$processor = new \WP_HTML_Tag_Processor( $content );
		while ( $processor->next_tag() ) {
			$id = self::image_id( $processor->get_attribute( 'class' ) );
			if ( ! $id || ! isset( $maps[ $id ] ) ) {
				continue;
			}

			list( $old_meta, $new_meta ) = $maps[ $id ];

			$src = $processor->get_attribute( 'src' );
			if ( is_string( $src ) && '' !== $src ) {
				$mapped = self::map_url( $src, $old_meta, $new_meta, $base );
				if ( $mapped !== $src ) {
					$processor->set_attribute( 'src', $mapped );

					$srcset = $processor->get_attribute( 'srcset' );
					if ( is_string( $srcset ) && '' !== $srcset ) {
						$processor->set_attribute( 'srcset', self::map_srcset( $srcset, $old_meta, $new_meta, $base ) );
					}
				}
			}

			// Cover blocks with a fixed background use an inline style instead of an img.
			$style = $processor->get_attribute( 'style' );
			if ( is_string( $style ) && false !== strpos( $style, 'url(' ) ) {
				$mapped = preg_replace_callback(
					'/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
					static function ( array $m ) use ( $old_meta, $new_meta, $base ): string {
						return 'url(' . $m[1] . self::map_url( $m[2], $old_meta, $new_meta, $base ) . $m[1] . ')';
					},
					$style
				);
				if ( is_string( $mapped ) && $mapped !== $style ) {
					$processor->set_attribute( 'style', $mapped );
				}
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Map one URL from the old files to the new ones.
	 *
	 * Matching uses the uploads-relative path, so the scheme, host and any
	 * prefix of the URL do not matter and are kept. The old full size and the old
	 * original become the new full size. An old sub-size becomes the new sub-size
	 * with the same dimensions (within one pixel), or stays as it is.
	 *
	 * @param string               $url      URL (absolute, protocol-relative or relative).
	 * @param array<string, mixed> $old_meta Metadata before optimising.
	 * @param array<string, mixed> $new_meta Metadata after optimising.
	 * @param string               $base     Path of the uploads base URL, to rule out other folders. Optional.
	 * @return string
	 */
	public static function map_url( string $url, array $old_meta, array $new_meta, string $base = '' ): string {
		if ( empty( $old_meta['file'] ) || empty( $new_meta['file'] ) || ! preg_match( '~^((?:[a-z][a-z0-9+.\-]*:)?//[^/?#]+)?([^?#]*)([?#].*)?$~i', $url, $parts ) ) {
			return $url;
		}

		$origin = $parts[1];
		$path   = $parts[2];
		$tail   = $parts[3] ?? '';
		if ( '' === $path ) {
			return $url;
		}

		$encoded = false !== strpos( $path, '%' );
		$decoded = $encoded ? rawurldecode( $path ) : $path;

		if ( '' !== $base && '/' === $decoded[0] && false === strpos( $decoded, rtrim( $base, '/' ) . '/' ) ) {
			return $url;
		}

		$old_dir = dirname( (string) $old_meta['file'] );
		$old_dir = '.' === $old_dir ? '' : $old_dir . '/';
		$new_dir = dirname( (string) $new_meta['file'] );
		$new_dir = '.' === $new_dir ? '' : $new_dir . '/';

		$old_full = (string) $old_meta['file'];
		$targets  = array( $old_full => (string) $new_meta['file'] );
		if ( ! empty( $old_meta['original_image'] ) && is_string( $old_meta['original_image'] ) ) {
			$targets[ $old_dir . $old_meta['original_image'] ] = (string) $new_meta['file'];
		}
		foreach ( (array) ( $old_meta['sizes'] ?? array() ) as $size ) {
			if ( ! is_array( $size ) || empty( $size['file'] ) ) {
				continue;
			}
			$replacement = self::matching_size( $size, (array) ( $new_meta['sizes'] ?? array() ) );
			if ( '' !== $replacement ) {
				$targets[ $old_dir . $size['file'] ] = $new_dir . $replacement;
			}
		}

		foreach ( $targets as $old_rel => $new_rel ) {
			if ( $old_rel === $new_rel || ! self::ends_with_path( $decoded, $old_rel ) ) {
				continue;
			}

			$prefix = substr( $decoded, 0, strlen( $decoded ) - strlen( $old_rel ) );
			$mapped = $prefix . $new_rel;
			if ( $encoded ) {
				$mapped = implode( '/', array_map( 'rawurlencode', explode( '/', $mapped ) ) );
			}

			return $origin . $mapped . $tail;
		}

		return $url;
	}

	/**
	 * Map every candidate of a srcset attribute.
	 *
	 * @param string               $srcset   Attribute value.
	 * @param array<string, mixed> $old_meta Metadata before optimising.
	 * @param array<string, mixed> $new_meta Metadata after optimising.
	 * @param string               $base     Path of the uploads base URL. Optional.
	 * @return string
	 */
	public static function map_srcset( string $srcset, array $old_meta, array $new_meta, string $base = '' ): string {
		$candidates = preg_split( '/,\s+/', trim( $srcset ) );
		if ( ! is_array( $candidates ) ) {
			return $srcset;
		}

		$out = array();
		foreach ( $candidates as $candidate ) {
			$bits  = preg_split( '/\s+/', trim( $candidate ), 2 );
			$url   = self::map_url( (string) $bits[0], $old_meta, $new_meta, $base );
			$out[] = isset( $bits[1] ) ? $url . ' ' . $bits[1] : $url;
		}

		return implode( ', ', $out );
	}

	/**
	 * File name of the new size with the same dimensions as an old one.
	 *
	 * @param array<string, mixed> $old_size  Old size entry.
	 * @param array<string, mixed> $new_sizes New sizes.
	 * @return string '' when there is none.
	 */
	private static function matching_size( array $old_size, array $new_sizes ): string {
		$best  = '';
		$score = PHP_INT_MAX;
		foreach ( $new_sizes as $size ) {
			if ( ! is_array( $size ) || empty( $size['file'] ) ) {
				continue;
			}
			$dw = abs( (int) ( $size['width'] ?? 0 ) - (int) ( $old_size['width'] ?? 0 ) );
			$dh = abs( (int) ( $size['height'] ?? 0 ) - (int) ( $old_size['height'] ?? 0 ) );
			if ( $dw <= 1 && $dh <= 1 && $dw + $dh < $score ) {
				$best  = (string) $size['file'];
				$score = $dw + $dh;
			}
		}

		return $best;
	}

	/**
	 * Whether a path ends with an upload-relative path, on a directory boundary.
	 *
	 * @param string $path Path of the URL.
	 * @param string $rel  Upload-relative path.
	 * @return bool
	 */
	private static function ends_with_path( string $path, string $rel ): bool {
		if ( $path === $rel ) {
			return true;
		}

		$length = strlen( $rel );
		return strlen( $path ) > $length && substr( $path, -$length ) === $rel && '/' === $path[ strlen( $path ) - $length - 1 ];
	}

	/**
	 * Attachment ID from a `wp-image-{ID}` class.
	 *
	 * @param mixed $class Class attribute value.
	 * @return int 0 when there is none.
	 */
	private static function image_id( $class ): int {
		if ( ! is_string( $class ) || ! preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $m ) ) {
			return 0;
		}

		return (int) $m[1];
	}
}
