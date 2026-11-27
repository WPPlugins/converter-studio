<?php
/**
 * What visitors get for an image of the Media Library, in post content (wp_content_img_tag: posts, widgets,
 * block templates) and wherever wp_get_attachment_image() makes the markup (featured images, galleries,
 * themes, page builders):
 *
 * - An image this plugin shrank (Jobs::complete_resize) is served from its smaller file also where a post
 *   still has the original's address: the <img> gets the attachment's current file, and WordPress' srcset.
 * - An image with AVIF or WebP copies is wrapped in
 *   <picture style="display:contents"><source type="image/avif" srcset="…" sizes="…"><img …></picture>.
 *   The <img> stays as WordPress made it, so browsers without AVIF support get it.
 * - The <img> takes the compressed versions of its files (Compress) in src and srcset, where they exist.
 *
 * The markup is the same for every visitor (no Accept-header negotiation), so page caches keep working. Only
 * addresses on the uploads folder's host are changed: a CDN that resizes images on the fly has no such
 * files. The originals stay at their own addresses.
 *
 * One image is not wrapped in <picture>: the main image of a WooCommerce variable product's gallery.
 * WooCommerce's variation script changes only that <img> when a variation is picked, and a <source> in front
 * of it would keep showing the parent product's image (filter converter_studio_wrap_image; Converter Studio
 * for WooCommerce turns it back on, as it keeps the <source> in step).
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The image filters.
 */
class Delivery {

	/**
	 * Attribute on the inner <img> that marks it as wrapped, so a second pass over the same markup
	 * (block themes filter the template after the post content) leaves it alone.
	 */
	const MARKER = 'data-converter-studio-picture';

	/**
	 * Registers the filters.
	 */
	public static function init() {
		add_filter( 'wp_content_img_tag', array( __CLASS__, 'filter_content_image' ), 20, 3 );
		add_filter( 'wp_get_attachment_image', array( __CLASS__, 'filter_attachment_image' ), 20, 3 );
	}

	/**
	 * Images in post content, widgets and block templates.
	 *
	 * @param string $image         The <img> tag.
	 * @param string $context       Where it is.
	 * @param int    $attachment_id The attachment, 0 when unknown.
	 * @return string
	 */
	public static function filter_content_image( $image, $context, $attachment_id ) {
		if ( ! $attachment_id || ! is_string( $image ) || ! self::is_frontend() ) {
			return $image;
		}
		return self::render( $image, (int) $attachment_id, is_string( $context ) && '' !== $context ? $context : 'the_content' );
	}

	/**
	 * Images from wp_get_attachment_image(): featured images, galleries, themes and page builders.
	 *
	 * @param string $html          The <img> tag.
	 * @param int    $attachment_id The attachment.
	 * @param mixed  $size          Requested size.
	 * @return string
	 */
	public static function filter_attachment_image( $html, $attachment_id, $size ) {
		unset( $size );
		if ( ! is_string( $html ) || '' === $html || ! $attachment_id || ! self::is_frontend() ) {
			return (string) $html;
		}
		return self::render( $html, (int) $attachment_id );
	}

	/**
	 * One <img> of an attachment as visitors get it: the shrunk file where a post has the original's
	 * address (post content only: wp_get_attachment_image() already uses the current file), the <picture>
	 * with the copies, and the compressed versions.
	 *
	 * @since 1.0.2
	 *
	 * @param string $html          Markup holding one <img>.
	 * @param int    $attachment_id The attachment.
	 * @param string $context       The content filter's context ('' outside post content).
	 * @return string
	 */
	public static function render( $html, $attachment_id, $context = '' ) {
		if ( '' !== $context ) {
			$html = self::current_file( $html, $attachment_id, $context );
		}
		if ( Settings::get( 'serve' ) && self::wraps( $html, $attachment_id ) ) {
			$html = self::wrap( $html, $attachment_id );
		}
		return self::compressed( $html, $attachment_id );
	}

	/**
	 * Whether an image is served in <picture>: every image but the main image of a WooCommerce variable
	 * product's gallery (WooCommerce's gallery markup: an <img> with the wp-post-image class and
	 * data-large_image, while the page's product is variable).
	 *
	 * @param string $html          Markup holding one <img>.
	 * @param int    $attachment_id The attachment.
	 * @return bool
	 */
	public static function wraps( $html, $attachment_id ) {
		$wrap = ! self::is_variation_main_image( $html );
		/**
		 * Filters whether an image is served in <picture> with its copies.
		 *
		 * @since 1.0.1
		 *
		 * @param bool   $wrap          Whether to wrap it. False for the main image of a WooCommerce variable
		 *                              product's gallery, which WooCommerce's variation script swaps: a plugin
		 *                              that keeps the <source> in step (Converter Studio for WooCommerce) may
		 *                              turn it back on.
		 * @param int    $attachment_id The image.
		 * @param string $html          Its <img> markup.
		 */
		return (bool) apply_filters( 'converter_studio_wrap_image', $wrap, (int) $attachment_id, (string) $html );
	}

	/**
	 * Whether the markup is the main image of a WooCommerce variable product's gallery, the <img> whose src
	 * and srcset WooCommerce's variation script replaces.
	 *
	 * @param string $html Markup holding one <img>.
	 * @return bool
	 */
	private static function is_variation_main_image( $html ) {
		if ( false === strpos( $html, 'data-large_image' ) || false === strpos( $html, 'wp-post-image' ) ) {
			return false;
		}
		$product = isset( $GLOBALS['product'] ) ? $GLOBALS['product'] : null;
		if ( ! is_object( $product ) || ! is_callable( array( $product, 'is_type' ) ) || ! $product->is_type( array( 'variable', 'variable-subscription' ) ) ) {
			return false;
		}
		$img = new \WP_HTML_Tag_Processor( $html );
		return $img->next_tag( array( 'tag_name' => 'IMG' ) ) && null !== $img->get_attribute( 'data-large_image' ) && $img->has_class( 'wp-post-image' );
	}

	/**
	 * Only in the front-end page body: not in the admin, REST, feeds, or the <head> (social images).
	 *
	 * @return bool
	 */
	public static function is_frontend() {
		if ( is_admin() || wp_is_serving_rest_request() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || is_feed() ) {
			return false;
		}
		return did_action( 'template_redirect' ) > 0 && ! doing_action( 'wp_head' );
	}

	/**
	 * A post's <img> that still has the address of an image's original from before this plugin shrank it:
	 * the attachment's current (smaller) file takes its place, in src and srcset, and WordPress adds the
	 * srcset it can make now (it could not match the old address).
	 *
	 * @param string $html          Markup holding one <img>.
	 * @param int    $attachment_id The attachment.
	 * @param string $context       The content filter's context.
	 * @return string
	 */
	private static function current_file( $html, $attachment_id, $context ) {
		$record = get_post_meta( $attachment_id, Jobs::META_RESIZED, true );
		if ( ! is_array( $record ) || empty( $record['from'] ) || empty( $record['file'] ) ) {
			return $html;
		}
		$current = Media::url_of( (string) get_attached_file( $attachment_id, true ) );
		$from    = '/' . ltrim( (string) $record['from'], '/' );
		if ( '' === $current ) {
			return $html;
		}
		$img = new \WP_HTML_Tag_Processor( $html );
		if ( ! $img->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			return $html;
		}
		$changed = false;
		$src     = $img->get_attribute( 'src' );
		if ( is_string( $src ) && self::is_file_url( $src, $from ) ) {
			$img->set_attribute( 'src', $current );
			$changed = true;
		}
		$srcset = $img->get_attribute( 'srcset' );
		if ( is_string( $srcset ) && '' !== trim( $srcset ) ) {
			$parts = array();
			foreach ( self::parse_srcset( $srcset ) as $candidate ) {
				$swap    = self::is_file_url( $candidate[0], $from );
				$changed = $changed || $swap;
				$parts[] = trim( ( $swap ? $current : $candidate[0] ) . ' ' . $candidate[1] );
			}
			$img->set_attribute( 'srcset', implode( ', ', $parts ) );
		}
		if ( ! $changed ) {
			return $html;
		}
		$html = $img->get_updated_html();
		if ( false === strpos( $html, ' srcset=' ) ) {
			$html = wp_img_tag_add_srcset_and_sizes_attr( $html, $context, $attachment_id );
		}
		return $html;
	}

	/**
	 * Whether a URL is the address of a file in the uploads folder (a path inside uploads, with a leading
	 * slash), on the uploads host.
	 *
	 * @param string $url      URL from src or srcset.
	 * @param string $relative '/' and the file's path inside uploads.
	 * @return bool
	 */
	private static function is_file_url( $url, $relative ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || ! self::on_uploads_host( $url ) ) {
			return false;
		}
		$path = rawurldecode( $path );
		return substr( $path, -strlen( $relative ) ) === $relative;
	}

	/**
	 * Whether a URL is on the uploads folder's host (or has none).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function on_uploads_host( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return ! $host || wp_parse_url( Media::uploads()['baseurl'], PHP_URL_HOST ) === $host;
	}

	/**
	 * Wraps an <img> of the attachment in <picture> when it has copies.
	 *
	 * @param string $html          Markup holding one <img>.
	 * @param int    $attachment_id The attachment.
	 * @return string
	 */
	public static function wrap( $html, $attachment_id ) {
		$record = Copies::get( $attachment_id );
		if ( ! $record['files'] || ! isset( Copies::EXTENSIONS[ $record['mime'] ] ) ) {
			return $html;
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			if ( 'PICTURE' === $tags->get_tag() ) {
				return $html;
			}
		}
		$img = new \WP_HTML_Tag_Processor( $html );
		if ( ! $img->next_tag( array( 'tag_name' => 'IMG' ) ) || null !== $img->get_attribute( self::MARKER ) ) {
			return $html;
		}
		$src    = $img->get_attribute( 'src' );
		$srcset = $img->get_attribute( 'srcset' );
		$sizes  = $img->get_attribute( 'sizes' );
		$copies = is_string( $src ) ? self::copies( $attachment_id, $src, is_string( $srcset ) ? $srcset : '' ) : null;
		if ( ! $copies ) {
			return $html;
		}

		$img->set_attribute( self::MARKER, true );
		$source = sprintf(
			'<source type="%s" srcset="%s"%s>',
			esc_attr( $copies['type'] ),
			esc_attr( $copies['srcset'] ),
			is_string( $sizes ) && '' !== $sizes ? ' sizes="' . esc_attr( $sizes ) . '"' : ''
		);
		return '<picture class="cvs-picture" style="display:contents">' . $source . $img->get_updated_html() . '</picture>';
	}

	/**
	 * The copies served for an image of an attachment: the type and srcset of the <source> that wrap() puts
	 * in front of an <img> with this src and srcset. A size without a copy keeps its file in the set (its
	 * compressed version when there is one). For other plugins that show an attachment's image their own way
	 * (Converter Studio for WooCommerce: variation images, zoom and lightbox).
	 *
	 * @since 1.0.1
	 *
	 * @param int    $attachment_id The attachment.
	 * @param string $src           Image URL (the original's, or its compressed version's).
	 * @param string $srcset        Its srcset, '' for one URL.
	 * @return array{type: string, srcset: string}|null Null when no URL has a copy.
	 */
	public static function copies( $attachment_id, $src, $srcset = '' ) {
		$record = Copies::get( (int) $attachment_id );
		if ( ! $record['files'] || ! isset( Copies::EXTENSIONS[ $record['mime'] ] ) || ! is_string( $src ) || '' === $src ) {
			return null;
		}
		$dir        = self::folder_url( (int) $attachment_id );
		$served     = Compress::served( (int) $attachment_id );
		$candidates = is_string( $srcset ) && '' !== trim( $srcset ) ? self::parse_srcset( $srcset ) : array( array( $src, '' ) );
		$any        = false;
		$parts      = array();
		foreach ( $candidates as $candidate ) {
			list( $url, $descriptor ) = $candidate;
			$key                      = self::key_of( $url, (int) $attachment_id );
			$copy                     = '';
			if ( '' !== $key && '' !== $dir && ! empty( $record['files'][ $key ]['file'] ) ) {
				$copy = $dir . '/' . rawurlencode( wp_basename( (string) $record['files'][ $key ]['file'] ) ) . self::query( $url );
			}
			if ( '' !== $copy ) {
				$any = true;
			} elseif ( '' !== $key && isset( $served[ $key ] ) ) {
				// A size without a copy (it would have been larger) keeps its file, so the browser still has
				// every width to choose from: its compressed version when there is one.
				$copy = Media::url_of( Media::uploads()['basedir'] . '/' . $served[ $key ]['file'] ) . self::query( $url );
			}
			$parts[] = trim( ( '' !== $copy ? $copy : $url ) . ' ' . $descriptor );
		}
		if ( ! $any ) {
			return null;
		}
		return array(
			'type'   => $record['mime'],
			'srcset' => implode( ', ', $parts ),
		);
	}

	/**
	 * The <img> of an attachment with the compressed versions of its files in src and srcset.
	 *
	 * @param string $html          Markup holding one <img>.
	 * @param int    $attachment_id The attachment.
	 * @return string
	 */
	private static function compressed( $html, $attachment_id ) {
		$served = Compress::served( $attachment_id );
		if ( ! $served ) {
			return $html;
		}
		$img = new \WP_HTML_Tag_Processor( $html );
		if ( ! $img->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			return $html;
		}
		$changed = false;
		$src     = $img->get_attribute( 'src' );
		$version = is_string( $src ) ? self::version_url( $src, $attachment_id, $served ) : '';
		if ( '' !== $version ) {
			$img->set_attribute( 'src', $version );
			$changed = true;
		}
		$srcset = $img->get_attribute( 'srcset' );
		if ( is_string( $srcset ) && '' !== trim( $srcset ) ) {
			$parts = array();
			foreach ( self::parse_srcset( $srcset ) as $candidate ) {
				$version = self::version_url( $candidate[0], $attachment_id, $served );
				$changed = $changed || '' !== $version;
				$parts[] = trim( ( '' !== $version ? $version : $candidate[0] ) . ' ' . $candidate[1] );
			}
			$img->set_attribute( 'srcset', implode( ', ', $parts ) );
		}
		return $changed ? $img->get_updated_html() : $html;
	}

	/**
	 * The compressed version's URL for a file's URL, '' when that file has none (or the URL is elsewhere).
	 *
	 * @param string                                         $url           URL from src or srcset.
	 * @param int                                            $attachment_id The attachment.
	 * @param array<string, array{file: string, bytes: int}> $served       Compress::served().
	 * @return string
	 */
	private static function version_url( $url, $attachment_id, $served ) {
		$key = self::key_of( $url, $attachment_id );
		if ( '' === $key || ! isset( $served[ $key ] ) ) {
			return '';
		}
		return Media::url_of( Media::uploads()['basedir'] . '/' . $served[ $key ]['file'] ) . self::query( $url );
	}

	/**
	 * The file name (the records' key) a URL points at, when it is a file of this attachment: on the
	 * uploads host, in the attachment's own folder (its original's address, or its compressed version's).
	 * '' for anything else.
	 *
	 * @param string $url           URL from src or srcset.
	 * @param int    $attachment_id The attachment.
	 * @return string
	 */
	private static function key_of( $url, $attachment_id ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '/' === substr( $path, -1 ) || ! self::on_uploads_host( $url ) ) {
			return '';
		}
		$path     = rawurldecode( $path );
		$key      = wp_basename( $path );
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$folder   = dirname( $relative );
		$expected = '/' . ( '.' === $folder || '' === $folder ? '' : $folder . '/' ) . $key;
		return substr( $path, -strlen( $expected ) ) === $expected ? $key : '';
	}

	/**
	 * The URL of the attachment's folder in the uploads ('' when its file is elsewhere).
	 *
	 * @param int $attachment_id The attachment.
	 * @return string
	 */
	private static function folder_url( $attachment_id ) {
		$main = get_attached_file( $attachment_id, true );
		return $main ? Media::url_of( dirname( wp_normalize_path( $main ) ) ) : '';
	}

	/**
	 * The query string of a URL, with its "?" ('' when it has none).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function query( $url ) {
		$query = strpos( $url, '?' );
		return false === $query ? '' : substr( $url, $query );
	}

	/**
	 * Splits a srcset into [url, descriptor] pairs.
	 *
	 * @param string $srcset The attribute value.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function parse_srcset( $srcset ) {
		$out = array();
		foreach ( preg_split( '/,\s+/', trim( $srcset ) ) as $item ) {
			$item = trim( $item );
			if ( '' === $item ) {
				continue;
			}
			$bits  = preg_split( '/\s+/', $item, 2 );
			$out[] = array( $bits[0], isset( $bits[1] ) ? $bits[1] : '' );
		}
		return $out;
	}
}
