<?php
/**
 * The core plugin class.
 * Coordinates loading of all modules.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall {

	/**
	 * Main modules.
	 */
	public $counters;
	public $paywall;
	public $b2b;
	public $emails;
	public $admin;
	public $shortcodes;
	public $gateways;
	public $saas_client;
	public $sovereignty;

	/**
	 * Singleton instance tracker.
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		if ( null === self::$instance ) {
			self::$instance = $this;
		}
		$this->load_dependencies();
	}

	/**
	 * Load all sub-modules.
	 */
	private function load_dependencies() {
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-counters.php';
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-paywall.php';
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-b2b.php';
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-geo.php';
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-emails.php';
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-admin.php';
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-shortcodes.php';
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-gateways.php';
		require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-saas-client.php';
		// Sovereignty Call add-on (edition PDFs, Founding 150): this site only, not in the client build.
		if ( file_exists( PRESSPAYWALL_PATH . 'includes/class-presspaywall-sovereignty.php' ) ) {
			require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall-sovereignty.php';
		}

		$this->counters    = new PressPaywall_Counters();
		$this->paywall     = new PressPaywall_Paywall();
		$this->b2b         = new PressPaywall_B2B();
		$this->emails      = new PressPaywall_Emails();
		$this->admin       = new PressPaywall_Admin();
		$this->shortcodes  = new PressPaywall_Shortcodes();
		$this->gateways    = new PressPaywall_Gateways();
		$this->saas_client = new PressPaywall_SaaS_Client();
		$this->sovereignty = class_exists( 'PressPaywall_Sovereignty' ) ? new PressPaywall_Sovereignty() : null;
	}

	/**
	 * Run the plugin by hook initialization.
	 */
	public function run() {
		// Initialize each module
		$this->counters->init();
		$this->paywall->init();
		$this->b2b->init();
		PressPaywall_Geo::init();
		$this->emails->init();
		$this->admin->init();
		$this->shortcodes->init();
		$this->gateways->init();
		$this->saas_client->init();
		if ( $this->sovereignty ) {
			$this->sovereignty->init();
		}

		// Hook scripts and styles
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		// Self-heal pages (login, signup, profile, pricing, b2b-dashboard) on init
		add_action( 'init', array( $this, 'ensure_plugin_pages' ) );

		// Merge any newly added default settings keys
		add_action( 'init', array( $this, 'merge_default_settings' ) );

		// Hide admin bar for subscribers
		add_filter( 'show_admin_bar', array( $this, 'hide_admin_bar_for_subscribers' ) );

		// Client licensing warnings in admin notices
		add_action( 'admin_notices', array( $this, 'display_licensing_notice' ) );
	}

	/**
	 * Cache-busting version for a bundled asset: plugin version plus the file's modified time,
	 * so browsers and page caches fetch a changed file instead of serving a stale copy.
	 */
	public static function asset_version( $relative_path ) {
		$mtime = @filemtime( PRESSPAYWALL_PATH . $relative_path );
		return $mtime ? PRESSPAYWALL_VERSION . '.' . $mtime : PRESSPAYWALL_VERSION;
	}

	/**
	 * Enqueue frontend CSS and JS.
	 */
	public function enqueue_frontend_assets() {
		wp_enqueue_style(
			'presspaywall-frontend-css',
			PRESSPAYWALL_URL . 'assets/css/frontend.css',
			array(),
			self::asset_version( 'assets/css/frontend.css' )
		);

		wp_enqueue_script(
			'presspaywall-frontend-js',
			PRESSPAYWALL_URL . 'assets/js/frontend.js',
			array( 'jquery' ),
			self::asset_version( 'assets/js/frontend.js' ),
			true
		);

		$settings = get_option( 'presspaywall_settings', array() );
		$logo_url = isset( $settings['paywall_logo_url'] ) ? esc_url( $settings['paywall_logo_url'] ) : '';

		$login_page  = get_page_by_path( 'login' );
		$signup_page = get_page_by_path( 'signup' );

		$login_url  = $login_page ? get_permalink( $login_page ) : wp_login_url();
		$signup_url = $signup_page ? get_permalink( $signup_page ) : wp_registration_url();

		// Localize frontend variables (Ajax endpoints or limits)
		wp_localize_script(
			'presspaywall-frontend-js',
			'presspaywall_vars',
			array(
				'ajax_url'     => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'presspaywall_nonce' ),
				'is_logged_in' => is_user_logged_in(),
				'login_url'    => esc_url( $login_url ),
				'signup_url'   => esc_url( $signup_url ),
				'logo_url'     => esc_url( $logo_url ),
				// Which gateway takes each currency ('' = any enabled gateway); the checkout hides the others.
				'currency_gateways' => array(
					'NGN' => PressPaywall_Gateways::gateway_for_currency( 'NGN', $settings ),
					'USD' => PressPaywall_Gateways::gateway_for_currency( 'USD', $settings ),
				),
				'gateway_currencies' => wp_list_pluck( PressPaywall_Gateways::payment_gateways( $settings ), 'currencies' ),
			)
		);
	}

	/**
	 * Hide WordPress admin bar for all users with the subscriber role.
	 */
	public function hide_admin_bar_for_subscribers( $show ) {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( in_array( 'subscriber', $user->roles ) ) {
				return false;
			}
		}
		return $show;
	}

	/**
	 * Enqueue admin CSS and JS.
	 */
	public function enqueue_admin_assets( $hook ) {
		// Only enqueue on our plugin dashboard/settings pages
		if ( strpos( $hook, 'presspaywall' ) === false ) {
			return;
		}

		// Enqueue WP Media Library dependencies for uploader
		wp_enqueue_media();

		wp_enqueue_style(
			'presspaywall-admin-css',
			PRESSPAYWALL_URL . 'assets/css/admin.css',
			array(),
			self::asset_version( 'assets/css/admin.css' )
		);

		wp_enqueue_script(
			'chart-js',
			'https://cdn.jsdelivr.net/npm/chart.js',
			array(),
			'4.4.1',
			false
		);

		wp_enqueue_script(
			'presspaywall-admin-js',
			PRESSPAYWALL_URL . 'assets/js/admin.js',
			array( 'jquery', 'chart-js' ),
			self::asset_version( 'assets/js/admin.js' ),
			true
		);

		// Enqueue frontend styles on the backend B2B page for gorgeous UI rendering
		if ( strpos( $hook, 'presspaywall-b2b-dashboard' ) !== false ) {
			wp_enqueue_style(
				'presspaywall-frontend-css',
				PRESSPAYWALL_URL . 'assets/css/frontend.css',
				array(),
				self::asset_version( 'assets/css/frontend.css' )
			);
		}
	}

	/**
	 * Ensure required shortcode pages exist. Creates them if missing.
	 * Runs on every 'init' (cheap: bails quickly when option flags are set).
	 */
	public function ensure_plugin_pages() {
		if ( get_option( 'presspaywall_pages_installed' ) ) {
			return;
		}

		$pages = array(
			'login'         => array( 'title' => 'Login',         'content' => '[presspaywall_login]' ),
			'signup'        => array( 'title' => 'Sign Up',        'content' => '[presspaywall_signup]' ),
			'profile'       => array( 'title' => 'My Account',     'content' => '[presspaywall_profile]' ),
			'pricing'       => array( 'title' => 'Pricing Plans',  'content' => '[presspaywall_pricing]' ),
			'b2b-dashboard' => array( 'title' => 'B2B Dashboard',  'content' => '[presspaywall_b2b]' ),
		);

		foreach ( $pages as $slug => $data ) {
			$existing = get_page_by_path( $slug );
			if ( ! $existing ) {
				wp_insert_post( array(
					'post_title'   => $data['title'],
					'post_name'    => $slug,
					'post_content' => $data['content'],
					'post_status'  => 'publish',
					'post_type'    => 'page',
				) );
			} elseif ( $slug === 'profile' && $existing->post_title === 'My Profile' ) {
				// Rename legacy "My Profile" -> "My Account"
				wp_update_post( array( 'ID' => $existing->ID, 'post_title' => 'My Account' ) );
			}
		}

		// Self-heal the nested logout page under My Account
		$profile_page = get_page_by_path( 'profile' );
		if ( $profile_page ) {
			$logout_page = get_page_by_path( 'profile/logout' );
			if ( ! $logout_page ) {
				wp_insert_post( array(
					'post_title'   => 'Log Out',
					'post_name'    => 'logout',
					'post_content' => '',
					'post_parent'  => $profile_page->ID,
					'post_status'  => 'publish',
					'post_type'    => 'page',
				) );
			}
		}

		// Prevent the B2B dashboard from being the site front page
		$b2b_page = get_page_by_path( 'b2b-dashboard' );
		if ( $b2b_page && (int) get_option( 'page_on_front' ) === (int) $b2b_page->ID ) {
			update_option( 'show_on_front', 'posts' );
			update_option( 'page_on_front', 0 );
		}

		// Mark pages as installed so this check bails immediately on future requests
		update_option( 'presspaywall_pages_installed', 1 );
		update_option( 'presspaywall_pages_installed', 1 );

		// Seed demo accounts only if explicitly requested in development/demo environments
		if ( defined( 'PRESSPAYWALL_SEED_DEMO' ) && PRESSPAYWALL_SEED_DEMO ) {
			if ( ! username_exists( 'corp_admin_demo' ) ) {
				$demo_id = wp_create_user( 'corp_admin_demo', wp_generate_password( 16, true ), 'admin@corporate-demo.com' );
				if ( ! is_wp_error( $demo_id ) ) {
					update_user_meta( $demo_id, 'first_name', 'Corporate' );
					update_user_meta( $demo_id, 'last_name', 'Demo' );
					update_user_meta( $demo_id, '_presspaywall_company', 'Demo Corporation' );
					update_user_meta( $demo_id, '_presspaywall_job_title', 'Director of Technology' );
					update_user_meta( $demo_id, '_presspaywall_phone', '+1234567890' );
					
					update_user_meta( $demo_id, '_presspaywall_b2b_role', 'admin' );
					update_user_meta( $demo_id, '_presspaywall_b2b_domains', array( 'corporate-demo.com' ) );
					update_user_meta( $demo_id, '_presspaywall_b2b_seats', 10 );
					update_user_meta( $demo_id, '_presspaywall_expire_date', time() + ( 365 * DAY_IN_SECONDS ) );
					update_user_meta( $demo_id, '_presspaywall_subscription_status', 'active' );
					
					// Add mock team members
					$m1_id = wp_create_user( 'corp_member_alice', wp_generate_password( 16, true ), 'alice@corporate-demo.com' );
					if ( ! is_wp_error( $m1_id ) ) {
						update_user_meta( $m1_id, 'first_name', 'Alice' );
						update_user_meta( $m1_id, 'last_name', 'Smith' );
						update_user_meta( $m1_id, '_presspaywall_b2b_parent', $demo_id );
						update_user_meta( $m1_id, '_presspaywall_expire_date', time() + ( 365 * DAY_IN_SECONDS ) );
						update_user_meta( $m1_id, '_presspaywall_subscription_status', 'active' );
					}
					$m2_id = wp_create_user( 'corp_member_bob', wp_generate_password( 16, true ), 'bob@corporate-demo.com' );
					if ( ! is_wp_error( $m2_id ) ) {
						update_user_meta( $m2_id, 'first_name', 'Bob' );
						update_user_meta( $m2_id, 'last_name', 'Jones' );
						update_user_meta( $m2_id, '_presspaywall_b2b_parent', $demo_id );
						update_user_meta( $m2_id, '_presspaywall_expire_date', time() + ( 365 * DAY_IN_SECONDS ) );
						update_user_meta( $m2_id, '_presspaywall_subscription_status', 'active' );
					}
				}
			}
		}
	}

	/**
	 * Merge new default settings keys into existing options without overwriting user values.
	 */
	public function merge_default_settings() {
		$settings = get_option( 'presspaywall_settings', array() );
		$new_keys = array(
			'b2b_discount_threshold' => 10,
			'b2b_discount_low'       => 0,
			'b2b_discount_high'      => 0,
			'b2b_per_seat_price'     => 0,
			'b2c_ngn_price_monthly'    => 7999,
			'b2c_ngn_price_quarterly'  => 19999,
			'b2c_ngn_price_biannually' => 30000,
			'b2c_ngn_price_annually'   => 50000,
			'b2c_ngn_price_lifetime'   => 149999,
			'b2b_ngn_plan_price'       => 50000,
			'paywall_tags'             => array(),
			'email_reset_subject'      => 'Password Reset Request',
			'email_reset_title'        => 'Reset Your Password',
			'email_reset_body'         => "<p>Hello {username},</p>\n<p>We received a request to reset the password for your account on <strong>{site_title}</strong>.</p>\n<p>Click the button below to choose a new password:</p>\n<p style=\"text-align: center; margin: 30px 0;\">\n  <a href=\"{reset_url}\" class=\"email-btn\" style=\"display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;\">Reset My Password</a>\n</p>\n<p>Or copy and paste this link into your browser:<br><a href=\"{reset_url}\">{reset_url}</a></p>\n<p>If you did not make this request, you can safely ignore this email. Your password will remain unchanged.</p>",
		);
		$changed = false;
		foreach ( $new_keys as $key => $default ) {
			if ( ! isset( $settings[ $key ] ) ) {
				$settings[ $key ] = $default;
				$changed = true;
			}
		}

		// One-time moves of plan prices to the Sovereignty Call rates. Each
		// runs once (tracked by its flag) and replaces only the old default:
		// a price the publisher set by hand is kept.
		$price_moves = array(
			'presspaywall_annual_price_v2'   => array(
				'b2c_ngn_price_annually' => array( 59999, 50000 ),
				'b2c_price_annually'     => array( 79.99, 50.00 ),
			),
			'presspaywall_biannual_price_v2' => array(
				'b2c_ngn_price_biannually' => array( 35999, 30000 ),
				'b2c_price_biannually'     => array( 44.99, 30.00 ),
			),
			// Institutions pay the individual annual price for each seat.
			'presspaywall_b2b_seat_price_v2' => array(
				'b2b_ngn_plan_price' => array( 39999, 50000 ),
				'b2b_plan_price'     => array( 49.99, 50.00 ),
			),
			// No volume discount: institutions pay seats x the seat price.
			'presspaywall_b2b_discount_v2'   => array(
				'b2b_discount_low'  => array( 5, 0 ),
				'b2b_discount_high' => array( 10, 0 ),
			),
		);
		foreach ( $price_moves as $flag => $moves ) {
			if ( get_option( $flag ) ) {
				continue;
			}
			foreach ( $moves as $key => $prices ) {
				if ( isset( $settings[ $key ] ) && abs( (float) $settings[ $key ] - $prices[0] ) < 0.001 ) {
					$settings[ $key ] = $prices[1];
					$changed          = true;
				}
			}
			update_option( $flag, 1 );
		}

		if ( $changed ) {
			update_option( 'presspaywall_settings', $settings );
		}
	}

	/**
	 * Run on plugin activation.
	 */
	public static function activate() {
		// Set default settings
		if ( ! get_option( 'presspaywall_settings' ) ) {
			$defaults = array(
				'free_limit'        => 3,
				'reset_period'      => 'monthly', // daily, weekly, monthly
				'paywall_title'     => 'Read the full story with PressPaywall',
				'paywall_message'   => 'You have read your monthly limit of free articles. Register for a free account or upgrade to continue reading.',
				'b2c_price'         => 9.99,
				'b2c_currency'      => 'USD',
				'b2c_cycle'         => 'monthly',
				'b2c_price_monthly'    => 9.99,
				'b2c_price_quarterly'  => 24.99,
				'b2c_price_biannually' => 30.00,
				'b2c_price_annually'   => 50.00,
				'b2c_price_lifetime'   => 199.99,
				'b2c_enable_monthly'    => 1,
				'b2c_enable_quarterly'  => 1,
				'b2c_enable_biannually' => 1,
				'b2c_enable_annually'   => 1,
				'b2c_enable_lifetime'   => 1,
				'stripe_secret_key' => '',
				'stripe_publishable_key' => '',
				'stripe_webhook_secret'  => '',
				'paypal_client_id'  => '',
				'paypal_secret'     => '',
				'paypal_sandbox'    => 1,
				'b2b_pricing_url'   => '',
				'b2b_subscription_duration' => 365, // days
				'enable_segments'   => 1,
				'segment_casual'    => 3,
				'segment_engaged'   => 8,
				'global_paywall_enabled' => 1,
				'enable_metered_wall'    => 1,
				'paywall_accent_color'   => '#2563eb',
				'paywall_btn_text_color' => '#ffffff',
				'paywall_bg_color'       => '#0f172a',
				'paywall_logo_url'       => '',
				'paywall_opacity'        => 0.95,
				'b2c_plan_title'         => 'Individual Premium',
				'b2c_plan_desc'          => 'Unlock unlimited bypass access to all metered content, high-priority newsletters, and premium controls.',
				'b2c_plan_features'      => "Unlimited article views\nAd-free experience\nWeekly newsletter insights\nPremium priority support",
				'b2c_plan_cta'           => 'Upgrade Now',
				'b2b_plan_title'         => 'Enterprise Corporate',
				'b2b_plan_desc'          => 'Sleek organizational bypass access with whitelisted email domains, bulk seats management, and member portals.',
				'b2b_plan_price'         => 50.00,
				'b2b_plan_cycle'         => 'monthly',
				'b2b_plan_features'      => "Unlimited seats whitelist\nAutomated employee invites\nSelf-service corporate portal\nDedicated success manager",
				'b2b_plan_cta'           => 'Register Organization',
				'paywall_categories'     => array(),
				'paywall_tags'           => array(),
				'reg_collect_name'       => 1,
				'reg_collect_company'    => 1,
				'reg_collect_job'        => 1,
				'reg_collect_phone'      => 1,
				'promo_modal_enabled'    => 0,
				'promo_banner_url'       => '',
				'promo_text'             => 'Check out our new updates!',
				'promo_cta_text'         => 'Learn More',
				'promo_cta_url'          => '#',
				'promo_enabled_free'        => 0,
				'promo_banner_free'         => '',
				'promo_text_free'           => 'Unlock the full power of premium insights! Upgrade to an Individual Plan today and get unlimited bypass access to all metered articles.',
				'promo_cta_text_free'       => 'View Subscription Plans',
				'promo_cta_url_free'        => '',
				'promo_enabled_expired'     => 0,
				'promo_banner_expired'      => '',
				'promo_text_expired'        => 'Your Premium Access has Expired! Re-subscribe today with our special renewal discount and continue enjoying unlimited bypass access.',
				'promo_cta_text_expired'    => 'Renew Premium Plan',
				'promo_cta_url_expired'     => '',
				'promo_enabled_about_expire'  => 0,
				'promo_banner_about_expire'   => '',
				'promo_text_about_expire'     => 'Don\'t lose your premium access! Your plan is set to expire soon. Extend your subscription today and keep reading uninterrupted.',
				'promo_cta_text_about_expire' => 'Extend Subscription',
				'promo_cta_url_about_expire'  => '',
				'b2b_discount_threshold' => 10,   // seats at-or-above this get high discount
				'b2b_discount_low'       => 0,    // % discount below threshold
				'b2b_discount_high'      => 0,   // % discount at/above threshold
				'b2b_per_seat_price'     => 0,    // if >0, overrides b2b_plan_price for per-seat calc
				'b2c_ngn_price_monthly'    => 7999,
				'b2c_ngn_price_quarterly'  => 19999,
				'b2c_ngn_price_biannually' => 30000,
				'b2c_ngn_price_annually'   => 50000,
				'b2c_ngn_price_lifetime'   => 149999,
				'b2b_ngn_plan_price'       => 50000,
				'email_reset_subject'      => 'Password Reset Request',
				'email_reset_title'        => 'Reset Your Password',
				'email_reset_body'         => "<p>Hello {username},</p>\n<p>We received a request to reset the password for your account on <strong>{site_title}</strong>.</p>\n<p>Click the button below to choose a new password:</p>\n<p style=\"text-align: center; margin: 30px 0;\">\n  <a href=\"{reset_url}\" class=\"email-btn\" style=\"display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;\">Reset My Password</a>\n</p>\n<p>Or copy and paste this link into your browser:<br><a href=\"{reset_url}\">{reset_url}</a></p>\n<p>If you did not make this request, you can safely ignore this email. Your password will remain unchanged.</p>",
			);
			update_option( 'presspaywall_settings', $defaults );
		}

		// Schedule daily cron event for expiration reminders
		if ( ! wp_next_scheduled( 'presspaywall_daily_cron' ) ) {
			wp_schedule_event( time(), 'daily', 'presspaywall_daily_cron' );
		}

		// Ensure required pages are provisioned on activation
		$instance = self::get_instance();
		$instance->ensure_plugin_pages();

		// Seed demo categories, posts, and users only if explicitly requested (e.g. WP Playground or dev)
		if ( defined( 'PRESSPAYWALL_SEED_DEMO' ) && PRESSPAYWALL_SEED_DEMO && ! get_option( 'presspaywall_demo_seeded' ) ) {
			// Create categories using term insertions
			$free_term = wp_insert_term( 'Free Access Stories', 'category' );
			$free_cat = ! is_wp_error( $free_term ) ? $free_term['term_id'] : 1;

			$premium_term = wp_insert_term( 'Premium B2C Insights', 'category' );
			$premium_cat = ! is_wp_error( $premium_term ) ? $premium_term['term_id'] : 2;

			$enterprise_term = wp_insert_term( 'Enterprise B2B Reports', 'category' );
			$enterprise_cat = ! is_wp_error( $enterprise_term ) ? $enterprise_term['term_id'] : 3;

			// Create demo articles
			$posts = array(
				array(
					'post_title'    => 'Unlocking Growth: The Blueprint for B2B Operations',
					'post_content'  => '<p>In this premium enterprise deep dive, we explore how scaling organizational systems require seamless onboarding and bulk team integration. We analyze standard operating procedures, API accesses, and multi-tenant security layers.</p><p>With PressPaywall B2B features, enterprise customers can easily manage seat distribution, whitelist corporate domains, and access centralized subscription metrics from a beautifully tailored interface.</p>',
					'post_status'   => 'publish',
					'post_category' => array( $enterprise_cat )
				),
				array(
					'post_title'    => 'Maximizing Individual Performance: A Guide to Personal Growth',
					'post_content'  => '<p>Personal growth requires discipline, structured routines, and the right toolkit. Today, we address the top individual strategies for achieving outstanding results, managing professional transitions, and keeping workflows fluid.</p><p>Our B2C premium tier offers exclusive access to checklists, custom training models, and daily notifications. Upgrade to unlock this content and keep your professional edge.</p>',
					'post_status'   => 'publish',
					'post_category' => array( $premium_cat )
				),
				array(
					'post_title'    => 'Welcome to the PressPaywall Demo Site',
					'post_content'  => '<p>Welcome! This public story is completely free and accessible. PressPaywall enables soft-metering, dynamic bypass checks, and responsive subscription gateways.</p><p>Explore the sidebar, read premium entries to trigger the paywall lock, or login with our pre-configured demo users to experience the subscription portals.</p>',
					'post_status'   => 'publish',
					'post_category' => array( $free_cat )
				)
			);

			foreach ( $posts as $pdata ) {
				wp_insert_post( $pdata );
			}

			// Create subscriber users with secure generated passwords
			$b2c_id = wp_create_user( 'subscriber_demo', wp_generate_password( 16, true ), 'subscriber@example.com' );
			if ( ! is_wp_error( $b2c_id ) ) {
				update_user_meta( $b2c_id, 'first_name', 'Sarah' );
				update_user_meta( $b2c_id, 'last_name', 'Connor' );
				update_user_meta( $b2c_id, '_presspaywall_expire_date', time() + ( 30 * DAY_IN_SECONDS ) );
				update_user_meta( $b2c_id, '_presspaywall_subscription_status', 'active' );
			}

			$b2b_id = wp_create_user( 'enterprise_boss', wp_generate_password( 16, true ), 'boss@acme.com' );
			if ( ! is_wp_error( $b2b_id ) ) {
				update_user_meta( $b2b_id, 'first_name', 'Thomas' );
				update_user_meta( $b2b_id, 'last_name', 'Anderson' );
				update_user_meta( $b2b_id, '_presspaywall_company', 'Acme Corp' );
				update_user_meta( $b2b_id, '_presspaywall_job_title', 'VP Operations' );
				update_user_meta( $b2b_id, '_presspaywall_phone', '+15550199' );
				
				update_user_meta( $b2b_id, '_presspaywall_b2b_role', 'admin' );
				update_user_meta( $b2b_id, '_presspaywall_b2b_domains', array( 'acme.com' ) );
				update_user_meta( $b2b_id, '_presspaywall_expire_date', time() + ( 365 * DAY_IN_SECONDS ) );
				update_user_meta( $b2b_id, '_presspaywall_subscription_status', 'active' );
			}

			// Lock premium categories
			$settings = get_option( 'presspaywall_settings', array() );
			$settings['paywall_categories'] = array( $premium_cat, $enterprise_cat );
			$settings['global_paywall_enabled'] = 1;
			update_option( 'presspaywall_settings', $settings );

			// Mark seeded
			update_option( 'presspaywall_demo_seeded', 1 );
		}
	}

	/**
	 * Display client-side licensing warnings in WP-Admin.
	 */
	public function display_licensing_notice() {
		$settings = get_option( 'presspaywall_settings', array() );
		$mode     = isset( $settings['saas_mode'] ) ? $settings['saas_mode'] : 'client';

		if ( $mode === 'client' && ! $this->saas_client->is_license_valid() ) {
			?>
			<div class="notice notice-warning is-dismissible">
				<p>
					<strong>PressPaywall Warning:</strong> Your plugin license is currently inactive or expired. 
					Please visit the <a href="<?php echo esc_url( admin_url( 'admin.php?page=presspaywall-settings' ) ); ?>">Settings panel</a> 
					to enter a valid activation key. Your content stays protected, but please renew to stay licensed and supported.
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Run on plugin deactivation.
	 */
	public static function deactivate() {
		// Clear cron jobs
		wp_clear_scheduled_hook( 'presspaywall_daily_cron' );
	}
}
