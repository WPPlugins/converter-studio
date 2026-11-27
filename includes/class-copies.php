<?php
/**
 * AVIF and WebP copies, stored next to the originals: photo-300x200.jpg gets photo-300x200.jpg.avif.
 *
 * The record is the attachment's `_converter_studio_copies` meta, keyed by the source file's name. Originals are
 * never changed. Byte totals are kept in three numeric metas so the savings report is one SQL SUM.
 *
 * Copies that stop being served (the format changed in the settings, or WordPress rewrote the source file)
 * are not deleted at once: page caches and CDNs may still hold markup that points at them, and a <source>
 * whose file is gone shows a broken image. They are listed as `legacy` and deleted with "Remove all
 * copies", with the attachment, or on uninstall.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes, records and removes copies.
 */
class Copies {

	/**
	 * The folder move_upload() writes to while it runs (path, url, subdir), for upload_folder().
	 *
	 * @var array{path: string, url: string, subdir: string}|null
	 */
	private static $folder = null;

	const META       = '_converter_studio_copies';
	const META_SAVED = '_converter_studio_saved';
	const META_ORIG  = '_converter_studio_orig_bytes';
	const META_COPY  = '_converter_studio_copy_bytes';
	// Why an image gets no copies at all (for now only 'animated').
	const META_SKIP = '_converter_studio_skip';

	/**
	 * Copy file extensions by MIME type.
	 *
	 * @var array<string, string>
	 */
	const EXTENSIONS = array(
		'image/avif' => 'avif',
		'image/webp' => 'webp',
	);

	/**
	 * Why a file has no copy: larger than the original, the browser failed, or another plugin's file
	 * already has the copy's name.
	 *
	 * @var string[]
	 */
	const SKIP_REASONS = array( 'larger', 'decode', 'encode', 'exists' );

	/**
	 * Hooks: remove copies with their attachment, and when WordPress rewrites the sub-sizes.
	 */
	public static function init() {
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'on_metadata' ), 20, 2 );
	}

	/**
	 * The record for an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array{mime: string, files: array<string, array{file: string, bytes: int, source_bytes: int}>, skipped: array<string, string>, legacy: string[], time: int, complete: bool}
	 */
	public static function get( $id ) {
		$record = get_post_meta( $id, self::META, true );
		$record = is_array( $record ) ? $record : array();
		$time   = isset( $record['time'] ) ? (int) $record['time'] : 0;
		return array(
			'mime'     => isset( $record['mime'] ) ? (string) $record['mime'] : '',
			'files'    => isset( $record['files'] ) && is_array( $record['files'] ) ? $record['files'] : array(),
			'skipped'  => isset( $record['skipped'] ) && is_array( $record['skipped'] ) ? $record['skipped'] : array(),
			'legacy'   => isset( $record['legacy'] ) && is_array( $record['legacy'] ) ? array_values( array_map( 'strval', $record['legacy'] ) ) : array(),
			'time'     => $time,
			'complete' => isset( $record['complete'] ) ? (bool) $record['complete'] : $time > 0,
		);
	}

	/**
	 * Copy file names this attachment owns (served or legacy).
	 *
	 * @param array<string, mixed> $record Record.
	 * @return string[]
	 */
	private static function owned( $record ) {
		$names = array();
		foreach ( $record['files'] as $file ) {
			if ( ! empty( $file['file'] ) ) {
				$names[] = wp_basename( (string) $file['file'] );
			}
		}
		return array_merge( $names, $record['legacy'] );
	}

	/**
	 * Whether another attachment that shares this one's file owns a copy file of that name.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $name Copy file name.
	 * @return bool
	 */
	private static function sibling_owns( $id, $name ) {
		foreach ( Media::shared_with( $id ) as $sibling ) {
			if ( in_array( $name, self::owned( self::get( $sibling ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The image's files that have neither a copy in the current format nor a reason to have none. A file
	 * whose copy name is already taken by a file this plugin did not make is left out.
	 *
	 * @param int $id Attachment ID.
	 * @return array<int, array{key: string, path: string, url: string, width: int, height: int, bytes: int}>
	 */
	public static function missing( $id ) {
		$record    = self::get( $id );
		$same      = Settings::copy_mime() === $record['mime'];
		$extension = self::EXTENSIONS[ Settings::copy_mime() ];
		$owned     = self::owned( $record );
		$out       = array();
		foreach ( Media::image_files( $id ) as $file ) {
			if ( $same && ( isset( $record['files'][ $file['key'] ] ) || isset( $record['skipped'][ $file['key'] ] ) ) ) {
				continue;
			}
			$name = $file['key'] . '.' . $extension;
			if ( is_file( $file['path'] . '.' . $extension ) && ! in_array( $name, $owned, true ) && ! self::sibling_owns( $id, $name ) ) {
				continue;
			}
			$out[] = $file;
		}
		return $out;
	}

	/**
	 * Takes over copies that an attachment sharing this one's file (another language) already made, so
	 * they are served for this one too instead of being made again.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function adopt_from_siblings( $id ) {
		$mime = Settings::copy_mime();
		foreach ( Media::shared_with( $id ) as $sibling ) {
			$theirs = self::get( $sibling );
			if ( $theirs['mime'] !== $mime || ! $theirs['files'] ) {
				continue;
			}
			$record = self::get( $id );
			if ( $record['mime'] && $record['mime'] !== $mime ) {
				continue;
			}
			$record['mime'] = $mime;
			$added          = false;
			foreach ( Media::image_files( $id ) as $source ) {
				$key = $source['key'];
				if ( isset( $record['files'][ $key ] ) || empty( $theirs['files'][ $key ] ) || ! is_file( $source['path'] . '.' . self::EXTENSIONS[ $mime ] ) ) {
					continue;
				}
				$record['files'][ $key ] = $theirs['files'][ $key ];
				$added                   = true;
			}
			if ( $added ) {
				$record['time'] = time();
				self::store( $id, $record );
			}
		}
	}

	/**
	 * Stores the copies a browser made (all of them, or one batch).
	 *
	 * @param int                   $id      Attachment ID.
	 * @param string                $mime    image/avif or image/webp.
	 * @param array<string, string> $files   Source file name => uploaded temporary file.
	 * @param array<string, string> $skipped  Source file name => reason (larger, decode, encode).
	 * @param bool                  $uploaded Whether the files came with the request; false for the server
	 *                                        engine's own files in the temporary folder.
	 * @return true|\WP_Error
	 */
	public static function save( $id, $mime, $files, $skipped, $uploaded = true ) {
		if ( ! isset( self::EXTENSIONS[ $mime ] ) ) {
			return new \WP_Error( 'cvs_format', __( 'Unknown copy format.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		$record = self::get( $id );
		if ( $record['mime'] && $record['mime'] !== $mime ) {
			// The format changed in the settings. The old copies stop being served but stay on disk for
			// pages cached with them; the new ones are served as they arrive (sizes without one yet fall
			// back to the original inside the same <picture>).
			$record['legacy']  = array_values( array_unique( self::owned( $record ) ) );
			$record['files']   = array();
			$record['skipped'] = array();
		}
		$sources = array();
		foreach ( Media::image_files( $id ) as $file ) {
			$sources[ $file['key'] ] = $file;
		}
		$extension = self::EXTENSIONS[ $mime ];
		$error     = null;
		foreach ( $files as $key => $tmp ) {
			if ( ! isset( $sources[ $key ] ) ) {
				continue;
			}
			$source = $sources[ $key ];
			$bytes  = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
			if ( ! $bytes || ! Jobs::received( $tmp, $uploaded ) || wp_get_image_mime( $tmp ) !== $mime ) {
				$error = new \WP_Error( 'cvs_file', __( 'The uploaded copy is not a valid image.', 'converter-studio' ), array( 'status' => 400 ) );
				break;
			}
			// A copy must be smaller than what the <img> serves: the original, or its compressed version.
			$served = Compress::served_bytes( $id, $key );
			if ( $bytes >= ( $served > 0 ? min( $served, $source['bytes'] ) : $source['bytes'] ) ) {
				$record['skipped'][ $key ] = 'larger';
				continue;
			}
			$target = $source['path'] . '.' . $extension;
			$name   = wp_basename( $target );
			if ( is_file( $target ) && ! in_array( $name, self::owned( $record ), true ) ) {
				if ( self::sibling_owns( $id, $name ) ) {
					// Another language of the same file made it: share it rather than write it twice.
					$record['files'][ $key ] = array(
						'file'         => $name,
						'bytes'        => (int) filesize( $target ),
						'source_bytes' => $source['bytes'],
					);
				} else {
					// Another plugin's file (EWWW, WebP Express…) has this name: it is never replaced.
					$record['skipped'][ $key ] = 'exists';
				}
				continue;
			}
			if ( ! self::move_upload( $tmp, $target, $uploaded ) ) {
				$error = new \WP_Error( 'cvs_write', __( 'The copy could not be saved in the uploads folder.', 'converter-studio' ), array( 'status' => 500 ) );
				break;
			}
			$record['files'][ $key ] = array(
				'file'         => $name,
				'bytes'        => $bytes,
				'source_bytes' => $source['bytes'],
			);
			$record['legacy']        = array_values( array_diff( $record['legacy'], array( $name ) ) );
			unset( $record['skipped'][ $key ] );
		}
		if ( null !== $error ) {
			// The copies written before the error are recorded (they are this plugin's files, deleted with
			// the others); the rest is tried again.
			$record['mime']     = $mime;
			$record['time']     = time();
			$record['complete'] = false;
			self::store( $id, $record );
			return $error;
		}
		foreach ( $skipped as $key => $reason ) {
			if ( isset( $sources[ $key ] ) && ! isset( $record['files'][ $key ] ) ) {
				$record['skipped'][ $key ] = in_array( $reason, self::SKIP_REASONS, true ) ? $reason : 'encode';
			}
		}
		// Sizes the browser was not asked for because another plugin's file has the copy's name.
		$owned = self::owned( $record );
		foreach ( $sources as $key => $source ) {
			$name = $key . '.' . $extension;
			if ( ! isset( $record['files'][ $key ] ) && ! isset( $record['skipped'][ $key ] ) && is_file( $source['path'] . '.' . $extension ) && ! in_array( $name, $owned, true ) && ! self::sibling_owns( $id, $name ) ) {
				$record['skipped'][ $key ] = 'exists';
			}
		}
		$record['mime']     = $mime;
		$record['time']     = time();
		$record['complete'] = ! array_diff( array_keys( $sources ), array_keys( $record['files'] ), array_keys( $record['skipped'] ) );
		self::store( $id, $record );
		return true;
	}

	/**
	 * Saves the record and the byte totals.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param array<string, mixed> $record Record.
	 */
	private static function store( $id, $record ) {
		if ( ! $record['files'] && ! $record['skipped'] && ! $record['legacy'] ) {
			delete_post_meta( $id, self::META );
			delete_post_meta( $id, self::META_SAVED );
			delete_post_meta( $id, self::META_ORIG );
			delete_post_meta( $id, self::META_COPY );
			return;
		}
		$original = 0;
		$copies   = 0;
		foreach ( $record['files'] as $file ) {
			$original += (int) $file['source_bytes'];
			$copies   += (int) $file['bytes'];
		}
		update_post_meta( $id, self::META, $record );
		update_post_meta( $id, self::META_ORIG, $original );
		update_post_meta( $id, self::META_COPY, $copies );
		update_post_meta( $id, self::META_SAVED, $original - $copies );
	}

	/**
	 * Deletes all copies of an attachment (served and legacy) and their record. Originals are not touched,
	 * and neither are copies another attachment sharing the file still lists.
	 *
	 * @param int $id Attachment ID.
	 * @return int How many files were deleted.
	 */
	public static function remove( $id ) {
		$record  = self::get( $id );
		$deleted = self::delete_files( $id, self::owned( $record ) );
		delete_post_meta( $id, self::META );
		delete_post_meta( $id, self::META_SAVED );
		delete_post_meta( $id, self::META_ORIG );
		delete_post_meta( $id, self::META_COPY );
		delete_post_meta( $id, self::META_SKIP );
		return $deleted;
	}

	/**
	 * Stops serving the copies of some source files. Their files stay as legacy (see the class comment).
	 *
	 * @param int      $id   Attachment ID.
	 * @param string[] $keys Source file names.
	 */
	public static function forget( $id, $keys ) {
		$record = self::get( $id );
		foreach ( $keys as $key ) {
			if ( ! empty( $record['files'][ $key ]['file'] ) ) {
				$record['legacy'][] = wp_basename( (string) $record['files'][ $key ]['file'] );
			}
			unset( $record['files'][ $key ], $record['skipped'][ $key ] );
		}
		$record['legacy']   = array_values( array_unique( $record['legacy'] ) );
		$record['complete'] = false;
		self::store( $id, $record );
	}

	/**
	 * Files that got a compressed version (Compress): a copy that is not smaller than the version stops
	 * being served (the version is the better file now); its file stays as legacy.
	 *
	 * @param int                $id    Attachment ID.
	 * @param array<string, int> $bytes Source file name => the size of its compressed version.
	 */
	public static function limit( $id, $bytes ) {
		$record  = self::get( $id );
		$changed = false;
		foreach ( $bytes as $key => $size ) {
			if ( empty( $record['files'][ $key ] ) || (int) $record['files'][ $key ]['bytes'] < (int) $size ) {
				continue;
			}
			if ( ! empty( $record['files'][ $key ]['file'] ) ) {
				$record['legacy'][] = wp_basename( (string) $record['files'][ $key ]['file'] );
			}
			unset( $record['files'][ $key ] );
			$record['skipped'][ $key ] = 'larger';
			$changed                   = true;
		}
		if ( $changed ) {
			$record['legacy'] = array_values( array_unique( $record['legacy'] ) );
			self::store( $id, $record );
		}
	}

	/**
	 * Files whose compressed versions went (the originals are used again): copies left out as larger may be
	 * smaller than the originals, so those sizes are made again when copies are made for new uploads.
	 *
	 * @param int      $id   Attachment ID.
	 * @param string[] $keys Source file names.
	 */
	public static function forget_skips( $id, $keys ) {
		$record  = self::get( $id );
		$changed = false;
		foreach ( $keys as $key ) {
			if ( isset( $record['skipped'][ $key ] ) && 'larger' === $record['skipped'][ $key ] ) {
				unset( $record['skipped'][ $key ] );
				$changed = true;
			}
		}
		if ( ! $changed ) {
			return;
		}
		$record['complete'] = false;
		self::store( $id, $record );
		if ( Settings::get( 'auto_modern' ) && Media::can_have_copies( $id ) ) {
			Queue::add( $id, 'modern' );
		}
	}

	/**
	 * Deletes copy files, only inside the attachment's own folder and only those this attachment made.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $names Copy file names from the record.
	 * @return int
	 */
	private static function delete_files( $id, $names ) {
		$main = get_attached_file( $id, true );
		if ( ! $main ) {
			return 0;
		}
		$dir     = dirname( wp_normalize_path( $main ) );
		$deleted = 0;
		foreach ( array_unique( $names ) as $name ) {
			$name = wp_basename( $name );
			if ( ! preg_match( '/\.(avif|webp)$/', $name ) || self::sibling_owns( $id, $name ) ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( is_file( $path ) && wp_delete_file_from_directory( $path, $dir ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Copies go with their attachment.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function on_delete( $id ) {
		self::remove( (int) $id );
	}

	/**
	 * When WordPress rewrites an image's files (regenerated thumbnails, an edit, a late sub-size), copies
	 * whose source is gone or changed on disk stop being served, and the image is queued again when copies
	 * are wanted. The comparison is with the file on disk, as the copy was made from it.
	 *
	 * @param mixed $meta New metadata.
	 * @param int   $id   Attachment ID.
	 * @return mixed
	 */
	public static function on_metadata( $meta, $id ) {
		$id     = (int) $id;
		$record = self::get( $id );
		$main   = get_attached_file( $id, true );
		if ( ! is_array( $meta ) || ! $main || ( ! $record['files'] && ! $record['skipped'] ) ) {
			return $meta;
		}
		$dir     = dirname( wp_normalize_path( $main ) );
		$current = array();
		if ( ! empty( $meta['file'] ) ) {
			$current[ wp_basename( $meta['file'] ) ] = true;
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$current[ wp_basename( $size['file'] ) ] = true;
				}
			}
		}
		$stale = array();
		foreach ( $record['files'] as $key => $file ) {
			$source = $dir . '/' . $key;
			if ( ! isset( $current[ $key ] ) || ! is_file( $source ) || (int) filesize( $source ) !== (int) $file['source_bytes'] ) {
				$stale[] = $key;
			}
		}
		foreach ( array_keys( $record['skipped'] ) as $key ) {
			if ( ! isset( $current[ $key ] ) ) {
				$stale[] = $key;
			}
		}
		if ( $stale ) {
			self::forget( $id, $stale );
		}
		$known = array_merge( array_keys( $record['files'] ), array_keys( $record['skipped'] ) );
		if ( ( $stale || array_diff( array_keys( $current ), $known ) ) && Settings::get( 'auto_modern' ) ) {
			Queue::add( $id, 'modern', 10 );
		}
		return $meta;
	}

	/**
	 * Moves an uploaded temporary file to an exact path in the uploads folder, through WordPress' own
	 * wp_handle_upload() (type check, permissions, multisite quota), pointed at that folder and name. The
	 * server engine's own files go through wp_handle_sideload(), which makes the same checks.
	 *
	 * @param string $tmp      Uploaded temporary file.
	 * @param string $target   Destination path (replaced if it exists).
	 * @param bool   $uploaded Whether $tmp came with the request.
	 * @return bool
	 */
	public static function move_upload( $tmp, $target, $uploaded = true ) {
		$dir  = dirname( wp_normalize_path( $target ) );
		$name = wp_basename( $target );
		$type = wp_check_filetype( $name );
		$url  = Media::url_of( $target );
		if ( ! Jobs::received( $tmp, $uploaded ) || ! $type['ext'] || '' === $url || ! wp_is_writable( $dir ) ) {
			return false;
		}
		// Worked out before the filter is added: Media reads wp_get_upload_dir(), which runs the filter.
		self::$folder = array(
			'path'   => $dir,
			'url'    => dirname( $url ),
			'subdir' => '' === Media::relative( $dir ) ? '' : '/' . Media::relative( $dir ),
		);
		$file         = array(
			'name'     => $name,
			'type'     => $type['type'],
			'tmp_name' => $tmp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => (int) filesize( $tmp ),
		);
		$overrides    = array(
			'test_form'                => false,
			'mimes'                    => array( $type['ext'] => $type['type'] ),
			'unique_filename_callback' => static function () use ( $name ) {
				return $name;
			},
		);
		add_filter( 'upload_dir', array( __CLASS__, 'upload_folder' ) );
		if ( ! function_exists( 'wp_handle_sideload' ) ) {
			// REST requests (the browser's and the desktop app's results) have not loaded WordPress' upload functions.
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$result = $uploaded ? wp_handle_upload( $file, $overrides ) : wp_handle_sideload( $file, $overrides );
		remove_filter( 'upload_dir', array( __CLASS__, 'upload_folder' ) );
		self::$folder = null;
		return is_array( $result ) && empty( $result['error'] ) && wp_normalize_path( $result['file'] ) === wp_normalize_path( $target );
	}

	/**
	 * The `upload_dir` filter while move_upload() runs: the folder it writes to.
	 *
	 * @param array<string, mixed> $uploads WordPress' upload folder.
	 * @return array<string, mixed>
	 */
	public static function upload_folder( $uploads ) {
		if ( is_array( self::$folder ) ) {
			$uploads['path']   = self::$folder['path'];
			$uploads['url']    = self::$folder['url'];
			$uploads['subdir'] = self::$folder['subdir'];
			$uploads['error']  = false;
		}
		return $uploads;
	}

	/**
	 * Library-wide totals for the savings report.
	 *
	 * @return array{images: int, original: int, copies: int, saved: int}
	 */
	public static function totals() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live totals, one query.
		$row      = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT o.post_id) AS images, SUM(CAST(o.meta_value AS UNSIGNED)) AS original, SUM(CAST(c.meta_value AS UNSIGNED)) AS copies
				FROM {$wpdb->postmeta} o JOIN {$wpdb->postmeta} c ON c.post_id = o.post_id AND c.meta_key = %s
				WHERE o.meta_key = %s AND CAST(o.meta_value AS UNSIGNED) > 0",
				self::META_COPY,
				self::META_ORIG
			)
		);
		$original = $row ? (int) $row->original : 0;
		$copies   = $row ? (int) $row->copies : 0;
		return array(
			'images'   => $row ? (int) $row->images : 0,
			'original' => $original,
			'copies'   => $copies,
			'saved'    => max( 0, $original - $copies ),
		);
	}

	/**
	 * The URL of one copy, so the admin page can check that the web server sends it with the right type:
	 * a copy of one of the latest images with copies that the current user may edit ('' when none).
	 *
	 * @return string
	 */
	public static function sample_url() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A few rows, live.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) > 0 ORDER BY meta_id DESC LIMIT 20", self::META_COPY ) );
		foreach ( array_map( 'intval', $ids ) as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$record = self::get( $id );
			$main   = get_attached_file( $id );
			foreach ( $record['files'] as $file ) {
				if ( $main && ! empty( $file['file'] ) ) {
					return Media::url_of( dirname( wp_normalize_path( $main ) ) . '/' . wp_basename( $file['file'] ) );
				}
			}
		}
		return '';
	}

	/**
	 * Attachment IDs with copies or a copies record, after a given ID (for batched removal).
	 *
	 * @param int $after ID to start after.
	 * @param int $limit How many.
	 * @return int[]
	 */
	public static function ids_with_copies( $after, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched maintenance query.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND post_id > %d ORDER BY post_id ASC LIMIT %d", self::META, self::META_SKIP, $after, $limit ) );
		return array_map( 'intval', $ids );
	}
}
