<?php
/**
 * AeroPaywall Gateways Core
 * Provides a highly scalable B2C payment framework with Stripe Checkout and PayPal Smart Buttons integrations.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_Gateways {

	/**
	 * Initialize gateways and REST endpoints.
	 */
	public function init() {
		// Register webhook endpoint
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Remember the page a reader set out to subscribe from, to send them back after paying.
		add_action( 'template_redirect', array( __CLASS__, 'remember_return_point' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render_payment_notice' ) );

		// PressPaywall AJAX hooks
		add_action( 'wp_ajax_presspaywall_paypal_complete', array( $this, 'ajax_paypal_complete' ) );
		add_action( 'wp_ajax_presspaywall_paystack_complete', array( $this, 'ajax_paystack_complete' ) );
		add_action( 'wp_ajax_presspaywall_flutterwave_complete', array( $this, 'ajax_flutterwave_complete' ) );
		add_action( 'wp_ajax_presspaywall_save_b2b_upgrade_meta', array( $this, 'ajax_save_b2b_upgrade_meta' ) );
		add_action( 'wp_ajax_presspaywall_validate_coupon', array( $this, 'ajax_validate_coupon' ) );
		add_action( 'wp_ajax_nopriv_presspaywall_validate_coupon', array( $this, 'ajax_validate_coupon' ) );

		// Legacy AJAX hooks (Backward Compatibility)
		add_action( 'wp_ajax_aeropaywall_paypal_complete', array( $this, 'ajax_paypal_complete' ) );
		add_action( 'wp_ajax_aeropaywall_paystack_complete', array( $this, 'ajax_paystack_complete' ) );
		add_action( 'wp_ajax_aeropaywall_flutterwave_complete', array( $this, 'ajax_flutterwave_complete' ) );
		add_action( 'wp_ajax_aeropaywall_save_b2b_upgrade_meta', array( $this, 'ajax_save_b2b_upgrade_meta' ) );
		add_action( 'wp_ajax_aeropaywall_validate_coupon', array( $this, 'ajax_validate_coupon' ) );
		add_action( 'wp_ajax_nopriv_aeropaywall_validate_coupon', array( $this, 'ajax_validate_coupon' ) );
	}

	/**
	 * Validate and get discounted price based on coupon.
	 */
	public static function get_discounted_price( $original_price, $coupon_code ) {
		if ( empty( $coupon_code ) ) {
			return $original_price;
		}
		$coupon_code = strtoupper( trim( $coupon_code ) );
		$discounts = get_option( 'aeropaywall_discounts', array() );
		if ( isset( $discounts[ $coupon_code ] ) ) {
			$discount = $discounts[ $coupon_code ];
			// Check status
			if ( isset( $discount['status'] ) && $discount['status'] !== 'active' ) {
				return $original_price;
			}
			// Check expiry
			if ( ! empty( $discount['expiry'] ) ) {
				$expiry_time = strtotime( $discount['expiry'] . ' 23:59:59' );
				if ( $expiry_time && time() > $expiry_time ) {
					return $original_price;
				}
			}
			// Apply discount
			if ( $discount['type'] === 'percentage' ) {
				$discount_amount = $original_price * ( (float) $discount['value'] / 100 );
				return max( 0.0, $original_price - $discount_amount );
			} elseif ( $discount['type'] === 'fixed' ) {
				return max( 0.0, $original_price - (float) $discount['value'] );
			}
		}
		return $original_price;
	}

	/**
	 * Accept only the currencies the plugin prices in. Returns '' for anything else.
	 */
	public static function normalize_currency( $currency ) {
		$currency = strtoupper( trim( (string) $currency ) );
		return in_array( $currency, array( 'USD', 'NGN' ), true ) ? $currency : '';
	}

	/**
	 * Seats for the next corporate checkout: the pending request if there is one, else the current seats.
	 */
	public static function get_checkout_seats( $user_id ) {
		$seats = (int) get_user_meta( $user_id, '_aeropaywall_b2b_pending_seats', true );
		if ( $seats < 1 ) {
			$seats = (int) get_user_meta( $user_id, '_aeropaywall_b2b_seats', true );
		}
		return max( 1, $seats );
	}

	/**
	 * Record what a user asked for in a corporate upgrade. Grants nothing by itself:
	 * the seats and domains only take effect in activate_subscriber() after a confirmed payment.
	 */
	public static function store_pending_b2b( $user_id, $company, $raw_domains, $seats ) {
		$domains = array();
		foreach ( explode( ',', (string) $raw_domains ) as $domain ) {
			$domain = strtolower( trim( $domain ) );
			if ( $domain !== '' ) {
				$domains[] = $domain;
			}
		}

		update_user_meta( $user_id, '_aeropaywall_company', $company );
		update_user_meta( $user_id, '_aeropaywall_b2b_pending_seats', max( 1, (int) $seats ) );
		update_user_meta( $user_id, '_aeropaywall_b2b_pending_domains', $domains );
	}

	/**
	 * Server-side price and expiry for a plan. This is the only place plan prices are decided;
	 * every gateway confirmation checks the collected amount against it.
	 *
	 * @param int      $user_id   User buying the plan (used for corporate seat count).
	 * @param string   $plan_tier monthly|quarterly|biannually|annually|lifetime|b2b|custom_N.
	 * @param string   $currency  USD or NGN.
	 * @param string   $coupon    Optional coupon code.
	 * @param int|null $seats     Corporate seats; null means use the user's pending/current seats.
	 * @return array|WP_Error { price: float, expire_ts: int, seats: int (0 for non-corporate plans) }
	 */
	public static function resolve_plan( $user_id, $plan_tier, $currency, $coupon = '', $seats = null ) {
		$settings  = get_option( 'aeropaywall_settings', array() );
		$is_ngn    = ( $currency === 'NGN' );
		$b2b_seats = 0;

		if ( strpos( $plan_tier, 'custom_' ) === 0 ) {
			$custom_idx   = (int) substr( $plan_tier, 7 );
			$custom_plans = isset( $settings['custom_plans'] ) && is_array( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
			if ( ! isset( $custom_plans[ $custom_idx ] ) ) {
				return new WP_Error( 'invalid_plan', 'The selected plan is no longer available.' );
			}
			$cplan     = $custom_plans[ $custom_idx ];
			$price     = $is_ngn
				? ( isset( $cplan['price_ngn'] ) ? (float) $cplan['price_ngn'] : (float) $cplan['price_usd'] * 1500 )
				: (float) $cplan['price_usd'];
			$days      = max( 1, isset( $cplan['days'] ) ? (int) $cplan['days'] : 30 );
			$expire_ts = time() + ( $days * DAY_IN_SECONDS );
		} elseif ( $plan_tier === 'b2b' ) {
			$b2b_seats = ( $seats === null ) ? self::get_checkout_seats( $user_id ) : max( 1, (int) $seats );
			$per_seat  = $is_ngn
				? ( isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0 )
				: ( isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99 );
			$threshold = isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10;
			$disc_low  = isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 5;
			$disc_high = isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 10;

			// Same formula as the checkout calculator shown to the buyer.
			$discount  = ( $b2b_seats >= $threshold ) ? $disc_high : $disc_low;
			$price     = $per_seat * ( 1 - ( $discount / 100 ) ) * $b2b_seats;
			$days      = max( 1, isset( $settings['b2b_subscription_duration'] ) ? (int) $settings['b2b_subscription_duration'] : 365 );
			$expire_ts = time() + ( $days * DAY_IN_SECONDS );
		} else {
			// tier => [ default USD, default NGN, days (0 = lifetime) ]
			$tiers = array(
				'monthly'    => array( 9.99, 7999.0, 30 ),
				'quarterly'  => array( 24.99, 19999.0, 90 ),
				'biannually' => array( 44.99, 35999.0, 182 ),
				'annually'   => array( 79.99, 59999.0, 365 ),
				'lifetime'   => array( 199.99, 149999.0, 0 ),
			);
			if ( ! isset( $tiers[ $plan_tier ] ) ) {
				return new WP_Error( 'invalid_plan', 'The selected plan is not available.' );
			}
			list( $usd_default, $ngn_default, $days ) = $tiers[ $plan_tier ];
			$price_key = ( $is_ngn ? 'b2c_ngn_price_' : 'b2c_price_' ) . $plan_tier;
			$price     = isset( $settings[ $price_key ] ) ? (float) $settings[ $price_key ] : ( $is_ngn ? $ngn_default : $usd_default );
			$expire_ts = $days ? time() + ( $days * DAY_IN_SECONDS ) : 9999999999; // Lifetime: year 2286.
		}

		if ( $coupon !== '' ) {
			$price = self::get_discounted_price( $price, $coupon );
		}

		return array(
			'price'     => round( (float) $price, 2 ),
			'expire_ts' => $expire_ts,
			'seats'     => $b2b_seats,
		);
	}

	/**
	 * Whether the amount collected covers the expected price (compared in minor units,
	 * with one unit of slack for the browser's floating-point rounding).
	 */
	private static function amount_covers( $paid, $expected ) {
		return (int) round( (float) $paid * 100 ) + 1 >= (int) round( (float) $expected * 100 );
	}

	/**
	 * Atomically mark a gateway transaction as used. Returns false if it was already used,
	 * so one payment can never activate more than one subscription.
	 */
	private static function claim_transaction( $gateway, $txn_id, $user_id ) {
		global $wpdb;
		$key      = 'aeropaywall_txn_' . md5( $gateway . '|' . $txn_id );
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$key,
				(string) $user_id
			)
		);
		return 1 === (int) $inserted;
	}

	/** User a transaction was applied to, or 0. */
	private static function transaction_owner( $gateway, $txn_id ) {
		global $wpdb;
		$key = 'aeropaywall_txn_' . md5( $gateway . '|' . $txn_id );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
	}

	/**
	 * Turn a paid corporate checkout into an active corporate account: apply the seats and
	 * domains that were paid for and grant the admin role.
	 */
	private static function finalize_b2b_admin( $user_id, $seats ) {
		$seats = $seats > 0 ? (int) $seats : self::get_checkout_seats( $user_id );
		update_user_meta( $user_id, '_aeropaywall_b2b_seats', $seats );

		// Of the requested domains, only the admin's own company email domain is accepted.
		// Existing domains (e.g. added by site staff) are kept across renewals.
		$domains = get_user_meta( $user_id, '_aeropaywall_b2b_domains', true );
		$domains = is_array( $domains ) ? $domains : array();
		$pending = get_user_meta( $user_id, '_aeropaywall_b2b_pending_domains', true );
		$own     = PressPaywall_B2B::self_service_domain( $user_id );
		if ( $own !== '' && is_array( $pending ) && in_array( $own, $pending, true ) && ! in_array( $own, $domains, true ) ) {
			$domains[] = $own;
		}
		update_user_meta( $user_id, '_aeropaywall_b2b_domains', $domains );

		if ( ! is_array( get_user_meta( $user_id, '_aeropaywall_b2b_invites', true ) ) ) {
			update_user_meta( $user_id, '_aeropaywall_b2b_invites', array() );
		}

		update_user_meta( $user_id, '_aeropaywall_b2b_role', 'admin' );
		delete_user_meta( $user_id, '_aeropaywall_b2b_pending_seats' );
		delete_user_meta( $user_id, '_aeropaywall_b2b_pending_domains' );
	}

	/**
	 * AJAX endpoint: validate coupon code and return pricing adjustment.
	 */
	public function ajax_validate_coupon() {
		// Nonce check
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		$coupon = isset( $_POST['coupon'] ) ? strtoupper( sanitize_text_field( $_POST['coupon'] ) ) : '';
		$tier   = isset( $_POST['tier'] ) ? sanitize_key( $_POST['tier'] ) : 'monthly';
		
		if ( empty( $coupon ) ) {
			wp_send_json_error( array( 'message' => 'Please enter a coupon code.' ) );
		}
		
		$discounts = get_option( 'aeropaywall_discounts', array() );
		if ( ! isset( $discounts[ $coupon ] ) ) {
			wp_send_json_error( array( 'message' => 'Invalid coupon code.' ) );
		}
		
		$discount = $discounts[ $coupon ];
		if ( isset( $discount['status'] ) && $discount['status'] !== 'active' ) {
			wp_send_json_error( array( 'message' => 'This coupon has been disabled.' ) );
		}
		
		if ( ! empty( $discount['expiry'] ) ) {
			$expiry_time = strtotime( $discount['expiry'] . ' 23:59:59' );
			if ( $expiry_time && time() > $expiry_time ) {
				wp_send_json_error( array( 'message' => 'This coupon has expired.' ) );
			}
		}
		
		// Determine the original price of the selected tier
		$settings = get_option( 'aeropaywall_settings', array() );
		
		$currency  = isset( $_POST['currency'] ) ? strtoupper( sanitize_key( $_POST['currency'] ) ) : '';
		if ( empty( $currency ) ) {
			if ( is_user_logged_in() ) {
				$currency = get_user_meta( get_current_user_id(), '_aeropaywall_billing_currency', true );
			}
		}
		if ( empty( $currency ) ) {
			$currency = isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD';
		}
		$is_ngn = ( strtoupper( $currency ) === 'NGN' );

		$price = $is_ngn ? 7999.0 : 9.99;
		if ( $tier === 'b2b' ) {
			$price = $is_ngn
				? ( isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0 )
				: ( isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99 );
		} elseif ( strpos( $tier, 'custom_' ) === 0 ) {
			$custom_idx = (int) str_replace( 'custom_', '', $tier );
			$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
			if ( isset( $custom_plans[ $custom_idx ] ) ) {
				$cplan = $custom_plans[ $custom_idx ];
				$price = $is_ngn
					? ( isset( $cplan['price_ngn'] ) ? (float) $cplan['price_ngn'] : (float) $cplan['price_usd'] * 1500 )
					: (float) $cplan['price_usd'];
			}
		} else {
			$price_key = $is_ngn ? 'b2c_ngn_price_' . $tier : 'b2c_price_' . $tier;
			$price = isset( $settings[ $price_key ] ) ? (float) $settings[ $price_key ] : ( $is_ngn ? 7999.0 : 9.99 );
		}
		
		// Calculate discounted price
		$discounted_price = self::get_discounted_price( $price, $coupon );
		$label = $discount['type'] === 'percentage' 
			? '-' . $discount['value'] . '%' 
			: ( $is_ngn ? '-₦' . number_format( $discount['value'] ) : '-$' . number_format( $discount['value'], 2 ) );
		
		// Update the session cookie
		setcookie( 'ap_discount_code', $coupon, time() + ( 30 * DAY_IN_SECONDS ), COOKIEPATH, COOKIE_DOMAIN );
		
		wp_send_json_success( array(
			'message'          => 'Coupon applied successfully!',
			'discount_label'   => $label,
			'original_price'   => number_format( $price, 2, '.', '' ),
			'discounted_price' => number_format( $discounted_price, 2, '.', '' ),
		) );
	}

	/**
	 * Register REST routes for payment webhooks.
	 */
	public function register_rest_routes() {
		register_rest_route(
			'aeropaywall/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_gateway_webhook' ),
				'permission_callback' => '__return_true', // Validation performed in callback
			)
		);
		register_rest_route(
			'aeropaywall/v1',
			'/paystack-webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_paystack_webhook' ),
				'permission_callback' => '__return_true', // Paystack signs each request; checked in the callback.
			)
		);
	}

	/** Cookie holding the page to return to after a successful payment. */
	const RETURN_COOKIE = 'ap_return_to';

	/** Pages that are part of signing up and paying, never a place to "return" to. */
	private static function is_account_page( $post_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || 'page' !== $post->post_type ) {
			return false;
		}
		if ( preg_match( '/\[(?:presspaywall|aeropaywall)_(?:signup|login|pricing|profile|b2b)\b/i', (string) $post->post_content ) ) {
			return true;
		}
		$slugs = (array) apply_filters( 'presspaywall_account_page_slugs', array( 'signup', 'login', 'pricing', 'profile', 'logout', 'b2b-dashboard' ) );
		return in_array( $post->post_name, $slugs, true );
	}

	private static function is_account_url( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( false !== strpos( $path, '/wp-login.php' ) || false !== strpos( $path, '/wp-admin' ) || false !== strpos( $path, '/wp-json' ) ) {
			return true;
		}
		return self::is_account_page( url_to_postid( $url ) );
	}

	/** Query arguments that belong to one visit (messages, checkout state) and are dropped from a return URL. */
	private static function strip_transient_args( $url ) {
		return remove_query_arg( array( 'ap_msg', 'ap_error', 'ap_payment', 'ap_src', 'registration_success', 'registered_from_paywall', 'payment', 'gateway', 'action' ), $url );
	}

	/**
	 * On the sign-up, sign-in, pricing and account pages: remember where the reader came from
	 * (the article named by ?ap_src=, else the page that linked here) for two hours.
	 * Moving between those pages keeps the original place.
	 */
	public static function remember_return_point() {
		if ( ! is_page() || ! self::is_account_page( get_queried_object_id() ) || headers_sent() ) {
			return;
		}

		$url = '';
		$src = isset( $_GET['ap_src'] ) ? absint( $_GET['ap_src'] ) : 0;
		if ( $src && 'publish' === get_post_status( $src ) && is_post_publicly_viewable( $src ) ) {
			$url = get_permalink( $src );
		} elseif ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			$ref = wp_validate_redirect( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), '' );
			if ( $ref && ! self::is_account_url( $ref ) ) {
				$url = $ref;
			}
		}
		if ( ! $url ) {
			return;
		}

		$url = self::strip_transient_args( $url );
		setcookie(
			self::RETURN_COOKIE,
			$url,
			array(
				'expires'  => time() + 2 * HOUR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::RETURN_COOKIE ] = $url;
	}

	/**
	 * Where to send a reader whose payment just succeeded: the page they subscribed from, marked
	 * with ?ap_payment=success. '' when nothing was remembered (the checkout page then reloads).
	 * Forgets the remembered page, so it is used once.
	 */
	public static function consume_return_url() {
		$url = isset( $_COOKIE[ self::RETURN_COOKIE ] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_COOKIE[ self::RETURN_COOKIE ] ) ), '' ) : '';
		if ( isset( $_COOKIE[ self::RETURN_COOKIE ] ) && ! headers_sent() ) {
			setcookie( self::RETURN_COOKIE, '', array( 'expires' => time() - HOUR_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		}
		unset( $_COOKIE[ self::RETURN_COOKIE ] );
		if ( ! $url || self::is_account_url( $url ) ) {
			return '';
		}
		return add_query_arg( 'ap_payment', 'success', self::strip_transient_args( $url ) );
	}

	/**
	 * Confirmation shown on the page a reader returns to after paying. Themes that show their
	 * own can turn it off with the presspaywall_show_payment_notice filter.
	 */
	public static function render_payment_notice() {
		if ( ! isset( $_GET['ap_payment'] ) || 'success' !== $_GET['ap_payment'] || ! is_user_logged_in() ) {
			return;
		}
		if ( ! apply_filters( 'presspaywall_show_payment_notice', true ) ) {
			return;
		}
		?>
		<div class="ap-payment-notice" role="status" style="position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:99999;max-width:calc(100% - 32px);padding:12px 20px;border-radius:8px;background:#0f172a;color:#fff;font:500 15px/1.4 system-ui,sans-serif;box-shadow:0 8px 24px rgba(15,23,42,.25);">
			Payment successful. Your subscription is active.
		</div>
		<script>setTimeout(function(){var n=document.querySelector('.ap-payment-notice');if(n){n.remove();}},6000);</script>
		<?php
	}

	/**
	 * Signed checkout details for a payment that may be confirmed by webhook (with no browser
	 * session): who is paying and the country they were in. Valid for 7 days.
	 */
	public static function checkout_context( $user_id ) {
		$payload = (int) $user_id . '|' . PressPaywall_Geo::visitor_country() . '|' . time();
		return $payload . '|' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/** @return array{user_id:int,country:string}|null */
	private static function read_checkout_context( $token ) {
		$parts = explode( '|', (string) $token );
		if ( 4 !== count( $parts ) ) {
			return null;
		}
		list( $uid, $country, $ts, $sig ) = $parts;
		if ( ! hash_equals( hash_hmac( 'sha256', $uid . '|' . $country . '|' . $ts, wp_salt( 'auth' ) ), $sig ) ) {
			return null;
		}
		if ( (int) $ts < time() - 7 * DAY_IN_SECONDS ) {
			return null;
		}
		return array( 'user_id' => (int) $uid, 'country' => (string) $country );
	}

	/**
	 * Unified subscriber activation method.
	 */
	public static function activate_subscriber( $user_id, $expire_timestamp, $gateway, $subscription_id, $price = 9.99, $b2b_seats = 0 ) {
		update_user_meta( $user_id, '_aeropaywall_expire_date', $expire_timestamp );
		update_user_meta( $user_id, '_aeropaywall_subscription_status', 'active' );
		update_user_meta( $user_id, '_aeropaywall_subscription_gateway', $gateway );
		update_user_meta( $user_id, '_aeropaywall_subscription_id', $subscription_id );
		update_user_meta( $user_id, '_aeropaywall_subscription_start_date', time() );

		// Clear reminder flags for new subscription cycle
		delete_user_meta( $user_id, '_aeropaywall_sent_30d_reminder' );
		delete_user_meta( $user_id, '_aeropaywall_sent_14d_reminder' );
		delete_user_meta( $user_id, '_aeropaywall_sent_7d_reminder' );
		delete_user_meta( $user_id, '_aeropaywall_sent_3d_reminder' );
		delete_user_meta( $user_id, '_aeropaywall_sent_1d_reminder' );
		delete_user_meta( $user_id, '_aeropaywall_sent_expired_email' );

		// Log the subscription event in the history log
		$history = get_user_meta( $user_id, '_aeropaywall_subscription_history', true );
		if ( ! is_array( $history ) ) {
			$history = array();
		}
		$plan_tier = get_user_meta( $user_id, '_aeropaywall_plan_tier', true ) ?: 'monthly';
		$currency  = get_user_meta( $user_id, '_aeropaywall_billing_currency', true ) ?: 'USD';

		// Corporate access is granted here, and only here, after a confirmed payment.
		if ( $plan_tier === 'b2b' ) {
			self::finalize_b2b_admin( $user_id, (int) $b2b_seats );
		}

		$history[] = array(
			'timestamp'       => time(),
			'gateway'         => $gateway,
			'subscription_id' => $subscription_id,
			'price'           => $price,
			'currency'        => $currency,
			'plan_tier'       => $plan_tier,
			'expire_date'     => $expire_timestamp
		);
		update_user_meta( $user_id, '_aeropaywall_subscription_history', $history );

		// Track article subscription source conversion
		$src_post_id = get_user_meta( $user_id, '_aeropaywall_reg_src_post', true );
		if ( $src_post_id ) {
			$stats = get_option( 'aeropaywall_article_conversions', array() );
			if ( ! isset( $stats[ $src_post_id ] ) ) {
				$stats[ $src_post_id ] = array(
					'title'         => get_post_field( 'post_title', $src_post_id ),
					'registrations' => 0,
					'subscriptions' => 0,
				);
			}
			$stats[ $src_post_id ]['subscriptions']++;
			update_option( 'aeropaywall_article_conversions', $stats );
		}

		// Track discount link conversion
		$coupon = get_user_meta( $user_id, '_aeropaywall_discount_code', true );
		if ( ! empty( $coupon ) ) {
			$discount_stats = get_option( 'aeropaywall_discount_stats', array() );
			if ( isset( $discount_stats[ $coupon ] ) ) {
				$discount_stats[ $coupon ]['subscriptions']++;
				update_option( 'aeropaywall_discount_stats', $discount_stats );
			}
		}

		// Fire subscription activated hooks (triggers invoice emails)
		do_action( 'aeropaywall_subscription_activated', $user_id, $expire_timestamp, $gateway, $subscription_id );

		// Update financial logs for dashboard
		self::log_revenue( $gateway, $price );
	}

	/**
	 * Record successful transactions for analytics dashboard.
	 */
	private static function log_revenue( $gateway, $price ) {
		$billing_stats = get_option( 'aeropaywall_billing_stats', array() );
		$today         = date( 'Y-m-d' );

		if ( ! isset( $billing_stats[ $today ] ) ) {
			$billing_stats[ $today ] = array( 'revenue' => 0.0, 'stripe' => 0, 'paypal' => 0 );
		}

		$billing_stats[ $today ]['revenue'] += $price;

		if ( $gateway === 'stripe' ) {
			$billing_stats[ $today ]['stripe']++;
		} elseif ( $gateway === 'paypal' ) {
			$billing_stats[ $today ]['paypal']++;
		}

		// Keep only last 30 days
		if ( count( $billing_stats ) > 30 ) {
			ksort( $billing_stats );
			$billing_stats = array_slice( $billing_stats, -30, null, true );
		}

		update_option( 'aeropaywall_billing_stats', $billing_stats );
	}

	/**
	 * Process payment redirects (Specifically Stripe Checkout Session creator).
	 */
	public function process_stripe_checkout( $user_id, $plan_tier = 'monthly', $coupon = '' ) {
		$settings = get_option( 'aeropaywall_settings', array() );
		$sec_key  = isset( $settings['stripe_secret_key'] ) ? trim( $settings['stripe_secret_key'] ) : '';
		
		if ( empty( $sec_key ) ) {
			return new WP_Error( 'stripe_error', 'Stripe payment gateway is not fully configured by administrator.' );
		}

		$currency = get_user_meta( $user_id, '_aeropaywall_billing_currency', true );
		if ( empty( $currency ) ) {
			$currency = isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD';
		}
		if ( PressPaywall_Geo::currency_locked() ) {
			$currency = PressPaywall_Geo::currency(); // Charge in the visitor's geo currency.
			update_user_meta( $user_id, '_aeropaywall_billing_currency', $currency );
		}
		$currency = strtolower( $currency );
		$is_ngn   = ( $currency === 'ngn' );

		// Refuse plans the webhook would not recognise, so nobody is charged for nothing.
		$resolved = self::resolve_plan( $user_id, $plan_tier, strtoupper( $currency ), $coupon );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		// Map pricing tier settings
		$price = 9.99;
		$interval = 'month';
		$interval_count = 1;
		$mode = 'subscription';
		$product_name = 'AeroPaywall Monthly Premium';

		if ( strpos( $plan_tier, 'custom_' ) === 0 ) {
			$custom_idx = (int) str_replace( 'custom_', '', $plan_tier );
			$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
			if ( isset( $custom_plans[ $custom_idx ] ) ) {
				$cplan = $custom_plans[ $custom_idx ];
				$price = $is_ngn 
					? ( isset( $cplan['price_ngn'] ) ? (float) $cplan['price_ngn'] : (float) $cplan['price_usd'] * 1500 )
					: (float) $cplan['price_usd'];
				$interval_count = (int) $cplan['days'];
				$interval = 'day';
				$mode = 'payment'; // One-time charge mode
				$product_name = esc_html( $cplan['name'] );
			}
		} else {
			switch ( $plan_tier ) {
				case 'b2b':
					$b2b_price = $is_ngn 
						? ( isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0 )
						: ( isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99 );
					
					$seats = self::get_checkout_seats( $user_id );

					$threshold = isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10;
					$disc_low  = isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 5;
					$disc_high = isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 10;

					$discount_percent = ( $seats >= $threshold ) ? $disc_high : $disc_low;
					$price_per_seat   = $b2b_price * ( 1 - ( $discount_percent / 100 ) );
					$price            = $price_per_seat * $seats;

					$interval = 'year';
					$product_name = 'AeroPaywall Corporate B2B - ' . $seats . ' Seats';
					break;
				case 'quarterly':
					$price = $is_ngn 
						? ( isset( $settings['b2c_ngn_price_quarterly'] ) ? (float) $settings['b2c_ngn_price_quarterly'] : 19999.0 )
						: ( isset( $settings['b2c_price_quarterly'] ) ? (float) $settings['b2c_price_quarterly'] : 24.99 );
					$interval_count = 3;
					$product_name = 'AeroPaywall Quarterly Premium';
					break;
				case 'biannually':
					$price = $is_ngn 
						? ( isset( $settings['b2c_ngn_price_biannually'] ) ? (float) $settings['b2c_ngn_price_biannually'] : 35999.0 )
						: ( isset( $settings['b2c_price_biannually'] ) ? (float) $settings['b2c_price_biannually'] : 44.99 );
					$interval_count = 6;
					$product_name = 'AeroPaywall Semi-Annual Premium';
					break;
				case 'annually':
					$price = $is_ngn 
						? ( isset( $settings['b2c_ngn_price_annually'] ) ? (float) $settings['b2c_ngn_price_annually'] : 59999.0 )
						: ( isset( $settings['b2c_price_annually'] ) ? (float) $settings['b2c_price_annually'] : 79.99 );
					$interval = 'year';
					$product_name = 'AeroPaywall Annual Premium';
					break;
				case 'lifetime':
					$price = $is_ngn 
						? ( isset( $settings['b2c_ngn_price_lifetime'] ) ? (float) $settings['b2c_ngn_price_lifetime'] : 149999.0 )
						: ( isset( $settings['b2c_price_lifetime'] ) ? (float) $settings['b2c_price_lifetime'] : 199.99 );
					$mode = 'payment'; // One-time charge mode
					$product_name = 'AeroPaywall Lifetime Premium';
					break;
				case 'monthly':
				default:
					$price = $is_ngn 
						? ( isset( $settings['b2c_ngn_price_monthly'] ) ? (float) $settings['b2c_ngn_price_monthly'] : 7999.0 )
						: ( isset( $settings['b2c_price_monthly'] ) ? (float) $settings['b2c_price_monthly'] : 9.99 );
					$product_name = 'AeroPaywall Monthly Premium';
					break;
			}
		}

		// Apply coupon discount if set
		if ( ! empty( $coupon ) ) {
			$price = self::get_discounted_price( $price, $coupon );
			// Tag user meta so checkout success hooks retrieve it
			update_user_meta( $user_id, '_aeropaywall_discount_code', $coupon );
		}

		$user       = get_userdata( $user_id );
		$profile_id = $this->find_page_with_shortcode( 'aeropaywall_profile' );
		$profile_url = $profile_id ? get_permalink( $profile_id ) : home_url();

		$success_url = add_query_arg( array( 'payment' => 'success', 'gateway' => 'stripe' ), $profile_url );
		$cancel_url  = add_query_arg( array( 'payment' => 'cancel' ), $profile_url );

		// Format direct POST payload for Stripe Checkout session REST endpoint
		$body = array(
			'success_url'          => $success_url,
			'cancel_url'           => $cancel_url,
			'mode'                 => $mode,
			'customer_email'       => $user->user_email,
			'payment_method_types[0]' => 'card',
			'line_items[0][price_data][currency]'              => $currency,
			'line_items[0][price_data][product_data][name]'    => $product_name,
			'line_items[0][price_data][product_data][description]' => 'Full access bypass for metered article limit.',
			'line_items[0][price_data][unit_amount]'           => round( $price * 100 ),
			'line_items[0][quantity]'                          => 1,
			'metadata[user_id]'    => $user_id,
			'metadata[plan_tier]'  => $plan_tier,
		);
		if ( ! empty( $coupon ) ) {
			$body['metadata[coupon_code]'] = $coupon;
		}
		if ( $plan_tier === 'b2b' ) {
			// Lock the seat count that is being paid for; the webhook applies exactly this.
			$body['metadata[b2b_seats]'] = self::get_checkout_seats( $user_id );
		}
		if ( $mode === 'subscription' ) {
			// Copied onto the Stripe subscription, so renewal invoices identify the subscriber.
			$body['subscription_data[metadata][user_id]']   = $user_id;
			$body['subscription_data[metadata][plan_tier]'] = $plan_tier;
		}

		// If it's a subscription mode, we set the recurring parameters
		if ( $mode === 'subscription' ) {
			$body['line_items[0][price_data][recurring][interval]'] = $interval;
			if ( $interval_count > 1 ) {
				$body['line_items[0][price_data][recurring][interval_count]'] = $interval_count;
			}
		}

		// Core WP Remote POST helper
		$response = wp_remote_post(
			'https://api.stripe.com/v1/checkout/sessions',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $sec_key,
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => $body,
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$res_body = wp_remote_retrieve_body( $response );
		$data     = json_decode( $res_body, true );

		if ( isset( $data['error'] ) ) {
			return new WP_Error( 'stripe_api_error', $data['error']['message'] );
		}

		if ( ! empty( $data['url'] ) ) {
			return $data['url']; // Returns redirect Stripe URL
		}

		return new WP_Error( 'stripe_unknown', 'Failed to generate Stripe Checkout Session.' );
	}

	/**
	 * Generate a Stripe Billing Customer Portal redirection session.
	 */
	public function process_stripe_portal( $user_id ) {
		$settings = get_option( 'aeropaywall_settings', array() );
		$sec_key  = isset( $settings['stripe_secret_key'] ) ? trim( $settings['stripe_secret_key'] ) : '';
		$customer_id = get_user_meta( $user_id, '_aeropaywall_stripe_customer_id', true );

		if ( empty( $sec_key ) ) {
			return new WP_Error( 'stripe_error', 'Stripe gateway is not fully configured.' );
		}

		if ( empty( $customer_id ) ) {
			return new WP_Error( 'stripe_error', 'No Stripe Customer associated with your account yet.' );
		}

		$profile_id = $this->find_page_with_shortcode( 'aeropaywall_profile' );
		$return_url = $profile_id ? get_permalink( $profile_id ) : home_url();

		$response = wp_remote_post(
			'https://api.stripe.com/v1/billing_portal/sessions',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $sec_key,
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => array(
					'customer'   => $customer_id,
					'return_url' => $return_url,
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$res_body = wp_remote_retrieve_body( $response );
		$data     = json_decode( $res_body, true );

		if ( isset( $data['error'] ) ) {
			return new WP_Error( 'stripe_api_error', $data['error']['message'] );
		}

		if ( ! empty( $data['url'] ) ) {
			return $data['url'];
		}

		return new WP_Error( 'stripe_unknown', 'Failed to generate Stripe Portal Session.' );
	}


	/**
	 * Stripe charges a renewal at the end of each period and may retry a failed card for a few days.
	 * Recurring subscribers keep access this long past the paid period so a slightly late webhook
	 * or a retry doesn't lock them out.
	 */
	const STRIPE_RENEWAL_GRACE = 2 * DAY_IN_SECONDS;

	/**
	 * Extend an existing subscriber after a recurring payment. Unlike activate_subscriber() this
	 * does not re-run first-purchase work (conversion stats, corporate seat/domain setup).
	 */
	public static function renew_subscriber( $user_id, $expire_timestamp, $gateway, $subscription_id, $invoice_id, $price, $currency ) {
		$expire = max( (int) get_user_meta( $user_id, '_aeropaywall_expire_date', true ), (int) $expire_timestamp );

		update_user_meta( $user_id, '_aeropaywall_expire_date', $expire );
		update_user_meta( $user_id, '_aeropaywall_subscription_status', 'active' );

		// New period: reminder emails can go out again before the next renewal.
		foreach ( array( '30d', '14d', '7d', '3d', '1d' ) as $when ) {
			delete_user_meta( $user_id, "_aeropaywall_sent_{$when}_reminder" );
		}
		delete_user_meta( $user_id, '_aeropaywall_sent_expired_email' );

		$history = get_user_meta( $user_id, '_aeropaywall_subscription_history', true );
		$history = is_array( $history ) ? $history : array();
		$history[] = array(
			'timestamp'       => time(),
			'gateway'         => $gateway,
			'subscription_id' => $subscription_id,
			'invoice_id'      => $invoice_id,
			'price'           => $price,
			'currency'        => $currency,
			'plan_tier'       => get_user_meta( $user_id, '_aeropaywall_plan_tier', true ) ?: 'monthly',
			'expire_date'     => $expire,
			'type'            => 'renewal',
		);
		update_user_meta( $user_id, '_aeropaywall_subscription_history', $history );

		self::log_revenue( $gateway, $price );

		do_action( 'aeropaywall_subscription_renewed', $user_id, $expire, $gateway, $subscription_id, $invoice_id );
		// Sends the payment receipt email.
		do_action( 'aeropaywall_subscription_activated', $user_id, $expire, $gateway, $subscription_id );
	}

	/**
	 * Which user a Stripe subscription belongs to: the user_id stored on the subscription at
	 * checkout (trustworthy: the webhook is signed), else the user whose saved subscription ID matches.
	 */
	private static function find_stripe_subscriber( $subscription_id, $metadata ) {
		$user_id = is_array( $metadata ) && isset( $metadata['user_id'] ) ? (int) $metadata['user_id'] : 0;
		if ( $user_id && get_userdata( $user_id ) ) {
			return $user_id;
		}
		if ( $subscription_id === '' ) {
			return 0;
		}
		$users = get_users( array(
			'meta_key'   => '_aeropaywall_subscription_id',
			'meta_value' => $subscription_id,
			'number'     => 1,
			'fields'     => 'ID',
		) );
		return $users ? (int) $users[0] : 0;
	}

	/**
	 * invoice.paid / invoice.payment_succeeded: a subscription renewed. Extend access to the end of
	 * the period just paid for. The first invoice is handled by checkout.session.completed.
	 */
	private function handle_stripe_invoice_paid( $invoice ) {
		$invoice_id = isset( $invoice['id'] ) ? sanitize_text_field( $invoice['id'] ) : '';

		// Stripe API versions differ on where the subscription lives on an invoice.
		$sub_details = array();
		if ( isset( $invoice['parent']['subscription_details'] ) && is_array( $invoice['parent']['subscription_details'] ) ) {
			$sub_details = $invoice['parent']['subscription_details'];
		} elseif ( isset( $invoice['subscription_details'] ) && is_array( $invoice['subscription_details'] ) ) {
			$sub_details = $invoice['subscription_details'];
		}
		$sub_id = isset( $invoice['subscription'] ) ? $invoice['subscription'] : ( isset( $sub_details['subscription'] ) ? $sub_details['subscription'] : '' );
		if ( is_array( $sub_id ) ) {
			$sub_id = isset( $sub_id['id'] ) ? $sub_id['id'] : '';
		}
		$sub_id = sanitize_text_field( (string) $sub_id );

		if ( $invoice_id === '' || $sub_id === '' ) {
			return new WP_REST_Response( array( 'status' => 'not_a_subscription_invoice' ), 200 );
		}

		if ( isset( $invoice['billing_reason'] ) && $invoice['billing_reason'] === 'subscription_create' ) {
			return new WP_REST_Response( array( 'status' => 'handled_by_checkout' ), 200 );
		}

		$user_id = self::find_stripe_subscriber( $sub_id, isset( $sub_details['metadata'] ) ? $sub_details['metadata'] : array() );
		if ( ! $user_id ) {
			error_log( sprintf( 'PressPaywall: paid Stripe invoice %s for subscription %s matches no user.', $invoice_id, $sub_id ) );
			return new WP_REST_Response( array( 'status' => 'unknown_subscription' ), 200 );
		}

		// End of the period this invoice paid for.
		$period_end = 0;
		$lines      = isset( $invoice['lines']['data'] ) && is_array( $invoice['lines']['data'] ) ? $invoice['lines']['data'] : array();
		foreach ( $lines as $line ) {
			$period_end = max( $period_end, isset( $line['period']['end'] ) ? (int) $line['period']['end'] : 0 );
		}
		if ( ! $period_end ) {
			$currency  = self::normalize_currency( get_user_meta( $user_id, '_aeropaywall_billing_currency', true ) ) ?: 'USD';
			$plan      = self::resolve_plan( $user_id, get_user_meta( $user_id, '_aeropaywall_plan_tier', true ) ?: 'monthly', $currency );
			$period_end = is_wp_error( $plan ) ? time() + 30 * DAY_IN_SECONDS : $plan['expire_ts'];
		}

		// invoice.paid and invoice.payment_succeeded both arrive, and Stripe retries: apply each invoice once.
		if ( ! self::claim_transaction( 'stripe_invoice', $invoice_id, $user_id ) ) {
			return new WP_REST_Response( array( 'status' => 'already_processed' ), 200 );
		}

		$price    = isset( $invoice['amount_paid'] ) ? ( (int) $invoice['amount_paid'] ) / 100 : 0.0;
		$currency = self::normalize_currency( isset( $invoice['currency'] ) ? $invoice['currency'] : '' );
		if ( $currency === '' ) {
			$currency = self::normalize_currency( get_user_meta( $user_id, '_aeropaywall_billing_currency', true ) ) ?: 'USD';
		}

		self::renew_subscriber( $user_id, $period_end + self::STRIPE_RENEWAL_GRACE, 'stripe', $sub_id, $invoice_id, $price, $currency );

		return new WP_REST_Response( array( 'status' => 'renewed' ), 200 );
	}

	/**
	 * customer.subscription.deleted: auto-renew ended (cancelled in the Stripe billing portal, or
	 * Stripe gave up after failed payments). Access continues until the current expiry date.
	 */
	private function handle_stripe_subscription_deleted( $subscription ) {
		$sub_id  = isset( $subscription['id'] ) ? sanitize_text_field( $subscription['id'] ) : '';
		$user_id = self::find_stripe_subscriber( $sub_id, isset( $subscription['metadata'] ) ? $subscription['metadata'] : array() );

		// Only if it is still the user's current subscription (they may have bought a new one since).
		if ( $user_id && $sub_id !== '' && get_user_meta( $user_id, '_aeropaywall_subscription_id', true ) === $sub_id ) {
			update_user_meta( $user_id, '_aeropaywall_subscription_status', 'cancelled' );
		}

		return new WP_REST_Response( array( 'status' => 'subscription_ended' ), 200 );
	}

	/**
	 * Callback handler: Stripe Webhook processor.
	 * Every request must carry a valid, recent Stripe signature; anything else is rejected.
	 */
	public function handle_gateway_webhook( WP_REST_Request $request ) {
		$settings = get_option( 'aeropaywall_settings', array() );
		$sig_sec  = isset( $settings['stripe_webhook_secret'] ) ? trim( $settings['stripe_webhook_secret'] ) : '';

		// Without a secret we cannot tell Stripe from a forger, so refuse to process anything.
		if ( empty( $sig_sec ) ) {
			return new WP_REST_Response( array( 'status' => 'webhook_secret_not_configured' ), 503 );
		}

		$payload    = $request->get_body();
		$sig_header = $request->get_header( 'stripe-signature' );

		if ( empty( $payload ) ) {
			return new WP_REST_Response( array( 'status' => 'empty_payload' ), 400 );
		}

		if ( empty( $sig_header ) || ! $this->verify_stripe_signature( $payload, $sig_header, $sig_sec ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid_signature' ), 401 );
		}

		$event = json_decode( $payload, true );

		if ( ! is_array( $event ) || ! isset( $event['type'] ) ) {
			return new WP_REST_Response( array( 'status' => 'missing_type' ), 400 );
		}

		$object = isset( $event['data']['object'] ) && is_array( $event['data']['object'] ) ? $event['data']['object'] : array();

		// Recurring renewals. Enable these events on the Stripe webhook endpoint.
		if ( $event['type'] === 'invoice.paid' || $event['type'] === 'invoice.payment_succeeded' ) {
			return $this->handle_stripe_invoice_paid( $object );
		}
		if ( $event['type'] === 'customer.subscription.deleted' ) {
			return $this->handle_stripe_subscription_deleted( $object );
		}

		if ( $event['type'] !== 'checkout.session.completed' ) {
			return new WP_REST_Response( array( 'status' => 'unhandled_event' ), 200 );
		}

		$session = isset( $event['data']['object'] ) && is_array( $event['data']['object'] ) ? $event['data']['object'] : array();
		$user_id = isset( $session['metadata']['user_id'] ) ? (int) $session['metadata']['user_id'] : 0;

		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return new WP_REST_Response( array( 'status' => 'unknown_user' ), 200 );
		}

		// Only activate once Stripe has actually collected the money.
		if ( empty( $session['payment_status'] ) || $session['payment_status'] !== 'paid' ) {
			return new WP_REST_Response( array( 'status' => 'awaiting_payment' ), 200 );
		}

		$session_id = isset( $session['id'] ) ? sanitize_text_field( $session['id'] ) : '';
		if ( $session_id === '' ) {
			return new WP_REST_Response( array( 'status' => 'missing_session_id' ), 400 );
		}

		$plan_tier = isset( $session['metadata']['plan_tier'] ) ? sanitize_key( $session['metadata']['plan_tier'] ) : 'monthly';
		$coupon    = isset( $session['metadata']['coupon_code'] ) ? sanitize_text_field( $session['metadata']['coupon_code'] ) : '';
		$seats     = isset( $session['metadata']['b2b_seats'] ) ? max( 1, (int) $session['metadata']['b2b_seats'] ) : null;
		$currency  = self::normalize_currency( isset( $session['currency'] ) ? $session['currency'] : '' );
		if ( $currency === '' ) {
			$currency = self::normalize_currency( get_user_meta( $user_id, '_aeropaywall_billing_currency', true ) );
		}
		if ( $currency === '' ) {
			$currency = 'USD';
		}

		$plan = self::resolve_plan( $user_id, $plan_tier, $currency, $coupon, $seats );
		if ( is_wp_error( $plan ) ) {
			error_log( sprintf( 'PressPaywall: paid Stripe session %s has unknown plan "%s" for user %d.', $session_id, $plan_tier, $user_id ) );
			return new WP_REST_Response( array( 'status' => 'invalid_plan' ), 200 );
		}

		// Stripe retries webhooks; make sure each session is applied once.
		if ( ! self::claim_transaction( 'stripe', $session_id, $user_id ) ) {
			return new WP_REST_Response( array( 'status' => 'already_processed' ), 200 );
		}

		$customer_id = ! empty( $session['customer'] ) ? sanitize_text_field( $session['customer'] ) : '';
		if ( ! empty( $customer_id ) ) {
			update_user_meta( $user_id, '_aeropaywall_stripe_customer_id', $customer_id );
		}

		$sub_id = ! empty( $session['subscription'] ) ? sanitize_text_field( $session['subscription'] ) : $session_id;
		if ( ! empty( $session['subscription'] ) ) {
			// Recurring plan: renewals extend access via invoice.paid; allow for Stripe's renewal timing.
			$plan['expire_ts'] += self::STRIPE_RENEWAL_GRACE;
		}
		$price  = isset( $session['amount_total'] ) ? ( (int) $session['amount_total'] ) / 100 : $plan['price'];

		update_user_meta( $user_id, '_aeropaywall_billing_currency', $currency );
		update_user_meta( $user_id, '_aeropaywall_plan_tier', $plan_tier );
		self::activate_subscriber( $user_id, $plan['expire_ts'], 'stripe', $sub_id, $price, $plan['seats'] );

		return new WP_REST_Response( array( 'status' => 'success', 'message' => 'Subscriber activated' ), 200 );
	}

	/**
	 * SDK-Free Stripe Signature Verification helper.
	 * Rejects signatures older than $tolerance seconds to stop replays of captured webhooks.
	 */
	private function verify_stripe_signature( $payload, $sig_header, $sig_secret, $tolerance = 300 ) {
		// Split signature elements
		$parts = explode( ',', $sig_header );
		$t     = '';
		$signatures = array();

		foreach ( $parts as $part ) {
			$sub = explode( '=', $part, 2 );
			if ( count( $sub ) === 2 ) {
				if ( trim( $sub[0] ) === 't' ) {
					$t = trim( $sub[1] );
				} elseif ( trim( $sub[0] ) === 'v1' ) {
					$signatures[] = trim( $sub[1] );
				}
			}
		}

		if ( $t === '' || ! ctype_digit( $t ) || empty( $signatures ) ) {
			return false;
		}

		if ( abs( time() - (int) $t ) > $tolerance ) {
			return false;
		}

		// Compute expected signature hash using HMAC SHA256
		$signed_payload     = $t . '.' . $payload;
		$expected_signature = hash_hmac( 'sha256', $signed_payload, $sig_secret );

		foreach ( $signatures as $sig ) {
			if ( hash_equals( $expected_signature, $sig ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Shared final step for PayPal / Paystack / Flutterwave confirmations.
	 * The caller has already confirmed with the gateway that the payment succeeded; this checks
	 * that what was collected matches the server-side price of the requested plan, makes sure the
	 * transaction has not been used before, then activates. Always ends the request.
	 *
	 * @param string $gateway       Gateway slug.
	 * @param string $txn_id        Gateway's own transaction identifier (from its API response).
	 * @param float  $paid_amount   Amount collected, in major units (e.g. 9.99, 7999).
	 * @param string $paid_currency Currency the gateway reports.
	 */
	private function complete_verified_payment( $gateway, $txn_id, $paid_amount, $paid_currency ) {
		$plan_tier = isset( $_POST['plan_tier'] ) ? sanitize_key( wp_unslash( $_POST['plan_tier'] ) ) : 'monthly';
		$coupon    = isset( $_POST['coupon'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['coupon'] ) ) ) : '';
		if ( $coupon === '' && isset( $_COOKIE['ap_discount_code'] ) ) {
			$coupon = strtoupper( sanitize_text_field( wp_unslash( $_COOKIE['ap_discount_code'] ) ) );
		}

		$result = self::apply_verified_payment( get_current_user_id(), $gateway, $txn_id, $paid_amount, $paid_currency, $plan_tier, $coupon, PressPaywall_Geo::visitor_country() );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'message'  => 'Subscription successfully activated!',
			'redirect' => self::consume_return_url(),
		) );
	}

	/**
	 * Apply a payment the gateway has confirmed: check the amount matches the server-side price of
	 * the plan, that the currency is allowed for the country the reader paid from, and that the
	 * transaction has not been used before; then activate. Safe to call twice for one payment
	 * (browser confirmation and webhook): the second call for the same reader succeeds and changes nothing.
	 *
	 * @param int    $user_id       Reader paying.
	 * @param string $gateway       Gateway slug.
	 * @param string $txn_id        Gateway's own transaction identifier (from its API or signed webhook).
	 * @param float  $paid_amount   Amount collected, in major units (e.g. 9.99, 7999).
	 * @param string $paid_currency Currency the gateway reports.
	 * @param string $plan_tier     Plan the reader chose.
	 * @param string $coupon        Discount code, upper case, or ''.
	 * @param string $country       Two-letter country the reader paid from ('' unknown).
	 * @return true|WP_Error
	 */
	private static function apply_verified_payment( $user_id, $gateway, $txn_id, $paid_amount, $paid_currency, $plan_tier, $coupon, $country ) {
		$user_id  = (int) $user_id;
		$currency = self::normalize_currency( $paid_currency );

		if ( ! $user_id ) {
			return new WP_Error( 'no_user', 'Authentication required.' );
		}
		if ( $currency === '' ) {
			return new WP_Error( 'currency', 'This payment was made in an unsupported currency.' );
		}

		$txn_id = (string) $txn_id;
		if ( $txn_id === '' ) {
			return new WP_Error( 'no_txn', 'The payment gateway did not return a transaction ID.' );
		}

		// Geo-pricing: visitors outside Nigeria are charged in US dollars. A Naira payment from abroad
		// means the checkout was bypassed; it is not applied (log it so it can be refunded).
		if ( ! PressPaywall_Geo::payment_currency_allowed( $currency, $country ) ) {
			error_log( sprintf(
				'PressPaywall geo-pricing: refused %s payment %s from %s (user %d) - visitors outside Nigeria pay in USD. Refund if collected.',
				$currency, $txn_id, $country, $user_id
			) );
			return new WP_Error( 'geo', 'Payments from outside Nigeria are charged in US dollars. This payment was made in Naira and has not been applied; please contact support for a refund.' );
		}

		$plan = self::resolve_plan( $user_id, $plan_tier, $currency, $coupon );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		if ( ! self::amount_covers( $paid_amount, $plan['price'] ) ) {
			return new WP_Error( 'amount', 'The amount paid does not match the price of the selected plan. Please contact support.' );
		}

		if ( ! self::claim_transaction( $gateway, $txn_id, $user_id ) ) {
			if ( self::transaction_owner( $gateway, $txn_id ) === $user_id ) {
				return true; // Already applied to this reader (the webhook or the browser got there first).
			}
			return new WP_Error( 'claimed', 'This payment has already been applied to an account.' );
		}

		update_user_meta( $user_id, '_aeropaywall_billing_currency', $currency );
		if ( $coupon !== '' ) {
			update_user_meta( $user_id, '_aeropaywall_discount_code', $coupon );
		}
		update_user_meta( $user_id, '_aeropaywall_plan_tier', $plan_tier );
		self::activate_subscriber( $user_id, $plan['expire_ts'], $gateway, $txn_id, (float) $paid_amount, $plan['seats'] );
		return true;
	}

	/**
	 * Paystack webhook (charge.success): applies a payment even if the reader closed the page
	 * before the browser confirmed it. Set this URL in Paystack: Settings > API Keys & Webhooks.
	 * Answers 200 for everything except a bad signature, so Paystack does not retry payments that
	 * can never be applied (those are logged).
	 */
	public function handle_paystack_webhook( WP_REST_Request $request ) {
		$settings = get_option( 'aeropaywall_settings', array() );
		$secret   = isset( $settings['paystack_secret_key'] ) ? trim( $settings['paystack_secret_key'] ) : '';
		if ( $secret === '' ) {
			return new WP_REST_Response( array( 'status' => 'paystack_not_configured' ), 503 );
		}

		$body      = $request->get_body();
		$signature = (string) $request->get_header( 'x-paystack-signature' );
		if ( $signature === '' || ! hash_equals( hash_hmac( 'sha512', $body, $secret ), strtolower( $signature ) ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid_signature' ), 401 );
		}

		$event = json_decode( $body, true );
		$data  = is_array( $event ) && isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		if ( ! is_array( $event ) || ! isset( $event['event'] ) || 'charge.success' !== $event['event'] || ! isset( $data['status'] ) || 'success' !== $data['status'] ) {
			return new WP_REST_Response( array( 'status' => 'ignored' ), 200 );
		}

		$meta = isset( $data['metadata'] ) ? $data['metadata'] : array();
		if ( is_string( $meta ) ) {
			$meta = json_decode( $meta, true );
		}
		if ( ! is_array( $meta ) || empty( $meta['ap_ctx'] ) ) {
			return new WP_REST_Response( array( 'status' => 'ignored' ), 200 ); // Not a reader subscription checkout.
		}

		$reference = isset( $data['reference'] ) ? sanitize_text_field( $data['reference'] ) : '';
		$ctx       = self::read_checkout_context( $meta['ap_ctx'] );
		$user      = $ctx ? get_userdata( $ctx['user_id'] ) : false;
		if ( ! $user ) {
			error_log( sprintf( 'PressPaywall Paystack webhook: payment %s has invalid or expired checkout details; not applied.', $reference ) );
			return new WP_REST_Response( array( 'status' => 'not_applied' ), 200 );
		}

		$payer_email = isset( $data['customer']['email'] ) ? (string) $data['customer']['email'] : '';
		if ( strcasecmp( $payer_email, $user->user_email ) !== 0 ) {
			error_log( sprintf( 'PressPaywall Paystack webhook: payment %s was made from a different email than user %d; not applied.', $reference, $user->ID ) );
			return new WP_REST_Response( array( 'status' => 'not_applied' ), 200 );
		}

		$plan_tier = isset( $meta['plan_tier'] ) ? sanitize_key( $meta['plan_tier'] ) : 'monthly';
		$coupon    = isset( $meta['coupon'] ) ? strtoupper( sanitize_text_field( $meta['coupon'] ) ) : '';
		$amount    = isset( $data['amount'] ) ? ( (int) $data['amount'] ) / 100 : 0.0; // Paystack reports kobo/cents.
		$currency  = isset( $data['currency'] ) ? $data['currency'] : '';

		$result = self::apply_verified_payment( $user->ID, 'paystack', $reference, $amount, $currency, $plan_tier ? $plan_tier : 'monthly', $coupon, $ctx['country'] );
		if ( is_wp_error( $result ) ) {
			error_log( sprintf( 'PressPaywall Paystack webhook: payment %s for user %d not applied: %s', $reference, $user->ID, $result->get_error_message() ) );
			return new WP_REST_Response( array( 'status' => 'not_applied' ), 200 );
		}
		return new WP_REST_Response( array( 'status' => 'applied' ), 200 );
	}

	/**
	 * AJAX endpoint: Process server-side verification of PayPal order status.
	 */
	public function ajax_paypal_complete() {
		// Nonce check
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? sanitize_text_field( wp_unslash( $_POST['order_id'] ) ) : '';

		// PayPal order IDs are short alphanumeric strings; reject anything else so it can't alter the API path.
		if ( ! preg_match( '/^[A-Za-z0-9-]{5,64}$/', $order_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction payload.' ) );
		}

		$settings = get_option( 'aeropaywall_settings', array() );
		$client_id = isset( $settings['paypal_client_id'] ) ? trim( $settings['paypal_client_id'] ) : '';
		$secret    = isset( $settings['paypal_secret'] ) ? trim( $settings['paypal_secret'] ) : '';
		$mode      = isset( $settings['paypal_sandbox'] ) && $settings['paypal_sandbox'] ? 'sandbox' : 'live';

		if ( empty( $client_id ) || empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'PayPal credentials not fully configured.' ) );
		}

		$api_base = ( $mode === 'sandbox' ) ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';

		// 1. Fetch OAuth Token from PayPal API
		$auth_response = wp_remote_post(
			$api_base . '/v1/oauth2/token',
			array(
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret ),
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => array( 'grant_type' => 'client_credentials' ),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $auth_response ) ) {
			wp_send_json_error( array( 'message' => 'Failed to reach PayPal authentication servers.' ) );
		}

		$auth_data = json_decode( wp_remote_retrieve_body( $auth_response ), true );
		$token     = isset( $auth_data['access_token'] ) ? $auth_data['access_token'] : '';

		if ( empty( $token ) ) {
			wp_send_json_error( array( 'message' => 'Failed to authorize with PayPal servers.' ) );
		}

		// 2. Fetch Order Details to confirm successful transaction
		$order_response = wp_remote_get(
			$api_base . '/v2/checkout/orders/' . rawurlencode( $order_id ),
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $order_response ) ) {
			wp_send_json_error( array( 'message' => 'Failed to retrieve transaction details.' ) );
		}

		$order_data = json_decode( wp_remote_retrieve_body( $order_response ), true );

		if ( ! is_array( $order_data ) || ! isset( $order_data['status'] ) || $order_data['status'] !== 'COMPLETED' ) {
			wp_send_json_error( array( 'message' => 'Transaction was not successfully completed.' ) );
		}

		$amount        = isset( $order_data['purchase_units'][0]['amount'] ) ? $order_data['purchase_units'][0]['amount'] : array();
		$paid_amount   = isset( $amount['value'] ) ? (float) $amount['value'] : 0.0;
		$paid_currency = isset( $amount['currency_code'] ) ? $amount['currency_code'] : '';
		$txn_id        = isset( $order_data['id'] ) ? sanitize_text_field( $order_data['id'] ) : $order_id;

		$this->complete_verified_payment( 'paypal', $txn_id, $paid_amount, $paid_currency );
	}

	/**
	 * Verify Paystack transaction and complete checkout.
	 */
	public function ajax_paystack_complete() {
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$reference = isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( $_POST['reference'] ) ) : '';
		if ( empty( $reference ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction reference.' ) );
		}

		$settings = get_option( 'aeropaywall_settings', array() );
		$secret   = isset( $settings['paystack_secret_key'] ) ? trim( $settings['paystack_secret_key'] ) : '';

		if ( empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'Paystack secret key is not configured.' ) );
		}

		$response = wp_remote_get(
			'https://api.paystack.co/transaction/verify/' . rawurlencode( $reference ),
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $secret,
					'Content-Type'  => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => 'Could not reach Paystack to verify the payment. Please try again.' ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();

		if ( empty( $body['status'] ) || $body['status'] !== true || ! isset( $data['status'] ) || $data['status'] !== 'success' ) {
			wp_send_json_error( array( 'message' => 'Paystack transaction verification failed.' ) );
		}

		// The payment must have been made from this account, not borrowed from someone else.
		$payer_email = isset( $data['customer']['email'] ) ? (string) $data['customer']['email'] : '';
		if ( strcasecmp( $payer_email, wp_get_current_user()->user_email ) !== 0 ) {
			wp_send_json_error( array( 'message' => 'This payment was made from a different account.' ) );
		}

		$paid_amount = isset( $data['amount'] ) ? ( (int) $data['amount'] ) / 100 : 0.0; // Paystack reports kobo/cents.
		$txn_id      = isset( $data['reference'] ) ? sanitize_text_field( $data['reference'] ) : $reference;

		$this->complete_verified_payment( 'paystack', $txn_id, $paid_amount, isset( $data['currency'] ) ? $data['currency'] : '' );
	}

	/**
	 * Verify Flutterwave transaction and complete checkout.
	 */
	public function ajax_flutterwave_complete() {
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$transaction_id = isset( $_POST['transaction_id'] ) ? sanitize_text_field( wp_unslash( $_POST['transaction_id'] ) ) : '';
		if ( empty( $transaction_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction ID.' ) );
		}

		$settings = get_option( 'aeropaywall_settings', array() );
		$secret   = isset( $settings['flutterwave_secret_key'] ) ? trim( $settings['flutterwave_secret_key'] ) : '';

		if ( empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'Flutterwave secret key is not configured.' ) );
		}

		$response = wp_remote_get(
			'https://api.flutterwave.com/v3/transactions/' . rawurlencode( $transaction_id ) . '/verify',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $secret,
					'Content-Type'  => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => 'Could not reach Flutterwave to verify the payment. Please try again.' ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();

		if ( ! isset( $body['status'] ) || $body['status'] !== 'success' || ! isset( $data['status'] ) || $data['status'] !== 'successful' ) {
			wp_send_json_error( array( 'message' => 'Flutterwave transaction verification failed.' ) );
		}

		// The payment must have been made from this account, not borrowed from someone else.
		$payer_email = isset( $data['customer']['email'] ) ? (string) $data['customer']['email'] : '';
		if ( strcasecmp( $payer_email, wp_get_current_user()->user_email ) !== 0 ) {
			wp_send_json_error( array( 'message' => 'This payment was made from a different account.' ) );
		}

		$paid_amount = isset( $data['amount'] ) ? (float) $data['amount'] : 0.0; // Flutterwave reports major units.
		$txn_id      = isset( $data['id'] ) ? (string) (int) $data['id'] : $transaction_id;

		$this->complete_verified_payment( 'flutterwave', $txn_id, $paid_amount, isset( $data['currency'] ) ? $data['currency'] : '' );
	}

	/**
	 * Save the details of a requested corporate (B2B) upgrade before checkout.
	 * This records the request only; corporate access is granted when the payment is confirmed.
	 */
	public function ajax_save_b2b_upgrade_meta() {
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$user_id     = get_current_user_id();
		$company     = isset( $_POST['ap_company'] ) ? sanitize_text_field( wp_unslash( $_POST['ap_company'] ) ) : '';
		$raw_domains = isset( $_POST['ap_b2b_domains'] ) ? sanitize_text_field( wp_unslash( $_POST['ap_b2b_domains'] ) ) : '';
		$seats       = isset( $_POST['ap_b2b_seats'] ) ? (int) $_POST['ap_b2b_seats'] : 1;

		self::store_pending_b2b( $user_id, $company, $raw_domains, $seats );

		$currency = self::normalize_currency( isset( $_POST['ap_currency'] ) ? sanitize_key( wp_unslash( $_POST['ap_currency'] ) ) : '' );
		if ( PressPaywall_Geo::currency_locked() ) {
			$currency = PressPaywall_Geo::currency();
		}
		if ( $currency !== '' ) {
			update_user_meta( $user_id, '_aeropaywall_billing_currency', $currency );
		}

		wp_send_json_success( array( 'message' => 'B2B upgrade settings saved.' ) );
	}

	/**
	 * Find page ID containing a specific shortcode.
	 */
	private function find_page_with_shortcode( $shortcode ) {
		global $wpdb;
		$alt = str_replace( 'presspaywall_', 'aeropaywall_', $shortcode );
		$query = $wpdb->prepare(
			"SELECT ID FROM $wpdb->posts WHERE (post_content LIKE %s OR post_content LIKE %s) AND post_status = 'publish' AND post_type = 'page' LIMIT 1",
			'%' . $shortcode . '%',
			'%' . $alt . '%'
		);
		return (int) $wpdb->get_var( $query );
	}
}

// Backward compatibility class alias
if ( ! class_exists( 'AeroPaywall_Gateways' ) ) {
	class_alias( 'PressPaywall_Gateways', 'AeroPaywall_Gateways' );
}
