<?php
/**
 * REST routes for the plugin's admin pages (namespace converter-studio/v1). Cookie authentication with
 * the wp_rest nonce; every route checks capabilities, every attachment route checks edit_post, and what
 * lists or touches many attachments (the scan, claims, the queue, the library-wide actions) checks
 * edit_post for each one, leaving out the others. The routes the desktop app works through also take its
 * token (Desktop), checked in their permission callbacks only.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Route registration and handlers.
 */
class Rest {

	const NS = 'converter-studio/v1';

	/**
	 * Hooks the routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function routes() {
		$id = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
		// Built here, after every plugin has loaded: the add-ons' task types are in the list.
		$task = array(
			'type'     => 'string',
			'enum'     => Queue::tasks(),
			'required' => true,
		);
		// The token of this engine's take of the task (from the claim).
		$claim = array(
			'type'    => 'string',
			'pattern' => '^([a-f0-9]{24})?$',
			'default' => '',
		);

		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'work_upload' ),
			)
		);
		register_rest_route(
			self::NS,
			'/claim',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'claim' ),
				'permission_callback' => array( __CLASS__, 'work_upload' ),
				'args'                => array(
					// Task names this plugin does not know (a newer desktop app's) are ignored, not refused.
					'tasks'    => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'required' => true,
					),
					'limit'    => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 10,
						'default' => 1,
					),
					// Whether this browser decodes HEVC; HEVC videos otherwise wait for one that does.
					'hevc'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
					// With Automatic: tasks the server does, taken here only when it gave up on them.
					'leftover' => array(
						'type'    => 'array',
						'items'   => array(
							'type' => 'string',
							'enum' => Queue::tasks(),
						),
						'default' => array(),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>\d+)/(?P<task>[a-z0-9_-]+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'complete' ),
				'permission_callback' => array( __CLASS__, 'work_edit' ),
				'args'                => array(
					'id'       => $id,
					'task'     => $task,
					'claim'    => $claim,
					'manifest' => array(
						'type'    => 'string',
						'default' => '',
					),
					'scaled'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
					// More batches of the same task follow (copies are sent under max_file_uploads).
					'partial'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
					// The browser found the image animated (resize leaves it as it is).
					'animated' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>\d+)/(?P<task>[a-z0-9_-]+)/renew',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'renew' ),
				'permission_callback' => array( __CLASS__, 'work_edit' ),
				'args'                => array(
					'id'    => $id,
					'task'  => $task,
					'claim' => $claim,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>\d+)/(?P<task>[a-z0-9_-]+)/release',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'release' ),
				'permission_callback' => array( __CLASS__, 'work_edit' ),
				'args'                => array(
					'id'    => $id,
					'task'  => $task,
					'claim' => $claim,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>\d+)/(?P<task>[a-z0-9_-]+)/fail',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'fail' ),
				'permission_callback' => array( __CLASS__, 'work_edit' ),
				'args'                => array(
					'id'    => $id,
					'task'  => $task,
					'claim' => $claim,
					'code'  => array(
						'type'     => 'string',
						'enum'     => Queue::fail_codes(),
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/enqueue',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'enqueue' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
				'args'                => array(
					'task'  => $task,
					'ids'   => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					// Queue the task for every attachment that needs it, in batches after this ID.
					'all'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'after' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/stop',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'stop' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		register_rest_route(
			self::NS,
			'/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'restore' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
				'args'                => array(
					'ids'   => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					'all'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'after' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/unresize/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'unresize' ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
				'args'                => array( 'id' => $id ),
			)
		);
		register_rest_route(
			self::NS,
			'/uncompress/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'uncompress' ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
				'args'                => array( 'id' => $id ),
			)
		);
		// The whole library's originals used again instead of their compressed versions (in batches).
		register_rest_route(
			self::NS,
			'/compress/(?P<action>restore)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'compress_all' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'action' => array(
						'type'     => 'string',
						'enum'     => array( 'restore' ),
						'required' => true,
					),
					'after'  => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/scan',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'scan' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
				'args'                => array(
					'after' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'limit' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 500,
						'default' => 200,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/server/work',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'server_work' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
				'args'                => array(
					// The page's engine: with auto, what this server's library cannot do goes to the browser.
					// An engine another plugin added gets the step through converter_studio_engine_work.
					'engine' => array(
						'type'              => 'string',
						'default'           => 'server',
						'validate_callback' => static function ( $value ) {
							return is_string( $value ) && ( in_array( $value, array( 'auto', 'server' ), true ) || isset( Settings::extra_engines()[ $value ] ) );
						},
					),
				),
			)
		);
		$code = array(
			'type'     => 'string',
			'pattern'  => '^[a-f0-9]{32}$',
			'required' => true,
		);
		register_rest_route(
			self::NS,
			'/desktop/code',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'desktop_code' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
			)
		);
		// The app has no token yet: the single-use code from a logged-in user's click is the proof.
		register_rest_route(
			self::NS,
			'/desktop/pair',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'desktop_pair' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'code'     => $code,
					'client'   => array(
						'type'    => 'string',
						'pattern' => '^([a-f0-9]{32})?$',
						'default' => '',
					),
					'name'     => array(
						'type'      => 'string',
						'maxLength' => 100,
						'default'   => '',
					),
					'platform' => array(
						'type'    => 'string',
						'enum'    => array( 'windows', 'mac', 'linux', 'other' ),
						'default' => 'other',
					),
				),
			)
		);
		// Before asking its question, the app learns which account a code connects it as. The code is not
		// used up here; it already proves a logged-in user's click.
		register_rest_route(
			self::NS,
			'/desktop/who',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'desktop_who' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'code' => $code ),
			)
		);
		register_rest_route(
			self::NS,
			'/desktop/start',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'desktop_start' ),
				'permission_callback' => array( __CLASS__, 'token_only' ),
				'args'                => array( 'code' => $code ),
			)
		);
		register_rest_route(
			self::NS,
			'/desktop/state',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'desktop_state' ),
				'permission_callback' => array( __CLASS__, 'token_only' ),
				'args'                => array(
					'state'  => array(
						'type'     => 'string',
						'enum'     => array( 'running', 'paused', 'finished', 'stopped' ),
						'required' => true,
					),
					'done'   => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'failed' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Users who can upload files use the converter.
	 *
	 * @return bool
	 */
	public static function can_upload() {
		return current_user_can( 'upload_files' );
	}

	/**
	 * The desktop app's token, when the request carries one: it must be valid, and it makes its owner the
	 * current user for this request. A wrong or revoked token is a 401 the app understands (pair again).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error|null Null when there is no token (the cookie decides).
	 */
	private static function token( $request ) {
		if ( ! Desktop::has_token( $request ) ) {
			return null;
		}
		if ( ! Desktop::authenticate( $request ) ) {
			return new \WP_Error( 'cvs_token', __( 'This desktop app is not connected to this site any more.', 'converter-studio' ), array( 'status' => 401 ) );
		}
		return current_user_can( 'upload_files' );
	}

	/**
	 * Work routes the desktop app also uses: its token, or the cookie.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function work_upload( $request ) {
		$token = self::token( $request );
		return null === $token ? self::can_upload() : $token;
	}

	/**
	 * Work routes about one attachment that the desktop app also uses: its token or the cookie, then the
	 * same attachment checks.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function work_edit( $request ) {
		$token = self::token( $request );
		if ( is_wp_error( $token ) || false === $token ) {
			return $token;
		}
		return self::can_edit( $request );
	}

	/**
	 * Routes only the desktop app calls: a valid token is required.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function token_only( $request ) {
		$token = self::token( $request );
		return null === $token ? new \WP_Error( 'cvs_token', __( 'This desktop app is not connected to this site.', 'converter-studio' ), array( 'status' => 401 ) ) : $token;
	}

	/**
	 * Library-wide actions that are not about one's own uploads.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Routes about one attachment: the user must be able to edit it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_edit( $request ) {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		return current_user_can( 'upload_files' ) && $post && 'attachment' === $post->post_type && current_user_can( 'edit_post', $id );
	}

	/**
	 * Queue counts, failures and the savings report (library-wide numbers), the URL of one copy the user
	 * may edit (to check the web server's file types), and the user's desktop app runs (everyone's for an
	 * administrator).
	 *
	 * @return \WP_REST_Response
	 */
	public static function status() {
		return rest_ensure_response(
			array(
				'queue'    => Queue::counts(),
				'totals'   => Copies::totals(),
				'compress' => Compress::totals(),
				'sample'   => Copies::sample_url(),
				'server'   => Server::status(),
				'desktop'  => Desktop::runs(),
			)
		);
	}

	/**
	 * Takes tasks for this browser and describes them.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function claim( $request ) {
		$jobs = array();
		// Tasks with nothing left to do are dropped and the next ones taken, a few rounds at most.
		for ( $round = 0; $round < 5 && ! $jobs; $round++ ) {
			$claims = Queue::claim( (array) $request['tasks'], (int) $request['limit'], (bool) $request['hevc'], 'browser', (array) $request['leftover'] );
			if ( ! $claims ) {
				break;
			}
			foreach ( $claims as $claim ) {
				$job = Jobs::describe( $claim['id'], $claim['task'], $claim['claim'] );
				if ( null === $job ) {
					Queue::remove( $claim['id'], $claim['task'] );
					continue;
				}
				if ( ! empty( $job['missing'] ) ) {
					Queue::fail( $claim['id'], $claim['task'], 'missing' );
					continue;
				}
				$jobs[] = $job;
			}
		}
		return rest_ensure_response(
			array(
				'jobs'  => $jobs,
				'queue' => Queue::counts(),
			)
		);
	}

	/**
	 * Receives a task's result.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function complete( $request ) {
		$id    = (int) $request['id'];
		$task  = (string) $request['task'];
		$files = array();
		foreach ( $request->get_file_params() as $field => $file ) {
			if ( is_array( $file ) && isset( $file['tmp_name'], $file['error'] ) && UPLOAD_ERR_OK === (int) $file['error'] && is_string( $file['tmp_name'] ) ) {
				$files[ (string) $field ] = $file['tmp_name'];
			}
		}
		// A result for a task that is no longer queued (cancelled, failed after a time-out, or finished by
		// another page) is not stored: no second result, no second resize. Posters may also come straight
		// from the uploader, for videos that were never queued.
		$poster_upload = 'poster' === $task && '' === (string) $request['claim'];
		if ( ! $poster_upload && ! Queue::holds( $id, $task, (string) $request['claim'] ) ) {
			return new \WP_Error( 'cvs_gone', __( 'This task is no longer queued.', 'converter-studio' ), array( 'status' => 409 ) );
		}
		$extra = array();
		switch ( $task ) {
			case 'modern':
				$manifest = json_decode( (string) $request['manifest'], true );
				$result   = Jobs::complete_modern( $id, is_array( $manifest ) ? $manifest : array(), $files );
				break;
			case 'compress':
				$manifest = json_decode( (string) $request['manifest'], true );
				$result   = Jobs::complete_compress( $id, is_array( $manifest ) ? $manifest : array(), $files );
				break;
			case 'heic':
				$result = isset( $files['image'] ) ? Jobs::complete_heic( $id, $files['image'], (bool) $request['scaled'] ) : self::missing_file();
				break;
			case 'resize':
				if ( $request['animated'] ) {
					$result = Jobs::complete_resize( $id, '', true );
				} else {
					$result = isset( $files['image'] ) ? Jobs::complete_resize( $id, $files['image'] ) : self::missing_file();
				}
				break;
			case 'poster':
				$result = Video::attach_poster( $id, isset( $files['poster'] ) ? $files['poster'] : '' );
				if ( ! is_wp_error( $result ) ) {
					$extra  = array( 'poster' => $result );
					$result = true;
				}
				break;
			case 'office':
				$result = isset( $files['pdf'] ) ? Office::complete( $id ) : self::missing_file();
				if ( is_array( $result ) ) {
					$extra  = $result;
					$result = true;
				}
				break;
			default:
				/**
				 * Stores the result of an add-on's task type (converter_studio_task_types), sent by a browser or
				 * the desktop app that holds the task (the claim and the attachment were checked already).
				 *
				 * @param true|array|\WP_Error|null $result  Null until the task's add-on answers: true or an array
				 *                                          of fields for the answer when stored, a WP_Error
				 *                                          when not.
				 * @param string                    $task    Task type.
				 * @param int                       $id      Attachment ID.
				 * @param array<string, string>     $files   The request's uploaded files: field => temporary file.
				 * @param \WP_REST_Request          $request The request (its other fields).
				 */
				$result = apply_filters( 'converter_studio_complete_task', null, $task, $id, $files, $request );
				if ( null === $result ) {
					$result = new \WP_Error( 'cvs_task', __( 'Unknown task.', 'converter-studio' ), array( 'status' => 400 ) );
				} elseif ( is_array( $result ) ) {
					$extra  = $result;
					$result = true;
				} elseif ( true !== $result && ! is_wp_error( $result ) ) {
					$result = new \WP_Error( 'cvs_task', __( 'Unknown task.', 'converter-studio' ), array( 'status' => 400 ) );
				}
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( in_array( $task, array( 'modern', 'compress' ), true ) && $request['partial'] ) {
			// More batches follow; the page keeps the task.
			Queue::renew( $id, $task );
			return rest_ensure_response( array( 'done' => false ) );
		}
		Queue::remove( $id, $task );
		Queue::clear_failure( $id, $task );
		return rest_ensure_response( array_merge( array( 'done' => true ), $extra ) );
	}

	/**
	 * Extends the lease of a task the page is still working on (long tasks).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function renew( $request ) {
		$id   = (int) $request['id'];
		$task = (string) $request['task'];
		if ( ! Queue::holds( $id, $task, (string) $request['claim'] ) ) {
			return rest_ensure_response( array( 'queued' => false ) );
		}
		return rest_ensure_response( array( 'queued' => Queue::renew( $id, $task ) ) );
	}

	/**
	 * Gives back a task the desktop app stopped on purpose (its Stop button), without counting an attempt.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function release( $request ) {
		$id   = (int) $request['id'];
		$task = (string) $request['task'];
		// Only the engine holding this take may give it back.
		if ( ! Queue::holds( $id, $task, (string) $request['claim'] ) ) {
			return new \WP_Error( 'cvs_not_yours', __( 'This task is not held by this engine.', 'converter-studio' ), array( 'status' => 409 ) );
		}
		return rest_ensure_response( array( 'queued' => Queue::release( $id, $task ) ) );
	}

	/**
	 * The error for a result without its file.
	 *
	 * @return \WP_Error
	 */
	private static function missing_file() {
		return new \WP_Error( 'cvs_no_file', __( 'No file was uploaded.', 'converter-studio' ), array( 'status' => 400 ) );
	}

	/**
	 * Records why a browser could not do a task.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function fail( $request ) {
		$id   = (int) $request['id'];
		$task = (string) $request['task'];
		// Only the engine holding the take fails it: another page may have finished or taken it meanwhile.
		if ( ! Queue::holds( $id, $task, (string) $request['claim'] ) ) {
			return rest_ensure_response( array( 'failed' => false ) );
		}
		Queue::fail( $id, $task, (string) $request['code'] );
		return rest_ensure_response( array( 'failed' => true ) );
	}

	/**
	 * Queues a task for some attachments, or for every attachment that needs it (in batches).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function enqueue( $request ) {
		$task = (string) $request['task'];
		if ( ! in_array( $task, Admin::available_tasks(), true ) ) {
			return new \WP_Error( 'cvs_task_unavailable', __( 'Nothing on this site does this task.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		if ( $request['all'] ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return new \WP_Error( 'rest_forbidden', __( 'Only administrators can convert the whole library.', 'converter-studio' ), array( 'status' => 403 ) );
			}
			$batch = Scan::needing( $task, (int) $request['after'], 500 );
			$added = 0;
			foreach ( $batch['ids'] as $id ) {
				if ( current_user_can( 'edit_post', $id ) ) {
					$added += Queue::add( $id, $task ) ? 1 : 0;
				}
			}
			return rest_ensure_response(
				array(
					'added' => $added,
					'next'  => $batch['next'],
				)
			);
		}
		$added = 0;
		foreach ( array_slice( array_map( 'intval', (array) $request['ids'] ), 0, 500 ) as $id ) {
			if ( $id > 0 && current_user_can( 'edit_post', $id ) && 'attachment' === get_post_type( $id ) ) {
				if ( 'compress' === $task ) {
					// Asked for this image: put-back originals may be compressed again.
					Compress::allow_again( $id );
				}
				$added += Queue::add( $id, $task ) ? 1 : 0;
			}
		}
		return rest_ensure_response(
			array(
				'added' => $added,
				'next'  => 0,
			)
		);
	}

	/**
	 * Empties the queue.
	 *
	 * @return \WP_REST_Response
	 */
	public static function stop() {
		Queue::clear();
		return rest_ensure_response( array( 'queue' => Queue::counts() ) );
	}

	/**
	 * Removes copies: of some attachments, or of all (in batches of 50).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function restore( $request ) {
		if ( $request['all'] ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return new \WP_Error( 'rest_forbidden', __( 'Only administrators can restore the whole library.', 'converter-studio' ), array( 'status' => 403 ) );
			}
			$ids = Copies::ids_with_copies( (int) $request['after'], 50 );
		} else {
			$ids = array_slice( array_map( 'intval', (array) $request['ids'] ), 0, 50 );
		}
		$deleted = 0;
		$last    = 0;
		foreach ( $ids as $id ) {
			$last = $id;
			if ( current_user_can( 'edit_post', $id ) ) {
				$deleted += Copies::remove( $id );
				Queue::remove( $id, 'modern' );
			}
		}
		return rest_ensure_response(
			array(
				'deleted' => $deleted,
				'next'    => $request['all'] && count( $ids ) === 50 ? $last : 0,
				'totals'  => Copies::totals(),
			)
		);
	}

	/**
	 * Makes a shrunk image's original its file again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function unresize( $request ) {
		$result = Jobs::restore_resize( (int) $request['id'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'restored' => true ) );
	}

	/**
	 * Serves an image's originals again instead of their compressed versions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function uncompress( $request ) {
		$result = Compress::restore( (int) $request['id'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'restored' => $result ) );
	}

	/**
	 * One batch of 50 images: their originals served again instead of their compressed versions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function compress_all( $request ) {
		$ids  = Compress::ids_with_versions( (int) $request['after'], 50 );
		$done = 0;
		$last = 0;
		foreach ( $ids as $id ) {
			$last = $id;
			if ( current_user_can( 'edit_post', $id ) ) {
				$done += is_wp_error( Compress::restore( $id ) ) ? 0 : 1;
			}
		}
		return rest_ensure_response(
			array(
				'done'   => $done,
				'next'   => count( $ids ) === 50 ? $last : 0,
				'totals' => Compress::totals(),
			)
		);
	}

	/**
	 * One batch of the media health scan.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function scan( $request ) {
		return rest_ensure_response( Scan::batch( (int) $request['after'], (int) $request['limit'] ) );
	}

	/**
	 * One step of server work, driven by the open page (about 20 seconds, one task at a time).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function server_work( $request ) {
		$engine = (string) $request['engine'];
		if ( in_array( $engine, array( 'auto', 'server' ), true ) ) {
			return rest_ensure_response( Server::work( Server::BUDGET, $engine ) );
		}
		/**
		 * One step of an engine another plugin added (the same result shape as Server::work).
		 *
		 * @param array|null $result  Null until the engine's plugin answers.
		 * @param string     $engine  The engine's name.
		 * @param int        $seconds Time budget for taking tasks.
		 */
		$result = apply_filters( 'converter_studio_engine_work', null, $engine, Server::BUDGET );
		if ( ! is_array( $result ) ) {
			return new \WP_Error( 'cvs_engine', __( 'This engine is not available.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( $result );
	}

	/**
	 * A pairing code for "Do it with the desktop app", and the link that opens the app.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function desktop_code() {
		if ( ! Desktop::secure_root( rest_url( self::NS ) ) ) {
			return new \WP_Error( 'cvs_insecure', __( 'The desktop app connects only to sites on HTTPS. Turn on HTTPS for this site to use it.', 'converter-studio' ), array( 'status' => 400 ) );
		}
		$code = Desktop::create_code( get_current_user_id() );
		return rest_ensure_response(
			array(
				'link'     => Desktop::link( $code ),
				'download' => Desktop::DOWNLOAD_URL,
			)
		);
	}

	/**
	 * Trades a pairing code for a device token (the app's first visit).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function desktop_pair( $request ) {
		$user = Desktop::use_code( (string) $request['code'] );
		if ( ! $user || ! user_can( $user, 'upload_files' ) ) {
			return new \WP_Error( 'cvs_code', __( 'This link has expired or was already used. Click the button on your site again.', 'converter-studio' ), array( 'status' => 403 ) );
		}
		$name   = sanitize_text_field( (string) $request['name'] );
		$device = Desktop::create_device( $user, '' !== $name ? $name : __( 'Computer', 'converter-studio' ), (string) $request['platform'], (string) $request['client'] );
		return rest_ensure_response(
			array(
				'token'  => $device['token'],
				'device' => $device['device'],
				'site'   => Desktop::site( $user ),
			)
		);
	}

	/**
	 * Starts a run of an app that is already connected: the code proves the click came from this site.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function desktop_start( $request ) {
		$code  = (string) $request['code'];
		$owner = Desktop::code_user( $code );
		if ( ! $owner ) {
			return new \WP_Error( 'cvs_code', __( 'This link has expired or was already used. Click the button on your site again.', 'converter-studio' ), array( 'status' => 403 ) );
		}
		if ( get_current_user_id() !== $owner ) {
			// Another account clicked (two users on one computer, or a link someone else made): the code
			// stays valid, and the app asks its person again before it connects as that account.
			return new \WP_Error( 'cvs_other_user', __( 'This link is for another account on this site.', 'converter-studio' ), array( 'status' => 409 ) );
		}
		if ( Desktop::use_code( $code ) !== $owner ) {
			return new \WP_Error( 'cvs_code', __( 'This link has expired or was already used. Click the button on your site again.', 'converter-studio' ), array( 'status' => 403 ) );
		}
		return rest_ensure_response( array( 'site' => Desktop::site() ) );
	}

	/**
	 * Which account and site a pairing code connects the app as (for the app's question).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function desktop_who( $request ) {
		$user = Desktop::code_user( (string) $request['code'] );
		$data = $user ? get_userdata( $user ) : false;
		if ( ! $data ) {
			return new \WP_Error( 'cvs_code', __( 'This link has expired or was already used. Click the button on your site again.', 'converter-studio' ), array( 'status' => 403 ) );
		}
		return rest_ensure_response(
			array(
				'user' => $data->display_name,
				'site' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			)
		);
	}

	/**
	 * What the app's run is doing, for the page's progress.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function desktop_state( $request ) {
		$device = Desktop::authenticate( $request );
		if ( $device ) {
			Desktop::touch(
				$device,
				array(
					'state'  => (string) $request['state'],
					'done'   => (int) $request['done'],
					'failed' => (int) $request['failed'],
					'time'   => time(),
				)
			);
		}
		return rest_ensure_response( array( 'queue' => Queue::counts() ) );
	}
}
