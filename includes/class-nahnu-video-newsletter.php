<?php
/**
 * Newsletter invitation.
 *
 * After the plugin is installed or updated, site administrators see one
 * small, dismissible invitation to join the Nahnu Plugins newsletter.
 *
 * - "No thanks" (or the X) hides it for good on this site.
 * - "Join" sends only the email address the admin typed, only then, to Nahnu
 *   Plugins through an OttoKit webhook, and hides it for good.
 * - Nothing is ever sent unless the admin presses Join.
 *
 * The request is made by the server (wp_remote_post), not the browser,
 * and carries no site URL, no site data and no usage data: only the
 * fields listed in build_payload().
 *
 * @package Nahnu_Video
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Newsletter {

	/**
	 * Option that stores the answer: '' (not answered), 'subscribed' or 'dismissed'.
	 */
	const OPTION = 'nahnu_video_newsletter';

	/**
	 * OttoKit webhook that adds the person to the Nahnu Plugins newsletter
	 * (MailerPress on nahnuplugins.com, list "Nahnu Video for Bunny Stream").
	 */
	const WEBHOOK_URL = 'https://webhook.ottokit.com/ottokit/c58b6685-b40d-4fba-8a9f-6b713f6ae724';

	const PRIVACY_URL = 'https://www.nahnuplugins.com/privacy-policy/';

	const NONCE_ACTION = 'nahnu_video_newsletter';

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_nahnu_video_newsletter_join', array( __CLASS__, 'ajax_join' ) );
		add_action( 'wp_ajax_nahnu_video_newsletter_dismiss', array( __CLASS__, 'ajax_dismiss' ) );
		add_action( 'admin_post_nahnu_video_newsletter_dismiss', array( __CLASS__, 'post_dismiss' ) );
	}

	/**
	 * The stored answer, or '' when the admin has not answered yet.
	 *
	 * @return string
	 */
	public static function status() {
		$value = get_option( self::OPTION, '' );
		return in_array( $value, array( 'subscribed', 'dismissed' ), true ) ? $value : '';
	}

	/**
	 * Whether the invitation should be shown on the current screen.
	 *
	 * @return bool
	 */
	public static function should_show() {
		if ( '' !== self::status() ) {
			return false;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		/**
		 * Lets a site (or an agency) turn the newsletter invitation off.
		 *
		 * @param bool $show Whether to show the invitation. Default true.
		 */
		if ( ! apply_filters( 'nahnu_video_show_newsletter_prompt', true ) ) {
			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		// Only where it is relevant: the Dashboard, the Plugins screen and
		// this plugin's own screens. Never across every admin page.
		if ( in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return true;
		}
		if ( Nahnu_Video_Post_Type::POST_TYPE === $screen->post_type ) {
			return true;
		}
		return false !== strpos( (string) $screen->id, 'nahnu-video' );
	}

	public static function enqueue_assets() {
		if ( ! self::should_show() ) {
			return;
		}

		wp_enqueue_style(
			'nahnu-video-newsletter',
			NAHNU_VIDEO_URL . 'assets/css/newsletter.css',
			array(),
			nahnu_video_asset_version( 'assets/css/newsletter.css' )
		);

		wp_enqueue_script(
			'nahnu-video-newsletter',
			NAHNU_VIDEO_URL . 'assets/js/newsletter.js',
			array(),
			nahnu_video_asset_version( 'assets/js/newsletter.js' ),
			true
		);

		wp_localize_script(
			'nahnu-video-newsletter',
			'NahnuVideoNewsletter',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'i18n'    => array(
					'sending'  => __( 'Joining...', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'join'     => __( 'Join the newsletter', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'badEmail' => __( 'Please enter a valid email address.', 'nahnu-video-for-bunny-stream-bunny-net' ),
					'failed'   => __( 'Something went wrong. Please try again in a moment.', 'nahnu-video-for-bunny-stream-bunny-net' ),
				),
			)
		);
	}

	public static function render_notice() {
		if ( ! self::should_show() ) {
			return;
		}

		$user  = wp_get_current_user();
		$email = $user && $user->user_email ? $user->user_email : get_option( 'admin_email' );

		$dismiss_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=nahnu_video_newsletter_dismiss' ),
			self::NONCE_ACTION
		);

		$privacy_link = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( self::PRIVACY_URL ),
			esc_html__( 'Privacy Policy', 'nahnu-video-for-bunny-stream-bunny-net' )
		);

		ob_start();
		?>
		<div class="notice nahnu-video-newsletter" id="nahnu-video-newsletter" role="region" aria-label="<?php echo esc_attr__( 'Nahnu Plugins newsletter', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>">
			<a class="nahnu-video-newsletter__close" href="<?php echo esc_url( $dismiss_url ); ?>" data-nahnu-dismiss>
				<span class="screen-reader-text"><?php echo esc_html__( 'No thanks, do not show this again', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></span>
			</a>
			<div class="nahnu-video-newsletter__body">
				<p class="nahnu-video-newsletter__title"><?php echo esc_html__( 'Thanks for using Nahnu Video! Want to hear what we make next?', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
				<p class="nahnu-video-newsletter__text"><?php echo esc_html__( 'Join the Nahnu Plugins newsletter for plugin updates, new free plugins and WordPress tips. No spam, and you can unsubscribe at any time.', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></p>
				<form class="nahnu-video-newsletter__form" data-nahnu-newsletter-form novalidate>
					<label class="screen-reader-text" for="nahnu-video-newsletter-email"><?php echo esc_html__( 'Email address', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></label>
					<input type="email" id="nahnu-video-newsletter-email" name="email" value="<?php echo esc_attr( $email ); ?>" placeholder="<?php echo esc_attr__( 'you@example.com', 'nahnu-video-for-bunny-stream-bunny-net' ); ?>" autocomplete="email" required />
					<button type="submit" class="button button-primary"><?php echo esc_html__( 'Join the newsletter', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></button>
					<a class="button-link nahnu-video-newsletter__no" href="<?php echo esc_url( $dismiss_url ); ?>" data-nahnu-dismiss><?php echo esc_html__( 'No thanks', 'nahnu-video-for-bunny-stream-bunny-net' ); ?></a>
				</form>
				<p class="nahnu-video-newsletter__fine">
					<?php
					printf(
						/* translators: %s: link to the Nahnu Plugins Privacy Policy. */
						esc_html__( 'Your email address is sent to Nahnu Plugins through OttoKit only when you press Join. We will email you once to confirm. See our %s.', 'nahnu-video-for-bunny-stream-bunny-net' ),
						wp_kses( $privacy_link, array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) )
					);
					?>
				</p>
				<p class="nahnu-video-newsletter__message" data-nahnu-message aria-live="polite"></p>
			</div>
		</div>
		<?php
		$html = ob_get_clean();

		echo wp_kses( $html, self::allowed_html() );
	}

	/**
	 * Tags and attributes the invitation uses, for wp_kses at output.
	 *
	 * @return array
	 */
	private static function allowed_html() {
		$common = array(
			'class'      => array(),
			'id'         => array(),
			'aria-label' => array(),
			'aria-live'  => array(),
			'role'       => array(),
		);
		return array(
			'div'    => $common,
			'p'      => array_merge( $common, array( 'data-nahnu-message' => array() ) ),
			'span'   => $common,
			'label'  => array_merge( $common, array( 'for' => array() ) ),
			'form'   => array_merge( $common, array( 'data-nahnu-newsletter-form' => array(), 'novalidate' => array() ) ),
			'input'  => array_merge(
				$common,
				array(
					'type'         => array(),
					'name'         => array(),
					'value'        => array(),
					'placeholder'  => array(),
					'autocomplete' => array(),
					'required'     => array(),
				)
			),
			'button' => array_merge( $common, array( 'type' => array() ) ),
			'a'      => array_merge(
				$common,
				array(
					'href'              => array(),
					'target'            => array(),
					'rel'               => array(),
					'data-nahnu-dismiss' => array(),
				)
			),
		);
	}

	/**
	 * The exact data sent to the webhook. Nothing else is sent.
	 *
	 * @param string $email Email address the admin typed.
	 * @return array
	 */
	public static function build_payload( $email ) {
		return array(
			'email'          => $email,
			'plugin'         => 'nahnu-video-for-bunny-stream-bunny-net',
			'plugin_name'    => 'Nahnu Video For Bunny Stream (Bunny.net)',
			'plugin_version' => NAHNU_VIDEO_VERSION,
			'locale'         => get_user_locale(),
			'source'         => 'plugin-prompt',
			'consent'        => 'yes',
			'consent_text'   => 'Join the Nahnu Plugins newsletter for plugin updates, new free plugins and WordPress tips.',
			'signed_up_at'   => gmdate( 'c' ),
		);
	}

	/**
	 * Sends a sign-up to the webhook.
	 *
	 * @param string $email
	 * @return true|WP_Error
	 */
	public static function send( $email ) {
		$response = wp_remote_post(
			self::WEBHOOK_URL,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( self::build_payload( $email ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'nahnu_video_newsletter_http', sprintf( 'HTTP %d', $code ) );
		}
		return true;
	}

	public static function ajax_join() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 400 );
		}

		$result = self::send( $email );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => __( 'We could not reach the newsletter service. Please try again in a moment.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 502 );
		}

		update_option( self::OPTION, 'subscribed', false );

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: email address. */
					__( 'Thanks! Check %s for an email to confirm your subscription.', 'nahnu-video-for-bunny-stream-bunny-net' ),
					$email
				),
			)
		);
	}

	public static function ajax_dismiss() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		update_option( self::OPTION, 'dismissed', false );
		wp_send_json_success();
	}

	/**
	 * No-JavaScript fallback for "No thanks" and the X.
	 */
	public static function post_dismiss() {
		check_admin_referer( self::NONCE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ), '', array( 'response' => 403 ) );
		}
		update_option( self::OPTION, 'dismissed', false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
