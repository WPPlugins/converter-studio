<?php
/**
 * Office documents → PDF. The PDF is a new attachment next to the document, linked both ways through meta;
 * the document is never deleted. Only the desktop app does this task (with LibreOffice); browsers and the
 * web server cannot.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PDF versions of Office documents.
 */
class Office {

	// On the document: the PDF attachment made from it. On the PDF: Video::META_SOURCE, the document.
	const META_PDF = '_converter_studio_pdf';

	/**
	 * The PDF made from a document, 0 if none (or it was deleted).
	 *
	 * @param int $id Document attachment ID.
	 * @return int
	 */
	public static function pdf_of( $id ) {
		$pdf = (int) get_post_meta( $id, self::META_PDF, true );
		return $pdf && get_post( $pdf ) ? $pdf : 0;
	}

	/**
	 * Whether the attachment is an Office document without a PDF version.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function needs_pdf( $id ) {
		return '' !== Media::office_extension( $id ) && ! self::pdf_of( $id );
	}

	/**
	 * Stores the PDF the desktop app made from a document ($_FILES['pdf']) as a new attachment. WordPress'
	 * upload handling checks it: really a PDF, within the upload limit.
	 *
	 * @param int $id Document attachment ID.
	 * @return array{pdf: int}|\WP_Error
	 */
	public static function complete( $id ) {
		$existing = self::pdf_of( $id );
		if ( $existing ) {
			// Its ID only for a user who may edit it.
			return array( 'pdf' => current_user_can( 'edit_post', $existing ) ? $existing : 0 );
		}
		$document = get_post( $id );
		if ( ! $document ) {
			return new \WP_Error( 'cvs_gone', __( 'The document was deleted.', 'converter-studio' ), array( 'status' => 404 ) );
		}
		// Named after the document's file: report.docx → report.pdf (report-1.pdf when that is taken).
		$name = sanitize_file_name( pathinfo( (string) get_attached_file( $id, true ), PATHINFO_FILENAME ) . '.pdf' );
		$post = array(
			'post_title'   => $document->post_title,
			'post_excerpt' => $document->post_excerpt,
		);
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
		$pdf = media_handle_upload(
			'pdf',
			Media::parent_for( $document ),
			$post,
			array(
				'test_form'                => false,
				'mimes'                    => array( 'pdf' => 'application/pdf' ),
				'unique_filename_callback' => static function ( $dir ) use ( $name ) {
					return wp_unique_filename( $dir, $name );
				},
			)
		);
		if ( is_wp_error( $pdf ) ) {
			return $pdf;
		}
		update_post_meta( $id, self::META_PDF, $pdf );
		update_post_meta( $pdf, Video::META_SOURCE, $id );
		return array( 'pdf' => (int) $pdf );
	}
}
