<?php
/**
 * Plugin Name:       WP RAG Chatbot
 * Description:       A chat assistant that answers visitors' questions from your published content.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-rag-chatbot
 * Domain Path:       /languages
 *
 * @package WPRAG
 */

defined( 'ABSPATH' ) || exit;

define( 'WPRAG_VERSION', '0.1.0' );
define( 'WPRAG_FILE', __FILE__ );
define( 'WPRAG_DIR', plugin_dir_path( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, 'WPRAG\\' ) ) {
			return;
		}
		$slug = strtolower( str_replace( '_', '-', substr( $class_name, strlen( 'WPRAG\\' ) ) ) );
		$path = WPRAG_DIR . 'includes/class-' . $slug . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

register_activation_hook( __FILE__, array( WPRAG\Schema::class, 'install' ) );
// After the install: posts may have changed while the plugin was off.
register_activation_hook( __FILE__, array( WPRAG\Queue::class, 'reconcile' ) );
add_action( 'plugins_loaded', array( WPRAG\Plugin::class, 'boot' ) );
