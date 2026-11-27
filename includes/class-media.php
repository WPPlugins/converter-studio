<?php
/**
 * Facts about attachments, read from the database and attachment metadata.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Attachment helpers.
 */
class Media {

	/**
	 * HEIC and HEIF photos.
	 *
	 * @var string[]
	 */
	const HEIC_MIMES = array( 'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence' );

	/**
	 * Images that get AVIF or WebP copies. WebP originals get AVIF copies only.
	 *
	 * @var string[]
	 */
	const COPY_SOURCES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/**
	 * Images whose originals can be resized in the browser.
	 *
	 * @var string[]
	 */
	const RESIZABLE = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * A GIF above this many bytes counts as big.
	 */
	const BIG_GIF_BYTES = 1048576;

	/**
	 * Office documents that can get a PDF version (with LibreOffice, in the desktop app).
	 *
	 * @var string[]
	 */
	const OFFICE_EXTENSIONS = array( 'doc', 'docx', 'odt', 'rtf', 'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'odp' );

	/**
	 * The extension of the Office document the attachment's file is ('' for anything else).
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function office_extension( $id ) {
		$file      = get_attached_file( $id, true );
		$extension = $file ? strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) : '';
		return in_array( $extension, self::OFFICE_EXTENSIONS, true ) ? $extension : '';
	}

	/**
	 * The type of the file the attachment points at now, from its extension. This is not always the
	 * post's MIME type: when WordPress itself converts a HEIC upload to JPEG, the attached file becomes the
	 * JPEG while post_mime_type stays image/heic.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function file_mime( $id ) {
		$file = get_attached_file( $id, true );
		if ( ! $file ) {
			return (string) get_post_mime_type( $id );
		}
		$extension = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		if ( in_array( $extension, array( 'heic', 'heif', 'hif' ), true ) ) {
			return 'image/heic';
		}
		$type = wp_check_filetype( wp_basename( $file ) );
		return $type['type'] ? (string) $type['type'] : (string) get_post_mime_type( $id );
	}

	/**
	 * Whether the attachment's file is still a HEIC or HEIF photo.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function is_heic( $id ) {
		return in_array( self::file_mime( $id ), self::HEIC_MIMES, true );
	}

	/**
	 * Other attachments that point at the same file (translation plugins such as WPML and Polylang make
	 * one per language). Their copies and compressed versions are shared with this one.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	public static function shared_with( $id ) {
		global $wpdb;
		$relative = get_post_meta( $id, '_wp_attached_file', true );
		if ( ! is_string( $relative ) || '' === $relative ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One indexed lookup before deleting files.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d", $relative, $id ) );
		return array_map( 'intval', $ids );
	}

	/**
	 * Whether the attachment can get AVIF or WebP copies in the current format.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function can_have_copies( $id ) {
		$mime = self::file_mime( $id );
		if ( ! in_array( $mime, self::COPY_SOURCES, true ) ) {
			return false;
		}
		// A WebP copy of a WebP original would gain nothing.
		return ! ( 'image/webp' === $mime && 'image/webp' === Settings::copy_mime() );
	}

	/**
	 * The video codec WordPress read with getID3 when the file was uploaded, lower case ('' if unknown).
	 *
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return string
	 */
	public static function video_codec( $meta ) {
		foreach ( array( 'codec', 'dataformat' ) as $key ) {
			if ( ! empty( $meta[ $key ] ) && is_string( $meta[ $key ] ) ) {
				return strtolower( $meta[ $key ] );
			}
		}
		return '';
	}

	/**
	 * Whether the codec name getID3 gave is HEVC (H.265).
	 *
	 * @param string $codec Codec name, lower case.
	 * @return bool
	 */
	public static function is_hevc_codec( $codec ) {
		return (bool) preg_match( '/hevc|hvc1|hev1|h\.?265|x265/', $codec );
	}

	/**
	 * Whether the video should become an H.264 MP4: a QuickTime (.mov) file, or HEVC in any container.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function needs_mp4( $id ) {
		$mime = (string) get_post_mime_type( $id );
		if ( 0 !== strpos( $mime, 'video/' ) ) {
			return false;
		}
		if ( 'video/quicktime' === $mime ) {
			return true;
		}
		return self::is_hevc_video( $id );
	}

	/**
	 * Whether WordPress' metadata says the video is HEVC.
	 *
	 * @param int                       $id   Attachment ID.
	 * @param array<string, mixed>|null $meta Metadata, when it is not saved yet.
	 * @return bool
	 */
	public static function is_hevc_video( $id, $meta = null ) {
		if ( null === $meta ) {
			$meta = wp_get_attachment_metadata( $id );
		}
		return is_array( $meta ) && self::is_hevc_codec( self::video_codec( $meta ) );
	}

	/**
	 * The size above which WordPress scales big images, or 0 when that is turned off.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return int
	 */
	public static function threshold( $id, $meta ) {
		$size = array( isset( $meta['width'] ) ? (int) $meta['width'] : 0, isset( $meta['height'] ) ? (int) $meta['height'] : 0 );
		/** This filter is documented in wp-admin/includes/image.php */
		$threshold = apply_filters( 'big_image_size_threshold', 2560, $size, (string) get_attached_file( $id ), $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
		return $threshold ? (int) $threshold : 0;
	}

	/**
	 * Whether the stored full-size image is larger than the big-image threshold.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return bool
	 */
	public static function is_oversized( $id, $meta ) {
		if ( ! in_array( self::file_mime( $id ), self::RESIZABLE, true ) || empty( $meta['width'] ) ) {
			return false;
		}
		$threshold = self::threshold( $id, $meta );
		return $threshold > 0 && ( (int) $meta['width'] > $threshold || (int) $meta['height'] > $threshold );
	}

	/**
	 * Whether the file on disk (not only the metadata) is larger than the big-image threshold. A file
	 * shared with another attachment may have been shrunk through that one.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return bool
	 */
	public static function file_is_oversized( $id, $meta ) {
		$file = get_attached_file( $id );
		$size = $file && is_file( $file ) ? wp_getimagesize( $file ) : false;
		if ( ! $size || ! self::is_oversized( $id, $meta ) ) {
			return false;
		}
		$threshold = self::threshold( $id, $meta );
		return (int) $size[0] > $threshold || (int) $size[1] > $threshold;
	}

	/**
	 * The uploads folder: base path and URL.
	 *
	 * @return array{basedir: string, baseurl: string}
	 */
	public static function uploads() {
		$dir = wp_get_upload_dir();
		return array(
			'basedir' => wp_normalize_path( untrailingslashit( $dir['basedir'] ) ),
			'baseurl' => untrailingslashit( $dir['baseurl'] ),
		);
	}

	/**
	 * The post a new attachment made from this one (a poster, a PDF) belongs to: the same post, when the user
	 * may edit it, as WordPress' own media endpoint asks; otherwise none (unattached).
	 *
	 * @param \WP_Post $source The attachment it is made from.
	 * @return int
	 */
	public static function parent_for( $source ) {
		$parent = (int) $source->post_parent;
		return $parent && current_user_can( 'edit_post', $parent ) ? $parent : 0;
	}

	/**
	 * The URL of a file or folder in the uploads folder ('' when it is elsewhere). The uploads folder itself
	 * has the uploads URL (sites that do not sort uploads into year and month folders keep files there).
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function url_of( $path ) {
		if ( untrailingslashit( wp_normalize_path( (string) $path ) ) === self::uploads()['basedir'] ) {
			return self::uploads()['baseurl'];
		}
		$relative = self::relative( $path );
		if ( '' === $relative ) {
			return '';
		}
		return self::uploads()['baseurl'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $relative ) ) );
	}

	/**
	 * The path relative to the uploads folder ('' when it is elsewhere, or when the path steps out of it
	 * with "../").
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function relative( $path ) {
		$uploads = self::uploads();
		$path    = wp_normalize_path( (string) $path );
		if ( 0 !== strpos( $path, $uploads['basedir'] . '/' ) ) {
			return '';
		}
		$relative = substr( $path, strlen( $uploads['basedir'] ) + 1 );
		return in_array( '..', explode( '/', $relative ), true ) ? '' : $relative;
	}

	/**
	 * The full-size file and every sub-size of an image that exist on disk, each once.
	 *
	 * @param int $id Attachment ID.
	 * @return array<int, array{key: string, path: string, url: string, width: int, height: int, bytes: int}>
	 */
	public static function image_files( $id ) {
		$main = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		if ( ! $main || ! is_array( $meta ) ) {
			return array();
		}
		$dir   = dirname( wp_normalize_path( $main ) );
		$files = array(
			wp_basename( $main ) => array(
				isset( $meta['width'] ) ? (int) $meta['width'] : 0,
				isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			),
		);
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) && ! isset( $files[ $size['file'] ] ) ) {
					$files[ $size['file'] ] = array( (int) $size['width'], (int) $size['height'] );
				}
			}
		}
		$out = array();
		foreach ( $files as $name => $dimensions ) {
			$name = wp_basename( $name );
			$path = $dir . '/' . $name;
			if ( ! is_file( $path ) ) {
				continue;
			}
			$out[] = array(
				'key'    => $name,
				'path'   => $path,
				'url'    => self::url_of( $path ),
				'width'  => $dimensions[0],
				'height' => $dimensions[1],
				'bytes'  => (int) filesize( $path ),
			);
		}
		return $out;
	}

	/**
	 * Bytes of a file as WordPress recorded them, or as the file system reports.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return int
	 */
	public static function filesize( $id, $meta ) {
		if ( ! empty( $meta['filesize'] ) ) {
			return (int) $meta['filesize'];
		}
		$file = get_attached_file( $id );
		return $file && is_file( $file ) ? (int) filesize( $file ) : 0;
	}

	/**
	 * A thumbnail URL for lists (the attachment's icon for non-images).
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function thumb( $id ) {
		$thumb_id = wp_attachment_is_image( $id ) ? $id : (int) get_post_thumbnail_id( $id );
		// A video's poster that belongs to someone else is not shown.
		if ( $thumb_id && $thumb_id !== (int) $id && ! current_user_can( 'edit_post', $thumb_id ) ) {
			$thumb_id = 0;
		}
		if ( $thumb_id ) {
			$src = wp_get_attachment_image_src( $thumb_id, 'thumbnail' );
			if ( $src ) {
				return $src[0];
			}
		}
		return (string) wp_mime_type_icon( $id );
	}
}
