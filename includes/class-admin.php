<?php
/**
 * The admin page (Media → Converter Studio) and the scripts on the media screens.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI.
 */
class Admin {

	const SLUG        = 'converter-studio';
	const HANDLE      = 'converter-studio-admin';
	const PRICING_URL = 'https://converter.studio/pricing';
	// Converter Studio Pro: what it adds, Free and Pro side by side, and how to get it.
	const PRO_URL       = 'https://converter.studio/wordpress';
	const MEDIA_SCREENS = array( 'upload', 'media' );

	/**
	 * Page hook suffix.
	 *
	 * @var string
	 */
	private static $page = '';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_enqueue_media', array( __CLASS__, 'enqueue_uploader' ) );
		add_filter( 'heartbeat_received', array( __CLASS__, 'heartbeat' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( CONVERTER_STUDIO_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'attachment_fields' ), 10, 2 );
	}

	/**
	 * Media → Converter Studio.
	 */
	public static function menu() {
		self::$page = (string) add_media_page(
			__( 'Converter Studio', 'converter-studio' ),
			__( 'Converter Studio', 'converter-studio' ),
			'upload_files',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( ! defined( 'CONVERTER_STUDIO_PRO_VERSION' ) ) {
			array_unshift(
				$links,
				sprintf(
					'<a href="%s" target="_blank" rel="noopener" style="font-weight:600">%s</a>',
					esc_url( self::PRO_URL ),
					esc_html__( 'Get Pro', 'converter-studio' )
				)
			);
		}
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( self::url( 'settings' ) ),
				esc_html__( 'Settings', 'converter-studio' )
			)
		);
		return $links;
	}

	/**
	 * The task types something on this site can do: this plugin's own, and those an add-on does now.
	 *
	 * @return string[]
	 */
	public static function available_tasks() {
		$own = Queue::TASKS;
		/**
		 * The task types that may be queued on this site. An add-on adds the types it does now (of those it
		 * registered with converter_studio_task_types).
		 *
		 * @param string[] $tasks Task types.
		 */
		$tasks = apply_filters( 'converter_studio_available_tasks', $own );
		return array_values( array_intersect( Queue::tasks(), is_array( $tasks ) ? $tasks : $own ) );
	}

	/**
	 * What Converter Studio Pro adds, with the way to get it (on this plugin's own pages only, and not
	 * when Pro is active).
	 */
	private static function render_pro_card() {
		if ( defined( 'CONVERTER_STUDIO_PRO_VERSION' ) ) {
			return;
		}
		?>
		<section class="cvs-card cvs-card-wide cvs-pro" id="cvs-pro">
			<h2><?php esc_html_e( 'Converter Studio Pro', 'converter-studio' ); ?></h2>
			<p><?php esc_html_e( 'Everything in this plugin stays free, with no limits of its own. Converter Studio Pro is a separate plugin that comes with converter.studio All Apps, Pro and Premium, for any number of sites. Get Pro and you also have:', 'converter-studio' ); ?></p>
			<ul class="cvs-list">
				<li><strong><?php esc_html_e( 'iPhone videos to MP4.', 'converter-studio' ); ?></strong> <?php esc_html_e( 'MOV and HEVC videos that Chrome and Firefox cannot play become H.264 MP4s with a poster image, made to fit your upload limit: before they upload and for your whole library, in the browser, with the desktop app, on your server or on converter.studio.', 'converter-studio' ); ?></li>
				<li><strong><?php esc_html_e( 'Conversion in the background.', 'converter-studio' ); ?></strong> <?php esc_html_e( 'No page has to stay open: uploads from apps, forms, other authors and imports are converted as they arrive.', 'converter-studio' ); ?></li>
				<li><strong><?php esc_html_e( 'converter.studio as an engine.', 'converter-studio' ); ?></strong> <?php esc_html_e( 'AVIF, HEIC photos, video and Office documents to PDF on any hosting, with your plan’s credits.', 'converter-studio' ); ?></li>
				<li><strong><?php esc_html_e( 'WP-CLI commands', 'converter-studio' ); ?></strong> <?php esc_html_e( 'and updates from converter.studio.', 'converter-studio' ); ?></li>
			</ul>
			<p class="cvs-actions">
				<a class="button button-primary" href="<?php echo esc_url( self::PRO_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get Converter Studio Pro', 'converter-studio' ); ?></a>
				<a class="button" href="<?php echo esc_url( self::PRO_URL . '#compare' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Compare Free and Pro', 'converter-studio' ); ?></a>
			</p>
		</section>
		<?php
	}

	/**
	 * In the media modal and on an attachment's edit screen: what the compressed versions of the image's
	 * files save, with a button that serves the originals again (admin.js sends it).
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @param \WP_Post|mixed       $post   Attachment.
	 * @return array<string, mixed>
	 */
	public static function attachment_fields( $fields, $post ) {
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		$record = Compress::get( $post->ID );
		if ( ! $record['files'] ) {
			return $fields;
		}
		$before = 0;
		$after  = 0;
		foreach ( $record['files'] as $file ) {
			$before += (int) $file['before'];
			$after  += (int) $file['bytes'];
		}
		$count = count( $record['files'] );
		$text  = sprintf(
			/* translators: 1: size of the originals, 2: size of their compressed versions, 3: percent, 4: number of files. */
			_n( '%1$s → %2$s (%3$d%% smaller), %4$d file. Visitors get the compressed version; the original file is kept as it is.', '%1$s → %2$s (%3$d%% smaller), %4$d files. Visitors get the compressed versions; the original files are kept as they are.', $count, 'converter-studio' ),
			size_format( $before ),
			size_format( $after ),
			$before ? (int) round( ( $before - $after ) / $before * 100 ) : 0,
			$count
		);
		$html = '<span class="cvs-compressed-info">' . esc_html( $text ) . '</span> <button type="button" class="button button-small cvs-uncompress" data-id="' . esc_attr( (string) $post->ID ) . '">' . esc_html__( 'Use the originals again', 'converter-studio' ) . '</button>';

		$fields['converter_studio_compressed'] = array(
			'label'         => __( 'Compressed by Converter Studio', 'converter-studio' ),
			'input'         => 'html',
			'html'          => $html,
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);
		return $fields;
	}

	/**
	 * URL of a tab of the plugin's page.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function url( $tab = 'overview' ) {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => $tab,
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * The tab being shown.
	 *
	 * @return string
	 */
	private static function tab() {
		// While the welcome screen's question is open, the page opens on it.
		$default = current_user_can( 'manage_options' ) && Welcome::pending() ? 'welcome' : 'overview';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which tab to show.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : $default;
		$tabs = array( 'overview', 'scan' );
		if ( current_user_can( 'manage_options' ) ) {
			$tabs[] = 'settings';
			$tabs[] = 'welcome';
		}
		return in_array( $tab, $tabs, true ) ? $tab : 'overview';
	}

	/**
	 * Scripts: the full app on the plugin's page, the queue runner on the media screens.
	 *
	 * @param string $hook Page hook.
	 */
	public static function enqueue( $hook ) {
		$mode = self::mode( $hook );
		if ( 'uploader' !== $mode && current_user_can( 'upload_files' ) ) {
			self::register( $mode );
		}
	}

	/**
	 * Wherever the media modal loads (post editor, widgets, Customizer), the uploader hook comes along so
	 * HEIC photos (and what an add-on's upload converters take) are converted before they upload.
	 */
	public static function enqueue_uploader() {
		if ( is_admin() && current_user_can( 'upload_files' ) ) {
			self::register( self::mode( '' ) );
		}
	}

	/**
	 * What admin.js does on this screen: page (the plugin's page), media (Media Library and Add New:
	 * uploader hook and queue runner) or uploader (only the uploader hook).
	 *
	 * @param string $hook Page hook, when known.
	 * @return string
	 */
	private static function mode( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ( self::$page && $hook === self::$page ) || ( $screen && 'media_page_' . self::SLUG === $screen->id ) ) {
			return 'page';
		}
		if ( $screen && in_array( $screen->id, self::MEDIA_SCREENS, true ) ) {
			return 'media';
		}
		return 'uploader';
	}

	/**
	 * Registers and enqueues admin.js with its settings, once per page.
	 *
	 * @param string $mode page, media or uploader.
	 */
	private static function register( $mode ) {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		// Not 'heartbeat': plugins such as Heartbeat Control deregister it, and a missing dependency would drop
		// admin.js altogether. The page uses the heartbeat when it is there and polls when it is not.
		$deps = array( 'wp-api-fetch', 'wp-i18n', 'jquery' );
		if ( 'page' !== $mode ) {
			// The uploader hook wraps wp.Uploader and the Add New uploader's settings: they must exist first.
			$deps[] = wp_script_is( 'plupload-handlers', 'enqueued' ) ? 'plupload-handlers' : 'wp-plupload';
		}
		$dist = plugins_url( 'dist/', CONVERTER_STUDIO_FILE );
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin.css', CONVERTER_STUDIO_FILE ), array(), CONVERTER_STUDIO_VERSION );
		wp_enqueue_script( self::HANDLE, $dist . 'admin.js', $deps, CONVERTER_STUDIO_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'converter-studio' );
		$settings = Settings::all();
		$config   = array(
			'mode'       => $mode,
			'tab'        => 'page' === $mode ? self::tab() : '',
			'version'    => CONVERTER_STUDIO_VERSION,
			'rest'       => Rest::NS,
			// For the release a closing page sends (navigator.sendBeacon cannot go through apiFetch).
			'restRoot'   => rest_url( Rest::NS ),
			'dist'       => $dist,
			'canManage'  => current_user_can( 'manage_options' ),
			'maxUpload'  => (int) wp_max_upload_size(),
			// PHP drops files past this count in one request; copies are sent in smaller batches.
			'maxFiles'   => max( 1, (int) ini_get( 'max_file_uploads' ) ),
			'settings'   => array(
				'format'     => $settings['format'],
				'autoHeic'   => (bool) $settings['auto_heic'],
				'autoPoster' => (bool) $settings['auto_poster'],
				'resize'     => (bool) $settings['resize'],
				'compress'   => (bool) $settings['compress'],
			),
			// Bulk steps the welcome screen asked for, started once by the Overview.
			'start'      => 'page' === $mode && 'overview' === self::tab() ? Welcome::take_start() : array(),
			'pricingUrl' => self::PRICING_URL,
			'proUrl'     => defined( 'CONVERTER_STUDIO_PRO_VERSION' ) ? '' : self::PRO_URL,
			// The task types this site's engines can do: this plugin's, and those an add-on adds.
			'tasks'      => self::available_tasks(),
			'mediaUrl'   => admin_url( 'upload.php' ),
			// Who converts on this page (the settings' choice; the page's picker may change it for itself).
			'engine'     => (string) Settings::get( 'engine' ),
			'server'     => Server::status(),
			// Engines other plugins add: the task types each takes and what the page says while it works.
			'engines'    => (object) array_map(
				static function ( $engine ) {
					return array(
						'tasks'   => $engine['tasks'],
						'working' => $engine['working'],
					);
				},
				Settings::extra_engines()
			),
			'download'   => Desktop::DOWNLOAD_URL,
		);
		wp_add_inline_script( self::HANDLE, 'window.converterStudioConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Heartbeat: tells open pages how much is queued, so they wake up for new uploads.
	 *
	 * @param array<string, mixed> $response Response.
	 * @param array<string, mixed> $data     Data sent.
	 * @return array<string, mixed>
	 */
	public static function heartbeat( $response, $data ) {
		if ( ! empty( $data['converter_studio_queue'] ) && current_user_can( 'upload_files' ) ) {
			$counts                               = Queue::counts();
			$response['converter_studio_queue']   = array_sum( $counts['queued'] );
			$response['converter_studio_desktop'] = Desktop::working();
		}
		return $response;
	}

	/**
	 * The page. Overview and scan are filled in by admin.js; settings is a normal options form.
	 */
	public static function render() {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		// The result of the "Disconnect" form (Desktop::disconnect_form); only picks a notice.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$disconnected = isset( $_GET['cvs-disconnected'] ) ? sanitize_key( wp_unslash( $_GET['cvs-disconnected'] ) ) : '';
		$tab          = self::tab();
		$tabs         = array(
			'overview' => __( 'Overview', 'converter-studio' ),
			'scan'     => __( 'Media health scan', 'converter-studio' ),
		);
		if ( current_user_can( 'manage_options' ) ) {
			$tabs['settings'] = __( 'Settings', 'converter-studio' );
			if ( 'welcome' === $tab || Welcome::pending() ) {
				$tabs = array( 'welcome' => __( 'Welcome', 'converter-studio' ) ) + $tabs;
			}
		}
		?>
		<div class="wrap cvs-wrap">
			<h1><?php esc_html_e( 'Converter Studio', 'converter-studio' ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Converter Studio sections', 'converter-studio' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $key ) ); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div id="cvs-notices" aria-live="polite"></div>
			<?php if ( '' !== $disconnected ) : ?>
				<div class="notice notice-<?php echo '1' === $disconnected ? 'success' : 'error'; ?> inline"><p>
					<?php
					if ( '1' === $disconnected ) {
						esc_html_e( 'The desktop app was disconnected. Its key no longer works on this site.', 'converter-studio' );
					} else {
						esc_html_e( 'That desktop app was not found.', 'converter-studio' );
					}
					?>
			</p></div>
			<?php endif; ?>
			<?php
			if ( 'welcome' === $tab ) {
				Welcome::render();
			} elseif ( 'settings' === $tab ) {
				self::render_settings();
			} elseif ( 'scan' === $tab ) {
				self::render_scan();
			} else {
				self::render_overview();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Overview: the queue, the savings, bulk actions.
	 */
	private static function render_overview() {
		$settings = Settings::all();
		$format   = 'webp' === $settings['format'] ? 'WebP' : 'AVIF';
		?>
		<div class="cvs-grid">
			<section class="cvs-card" id="cvs-queue-card">
				<h2><?php esc_html_e( 'Conversion queue', 'converter-studio' ); ?></h2>
				<p class="cvs-muted"><?php esc_html_e( 'Files are converted while this page or a Media Library page is open, in this browser or on your server, or by the desktop app while it runs. The queue is kept on your site: closing the tab pauses the work, and it continues the next time.', 'converter-studio' ); ?></p>
				<div id="cvs-queue" class="cvs-queue"><p><?php esc_html_e( 'Loading…', 'converter-studio' ); ?></p></div>
				<?php self::render_desktop_box(); ?>
			</section>
			<section class="cvs-card" id="cvs-engine-card">
				<?php self::render_engine_choice( 'page' ); ?>
			</section>
			<section class="cvs-card" id="cvs-savings-card">
				<h2><?php esc_html_e( 'Savings', 'converter-studio' ); ?></h2>
				<div id="cvs-savings"><p><?php esc_html_e( 'Loading…', 'converter-studio' ); ?></p></div>
			</section>
			<section class="cvs-card" id="cvs-bulk-card">
				<h2><?php esc_html_e( 'Whole library', 'converter-studio' ); ?></h2>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<p>
						<?php
						/* translators: %s: AVIF or WebP. */
						echo esc_html( sprintf( __( 'Make %s copies of every image in the Media Library, including all of its sizes. The originals are kept; visitors whose browsers cannot show the copies get the originals.', 'converter-studio' ), $format ) );
						?>
					</p>
					<p class="cvs-actions">
						<button type="button" class="button button-primary" id="cvs-bulk-start">
							<?php
							/* translators: %s: AVIF or WebP. */
							echo esc_html( sprintf( __( 'Convert all images to %s', 'converter-studio' ), $format ) );
							?>
						</button>
						<button type="button" class="button" id="cvs-restore-all"><?php esc_html_e( 'Remove all copies', 'converter-studio' ); ?></button>
					</p>
					<p class="cvs-muted"><?php esc_html_e( 'Removing copies deletes only the files this plugin made; your originals are never changed. Pages that a page cache or CDN saved before the removal still point at the copies and show broken images until you clear that cache.', 'converter-studio' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'An administrator can convert the whole library. Your own uploads are converted when they are queued.', 'converter-studio' ); ?></p>
				<?php endif; ?>
			</section>
			<?php if ( current_user_can( 'manage_options' ) && ( $settings['compress'] || Compress::totals()['images'] ) ) : ?>
				<section class="cvs-card" id="cvs-compress-card">
					<h2><?php esc_html_e( 'Compressed versions', 'converter-studio' ); ?></h2>
					<div id="cvs-compress-totals"><p><?php esc_html_e( 'Loading…', 'converter-studio' ); ?></p></div>
					<p class="cvs-actions">
						<?php if ( $settings['compress'] ) : ?>
							<button type="button" class="button button-primary" id="cvs-compress-start"><?php esc_html_e( 'Compress all images', 'converter-studio' ); ?></button>
						<?php endif; ?>
						<button type="button" class="button" id="cvs-compress-restore"><?php esc_html_e( 'Use all originals again', 'converter-studio' ); ?></button>
					</p>
					<p class="cvs-muted"><?php esc_html_e( 'Compressed versions are new files in uploads/converter-studio/compressed, served to visitors instead of the originals. The original files are never changed. Using the originals again deletes the versions; pages that a page cache or CDN saved before then still point at them until you clear that cache.', 'converter-studio' ); ?></p>
				</section>
			<?php endif; ?>
		</div>
		<?php self::render_pro_card(); ?>
		<?php
	}

	/**
	 * Health scan: the results are drawn by admin.js.
	 */
	private static function render_scan() {
		?>
		<section class="cvs-card cvs-card-wide">
			<h2><?php esc_html_e( 'Media health scan', 'converter-studio' ); ?></h2>
			<p class="cvs-muted"><?php esc_html_e( 'Finds files that cause trouble on the web: HEIC photos and iPhone videos most browsers cannot show, oversized images and GIFs, images without AVIF or WebP copies, videos without a poster image, and Office documents without a PDF version. The scan only reads your database; nothing leaves your site.', 'converter-studio' ); ?></p>
			<p><button type="button" class="button button-primary" id="cvs-scan-start"><?php esc_html_e( 'Scan the Media Library', 'converter-studio' ); ?></button></p>
			<div id="cvs-scan-progress" aria-live="polite"></div>
			<div id="cvs-scan-results"></div>
		</section>
		<section class="cvs-card cvs-card-wide" id="cvs-engine-card">
			<?php self::render_engine_choice( 'page' ); ?>
			<?php self::render_desktop_box(); ?>
		</section>
		<?php
	}

	/**
	 * Settings form and the Pro section.
	 */
	private static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s         = Settings::all();
		$threshold = (int) apply_filters( 'big_image_size_threshold', 2560, array( 0, 0 ), '', 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
		$name      = Settings::OPTION;
		// Pages outside the Settings menu show "Settings saved." only when they ask for it.
		settings_errors();
		?>
		<?php
		/**
		 * Lets an add-on show its own card above the settings.
		 */
		do_action( 'converter_studio_settings_top' );
		?>
		<form method="post" action="options.php" class="cvs-card cvs-card-wide">
			<?php settings_fields( 'converter_studio_settings' ); ?>
			<?php self::render_engine_choice( 'settings' ); ?>
			<h2><?php esc_html_e( 'Images', 'converter-studio' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Copy format', 'converter-studio' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[format]" value="avif" <?php checked( 'avif', $s['format'] ); ?>> <?php esc_html_e( 'AVIF (smallest files; every current browser shows it)', 'converter-studio' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[format]" value="webp" <?php checked( 'webp', $s['format'] ); ?>> <?php esc_html_e( 'WebP (faster to make, a little larger)', 'converter-studio' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'After a change, images keep their old copies until the new ones are made, and the old files stay on disk for cached pages until you remove all copies.', 'converter-studio' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cvs-quality"><?php esc_html_e( 'Quality', 'converter-studio' ); ?></label></th>
					<td>
						<select id="cvs-quality" name="<?php echo esc_attr( $name ); ?>[quality]">
							<option value="smaller" <?php selected( 'smaller', $s['quality'] ); ?>><?php esc_html_e( 'Smaller files', 'converter-studio' ); ?></option>
							<option value="balanced" <?php selected( 'balanced', $s['quality'] ); ?>><?php esc_html_e( 'Balanced', 'converter-studio' ); ?></option>
							<option value="higher" <?php selected( 'higher', $s['quality'] ); ?>><?php esc_html_e( 'Higher quality', 'converter-studio' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Compression', 'converter-studio' ); ?></th>
					<td>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[compress_seen]" value="1">
						<fieldset>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[compress]" value="1" <?php checked( $s['compress'] ); ?>> <?php esc_html_e( 'Make compressed versions of JPEG and PNG images and all their sizes, and serve them instead of the originals (JPEG with MozJPEG at the quality above, PNG without loss). The original files stay as they are.', 'converter-studio' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[strip_meta]" value="1" <?php checked( $s['strip_meta'] ); ?>> <?php esc_html_e( 'Leave camera data out of the compressed versions (EXIF and XMP: GPS location, camera, dates); the colour profile stays. The original files keep theirs.', 'converter-studio' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'New uploads are compressed as they arrive; the whole library from the Overview. A change of quality applies to files compressed after it.', 'converter-studio' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Serving', 'converter-studio' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[serve]" value="1" <?php checked( $s['serve'] ); ?>> <?php esc_html_e( 'Show the copies to visitors with a <picture> element (the original stays as the fallback)', 'converter-studio' ); ?></label>
						<p class="description"><?php esc_html_e( 'If you use a page cache, clear it once after changing this.', 'converter-studio' ); ?></p>
					</td>
				</tr>
			</table>
			<h2><?php esc_html_e( 'New uploads', 'converter-studio' ); ?></h2>
			<p class="cvs-muted"><?php esc_html_e( 'HEIC photos added from an admin page are converted in your browser before they upload. Other new files are queued and converted while a Media Library or Converter Studio page is open.', 'converter-studio' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Convert automatically', 'converter-studio' ); ?></th>
					<td>
						<fieldset>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto_modern]" value="1" <?php checked( $s['auto_modern'] ); ?>> <?php esc_html_e( 'Make AVIF or WebP copies of new images', 'converter-studio' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto_heic]" value="1" <?php checked( $s['auto_heic'] ); ?>> <?php esc_html_e( 'Convert HEIC photos to JPEG', 'converter-studio' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto_poster]" value="1" <?php checked( $s['auto_poster'] ); ?>> <?php esc_html_e( 'Give videos a poster image (a frame at about 1 second)', 'converter-studio' ); ?></label><br>
							<?php
							/**
							 * Lets an add-on add its own choices for new uploads here, as fields of this form (an add-on's
							 * own option registered in the converter_studio_settings group is saved with it).
							 *
							 * @param string               $name     The settings field name prefix.
							 * @param array<string, mixed> $settings The settings.
							 */
							do_action( 'converter_studio_settings_uploads', $name, $s );
							?>
							<?php if ( ! defined( 'CONVERTER_STUDIO_PRO_VERSION' ) ) : ?>
								<span class="cvs-muted"><?php esc_html_e( 'iPhone videos (MOV, HEVC) to MP4 come with Converter Studio Pro.', 'converter-studio' ); ?> <a href="<?php echo esc_url( self::PRO_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get Pro', 'converter-studio' ); ?></a></span><br>
							<?php endif; ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[resize]" value="1" <?php checked( $s['resize'] ); ?>>
							<?php
							if ( $threshold > 0 ) {
								/* translators: %d: size in pixels, 2560 by default. */
								echo esc_html( sprintf( __( 'Shrink originals larger than %d pixels: a smaller file is made, as WordPress does for big uploads, and the original is kept as it is', 'converter-studio' ), $threshold ) );
							} else {
								esc_html_e( 'Shrink oversized originals (turned off on this site: the big image threshold is disabled)', 'converter-studio' );
							}
							?>
							</label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Server engine', 'converter-studio' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[server_off]" value="1" <?php checked( $s['server_off'] ); ?>> <?php esc_html_e( 'Never convert on this server (no copies while uploading, no server steps from any page)', 'converter-studio' ); ?></label>
					</td>
				</tr>
				<?php
				/**
				 * Lets an add-on add its own rows (<tr>) to this table, as fields of this form (an add-on's own
				 * option registered in the converter_studio_settings group is saved with it).
				 *
				 * @param string               $name     The settings field name prefix.
				 * @param array<string, mixed> $settings The settings.
				 */
				do_action( 'converter_studio_settings_rows', $name, $s );
				?>
			</table>
			<?php submit_button(); ?>
		</form>

		<section class="cvs-card cvs-card-wide" id="cvs-devices">
			<h2><?php esc_html_e( 'Connected desktop apps', 'converter-studio' ); ?></h2>
			<?php self::render_devices(); ?>
		</section>

		<section class="cvs-card cvs-card-wide cvs-privacy">
			<h2><?php esc_html_e( 'Privacy', 'converter-studio' ); ?></h2>
			<p><?php echo esc_html( (string) apply_filters( 'converter_studio_privacy_text', __( 'This plugin makes no requests to other servers. Conversion happens in your browser with code that ships inside the plugin, on your own server, or in the Converter Studio desktop app on your computer; files go only between those and your own site. The desktop app, if you use it, also asks converter.studio about its free monthly limit for large files (no file, file name or site details are sent).', 'converter-studio' ) ) ); ?></p>
		</section>

		<?php self::render_pro_card(); ?>
		<?php
	}

	/**
	 * The engines with what each is good and bad at, and whether it works on this site now.
	 *
	 * @return array<string, array{label: string, summary: string, pros: string[], cons: string[], available: bool, reason: string, notes: string[]}>
	 */
	public static function engine_options() {
		$server_notes = array();
		$caps         = Server::capabilities();
		if ( ! Server::addon_tasks() ) {
			$server_notes[] = __( 'Images only: poster images of videos are made in the browser or by the desktop app.', 'converter-studio' );
		}
		if ( ! $caps['heic'] ) {
			$server_notes[] = __( 'Your server’s image library can’t read HEIC photos.', 'converter-studio' );
		}
		$server_reason = '';
		if ( Server::off() ) {
			$server_reason = __( 'Turned off in the settings.', 'converter-studio' );
		} elseif ( ! Server::makes_copies() ) {
			$server_reason = 'image/avif' === Settings::copy_mime()
				? __( 'Your server’s image library can’t make AVIF. Choose WebP in the settings, or another engine.', 'converter-studio' )
				: __( 'Your server’s image library can’t make WebP.', 'converter-studio' );
		}
		$options = array(
			'auto'    => array(
				'label'     => __( 'Automatic (recommended)', 'converter-studio' ),
				'summary'   => __( 'Your server does what it can; this browser does the rest.', 'converter-studio' ),
				'pros'      => array(
					__( 'Nothing to set up.', 'converter-studio' ),
					__( 'New uploads get their copies on the server as they arrive, when it can make them.', 'converter-studio' ),
				),
				'cons'      => array(
					__( 'Work the browser does needs this page open.', 'converter-studio' ),
					__( 'Office documents still need the desktop app.', 'converter-studio' ),
				),
				'available' => true,
				'reason'    => '',
				'notes'     => array(),
			),
			'browser' => array(
				'label'     => __( 'This browser', 'converter-studio' ),
				'summary'   => __( 'Converts on your computer, inside this page.', 'converter-studio' ),
				'pros'      => array(
					__( 'Free and unlimited, nothing to install.', 'converter-studio' ),
					__( 'AVIF works even when your server can’t make it.', 'converter-studio' ),
					__( 'Files go only between your computer and your site.', 'converter-studio' ),
				),
				'cons'      => array(
					__( 'This page must stay open while it works.', 'converter-studio' ),
					__( 'Uses your computer’s processor and battery.', 'converter-studio' ),
					__( 'HEIC photos depend on the browser: Safari, or Chrome and Edge on Mac or on Windows with HEVC support.', 'converter-studio' ),
				),
				'available' => true,
				'reason'    => '',
				'notes'     => array(),
			),
			'server'  => array(
				'label'     => __( 'This server', 'converter-studio' ),
				'summary'   => __( 'Your web host converts, with its own image library.', 'converter-studio' ),
				'pros'      => array(
					__( 'New uploads are converted as they arrive.', 'converter-studio' ),
					__( 'Nothing to install; works from any device.', 'converter-studio' ),
				),
				'cons'      => array(
					__( 'Depends on your host’s image library (AVIF is often missing).', 'converter-studio' ),
					__( 'Uses your hosting’s processor, which can slow the site on shared hosting.', 'converter-studio' ),
					__( 'Bulk runs need this page open.', 'converter-studio' ),
				),
				'available' => '' === $server_reason,
				'reason'    => $server_reason,
				'notes'     => $server_notes,
			),
			'desktop' => array(
				'label'     => __( 'Desktop app', 'converter-studio' ),
				'summary'   => __( 'The free Converter Studio app on your computer does the work.', 'converter-studio' ),
				'pros'      => array(
					__( 'Fastest for large libraries; this page can be closed.', 'converter-studio' ),
					__( 'Office documents to PDF.', 'converter-studio' ),
				),
				'cons'      => array(
					__( 'Needs the free app on Windows, macOS or Linux, open while it works.', 'converter-studio' ),
					__( 'The app’s free limits: 500 MB per file, plus a few larger files each month.', 'converter-studio' ),
				),
				'available' => true,
				'reason'    => '',
				'notes'     => array(),
			),
		);
		/**
		 * Lines an add-on adds to this plugin's engines (auto, browser, server, desktop): pros, cons and
		 * notes about what it brings to each. Only those three lists are taken from the result; the rest
		 * (label, summary, whether the engine works here) stays this plugin's.
		 *
		 * @param array<string, array<string, mixed>> $options The engines, as described above.
		 */
		$filtered = apply_filters( 'converter_studio_engine_options', $options );
		foreach ( array_keys( $options ) as $key ) {
			foreach ( array( 'pros', 'cons', 'notes' ) as $list ) {
				if ( isset( $filtered[ $key ][ $list ] ) && is_array( $filtered[ $key ][ $list ] ) ) {
					$options[ $key ][ $list ] = array_values( array_map( 'strval', array_filter( $filtered[ $key ][ $list ], 'is_scalar' ) ) );
				}
			}
		}
		// Engines other plugins add come last, shown the same way.
		foreach ( Settings::extra_engines() as $key => $engine ) {
			unset( $engine['tasks'], $engine['working'] );
			$options[ $key ] = $engine;
		}
		return $options;
	}

	/**
	 * The engine choice: in the settings (the site's default, with each option's pros and cons) or on a
	 * page (who converts on this page; the pros and cons behind "Which should I pick?").
	 *
	 * @param string $context settings or page.
	 */
	private static function render_engine_choice( $context ) {
		$current  = (string) Settings::get( 'engine' );
		$settings = 'settings' === $context;
		$name     = $settings ? Settings::OPTION . '[engine]' : 'cvs-engine';
		?>
		<div class="cvs-engines" data-context="<?php echo esc_attr( $context ); ?>">
			<h2><?php $settings ? esc_html_e( 'Engine', 'converter-studio' ) : esc_html_e( 'Who converts', 'converter-studio' ); ?></h2>
			<p class="cvs-muted">
				<?php
				if ( $settings ) {
					esc_html_e( 'Who does the work by default. Each page can pick another engine for itself.', 'converter-studio' );
				} else {
					esc_html_e( 'Applies to the buttons on this page. The default is in the settings.', 'converter-studio' );
				}
				?>
			</p>
			<fieldset class="cvs-engine-list">
				<legend class="screen-reader-text"><?php esc_html_e( 'Engine', 'converter-studio' ); ?></legend>
				<?php foreach ( self::engine_options() as $key => $option ) : ?>
					<div class="cvs-engine<?php echo $option['available'] ? '' : ' cvs-engine-off'; ?>" data-engine="<?php echo esc_attr( $key ); ?>">
						<label>
							<input type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $key ); ?>" <?php checked( $current, $key ); ?> <?php disabled( ! $option['available'] && ! $settings ); ?>>
							<strong><?php echo esc_html( $option['label'] ); ?></strong>
						</label>
						<span class="cvs-muted"><?php echo esc_html( $option['summary'] ); ?></span>
						<p class="cvs-engine-reason cvs-error"<?php echo $option['available'] ? ' hidden' : ''; ?>><?php echo esc_html( $option['reason'] ); ?></p>
						<?php foreach ( $option['notes'] as $note ) : ?>
							<p class="cvs-engine-note cvs-muted"><?php echo esc_html( $note ); ?></p>
						<?php endforeach; ?>
						<?php if ( $settings ) : ?>
							<?php self::render_pros_cons( $option ); ?>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</fieldset>
			<?php if ( ! $settings ) : ?>
				<details class="cvs-engine-help">
					<summary><?php esc_html_e( 'Which should I pick?', 'converter-studio' ); ?></summary>
					<?php foreach ( self::engine_options() as $key => $option ) : ?>
						<div class="cvs-engine-help-item" data-engine="<?php echo esc_attr( $key ); ?>">
							<h3><?php echo esc_html( $option['label'] ); ?></h3>
							<?php self::render_pros_cons( $option ); ?>
						</div>
					<?php endforeach; ?>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Two short lists: pros and cons of an engine.
	 *
	 * @param array{pros: string[], cons: string[]} $option Engine.
	 */
	private static function render_pros_cons( $option ) {
		?>
		<div class="cvs-pros-cons">
			<div class="cvs-pros">
				<span><?php esc_html_e( 'Pros', 'converter-studio' ); ?></span>
				<ul>
					<?php foreach ( $option['pros'] as $pro ) : ?>
						<li><?php echo esc_html( $pro ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="cvs-cons">
				<span><?php esc_html_e( 'Cons', 'converter-studio' ); ?></span>
				<ul>
					<?php foreach ( $option['cons'] as $con ) : ?>
						<li><?php echo esc_html( $con ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
		<?php
	}

	/**
	 * "Do it with the desktop app" and the app's progress (filled in by admin.js).
	 */
	private static function render_desktop_box() {
		?>
		<div class="cvs-desktop" id="cvs-desktop">
			<p class="cvs-actions">
				<button type="button" class="button" id="cvs-desktop-start"><?php esc_html_e( 'Do it with the desktop app', 'converter-studio' ); ?></button>
			</p>
			<div id="cvs-desktop-status" aria-live="polite"></div>
			<?php if ( Desktop::devices( get_current_user_id() ) ) : ?>
				<details class="cvs-my-devices">
					<summary><?php esc_html_e( 'Your connected desktop apps', 'converter-studio' ); ?></summary>
					<?php self::render_devices( true ); ?>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The desktop apps connected to this site, each with "Disconnect": all of them in the settings, the
	 * user's own on the plugin's page.
	 *
	 * @param bool $mine Only the current user's.
	 */
	private static function render_devices( $mine = false ) {
		$devices = Desktop::devices( $mine ? get_current_user_id() : 0 );
		if ( ! $devices ) {
			echo '<p class="cvs-muted">' . esc_html__( 'None yet. “Do it with the desktop app” connects one; it asks on your computer first.', 'converter-studio' ) . '</p>';
			return;
		}
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<p class="cvs-muted"><?php esc_html_e( 'Each app can only convert media through this plugin, as the user who connected it. Disconnecting stops its key at once; an app unused for 90 days is disconnected by itself.', 'converter-studio' ); ?></p>
		<table class="widefat striped cvs-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Computer', 'converter-studio' ); ?></th>
					<th><?php esc_html_e( 'User', 'converter-studio' ); ?></th>
					<th><?php esc_html_e( 'Connected', 'converter-studio' ); ?></th>
					<th><?php esc_html_e( 'Last seen', 'converter-studio' ); ?></th>
					<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'converter-studio' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $devices as $device ) : ?>
					<?php $user = get_userdata( $device['user'] ); ?>
					<tr data-device="<?php echo esc_attr( $device['id'] ); ?>">
						<td><?php echo esc_html( $device['name'] ); ?></td>
						<td><?php echo esc_html( $user ? $user->display_name : '#' . $device['user'] ); ?></td>
						<td><?php echo esc_html( wp_date( $format, $device['created'] ) ); ?></td>
						<td><?php echo esc_html( wp_date( $format, $device['seen'] ) ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="converter_studio_disconnect">
								<input type="hidden" name="device" value="<?php echo esc_attr( $device['id'] ); ?>">
								<?php wp_nonce_field( 'converter_studio_disconnect' ); ?>
								<button type="submit" class="button-link cvs-link-danger"><?php esc_html_e( 'Disconnect', 'converter-studio' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
