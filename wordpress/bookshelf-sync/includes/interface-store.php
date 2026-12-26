<?php
defined( 'ABSPATH' ) || exit;

/**
 * A place where books are kept.
 *
 * A book is an array:
 *   id       string  the store's own id
 *   title    string
 *   author   string
 *   status   string  'to_read' or 'read'
 *   finished string  'YYYY-MM-DD', 'YYYY' or '' (unknown)
 *   rating   int     1 to 5, or 0 (none)
 *   isbn     string
 *
 * All values handed to create() and update() are already cleaned and checked.
 */
interface Bookshelf_Sync_Store {

	/** @return array[] every book */
	public function all(): array;

	/** @return array|null */
	public function get( string $id );

	/** @return array|WP_Error the new book */
	public function create( array $book );

	/** @return array|WP_Error the changed book; $changes holds only the fields to change */
	public function update( string $id, array $changes );

	/** @return true|WP_Error */
	public function delete( string $id );
}
