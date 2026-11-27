<?php
/**
 * The connection with the Converter Studio desktop app.
 *
 * A click on "Do it with the desktop app" makes a one-time pairing code (random, stored hashed, five
 * minutes, single use, bound to the user who clicked) and opens converter-studio://wp?api=…&code=…. The
 * app asks its user to allow the site, then trades the code for a token here. The token is long and
 * random, stored hashed, one per user and device, revocable in the settings, and forgotten after 90 days
 * without use. An app that already holds a token still sends a fresh code to start: the code proves that
 * the click came from this site's admin.
 *
 * The token authenticates only this plugin's own work routes. It is checked inside their permission
 * callbacks, which make its owner the current user for that request; it is never accepted through
 * `determine_current_user`, so the rest of the REST API (and wp-admin) does not know it.
 *
 * Codes and devices are user meta under this site's prefix, so on a network a token works on one site.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pairing codes, device tokens and the desktop app's runs.
 */
class Desktop {

	/**
	 * The header the app sends its token in (many hosts strip Authorization).
	 */
	const HEADER = 'X-Converter-Studio-Token';

	/**
	 * Pairing codes live this many seconds.
	 */
	const CODE_TTL = 300;

	/**
	 * A token not used for this many seconds (90 days) stops working.
	 */
	const TOKEN_TTL = 7776000;

	/**
	 * A run the app reported within this many seconds counts as still going.
	 */
	const ACTIVE = 90;

	/**
	 * The app's download page, shown when the link did not open it.
	 */
	const DOWNLOAD_URL = 'https://converter.studio/download';

	/**
	 * The user before a token request, put back when the route is done.
	 *
	 * @var int|null
	 */
	private static $previous_user = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		// The token's user is the current user only while one of this plugin's routes runs.
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'forget_user' ), 10, 1 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'forget_user' ), PHP_INT_MAX, 1 );
		add_action( 'admin_post_converter_studio_disconnect', array( __CLASS__, 'disconnect_form' ) );
	}

	/**
	 * User meta key of the pairing code, under this site's prefix.
	 *
	 * @return string
	 */
	private static function code_key() {
		global $wpdb;
		return $wpdb->get_blog_prefix() . 'converter_studio_pair_code';
	}

	/**
	 * User meta key of one device's token record ('' for its prefix).
	 *
	 * @param string $device Device ID.
	 * @return string
	 */
	private static function device_key( $device ) {
		global $wpdb;
		return $wpdb->get_blog_prefix() . 'converter_studio_device_' . $device;
	}

	/**
	 * Makes a pairing code for a user. An earlier code of the same user stops working.
	 *
	 * @param int $user_id User.
	 * @return string The code (only its hash is stored).
	 */
	public static function create_code( $user_id ) {
		$code = bin2hex( random_bytes( 16 ) );
		delete_user_meta( $user_id, self::code_key() );
		add_user_meta( $user_id, self::code_key(), ( time() + self::CODE_TTL ) . ':' . hash( 'sha256', $code ) );
		return $code;
	}

	/**
	 * The user a valid pairing code was made for, without using it up (0 when it is unknown or expired).
	 *
	 * @param string $code Code.
	 * @return int
	 */
	public static function code_user( $code ) {
		global $wpdb;
		if ( ! is_string( $code ) || ! preg_match( '/^[a-f0-9]{32}$/', $code ) ) {
			return 0;
		}
		$hash = hash( 'sha256', $code );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A few live rows; the code's user is not known yet.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", self::code_key() ) );
		foreach ( $rows as $row ) {
			$parts = explode( ':', (string) $row->meta_value, 2 );
			if ( (int) $parts[0] >= time() && isset( $parts[1] ) && hash_equals( $parts[1], $hash ) ) {
				return (int) $row->user_id;
			}
		}
		return 0;
	}

	/**
	 * Uses up a pairing code: the user it was made for, or 0 when it is unknown, expired or already used.
	 * The row is deleted by its ID and only the request that deletes it wins, so a code works once even
	 * when two requests bring it at the same moment. Expired codes are cleared on the way.
	 *
	 * @param string $code Code.
	 * @return int
	 */
	public static function use_code( $code ) {
		global $wpdb;
		if ( ! is_string( $code ) || ! preg_match( '/^[a-f0-9]{32}$/', $code ) ) {
			return 0;
		}
		$hash = hash( 'sha256', $code );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A few live rows; the code's user is not known yet.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT umeta_id, user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", self::code_key() ) );
		$user = 0;
		foreach ( $rows as $row ) {
			$parts   = explode( ':', (string) $row->meta_value, 2 );
			$expired = (int) $parts[0] < time();
			$match   = isset( $parts[1] ) && hash_equals( $parts[1], $hash );
			if ( ! $expired && ! $match ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deleting by row ID is what makes the code single use.
			$deleted = $wpdb->delete( $wpdb->usermeta, array( 'umeta_id' => (int) $row->umeta_id ), array( '%d' ) );
			wp_cache_delete( (int) $row->user_id, 'user_meta' );
			if ( $match && ! $expired && 1 === $deleted ) {
				$user = (int) $row->user_id;
			}
		}
		return $user;
	}

	/**
	 * Makes a token for a user's device. The app sends its own random installation ID (`client`): a new
	 * pairing of the same installation as the same user replaces that device's earlier token, so records
	 * do not pile up.
	 *
	 * @param int    $user_id  User.
	 * @param string $name     The computer's name, as the app gives it.
	 * @param string $platform windows, mac or linux.
	 * @param string $client   The app installation's random ID ('' when it sent none).
	 * @return array{token: string, device: string}
	 */
	public static function create_device( $user_id, $name, $platform, $client = '' ) {
		if ( '' !== $client ) {
			foreach ( self::devices( $user_id ) as $item ) {
				if ( $item['client'] === $client ) {
					delete_user_meta( $user_id, self::device_key( $item['id'] ) );
				}
			}
		}
		$device = bin2hex( random_bytes( 8 ) );
		$secret = bin2hex( random_bytes( 32 ) );
		add_user_meta(
			$user_id,
			self::device_key( $device ),
			array(
				'hash'     => hash( 'sha256', $secret ),
				'name'     => $name,
				'platform' => $platform,
				'client'   => $client,
				'created'  => time(),
				'seen'     => time(),
				'run'      => array(),
			),
			true
		);
		return array(
			'token'  => $device . '.' . $secret,
			'device' => $device,
		);
	}

	/**
	 * The device a token belongs to, or null when it is unknown, revoked or unused for too long.
	 *
	 * @param string $token Token.
	 * @return array{id: string, user: int, record: array<string, mixed>}|null
	 */
	public static function find( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^([a-f0-9]{16})\.([a-f0-9]{64})$/', $token, $parts ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One indexed lookup; the user is what it finds.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s LIMIT 1", self::device_key( $parts[1] ) ) );
		if ( ! $row ) {
			return null;
		}
		$record = maybe_unserialize( $row->meta_value );
		if ( ! is_array( $record ) || empty( $record['hash'] ) || ! hash_equals( (string) $record['hash'], hash( 'sha256', $parts[2] ) ) ) {
			return null;
		}
		if ( (int) $record['seen'] < time() - self::TOKEN_TTL ) {
			delete_user_meta( (int) $row->user_id, self::device_key( $parts[1] ) );
			return null;
		}
		if ( ! get_userdata( (int) $row->user_id ) ) {
			return null;
		}
		return array(
			'id'     => $parts[1],
			'user'   => (int) $row->user_id,
			'record' => $record,
		);
	}

	/**
	 * Whether a request carries a desktop token.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function has_token( $request ) {
		return '' !== (string) $request->get_header( self::HEADER );
	}

	/**
	 * Checks the request's token and makes its owner the current user for this request. Called only from
	 * the permission callbacks of this plugin's work routes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{id: string, user: int, record: array<string, mixed>}|null The device.
	 */
	public static function authenticate( $request ) {
		$device = self::find( (string) $request->get_header( self::HEADER ) );
		if ( ! $device ) {
			return null;
		}
		if ( null === self::$previous_user ) {
			self::$previous_user = get_current_user_id();
		}
		wp_set_current_user( $device['user'] );
		self::touch( $device );
		return $device;
	}

	/**
	 * Puts back the user from before a token request (after the route ran, and after the response's own
	 * checks, which call the permission callbacks again).
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public static function forget_user( $response ) {
		if ( null !== self::$previous_user ) {
			wp_set_current_user( self::$previous_user );
			self::$previous_user = null;
		}
		return $response;
	}

	/**
	 * Records that a device was seen (at most every 15 seconds), and what its run is doing. Only an existing
	 * row of the same token is updated: when the device was disconnected while this request ran, its row is
	 * gone and nothing is written, so a disconnected device never comes back. (update_user_meta() would add
	 * the row again.)
	 *
	 * @param array{id: string, user: int, record: array<string, mixed>} $device Device.
	 * @param array<string, mixed>|null                                  $run    The run's state, when it reports one.
	 */
	public static function touch( $device, $run = null ) {
		global $wpdb;
		$record = $device['record'];
		if ( null === $run && time() - (int) $record['seen'] < 15 ) {
			return;
		}
		$record['seen'] = time();
		if ( null !== $run ) {
			$record['run'] = $run;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- An update of the row only while it exists; the cache is cleared below.
		$updated = $wpdb->update(
			$wpdb->usermeta,
			array( 'meta_value' => maybe_serialize( $record ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
			array(
				'user_id'  => (int) $device['user'],
				'meta_key' => self::device_key( $device['id'] ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- As above.
			)
		);
		if ( $updated ) {
			wp_cache_delete( (int) $device['user'], 'user_meta' );
		}
	}

	/**
	 * Every device of this site (or of one user), newest first.
	 *
	 * @param int $user_id Only this user's (0: everyone's).
	 * @return array<int, array{id: string, user: int, name: string, platform: string, client: string, created: int, seen: int, run: array<string, mixed>}>
	 */
	public static function devices( $user_id = 0 ) {
		global $wpdb;
		$prefix = self::device_key( '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The list of connected apps; a handful of rows.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$record = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $record ) || ( $user_id && (int) $row->user_id !== $user_id ) ) {
				continue;
			}
			// Unused for too long: its token no longer works (find()), so it is not listed either.
			if ( ! isset( $record['seen'] ) || (int) $record['seen'] < time() - self::TOKEN_TTL ) {
				delete_user_meta( (int) $row->user_id, (string) $row->meta_key );
				continue;
			}
			$out[] = array(
				'id'       => substr( (string) $row->meta_key, strlen( $prefix ) ),
				'user'     => (int) $row->user_id,
				'name'     => isset( $record['name'] ) ? (string) $record['name'] : '',
				'platform' => isset( $record['platform'] ) ? (string) $record['platform'] : '',
				'client'   => isset( $record['client'] ) ? (string) $record['client'] : '',
				'created'  => isset( $record['created'] ) ? (int) $record['created'] : 0,
				'seen'     => isset( $record['seen'] ) ? (int) $record['seen'] : 0,
				'run'      => isset( $record['run'] ) && is_array( $record['run'] ) ? $record['run'] : array(),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['seen'] - $a['seen'];
			}
		);
		return $out;
	}

	/**
	 * Disconnects a device: its token stops working at once.
	 *
	 * @param string $device Device ID.
	 * @return bool Whether it existed (and the current user may remove it).
	 */
	public static function revoke( $device ) {
		if ( ! is_string( $device ) || ! preg_match( '/^[a-f0-9]{16}$/', $device ) ) {
			return false;
		}
		foreach ( self::devices() as $item ) {
			if ( $item['id'] === $device && ( current_user_can( 'manage_options' ) || get_current_user_id() === $item['user'] ) ) {
				return delete_user_meta( $item['user'], self::device_key( $device ) );
			}
		}
		return false;
	}

	/**
	 * Runs the page shows: apps of this user (all users' for administrators) that reported within the last
	 * ten minutes. `active` is a run still going.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function runs() {
		$out = array();
		foreach ( self::devices( current_user_can( 'manage_options' ) ? 0 : get_current_user_id() ) as $device ) {
			$run = $device['run'];
			if ( empty( $run['time'] ) || (int) $device['seen'] < time() - 600 ) {
				continue;
			}
			$state = isset( $run['state'] ) ? (string) $run['state'] : '';
			$out[] = array(
				'name'   => $device['name'],
				'seen'   => max( 0, time() - (int) $device['seen'] ),
				'state'  => $state,
				'done'   => isset( $run['done'] ) ? (int) $run['done'] : 0,
				'failed' => isset( $run['failed'] ) ? (int) $run['failed'] : 0,
				'active' => in_array( $state, array( 'running', 'paused' ), true ) && (int) $device['seen'] >= time() - self::ACTIVE,
			);
		}
		return $out;
	}

	/**
	 * Whether a desktop app is working through the queue now (the browser on the page then leaves the work
	 * to it).
	 *
	 * @return bool
	 */
	public static function working() {
		foreach ( self::runs() as $run ) {
			if ( $run['active'] && 'running' === $run['state'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the app shows and needs about the site.
	 *
	 * @param int $user_id The connected user (0: the current user).
	 * @return array<string, mixed>
	 */
	public static function site( $user_id = 0 ) {
		$user = $user_id ? get_userdata( $user_id ) : wp_get_current_user();
		return array(
			'name'      => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'host'      => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'user'      => $user ? $user->display_name : '',
			'maxUpload' => (int) wp_max_upload_size(),
			'maxFiles'  => max( 1, (int) ini_get( 'max_file_uploads' ) ),
			'version'   => CONVERTER_STUDIO_VERSION,
			// The task types this site does now (an add-on's too): the app takes only those it also knows.
			'tasks'     => Admin::available_tasks(),
		);
	}

	/**
	 * Whether the app may connect to a REST root: HTTPS, or HTTP on this computer (localhost, 127.0.0.1,
	 * ::1) for testing. The app refuses anything else, so the page says so instead of opening it.
	 *
	 * @param string $url REST root.
	 * @return bool
	 */
	public static function secure_root( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === strtolower( $parts['scheme'] ) ) {
			return true;
		}
		return 'http' === strtolower( $parts['scheme'] ) && in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true );
	}

	/**
	 * The link that opens the desktop app for this site.
	 *
	 * @param string $code Pairing code.
	 * @return string
	 */
	public static function link( $code ) {
		return 'converter-studio://wp?api=' . rawurlencode( rest_url( Rest::NS ) ) . '&code=' . $code;
	}

	/**
	 * "Disconnect" in the settings (a plain form, so it works without JavaScript).
	 */
	public static function disconnect_form() {
		check_admin_referer( 'converter_studio_disconnect' );
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'converter-studio' ), 403 );
		}
		$device = isset( $_POST['device'] ) ? sanitize_key( wp_unslash( $_POST['device'] ) ) : '';
		$done   = self::revoke( $device );
		$back   = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'cvs-disconnected', $done ? '1' : '0', $back ? $back : Admin::url() ) );
		exit;
	}
}
