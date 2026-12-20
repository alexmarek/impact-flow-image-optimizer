<?php
/**
 * WP-CLI commands.
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace ImpactFlow\Image_Optimizer;

/**
 * Optimise, restore and report on existing media from the command line.
 */
final class CLI {
	/**
	 * Register the `ifio` command when WP-CLI is running.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'ifio', new self() );
		}
	}

	/**
	 * Show how many images are in each state.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ifio status
	 *     wp ifio status --format=json
	 *
	 * @param string[]             $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );

		$summary = ( new Media_Optimizer() )->summary();
		$format  = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( 'json' === $format ) {
			\WP_CLI::print_value( $summary, array( 'format' => 'json' ) );
			return;
		}

		$rows = array();
		foreach ( $summary as $key => $value ) {
			$rows[] = array(
				'metric' => $key,
				'value'  => in_array( $key, array( 'pending_bytes', 'saved_bytes' ), true ) ? size_format( (int) $value ) . ' (' . $value . ' bytes)' : (string) $value,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'metric', 'value' ) );
	}

	/**
	 * Optimise existing images.
	 *
	 * Converts and scales images in the Media Library to the current settings.
	 * Originals are kept and can be restored. Images that would not get smaller
	 * are left as they are.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more attachment IDs.
	 *
	 * [--all]
	 * : Optimise every image that needs it.
	 *
	 * [--dry-run]
	 * : Only count what would be done.
	 *
	 * [--limit=<n>]
	 * : Stop after this many images (with --all).
	 *
	 * [--retry-failed]
	 * : With --all, include images that failed before. With IDs, also retry skipped ones.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ifio optimise 123 124
	 *     wp ifio optimise --all --dry-run
	 *     wp ifio optimise --all --limit=50
	 *
	 * @param string[]             $args       Attachment IDs.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	public function optimise( array $args, array $assoc_args ): void {
		$all     = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$dry_run = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$retry   = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'retry-failed', false );
		$limit   = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 0;

		if ( ! $args && ! $all ) {
			\WP_CLI::error( 'Give one or more attachment IDs, or use --all. Usage: wp ifio optimise [<id>...] [--all] [--dry-run] [--limit=<n>] [--retry-failed]' );
		}

		$optimizer = new Media_Optimizer();
		$ids       = $all ? $this->collect_pending( $optimizer, $limit, $retry ) : $this->parse_ids( $args );

		if ( ! $ids ) {
			\WP_CLI::success( 'Nothing to optimise.' );
			return;
		}

		if ( $dry_run ) {
			$bytes = 0;
			foreach ( $ids as $id ) {
				$bytes += $optimizer->status( $id )['before'];
			}
			\WP_CLI::success( sprintf( 'Dry run: %1$d image(s) would be optimised (%2$s as they are now).', count( $ids ), size_format( $bytes ) ) );
			return;
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Optimising images', count( $ids ) );
		$counts   = array(
			'optimised' => 0,
			'skipped'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
		);
		$saved    = 0;

		foreach ( $ids as $id ) {
			// --retry-failed retries failed and skipped images only; it never redoes finished ones.
			$was    = $optimizer->status( $id )['state'];
			$force  = $retry && in_array( $was, array( 'failed', 'skipped' ), true );
			$result = $optimizer->optimise( $id, $force );
			if ( is_wp_error( $result ) ) {
				++$counts['failed'];
				\WP_CLI::warning( sprintf( '#%1$d: %2$s', $id, $result->get_error_message() ) );
			} elseif ( 'optimised' === $result['state'] && 'optimised' !== $was ) {
				++$counts['optimised'];
				$saved += max( 0, $result['before'] - $result['after'] );
			} elseif ( 'skipped' === $result['state'] ) {
				++$counts['skipped'];
			} else {
				++$counts['unchanged'];
			}

			$progress->tick();
			$this->free_memory();
		}
		$progress->finish();

		$line = sprintf(
			'%1$d optimised, %2$d left as they were (no saving), %3$d unchanged, %4$d failed. Saved %5$s.',
			$counts['optimised'],
			$counts['skipped'],
			$counts['unchanged'],
			$counts['failed'],
			size_format( $saved )
		);

		if ( $counts['failed'] > 0 ) {
			\WP_CLI::warning( $line );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( $line );
	}

	/**
	 * Alias of `optimise` for American spelling.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more attachment IDs.
	 *
	 * [--all]
	 * : Optimise every image that needs it.
	 *
	 * [--dry-run]
	 * : Only count what would be done.
	 *
	 * [--limit=<n>]
	 * : Stop after this many images (with --all).
	 *
	 * [--retry-failed]
	 * : With --all, include images that failed before. With IDs, also retry skipped ones.
	 *
	 * @param string[]             $args       Attachment IDs.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	public function optimize( array $args, array $assoc_args ): void {
		$this->optimise( $args, $assoc_args );
	}

	/**
	 * Restore optimised images to their previous state.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more attachment IDs.
	 *
	 * [--all]
	 * : Restore every image this tool optimised.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ifio restore 123
	 *     wp ifio restore --all --yes
	 *
	 * @param string[]             $args       Attachment IDs.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	public function restore( array $args, array $assoc_args ): void {
		$all = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );

		if ( ! $args && ! $all ) {
			\WP_CLI::error( 'Give one or more attachment IDs, or use --all. Usage: wp ifio restore [<id>...] [--all] [--yes]' );
		}

		$optimizer = new Media_Optimizer();
		$ids       = array();
		if ( $all ) {
			$cursor = 0;
			do {
				$chunk = $optimizer->restorable_ids( $cursor, 200 );
				$ids   = array_merge( $ids, $chunk );
				$cursor = $chunk ? (int) end( $chunk ) : 0;
			} while ( 200 === count( $chunk ) );
		} else {
			$ids = $this->parse_ids( $args );
		}

		if ( ! $ids ) {
			\WP_CLI::success( 'Nothing to restore.' );
			return;
		}

		if ( $all ) {
			\WP_CLI::confirm( sprintf( 'Restore %d image(s) to their previous files?', count( $ids ) ), $assoc_args );
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Restoring images', count( $ids ) );
		$restored = 0;
		$failed   = 0;
		foreach ( $ids as $id ) {
			$result = $optimizer->restore( $id );
			if ( is_wp_error( $result ) ) {
				// A sibling restored together with an earlier image has nothing left to restore.
				if ( 'ifio_nothing_to_restore' === $result->get_error_code() && $all ) {
					$progress->tick();
					continue;
				}
				++$failed;
				\WP_CLI::warning( sprintf( '#%1$d: %2$s', $id, $result->get_error_message() ) );
			} else {
				++$restored;
			}
			$progress->tick();
			$this->free_memory();
		}
		$progress->finish();

		$line = sprintf( '%1$d restored, %2$d failed.', $restored, $failed );
		if ( $failed > 0 ) {
			\WP_CLI::warning( $line );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( $line );
	}

	/**
	 * Collect the IDs `--all` works on.
	 *
	 * @param Media_Optimizer $optimizer Optimiser.
	 * @param int             $limit     Maximum number of IDs, 0 for no limit.
	 * @param bool            $retry     Include failed images.
	 * @return int[]
	 */
	private function collect_pending( Media_Optimizer $optimizer, int $limit, bool $retry ): array {
		$ids    = array();
		$cursor = 0;
		do {
			$want   = $limit ? min( 200, $limit - count( $ids ) ) : 200;
			$chunk  = $optimizer->pending_ids( $cursor, $want, $retry );
			$ids    = array_merge( $ids, $chunk );
			$cursor = $chunk ? (int) end( $chunk ) : 0;
		} while ( $chunk && count( $chunk ) === $want && ( ! $limit || count( $ids ) < $limit ) );

		return $ids;
	}

	/**
	 * Turn arguments into attachment IDs.
	 *
	 * @param string[] $args Arguments.
	 * @return int[]
	 */
	private function parse_ids( array $args ): array {
		$ids = array();
		foreach ( $args as $arg ) {
			if ( ! ctype_digit( (string) $arg ) || (int) $arg < 1 ) {
				\WP_CLI::error( sprintf( '"%s" is not an attachment ID.', $arg ) );
			}
			$ids[] = (int) $arg;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Keep memory flat during long runs.
	 */
	private function free_memory(): void {
		global $wpdb;

		if ( isset( $wpdb ) ) {
			$wpdb->queries = array();
		}
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
