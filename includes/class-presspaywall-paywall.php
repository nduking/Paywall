<?php
/**
 * The Metered Paywall Engine.
 * Handles tracking, limits, content filters, and reader segmentation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_Paywall {

	/**
	 * Initialize the Paywall hooks.
	 */
	public function init() {
		// Intercept post content
		add_filter( 'the_content', array( $this, 'filter_content' ), 99 );
		
		// Track views when singular post is loaded
		add_action( 'template_redirect', array( $this, 'track_post_view' ) );

		// Never let a page cache store the full article served to a crawler in high-traffic mode
		add_action( 'template_redirect', array( $this, 'prevent_caching_bot_response' ), 1 );
		add_action( 'template_redirect', array( $this, 'prevent_caching_metered_page' ), 1 );

		// Inject dynamic styling values for theme customizations
		add_action( 'wp_head', array( $this, 'inject_paywall_custom_styles' ) );

		// Render the promotional/announcement popup in footer
		add_action( 'wp_footer', array( $this, 'render_promo_modal' ) );

		// Track promotional modal impressions and clicks
		add_action( 'wp_ajax_presspaywall_track_promo', array( $this, 'track_promo' ) );
		add_action( 'wp_ajax_nopriv_presspaywall_track_promo', array( $this, 'track_promo' ) );

		// Track incoming discount links
		add_action( 'init', array( $this, 'track_discount_links' ) );

		// Process guest registration from paywall modal
		add_action( 'init', array( $this, 'process_guest_register' ) );

		// Process profile completion from paywall modal
		add_action( 'init', array( $this, 'process_profile_update' ) );

		// Email confirmation for new reader accounts (link handler and "resend" button)
		add_action( 'init', array( $this, 'handle_email_confirmation' ) );
		add_action( 'init', array( $this, 'process_resend_confirmation' ) );

		// Set cookie for active subscribers to support zero-server-load cache bypass
		add_action( 'init', array( $this, 'manage_subscriber_cookie' ) );

		// Render the articles remaining slide-in notification box in footer
		add_action( 'wp_footer', array( $this, 'render_slidein_notification_markup' ) );

		// Setup Google Ads blocking for active premium subscribers on the front-end
		add_action( 'template_redirect', array( $this, 'setup_ad_blocking' ), 5 );

		// AJAX endpoint for High-Traffic Cache-Safe access checks
		add_action( 'wp_ajax_presspaywall_check_high_traffic_access', array( $this, 'ajax_check_high_traffic_access' ) );
		add_action( 'wp_ajax_nopriv_presspaywall_check_high_traffic_access', array( $this, 'ajax_check_high_traffic_access' ) );
	}

	/**
	 * When true, filter_content() passes content through untouched.
	 * Set only while the high-traffic AJAX endpoint renders content for a reader it has already authorised.
	 *
	 * @var bool
	 */
	private $bypass_content_filter = false;

	/**
	 * Known crawlers: user-agent token => hostname suffixes their reverse DNS must resolve to.
	 */
	private static $verified_bots = array(
		'googlebot'   => array( '.googlebot.com', '.google.com', '.googleusercontent.com' ),
		'bingbot'     => array( '.search.msn.com' ),
		'slurp'       => array( '.crawl.yahoo.net' ),
		'baiduspider' => array( '.crawl.baidu.com', '.crawl.baidu.jp' ),
		'yandexbot'   => array( '.yandex.ru', '.yandex.net', '.yandex.com' ),
	);

	/**
	 * Check if the current request is from a genuine search engine crawler.
	 *
	 * The User-Agent header alone is trivially spoofed, so a matching UA must also pass
	 * forward-confirmed reverse DNS (IP -> hostname on the crawler's domain -> same IP).
	 * Results are cached per IP for a day to keep DNS lookups off the hot path.
	 */
	public function is_search_bot() {
		if ( empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return false;
		}

		$ua       = strtolower( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) );
		$suffixes = null;
		foreach ( self::$verified_bots as $token => $allowed_suffixes ) {
			if ( strpos( $ua, $token ) !== false ) {
				$suffixes = $allowed_suffixes;
				break;
			}
		}
		if ( null === $suffixes ) {
			return false;
		}

		$ip = self::client_ip(); // Real visitor IP, including behind Cloudflare.
		if ( ! $ip ) {
			return false;
		}

		$cache_key = 'ap_bot_' . md5( $ip );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}

		$verified = $this->verify_crawler_ip( $ip, $suffixes );
		set_transient( $cache_key, $verified ? 'yes' : 'no', DAY_IN_SECONDS );

		return $verified;
	}

	/**
	 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips/, checked 2026-12-03).
	 * Override with the presspaywall_cloudflare_ranges filter if Cloudflare adds ranges.
	 */
	const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
		'108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
		'162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
		'2a06:98c0::/29', '2c0f:f248::/32',
	);

	/**
	 * Visitor IP used for search-bot verification, metering and rate limits.
	 *
	 * Behind Cloudflare, REMOTE_ADDR is a Cloudflare server, so the visitor's IP is taken from the
	 * CF-Connecting-IP header, but only when the connection really comes from Cloudflare; anyone else
	 * could send that header to pose as a different visitor. Sites using a Cloudflare Tunnel
	 * (cloudflared on the same server/network) receive connections from a local address instead:
	 * define( 'PRESSPAYWALL_TRUST_CLOUDFLARE_TUNNEL', true ); in wp-config.php to trust the header
	 * from loopback/private addresses. Other proxies: use the presspaywall_client_ip filter.
	 */
	public static function client_ip() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		$ip     = $remote;

		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::is_trusted_cloudflare_hop( $remote ) ) {
			$cf_ip = trim( (string) $_SERVER['HTTP_CF_CONNECTING_IP'] );
			if ( filter_var( $cf_ip, FILTER_VALIDATE_IP ) ) {
				$ip = $cf_ip;
			}
		}

		$ip = apply_filters( 'presspaywall_client_ip', $ip, $remote );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? (string) $ip : '';
	}

	/**
	 * Whether this request really reached the site through Cloudflare (so Cloudflare's own
	 * headers, such as CF-Connecting-IP and CF-IPCountry, can be trusted).
	 */
	public static function request_is_from_cloudflare() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		return self::is_trusted_cloudflare_hop( $remote );
	}

	/**
	 * Whether a connection from $remote may vouch for the visitor via Cloudflare headers.
	 */
	private static function is_trusted_cloudflare_hop( $remote ) {
		if ( ! filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		// Cloudflare Tunnel: cloudflared connects from this machine or the private network.
		if ( defined( 'PRESSPAYWALL_TRUST_CLOUDFLARE_TUNNEL' ) && PRESSPAYWALL_TRUST_CLOUDFLARE_TUNNEL
			&& ! filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return true;
		}
		foreach ( (array) apply_filters( 'presspaywall_cloudflare_ranges', self::CLOUDFLARE_RANGES ) as $cidr ) {
			if ( self::ip_in_cidr( $remote, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * IPv4/IPv6 CIDR match.
	 */
	private static function ip_in_cidr( $ip, $cidr ) {
		$parts   = explode( '/', (string) $cidr, 2 );
		$ip_bin  = @inet_pton( $ip );
		$net_bin = @inet_pton( $parts[0] );
		if ( false === $ip_bin || false === $net_bin || strlen( $ip_bin ) !== strlen( $net_bin ) ) {
			return false;
		}
		$bits      = isset( $parts[1] ) ? (int) $parts[1] : strlen( $ip_bin ) * 8;
		$full      = intdiv( $bits, 8 );
		$remainder = $bits % 8;
		if ( substr( $ip_bin, 0, $full ) !== substr( $net_bin, 0, $full ) ) {
			return false;
		}
		if ( 0 === $remainder ) {
			return true;
		}
		$mask = chr( ( 0xFF << ( 8 - $remainder ) ) & 0xFF );
		return ( $ip_bin[ $full ] & $mask ) === ( $net_bin[ $full ] & $mask );
	}

	/**
	 * Forward-confirmed reverse DNS check for a crawler IP.
	 */
	private function verify_crawler_ip( $ip, $suffixes ) {
		$host = gethostbyaddr( $ip );
		if ( ! $host || $host === $ip ) {
			return false;
		}
		$host = strtolower( rtrim( $host, '.' ) );

		$suffix_ok = false;
		foreach ( $suffixes as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				$suffix_ok = true;
				break;
			}
		}
		if ( ! $suffix_ok ) {
			return false;
		}

		// Forward-confirm: the hostname must resolve back to the same IP.
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$records = dns_get_record( $host, DNS_AAAA );
			if ( is_array( $records ) ) {
				foreach ( $records as $record ) {
					if ( isset( $record['ipv6'] ) && inet_pton( $record['ipv6'] ) === inet_pton( $ip ) ) {
						return true;
					}
				}
			}
			return false;
		}

		$forward = gethostbynamel( $host );
		return is_array( $forward ) && in_array( $ip, $forward, true );
	}

	/**
	 * Whether the current visitor may see the full post without consuming a metered view:
	 * paywall off, privileged/editing user, verified crawler, unlicensed site, free post, or active subscriber.
	 */
	public function can_access_without_meter( $post_id ) {
		$settings       = get_option( 'presspaywall_settings', array() );
		$global_enabled = isset( $settings['global_paywall_enabled'] ) ? (int) $settings['global_paywall_enabled'] : 1;
		if ( ! $global_enabled ) {
			return true;
		}

		if ( current_user_can( 'manage_options' ) || current_user_can( 'edit_post', $post_id ) ) {
			return true;
		}

		// Note: an invalid/expired SaaS licence deliberately does NOT open content to readers. Failing open let
		// anyone who could disrupt licence validation (or deactivate the key) unlock every article.

		$paywall_scope = isset( $settings['paywall_scope'] ) ? $settings['paywall_scope'] : 'restricted_only';
		if ( $paywall_scope !== 'global_lock' && ! $this->is_post_restricted( $post_id ) ) {
			return true;
		}

		if ( $this->is_active_subscriber() ) {
			return true;
		}

		return $this->is_search_bot();
	}

	/**
	 * Plain-text teaser used wherever the full post must not be exposed (REST API, feeds, archives).
	 */
	private function build_locked_teaser( $content, $post_id ) {
		$teaser = wp_trim_words( wp_strip_all_tags( strip_shortcodes( $content ) ), 55, '&hellip;' );
		$link   = sprintf(
			'<p class="presspaywall-continue"><a href="%s">%s</a></p>',
			esc_url( get_permalink( $post_id ) ),
			esc_html__( 'Continue reading', 'presspaywall' )
		);
		return wpautop( $teaser ) . $link;
	}

	/**
	 * Keep page caches from storing the full article served to a verified crawler in high-traffic mode,
	 * which would otherwise be replayed to every visitor.
	 */
	public function prevent_caching_bot_response() {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		$settings = get_option( 'presspaywall_settings', array() );
		if ( empty( $settings['high_traffic_mode'] ) ) {
			return;
		}
		if ( $this->is_search_bot() ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
		}
	}

	/**
	 * Standard (non-high-traffic) mode renders a different article per visitor (meter, subscription),
	 * so a page cache must never store it, or one reader's unlocked page is replayed to everyone.
	 */
	public function prevent_caching_metered_page() {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		$settings = get_option( 'presspaywall_settings', array() );
		if ( isset( $settings['global_paywall_enabled'] ) && ! (int) $settings['global_paywall_enabled'] ) {
			return;
		}
		if ( ! empty( $settings['high_traffic_mode'] ) ) {
			return; // Cache-safe by design: the page holds only the teaser
		}

		$paywall_scope = isset( $settings['paywall_scope'] ) ? $settings['paywall_scope'] : 'restricted_only';
		if ( $paywall_scope !== 'global_lock' && ! $this->is_post_restricted( get_queried_object_id() ) ) {
			return; // Free post: same for everyone, safe to cache
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
	}

	/**
	 * Where to send the reader after a paywall form (register, profile, resend confirmation).
	 * The forms post back to the article itself, and wp_get_referer() returns false when the referer
	 * is the current URL, which used to drop readers on the home page. Use the raw referer instead,
	 * kept to this site.
	 */
	private static function form_return_url() {
		$raw = wp_get_raw_referer();
		return $raw ? wp_validate_redirect( $raw, home_url( '/' ) ) : home_url( '/' );
	}

	/**
	 * Client IP for throttling.
	 */
	private static function throttle_ip() {
		$ip = self::client_ip();
		return $ip ? $ip : 'unknown';
	}

	/**
	 * Whether this IP has used up its allowance for $action.
	 */
	public static function throttle_exceeded( $action, $limit ) {
		$limit = (int) apply_filters( 'presspaywall_throttle_limit', $limit, $action );
		if ( $limit <= 0 ) {
			return false;
		}
		return (int) get_transient( 'ap_thr_' . $action . '_' . md5( self::throttle_ip() ) ) >= $limit;
	}

	/**
	 * Count one use of $action for this IP within a rolling $window (seconds).
	 */
	public static function throttle_hit( $action, $window ) {
		$key = 'ap_thr_' . $action . '_' . md5( self::throttle_ip() );
		set_transient( $key, (int) get_transient( $key ) + 1, $window );
	}

	/**
	 * Filter the post content to display the paywall if the user has reached their limit.
	 */
	public function filter_content( $content ) {
		if ( $this->bypass_content_filter ) {
			return $content;
		}

		$post = get_post();
		if ( ! $post || 'post' !== $post->post_type ) {
			return $content;
		}

		// wp-admin screens (not AJAX) are for editors; leave them alone.
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $content;
		}

		$post_id = (int) $post->ID;

		// Anything other than the post's own single page (REST API, feeds, archives, widgets, AJAX)
		// gets no metered allowance: full content only for readers entitled to it outright.
		$is_main_single = is_singular( 'post' ) && (int) get_queried_object_id() === $post_id && ! is_feed();
		if ( ! $is_main_single ) {
			if ( $this->can_access_without_meter( $post_id ) ) {
				return $content;
			}
			return $this->build_locked_teaser( $content, $post_id );
		}

		$settings       = get_option( 'presspaywall_settings', array() );
		$global_enabled = isset( $settings['global_paywall_enabled'] ) ? (int) $settings['global_paywall_enabled'] : 1;
		if ( ! $global_enabled ) {
			return $content;
		}

		// Bypass paywall for administrators
		if ( current_user_can( 'manage_options' ) ) {
			return $content;
		}

		// Bypass paywall for verified search bots to maintain SEO indexing
		if ( $this->is_search_bot() ) {
			return $content;
		}

		// If High-Traffic mode is enabled:
		$high_traffic = isset( $settings['high_traffic_mode'] ) ? (int) $settings['high_traffic_mode'] : 0;
		if ( $high_traffic ) {
			if ( $this->can_access_without_meter( $post_id ) ) {
				return $content; // Free post or entitled reader
			}

			// Truncate preview elegantly
			$word_limit = 120;
			$words      = preg_split( '/(?<=\s)/', $content, $word_limit + 1 );
			if ( count( $words ) > $word_limit ) {
				array_pop( $words );
				$truncated_content = force_balance_tags( implode( '', $words ) ) . '...';
			} else {
				$truncated_content = $content;
			}

			// The full article is NOT embedded in the page. The client asks the server for it
			// (presspaywall_check_high_traffic_access), which meters the view and returns the
			// content only when the reader is allowed to see it.
			ob_start();
			?>
			<div class="presspaywall-high-traffic-container" data-post-id="<?php echo esc_attr( $post_id ); ?>">
				<div class="presspaywall-truncated-wrapper"><?php echo $truncated_content; ?></div>
				<div class="presspaywall-lock-placeholder"></div>
			</div>
			<?php
			return ob_get_clean();
		}

		// Standard (Server-side) Mode (when high traffic is disabled)
		// If user is allowed to view (hasn't exceeded limit or is B2B member / active subscriber)
		if ( $this->can_view_post( $post_id ) ) {
			return $content;
		}

		// Increment blocked counter for stats
		$this->increment_blocked_stat();

		// Truncate content elegantly
		$word_limit = 120;
		$words      = preg_split( '/(?<=\s)/', $content, $word_limit + 1 );
		
		if ( count( $words ) > $word_limit ) {
			array_pop( $words );
			$truncated_content = implode( '', $words ) . '...';
		} else {
			$truncated_content = $content;
		}

		// Add beautiful lock box
		$paywall_box = $this->render_paywall_lock();

		return '<div class="presspaywall-truncated-wrapper">' . $truncated_content . '</div>' . $paywall_box;
	}

	/**
	 * Track post views dynamically.
	 */
	public function track_post_view() {
		if ( ! is_singular( 'post' ) ) {
			return;
		}

		// Bypass counting for admins
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}

		// If B2B subscriber or active subscriber, no metering needed, bypass
		if ( $this->is_active_subscriber() ) {
			return;
		}

		$post_id = get_the_ID();

		$settings      = get_option( 'presspaywall_settings', array() );
		$paywall_scope = isset( $settings['paywall_scope'] ) ? $settings['paywall_scope'] : 'restricted_only';
		
		// If scope is restricted_only, check if this post is actually restricted before tracking
		if ( $paywall_scope === 'restricted_only' ) {
			if ( ! $this->is_post_restricted( $post_id ) ) {
				// Post is free, and we are in restricted_only mode - do NOT count/meter this view
				return;
			}
		}

		// If High-Traffic mode is enabled, the client-side JS will handle tracking/view increments via AJAX.
		// So we do NOT track view on template_redirect to avoid double-counting!
		$high_traffic = isset( $settings['high_traffic_mode'] ) ? (int) $settings['high_traffic_mode'] : 0;
		if ( $high_traffic ) {
			return;
		}

		// Only reads the reader is allowed to see count against the meter. Recording blocked attempts used to
		// burn the allowance and stop readers re-opening articles they had already unlocked.
		if ( $this->can_view_post( $post_id ) ) {
			$this->record_post_view( $post_id );
			return;
		}

		// A blocked page load is still a page view for the dashboard (the paywall counts it as "blocked" too),
		// otherwise the blocked/views ratio can exceed 100%. It does not touch the reader's meter.
		$this->increment_view_stat( is_user_logged_in() );

		// Free allowance used up and nothing left to unlock (no registration/profile step): go to plans.
		if ( is_user_logged_in() && 'subscribe' === $this->get_lock_stage( $post_id ) ) {
			$profile_page_id = $this->find_page_with_shortcode( 'presspaywall_profile' );
			$redirect = $profile_page_id ? get_permalink( $profile_page_id ) : home_url( '/profile' );
			$redirect = add_query_arg( array( 'registered_from_paywall' => '1', 'ap_src' => $post_id ), $redirect ); // ap_src: return here after paying.
			$redirect .= '#subscribe';
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * User meta flag on accounts created through the plugin until the reader clicks the emailed link.
	 * Holds array( hash, expires, sent ).
	 */
	const UNCONFIRMED_META = '_presspaywall_email_unconfirmed';

	/**
	 * Whether this account still has to confirm its email address.
	 */
	public static function is_email_unconfirmed( $user_id ) {
		return $user_id && ! empty( get_user_meta( $user_id, self::UNCONFIRMED_META, true ) );
	}

	/**
	 * Mark a new account as unconfirmed and email it a confirmation link.
	 */
	public static function start_email_confirmation( $user_id, $force_send = false ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$token = wp_generate_password( 32, false );
		update_user_meta( $user_id, self::UNCONFIRMED_META, array(
			'hash'    => hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ),
			'expires' => time() + 7 * DAY_IN_SECONDS,
			'sent'    => time(),
		) );

		// A corporate domain-join link was just sent to this address; clicking it confirms the email too.
		if ( ! $force_send && get_user_meta( $user_id, '_presspaywall_b2b_join_request', true ) ) {
			return;
		}

		$url   = add_query_arg( array( 'ap_confirm_email' => $user_id, 'ap_token' => $token ), home_url( '/' ) );
		$body  = '<p>' . esc_html__( 'Thanks for creating your free reader account.', 'presspaywall' ) . '</p>';
		$body .= '<p>' . esc_html__( 'Confirm your email address to unlock your free articles:', 'presspaywall' ) . '</p>';
		$body .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Confirm my email', 'presspaywall' ) . '</a></p>';
		$body .= '<p style="color:#64748b;font-size:13px;">' . esc_html__( 'This link expires in 7 days. If you did not sign up, you can ignore this email.', 'presspaywall' ) . '</p>';

		$emails = new PressPaywall_Emails();
		$emails->send_html_email( $user->user_email, __( 'Confirm your email address', 'presspaywall' ), __( 'Confirm your email', 'presspaywall' ), $body );
	}

	/**
	 * Handle the link from start_email_confirmation().
	 */
	public function handle_email_confirmation() {
		if ( empty( $_GET['ap_confirm_email'] ) || empty( $_GET['ap_token'] ) ) {
			return;
		}

		$user_id = absint( $_GET['ap_confirm_email'] );
		$token   = sanitize_text_field( wp_unslash( $_GET['ap_token'] ) );
		$pending = get_user_meta( $user_id, self::UNCONFIRMED_META, true );
		$target  = remove_query_arg( array( 'ap_confirm_email', 'ap_token', 'ap_error', 'ap_msg' ) );

		if ( empty( $pending ) ) {
			wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Your email address is already confirmed.' ), $target ) );
			exit;
		}

		$valid = is_array( $pending ) && ! empty( $pending['hash'] )
			&& hash_equals( $pending['hash'], hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ) )
			&& (int) $pending['expires'] > time();

		if ( ! $valid ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'This confirmation link is invalid or has expired. Sign in to request a new one.' ), $target ) );
			exit;
		}

		delete_user_meta( $user_id, self::UNCONFIRMED_META );
		wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Thanks, your email is confirmed. Your free articles are unlocked.' ), $target ) );
		exit;
	}

	/**
	 * "Resend confirmation email" button in the paywall box (at most once every 5 minutes).
	 */
	public function process_resend_confirmation() {
		if ( empty( $_POST['ap_action'] ) || 'resend_email_confirmation' !== $_POST['ap_action'] || ! is_user_logged_in() ) {
			return;
		}

		$redirect = self::form_return_url();
		$redirect = remove_query_arg( array( 'ap_error', 'ap_msg' ), $redirect );

		if ( ! isset( $_POST['ap_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ap_nonce'] ) ), 'ap_resend_confirmation' ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Your session expired. Please try again.' ), $redirect ) );
			exit;
		}

		$user_id = get_current_user_id();
		$pending = get_user_meta( $user_id, self::UNCONFIRMED_META, true );
		if ( is_array( $pending ) && isset( $pending['sent'] ) && time() - (int) $pending['sent'] < 5 * MINUTE_IN_SECONDS ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'We just sent you a link. Please check your inbox and spam folder, or try again in a few minutes.' ), $redirect ) );
			exit;
		}

		if ( ! empty( $pending ) ) {
			self::start_email_confirmation( $user_id, true );
		}

		wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'We sent a new confirmation link to your email address.' ), $redirect ) );
		exit;
	}

	/**
	 * Server-side backstop for the guest cookie meter: how many distinct paywalled articles have
	 * guests (and unconfirmed accounts) on this IP opened this cycle, not counting $post_id?
	 * True once that reaches the cap (setting: guest_ip_view_cap, default 10, 0 = off).
	 */
	private function guest_ip_over_cap( $post_id ) {
		$settings = get_option( 'presspaywall_settings', array() );
		$cap      = isset( $settings['guest_ip_view_cap'] ) ? (int) $settings['guest_ip_view_cap'] : 10;
		$ip       = self::client_ip();
		if ( $cap <= 0 || '' === $ip ) {
			return false;
		}

		$period  = isset( $settings['reset_period'] ) ? $settings['reset_period'] : 'monthly';
		$seconds = ( 'daily' === $period ) ? DAY_IN_SECONDS : ( ( 'weekly' === $period ) ? WEEK_IN_SECONDS : 30 * DAY_IN_SECONDS );

		global $wpdb;
		$this->ensure_views_table();
		$table = $wpdb->prefix . 'presspaywall_article_reads';
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT post_id) FROM $table
			 WHERE user_ip = %s AND viewed_at >= %s AND post_id != %d
			   AND ( user_id = 0 OR user_id IN ( SELECT user_id FROM $wpdb->usermeta WHERE meta_key = %s ) )",
			$ip,
			wp_date( 'Y-m-d H:i:s', time() - $seconds ), // viewed_at is stored in site time.
			$post_id,
			self::UNCONFIRMED_META
		) );

		return $count >= $cap;
	}

	/**
	 * Free-article allowances for the current reset period.
	 * Guests get one article before being asked to register; registered readers get the
	 * "Free Article Limit" setting in total (default 3).
	 *
	 * @return array { guest: int, member: int }
	 */
	public function get_free_limits() {
		$settings = get_option( 'presspaywall_settings', array() );
		$member   = isset( $settings['free_limit'] ) ? max( 1, (int) $settings['free_limit'] ) : 3;
		return array(
			'guest'  => (int) apply_filters( 'presspaywall_guest_free_limit', min( 1, $member ) ),
			'member' => $member,
		);
	}

	/**
	 * From this article number onward, registered readers must complete their profile to keep reading free.
	 */
	const PROFILE_REQUIRED_FROM = 3;

	/**
	 * The current visitor's metered views in this reset period: array( post_id => timestamp ).
	 */
	public function get_meter_views() {
		if ( is_user_logged_in() ) {
			$views = get_user_meta( get_current_user_id(), '_presspaywall_views', true );
			return $this->clean_expired_views( is_array( $views ) ? $views : array() );
		}

		$cookie_val = isset( $_COOKIE['presspaywall_g_views'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['presspaywall_g_views'] ) ) : '';
		$views      = array();
		if ( ! empty( $cookie_val ) ) {
			foreach ( explode( '|', $cookie_val ) as $part ) {
				$sub = explode( ':', $part );
				if ( count( $sub ) === 2 ) {
					$views[ (int) $sub[0] ] = (int) $sub[1];
				}
			}
		}
		return $this->clean_expired_views( $views );
	}

	/**
	 * Whether the logged-in reader has filled in the details required at the profile stage.
	 */
	private function is_profile_complete() {
		$user_id = get_current_user_id();
		$user    = wp_get_current_user();
		return ! empty( $user->last_name )
			&& '' !== (string) get_user_meta( $user_id, '_presspaywall_phone', true )
			&& '' !== (string) get_user_meta( $user_id, '_presspaywall_company', true );
	}

	/**
	 * Metered decision for a post, independent of whether this view has been recorded yet
	 * (standard mode records before rendering, high-traffic mode after; both must agree).
	 *
	 * @return string 'allow' | 'register' | 'profile' | 'subscribe'
	 */
	public function get_lock_stage( $post_id ) {
		$views = $this->get_meter_views();

		// Re-reading an article already unlocked in this period is always allowed.
		if ( isset( $views[ (int) $post_id ] ) ) {
			return 'allow';
		}

		$limits = $this->get_free_limits();
		$nth    = count( $views ) + 1; // which free article this would be

		// Guests: the cookie meter can be cleared, so the server also caps guest reads per IP.
		if ( ! is_user_logged_in() ) {
			return ( $nth <= $limits['guest'] && ! $this->guest_ip_over_cap( $post_id ) ) ? 'allow' : 'register';
		}

		// New accounts that haven't confirmed their email: one article past the guest allowance
		// (the one they registered on), then they must click the emailed link.
		if ( self::is_email_unconfirmed( get_current_user_id() ) ) {
			return ( $nth <= $limits['guest'] + 1 && ! $this->guest_ip_over_cap( $post_id ) ) ? 'allow' : 'confirm';
		}

		if ( $nth > $limits['member'] ) {
			return 'subscribe';
		}
		if ( $nth >= self::PROFILE_REQUIRED_FROM && ! $this->is_profile_complete() ) {
			return 'profile';
		}
		return 'allow';
	}

	/**
	 * Free articles left after the views recorded so far.
	 */
	public function get_remaining_free_articles() {
		$limits = $this->get_free_limits();
		$limit  = is_user_logged_in() ? $limits['member'] : $limits['guest'];
		if ( is_user_logged_in() && self::is_email_unconfirmed( get_current_user_id() ) ) {
			$limit = $limits['guest'] + 1;
		}
		return max( 0, $limit - count( $this->get_meter_views() ) );
	}

	/**
	 * Slide-in reminder text for the number of free articles left (HTML, safe to inject).
	 */
	public function build_remaining_message( $remaining, $is_logged ) {
		$settings = get_option( 'presspaywall_settings', array() );
		$periods  = array( 'daily' => 'today', 'weekly' => 'this week', 'monthly' => 'this month' );
		$reset    = isset( $settings['reset_period'] ) ? $settings['reset_period'] : 'monthly';
		$period   = isset( $periods[ $reset ] ) ? $periods[ $reset ] : 'this month';

		if ( $remaining <= 0 ) {
			return $is_logged
				? 'This is your last free article ' . $period . '. Subscribe for unlimited access.'
				: 'This is your free guest article. Sign up free to keep reading.';
		}
		if ( 1 === $remaining ) {
			return 'You have <strong>1 free article</strong> left ' . $period . '.';
		}
		return 'You have <strong>' . (int) $remaining . ' free articles</strong> left ' . $period . '.';
	}

	/**
	 * Record a post view (metering tracking logic) for a specific post.
	 */
	public function record_post_view( $post_id ) {
		// Bypass counting for admins
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}

		// If B2B subscriber or active subscriber, no metering needed, bypass
		if ( $this->is_active_subscriber() ) {
			return;
		}

		$settings      = get_option( 'presspaywall_settings', array() );
		$paywall_scope = isset( $settings['paywall_scope'] ) ? $settings['paywall_scope'] : 'restricted_only';
		
		// If scope is restricted_only, check if this post is actually restricted before tracking
		if ( $paywall_scope === 'restricted_only' ) {
			if ( ! $this->is_post_restricted( $post_id ) ) {
				// Post is free, and we are in restricted_only mode - do NOT count/meter this view
				return;
			}
		}

		// Log the view in our custom reads table for history and user journeys
		$this->log_article_view( $post_id );

		$is_logged_in = is_user_logged_in();

		if ( $is_logged_in ) {
			$user_id = get_current_user_id();
			$views   = get_user_meta( $user_id, '_presspaywall_views', true );
			if ( ! is_array( $views ) ) {
				$views = array();
			}

			// Clean up old views outside the tracking window
			$views = $this->clean_expired_views( $views );

			// Check if this is a new view
			if ( ! isset( $views[ $post_id ] ) ) {
				$views[ $post_id ] = time();
				update_user_meta( $user_id, '_presspaywall_views', $views );
				
				// Track lifetime count for segmentation
				$total_views = (int) get_user_meta( $user_id, '_presspaywall_views_count', true );
				$total_views++;
				update_user_meta( $user_id, '_presspaywall_views_count', $total_views );

				// Run auto-segmentation
				$this->auto_segment_user( $user_id, $total_views );
			}
		} else {
			// Guest tracking via cookies
			$cookie_name = 'presspaywall_g_views';
			$cookie_val  = isset( $_COOKIE[ $cookie_name ] ) ? sanitize_text_field( $_COOKIE[ $cookie_name ] ) : '';
			$views       = array();

			if ( ! empty( $cookie_val ) ) {
				$parts = explode( '|', $cookie_val );
				foreach ( $parts as $part ) {
					$sub = explode( ':', $part );
					if ( count( $sub ) === 2 ) {
						$views[ (int) $sub[0] ] = (int) $sub[1];
					}
				}
			}

			// Clean expired views
			$views = $this->clean_expired_views( $views );

			// Check if already viewed in current cycle
			if ( ! isset( $views[ $post_id ] ) ) {
				$views[ $post_id ] = time();

				// Save back to cookie
				$cookie_parts = array();
				foreach ( $views as $pid => $ts ) {
					$cookie_parts[] = $pid . ':' . $ts;
				}
				$cookie_string = implode( '|', $cookie_parts );
				
				// Set cookie valid for 30 days
				setcookie( $cookie_name, $cookie_string, time() + 30 * DAY_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl() );
			}
		}

		// Dynamic log of pageview to aggregate general stats
		$this->increment_view_stat( $is_logged_in );
	}

	/**
	 * Check if a post is restricted by the configured paywall categories and tags.
	 *
	 * @param int $post_id Post ID.
	 * @return bool True if restricted by category/tag rules, false otherwise.
	 */
	public function is_post_restricted( $post_id ) {
		$settings     = get_option( 'presspaywall_settings', array() );
		$paywall_cats = isset( $settings['paywall_categories'] ) ? (array) $settings['paywall_categories'] : array();
		$paywall_tags = isset( $settings['paywall_tags'] ) ? (array) $settings['paywall_tags'] : array();

		// If neither categories nor tags are configured, all posts are restricted by default
		if ( empty( $paywall_cats ) && empty( $paywall_tags ) ) {
			return true;
		}

		// Check category match
		if ( ! empty( $paywall_cats ) ) {
			$post_cats = wp_get_post_categories( $post_id );
			if ( ! empty( array_intersect( $post_cats, $paywall_cats ) ) ) {
				return true;
			}
		}

		// Check tag match
		if ( ! empty( $paywall_tags ) ) {
			$post_tags = wp_get_post_tags( $post_id, array( 'fields' => 'ids' ) );
			if ( ! empty( $post_tags ) && ! is_wp_error( $post_tags ) ) {
				if ( ! empty( array_intersect( $post_tags, $paywall_tags ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Determine if the current visitor can view a specific post.
	 */
	public function can_view_post( $post_id ) {
		// An invalid SaaS licence no longer bypasses the paywall (see can_access_without_meter()).

		// Active premium subscribers bypass paywall completely
		if ( $this->is_active_subscriber() ) {
			return true;
		}

		$settings       = get_option( 'presspaywall_settings', array() );
		$global_enabled = isset( $settings['global_paywall_enabled'] ) ? (int) $settings['global_paywall_enabled'] : 1;
		if ( ! $global_enabled ) {
			return true;
		}

		// Check if specific categories or tags are paywalled
		$paywall_scope = isset( $settings['paywall_scope'] ) ? $settings['paywall_scope'] : 'restricted_only';
		if ( $paywall_scope !== 'global_lock' ) {
			if ( ! $this->is_post_restricted( $post_id ) ) {
				return true; // Post doesn't match any paywall-restricted categories or tags - free bypass access!
			}
		}

		$enable_metered = isset( $settings['enable_metered_wall'] ) ? (int) $settings['enable_metered_wall'] : 1;
		if ( ! $enable_metered ) {
			return false; // Instant subscription lock!
		}

		return 'allow' === $this->get_lock_stage( $post_id );
	}

	/**
	 * Check if the user is an active premium subscriber or B2B team member.
	 */
	public function is_active_subscriber() {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		return self::user_has_active_access( get_current_user_id() );
	}

	/**
	 * Whether a user currently has paid access.
	 *
	 * - Anyone (including a B2B admin) with their own unexpired subscription has access.
	 * - A B2B team member has access only while their parent is still a B2B admin
	 *   whose own subscription is unexpired. The role/parent flags alone grant nothing.
	 */
	public static function user_has_active_access( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return false;
		}

		$expire_date = (int) get_user_meta( $user_id, '_presspaywall_expire_date', true );
		if ( $expire_date > time() ) {
			return true;
		}

		$b2b_parent = (int) get_user_meta( $user_id, '_presspaywall_b2b_parent', true );
		if ( $b2b_parent > 0 && $b2b_parent !== $user_id ) {
			$parent_role   = get_user_meta( $b2b_parent, '_presspaywall_b2b_role', true );
			$parent_expire = (int) get_user_meta( $b2b_parent, '_presspaywall_expire_date', true );
			// The parent's current term must be a corporate one: a lapsed B2B admin who buys a personal
			// plan gets access for themselves only, not for the whole team. (Empty = legacy accounts.)
			$parent_tier   = (string) get_user_meta( $b2b_parent, '_presspaywall_plan_tier', true );
			if ( 'admin' === $parent_role && $parent_expire > time() && ( 'b2b' === $parent_tier || '' === $parent_tier ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove views outside the configured limits tracking window.
	 */
	public function clean_expired_views( $views ) {
		if ( ! is_array( $views ) ) {
			return array();
		}

		$settings     = get_option( 'presspaywall_settings', array() );
		$reset_period = isset( $settings['reset_period'] ) ? $settings['reset_period'] : 'monthly';
		
		switch ( $reset_period ) {
			case 'daily':
				$seconds = DAY_IN_SECONDS;
				break;
			case 'weekly':
				$seconds = WEEK_IN_SECONDS;
				break;
			case 'monthly':
			default:
				$seconds = 30 * DAY_IN_SECONDS;
				break;
		}

		$threshold = time() - $seconds;
		$cleaned   = array();

		foreach ( $views as $pid => $ts ) {
			if ( $ts >= $threshold ) {
				$cleaned[ $pid ] = $ts;
			}
		}

		return $cleaned;
	}

	/**
	 * Automatically segment users based on active views.
	 */
	public function auto_segment_user( $user_id, $total_views ) {
		$settings = get_option( 'presspaywall_settings', array() );
		if ( empty( $settings['enable_segments'] ) ) {
			return;
		}

		$casual_max  = isset( $settings['segment_casual'] ) ? (int) $settings['segment_casual'] : 3;
		$engaged_max = isset( $settings['segment_engaged'] ) ? (int) $settings['segment_engaged'] : 8;

		if ( $total_views <= $casual_max ) {
			$segment = 'casual';
		} elseif ( $total_views <= $engaged_max ) {
			$segment = 'engaged';
		} else {
			$segment = 'power';
		}

		update_user_meta( $user_id, '_presspaywall_segment', $segment );
	}

	/**
	 * Build the dynamic, absolutely stunning frontend paywall lock container.
	 */
	private function render_paywall_lock( $post_id = 0 ) {
		$settings = get_option( 'presspaywall_settings', array() );
		$current_post_id = $post_id ? (int) $post_id : get_the_ID();

		// Which step the reader is blocked at. 'allow' only reaches here when metering is off (instant lock).
		$stage = $this->get_lock_stage( $current_post_id );
		if ( 'allow' === $stage ) {
			$stage = is_user_logged_in() ? 'subscribe' : 'register';
		}

		$login_url = esc_url( wp_login_url() );
		$login_page_id = $this->find_page_with_shortcode( 'presspaywall_login' );
		if ( $login_page_id ) {
			$login_url = get_permalink( $login_page_id );
		}
		if ( $current_post_id ) {
			$login_url = add_query_arg( 'ap_src', $current_post_id, $login_url );
		}

		$logo_url = isset( $settings['paywall_logo_url'] ) ? esc_url( $settings['paywall_logo_url'] ) : '';

		$reopen_labels = array(
			'register'  => 'Register to continue reading',
			'confirm'   => 'Confirm your email to continue',
			'profile'   => 'Complete your profile to continue',
			'subscribe' => 'Subscribe to continue reading',
		);
		$reopen_label = isset( $reopen_labels[ $stage ] ) ? $reopen_labels[ $stage ] : $reopen_labels['subscribe'];

		// Closing the gate only hides it: the full article is never sent to a blocked reader, and nothing
		// remembers the dismissal, so the gate shows again on the next blocked article until they register.
		ob_start();
		?>
		<div class="ap-promo-modal-backdrop show presspaywall-gate" role="dialog" aria-modal="true" aria-labelledby="presspaywall-gate-title" style="background: rgba(15, 23, 42, 0.75);">
			<div class="ap-promo-modal-box" style="transform: scale(1) translateY(0); max-width: 450px;">
				<button type="button" class="ap-promo-modal-close presspaywall-gate-close" aria-label="Close" title="Close (Esc)">&times;</button>
				<div class="ap-promo-modal-content" style="padding: 30px; text-align: center;">
					
					<?php if ( ! empty( $logo_url ) ) : ?>
						<img src="<?php echo $logo_url; ?>" class="presspaywall-custom-logo" alt="Logo" style="max-height: 50px; margin-bottom: 20px; display: block; margin-left: auto; margin-right: auto; object-fit: contain;">
					<?php endif; ?>

					<?php if ( ! is_user_logged_in() ) : ?>
						<!-- Stage 2: Guest Registration Modal -->
						<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">🔑</div>
						<h3 id="presspaywall-gate-title" class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700;">Register to Continue Reading</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">You have read your first free article. Please create a free account to unlock your next article.</p>

						<?php if ( isset( $_GET['ap_error'] ) ) : ?>
							<div class="presspaywall-alert presspaywall-alert-error" style="margin-bottom: 15px; font-size: 13px; text-align: left;"><?php echo esc_html( urldecode( $_GET['ap_error'] ) ); ?></div>
						<?php endif; ?>

						<form action="" method="post" class="presspaywall-form-embedded" style="text-align: left; width: 100%;">
							<input type="hidden" name="ap_action" value="guest_register">
							<?php wp_nonce_field( 'ap_guest_register', 'ap_guest_nonce' ); ?>
							<div class="presspaywall-field-group" style="margin-bottom: 15px;">
								<label for="ap_first_name" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">First Name</label>
								<input type="text" name="ap_first_name" id="ap_first_name" required placeholder="John" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<div class="presspaywall-field-group" style="margin-bottom: 20px;">
								<label for="ap_email" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Email Address</label>
								<input type="email" name="ap_email" id="ap_email" required placeholder="john@example.com" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<button type="submit" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff;">Register & Continue Reading</button>
						</form>

						<div class="presspaywall-lock-b2b" style="margin-top: 20px; font-size: 13px; color: #64748b;">
							<span>Already registered?</span>
							<a href="<?php echo esc_url( $login_url ); ?>" style="color: #2563eb; font-weight: 600; text-decoration: none;">Sign In</a>
						</div>

					<?php elseif ( 'confirm' === $stage ) : ?>
						<!-- New account: confirm email to unlock the registered-reader allowance -->
						<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">✉️</div>
						<h3 id="presspaywall-gate-title" class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700;">Confirm Your Email to Keep Reading</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">We sent a confirmation link to <strong><?php echo esc_html( wp_get_current_user()->user_email ); ?></strong>. Click it to unlock your free articles.</p>

						<?php if ( isset( $_GET['ap_error'] ) ) : ?>
							<div class="presspaywall-alert presspaywall-alert-error" style="margin-bottom: 15px; font-size: 13px; text-align: left;"><?php echo esc_html( wp_unslash( $_GET['ap_error'] ) ); ?></div>
						<?php elseif ( isset( $_GET['ap_msg'] ) ) : ?>
							<div class="presspaywall-alert presspaywall-alert-success" style="margin-bottom: 15px; font-size: 13px; text-align: left;"><?php echo esc_html( wp_unslash( $_GET['ap_msg'] ) ); ?></div>
						<?php endif; ?>

						<form action="" method="post" style="width: 100%;">
							<input type="hidden" name="ap_action" value="resend_email_confirmation">
							<?php wp_nonce_field( 'ap_resend_confirmation', 'ap_nonce' ); ?>
							<button type="submit" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff;">Resend Confirmation Email</button>
						</form>
						<p style="margin-top: 14px; font-size: 12px; color: #64748b;">Can't find it? Check your spam or promotions folder.</p>

					<?php else : 
						$user_id   = get_current_user_id();
						$phone     = get_user_meta( $user_id, '_presspaywall_phone', true );
						$company   = get_user_meta( $user_id, '_presspaywall_company', true );
						$user      = wp_get_current_user();
						$last_name = $user ? $user->last_name : '';
						
						if ( 'profile' === $stage ) :
					?>
						<!-- Stage 3: Profile Completion Modal -->
						<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">📝</div>
						<h3 id="presspaywall-gate-title" class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700;">Complete Your Reader Profile</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">Please provide the following details to proceed and unlock your third free article.</p>

						<?php if ( isset( $_GET['ap_error'] ) ) : ?>
							<div class="presspaywall-alert presspaywall-alert-error" style="margin-bottom: 15px; font-size: 13px; text-align: left;"><?php echo esc_html( urldecode( $_GET['ap_error'] ) ); ?></div>
						<?php endif; ?>

						<form action="" method="post" class="presspaywall-form-embedded" style="text-align: left; width: 100%;">
							<input type="hidden" name="ap_action" value="update_profile_paywall">
							<?php wp_nonce_field( 'ap_paywall_profile', 'ap_profile_nonce' ); ?>
							<div class="presspaywall-field-group" style="margin-bottom: 12px;">
								<label for="ap_last_name" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Last Name</label>
								<input type="text" name="ap_last_name" id="ap_last_name" required placeholder="Doe" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<div class="presspaywall-field-group" style="margin-bottom: 12px;">
								<label for="ap_phone" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Phone Number</label>
								<input type="tel" name="ap_phone" id="ap_phone" required placeholder="+234 801 234 5678" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<div class="presspaywall-field-group" style="margin-bottom: 20px;">
								<label for="ap_company" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Company / Organization</label>
								<input type="text" name="ap_company" id="ap_company" required placeholder="Acme Corp" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<button type="submit" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff;">Update Profile & Continue</button>
						</form>
					<?php else : 
						$profile_page_id = $this->find_page_with_shortcode( 'presspaywall_profile' );
						$subscribe_url   = $profile_page_id ? get_permalink( $profile_page_id ) : home_url( '/profile' );
						$subscribe_url   = add_query_arg( 'registered_from_paywall', '1', $subscribe_url );
						$subscribe_url  .= '#subscribe';
					?>
						<!-- Stage 4: Paid Subscriptions Lock -->
						<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">⭐</div>
						<h3 id="presspaywall-gate-title" class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700;">Subscribe to Continue Reading</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">You have reached your limit of free articles. Please subscribe to a premium plan for unlimited access to all content.</p>
						<a href="<?php echo esc_url( $subscribe_url ); ?>" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff; text-decoration: none; box-sizing: border-box;">View Subscription Plans</a>
					<?php endif; ?>
					<?php endif; ?>

				</div>
			</div>
		</div>
		<div class="presspaywall-gate-reopen" hidden>
			<button type="button" class="ap-promo-modal-cta-btn presspaywall-gate-reopen-btn"><?php echo esc_html( $reopen_label ); ?></button>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Find a page ID containing a specific shortcode.
	 */
	private function find_page_with_shortcode( $shortcode ) {
		global $wpdb;
		$query = $wpdb->prepare(
			"SELECT ID FROM $wpdb->posts WHERE post_content LIKE %s AND post_status = 'publish' AND post_type = 'page' LIMIT 1",
			'%' . $shortcode . '%'
		);
		return (int) $wpdb->get_var( $query );
	}

	/**
	 * Increment dynamic stats: total pageviews and unique sessions.
	 */
	private function increment_view_stat( $is_logged_in ) {
		// Atomic increments: concurrent page views no longer overwrite each other's counts.
		$today = date( 'Y-m-d' );
		PressPaywall_Counters::increment( 'daily', $today, 'views' );
		PressPaywall_Counters::increment( 'daily', $today, $is_logged_in ? 'members' : 'guests' );
	}

	/**
	 * Increment blocked pageview stat.
	 */
	private function increment_blocked_stat() {
		PressPaywall_Counters::increment( 'daily', date( 'Y-m-d' ), 'blocked' );
	}

	/**
	 * Inject custom CSS custom variables into the document head dynamically based on setting parameters.
	 */
	public function inject_paywall_custom_styles() {
		$settings     = get_option( 'presspaywall_settings', array() );
		$accent_color = isset( $settings['paywall_accent_color'] ) ? sanitize_hex_color( $settings['paywall_accent_color'] ) : '#2563eb';
		$text_color   = isset( $settings['paywall_btn_text_color'] ) ? sanitize_hex_color( $settings['paywall_btn_text_color'] ) : '#ffffff';
		$bg_color     = isset( $settings['paywall_bg_color'] ) ? sanitize_hex_color( $settings['paywall_bg_color'] ) : '#0f172a';
		$opacity      = isset( $settings['paywall_opacity'] ) ? (float) $settings['paywall_opacity'] : 0.95;

		// Convert Hex bg to RGB for RGBA transparency
		$hex = str_replace( '#', '', $bg_color );
		if ( strlen( $hex ) == 3 ) {
			$r = hexdec( substr( $hex, 0, 1 ) . substr( $hex, 0, 1 ) );
			$g = hexdec( substr( $hex, 1, 1 ) . substr( $hex, 1, 1 ) );
			$b = hexdec( substr( $hex, 2, 2 ) . substr( $hex, 2, 2 ) );
		} else {
			$r = hexdec( substr( $hex, 0, 2 ) );
			$g = hexdec( substr( $hex, 2, 2 ) );
			$b = hexdec( substr( $hex, 4, 2 ) );
		}
		$bg_rgb = $r . ',' . $g . ',' . $b;
		?>
		<style id="presspaywall-custom-styles">
			:root {
				--ap-accent-color: <?php echo esc_attr( $accent_color ); ?>;
				--ap-btn-text-color: <?php echo esc_attr( $text_color ); ?>;
				--ap-bg-rgb: <?php echo esc_attr( $bg_rgb ); ?>;
				--ap-opacity: <?php echo esc_attr( $opacity ); ?>;
			}
		</style>
		<?php
		if ( $this->is_active_subscriber() ) :
		?>
		<style id="presspaywall-adblock-styles">
			.adsbygoogle, ins.adsbygoogle, div.google-ads, [class*="google-ad"], [id*="google-ad"] {
				display: none !important;
				visibility: hidden !important;
				opacity: 0 !important;
				height: 0 !important;
				width: 0 !important;
				pointer-events: none !important;
			}
		</style>
		<script id="presspaywall-adblock-js">
			// Mock window.adsbygoogle early
			window.adsbygoogle = window.adsbygoogle || [];
			window.adsbygoogle.push = function() {
				console.log('[PressPaywall] Google Ad push intercepted (Premium subscriber active).');
			};
		</script>
		<?php
		endif;
	}

	/**
	 * Render the promotional & announcement modal popup in the footer.
	 */
	public function render_promo_modal() {
		$settings = get_option( 'presspaywall_settings', array() );
		
		// Determine targeted segment and load appropriate settings
		$enabled    = 0;
		$banner_url = '';
		$text       = '';
		$cta_text   = '';
		$cta_url    = '';
		$segment    = 'guest';

		// Dynamic pricing page locator fallback
		$pricing_url = home_url( '/pricing/' );
		$pricing_page_id = $this->find_page_with_shortcode( 'presspaywall_pricing' );
		if ( $pricing_page_id ) {
			$pricing_url = get_permalink( $pricing_page_id );
		}

		if ( is_user_logged_in() ) {
			$user_id     = get_current_user_id();
			$expire_date = get_user_meta( $user_id, '_presspaywall_expire_date', true );
			$b2b_role    = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
			$b2b_parent  = get_user_meta( $user_id, '_presspaywall_b2b_parent', true );

			// Exclude corporate accounts with active bypass
			$is_corporate = ( $b2b_role === 'admin' || ! empty( $b2b_parent ) );

			if ( ! empty( $expire_date ) && $expire_date <= time() && ! $is_corporate ) {
				// 1. EXPIRED USER
				$enabled    = isset( $settings['promo_enabled_expired'] ) ? (int) $settings['promo_enabled_expired'] : 0;
				$banner_url = isset( $settings['promo_banner_expired'] ) ? esc_url( $settings['promo_banner_expired'] ) : '';
				$text       = isset( $settings['promo_text_expired'] ) ? wp_kses_post( $settings['promo_text_expired'] ) : '';
				$cta_text   = isset( $settings['promo_cta_text_expired'] ) ? esc_html( $settings['promo_cta_text_expired'] ) : '';
				$cta_url    = isset( $settings['promo_cta_url_expired'] ) ? esc_url( $settings['promo_cta_url_expired'] ) : '';
				if ( $enabled ) {
					$segment = 'expired';
				}
			} elseif ( ! empty( $expire_date ) && $expire_date > time() && $expire_date <= time() + ( 3 * DAY_IN_SECONDS ) && ! $is_corporate ) {
				// 2. ABOUT TO EXPIRE USER
				$enabled    = isset( $settings['promo_enabled_about_expire'] ) ? (int) $settings['promo_enabled_about_expire'] : 0;
				$banner_url = isset( $settings['promo_banner_about_expire'] ) ? esc_url( $settings['promo_banner_about_expire'] ) : '';
				$text       = isset( $settings['promo_text_about_expire'] ) ? wp_kses_post( $settings['promo_text_about_expire'] ) : '';
				$cta_text   = isset( $settings['promo_cta_text_about_expire'] ) ? esc_html( $settings['promo_cta_text_about_expire'] ) : '';
				$cta_url    = isset( $settings['promo_cta_url_about_expire'] ) ? esc_url( $settings['promo_cta_url_about_expire'] ) : '';
				if ( $enabled ) {
					$segment = 'about_expire';
				}
			} elseif ( ( empty( $expire_date ) || $expire_date <= time() ) && ! $is_corporate ) {
				// 3. REGISTERED FREE USER (Never subscribed or has no active expire date)
				$enabled    = isset( $settings['promo_enabled_free'] ) ? (int) $settings['promo_enabled_free'] : 0;
				$banner_url = isset( $settings['promo_banner_free'] ) ? esc_url( $settings['promo_banner_free'] ) : '';
				$text       = isset( $settings['promo_text_free'] ) ? wp_kses_post( $settings['promo_text_free'] ) : '';
				$cta_text   = isset( $settings['promo_cta_text_free'] ) ? esc_html( $settings['promo_cta_text_free'] ) : '';
				$cta_url    = isset( $settings['promo_cta_url_free'] ) ? esc_url( $settings['promo_cta_url_free'] ) : '';
				if ( $enabled ) {
					$segment = 'free';
				}
			}
		}

		// Fallback to Guest/Default promo if not enabled by targeted rule
		if ( ! $enabled ) {
			$enabled    = isset( $settings['promo_modal_enabled'] ) ? (int) $settings['promo_modal_enabled'] : 0;
			$banner_url = isset( $settings['promo_banner_url'] ) ? esc_url( $settings['promo_banner_url'] ) : '';
			$text       = isset( $settings['promo_text'] ) ? wp_kses_post( $settings['promo_text'] ) : 'Check out our new updates!';
			$cta_text   = isset( $settings['promo_cta_text'] ) ? esc_html( $settings['promo_cta_text'] ) : 'Learn More';
			$cta_url    = isset( $settings['promo_cta_url'] ) ? esc_url( $settings['promo_cta_url'] ) : '#';
			if ( $enabled ) {
				$segment = 'guest';
			}
		}

		// If still not enabled, exit
		if ( ! $enabled ) {
			return;
		}

		// Fall back to dynamic pricing page link if targeted CTA link was left empty
		if ( empty( $cta_url ) || $cta_url === '#' ) {
			$cta_url = $pricing_url;
		}

		?>
		<div id="ap-promo-modal" class="ap-promo-modal-backdrop" data-segment="<?php echo esc_attr( $segment ); ?>">
			<div class="ap-promo-modal-box">
				<button type="button" class="ap-promo-modal-close" aria-label="Close Announcement">&times;</button>
				<?php if ( ! empty( $banner_url ) ) : ?>
					<img src="<?php echo $banner_url; ?>" class="ap-promo-modal-banner" alt="Promotion Banner">
				<?php endif; ?>
				<div class="ap-promo-modal-content">
					<p class="ap-promo-modal-text"><?php echo nl2br( $text ); ?></p>
					<?php if ( ! empty( $cta_text ) && ! empty( $cta_url ) ) : ?>
						<a href="<?php echo $cta_url; ?>" class="ap-promo-modal-cta-btn"><?php echo $cta_text; ?></a>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX endpoint to track promotional modal impressions and clicks.
	 */
	public function track_promo() {
		// Verify nonce
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );

		$track_action = isset( $_POST['track_action'] ) ? sanitize_text_field( $_POST['track_action'] ) : '';
		$segment      = isset( $_POST['segment'] ) ? sanitize_text_field( $_POST['segment'] ) : 'guest';

		// Validate segment and track_action
		$valid_segments = array( 'guest', 'free', 'expired', 'about_expire' );
		$valid_actions  = array( 'impression', 'click' );

		if ( in_array( $segment, $valid_segments, true ) && in_array( $track_action, $valid_actions, true ) ) {
			PressPaywall_Counters::increment( 'promo', $segment, 'impression' === $track_action ? 'impressions' : 'clicks' );

			// Public endpoint: acknowledge without exposing the site's promo statistics.
			wp_send_json_success( array(
				'segment'      => $segment,
				'track_action' => $track_action,
			) );
		}

		wp_send_json_error( 'Invalid request parameters.' );
	}

	/**
	 * Track clicks and set cookies for incoming discount/coupon parameters.
	 */
	public function track_discount_links() {
		if ( headers_sent() ) {
			return;
		}

		$coupon = '';
		if ( isset( $_GET['discount'] ) ) {
			$coupon = sanitize_text_field( $_GET['discount'] );
		} elseif ( isset( $_GET['coupon'] ) ) {
			$coupon = sanitize_text_field( $_GET['coupon'] );
		}

		if ( ! empty( $coupon ) ) {
			$coupon = strtoupper( $coupon );

			// Only track codes that actually exist. Previously any ?discount=XYZ value created a new
			// stats entry, so anyone could grow the option without limit.
			$discounts = get_option( 'presspaywall_discounts', array() );
			if ( ! is_array( $discounts ) || ! isset( $discounts[ $coupon ] ) ) {
				return;
			}

			// 1. Increment clicks
			PressPaywall_Counters::increment( 'discount', $coupon, 'clicks' );

			// 2. Set cookie valid for 30 days
			setcookie( 'ap_discount_code', $coupon, time() + ( 30 * DAY_IN_SECONDS ), COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
		}
	}

	/**
	 * Ensure the article reads tracking table exists.
	 */
	public function ensure_views_table() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'presspaywall_article_reads';
		if ( $wpdb->get_var( "SHOW TABLES LIKE '$table_name'" ) !== $table_name ) {
			$charset_collate = $wpdb->get_charset_collate();
			$sql = "CREATE TABLE $table_name (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				user_id bigint(20) NOT NULL,
				post_id bigint(20) NOT NULL,
				viewed_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				user_ip varchar(45) NOT NULL,
				PRIMARY KEY  (id),
				KEY user_id (user_id),
				KEY post_id (post_id),
				KEY viewed_at (viewed_at)
			) $charset_collate;";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );
		}
	}

	/**
	 * Log an article view to the database for analytics and user journeys.
	 */
	private function log_article_view( $post_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'presspaywall_article_reads';
		
		// Make sure table exists
		$this->ensure_views_table();

		$user_id = is_user_logged_in() ? get_current_user_id() : 0;
		$user_ip = self::client_ip();

		// Throttle views of the same post by the same user/IP within 2 minutes to prevent spamming
		$last_view = $wpdb->get_var( $wpdb->prepare(
			"SELECT viewed_at FROM $table_name WHERE user_id = %d AND post_id = %d AND user_ip = %s ORDER BY viewed_at DESC LIMIT 1",
			$user_id,
			$post_id,
			$user_ip
		) );

		if ( $last_view ) {
			$last_time = strtotime( $last_view );
			if ( ( time() - $last_time ) < 120 ) {
				return; // Throttle
			}
		}

		$wpdb->insert(
			$table_name,
			array(
				'user_id'   => $user_id,
				'post_id'   => $post_id,
				'viewed_at' => current_time( 'mysql' ),
				'user_ip'   => $user_ip,
			),
			array( '%d', '%d', '%s', '%s' )
		);
	}

	/**
	 * Process guest registration form submitted from paywall modal.
	 */
	public function process_guest_register() {
		if ( empty( $_POST['ap_action'] ) || $_POST['ap_action'] !== 'guest_register' ) {
			return;
		}

		$first_name = isset( $_POST['ap_first_name'] ) ? sanitize_text_field( $_POST['ap_first_name'] ) : '';
		$email      = isset( $_POST['ap_email'] ) ? sanitize_email( $_POST['ap_email'] ) : '';

		$redirect = self::form_return_url();

		if ( empty( $_POST['ap_guest_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ap_guest_nonce'] ) ), 'ap_guest_register' ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Your session expired. Please reload the page and try again.' ), $redirect ) );
			exit;
		}

		// Throttle account creation per IP so the free-article allowance can't be farmed with throwaway accounts.
		$ip            = self::client_ip();
		$throttle_key  = 'ap_greg_' . md5( $ip );
		$recent_count  = (int) get_transient( $throttle_key );
		$hourly_limit  = (int) apply_filters( 'presspaywall_guest_register_hourly_limit', 5 );
		if ( $hourly_limit > 0 && $recent_count >= $hourly_limit ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Too many new accounts from your network. Please try again later or sign in.' ), $redirect ) );
			exit;
		}

		if ( empty( $first_name ) || empty( $email ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Please fill in both fields.' ), $redirect ) );
			exit;
		}

		if ( ! is_email( $email ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Invalid email address.' ), $redirect ) );
			exit;
		}

		// Every attempt counts (not just successes), so the form can't be used to probe which emails have accounts.
		if ( self::throttle_exceeded( 'register_attempt', 20 ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Too many attempts. Please try again later.' ), $redirect ) );
			exit;
		}
		self::throttle_hit( 'register_attempt', HOUR_IN_SECONDS );

		if ( email_exists( $email ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'We couldn\'t create a new account with that email. If you already have one, please sign in.' ), $redirect ) );
			exit;
		}

		// Generate unique username
		$username_base = sanitize_user( current( explode( '@', $email ) ) );
		$username = $username_base;
		$i = 1;
		while ( username_exists( $username ) ) {
			$username = $username_base . $i;
			$i++;
		}

		// Create user with a random password
		$pass = wp_generate_password( 12, false );
		$user_id = wp_create_user( $username, $pass, $email );

		if ( is_wp_error( $user_id ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( $user_id->get_error_message() ), $redirect ) );
			exit;
		}

		set_transient( $throttle_key, $recent_count + 1, HOUR_IN_SECONDS );

		// The registered-reader allowance unlocks once the email address is confirmed.
		self::start_email_confirmation( $user_id );

		// Update First Name
		wp_update_user( array(
			'ID'         => $user_id,
			'first_name' => $first_name,
			'display_name' => $first_name
		) );

		// Migrate guest views to user meta
		$cookie_name = 'presspaywall_g_views';
		$cookie_val  = isset( $_COOKIE[ $cookie_name ] ) ? sanitize_text_field( $_COOKIE[ $cookie_name ] ) : '';
		$views       = array();

		if ( ! empty( $cookie_val ) ) {
			$parts = explode( '|', $cookie_val );
			foreach ( $parts as $part ) {
				$sub = explode( ':', $part );
				if ( count( $sub ) === 2 ) {
					$views[ (int) $sub[0] ] = (int) $sub[1];
				}
			}
		}

		// Also count the article the reader registered on. This runs on 'init', before WordPress has
		// loaded the post, so get_the_ID() is empty here: work it out from the page the form was sent from.
		$current_post_id = (int) url_to_postid( $redirect );
		if ( $current_post_id && ! isset( $views[ $current_post_id ] ) ) {
			$views[ $current_post_id ] = time();
		}

		update_user_meta( $user_id, '_presspaywall_views', $views );
		update_user_meta( $user_id, '_presspaywall_views_count', count( $views ) );

		// Set default notification preferences
		$default_prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
		update_user_meta( $user_id, '_presspaywall_notification_prefs', $default_prefs );

		// Set billing currency default based on timezone
		$selected_currency = 'USD';
		$tz = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : get_option( 'timezone_string' );
		if ( $tz === 'Africa/Lagos' ) {
			$selected_currency = 'NGN';
		}
		if ( PressPaywall_Geo::currency_locked() ) {
			$selected_currency = PressPaywall_Geo::currency();
		}
		update_user_meta( $user_id, '_presspaywall_billing_currency', $selected_currency );

		// Auto sign-in
		$creds                  = array();
		$creds['user_login']    = $username;
		$creds['user_password'] = $pass;
		$creds['remember']      = true;
		wp_signon( $creds, false );

		// Clear guest views cookie
		setcookie( $cookie_name, '', time() - 3600, COOKIEPATH, COOKIE_DOMAIN );

		// Redirect back to the post
		wp_safe_redirect( remove_query_arg( array( 'ap_error', 'ap_msg' ), $redirect ) );
		exit;
	}

	/**
	 * Process profile update form submitted from paywall modal (Stage 3).
	 */
	public function process_profile_update() {
		if ( empty( $_POST['ap_action'] ) || $_POST['ap_action'] !== 'update_profile_paywall' || ! is_user_logged_in() ) {
			return;
		}

		$last_name = isset( $_POST['ap_last_name'] ) ? sanitize_text_field( $_POST['ap_last_name'] ) : '';
		$phone     = isset( $_POST['ap_phone'] ) ? sanitize_text_field( $_POST['ap_phone'] ) : '';
		$company   = isset( $_POST['ap_company'] ) ? sanitize_text_field( $_POST['ap_company'] ) : '';

		$redirect = self::form_return_url();

		if ( empty( $_POST['ap_profile_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ap_profile_nonce'] ) ), 'ap_paywall_profile' ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Your session expired. Please reload the page and try again.' ), $redirect ) );
			exit;
		}

		if ( empty( $last_name ) || empty( $phone ) || empty( $company ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Please complete all required fields.' ), $redirect ) );
			exit;
		}

		$user_id = get_current_user_id();
		wp_update_user( array(
			'ID'        => $user_id,
			'last_name' => $last_name,
		) );

		update_user_meta( $user_id, '_presspaywall_phone', $phone );
		update_user_meta( $user_id, '_presspaywall_company', $company );

		// Redirect back to the post
		wp_safe_redirect( remove_query_arg( array( 'ap_error', 'ap_msg' ), $redirect ) );
		exit;
	}

	/**
	 * Set or clear the subscriber cache-bypass cookie.
	 */
	public function manage_subscriber_cookie() {
		if ( headers_sent() ) {
			return;
		}
		$cookie_name = 'ap_sub_active';
		if ( is_user_logged_in() && $this->is_active_subscriber() ) {
			setcookie( $cookie_name, '1', time() + 30 * DAY_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl() );
		} else {
			if ( isset( $_COOKIE[ $cookie_name ] ) ) {
				setcookie( $cookie_name, '', time() - 3600, COOKIEPATH, COOKIE_DOMAIN );
			}
		}
	}

	/**
	 * Setup output buffer to strip Google Ads for active premium subscribers.
	 */
	public function setup_ad_blocking() {
		if ( ! is_admin() && $this->is_active_subscriber() ) {
			ob_start( array( $this, 'strip_google_ads' ) );
		}
	}

	/**
	 * Callback to strip Google Ads script tags and ins container blocks.
	 */
	public function strip_google_ads( $html ) {
		if ( empty( $html ) || ! is_string( $html ) ) {
			return $html;
		}
		// Strip Google Adsense script tag references
		$html = preg_replace( '/<script\b[^>]*src=["\'][^"\']*pagead2\.googlesyndication\.com[^"\']*["\'][^>]*>.*?<\/script>/is', '', $html );
		$html = preg_replace( '/<script\b[^>]*src=["\'][^"\']*googlesyndication\.com\/pagead\/js\/adsbygoogle\.js[^"\']*["\'][^>]*>.*?<\/script>/is', '', $html );
		
		// Strip inline push adsbygoogle script calls (handles empty, brackets, or other parameters)
		$html = preg_replace( '/<script\b[^>]*>\s*\(?adsbygoogle\s*=\s*window\.adsbygoogle\s*\|\|\s*\[\]\)?\.push\([^)]*\);\s*<\/script>/is', '', $html );
		
		// Strip ins class="adsbygoogle" container elements
		$html = preg_replace( '/<ins\b[^>]*class=["\'][^"\']*adsbygoogle[^"\']*["\'][^>]*>.*?<\/ins>/is', '<!-- PressPaywall Blocked Ad -->', $html );
		
		return $html;
	}

	/**
	 * AJAX endpoint to check post access in High-Traffic Cache-Safe Mode.
	 */
	public function ajax_check_high_traffic_access() {
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$post    = $post_id ? get_post( $post_id ) : null;

		// Only published, non-password-protected posts may be served through this endpoint.
		if ( ! $post || 'post' !== $post->post_type || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Post ID.' ) );
		}

		// Readers entitled to the full article (subscribers, free posts, etc.) are not metered.
		if ( $this->can_access_without_meter( $post_id ) ) {
			wp_send_json_success( array(
				'allowed'   => true,
				'unmetered' => true,
				'content'   => $this->render_full_content( $post ),
			) );
		}

		$allowed = $this->can_view_post( $post_id );

		if ( $allowed ) {
			// Work out what's left before recording (guest cookies don't update within this request).
			$is_new    = ! isset( $this->get_meter_views()[ $post_id ] );
			$remaining = max( 0, $this->get_remaining_free_articles() - ( $is_new ? 1 : 0 ) );

			// Record the post view (meter check)
			$this->record_post_view( $post_id );

			wp_send_json_success( array(
				'allowed'         => true,
				'remaining'       => $remaining,
				'is_logged'       => is_user_logged_in(),
				'slidein_message' => $this->build_remaining_message( $remaining, is_user_logged_in() ),
				'content'         => $this->render_full_content( $post ),
			) );
		} else {
			// Count the page view and the block (the meter itself is untouched)
			$this->increment_view_stat( is_user_logged_in() );
			$this->increment_blocked_stat();
			wp_send_json_success( array(
				'allowed'      => false,
				'paywall_html' => $this->render_paywall_lock( $post_id ),
			) );
		}
	}

	/**
	 * Render a post's full content for a reader who has already been authorised.
	 */
	private function render_full_content( $post ) {
		$previous_post = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$GLOBALS['post'] = $post;
		setup_postdata( $post );

		$this->bypass_content_filter = true;
		$html = apply_filters( 'the_content', $post->post_content );
		$html = str_replace( ']]>', ']]&gt;', $html );
		$this->bypass_content_filter = false;

		$GLOBALS['post'] = $previous_post;
		if ( $previous_post ) {
			setup_postdata( $previous_post );
		}

		return $html;
	}

	/**
	 * Render the articles remaining slide-in notification markup.
	 */
	public function render_slidein_notification_markup() {
		if ( ! is_singular( 'post' ) ) {
			return;
		}

		// Bypass for admins
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}

		// Bypass for active premium subscribers
		if ( $this->is_active_subscriber() ) {
			return;
		}

		$settings     = get_option( 'presspaywall_settings', array() );
		$high_traffic = isset( $settings['high_traffic_mode'] ) ? (int) $settings['high_traffic_mode'] : 0;
		$post_id      = get_the_ID();

		// Standard mode: a blocked page shows the lock box instead, so it gets no slide-in at all.
		// (High-traffic pages are cached, so there the AJAX response decides whether to show it.)
		if ( ! $high_traffic && ! $this->can_view_post( $post_id ) ) {
			return;
		}

		?>
		<div id="presspaywall-slidein-notification" class="presspaywall-slidein-box">
			<span class="presspaywall-slidein-close" onclick="document.getElementById('presspaywall-slidein-notification').classList.remove('show')">×</span>
			<div class="presspaywall-slidein-content">
				<span class="slidein-icon">📖</span>
				<p id="presspaywall-slidein-message">Remaining articles loading...</p>
			</div>
		</div>
		<?php

		if ( ! $high_traffic ) {
			// In standard mode, calculate remaining count and slide it in on load

			// Views are already recorded for logged-in readers; a guest's cookie only updates on the next request.
			$views     = $this->get_meter_views();
			$limits    = $this->get_free_limits();
			$limit     = is_user_logged_in() ? $limits['member'] : $limits['guest'];
			$remaining = max( 0, $limit - count( $views ) - ( isset( $views[ (int) $post_id ] ) ? 0 : 1 ) );
			$message   = $this->build_remaining_message( $remaining, is_user_logged_in() );
			?>
			<script type="text/javascript">
				document.addEventListener('DOMContentLoaded', function() {
					var msg = <?php echo wp_json_encode( $message ); ?>;
					setTimeout(function() {
						var box = document.getElementById('presspaywall-slidein-notification');
						var msgEl = document.getElementById('presspaywall-slidein-message');
						if (box && msgEl) {
							msgEl.innerHTML = msg;
							box.classList.add('show');
						}
					}, 1500); // Premium delay slide-in
				});
			</script>
			<?php
		}
	}
}
