<?php
/**
 * Plugin Name:       Impact Flow Image Optimizer
 * Plugin URI:        https://github.com/alexmarek/impact-flow-image-optimizer
 * Description:       A conservative image policy for fast, accessible Impact Flow client sites: new uploads and, on request, existing media with restore.
 * Version:           0.2.1
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Author:            Alex Marek (Infinity Seeker)
 * Author URI:        https://github.com/alexmarek
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       impact-flow-image-optimizer
 *
 * @package ImpactFlow_Image_Optimizer
 */

namespace ImpactFlow\Image_Optimizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'IFIO_VERSION', '0.2.1' );
define( 'IFIO_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-image-policy.php';
require_once __DIR__ . '/includes/class-media-optimizer.php';
require_once __DIR__ . '/includes/class-legacy-urls.php';
require_once __DIR__ . '/includes/class-rest.php';
require_once __DIR__ . '/includes/class-admin-screen.php';
require_once __DIR__ . '/includes/class-plugin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-cli.php';
}

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		Plugin::instance()->register();
	}
);
