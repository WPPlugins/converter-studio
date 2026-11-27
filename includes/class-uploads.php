<?php
/**
 * New uploads: queue the browser tasks they need. Uploads that went through the plugin's uploader hook
 * (admin.js) were already converted before they reached the server; everything else is queued here,
 * whatever sent it (media library, block editor, REST, mobile apps).
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Attachment lifecycle hooks.
 */
class Uploads {

	/**
	 * Seconds a new task waits, so WordPress (or the block editor's own uploads) can finish the sub-sizes.
	 */
	const SETTLE = 10;

	/**
	 * A video uploaded from an admin page gets its poster straight from that page; the queue only makes
	 * one when that has not happened after this many seconds.
	 */
	const POSTER_GRACE = 120;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate' ), 20, 2 );
		add_action( 'delete_attachment', array( Jobs::class, 'on_delete' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * Queues what a new (or regenerated) attachment needs, as the settings allow.
	 *
	 * @param mixed $meta Metadata being generated.
	 * @param int   $id   Attachment ID.
	 * @return mixed
	 */
	public static function on_generate( $meta, $id ) {
		$id       = (int) $id;
		$settings = Settings::all();
		$mime     = (string) get_post_mime_type( $id );
		$meta_arr = is_array( $meta ) ? $meta : array();

		if ( Media::is_heic( $id ) ) {
			if ( $settings['auto_heic'] ) {
				Queue::add( $id, 'heic', self::SETTLE );
			}
			return $meta;
		}
		if ( 0 === strpos( $mime, 'video/' ) ) {
			// Every video, in any format (the metadata, not saved yet, tells whether it is HEVC).
			if ( $settings['auto_poster'] && ! get_post_thumbnail_id( $id ) ) {
				Queue::add( $id, 'poster', self::POSTER_GRACE, $meta_arr );
			}
			return $meta;
		}
		if ( in_array( Media::file_mime( $id ), Media::COPY_SOURCES, true ) ) {
			if ( $settings['resize'] && Media::is_oversized( $id, $meta_arr ) ) {
				Queue::add( $id, 'resize', self::SETTLE );
			}
			if ( $settings['auto_modern'] && Media::can_have_copies( $id ) ) {
				Queue::add( $id, 'modern', self::SETTLE );
			}
			if ( $settings['compress'] && Compress::applies( $id ) && ! Compress::get( $id )['restored'] ) {
				Queue::add( $id, 'compress', self::SETTLE );
			}
		}
		return $meta;
	}

	/**
	 * Forgets the link between a document and its PDF when either is deleted. (An add-on that links its own
	 * results through Video::META_SOURCE forgets its side of the link itself.)
	 *
	 * @param int $id Attachment ID.
	 */
	public static function on_delete( $id ) {
		$source = (int) get_post_meta( $id, Video::META_SOURCE, true );
		if ( $source ) {
			delete_post_meta( $source, Office::META_PDF, $id );
		}
		$made = (int) get_post_meta( $id, Office::META_PDF, true );
		if ( $made ) {
			delete_post_meta( $made, Video::META_SOURCE );
		}
	}
}
