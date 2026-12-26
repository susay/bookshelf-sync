<?php
defined( 'ABSPATH' ) || exit;

/**
 * E-readers that may use the bookshelf. Each has its own key, which works for the
 * bookshelf only and can be revoked. Only a hash of it is stored.
 *
 * Typing a long key on an e-reader is no fun, so the reader swaps a short code,
 * shown in wp-admin, for its key. A code works once and for ten minutes, and is
 * dropped after five wrong tries.
 */
class Bookshelf_Sync_Devices {

	const OPTION   = 'bookshelf_sync_devices';
	const PAIRING  = 'bookshelf_sync_pairing';
	const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // no 0/O, 1/I
	const TRIES    = 5;

	public static function all(): array {
		$devices = get_option( self::OPTION, array() );
		return is_array( $devices ) ? $devices : array();
	}

	public static function new_code(): string {
		$code = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$code .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
		}
		set_transient(
			self::PAIRING,
			array(
				'hash'    => wp_hash_password( $code ),
				'tries'   => self::TRIES,
				'expires' => time() + 10 * MINUTE_IN_SECONDS,
			),
			10 * MINUTE_IN_SECONDS
		);
		return substr( $code, 0, 4 ) . '-' . substr( $code, 4 );
	}

	/** @return string|WP_Error the key */
	public static function pair( string $code, string $name ) {
		$wrong   = new WP_Error( 'bookshelf_sync_bad_code', __( 'The code is wrong or has expired. Create a new one.', 'bookshelf-sync' ), array( 'status' => 403 ) );
		$pairing = get_transient( self::PAIRING );
		if ( ! is_array( $pairing ) || $pairing['expires'] < time() ) {
			return $wrong;
		}
		// Count the try before checking it.
		--$pairing['tries'];
		if ( $pairing['tries'] > 0 ) {
			set_transient( self::PAIRING, $pairing, max( 1, $pairing['expires'] - time() ) );
		} else {
			delete_transient( self::PAIRING );
		}
		$code = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $code ) );
		if ( ! wp_check_password( $code, $pairing['hash'] ) ) {
			return $wrong;
		}
		delete_transient( self::PAIRING );

		$key                                    = bin2hex( random_bytes( 32 ) );
		$devices                                = self::all();
		$devices[ substr( wp_generate_uuid4(), 0, 8 ) ] = array(
			'name'    => '' !== $name ? $name : __( 'E-reader', 'bookshelf-sync' ),
			'hash'    => hash( 'sha256', $key ),
			'created' => time(),
			'used'    => time(),
		);
		update_option( self::OPTION, $devices, false );
		return $key;
	}

	/** The id of the device with this key, or ''. */
	public static function find( string $key ): string {
		if ( 64 !== strlen( $key ) ) {
			return '';
		}
		$hash    = hash( 'sha256', $key );
		$devices = self::all();
		foreach ( $devices as $id => $device ) {
			if ( hash_equals( $device['hash'], $hash ) ) {
				if ( $device['used'] < time() - HOUR_IN_SECONDS ) {
					$devices[ $id ]['used'] = time();
					update_option( self::OPTION, $devices, false );
				}
				return (string) $id;
			}
		}
		return '';
	}

	public static function revoke( string $id ): void {
		$devices = self::all();
		unset( $devices[ $id ] );
		update_option( self::OPTION, $devices, false );
	}
}
