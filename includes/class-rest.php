<?php
/**
 * REST API for the optimise screen and the Media Library row actions.
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace ImpactFlow\Image_Optimizer;

/**
 * Exposes the optimiser through a small, capability-checked REST namespace.
 */
final class Rest {
	public const ROUTE_NAMESPACE = 'impact-flow-image-optimizer/v1';

	/** @var Media_Optimizer */
	private Media_Optimizer $optimizer;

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
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'add_nocache_headers' ), 10, 3 );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/summary',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_summary' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/queue',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_queue' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'after'        => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'limit'        => array(
						'type'              => 'integer',
						'default'           => 50,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'retry_failed' => array(
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/images/(?P<id>[\d]+)/optimise',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'optimise_image' ),
				'permission_callback' => array( $this, 'can_edit_image' ),
				'args'                => array(
					'id'    => $this->id_arg(),
					'force' => array(
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/images/(?P<id>[\d]+)/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restore_image' ),
				'permission_callback' => array( $this, 'can_edit_image' ),
				'args'                => array(
					'id' => $this->id_arg(),
				),
			)
		);
	}

	/**
	 * Schema for the attachment ID path argument.
	 *
	 * @return array<string, mixed>
	 */
	private function id_arg(): array {
		return array(
			'type'              => 'integer',
			'required'          => true,
			'minimum'           => 1,
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
		);
	}

	/**
	 * Permission check for the library-wide routes.
	 *
	 * @return true|\WP_Error
	 */
	public function can_manage() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return $this->forbidden( 'rest_forbidden' );
	}

	/**
	 * Permission check for single-image routes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function can_edit_image( $request ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return $this->forbidden( 'rest_forbidden' );
		}

		$id   = absint( $request['id'] );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new \WP_Error(
				'ifio_not_image',
				__( 'This is not an image in the Media Library.', 'impact-flow-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		if ( ! current_user_can( 'edit_post', $id ) ) {
			return $this->forbidden( 'ifio_forbidden' );
		}

		return true;
	}

	/**
	 * Build a permission error. 401 means the session needs renewing.
	 *
	 * @param string $code Error code.
	 */
	private function forbidden( string $code ): \WP_Error {
		return new \WP_Error(
			$code,
			__( 'Sorry, you are not allowed to do that.', 'impact-flow-image-optimizer' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	/**
	 * Library summary.
	 */
	public function get_summary(): \WP_REST_Response {
		$summary = $this->optimizer->summary();
		$keys    = array( 'total', 'pending', 'processing', 'optimised', 'current', 'skipped', 'failed', 'unsupported', 'pending_bytes', 'saved_bytes' );
		$data    = array();
		foreach ( $keys as $key ) {
			$data[ $key ] = isset( $summary[ $key ] ) ? max( 0, (int) $summary[ $key ] ) : 0;
		}

		return rest_ensure_response( $data );
	}

	/**
	 * One page of attachment IDs to work on.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_queue( $request ): \WP_REST_Response {
		$ids = $this->optimizer->pending_ids(
			absint( $request['after'] ),
			min( 100, max( 1, absint( $request['limit'] ) ) ),
			(bool) $request['retry_failed']
		);

		$items = array();
		foreach ( $ids as $id ) {
			$id      = (int) $id;
			$items[] = array(
				'id'       => $id,
				'filename' => self::filename( $id ),
			);
		}

		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * Optimise one image.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function optimise_image( $request ) {
		$id = absint( $request['id'] );
		$force    = (bool) $request['force'];
		$was      = $this->optimizer->status( $id );
		$response = $this->respond( $id, $this->optimizer->optimise( $id, $force ) );
		if ( $response instanceof \WP_REST_Response ) {
			// An image that was finished before this request is not a new saving.
			$data            = (array) $response->get_data();
			$data['changed'] = $force || 'optimised' !== ( $was['state'] ?? '' );
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Restore one image.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore_image( $request ) {
		$id = absint( $request['id'] );
		return $this->respond( $id, $this->optimizer->restore( $id ) );
	}

	/**
	 * Turn an optimiser result into a response.
	 *
	 * @param int                         $id     Attachment ID.
	 * @param array<string, mixed>|\WP_Error $result Optimiser result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function respond( int $id, $result ) {
		if ( is_wp_error( $result ) ) {
			$statuses = array(
				'ifio_not_image'         => 404,
				'ifio_locked'            => 409,
				'ifio_unsupported'       => 422,
				'ifio_failed'            => 422,
				'ifio_nothing_to_restore' => 409,
				'ifio_file_shared'       => 409,
			);
			$code     = (string) $result->get_error_code();

			return new \WP_Error(
				$code,
				$result->get_error_message(),
				array( 'status' => $statuses[ $code ] ?? 500 )
			);
		}

		return rest_ensure_response( self::present( $id, $result ) );
	}

	/**
	 * Describe one image and its state for the browser.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param array<string, mixed> $status Optimiser status.
	 * @return array<string, mixed>
	 */
	public static function present( int $id, array $status ): array {
		$before = max( 0, (int) ( $status['before'] ?? 0 ) );
		$after  = max( 0, (int) ( $status['after'] ?? 0 ) );
		$saved  = ( $before > 0 && $after > 0 && $after < $before ) ? $before - $after : 0;

		return array(
			'id'          => $id,
			'title'       => get_the_title( $id ),
			'filename'    => self::filename( $id ),
			'edit_link'   => (string) get_edit_post_link( $id, 'raw' ),
			'state'       => (string) ( $status['state'] ?? '' ),
			'message'     => (string) ( $status['message'] ?? '' ),
			'before'      => $before,
			'after'       => $after,
			'saved'       => $saved,
			'can_restore' => ! empty( $status['can_restore'] ),
			'format'      => Admin_Screen::format_label( $id ),
			'health'      => Admin_Screen::saving_text( $status ),
		);
	}

	/**
	 * Base name of the current main file.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function filename( int $id ): string {
		$file = get_attached_file( $id );
		return $file ? wp_basename( (string) $file ) : '';
	}

	/**
	 * Keep responses of this namespace out of every cache.
	 *
	 * @param \WP_HTTP_Response $result  Response.
	 * @param \WP_REST_Server   $server  Server.
	 * @param \WP_REST_Request  $request Request.
	 * @return \WP_HTTP_Response
	 */
	public function add_nocache_headers( $result, $server, $request ) {
		unset( $server );
		if ( $result instanceof \WP_HTTP_Response && 0 === strpos( (string) $request->get_route(), '/' . self::ROUTE_NAMESPACE . '/' ) ) {
			$result->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
			$result->header( 'Pragma', 'no-cache' );
		}

		return $result;
	}
}
