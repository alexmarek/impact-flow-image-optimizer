<?php
/**
 * Existing-media optimiser.
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace ImpactFlow\Image_Optimizer;

/**
 * Converts, scales and restores images that are already in the Media Library.
 *
 * The work is done by WordPress core (`wp_generate_attachment_metadata()`), so an
 * existing image ends up exactly like a new upload. Existing files are never
 * overwritten or deleted. Restoring puts the old attachment metadata back.
 *
 * Records, both stored as post meta:
 *
 * `_ifio_backup`: version, state (`processing` or `done`), time, lock (ID the lock
 * was taken on), group (IDs of the attachments that share the file), attached_file
 * and metadata (the complete previous values), dir (upload-relative directory the
 * work happened in), stem (file-name stem the new files use), preexisting (names of
 * files that matched the stem before the run), copy (temporary copy, or ''),
 * leftovers (upload-relative paths kept from an earlier backup that went stale),
 * files (names created by the run), and once done: new_attached_file, sig (a
 * signature of the new file list, to notice later edits), before and after (bytes).
 *
 * `_ifio_result`: state (`optimised`, `skipped` or `failed`), reason, message,
 * before, after, attached_file, sig, hash and time.
 */
final class Media_Optimizer {
	public const META_BACKUP = '_ifio_backup';
	public const META_RESULT = '_ifio_result';

	/**
	 * Seconds after which a lock counts as abandoned.
	 */
	private const LOCK_TTL = 300;

	/**
	 * Attachments read per chunk while scanning the library.
	 */
	private const CHUNK = 200;

	/**
	 * Image extensions that count when deciding whether a file name is free.
	 */
	private const ANY_IMAGE_EXT = 'jpe?g|jpe|png|gif|webp|avif|bmp|tiff?|heic|heif';

	/**
	 * Extensions this tool understands, mapped to their MIME type.
	 */
	private const EXT_MIME = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'jpe'  => 'image/jpeg',
		'png'  => 'image/png',
		'webp' => 'image/webp',
		'avif' => 'image/avif',
	);

	/**
	 * Bytes read from the start of a file when looking for colour profiles.
	 */
	private const SNIFF_BYTES = 1048576;

	/**
	 * The run in progress, for the shutdown rollback.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $job = null;

	/**
	 * Whether the shutdown handler is registered.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ), 10, 1 );
	}

	// ---------------------------------------------------------------------
	// Public interface.
	// ---------------------------------------------------------------------

	/**
	 * Report what the tool knows about one attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array{state: string, reason: string, message: string, before: int, after: int, can_restore: bool}
	 */
	public function status( int $id ): array {
		return $this->inspect( $id, Plugin::settings() );
	}

	/**
	 * Optimise one attachment (and any attachment sharing its file).
	 *
	 * @param int  $id    Attachment ID.
	 * @param bool $force Retry skipped images and redo optimised ones. Failed images are always retried.
	 * @return array<string, mixed>|\WP_Error The status after the run.
	 */
	public function optimise( int $id, bool $force = false ) {
		if ( ! $this->is_image_attachment( $id ) ) {
			return new \WP_Error( 'ifio_not_image', __( 'This item is not an image attachment.', 'impact-flow-image-optimizer' ) );
		}

		$this->load_includes();

		$rel   = (string) get_post_meta( $id, '_wp_attached_file', true );
		$group = $this->siblings( $id, $rel );
		$lock  = 'ifio_' . min( $group );

		if ( ! \WP_Upgrader::create_lock( $lock, self::LOCK_TTL ) ) {
			return new \WP_Error( 'ifio_locked', __( 'This image is being processed right now. Try again in a few minutes.', 'impact-flow-image-optimizer' ) );
		}

		try {
			return $this->optimise_locked( $id, $force, $group, min( $group ) );
		} finally {
			self::$job = null;
			\WP_Upgrader::release_lock( $lock );
		}
	}

	/**
	 * Put an optimised attachment (and its siblings) back as it was.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>|\WP_Error The status after the restore.
	 */
	public function restore( int $id ) {
		if ( ! $this->is_image_attachment( $id ) ) {
			return new \WP_Error( 'ifio_not_image', __( 'This item is not an image attachment.', 'impact-flow-image-optimizer' ) );
		}

		$this->load_includes();

		$rel   = (string) get_post_meta( $id, '_wp_attached_file', true );
		$group = $this->siblings( $id, $rel );
		$lock  = 'ifio_' . min( $group );

		if ( ! \WP_Upgrader::create_lock( $lock, self::LOCK_TTL ) ) {
			return new \WP_Error( 'ifio_locked', __( 'This image is being processed right now. Try again in a few minutes.', 'impact-flow-image-optimizer' ) );
		}

		try {
			$own = get_post_meta( $id, self::META_BACKUP, true );
			if ( is_array( $own ) && 'processing' === ( $own['state'] ?? '' ) ) {
				// An interrupted run: undo it instead of refusing.
				$ids = array_values( array_unique( array_merge( array( $id ), array_map( 'intval', (array) ( $own['group'] ?? array() ) ) ) ) );
				$err = $this->revert( $ids, true );
				return is_wp_error( $err ) ? $err : $this->status( $id );
			}

			if ( null === $this->active_backup( $id ) ) {
				return new \WP_Error( 'ifio_nothing_to_restore', __( 'There is nothing to restore. Either this plugin has not optimised the image, or the image was edited afterwards.', 'impact-flow-image-optimizer' ) );
			}

			$members = array();
			foreach ( $group as $sibling ) {
				if ( null !== $this->active_backup( $sibling ) ) {
					$members[] = $sibling;
				}
			}

			$err = $this->revert( $members, false );
			if ( is_wp_error( $err ) ) {
				return $err;
			}

			return $this->status( $id );
		} finally {
			self::$job = null;
			\WP_Upgrader::release_lock( $lock );
		}
	}

	/**
	 * IDs of images that need work, in ascending order.
	 *
	 * @param int  $after_id     Only IDs above this one (the cursor).
	 * @param int  $limit        Maximum number of IDs.
	 * @param bool $retry_failed Also return failed images.
	 * @return int[]
	 */
	public function pending_ids( int $after_id = 0, int $limit = 100, bool $retry_failed = false ): array {
		return $this->scan_ids(
			$after_id,
			$limit,
			static function ( array $status ) use ( $retry_failed ): bool {
				return 'pending' === $status['state'] || ( $retry_failed && 'failed' === $status['state'] );
			}
		);
	}

	/**
	 * IDs of images this tool optimised and that can still be restored.
	 *
	 * @param int $after_id Only IDs above this one (the cursor).
	 * @param int $limit    Maximum number of IDs.
	 * @return int[]
	 */
	public function restorable_ids( int $after_id = 0, int $limit = 100 ): array {
		return $this->scan_ids(
			$after_id,
			$limit,
			static function ( array $status ): bool {
				return $status['can_restore'];
			}
		);
	}

	/**
	 * Count the library by state.
	 *
	 * @return array<string, int>
	 */
	public function summary(): array {
		$totals   = array(
			'total'         => 0,
			'pending'       => 0,
			'processing'    => 0,
			'optimised'     => 0,
			'current'       => 0,
			'skipped'       => 0,
			'failed'        => 0,
			'unsupported'   => 0,
			'pending_bytes' => 0,
			'saved_bytes'   => 0,
		);
		$settings = Plugin::settings();
		$cursor   = 0;

		do {
			$ids = $this->image_ids_after( $cursor, self::CHUNK );
			if ( ! $ids ) {
				break;
			}

			_prime_post_caches( $ids, false, true );
			foreach ( $ids as $id ) {
				$status = $this->inspect( $id, $settings );
				++$totals['total'];
				++$totals[ $status['state'] ];
				if ( 'pending' === $status['state'] ) {
					$totals['pending_bytes'] += $status['before'];
				} elseif ( 'optimised' === $status['state'] ) {
					$totals['saved_bytes'] += max( 0, $status['before'] - $status['after'] );
				}
			}

			$cursor = (int) end( $ids );
			$more   = count( $ids ) === self::CHUNK;
			if ( $more ) {
				$this->free_memory();
			}
		} while ( $more );

		return $totals;
	}

	/**
	 * Return the backup record of an optimised attachment, if it can still be restored.
	 *
	 * A backup is valid while the image has not been edited since: the attached
	 * file and the sub-size list still match what this tool left behind.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>|null
	 */
	public function active_backup( int $id ): ?array {
		$backup = get_post_meta( $id, self::META_BACKUP, true );
		if ( ! is_array( $backup ) ) {
			return null;
		}

		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		return $this->is_active( $backup, $rel, $this->raw_meta( $id ) ) ? $backup : null;
	}

	/**
	 * Delete files this tool left behind when an attachment is deleted.
	 *
	 * Runs before core deletes the files of the current metadata. A file that
	 * another attachment still references (for example the translation of a
	 * Polylang media item) is kept.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function on_delete_attachment( $post_id ): void {
		$post_id = (int) $post_id;
		$backup  = get_post_meta( $post_id, self::META_BACKUP, true );
		if ( ! is_array( $backup ) ) {
			return;
		}

		$files = $this->backup_files( $backup );
		if ( $files ) {
			$this->delete_unreferenced( $files, array( $post_id ) );
		}

		// Core deletes the files of the current metadata next. Keep any of them
		// that another attachment still uses, for as long as this deletion lasts.
		add_filter( 'wp_delete_file', array( $this, 'protect_shared_file' ), 5 );
		add_action( 'clean_post_cache', array( $this, 'end_delete_protection' ), 10, 1 );
		$this->deleting = $post_id;
	}

	/**
	 * ID of the attachment being deleted, while protection is active.
	 *
	 * @var int
	 */
	private int $deleting = 0;

	/**
	 * Skip deleting a file another attachment still references.
	 *
	 * @param mixed $file Absolute path core is about to delete.
	 * @return mixed
	 */
	public function protect_shared_file( $file ) {
		if ( ! $this->deleting || ! is_string( $file ) || '' === $file ) {
			return $file;
		}

		$rel = $this->relative_to_uploads( $file );
		if ( '' === $rel ) {
			return $file;
		}

		$dir = dirname( $rel );
		$dir = '.' === $dir ? '' : $dir;
		return $this->used_elsewhere( $dir, array( wp_basename( $rel ) ), array( $this->deleting ) ) ? '' : $file;
	}

	/**
	 * Stop protecting shared files once core has finished deleting.
	 *
	 * Core deletes the files after `deleted_post` and clears the post cache last,
	 * so that is the moment to stop.
	 *
	 * @param mixed $post_id Post whose cache was cleared.
	 */
	public function end_delete_protection( $post_id = 0 ): void {
		if ( (int) $post_id !== $this->deleting ) {
			return;
		}

		$this->deleting = 0;
		remove_filter( 'wp_delete_file', array( $this, 'protect_shared_file' ), 5 );
		remove_action( 'clean_post_cache', array( $this, 'end_delete_protection' ), 10 );
	}

	// ---------------------------------------------------------------------
	// Status.
	// ---------------------------------------------------------------------

	/**
	 * Work out the state of one attachment.
	 *
	 * @param int                  $id       Attachment ID.
	 * @param array<string, mixed> $settings Normalised settings.
	 * @return array{state: string, reason: string, message: string, before: int, after: int, can_restore: bool}
	 */
	private function inspect( int $id, array $settings ): array {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type || 0 !== strpos( (string) $post->post_mime_type, 'image/' ) ) {
			return $this->make_status( 'unsupported', 'not_image' );
		}

		$backup = get_post_meta( $id, self::META_BACKUP, true );
		$result = get_post_meta( $id, self::META_RESULT, true );
		$backup = is_array( $backup ) ? $backup : array();
		$result = is_array( $result ) ? $result : array();

		if ( 'processing' === ( $backup['state'] ?? '' ) ) {
			if ( $this->is_locked( (int) ( $backup['lock'] ?? $id ) ) ) {
				return $this->make_status( 'processing', 'locked' );
			}
			return $this->make_status( 'failed', 'interrupted' );
		}

		$rel  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$meta = $this->raw_meta( $id );

		if ( $backup && $this->is_active( $backup, $rel, $meta ) ) {
			// The savings are kept in both records, so the result may be missing
			// (it is deleted on uninstall) without losing the ability to restore.
			$figures = 'optimised' === ( $result['state'] ?? '' ) ? $result : $backup;
			return $this->make_status( 'optimised', '', (int) ( $figures['before'] ?? 0 ), (int) ( $figures['after'] ?? 0 ), true );
		}

		if ( 'failed' === ( $result['state'] ?? '' ) ) {
			return $this->make_status( 'failed', (string) ( $result['reason'] ?? 'failed' ), 0, 0, false, (string) ( $result['message'] ?? '' ) );
		}

		if ( 'skipped' === ( $result['state'] ?? '' ) && ( $result['hash'] ?? '' ) === $this->settings_hash( $settings ) ) {
			return $this->make_status( 'skipped', (string) ( $result['reason'] ?? 'no_saving' ), (int) ( $result['before'] ?? 0 ), (int) ( $result['after'] ?? 0 ) );
		}

		$class = $this->classify( $id, $settings, $rel, $meta );
		return $this->make_status( $class['state'], $class['reason'], $class['before'] );
	}

	/**
	 * Build a status array.
	 *
	 * @param string $state       State.
	 * @param string $reason      Reason code.
	 * @param int    $before      Bytes before.
	 * @param int    $after       Bytes after.
	 * @param bool   $can_restore Whether restore is possible.
	 * @param string $message     Stored message overriding the generic one.
	 * @return array{state: string, reason: string, message: string, before: int, after: int, can_restore: bool}
	 */
	private function make_status( string $state, string $reason = '', int $before = 0, int $after = 0, bool $can_restore = false, string $message = '' ): array {
		return array(
			'state'       => $state,
			'reason'      => $reason,
			'message'     => '' !== $message ? $message : $this->message( $state, $reason ),
			'before'      => max( 0, $before ),
			'after'       => max( 0, $after ),
			'can_restore' => $can_restore,
		);
	}

	/**
	 * Translated, plain-text description of a state.
	 *
	 * @param string $state  State.
	 * @param string $reason Reason code.
	 * @return string
	 */
	private function message( string $state, string $reason ): string {
		switch ( $state ) {
			case 'pending':
				return 'oversize' === $reason
					? __( 'Larger than the maximum dimension. It can be scaled down.', 'impact-flow-image-optimizer' )
					: __( 'Files in an older format can be converted to the configured format.', 'impact-flow-image-optimizer' );
			case 'processing':
				return __( 'Being optimised right now.', 'impact-flow-image-optimizer' );
			case 'optimised':
				return __( 'Optimised by Impact Flow. The original can be restored.', 'impact-flow-image-optimizer' );
			case 'current':
				return __( 'Already matches the current settings.', 'impact-flow-image-optimizer' );
			case 'skipped':
				return __( 'Left as it was: converting would not make the files smaller.', 'impact-flow-image-optimizer' );
			case 'failed':
				return 'interrupted' === $reason
					? __( 'An earlier run was interrupted. It will be undone before the next attempt.', 'impact-flow-image-optimizer' )
					: __( 'The last attempt failed and the image was left as it was.', 'impact-flow-image-optimizer' );
		}

		switch ( $reason ) {
			case 'not_image':
				return __( 'Not an image attachment.', 'impact-flow-image-optimizer' );
			case 'missing_file':
				return __( 'The image file is missing from the uploads folder.', 'impact-flow-image-optimizer' );
			case 'animated_webp':
				return __( 'Animated WebP files are left alone.', 'impact-flow-image-optimizer' );
			case 'avif_sequence':
				return __( 'Animated AVIF files are left alone.', 'impact-flow-image-optimizer' );
			case 'apng':
				return __( 'Animated PNG files are left alone.', 'impact-flow-image-optimizer' );
			case 'cmyk':
				return __( 'CMYK images would lose their colours with this server image library, so they are left alone.', 'impact-flow-image-optimizer' );
			case 'icc_profile':
				return __( 'The image has a colour profile other than sRGB that this server image library would drop, so it is left alone.', 'impact-flow-image-optimizer' );
			default:
				return __( 'This file type is not optimised (only JPEG, PNG, WebP and AVIF are).', 'impact-flow-image-optimizer' );
		}
	}

	/**
	 * Decide, from the files as they are now, whether an image needs work.
	 *
	 * @param int                  $id       Attachment ID.
	 * @param array<string, mixed> $settings Normalised settings.
	 * @param string               $rel      Upload-relative path of the attached file.
	 * @param array<string, mixed> $meta     Attachment metadata.
	 * @return array{state: string, reason: string, before: int, source: string, source_mime: string, target_mime: string}
	 */
	private function classify( int $id, array $settings, string $rel, array $meta ): array {
		$out = array(
			'state'       => 'current',
			'reason'      => '',
			'before'      => 0,
			'source'      => '',
			'source_mime' => '',
			'target_mime' => '',
		);

		$served_mime = self::mime_from_name( $rel );
		if ( '' === $rel ) {
			$out['state']  = 'unsupported';
			$out['reason'] = 'missing_file';
			return $out;
		}
		if ( '' === $served_mime ) {
			$out['state']  = 'unsupported';
			$out['reason'] = 'format';
			return $out;
		}

		$served_abs = $this->abs( $rel );
		$source     = $this->source_name( $id, $rel, $meta );
		$src_mime   = self::mime_from_name( $source );
		if ( '' === $src_mime ) {
			// The original is in a format this tool does not read, such as an iPhone
			// HEIC that WordPress turned into a JPEG. Work from the JPEG.
			$source   = wp_basename( $rel );
			$src_mime = $served_mime;
		}
		$target     = $this->target_mime( $src_mime, $this->abs( $this->sibling_rel( $rel, $source ) ), $settings );
		$work       = self::needs_work( $settings, $meta, $served_mime, $src_mime, $target );

		$out['before'] = (int) ( $meta['filesize'] ?? 0 );
		if ( '' === $work ) {
			return $out;
		}

		// Work is needed, so the files matter from here on.
		if ( ! file_exists( $served_abs ) ) {
			$out['state']  = 'unsupported';
			$out['reason'] = 'missing_file';
			return $out;
		}

		$source_abs = $this->abs( $this->sibling_rel( $rel, $source ) );
		if ( $source !== wp_basename( $rel ) && ! file_exists( $source_abs ) ) {
			// The untouched original is gone; work from the attached file.
			$source     = wp_basename( $rel );
			$source_abs = $served_abs;
			$src_mime   = $served_mime;
			$target     = $this->target_mime( $src_mime, $source_abs, $settings );
			$work       = self::needs_work( $settings, $meta, $served_mime, $src_mime, $target );
			if ( '' === $work ) {
				return $out;
			}
		}

		if ( ! $out['before'] ) {
			$out['before'] = (int) wp_filesize( $served_abs );
		}

		$why = $this->unsupported_reason( $source_abs, $src_mime );
		if ( '' !== $why ) {
			$out['state']  = 'unsupported';
			$out['reason'] = $why;
			return $out;
		}

		$out['state']       = 'pending';
		$out['reason']      = $work;
		$out['source']      = $source_abs;
		$out['source_mime'] = $src_mime;
		$out['target_mime'] = $target;
		return $out;
	}

	/**
	 * Whether the served files fall short of the settings.
	 *
	 * @param array<string, mixed> $settings    Normalised settings.
	 * @param array<string, mixed> $meta        Attachment metadata.
	 * @param string               $served_mime MIME type of the attached (full-size) file.
	 * @param string               $src_mime    MIME type of the source the files are made from.
	 * @param string               $target      MIME type the source is converted to.
	 * @return string `convert`, `oversize`, or '' when nothing is needed.
	 */
	private static function needs_work( array $settings, array $meta, string $served_mime, string $src_mime, string $target ): string {
		$legacy = array( 'image/jpeg' );
		if ( ! empty( $settings['convert_png'] ) ) {
			$legacy[] = 'image/png';
		}

		if ( in_array( $src_mime, $legacy, true ) && '' !== $target && $target !== $src_mime ) {
			$seen = array( $served_mime );
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
				if ( is_array( $size ) ) {
					$seen[] = ! empty( $size['mime-type'] ) ? (string) $size['mime-type'] : self::mime_from_name( (string) ( $size['file'] ?? '' ) );
				}
			}

			if ( array_intersect( $seen, $legacy ) ) {
				return 'convert';
			}

			// A modern format is only redone when the target is AVIF. Never the
			// other way round, so an image is not converted back and forth.
			if ( 'image/avif' === $target && in_array( 'image/webp', $seen, true ) ) {
				return 'convert';
			}
		}

		$max = (int) ( $settings['max_dimension'] ?? 0 );
		if ( $max > 0 && max( (int) ( $meta['width'] ?? 0 ), (int) ( $meta['height'] ?? 0 ) ) > $max ) {
			return 'oversize';
		}

		return '';
	}

	/**
	 * MIME type the configured policy produces for a source MIME type.
	 *
	 * @param string               $src_mime Source MIME type.
	 * @param string               $path     Path handed to the format filter.
	 * @param array<string, mixed> $settings Normalised settings.
	 * @return string
	 */
	private function target_mime( string $src_mime, string $path, array $settings ): string {
		unset( $settings );
		if ( '' === $src_mime ) {
			return '';
		}

		$map    = wp_get_image_editor_output_format( $path, $src_mime );
		$target = ( is_array( $map ) && isset( $map[ $src_mime ] ) && is_string( $map[ $src_mime ] ) ) ? $map[ $src_mime ] : $src_mime;
		if ( $target !== $src_mime && ! wp_image_editor_supports( array( 'mime_type' => $target ) ) ) {
			return $src_mime;
		}

		return $target;
	}

	/**
	 * File name of the source an attachment's files are made from.
	 *
	 * This is the untouched original, except for images edited in WordPress:
	 * then it is the attached file, so the edit is kept.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param string               $rel  Upload-relative path of the attached file.
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return string
	 */
	private function source_name( int $id, string $rel, array $meta ): string {
		$attached = wp_basename( $rel );
		if ( empty( $meta['original_image'] ) || ! is_string( $meta['original_image'] ) ) {
			return $attached;
		}

		$backup_sizes = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		if ( ! empty( $backup_sizes ) || preg_match( '/-e\d{10,}/', $attached ) ) {
			return $attached;
		}

		return wp_basename( $meta['original_image'] );
	}

	/**
	 * Check a file's header for things this tool cannot handle.
	 *
	 * Only a bounded part of the file is read.
	 *
	 * @param string $path     Absolute path.
	 * @param string $expected MIME type the extension promises.
	 * @return string Reason code, or '' when the file is fine.
	 */
	private function unsupported_reason( string $path, string $expected ): string {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return 'missing_file';
		}

		$real = wp_get_image_mime( $path );
		if ( ! $real || $real !== $expected ) {
			return 'format';
		}

		if ( 'image/webp' === $real ) {
			$head = $this->read_bytes( $path, 0, 4096 );
			if ( strlen( $head ) >= 21 && 'RIFF' === substr( $head, 0, 4 ) && 'WEBP' === substr( $head, 8, 4 ) && 'VP8X' === substr( $head, 12, 4 ) && ( ord( $head[20] ) & 0x02 ) ) {
				return 'animated_webp';
			}
		} elseif ( 'image/avif' === $real ) {
			$head = $this->read_bytes( $path, 0, 512 );
			if ( $this->is_avif_sequence( $head ) ) {
				return 'avif_sequence';
			}
		} elseif ( 'image/png' === $real ) {
			$chunks = $this->png_chunks( $path );
			if ( isset( $chunks['acTL'] ) ) {
				return 'apng';
			}
		}

		if ( ! $this->editor_is_gd( $real ) ) {
			return '';
		}

		// GD drops colour profiles and cannot read CMYK, so those images would
		// change appearance. Imagick keeps profiles, so nothing is checked there.
		if ( 'image/jpeg' === $real ) {
			$size = wp_getimagesize( $path );
			if ( is_array( $size ) && isset( $size['channels'] ) && 4 === (int) $size['channels'] ) {
				return 'cmyk';
			}
			$profile = $this->jpeg_icc_profile( $path );
		} elseif ( 'image/png' === $real ) {
			$profile = $this->png_icc_profile( $path, $chunks ?? array() );
		} else {
			$profile = $this->webp_icc_profile( $path );
		}

		if ( null === $profile ) {
			return '';
		}

		return $this->icc_is_srgb( $profile ) ? '' : 'icc_profile';
	}

	/**
	 * Whether the active image editor for a MIME type is GD.
	 *
	 * @param string $mime MIME type.
	 * @return bool
	 */
	private function editor_is_gd( string $mime ): bool {
		static $cache = array();
		if ( ! isset( $cache[ $mime ] ) ) {
			$cache[ $mime ] = 'WP_Image_Editor_GD' === _wp_image_editor_choose( array( 'mime_type' => $mime ) );
		}

		return $cache[ $mime ];
	}

	/**
	 * Whether an AVIF file header declares an image sequence (brand avis).
	 *
	 * @param string $head First bytes of the file.
	 * @return bool
	 */
	private function is_avif_sequence( string $head ): bool {
		if ( strlen( $head ) < 16 || 'ftyp' !== substr( $head, 4, 4 ) ) {
			return false;
		}

		$unpacked = unpack( 'N', substr( $head, 0, 4 ) );
		$size     = $unpacked ? min( (int) $unpacked[1], strlen( $head ) ) : strlen( $head );
		$brands   = substr( $head, 8, 4 );
		for ( $i = 16; $i + 4 <= $size; $i += 4 ) {
			$brands .= substr( $head, $i, 4 );
		}

		return false !== strpos( $brands, 'avis' );
	}

	/**
	 * Walk the PNG chunks that precede the image data.
	 *
	 * @param string $path Absolute path.
	 * @return array<string, string> Chunk name to its data (data only for iCCP).
	 */
	private function png_chunks( string $path ): array {
		$data = $this->read_bytes( $path, 0, self::SNIFF_BYTES );
		$out  = array();
		if ( strlen( $data ) < 8 || "\x89PNG\r\n\x1a\n" !== substr( $data, 0, 8 ) ) {
			return $out;
		}

		$pos = 8;
		$len = strlen( $data );
		while ( $pos + 8 <= $len ) {
			$unpacked = unpack( 'N', substr( $data, $pos, 4 ) );
			$size     = $unpacked ? (int) $unpacked[1] : 0;
			$name     = substr( $data, $pos + 4, 4 );
			if ( 'IDAT' === $name || 'IEND' === $name ) {
				break;
			}
			$out[ $name ] = ( 'iCCP' === $name ) ? substr( $data, $pos + 8, $size ) : '';
			$pos         += 12 + $size;
		}

		return $out;
	}

	/**
	 * Read the embedded ICC profile of a JPEG.
	 *
	 * @param string $path Absolute path.
	 * @return string|null The profile, '' when it cannot be read completely, null when there is none.
	 */
	private function jpeg_icc_profile( string $path ): ?string {
		$data = $this->read_bytes( $path, 0, self::SNIFF_BYTES );
		$len  = strlen( $data );
		if ( $len < 4 || "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
			return null;
		}

		$parts = array();
		$total = 0;
		$pos   = 2;
		while ( $pos + 4 <= $len ) {
			if ( "\xFF" !== $data[ $pos ] ) {
				break;
			}
			$marker = ord( $data[ $pos + 1 ] );
			if ( 0xFF === $marker ) {
				++$pos;
				continue;
			}
			if ( 0xDA === $marker || 0xD9 === $marker ) {
				break; // Start of scan: no more headers follow.
			}
			if ( ( $marker >= 0xD0 && $marker <= 0xD8 ) || 0x01 === $marker ) {
				$pos += 2;
				continue;
			}

			$unpacked = unpack( 'n', substr( $data, $pos + 2, 2 ) );
			$size     = $unpacked ? (int) $unpacked[1] : 0;
			if ( $size < 2 ) {
				break;
			}
			if ( 0xE2 === $marker && 'ICC_PROFILE' === substr( $data, $pos + 4, 11 ) && $pos + 2 + $size <= $len ) {
				$seq             = ord( $data[ $pos + 16 ] );
				$total           = ord( $data[ $pos + 17 ] );
				$parts[ $seq ]   = substr( $data, $pos + 18, $size - 16 );
			}
			$pos += 2 + $size;
		}

		if ( ! $parts ) {
			return null;
		}

		ksort( $parts );
		// An incomplete profile cannot be judged, so it counts as unknown.
		return count( $parts ) === $total ? implode( '', $parts ) : '';
	}

	/**
	 * Read the embedded ICC profile of a PNG.
	 *
	 * @param string               $path   Absolute path.
	 * @param array<string,string> $chunks Chunks found before the image data.
	 * @return string|null The profile, '' when it cannot be judged, null when there is none.
	 */
	private function png_icc_profile( string $path, array $chunks ): ?string {
		unset( $path );
		if ( ! isset( $chunks['iCCP'] ) ) {
			return null;
		}

		$raw  = $chunks['iCCP'];
		$null = strpos( $raw, "\0" );
		if ( false === $null ) {
			return '';
		}

		$name = substr( $raw, 0, $null );
		if ( false !== stripos( $name, 'srgb' ) ) {
			return $this->srgb_marker();
		}

		// A bounded inflate: a profile is never larger than a few hundred KB.
		$inflated = function_exists( 'gzuncompress' ) ? @gzuncompress( substr( $raw, $null + 2 ), 4 * 1048576 ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A corrupt stream only means the profile cannot be judged.
		return is_string( $inflated ) ? $inflated : '';
	}

	/**
	 * Read the embedded ICC profile of a WebP.
	 *
	 * @param string $path Absolute path.
	 * @return string|null The profile, '' when it cannot be judged, null when there is none.
	 */
	private function webp_icc_profile( string $path ): ?string {
		$data = $this->read_bytes( $path, 0, self::SNIFF_BYTES );
		if ( strlen( $data ) < 30 || 'RIFF' !== substr( $data, 0, 4 ) || 'VP8X' !== substr( $data, 12, 4 ) || ! ( ord( $data[20] ) & 0x20 ) ) {
			return null;
		}

		$pos = 12;
		$len = strlen( $data );
		while ( $pos + 8 <= $len ) {
			$name     = substr( $data, $pos, 4 );
			$unpacked = unpack( 'V', substr( $data, $pos + 4, 4 ) );
			$size     = $unpacked ? (int) $unpacked[1] : 0;
			if ( 'ICCP' === $name ) {
				return $pos + 8 + $size <= $len ? substr( $data, $pos + 8, $size ) : '';
			}
			$pos += 8 + $size + ( $size & 1 );
		}

		return '';
	}

	/**
	 * A minimal marker string that icc_is_srgb() accepts.
	 *
	 * @return string
	 */
	private function srgb_marker(): string {
		return 'sRGB';
	}

	/**
	 * Whether an ICC profile describes sRGB.
	 *
	 * Reads the profile description tag (version 2 `desc` or version 4 `mluc`) and
	 * looks for "sRGB". A profile that cannot be parsed counts as not sRGB.
	 *
	 * @param string $profile Raw profile bytes.
	 * @return bool
	 */
	private function icc_is_srgb( string $profile ): bool {
		if ( 'sRGB' === $profile ) {
			return true;
		}

		if ( strlen( $profile ) < 132 ) {
			return false;
		}

		$unpacked = unpack( 'N', substr( $profile, 128, 4 ) );
		$count    = $unpacked ? min( (int) $unpacked[1], 200 ) : 0;
		for ( $i = 0; $i < $count; $i++ ) {
			$entry = substr( $profile, 132 + 12 * $i, 12 );
			if ( 12 !== strlen( $entry ) || 'desc' !== substr( $entry, 0, 4 ) ) {
				continue;
			}

			$fields = unpack( 'N2', substr( $entry, 4, 8 ) );
			if ( ! $fields ) {
				return false;
			}
			$offset = (int) $fields[1];
			$size   = (int) $fields[2];
			$tag    = substr( $profile, $offset, min( $size, 4096 ) );
			$text   = '';
			if ( 'desc' === substr( $tag, 0, 4 ) && strlen( $tag ) >= 12 ) {
				$length = unpack( 'N', substr( $tag, 8, 4 ) );
				$text   = substr( $tag, 12, $length ? (int) $length[1] : 0 );
			} elseif ( 'mluc' === substr( $tag, 0, 4 ) && strlen( $tag ) >= 28 ) {
				$record = unpack( 'N2', substr( $tag, 20, 8 ) );
				if ( $record ) {
					$text = str_replace( "\0", '', substr( $tag, (int) $record[2], (int) $record[1] ) );
				}
			}

			return false !== stripos( $text, 'srgb' );
		}

		return false;
	}

	/**
	 * Read a bounded part of a file.
	 *
	 * @param string $path   Absolute path.
	 * @param int    $offset Start.
	 * @param int    $length Number of bytes.
	 * @return string
	 */
	private function read_bytes( string $path, int $offset, int $length ): string {
		try {
			$file = new \SplFileObject( $path, 'rb' );
			if ( $offset > 0 ) {
				$file->fseek( $offset );
			}
			$data = $file->fread( $length );
			return is_string( $data ) ? $data : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	// ---------------------------------------------------------------------
	// Optimise.
	// ---------------------------------------------------------------------

	/**
	 * Run an optimisation while holding the lock.
	 *
	 * @param int   $id      Attachment ID.
	 * @param bool  $force   Redo finished and skipped images.
	 * @param int[] $group   Attachments that share the file.
	 * @param int   $lock_id ID the lock is held on.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function optimise_locked( int $id, bool $force, array $group, int $lock_id ) {
		$settings = Plugin::settings();
		$this->register_shutdown();

		// An interrupted run (a record in the processing state, no live lock) is
		// undone before anything else.
		$own        = get_post_meta( $id, self::META_BACKUP, true );
		$candidates = $group;
		if ( is_array( $own ) && 'processing' === ( $own['state'] ?? '' ) ) {
			$candidates = array_merge( $candidates, array_map( 'intval', (array) ( $own['group'] ?? array() ) ) );
		}
		$interrupted = array();
		foreach ( array_unique( $candidates ) as $candidate ) {
			$record = get_post_meta( (int) $candidate, self::META_BACKUP, true );
			if ( is_array( $record ) && 'processing' === ( $record['state'] ?? '' ) ) {
				$interrupted[] = (int) $candidate;
			}
		}
		if ( $interrupted ) {
			$err = $this->revert( $interrupted, true );
			if ( is_wp_error( $err ) ) {
				return $err;
			}
			$rel   = (string) get_post_meta( $id, '_wp_attached_file', true );
			$group = $this->siblings( $id, $rel );
		}

		$status = $this->inspect( $id, $settings );
		switch ( $status['state'] ) {
			case 'unsupported':
				return new \WP_Error( 'ifio_unsupported', $status['message'] );
			case 'processing':
				return new \WP_Error( 'ifio_locked', $status['message'] );
			case 'current':
				return $status;
			case 'optimised':
				if ( ! $force ) {
					return $status;
				}
				$members = array();
				foreach ( $group as $sibling ) {
					if ( null !== $this->active_backup( $sibling ) ) {
						$members[] = $sibling;
					}
				}
				// The new run starts from the restored original. If it fails the
				// image stays restored.
				$err = $this->revert( $members, false );
				if ( is_wp_error( $err ) ) {
					return $err;
				}
				break;
			case 'skipped':
				if ( ! $force ) {
					return $status;
				}
				break;
			case 'failed':
				// Bulk runs leave failed images out of the queue, so asking for one is a retry.
				break;
		}

		$rel   = (string) get_post_meta( $id, '_wp_attached_file', true );
		$group = $this->siblings( $id, $rel );
		$class = $this->classify( $id, $settings, $rel, $this->raw_meta( $id ) );
		if ( 'unsupported' === $class['state'] ) {
			return new \WP_Error( 'ifio_unsupported', $this->message( 'unsupported', $class['reason'] ) );
		}
		if ( 'pending' !== $class['state'] ) {
			$this->clear_result( $group );
			return $this->status( $id );
		}

		return $this->run( $id, $group, $lock_id, $settings, $class, $rel );
	}

	/**
	 * Convert one attachment (and its siblings) from its source.
	 *
	 * @param int                  $id       Attachment ID.
	 * @param int[]                $group    Attachments that share the file.
	 * @param int                  $lock_id  ID the lock is held on.
	 * @param array<string, mixed> $settings Normalised settings.
	 * @param array<string, mixed> $class    Result of classify().
	 * @param string               $rel      Upload-relative path of the attached file.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function run( int $id, array $group, int $lock_id, array $settings, array $class, string $rel ) {
		$source      = (string) $class['source'];
		$src_mime    = (string) $class['source_mime'];
		$target_mime = (string) $class['target_mime'];
		$dir_abs     = dirname( $source );
		$dir_rel     = dirname( $rel );
		$dir_rel     = '.' === $dir_rel ? '' : $dir_rel;
		$source_name = wp_basename( $source );
		$src_ext     = pathinfo( $source_name, PATHINFO_EXTENSION );
		$stem        = pathinfo( $source_name, PATHINFO_FILENAME );

		// The extension core gives the new files.
		$out_ext = $target_mime !== $src_mime ? (string) wp_get_default_extension_for_mime_type( $target_mime ) : strtolower( $src_ext );
		if ( '' === $out_ext ) {
			return $this->fail_early( $group, 'convert', __( 'The image library cannot write the configured format.', 'impact-flow-image-optimizer' ) );
		}

		$listing = $this->list_dir( $dir_abs );
		if ( null === $listing ) {
			return $this->fail_early( $group, 'unreadable', __( 'The uploads folder could not be read.', 'impact-flow-image-optimizer' ) );
		}

		// Never overwrite: if any target name is taken, work from a copy with a free stem.
		$collides = false;
		$target_pattern = self::name_pattern( $stem, preg_quote( $out_ext, '/' ) );
		foreach ( $listing as $name ) {
			if ( preg_match( $target_pattern, $name ) && 0 !== strcasecmp( $name, $source_name ) ) {
				$collides = true;
				break;
			}
		}

		$work_stem     = $stem;
		$copy_name     = '';
		if ( $collides ) {
			for ( $n = 1; $n < 1000; $n++ ) {
				$candidate = $stem . '-opt' . ( $n > 1 ? '-' . $n : '' );
				$taken     = false;
				$pattern   = self::name_pattern( $candidate, self::ANY_IMAGE_EXT );
				foreach ( $listing as $name ) {
					if ( preg_match( $pattern, $name ) ) {
						$taken = true;
						break;
					}
				}
				if ( ! $taken ) {
					$work_stem = $candidate;
					$copy_name = $candidate . '.' . $src_ext;
					break;
				}
			}
			if ( '' === $copy_name ) {
				return $this->fail_early( $group, 'copy', __( 'No free file name was found for the work copy.', 'impact-flow-image-optimizer' ) );
			}
		}

		$preexisting = array();
		$pattern_any = self::name_pattern( $work_stem, self::ANY_IMAGE_EXT );
		foreach ( $listing as $name ) {
			if ( preg_match( $pattern_any, $name ) ) {
				$preexisting[] = $name;
			}
		}

		// Record everything needed to undo the run BEFORE touching anything.
		$old = array();
		foreach ( $group as $sibling ) {
			$old_meta      = get_post_meta( $sibling, '_wp_attachment_metadata', true );
			$old_attached  = (string) get_post_meta( $sibling, '_wp_attached_file', true );
			$previous      = get_post_meta( $sibling, self::META_BACKUP, true );
			$leftovers     = array();
			if ( is_array( $previous ) ) {
				// A stale record: the image was edited after the last run. Its files
				// can no longer be restored, but deleting the attachment must still
				// clean them up.
				$leftovers = $this->backup_files( $previous );
			}
			$old[ $sibling ] = array(
				'version'       => 1,
				'state'         => 'processing',
				'time'          => time(),
				'lock'          => $lock_id,
				'group'         => array_values( $group ),
				'attached_file' => $old_attached,
				'metadata'      => is_array( $old_meta ) ? $old_meta : null,
				'dir'           => $dir_rel,
				'stem'          => $work_stem,
				'preexisting'   => $preexisting,
				'copy'          => $copy_name,
				'leftovers'     => $leftovers,
				'files'         => array(),
			);
			update_post_meta( $sibling, self::META_BACKUP, wp_slash( $old[ $sibling ] ) );
			delete_post_meta( $sibling, self::META_RESULT );
		}

		self::$job = array(
			'ids'   => array_values( $group ),
			'lock'  => 'ifio_' . $lock_id,
		);

		wp_raise_memory_limit( 'image' );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Large images need more than the default; hosts may forbid it.
		}

		try {
			$work_source = $source;
			if ( '' !== $copy_name ) {
				$work_source = $dir_abs . '/' . $copy_name;
				// A plain copy, never a move: the source must stay untouched.
				if ( file_exists( $work_source ) || ! copy( $source, $work_source ) ) {
					return $this->fail( $group, $old, 'copy', __( 'The work copy of the image could not be made.', 'impact-flow-image-optimizer' ) );
				}
			}

			$old_primary = $old[ $id ];
			$old_meta    = is_array( $old_primary['metadata'] ) ? $old_primary['metadata'] : array();

			$new = wp_generate_attachment_metadata( $id, $work_source );
			if ( ! is_array( $new ) || empty( $new['file'] ) ) {
				return $this->fail( $group, $old, 'convert', __( 'The image library could not process this image.', 'impact-flow-image-optimizer' ) );
			}

			$new = $this->merge_metadata( $old_meta, $new );
			if ( '' !== $copy_name ) {
				$new['original_image'] = $source_name;
			}
			wp_update_attachment_metadata( $id, $new );

			$problem = $this->verify( $id, $new, $old_meta, $target_mime, $source, $copy_name );
			if ( '' !== $problem ) {
				return $this->fail( $group, $old, 'verify', $problem );
			}

			// Savings: the full size plus the sizes present both before and after.
			$new_rel   = (string) get_post_meta( $id, '_wp_attached_file', true );
			$before    = $this->bytes( $old_primary['attached_file'], $old_meta, $new );
			$after     = $this->bytes( $new_rel, $new, $old_meta );
			$oversized = max( (int) ( $old_meta['width'] ?? 0 ), (int) ( $old_meta['height'] ?? 0 ) ) > (int) $settings['max_dimension'];
			if ( $after >= $before && ! $oversized ) {
				$this->revert( $group, true, true );
				$hash = $this->settings_hash( $settings );
				foreach ( $group as $sibling ) {
					update_post_meta(
						$sibling,
						self::META_RESULT,
						wp_slash(
							array(
								'state'   => 'skipped',
								'reason'  => 'no_saving',
								'message' => '',
								'before'  => $before,
								'after'   => $after,
								'hash'    => $hash,
								'time'    => time(),
							)
						)
					);
				}
				self::$job = null;
				return $this->status( $id );
			}

			// Success. The copy is no longer needed.
			if ( '' !== $copy_name ) {
				wp_delete_file_from_directory( $work_source, $dir_abs );
			}

			$created = array();
			$listing = $this->list_dir( $dir_abs );
			foreach ( (array) $listing as $name ) {
				if ( preg_match( $pattern_any, $name ) && ! in_array( $name, $preexisting, true ) ) {
					$created[] = $name;
				}
			}

			// Siblings share the file, so they get the same metadata.
			foreach ( $group as $sibling ) {
				if ( $sibling !== $id ) {
					update_post_meta( $sibling, '_wp_attached_file', wp_slash( $new_rel ) );
					wp_update_attachment_metadata( $sibling, $new );
				}
			}

			clean_post_cache( $id );
			$sig  = $this->meta_signature( $this->raw_meta( $id ) );
			$hash = $this->settings_hash( $settings );
			foreach ( $group as $sibling ) {
				$record                      = $old[ $sibling ];
				$record['state']             = 'done';
				$record['files']             = $created;
				$record['new_attached_file'] = $new_rel;
				$record['sig']               = $sig;
				$record['before']            = $before;
				$record['after']             = $after;
				update_post_meta( $sibling, self::META_BACKUP, wp_slash( $record ) );
				update_post_meta(
					$sibling,
					self::META_RESULT,
					wp_slash(
						array(
							'state'         => 'optimised',
							'reason'        => '',
							'message'       => '',
							'before'        => $before,
							'after'         => $after,
							'attached_file' => $new_rel,
							'sig'           => $sig,
							'hash'          => $hash,
							'time'          => time(),
						)
					)
				);
				clean_post_cache( $sibling );
			}

			self::$job = null;
			return $this->status( $id );
		} catch ( \Throwable $e ) {
			return $this->fail(
				$group,
				$old,
				'exception',
				/* translators: %s: error message. */
				sprintf( __( 'The image library raised an error: %s', 'impact-flow-image-optimizer' ), $e->getMessage() )
			);
		}
	}

	/**
	 * Record a failure that happened before anything was touched.
	 *
	 * @param int[]  $group   Attachments that share the file.
	 * @param string $reason  Reason code.
	 * @param string $message Plain-text message.
	 * @return \WP_Error
	 */
	private function fail_early( array $group, string $reason, string $message ): \WP_Error {
		foreach ( $group as $sibling ) {
			$this->store_failure( $sibling, $reason, $message );
		}

		return new \WP_Error( 'ifio_failed', $message );
	}

	/**
	 * Undo a run, record the failure and return the error.
	 *
	 * @param int[]                                $group   Attachments that share the file.
	 * @param array<int, array<string, mixed>>     $old     Backup records, to keep the metadata available even if the meta write fails.
	 * @param string                               $reason  Reason code.
	 * @param string                               $message Plain-text message.
	 * @return \WP_Error
	 */
	private function fail( array $group, array $old, string $reason, string $message ): \WP_Error {
		unset( $old );
		$this->revert( $group, true, true );
		foreach ( $group as $sibling ) {
			$this->store_failure( $sibling, $reason, $message );
		}
		self::$job = null;

		return new \WP_Error( 'ifio_failed', $message );
	}

	/**
	 * Store a failed result.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $reason  Reason code.
	 * @param string $message Plain-text message.
	 */
	private function store_failure( int $id, string $reason, string $message ): void {
		update_post_meta(
			$id,
			self::META_RESULT,
			wp_slash(
				array(
					'state'   => 'failed',
					'reason'  => $reason,
					'message' => $message,
					'time'    => time(),
				)
			)
		);
	}

	/**
	 * Remove stale skipped or failed results.
	 *
	 * @param int[] $group Attachments.
	 */
	private function clear_result( array $group ): void {
		foreach ( $group as $sibling ) {
			delete_post_meta( $sibling, self::META_RESULT );
		}
	}

	/**
	 * Combine generated metadata with what the old record knew.
	 *
	 * @param array<string, mixed> $old Old metadata.
	 * @param array<string, mixed> $new Generated metadata.
	 * @return array<string, mixed>
	 */
	private function merge_metadata( array $old, array $new ): array {
		if ( ! empty( $old['image_meta'] ) && is_array( $old['image_meta'] ) ) {
			$image_meta = isset( $new['image_meta'] ) && is_array( $new['image_meta'] ) ? $new['image_meta'] : array();
			foreach ( $old['image_meta'] as $key => $value ) {
				// The orientation is never carried over: the pixels were rotated.
				if ( 'orientation' === $key || self::is_empty_meta( $value ) ) {
					continue;
				}
				if ( ! isset( $image_meta[ $key ] ) || self::is_empty_meta( $image_meta[ $key ] ) ) {
					$image_meta[ $key ] = $value;
				}
			}
			$new['image_meta'] = $image_meta;
		}

		$skip = array( 'original_image', 'sizes', 'file', 'width', 'height', 'filesize', 'image_meta' );
		foreach ( $old as $key => $value ) {
			if ( ! array_key_exists( $key, $new ) && ! in_array( $key, $skip, true ) ) {
				$new[ $key ] = $value;
			}
		}

		return $new;
	}

	/**
	 * Whether a metadata value counts as empty.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_empty_meta( $value ): bool {
		return null === $value || '' === $value || 0 === $value || '0' === $value || array() === $value;
	}

	/**
	 * Check that core produced a complete, valid result.
	 *
	 * Core swallows editor errors, so every file is checked here.
	 *
	 * @param int                  $id          Attachment ID.
	 * @param array<string, mixed> $new         New metadata.
	 * @param array<string, mixed> $old         Old metadata.
	 * @param string               $target_mime Expected MIME type of the full-size file.
	 * @param string               $source      Absolute path of the true source.
	 * @param string               $copy_name   Work copy name, if any.
	 * @return string A description of the problem, or '' when all is well.
	 */
	private function verify( int $id, array $new, array $old, string $target_mime, string $source, string $copy_name ): string {
		$attached = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $attached || empty( $new['file'] ) || $attached !== $new['file'] ) {
			return __( 'The new file record does not match the attached file.', 'impact-flow-image-optimizer' );
		}

		$full = $this->abs( $attached );
		if ( ! is_file( $full ) || (int) wp_filesize( $full ) <= 0 ) {
			return __( 'The new full-size file is missing or empty.', 'impact-flow-image-optimizer' );
		}
		if ( wp_get_image_mime( $full ) !== $target_mime ) {
			return __( 'The new full-size file does not have the expected format.', 'impact-flow-image-optimizer' );
		}
		if ( (int) ( $new['width'] ?? 0 ) <= 0 || (int) ( $new['height'] ?? 0 ) <= 0 ) {
			return __( 'The new image has no dimensions.', 'impact-flow-image-optimizer' );
		}

		$dir = dirname( $full );
		foreach ( (array) ( $new['sizes'] ?? array() ) as $name => $size ) {
			$file = is_array( $size ) ? (string) ( $size['file'] ?? '' ) : '';
			$path = $dir . '/' . $file;
			if ( '' === $file || ! is_file( $path ) || (int) wp_filesize( $path ) <= 0 ) {
				/* translators: %s: image size name. */
				return sprintf( __( 'The "%s" size is missing or empty.', 'impact-flow-image-optimizer' ), (string) $name );
			}
			if ( ! empty( $size['mime-type'] ) && wp_get_image_mime( $path ) !== $size['mime-type'] ) {
				/* translators: %s: image size name. */
				return sprintf( __( 'The "%s" size does not have the recorded format.', 'impact-flow-image-optimizer' ), (string) $name );
			}
		}

		// Sizes the image had and that core was asked to create must not go missing.
		// Themes and plugins switch sizes off through this core filter.
		$expected = apply_filters( 'intermediate_image_sizes_advanced', wp_get_registered_image_subsizes(), $new, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
		$expected = is_array( $expected ) ? $expected : array();
		foreach ( array_keys( (array) ( $old['sizes'] ?? array() ) ) as $name ) {
			if ( isset( $expected[ $name ] ) && empty( $new['sizes'][ $name ] ) && $this->size_is_possible( (array) $expected[ $name ], $source, $new ) ) {
				/* translators: %s: image size name. */
				return sprintf( __( 'The "%s" size could not be created.', 'impact-flow-image-optimizer' ), (string) $name );
			}
		}

		if ( ! empty( $new['original_image'] ) && ! is_file( $dir . '/' . $new['original_image'] ) && $dir . '/' . $new['original_image'] !== $source ) {
			return __( 'The original image record points at a missing file.', 'impact-flow-image-optimizer' );
		}

		unset( $copy_name );
		return '';
	}

	/**
	 * Whether WordPress can make a size from an image.
	 *
	 * Size definitions change over the years. An image can have an old "large"
	 * of 1030 pixels while "large" now means 1400, more than the image has.
	 * WordPress never enlarges, nor makes a copy within a pixel of the source.
	 *
	 * @param array<string, mixed> $size   Size definition: width, height, crop.
	 * @param string               $source Absolute path of the true source.
	 * @param array<string, mixed> $new    New metadata.
	 * @return bool True when in doubt, so that a missing size is reported.
	 */
	private function size_is_possible( array $size, string $source, array $new ): bool {
		$dimensions = wp_getimagesize( $source );
		$width      = (int) ( $dimensions[0] ?? 0 );
		$height     = (int) ( $dimensions[1] ?? 0 );
		if ( $width <= 0 || $height <= 0 ) {
			return true;
		}

		// A photo stored on its side is turned upright before it is resized.
		if ( ( $width > $height ) !== ( (int) $new['width'] > (int) $new['height'] ) ) {
			list( $width, $height ) = array( $height, $width );
		}

		return false !== image_resize_dimensions( $width, $height, (int) ( $size['width'] ?? 0 ), (int) ( $size['height'] ?? 0 ), $size['crop'] ?? false );
	}

	/**
	 * Add up the bytes of the full size and the sizes both versions share.
	 *
	 * A size only counts when both files have the same dimensions: after a change
	 * of the size definitions, the same name can mean a much larger file.
	 *
	 * @param string               $rel   Upload-relative path of the full-size file.
	 * @param array<string, mixed> $meta  Metadata of this version.
	 * @param array<string, mixed> $other Metadata of the other version.
	 * @return int
	 */
	private function bytes( string $rel, array $meta, array $other ): int {
		$full = $this->abs( $rel );
		$sum  = is_file( $full ) ? (int) wp_filesize( $full ) : 0;
		$dir  = dirname( $full );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
			$match = $other['sizes'][ $name ] ?? null;
			if (
				is_array( $match ) && is_array( $size ) && ! empty( $size['file'] )
				&& abs( (int) ( $size['width'] ?? 0 ) - (int) ( $match['width'] ?? 0 ) ) <= 1
				&& abs( (int) ( $size['height'] ?? 0 ) - (int) ( $match['height'] ?? 0 ) ) <= 1
			) {
				$path = $dir . '/' . $size['file'];
				$sum += is_file( $path ) ? (int) wp_filesize( $path ) : 0;
			}
		}

		return $sum;
	}

	/**
	 * Hash of the settings that decide whether converting pays off.
	 *
	 * @param array<string, mixed> $settings Normalised settings.
	 * @return string
	 */
	private function settings_hash( array $settings ): string {
		$keys = array( 'output_format', 'jpeg_quality', 'webp_quality', 'avif_quality', 'max_dimension', 'convert_png' );
		$data = array();
		foreach ( $keys as $key ) {
			$data[ $key ] = $settings[ $key ] ?? null;
		}

		return md5( (string) wp_json_encode( $data ) );
	}

	/**
	 * Signature of the file list in metadata, to notice later edits.
	 *
	 * @param array<string, mixed>|null $meta Metadata.
	 * @return string
	 */
	private function meta_signature( ?array $meta ): string {
		$meta  = $meta ?? array();
		$sizes = array();
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
			$sizes[ $name ] = array( $size['file'] ?? '', $size['width'] ?? 0, $size['height'] ?? 0 );
		}

		return md5( (string) wp_json_encode( array( $meta['file'] ?? '', $meta['width'] ?? 0, $meta['height'] ?? 0, $meta['original_image'] ?? '', $sizes ) ) );
	}

	/**
	 * Whether a backup describes the current state of the image.
	 *
	 * The backup alone decides, so a restore stays possible after the result
	 * record is gone (it is removed on uninstall).
	 *
	 * @param array<string, mixed>      $backup Backup record.
	 * @param string                    $rel    Current attached file.
	 * @param array<string, mixed>|null $meta   Current metadata.
	 * @return bool
	 */
	private function is_active( array $backup, string $rel, ?array $meta ): bool {
		return 'done' === ( $backup['state'] ?? '' )
			&& '' !== $rel
			&& ( $backup['new_attached_file'] ?? '' ) === $rel
			&& ( $backup['sig'] ?? '' ) === $this->meta_signature( $meta );
	}

	// ---------------------------------------------------------------------
	// Undo.
	// ---------------------------------------------------------------------

	/**
	 * Put the recorded state back and remove the files a run created.
	 *
	 * @param int[] $ids     Attachments to revert (all share the files).
	 * @param bool  $pattern Find the created files by name pattern (a rollback) instead of the recorded list (a restore).
	 * @param bool  $silent  Do not fail when the old file is missing.
	 * @return true|\WP_Error
	 */
	private function revert( array $ids, bool $pattern, bool $silent = false ) {
		$records = array();
		foreach ( $ids as $sibling ) {
			$record = get_post_meta( (int) $sibling, self::META_BACKUP, true );
			if ( is_array( $record ) ) {
				$records[ (int) $sibling ] = $record;
			}
		}
		if ( ! $records ) {
			return true;
		}

		// A restore must not start unless the old file is still there.
		if ( ! $pattern && ! $silent ) {
			foreach ( $records as $sibling => $record ) {
				$old_rel = (string) ( $record['attached_file'] ?? '' );
				if ( '' === $old_rel || ! is_file( $this->abs( $old_rel ) ) ) {
					return new \WP_Error( 'ifio_failed', __( 'The original file is no longer in the uploads folder, so nothing was changed.', 'impact-flow-image-optimizer' ) );
				}
				unset( $sibling );
			}
		}

		$first = reset( $records );
		$dir   = (string) ( $first['dir'] ?? '' );
		$base  = $this->basedir();
		$abs   = '' === $dir ? $base : $base . '/' . $dir;

		// 1. The records.
		$protected = array();
		foreach ( $records as $sibling => $record ) {
			update_post_meta( $sibling, '_wp_attached_file', wp_slash( (string) ( $record['attached_file'] ?? '' ) ) );
			if ( is_array( $record['metadata'] ?? null ) ) {
				update_post_meta( $sibling, '_wp_attachment_metadata', wp_slash( $record['metadata'] ) );
				foreach ( $this->meta_files( $record['metadata'], (string) $record['attached_file'] ) as $file ) {
					$protected[] = wp_basename( $file );
				}
			} else {
				delete_post_meta( $sibling, '_wp_attachment_metadata' );
			}
			$protected[] = wp_basename( (string) ( $record['attached_file'] ?? '' ) );
			clean_post_cache( $sibling );
		}

		// 2. The files this run created.
		$candidates = array();
		if ( $pattern ) {
			$listing = $this->list_dir( $abs );
			$regex   = self::name_pattern( (string) ( $first['stem'] ?? '' ), self::ANY_IMAGE_EXT );
			foreach ( (array) $listing as $name ) {
				if ( preg_match( $regex, $name ) ) {
					$candidates[] = $name;
				}
			}
		} else {
			$candidates = array_map( 'strval', (array) ( $first['files'] ?? array() ) );
		}
		if ( ! empty( $first['copy'] ) ) {
			$candidates[] = (string) $first['copy'];
		}

		$preexisting = array_map( 'strval', (array) ( $first['preexisting'] ?? array() ) );
		$delete      = array();
		foreach ( array_unique( $candidates ) as $name ) {
			if ( in_array( $name, $preexisting, true ) || in_array( $name, $protected, true ) ) {
				continue;
			}
			if ( wp_basename( $name ) !== $name || '' === $name || '.' === $name[0] ) {
				continue;
			}
			$delete[] = ( '' === $dir ? '' : $dir . '/' ) . $name;
		}
		$this->delete_unreferenced( $delete, array_keys( $records ) );

		foreach ( array_keys( $records ) as $sibling ) {
			delete_post_meta( $sibling, self::META_BACKUP );
			delete_post_meta( $sibling, self::META_RESULT );
		}

		return true;
	}

	/**
	 * Delete upload-relative files that no other attachment references.
	 *
	 * @param string[] $rels    Upload-relative paths.
	 * @param int[]    $exclude Attachments whose references do not count.
	 */
	private function delete_unreferenced( array $rels, array $exclude ): void {
		$by_dir = array();
		foreach ( $rels as $rel ) {
			if ( ! self::is_safe_rel( $rel ) ) {
				continue;
			}
			$dir = dirname( $rel );
			$dir = '.' === $dir ? '' : $dir;
			$by_dir[ $dir ][] = wp_basename( $rel );
		}

		// Our own deletions have already checked references; the delete-time
		// protection must not second-guess them.
		$suspended      = $this->deleting;
		$this->deleting = 0;

		$base = $this->basedir();
		foreach ( $by_dir as $dir => $names ) {
			$names = array_values( array_unique( $names ) );
			$used  = $this->used_elsewhere( (string) $dir, $names, $exclude );
			foreach ( array_diff( $names, $used ) as $name ) {
				$path = $base . '/' . ( '' === $dir ? '' : $dir . '/' ) . $name;
				if ( is_file( $path ) ) {
					wp_delete_file_from_directory( $path, $base );
				}
			}
		}

		$this->deleting = $suspended;
	}

	/**
	 * Which of these files do other attachments still reference?
	 *
	 * Looks at the attached file, the metadata and the backup record of every
	 * attachment outside `$exclude`.
	 *
	 * @param string   $dir     Upload-relative directory.
	 * @param string[] $names   File names in that directory.
	 * @param int[]    $exclude Attachments whose references do not count.
	 * @return string[] The names that are in use.
	 */
	private function used_elsewhere( string $dir, array $names, array $exclude ): array {
		global $wpdb;

		if ( ! $names ) {
			return array();
		}

		$prefix = '' === $dir ? '' : $dir . '/';
		$wanted = array();
		foreach ( $names as $name ) {
			$wanted[ $prefix . $name ] = $name;
		}

		$used    = array();
		$exclude = array_map( 'intval', $exclude );

		$equals = array();
		$likes  = array();
		foreach ( $wanted as $rel => $name ) {
			$equals[] = $wpdb->prepare( 'meta_value = %s', $rel );
			$likes[]  = $wpdb->prepare( 'meta_value LIKE %s', '%' . $wpdb->esc_like( $name ) . '%' );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Reference check across all attachments, which must never be answered from a cache. Each fragment is built with $wpdb->prepare().
		$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND (" . implode( ' OR ', $equals ) . ')', ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( ! in_array( (int) $row['post_id'], $exclude, true ) && isset( $wanted[ $row['meta_value'] ] ) ) {
				$used[] = $wanted[ $row['meta_value'] ];
			}
		}

		foreach ( array( '_wp_attachment_metadata', self::META_BACKUP ) as $key ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND (", $key ) . implode( ' OR ', $likes ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $rows as $row ) {
				if ( in_array( (int) $row['post_id'], $exclude, true ) ) {
					continue;
				}
				$value = maybe_unserialize( $row['meta_value'] );
				if ( ! is_array( $value ) ) {
					continue;
				}
				$refs = self::META_BACKUP === $key ? $this->backup_files( $value ) : $this->meta_files( $value, '' );
				foreach ( $refs as $ref ) {
					if ( isset( $wanted[ $ref ] ) ) {
						$used[] = $wanted[ $ref ];
					}
				}
			}
		}
		// phpcs:enable

		return array_values( array_unique( $used ) );
	}

	/**
	 * Every upload-relative file a metadata array names.
	 *
	 * @param array<string, mixed> $meta     Attachment metadata.
	 * @param string               $attached Attached file, used when the metadata has no `file`.
	 * @return string[]
	 */
	private function meta_files( array $meta, string $attached ): array {
		$file  = (string) ( $meta['file'] ?? $attached );
		$dir   = dirname( $file );
		$dir   = '.' === $dir ? '' : $dir . '/';
		$files = array();
		if ( '' !== $file ) {
			$files[] = $file;
		}
		if ( '' !== $attached ) {
			$files[] = $attached;
		}
		if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
			$files[] = $dir . wp_basename( $meta['original_image'] );
		}
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
				$files[] = $dir . wp_basename( $size['file'] );
			}
		}

		return array_values( array_unique( $files ) );
	}

	/**
	 * Every upload-relative file a backup record stands for.
	 *
	 * @param array<string, mixed> $backup Backup record.
	 * @return string[]
	 */
	private function backup_files( array $backup ): array {
		$files = array();
		$old   = isset( $backup['metadata'] ) && is_array( $backup['metadata'] ) ? $backup['metadata'] : array();
		foreach ( $this->meta_files( $old, (string) ( $backup['attached_file'] ?? '' ) ) as $file ) {
			$files[] = $file;
		}

		$dir = (string) ( $backup['dir'] ?? '' );
		$dir = '' === $dir ? '' : $dir . '/';
		foreach ( (array) ( $backup['files'] ?? array() ) as $name ) {
			$files[] = $dir . wp_basename( (string) $name );
		}
		foreach ( (array) ( $backup['leftovers'] ?? array() ) as $rel ) {
			$files[] = (string) $rel;
		}

		return array_values( array_unique( array_filter( $files, array( self::class, 'is_safe_rel' ) ) ) );
	}

	/**
	 * Whether an upload-relative path is plain and stays inside the uploads folder.
	 *
	 * @param mixed $rel Path.
	 * @return bool
	 */
	private static function is_safe_rel( $rel ): bool {
		if ( ! is_string( $rel ) || '' === $rel || '/' === $rel[0] || false !== strpos( $rel, '\\' ) || false !== strpos( $rel, "\0" ) ) {
			return false;
		}

		foreach ( explode( '/', $rel ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part ) {
				return false;
			}
		}

		return true;
	}

	// ---------------------------------------------------------------------
	// Library scanning.
	// ---------------------------------------------------------------------

	/**
	 * Collect IDs whose status matches, scanning chunk after chunk.
	 *
	 * @param int      $after_id Cursor.
	 * @param int      $limit    Maximum number of IDs.
	 * @param callable $matches  Receives a status array and returns whether to keep the ID.
	 * @return int[]
	 */
	private function scan_ids( int $after_id, int $limit, callable $matches ): array {
		$limit    = max( 0, $limit );
		$settings = Plugin::settings();
		$found    = array();
		$cursor   = max( 0, $after_id );

		while ( count( $found ) < $limit ) {
			$ids = $this->image_ids_after( $cursor, self::CHUNK );
			if ( ! $ids ) {
				break;
			}

			_prime_post_caches( $ids, false, true );
			foreach ( $ids as $id ) {
				if ( $matches( $this->inspect( $id, $settings ) ) ) {
					$found[] = $id;
					if ( count( $found ) >= $limit ) {
						break;
					}
				}
			}

			$cursor = (int) end( $ids );
			if ( count( $ids ) < self::CHUNK ) {
				break;
			}
			$this->free_memory();
		}

		return $found;
	}

	/**
	 * Image attachment IDs above a cursor, ascending.
	 *
	 * A direct query on purpose: it is not language filtered (Polylang would
	 * hide the other languages' media) and it must see every attachment.
	 *
	 * @param int $after Cursor.
	 * @param int $limit Number of IDs.
	 * @return int[]
	 */
	private function image_ids_after( int $after, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- An uncached ID cursor over the whole library, deliberately not language filtered.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status NOT IN ('trash', 'auto-draft') AND post_mime_type LIKE %s AND ID > %d ORDER BY ID ASC LIMIT %d",
				'image/%',
				$after,
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Drop in-memory caches between chunks to keep memory flat.
	 *
	 * Not clean_post_cache(): caching plugins purge pages on that hook, and
	 * counting images must not have side effects.
	 */
	private function free_memory(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Attachments that share an attached file (Polylang media translations).
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $rel Upload-relative path.
	 * @return int[] Ascending, always containing `$id`.
	 */
	private function siblings( int $id, string $rel ): array {
		$ids = array( $id );
		if ( '' === $rel ) {
			return $ids;
		}

		global $wpdb;

		// A direct query on purpose: WP_Query would be language filtered by Polylang
		// and this has to find every translation that shares the file.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uncached on purpose; must see the current state.
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s", $rel ) );
		foreach ( (array) $found as $sibling ) {
			$sibling = (int) $sibling;
			// The database compares case-insensitively; the file system may not.
			if ( (string) get_post_meta( $sibling, '_wp_attached_file', true ) === $rel && 'attachment' === get_post_type( $sibling ) ) {
				$ids[] = $sibling;
			}
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		return $ids;
	}

	// ---------------------------------------------------------------------
	// Small helpers.
	// ---------------------------------------------------------------------

	/**
	 * Load the core files the conversion needs.
	 */
	private function load_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	}

	/**
	 * Register the shutdown handler that undoes a run killed by a fatal error.
	 */
	private function register_shutdown(): void {
		if ( self::$shutdown_registered ) {
			return;
		}

		self::$shutdown_registered = true;
		register_shutdown_function(
			function (): void {
				$job = self::$job;
				if ( ! $job ) {
					return;
				}

				self::$job = null;
				$this->revert( (array) $job['ids'], true, true );
				foreach ( (array) $job['ids'] as $sibling ) {
					$this->store_failure( (int) $sibling, 'interrupted', __( 'The run was stopped by a fatal error and has been undone.', 'impact-flow-image-optimizer' ) );
				}
				\WP_Upgrader::release_lock( (string) $job['lock'] );
			}
		);
	}

	/**
	 * Whether a lock is held and not yet expired.
	 *
	 * @param int $lock_id ID the lock was taken on.
	 * @return bool
	 */
	private function is_locked( int $lock_id ): bool {
		$name = 'ifio_' . $lock_id . '.lock';
		// The lock is written with a raw query, so skip cached values.
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$value = get_option( $name );

		return $value && (int) $value > time() - self::LOCK_TTL;
	}

	/**
	 * Whether the ID is an image attachment.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private function is_image_attachment( int $id ): bool {
		$post = get_post( $id );
		return $post && 'attachment' === $post->post_type && 0 === strpos( (string) $post->post_mime_type, 'image/' );
	}

	/**
	 * Raw attachment metadata, without filters.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	private function raw_meta( int $id ): array {
		$meta = get_post_meta( $id, '_wp_attachment_metadata', true );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Uploads base directory.
	 *
	 * @return string
	 */
	private function basedir(): string {
		$dirs = wp_get_upload_dir();
		return rtrim( (string) $dirs['basedir'], '/' );
	}

	/**
	 * Absolute path of an upload-relative path.
	 *
	 * @param string $rel Upload-relative path.
	 * @return string
	 */
	private function abs( string $rel ): string {
		return $this->basedir() . '/' . ltrim( $rel, '/' );
	}

	/**
	 * Upload-relative path of an absolute path, or '' if it is outside the uploads folder.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private function relative_to_uploads( string $path ): string {
		$base = $this->basedir() . '/';
		return 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : '';
	}

	/**
	 * Path of a file next to another upload-relative file.
	 *
	 * @param string $rel  Upload-relative path of the neighbour.
	 * @param string $name File name.
	 * @return string
	 */
	private function sibling_rel( string $rel, string $name ): string {
		$dir = dirname( $rel );
		return '.' === $dir ? $name : $dir . '/' . $name;
	}

	/**
	 * MIME type for a file name, limited to what this tool handles.
	 *
	 * @param string $name File name.
	 * @return string '' for anything else.
	 */
	private static function mime_from_name( string $name ): string {
		return self::EXT_MIME[ strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ] ?? '';
	}

	/**
	 * Regular expression for files that belong to a stem.
	 *
	 * Matches stem.ext, stem-WxH.ext, stem-scaled.ext and stem-rotated.ext.
	 *
	 * @param string $stem    File-name stem.
	 * @param string $ext_alt Regular-expression alternation of extensions.
	 * @return string
	 */
	private static function name_pattern( string $stem, string $ext_alt ): string {
		return '/^' . preg_quote( $stem, '/' ) . '(?:-\d+x\d+|-scaled|-rotated)?\.(?:' . $ext_alt . ')$/i';
	}

	/**
	 * Names of the files in a directory.
	 *
	 * @param string $dir Absolute directory.
	 * @return string[]|null Null when it cannot be read.
	 */
	private function list_dir( string $dir ): ?array {
		$names = is_dir( $dir ) ? scandir( $dir ) : false;
		if ( false === $names ) {
			return null;
		}

		return array_values( array_diff( $names, array( '.', '..' ) ) );
	}
}
