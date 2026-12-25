<?php
/**
 * PressPaywall Gateways Core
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

		// Start a PayPal / Paystack / Flutterwave payment: the server prices it and issues the reference
		// the gateway carries back in its webhook.
		add_action( 'wp_ajax_presspaywall_start_payment', array( $this, 'ajax_start_payment' ) );
		add_action( 'wp_ajax_presspaywall_gateway_complete', array( $this, 'ajax_gateway_complete' ) );

		// Abandoned checkouts are cleaned up daily.
		add_action( 'presspaywall_daily_cron', array( __CLASS__, 'prune_pending_checkouts' ) );
		add_action( 'wp_ajax_presspaywall_validate_coupon', array( $this, 'ajax_validate_coupon' ) );
		add_action( 'wp_ajax_nopriv_presspaywall_validate_coupon', array( $this, 'ajax_validate_coupon' ) );
	}

	/**
	 * Validate and get discounted price based on coupon.
	 */
	public static function get_discounted_price( $original_price, $coupon_code, $currency = '' ) {
		if ( empty( $coupon_code ) ) {
			return $original_price;
		}
		$coupon_code = strtoupper( trim( $coupon_code ) );
		$discounts = get_option( 'presspaywall_discounts', array() );
		if ( isset( $discounts[ $coupon_code ] ) ) {
			$discount = $discounts[ $coupon_code ];
			// Fixed-amount coupons are denominated in one currency; never apply ₦5,000 off to a $9.99 price.
			if ( 'fixed' === $discount['type'] && ! self::coupon_applies_to_currency( $discount, $currency ) ) {
				return $original_price;
			}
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
				$discount_amount = $original_price * ( min( 100.0, max( 0.0, (float) $discount['value'] ) ) / 100 );
				return max( 0.0, $original_price - $discount_amount );
			} elseif ( $discount['type'] === 'fixed' ) {
				return max( 0.0, $original_price - (float) $discount['value'] );
			}
		}
		return $original_price;
	}

	/**
	 * Currency a fixed-amount coupon is denominated in. Coupons created before currencies were recorded
	 * are treated as the site's default billing currency.
	 */
	public static function get_coupon_currency( $discount ) {
		if ( ! empty( $discount['currency'] ) && self::normalize_currency( $discount['currency'] ) ) {
			return self::normalize_currency( $discount['currency'] );
		}
		$settings = get_option( 'presspaywall_settings', array() );
		$default  = self::normalize_currency( isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD' );
		return $default ? $default : 'USD';
	}

	/**
	 * Whether a coupon can be used for a purchase in $currency. An unknown currency fails closed for fixed coupons.
	 */
	public static function coupon_applies_to_currency( $discount, $currency ) {
		if ( 'fixed' !== $discount['type'] ) {
			return true;
		}
		$currency = self::normalize_currency( $currency );
		return '' !== $currency && $currency === self::get_coupon_currency( $discount );
	}

	/**
	 * AJAX endpoint: validate coupon code and return pricing adjustment.
	 */
	public function ajax_validate_coupon() {
		// Nonce check
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );

		$coupon = isset( $_POST['coupon'] ) ? strtoupper( sanitize_text_field( $_POST['coupon'] ) ) : '';
		$tier   = isset( $_POST['tier'] ) ? sanitize_key( $_POST['tier'] ) : 'monthly';
		
		if ( empty( $coupon ) ) {
			wp_send_json_error( array( 'message' => 'Please enter a coupon code.' ) );
		}
		
		$discounts = get_option( 'presspaywall_discounts', array() );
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
		$settings = get_option( 'presspaywall_settings', array() );
		
		$currency  = isset( $_POST['currency'] ) ? self::normalize_currency( wp_unslash( $_POST['currency'] ) ) : '';
		if ( empty( $currency ) ) {
			if ( is_user_logged_in() ) {
				$currency = self::normalize_currency( get_user_meta( get_current_user_id(), '_presspaywall_billing_currency', true ) );
			}
		}
		if ( empty( $currency ) ) {
			$currency = self::normalize_currency( isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD' ) ?: 'USD';
		}
		if ( PressPaywall_Geo::currency_locked() ) {
			$currency = PressPaywall_Geo::currency(); // Geo-pricing decides, not the form.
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
		
		if ( ! self::coupon_applies_to_currency( $discount, $currency ) ) {
			wp_send_json_error( array( 'message' => 'This coupon can only be used when paying in ' . self::get_coupon_currency( $discount ) . '.' ) );
		}

		// Calculate discounted price
		$discounted_price = self::get_discounted_price( $price, $coupon, $currency );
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
			'presspaywall/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_gateway_webhook' ),
				'permission_callback' => '__return_true', // Validation performed in callback
			)
		);

		// One endpoint per gateway. /webhook (above) stays the Stripe endpoint for existing setups.
		$routes = array(
			'stripe'      => 'handle_gateway_webhook',
			'paystack'    => 'handle_paystack_webhook',
			'flutterwave' => 'handle_flutterwave_webhook',
			'paypal'      => 'handle_paypal_webhook',
		);
		foreach ( $routes as $gateway => $callback ) {
			register_rest_route(
				'presspaywall/v1',
				'/webhook/' . $gateway,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $callback ),
					'permission_callback' => '__return_true', // Each handler verifies the gateway's signature.
				)
			);
		}
	}

	/**
	 * Webhook URL to paste into a gateway's dashboard.
	 */
	public static function webhook_url( $gateway ) {
		return rest_url( 'presspaywall/v1/webhook/' . $gateway );
	}

	/**
	 * Unified subscriber activation method.
	 */
	public static function activate_subscriber( $user_id, $expire_timestamp, $gateway, $subscription_id, $price = 9.99 ) {
		update_user_meta( $user_id, '_presspaywall_expire_date', $expire_timestamp );
		update_user_meta( $user_id, '_presspaywall_subscription_status', 'active' );
		update_user_meta( $user_id, '_presspaywall_subscription_gateway', $gateway );
		update_user_meta( $user_id, '_presspaywall_subscription_id', $subscription_id );
		update_user_meta( $user_id, '_presspaywall_subscription_start_date', time() );

		// Clear reminder flags for new subscription cycle
		delete_user_meta( $user_id, '_presspaywall_sent_30d_reminder' );
		delete_user_meta( $user_id, '_presspaywall_sent_14d_reminder' );
		delete_user_meta( $user_id, '_presspaywall_sent_7d_reminder' );
		delete_user_meta( $user_id, '_presspaywall_sent_3d_reminder' );
		delete_user_meta( $user_id, '_presspaywall_sent_1d_reminder' );
		delete_user_meta( $user_id, '_presspaywall_sent_expired_email' );

		// Log the subscription event in the history log
		$history = get_user_meta( $user_id, '_presspaywall_subscription_history', true );
		if ( ! is_array( $history ) ) {
			$history = array();
		}
		$plan_tier = get_user_meta( $user_id, '_presspaywall_plan_tier', true ) ?: 'monthly';
		$currency  = get_user_meta( $user_id, '_presspaywall_billing_currency', true ) ?: 'USD';

		$history[] = array(
			'timestamp'       => time(),
			'gateway'         => $gateway,
			'subscription_id' => $subscription_id,
			'price'           => $price,
			'currency'        => $currency,
			'plan_tier'       => $plan_tier,
			'expire_date'     => $expire_timestamp
		);
		update_user_meta( $user_id, '_presspaywall_subscription_history', $history );

		// Track article subscription source conversion
		$src_post_id = get_user_meta( $user_id, '_presspaywall_reg_src_post', true );
		if ( $src_post_id ) {
			$stats = get_option( 'presspaywall_article_conversions', array() );
			if ( ! isset( $stats[ $src_post_id ] ) ) {
				$stats[ $src_post_id ] = array(
					'title'         => get_post_field( 'post_title', $src_post_id ),
					'registrations' => 0,
					'subscriptions' => 0,
				);
			}
			$stats[ $src_post_id ]['subscriptions']++;
			update_option( 'presspaywall_article_conversions', $stats );
		}

		// Track discount link conversion
		$coupon = get_user_meta( $user_id, '_presspaywall_discount_code', true );
		if ( ! empty( $coupon ) ) {
			$discounts = get_option( 'presspaywall_discounts', array() );
			if ( is_array( $discounts ) && isset( $discounts[ strtoupper( $coupon ) ] ) ) {
				PressPaywall_Counters::increment( 'discount', strtoupper( $coupon ), 'subscriptions' );
			}
		}

		// Fire subscription activated hooks (triggers invoice emails)
		do_action( 'presspaywall_subscription_activated', $user_id, $expire_timestamp, $gateway, $subscription_id );

		// Update financial logs for dashboard
		self::log_revenue( $gateway, $price, $currency );
	}

	/**
	 * Record successful transactions for the analytics dashboard: a daily tally per gateway and per currency.
	 * Amounts in different currencies are never added together.
	 */
	private static function log_revenue( $gateway, $price, $currency = '' ) {
		$billing_stats = get_option( 'presspaywall_billing_stats', array() );
		$today         = date( 'Y-m-d' );
		$currency      = self::normalize_currency( $currency ) ? self::normalize_currency( $currency ) : 'USD';
		$gateway       = sanitize_key( $gateway );

		if ( ! isset( $billing_stats[ $today ] ) || ! is_array( $billing_stats[ $today ] ) ) {
			$billing_stats[ $today ] = array();
		}
		$day =& $billing_stats[ $today ];
		if ( ! isset( $day['by_currency'] ) ) {
			$day['by_currency'] = array();
		}
		if ( ! isset( $day['sales'] ) ) {
			$day['sales'] = array();
		}
		$day['by_currency'][ $currency ] = ( isset( $day['by_currency'][ $currency ] ) ? (float) $day['by_currency'][ $currency ] : 0.0 ) + (float) $price;
		$day['sales'][ $gateway ]        = ( isset( $day['sales'][ $gateway ] ) ? (int) $day['sales'][ $gateway ] : 0 ) + 1;
		unset( $day );

		// Keep only last 30 days
		if ( count( $billing_stats ) > 30 ) {
			ksort( $billing_stats );
			$billing_stats = array_slice( $billing_stats, -30, null, true );
		}

		update_option( 'presspaywall_billing_stats', $billing_stats );
		delete_transient( 'presspaywall_revenue_summary' );
	}

	/**
	 * Restrict billing currencies to the ones the plugin prices in.
	 *
	 * @return string 'USD', 'NGN' or '' when unsupported.
	 */
	public static function normalize_currency( $currency ) {
		$currency = strtoupper( trim( (string) $currency ) );
		return in_array( $currency, array( 'USD', 'NGN' ), true ) ? $currency : '';
	}

	/** Gateways built into PressPaywall. Others (Monnify, Squad, Zest, ...) join through the presspaywall_payment_gateways filter. */
	const CORE_GATEWAYS = array( 'stripe', 'paypal', 'paystack', 'flutterwave' );

	/** Default routing when the admin has not chosen: Paystack takes Naira, Stripe takes US dollars. */
	const DEFAULT_CURRENCY_GATEWAYS = array(
		'NGN' => 'paystack',
		'USD' => 'stripe',
	);

	/**
	 * Every payment gateway the site can route a currency to.
	 *
	 * Add-on gateways register here with the presspaywall_payment_gateways filter:
	 *
	 *     add_filter( 'presspaywall_payment_gateways', function ( $gateways, $settings ) {
	 *         $gateways['squad'] = array(
	 *             'label'      => 'Squad',
	 *             'currencies' => array( 'NGN', 'USD' ),
	 *             'configured' => ! empty( $settings['squad_secret_key'] ),
	 *         );
	 *         return $gateways;
	 *     }, 10, 2 );
	 *
	 * See docs/payment-gateways.md for the button, verification and webhook hooks an add-on implements.
	 *
	 * @return array slug => { label, currencies: string[], configured: bool }
	 */
	public static function payment_gateways( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : get_option( 'presspaywall_settings', array() );
		$get      = function ( $key ) use ( $settings ) {
			return isset( $settings[ $key ] ) ? trim( (string) $settings[ $key ] ) : '';
		};

		$gateways = array(
			'stripe'      => array(
				'label'      => 'Stripe',
				'currencies' => array( 'USD', 'NGN' ),
				'configured' => '' !== $get( 'stripe_secret_key' ) && '' !== $get( 'stripe_publishable_key' ),
			),
			'paypal'      => array(
				'label'      => 'PayPal',
				'currencies' => array( 'USD' ), // PayPal does not support Naira.
				'configured' => '' !== $get( 'paypal_client_id' ) && '' !== $get( 'paypal_secret' ),
			),
			'paystack'    => array(
				'label'      => 'Paystack',
				'currencies' => array( 'NGN', 'USD' ), // USD needs a Paystack account approved for dollar payments.
				'configured' => '' !== $get( 'paystack_public_key' ) && '' !== $get( 'paystack_secret_key' ) && ! empty( $settings['paystack_enabled'] ),
			),
			'flutterwave' => array(
				'label'      => 'Flutterwave',
				'currencies' => array( 'NGN', 'USD' ),
				'configured' => '' !== $get( 'flutterwave_public_key' ) && '' !== $get( 'flutterwave_secret_key' ) && ! empty( $settings['flutterwave_enabled'] ),
			),
		);

		$extra = apply_filters( 'presspaywall_payment_gateways', $gateways, $settings );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $slug => $gateway ) {
				$slug = sanitize_key( $slug );
				if ( '' === $slug || 'any' === $slug || ! is_array( $gateway ) || in_array( $slug, self::CORE_GATEWAYS, true ) ) {
					continue; // Add-ons may add gateways, not redefine the built-in ones.
				}
				$currencies = array_values( array_filter( array_map( array( __CLASS__, 'normalize_currency' ), isset( $gateway['currencies'] ) ? (array) $gateway['currencies'] : array() ) ) );
				if ( ! $currencies ) {
					continue;
				}
				$gateways[ $slug ] = array(
					'label'      => isset( $gateway['label'] ) ? (string) $gateway['label'] : ucfirst( $slug ),
					'currencies' => $currencies,
					'configured' => ! empty( $gateway['configured'] ),
				);
			}
		}
		return $gateways;
	}

	/** Add-on gateways (registered through the filter), which render their own checkout buttons. */
	public static function addon_gateways( $settings = null ) {
		return array_diff_key( self::payment_gateways( $settings ), array_flip( self::CORE_GATEWAYS ) );
	}

	/**
	 * The one gateway that takes payments in $currency (settings gateway_ngn / gateway_usd),
	 * or '' when the admin chose "any enabled gateway".
	 */
	public static function gateway_for_currency( $currency, $settings = null ) {
		$currency = self::normalize_currency( $currency );
		if ( '' === $currency ) {
			return '';
		}
		$settings = is_array( $settings ) ? $settings : get_option( 'presspaywall_settings', array() );
		$key      = 'gateway_' . strtolower( $currency );
		$gateway  = isset( $settings[ $key ] ) ? sanitize_key( $settings[ $key ] ) : self::DEFAULT_CURRENCY_GATEWAYS[ $currency ];
		$gateways = self::payment_gateways( $settings );
		return isset( $gateways[ $gateway ] ) && in_array( $currency, $gateways[ $gateway ]['currencies'], true ) ? $gateway : '';
	}

	/** Whether $gateway may take a payment in $currency: it supports the currency and is the one routed to it. */
	public static function gateway_allowed_for_currency( $gateway, $currency, $settings = null ) {
		$currency = self::normalize_currency( $currency );
		$gateways = self::payment_gateways( $settings );
		if ( '' === $currency || ! isset( $gateways[ $gateway ] ) || ! in_array( $currency, $gateways[ $gateway ]['currencies'], true ) ) {
			return false;
		}
		$assigned = self::gateway_for_currency( $currency, $settings );
		return '' === $assigned || $assigned === $gateway;
	}

	/** Reader-facing refusal for a gateway that does not take this currency. */
	public static function wrong_gateway_message( $currency, $settings = null ) {
		$assigned = self::gateway_for_currency( $currency, $settings );
		$gateways = self::payment_gateways( $settings );
		$name     = $assigned ? $gateways[ $assigned ]['label'] : 'another payment option';
		return sprintf( 'Payments in %s go through %s. Please choose that option.', 'NGN' === self::normalize_currency( $currency ) ? 'Naira' : 'US dollars', $name );
	}

	/**
	 * Whether mock/test payments are allowed. They must never be reachable on a live site, so this
	 * requires WP_DEBUG plus an explicit opt-in constant in wp-config.php:
	 *   define( 'PRESSPAYWALL_ENABLE_MOCK_PAYMENTS', true );
	 */
	public static function mock_payments_enabled() {
		return defined( 'WP_DEBUG' ) && WP_DEBUG
			&& defined( 'PRESSPAYWALL_ENABLE_MOCK_PAYMENTS' ) && true === PRESSPAYWALL_ENABLE_MOCK_PAYMENTS;
	}

	/**
	 * Seat count to bill for a B2B purchase: the pending request if one exists, else the current allocation.
	 */
	public static function get_requested_b2b_seats( $user_id ) {
		$pending = get_user_meta( $user_id, '_presspaywall_b2b_pending', true );
		if ( is_array( $pending ) && ! empty( $pending['seats'] ) ) {
			return max( 1, (int) $pending['seats'] );
		}
		return max( 1, (int) get_user_meta( $user_id, '_presspaywall_b2b_seats', true ) );
	}

	/**
	 * Store corporate details a user entered before paying. Nothing here grants access or B2B
	 * privileges; it is applied only by apply_paid_b2b() after a verified payment.
	 */
	public static function save_pending_b2b( $user_id, $company, $raw_domains, $seats ) {
		$domains = array();
		foreach ( explode( ',', (string) $raw_domains ) as $domain ) {
			$domain = strtolower( trim( $domain ) );
			if ( '' !== $domain ) {
				$domains[] = $domain;
			}
		}

		update_user_meta( $user_id, '_presspaywall_b2b_pending', array(
			'company' => sanitize_text_field( $company ),
			'domains' => array_values( array_unique( $domains ) ),
			'seats'   => max( 1, (int) $seats ),
		) );
	}

	/**
	 * Promote a user to B2B admin after a verified B2B payment for $seats seats.
	 */
	private static function apply_paid_b2b( $user_id, $seats ) {
		$pending = get_user_meta( $user_id, '_presspaywall_b2b_pending', true );
		if ( is_array( $pending ) ) {
			if ( ! empty( $pending['company'] ) ) {
				update_user_meta( $user_id, '_presspaywall_company', $pending['company'] );
			}
			// Only domains the buyer can plausibly own (their own email domain) are whitelisted automatically.
			$new_domains = ! empty( $pending['domains'] ) ? PressPaywall_B2B::filter_allowed_domains( $user_id, $pending['domains'] ) : array();
			if ( ! empty( $new_domains ) ) {
				$domains = get_user_meta( $user_id, '_presspaywall_b2b_domains', true );
				$domains = is_array( $domains ) ? $domains : array();
				update_user_meta( $user_id, '_presspaywall_b2b_domains', array_values( array_unique( array_merge( $domains, $new_domains ) ) ) );
			}
		}

		update_user_meta( $user_id, '_presspaywall_b2b_role', 'admin' );
		update_user_meta( $user_id, '_presspaywall_b2b_seats', max( 1, (int) $seats ) );

		// Keep existing invites on renewal; initialise for first-time admins.
		if ( ! is_array( get_user_meta( $user_id, '_presspaywall_b2b_invites', true ) ) ) {
			update_user_meta( $user_id, '_presspaywall_b2b_invites', array() );
		}

		delete_user_meta( $user_id, '_presspaywall_b2b_pending' );
	}

	/**
	 * Server-side price and term for a plan. This is the single source of truth for what a
	 * purchase must cost; client-supplied amounts are never trusted.
	 *
	 * @return array|WP_Error { plan_tier, currency, price, expire_ts, seats, coupon }
	 */
	public static function get_plan_quote( $user_id, $plan_tier, $currency, $coupon = '', $seats = 0 ) {
		$settings  = get_option( 'presspaywall_settings', array() );
		$currency  = self::normalize_currency( $currency );
		$plan_tier = sanitize_key( $plan_tier );

		if ( '' === $currency ) {
			return new WP_Error( 'invalid_currency', 'Unsupported billing currency.' );
		}
		$is_ngn = ( 'NGN' === $currency );

		$duration  = 30;
		$b2b_seats = 0;

		if ( 0 === strpos( $plan_tier, 'custom_' ) ) {
			$custom_idx   = (int) substr( $plan_tier, 7 );
			$custom_plans = isset( $settings['custom_plans'] ) && is_array( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
			if ( ! isset( $custom_plans[ $custom_idx ] ) ) {
				return new WP_Error( 'invalid_plan', 'The selected plan is not available.' );
			}
			$cplan    = $custom_plans[ $custom_idx ];
			$price    = $is_ngn
				? ( isset( $cplan['price_ngn'] ) ? (float) $cplan['price_ngn'] : (float) $cplan['price_usd'] * 1500 )
				: (float) $cplan['price_usd'];
			$duration = max( 1, (int) $cplan['days'] );
		} elseif ( 'b2b' === $plan_tier ) {
			$per_seat = $is_ngn
				? ( isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0 )
				: ( isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99 );

			$b2b_seats = max( 1, (int) $seats );
			$threshold = isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10;
			$disc_low  = isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 5;
			$disc_high = isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 10;

			// Same formula as the pricing calculator shown to the buyer.
			$discount_percent = ( $b2b_seats >= $threshold ) ? $disc_high : $disc_low;
			$price            = $per_seat * ( 1 - ( $discount_percent / 100 ) ) * $b2b_seats;
			$duration         = isset( $settings['b2b_subscription_duration'] ) ? max( 1, (int) $settings['b2b_subscription_duration'] ) : 365;
		} else {
			// tier => array( default USD, default NGN, days )
			$tiers = array(
				'monthly'    => array( 9.99, 7999.0, 30 ),
				'quarterly'  => array( 24.99, 19999.0, 90 ),
				'biannually' => array( 44.99, 35999.0, 182 ),
				'annually'   => array( 50.00, 50000.0, 365 ),
				'lifetime'   => array( 199.99, 149999.0, 0 ),
			);
			if ( ! isset( $tiers[ $plan_tier ] ) ) {
				return new WP_Error( 'invalid_plan', 'The selected plan is not available.' );
			}
			list( $default_usd, $default_ngn, $duration ) = $tiers[ $plan_tier ];
			$price_key = $is_ngn ? 'b2c_ngn_price_' . $plan_tier : 'b2c_price_' . $plan_tier;
			$price     = isset( $settings[ $price_key ] ) ? (float) $settings[ $price_key ] : ( $is_ngn ? $default_ngn : $default_usd );
		}

		$coupon = strtoupper( trim( sanitize_text_field( (string) $coupon ) ) );
		if ( '' !== $coupon ) {
			$discounted = self::get_discounted_price( $price, $coupon, $currency );
			if ( $discounted < $price ) {
				$price = $discounted;
			} else {
				$coupon = ''; // Invalid, expired or disabled coupon: ignore it
			}
		}

		return array(
			'plan_tier' => $plan_tier,
			'currency'  => $currency,
			'price'     => round( max( 0.0, $price ), 2 ),
			'expire_ts' => ( 'lifetime' === $plan_tier ) ? 9999999999 : time() + ( $duration * DAY_IN_SECONDS ),
			'seats'     => $b2b_seats,
			'coupon'    => $coupon,
		);
	}

	/**
	 * Whether a gateway-confirmed payment covers the quote (same currency, at least the quoted amount).
	 */
	private static function payment_covers_quote( $quote, $paid_amount, $paid_currency ) {
		if ( strtoupper( (string) $paid_currency ) !== $quote['currency'] ) {
			return false;
		}
		return round( (float) $paid_amount, 2 ) + 0.01 >= $quote['price'];
	}

	/**
	 * Atomically mark a gateway transaction as used. Returns false if it was already redeemed,
	 * so one real payment can never activate more than one subscription.
	 */
	private static function claim_transaction( $gateway, $reference, $user_id ) {
		global $wpdb;
		$option_name = 'presspaywall_txn_' . md5( $gateway . '|' . $reference );
		$inserted    = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$option_name,
			wp_json_encode( array( 'user_id' => (int) $user_id, 'gateway' => $gateway, 'reference' => $reference, 'time' => time() ) )
		) );
		return 1 === (int) $inserted;
	}

	/**
	 * Keep a record of payments that were taken but failed verification, for manual reconciliation.
	 */
	private static function log_payment_review( $gateway, $reference, $user_id, $reason ) {
		$log = get_option( 'presspaywall_payment_review', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log[] = array(
			'time'      => time(),
			'gateway'   => $gateway,
			'reference' => $reference,
			'user_id'   => (int) $user_id,
			'reason'    => $reason,
		);
		update_option( 'presspaywall_payment_review', array_slice( $log, -200 ), false );
	}

	/**
	 * Apply a verified purchase to the user's account.
	 */
	public static function complete_purchase( $user_id, $quote, $gateway, $reference, $paid_amount = null ) {
		update_user_meta( $user_id, '_presspaywall_billing_currency', $quote['currency'] );
		update_user_meta( $user_id, '_presspaywall_plan_tier', $quote['plan_tier'] );
		if ( ! empty( $quote['coupon'] ) ) {
			update_user_meta( $user_id, '_presspaywall_discount_code', $quote['coupon'] );
		}

		if ( 'b2b' === $quote['plan_tier'] ) {
			self::apply_paid_b2b( $user_id, $quote['seats'] );
		}

		$price = ( null === $paid_amount ) ? $quote['price'] : (float) $paid_amount;
		self::activate_subscriber( $user_id, $quote['expire_ts'], $gateway, $reference, $price );
	}

	/**
	 * Shared tail of the client-confirmed gateways (PayPal, Paystack, Flutterwave): check the amount,
	 * claim the transaction, activate. Sends the JSON response and exits.
	 */
	private function finish_client_confirmed_payment( $gateway, $reference, $paid_amount, $paid_currency, $pending_ref = '' ) {
		$user_id   = get_current_user_id();
		$plan_tier = isset( $_POST['plan_tier'] ) ? sanitize_key( wp_unslash( $_POST['plan_tier'] ) ) : 'monthly';
		$coupon    = isset( $_POST['coupon'] ) ? sanitize_text_field( wp_unslash( $_POST['coupon'] ) ) : '';
		if ( '' === $coupon && isset( $_COOKIE['ap_discount_code'] ) ) {
			$coupon = sanitize_text_field( wp_unslash( $_COOKIE['ap_discount_code'] ) );
		}

		// Payments started with ajax_start_payment() carry their reference: the plan and coupon recorded
		// on the server when the payment started take precedence over what the browser sends now.
		$pending = self::get_pending_checkout( $pending_ref );
		if ( $pending && (int) $pending['user_id'] === $user_id && $pending['gateway'] === $gateway ) {
			$plan_tier = $pending['plan_tier'];
			$coupon    = $pending['coupon'];
		}

		// Geo-pricing: visitors outside Nigeria are charged in US dollars. A Naira payment from abroad
		// means the checkout was bypassed; it is not applied (logged for review/refund).
		if ( ! PressPaywall_Geo::payment_currency_allowed( $paid_currency ) ) {
			self::log_payment_review( $gateway, $reference, $user_id, sprintf( 'Refused %s payment from %s: visitors outside Nigeria pay in USD. Refund if collected.', $paid_currency, PressPaywall_Geo::visitor_country() ) );
			wp_send_json_error( array( 'message' => 'Payments from outside Nigeria are charged in US dollars. This payment was made in Naira and has not been applied; please contact support with reference ' . $reference . ' for a refund.' ) );
		}

		$seats = ( 'b2b' === $plan_tier ) ? self::get_requested_b2b_seats( $user_id ) : 0;
		$quote = self::get_plan_quote( $user_id, $plan_tier, $paid_currency, $coupon, $seats );

		if ( is_wp_error( $quote ) ) {
			self::log_payment_review( $gateway, $reference, $user_id, $quote->get_error_message() );
			wp_send_json_error( array( 'message' => $quote->get_error_message() . ' Please contact support with reference ' . $reference . '.' ) );
		}

		if ( ! self::payment_covers_quote( $quote, $paid_amount, $paid_currency ) ) {
			self::log_payment_review( $gateway, $reference, $user_id, sprintf( 'Paid %s %s, expected %s %s for %s', $paid_amount, $paid_currency, $quote['price'], $quote['currency'], $plan_tier ) );
			wp_send_json_error( array( 'message' => 'The amount paid does not match the selected plan. Please contact support with reference ' . $reference . '.' ) );
		}

		if ( ! self::claim_transaction( $gateway, $reference, $user_id ) ) {
			// The gateway's webhook often arrives first and has already applied this payment to this reader.
			if ( (int) self::user_for_transaction( $gateway, $reference ) !== (int) $user_id ) {
				wp_send_json_error( array( 'message' => 'This payment has already been used to activate a subscription.' ) );
			}
		} else {
			self::complete_purchase( $user_id, $quote, $gateway, $reference, $paid_amount );
		}
		self::delete_pending_checkout( $pending_ref );
		wp_send_json_success( array(
			'message'  => 'Subscription successfully activated!',
			'redirect' => self::consume_return_url(), // '' = stay on the checkout page
		) );
	}

	/*
	 * ------------------------------------------------------------------
	 * Return to where the reader subscribed from
	 * ------------------------------------------------------------------
	 */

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

	private static function return_cookie_options( $expires ) {
		return array(
			'expires'  => $expires,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);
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
		setcookie( self::RETURN_COOKIE, $url, self::return_cookie_options( time() + 2 * HOUR_IN_SECONDS ) );
		$_COOKIE[ self::RETURN_COOKIE ] = $url;
	}

	/**
	 * Where to send a reader whose payment just succeeded: the page they subscribed from, marked
	 * with ?ap_payment=success. '' when nothing was remembered. Forgets the page, so it is used once.
	 */
	public static function consume_return_url() {
		$url = isset( $_COOKIE[ self::RETURN_COOKIE ] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_COOKIE[ self::RETURN_COOKIE ] ) ), '' ) : '';
		if ( isset( $_COOKIE[ self::RETURN_COOKIE ] ) && ! headers_sent() ) {
			setcookie( self::RETURN_COOKIE, '', self::return_cookie_options( time() - HOUR_IN_SECONDS ) );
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

	/*
	 * ------------------------------------------------------------------
	 * Pending checkouts (PayPal, Paystack, Flutterwave)
	 * ------------------------------------------------------------------
	 * The browser asks the server to start each payment. The server prices it and stores who is paying
	 * for what under a fresh reference, which is handed to the gateway (Paystack "reference", Flutterwave
	 * "tx_ref", PayPal "custom_id") and comes back in the webhook. The webhook can then activate the plan
	 * even if the reader closed the tab before the browser reported the payment.
	 */

	const PENDING_PREFIX = 'presspaywall_pending_';
	const PENDING_TTL    = 7 * DAY_IN_SECONDS;

	private static function pending_option( $reference ) {
		return self::PENDING_PREFIX . md5( (string) $reference );
	}

	private static function get_pending_checkout( $reference ) {
		if ( ! is_string( $reference ) || '' === $reference ) {
			return null;
		}
		$pending = get_option( self::pending_option( $reference ) );
		if ( ! is_array( $pending ) || empty( $pending['reference'] ) || ! hash_equals( $pending['reference'], $reference ) ) {
			return null;
		}
		if ( (int) $pending['created'] < time() - self::PENDING_TTL ) {
			return null;
		}
		return $pending;
	}

	private static function delete_pending_checkout( $reference ) {
		if ( is_string( $reference ) && '' !== $reference ) {
			delete_option( self::pending_option( $reference ) );
		}
	}

	/**
	 * Daily: forget checkouts that were started but never paid.
	 */
	public static function prune_pending_checkouts() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 500",
			$wpdb->esc_like( self::PENDING_PREFIX ) . '%'
		) );
		foreach ( $rows as $row ) {
			$pending = maybe_unserialize( $row->option_value );
			if ( ! is_array( $pending ) || (int) $pending['created'] < time() - self::PENDING_TTL ) {
				delete_option( $row->option_name );
			}
		}
	}

	/**
	 * AJAX: price a PayPal / Paystack / Flutterwave payment on the server and issue its reference.
	 * Returns { reference, amount, currency } for the browser to pass to the gateway's checkout.
	 */
	public function ajax_start_payment() {
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Please sign in or register to complete payment.' ) );
		}

		$gateway = isset( $_POST['gateway'] ) ? sanitize_key( wp_unslash( $_POST['gateway'] ) ) : '';
		// Stripe starts on the server (process_stripe_checkout); every other gateway, add-ons included, starts here.
		if ( 'stripe' === $gateway || ! array_key_exists( $gateway, self::payment_gateways() ) ) {
			wp_send_json_error( array( 'message' => 'Unknown payment method.' ) );
		}

		$user_id   = get_current_user_id();
		$plan_tier = isset( $_POST['plan_tier'] ) ? sanitize_key( wp_unslash( $_POST['plan_tier'] ) ) : 'monthly';
		$coupon    = isset( $_POST['coupon'] ) ? sanitize_text_field( wp_unslash( $_POST['coupon'] ) ) : '';
		if ( '' === $coupon && isset( $_COOKIE['ap_discount_code'] ) ) {
			$coupon = sanitize_text_field( wp_unslash( $_COOKIE['ap_discount_code'] ) );
		}

		$currency = isset( $_POST['currency'] ) ? self::normalize_currency( wp_unslash( $_POST['currency'] ) ) : '';
		if ( '' === $currency ) {
			$currency = self::normalize_currency( get_user_meta( $user_id, '_presspaywall_billing_currency', true ) ) ?: 'USD';
		}
		if ( PressPaywall_Geo::currency_locked() ) {
			$currency = PressPaywall_Geo::currency(); // Geo-pricing decides, not the form.
		}
		if ( ! self::gateway_allowed_for_currency( $gateway, $currency ) ) {
			wp_send_json_error( array( 'message' => self::wrong_gateway_message( $currency ) ) );
		}

		$seats = ( 'b2b' === $plan_tier ) ? self::get_requested_b2b_seats( $user_id ) : 0;
		$quote = self::get_plan_quote( $user_id, $plan_tier, $currency, $coupon, $seats );
		if ( is_wp_error( $quote ) ) {
			wp_send_json_error( array( 'message' => $quote->get_error_message() ) );
		}

		$prefixes  = array( 'paypal' => 'PP-PPL-', 'paystack' => 'PP-PSK-', 'flutterwave' => 'PP-FLW-' ); // Paystack allows only letters, digits, - . =
		// Add-on gateways get PP-XXX- from their slug. Letters and digits only, which every gateway accepts.
		$prefix    = isset( $prefixes[ $gateway ] ) ? $prefixes[ $gateway ] : 'PP-' . strtoupper( substr( preg_replace( '/[^a-z0-9]/', '', $gateway ), 0, 3 ) ) . '-';
		$reference = $prefix . strtoupper( wp_generate_password( 20, false ) );

		update_option( self::pending_option( $reference ), array(
			'reference' => $reference,
			'gateway'   => $gateway,
			'user_id'   => $user_id,
			'plan_tier' => $quote['plan_tier'],
			'coupon'    => isset( $quote['coupon'] ) ? (string) $quote['coupon'] : '',
			'currency'  => $quote['currency'],
			'seats'     => (int) $quote['seats'],
			'price'     => (float) $quote['price'],
			'created'   => time(),
		), false );
		update_user_meta( $user_id, '_presspaywall_billing_currency', $quote['currency'] );

		wp_send_json_success( array(
			'reference' => $reference,
			'amount'    => round( (float) $quote['price'], 2 ),
			'currency'  => $quote['currency'],
		) );
	}

	/**
	 * Shared tail of the PayPal / Paystack / Flutterwave webhooks: apply a verified payment to the
	 * checkout it was started for. $claim_ref is the same transaction key the browser path claims, so
	 * whichever arrives first activates the plan and the other is ignored.
	 */
	private static function complete_webhook_payment( $gateway, $claim_ref, $pending_ref, $paid_amount, $paid_currency ) {
		// Gateways resend events, and the browser may have applied this payment first.
		if ( self::user_for_transaction( $gateway, $claim_ref ) ) {
			self::delete_pending_checkout( $pending_ref );
			return new WP_REST_Response( array( 'status' => 'already_processed' ), 200 );
		}

		$pending = self::get_pending_checkout( $pending_ref );
		if ( ! $pending || $pending['gateway'] !== $gateway ) {
			// Not started by this site (or long expired). Record it so it can be matched by hand.
			self::log_payment_review( $gateway, $claim_ref, 0, sprintf( 'Webhook payment of %s %s with no matching checkout (reference %s).', $paid_amount, $paid_currency, $pending_ref ) );
			return new WP_REST_Response( array( 'status' => 'unknown_checkout' ), 200 );
		}

		$user_id = (int) $pending['user_id'];
		if ( ! get_userdata( $user_id ) ) {
			self::log_payment_review( $gateway, $claim_ref, $user_id, 'Webhook payment for a deleted account.' );
			return new WP_REST_Response( array( 'status' => 'unknown_user' ), 200 );
		}

		$quote = self::get_plan_quote( $user_id, $pending['plan_tier'], $pending['currency'], $pending['coupon'], (int) $pending['seats'] );
		if ( is_wp_error( $quote ) ) {
			self::log_payment_review( $gateway, $claim_ref, $user_id, $quote->get_error_message() );
			return new WP_REST_Response( array( 'status' => 'quote_failed' ), 200 );
		}

		// The price may have changed since the checkout started; the amount quoted then is what was agreed.
		$quote['price'] = min( (float) $quote['price'], (float) $pending['price'] );
		if ( ! self::payment_covers_quote( $quote, $paid_amount, $paid_currency ) ) {
			self::log_payment_review( $gateway, $claim_ref, $user_id, sprintf( 'Paid %s %s, expected %s %s for %s', $paid_amount, $paid_currency, $quote['price'], $quote['currency'], $pending['plan_tier'] ) );
			return new WP_REST_Response( array( 'status' => 'amount_mismatch' ), 200 );
		}

		if ( ! self::claim_transaction( $gateway, $claim_ref, $user_id ) ) {
			self::delete_pending_checkout( $pending_ref );
			return new WP_REST_Response( array( 'status' => 'already_processed' ), 200 );
		}

		self::complete_purchase( $user_id, $quote, $gateway, $claim_ref, $paid_amount );
		self::delete_pending_checkout( $pending_ref );
		return new WP_REST_Response( array( 'status' => 'success', 'message' => 'Subscriber activated' ), 200 );
	}

	/**
	 * For add-on gateways' webhooks: apply a payment the add-on has already verified with its gateway
	 * (signature checked, or the transaction re-fetched from the gateway's API with the secret key).
	 * $reference is the one presspaywallStartPayment() issued and the add-on passed to its checkout.
	 * Safe to call more than once for the same payment.
	 *
	 * @return string success | already_processed | unknown_checkout | unknown_user | quote_failed | amount_mismatch | wrong_gateway
	 */
	public static function confirm_gateway_payment( $gateway, $reference, $paid_amount, $paid_currency ) {
		$gateway = sanitize_key( $gateway );
		if ( ! array_key_exists( $gateway, self::addon_gateways() ) ) {
			return 'wrong_gateway';
		}
		$response = self::complete_webhook_payment( $gateway, (string) $reference, (string) $reference, (float) $paid_amount, strtoupper( (string) $paid_currency ) );
		$data     = $response->get_data();
		return isset( $data['status'] ) ? $data['status'] : 'unknown';
	}

	/**
	 * AJAX: the reader finished an add-on gateway's checkout. The add-on verifies the payment on the
	 * server through the presspaywall_verify_{gateway}_payment filter, which receives null and the
	 * reference and returns array( 'amount' => float, 'currency' => 'NGN'|'USD' ) for a successful
	 * payment, or a WP_Error. The browser's word alone never activates a plan.
	 */
	public function ajax_gateway_complete() {
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Please sign in to complete payment.' ) );
		}
		$gateway   = isset( $_POST['gateway'] ) ? sanitize_key( wp_unslash( $_POST['gateway'] ) ) : '';
		$reference = isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( $_POST['reference'] ) ) : '';
		if ( '' === $reference || ! array_key_exists( $gateway, self::addon_gateways() ) ) {
			wp_send_json_error( array( 'message' => 'Unknown payment method.' ) );
		}
		// Only references this site issued to this reader for this gateway (see ajax_start_payment()).
		// A missing checkout may already have been applied by the gateway's webhook.
		$pending = self::get_pending_checkout( $reference );
		if ( ! $pending || (int) $pending['user_id'] !== get_current_user_id() || $pending['gateway'] !== $gateway ) {
			if ( (int) self::user_for_transaction( $gateway, $reference ) === get_current_user_id() ) {
				wp_send_json_success( array( 'message' => 'Subscription successfully activated!', 'redirect' => self::consume_return_url() ) );
			}
			wp_send_json_error( array( 'message' => 'This checkout has expired. Please start again.' ) );
		}

		$verified = apply_filters( "presspaywall_verify_{$gateway}_payment", null, $reference );
		if ( is_wp_error( $verified ) ) {
			wp_send_json_error( array( 'message' => $verified->get_error_message() ) );
		}
		if ( ! is_array( $verified ) || ! isset( $verified['amount'], $verified['currency'] ) ) {
			wp_send_json_error( array( 'message' => 'We could not confirm this payment with the gateway. If you were charged, please contact us.' ) );
		}
		$this->finish_client_confirmed_payment( $gateway, $reference, (float) $verified['amount'], strtoupper( (string) $verified['currency'] ), $reference );
	}

	/**
	 * Account a claimed gateway transaction belongs to (see claim_transaction()), or 0.
	 */
	private static function user_for_transaction( $gateway, $reference ) {
		$record = json_decode( (string) get_option( 'presspaywall_txn_' . md5( $gateway . '|' . $reference ), '' ), true );
		return is_array( $record ) && ! empty( $record['user_id'] ) ? (int) $record['user_id'] : 0;
	}

	/**
	 * A gateway refund or chargeback. A full refund of the reader's current subscription removes access;
	 * partial refunds, and refunds of an older payment the reader has since renewed past, are logged for review.
	 *
	 * @param float|null $refunded Amount refunded, or null for a chargeback (always treated as full).
	 */
	private static function handle_gateway_reversal( $gateway, $reference, $refunded, $status ) {
		$user_id = self::user_for_transaction( $gateway, $reference );
		if ( ! $user_id ) {
			return new WP_REST_Response( array( 'status' => 'unknown_transaction' ), 200 );
		}

		if ( (string) get_user_meta( $user_id, '_presspaywall_subscription_id', true ) !== (string) $reference ) {
			self::log_payment_review( $gateway, $reference, $user_id, ucfirst( $status ) . ' on an earlier payment; current access left unchanged.' );
			return new WP_REST_Response( array( 'status' => 'not_current_subscription' ), 200 );
		}

		if ( null !== $refunded ) {
			$paid = 0.0;
			$history = get_user_meta( $user_id, '_presspaywall_subscription_history', true );
			foreach ( is_array( $history ) ? $history : array() as $entry ) {
				if ( isset( $entry['subscription_id'], $entry['price'] ) && (string) $entry['subscription_id'] === (string) $reference && (float) $entry['price'] > 0 ) {
					$paid = (float) $entry['price'];
				}
			}
			if ( $paid > 0 && (float) $refunded + 0.01 < $paid ) {
				self::log_payment_review( $gateway, $reference, $user_id, sprintf( 'Partial refund of %s (paid %s); access left unchanged.', $refunded, $paid ) );
				return new WP_REST_Response( array( 'status' => 'partial_refund' ), 200 );
			}
		}

		self::revoke_access( $user_id, $status, $reference, $gateway );
		return new WP_REST_Response( array( 'status' => 'revoked' ), 200 );
	}

	/**
	 * POST /webhook/paystack. Signed with HMAC-SHA512 of the raw body using the secret key.
	 * Events: charge.success (activate), refund.processed (remove access).
	 */
	public function handle_paystack_webhook( WP_REST_Request $request ) {
		$settings = get_option( 'presspaywall_settings', array() );
		$secret   = isset( $settings['paystack_secret_key'] ) ? trim( $settings['paystack_secret_key'] ) : '';
		$payload  = $request->get_body();
		$sig      = (string) $request->get_header( 'x-paystack-signature' );

		if ( '' === $secret || 'mock' === $secret ) {
			return new WP_REST_Response( array( 'status' => 'not_configured' ), 503 );
		}
		if ( '' === $payload || '' === $sig || ! hash_equals( hash_hmac( 'sha512', $payload, $secret ), strtolower( $sig ) ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid_signature' ), 401 );
		}

		$event = json_decode( $payload, true );
		$type  = isset( $event['event'] ) ? (string) $event['event'] : '';
		$data  = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();

		if ( 'charge.success' === $type ) {
			if ( ! isset( $data['status'], $data['reference'], $data['amount'], $data['currency'] ) || 'success' !== $data['status'] ) {
				return new WP_REST_Response( array( 'status' => 'ignored' ), 200 );
			}
			// Paystack amounts are in the currency's subunit (kobo / cents).
			return self::complete_webhook_payment( 'paystack', (string) $data['reference'], (string) $data['reference'], ( (int) $data['amount'] ) / 100, strtoupper( $data['currency'] ) );
		}

		if ( 'refund.processed' === $type && ! empty( $data['transaction_reference'] ) ) {
			$refunded = isset( $data['amount'] ) ? ( (int) $data['amount'] ) / 100 : null;
			return self::handle_gateway_reversal( 'paystack', (string) $data['transaction_reference'], $refunded, 'refunded' );
		}

		return new WP_REST_Response( array( 'status' => 'unhandled_event' ), 200 );
	}

	/**
	 * POST /webhook/flutterwave. Flutterwave sends the "secret hash" set in its dashboard in the
	 * verif-hash header; the transaction is then re-verified with the API, as Flutterwave recommends.
	 * Event: charge.completed.
	 */
	public function handle_flutterwave_webhook( WP_REST_Request $request ) {
		$settings = get_option( 'presspaywall_settings', array() );
		$secret   = isset( $settings['flutterwave_secret_key'] ) ? trim( $settings['flutterwave_secret_key'] ) : '';
		$hash     = isset( $settings['flutterwave_webhook_hash'] ) ? trim( $settings['flutterwave_webhook_hash'] ) : '';
		$given    = (string) $request->get_header( 'verif-hash' );

		if ( '' === $secret || 'mock' === $secret || '' === $hash ) {
			return new WP_REST_Response( array( 'status' => 'not_configured' ), 503 );
		}
		if ( '' === $given || ! hash_equals( $hash, $given ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid_signature' ), 401 );
		}

		$event = json_decode( $request->get_body(), true );
		$type  = isset( $event['event'] ) ? (string) $event['event'] : ( isset( $event['event.type'] ) ? (string) $event['event.type'] : '' );
		$data  = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();

		if ( 'charge.completed' !== $type || empty( $data['id'] ) ) {
			return new WP_REST_Response( array( 'status' => 'unhandled_event' ), 200 );
		}

		// Never trust the webhook body for the amount: ask Flutterwave.
		$response = wp_remote_get(
			'https://api.flutterwave.com/v3/transactions/' . rawurlencode( (string) $data['id'] ) . '/verify',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $secret ),
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_REST_Response( array( 'status' => 'gateway_unreachable' ), 503 ); // Flutterwave retries.
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$txn  = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
		if ( ! isset( $body['status'], $txn['status'], $txn['id'], $txn['amount'], $txn['currency'], $txn['tx_ref'] ) || 'success' !== $body['status'] || 'successful' !== $txn['status'] ) {
			return new WP_REST_Response( array( 'status' => 'not_successful' ), 200 );
		}

		// Claimed by Flutterwave's transaction id, the same key the browser path uses.
		return self::complete_webhook_payment( 'flutterwave', (string) $txn['id'], (string) $txn['tx_ref'], (float) $txn['amount'], strtoupper( $txn['currency'] ) );
	}

	/**
	 * PayPal REST access token, or '' on failure.
	 */
	private static function paypal_access_token( $settings, &$api_base = null ) {
		$client_id = isset( $settings['paypal_client_id'] ) ? trim( $settings['paypal_client_id'] ) : '';
		$secret    = isset( $settings['paypal_secret'] ) ? trim( $settings['paypal_secret'] ) : '';
		$api_base  = ! empty( $settings['paypal_sandbox'] ) ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
		if ( '' === $client_id || '' === $secret ) {
			return '';
		}
		$response = wp_remote_post(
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
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return isset( $data['access_token'] ) ? (string) $data['access_token'] : '';
	}

	/**
	 * Remember which order a PayPal capture belongs to, so refunds and disputes (which name the
	 * capture) can be traced to the order that activated the plan.
	 */
	private static function remember_paypal_capture( $capture_id, $order_id ) {
		if ( '' !== (string) $capture_id && '' !== (string) $order_id ) {
			update_option( 'presspaywall_ppcap_' . md5( (string) $capture_id ), (string) $order_id, false );
		}
	}

	private static function paypal_order_for_capture( $capture_id ) {
		return (string) get_option( 'presspaywall_ppcap_' . md5( (string) $capture_id ), '' );
	}

	/**
	 * POST /webhook/paypal. Verified with PayPal's verify-webhook-signature API against the Webhook ID.
	 * Events: PAYMENT.CAPTURE.COMPLETED (activate), PAYMENT.CAPTURE.REFUNDED / PAYMENT.CAPTURE.REVERSED
	 * and CUSTOMER.DISPUTE.CREATED (remove access).
	 */
	public function handle_paypal_webhook( WP_REST_Request $request ) {
		$settings   = get_option( 'presspaywall_settings', array() );
		$webhook_id = isset( $settings['paypal_webhook_id'] ) ? trim( $settings['paypal_webhook_id'] ) : '';
		$payload    = $request->get_body();

		if ( '' === $webhook_id ) {
			return new WP_REST_Response( array( 'status' => 'not_configured' ), 503 );
		}
		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) || empty( $event['event_type'] ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid_payload' ), 400 );
		}

		$api_base = '';
		$token    = self::paypal_access_token( $settings, $api_base );
		if ( '' === $token ) {
			return new WP_REST_Response( array( 'status' => 'gateway_unreachable' ), 503 ); // PayPal retries.
		}

		// The event goes back to PayPal byte for byte, so build the JSON around the raw body.
		$headers = array();
		foreach ( array( 'auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time' ) as $field ) {
			$headers[ $field ] = (string) $request->get_header( 'paypal-' . str_replace( '_', '-', $field ) );
			if ( '' === $headers[ $field ] ) {
				return new WP_REST_Response( array( 'status' => 'invalid_signature' ), 401 );
			}
		}
		$verify_body = substr( wp_json_encode( array_merge( $headers, array( 'webhook_id' => $webhook_id ) ) ), 0, -1 ) . ',"webhook_event":' . $payload . '}';

		$verify = wp_remote_post(
			$api_base . '/v1/notifications/verify-webhook-signature',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => $verify_body,
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $verify ) ) {
			return new WP_REST_Response( array( 'status' => 'gateway_unreachable' ), 503 );
		}
		$result = json_decode( wp_remote_retrieve_body( $verify ), true );
		if ( ! isset( $result['verification_status'] ) || 'SUCCESS' !== $result['verification_status'] ) {
			return new WP_REST_Response( array( 'status' => 'invalid_signature' ), 401 );
		}

		$resource = isset( $event['resource'] ) && is_array( $event['resource'] ) ? $event['resource'] : array();

		switch ( $event['event_type'] ) {
			case 'PAYMENT.CAPTURE.COMPLETED':
				$order_id = isset( $resource['supplementary_data']['related_ids']['order_id'] ) ? (string) $resource['supplementary_data']['related_ids']['order_id'] : '';
				if ( '' === $order_id || empty( $resource['id'] ) || ! isset( $resource['status'], $resource['amount']['value'], $resource['amount']['currency_code'] ) || 'COMPLETED' !== $resource['status'] ) {
					return new WP_REST_Response( array( 'status' => 'ignored' ), 200 );
				}
				self::remember_paypal_capture( $resource['id'], $order_id );
				// Claimed by order id, the same key the browser path uses.
				return self::complete_webhook_payment( 'paypal', $order_id, isset( $resource['custom_id'] ) ? (string) $resource['custom_id'] : '', (float) $resource['amount']['value'], strtoupper( $resource['amount']['currency_code'] ) );

			case 'PAYMENT.CAPTURE.REFUNDED':
				// The resource is the refund; its "up" link points at the refunded capture.
				$capture_id = '';
				foreach ( isset( $resource['links'] ) && is_array( $resource['links'] ) ? $resource['links'] : array() as $link ) {
					if ( isset( $link['rel'], $link['href'] ) && 'up' === $link['rel'] && preg_match( '#/captures/([A-Za-z0-9-]+)#', $link['href'], $m ) ) {
						$capture_id = $m[1];
					}
				}
				$refunded = isset( $resource['amount']['value'] ) ? (float) $resource['amount']['value'] : null;
				return self::handle_gateway_reversal( 'paypal', self::paypal_order_for_capture( $capture_id ), $refunded, 'refunded' );

			case 'PAYMENT.CAPTURE.REVERSED':
				return self::handle_gateway_reversal( 'paypal', self::paypal_order_for_capture( isset( $resource['id'] ) ? $resource['id'] : '' ), null, 'disputed' );

			case 'CUSTOMER.DISPUTE.CREATED':
				$capture_id = isset( $resource['disputed_transactions'][0]['seller_transaction_id'] ) ? (string) $resource['disputed_transactions'][0]['seller_transaction_id'] : '';
				return self::handle_gateway_reversal( 'paypal', self::paypal_order_for_capture( $capture_id ), null, 'disputed' );
		}

		return new WP_REST_Response( array( 'status' => 'unhandled_event' ), 200 );
	}

	/**
	 * Process payment redirects (Specifically Stripe Checkout Session creator).
	 */
	public function process_stripe_checkout( $user_id, $plan_tier = 'monthly', $coupon = '' ) {
		$settings = get_option( 'presspaywall_settings', array() );
		$sec_key  = isset( $settings['stripe_secret_key'] ) ? trim( $settings['stripe_secret_key'] ) : '';

		if ( empty( $sec_key ) ) {
			return new WP_Error( 'stripe_error', 'Stripe payment gateway is not fully configured by administrator.' );
		}

		$currency = self::normalize_currency( get_user_meta( $user_id, '_presspaywall_billing_currency', true ) );
		if ( '' === $currency ) {
			$currency = self::normalize_currency( isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD' );
		}
		if ( '' === $currency ) {
			$currency = 'USD';
		}
		if ( PressPaywall_Geo::currency_locked() ) {
			$currency = PressPaywall_Geo::currency(); // Charge in the visitor's geo currency.
			update_user_meta( $user_id, '_presspaywall_billing_currency', $currency );
		}
		if ( ! self::gateway_allowed_for_currency( 'stripe', $currency, $settings ) ) {
			return new WP_Error( 'wrong_gateway', self::wrong_gateway_message( $currency, $settings ) );
		}

		$plan_tier = sanitize_key( $plan_tier );
		$seats     = ( 'b2b' === $plan_tier ) ? self::get_requested_b2b_seats( $user_id ) : 0;
		$quote     = self::get_plan_quote( $user_id, $plan_tier, $currency, $coupon, $seats );
		if ( is_wp_error( $quote ) ) {
			return $quote;
		}

		// Stripe billing cadence per tier
		$interval       = 'month';
		$interval_count = 1;
		$mode           = 'subscription';
		$product_name   = 'PressPaywall Monthly Premium';

		if ( 0 === strpos( $plan_tier, 'custom_' ) ) {
			$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
			$cplan        = $custom_plans[ (int) substr( $plan_tier, 7 ) ];
			$mode         = 'payment'; // One-time charge mode
			$product_name = wp_strip_all_tags( $cplan['name'] );
		} else {
			switch ( $plan_tier ) {
				case 'b2b':
					$interval     = 'year';
					$product_name = 'PressPaywall Corporate B2B - ' . $quote['seats'] . ' Seats';
					break;
				case 'quarterly':
					$interval_count = 3;
					$product_name   = 'PressPaywall Quarterly Premium';
					break;
				case 'biannually':
					$interval_count = 6;
					$product_name   = 'PressPaywall Semi-Annual Premium';
					break;
				case 'annually':
					$interval     = 'year';
					$product_name = 'PressPaywall Annual Premium';
					break;
				case 'lifetime':
					$mode         = 'payment'; // One-time charge mode
					$product_name = 'PressPaywall Lifetime Premium';
					break;
			}
		}

		$unit_amount = (int) round( $quote['price'] * 100 );

		if ( ! empty( $quote['coupon'] ) ) {
			// Tag user meta so checkout success hooks retrieve it
			update_user_meta( $user_id, '_presspaywall_discount_code', $quote['coupon'] );
		}

		$user        = get_userdata( $user_id );
		$profile_id  = $this->find_page_with_shortcode( 'presspaywall_profile' );
		$profile_url = $profile_id ? get_permalink( $profile_id ) : home_url();

		$success_url = add_query_arg( array( 'payment' => 'success', 'gateway' => 'stripe' ), $profile_url );
		$cancel_url  = add_query_arg( array( 'payment' => 'cancel' ), $profile_url );

		// Format direct POST payload for Stripe Checkout session REST endpoint.
		// Metadata is set server-side and comes back inside the signed webhook, so the webhook can trust it.
		$body = array(
			'success_url'          => $success_url,
			'cancel_url'           => $cancel_url,
			'mode'                 => $mode,
			'customer_email'       => $user->user_email,
			'client_reference_id'  => (string) $user_id,
			'payment_method_types[0]' => 'card',
			'line_items[0][price_data][currency]'              => strtolower( $quote['currency'] ),
			'line_items[0][price_data][product_data][name]'    => $product_name,
			'line_items[0][price_data][product_data][description]' => 'Full access bypass for metered article limit.',
			'line_items[0][price_data][unit_amount]'           => $unit_amount,
			'line_items[0][quantity]'                          => 1,
			'metadata[user_id]'         => $user_id,
			'metadata[plan_tier]'       => $plan_tier,
			'metadata[currency]'        => $quote['currency'],
			'metadata[seats]'           => $quote['seats'],
			'metadata[expected_amount]' => $unit_amount,
		);
		if ( ! empty( $quote['coupon'] ) ) {
			$body['metadata[coupon_code]'] = $quote['coupon'];
		}

		// If it's a subscription mode, we set the recurring parameters
		if ( $mode === 'subscription' ) {
			$body['line_items[0][price_data][recurring][interval]'] = $interval;
			if ( $interval_count > 1 ) {
				$body['line_items[0][price_data][recurring][interval_count]'] = $interval_count;
			}
		} else {
			// One-time payments need a Customer too, so refunds/disputes can be traced back to the reader.
			$body['customer_creation'] = 'always';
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
		$settings = get_option( 'presspaywall_settings', array() );
		$sec_key  = isset( $settings['stripe_secret_key'] ) ? trim( $settings['stripe_secret_key'] ) : '';
		$customer_id = get_user_meta( $user_id, '_presspaywall_stripe_customer_id', true );

		if ( empty( $sec_key ) ) {
			return new WP_Error( 'stripe_error', 'Stripe gateway is not fully configured.' );
		}

		if ( empty( $customer_id ) ) {
			return new WP_Error( 'stripe_error', 'No Stripe Customer associated with your account yet.' );
		}

		$profile_id = $this->find_page_with_shortcode( 'presspaywall_profile' );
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
	 * Callback handler: Stripe Webhook processor.
	 */
	public function handle_gateway_webhook( WP_REST_Request $request ) {
		$settings = get_option( 'presspaywall_settings', array() );
		$sig_sec  = isset( $settings['stripe_webhook_secret'] ) ? trim( $settings['stripe_webhook_secret'] ) : '';

		$payload    = $request->get_body();
		$sig_header = $request->get_header( 'stripe-signature' );

		if ( empty( $payload ) ) {
			return new WP_REST_Response( array( 'status' => 'empty_payload' ), 400 );
		}

		// Every event must be signed. Without a configured secret we cannot tell Stripe from a forger,
		// so refuse to process anything (Stripe will retry once the secret is set).
		if ( empty( $sig_sec ) ) {
			return new WP_REST_Response( array( 'status' => 'webhook_secret_not_configured' ), 503 );
		}
		if ( empty( $sig_header ) || ! $this->verify_stripe_signature( $payload, $sig_header, $sig_sec ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid_signature' ), 401 );
		}

		$event = json_decode( $payload, true );

		if ( ! isset( $event['type'] ) ) {
			return new WP_REST_Response( array( 'status' => 'missing_type' ), 400 );
		}

		$object = isset( $event['data']['object'] ) && is_array( $event['data']['object'] ) ? $event['data']['object'] : array();

		// Subscription lifecycle: renewals, cancellations, refunds and chargebacks
		switch ( $event['type'] ) {
			case 'invoice.paid':
				return $this->handle_stripe_invoice_paid( $object );
			case 'customer.subscription.deleted':
				return $this->handle_stripe_subscription_deleted( $object );
			case 'charge.refunded':
				return $this->handle_stripe_charge_refunded( $object );
			case 'charge.dispute.created':
				return $this->handle_stripe_dispute_created( $object, $settings );
		}

		$handled_types = array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' );
		if ( ! in_array( $event['type'], $handled_types, true ) ) {
			return new WP_REST_Response( array( 'status' => 'unhandled_event' ), 200 );
		}

		$session = isset( $event['data']['object'] ) ? $event['data']['object'] : array();
		$user_id = isset( $session['metadata']['user_id'] ) ? (int) $session['metadata']['user_id'] : 0;

		if ( ! $user_id || ! get_userdata( $user_id ) || empty( $session['id'] ) ) {
			return new WP_REST_Response( array( 'status' => 'unknown_user' ), 200 );
		}

		// Payment must actually have been collected (async methods complete later).
		if ( ! isset( $session['payment_status'] ) || ! in_array( $session['payment_status'], array( 'paid', 'no_payment_required' ), true ) ) {
			return new WP_REST_Response( array( 'status' => 'payment_pending' ), 200 );
		}

		$plan_tier = isset( $session['metadata']['plan_tier'] ) ? sanitize_key( $session['metadata']['plan_tier'] ) : 'monthly';
		$currency  = strtoupper( isset( $session['currency'] ) ? $session['currency'] : '' );
		$seats     = isset( $session['metadata']['seats'] ) ? (int) $session['metadata']['seats'] : 0;
		$expected  = isset( $session['metadata']['expected_amount'] ) ? (int) $session['metadata']['expected_amount'] : -1;
		$paid      = isset( $session['amount_total'] ) ? (int) $session['amount_total'] : 0;

		// Plan term and B2B seats come from our own signed metadata; coupon pricing was already applied when the session was created.
		$quote = self::get_plan_quote( $user_id, $plan_tier, $currency, '', $seats );
		if ( is_wp_error( $quote ) || $expected < 0 || $paid < $expected || ( isset( $session['metadata']['currency'] ) ? strtoupper( $session['metadata']['currency'] ) : '' ) !== $currency ) {
			self::log_payment_review( 'stripe', $session['id'], $user_id, 'Stripe session did not match expected plan/amount.' );
			return new WP_REST_Response( array( 'status' => 'amount_mismatch' ), 200 );
		}

		if ( ! empty( $session['metadata']['coupon_code'] ) ) {
			$quote['coupon'] = strtoupper( sanitize_text_field( $session['metadata']['coupon_code'] ) );
		}

		// Stripe retries and replays: each Checkout Session activates at most once.
		if ( ! self::claim_transaction( 'stripe', $session['id'], $user_id ) ) {
			return new WP_REST_Response( array( 'status' => 'already_processed' ), 200 );
		}

		$customer_id = ! empty( $session['customer'] ) ? sanitize_text_field( $session['customer'] ) : '';
		if ( ! empty( $customer_id ) ) {
			update_user_meta( $user_id, '_presspaywall_stripe_customer_id', $customer_id );
		}

		$sub_id = ! empty( $session['subscription'] ) ? sanitize_text_field( $session['subscription'] ) : 'str_one_time_' . sanitize_text_field( $session['id'] );

		self::complete_purchase( $user_id, $quote, 'stripe', $sub_id, $paid / 100 );
		return new WP_REST_Response( array( 'status' => 'success', 'message' => 'Subscriber activated' ), 200 );
	}

	/**
	 * Find the single user whose meta $key equals $value.
	 */
	private static function find_user_by_meta( $key, $value ) {
		if ( empty( $value ) ) {
			return 0;
		}
		$users = get_users( array(
			'meta_key'   => $key,
			'meta_value' => $value,
			'number'     => 2,
			'fields'     => 'ID',
		) );
		return 1 === count( $users ) ? (int) $users[0] : 0;
	}

	/**
	 * Remove a user's paid access immediately (refund / chargeback). B2B members lose access with their admin.
	 */
	public static function revoke_access( $user_id, $status, $reference, $gateway = 'stripe' ) {
		update_user_meta( $user_id, '_presspaywall_expire_date', time() - 1 );
		update_user_meta( $user_id, '_presspaywall_subscription_status', $status );

		$history = get_user_meta( $user_id, '_presspaywall_subscription_history', true );
		$history = is_array( $history ) ? $history : array();
		$history[] = array(
			'timestamp'       => time(),
			'gateway'         => $gateway,
			'subscription_id' => $reference,
			'price'           => 0,
			'currency'        => get_user_meta( $user_id, '_presspaywall_billing_currency', true ) ?: 'USD',
			'plan_tier'       => $status,
			'expire_date'     => time() - 1,
		);
		update_user_meta( $user_id, '_presspaywall_subscription_history', $history );

		self::log_payment_review( $gateway, $reference, $user_id, 'Access revoked: ' . $status );
		do_action( 'presspaywall_subscription_revoked', $user_id, $status, $reference );
	}

	/**
	 * invoice.paid: extend access for each successful renewal charge.
	 */
	private function handle_stripe_invoice_paid( $invoice ) {
		// The first invoice is covered by checkout.session.completed.
		if ( empty( $invoice['id'] ) || ( isset( $invoice['billing_reason'] ) && 'subscription_create' === $invoice['billing_reason'] ) ) {
			return new WP_REST_Response( array( 'status' => 'ignored' ), 200 );
		}

		// Older API versions put the subscription on the invoice; newer ones under parent.subscription_details.
		$sub_id = '';
		if ( ! empty( $invoice['subscription'] ) && is_string( $invoice['subscription'] ) ) {
			$sub_id = $invoice['subscription'];
		} elseif ( ! empty( $invoice['parent']['subscription_details']['subscription'] ) ) {
			$sub_id = $invoice['parent']['subscription_details']['subscription'];
		}
		if ( '' === $sub_id ) {
			return new WP_REST_Response( array( 'status' => 'not_a_subscription' ), 200 );
		}

		$user_id = self::find_user_by_meta( '_presspaywall_subscription_id', $sub_id );
		if ( ! $user_id ) {
			return new WP_REST_Response( array( 'status' => 'unknown_subscription' ), 200 );
		}

		// Access runs to the end of the newly paid period (plus a day's grace for webhook timing).
		$period_end = 0;
		$lines      = isset( $invoice['lines']['data'] ) && is_array( $invoice['lines']['data'] ) ? $invoice['lines']['data'] : array();
		foreach ( $lines as $line ) {
			if ( isset( $line['period']['end'] ) ) {
				$period_end = max( $period_end, (int) $line['period']['end'] );
			}
		}
		if ( $period_end <= time() ) {
			self::log_payment_review( 'stripe', $invoice['id'], $user_id, 'Renewal invoice had no future billing period.' );
			return new WP_REST_Response( array( 'status' => 'no_period' ), 200 );
		}

		if ( ! self::claim_transaction( 'stripe_invoice', $invoice['id'], $user_id ) ) {
			return new WP_REST_Response( array( 'status' => 'already_processed' ), 200 );
		}

		$new_expire = max( (int) get_user_meta( $user_id, '_presspaywall_expire_date', true ), $period_end + DAY_IN_SECONDS );
		$amount     = isset( $invoice['amount_paid'] ) ? ( (int) $invoice['amount_paid'] ) / 100 : 0.0;

		update_user_meta( $user_id, '_presspaywall_expire_date', $new_expire );
		update_user_meta( $user_id, '_presspaywall_subscription_status', 'active' );
		foreach ( array( '30d', '14d', '7d', '3d', '1d' ) as $flag ) {
			delete_user_meta( $user_id, '_presspaywall_sent_' . $flag . '_reminder' );
		}
		delete_user_meta( $user_id, '_presspaywall_sent_expired_email' );

		$history   = get_user_meta( $user_id, '_presspaywall_subscription_history', true );
		$history   = is_array( $history ) ? $history : array();
		$history[] = array(
			'timestamp'       => time(),
			'gateway'         => 'stripe',
			'subscription_id' => $sub_id,
			'price'           => $amount,
			'currency'        => strtoupper( isset( $invoice['currency'] ) ? $invoice['currency'] : 'USD' ),
			'plan_tier'       => get_user_meta( $user_id, '_presspaywall_plan_tier', true ) ?: 'monthly',
			'expire_date'     => $new_expire,
		);
		update_user_meta( $user_id, '_presspaywall_subscription_history', $history );

		self::log_revenue( 'stripe', $amount, isset( $invoice['currency'] ) ? $invoice['currency'] : '' );
		do_action( 'presspaywall_subscription_renewed', $user_id, $new_expire, 'stripe', $sub_id );

		return new WP_REST_Response( array( 'status' => 'renewed' ), 200 );
	}

	/**
	 * customer.subscription.deleted: no more renewals. Access continues to the end of the paid period.
	 */
	private function handle_stripe_subscription_deleted( $subscription ) {
		$user_id = self::find_user_by_meta( '_presspaywall_subscription_id', isset( $subscription['id'] ) ? $subscription['id'] : '' );
		if ( $user_id ) {
			update_user_meta( $user_id, '_presspaywall_subscription_status', 'cancelled' );
		}
		return new WP_REST_Response( array( 'status' => $user_id ? 'cancelled' : 'unknown_subscription' ), 200 );
	}

	/**
	 * charge.refunded: a full refund removes access; partial refunds are flagged for review.
	 */
	private function handle_stripe_charge_refunded( $charge ) {
		$user_id = self::find_user_by_meta( '_presspaywall_stripe_customer_id', isset( $charge['customer'] ) ? $charge['customer'] : '' );
		if ( ! $user_id || empty( $charge['id'] ) ) {
			return new WP_REST_Response( array( 'status' => 'unknown_customer' ), 200 );
		}

		$fully_refunded = ! empty( $charge['refunded'] )
			|| ( isset( $charge['amount'], $charge['amount_refunded'] ) && (int) $charge['amount_refunded'] >= (int) $charge['amount'] );

		if ( ! $fully_refunded ) {
			self::log_payment_review( 'stripe', $charge['id'], $user_id, 'Partial refund issued; access left unchanged.' );
			return new WP_REST_Response( array( 'status' => 'partial_refund' ), 200 );
		}

		self::revoke_access( $user_id, 'refunded', $charge['id'] );
		return new WP_REST_Response( array( 'status' => 'revoked' ), 200 );
	}

	/**
	 * charge.dispute.created: a chargeback removes access straight away.
	 */
	private function handle_stripe_dispute_created( $dispute, $settings ) {
		$charge_id = isset( $dispute['charge'] ) && is_string( $dispute['charge'] ) ? $dispute['charge'] : '';
		$sec_key   = isset( $settings['stripe_secret_key'] ) ? trim( $settings['stripe_secret_key'] ) : '';
		if ( '' === $charge_id || '' === $sec_key ) {
			return new WP_REST_Response( array( 'status' => 'missing_charge' ), 200 );
		}

		// Disputes don't carry the customer, so look the charge up.
		$response = wp_remote_get(
			'https://api.stripe.com/v1/charges/' . rawurlencode( $charge_id ),
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $sec_key ),
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $response ) ) {
			// Let Stripe retry the webhook later.
			return new WP_REST_Response( array( 'status' => 'stripe_unreachable' ), 503 );
		}
		$charge  = json_decode( wp_remote_retrieve_body( $response ), true );
		$user_id = self::find_user_by_meta( '_presspaywall_stripe_customer_id', isset( $charge['customer'] ) ? $charge['customer'] : '' );

		if ( $user_id ) {
			self::revoke_access( $user_id, 'disputed', $charge_id );
		}
		return new WP_REST_Response( array( 'status' => $user_id ? 'revoked' : 'unknown_customer' ), 200 );
	}

	/**
	 * SDK-Free Stripe Signature Verification helper.
	 */
	private function verify_stripe_signature( $payload, $sig_header, $sig_secret ) {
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

		if ( empty( $t ) || ! ctype_digit( $t ) || empty( $signatures ) ) {
			return false;
		}

		// Reject stale signatures so captured events can't be replayed later (Stripe's default tolerance).
		if ( abs( time() - (int) $t ) > 300 ) {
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
	 * AJAX endpoint: Process server-side verification of PayPal order status.
	 */
	public function ajax_paypal_complete() {
		// Nonce check
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? sanitize_text_field( wp_unslash( $_POST['order_id'] ) ) : '';

		// PayPal order IDs are alphanumeric; reject anything that could alter the API path.
		if ( empty( $order_id ) || ! preg_match( '/^[A-Za-z0-9-]{5,64}$/', $order_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction payload.' ) );
		}

		$settings = get_option( 'presspaywall_settings', array() );
		$client_id = isset( $settings['paypal_client_id'] ) ? trim( $settings['paypal_client_id'] ) : '';
		$secret    = isset( $settings['paypal_secret'] ) ? trim( $settings['paypal_secret'] ) : '';
		$mode      = isset( $settings['paypal_sandbox'] ) && $settings['paypal_sandbox'] ? 'sandbox' : 'live';

		if ( empty( $client_id ) || empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'PayPal credentials not fully configured.' ) );
		}

		// 1. Fetch OAuth Token from PayPal API
		$api_base = ( $mode === 'sandbox' ) ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';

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

		if ( ! isset( $order_data['status'] ) || $order_data['status'] !== 'COMPLETED' || empty( $order_data['id'] ) ) {
			wp_send_json_error( array( 'message' => 'Transaction was not successfully completed.' ) );
		}

		// Sum the captured amounts; all captures must be in one currency and completed.
		$paid_amount   = 0.0;
		$paid_currency = '';
		$units         = isset( $order_data['purchase_units'] ) && is_array( $order_data['purchase_units'] ) ? $order_data['purchase_units'] : array();
		foreach ( $units as $unit ) {
			$captures = isset( $unit['payments']['captures'] ) && is_array( $unit['payments']['captures'] ) ? $unit['payments']['captures'] : array();
			foreach ( $captures as $capture ) {
				if ( ! isset( $capture['status'], $capture['amount']['value'], $capture['amount']['currency_code'] ) || 'COMPLETED' !== $capture['status'] ) {
					continue;
				}
				if ( '' !== $paid_currency && $paid_currency !== $capture['amount']['currency_code'] ) {
					wp_send_json_error( array( 'message' => 'Mixed-currency payments are not supported.' ) );
				}
				$paid_currency = $capture['amount']['currency_code'];
				$paid_amount  += (float) $capture['amount']['value'];
				if ( ! empty( $capture['id'] ) ) {
					self::remember_paypal_capture( $capture['id'], $order_data['id'] );
				}
			}
		}

		if ( $paid_amount <= 0 ) {
			wp_send_json_error( array( 'message' => 'No completed payment was found on this order.' ) );
		}

		$pending_ref = isset( $units[0]['custom_id'] ) ? (string) $units[0]['custom_id'] : '';
		$this->finish_client_confirmed_payment( 'paypal', $order_data['id'], $paid_amount, $paid_currency, $pending_ref );
	}

	/**
	 * Verify Paystack transaction and complete checkout.
	 */
	public function ajax_paystack_complete() {
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$reference = isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( $_POST['reference'] ) ) : '';
		if ( empty( $reference ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction reference.' ) );
		}

		$settings = get_option( 'presspaywall_settings', array() );
		$secret   = isset( $settings['paystack_secret_key'] ) ? trim( $settings['paystack_secret_key'] ) : '';

		if ( empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'Paystack secret key is not configured.' ) );
		}

		if ( 'mock' === $secret && self::mock_payments_enabled() ) {
			$this->finish_mock_client_payment( 'paystack', $reference );
		}

		// Verify transaction via Paystack API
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
			wp_send_json_error( array( 'message' => 'Could not reach Paystack to verify the payment.' ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['status'] ) || true !== $body['status'] || ! isset( $body['data']['status'] ) || 'success' !== $body['data']['status'] ) {
			wp_send_json_error( array( 'message' => 'Paystack transaction verification failed.' ) );
		}

		$data = $body['data'];
		if ( ! isset( $data['amount'], $data['currency'], $data['reference'] ) ) {
			wp_send_json_error( array( 'message' => 'Paystack transaction verification failed.' ) );
		}

		// Paystack reports amounts in the currency's subunit (kobo / cents).
		$this->finish_client_confirmed_payment( 'paystack', (string) $data['reference'], ( (int) $data['amount'] ) / 100, $data['currency'], (string) $data['reference'] );
	}

	/**
	 * Verify Flutterwave transaction and complete checkout.
	 */
	public function ajax_flutterwave_complete() {
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$transaction_id = isset( $_POST['transaction_id'] ) ? sanitize_text_field( wp_unslash( $_POST['transaction_id'] ) ) : '';
		if ( empty( $transaction_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction ID.' ) );
		}

		$settings = get_option( 'presspaywall_settings', array() );
		$secret   = isset( $settings['flutterwave_secret_key'] ) ? trim( $settings['flutterwave_secret_key'] ) : '';

		if ( empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'Flutterwave secret key is not configured.' ) );
		}

		if ( 'mock' === $secret && self::mock_payments_enabled() ) {
			$this->finish_mock_client_payment( 'flutterwave', $transaction_id );
		}

		// Verify transaction via Flutterwave API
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
			wp_send_json_error( array( 'message' => 'Could not reach Flutterwave to verify the payment.' ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! isset( $body['status'] ) || 'success' !== $body['status'] || ! isset( $body['data']['status'] ) || 'successful' !== $body['data']['status'] ) {
			wp_send_json_error( array( 'message' => 'Flutterwave transaction verification failed.' ) );
		}

		$data = $body['data'];
		if ( ! isset( $data['id'], $data['amount'], $data['currency'] ) ) {
			wp_send_json_error( array( 'message' => 'Flutterwave transaction verification failed.' ) );
		}

		// Claim by Flutterwave's canonical transaction id, not the client-supplied value.
		$this->finish_client_confirmed_payment( 'flutterwave', (string) $data['id'], (float) $data['amount'], $data['currency'], isset( $data['tx_ref'] ) ? (string) $data['tx_ref'] : '' );
	}

	/**
	 * Development-only path for the 'mock' gateway secret: treat the payment as exactly the quoted price.
	 */
	private function finish_mock_client_payment( $gateway, $reference ) {
		$user_id  = get_current_user_id();
		$currency = isset( $_POST['currency'] ) ? self::normalize_currency( wp_unslash( $_POST['currency'] ) ) : '';
		if ( '' === $currency ) {
			$currency = self::normalize_currency( get_user_meta( $user_id, '_presspaywall_billing_currency', true ) ) ?: 'USD';
		}
		if ( PressPaywall_Geo::currency_locked() ) {
			$currency = PressPaywall_Geo::currency();
		}
		$plan_tier = isset( $_POST['plan_tier'] ) ? sanitize_key( wp_unslash( $_POST['plan_tier'] ) ) : 'monthly';
		$seats     = ( 'b2b' === $plan_tier ) ? self::get_requested_b2b_seats( $user_id ) : 0;
		$quote     = self::get_plan_quote( $user_id, $plan_tier, $currency, '', $seats );
		if ( is_wp_error( $quote ) ) {
			wp_send_json_error( array( 'message' => $quote->get_error_message() ) );
		}
		$this->finish_client_confirmed_payment( $gateway, 'mock_' . $reference, $quote['price'], $quote['currency'] );
	}

	/**
	 * Save B2B details for a user upgrading to Corporate, ahead of payment.
	 * This stores a pending request only; B2B admin rights and seats are granted after a verified payment.
	 */
	public function ajax_save_b2b_upgrade_meta() {
		check_ajax_referer( 'presspaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$user_id     = get_current_user_id();
		$company     = isset( $_POST['ap_company'] ) ? sanitize_text_field( wp_unslash( $_POST['ap_company'] ) ) : '';
		$raw_domains = isset( $_POST['ap_b2b_domains'] ) ? sanitize_text_field( wp_unslash( $_POST['ap_b2b_domains'] ) ) : '';
		$seats       = isset( $_POST['ap_b2b_seats'] ) ? (int) $_POST['ap_b2b_seats'] : 1;

		self::save_pending_b2b( $user_id, $company, $raw_domains, $seats );

		$currency = isset( $_POST['ap_currency'] ) ? self::normalize_currency( wp_unslash( $_POST['ap_currency'] ) ) : '';
		if ( '' !== $currency ) {
			update_user_meta( $user_id, '_presspaywall_billing_currency', $currency );
		}

		wp_send_json_success( array( 'message' => 'B2B upgrade settings saved.' ) );
	}

	/**
	 * Find page ID containing a specific shortcode.
	 */
	private function find_page_with_shortcode( $shortcode ) {
		global $wpdb;
		$query = $wpdb->prepare(
			"SELECT ID FROM $wpdb->posts WHERE post_content LIKE %s AND post_status = 'publish' AND post_type = 'page' LIMIT 1",
			'%' . $wpdb->esc_like( $shortcode ) . '%'
		);
		return (int) $wpdb->get_var( $query );
	}
}
