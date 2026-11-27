<?php
/**
 * Compressed versions of the JPEG and PNG files of an image (the full size and every sub-size), served to
 * visitors in place of the originals. JPEGs are encoded again (MozJPEG in the browser and the desktop app,
 * the image editor on the server), PNGs are optimised without loss (OxiPNG). A version is kept only when it
 * is at least MIN_GAIN smaller, and never made twice: JPEGs already at or below the target quality are left
 * alone.
 *
 * The originals are never changed. Each compressed version is a new file in the plugin's own folder in the
 * uploads, at the original's path inside uploads: uploads/2026/11/photo-300x200.jpg gets
 * uploads/converter-studio/compressed/2026/11/photo-300x200.jpg. Delivery serves it in the <img> of every
 * page that shows the image (post content, featured images, galleries), like the AVIF and WebP copies; the
 * original stays at its own address. "Use the originals again" (one image, or the whole library) deletes
 * the versions and the pages show the originals.
 *
 * The record is the attachment's `_converter_studio_compressed` meta, keyed by the original's file name,
 * with the size the original had when its version was made: an original that changed since (regenerated
 * thumbnails, an edit) counts as not compressed, and its old version stops being served. It stays on disk
 * as `legacy` for pages a cache saved with it, until the originals are used again, the attachment is
 * deleted or the plugin is uninstalled.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records, stores, serves and removes compressed versions.
 */
class Compress {

	const META        = '_converter_studio_compressed';
	const META_BEFORE = '_converter_studio_compress_before';
	const META_AFTER  = '_converter_studio_compress_after';

	/**
	 * Compressed versions go under uploads/<DIR>/<the original's path inside uploads>.
	 */
	const DIR = 'converter-studio/compressed';

	/**
	 * A result must be at least this much smaller than the original, or no version is kept.
	 */
	const MIN_GAIN = 0.05;

	/**
	 * A JPEG whose own quality is this far under the target or lower is not encoded again.
	 */
	const QUALITY_MARGIN = 2;

	/**
	 * File types this compresses, by extension.
	 *
	 * @var array<string, string>
	 */
	const EXTENSIONS = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'jpe'  => 'image/jpeg',
		'png'  => 'image/png',
	);

	/**
	 * JPEG quality for each level of the Quality setting (MozJPEG's scale, as the browser and the desktop
	 * app use it; the server's encoder takes the same numbers).
	 *
	 * @var array<string, int>
	 */
	const QUALITY = array(
		'smaller'  => 72,
		'balanced' => 80,
		'higher'   => 88,
	);

	/**
	 * Why a file was left as it is:
	 * - optimized: a JPEG already at or below the target quality;
	 * - larger:    the result was not at least MIN_GAIN smaller;
	 * - profile:   the engine could not keep the file's colour profile;
	 * - metadata:  the engine could not keep the camera data, which the settings keep;
	 * - animated:  an animated PNG (it would lose its animation);
	 * - decode, encode: the engine could not read or write it;
	 * - engine:    the engine does not compress this kind of file.
	 *
	 * @var string[]
	 */
	const SKIP_REASONS = array( 'optimized', 'larger', 'profile', 'metadata', 'animated', 'decode', 'encode', 'engine' );

	/**
	 * The IJG standard luminance quantisation table, which most encoders scale for their quality setting.
	 *
	 * @var int[]
	 */
	const LUMINANCE = array( 16, 11, 10, 16, 24, 40, 51, 61, 12, 12, 14, 19, 26, 58, 60, 55, 14, 13, 16, 24, 40, 57, 69, 56, 14, 17, 22, 29, 51, 87, 80, 62, 18, 22, 37, 56, 68, 109, 103, 77, 24, 35, 55, 64, 81, 104, 113, 92, 49, 64, 78, 87, 103, 121, 120, 101, 72, 92, 95, 98, 112, 100, 103, 99 );

	/**
	 * Hooks: records follow WordPress' changes to the originals, and versions go with their attachment.
	 */
	public static function init() {
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'on_metadata' ), 21, 2 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * Whether compression is turned on in the settings.
	 *
	 * @return bool
	 */
	public static function on() {
		return (bool) Settings::get( 'compress' );
	}

	/**
	 * The JPEG quality for the current Quality setting.
	 *
	 * @return int
	 */
	public static function quality() {
		$level = (string) Settings::get( 'quality' );
		return isset( self::QUALITY[ $level ] ) ? self::QUALITY[ $level ] : self::QUALITY['balanced'];
	}

	/**
	 * Whether the attachment is an image this compresses (its file is a JPEG or a PNG).
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function applies( $id ) {
		return in_array( Media::file_mime( $id ), array( 'image/jpeg', 'image/png' ), true );
	}

	/**
	 * The record for an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array{files: array<string, array{bytes: int, before: int, file: string, quality: int}>, skipped: array<string, array{reason: string, bytes: int}>, legacy: string[], restored: int, time: int}
	 */
	public static function get( $id ) {
		$record = get_post_meta( $id, self::META, true );
		$record = is_array( $record ) ? $record : array();
		$files  = array();
		foreach ( isset( $record['files'] ) && is_array( $record['files'] ) ? $record['files'] : array() as $key => $file ) {
			if ( is_array( $file ) && isset( $file['bytes'], $file['before'], $file['file'] ) ) {
				$files[ (string) $key ] = array_merge( array( 'quality' => 0 ), $file );
			}
		}
		$skipped = array();
		foreach ( isset( $record['skipped'] ) && is_array( $record['skipped'] ) ? $record['skipped'] : array() as $key => $skip ) {
			if ( is_array( $skip ) && isset( $skip['reason'], $skip['bytes'] ) ) {
				$skipped[ (string) $key ] = $skip;
			}
		}
		return array(
			'files'    => $files,
			'skipped'  => $skipped,
			'legacy'   => isset( $record['legacy'] ) && is_array( $record['legacy'] ) ? array_values( array_unique( array_map( 'strval', $record['legacy'] ) ) ) : array(),
			'restored' => isset( $record['restored'] ) ? (int) $record['restored'] : 0,
			'time'     => isset( $record['time'] ) ? (int) $record['time'] : 0,
		);
	}

	/**
	 * Saves the record and the byte totals.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param array<string, mixed> $record Record.
	 */
	public static function store( $id, $record ) {
		if ( ! $record['files'] && ! $record['skipped'] && ! $record['restored'] && empty( $record['legacy'] ) ) {
			delete_post_meta( $id, self::META );
			delete_post_meta( $id, self::META_BEFORE );
			delete_post_meta( $id, self::META_AFTER );
			return;
		}
		$before = 0;
		$after  = 0;
		foreach ( $record['files'] as $file ) {
			$before += (int) $file['before'];
			$after  += (int) $file['bytes'];
		}
		$record['legacy'] = isset( $record['legacy'] ) ? array_values( array_unique( $record['legacy'] ) ) : array();
		$record['time']   = time();
		update_post_meta( $id, self::META, $record );
		update_post_meta( $id, self::META_BEFORE, $before );
		update_post_meta( $id, self::META_AFTER, $after );
	}

	/**
	 * Where the compressed version of an original goes ('' for a file outside the uploads folder, or one
	 * inside the plugin's own folder).
	 *
	 * @param string $file Absolute path of the original.
	 * @return string
	 */
	public static function path_for( $file ) {
		$relative = Media::relative( $file );
		if ( '' === $relative || 0 === strpos( $relative, 'converter-studio/' ) ) {
			return '';
		}
		return Media::uploads()['basedir'] . '/' . self::DIR . '/' . $relative;
	}

	/**
	 * The absolute path of a file the record names by its path inside uploads ('' when that is not inside
	 * the plugin's folder of compressed versions).
	 *
	 * @param string $relative Path inside uploads.
	 * @return string
	 */
	private static function absolute( $relative ) {
		$relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
		if ( '' === $relative || 0 !== strpos( $relative, self::DIR . '/' ) || false !== strpos( $relative, '..' ) ) {
			return '';
		}
		return Media::uploads()['basedir'] . '/' . $relative;
	}

	/**
	 * The image's JPEG and PNG files on disk, keyed by file name.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, array{key: string, path: string, url: string, width: int, height: int, bytes: int, mime: string}>
	 */
	public static function targets( $id ) {
		$out = array();
		foreach ( Media::image_files( $id ) as $file ) {
			$extension = strtolower( pathinfo( $file['key'], PATHINFO_EXTENSION ) );
			if ( isset( self::EXTENSIONS[ $extension ] ) && '' !== self::path_for( $file['path'] ) ) {
				$file['mime']        = self::EXTENSIONS[ $extension ];
				$out[ $file['key'] ] = $file;
			}
		}
		return $out;
	}

	/**
	 * The files without a compressed version and not left alone yet (an original that changed since its
	 * version was made counts as new).
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, array<string, mixed>>
	 */
	public static function pending( $id ) {
		$record = self::get( $id );
		$out    = array();
		foreach ( self::targets( $id ) as $key => $file ) {
			if ( isset( $record['files'][ $key ] ) && (int) $record['files'][ $key ]['before'] === $file['bytes'] ) {
				continue;
			}
			if ( isset( $record['skipped'][ $key ] ) && (int) $record['skipped'][ $key ]['bytes'] === $file['bytes'] ) {
				continue;
			}
			$out[ $key ] = $file;
		}
		return $out;
	}

	/**
	 * Whether the image has files left to compress, from the database only (the health scan): the sizes
	 * WordPress recorded are compared with the record.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return bool
	 */
	public static function needed( $id, $meta ) {
		if ( ! self::on() || ! self::applies( $id ) ) {
			return false;
		}
		$record = self::get( $id );
		if ( $record['restored'] ) {
			return false;
		}
		$names = array();
		if ( ! empty( $meta['file'] ) ) {
			$names[ wp_basename( (string) $meta['file'] ) ] = isset( $meta['filesize'] ) ? (int) $meta['filesize'] : 0;
		}
		foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$names[ wp_basename( (string) $size['file'] ) ] = isset( $size['filesize'] ) ? (int) $size['filesize'] : 0;
			}
		}
		foreach ( $names as $name => $bytes ) {
			$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( ! isset( self::EXTENSIONS[ $extension ] ) ) {
				continue;
			}
			if ( isset( $record['files'][ $name ] ) ) {
				$done = (int) $record['files'][ $name ]['before'];
			} else {
				$done = isset( $record['skipped'][ $name ] ) ? (int) $record['skipped'][ $name ]['bytes'] : -1;
			}
			if ( -1 === $done || ( $bytes > 0 && $bytes !== $done ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What to send to an engine, and what to leave alone without asking one: animated PNGs and JPEGs
	 * already at or below the target quality.
	 *
	 * @param int $id Attachment ID.
	 * @return array{send: array<string, array<string, mixed>>, skip: array<string, string>}
	 */
	public static function plan( $id ) {
		$target = self::quality();
		$send   = array();
		$skip   = array();
		foreach ( self::pending( $id ) as $key => $file ) {
			$info = self::inspect( $file['path'], $file['mime'] );
			if ( null === $info ) {
				$skip[ $key ] = 'decode';
				continue;
			}
			if ( $info['animated'] ) {
				$skip[ $key ] = 'animated';
				continue;
			}
			if ( 'image/jpeg' === $file['mime'] && $info['quality'] > 0 && $info['quality'] <= $target - self::QUALITY_MARGIN ) {
				$skip[ $key ] = 'optimized';
				continue;
			}
			$send[ $key ] = array_merge( $file, $info );
		}
		return array(
			'send' => $send,
			'skip' => $skip,
		);
	}

	/**
	 * The job for an engine: the files to compress with what the engine needs to know about each, or null
	 * when nothing is left (what needs no engine is recorded here).
	 *
	 * @param int                  $id  Attachment ID.
	 * @param array<string, mixed> $job The job so far (id, task, claim, title, mime, url, bytes).
	 * @return array<string, mixed>|null
	 */
	public static function describe( $id, $job ) {
		if ( ! self::on() || ! self::applies( $id ) || self::get( $id )['restored'] ) {
			return null;
		}
		self::adopt_from_siblings( $id );
		$plan = self::plan( $id );
		if ( $plan['skip'] ) {
			self::save( $id, array(), $plan['skip'], false );
		}
		if ( ! $plan['send'] ) {
			return null;
		}
		$job['quality'] = self::quality();
		$job['strip']   = (bool) Settings::get( 'strip_meta' );
		$job['files']   = array();
		foreach ( $plan['send'] as $file ) {
			$job['files'][] = array(
				'key'         => $file['key'],
				'url'         => $file['url'],
				'bytes'       => $file['bytes'],
				'mime'        => $file['mime'],
				'width'       => $file['width'],
				'height'      => $file['height'],
				'quality'     => $file['quality'],
				'profile'     => $file['profile'],
				'orientation' => $file['orientation'],
				'meta'        => $file['meta'],
				'gray'        => $file['gray'],
			);
		}
		return $job;
	}

	/**
	 * What a JPEG or PNG file says about itself in its first megabyte: its own JPEG quality (estimated from
	 * the luminance table), EXIF orientation, colour profile, whether it carries camera data, whether it is
	 * an animated PNG, whether a JPEG is grayscale. The profile is none, srgb, other or (a JPEG in CMYK)
	 * cmyk. Null when the file is not what its name says.
	 *
	 * @param string $path File.
	 * @param string $mime image/jpeg or image/png.
	 * @return array{quality: int, orientation: int, profile: string, meta: bool, animated: bool, gray: bool}|null
	 */
	public static function inspect( $path, $mime ) {
		if ( ! is_file( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file's first bytes.
		$bytes = (string) file_get_contents( $path, false, null, 0, 1048576 );
		return 'image/png' === $mime ? self::inspect_png( $bytes ) : self::inspect_jpeg( $bytes );
	}

	/**
	 * The JPEG half of inspect().
	 *
	 * @param string $bytes The file's first bytes.
	 * @return array{quality: int, orientation: int, profile: string, meta: bool, animated: bool, gray: bool}|null
	 */
	private static function inspect_jpeg( $bytes ) {
		$size = strlen( $bytes );
		if ( $size < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			return null;
		}
		$info      = array(
			'quality'     => 0,
			'orientation' => 1,
			'profile'     => 'none',
			'meta'        => false,
			'animated'    => false,
			'gray'        => false,
		);
		$icc       = '';
		$luminance = null;
		$pos       = 2;
		while ( $pos + 4 <= $size ) {
			if ( "\xFF" !== $bytes[ $pos ] ) {
				break;
			}
			$marker = ord( $bytes[ $pos + 1 ] );
			if ( 0xFF === $marker ) {
				++$pos;
				continue;
			}
			if ( 0xDA === $marker || 0xD9 === $marker ) {
				break; // The image data starts: every table and segment that matters came before.
			}
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD8 ) ) {
				$pos += 2;
				continue;
			}
			$length = unpack( 'n', substr( $bytes, $pos + 2, 2 ) )[1];
			if ( $length < 2 ) {
				break;
			}
			$data = (string) substr( $bytes, $pos + 4, $length - 2 );
			if ( 0xE1 === $marker && 0 === strpos( $data, "Exif\0\0" ) ) {
				$info['meta']        = true;
				$info['orientation'] = self::exif_orientation( (string) substr( $data, 6 ) );
			} elseif ( 0xE1 === $marker || 0xED === $marker ) {
				$info['meta'] = true; // XMP, IPTC.
			} elseif ( 0xE2 === $marker && 0 === strpos( $data, "ICC_PROFILE\0" ) ) {
				$icc .= (string) substr( $data, 14 );
			} elseif ( 0xDB === $marker && null === $luminance ) {
				$luminance = self::luminance_table( $data );
			} elseif ( $marker >= 0xC0 && $marker <= 0xCF && ! in_array( $marker, array( 0xC4, 0xC8, 0xCC ), true ) && strlen( $data ) > 5 ) {
				$channels = ord( $data[5] );
			}
			$pos += 2 + $length;
		}
		if ( '' !== $icc ) {
			$info['profile'] = self::is_srgb( $icc ) ? 'srgb' : 'other';
		}
		if ( isset( $channels ) ) {
			$info['gray'] = 1 === $channels;
			if ( 4 === $channels ) {
				// CMYK: a print file whose colours no engine here keeps.
				$info['profile'] = 'cmyk';
			}
		}
		if ( $luminance ) {
			$info['quality'] = self::estimate_quality( $luminance );
		}
		return $info;
	}

	/**
	 * The PNG half of inspect().
	 *
	 * @param string $bytes The file's first bytes.
	 * @return array{quality: int, orientation: int, profile: string, meta: bool, animated: bool, gray: bool}|null
	 */
	private static function inspect_png( $bytes ) {
		$size = strlen( $bytes );
		if ( $size < 16 || "\x89PNG\r\n\x1a\n" !== substr( $bytes, 0, 8 ) ) {
			return null;
		}
		$info = array(
			'quality'     => 0,
			'orientation' => 1,
			'profile'     => 'none',
			'meta'        => false,
			'animated'    => false,
			'gray'        => false,
		);
		$pos  = 8;
		while ( $pos + 8 <= $size ) {
			$length = unpack( 'N', substr( $bytes, $pos, 4 ) )[1];
			$type   = substr( $bytes, $pos + 4, 4 );
			if ( 'IDAT' === $type ) {
				break;
			}
			if ( 'acTL' === $type ) {
				$info['animated'] = true;
			} elseif ( 'sRGB' === $type && 'none' === $info['profile'] ) {
				$info['profile'] = 'srgb';
			} elseif ( 'iCCP' === $type ) {
				$data  = (string) substr( $bytes, $pos + 8, $length );
				$zero  = strpos( $data, "\0" );
				$plain = false === $zero ? false : self::inflate( (string) substr( $data, $zero + 2 ) );
				// A profile that cannot be read is treated as one to keep.
				$info['profile'] = is_string( $plain ) && self::is_srgb( $plain ) ? 'srgb' : 'other';
			} elseif ( in_array( $type, array( 'tEXt', 'zTXt', 'iTXt', 'eXIf' ), true ) ) {
				$info['meta'] = true;
			}
			$pos += 12 + $length;
		}
		return $info;
	}

	/**
	 * A zlib stream, inflated (false when it is damaged).
	 *
	 * @param string $data Compressed bytes.
	 * @return string|false
	 */
	private static function inflate( $data ) {
		if ( ! function_exists( 'gzuncompress' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged profile only makes it "unknown".
		return @gzuncompress( $data, 4194304 );
	}

	/**
	 * The EXIF orientation (1-8) from an EXIF block's TIFF data, 1 when it has none.
	 *
	 * @param string $tiff TIFF header and IFDs.
	 * @return int
	 */
	private static function exif_orientation( $tiff ) {
		$size = strlen( $tiff );
		if ( $size < 8 ) {
			return 1;
		}
		$order = substr( $tiff, 0, 2 );
		if ( 'II' !== $order && 'MM' !== $order ) {
			return 1;
		}
		$short = 'II' === $order ? 'v' : 'n';
		$long  = 'II' === $order ? 'V' : 'N';
		$ifd   = unpack( $long, substr( $tiff, 4, 4 ) )[1];
		if ( $ifd + 2 > $size ) {
			return 1;
		}
		$count = unpack( $short, substr( $tiff, $ifd, 2 ) )[1];
		for ( $i = 0; $i < $count; $i++ ) {
			$entry = $ifd + 2 + 12 * $i;
			if ( $entry + 12 > $size ) {
				break;
			}
			if ( 0x0112 === unpack( $short, substr( $tiff, $entry, 2 ) )[1] ) {
				$value = unpack( $short, substr( $tiff, $entry + 8, 2 ) )[1];
				return $value >= 1 && $value <= 8 ? $value : 1;
			}
		}
		return 1;
	}

	/**
	 * The luminance (first) table of a DQT segment, 64 values.
	 *
	 * @param string $data Segment data.
	 * @return int[]|null
	 */
	private static function luminance_table( $data ) {
		$size = strlen( $data );
		$pos  = 0;
		while ( $pos < $size ) {
			$precision = ord( $data[ $pos ] ) >> 4;
			$table     = ord( $data[ $pos ] ) & 0x0F;
			$length    = $precision ? 128 : 64;
			if ( $pos + 1 + $length > $size ) {
				return null;
			}
			if ( 0 === $table ) {
				$values = $precision ? unpack( 'n64', substr( $data, $pos + 1, 128 ) ) : unpack( 'C64', substr( $data, $pos + 1, 64 ) );
				return array_values( (array) $values );
			}
			$pos += 1 + $length;
		}
		return null;
	}

	/**
	 * The quality (1-100) whose IJG-scaled luminance table is closest to the file's, by sum.
	 *
	 * @param int[] $table The file's luminance table.
	 * @return int
	 */
	public static function estimate_quality( $table ) {
		$sum  = array_sum( $table );
		$best = 0;
		$gap  = PHP_INT_MAX;
		for ( $quality = 1; $quality <= 100; $quality++ ) {
			$scale = $quality < 50 ? intdiv( 5000, $quality ) : 200 - 2 * $quality;
			$total = 0;
			foreach ( self::LUMINANCE as $value ) {
				$total += max( 1, min( 255, intdiv( $value * $scale + 50, 100 ) ) );
			}
			if ( abs( $total - $sum ) < $gap ) {
				$gap  = abs( $total - $sum );
				$best = $quality;
			}
		}
		return $best;
	}

	/**
	 * Whether an ICC profile is sRGB: its description says so, or its primaries are sRGB's (D50).
	 *
	 * @param string $icc Profile.
	 * @return bool
	 */
	public static function is_srgb( $icc ) {
		$size = strlen( $icc );
		if ( $size < 132 ) {
			return false;
		}
		$tags    = array();
		$count   = min( 100, unpack( 'N', substr( $icc, 128, 4 ) )[1] );
		$entries = 132;
		for ( $i = 0; $i < $count && $entries + 12 * ( $i + 1 ) <= $size; $i++ ) {
			$at                  = $entries + 12 * $i;
			$tag                 = unpack( 'a4sig/Noffset/Nlength', substr( $icc, $at, 12 ) );
			$tags[ $tag['sig'] ] = array( (int) $tag['offset'], (int) $tag['length'] );
		}
		if ( isset( $tags['desc'] ) ) {
			list( $offset, $length ) = $tags['desc'];
			$desc                    = (string) substr( $icc, $offset, min( $length, 4096 ) );
			// textDescriptionType (ASCII) or multiLocalizedUnicodeType (UTF-16BE).
			$text = str_replace( "\0", '', $desc );
			if ( false !== stripos( $text, 'sRGB' ) ) {
				return true;
			}
		}
		$srgb = array(
			'rXYZ' => array( 0.4361, 0.2225, 0.0139 ),
			'gXYZ' => array( 0.3851, 0.7169, 0.0971 ),
			'bXYZ' => array( 0.1431, 0.0606, 0.7141 ),
		);
		foreach ( $srgb as $sig => $expected ) {
			if ( ! isset( $tags[ $sig ] ) || $tags[ $sig ][0] + 20 > $size ) {
				return false;
			}
			$xyz = unpack( 'N3', substr( $icc, $tags[ $sig ][0] + 8, 12 ) );
			foreach ( array_values( (array) $xyz ) as $n => $raw ) {
				$value = ( $raw >= 0x80000000 ? $raw - 0x100000000 : $raw ) / 65536;
				if ( abs( $value - $expected[ $n ] ) > 0.005 ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Stores what an engine made: each smaller file becomes the original's compressed version (a new file in
	 * the plugin's folder; the original is not touched), and files the engine left alone are recorded with
	 * their reason. Each version is recorded at once, so a batch that fails halfway leaves no file
	 * unrecorded. Nothing is stored for an image whose originals are in use again meanwhile.
	 *
	 * @param int                   $id       Attachment ID.
	 * @param array<string, string> $files    File name => the smaller file (an upload, or a file in the
	 *                                        temporary folder from the server engine).
	 * @param array<string, string> $skipped  File name => reason.
	 * @param bool                  $uploaded Whether the files came with the request.
	 * @return true|\WP_Error
	 */
	public static function save( $id, $files, $skipped, $uploaded = true ) {
		$targets = self::targets( $id );
		$record  = self::get( $id );
		if ( $record['restored'] ) {
			return true;
		}
		$changed = array();
		$error   = null;
		foreach ( $files as $key => $tmp ) {
			$key = wp_basename( (string) $key );
			if ( ! isset( $targets[ $key ] ) ) {
				continue;
			}
			$target = $targets[ $key ];
			if ( isset( $record['files'][ $key ] ) && (int) $record['files'][ $key ]['before'] === $target['bytes'] ) {
				continue; // Another engine compressed it a moment ago: never twice.
			}
			$checked = self::check_result( $tmp, $target, $uploaded );
			if ( is_wp_error( $checked ) ) {
				$error = $checked;
				break;
			}
			if ( 'larger' === $checked ) {
				$skipped[ $key ] = 'larger';
				continue;
			}
			$path = self::path_for( $target['path'] );
			if ( '' === $path || ! wp_mkdir_p( dirname( $path ) ) || ! Copies::move_upload( $tmp, $path, $uploaded ) ) {
				$error = new \WP_Error( 'cvs_write', __( 'The compressed image could not be saved in the uploads folder.', 'converter-studio' ), array( 'status' => 500 ) );
				break;
			}
			$relative                = Media::relative( $path );
			$record['files'][ $key ] = array(
				'bytes'   => (int) filesize( $path ),
				'before'  => $target['bytes'],
				'file'    => $relative,
				'quality' => 'image/jpeg' === $target['mime'] ? self::quality() : 0,
			);
			$record['legacy']        = array_values( array_diff( $record['legacy'], array( $relative ) ) );
			unset( $record['skipped'][ $key ] );
			self::store( $id, $record );
			$changed[ $key ] = $record['files'][ $key ]['bytes'];
		}
		if ( null === $error ) {
			foreach ( $skipped as $key => $reason ) {
				$key = wp_basename( (string) $key );
				if ( isset( $targets[ $key ] ) && ! isset( $changed[ $key ] ) ) {
					$record['skipped'][ $key ] = array(
						'reason' => in_array( $reason, self::SKIP_REASONS, true ) ? $reason : 'encode',
						'bytes'  => $targets[ $key ]['bytes'],
					);
				}
			}
			self::store( $id, $record );
		}
		if ( $changed ) {
			self::files_changed( $id, $changed, $record );
		}
		return null === $error ? true : $error;
	}

	/**
	 * After versions were made: the attachments sharing this one's files (other languages) that the user may
	 * edit get the same entries, and copies that are not smaller than a new version stop being served (the
	 * version is the better file now), for all of them. Other siblings take the entries over when their own
	 * turn comes (adopt_from_siblings()), as they do in the background, with no user.
	 *
	 * @param int                  $id      Attachment ID.
	 * @param array<string, int>   $changed File name => its version's size.
	 * @param array<string, mixed> $record  This image's record now.
	 */
	private static function files_changed( $id, $changed, $record ) {
		Copies::limit( $id, $changed );
		foreach ( Media::shared_with( $id ) as $sibling ) {
			if ( ! current_user_can( 'edit_post', $sibling ) ) {
				continue;
			}
			$theirs = self::get( $sibling );
			foreach ( array_keys( $changed ) as $key ) {
				unset( $theirs['skipped'][ $key ] );
				$theirs['files'][ $key ] = $record['files'][ $key ];
			}
			self::store( $sibling, $theirs );
			Copies::limit( $sibling, $changed );
		}
	}

	/**
	 * Whether an engine's file can be a target's compressed version: true (same sides), array{old, new} (a
	 * photo turned upright from its EXIF rotation, its sides swapped), 'larger' (not MIN_GAIN smaller) or
	 * an error.
	 *
	 * @param string               $tmp      The engine's file.
	 * @param array<string, mixed> $target   The original (Compress::targets()).
	 * @param bool                 $uploaded Whether it came with the request.
	 * @return true|string|array{old: int[], new: int[]}|\WP_Error
	 */
	private static function check_result( $tmp, $target, $uploaded ) {
		$kind = new \WP_Error( 'cvs_file', __( 'The uploaded file is not the same kind of image.', 'converter-studio' ), array( 'status' => 400 ) );
		if ( ! Jobs::received( $tmp, $uploaded ) || wp_get_image_mime( $tmp ) !== $target['mime'] ) {
			return $kind;
		}
		$new = wp_getimagesize( $tmp );
		$old = wp_getimagesize( $target['path'] );
		if ( ! $new || ! $old ) {
			return $kind;
		}
		$result = true;
		if ( (int) $new[0] !== (int) $old[0] || (int) $new[1] !== (int) $old[1] ) {
			$info = self::inspect( $target['path'], $target['mime'] );
			if ( (int) $new[0] !== (int) $old[1] || (int) $new[1] !== (int) $old[0] || ! $info || $info['orientation'] < 5 ) {
				return new \WP_Error( 'cvs_file', __( 'The compressed image does not have the size of the original.', 'converter-studio' ), array( 'status' => 400 ) );
			}
			$result = array(
				'old' => array( (int) $old[0], (int) $old[1] ),
				'new' => array( (int) $new[0], (int) $new[1] ),
			);
		}
		if ( (int) filesize( $tmp ) > (int) floor( $target['bytes'] * ( 1 - self::MIN_GAIN ) ) ) {
			return 'larger';
		}
		return $result;
	}

	/**
	 * Uses the originals of an image again: its compressed versions stop being served and are deleted (with
	 * those of the attachments sharing its files, other languages of the same image, that the user may
	 * edit). The image is then left alone until compression is asked for it again. Nothing is written to
	 * the originals, which were never changed.
	 *
	 * @param int $id Attachment ID.
	 * @return int|\WP_Error How many files are served as originals again.
	 */
	public static function restore( $id ) {
		$group = array( (int) $id );
		foreach ( Media::shared_with( $id ) as $sibling ) {
			if ( current_user_can( 'edit_post', $sibling ) ) {
				$group[] = $sibling;
			}
		}
		$count = 0;
		$paths = array();
		foreach ( $group as $member ) {
			$record = self::get( $member );
			$keys   = array();
			foreach ( $record['files'] as $key => $file ) {
				if ( ! empty( $file['file'] ) ) {
					$paths[] = (string) $file['file'];
				}
				$keys[] = (string) $key;
			}
			if ( $member === (int) $id ) {
				$count = count( $keys );
			}
			$paths              = array_merge( $paths, $record['legacy'] );
			$record['files']    = array();
			$record['skipped']  = array();
			$record['legacy']   = array();
			$record['restored'] = time();
			self::store( $member, $record );
			Queue::remove( $member, 'compress' );
			// Copies left out for being larger than a compressed version may be smaller than the original.
			Copies::forget_skips( $member, $keys );
		}
		foreach ( array_unique( $paths ) as $relative ) {
			self::delete_file( $id, $relative );
		}
		return $count;
	}

	/**
	 * Deletes one compressed version, unless an attachment sharing this one's files still lists it.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $relative Its path inside uploads.
	 */
	private static function delete_file( $id, $relative ) {
		$path = self::absolute( $relative );
		if ( '' === $path || ! is_file( $path ) ) {
			return;
		}
		foreach ( Media::shared_with( $id ) as $sibling ) {
			$theirs = self::get( $sibling );
			if ( in_array( $relative, array_merge( $theirs['legacy'], array_column( $theirs['files'], 'file' ) ), true ) ) {
				return;
			}
		}
		wp_delete_file_from_directory( $path, Media::uploads()['basedir'] . '/' . self::DIR );
	}

	/**
	 * Files of an image that are gone (a shrunk image's smaller file, deleted when its original is its file
	 * again): their versions stop being served and stay as legacy for cached pages.
	 *
	 * @param int      $id   Attachment ID.
	 * @param string[] $keys File names.
	 */
	public static function forget( $id, $keys ) {
		$record  = self::get( $id );
		$changed = false;
		foreach ( $keys as $key ) {
			if ( isset( $record['files'][ $key ] ) ) {
				if ( ! empty( $record['files'][ $key ]['file'] ) ) {
					$record['legacy'][] = (string) $record['files'][ $key ]['file'];
				}
				unset( $record['files'][ $key ] );
				$changed = true;
			}
			if ( isset( $record['skipped'][ $key ] ) ) {
				unset( $record['skipped'][ $key ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			self::store( $id, $record );
		}
	}

	/**
	 * Lets the image be compressed again after its originals were used again (an explicit request).
	 *
	 * @param int $id Attachment ID.
	 */
	public static function allow_again( $id ) {
		$record = self::get( $id );
		if ( $record['restored'] ) {
			$record['restored'] = 0;
			self::store( $id, $record );
		}
	}

	/**
	 * The compressed versions served for an image: original file name => the version's path inside uploads
	 * and size.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, array{file: string, bytes: int}>
	 */
	public static function served( $id ) {
		$out = array();
		foreach ( self::get( $id )['files'] as $key => $file ) {
			if ( ! empty( $file['file'] ) ) {
				$out[ $key ] = array(
					'file'  => (string) $file['file'],
					'bytes' => (int) $file['bytes'],
				);
			}
		}
		return $out;
	}

	/**
	 * The size of the compressed version served for one file of an image (0 when there is none).
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $key Original file name.
	 * @return int
	 */
	public static function served_bytes( $id, $key ) {
		$served = self::served( $id );
		return isset( $served[ $key ] ) ? $served[ $key ]['bytes'] : 0;
	}

	/**
	 * Takes over what an attachment sharing this one's files (another language) already compressed, so the
	 * files are not encoded a second time.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function adopt_from_siblings( $id ) {
		$siblings = Media::shared_with( $id );
		if ( ! $siblings ) {
			return;
		}
		$record  = self::get( $id );
		$targets = self::targets( $id );
		$added   = false;
		foreach ( $siblings as $sibling ) {
			$theirs = self::get( $sibling );
			foreach ( $targets as $key => $file ) {
				if ( isset( $record['files'][ $key ] ) && (int) $record['files'][ $key ]['before'] === $file['bytes'] ) {
					continue;
				}
				if ( isset( $theirs['files'][ $key ] ) && (int) $theirs['files'][ $key ]['before'] === $file['bytes'] ) {
					$record['files'][ $key ] = $theirs['files'][ $key ];
					unset( $record['skipped'][ $key ] );
					$added = true;
				}
			}
		}
		if ( $added ) {
			self::store( $id, $record );
		}
	}

	/**
	 * When WordPress rewrites an image's files (regenerated thumbnails, a resize), versions of originals that
	 * changed or went stop being served; their files stay as legacy for cached pages. An original that is
	 * only no longer listed but still on disk as it was (an edit keeps the old files for "Restore image")
	 * keeps its version. The image is queued again when files changed or new sizes came, if compression is
	 * on.
	 *
	 * @param mixed $meta New metadata.
	 * @param int   $id   Attachment ID.
	 * @return mixed
	 */
	public static function on_metadata( $meta, $id ) {
		$id     = (int) $id;
		$record = self::get( $id );
		if ( ! is_array( $meta ) || ( ! $record['files'] && ! $record['skipped'] ) ) {
			return $meta;
		}
		$main = get_attached_file( $id, true );
		if ( ! $main ) {
			return $meta;
		}
		$dir     = dirname( wp_normalize_path( $main ) );
		$current = array();
		if ( ! empty( $meta['file'] ) ) {
			$current[] = wp_basename( (string) $meta['file'] );
		}
		foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$current[] = wp_basename( (string) $size['file'] );
			}
		}
		$stale = false;
		foreach ( $record['files'] as $key => $file ) {
			$path = $dir . '/' . $key;
			if ( is_file( $path ) && (int) filesize( $path ) === (int) $file['before'] ) {
				continue;
			}
			if ( ! empty( $file['file'] ) ) {
				$record['legacy'][] = (string) $file['file'];
			}
			unset( $record['files'][ $key ] );
			$stale = true;
		}
		foreach ( $record['skipped'] as $key => $skip ) {
			$path = $dir . '/' . $key;
			if ( ! is_file( $path ) || (int) filesize( $path ) !== (int) $skip['bytes'] ) {
				unset( $record['skipped'][ $key ] );
				$stale = true;
			}
		}
		if ( $stale ) {
			self::store( $id, $record );
		}
		$new = false;
		foreach ( array_unique( $current ) as $name ) {
			$known = isset( $record['files'][ $name ] ) || isset( $record['skipped'][ $name ] );
			$new   = $new || ( ! $known && isset( self::EXTENSIONS[ strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ] ) );
		}
		if ( ( $stale || $new ) && self::on() && ! $record['restored'] && self::applies( $id ) ) {
			Queue::add( $id, 'compress', 10 );
		}
		return $meta;
	}

	/**
	 * Compressed versions go with their attachment (unless another attachment shares them).
	 *
	 * @param int $id Attachment ID.
	 */
	public static function on_delete( $id ) {
		$id     = (int) $id;
		$record = self::get( $id );
		$paths  = $record['legacy'];
		foreach ( $record['files'] as $file ) {
			$paths[] = (string) $file['file'];
		}
		foreach ( array_unique( $paths ) as $relative ) {
			self::delete_file( $id, $relative );
		}
		delete_post_meta( $id, self::META );
		delete_post_meta( $id, self::META_BEFORE );
		delete_post_meta( $id, self::META_AFTER );
	}

	/**
	 * Library-wide totals for the savings report.
	 *
	 * @return array{images: int, before: int, after: int, saved: int}
	 */
	public static function totals() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live totals, one query.
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT b.post_id) AS images, SUM(CAST(b.meta_value AS UNSIGNED)) AS before_bytes, SUM(CAST(a.meta_value AS UNSIGNED)) AS after_bytes
				FROM {$wpdb->postmeta} b JOIN {$wpdb->postmeta} a ON a.post_id = b.post_id AND a.meta_key = %s
				WHERE b.meta_key = %s AND CAST(b.meta_value AS UNSIGNED) > 0",
				self::META_AFTER,
				self::META_BEFORE
			)
		);
		$before = $row ? (int) $row->before_bytes : 0;
		$after  = $row ? (int) $row->after_bytes : 0;
		return array(
			'images' => $row ? (int) $row->images : 0,
			'before' => $before,
			'after'  => $after,
			'saved'  => max( 0, $before - $after ),
		);
	}

	/**
	 * Attachment IDs with compressed versions served, after a given ID (for using every original again, in
	 * batches).
	 *
	 * @param int $after ID to start after.
	 * @param int $limit How many.
	 * @return int[]
	 */
	public static function ids_with_versions( $after, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched maintenance query.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) > 0 AND post_id > %d ORDER BY post_id ASC LIMIT %d", self::META_AFTER, $after, $limit ) );
		return array_map( 'intval', $ids );
	}
}
