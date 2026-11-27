<?php
/**
 * The plugin's settings: one option, `converter_studio_settings`.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, validates and stores the settings.
 */
class Settings {

	const OPTION = 'converter_studio_settings';

	/**
	 * Settings and their defaults.
	 *
	 * @var array<string, bool|string>
	 */
	const DEFAULTS = array(
		// Format of the copies served with <picture>: avif or webp.
		'format'      => 'avif',
		// smaller, balanced or higher.
		'quality'     => 'balanced',
		// Serve the copies to visitors with <picture>.
		'serve'       => true,
		// New uploads: make copies, HEIC to JPEG, poster images, shrink oversized originals.
		'auto_modern' => true,
		'auto_heic'   => true,
		'auto_poster' => true,
		'resize'      => false,
		// Make compressed versions of the JPEG and PNG files (and every sub-size) and serve them instead of the
		// originals, which stay as they are. Asked on the welcome screen; off until the administrator says yes.
		'compress'    => false,
		// Leave camera data (EXIF, XMP, IPTC: GPS location, camera, dates) out of the compressed versions; the
		// colour profile stays.
		'strip_meta'  => true,
		// Who converts: auto (the server what it can, the browser the rest), browser, server or desktop.
		'engine'      => 'auto',
		// An administrator turned the server engine off entirely (no copies on upload, no bulk steps).
		'server_off'  => false,
	);

	/**
	 * The engines, in the order they are offered.
	 *
	 * @var string[]
	 */
	const ENGINES = array( 'auto', 'browser', 'server', 'desktop' );

	/**
	 * Encoder quality for each format and level (0-100, as the browser encoders take it).
	 *
	 * @var array<string, array<string, int>>
	 */
	const QUALITY = array(
		'avif' => array(
			'smaller'  => 45,
			'balanced' => 55,
			'higher'   => 68,
		),
		'webp' => array(
			'smaller'  => 70,
			'balanced' => 80,
			'higher'   => 90,
		),
	);

	/**
	 * Registers the setting for the settings form.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Registers the option with its sanitiser.
	 */
	public static function register() {
		register_setting(
			'converter_studio_settings',
			self::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::DEFAULTS,
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * All settings, with defaults for the missing ones.
	 *
	 * @return array<string, bool|string>
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return bool|string
	 */
	public static function get( $key ) {
		$all = self::all();
		if ( 'engine' === $key ) {
			// An engine another plugin added is forgotten while that plugin is off: Automatic stands in.
			return isset( $all['engine'] ) && in_array( $all['engine'], self::engines(), true ) ? $all['engine'] : 'auto';
		}
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Engines other plugins add (an add-on may add a conversion service), keyed by a short name, with
	 * what the engine choice shows for them and what the page needs to drive them:
	 * label, summary, pros, cons, available, reason, notes (as Admin::engine_options), tasks (the task types
	 * it takes) and working (what the page says while it works). The page drives such an engine like the
	 * server engine, through /server/work, which hands the step to the converter_studio_engine_work filter.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function extra_engines() {
		$extra = apply_filters( 'converter_studio_engines', array() );
		$clean = array();
		foreach ( is_array( $extra ) ? $extra : array() as $key => $engine ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z][a-z0-9_-]{1,23}$/', $key ) || in_array( $key, self::ENGINES, true ) || ! is_array( $engine ) ) {
				continue;
			}
			$clean[ $key ] = array(
				'label'     => isset( $engine['label'] ) ? (string) $engine['label'] : $key,
				'summary'   => isset( $engine['summary'] ) ? (string) $engine['summary'] : '',
				'pros'      => array_map( 'strval', isset( $engine['pros'] ) ? (array) $engine['pros'] : array() ),
				'cons'      => array_map( 'strval', isset( $engine['cons'] ) ? (array) $engine['cons'] : array() ),
				'available' => ! empty( $engine['available'] ),
				'reason'    => isset( $engine['reason'] ) ? (string) $engine['reason'] : '',
				'notes'     => array_map( 'strval', isset( $engine['notes'] ) ? (array) $engine['notes'] : array() ),
				'tasks'     => array_values( array_intersect( isset( $engine['tasks'] ) ? (array) $engine['tasks'] : array(), Queue::tasks() ) ),
				'working'   => isset( $engine['working'] ) ? (string) $engine['working'] : '',
			);
		}
		return $clean;
	}

	/**
	 * Every engine name: the four of this plugin and those other plugins add.
	 *
	 * @return string[]
	 */
	public static function engines() {
		return array_merge( self::ENGINES, array_keys( self::extra_engines() ) );
	}

	/**
	 * The MIME type of the copies.
	 *
	 * @return string
	 */
	public static function copy_mime() {
		return 'webp' === self::get( 'format' ) ? 'image/webp' : 'image/avif';
	}

	/**
	 * Encoder quality for the current format and level.
	 *
	 * @return int
	 */
	public static function quality() {
		$format = 'webp' === self::get( 'format' ) ? 'webp' : 'avif';
		$level  = (string) self::get( 'quality' );
		return isset( self::QUALITY[ $format ][ $level ] ) ? self::QUALITY[ $format ][ $level ] : self::QUALITY[ $format ]['balanced'];
	}

	/**
	 * Keeps only known keys with valid values. Unchecked boxes arrive as missing keys.
	 *
	 * @param mixed $input Submitted value.
	 * @return array<string, bool|string>
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = array(
			'format'  => isset( $input['format'] ) && 'webp' === $input['format'] ? 'webp' : 'avif',
			'quality' => isset( $input['quality'] ) && in_array( $input['quality'], array( 'smaller', 'balanced', 'higher' ), true ) ? $input['quality'] : 'balanced',
			'engine'  => isset( $input['engine'] ) && in_array( $input['engine'], self::engines(), true ) ? $input['engine'] : 'auto',
		);
		foreach ( array( 'serve', 'auto_modern', 'auto_heic', 'auto_poster', 'resize', 'compress', 'strip_meta', 'server_off' ) as $key ) {
			$clean[ $key ] = ! empty( $input[ $key ] );
		}
		if ( ! empty( $input['compress_seen'] ) ) {
			// The settings form shows the compression choice: saving it counts as the answer.
			Welcome::decided();
		}
		return $clean;
	}
}
