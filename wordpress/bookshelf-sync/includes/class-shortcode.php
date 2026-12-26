<?php
defined( 'ABSPATH' ) || exit;

/**
 * [bookshelf] shows both lists, [bookshelf show="read"] or [bookshelf show="to_read"] one.
 * Nothing is public until one of these is placed on a public page.
 */
class Bookshelf_Sync_Shortcode {

	public static function register(): void {
		add_shortcode( 'bookshelf', array( __CLASS__, 'render' ) );
	}

	public static function render( $atts ): string {
		$show  = shortcode_atts( array( 'show' => 'both' ), $atts )['show'];
		$books = bookshelf_sync_store()->all();
		$html  = '';
		foreach ( array(
			'read'    => __( 'Finished', 'bookshelf-sync' ),
			'to_read' => __( 'Still to read', 'bookshelf-sync' ),
		) as $status => $heading ) {
			$list = array_filter(
				$books,
				static function ( $b ) use ( $status ) {
					return $b['status'] === $status;
				}
			);
			if ( ( 'both' !== $show && $show !== $status ) || ! $list ) {
				continue;
			}
			if ( 'read' === $status ) { // latest first
				usort(
					$list,
					static function ( $a, $b ) {
						return strcmp( $b['finished'], $a['finished'] );
					}
				);
			}
			$html .= '<h2>' . esc_html( $heading ) . '</h2><ul class="bookshelf-sync">';
			foreach ( $list as $book ) {
				$html .= '<li><strong>' . esc_html( $book['title'] ) . '</strong>';
				$html .= $book['author'] ? ' – ' . esc_html( $book['author'] ) : '';
				if ( 'read' === $status && $book['rating'] ) {
					/* translators: %d: rating */
					$html .= ' <span role="img" aria-label="' . esc_attr( sprintf( __( '%d out of 5', 'bookshelf-sync' ), $book['rating'] ) ) . '">'
						. str_repeat( '★', $book['rating'] ) . str_repeat( '☆', 5 - $book['rating'] ) . '</span>';
				}
				if ( 'read' === $status && $book['finished'] ) {
					$html .= ' <small>' . esc_html( substr( $book['finished'], 0, 4 ) ) . '</small>';
				}
				$html .= '</li>';
			}
			$html .= '</ul>';
		}
		return $html;
	}
}
