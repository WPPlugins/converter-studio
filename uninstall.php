<?php
/**
 * Uninstall: deletes the AVIF/WebP copies and the compressed versions this plugin made (served and legacy),
 * its settings and its queue, on every site of a network. The originals were never changed, so they serve
 * as they are.
 *
 * Kept on purpose: the JPEGs made from HEIC photos, the poster images and the PDFs made from Office documents
 * (they are normal Media Library items now), the HEIC originals kept beside such JPEGs, and the smaller files
 * of shrunk images with their records (the attachment's file, its original kept as WordPress keeps its own,
 * in `original_image`).
 *
 * Pages that a page cache or CDN saved while the plugin was active still point at the copies and the
 * compressed versions: clear those caches after uninstalling.
 *
 * @package ConverterStudio
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes the copies of every attachment of the current site, in batches, then the plugin's data.
 */
function converter_studio_uninstall_site() {
	global $wpdb;
	$after = 0;
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_converter_studio_copies' AND post_id > %d ORDER BY post_id ASC LIMIT 200", $after ) );
		$count = count( $rows );
		foreach ( $rows as $row ) {
			$after  = (int) $row->post_id;
			$record = maybe_unserialize( $row->meta_value );
			$main   = get_attached_file( $after, true );
			$left   = false;
			if ( $main && is_array( $record ) ) {
				$names = isset( $record['legacy'] ) && is_array( $record['legacy'] ) ? $record['legacy'] : array();
				if ( isset( $record['files'] ) && is_array( $record['files'] ) ) {
					foreach ( $record['files'] as $file ) {
						if ( ! empty( $file['file'] ) ) {
							$names[] = $file['file'];
						}
					}
				}
				$dir = dirname( wp_normalize_path( $main ) );
				foreach ( array_unique( $names ) as $name ) {
					$name = wp_basename( (string) $name );
					$path = $dir . '/' . $name;
					// Only this plugin's copy files: name of an image plus .avif or .webp.
					if ( preg_match( '/\.(jpe?g|jpe|png|gif|webp)\.(avif|webp)$/i', $name ) && is_file( $path ) ) {
						wp_delete_file_from_directory( $path, $dir );
						$left = $left || is_file( $path );
					}
				}
			}
			// The record goes only when none of its files is left (a reinstall still knows them).
			if ( ! $left ) {
				delete_post_meta( $after, '_converter_studio_copies' );
			}
		}
	} while ( 200 === $count );

	// The compressed versions: only files inside uploads/converter-studio/compressed that a record names.
	$uploads = wp_get_upload_dir();
	$root    = wp_normalize_path( untrailingslashit( $uploads['basedir'] ) ) . '/converter-studio/compressed';
	$after   = 0;
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_converter_studio_compressed' AND post_id > %d ORDER BY post_id ASC LIMIT 200", $after ) );
		$count = count( $rows );
		foreach ( $rows as $row ) {
			$after  = (int) $row->post_id;
			$record = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $record ) ) {
				continue;
			}
			$paths = isset( $record['legacy'] ) && is_array( $record['legacy'] ) ? $record['legacy'] : array();
			foreach ( isset( $record['files'] ) && is_array( $record['files'] ) ? $record['files'] : array() as $file ) {
				if ( is_array( $file ) && ! empty( $file['file'] ) ) {
					$paths[] = $file['file'];
				}
			}
			// The files first; the record goes only when none of its files is left (a reinstall still knows them).
			$left = false;
			foreach ( array_unique( $paths ) as $relative ) {
				$relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
				if ( 0 === strpos( $relative, 'converter-studio/compressed/' ) && false === strpos( $relative, '..' ) ) {
					$path = dirname( $root, 2 ) . '/' . $relative;
					if ( is_file( $path ) ) {
						wp_delete_file_from_directory( $path, $root );
						$left = $left || is_file( $path );
					}
				}
			}
			if ( ! $left ) {
				foreach ( array( '_converter_studio_compressed', '_converter_studio_compress_before', '_converter_studio_compress_after' ) as $key ) {
					delete_post_meta( $after, $key );
				}
			}
		}
	} while ( 200 === $count );
	// The folders the versions were in, each removed only when nothing is left in it (deepest first; a
	// folder that still holds a file stays).
	if ( is_dir( $root ) ) {
		if ( ! function_exists( 'list_files' ) ) {
			// wp-admin has loaded it; WP-CLI, which can delete plugins too, may not have.
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( 'direct' === get_filesystem_method( array(), $root ) && WP_Filesystem() ) {
			global $wp_filesystem;
			// list_files() names only empty folders (with a trailing slash); their parents up to $root come too.
			$folders = array();
			foreach ( (array) list_files( $root, 100, array(), true ) as $path ) {
				if ( '/' !== substr( (string) $path, -1 ) ) {
					continue;
				}
				$folder = untrailingslashit( wp_normalize_path( (string) $path ) );
				while ( 0 === strpos( $folder, $root . '/' ) ) {
					$folders[ $folder ] = true;
					$folder             = dirname( $folder );
				}
			}
			$folders = array_keys( $folders );
			usort(
				$folders,
				static function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
			foreach ( array_merge( $folders, array( $root, dirname( $root ) ) ) as $folder ) {
				$wp_filesystem->rmdir( $folder, false );
			}
		}
	}

	foreach ( array( '_converter_studio_saved', '_converter_studio_orig_bytes', '_converter_studio_copy_bytes', '_converter_studio_skip', '_converter_studio_task', '_converter_studio_lease', '_converter_studio_failed', '_converter_studio_attempts', '_converter_studio_hevc', '_converter_studio_server_skip', '_converter_studio_claim', '_converter_studio_pdf', '_converter_studio_source' ) as $key ) {
		delete_post_meta_by_key( $key );
	}
	delete_option( 'converter_studio_settings' );
	delete_option( 'converter_studio_welcome' );
	delete_option( 'converter_studio_claim_lock' );
	delete_option( 'converter_studio_server_slot_0' );
	delete_option( 'converter_studio_server_slot_1' );
	// Pairing codes and the desktop apps' tokens of this site (user meta under the site's prefix).
	$prefix = $wpdb->get_blog_prefix() . 'converter_studio_';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-time cleanup.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s OR meta_key LIKE %s", $prefix . 'pair_code', $wpdb->esc_like( $prefix . 'device_' ) . '%' ) );
	// The welcome screen's pending bulk steps (user options of this site).
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'converter_studio_welcome_start', '', true );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $converter_studio_site ) {
		switch_to_blog( (int) $converter_studio_site );
		converter_studio_uninstall_site();
		restore_current_blog();
	}
} else {
	converter_studio_uninstall_site();
}
