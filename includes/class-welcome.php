<?php
/**
 * The welcome screen (Media → Converter Studio → Welcome): the choices an administrator makes once, with
 * whether to compress the original images at the top. Activation does not redirect anywhere: until the
 * choice is made, a notice on admin screens leads to it, and the plugin's page opens on it. The notice
 * goes for good once the choice is made, or when it is dismissed.
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Welcome screen and its notice.
 */
class Welcome {

	/**
	 * Option: array{decided: int, dismissed: int} (times).
	 */
	const OPTION = 'converter_studio_welcome';

	/**
	 * User option (this site's, on a network): the bulk steps the welcome screen asked for, which the
	 * Overview starts when it opens.
	 */
	const START = 'converter_studio_welcome_start';

	const ACTION_SAVE    = 'converter_studio_welcome';
	const ACTION_DISMISS = 'converter_studio_welcome_dismiss';
	const NOTICE_HANDLE  = 'converter-studio-welcome-notice';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'notice_script' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( __CLASS__, 'save' ) );
		add_action( 'admin_post_' . self::ACTION_DISMISS, array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * The stored state.
	 *
	 * @return array{decided: int, dismissed: int}
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'decided'   => isset( $state['decided'] ) ? (int) $state['decided'] : 0,
			'dismissed' => isset( $state['dismissed'] ) ? (int) $state['dismissed'] : 0,
		);
	}

	/**
	 * Whether the compression choice is still open (and the notice not dismissed).
	 *
	 * @return bool
	 */
	public static function pending() {
		$state = self::state();
		return ! $state['decided'] && ! $state['dismissed'];
	}

	/**
	 * Records that the administrator made the choice (on this screen or in the settings).
	 */
	public static function decided() {
		$state = self::state();
		if ( ! $state['decided'] ) {
			$state['decided'] = time();
			update_option( self::OPTION, $state, false );
		}
	}

	/**
	 * Whether the current screen is the welcome screen itself.
	 *
	 * @return bool
	 */
	private static function on_welcome() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a tab.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// Without a tab the plugin's page opens on the welcome screen while the question is open.
		return $screen && 'media_page_' . Admin::SLUG === $screen->id && ( 'welcome' === $tab || ( '' === $tab && self::pending() ) );
	}

	/**
	 * The URL that dismisses the notice for good.
	 *
	 * @return string
	 */
	private static function dismiss_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_DISMISS ), self::ACTION_DISMISS );
	}

	/**
	 * The notice on every admin screen while the choice is open.
	 */
	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) || ! self::pending() || self::on_welcome() ) {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible cvs-welcome-notice" data-dismiss="<?php echo esc_url( self::dismiss_url() ); ?>">
			<p>
				<strong><?php esc_html_e( 'Converter Studio', 'converter-studio' ); ?>:</strong>
				<?php esc_html_e( 'Should visitors get compressed versions of your JPEG and PNG images? Your original files would stay as they are. Choose on the welcome screen, where a few other choices wait as well.', 'converter-studio' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( Admin::url( 'welcome' ) ); ?>"><?php esc_html_e( 'Open the welcome screen', 'converter-studio' ); ?></a>
				<a class="button-link" href="<?php echo esc_url( self::dismiss_url() ); ?>"><?php esc_html_e( 'Dismiss', 'converter-studio' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Makes the notice's close button dismiss it for good, not just for this page view.
	 */
	public static function notice_script() {
		if ( ! current_user_can( 'manage_options' ) || ! self::pending() ) {
			return;
		}
		wp_register_script( self::NOTICE_HANDLE, false, array(), CONVERTER_STUDIO_VERSION, true );
		wp_enqueue_script( self::NOTICE_HANDLE );
		wp_add_inline_script(
			self::NOTICE_HANDLE,
			"document.addEventListener('click',function(e){var b=e.target&&e.target.closest&&e.target.closest('.cvs-welcome-notice .notice-dismiss');if(!b){return;}var n=b.closest('.cvs-welcome-notice');if(n&&window.fetch){fetch(n.getAttribute('data-dismiss'),{credentials:'same-origin'});}});"
		);
	}

	/**
	 * The notice's "Dismiss": it does not come back.
	 */
	public static function dismiss() {
		check_admin_referer( self::ACTION_DISMISS );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'converter-studio' ), 403 );
		}
		$state              = self::state();
		$state['dismissed'] = time();
		update_option( self::OPTION, $state, false );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * The welcome screen's form: stores the choices and sends the administrator to the Overview, which
	 * starts the bulk steps asked for.
	 */
	public static function save() {
		check_admin_referer( self::ACTION_SAVE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'converter-studio' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$answer = isset( $_POST['compress'] ) ? sanitize_key( wp_unslash( $_POST['compress'] ) ) : '';
		if ( ! in_array( $answer, array( 'yes', 'no' ), true ) ) {
			wp_safe_redirect( add_query_arg( 'cvs-choose', '1', Admin::url( 'welcome' ) ) );
			exit;
		}
		$compress = 'yes' === $answer;
		$settings = array_merge(
			Settings::all(),
			array(
				'compress'   => $compress,
				'strip_meta' => ! empty( $_POST['strip_meta'] ),
				'resize'     => ! empty( $_POST['resize'] ),
			)
		);
		$start    = array(
			'modern'   => ! empty( $_POST['library_copies'] ),
			'compress' => $compress && ! empty( $_POST['library_compress'] ),
			'resize'   => ! empty( $_POST['resize'] ) && ! empty( $_POST['library_resize'] ),
		);
		// phpcs:enable
		update_option( Settings::OPTION, $settings );
		self::decided();
		$start = array_keys( array_filter( $start ) );
		if ( $start ) {
			update_user_option( get_current_user_id(), self::START, $start );
		}
		wp_safe_redirect( add_query_arg( 'cvs-welcome', '1', Admin::url( 'overview' ) ) );
		exit;
	}

	/**
	 * The bulk steps the welcome screen asked this user's Overview to start (read once).
	 *
	 * @return string[]
	 */
	public static function take_start() {
		global $wpdb;
		$user = get_current_user_id();
		// This site's key only (get_user_option() would also take a network-wide key of the same name).
		$start = get_user_meta( $user, $wpdb->get_blog_prefix() . self::START, true );
		if ( ! is_array( $start ) ) {
			return array();
		}
		delete_user_option( $user, self::START );
		return array_values( array_intersect( array( 'resize', 'modern', 'compress' ), $start ) );
	}

	/**
	 * How many JPEG and PNG images the library holds.
	 *
	 * @return int
	 */
	private static function image_count() {
		$counts = wp_count_attachments( 'image' );
		$total  = 0;
		foreach ( array( 'image/jpeg', 'image/png' ) as $mime ) {
			$total += isset( $counts->$mime ) ? (int) $counts->$mime : 0;
		}
		return $total;
	}

	/**
	 * The welcome screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings  = Settings::all();
		$state     = self::state();
		$format    = 'webp' === $settings['format'] ? 'WebP' : 'AVIF';
		$images    = self::image_count();
		$threshold = (int) apply_filters( 'big_image_size_threshold', 2560, array( 0, 0 ), '', 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
		$answer    = $state['decided'] ? ( $settings['compress'] ? 'yes' : 'no' ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a reminder.
		$choose = isset( $_GET['cvs-choose'] );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cvs-welcome">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>">
			<?php wp_nonce_field( self::ACTION_SAVE ); ?>
			<section class="cvs-card cvs-card-wide">
				<h2><?php esc_html_e( 'Welcome to Converter Studio', 'converter-studio' ); ?></h2>
				<p>
					<?php
					/* translators: %s: AVIF or WebP. */
					echo esc_html( sprintf( __( 'Converter Studio makes %s copies of your images, turns HEIC photos into JPEGs and gives videos a poster image: in your browser, on your server or with the free desktop app. A few choices are yours before it starts.', 'converter-studio' ), $format ) );
					?>
				</p>
			</section>

			<section class="cvs-card cvs-card-wide cvs-welcome-question" id="cvs-welcome-compress">
				<h2><?php esc_html_e( 'Compress your JPEG and PNG images?', 'converter-studio' ); ?></h2>
				<p><?php esc_html_e( 'Besides the copies, Converter Studio can make compressed versions of your JPEG and PNG files, with every size WordPress made of them, and serve them to visitors instead of the originals: in posts, featured images and galleries, also where an older post has the original’s address. Photos are encoded again with MozJPEG at the quality set in Settings (Balanced unless you change it); PNGs are made smaller without any loss (OxiPNG). A version is kept only when it is at least 5% smaller.', 'converter-studio' ); ?></p>
				<p><?php esc_html_e( 'The original files are never changed. The versions are new files in uploads/converter-studio/compressed; one image or the whole library can use its originals again at any time.', 'converter-studio' ); ?></p>
				<?php if ( $choose ) : ?>
					<div class="notice notice-warning inline"><p><?php esc_html_e( 'Choose yes or no first.', 'converter-studio' ); ?></p></div>
				<?php endif; ?>
				<fieldset class="cvs-welcome-choice">
					<legend class="screen-reader-text"><?php esc_html_e( 'Compress your JPEG and PNG images?', 'converter-studio' ); ?></legend>
					<label class="cvs-welcome-option">
						<input type="radio" name="compress" value="yes" required <?php checked( 'yes', $answer ); ?>>
						<strong><?php esc_html_e( 'Yes, serve compressed versions', 'converter-studio' ); ?></strong>
						<span class="cvs-muted"><?php esc_html_e( 'New uploads are compressed as they arrive.', 'converter-studio' ); ?></span>
					</label>
					<label class="cvs-welcome-option">
						<input type="radio" name="compress" value="no" required <?php checked( 'no', $answer ); ?>>
						<strong><?php esc_html_e( 'No, serve the originals', 'converter-studio' ); ?></strong>
						<span class="cvs-muted"><?php esc_html_e( 'Only the copies are made. You can turn compression on later in Settings.', 'converter-studio' ); ?></span>
					</label>
				</fieldset>
				<fieldset class="cvs-welcome-sub">
					<legend class="screen-reader-text"><?php esc_html_e( 'With compression', 'converter-studio' ); ?></legend>
					<label><input type="checkbox" name="strip_meta" value="1" <?php checked( $settings['strip_meta'] ); ?>> <?php esc_html_e( 'Leave camera data out of the compressed versions (EXIF and XMP: GPS location, camera, dates). The colour profile stays, and WordPress keeps the caption and copyright it read on upload. The original files keep theirs.', 'converter-studio' ); ?></label><br>
					<label><input type="checkbox" name="library_compress" value="1" checked>
						<?php
						/* translators: %s: number of images. */
						echo esc_html( sprintf( _n( 'Also compress the %s JPEG or PNG image already in the Media Library', 'Also compress the %s JPEG and PNG images already in the Media Library', $images, 'converter-studio' ), number_format_i18n( $images ) ) );
						?>
					</label>
				</fieldset>
			</section>

			<section class="cvs-card cvs-card-wide">
				<h2><?php esc_html_e( 'Other choices', 'converter-studio' ); ?></h2>
				<fieldset>
					<label><input type="checkbox" name="library_copies" value="1" <?php checked( ! $state['decided'] ); ?>>
						<?php
						/* translators: %s: AVIF or WebP. */
						echo esc_html( sprintf( __( 'Make %s copies of the images already in the Media Library (new uploads get them anyway)', 'converter-studio' ), $format ) );
						?>
					</label><br>
					<?php if ( $threshold > 0 ) : ?>
						<label><input type="checkbox" name="resize" value="1" <?php checked( $settings['resize'] ); ?>>
							<?php
							/* translators: %d: size in pixels, 2560 by default. */
							echo esc_html( sprintf( __( 'Shrink originals larger than %d pixels as they are uploaded: a smaller file is made, as WordPress does for big uploads, and the original is kept as it is', 'converter-studio' ), $threshold ) );
							?>
						</label><br>
						<label class="cvs-welcome-indent"><input type="checkbox" name="library_resize" value="1"> <?php esc_html_e( 'and shrink those already in the Media Library', 'converter-studio' ); ?></label>
					<?php else : ?>
						<input type="hidden" name="resize" value="<?php echo $settings['resize'] ? '1' : ''; ?>">
					<?php endif; ?>
				</fieldset>
				<p class="cvs-muted">
					<?php esc_html_e( 'Where the work is done (this browser, your server or the desktop app), the copy format and the quality are in Settings, where every choice made here can be changed too.', 'converter-studio' ); ?>
					<a href="<?php echo esc_url( Admin::url( 'settings' ) ); ?>"><?php esc_html_e( 'Settings', 'converter-studio' ); ?></a>
				</p>
				<?php submit_button( __( 'Save and start', 'converter-studio' ), 'primary', 'submit', false ); ?>
			</section>
		</form>
		<?php
	}
}
