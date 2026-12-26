<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The keys go, the books stay: they are the user's content.
delete_option( 'bookshelf_sync_devices' );
delete_transient( 'bookshelf_sync_pairing' );
