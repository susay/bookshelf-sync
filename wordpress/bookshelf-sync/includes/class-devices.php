<?php
defined( 'ABSPATH' ) || exit;

/**
 * E-readers that may use the bookshelf. Each has its own key, which works for the
 * bookshelf only and can be revoked. Only a hash of it is stored.
 *
 * Typing a long key on an e-reader is no fun, so the reader swaps a short code,
 * shown in wp-admin, for its key. A code works once and for ten minutes, and is
 * dropped after five tries.
 */
class Bookshelf_Sync_Devices {

	const OPTION      = 'bookshelf_sync_devices';
	const PAIRING     = 'bookshelf_sync_pairing';
	const TRIES       = 'bookshelf_sync_tries';
	const LOG         = 'bookshelf_sync_log';
	const ALPHABET    = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // no 0/O, 1/I
	const MAX_TRIES   = 5;
	const MAX_DEVICES = 20;
	const MAX_IDLE    = 180 * DAY_IN_SECONDS;

	public static function all(): array {
		$devices = get_option( self::OPTION, array() );
		return is_array( $devices ) ? $devices : array();
	}

	/** A new code for the signed-in user. The device gets no more rights than this user has. */
	public static function new_code( int $user ): string {
		$code = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$code .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
		}
		update_option(
			self::PAIRING,
			array(
				'hash'    => wp_hash_password( $code ),
				'expires' => time() + 10 * MINUTE_IN_SECONDS,
				'user'    => $user,
			),
			false
		);
		update_option( self::TRIES, self::MAX_TRIES, false );
		return substr( $code, 0, 4 ) . '-' . substr( $code, 4 );
	}

	/** @return string|WP_Error the key */
	public static function pair( string $code, string $name ) {
		$wrong   = new WP_Error( 'bookshelf_sync_bad_code', __( 'The code is wrong or has expired. Create a new one.', 'bookshelf-sync' ), array( 'status' => 403 ) );
		$pairing = get_option( self::PAIRING );
		if ( ! is_array( $pairing ) || $pairing['expires'] < time() || ! self::use_try() ) {
			return $wrong;
		}
		$code = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $code ) );
		if ( ! wp_check_password( $code, $pairing['hash'] ) ) {
			self::log( 'wrong_code' );
			return $wrong;
		}
		if ( ! self::redeem() || count( self::all() ) >= self::MAX_DEVICES ) {
			return $wrong;
		}
		$name = '' !== $name ? $name : __( 'E-reader', 'bookshelf-sync' );
		$key  = bin2hex( random_bytes( 32 ) );

		$devices                        = self::all();
		$devices[ wp_generate_uuid4() ] = array(
			'name'    => $name,
			'hash'    => hash( 'sha256', $key ),
			'user'    => (int) $pairing['user'],
			'created' => time(),
			'used'    => time(),
		);
		update_option( self::OPTION, $devices, false );
		self::log( 'connected', $name );
		self::notify( (int) $pairing['user'], $name );
		return $key;
	}

	/** Takes one of the tries in a single database step, so parallel requests can't get more. */
	private static function use_try(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the options API has no atomic decrement
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value - 1 WHERE option_name = %s AND CAST(option_value AS SIGNED) > 0", self::TRIES ) );
		wp_cache_delete( self::TRIES, 'options' );
		return 1 === $done;
	}

	/** Deletes the code. Only one of several parallel requests succeeds. */
	private static function redeem(): bool {
		global $wpdb;
		$done = $wpdb->delete( $wpdb->options, array( 'option_name' => self::PAIRING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( self::PAIRING, 'options' );
		return 1 === $done;
	}

	/** The id of the device with this key, or '' if there is none that may be used. */
	public static function find( string $key ): string {
		if ( 64 !== strlen( $key ) ) {
			return '';
		}
		$hash    = hash( 'sha256', $key );
		$devices = self::all();
		foreach ( $devices as $id => $device ) {
			if ( ! hash_equals( $device['hash'], $hash ) ) {
				continue;
			}
			// Too long unused, or its user is gone or may no longer edit: no access.
			if ( $device['used'] < time() - self::MAX_IDLE || ! user_can( $device['user'], Bookshelf_Sync_API::CAPABILITY ) ) {
				return '';
			}
			if ( $device['used'] < time() - HOUR_IN_SECONDS ) {
				$devices[ $id ]['used'] = time();
				update_option( self::OPTION, $devices, false );
			}
			return (string) $id;
		}
		return '';
	}

	/** The user this key stands for, or 0. */
	public static function user( string $key ): int {
		$id = self::find( $key );
		return '' !== $id ? (int) self::all()[ $id ]['user'] : 0;
	}

	public static function revoke( string $id ): void {
		$devices = self::all();
		if ( isset( $devices[ $id ] ) ) {
			self::log( 'disconnected', $devices[ $id ]['name'] );
			unset( $devices[ $id ] );
			update_option( self::OPTION, $devices, false );
		}
	}

	/** The last 30 events, shown in wp-admin. Never holds codes, keys or addresses. */
	private static function log( string $event, string $name = '' ): void {
		$log   = get_option( self::LOG, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'time'  => time(),
			'event' => $event,
			'name'  => $name,
		);
		update_option( self::LOG, array_slice( $log, -30 ), false );
		/** For security plugins that keep their own log. */
		do_action( 'bookshelf_sync_event', $event, $name );
	}

	/** Tells the user who made the code, like WordPress does for a changed password. */
	private static function notify( int $user_id, string $name ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || ! apply_filters( 'bookshelf_sync_notify', true ) ) {
			return;
		}
		wp_mail(
			$user->user_email,
			/* translators: %s: name of the site */
			sprintf( __( '[%s] An e-reader was connected to your bookshelf', 'bookshelf-sync' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			/* translators: 1: name of the device, 2: address of the settings page */
			sprintf( __( "“%1\$s” can now read and change the books on your site.\n\nThat wasn't you? Disconnect it here: %2\$s", 'bookshelf-sync' ), $name, admin_url( 'tools.php?page=' . Bookshelf_Sync_Admin::PAGE ) )
		);
	}
}
