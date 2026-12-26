<?php
defined( 'ABSPATH' ) || exit;

/** wp-admin: the page that connects e-readers, and the form of a book. */
class Bookshelf_Sync_Admin {

	const PAGE = 'bookshelf-sync-devices';

	public static function hooks(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_bookshelf_sync_code', array( __CLASS__, 'code' ) );
		add_action( 'admin_post_bookshelf_sync_revoke', array( __CLASS__, 'revoke' ) );
		add_action( 'add_meta_boxes_' . Bookshelf_Sync_Store_Posts::TYPE, array( __CLASS__, 'box' ) );
		add_action( 'save_post_' . Bookshelf_Sync_Store_Posts::TYPE, array( __CLASS__, 'save' ) );
		add_filter( 'manage_' . Bookshelf_Sync_Store_Posts::TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . Bookshelf_Sync_Store_Posts::TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
	}

	public static function menu(): void {
		add_management_page(
			__( 'Bookshelf Sync', 'bookshelf-sync' ),
			__( 'Bookshelf Sync', 'bookshelf-sync' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'page' )
		);
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bookshelf-sync' ), 403 );
		}
		check_admin_referer( $action );
	}

	public static function code(): void {
		self::guard( 'bookshelf_sync_code' );
		// Shown once, to the person who asked for it.
		set_transient( 'bookshelf_sync_show_' . get_current_user_id(), Bookshelf_Sync_Devices::new_code( get_current_user_id() ), MINUTE_IN_SECONDS );
		self::back();
	}

	public static function revoke(): void {
		self::guard( 'bookshelf_sync_revoke' );
		Bookshelf_Sync_Devices::revoke( sanitize_key( wp_unslash( $_POST['device'] ?? '' ) ) );
		self::back();
	}

	private static function back(): void {
		wp_safe_redirect( admin_url( 'tools.php?page=' . self::PAGE ) );
		exit;
	}

	public static function page(): void {
		$show = 'bookshelf_sync_show_' . get_current_user_id();
		$code = get_transient( $show );
		delete_transient( $show );
		$post = admin_url( 'admin-post.php' );
		echo '<div class="wrap"><h1>' . esc_html__( 'Bookshelf Sync', 'bookshelf-sync' ) . '</h1>';
		echo '<h2>' . esc_html__( 'Connect an e-reader', 'bookshelf-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'In KOReader, open Bookshelf › Settings › Connect to your site and enter this address and a code.', 'bookshelf-sync' ) . '</p>';
		echo '<p><code>' . esc_html( home_url() ) . '</code></p>';
		if ( $code ) {
			echo '<p style="font:600 2em monospace;letter-spacing:.1em">' . esc_html( $code ) . '</p>';
			echo '<p>' . esc_html__( 'The code works once and for 10 minutes. It is only shown now.', 'bookshelf-sync' ) . '</p>';
		}
		if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site does not use HTTPS. Others on the same network could read the key of your e-reader.', 'bookshelf-sync' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( $post ) . '"><input type="hidden" name="action" value="bookshelf_sync_code">';
		wp_nonce_field( 'bookshelf_sync_code' );
		submit_button( __( 'Create a code', 'bookshelf-sync' ), 'primary', 'submit', false );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Connected e-readers', 'bookshelf-sync' ) . '</h2>';
		$devices = Bookshelf_Sync_Devices::all();
		if ( ! $devices ) {
			echo '<p>' . esc_html__( 'None yet.', 'bookshelf-sync' ) . '</p>';
			self::events();
			return;
		}
		echo '<table class="widefat striped" style="max-width:50em"><thead><tr><th>' . esc_html__( 'Name', 'bookshelf-sync' ) . '</th><th>'
			. esc_html__( 'Connected since', 'bookshelf-sync' ) . '</th><th>' . esc_html__( 'Last used', 'bookshelf-sync' ) . '</th><th></th></tr></thead><tbody>';
		$format = get_option( 'date_format' );
		foreach ( $devices as $id => $device ) {
			echo '<tr><td>' . esc_html( $device['name'] ) . '</td><td>' . esc_html( wp_date( $format, $device['created'] ) ) . '</td><td>'
				. esc_html( wp_date( $format, $device['used'] ) ) . '</td><td><form method="post" action="' . esc_url( $post ) . '">'
				. '<input type="hidden" name="action" value="bookshelf_sync_revoke"><input type="hidden" name="device" value="' . esc_attr( $id ) . '">';
			wp_nonce_field( 'bookshelf_sync_revoke' );
			submit_button( __( 'Disconnect', 'bookshelf-sync' ), 'delete small', 'submit', false );
			echo '</form></td></tr>';
		}
		echo '</tbody></table><p>' . esc_html__( 'A device that is not used for 180 days loses its access.', 'bookshelf-sync' ) . '</p>';
		self::events();
	}

	private static function events(): void {
		$log   = array_reverse( (array) get_option( Bookshelf_Sync_Devices::LOG, array() ) );
		$names = array(
			'connected'    => __( 'Connected', 'bookshelf-sync' ),
			'disconnected' => __( 'Disconnected', 'bookshelf-sync' ),
			'wrong_code'   => __( 'Wrong code', 'bookshelf-sync' ),
		);
		if ( $log ) {
			echo '<h2>' . esc_html__( 'Latest events', 'bookshelf-sync' ) . '</h2><ul>';
			foreach ( $log as $entry ) {
				echo '<li>' . esc_html( wp_date( 'Y-m-d H:i', $entry['time'] ) . ' – ' . ( $names[ $entry['event'] ] ?? $entry['event'] ) . ( '' !== $entry['name'] ? ': ' . $entry['name'] : '' ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	public static function box(): void {
		add_meta_box( 'bookshelf_sync', __( 'Book', 'bookshelf-sync' ), array( __CLASS__, 'form' ), Bookshelf_Sync_Store_Posts::TYPE, 'normal', 'high' );
	}

	public static function form( WP_Post $post ): void {
		$book = ( new Bookshelf_Sync_Store_Posts() )->book( $post );
		wp_nonce_field( 'bookshelf_sync_book', 'bookshelf_sync_nonce' );
		$row  = static function ( $id, $label, $html ) {
			echo '<p><label for="bs_' . esc_attr( $id ) . '" style="display:inline-block;min-width:11em">' . esc_html( $label ) . '</label>' . $html . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts below
		};
		$text = static function ( $id, $value, $hint = '' ) {
			return '<input class="regular-text" id="bs_' . esc_attr( $id ) . '" name="bookshelf[' . esc_attr( $id ) . ']" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $hint ) . '">';
		};
		$row( 'author', __( 'Author', 'bookshelf-sync' ), $text( 'author', $book['author'] ) );
		$row(
			'status',
			__( 'Where to?', 'bookshelf-sync' ),
			'<select id="bs_status" name="bookshelf[status]"><option value="to_read">' . esc_html__( 'Reading list', 'bookshelf-sync' ) . '</option><option value="read"'
				. selected( $book['status'], 'read', false ) . '>' . esc_html__( 'Finished', 'bookshelf-sync' ) . '</option></select>'
		);
		$row( 'finished', __( 'Finished on', 'bookshelf-sync' ), $text( 'finished', $book['finished'], '2026-12-31 / 2026' ) );
		$options = '<option value="0">–</option>';
		for ( $i = 1; $i <= 5; $i++ ) {
			$options .= '<option value="' . $i . '"' . selected( $book['rating'], $i, false ) . '>' . $i . '</option>';
		}
		$row( 'rating', __( 'Rating', 'bookshelf-sync' ), '<select id="bs_rating" name="bookshelf[rating]">' . $options . '</select>' );
		$row( 'isbn', 'ISBN', $text( 'isbn', $book['isbn'] ) );
	}

	public static function save( int $post_id ): void {
		if ( ! isset( $_POST['bookshelf_sync_nonce'], $_POST['bookshelf'] ) || ! is_array( $_POST['bookshelf'] )
			|| ! wp_verify_nonce( sanitize_key( $_POST['bookshelf_sync_nonce'] ), 'bookshelf_sync_book' )
			|| ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$in = wp_unslash( $_POST['bookshelf'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- clean() does it
		unset( $in['title'] );
		$fields = Bookshelf_Sync_API::clean( $in );
		if ( is_wp_error( $fields ) ) { // only the date can be mistyped here: keep the rest
			unset( $in['finished'] );
			$fields = Bookshelf_Sync_API::clean( $in );
		}
		if ( ! is_wp_error( $fields ) ) {
			( new Bookshelf_Sync_Store_Posts() )->save_fields( $post_id, $fields );
		}
	}

	public static function columns( array $columns ): array {
		unset( $columns['date'] );
		return $columns + array(
			'bs_author' => __( 'Author', 'bookshelf-sync' ),
			'bs_status' => __( 'Where', 'bookshelf-sync' ),
			'bs_rating' => __( 'Rating', 'bookshelf-sync' ),
		);
	}

	public static function column( string $column, int $post_id ): void {
		$book = ( new Bookshelf_Sync_Store_Posts() )->book( get_post( $post_id ) );
		if ( 'bs_author' === $column ) {
			echo esc_html( $book['author'] );
		} elseif ( 'bs_status' === $column ) {
			echo esc_html( 'read' === $book['status'] ? trim( __( 'Finished', 'bookshelf-sync' ) . ' ' . $book['finished'] ) : __( 'Reading list', 'bookshelf-sync' ) );
		} elseif ( 'bs_rating' === $column ) {
			echo $book['rating'] ? (int) $book['rating'] : '–';
		}
	}
}
