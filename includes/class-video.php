<?php
/**
 * Videos: poster images. The poster is a JPEG attachment set as the video's featured image, which the
 * video block also uses as its poster.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Video posters.
 */
class Video {

	// On a file made from another attachment (a PDF of a document, or an add-on's result): the attachment it
	// came from.
	const META_SOURCE = '_converter_studio_source';

	/**
	 * Stores the request's poster JPEG (a browser's or the desktop app's "poster" upload) as the video's
	 * featured image, which the video block also uses as its poster.
	 *
	 * @param int    $video_id Video attachment ID.
	 * @param string $upload   The request's poster upload (its temporary file, from
	 *                         WP_REST_Request::get_file_params()), '' when none was sent.
	 * @return int|\WP_Error Poster attachment ID.
	 */
	public static function attach_poster( $video_id, $upload = '' ) {
		$video = get_post( $video_id );
		// Only a video gets a poster (the uploader sends posters without a queued task).
		if ( ! $video || 'attachment' !== $video->post_type || 0 !== strpos( (string) $video->post_mime_type, 'video/' ) ) {
			return new \WP_Error( 'cvs_not_video', __( 'Only a video gets a poster image.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		$current = (int) get_post_thumbnail_id( $video_id );
		if ( $current ) {
			// It has one already; its ID only for a user who may edit it.
			return current_user_can( 'edit_post', $current ) ? $current : 0;
		}
		$post = array(
			/* translators: %s: video title. */
			'post_title' => sprintf( __( '%s (poster)', 'converter-studio' ), $video->post_title ),
		);
		if ( '' === $upload || ! is_uploaded_file( $upload ) ) {
			return new \WP_Error( 'cvs_no_poster', __( 'No poster image was sent.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		if ( 'image/jpeg' !== wp_get_image_mime( $upload ) ) {
			return new \WP_Error( 'cvs_file', __( 'The poster is not a JPEG image.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		$poster = self::upload( 'poster', Media::parent_for( $video ), $post, array( 'jpg|jpeg|jpe' => 'image/jpeg' ) );
		if ( is_wp_error( $poster ) ) {
			return $poster;
		}
		Queue::settled( (int) $poster );
		set_post_thumbnail( $video_id, $poster );
		return (int) $poster;
	}

	/**
	 * Adds a file of the request ($_FILES[ $field ]: the browser's or the desktop app's result) to the Media
	 * Library, through WordPress' own upload checks.
	 *
	 * @param string                $field       The upload field.
	 * @param int                   $post_parent Post the new attachment belongs to.
	 * @param array<string, mixed>  $post        Attachment fields.
	 * @param array<string, string> $mimes       The file types it may be.
	 * @return int|\WP_Error
	 */
	private static function upload( $field, $post_parent, $post, $mimes ) {
		// media_handle_upload() (media.php) calls wp_handle_upload() (file.php) and
		// wp_generate_attachment_metadata() (image.php). REST requests have loaded none of them; each file is
		// loaded only when its function is missing.
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( ! function_exists( 'media_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		return media_handle_upload(
			$field,
			$post_parent,
			$post,
			array(
				'test_form' => false,
				'mimes'     => $mimes,
			)
		);
	}
}
