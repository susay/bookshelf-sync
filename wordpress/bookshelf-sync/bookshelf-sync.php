<?php
/**
 * Plugin Name:       Bookshelf Sync for KOReader
 * Description:       Keep your reading list and your finished books on your own site, and view and edit them on an e-reader with KOReader.
 * Version:           0.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            susay
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bookshelf-sync
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'BOOKSHELF_SYNC_VERSION', '0.1.0' );
define( 'BOOKSHELF_SYNC_FILE', __FILE__ );

require_once __DIR__ . '/includes/interface-store.php';
require_once __DIR__ . '/includes/class-store-posts.php';
require_once __DIR__ . '/includes/class-devices.php';
require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-shortcode.php';

/**
 * Where the books live. By default in this plugin's own post type; a plugin that
 * already has a bookshelf can hand in its own store (see docs/STORE.md).
 */
function bookshelf_sync_store(): Bookshelf_Sync_Store {
	static $store = null;
	if ( null === $store ) {
		$custom = apply_filters( 'bookshelf_sync_store', null );
		$store  = $custom instanceof Bookshelf_Sync_Store ? $custom : new Bookshelf_Sync_Store_Posts();
	}
	return $store;
}

add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'bookshelf-sync', false, dirname( plugin_basename( BOOKSHELF_SYNC_FILE ) ) . '/languages' );
		$store = bookshelf_sync_store();
		if ( $store instanceof Bookshelf_Sync_Store_Posts ) {
			$store->register();
			Bookshelf_Sync_Shortcode::register();
		}
	}
);
add_action( 'rest_api_init', array( 'Bookshelf_Sync_API', 'register' ) );
Bookshelf_Sync_Admin::hooks();
