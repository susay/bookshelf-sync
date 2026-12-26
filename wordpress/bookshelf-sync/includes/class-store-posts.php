<?php
defined( 'ABSPATH' ) || exit;

/** The default store: a post type of its own, edited in wp-admin like any other. */
class Bookshelf_Sync_Store_Posts implements Bookshelf_Sync_Store {

	const TYPE   = 'bookshelf_book';
	const FIELDS = array( 'author', 'status', 'finished', 'rating', 'isbn' );

	public function register(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Bookshelf', 'bookshelf-sync' ),
					'singular_name' => __( 'Book', 'bookshelf-sync' ),
					'add_new_item'  => __( 'Add book', 'bookshelf-sync' ),
					'edit_item'     => __( 'Edit book', 'bookshelf-sync' ),
					'search_items'  => __( 'Search books', 'bookshelf-sync' ),
					'not_found'     => __( 'No books yet.', 'bookshelf-sync' ),
				),
				'public'       => false,
				'show_ui'      => true,
				'menu_icon'    => 'dashicons-book',
				'supports'     => array( 'title' ),
				'map_meta_cap' => true,
				// A bookshelf belongs to the site: editors and up.
				'capabilities' => array(
					'edit_posts'          => 'edit_others_posts',
					'create_posts'        => 'edit_others_posts',
					'publish_posts'       => 'edit_others_posts',
					'delete_posts'        => 'edit_others_posts',
				),
			)
		);
	}

	public function all(): array {
		$posts = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		return array_map( array( $this, 'book' ), $posts );
	}

	public function get( string $id ) {
		$post = $this->post( $id );
		return $post ? $this->book( $post ) : null;
	}

	public function create( array $book ) {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => self::TYPE,
					'post_status' => 'publish',
					'post_title'  => $book['title'],
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->save_fields( $id, $book );
		return $this->get( (string) $id );
	}

	public function update( string $id, array $changes ) {
		$post = $this->post( $id );
		if ( ! $post ) {
			return new WP_Error( 'bookshelf_sync_not_found', __( 'There is no such book.', 'bookshelf-sync' ), array( 'status' => 404 ) );
		}
		if ( isset( $changes['title'] ) ) {
			$done = wp_update_post(
				wp_slash(
					array(
						'ID'         => $post->ID,
						'post_title' => $changes['title'],
					)
				),
				true
			);
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		$this->save_fields( $post->ID, $changes );
		return $this->get( $id );
	}

	public function delete( string $id ) {
		$post = $this->post( $id );
		// To the trash, so a slip on the e-reader can be undone in wp-admin.
		return $post && wp_trash_post( $post->ID ) ? true
			: new WP_Error( 'bookshelf_sync_not_found', __( 'There is no such book.', 'bookshelf-sync' ), array( 'status' => 404 ) );
	}

	public function save_fields( int $post_id, array $values ): void {
		foreach ( self::FIELDS as $field ) {
			if ( array_key_exists( $field, $values ) ) {
				update_post_meta( $post_id, '_bookshelf_' . $field, wp_slash( $values[ $field ] ) );
			}
		}
	}

	private function post( string $id ) {
		$post = ctype_digit( $id ) ? get_post( (int) $id ) : null;
		return $post && self::TYPE === $post->post_type && 'publish' === $post->post_status ? $post : null;
	}

	public function book( WP_Post $post ): array {
		$meta = static function ( $field ) use ( $post ) {
			return (string) get_post_meta( $post->ID, '_bookshelf_' . $field, true );
		};
		return array(
			'id'       => (string) $post->ID,
			// WordPress stores "&" as "&amp;" for users without unfiltered_html.
			'title'    => html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'author'   => $meta( 'author' ),
			'status'   => 'read' === $meta( 'status' ) ? 'read' : 'to_read',
			'finished' => $meta( 'finished' ),
			'rating'   => (int) $meta( 'rating' ),
			'isbn'     => $meta( 'isbn' ),
		);
	}
}
