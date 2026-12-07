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
	 * True while render_unlocked_content() is running, so filter_content() passes content through.
	 *
	 * @var bool
	 */
	private $rendering_unlocked = false;

	/**
	 * Initialize the Paywall hooks.
	 */
	public function init() {
		// Intercept post content
		add_filter( 'the_content', array( $this, 'filter_content' ), 99 );
		
		// Track views when singular post is loaded
		add_action( 'template_redirect', array( $this, 'track_post_view' ) );

		// Keep crawler-only full-article pages out of page caches and CDNs
		add_action( 'template_redirect', array( $this, 'prevent_caching_for_crawlers' ), 1 );

		// Inject dynamic styling values for theme customizations
		add_action( 'wp_head', array( $this, 'inject_paywall_custom_styles' ) );

		// Render the promotional/announcement popup in footer
		add_action( 'wp_footer', array( $this, 'render_promo_modal' ) );

		// Track promotional modal impressions and clicks
		add_action( 'wp_ajax_presspaywall_track_promo', array( $this, 'track_promo' ) );
		add_action( 'wp_ajax_nopriv_presspaywall_track_promo', array( $this, 'track_promo' ) );
		add_action( 'wp_ajax_aeropaywall_track_promo', array( $this, 'track_promo' ) );
		add_action( 'wp_ajax_nopriv_aeropaywall_track_promo', array( $this, 'track_promo' ) );

		// Track incoming discount links
		add_action( 'init', array( $this, 'track_discount_links' ) );

		// Process guest registration from paywall modal
		add_action( 'init', array( $this, 'process_guest_register' ) );

		// Process profile completion from paywall modal
		add_action( 'init', array( $this, 'process_profile_update' ) );

		// Email confirmation for accounts created from the paywall / signup form
		add_action( 'init', array( $this, 'handle_email_confirmation' ) );
		add_action( 'init', array( $this, 'process_resend_confirmation' ) );

		// Set cookie for active subscribers to support zero-server-load cache bypass
		add_action( 'init', array( $this, 'manage_subscriber_cookie' ) );

		// Render the articles remaining slide-in notification box in footer
		add_action( 'wp_footer', array( $this, 'render_slidein_notification_markup' ) );

		// Setup Google Ads blocking for active premium subscribers on the front-end
		add_action( 'template_redirect', array( $this, 'setup_ad_blocking' ), 5 );

		// AJAX endpoint for High-Traffic Cache-Safe access checks
		add_action( 'wp_ajax_aeropaywall_check_high_traffic_access', array( $this, 'ajax_check_high_traffic_access' ) );
		add_action( 'wp_ajax_nopriv_aeropaywall_check_high_traffic_access', array( $this, 'ajax_check_high_traffic_access' ) );
	}

	/**
	 * User meta flag on accounts created through the plugin until the reader clicks the emailed link.
	 * Holds array( hash, expires, sent ).
	 */
	const UNCONFIRMED_META = '_aeropaywall_email_unconfirmed';

	/**
	 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips/, checked 2026-12-03).
	 * Override with the aeropaywall_cloudflare_ranges filter if Cloudflare adds ranges.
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
	 * from loopback/private addresses. Other proxies: use the aeropaywall_client_ip filter.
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

		$ip = apply_filters( 'aeropaywall_client_ip', $ip, $remote );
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
	 * Whether a connection from $remote may vouch for the visitor's IP via CF-Connecting-IP.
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

		foreach ( (array) apply_filters( 'aeropaywall_cloudflare_ranges', self::CLOUDFLARE_RANGES ) as $cidr ) {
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
		$parts = explode( '/', (string) $cidr, 2 );
		$ip_bin  = @inet_pton( $ip );
		$net_bin = @inet_pton( $parts[0] );
		if ( $ip_bin === false || $net_bin === false || strlen( $ip_bin ) !== strlen( $net_bin ) ) {
			return false; // invalid, or IPv4 vs IPv6
		}

		$bits      = isset( $parts[1] ) ? (int) $parts[1] : strlen( $ip_bin ) * 8;
		$full      = intdiv( $bits, 8 );
		$remainder = $bits % 8;

		if ( substr( $ip_bin, 0, $full ) !== substr( $net_bin, 0, $full ) ) {
			return false;
		}
		if ( $remainder === 0 ) {
			return true;
		}
		$mask = chr( ( 0xFF << ( 8 - $remainder ) ) & 0xFF );
		return ( $ip_bin[ $full ] & $mask ) === ( $net_bin[ $full ] & $mask );
	}

	/**
	 * Whether this account still has to confirm its email address.
	 */
	public static function is_email_unconfirmed( $user_id ) {
		return $user_id && ! empty( get_user_meta( $user_id, self::UNCONFIRMED_META, true ) );
	}

	/**
	 * Mark a new account as unconfirmed and email it a confirmation link.
	 * If a corporate domain-join link was just sent, that link confirms the email too, so no second email.
	 */
	public static function start_email_confirmation( $user_id ) {
		$token = wp_generate_password( 32, false );
		update_user_meta( $user_id, self::UNCONFIRMED_META, array(
			'hash'    => hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ),
			'expires' => time() + 7 * DAY_IN_SECONDS,
			'sent'    => time(),
		) );

		if ( get_user_meta( $user_id, '_aeropaywall_b2b_join_request', true ) ) {
			return;
		}

		$url  = add_query_arg( array( 'ap_confirm_email' => $user_id, 'ap_token' => $token ), home_url( '/' ) );
		$body  = '<p>' . esc_html__( 'Thanks for creating your free reader account.', 'presspaywall' ) . '</p>';
		$body .= '<p>' . esc_html__( 'Confirm your email address to unlock your free articles:', 'presspaywall' ) . '</p>';
		$body .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Confirm my email', 'presspaywall' ) . '</a></p>';
		$body .= '<p style="color:#64748b;font-size:13px;">' . esc_html__( 'This link expires in 7 days. If you did not sign up, you can ignore this email.', 'presspaywall' ) . '</p>';

		$emails = new PressPaywall_Emails();
		$emails->send_html_email( get_userdata( $user_id )->user_email, __( 'Confirm your email address', 'presspaywall' ), __( 'Confirm your email', 'presspaywall' ), $body );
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
		$target  = remove_query_arg( array( 'ap_confirm_email', 'ap_token' ) );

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
		if ( empty( $_POST['ap_action'] ) || $_POST['ap_action'] !== 'resend_email_confirmation' || ! is_user_logged_in() ) {
			return;
		}

		$redirect = wp_get_referer() ? wp_get_referer() : home_url();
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
			delete_user_meta( $user_id, '_aeropaywall_b2b_join_request' ); // Send the plain confirmation this time.
			self::start_email_confirmation( $user_id );
		}

		wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'We sent a new confirmation link to your email address.' ), $redirect ) );
		exit;
	}

	/**
	 * Whether new accounts from this IP have hit the daily cap (setting: signup_ip_daily_limit, default 3, 0 = off).
	 */
	public static function signup_rate_limited() {
		$settings = get_option( 'aeropaywall_settings', array() );
		$limit    = isset( $settings['signup_ip_daily_limit'] ) ? (int) $settings['signup_ip_daily_limit'] : 3;
		$ip       = self::client_ip();
		if ( $limit <= 0 || $ip === '' ) {
			return false;
		}
		return (int) get_transient( 'aeropaywall_signups_' . md5( $ip ) ) >= $limit;
	}

	/**
	 * Count a new account against this IP's daily cap.
	 */
	public static function record_signup() {
		$ip = self::client_ip();
		if ( $ip === '' ) {
			return;
		}
		$key = 'aeropaywall_signups_' . md5( $ip );
		set_transient( $key, (int) get_transient( $key ) + 1, DAY_IN_SECONDS );
	}

	/**
	 * Server-side backstop for the guest cookie meter: how many distinct paywalled articles have
	 * guests (and unconfirmed accounts) on this IP opened this cycle, not counting $post_id?
	 * True once that reaches the cap (setting: guest_ip_view_cap, default 10, 0 = off).
	 */
	private function guest_ip_over_cap( $post_id ) {
		$settings = get_option( 'aeropaywall_settings', array() );
		$cap      = isset( $settings['guest_ip_view_cap'] ) ? (int) $settings['guest_ip_view_cap'] : 10;
		$ip       = self::client_ip();
		if ( $cap <= 0 || $ip === '' ) {
			return false;
		}

		$period  = isset( $settings['reset_period'] ) ? $settings['reset_period'] : 'monthly';
		$seconds = ( $period === 'daily' ) ? DAY_IN_SECONDS : ( ( $period === 'weekly' ) ? WEEK_IN_SECONDS : 30 * DAY_IN_SECONDS );

		global $wpdb;
		$this->ensure_views_table();
		$table = $wpdb->prefix . 'aeropaywall_article_reads';
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT post_id) FROM $table
			 WHERE user_ip = %s AND viewed_at >= %s AND post_id != %d
			   AND ( user_id = 0 OR user_id IN ( SELECT user_id FROM $wpdb->usermeta WHERE meta_key = %s ) )",
			$ip,
			wp_date( 'Y-m-d H:i:s', time() - $seconds ), // viewed_at is stored in site time (current_time('mysql')).
			$post_id,
			self::UNCONFIRMED_META
		) );

		return $count >= $cap;
	}

	/**
	 * Free-article allowance for guests and for accounts that haven't confirmed their email:
	 * at most one other article this cycle (cookie or account record), and the IP backstop.
	 */
	private function guest_allowance_allows( $post_id, $views ) {
		$views = $this->clean_expired_views( $views );
		unset( $views[ $post_id ] ); // Re-reading an article doesn't use up the allowance.
		return count( $views ) <= 1 && ! $this->guest_ip_over_cap( $post_id );
	}

	/**
	 * Search crawlers allowed past the paywall: User-Agent token => hostname suffixes that the
	 * crawler's IPs reverse-resolve to, per each search engine's published verification method.
	 * (Not googleusercontent.com: anyone renting a Google Cloud server gets that hostname.)
	 * DuckDuckBot has no reverse DNS to verify against, so it is not exempt.
	 */
	const SEARCH_BOTS = array(
		'googlebot'   => array( '.googlebot.com', '.google.com' ),
		'bingbot'     => array( '.search.msn.com' ),
		'slurp'       => array( '.crawl.yahoo.net' ),
		'baiduspider' => array( '.baidu.com', '.baidu.jp' ),
		'yandexbot'   => array( '.yandex.ru', '.yandex.net', '.yandex.com' ),
	);

	/**
	 * Per-request result of is_search_bot().
	 *
	 * @var bool|null
	 */
	private $search_bot_result = null;

	/**
	 * Check if the current request is from a genuine search engine crawler.
	 * The User-Agent alone can be faked by anyone, so the request IP must also pass a
	 * reverse-then-forward DNS check against the crawler's own domain.
	 */
	public function is_search_bot() {
		if ( $this->search_bot_result !== null ) {
			return $this->search_bot_result;
		}

		$ua      = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( $_SERVER['HTTP_USER_AGENT'] ) : '';
		$claimed = '';
		foreach ( array_keys( self::SEARCH_BOTS ) as $token ) {
			if ( $ua !== '' && strpos( $ua, $token ) !== false ) {
				$claimed = $token;
				break;
			}
		}

		if ( $claimed === '' ) {
			return $this->search_bot_result = false; // Ordinary visitors never trigger a DNS lookup.
		}

		// Real visitor IP, including behind Cloudflare (see client_ip()).
		return $this->search_bot_result = self::verify_crawler_ip( self::client_ip(), self::SEARCH_BOTS[ $claimed ] );
	}

	/**
	 * Reverse DNS must end in one of $suffixes, and that hostname must resolve back to $ip
	 * (otherwise anyone who controls their own reverse DNS could claim to be a crawler).
	 * Results are cached per IP: a day when verified, an hour when not.
	 */
	public static function verify_crawler_ip( $ip, $suffixes ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$cache_key = 'aeropaywall_bot_' . md5( $ip . '|' . implode( ',', $suffixes ) );
		$cached    = get_transient( $cache_key );
		if ( $cached !== false ) {
			return $cached === 'yes';
		}

		$verified = false;
		$host     = @gethostbyaddr( $ip );

		if ( $host && $host !== $ip ) {
			$host = strtolower( rtrim( $host, '.' ) );
			foreach ( $suffixes as $suffix ) {
				if ( substr( $host, -strlen( $suffix ) ) !== $suffix ) {
					continue;
				}
				$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
				foreach ( is_array( $records ) ? $records : array() as $record ) {
					$addr = isset( $record['ip'] ) ? $record['ip'] : ( isset( $record['ipv6'] ) ? $record['ipv6'] : '' );
					if ( $addr !== '' && @inet_pton( $addr ) === @inet_pton( $ip ) ) {
						$verified = true;
						break 2;
					}
				}
			}
		}

		set_transient( $cache_key, $verified ? 'yes' : 'no', $verified ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $verified;
	}

	/**
	 * A verified crawler is shown the full article. Make sure that page is never stored by a
	 * page cache or CDN, or the next ordinary visitor would be served the crawler's copy.
	 */
	public function prevent_caching_for_crawlers() {
		if ( is_singular( array( 'post', 'product' ) ) && $this->is_search_bot() ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
		}
	}

	/**
	 * Filter the post content to display the paywall if the user has reached their limit.
	 */
	public function filter_content( $content ) {
		// The AJAX unlock renders the full article through the_content; don't re-lock it.
		if ( $this->rendering_unlocked ) {
			return $content;
		}

		$post = get_post();
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'product' ), true ) ) {
			return $content;
		}

		$settings       = get_option( 'aeropaywall_settings', array() );
		$global_enabled = isset( $settings['global_paywall_enabled'] ) ? (int) $settings['global_paywall_enabled'] : 1;
		if ( ! $global_enabled ) {
			return $content;
		}

		// Bypass paywall for administrators and for staff who can edit this post
		if ( current_user_can( 'manage_options' ) || current_user_can( 'edit_post', $post->ID ) ) {
			return $content;
		}

		$post_id = $post->ID;

		// Metering only happens on the article's own page. Everywhere else the content can be
		// read (REST API, RSS feeds, archive/search listings, embeds), non-subscribers get a teaser.
		$is_rest         = defined( 'REST_REQUEST' ) && REST_REQUEST;
		$is_article_page = ! $is_rest && ! is_feed() && is_singular( array( 'post', 'product' ) ) && get_queried_object_id() === $post_id;
		if ( ! $is_article_page ) {
			return $this->is_teaser_only( $post_id ) ? $this->render_teaser( $content, $post_id ) : $content;
		}

		// Bypass paywall for search bots to maintain SEO indexing
		if ( $this->is_search_bot() ) {
			return $content;
		}

		// If High-Traffic mode is enabled:
		$high_traffic = isset( $settings['high_traffic_mode'] ) ? (int) $settings['high_traffic_mode'] : 0;
		if ( $high_traffic ) {
			// Check if this post is actually subject to paywall based on scope/categories/tags
			$paywall_scope = isset( $settings['paywall_scope'] ) ? $settings['paywall_scope'] : 'restricted_only';
			$is_subject = true;
			if ( $paywall_scope === 'restricted_only' ) {
				$is_subject = $this->is_post_restricted( $post_id );
			}

			if ( $is_subject ) {
				// The cached page only ever contains the preview. The full article is returned by
				// ajax_check_high_traffic_access() after the server has checked this reader's access.
				ob_start();
				?>
				<div class="aeropaywall-high-traffic-container" data-post-id="<?php echo esc_attr( $post_id ); ?>">
					<div class="aeropaywall-truncated-wrapper"><?php echo $this->truncate_content( $content ); ?></div>
					<div class="aeropaywall-lock-placeholder"></div>
				</div>
				<?php
				return ob_get_clean();
			} else {
				return $content; // Post is free, serve as is
			}
		}

		// Standard (Server-side) Mode (when high traffic is disabled)
		// If user is allowed to view (hasn't exceeded limit or is B2B member / active subscriber)
		if ( $this->can_view_post( $post_id ) ) {
			return $content;
		}

		// Increment blocked counter for stats
		$this->increment_blocked_stat();

		// Add beautiful lock box
		$paywall_box = $this->render_paywall_lock();

		return '<div class="aeropaywall-truncated-wrapper">' . $this->truncate_content( $content ) . '</div>' . $paywall_box;
	}

	/**
	 * First ~120 words of the article, used above the lock box on the article page.
	 */
	private function truncate_content( $content ) {
		$word_limit = 120;
		$words      = preg_split( '/(?<=\s)/', $content, $word_limit + 1 );

		if ( count( $words ) > $word_limit ) {
			array_pop( $words );
			return implode( '', $words ) . '...';
		}
		return $content;
	}

	/**
	 * Plain-text teaser for places other than the article page (feeds, REST API, listings).
	 */
	private function render_teaser( $content, $post_id ) {
		$teaser = wp_trim_words( $content, 55, '&hellip;' );
		return '<p>' . $teaser . '</p>'
			. '<p class="aeropaywall-teaser-more"><a href="' . esc_url( get_permalink( $post_id ) ) . '">' . esc_html__( 'Continue reading', 'presspaywall' ) . '</a></p>';
	}

	/**
	 * Whether the current visitor should only see a teaser of this post outside the article page:
	 * the paywall is on, the post is paywalled, and the visitor has no paid access.
	 */
	private function is_teaser_only( $post_id ) {
		if ( $this->is_active_subscriber() ) {
			return false;
		}

		$settings      = get_option( 'aeropaywall_settings', array() );
		$paywall_scope = isset( $settings['paywall_scope'] ) ? $settings['paywall_scope'] : 'restricted_only';
		return $paywall_scope === 'global_lock' || $this->is_post_restricted( $post_id );
	}

	/**
	 * Render a post's full content through the_content without the paywall filter re-locking it.
	 */
	private function render_unlocked_content( $post ) {
		$previous_post   = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$GLOBALS['post'] = $post;
		setup_postdata( $post );

		$this->rendering_unlocked = true;
		$html = apply_filters( 'the_content', $post->post_content );
		$this->rendering_unlocked = false;

		$GLOBALS['post'] = $previous_post;
		if ( $previous_post ) {
			setup_postdata( $previous_post );
		}

		return str_replace( ']]>', ']]&gt;', $html );
	}

	/**
	 * Track post views dynamically.
	 */
	public function track_post_view() {
		if ( ! is_singular( array( 'post', 'product' ) ) ) {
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

		$settings      = get_option( 'aeropaywall_settings', array() );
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

		// Otherwise, run standard tracking
		$this->record_post_view( $post_id );

		// Standard redirect to subscribe tab if views exceeded limit (Stage 4).
		// Unconfirmed accounts stay on the article, where the paywall asks them to confirm their email.
		if ( is_user_logged_in() && ! self::is_email_unconfirmed( get_current_user_id() ) ) {
			$user_id    = get_current_user_id();
			$views      = get_user_meta( $user_id, '_aeropaywall_views', true );
			$free_limit = isset( $settings['free_limit'] ) ? (int) $settings['free_limit'] : 3;
			if ( is_array( $views ) && count( $views ) >= $free_limit ) {
				$profile_page_id = $this->find_page_with_shortcode( 'aeropaywall_profile' );
				$redirect = $profile_page_id ? get_permalink( $profile_page_id ) : home_url( '/profile' );
				$redirect = add_query_arg( array( 'registered_from_paywall' => '1', 'ap_src' => $post_id ), $redirect ); // ap_src: return here after paying.
				$redirect .= '#subscribe';
				wp_safe_redirect( $redirect );
				exit;
			}
		}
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

		$settings      = get_option( 'aeropaywall_settings', array() );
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
			$views   = get_user_meta( $user_id, '_aeropaywall_views', true );
			if ( ! is_array( $views ) ) {
				$views = array();
			}

			// Clean up old views outside the tracking window
			$views = $this->clean_expired_views( $views );

			// Check if this is a new view
			if ( ! isset( $views[ $post_id ] ) ) {
				$views[ $post_id ] = time();
				update_user_meta( $user_id, '_aeropaywall_views', $views );
				
				// Track lifetime count for segmentation
				$total_views = (int) get_user_meta( $user_id, '_aeropaywall_views_count', true );
				$total_views++;
				update_user_meta( $user_id, '_aeropaywall_views_count', $total_views );

				// Run auto-segmentation
				$this->auto_segment_user( $user_id, $total_views );
			}
		} else {
			// Guest tracking via cookies
			$cookie_name = 'aeropaywall_g_views';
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
		$settings     = get_option( 'aeropaywall_settings', array() );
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
		// Licence problems (missing/expired key, licence server unreachable) never open the paywall:
		// readers are still metered and admins are warned instead (PressPaywall::display_licensing_notice).

		// Active premium subscribers bypass paywall completely
		if ( $this->is_active_subscriber() ) {
			return true;
		}

		$settings       = get_option( 'aeropaywall_settings', array() );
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

		if ( is_user_logged_in() && self::is_email_unconfirmed( get_current_user_id() ) ) {
			// New account that hasn't confirmed its email: same allowance as a guest until it does.
			$views = get_user_meta( get_current_user_id(), '_aeropaywall_views', true );
			return $this->guest_allowance_allows( $post_id, is_array( $views ) ? $views : array() );
		}

		if ( is_user_logged_in() ) {
			$user_id = get_current_user_id();
			$views   = get_user_meta( $user_id, '_aeropaywall_views', true );
			if ( ! is_array( $views ) ) {
				$views = array();
			}
			$views = $this->clean_expired_views( $views );

			$count = count( $views );

			// Stage 1 & 2 are automatically allowed for logged-in readers
			if ( $count <= 2 ) {
				return true;
			}

			// Stage 3 (attempting 3rd article): Check profile completeness (Last Name, Phone, Company)
			if ( $count === 3 ) {
				$phone     = get_user_meta( $user_id, '_aeropaywall_phone', true );
				$company   = get_user_meta( $user_id, '_aeropaywall_company', true );
				$user      = wp_get_current_user();
				$last_name = $user ? $user->last_name : '';

				if ( empty( $last_name ) || empty( $phone ) || empty( $company ) ) {
					return false; // Block to request profile update details
				}
				return true;
			}

			// Stage 4 (4th or subsequent unique articles): Blocked
			return false;
		} else {
			// Guest tracking via cookies
			$cookie_name = 'aeropaywall_g_views';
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

			// Stage 1 (1st unique article): Allowed. Stage 2+: Blocked.
			// The cookie can be cleared, so the server also caps guest reads per IP.
			return $this->guest_allowance_allows( $post_id, $views );
		}
	}

	/**
	 * Check if the user is an active premium subscriber or B2B team member.
	 */
	public function is_active_subscriber() {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		// Corporate admins and members only get access while the corporate subscription is unexpired.
		return PressPaywall_B2B::user_has_active_access( get_current_user_id() );
	}

	/**
	 * Remove views outside the configured limits tracking window.
	 */
	public function clean_expired_views( $views ) {
		if ( ! is_array( $views ) ) {
			return array();
		}

		$settings     = get_option( 'aeropaywall_settings', array() );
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
		$settings = get_option( 'aeropaywall_settings', array() );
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

		update_user_meta( $user_id, '_aeropaywall_segment', $segment );
	}

	/**
	 * Build the dynamic, absolutely stunning frontend paywall lock container.
	 */
	private function render_paywall_lock() {
		$settings = get_option( 'aeropaywall_settings', array() );
		$current_post_id = get_the_ID();

		$login_url = esc_url( wp_login_url() );
		$login_page_id = $this->find_page_with_shortcode( 'aeropaywall_login' );
		if ( $login_page_id ) {
			$login_url = get_permalink( $login_page_id );
		}
		if ( $current_post_id ) {
			$login_url = add_query_arg( 'ap_src', $current_post_id, $login_url );
		}

		$logo_url = isset( $settings['paywall_logo_url'] ) ? esc_url( $settings['paywall_logo_url'] ) : '';

		ob_start();
		?>
		<div class="ap-promo-modal-backdrop show" style="background: rgba(15, 23, 42, 0.75);">
			<div class="ap-promo-modal-box" style="transform: scale(1) translateY(0); max-width: 450px;">
				<div class="ap-promo-modal-content" style="padding: 30px; text-align: center;">
					
					<?php if ( ! empty( $logo_url ) ) : ?>
						<img src="<?php echo $logo_url; ?>" class="aeropaywall-custom-logo" alt="Logo" style="max-height: 50px; margin-bottom: 20px; display: block; margin-left: auto; margin-right: auto; object-fit: contain;">
					<?php endif; ?>

					<?php if ( ! is_user_logged_in() ) : ?>
						<!-- Stage 2: Guest Registration Modal -->
						<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">🔑</div>
						<h3 class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700;">Register to Continue Reading</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">You have read your first free article. Please create a free account to unlock your next article. We'll email you a link to confirm your address.</p>

						<?php if ( isset( $_GET['ap_error'] ) ) : ?>
							<div class="aeropaywall-alert aeropaywall-alert-error" style="margin-bottom: 15px; font-size: 13px; text-align: left;"><?php echo esc_html( urldecode( $_GET['ap_error'] ) ); ?></div>
						<?php endif; ?>

						<form action="" method="post" class="aeropaywall-form-embedded" style="text-align: left; width: 100%;">
							<input type="hidden" name="ap_action" value="guest_register">
							<?php wp_nonce_field( 'ap_guest_register', 'ap_nonce' ); ?>
							<div class="aeropaywall-field-group" style="margin-bottom: 15px;">
								<label for="ap_first_name" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">First Name</label>
								<input type="text" name="ap_first_name" id="ap_first_name" required placeholder="John" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<div class="aeropaywall-field-group" style="margin-bottom: 20px;">
								<label for="ap_email" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Email Address</label>
								<input type="email" name="ap_email" id="ap_email" required placeholder="john@example.com" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<button type="submit" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff;">Register & Continue Reading</button>
						</form>

						<div class="aeropaywall-lock-b2b" style="margin-top: 20px; font-size: 13px; color: #64748b;">
							<span>Already registered?</span>
							<a href="<?php echo esc_url( $login_url ); ?>" style="color: #2563eb; font-weight: 600; text-decoration: none;">Sign In</a>
						</div>

					<?php elseif ( self::is_email_unconfirmed( get_current_user_id() ) ) : ?>
						<!-- New account: confirm email to unlock the registered-reader allowance -->
						<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">✉️</div>
						<h3 class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700;">Confirm Your Email to Keep Reading</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">We sent a confirmation link to <strong><?php echo esc_html( wp_get_current_user()->user_email ); ?></strong>. Click it to unlock your free articles.</p>

						<?php if ( isset( $_GET['ap_error'] ) ) : ?>
							<div class="aeropaywall-alert aeropaywall-alert-error" style="margin-bottom: 15px; font-size: 13px; text-align: left;"><?php echo esc_html( urldecode( $_GET['ap_error'] ) ); ?></div>
						<?php elseif ( isset( $_GET['ap_msg'] ) ) : ?>
							<div class="aeropaywall-alert aeropaywall-alert-success" style="margin-bottom: 15px; font-size: 13px; text-align: left;"><?php echo esc_html( urldecode( $_GET['ap_msg'] ) ); ?></div>
						<?php endif; ?>

						<form action="" method="post" style="width: 100%;">
							<input type="hidden" name="ap_action" value="resend_email_confirmation">
							<?php wp_nonce_field( 'ap_resend_confirmation', 'ap_nonce' ); ?>
							<button type="submit" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff;">Resend Confirmation Email</button>
						</form>

						<div class="aeropaywall-lock-b2b" style="margin-top: 20px; font-size: 13px; color: #64748b;">
							<span>Don't want to wait?</span>
							<a href="<?php echo esc_url( add_query_arg( 'registered_from_paywall', '1', ( $this->find_page_with_shortcode( 'aeropaywall_profile' ) ? get_permalink( $this->find_page_with_shortcode( 'aeropaywall_profile' ) ) : home_url( '/profile' ) ) ) . '#subscribe' ); ?>" style="color: #2563eb; font-weight: 600; text-decoration: none;">Subscribe now</a>
						</div>

					<?php else : 
						$user_id   = get_current_user_id();
						$phone     = get_user_meta( $user_id, '_aeropaywall_phone', true );
						$company   = get_user_meta( $user_id, '_aeropaywall_company', true );
						$user      = wp_get_current_user();
						$last_name = $user ? $user->last_name : '';
						
						if ( empty( $last_name ) || empty( $phone ) || empty( $company ) ) :
					?>
						<!-- Stage 3: Profile Completion Modal -->
						<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">📝</div>
						<h3 class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700;">Complete Your Reader Profile</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">Please provide the following details to proceed and unlock your third free article.</p>

						<?php if ( isset( $_GET['ap_error'] ) ) : ?>
							<div class="aeropaywall-alert aeropaywall-alert-error" style="margin-bottom: 15px; font-size: 13px; text-align: left;"><?php echo esc_html( urldecode( $_GET['ap_error'] ) ); ?></div>
						<?php endif; ?>

						<form action="" method="post" class="aeropaywall-form-embedded" style="text-align: left; width: 100%;">
							<input type="hidden" name="ap_action" value="update_profile_paywall">
							<div class="aeropaywall-field-group" style="margin-bottom: 12px;">
								<label for="ap_last_name" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Last Name</label>
								<input type="text" name="ap_last_name" id="ap_last_name" required placeholder="Doe" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<div class="aeropaywall-field-group" style="margin-bottom: 12px;">
								<label for="ap_phone" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Phone Number</label>
								<input type="tel" name="ap_phone" id="ap_phone" required placeholder="+234 801 234 5678" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<div class="aeropaywall-field-group" style="margin-bottom: 20px;">
								<label for="ap_company" style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Company / Organization</label>
								<input type="text" name="ap_company" id="ap_company" required placeholder="Acme Corp" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #cbd5e1; font-size: 14px;">
							</div>
							<button type="submit" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff;">Update Profile & Continue</button>
						</form>
					<?php else : 
						$profile_page_id = $this->find_page_with_shortcode( 'aeropaywall_profile' );
						$subscribe_url   = $profile_page_id ? get_permalink( $profile_page_id ) : home_url( '/profile' );
						$subscribe_url   = add_query_arg( 'registered_from_paywall', '1', $subscribe_url );
						$subscribe_url  .= '#subscribe';
					?>
						<!-- Stage 4: Paid Subscriptions Lock -->
						<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">⭐</div>
						<h3 class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700;">Subscribe to Continue Reading</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">You have reached your limit of free articles. Please subscribe to a premium plan for unlimited access to all content.</p>
						<a href="<?php echo esc_url( $subscribe_url ); ?>" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff; text-decoration: none; box-sizing: border-box;">View Subscription Plans</a>
					<?php endif; ?>
					<?php endif; ?>

				</div>
			</div>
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
		$stats = get_option( 'aeropaywall_stats', array() );
		$today = date( 'Y-m-d' );

		if ( ! isset( $stats[ $today ] ) ) {
			$stats[ $today ] = array( 'views' => 0, 'blocked' => 0, 'members' => 0, 'guests' => 0 );
		}

		$stats[ $today ]['views']++;
		if ( $is_logged_in ) {
			$stats[ $today ]['members']++;
		} else {
			$stats[ $today ]['guests']++;
		}

		// Keep only the last 30 days of daily stats to avoid option bloat
		if ( count( $stats ) > 30 ) {
			ksort( $stats );
			$stats = array_slice( $stats, -30, null, true );
		}

		update_option( 'aeropaywall_stats', $stats );
	}

	/**
	 * Increment blocked pageview stat.
	 */
	private function increment_blocked_stat() {
		$stats = get_option( 'aeropaywall_stats', array() );
		$today = date( 'Y-m-d' );

		if ( ! isset( $stats[ $today ] ) ) {
			$stats[ $today ] = array( 'views' => 0, 'blocked' => 0, 'members' => 0, 'guests' => 0 );
		}

		$stats[ $today ]['blocked']++;
		update_option( 'aeropaywall_stats', $stats );
	}

	/**
	 * Inject custom CSS custom variables into the document head dynamically based on setting parameters.
	 */
	public function inject_paywall_custom_styles() {
		$settings     = get_option( 'aeropaywall_settings', array() );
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
		<style id="aeropaywall-custom-styles">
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
		<style id="aeropaywall-adblock-styles">
			.adsbygoogle, ins.adsbygoogle, div.google-ads, [class*="google-ad"], [id*="google-ad"] {
				display: none !important;
				visibility: hidden !important;
				opacity: 0 !important;
				height: 0 !important;
				width: 0 !important;
				pointer-events: none !important;
			}
		</style>
		<script id="aeropaywall-adblock-js">
			// Mock window.adsbygoogle early
			window.adsbygoogle = window.adsbygoogle || [];
			window.adsbygoogle.push = function() {
				console.log('[AeroPaywall] Google Ad push intercepted (Premium subscriber active).');
			};
		</script>
		<?php
		endif;
	}

	/**
	 * Render the promotional & announcement modal popup in the footer.
	 */
	public function render_promo_modal() {
		$settings = get_option( 'aeropaywall_settings', array() );
		
		// Determine targeted segment and load appropriate settings
		$enabled    = 0;
		$banner_url = '';
		$text       = '';
		$cta_text   = '';
		$cta_url    = '';
		$segment    = 'guest';

		// Dynamic pricing page locator fallback
		$pricing_url = home_url( '/pricing/' );
		$pricing_page_id = $this->find_page_with_shortcode( 'aeropaywall_pricing' );
		if ( $pricing_page_id ) {
			$pricing_url = get_permalink( $pricing_page_id );
		}

		if ( is_user_logged_in() ) {
			$user_id     = get_current_user_id();
			$expire_date = get_user_meta( $user_id, '_aeropaywall_expire_date', true );
			$b2b_role    = get_user_meta( $user_id, '_aeropaywall_b2b_role', true );
			$b2b_parent  = get_user_meta( $user_id, '_aeropaywall_b2b_parent', true );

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
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		$track_action = isset( $_POST['track_action'] ) ? sanitize_text_field( $_POST['track_action'] ) : '';
		$segment      = isset( $_POST['segment'] ) ? sanitize_text_field( $_POST['segment'] ) : 'guest';

		// Validate segment and track_action
		$valid_segments = array( 'guest', 'free', 'expired', 'about_expire' );
		$valid_actions  = array( 'impression', 'click' );

		if ( in_array( $segment, $valid_segments, true ) && in_array( $track_action, $valid_actions, true ) ) {
			// Retrieve stats
			$stats = get_option( 'aeropaywall_promo_stats', array() );

			// Initialize segment structure if not exists
			if ( ! isset( $stats[ $segment ] ) ) {
				$stats[ $segment ] = array(
					'impressions' => 0,
					'clicks'      => 0,
				);
			}

			// Increment count
			if ( $track_action === 'impression' ) {
				$stats[ $segment ]['impressions']++;
			} elseif ( $track_action === 'click' ) {
				$stats[ $segment ]['clicks']++;
			}

			// Save stats back to option
			update_option( 'aeropaywall_promo_stats', $stats );

			wp_send_json_success( array(
				'segment'      => $segment,
				'track_action' => $track_action,
				'stats'        => $stats[ $segment ]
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
			// 1. Increment clicks
			$discount_stats = get_option( 'aeropaywall_discount_stats', array() );
			if ( ! isset( $discount_stats[ $coupon ] ) ) {
				$discount_stats[ $coupon ] = array(
					'clicks'        => 0,
					'registrations' => 0,
					'subscriptions' => 0,
				);
			}
			$discount_stats[ $coupon ]['clicks']++;
			update_option( 'aeropaywall_discount_stats', $discount_stats );

			// 2. Set cookie valid for 30 days
			setcookie( 'ap_discount_code', $coupon, time() + ( 30 * DAY_IN_SECONDS ), COOKIEPATH, COOKIE_DOMAIN );
		}
	}

	/**
	 * Ensure the article reads tracking table exists.
	 */
	public function ensure_views_table() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aeropaywall_article_reads';
		if ( get_option( 'aeropaywall_reads_schema' ) !== '2' || $wpdb->get_var( "SHOW TABLES LIKE '$table_name'" ) !== $table_name ) {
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
				KEY viewed_at (viewed_at),
				KEY user_ip_viewed (user_ip,viewed_at)
			) $charset_collate;";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );
			update_option( 'aeropaywall_reads_schema', '2' );
		}
	}

	/**
	 * Log an article view to the database for analytics and user journeys.
	 */
	private function log_article_view( $post_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aeropaywall_article_reads';
		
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

		$redirect = wp_get_referer();
		if ( empty( $redirect ) ) {
			$redirect = home_url();
		}

		if ( ! isset( $_POST['ap_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ap_nonce'] ) ), 'ap_guest_register' ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Your session expired. Please try again.' ), $redirect ) );
			exit;
		}

		if ( empty( $first_name ) || empty( $email ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Please fill in both fields.' ), $redirect ) );
			exit;
		}

		if ( self::signup_rate_limited() ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Too many accounts have been created from your network today. Please sign in, or try again tomorrow.' ), $redirect ) );
			exit;
		}

		if ( ! is_email( $email ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Invalid email address.' ), $redirect ) );
			exit;
		}

		if ( email_exists( $email ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Email already registered. Please log in.' ), $redirect ) );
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

		// Update First Name
		wp_update_user( array(
			'ID'         => $user_id,
			'first_name' => $first_name,
			'display_name' => $first_name
		) );

		// Throwaway-account protection: count against the IP's daily cap, and keep the guest
		// allowance until the reader confirms their email address.
		self::record_signup();
		self::start_email_confirmation( $user_id );

		// Migrate guest views to user meta
		$cookie_name = 'aeropaywall_g_views';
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

		// Also count the current post view
		$current_post_id = get_the_ID();
		if ( $current_post_id && ! isset( $views[ $current_post_id ] ) ) {
			$views[ $current_post_id ] = time();
		}

		update_user_meta( $user_id, '_aeropaywall_views', $views );
		update_user_meta( $user_id, '_aeropaywall_views_count', count( $views ) );

		// Set default notification preferences
		$default_prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
		update_user_meta( $user_id, '_aeropaywall_notification_prefs', $default_prefs );

		// Set billing currency default based on timezone
		$selected_currency = 'USD';
		$tz = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : get_option( 'timezone_string' );
		if ( $tz === 'Africa/Lagos' ) {
			$selected_currency = 'NGN';
		}
		if ( PressPaywall_Geo::currency_locked() ) {
			$selected_currency = PressPaywall_Geo::currency();
		}
		update_user_meta( $user_id, '_aeropaywall_billing_currency', $selected_currency );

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

		$redirect = wp_get_referer();
		if ( empty( $redirect ) ) {
			$redirect = home_url();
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

		update_user_meta( $user_id, '_aeropaywall_phone', $phone );
		update_user_meta( $user_id, '_aeropaywall_company', $company );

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
		$html = preg_replace( '/<ins\b[^>]*class=["\'][^"\']*adsbygoogle[^"\']*["\'][^>]*>.*?<\/ins>/is', '<!-- AeroPaywall Blocked Ad -->', $html );
		
		return $html;
	}

	/**
	 * AJAX endpoint to check post access in High-Traffic Cache-Safe Mode.
	 */
	public function ajax_check_high_traffic_access() {
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$post    = $post_id ? get_post( $post_id ) : null;

		// Only published, public, non-password-protected articles can be unlocked here.
		if ( ! $post || $post->post_status !== 'publish' || ! in_array( $post->post_type, array( 'post', 'product' ), true ) || post_password_required( $post ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Post ID.' ) );
		}

		$allowed = current_user_can( 'manage_options' ) || $this->can_view_post( $post_id );

		// Compute view count
		$count = 0;
		if ( is_user_logged_in() ) {
			$user_id = get_current_user_id();
			$views   = get_user_meta( $user_id, '_aeropaywall_views', true );
			if ( is_array( $views ) ) {
				$views = $this->clean_expired_views( $views );
				$count = count( $views );
			}
		} else {
			$cookie_name = 'aeropaywall_g_views';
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
			$views = $this->clean_expired_views( $views );
			$count = count( $views );
		}

		if ( $allowed ) {
			// Record the post view (meter check)
			$this->record_post_view( $post_id );
			$count++; // Account for current recorded view

			wp_send_json_success( array(
				'allowed'       => true,
				'content'       => $this->render_unlocked_content( $post ),
				'views_count'   => $count,
				'is_logged'     => is_user_logged_in() && ! self::is_email_unconfirmed( get_current_user_id() ),
				'is_subscriber' => current_user_can( 'manage_options' ) || $this->is_active_subscriber(),
			) );
		} else {
			// Re-increment blocked stat
			$this->increment_blocked_stat();
			wp_send_json_success( array(
				'allowed'      => false,
				'paywall_html' => $this->render_paywall_lock()
			) );
		}
	}

	/**
	 * Render the articles remaining slide-in notification markup.
	 */
	public function render_slidein_notification_markup() {
		if ( ! is_singular( array( 'post', 'product' ) ) ) {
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

		$settings     = get_option( 'aeropaywall_settings', array() );
		$high_traffic = isset( $settings['high_traffic_mode'] ) ? (int) $settings['high_traffic_mode'] : 0;

		?>
		<div id="aeropaywall-slidein-notification" class="aeropaywall-slidein-box">
			<span class="aeropaywall-slidein-close" onclick="document.getElementById('aeropaywall-slidein-notification').classList.remove('show')">×</span>
			<div class="aeropaywall-slidein-content">
				<span class="slidein-icon">📖</span>
				<p id="aeropaywall-slidein-message">Remaining articles loading...</p>
			</div>
		</div>
		<?php

		if ( ! $high_traffic ) {
			// In standard mode, calculate remaining count and slide it in on load
			$post_id = get_the_ID();
			if ( ! $this->can_view_post( $post_id ) ) {
				return; // Blocked page: lock box handles it, do not show slide-in reminder
			}

			// Calculate count
			$count = 0;
			if ( is_user_logged_in() ) {
				$user_id = get_current_user_id();
				$views   = get_user_meta( $user_id, '_aeropaywall_views', true );
				if ( is_array( $views ) ) {
					$views = $this->clean_expired_views( $views );
					$count = count( $views );
				}
			} else {
				$cookie_name = 'aeropaywall_g_views';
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
				$views = $this->clean_expired_views( $views );
				$count = count( $views );
			}

			// Render inline script to slide in
			$is_logged = is_user_logged_in() ? 'true' : 'false';
			?>
			<script type="text/javascript">
				document.addEventListener('DOMContentLoaded', function() {
					var count = <?php echo (int) $count; ?>;
					var isLogged = <?php echo $is_logged; ?>;
					var msg = '';
					var remaining = 0;

					if (!isLogged) {
						remaining = 2 - count;
						if (remaining === 1) {
							msg = "You have <strong>1 free guest article</strong> remaining this month.";
						} else if (remaining === 0) {
							msg = "Last free guest article! Sign up to unlock more articles.";
						} else {
							msg = "You have <strong>" + remaining + " free articles</strong> remaining.";
						}
					} else {
						remaining = 4 - count;
						if (remaining === 1) {
							msg = "You have <strong>1 free article</strong> remaining this month.";
						} else if (remaining === 0) {
							msg = "Last free article remaining! Subscribe to unlock unlimited access.";
						} else {
							msg = "You have <strong>" + remaining + " free articles</strong> remaining.";
						}
					}

					if (remaining >= 0) {
						setTimeout(function() {
							var box = document.getElementById('aeropaywall-slidein-notification');
							var msgEl = document.getElementById('aeropaywall-slidein-message');
							if (box && msgEl) {
								msgEl.innerHTML = msg;
								box.classList.add('show');
							}
						}, 1500); // Premium delay slide-in
					}
				});
			</script>
			<?php
		}
	}
}

// Backward compatibility class alias
if ( ! class_exists( 'AeroPaywall_Paywall' ) ) {
	class_alias( 'PressPaywall_Paywall', 'AeroPaywall_Paywall' );
}
