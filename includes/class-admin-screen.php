<?php
/**
 * Admin screen, Media Library column and row actions.
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace ImpactFlow\Image_Optimizer;

/**
 * Renders the Media > Optimise images screen and the Media Library additions.
 */
final class Admin_Screen {
	public const PAGE_SLUG = 'ifio-optimise';
	public const BULK      = 'ifio_optimise';
	public const MAX_IDS   = 500;

	/** @var Media_Optimizer */
	private Media_Optimizer $optimizer;

	/** @var string */
	private string $hook = '';

	/** @var array<int, array<string, mixed>> */
	private array $status_cache = array();

	/**
	 * Set up dependencies.
	 *
	 * @param Media_Optimizer $optimizer Optimiser.
	 */
	public function __construct( Media_Optimizer $optimizer ) {
		$this->optimizer = $optimizer;
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'bulk_actions-upload', array( $this, 'add_bulk_action' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_action' ), 10, 3 );
		add_filter( 'manage_media_columns', array( $this, 'add_media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_media_column' ), 10, 2 );
		add_filter( 'media_row_actions', array( $this, 'add_row_actions' ), 10, 2 );
	}

	/**
	 * Add Media > Optimise images.
	 */
	public function add_menu(): void {
		$hook = add_media_page(
			__( 'Optimise images', 'impact-flow-image-optimizer' ),
			__( 'Optimise images', 'impact-flow-image-optimizer' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);

		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Parse a comma-separated list of attachment IDs.
	 *
	 * @param string $value Raw value.
	 * @return array{ids: int[], truncated: bool}
	 */
	public static function parse_ids( string $value ): array {
		$ids = array();
		foreach ( explode( ',', $value ) as $part ) {
			$part = trim( $part );
			if ( '' !== $part && ctype_digit( $part ) && (int) $part > 0 ) {
				$ids[ (int) $part ] = (int) $part;
			}
		}

		$ids = array_values( $ids );

		return array(
			'ids'       => array_slice( $ids, 0, self::MAX_IDS ),
			'truncated' => count( $ids ) > self::MAX_IDS,
		);
	}

	/**
	 * Whether the Media Library is showing the list view.
	 */
	private function is_list_mode(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['mode'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return 'list' === sanitize_key( wp_unslash( $_GET['mode'] ) );
		}

		return 'list' === get_user_option( 'media_library_mode', get_current_user_id() );
	}

	/**
	 * Load the script and styles where they are needed.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		$is_page = '' !== $this->hook && $this->hook === $hook_suffix;
		$is_list = 'upload.php' === $hook_suffix && $this->is_list_mode();
		if ( ! $is_page && ! $is_list ) {
			return;
		}

		$url = plugins_url( 'assets/', IFIO_FILE );
		wp_enqueue_style( 'ifio-admin', $url . 'admin.css', array(), IFIO_VERSION );
		wp_enqueue_script( 'ifio-admin', $url . 'admin.js', array( 'wp-api-fetch', 'wp-i18n' ), IFIO_VERSION, true );
		wp_set_script_translations( 'ifio-admin', 'impact-flow-image-optimizer' );

		$parsed = array(
			'ids'       => array(),
			'truncated' => false,
		);
		if ( $is_page ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$parsed = self::parse_ids( isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '' );
		}

		$data = array(
			'mode'      => $is_page ? 'page' : 'list',
			'ids'       => $parsed['ids'],
			'truncated' => $parsed['truncated'],
			'names'     => (object) self::file_names( $parsed['ids'] ),
			'editUrl'   => admin_url( 'post.php?action=edit&post=' ),
		);

		wp_add_inline_script( 'ifio-admin', 'window.ifioAdmin = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * File names of the selected images, for progress and failure messages.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int, string>
	 */
	private static function file_names( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}

		_prime_post_caches( $ids, false, true );
		$names = array();
		foreach ( $ids as $id ) {
			$file = 'attachment' === get_post_type( $id ) ? get_attached_file( $id ) : '';
			if ( $file ) {
				$names[ $id ] = wp_basename( (string) $file );
			}
		}

		return $names;
	}

	/**
	 * Add the bulk action to the Media Library list view.
	 *
	 * @param array<string, string> $actions Bulk actions.
	 * @return array<string, string>
	 */
	public function add_bulk_action( array $actions ): array {
		if ( current_user_can( 'manage_options' ) ) {
			$actions[ self::BULK ] = __( 'Optimise images', 'impact-flow-image-optimizer' );
		}

		return $actions;
	}

	/**
	 * Send the selected items to the optimise screen.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Bulk action.
	 * @param array  $post_ids    Selected IDs.
	 * @return string
	 */
	public function handle_bulk_action( $redirect_to, $action, $post_ids ): string {
		if ( self::BULK !== $action || ! current_user_can( 'manage_options' ) ) {
			return (string) $redirect_to;
		}

		$ids = array_slice( array_values( array_unique( array_filter( array_map( static fn( $value ): int => absint( $value ), (array) $post_ids ) ) ) ), 0, self::MAX_IDS );
		if ( ! $ids ) {
			return (string) $redirect_to;
		}

		return add_query_arg(
			array(
				'page' => self::PAGE_SLUG,
				'ids'  => implode( ',', $ids ),
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * Render Media > Optimise images.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'impact-flow-image-optimizer' ) );
		}

		$settings = Plugin::settings();
		$format   = (string) $settings['output_format'];
		$page_url = admin_url( 'upload.php?page=' . self::PAGE_SLUG );
		$media    = admin_url( 'options-media.php' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$parsed = self::parse_ids( isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '' );
		?>
		<div class="wrap ifio-wrap">
			<h1><?php esc_html_e( 'Optimise images', 'impact-flow-image-optimizer' ); ?></h1>
			<p><?php esc_html_e( 'Converts images that are already in the Media Library the same way new uploads are converted, using this server. Originals are kept, and every image can be restored.', 'impact-flow-image-optimizer' ); ?></p>

			<?php if ( 'original' === $format ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
						echo esc_html( sprintf( /* translators: %d: maximum image dimension in pixels. */ __( 'The image format is set to keep the original format, so only images larger than %d pixels on the longest edge are processed.', 'impact-flow-image-optimizer' ), (int) $settings['max_dimension'] ) );
						?>
						<a href="<?php echo esc_url( $media ); ?>"><?php esc_html_e( 'Change this under Settings → Media.', 'impact-flow-image-optimizer' ); ?></a>
					</p>
				</div>
			<?php elseif ( ! wp_image_editor_supports( array( 'mime_type' => 'image/' . $format ) ) ) : ?>
				<div class="notice notice-error inline">
					<p>
						<?php
						echo esc_html( sprintf( /* translators: %s: selected format, for example WebP. */ __( 'This server cannot create %s images, so images cannot be converted.', 'impact-flow-image-optimizer' ), strtoupper( $format ) ) );
						?>
						<a href="<?php echo esc_url( $media ); ?>"><?php esc_html_e( 'Choose another format under Settings → Media.', 'impact-flow-image-optimizer' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<noscript>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'This screen needs JavaScript. Enable it in your browser, or use WP-CLI: wp ifio optimise.', 'impact-flow-image-optimizer' ); ?></p></div>
			</noscript>

			<div id="ifio-app" class="ifio-app">
				<?php if ( $parsed['ids'] ) : ?>
					<p class="ifio-scope">
						<strong>
							<?php
							echo esc_html( sprintf( /* translators: %d: number of selected images. */ _n( '%d selected image', '%d selected images', count( $parsed['ids'] ), 'impact-flow-image-optimizer' ), count( $parsed['ids'] ) ) );
							?>
						</strong>
						<?php if ( $parsed['truncated'] ) : ?>
							<?php echo esc_html( sprintf( /* translators: %d: maximum number of images. */ __( '(only the first %d are used)', 'impact-flow-image-optimizer' ), self::MAX_IDS ) ); ?>
						<?php endif; ?>
						<a href="<?php echo esc_url( $page_url ); ?>"><?php esc_html_e( 'Work on all images instead', 'impact-flow-image-optimizer' ); ?></a>
					</p>
				<?php endif; ?>

				<div id="ifio-loading" class="ifio-loading" role="status">
					<span class="spinner is-active ifio-spinner" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Loading the image summary…', 'impact-flow-image-optimizer' ); ?></span>
				</div>

				<div id="ifio-error" class="notice notice-error inline" role="alert" hidden>
					<p>
						<span id="ifio-error-text"></span>
						<button type="button" class="button" id="ifio-retry-load"><?php esc_html_e( 'Try again', 'impact-flow-image-optimizer' ); ?></button>
					</p>
				</div>

				<div id="ifio-summary" hidden>
					<h2 id="ifio-summary-heading" tabindex="-1"><?php esc_html_e( 'Library summary', 'impact-flow-image-optimizer' ); ?></h2>
					<table class="widefat striped ifio-table">
						<caption class="screen-reader-text"><?php esc_html_e( 'Images by state', 'impact-flow-image-optimizer' ); ?></caption>
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'State', 'impact-flow-image-optimizer' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Images', 'impact-flow-image-optimizer' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Details', 'impact-flow-image-optimizer' ); ?></th>
							</tr>
						</thead>
						<tbody id="ifio-summary-rows"></tbody>
					</table>
					<p class="description ifio-backup">
						<?php esc_html_e( 'Keep a site backup before the first run. Originals stay on the server, so disk use grows.', 'impact-flow-image-optimizer' ); ?>
					</p>
				</div>

				<p class="ifio-controls" id="ifio-controls" hidden>
					<button type="button" class="button button-primary" id="ifio-toggle"></button>
					<button type="button" class="button" id="ifio-retry-failed" hidden></button>
				</p>

				<div id="ifio-progress" class="ifio-progress" hidden>
					<label for="ifio-bar" id="ifio-bar-label"><?php esc_html_e( 'Progress', 'impact-flow-image-optimizer' ); ?></label>
					<progress id="ifio-bar" max="1" value="0"></progress>
					<p id="ifio-count"></p>
					<p id="ifio-saved"></p>
					<p id="ifio-current"></p>
				</div>

				<div id="ifio-result" class="notice notice-info inline" tabindex="-1" hidden><p id="ifio-result-text"></p></div>

				<div id="ifio-failures" class="ifio-failures" hidden>
					<h2 id="ifio-failures-heading"><?php esc_html_e( 'Images with problems', 'impact-flow-image-optimizer' ); ?></h2>
					<ul id="ifio-failure-list"></ul>
				</div>

				<div id="ifio-live" class="screen-reader-text" role="status" aria-live="polite" aria-atomic="true"></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Cached optimiser status for one image.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	private function status( int $id ): array {
		if ( ! isset( $this->status_cache[ $id ] ) ) {
			$this->status_cache[ $id ] = $this->optimizer->status( $id );
		}

		return $this->status_cache[ $id ];
	}

	/**
	 * Add an image-health column to the Media Library list view.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_media_column( array $columns ): array {
		// Core prints column headings without escaping.
		$columns['ifio_health'] = esc_html__( 'Image health', 'impact-flow-image-optimizer' );
		return $columns;
	}

	/**
	 * Mime types served for the full size and every generated size.
	 *
	 * @param int $id Attachment ID.
	 * @return string[]
	 */
	private static function served_mimes( int $id ): array {
		$metadata = wp_get_attachment_metadata( $id );
		$file     = is_array( $metadata ) && ! empty( $metadata['file'] ) ? (string) $metadata['file'] : (string) get_post_meta( $id, '_wp_attached_file', true );
		$mimes    = array();

		if ( '' !== $file ) {
			$type = wp_check_filetype( $file );
			if ( ! empty( $type['type'] ) ) {
				$mimes[] = (string) $type['type'];
			}
		}

		foreach ( is_array( $metadata ) ? ( $metadata['sizes'] ?? array() ) : array() as $size ) {
			if ( is_array( $size ) && ! empty( $size['mime-type'] ) ) {
				$mimes[] = (string) $size['mime-type'];
			}
		}

		return $mimes;
	}

	/**
	 * Name the format that is actually served.
	 *
	 * WebP or AVIF is only reported when the full size and every size use it.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function format_label( int $id ): string {
		$all = self::served_mimes( $id );
		if ( ! $all ) {
			return __( 'Unknown format', 'impact-flow-image-optimizer' );
		}

		$modern = array(
			'image/webp' => 'WebP',
			'image/avif' => 'AVIF',
		);
		$count  = 0;
		foreach ( $all as $mime ) {
			if ( isset( $modern[ $mime ] ) ) {
				++$count;
			}
		}

		if ( $count > 0 ) {
			return ( count( $all ) === $count && 1 === count( array_unique( $all ) ) ) ? $modern[ $all[0] ] : __( 'Mixed formats', 'impact-flow-image-optimizer' );
		}

		$subtype = strtoupper( (string) substr( $all[0], (int) strpos( $all[0], '/' ) + 1 ) );
		return '' !== $subtype ? $subtype : __( 'Unknown format', 'impact-flow-image-optimizer' );
	}

	/**
	 * Describe the saving or the state in plain words.
	 *
	 * @param array<string, mixed> $status Optimiser status.
	 */
	public static function saving_text( array $status ): string {
		$state  = (string) ( $status['state'] ?? '' );
		$before = max( 0, (int) ( $status['before'] ?? 0 ) );
		$after  = max( 0, (int) ( $status['after'] ?? 0 ) );

		if ( 'optimised' === $state && $before > 0 && $after > 0 && $after < $before ) {
			$percent = max( 1, (int) round( ( 1 - $after / $before ) * 100 ) );
			return sprintf(
				/* translators: 1: saving as a percentage, 2: saved size, for example 1.2 MB. */
				__( 'Saved %1$d%% (%2$s)', 'impact-flow-image-optimizer' ),
				$percent,
				(string) size_format( $before - $after )
			);
		}

		$message = trim( (string) ( $status['message'] ?? '' ) );
		if ( '' !== $message ) {
			return $message;
		}

		$labels = array(
			'pending'     => __( 'Not optimised yet', 'impact-flow-image-optimizer' ),
			'processing'  => __( 'Being optimised', 'impact-flow-image-optimizer' ),
			'optimised'   => __( 'Optimised', 'impact-flow-image-optimizer' ),
			'current'     => __( 'Already optimised', 'impact-flow-image-optimizer' ),
			'skipped'     => __( 'No saving possible', 'impact-flow-image-optimizer' ),
			'failed'      => __( 'Optimising failed', 'impact-flow-image-optimizer' ),
			'unsupported' => __( 'Not supported', 'impact-flow-image-optimizer' ),
		);

		return $labels[ $state ] ?? '';
	}

	/**
	 * Show format, saving and alternative-text state without changing editorial data.
	 *
	 * @param string $column_name   Column name.
	 * @param int    $attachment_id Attachment ID.
	 */
	public function render_media_column( string $column_name, int $attachment_id ): void {
		if ( 'ifio_health' !== $column_name || ! wp_attachment_is_image( $attachment_id ) ) {
			return;
		}

		echo '<div class="ifio-health" tabindex="-1">';
		printf( '<strong class="ifio-format">%s</strong><br />', esc_html( self::format_label( $attachment_id ) ) );
		printf(
			'<span class="ifio-state" role="status" aria-live="polite">%s</span><br />',
			esc_html( self::saving_text( $this->status( $attachment_id ) ) )
		);

		$alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		if ( '' === $alt ) {
			if ( get_post_meta( $attachment_id, '_ifio_decorative', true ) ) {
				echo '<span>' . esc_html__( 'Decorative: confirmed', 'impact-flow-image-optimizer' ) . '</span>';
			} else {
				echo '<span style="color:#b32d2e">' . esc_html__( 'Alt text: review required', 'impact-flow-image-optimizer' ) . '</span>';
			}
		} else {
			echo '<span>' . esc_html__( 'Alt text: present', 'impact-flow-image-optimizer' ) . '</span>';
		}
		echo '</div>';
	}

	/**
	 * Add Optimise and Restore original to the row actions.
	 *
	 * They are buttons, handled by admin.js through the REST API, because a
	 * state change must not be a GET link.
	 *
	 * @param array<string, string> $actions Row actions.
	 * @param \WP_Post              $post    Attachment.
	 * @return array<string, string>
	 */
	public function add_row_actions( array $actions, $post ): array {
		if ( ! $post instanceof \WP_Post || ! wp_attachment_is_image( $post ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$status   = $this->status( $post->ID );
		$optimise = in_array( (string) ( $status['state'] ?? '' ), array( 'pending', 'failed' ), true );
		$restore  = ! empty( $status['can_restore'] );
		if ( ! $optimise && ! $restore ) {
			return $actions;
		}

		$button = static function ( string $action, string $label, bool $visible, int $id ): string {
			return sprintf(
				'<button type="button" class="button-link ifio-row-action" data-ifio-action="%1$s" data-id="%2$d"%3$s>%4$s</button>',
				esc_attr( $action ),
				$id,
				$visible ? '' : ' hidden',
				esc_html( $label )
			);
		};

		$actions['ifio'] = '<span class="ifio-slot">'
			. $button( 'optimise', __( 'Optimise', 'impact-flow-image-optimizer' ), $optimise, $post->ID )
			. $button( 'restore', __( 'Restore original', 'impact-flow-image-optimizer' ), $restore, $post->ID )
			. '<span class="ifio-slot-result" tabindex="-1"></span></span>';

		return $actions;
	}
}
