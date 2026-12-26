# Using your own bookshelf plugin as storage

By default the books are kept in a post type of this plugin. If your site already
has a bookshelf, hand in your own store; the interface for the e-reader stays the
same, and the post type and the shortcode stay switched off.

```php
add_filter( 'bookshelf_sync_store', function () {
	require_once __DIR__ . '/class-my-store.php'; // implements Bookshelf_Sync_Store
	return new My_Store();
} );
```

The methods are described in
[`includes/interface-store.php`](../wordpress/bookshelf-sync/includes/interface-store.php).
Register the filter when your plugin loads, before `init`. Values handed to
`create()` and `update()` are already cleaned and checked.
