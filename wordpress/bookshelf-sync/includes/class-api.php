<?php
defined( 'ABSPATH' ) || exit;

/** The REST interface, described in docs/API.md. */
class Bookshelf_Sync_API {

	const NS         = 'bookshelf-sync/v1';
	const CAPABILITY = 'edit_others_posts';
	const MAX_BODY   = 16384; // bytes of a request
	const MAX_BOOKS  = 5000;

	public static function register(): void {
		$may = array( __CLASS__, 'may' );
		register_rest_route(
			self::NS,
			'/pair',
			array(
				'methods'             => 'POST',
				'callback'            => self::guarded( 'pair' ),
				'permission_callback' => '__return_true', // the code is the permission
			)
		);
		register_rest_route(
			self::NS,
			'/device',
			array(
				'methods'             => 'DELETE',
				'callback'            => self::guarded( 'forget' ),
				'permission_callback' => $may,
			)
		);
		register_rest_route(
			self::NS,
			'/books',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => self::guarded( 'index' ),
					'permission_callback' => $may,
				),
				array(
					'methods'             => 'POST',
					'callback'            => self::guarded( 'create' ),
					'permission_callback' => $may,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/books/(?P<id>[A-Za-z0-9_-]{1,64})',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => self::guarded( 'update' ),
					'permission_callback' => $may,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => self::guarded( 'delete' ),
					'permission_callback' => $may,
				),
			)
		);
	}

	/**
	 * Refuses oversized requests, and turns anything unforeseen into a plain error:
	 * details go to PHP's error log, never to the caller.
	 */
	private static function guarded( string $method ): callable {
		return static function ( WP_REST_Request $request ) use ( $method ) {
			if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
				return new WP_Error( 'bookshelf_sync_too_large', __( 'The request is too large.', 'bookshelf-sync' ), array( 'status' => 413 ) );
			}
			// A device acts as the user who connected it, for the time of this call only.
			$before = get_current_user_id();
			$user   = Bookshelf_Sync_Devices::user( (string) $request->get_header( 'X-Bookshelf-Key' ) );
			if ( $user ) {
				wp_set_current_user( $user );
			}
			try {
				return self::$method( $request );
			} catch ( Throwable $e ) {
				error_log( 'Bookshelf Sync: ' . $method . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				return new WP_Error( 'bookshelf_sync_failed', __( 'Something went wrong on the site.', 'bookshelf-sync' ), array( 'status' => 500 ) );
			} finally {
				wp_set_current_user( $before );
			}
		};
	}

	/**
	 * A device key, or a signed-in editor. The key comes in a header of its own:
	 * many hosts drop "Authorization" before PHP sees it.
	 */
	public static function may( WP_REST_Request $request ): bool {
		$key = (string) $request->get_header( 'X-Bookshelf-Key' );
		return '' !== $key ? '' !== Bookshelf_Sync_Devices::find( $key ) : current_user_can( self::CAPABILITY );
	}

	public static function pair( WP_REST_Request $request ) {
		$key = Bookshelf_Sync_Devices::pair(
			self::text( $request->get_param( 'code' ), 20 ),
			self::text( $request->get_param( 'name' ), 60 )
		);
		return is_wp_error( $key ) ? $key : self::reply(
			array(
				'key'  => $key,
				'site' => get_bloginfo( 'name' ),
			)
		);
	}

	/** The device disconnects: its key stops working. */
	public static function forget( WP_REST_Request $request ) {
		Bookshelf_Sync_Devices::revoke( Bookshelf_Sync_Devices::find( (string) $request->get_header( 'X-Bookshelf-Key' ) ) );
		return self::reply( array( 'deleted' => true ) );
	}

	public static function index() {
		return self::reply( array( 'books' => array_values( bookshelf_sync_store()->all() ) ) );
	}

	public static function create( WP_REST_Request $request ) {
		$book = self::fields( $request );
		if ( is_wp_error( $book ) ) {
			return $book;
		}
		if ( empty( $book['title'] ) ) {
			return self::invalid( __( 'The title is missing.', 'bookshelf-sync' ) );
		}
		// The reader repeats a request whose answer got lost: don't add the book twice.
		$client_id = self::text( $request->get_param( 'client_id' ), 64 );
		$memory    = '' !== $client_id ? 'bookshelf_sync_c_' . md5( $client_id ) : '';
		if ( $memory ) {
			$known = get_transient( $memory );
			$old   = is_string( $known ) ? bookshelf_sync_store()->get( $known ) : null;
			if ( $old ) {
				return self::reply( array( 'book' => $old ) );
			}
		}
		if ( count( bookshelf_sync_store()->all() ) >= self::MAX_BOOKS ) {
			return self::invalid( __( 'The bookshelf is full.', 'bookshelf-sync' ) );
		}
		$book += array(
			'author'   => '',
			'status'   => 'to_read',
			'finished' => '',
			'rating'   => 0,
			'isbn'     => '',
		);
		$new   = bookshelf_sync_store()->create( $book );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		if ( $memory ) {
			set_transient( $memory, (string) $new['id'], 30 * DAY_IN_SECONDS );
		}
		return self::reply( array( 'book' => $new ), 201 );
	}

	public static function update( WP_REST_Request $request ) {
		$changes = self::fields( $request );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		if ( isset( $changes['title'] ) && '' === $changes['title'] ) {
			return self::invalid( __( 'The title is missing.', 'bookshelf-sync' ) );
		}
		$book = bookshelf_sync_store()->update( (string) $request['id'], $changes );
		return is_wp_error( $book ) ? $book : self::reply( array( 'book' => $book ) );
	}

	public static function delete( WP_REST_Request $request ) {
		$done = bookshelf_sync_store()->delete( (string) $request['id'] );
		return is_wp_error( $done ) ? $done : self::reply( array( 'deleted' => true ) );
	}

	/** The book fields of a request, cleaned and checked. @return array|WP_Error */
	private static function fields( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		return self::clean( is_array( $body ) ? $body : array() );
	}

	/** @return array|WP_Error */
	public static function clean( array $in ) {
		$out = array();
		foreach ( array( 'title', 'author' ) as $field ) {
			if ( isset( $in[ $field ] ) ) {
				$out[ $field ] = self::text( $in[ $field ], 300 );
			}
		}
		if ( isset( $in['isbn'] ) ) {
			$out['isbn'] = substr( strtoupper( preg_replace( '/[^0-9Xx]/', '', self::text( $in['isbn'], 40 ) ) ), 0, 13 );
		}
		if ( isset( $in['status'] ) ) {
			if ( ! in_array( $in['status'], array( 'to_read', 'read' ), true ) ) {
				return self::invalid( __( 'Unknown status.', 'bookshelf-sync' ) );
			}
			$out['status'] = $in['status'];
		}
		if ( isset( $in['rating'] ) ) {
			if ( ! is_numeric( $in['rating'] ) || $in['rating'] < 0 || $in['rating'] > 5 ) {
				return self::invalid( __( 'The rating goes from 1 to 5, 0 means none.', 'bookshelf-sync' ) );
			}
			$out['rating'] = (int) $in['rating'];
		}
		if ( isset( $in['finished'] ) ) {
			$date = self::text( $in['finished'], 10 );
			$ok   = '' === $date || preg_match( '/^\d{4}$/', $date )
				|| ( preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) );
			if ( ! $ok ) {
				return self::invalid( __( 'The date must look like 2026-12-31 or 2026.', 'bookshelf-sync' ) );
			}
			$out['finished'] = $date;
		}
		return $out;
	}

	private static function text( $value, int $max ): string {
		return is_scalar( $value ) ? mb_substr( sanitize_text_field( (string) $value ), 0, $max ) : '';
	}

	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'bookshelf_sync_invalid', $message, array( 'status' => 400 ) );
	}

	private static function reply( array $data, int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( $data, $status, array( 'Cache-Control' => 'no-store, private' ) );
	}
}
