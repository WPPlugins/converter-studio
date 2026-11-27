<?php
/**
 * The work queue, kept in post meta so that it survives page reloads and closed tabs.
 *
 * Each queued task is one `_converter_studio_task` row on the attachment. A browser that takes a task holds it for a
 * few minutes (`_converter_studio_lease`) and renews it while it works; when it does not report back, another page
 * takes it again, at most MAX_ATTEMPTS times. Failures are kept in `_converter_studio_failed` with a reason code,
 * until the user retries.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queue of browser tasks.
 */
class Queue {

	/**
	 * This plugin's tasks, in the order they run on one attachment. Task types an add-on registers
	 * (converter_studio_task_types) come after these; see tasks().
	 *
	 * - heic:   HEIC photo → JPEG.
	 * - resize: oversized original → a smaller file, as WordPress' own "-scaled" images; the original is
	 *           kept as it is.
	 * - modern: AVIF or WebP copies of the full size and every sub-size.
	 * - compress: compressed versions of the JPEG and PNG files (new files served instead of them; the
	 *           originals are not changed), after the copies, which are made from the originals.
	 * - poster: a poster image (frame at about 1 s) for a video without one.
	 * - office: an Office document → PDF (a new attachment); only the desktop app does it.
	 *
	 * @var string[]
	 */
	const TASKS = array( 'heic', 'resize', 'modern', 'compress', 'poster', 'office' );

	/**
	 * Why a task failed. Sent by the browser (or set here); anything else is stored as 'other'. Add-ons
	 * add their own reasons through converter_studio_failure_reasons; see fail_codes().
	 *
	 * @var string[]
	 */
	const FAIL_CODES = array(
		'fetch',            // The file could not be downloaded (another domain, 404, network).
		'decode',           // The browser could not read the image.
		'encode',           // The encoder failed.
		'heic_unsupported', // This browser has no HEIC decoder.
		'hevc_unsupported', // This browser has no HEVC video decoder.
		'video_decode',     // The video could not be decoded.
		'no_video',         // The file has no video track.
		'upload',           // The result could not be uploaded.
		'memory',           // The browser ran out of memory.
		'missing',          // The original file is not on the server's disk.
		'timeout',          // The browser gave up after the task's time limit.
		'attempts',         // Taken MAX_ATTEMPTS times without a result (the page closed or crashed each time).
		'desktop_limit',    // Larger than the desktop app converts for free (500 MB, and the month's large files).
		'office_missing',   // The desktop app needs LibreOffice for Office documents.
		'office_convert',   // LibreOffice could not convert the document.
		'other',
	);

	const META_TASK     = '_converter_studio_task';
	const META_LEASE    = '_converter_studio_lease';
	const META_FAILED   = '_converter_studio_failed';
	const META_ATTEMPTS = '_converter_studio_attempts';
	// Set on queued videos whose metadata says HEVC, so engines without an HEVC decoder skip their tasks in SQL.
	const META_HEVC = '_converter_studio_hevc';
	// Set when the server could not finish a task within one request (a long file): the server leaves it to
	// the browser or the desktop app.
	const META_SERVER_SKIP = '_converter_studio_server_skip';
	// Who holds the attachment's lease: "<task>:<random>", given out with the claim. Renewing, releasing,
	// failing and completing the task need it, so no other engine can end or reset someone else's take.
	const META_CLAIM = '_converter_studio_claim';

	/**
	 * How long a browser holds a task, in seconds (a long task six times longer). The page renews it while
	 * it works.
	 */
	const LEASE = 300;

	/**
	 * A task taken this many times without a result fails with 'attempts'.
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Option row that serialises claims: only the request that inserts it may take tasks (the unique
	 * option_name makes the insert atomic on every database, as in WordPress' own upgrader lock).
	 */
	const CLAIM_LOCK = 'converter_studio_claim_lock';

	/**
	 * Every task type the queue knows, in the order they run on one attachment: this plugin's (TASKS), then
	 * those add-ons register.
	 *
	 * @return string[]
	 */
	public static function tasks() {
		/**
		 * Task types an add-on queues and completes itself (through converter_studio_task_job,
		 * converter_studio_complete_task and its engines). They run after this plugin's own tasks on an
		 * attachment; a name this plugin uses already is ignored.
		 *
		 * @param string[] $types Task types (lower-case keys).
		 */
		$extra = apply_filters( 'converter_studio_task_types', array() );
		return self::merge( self::TASKS, $extra );
	}

	/**
	 * Tasks that hold a longer lease (six times LEASE): they can take minutes. This plugin's: office.
	 *
	 * @return string[]
	 */
	public static function long_tasks() {
		/**
		 * Task types that may take minutes, so a take of them holds a longer lease.
		 *
		 * @param string[] $types Task types.
		 */
		$long = apply_filters( 'converter_studio_long_tasks', array( 'office' ) );
		return array_values( array_intersect( self::tasks(), is_array( $long ) ? $long : array( 'office' ) ) );
	}

	/**
	 * Every failure reason a task may be stored with: FAIL_CODES and those add-ons register.
	 *
	 * @return string[]
	 */
	public static function fail_codes() {
		/**
		 * Failure reasons an add-on's engines report for its own task types (lower-case keys).
		 *
		 * @param string[] $codes Reasons.
		 */
		$extra = apply_filters( 'converter_studio_failure_reasons', array() );
		return self::merge( self::FAIL_CODES, $extra );
	}

	/**
	 * A list with the names an add-on gave appended: lower-case keys, each once, none of the list's own.
	 *
	 * @param string[] $own   This plugin's names.
	 * @param mixed    $extra What the add-on gave.
	 * @return string[]
	 */
	private static function merge( $own, $extra ) {
		$out = $own;
		foreach ( is_array( $extra ) ? $extra : array() as $name ) {
			$name = is_string( $name ) ? sanitize_key( $name ) : '';
			if ( '' !== $name && ! in_array( $name, $out, true ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Adds a task unless the attachment already has it queued.
	 *
	 * @param int                       $id    Attachment ID.
	 * @param string                    $task  One of tasks().
	 * @param int                       $delay Seconds before a browser may take it.
	 * @param array<string, mixed>|null $meta  The attachment's metadata when it is not saved yet.
	 * @return bool Whether it was added.
	 */
	public static function add( $id, $task, $delay = 0, $meta = null ) {
		if ( ! in_array( $task, self::tasks(), true ) || in_array( $task, self::tasks_of( $id ), true ) ) {
			return false;
		}
		self::clear_failure( $id, $task );
		self::set_attempts( $id, $task, 0 );
		add_post_meta( $id, self::META_TASK, $task );
		// Every queued attachment has one lease row, so taking it is a single conditional UPDATE.
		$lease = get_post_meta( $id, self::META_LEASE, true );
		if ( '' === $lease ) {
			add_post_meta( $id, self::META_LEASE, $delay > 0 ? time() + $delay : 0, true );
		} elseif ( $delay > 0 && (int) $lease < time() + $delay ) {
			update_post_meta( $id, self::META_LEASE, time() + $delay );
		}
		if ( 0 === strpos( (string) get_post_mime_type( $id ), 'video/' ) ) {
			// Any task of an HEVC video (its poster too) needs an engine that decodes HEVC.
			if ( Media::is_hevc_video( $id, $meta ) ) {
				update_post_meta( $id, self::META_HEVC, 1 );
			} else {
				delete_post_meta( $id, self::META_HEVC );
			}
		}
		/**
		 * A task was queued (from an upload, a scan, a fix or a result that needs more work), so that a
		 * plugin that works in the background can schedule itself.
		 *
		 * @param int    $id    Attachment ID.
		 * @param string $task  Task type.
		 * @param int    $delay Seconds before it may be taken.
		 */
		do_action( 'converter_studio_queued', (int) $id, $task, (int) $delay );
		return true;
	}

	/**
	 * The tasks queued for an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return string[]
	 */
	public static function tasks_of( $id ) {
		return array_values( array_filter( array_map( 'strval', (array) get_post_meta( $id, self::META_TASK, false ) ) ) );
	}

	/**
	 * Removes a task (done, failed or cancelled) and frees the attachment for its next task at once.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 */
	public static function remove( $id, $task ) {
		delete_post_meta( $id, self::META_TASK, $task );
		self::set_attempts( $id, $task, 0 );
		self::forget_claim( $id, $task );
		$skipped = (array) get_post_meta( $id, self::META_SERVER_SKIP, true );
		if ( in_array( $task, $skipped, true ) ) {
			$skipped = array_values( array_diff( array_filter( $skipped ), array( $task ) ) );
			if ( $skipped ) {
				update_post_meta( $id, self::META_SERVER_SKIP, $skipped );
			} else {
				delete_post_meta( $id, self::META_SERVER_SKIP );
			}
		}
		if ( self::tasks_of( $id ) ) {
			// The running lease ends here; a settle delay of a few seconds, set just now for a new task, stays.
			if ( (int) get_post_meta( $id, self::META_LEASE, true ) > time() + 60 ) {
				update_post_meta( $id, self::META_LEASE, 0 );
			}
			return;
		}
		delete_post_meta( $id, self::META_LEASE );
		delete_post_meta( $id, self::META_HEVC );
		delete_post_meta( $id, self::META_ATTEMPTS );
	}

	/**
	 * Takes up to $limit tasks for a browser: the first queued task of each attachment, oldest first,
	 * skipping attachments another browser holds. Each take is a conditional UPDATE of the lease, so two
	 * pages asking at the same moment never get the same task (claims also run one at a time, under a lock).
	 * Rows this browser cannot take are paged past, so they do not starve the rest of the queue.
	 *
	 * @param string[] $tasks   Tasks this engine can do.
	 * @param int      $limit   How many.
	 * @param bool     $hevc_ok Whether this engine decodes HEVC video.
	 * @param string   $engine  browser, server or desktop: the server skips what it could not finish before.
	 * @param string[] $leftover Of $tasks, the ones taken only when the server gave up on them (Automatic:
	 *                           the browser leaves the rest of those to the server).
	 * @return array<int, array{id: int, task: string}>
	 */
	public static function claim( $tasks, $limit, $hevc_ok = true, $engine = 'browser', $leftover = array() ) {
		$tasks = array_values( array_intersect( self::tasks(), $tasks ) );
		if ( ! $tasks || $limit < 1 || ! self::lock() ) {
			return array();
		}
		try {
			return self::claim_locked( $tasks, $limit, $hevc_ok, 'server' === $engine, array_values( array_intersect( $tasks, (array) $leftover ) ) );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Takes the claim lock, waiting up to about five seconds for another request to finish its claim. A
	 * lock older than 30 seconds (a request that died) is broken.
	 *
	 * @return bool
	 */
	private static function lock() {
		global $wpdb;
		for ( $try = 0; $try < 50; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic mutex; the option API would read through caches.
			if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::CLAIM_LOCK, (string) time() ) ) ) {
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
			$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::CLAIM_LOCK ) );
			if ( $since && $since < time() - 30 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::CLAIM_LOCK, (string) $since ) );
				continue;
			}
			usleep( 100000 );
		}
		return false;
	}

	/**
	 * Releases the claim lock.
	 */
	private static function unlock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See lock().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::CLAIM_LOCK ) );
	}

	/**
	 * The claim itself, under the lock.
	 *
	 * @param string[] $tasks   Tasks this engine can do.
	 * @param int      $limit   How many.
	 * @param bool     $hevc_ok Whether this engine decodes HEVC video.
	 * @param bool     $server   Whether the server asks (it skips tasks it gave up on).
	 * @param string[] $leftover Tasks taken only when the server gave up on them.
	 * @return array<int, array{id: int, task: string}>
	 */
	private static function claim_locked( $tasks, $limit, $hevc_ok, $server, $leftover ) {
		global $wpdb;
		$now          = time();
		$placeholders = implode( ', ', array_fill( 0, count( $tasks ), '%s' ) );
		$seen         = array();
		$claims       = array();
		$after        = 0;
		// At most 20 pages of 200 rows per request.
		$taken = 0;
		for ( $page = 0; $page < 20 && $taken < $limit; $page++ ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A live queue read; $placeholders holds only %s, one per task.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.meta_id, t.post_id FROM {$wpdb->postmeta} t
					LEFT JOIN {$wpdb->postmeta} l ON l.post_id = t.post_id AND l.meta_key = %s
					LEFT JOIN {$wpdb->postmeta} h ON h.post_id = t.post_id AND h.meta_key = %s
					WHERE t.meta_key = %s AND t.meta_value IN ( {$placeholders} ) AND t.meta_id > %d
					AND ( l.meta_value IS NULL OR CAST( l.meta_value AS UNSIGNED ) < %d )
					AND ( %d = 1 OR h.meta_value IS NULL )
					ORDER BY t.meta_id ASC LIMIT 200",
					array_merge( array( self::META_LEASE, self::META_HEVC, self::META_TASK ), $tasks, array( $after, $now, $hevc_ok ? 1 : 0 ) )
				)
			);
			// phpcs:enable
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$after = (int) $row->meta_id;
				$id    = (int) $row->post_id;
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$task        = self::next_task( $id );
				if ( ! $task || ! in_array( $task, $tasks, true ) || ! get_post( $id ) || ! current_user_can( 'edit_post', $id ) ) {
					continue;
				}
				if ( ! $hevc_ok && get_post_meta( $id, self::META_HEVC, true ) ) {
					continue;
				}
				$skipped = in_array( $task, (array) get_post_meta( $id, self::META_SERVER_SKIP, true ), true );
				if ( ( $server && $skipped ) || ( ! $skipped && in_array( $task, $leftover, true ) ) ) {
					continue;
				}
				$until = $now + self::lease_for( $task );
				if ( ! self::acquire( $id, $until, $now ) ) {
					continue; // Another page took it a moment ago.
				}
				$attempts = self::attempts( $id, $task ) + 1;
				if ( $attempts > self::MAX_ATTEMPTS ) {
					self::fail( $id, $task, 'attempts' );
					continue;
				}
				self::set_attempts( $id, $task, $attempts );
				$claims[] = array(
					'id'    => $id,
					'task'  => $task,
					'claim' => self::give_claim( $id, $task ),
				);
				++$taken;
				if ( $taken >= $limit ) {
					break;
				}
			}
		}
		return $claims;
	}

	/**
	 * Takes the attachment's lease if it is free: one UPDATE that only matches an expired lease, so of two
	 * requests at the same moment only one changes the row.
	 *
	 * @param int $id    Attachment ID.
	 * @param int $until Lease end.
	 * @param int $now   Current time.
	 * @return bool
	 */
	private static function acquire( $id, $until, $now ) {
		global $wpdb;
		add_post_meta( $id, self::META_LEASE, 0, true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The atomic compare-and-set the queue relies on; the meta cache is cleared below.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND CAST( meta_value AS UNSIGNED ) < %d", (string) $until, $id, self::META_LEASE, $now ) );
		wp_cache_delete( $id, 'post_meta' );
		return $changed > 0;
	}

	/**
	 * Extends the lease of a task the page is still working on.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 * @return bool Whether the task is still queued.
	 */
	public static function renew( $id, $task ) {
		if ( ! in_array( $task, self::tasks_of( $id ), true ) ) {
			return false;
		}
		update_post_meta( $id, self::META_LEASE, time() + self::lease_for( $task ) );
		return true;
	}

	/**
	 * A new claim token for the take of a task (only one take per attachment at a time).
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 * @return string
	 */
	private static function give_claim( $id, $task ) {
		$claim = bin2hex( random_bytes( 12 ) );
		update_post_meta( $id, self::META_CLAIM, $task . ':' . $claim );
		return $claim;
	}

	/**
	 * Whether a claim token is the one of the task's current take.
	 *
	 * @param int    $id    Attachment ID.
	 * @param string $task  Task.
	 * @param string $claim Claim token from the engine.
	 * @return bool
	 */
	public static function holds( $id, $task, $claim ) {
		if ( ! is_string( $claim ) || '' === $claim || ! in_array( $task, self::tasks_of( $id ), true ) ) {
			return false;
		}
		return hash_equals( (string) get_post_meta( $id, self::META_CLAIM, true ), $task . ':' . $claim );
	}

	/**
	 * Forgets the claim token of a task (done, failed, released).
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 */
	private static function forget_claim( $id, $task ) {
		$current = (string) get_post_meta( $id, self::META_CLAIM, true );
		if ( 0 === strpos( $current, $task . ':' ) ) {
			delete_post_meta( $id, self::META_CLAIM );
		}
	}

	/**
	 * How long one take of a task lasts before it is renewed.
	 *
	 * @param string $task Task.
	 * @return int Seconds.
	 */
	private static function lease_for( $task ) {
		return in_array( $task, self::long_tasks(), true ) ? 6 * self::LEASE : self::LEASE;
	}

	/**
	 * Gives a taken task back at once, without counting the take as an attempt: the engine stopped on
	 * purpose (the desktop app's Stop button, a server request out of time), not because it failed.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 * @return bool Whether the task is still queued.
	 */
	public static function release( $id, $task ) {
		if ( ! in_array( $task, self::tasks_of( $id ), true ) ) {
			return false;
		}
		// Each take counted one attempt and gives back just that one: a take is released once (its claim
		// goes with it), so releasing never lowers the count below what earlier takes left.
		self::set_attempts( $id, $task, max( 0, self::attempts( $id, $task ) - 1 ) );
		self::forget_claim( $id, $task );
		update_post_meta( $id, self::META_LEASE, 0 );
		return true;
	}

	/**
	 * An attachment this plugin just made whole in this request (a poster with its sub-sizes): its new
	 * tasks need not wait for WordPress to settle, so an engine still running can take them at once.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function settled( $id ) {
		$lease = (int) get_post_meta( $id, self::META_LEASE, true );
		if ( self::tasks_of( $id ) && $lease > 0 && $lease <= time() + Uploads::SETTLE ) {
			update_post_meta( $id, self::META_LEASE, 0 );
		}
	}

	/**
	 * Marks a task the server could not finish within one request, so the server stops taking it and the
	 * browser or the desktop app does it.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 */
	public static function skip_on_server( $id, $task ) {
		$skipped   = (array) get_post_meta( $id, self::META_SERVER_SKIP, true );
		$skipped[] = $task;
		update_post_meta( $id, self::META_SERVER_SKIP, array_values( array_unique( array_filter( $skipped ) ) ) );
	}

	/**
	 * How many times a task was taken without a result.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 * @return int
	 */
	public static function attempts( $id, $task ) {
		$attempts = get_post_meta( $id, self::META_ATTEMPTS, true );
		return is_array( $attempts ) && isset( $attempts[ $task ] ) ? (int) $attempts[ $task ] : 0;
	}

	/**
	 * Stores the attempt count of a task.
	 *
	 * @param int    $id    Attachment ID.
	 * @param string $task  Task.
	 * @param int    $count Count (0 forgets it).
	 */
	private static function set_attempts( $id, $task, $count ) {
		$attempts = get_post_meta( $id, self::META_ATTEMPTS, true );
		$attempts = is_array( $attempts ) ? $attempts : array();
		if ( $count > 0 ) {
			$attempts[ $task ] = $count;
		} elseif ( ! isset( $attempts[ $task ] ) ) {
			return;
		} else {
			unset( $attempts[ $task ] );
		}
		if ( $attempts ) {
			update_post_meta( $id, self::META_ATTEMPTS, $attempts );
		} else {
			delete_post_meta( $id, self::META_ATTEMPTS );
		}
	}

	/**
	 * The task that runs next on an attachment (tasks() order).
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function next_task( $id ) {
		$queued = self::tasks_of( $id );
		foreach ( self::tasks() as $task ) {
			if ( in_array( $task, $queued, true ) ) {
				return $task;
			}
		}
		return '';
	}

	/**
	 * Records a failure and takes the task off the queue.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 * @param string $code One of fail_codes().
	 */
	public static function fail( $id, $task, $code ) {
		if ( ! in_array( $code, self::fail_codes(), true ) ) {
			$code = 'other';
		}
		$failed          = self::failures( $id );
		$failed[ $task ] = array(
			'code' => $code,
			'time' => time(),
		);
		update_post_meta( $id, self::META_FAILED, $failed );
		self::remove( $id, $task );
	}

	/**
	 * The failures recorded for an attachment, by task.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, array{code: string, time: int}>
	 */
	public static function failures( $id ) {
		$failed = get_post_meta( $id, self::META_FAILED, true );
		return is_array( $failed ) ? $failed : array();
	}

	/**
	 * Forgets a failure (before a retry, or after success).
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $task Task.
	 */
	public static function clear_failure( $id, $task ) {
		$failed = self::failures( $id );
		if ( isset( $failed[ $task ] ) ) {
			unset( $failed[ $task ] );
			if ( $failed ) {
				update_post_meta( $id, self::META_FAILED, $failed );
			} else {
				delete_post_meta( $id, self::META_FAILED );
			}
		}
	}

	/**
	 * Queued and failed counts by task.
	 *
	 * @return array{queued: array<string, int>, failed: int}
	 */
	public static function counts() {
		global $wpdb;
		$queued = array_fill_keys( self::tasks(), 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live queue counts.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = %s GROUP BY meta_value", self::META_TASK ) );
		foreach ( $rows as $row ) {
			if ( isset( $queued[ $row->meta_value ] ) ) {
				$queued[ $row->meta_value ] = (int) $row->n;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live queue counts.
		$failed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_FAILED ) );
		return array(
			'queued' => $queued,
			'failed' => $failed,
		);
	}

	/**
	 * Takes every queued task off the queue (the "Empty the queue" button), keeping the work already done.
	 */
	public static function clear() {
		delete_post_meta_by_key( self::META_TASK );
		delete_post_meta_by_key( self::META_LEASE );
		delete_post_meta_by_key( self::META_ATTEMPTS );
		delete_post_meta_by_key( self::META_HEVC );
		delete_post_meta_by_key( self::META_SERVER_SKIP );
		delete_post_meta_by_key( self::META_CLAIM );
	}

	/**
	 * How many tasks are queued in all.
	 *
	 * @return int
	 */
	public static function total() {
		return array_sum( self::counts()['queued'] );
	}
}
