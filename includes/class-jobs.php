<?php
/**
 * What a browser needs to do a task, and what the server does with the result.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Job descriptions and results for images (modern, heic, resize, compress).
 */
class Jobs {

	/**
	 * A shrunk image: array{file, from, width, height, filesize, original, time}: the new file and the one
	 * it was made from (paths inside uploads), the sides and size of the latter, and whether this plugin set
	 * `original_image`. Or array{skipped, time} when the image was left as it is.
	 */
	const META_RESIZED = '_converter_studio_resized';

	/**
	 * The HEIC a JPEG was made from, when the server's image editor cannot read HEIC. It is not put in
	 * `original_image` then, because WordPress regenerates sub-sizes from that file.
	 */
	const META_HEIC = '_converter_studio_heic';

	/**
	 * The job a browser gets for a claimed task, or null when there is nothing to do any more.
	 *
	 * @param int    $id    Attachment ID.
	 * @param string $task  Task.
	 * @param string $claim The engine's claim token for this take (sent back with its result).
	 * @return array<string, mixed>|null
	 */
	public static function describe( $id, $task, $claim = '' ) {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return null;
		}
		$job  = array(
			'id'    => $id,
			'task'  => $task,
			'claim' => (string) $claim,
			'title' => get_the_title( $post ),
			'mime'  => (string) $post->post_mime_type,
		);
		$file = get_attached_file( $id );
		if ( ! $file || ! is_file( $file ) ) {
			$job['missing'] = true;
			return $job;
		}
		$job['url']   = Media::url_of( $file );
		$job['bytes'] = (int) filesize( $file );
		$meta         = wp_get_attachment_metadata( $id );
		$meta         = is_array( $meta ) ? $meta : array();

		switch ( $task ) {
			case 'modern':
				if ( ! Media::can_have_copies( $id ) ) {
					return null;
				}
				Copies::adopt_from_siblings( $id );
				$job['mime']    = Media::file_mime( $id );
				$job['format']  = Settings::copy_mime();
				$job['quality'] = Settings::quality();
				$job['files']   = array_map(
					static function ( $file ) {
						unset( $file['path'] );
						return $file;
					},
					Copies::missing( $id )
				);
				if ( ! $job['files'] ) {
					return null;
				}
				return $job;
			case 'heic':
				if ( ! Media::is_heic( $id ) ) {
					return null;
				}
				$job['max'] = Media::threshold( $id, $meta );
				return $job;
			case 'resize':
				// Once per image: an image shrunk before (or left as it is) is not shrunk again.
				if ( get_post_meta( $id, self::META_RESIZED, true ) || ! Media::file_is_oversized( $id, $meta ) ) {
					return null;
				}
				$job['mime']   = Media::file_mime( $id );
				$job['max']    = Media::threshold( $id, $meta );
				$job['width']  = (int) $meta['width'];
				$job['height'] = (int) $meta['height'];
				return $job;
			case 'compress':
				return Compress::describe( $id, $job );
			case 'poster':
				if ( 0 !== strpos( $job['mime'], 'video/' ) || get_post_thumbnail_id( $id ) ) {
					return null;
				}
				return $job;
			case 'office':
				if ( ! Office::needs_pdf( $id ) ) {
					return null;
				}
				$job['ext']      = Media::office_extension( $id );
				$job['maxBytes'] = (int) wp_max_upload_size();
				return $job;
		}
		/**
		 * The job of an add-on's task type (converter_studio_task_types): what an engine needs to do it, or
		 * null when there is nothing left to do (the task then leaves the queue).
		 *
		 * @param array<string, mixed>|null $result Null until the task's add-on answers.
		 * @param array<string, mixed>      $job    What every job has: id, task, claim, title, mime, url, bytes.
		 * @param int                       $id     Attachment ID.
		 * @param string                    $task   Task type.
		 * @param array<string, mixed>      $meta   The attachment's metadata.
		 */
		$result = apply_filters( 'converter_studio_task_job', null, $job, $id, $task, $meta );
		if ( ! is_array( $result ) ) {
			return null;
		}
		// The take stays the one the queue gave out.
		return array_merge(
			$result,
			array(
				'id'    => $id,
				'task'  => $task,
				'claim' => (string) $claim,
			)
		);
	}

	/**
	 * Stores the result of a modern task: copies, plus the files the browser skipped.
	 *
	 * @param int                   $id       Attachment ID.
	 * @param array<string, mixed>  $manifest Decoded manifest: format, files (key => field), skipped (key => reason), animated.
	 * @param array<string, string> $uploads  Form field => uploaded temporary file.
	 * @return true|\WP_Error
	 */
	public static function complete_modern( $id, $manifest, $uploads ) {
		if ( ! empty( $manifest['animated'] ) ) {
			// An animated GIF, PNG or WebP would turn into a still picture; it keeps its original.
			update_post_meta( $id, Copies::META_SKIP, 'animated' );
			return true;
		}
		$files = array();
		foreach ( (array) ( $manifest['files'] ?? array() ) as $key => $field ) {
			if ( ! is_string( $field ) || ! isset( $uploads[ $field ] ) ) {
				// PHP drops files past max_file_uploads (or a failed part) without an error: nothing is
				// recorded as done unless it arrived.
				return new \WP_Error( 'cvs_upload', __( 'Not every file of this batch arrived; the server may limit how many files one request can carry.', 'converter-studio' ), array( 'status' => 400 ) );
			}
			$files[ wp_basename( (string) $key ) ] = $uploads[ $field ];
		}
		$skipped = array();
		foreach ( (array) ( $manifest['skipped'] ?? array() ) as $key => $reason ) {
			$skipped[ wp_basename( (string) $key ) ] = (string) $reason;
		}
		$mime = isset( $manifest['format'] ) ? (string) $manifest['format'] : '';
		return Copies::save( $id, $mime, $files, $skipped );
	}

	/**
	 * Stores the result of a compress task: the smaller files, plus the files the engine left alone.
	 *
	 * @param int                   $id       Attachment ID.
	 * @param array<string, mixed>  $manifest Decoded manifest: files (key => field), skipped (key => reason).
	 * @param array<string, string> $uploads  Form field => uploaded temporary file.
	 * @return true|\WP_Error
	 */
	public static function complete_compress( $id, $manifest, $uploads ) {
		$files = array();
		foreach ( (array) ( $manifest['files'] ?? array() ) as $key => $field ) {
			if ( ! is_string( $field ) || ! isset( $uploads[ $field ] ) ) {
				return new \WP_Error( 'cvs_upload', __( 'Not every file of this batch arrived; the server may limit how many files one request can carry.', 'converter-studio' ), array( 'status' => 400 ) );
			}
			$files[ wp_basename( (string) $key ) ] = $uploads[ $field ];
		}
		$skipped = array();
		foreach ( (array) ( $manifest['skipped'] ?? array() ) as $key => $reason ) {
			$skipped[ wp_basename( (string) $key ) ] = (string) $reason;
		}
		return Compress::save( $id, $files, $skipped );
	}

	/**
	 * Stores the JPEG a browser made from a HEIC photo. The attachment keeps its ID and the JPEG becomes
	 * its file. The HEIC stays as the "original image", as WordPress does when the server converts HEIC,
	 * but only on servers whose image editor reads HEIC: WordPress regenerates sub-sizes from the original
	 * image, which would fail elsewhere. There it is kept in the plugin's own meta instead.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $tmp      The JPEG.
	 * @param bool   $scaled   Whether it was scaled down to the big-image threshold.
	 * @param bool   $uploaded Whether it came with the request (from a browser or the desktop app); false for
	 *                         a file the server engine made itself.
	 * @return true|\WP_Error
	 */
	public static function complete_heic( $id, $tmp, $scaled, $uploaded = true ) {
		if ( ! Media::is_heic( $id ) ) {
			return true;
		}
		if ( ! self::received( $tmp, $uploaded ) || 'image/jpeg' !== wp_get_image_mime( $tmp ) ) {
			return new \WP_Error( 'cvs_file', __( 'The uploaded file is not a JPEG image.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		$heic = get_attached_file( $id );
		$size = wp_getimagesize( $tmp );
		if ( ! $heic || ! $size ) {
			return new \WP_Error( 'cvs_file', __( 'The uploaded file is not a JPEG image.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		$dir  = dirname( $heic );
		$name = wp_unique_filename( $dir, pathinfo( $heic, PATHINFO_FILENAME ) . ( $scaled ? '-scaled' : '' ) . '.jpg' );
		$jpeg = $dir . '/' . $name;
		if ( ! Copies::move_upload( $tmp, $jpeg, $uploaded ) ) {
			return new \WP_Error( 'cvs_write', __( 'The JPEG could not be saved in the uploads folder.', 'converter-studio' ), array( 'status' => 500 ) );
		}

		wp_update_post(
			array(
				'ID'             => $id,
				'post_mime_type' => 'image/jpeg',
			)
		);
		update_attached_file( $id, $jpeg );
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			// Not loaded in REST requests.
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$meta = wp_generate_attachment_metadata( $id, $jpeg );
		if ( ! is_array( $meta ) ) {
			$meta = array();
		}
		if ( empty( $meta['original_image'] ) && wp_image_editor_supports( array( 'mime_type' => 'image/heic' ) ) ) {
			$meta['original_image'] = wp_basename( $heic );
		} else {
			update_post_meta( $id, self::META_HEIC, wp_basename( $heic ) );
		}
		wp_update_attachment_metadata( $id, $meta );
		if ( Settings::get( 'auto_modern' ) ) {
			Queue::add( $id, 'modern' );
		}
		return true;
	}

	/**
	 * Stores a smaller version of an oversized original the way WordPress stores its own "-scaled" images:
	 * as a new file next to the original (photo.jpg gets photo-scaled.jpg), which becomes the attachment's
	 * file, while the untouched original is kept as its `original_image` (WordPress regenerates sub-sizes
	 * from it, shows it as the original in the media details and deletes it with the attachment). The
	 * original file is never written to. Posts that link to the original's address get the smaller file
	 * from Delivery.
	 *
	 * Attachments that share the file (another language's, WPML and Polylang) and that the user may edit
	 * point at the new file too.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $tmp      The smaller image ('' when $animated).
	 * @param bool   $animated The engine found the original animated: it is left as it is.
	 * @param bool   $uploaded Whether it came with the request; false for the server engine's own file.
	 * @return true|\WP_Error
	 */
	public static function complete_resize( $id, $tmp, $animated = false, $uploaded = true ) {
		$file = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		if ( ! $file || ! is_file( $file ) || ! is_array( $meta ) || get_post_meta( $id, self::META_RESIZED, true ) || ! Media::file_is_oversized( $id, $meta ) ) {
			return true;
		}
		if ( $animated ) {
			// Shrinking would keep only the first frame.
			update_post_meta(
				$id,
				self::META_RESIZED,
				array(
					'skipped' => 'animated',
					'time'    => time(),
				)
			);
			return true;
		}
		$mime = Media::file_mime( $id );
		$size = self::received( $tmp, $uploaded ) ? wp_getimagesize( $tmp ) : false;
		if ( ! $size || wp_get_image_mime( $tmp ) !== $mime ) {
			return new \WP_Error( 'cvs_file', __( 'The uploaded file is not the same kind of image.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		$threshold = Media::threshold( $id, $meta );
		if ( $size[0] > $threshold || $size[1] > $threshold ) {
			return new \WP_Error( 'cvs_file', __( 'The uploaded image is still too large.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		$bytes = (int) filesize( $tmp );
		if ( $bytes >= (int) filesize( $file ) ) {
			// Smaller in pixels but not in bytes: nothing to gain, the original stays.
			update_post_meta(
				$id,
				self::META_RESIZED,
				array(
					'skipped' => 'larger',
					'time'    => time(),
				)
			);
			return true;
		}
		$from = Media::relative( $file );
		if ( '' === $from ) {
			return new \WP_Error( 'cvs_write', __( 'The image is not in the uploads folder.', 'converter-studio' ), array( 'status' => 500 ) );
		}
		// Worked out before the attachment points elsewhere: the attachments that share its file now.
		$group  = self::group( $id );
		$scaled = self::scaled_path( $file );
		if ( '' === $scaled || ! Copies::move_upload( $tmp, $scaled, $uploaded ) ) {
			return new \WP_Error( 'cvs_write', __( 'The resized image could not be saved.', 'converter-studio' ), array( 'status' => 500 ) );
		}
		foreach ( $group as $member ) {
			self::point_at_scaled( $member, $scaled, $from, (int) $size[0], (int) $size[1] );
		}
		return true;
	}

	/**
	 * The new file for a shrunk image, named as WordPress names its own: photo.jpg → photo-scaled.jpg (then
	 * photo-scaled-2.jpg… when that name is taken; wp_unique_filename() would number every "-scaled" name).
	 *
	 * @param string $file The original.
	 * @return string '' when every name up to -scaled-999 is taken.
	 */
	public static function scaled_path( $file ) {
		$info   = pathinfo( wp_normalize_path( $file ) );
		$base   = preg_match( '/-scaled$/', $info['filename'] ) ? $info['filename'] : $info['filename'] . '-scaled';
		$path   = $info['dirname'] . '/' . $base . '.' . $info['extension'];
		$number = 1;
		while ( file_exists( $path ) && $number < 1000 ) {
			++$number;
			$path = $info['dirname'] . '/' . $base . '-' . $number . '.' . $info['extension'];
		}
		return file_exists( $path ) ? '' : $path;
	}

	/**
	 * The attachment and the others that share its file and that the user may edit.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	private static function group( $id ) {
		$group = array( (int) $id );
		foreach ( Media::shared_with( $id ) as $sibling ) {
			if ( current_user_can( 'edit_post', $sibling ) && ! get_post_meta( $sibling, self::META_RESIZED, true ) ) {
				$group[] = $sibling;
			}
		}
		return $group;
	}

	/**
	 * Points an attachment at its shrunk file (WordPress' own functions; the sub-sizes stay, they were made
	 * from the original) and records how to go back.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $scaled The new file.
	 * @param string $from   The file it was made from, inside uploads.
	 * @param int    $width  The new file's width.
	 * @param int    $height Its height.
	 */
	public static function point_at_scaled( $id, $scaled, $from, $width, $height ) {
		$meta = wp_get_attachment_metadata( $id );
		if ( ! is_array( $meta ) ) {
			return;
		}
		$path   = Media::uploads()['basedir'] . '/' . $from;
		$record = array(
			'file'     => Media::relative( $scaled ),
			'from'     => $from,
			'width'    => isset( $meta['width'] ) ? (int) $meta['width'] : 0,
			'height'   => isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			'filesize' => is_file( $path ) ? (int) filesize( $path ) : 0,
			// WordPress' own original (a photo it rotated, a HEIC) stays the original; the file shrunk here is
			// then this plugin's to keep and delete.
			'original' => empty( $meta['original_image'] ),
			'time'     => time(),
		);
		update_attached_file( $id, $scaled );
		$meta['file']     = $record['file'];
		$meta['width']    = $width;
		$meta['height']   = $height;
		$meta['filesize'] = (int) filesize( $scaled );
		if ( $record['original'] ) {
			$meta['original_image'] = wp_basename( $from );
		}
		update_post_meta( $id, self::META_RESIZED, $record );
		// Copies of the old full size stop being served and the image is queued again (Copies::on_metadata).
		wp_update_attachment_metadata( $id, $meta );
	}

	/**
	 * Whether a result file is one the request brought (an upload) or, for the server engine, a file in this
	 * site's temporary folder (Server::temp_dir()) that this request made.
	 *
	 * @param string $tmp      File.
	 * @param bool   $uploaded Whether it should be an upload.
	 * @return bool
	 */
	public static function received( $tmp, $uploaded ) {
		if ( $uploaded ) {
			return is_uploaded_file( $tmp );
		}
		return is_file( $tmp ) && 0 === strpos( wp_normalize_path( $tmp ), Server::temp_dir() . '/' ) && false === strpos( wp_normalize_path( $tmp ), '/../' );
	}

	/**
	 * Makes a shrunk image's original its file again: the attachment points back at it, and the smaller file
	 * is deleted once no attachment uses it. The original was never changed, so nothing is written to it.
	 *
	 * @param int $id Attachment ID.
	 * @return true|\WP_Error
	 */
	public static function restore_resize( $id ) {
		$record = get_post_meta( $id, self::META_RESIZED, true );
		if ( ! is_array( $record ) || empty( $record['file'] ) || empty( $record['from'] ) || ! self::safe_path( $record['file'] ) || ! self::safe_path( $record['from'] ) ) {
			return new \WP_Error( 'cvs_backup', __( 'This image has no original to put back.', 'converter-studio' ), array( 'status' => 404 ) );
		}
		$basedir = Media::uploads()['basedir'];
		if ( Media::relative( (string) get_attached_file( $id ) ) !== $record['file'] ) {
			return new \WP_Error( 'cvs_changed', __( 'This image was edited after it was shrunk, so its original cannot be put back here.', 'converter-studio' ), array( 'status' => 409 ) );
		}
		if ( ! is_file( $basedir . '/' . $record['from'] ) ) {
			return new \WP_Error( 'cvs_backup', __( 'The original file was not found.', 'converter-studio' ), array( 'status' => 404 ) );
		}
		$group = array( (int) $id );
		foreach ( Media::shared_with( $id ) as $sibling ) {
			$theirs = get_post_meta( $sibling, self::META_RESIZED, true );
			if ( current_user_can( 'edit_post', $sibling ) && is_array( $theirs ) && isset( $theirs['file'] ) && $theirs['file'] === $record['file'] ) {
				$group[] = $sibling;
			}
		}
		foreach ( $group as $member ) {
			$theirs = get_post_meta( $member, self::META_RESIZED, true );
			$meta   = wp_get_attachment_metadata( $member );
			update_attached_file( $member, $basedir . '/' . $record['from'] );
			delete_post_meta( $member, self::META_RESIZED );
			if ( ! is_array( $meta ) ) {
				continue;
			}
			$meta['file']     = $record['from'];
			$meta['width']    = (int) $theirs['width'];
			$meta['height']   = (int) $theirs['height'];
			$meta['filesize'] = (int) $theirs['filesize'];
			if ( ! empty( $theirs['original'] ) && isset( $meta['original_image'] ) && wp_basename( $record['from'] ) === $meta['original_image'] ) {
				unset( $meta['original_image'] );
			}
			wp_update_attachment_metadata( $member, $meta );
		}
		if ( ! self::in_use( $record['file'] ) ) {
			$scaled = $basedir . '/' . $record['file'];
			wp_delete_file_from_directory( $scaled, dirname( $scaled ) );
			foreach ( $group as $member ) {
				Compress::forget( $member, array( wp_basename( $scaled ) ) );
			}
		}
		return true;
	}

	/**
	 * Whether a stored path inside uploads (a shrunk image's record) is one: relative, with no ".." part.
	 *
	 * @param mixed $relative Path inside uploads.
	 * @return bool
	 */
	private static function safe_path( $relative ) {
		$relative = wp_normalize_path( (string) $relative );
		return '' !== $relative && '/' !== $relative[0] && false === strpos( $relative, ':' ) && ! in_array( '..', explode( '/', $relative ), true );
	}

	/**
	 * Whether an attachment's file is this one (a path inside uploads).
	 *
	 * @param string $relative Path inside uploads.
	 * @return bool
	 */
	public static function in_use( $relative ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One indexed lookup before deleting a file.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative ) );
	}

	/**
	 * Files WordPress does not know go with their attachment (unless another attachment shares them): the
	 * file a shrunk image was made from when it is not the `original_image`, and the HEIC kept beside a JPEG.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function on_delete( $id ) {
		$uploads = Media::uploads();
		$shared  = (bool) Media::shared_with( $id );
		$resized = get_post_meta( $id, self::META_RESIZED, true );
		if ( is_array( $resized ) && ! empty( $resized['from'] ) && self::safe_path( $resized['from'] ) && empty( $resized['original'] ) && ! $shared && ! self::in_use( (string) $resized['from'] ) ) {
			$from = $uploads['basedir'] . '/' . $resized['from'];
			wp_delete_file_from_directory( $from, dirname( $from ) );
		}
		$heic = get_post_meta( $id, self::META_HEIC, true );
		$file = get_attached_file( $id, true );
		if ( is_string( $heic ) && '' !== $heic && $file && ! $shared ) {
			$dir = dirname( wp_normalize_path( $file ) );
			wp_delete_file_from_directory( $dir . '/' . wp_basename( $heic ), $dir );
		}
	}
}
