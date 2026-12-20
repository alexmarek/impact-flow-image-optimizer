<?php
/**
 * Standalone checks for the admin screen, REST layer and plugin wiring.
 *
 * The optimiser itself is replaced by a stub; it has its own tests.
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace {
	/** Core's image editor chooser, which lives in the global namespace. */
	function _wp_image_editor_choose() {
		return $GLOBALS['ifio_editor'];
	}

	/** Minimal WP_Post stand-in. */
	class WP_Post {
		/** @var int */
		public $ID = 0;
		/** @var string */
		public $post_type = 'attachment';
	}

	/** Minimal WP_Error stand-in. */
	class WP_Error {
		/** @var string */
		private $code;
		/** @var string */
		private $message;
		/** @var mixed */
		private $data;

		/**
		 * Constructor.
		 *
		 * @param string $code    Code.
		 * @param string $message Message.
		 * @param mixed  $data    Data.
		 */
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		/** Error code. */
		public function get_error_code() {
			return $this->code;
		}

		/** Error message. */
		public function get_error_message() {
			return $this->message;
		}

		/** Error data. */
		public function get_error_data() {
			return $this->data;
		}
	}

	/** Minimal response stand-in. */
	class WP_HTTP_Response {
		/** @var array<string, string> */
		public $headers = array();
		/** @var mixed */
		public $data;

		/**
		 * Constructor.
		 *
		 * @param mixed $data Data.
		 */
		public function __construct( $data = null ) {
			$this->data = $data;
		}

		/**
		 * Set a header.
		 *
		 * @param string $key   Name.
		 * @param string $value Value.
		 */
		public function header( $key, $value ) {
			$this->headers[ $key ] = $value;
		}
	}

	/** REST response stand-in. */
	class WP_REST_Response extends WP_HTTP_Response {
		/** Data. */
		public function get_data() {
			return $this->data;
		}

		/** @param mixed $data Data. */
		public function set_data( $data ) {
			$this->data = $data;
		}
	}

	/** Request stand-in with array access. */
	class WP_REST_Request implements ArrayAccess {
		/** @var array<string, mixed> */
		public $params;
		/** @var string */
		public $route = '';

		/**
		 * Constructor.
		 *
		 * @param array<string, mixed> $params Params.
		 * @param string               $route  Route.
		 */
		public function __construct( array $params = array(), string $route = '' ) {
			$this->params = $params;
			$this->route  = $route;
		}

		/** Route. */
		public function get_route() {
			return $this->route;
		}

		/** @param mixed $o Offset. */
		#[\ReturnTypeWillChange]
		public function offsetExists( $o ) {
			return isset( $this->params[ $o ] );
		}

		/** @param mixed $o Offset. */
		#[\ReturnTypeWillChange]
		public function offsetGet( $o ) {
			return $this->params[ $o ] ?? null;
		}

		/**
		 * Unused.
		 *
		 * @param mixed $o Offset.
		 * @param mixed $v Value.
		 */
		#[\ReturnTypeWillChange]
		public function offsetSet( $o, $v ) {
			$this->params[ $o ] = $v;
		}

		/** @param mixed $o Offset. */
		#[\ReturnTypeWillChange]
		public function offsetUnset( $o ) {
			unset( $this->params[ $o ] );
		}
	}
}

namespace ImpactFlow\Image_Optimizer {
	define( 'ABSPATH', __DIR__ );
	define( 'IFIO_VERSION', 'test' );
	define( 'IFIO_FILE', dirname( __DIR__ ) . '/impact-flow-image-optimizer.php' );
	define( 'MB_IN_BYTES', 1048576 );

	$GLOBALS['ifio_caps']      = array(
		'manage_options' => true,
		'upload_files'   => true,
		'edit_post'      => true,
	);
	$GLOBALS['ifio_logged_in'] = true;
	$GLOBALS['ifio_meta']      = array();
	$GLOBALS['ifio_attach']    = array();
	$GLOBALS['ifio_routes']    = array();
	$GLOBALS['ifio_editor']    = 'WP_Image_Editor_GD';
	$GLOBALS['ifio_status']    = array();

	// WordPress stubs.
	function __( string $text ): string {
		return $text;
	}

	function esc_html__( string $text ): string {
		return esc_html( $text );
	}

	function esc_html( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}

	function esc_attr( $text ): string {
		return esc_html( $text );
	}

	function esc_url( $url ): string {
		return (string) $url;
	}

	function admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/' . $path;
	}

	function add_query_arg( array $args, string $url ): string {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
	}

	function size_format( $bytes ) {
		return $bytes ? round( $bytes / 1048576, 1 ) . ' MB' : false;
	}

	function absint( $value ): int {
		return abs( (int) $value );
	}

	function current_user_can( string $cap ): bool {
		return ! empty( $GLOBALS['ifio_caps'][ $cap ] );
	}

	function is_user_logged_in(): bool {
		return $GLOBALS['ifio_logged_in'];
	}

	function is_wp_error( $thing ): bool {
		return $thing instanceof \WP_Error;
	}

	function rest_ensure_response( $data ) {
		return $data instanceof \WP_HTTP_Response ? $data : new \WP_REST_Response( $data );
	}

	function register_rest_route( string $ns, string $route, array $args ): void {
		$GLOBALS['ifio_routes'][ $ns . $route ] = $args;
	}

	function add_action(): void {}

	function add_filter(): void {}

	function get_post( int $id ) {
		if ( empty( $GLOBALS['ifio_attach'][ $id ] ) ) {
			return null;
		}
		$post            = new \WP_Post();
		$post->ID        = $id;
		$post->post_type = $GLOBALS['ifio_attach'][ $id ]['type'] ?? 'attachment';
		return $post;
	}

	function wp_attachment_is_image( $post ): bool {
		return true;
	}

	function get_the_title( int $id ): string {
		return 'Title ' . $id;
	}

	function get_edit_post_link( int $id ): string {
		return 'https://example.test/wp-admin/post.php?post=' . $id . '&action=edit';
	}

	function get_attached_file( int $id ) {
		return '/uploads/2026/12/photo-' . $id . '.webp';
	}

	function wp_basename( string $path ): string {
		return basename( $path );
	}

	function wp_get_attachment_metadata( int $id ) {
		return $GLOBALS['ifio_attach'][ $id ]['meta'] ?? false;
	}

	function get_post_meta( int $id, string $key ) {
		return $GLOBALS['ifio_meta'][ $id ][ $key ] ?? '';
	}

	function wp_check_filetype( string $file ): array {
		$map = array(
			'jpg'  => 'image/jpeg',
			'webp' => 'image/webp',
			'avif' => 'image/avif',
			'png'  => 'image/png',
		);
		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		return array( 'type' => $map[ $ext ] ?? false );
	}

	function get_option( string $name, $default = false ) {
		unset( $name );
		return $default;
	}

	function wp_image_editor_supports(): bool {
		return true;
	}

	function wp_max_upload_size(): int {
		return 64 * MB_IN_BYTES;
	}

	function sanitize_key( string $value ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $value ) ?? '' );
	}

	function selected( $a, $b, bool $echo = true ): string {
		return $a === $b ? ' selected="selected"' : '';
	}

	function checked( $a, $b, bool $echo = true ): string {
		return $a === $b ? ' checked="checked"' : '';
	}

	function is_multisite(): bool {
		return false;
	}

	// Collaborators replaced by stubs.
	final class Media_Optimizer {
		/** Register. */
		public function register(): void {}

		/**
		 * Optimise: the image always ends up optimised.
		 *
		 * @param int  $id    ID.
		 * @param bool $force Force.
		 */
		public function optimise( int $id, bool $force = false ) {
			unset( $id, $force );
			return array( 'state' => 'optimised', 'reason' => '', 'message' => '', 'before' => 100, 'after' => 40, 'can_restore' => true );
		}

		/**
		 * Status.
		 *
		 * @param int $id ID.
		 */
		public function status( int $id ): array {
			return $GLOBALS['ifio_status'][ $id ] ?? array(
				'state'       => 'pending',
				'reason'      => '',
				'message'     => 'Not optimised yet',
				'before'      => 0,
				'after'       => 0,
				'can_restore' => false,
			);
		}
	}

	final class Legacy_Urls {
		/** Register. */
		public function register(): void {}
	}

	require_once dirname( __DIR__ ) . '/includes/class-image-policy.php';
	require_once dirname( __DIR__ ) . '/includes/class-rest.php';
	require_once dirname( __DIR__ ) . '/includes/class-admin-screen.php';
	require_once dirname( __DIR__ ) . '/includes/class-plugin.php';

	/**
	 * Fail with a useful message.
	 */
	function ifio_assert( bool $condition, string $message ): void {
		if ( ! $condition ) {
			fwrite( STDERR, "FAIL: {$message}\n" );
			exit( 1 );
		}
	}

	// ID parsing for the deep link.
	$parsed = Admin_Screen::parse_ids( '3, 1,abc,-4,3,0,7x,2' );
	ifio_assert( array( 3, 1, 2 ) === $parsed['ids'], 'Only positive, unique integers should be kept, in order.' );
	ifio_assert( false === $parsed['truncated'], 'A short list is not truncated.' );
	$parsed = Admin_Screen::parse_ids( implode( ',', range( 1, 600 ) ) );
	ifio_assert( 500 === count( $parsed['ids'] ) && true === $parsed['truncated'], 'The list should be capped at 500 and flagged.' );
	ifio_assert( array() === Admin_Screen::parse_ids( '' )['ids'], 'An empty value gives no IDs.' );

	// Format shown in the Media Library column.
	$GLOBALS['ifio_attach'][1] = array(
		'meta' => array(
			'file'  => '2026/12/a.webp',
			'sizes' => array(
				'medium'    => array( 'mime-type' => 'image/webp' ),
				'thumbnail' => array( 'mime-type' => 'image/webp' ),
			),
		),
	);
	ifio_assert( 'WebP' === Admin_Screen::format_label( 1 ), 'All sizes WebP should read WebP.' );
	$GLOBALS['ifio_attach'][2] = array(
		'meta' => array(
			'file'  => '2026/12/b.webp',
			'sizes' => array(
				'medium'    => array( 'mime-type' => 'image/webp' ),
				'thumbnail' => array( 'mime-type' => 'image/jpeg' ),
			),
		),
	);
	ifio_assert( 'Mixed formats' === Admin_Screen::format_label( 2 ), 'Partly modern images should read Mixed formats.' );
	$GLOBALS['ifio_attach'][3] = array(
		'meta' => array(
			'file'  => '2026/12/c.jpg',
			'sizes' => array( 'medium' => array( 'mime-type' => 'image/webp' ) ),
		),
	);
	ifio_assert( 'Mixed formats' === Admin_Screen::format_label( 3 ), 'A JPEG full size with WebP sizes is mixed.' );
	$GLOBALS['ifio_attach'][4] = array( 'meta' => array( 'file' => '2026/12/d.jpg' ) );
	ifio_assert( 'JPEG' === Admin_Screen::format_label( 4 ), 'Unconverted images keep their original format.' );
	$GLOBALS['ifio_attach'][5] = array(
		'meta' => array(
			'file'  => '2026/12/e.avif',
			'sizes' => array( 'medium' => array( 'mime-type' => 'image/webp' ) ),
		),
	);
	ifio_assert( 'Mixed formats' === Admin_Screen::format_label( 5 ), 'AVIF and WebP together are mixed.' );

	// Saving text, including the divide-by-zero cases.
	$text = Admin_Screen::saving_text(
		array(
			'state'   => 'optimised',
			'before'  => 2000000,
			'after'   => 780000,
			'message' => 'ignored',
		)
	);
	ifio_assert( 0 === strpos( $text, 'Saved 61%' ), 'Saving percentage should be computed from before and after.' );
	$text = Admin_Screen::saving_text(
		array(
			'state'   => 'optimised',
			'before'  => 0,
			'after'   => 0,
			'message' => 'Optimised',
		)
	);
	ifio_assert( 'Optimised' === $text, 'Zero sizes should fall back to the message without dividing.' );
	ifio_assert( 'Not optimised yet' === Admin_Screen::saving_text( array( 'state' => 'pending' ) ), 'A missing message should use the state label.' );

	// Bulk action only for administrators, and capped redirect.
	$screen  = new Admin_Screen( new Media_Optimizer() );
	$actions = $screen->add_bulk_action( array() );
	ifio_assert( isset( $actions[ Admin_Screen::BULK ] ), 'Administrators should see the bulk action.' );
	$GLOBALS['ifio_caps']['manage_options'] = false;
	ifio_assert( array() === $screen->add_bulk_action( array() ), 'Other users should not see the bulk action.' );
	ifio_assert( 'x' === $screen->handle_bulk_action( 'x', Admin_Screen::BULK, array( 1 ) ), 'Other users should not be redirected.' );
	$GLOBALS['ifio_caps']['manage_options'] = true;
	$url = $screen->handle_bulk_action( 'x', Admin_Screen::BULK, array( '5', 5, '9', 'a' ) );
	ifio_assert( false !== strpos( $url, 'page=ifio-optimise' ) && false !== strpos( $url, 'ids=5%2C9' ), 'The redirect should carry the validated IDs.' );
	ifio_assert( 'x' === $screen->handle_bulk_action( 'x', 'trash', array( 1 ) ), 'Other bulk actions are untouched.' );

	// Row actions are buttons, never links.
	$post     = new \WP_Post();
	$post->ID = 11;
	$row      = $screen->add_row_actions( array( 'edit' => 'Edit' ), $post );
	ifio_assert( isset( $row['ifio'] ) && false === strpos( $row['ifio'], '<a ' ), 'Row actions should be buttons.' );
	ifio_assert( false !== strpos( $row['ifio'], 'data-ifio-action="optimise" data-id="11">' ), 'A pending image offers Optimise.' );
	ifio_assert( false !== strpos( $row['ifio'], 'data-ifio-action="restore" data-id="11" hidden>' ), 'Restore stays hidden without a backup.' );
	$GLOBALS['ifio_status'][12] = array(
		'state'       => 'current',
		'message'     => 'Already optimised',
		'before'      => 0,
		'after'       => 0,
		'can_restore' => false,
	);
	$post->ID = 12;
	ifio_assert( array( 'edit' => 'Edit' ) === $screen->add_row_actions( array( 'edit' => 'Edit' ), $post ), 'Nothing to offer means no action.' );
	$GLOBALS['ifio_status'][13] = array(
		'state'       => 'optimised',
		'message'     => '',
		'before'      => 10,
		'after'       => 5,
		'can_restore' => true,
	);
	$post->ID = 13;
	$row      = $screen->add_row_actions( array(), $post );
	ifio_assert( false !== strpos( $row['ifio'], 'data-ifio-action="restore" data-id="13">' ), 'A converted image offers Restore original.' );
	$GLOBALS['ifio_caps']['edit_post'] = false;
	ifio_assert( array() === $screen->add_row_actions( array(), $post ), 'Users who cannot edit the image get no actions.' );
	$GLOBALS['ifio_caps']['edit_post'] = true;

	// REST: routes, permissions, headers, response shape.
	$rest = new Rest( new Media_Optimizer() );
	$rest->register_routes();
	$base = Rest::ROUTE_NAMESPACE;
	foreach ( array( '/summary', '/queue', '/images/(?P<id>[\d]+)/optimise', '/images/(?P<id>[\d]+)/restore' ) as $route ) {
		ifio_assert( isset( $GLOBALS['ifio_routes'][ $base . $route ] ), "Route {$route} should be registered." );
	}
	$queue = $GLOBALS['ifio_routes'][ $base . '/queue' ];
	ifio_assert( 100 === $queue['args']['limit']['maximum'] && 1 === $queue['args']['limit']['minimum'], 'The queue limit should be 1 to 100.' );

	// An image that was already finished must not be counted as a new saving.
	$GLOBALS['ifio_status'][71] = array( 'state' => 'optimised', 'reason' => '', 'message' => '', 'before' => 100, 'after' => 40, 'can_restore' => true );
	$done                       = $rest->optimise_image( new \WP_REST_Request( array( 'id' => 71, 'force' => false ) ) );
	ifio_assert( $done instanceof \WP_REST_Response && false === $done->get_data()['changed'], 'An already optimised image should be reported as unchanged.' );
	$fresh = $rest->optimise_image( new \WP_REST_Request( array( 'id' => 72, 'force' => false ) ) );
	ifio_assert( $fresh instanceof \WP_REST_Response && true === $fresh->get_data()['changed'], 'A pending image should be reported as changed.' );
	unset( $GLOBALS['ifio_status'][71] );

	ifio_assert( true === $rest->can_manage(), 'Administrators may read the summary.' );
	$GLOBALS['ifio_caps']['manage_options'] = false;
	$error                                  = $rest->can_manage();
	ifio_assert( $error instanceof \WP_Error && 403 === $error->get_error_data()['status'], 'Other users get 403.' );
	$GLOBALS['ifio_logged_in'] = false;
	ifio_assert( 401 === $rest->can_manage()->get_error_data()['status'], 'A lost session gives 401.' );
	$GLOBALS['ifio_logged_in']              = true;
	$GLOBALS['ifio_caps']['manage_options'] = true;

	$GLOBALS['ifio_attach'][20] = array( 'type' => 'attachment' );
	$GLOBALS['ifio_attach'][21] = array( 'type' => 'post' );
	ifio_assert( true === $rest->can_edit_image( new \WP_REST_Request( array( 'id' => 20 ) ) ), 'An editable attachment is allowed.' );
	$error = $rest->can_edit_image( new \WP_REST_Request( array( 'id' => 21 ) ) );
	ifio_assert( $error instanceof \WP_Error && 404 === $error->get_error_data()['status'], 'A non-attachment is a 404.' );
	ifio_assert( 'ifio_not_image' === $rest->can_edit_image( new \WP_REST_Request( array( 'id' => 99 ) ) )->get_error_code(), 'An unknown ID is not an image.' );
	$GLOBALS['ifio_caps']['edit_post'] = false;
	ifio_assert( 'ifio_forbidden' === $rest->can_edit_image( new \WP_REST_Request( array( 'id' => 20 ) ) )->get_error_code(), 'A user who cannot edit that image gets a per-image error, not a session error.' );
	$GLOBALS['ifio_caps']['edit_post']    = true;
	$GLOBALS['ifio_caps']['upload_files'] = false;
	ifio_assert( 'rest_forbidden' === $rest->can_edit_image( new \WP_REST_Request( array( 'id' => 20 ) ) )->get_error_code(), 'Without upload_files the request is forbidden.' );
	$GLOBALS['ifio_caps']['upload_files'] = true;

	$response = $rest->add_nocache_headers( new \WP_REST_Response( array() ), null, new \WP_REST_Request( array(), '/' . $base . '/summary' ) );
	ifio_assert( false !== strpos( $response->headers['Cache-Control'] ?? '', 'no-store' ), 'Our routes should send no-store.' );
	$other = $rest->add_nocache_headers( new \WP_REST_Response( array() ), null, new \WP_REST_Request( array(), '/wp/v2/posts' ) );
	ifio_assert( array() === $other->headers, 'Other routes are left alone.' );

	$data = Rest::present(
		20,
		array(
			'state'       => 'optimised',
			'message'     => 'Optimised',
			'before'      => 1000,
			'after'       => 400,
			'can_restore' => true,
		)
	);
	foreach ( array( 'id', 'title', 'filename', 'edit_link', 'state', 'message', 'before', 'after', 'saved', 'can_restore' ) as $key ) {
		ifio_assert( array_key_exists( $key, $data ), "Response should contain {$key}." );
	}
	ifio_assert( 600 === $data['saved'] && 'photo-20.webp' === $data['filename'], 'Saved bytes and file name should be derived.' );
	ifio_assert( 0 === Rest::present( 20, array( 'state' => 'failed', 'before' => 0, 'after' => 0 ) )['saved'], 'Zero sizes give no saving.' );
	ifio_assert( 0 === Rest::present( 20, array( 'state' => 'skipped', 'before' => 400, 'after' => 1000 ) )['saved'], 'A larger result gives no saving.' );

	// Plugin: colour profile advice depends on the editor.
	$plugin = Plugin::instance();
	$result = $plugin->test_image_editor();
	ifio_assert( 'recommended' === $result['status'], 'GD should produce a recommendation.' );
	ifio_assert( false !== strpos( $result['description'], 'Imagick' ), 'The GD note should recommend Imagick.' );
	$GLOBALS['ifio_editor'] = 'WP_Image_Editor_Imagick';
	ifio_assert( 'good' === $plugin->test_image_editor()['status'], 'Imagick needs no recommendation.' );
	$info = $plugin->add_debug_information( array() );
	ifio_assert( 'Imagick' === $info['impact-flow-image-optimizer']['fields']['image_editor']['value'], 'Debug information should name the editor.' );
	ifio_assert( false === strpos( $info['impact-flow-image-optimizer']['label'], '&' ), 'Debug labels are escaped by core, not here.' );
	$tests = $plugin->add_site_health_tests( array() );
	ifio_assert( isset( $tests['direct']['ifio_image_editor'] ), 'The editor test should be registered.' );

	// Settings screen text.
	ob_start();
	$plugin->render_setting_field( array( 'key' => 'output_format' ) );
	$html = ob_get_clean();
	ifio_assert( false === strpos( $html, 'PNG, SVG and animated GIF files are left unchanged' ), 'The misleading PNG sentence should be gone.' );
	ifio_assert( false === strpos( $html, '&amp;' ), 'Option labels should not be escaped twice.' );

	ob_start();
	$plugin->render_settings_intro();
	$html = ob_get_clean();
	ifio_assert( false !== strpos( $html, 'page=ifio-optimise' ), 'The settings intro should link to the new screen.' );

	echo "Admin screen and REST checks passed.\n";
}
