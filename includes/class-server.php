<?php
/**
 * "This server": the same tasks done by the web server itself, with WordPress' image editor (GD or
 * Imagick). This plugin does images only here. An add-on may have the server engine do more task types
 * (converter_studio_server_tasks): they are claimed through the same queue and run through the add-on
 * (converter_studio_server_task), one per request.
 *
 * Free does server work only when someone starts or watches it: copies of a new upload while it uploads
 * (a few seconds at most; the rest goes to the queue), and bulk runs while the plugin's page is open, which
 * calls work() through REST in steps of about 20 seconds. Each step takes tasks one at a time through the
 * same queue as the browser and the desktop app (atomic claims, leases, attempts, failure codes). There is
 * no background processing here: a separate plugin may call work() from its own schedule.
 *
 * Every deadline counts from the start of the request (REQUEST_TIME_FLOAT), not from when this code began,
 * and stays well inside PHP's max_execution_time and common proxy time-outs.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The server engine.
 */
class Server {

	/**
	 * Seconds one bulk step takes tasks before it reports back to the page.
	 */
	const BUDGET = 20;

	/**
	 * Seconds a new upload may spend on its copies before the rest goes to the queue.
	 */
	const UPLOAD_BUDGET = 8;

	/**
	 * Seconds one request may run in all (under the 60 s many proxies and FastCGI set).
	 */
	const REQUEST_LIMIT = 55;

	/**
	 * During an upload, only files up to this many pixels get their copy at once (WordPress' sub-sizes
	 * up to 2048 × 1536); a larger main image is left to the queue, as one AVIF of it can take seconds.
	 */
	const UPLOAD_MAX_PIXELS = 3200000;

	/**
	 * At most this many bulk steps run at the same time on the site (two open pages, two engines).
	 */
	const SLOTS = 2;

	/**
	 * Failures another engine may not have: in Automatic the server gives such a task back to the browser
	 * (or the desktop app) instead of failing it. Add-ons add theirs; see soft_failures().
	 *
	 * @var string[]
	 */
	const SOFT_FAILURES = array( 'decode', 'encode', 'heic_unsupported', 'video_decode', 'memory', 'timeout' );

	/**
	 * Quality of resized originals (WordPress' own default for JPEG) and of JPEGs made from HEIC photos,
	 * as in the browser engine.
	 */
	const RESIZE_QUALITY = 82;
	const HEIC_QUALITY   = 90;

	/**
	 * The task this request is working on, for the shutdown handler (out of memory, out of time).
	 *
	 * @var array{id: int, task: string}|null
	 */
	private static $current = null;

	/**
	 * Whether the shutdown handler is registered.
	 *
	 * @var bool
	 */
	private static $guarded = false;

	/**
	 * The bulk slot this request holds ('' when none).
	 *
	 * @var string
	 */
	private static $slot = '';

	/**
	 * Image capabilities, once per request.
	 *
	 * @var array<string, bool>|null
	 */
	private static $caps = null;

	/**
	 * Hooks: copies of new uploads while they upload.
	 */
	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_upload' ), 30, 2 );
	}

	/**
	 * Whether an administrator turned the server engine off in the settings.
	 *
	 * @return bool
	 */
	public static function off() {
		return (bool) Settings::get( 'server_off' );
	}

	/**
	 * What this server's image library can do. Runs no program.
	 *
	 * @return array{avif: bool, webp: bool, heic: bool, images: bool}
	 */
	public static function capabilities() {
		if ( null === self::$caps ) {
			self::$caps = array(
				'avif'   => wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) ),
				'webp'   => wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ),
				'heic'   => wp_image_editor_supports( array( 'mime_type' => 'image/heic' ) ),
				'images' => wp_image_editor_supports( array( 'mime_type' => 'image/jpeg' ) ),
			);
		}
		return self::$caps;
	}

	/**
	 * Whether the server can make copies in the format chosen in the settings (what "This server" is
	 * mostly for).
	 *
	 * @return bool
	 */
	public static function makes_copies() {
		if ( self::off() ) {
			return false;
		}
		$caps = self::capabilities();
		return 'image/avif' === Settings::copy_mime() ? $caps['avif'] : $caps['webp'];
	}

	/**
	 * The image tasks this server does now.
	 *
	 * @return string[]
	 */
	public static function image_tasks() {
		if ( self::off() ) {
			return array();
		}
		$caps  = self::capabilities();
		$tasks = array();
		if ( $caps['heic'] && $caps['images'] ) {
			$tasks[] = 'heic';
		}
		if ( $caps['images'] ) {
			$tasks[] = 'resize';
		}
		if ( self::makes_copies() ) {
			$tasks[] = 'modern';
		}
		if ( $caps['images'] ) {
			// JPEGs with either editor, PNGs with Imagick; the rest is left to the browser (compress()).
			$tasks[] = 'compress';
		}
		return $tasks;
	}

	/**
	 * Task types add-ons have this server do now, with the seconds one run of each needs: such a task is
	 * taken only while the request has that much time left, and at most one per request.
	 *
	 * @return array<string, int>
	 */
	public static function addon_tasks() {
		if ( self::off() ) {
			return array();
		}
		/**
		 * Task types of an add-on that the server engine does now (the add-on decides whether it can: its
		 * own settings, the programs it needs), with the seconds a request needs left for one run. The
		 * engine runs them through converter_studio_server_task. The image tasks this engine does itself
		 * cannot be taken over.
		 *
		 * @param array<string, int> $tasks Task type => seconds.
		 */
		$extra = apply_filters( 'converter_studio_server_tasks', array() );
		$known = array_diff( Queue::tasks(), array( 'heic', 'resize', 'modern', 'compress' ) );
		$out   = array();
		foreach ( is_array( $extra ) ? $extra : array() as $task => $seconds ) {
			if ( is_string( $task ) && in_array( $task, $known, true ) && (int) $seconds > 0 ) {
				$out[ $task ] = min( self::REQUEST_LIMIT, (int) $seconds );
			}
		}
		return $out;
	}

	/**
	 * The tasks this server does now.
	 *
	 * @return string[]
	 */
	public static function tasks() {
		return array_merge( self::image_tasks(), array_keys( self::addon_tasks() ) );
	}

	/**
	 * Failures that hand a task to the browser in Automatic: SOFT_FAILURES and those add-ons register.
	 *
	 * @return string[]
	 */
	public static function soft_failures() {
		/**
		 * Failure reasons of an add-on's server tasks that another engine may not have: in Automatic the
		 * task goes to the browser (or the desktop app) instead of failing.
		 *
		 * @param string[] $codes Reasons.
		 */
		$extra = apply_filters( 'converter_studio_soft_failures', array() );
		return array_values( array_unique( array_merge( self::SOFT_FAILURES, array_intersect( Queue::fail_codes(), is_array( $extra ) ? $extra : array() ) ) ) );
	}

	/**
	 * What the admin page needs to know about the server engine.
	 *
	 * @return array<string, mixed>
	 */
	public static function status() {
		$caps = self::capabilities();
		return array(
			'off'    => self::off(),
			'tasks'  => self::tasks(),
			'copies' => self::makes_copies(),
			'avif'   => $caps['avif'],
			'webp'   => $caps['webp'],
			'heic'   => $caps['heic'],
		);
	}

	/**
	 * When this request started (the web server's own clock when it gives one).
	 *
	 * @return float
	 */
	private static function started() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A number the web server sets.
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0;
		$start = $start > 0 && $start <= microtime( true ) ? $start : microtime( true );
		if ( 0 === (int) ini_get( 'max_execution_time' ) ) {
			/**
			 * Where PHP has no time limit (WP-CLI, a worker run from the command line): when the time budget
			 * of the next work() calls starts. A caller that works through the queue step by step in one long
			 * process starts each step's budget anew; otherwise every step would run out of time
			 * REQUEST_LIMIT seconds after the process started. Not asked in a web request.
			 *
			 * @param float $start Unix time with microseconds: when the process started.
			 */
			$budget = (float) apply_filters( 'converter_studio_budget_start', $start );
			if ( $budget > 0 && $budget <= microtime( true ) ) {
				$start = $budget;
			}
		}
		return $start;
	}

	/**
	 * When this request must be done: REQUEST_LIMIT seconds after it started, and 8 seconds inside PHP's
	 * max_execution_time (microtime).
	 *
	 * @return float
	 */
	public static function request_end() {
		$limit = (int) ini_get( 'max_execution_time' );
		$total = $limit > 0 ? min( self::REQUEST_LIMIT, $limit - 8 ) : self::REQUEST_LIMIT;
		return self::started() + max( 2, $total );
	}

	/**
	 * Works through the queue on this server for up to $seconds, one task at a time: what the plugin's page
	 * calls in a loop while it is open. Public so that another plugin can call it from its own schedule
	 * (it runs as the current user: each attachment's edit_post check applies), for every task type this
	 * server does or only some.
	 *
	 * @param int           $seconds Time budget for taking tasks (kept inside the request's limits).
	 * @param string        $engine  The engine the page uses: in auto, failures the browser may not have give
	 *                               the task back instead of failing it.
	 * @param string[]|null $only    Only these task types (null: every type this server does now).
	 * @return array{done: int, failed: int, left: int, more: bool, busy: bool, items: array<int, array<string, mixed>>}
	 */
	public static function work( $seconds = self::BUDGET, $engine = 'server', $only = null ) {
		$result = array(
			'done'   => 0,
			'failed' => 0,
			'left'   => 0,
			'more'   => false,
			'busy'   => false,
			'items'  => array(),
		);
		$images = self::image_tasks();
		$addons = self::addon_tasks();
		if ( is_array( $only ) ) {
			$images = array_values( array_intersect( $images, $only ) );
			$addons = array_intersect_key( $addons, array_flip( $only ) );
		}
		if ( ! $images && ! $addons ) {
			return $result;
		}
		if ( ! self::take_slot() ) {
			// Two steps already run on this site: the page waits and asks again.
			$result['busy'] = true;
			$result['more'] = true;
			return $result;
		}
		self::guard();
		self::sweep();
		try {
			$hard = self::request_end();
			$end  = min( microtime( true ) + $seconds, $hard - 5 );
			for ( ;; ) {
				$now = microtime( true );
				if ( $now >= $end ) {
					$result['more'] = true;
					break;
				}
				// An add-on's task is taken only while the request still has room for a whole run of it.
				$room = array();
				foreach ( $addons as $task => $needed ) {
					if ( $hard - $now >= $needed ) {
						$room[] = $task;
					}
				}
				$claims = Queue::claim( array_merge( $images, $room ), 1, true, 'server' );
				if ( ! $claims ) {
					// Add-on tasks left for a fresh request.
					$result['more'] = self::waiting( array_diff( array_keys( $addons ), $room ) );
					break;
				}
				$id   = $claims[0]['id'];
				$task = $claims[0]['task'];
				$job  = Jobs::describe( $id, $task );
				if ( null === $job ) {
					Queue::remove( $id, $task );
					continue;
				}
				if ( ! empty( $job['missing'] ) ) {
					Queue::fail( $id, $task, 'missing' );
					++$result['failed'];
					continue;
				}
				$outcome = self::run_task( $id, $task, $end, $hard, $engine );
				$item    = array(
					'id'      => $id,
					'task'    => $task,
					'title'   => $job['title'],
					'outcome' => $outcome,
				);
				if ( 'done' === $outcome ) {
					Queue::remove( $id, $task );
					Queue::clear_failure( $id, $task );
					++$result['done'];
				} elseif ( 'partial' === $outcome ) {
					// Out of time in the middle of an image's sizes: what is made is kept, the rest is next.
					Queue::release( $id, $task );
					$result['more'] = true;
				} elseif ( 'released' === $outcome ) {
					// Too long for one request: left to the browser or the desktop app.
					Queue::skip_on_server( $id, $task );
					Queue::release( $id, $task );
				} elseif ( 'auto' === $engine && in_array( $outcome, self::soft_failures(), true ) ) {
					// This server's library could not, the browser may: it gets the task.
					Queue::skip_on_server( $id, $task );
					Queue::release( $id, $task );
					$item['outcome'] = 'released';
				} else {
					Queue::fail( $id, $task, $outcome );
					++$result['failed'];
				}
				$result['items'][] = $item;
				if ( isset( $addons[ $task ] ) ) {
					// One add-on task per request: the next one gets a fresh time budget.
					$result['more'] = true;
					break;
				}
			}
		} finally {
			self::give_slot();
		}
		$result['left'] = Queue::total();
		return $result;
	}

	/**
	 * Whether tasks of these types are queued (for "more").
	 *
	 * @param string[] $tasks Task types.
	 * @return bool
	 */
	private static function waiting( $tasks ) {
		if ( ! $tasks ) {
			return false;
		}
		$counts = Queue::counts()['queued'];
		foreach ( $tasks as $task ) {
			if ( ! empty( $counts[ $task ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Takes one of the site's SLOTS bulk slots (an option row inserted atomically, as the claim lock is). A
	 * slot older than a request can live is broken.
	 *
	 * @return bool
	 */
	private static function take_slot() {
		global $wpdb;
		for ( $n = 0; $n < self::SLOTS; $n++ ) {
			$name = 'converter_studio_server_slot_' . $n;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic mutex; the option API would read through caches.
			$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( $since && $since < time() - self::REQUEST_LIMIT - 30 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, (string) $since ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
			if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, (string) time() ) ) ) {
				self::$slot = $name;
				return true;
			}
		}
		return false;
	}

	/**
	 * Gives the bulk slot back.
	 */
	private static function give_slot() {
		global $wpdb;
		if ( '' === self::$slot ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See take_slot().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::$slot ) );
		self::$slot = '';
	}

	/**
	 * Fails the task this request was doing when PHP stops it (out of memory, out of time): the queue gets
	 * a fixed code instead of a task that waits out its lease and is tried twice more. The bulk slot is given
	 * back too.
	 */
	private static function guard() {
		if ( self::$guarded ) {
			return;
		}
		self::$guarded = true;
		register_shutdown_function(
			static function () {
				self::give_slot();
				if ( null === self::$current ) {
					return;
				}
				$error   = error_get_last();
				$message = $error ? (string) $error['message'] : '';
				$code    = false !== strpos( $message, 'Maximum execution time' ) ? 'timeout' : ( false !== strpos( $message, 'memory' ) ? 'memory' : 'other' );
				Queue::fail( self::$current['id'], self::$current['task'], $code );
				self::$current = null;
			}
		);
	}

	/**
	 * Deletes the temporary files that a stopped request left behind (older than an hour), only in this
	 * site's own temporary folder (temp_dir()).
	 */
	private static function sweep() {
		foreach ( (array) glob( self::temp_dir() . '/*' ) as $path ) {
			if ( is_string( $path ) && is_file( $path ) && filemtime( $path ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Does one task.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 * @param float  $end  When the step's time to take tasks is up (microtime).
	 * @param float  $hard When the request must be done (microtime).
	 * @param string $engine The page's engine (auto: what this server cannot do is left to the browser).
	 * @return string done, partial (time ran out), released (too long for the server), or a failure code.
	 */
	private static function run_task( $id, $task, $end, $hard, $engine = 'server' ) {
		self::$current = array(
			'id'   => $id,
			'task' => $task,
		);
		wp_raise_memory_limit( 'image' );
		try {
			switch ( $task ) {
				case 'modern':
					return self::modern( $id, $end, 0 );
				case 'resize':
					return self::resize( $id );
				case 'compress':
					return self::compress( $id, $end, $engine );
				case 'heic':
					return self::heic( $id );
			}
			/**
			 * Does one of an add-on's server tasks (converter_studio_server_tasks) on this server, within the
			 * request's time.
			 *
			 * @param string|null $outcome Null until the add-on answers: done, released (too long for one
			 *                             request: left to the browser or the desktop app) or a failure
			 *                             reason.
			 * @param string      $task    Task type.
			 * @param int         $id      Attachment ID (a claimed task).
			 * @param float       $hard    When the request must be done (microtime).
			 */
			$outcome = apply_filters( 'converter_studio_server_task', null, $task, $id, $hard );
			return is_string( $outcome ) && '' !== $outcome ? $outcome : 'other';
		} catch ( \Throwable $error ) {
			return 'other';
		} finally {
			self::$current = null;
		}
	}

	/**
	 * Copies of a new upload while it uploads: the sub-sizes up to UPLOAD_MAX_PIXELS, within UPLOAD_BUDGET
	 * seconds and the request's own limits. Whatever is not done stays in the queue for the page. Only with
	 * the engine set to Automatic or This server, and never a program: images only.
	 *
	 * @param mixed $meta Metadata being generated.
	 * @param int   $id   Attachment ID.
	 * @return mixed
	 */
	public static function on_upload( $meta, $id ) {
		$id = (int) $id;
		if ( ! in_array( Settings::get( 'engine' ), array( 'auto', 'server' ), true ) || ! in_array( 'modern', Queue::tasks_of( $id ), true ) || ! self::makes_copies() ) {
			return $meta;
		}
		self::guard();
		// A poster made during an add-on's server task comes through here too: that task stays the one to fail.
		$outer         = self::$current;
		self::$current = array(
			'id'   => $id,
			'task' => 'modern',
		);
		wp_raise_memory_limit( 'image' );
		try {
			$outcome = self::modern( $id, min( microtime( true ) + self::UPLOAD_BUDGET, self::request_end() - 5 ), self::UPLOAD_MAX_PIXELS );
		} catch ( \Throwable $error ) {
			$outcome = 'other';
		}
		self::$current = $outer;
		if ( 'done' === $outcome ) {
			Queue::remove( $id, 'modern' );
			Queue::clear_failure( $id, 'modern' );
		} elseif ( 'auto' === Settings::get( 'engine' ) && in_array( $outcome, self::soft_failures(), true ) ) {
			// The browser gets it: the server does not try it again.
			Queue::skip_on_server( $id, 'modern' );
		}
		return $meta;
	}

	/**
	 * This site's own folder in WordPress' temporary folder, made when first needed. Its name carries a value
	 * made from the site's secret keys and its ID in a network, so no other site (on the same server or in the
	 * same network) shares it, and the hourly clean-up never touches another site's files.
	 *
	 * @return string Path, without a trailing slash.
	 */
	public static function temp_dir() {
		$dir = trailingslashit( get_temp_dir() ) . 'converter-studio-' . substr( wp_hash( 'converter-studio-temp-' . get_current_blog_id() ), 0, 16 );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		return wp_normalize_path( $dir );
	}

	/**
	 * A new temporary file name in temp_dir(), random and unused, with an extension (WordPress' image editor
	 * picks the format by it). Nothing is written until the caller writes it.
	 *
	 * @param string $extension Extension.
	 * @return string
	 */
	public static function temp_file( $extension ) {
		$dir = self::temp_dir();
		return $dir . '/' . wp_unique_filename( $dir, 'job-' . wp_generate_password( 16, false ) . '.' . sanitize_key( $extension ) );
	}

	/**
	 * Saves in exactly the format asked for: plugins that change WordPress' output formats (Performance
	 * Lab's Modern Image Formats turns JPEGs into AVIF or WebP) are set aside for this save. Public for
	 * engines other plugins add.
	 *
	 * @param \WP_Image_Editor $editor Editor.
	 * @param string           $path   File.
	 * @param string           $mime   Format.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function save( $editor, $path, $mime ) {
		add_filter( 'image_editor_output_format', array( __CLASS__, 'exact_format' ), PHP_INT_MAX );
		try {
			return $editor->save( $path, $mime );
		} finally {
			remove_filter( 'image_editor_output_format', array( __CLASS__, 'exact_format' ), PHP_INT_MAX );
		}
	}

	/**
	 * The `image_editor_output_format` filter while save() runs: no format is changed into another.
	 *
	 * @return array<string, string>
	 */
	public static function exact_format() {
		return array();
	}

	/**
	 * Seconds a file of this many pixels is expected to take to encode, from what this request measured
	 * (a cautious guess before the first one).
	 *
	 * @param int   $pixels Pixels.
	 * @param float $rate   Seconds per megapixel measured so far (0: none yet).
	 * @return float
	 */
	private static function estimate( $pixels, $rate ) {
		$guess = 'image/avif' === Settings::copy_mime() ? 2.0 : 0.5;
		return ( $pixels / 1000000 ) * ( $rate > 0 ? $rate : $guess );
	}

	/**
	 * AVIF or WebP copies of an image's files, the same rules as the browser: each file on its own at the
	 * quality of the settings, no copy larger than its original, animated images left alone. Smaller files
	 * go first; a file whose expected time does not fit before $end is left for later.
	 *
	 * @param int   $id         Attachment ID.
	 * @param float $end        When to stop (microtime); what is made by then is stored.
	 * @param int   $max_pixels Files above this many pixels are left for later (0: no limit).
	 * @return string done, partial or a failure code.
	 */
	private static function modern( $id, $end, $max_pixels ) {
		if ( ! Media::can_have_copies( $id ) ) {
			return 'done';
		}
		Copies::adopt_from_siblings( $id );
		$mime  = Settings::copy_mime();
		$files = Copies::missing( $id );
		if ( ! $files ) {
			return 'done';
		}
		$source_mime = Media::file_mime( $id );
		$main        = get_attached_file( $id );
		if ( in_array( $source_mime, array( 'image/gif', 'image/png', 'image/webp' ), true ) && $main && self::is_animated( $main ) ) {
			$stored = Jobs::complete_modern( $id, array( 'animated' => true ), array() );
			return is_wp_error( $stored ) ? 'other' : 'done';
		}
		usort(
			$files,
			static function ( $a, $b ) {
				return $a['width'] * $a['height'] - $b['width'] * $b['height'];
			}
		);
		$extension = Copies::EXTENSIONS[ $mime ];
		$made      = array();
		$skipped   = array();
		$errors    = 0;
		$partial   = false;
		$rate      = 0.0;
		foreach ( $files as $file ) {
			$pixels = max( 1, $file['width'] * $file['height'] );
			if ( ( $max_pixels && $pixels > $max_pixels ) || microtime( true ) + self::estimate( $pixels, $rate ) >= $end ) {
				$partial = true;
				break;
			}
			$began  = microtime( true );
			$editor = wp_get_image_editor( $file['path'] );
			if ( is_wp_error( $editor ) ) {
				$skipped[ $file['key'] ] = 'decode';
				++$errors;
				continue;
			}
			if ( 'image/jpeg' === $source_mime ) {
				$editor->maybe_exif_rotate();
			} elseif ( $editor instanceof \WP_Image_Editor_GD && in_array( $source_mime, array( 'image/gif', 'image/png' ), true ) ) {
				// GD keeps GIFs and 8-bit PNGs as palette images, which imagewebp() and imageavif() refuse;
				// a crop to the full size makes a true-colour copy (with its transparency).
				$size = $editor->get_size();
				$editor->crop( 0, 0, (int) $size['width'], (int) $size['height'] );
			}
			$editor->set_quality( Settings::quality() );
			$saved = self::save( $editor, self::temp_file( $extension ), $mime );
			if ( $pixels >= 200000 ) {
				// Small files are mostly start-up time; the rate comes from the latest file of some size.
				$rate = ( microtime( true ) - $began ) / ( $pixels / 1000000 );
			}
			if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_file( $saved['path'] ) ) {
				$skipped[ $file['key'] ] = 'encode';
				++$errors;
				continue;
			}
			if ( (int) filesize( $saved['path'] ) >= $file['bytes'] ) {
				wp_delete_file( $saved['path'] );
				$skipped[ $file['key'] ] = 'larger';
				continue;
			}
			$made[ $file['key'] ] = $saved['path'];
		}
		if ( ! $made && ! $skipped ) {
			return $partial ? 'partial' : 'done';
		}
		if ( ! $made && $errors && count( $files ) === $errors ) {
			// Every file failing points at the image or the server's library, not at single sizes.
			return array_values( $skipped )[0];
		}
		$stored = Copies::save( $id, $mime, $made, $skipped, false );
		foreach ( $made as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
		if ( is_wp_error( $stored ) ) {
			return 'upload';
		}
		return $partial ? 'partial' : 'done';
	}

	/**
	 * An oversized original → the same format at the big-image threshold.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private static function resize( $id ) {
		$job = Jobs::describe( $id, 'resize' );
		if ( null === $job ) {
			return 'done';
		}
		$file = (string) get_attached_file( $id );
		if ( self::is_animated( $file ) ) {
			$stored = Jobs::complete_resize( $id, '', true );
			return is_wp_error( $stored ) ? 'other' : 'done';
		}
		$extension = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		);
		if ( ! isset( $extension[ $job['mime'] ] ) ) {
			return 'decode';
		}
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return 'decode';
		}
		if ( 'image/jpeg' === $job['mime'] ) {
			$editor->maybe_exif_rotate();
		}
		if ( is_wp_error( $editor->resize( (int) $job['max'], (int) $job['max'], false ) ) ) {
			return 'encode';
		}
		$editor->set_quality( self::RESIZE_QUALITY );
		$saved = self::save( $editor, self::temp_file( $extension[ $job['mime'] ] ), $job['mime'] );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			return 'encode';
		}
		$stored = Jobs::complete_resize( $id, $saved['path'], false, false );
		if ( is_file( $saved['path'] ) ) {
			wp_delete_file( $saved['path'] );
		}
		return is_wp_error( $stored ) ? 'upload' : 'done';
	}

	/**
	 * The image's JPEG and PNG files made smaller with this server's image library: JPEGs encoded again at
	 * the compression quality (progressive), PNGs saved again at zlib's highest level (Imagick only). What
	 * the library cannot do without losing something (with GD: a colour profile, camera data the settings
	 * keep, a rotation it cannot read, any PNG) is left: in Automatic to the browser, otherwise recorded as
	 * left alone. Smaller files go first; what does not fit before $end is left for the next step.
	 *
	 * @param int    $id     Attachment ID.
	 * @param float  $end    When to stop (microtime).
	 * @param string $engine The page's engine.
	 * @return string done, partial or a failure code.
	 */
	private static function compress( $id, $end, $engine ) {
		$job = Jobs::describe( $id, 'compress' );
		if ( null === $job ) {
			return 'done';
		}
		$targets = Compress::targets( $id );
		$files   = $job['files'];
		usort(
			$files,
			static function ( $a, $b ) {
				return $a['width'] * $a['height'] - $b['width'] * $b['height'];
			}
		);
		$made    = array();
		$skipped = array();
		$left    = array();
		$errors  = 0;
		$partial = false;
		$rate    = 0.0;
		foreach ( $files as $file ) {
			if ( ! isset( $targets[ $file['key'] ] ) ) {
				continue;
			}
			$pixels = max( 1, $file['width'] * $file['height'] );
			if ( microtime( true ) + ( $pixels / 1000000 ) * ( $rate > 0 ? $rate : 0.5 ) >= $end ) {
				$partial = true;
				break;
			}
			$began   = microtime( true );
			$outcome = self::compress_file( $targets[ $file['key'] ]['path'], $file, (int) $job['quality'], ! empty( $job['strip'] ) );
			if ( $pixels >= 200000 ) {
				$rate = ( microtime( true ) - $began ) / ( $pixels / 1000000 );
			}
			if ( is_array( $outcome ) ) {
				$made[ $file['key'] ] = $outcome['path'];
			} elseif ( in_array( $outcome, array( 'profile', 'metadata', 'engine' ), true ) ) {
				$left[ $file['key'] ] = $outcome;
			} else {
				// decode or encode: in Automatic the browser may manage, so it is left to it too.
				$left[ $file['key'] ] = $outcome;
				++$errors;
			}
		}
		if ( ! in_array( 'compress', Queue::tasks_of( $id ), true ) ) {
			// Taken off the queue meanwhile (its originals put back, the queue emptied): nothing is stored.
			foreach ( $made as $path ) {
				self::drop( $path );
			}
			return 'done';
		}
		if ( 'auto' !== $engine ) {
			// No browser takes over: what this library cannot do stays as it is.
			$skipped += $left;
			$left     = array();
		}
		if ( $made || $skipped ) {
			$stored = Compress::save( $id, $made, $skipped, false );
			foreach ( $made as $path ) {
				self::drop( $path );
			}
			if ( is_wp_error( $stored ) ) {
				return 'upload';
			}
		}
		if ( $partial ) {
			return 'partial';
		}
		if ( ! $made && $errors && count( $files ) === $errors ) {
			// Every file failing points at the image or the server's library (a soft failure in Automatic).
			return 'auto' === $engine ? array_values( $left )[0] : array_values( $skipped )[0];
		}
		if ( $left ) {
			// The browser does the rest (Automatic): a soft failure hands it the task.
			return 'decode';
		}
		return 'done';
	}

	/**
	 * One file of compress(): the smaller file in the temporary folder, or why there is none (a reason of
	 * Compress::SKIP_REASONS).
	 *
	 * @param string               $path    The file.
	 * @param array<string, mixed> $file    What the job says about it (mime, profile, orientation, meta).
	 * @param int                  $quality JPEG quality.
	 * @param bool                 $strip   Whether camera data goes.
	 * @return array{path: string}|string
	 */
	private static function compress_file( $path, $file, $quality, $strip ) {
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return 'decode';
		}
		$imagick = $editor instanceof \WP_Image_Editor_Imagick && class_exists( 'Imagick' );
		if ( 'cmyk' === $file['profile'] ) {
			return 'profile';
		}
		if ( 'image/png' === $file['mime'] ) {
			return $imagick ? self::imagick_png( $path, $strip ) : 'engine';
		}
		if ( $imagick ) {
			return self::imagick_jpeg( $path, $quality, $strip );
		}
		// GD keeps nothing but the pixels.
		if ( 'other' === $file['profile'] ) {
			return 'profile';
		}
		if ( ! $strip && $file['meta'] ) {
			return 'metadata';
		}
		// GD drops the EXIF rotation, so the photo must be turned upright, or left to another engine.
		if ( (int) $file['orientation'] > 1 && ( ! function_exists( 'exif_read_data' ) || true !== $editor->maybe_exif_rotate() ) ) {
			return 'engine';
		}
		$editor->set_quality( $quality );
		add_filter( 'image_save_progressive', '__return_true' );
		try {
			$saved = self::save( $editor, self::temp_file( 'jpg' ), 'image/jpeg' );
		} finally {
			remove_filter( 'image_save_progressive', '__return_true' );
		}
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_file( $saved['path'] ) ) {
			return 'encode';
		}
		return array( 'path' => $saved['path'] );
	}

	/**
	 * A JPEG encoded again with Imagick: progressive, at $quality; with $strip the photo is turned upright
	 * and loses its camera data but keeps its colour profile, otherwise everything stays.
	 *
	 * @param string $path    The file.
	 * @param int    $quality JPEG quality.
	 * @param bool   $strip   Whether camera data goes.
	 * @return array{path: string}|string
	 */
	private static function imagick_jpeg( $path, $quality, $strip ) {
		$tmp = self::temp_file( 'jpg' );
		try {
			$image = new \Imagick( $path );
			if ( $strip ) {
				self::imagick_upright( $image );
				$profiles = $image->getImageProfiles( 'icc', true );
				$image->stripImage();
				if ( ! empty( $profiles['icc'] ) ) {
					$image->profileImage( 'icc', $profiles['icc'] );
				}
			}
			$image->setImageFormat( 'jpeg' );
			$image->setImageCompression( \Imagick::COMPRESSION_JPEG );
			$image->setImageCompressionQuality( $quality );
			$image->setInterlaceScheme( \Imagick::INTERLACE_PLANE );
			$image->writeImage( 'jpeg:' . $tmp );
			$image->clear();
		} catch ( \Throwable $error ) {
			self::drop( $tmp );
			return 'encode';
		}
		return is_file( $tmp ) ? array( 'path' => $tmp ) : 'encode';
	}

	/**
	 * A PNG saved again with Imagick at zlib's highest level (the pixels, palette and colour profile stay);
	 * with $strip its text and EXIF chunks go.
	 *
	 * @param string $path  The file.
	 * @param bool   $strip Whether camera data goes.
	 * @return array{path: string}|string
	 */
	private static function imagick_png( $path, $strip ) {
		$tmp = self::temp_file( 'png' );
		try {
			$image = new \Imagick( $path );
			$image->setOption( 'png:compression-level', '9' );
			$image->setOption( 'png:compression-filter', '5' );
			$image->setOption( 'png:compression-strategy', '1' );
			$image->setOption( 'png:preserve-colormap', 'true' );
			if ( $strip ) {
				$image->setOption( 'png:exclude-chunk', 'tEXt,zTXt,iTXt,eXIf,tIME,date' );
				foreach ( array( 'exif', 'xmp', 'iptc', '8bim' ) as $profile ) {
					try {
						$image->removeImageProfile( $profile );
					} catch ( \Throwable $missing ) {
						continue;
					}
				}
			}
			$image->setImageFormat( 'png' );
			$image->writeImage( 'png:' . $tmp );
			$image->clear();
		} catch ( \Throwable $error ) {
			self::drop( $tmp );
			return 'encode';
		}
		return is_file( $tmp ) ? array( 'path' => $tmp ) : 'encode';
	}

	/**
	 * Turns an Imagick image upright from its EXIF orientation, which is then reset.
	 *
	 * @param \Imagick $image Image.
	 */
	private static function imagick_upright( $image ) {
		$background = new \ImagickPixel( 'none' );
		switch ( $image->getImageOrientation() ) {
			case \Imagick::ORIENTATION_TOPRIGHT:
				$image->flopImage();
				break;
			case \Imagick::ORIENTATION_BOTTOMRIGHT:
				$image->rotateImage( $background, 180 );
				break;
			case \Imagick::ORIENTATION_BOTTOMLEFT:
				$image->flipImage();
				break;
			case \Imagick::ORIENTATION_LEFTTOP:
				$image->transposeImage();
				break;
			case \Imagick::ORIENTATION_RIGHTTOP:
				$image->rotateImage( $background, 90 );
				break;
			case \Imagick::ORIENTATION_RIGHTBOTTOM:
				$image->transverseImage();
				break;
			case \Imagick::ORIENTATION_LEFTBOTTOM:
				$image->rotateImage( $background, -90 );
				break;
		}
		$image->setImageOrientation( \Imagick::ORIENTATION_TOPLEFT );
	}

	/**
	 * A HEIC photo → JPEG at the big-image threshold (servers whose Imagick reads HEIC).
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private static function heic( $id ) {
		$job = Jobs::describe( $id, 'heic' );
		if ( null === $job ) {
			return 'done';
		}
		$editor = wp_get_image_editor( (string) get_attached_file( $id ) );
		if ( is_wp_error( $editor ) ) {
			return 'heic_unsupported';
		}
		$size   = $editor->get_size();
		$max    = (int) $job['max'];
		$scaled = $max > 0 && ( (int) $size['width'] > $max || (int) $size['height'] > $max );
		if ( $scaled && is_wp_error( $editor->resize( $max, $max, false ) ) ) {
			return 'encode';
		}
		$editor->set_quality( self::HEIC_QUALITY );
		$saved = self::save( $editor, self::temp_file( 'jpg' ), 'image/jpeg' );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			return 'encode';
		}
		$stored = Jobs::complete_heic( $id, $saved['path'], $scaled, false );
		if ( is_file( $saved['path'] ) ) {
			wp_delete_file( $saved['path'] );
		}
		return is_wp_error( $stored ) ? 'upload' : 'done';
	}

	/**
	 * Deletes a temporary file if it is there.
	 *
	 * @param string $path Path.
	 */
	public static function drop( $path ) {
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Whether a GIF, PNG or WebP file is animated (an AVIF or WebP copy would keep only the first frame).
	 * The same checks as the browser engine's src/lib/animated.js, on the first 4 MB.
	 *
	 * @param string $file Image file.
	 * @return bool
	 */
	public static function is_animated( $file ) {
		if ( ! is_file( $file ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file's first bytes.
		$bytes = (string) file_get_contents( $file, false, null, 0, 4194304 );
		$size  = strlen( $bytes );
		if ( $size < 16 ) {
			return false;
		}
		if ( 'GIF' === substr( $bytes, 0, 3 ) ) {
			return self::gif_frames( $bytes ) > 1;
		}
		if ( "\x89PNG" === substr( $bytes, 0, 4 ) ) {
			$pos = 8;
			while ( $pos + 8 <= $size ) {
				$length = unpack( 'N', substr( $bytes, $pos, 4 ) )[1];
				$type   = substr( $bytes, $pos + 4, 4 );
				if ( 'acTL' === $type ) {
					return true;
				}
				if ( 'IDAT' === $type ) {
					return false;
				}
				$pos += 12 + $length;
			}
			return false;
		}
		if ( 'RIFF' === substr( $bytes, 0, 4 ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return 'VP8X' === substr( $bytes, 12, 4 ) && $size > 20 && ( ord( $bytes[20] ) & 0x02 ) !== 0;
		}
		return false;
	}

	/**
	 * Image descriptors in a GIF, counted up to two.
	 *
	 * @param string $bytes File.
	 * @return int
	 */
	private static function gif_frames( $bytes ) {
		$size   = strlen( $bytes );
		$pos    = 13;
		$flags  = ord( $bytes[10] );
		$frames = 0;
		if ( $flags & 0x80 ) {
			$pos += 3 * ( 1 << ( ( $flags & 7 ) + 1 ) );
		}
		$skip = static function () use ( $bytes, $size, &$pos ) {
			while ( $pos < $size ) {
				$block = ord( $bytes[ $pos ] );
				++$pos;
				if ( 0 === $block ) {
					return;
				}
				$pos += $block;
			}
		};
		while ( $pos < $size ) {
			$block = ord( $bytes[ $pos ] );
			++$pos;
			if ( 0x2c === $block ) {
				++$frames;
				if ( $frames > 1 || $pos + 9 >= $size ) {
					return $frames;
				}
				$local = ord( $bytes[ $pos + 8 ] );
				$pos  += 9;
				if ( $local & 0x80 ) {
					$pos += 3 * ( 1 << ( ( $local & 7 ) + 1 ) );
				}
				++$pos;
				$skip();
			} elseif ( 0x21 === $block ) {
				++$pos;
				$skip();
			} else {
				break;
			}
		}
		return $frames;
	}
}
