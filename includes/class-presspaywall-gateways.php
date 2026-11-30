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
	}

	/**
	 * Unified subscriber activation method.
	 */
	public static function activate_subscriber( $user_id, $expire_timestamp, $gateway, $subscription_id, $price = 9.99 ) {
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
		$currency = strtolower( $currency );
		$is_ngn   = ( $currency === 'ngn' );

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
					
					$seats = (int) get_user_meta( $user_id, '_aeropaywall_b2b_seats', true );
					if ( $seats < 1 ) {
						$seats = 1;
					}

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
	 * Callback handler: Stripe Webhook processor.
	 */
	public function handle_gateway_webhook( WP_REST_Request $request ) {
		$settings = get_option( 'aeropaywall_settings', array() );
		$sig_sec  = isset( $settings['stripe_webhook_secret'] ) ? trim( $settings['stripe_webhook_secret'] ) : '';

		$payload   = $request->get_body();
		$sig_header = $request->get_header( 'stripe-signature' );

		if ( empty( $payload ) ) {
			return new WP_REST_Response( array( 'status' => 'empty_payload' ), 400 );
		}

		// Signature verification if webhook secret is configured
		if ( ! empty( $sig_sec ) && ! empty( $sig_header ) ) {
			$verified = $this->verify_stripe_signature( $payload, $sig_header, $sig_sec );
			if ( ! $verified ) {
				return new WP_REST_Response( array( 'status' => 'invalid_signature' ), 401 );
			}
		}

		$event = json_decode( $payload, true );

		if ( ! isset( $event['type'] ) ) {
			return new WP_REST_Response( array( 'status' => 'missing_type' ), 400 );
		}

		// Handle checkout session succeeded event
		if ( $event['type'] === 'checkout.session.completed' ) {
			$session = $event['data']['object'];
			$user_id = isset( $session['metadata']['user_id'] ) ? (int) $session['metadata']['user_id'] : 0;
			$sub_id  = ! empty( $session['subscription'] ) ? sanitize_text_field( $session['subscription'] ) : 'str_one_time_' . time();

			if ( $user_id ) {
				$customer_id = ! empty( $session['customer'] ) ? sanitize_text_field( $session['customer'] ) : '';
				if ( ! empty( $customer_id ) ) {
					update_user_meta( $user_id, '_aeropaywall_stripe_customer_id', $customer_id );
				}
				$plan_tier = isset( $session['metadata']['plan_tier'] ) ? sanitize_key( $session['metadata']['plan_tier'] ) : 'monthly';
				
				$currency = get_user_meta( $user_id, '_aeropaywall_billing_currency', true );
				if ( empty( $currency ) ) {
					$currency = isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD';
				}
				$currency = strtoupper( $currency );
				$is_ngn   = ( $currency === 'NGN' );

				// Expiration calculation & price mapping based on tier
				if ( strpos( $plan_tier, 'custom_' ) === 0 ) {
					$custom_idx = (int) str_replace( 'custom_', '', $plan_tier );
					$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
					if ( isset( $custom_plans[ $custom_idx ] ) ) {
						$cplan = $custom_plans[ $custom_idx ];
						$price = $is_ngn ? (float) $cplan['price_ngn'] : (float) $cplan['price_usd'];
						$duration = (int) $cplan['days'];
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
					} else {
						// Fallback to monthly
						$price = $is_ngn ? 7999.0 : 9.99;
						$expire_ts = time() + ( 30 * DAY_IN_SECONDS );
					}
				} else {
					switch ( $plan_tier ) {
						case 'b2b':
							$b2b_price = $is_ngn 
								? ( isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0 )
								: ( isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99 );
							
							$seats = (int) get_user_meta( $user_id, '_aeropaywall_b2b_seats', true );
							if ( $seats < 1 ) {
								$seats = 1;
							}

							$threshold = isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10;
							$disc_low  = isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 5;
							$disc_high = isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 10;

							$discount = 0.0;
							if ( $seats >= $threshold ) {
								$discount = $disc_high;
							} elseif ( $seats >= 2 ) {
								$discount = $disc_low;
							}

							$price_per_seat = $b2b_price * ( 1 - ( $discount / 100 ) );
							$price          = $price_per_seat * $seats;
							
							$duration = isset( $settings['b2b_subscription_duration'] ) ? (int) $settings['b2b_subscription_duration'] : 365;
							$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
							break;
						case 'quarterly':
							$price = $is_ngn 
								? ( isset( $settings['b2c_ngn_price_quarterly'] ) ? (float) $settings['b2c_ngn_price_quarterly'] : 19999.0 )
								: ( isset( $settings['b2c_price_quarterly'] ) ? (float) $settings['b2c_price_quarterly'] : 24.99 );
							$duration  = 90;
							$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
							break;
						case 'biannually':
							$price = $is_ngn 
								? ( isset( $settings['b2c_ngn_price_biannually'] ) ? (float) $settings['b2c_ngn_price_biannually'] : 35999.0 )
								: ( isset( $settings['b2c_price_biannually'] ) ? (float) $settings['b2c_price_biannually'] : 44.99 );
							$duration  = 182;
							$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
							break;
						case 'annually':
							$price = $is_ngn 
								? ( isset( $settings['b2c_ngn_price_annually'] ) ? (float) $settings['b2c_ngn_price_annually'] : 59999.0 )
								: ( isset( $settings['b2c_price_annually'] ) ? (float) $settings['b2c_price_annually'] : 79.99 );
							$duration  = 365;
							$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
							break;
						case 'lifetime':
							$price = $is_ngn 
								? ( isset( $settings['b2c_ngn_price_lifetime'] ) ? (float) $settings['b2c_ngn_price_lifetime'] : 149999.0 )
								: ( isset( $settings['b2c_price_lifetime'] ) ? (float) $settings['b2c_price_lifetime'] : 199.99 );
							$expire_ts = 9999999999; // Year 2286
							break;
						case 'monthly':
						default:
							$price = $is_ngn 
								? ( isset( $settings['b2c_ngn_price_monthly'] ) ? (float) $settings['b2c_ngn_price_monthly'] : 7999.0 )
								: ( isset( $settings['b2c_price_monthly'] ) ? (float) $settings['b2c_price_monthly'] : 9.99 );
							$duration  = 30;
							$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
							break;
					}
				}

				update_user_meta( $user_id, '_aeropaywall_plan_tier', $plan_tier );
				self::activate_subscriber( $user_id, $expire_ts, 'stripe', $sub_id, $price );
				return new WP_REST_Response( array( 'status' => 'success', 'message' => 'Subscriber activated' ), 200 );
			}
		}

		return new WP_REST_Response( array( 'status' => 'unhandled_event' ), 200 );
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
			$sub = explode( '=', $part );
			if ( count( $sub ) === 2 ) {
				if ( trim( $sub[0] ) === 't' ) {
					$t = trim( $sub[1] );
				} elseif ( trim( $sub[0] ) === 'v1' ) {
					$signatures[] = trim( $sub[1] );
				}
			}
		}

		if ( empty( $t ) || empty( $signatures ) ) {
			return false;
		}

		// Compute expected signature hash using HMAC SHA256
		$signed_payload    = $t . '.' . $payload;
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
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? sanitize_text_field( $_POST['order_id'] ) : '';

		if ( empty( $order_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction payload.' ) );
		}

		$settings = get_option( 'aeropaywall_settings', array() );
		$client_id = isset( $settings['paypal_client_id'] ) ? trim( $settings['paypal_client_id'] ) : '';
		$secret    = isset( $settings['paypal_secret'] ) ? trim( $settings['paypal_secret'] ) : '';
		$mode      = isset( $settings['paypal_sandbox'] ) && $settings['paypal_sandbox'] ? 'sandbox' : 'live';

		if ( empty( $client_id ) || empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'PayPal credentials not fully configured.' ) );
		}

		// 1. Fetch OAuth Token from PayPal API
		$auth_url = ( $mode === 'sandbox' ) ? 'https://api-m.sandbox.paypal.com/v1/oauth2/token' : 'https://api-m.paypal.com/v1/oauth2/token';
		
		$auth_response = wp_remote_post(
			$auth_url,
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
		$order_url = ( $mode === 'sandbox' ) ? "https://api-m.sandbox.paypal.com/v2/checkout/orders/$order_id" : "https://api-m.paypal.com/v2/checkout/orders/$order_id";

		$order_response = wp_remote_get(
			$order_url,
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

		if ( isset( $order_data['status'] ) && $order_data['status'] === 'COMPLETED' ) {
			// Activate subscriber
			$user_id   = get_current_user_id();
			$plan_tier = isset( $_POST['plan_tier'] ) ? sanitize_key( $_POST['plan_tier'] ) : 'monthly';

			if ( strpos( $plan_tier, 'custom_' ) === 0 ) {
				$custom_idx = (int) str_replace( 'custom_', '', $plan_tier );
				$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
				if ( isset( $custom_plans[ $custom_idx ] ) ) {
					$cplan = $custom_plans[ $custom_idx ];
					$price = (float) $cplan['price_usd'];
					$duration = (int) $cplan['days'];
					$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
				} else {
					$price     = 9.99;
					$expire_ts = time() + ( 30 * DAY_IN_SECONDS );
				}
			} else {
				switch ( $plan_tier ) {
					case 'quarterly':
						$price     = isset( $settings['b2c_price_quarterly'] ) ? (float) $settings['b2c_price_quarterly'] : 24.99;
						$duration  = 90;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'biannually':
						$price     = isset( $settings['b2c_price_biannually'] ) ? (float) $settings['b2c_price_biannually'] : 44.99;
						$duration  = 182;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'annually':
						$price     = isset( $settings['b2c_price_annually'] ) ? (float) $settings['b2c_price_annually'] : 79.99;
						$duration  = 365;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'lifetime':
						$price     = isset( $settings['b2c_price_lifetime'] ) ? (float) $settings['b2c_price_lifetime'] : 199.99;
						$expire_ts = 9999999999; // Year 2286
						break;
					case 'b2b':
						$b2b_price = isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99;
						$seats = (int) get_user_meta( $user_id, '_aeropaywall_b2b_seats', true );
						if ( $seats < 1 ) {
							$seats = 1;
						}
						$threshold = isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10;
						$disc_low  = isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 5;
						$disc_high = isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 10;

						$discount_percent = ( $seats >= $threshold ) ? $disc_high : $disc_low;
						$price_per_seat   = $b2b_price * ( 1 - ( $discount_percent / 100 ) );
						$price            = $price_per_seat * $seats;
						
						$duration  = isset( $settings['b2b_subscription_duration'] ) ? (int) $settings['b2b_subscription_duration'] : 365;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'monthly':
					default:
						$price     = isset( $settings['b2c_price_monthly'] ) ? (float) $settings['b2c_price_monthly'] : 9.99;
						$duration  = 30;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
				}
			}

			// Apply coupon discount if set
			$coupon = isset( $_POST['coupon'] ) ? strtoupper( sanitize_text_field( $_POST['coupon'] ) ) : '';
			if ( empty( $coupon ) ) {
				$coupon = isset( $_COOKIE['ap_discount_code'] ) ? sanitize_text_field( $_COOKIE['ap_discount_code'] ) : '';
			}
			if ( ! empty( $coupon ) ) {
				$price = self::get_discounted_price( $price, $coupon );
				update_user_meta( $user_id, '_aeropaywall_discount_code', $coupon );
			}

			update_user_meta( $user_id, '_aeropaywall_plan_tier', $plan_tier );
			self::activate_subscriber( $user_id, $expire_ts, 'paypal', $order_id, $price );

			wp_send_json_success( array( 'message' => 'Subscription successfully activated!' ) );
		}

		wp_send_json_error( array( 'message' => 'Transaction was not successfully completed.' ) );
	}

	/**
	 * Verify Paystack transaction and complete checkout.
	 */
	public function ajax_paystack_complete() {
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$reference = isset( $_POST['reference'] ) ? sanitize_text_field( $_POST['reference'] ) : '';
		if ( empty( $reference ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction reference.' ) );
		}

		$settings = get_option( 'aeropaywall_settings', array() );
		$secret   = isset( $settings['paystack_secret_key'] ) ? trim( $settings['paystack_secret_key'] ) : '';

		if ( empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'Paystack secret key is not configured.' ) );
		}

		$verified = false;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $secret === 'mock' ) {
			$verified = true;
		} else {
			// Verify transaction via Paystack API
			$url = "https://api.paystack.co/transaction/verify/" . rawurlencode( $reference );
			$response = wp_remote_get(
				$url,
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $secret,
						'Content-Type'  => 'application/json',
					),
					'timeout' => 15,
				)
			);

			if ( ! is_wp_error( $response ) ) {
				$body = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( isset( $body['status'] ) && $body['status'] === true && isset( $body['data']['status'] ) && $body['data']['status'] === 'success' ) {
					$verified = true;
				}
			}
		}

		if ( $verified ) {
			$user_id   = get_current_user_id();
			$plan_tier = isset( $_POST['plan_tier'] ) ? sanitize_key( $_POST['plan_tier'] ) : 'monthly';
			
			// Retrieve selected currency
			$currency = isset( $_POST['currency'] ) ? strtoupper( sanitize_key( $_POST['currency'] ) ) : '';
			if ( empty( $currency ) ) {
				$currency = get_user_meta( $user_id, '_aeropaywall_billing_currency', true );
			}
			if ( empty( $currency ) ) {
				$currency = isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD';
			}
			update_user_meta( $user_id, '_aeropaywall_billing_currency', $currency );
			$is_ngn = ( strtoupper( $currency ) === 'NGN' );

			// Resolve pricing and duration
			$price = $is_ngn ? 7999.0 : 9.99;
			$duration = 30;
			$expire_ts = time() + ( $duration * DAY_IN_SECONDS );

			if ( strpos( $plan_tier, 'custom_' ) === 0 ) {
				$custom_idx = (int) str_replace( 'custom_', '', $plan_tier );
				$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
				if ( isset( $custom_plans[ $custom_idx ] ) ) {
					$cplan = $custom_plans[ $custom_idx ];
					$price = $is_ngn 
						? ( isset( $cplan['price_ngn'] ) ? (float) $cplan['price_ngn'] : (float) $cplan['price_usd'] * 1500 )
						: (float) $cplan['price_usd'];
					$duration = (int) $cplan['days'];
					$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
				}
			} else {
				switch ( $plan_tier ) {
					case 'quarterly':
						$price     = $is_ngn 
							? ( isset( $settings['b2c_ngn_price_quarterly'] ) ? (float) $settings['b2c_ngn_price_quarterly'] : 19999.0 )
							: ( isset( $settings['b2c_price_quarterly'] ) ? (float) $settings['b2c_price_quarterly'] : 24.99 );
						$duration  = 90;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'biannually':
						$price     = $is_ngn 
							? ( isset( $settings['b2c_ngn_price_biannually'] ) ? (float) $settings['b2c_ngn_price_biannually'] : 35999.0 )
							: ( isset( $settings['b2c_price_biannually'] ) ? (float) $settings['b2c_price_biannually'] : 44.99 );
						$duration  = 182;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'annually':
						$price     = $is_ngn 
							? ( isset( $settings['b2c_ngn_price_annually'] ) ? (float) $settings['b2c_ngn_price_annually'] : 59999.0 )
							: ( isset( $settings['b2c_price_annually'] ) ? (float) $settings['b2c_price_annually'] : 79.99 );
						$duration  = 365;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'lifetime':
						$price     = $is_ngn 
							? ( isset( $settings['b2c_ngn_price_lifetime'] ) ? (float) $settings['b2c_ngn_price_lifetime'] : 149999.0 )
							: ( isset( $settings['b2c_price_lifetime'] ) ? (float) $settings['b2c_price_lifetime'] : 199.99 );
						$expire_ts = 9999999999;
						break;
					case 'b2b':
						$b2b_price = $is_ngn 
							? ( isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0 )
							: ( isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99 );
						$seats = (int) get_user_meta( $user_id, '_aeropaywall_b2b_seats', true );
						if ( $seats < 1 ) {
							$seats = 1;
						}
						$threshold = isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10;
						$disc_low  = isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 5;
						$disc_high = isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 10;

						$discount_percent = ( $seats >= $threshold ) ? $disc_high : $disc_low;
						$price_per_seat   = $b2b_price * ( 1 - ( $discount_percent / 100 ) );
						$price            = $price_per_seat * $seats;
						
						$duration  = isset( $settings['b2b_subscription_duration'] ) ? (int) $settings['b2b_subscription_duration'] : 365;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
				}
			}

			// Apply coupon discount if set
			$coupon = isset( $_POST['coupon'] ) ? strtoupper( sanitize_text_field( $_POST['coupon'] ) ) : '';
			if ( empty( $coupon ) ) {
				$coupon = isset( $_COOKIE['ap_discount_code'] ) ? sanitize_text_field( $_COOKIE['ap_discount_code'] ) : '';
			}
			if ( ! empty( $coupon ) ) {
				$price = self::get_discounted_price( $price, $coupon );
				update_user_meta( $user_id, '_aeropaywall_discount_code', $coupon );
			}

			update_user_meta( $user_id, '_aeropaywall_plan_tier', $plan_tier );
			self::activate_subscriber( $user_id, $expire_ts, 'paystack', $reference, $price );

			wp_send_json_success( array( 'message' => 'Subscription successfully activated!' ) );
		}

		wp_send_json_error( array( 'message' => 'Paystack transaction verification failed.' ) );
	}

	/**
	 * Verify Flutterwave transaction and complete checkout.
	 */
	public function ajax_flutterwave_complete() {
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$transaction_id = isset( $_POST['transaction_id'] ) ? sanitize_text_field( $_POST['transaction_id'] ) : '';
		if ( empty( $transaction_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid transaction ID.' ) );
		}

		$settings = get_option( 'aeropaywall_settings', array() );
		$secret   = isset( $settings['flutterwave_secret_key'] ) ? trim( $settings['flutterwave_secret_key'] ) : '';

		if ( empty( $secret ) ) {
			wp_send_json_error( array( 'message' => 'Flutterwave secret key is not configured.' ) );
		}

		$verified = false;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $secret === 'mock' ) {
			$verified = true;
		} else {
			// Verify transaction via Flutterwave API
			$url = "https://api.flutterwave.com/v3/transactions/" . rawurlencode( $transaction_id ) . "/verify";
			$response = wp_remote_get(
				$url,
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $secret,
						'Content-Type'  => 'application/json',
					),
					'timeout' => 15,
				)
			);

			if ( ! is_wp_error( $response ) ) {
				$body = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( isset( $body['status'] ) && $body['status'] === 'success' && isset( $body['data']['status'] ) && $body['data']['status'] === 'successful' ) {
					$verified = true;
				}
			}
		}

		if ( $verified ) {
			$user_id   = get_current_user_id();
			$plan_tier = isset( $_POST['plan_tier'] ) ? sanitize_key( $_POST['plan_tier'] ) : 'monthly';
			
			// Retrieve selected currency
			$currency = isset( $_POST['currency'] ) ? strtoupper( sanitize_key( $_POST['currency'] ) ) : '';
			if ( empty( $currency ) ) {
				$currency = get_user_meta( $user_id, '_aeropaywall_billing_currency', true );
			}
			if ( empty( $currency ) ) {
				$currency = isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD';
			}
			update_user_meta( $user_id, '_aeropaywall_billing_currency', $currency );
			$is_ngn = ( strtoupper( $currency ) === 'NGN' );

			// Resolve pricing and duration
			$price = $is_ngn ? 7999.0 : 9.99;
			$duration = 30;
			$expire_ts = time() + ( $duration * DAY_IN_SECONDS );

			if ( strpos( $plan_tier, 'custom_' ) === 0 ) {
				$custom_idx = (int) str_replace( 'custom_', '', $plan_tier );
				$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
				if ( isset( $custom_plans[ $custom_idx ] ) ) {
					$cplan = $custom_plans[ $custom_idx ];
					$price = $is_ngn 
						? ( isset( $cplan['price_ngn'] ) ? (float) $cplan['price_ngn'] : (float) $cplan['price_usd'] * 1500 )
						: (float) $cplan['price_usd'];
					$duration = (int) $cplan['days'];
					$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
				}
			} else {
				switch ( $plan_tier ) {
					case 'quarterly':
						$price     = $is_ngn 
							? ( isset( $settings['b2c_ngn_price_quarterly'] ) ? (float) $settings['b2c_ngn_price_quarterly'] : 19999.0 )
							: ( isset( $settings['b2c_price_quarterly'] ) ? (float) $settings['b2c_price_quarterly'] : 24.99 );
						$duration  = 90;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'biannually':
						$price     = $is_ngn 
							? ( isset( $settings['b2c_ngn_price_biannually'] ) ? (float) $settings['b2c_ngn_price_biannually'] : 35999.0 )
							: ( isset( $settings['b2c_price_biannually'] ) ? (float) $settings['b2c_price_biannually'] : 44.99 );
						$duration  = 182;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'annually':
						$price     = $is_ngn 
							? ( isset( $settings['b2c_ngn_price_annually'] ) ? (float) $settings['b2c_ngn_price_annually'] : 59999.0 )
							: ( isset( $settings['b2c_price_annually'] ) ? (float) $settings['b2c_price_annually'] : 79.99 );
						$duration  = 365;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
					case 'lifetime':
						$price     = $is_ngn 
							? ( isset( $settings['b2c_ngn_price_lifetime'] ) ? (float) $settings['b2c_ngn_price_lifetime'] : 149999.0 )
							: ( isset( $settings['b2c_price_lifetime'] ) ? (float) $settings['b2c_price_lifetime'] : 199.99 );
						$expire_ts = 9999999999;
						break;
					case 'b2b':
						$b2b_price = $is_ngn 
							? ( isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0 )
							: ( isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99 );
						$seats = (int) get_user_meta( $user_id, '_aeropaywall_b2b_seats', true );
						if ( $seats < 1 ) {
							$seats = 1;
						}
						$threshold = isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10;
						$disc_low  = isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 5;
						$disc_high = isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 10;

						$discount_percent = ( $seats >= $threshold ) ? $disc_high : $disc_low;
						$price_per_seat   = $b2b_price * ( 1 - ( $discount_percent / 100 ) );
						$price            = $price_per_seat * $seats;
						
						$duration  = isset( $settings['b2b_subscription_duration'] ) ? (int) $settings['b2b_subscription_duration'] : 365;
						$expire_ts = time() + ( $duration * DAY_IN_SECONDS );
						break;
				}
			}

			// Apply coupon discount if set
			$coupon = isset( $_POST['coupon'] ) ? strtoupper( sanitize_text_field( $_POST['coupon'] ) ) : '';
			if ( empty( $coupon ) ) {
				$coupon = isset( $_COOKIE['ap_discount_code'] ) ? sanitize_text_field( $_COOKIE['ap_discount_code'] ) : '';
			}
			if ( ! empty( $coupon ) ) {
				$price = self::get_discounted_price( $price, $coupon );
				update_user_meta( $user_id, '_aeropaywall_discount_code', $coupon );
			}

			update_user_meta( $user_id, '_aeropaywall_plan_tier', $plan_tier );
			self::activate_subscriber( $user_id, $expire_ts, 'flutterwave', $transaction_id, $price );

			wp_send_json_success( array( 'message' => 'Subscription successfully activated!' ) );
		}

		wp_send_json_error( array( 'message' => 'Flutterwave transaction verification failed.' ) );
	}

	/**
	 * Save B2B metadata for a B2C user upgrading to Corporate.
	 */
	public function ajax_save_b2b_upgrade_meta() {
		check_ajax_referer( 'aeropaywall_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Authentication required.' ) );
		}

		$user_id = get_current_user_id();
		$company = isset( $_POST['ap_company'] ) ? sanitize_text_field( $_POST['ap_company'] ) : '';
		$raw_domains = isset( $_POST['ap_b2b_domains'] ) ? sanitize_text_field( $_POST['ap_b2b_domains'] ) : '';
		$seats = isset( $_POST['ap_b2b_seats'] ) ? (int) $_POST['ap_b2b_seats'] : 1;
		if ( $seats < 1 ) {
			$seats = 1;
		}

		update_user_meta( $user_id, '_aeropaywall_company', $company );
		update_user_meta( $user_id, '_aeropaywall_b2b_seats', $seats );
		
		$domains = array();
		if ( ! empty( $raw_domains ) ) {
			$exploded = explode( ',', $raw_domains );
			foreach ( $exploded as $domain ) {
				$domains[] = strtolower( trim( $domain ) );
			}
		}
		
		update_user_meta( $user_id, '_aeropaywall_b2b_domains', $domains );
		update_user_meta( $user_id, '_aeropaywall_b2b_role', 'admin' );
		update_user_meta( $user_id, '_aeropaywall_b2b_invites', array() );
		update_user_meta( $user_id, '_aeropaywall_plan_tier', 'b2b' );

		$currency = isset( $_POST['ap_currency'] ) ? strtoupper( sanitize_key( $_POST['ap_currency'] ) ) : 'USD';
		update_user_meta( $user_id, '_aeropaywall_billing_currency', $currency );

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
