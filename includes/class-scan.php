<?php
/**
 * The media health scan. It reads only the database and attachment metadata (plus the file size of a GIF
 * when WordPress did not record one), in batches, and makes no requests.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds attachments that cause trouble on the web.
 */
class Scan {

	/**
	 * Findings, and the task that fixes each ('' when this plugin has no fix; a finding may name its own
	 * task, see findings()).
	 *
	 * @var array<string, string>
	 */
	const FIXES = array(
		'heic'      => 'heic',   // HEIC/HEIF photos: browsers other than Safari cannot show them.
		'video'     => '',       // MOV or HEVC videos: Chrome and Firefox often cannot play them (listed only).
		'oversized' => 'resize', // Images above the big-image threshold.
		'gif'       => 'modern', // Big GIFs (still ones get copies; animated ones are only listed).
		'copies'    => 'modern', // Images without AVIF/WebP copies.
		'compress'  => 'compress', // JPEG and PNG originals not compressed yet (when compression is on).
		'poster'    => 'poster', // Videos without a poster image.
		'office'    => 'office', // Office documents without a PDF version (the desktop app makes it).
		'resized'   => '',       // Images this plugin shrank: the original, kept, can be their file again.
	);

	/**
	 * One batch of attachments after an ID, with what is wrong with each. Only attachments the current user
	 * may edit are listed (an author sees their own uploads); the others are passed over.
	 *
	 * @param int $after Last ID of the previous batch.
	 * @param int $limit Batch size.
	 * @return array{items: array<int, array<string, mixed>>, next: int, scanned: int}
	 */
	public static function batch( $after, $limit ) {
		$rows  = self::attachments( $after, $limit );
		$items = array();
		$next  = 0;
		foreach ( $rows as $row ) {
			$next = (int) $row->ID;
			if ( ! current_user_can( 'edit_post', (int) $row->ID ) ) {
				continue;
			}
			foreach ( self::findings( (int) $row->ID, (string) $row->post_mime_type ) as $finding ) {
				$items[] = self::item( (int) $row->ID, $finding );
			}
		}
		return array(
			'items'   => $items,
			'next'    => count( $rows ) === $limit ? $next : 0,
			'scanned' => count( $rows ),
		);
	}

	/**
	 * Attachment IDs after a given one that a task would fix, for "Fix all" (callers check who may queue
	 * them: the REST route checks edit_post for each; a WP-CLI command has the server's own rights).
	 *
	 * @param string $task  Task.
	 * @param int    $after Last ID of the previous batch.
	 * @param int    $limit Batch size.
	 * @return array{ids: int[], next: int}
	 */
	public static function needing( $task, $after, $limit ) {
		$rows = self::attachments( $after, $limit );
		$ids  = array();
		$next = 0;
		foreach ( $rows as $row ) {
			$next = (int) $row->ID;
			foreach ( self::findings( (int) $row->ID, (string) $row->post_mime_type ) as $finding ) {
				if ( self::fix_of( $finding ) === $task && empty( $finding['animated'] ) ) {
					$ids[] = (int) $row->ID;
					break;
				}
			}
		}
		return array(
			'ids'  => $ids,
			'next' => count( $rows ) === $limit ? $next : 0,
		);
	}

	/**
	 * Attachments after an ID, with their caches primed (two queries for the whole batch).
	 *
	 * @param int $after ID.
	 * @param int $limit How many.
	 * @return array<int, object>
	 */
	private static function attachments( $after, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keyset pagination over the library; WP_Query has no "ID greater than".
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_mime_type FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID ASC LIMIT %d", $after, $limit ) );
		$ids  = wp_list_pluck( $rows, 'ID' );
		if ( $ids ) {
			_prime_post_caches( array_map( 'intval', $ids ), false, true );
		}
		return $rows;
	}

	/**
	 * The task that fixes a finding: its own, or the one of its type ('' when none).
	 *
	 * @param array<string, mixed> $finding Finding.
	 * @return string
	 */
	private static function fix_of( $finding ) {
		if ( isset( $finding['task'] ) && is_string( $finding['task'] ) ) {
			return $finding['task'];
		}
		$type = isset( $finding['type'] ) ? (string) $finding['type'] : '';
		return isset( self::FIXES[ $type ] ) ? self::FIXES[ $type ] : '';
	}

	/**
	 * What is wrong with one attachment: this plugin's findings, and what add-ons change or add.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $mime Its MIME type.
	 * @return array<int, array<string, mixed>>
	 */
	public static function findings( $id, $mime ) {
		$meta = wp_get_attachment_metadata( $id );
		$meta = is_array( $meta ) ? $meta : array();
		$out  = self::own_findings( $id, $mime, $meta );
		/**
		 * The findings of one attachment, for an add-on to change, drop or add to. A finding is an array
		 * with type (the scan's section), detail (a short line) and optionally task (the task type that
		 * fixes it, instead of the one of its type) and animated; other keys are passed to the page as they
		 * are. The scan lists only attachments the current user may edit; an add-on that names other
		 * attachments checks them itself.
		 *
		 * @param array<int, array<string, mixed>> $findings Findings.
		 * @param int                              $id       Attachment ID.
		 * @param array<string, mixed>             $meta     The attachment's metadata.
		 */
		$filtered = apply_filters( 'converter_studio_scan_findings', $out, $id, $meta );
		if ( ! is_array( $filtered ) ) {
			return $out;
		}
		return array_values(
			array_filter(
				$filtered,
				static function ( $finding ) {
					return is_array( $finding ) && isset( $finding['type'], $finding['detail'] ) && is_string( $finding['type'] );
				}
			)
		);
	}

	/**
	 * This plugin's findings for one attachment.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param string               $mime Its MIME type.
	 * @param array<string, mixed> $meta Its metadata.
	 * @return array<int, array<string, mixed>>
	 */
	private static function own_findings( $id, $mime, $meta ) {
		$out = array();

		if ( Media::is_heic( $id ) ) {
			$out[] = array(
				'type'   => 'heic',
				'detail' => size_format( Media::filesize( $id, $meta ) ),
			);
			return $out;
		}

		$office = Media::office_extension( $id );
		if ( '' !== $office ) {
			if ( ! Office::pdf_of( $id ) ) {
				$out[] = array(
					'type'   => 'office',
					'detail' => strtoupper( $office ) . ' · ' . size_format( Media::filesize( $id, $meta ) ),
				);
			}
			return $out;
		}

		if ( 0 === strpos( $mime, 'video/' ) ) {
			$codec = Media::video_codec( $meta );
			$hevc  = Media::is_hevc_codec( $codec );
			if ( Media::needs_mp4( $id ) ) {
				// Listed for what it is: a format Chrome and Firefox often cannot play.
				$out[] = array(
					'type'   => 'video',
					'detail' => trim( strtoupper( (string) wp_check_filetype( (string) get_attached_file( $id ) )['ext'] ) . ' · ' . ( $hevc ? 'HEVC' : ( $codec ? $codec : __( 'codec unknown', 'converter-studio' ) ) ) . ' · ' . size_format( Media::filesize( $id, $meta ) ), ' ·' ),
					'hevc'   => $hevc,
				);
			}
			if ( ! get_post_thumbnail_id( $id ) ) {
				$out[] = array(
					'type'   => 'poster',
					'detail' => size_format( Media::filesize( $id, $meta ) ),
					'hevc'   => $hevc,
				);
			}
			return $out;
		}

		// The file's own type: a HEIC that WordPress converted keeps image/heic as its post MIME type.
		$mime = Media::file_mime( $id );
		if ( ! in_array( $mime, Media::COPY_SOURCES, true ) ) {
			return $out;
		}
		$dimensions = ! empty( $meta['width'] ) ? sprintf( '%d × %d', (int) $meta['width'], (int) $meta['height'] ) : '';

		$resized = get_post_meta( $id, Jobs::META_RESIZED, true );
		// The original is kept, so it can be the image's file again.
		if ( is_array( $resized ) && ! empty( $resized['file'] ) && ! empty( $resized['from'] ) ) {
			$out[] = array(
				'type'   => 'resized',
				/* translators: 1: width, 2: height, 3: file size. */
				'detail' => sprintf( __( 'Was %1$d × %2$d, %3$s', 'converter-studio' ), (int) $resized['width'], (int) $resized['height'], size_format( (int) $resized['filesize'] ) ),
			);
		}
		if ( Media::is_oversized( $id, $meta ) && ! $resized ) {
			$out[] = array(
				'type'   => 'oversized',
				'detail' => $dimensions . ' · ' . size_format( Media::filesize( $id, $meta ) ),
			);
		}
		$animated = 'animated' === get_post_meta( $id, Copies::META_SKIP, true );
		if ( 'image/gif' === $mime && Media::filesize( $id, $meta ) > Media::BIG_GIF_BYTES ) {
			$out[] = array(
				'type'     => 'gif',
				'detail'   => $dimensions . ' · ' . size_format( Media::filesize( $id, $meta ) ),
				'animated' => $animated,
			);
		}
		$record = Copies::get( $id );
		if ( ! $animated && Media::can_have_copies( $id ) && ( ! $record['complete'] || Settings::copy_mime() !== $record['mime'] ) ) {
			$out[] = array(
				'type'   => 'copies',
				'detail' => $dimensions,
			);
		}
		if ( Compress::needed( $id, $meta ) ) {
			$out[] = array(
				'type'   => 'compress',
				'detail' => trim( $dimensions . ' · ' . size_format( Media::filesize( $id, $meta ) ), ' ·' ),
			);
		}
		return $out;
	}

	/**
	 * A finding as the admin page lists it.
	 *
	 * @param int                  $id      Attachment ID.
	 * @param array<string, mixed> $finding Finding.
	 * @return array<string, mixed>
	 */
	private static function item( $id, $finding ) {
		$task     = self::fix_of( $finding );
		$failures = Queue::failures( $id );
		$item     = array(
			'id'       => $id,
			'type'     => (string) $finding['type'],
			'task'     => $task,
			'title'    => get_the_title( $id ),
			'detail'   => (string) $finding['detail'],
			'animated' => ! empty( $finding['animated'] ),
			'hevc'     => ! empty( $finding['hevc'] ),
			'thumb'    => Media::is_heic( $id ) ? (string) wp_mime_type_icon( $id ) : Media::thumb( $id ),
			'edit'     => (string) get_edit_post_link( $id, 'raw' ),
			'queued'   => '' !== $task && in_array( $task, Queue::tasks_of( $id ), true ),
			'failed'   => '' !== $task && isset( $failures[ $task ] ) ? $failures[ $task ]['code'] : '',
			// The server gave up on it within one request (a long file): the browser or the desktop app.
			'tooLong'  => '' !== $task && in_array( $task, (array) get_post_meta( $id, Queue::META_SERVER_SKIP, true ), true ),
		);
		// What an add-on put in its findings goes to the page as it is.
		return $item + $finding;
	}
}
