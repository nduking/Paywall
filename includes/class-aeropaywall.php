<?php
/**
 * The core plugin class.
 * Coordinates loading of all modules.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AeroPaywall {

	/**
	 * Main modules.
	 */
	public $paywall;
	public $b2b;
	public $emails;
	public $admin;
	public $shortcodes;
	public $gateways;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->load_dependencies();
	}

	/**
	 * Load all sub-modules.
	 */
	private function load_dependencies() {
		require_once AEROPAYWALL_PATH . 'includes/class-aeropaywall-paywall.php';
		require_once AEROPAYWALL_PATH . 'includes/class-aeropaywall-b2b.php';
		require_once AEROPAYWALL_PATH . 'includes/class-aeropaywall-emails.php';
		require_once AEROPAYWALL_PATH . 'includes/class-aeropaywall-admin.php';
		require_once AEROPAYWALL_PATH . 'includes/class-aeropaywall-shortcodes.php';
		require_once AEROPAYWALL_PATH . 'includes/class-aeropaywall-gateways.php';

		$this->paywall    = new AeroPaywall_Paywall();
		$this->b2b        = new AeroPaywall_B2B();
		$this->emails     = new AeroPaywall_Emails();
		$this->admin      = new AeroPaywall_Admin();
		$this->shortcodes = new AeroPaywall_Shortcodes();
		$this->gateways   = new AeroPaywall_Gateways();
	}

	/**
	 * Run the plugin by hook initialization.
	 */
	public function run() {
		// Initialize each module
		$this->paywall->init();
		$this->b2b->init();
		$this->emails->init();
		$this->admin->init();
		$this->shortcodes->init();
		$this->gateways->init();

		// Hook scripts and styles
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		// Self-heal pages (login, signup, profile, pricing, b2b-dashboard) on init
		add_action( 'init', array( $this, 'ensure_plugin_pages' ) );

		// Merge any newly added default settings keys
		add_action( 'init', array( $this, 'merge_default_settings' ) );

		// Hide admin bar for subscribers
		add_filter( 'show_admin_bar', array( $this, 'hide_admin_bar_for_subscribers' ) );
	}

	/**
	 * Enqueue frontend CSS and JS.
	 */
	public function enqueue_frontend_assets() {
		wp_enqueue_style(
			'aeropaywall-frontend-css',
			AEROPAYWALL_URL . 'assets/css/frontend.css',
			array(),
			AEROPAYWALL_VERSION
		);

		wp_enqueue_script(
			'aeropaywall-frontend-js',
			AEROPAYWALL_URL . 'assets/js/frontend.js',
			array( 'jquery' ),
			AEROPAYWALL_VERSION,
			true
		);

		// Localize frontend variables (Ajax endpoints or limits)
		wp_localize_script(
			'aeropaywall-frontend-js',
			'aeropaywall_vars',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'aeropaywall_nonce' ),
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
		if ( strpos( $hook, 'aeropaywall' ) === false ) {
			return;
		}

		// Enqueue WP Media Library dependencies for uploader
		wp_enqueue_media();

		wp_enqueue_style(
			'aeropaywall-admin-css',
			AEROPAYWALL_URL . 'assets/css/admin.css',
			array(),
			AEROPAYWALL_VERSION
		);

		wp_enqueue_script(
			'chart-js',
			'https://cdn.jsdelivr.net/npm/chart.js',
			array(),
			'4.4.1',
			false
		);

		wp_enqueue_script(
			'aeropaywall-admin-js',
			AEROPAYWALL_URL . 'assets/js/admin.js',
			array( 'jquery', 'chart-js' ),
			AEROPAYWALL_VERSION,
			true
		);

		// Enqueue frontend styles on the backend B2B page for gorgeous UI rendering
		if ( strpos( $hook, 'aeropaywall-b2b-dashboard' ) !== false ) {
			wp_enqueue_style(
				'aeropaywall-frontend-css',
				AEROPAYWALL_URL . 'assets/css/frontend.css',
				array(),
				AEROPAYWALL_VERSION
			);
		}
	}

	/**
	 * Ensure required shortcode pages exist. Creates them if missing.
	 * Runs on every 'init' (cheap: bails quickly when option flags are set).
	 */
	public function ensure_plugin_pages() {
		$pages = array(
			'login'         => array( 'title' => 'Login',         'content' => '[aeropaywall_login]' ),
			'signup'        => array( 'title' => 'Sign Up',        'content' => '[aeropaywall_signup]' ),
			'profile'       => array( 'title' => 'My Account',     'content' => '[aeropaywall_profile]' ),
			'pricing'       => array( 'title' => 'Pricing Plans',  'content' => '[aeropaywall_pricing]' ),
			'b2b-dashboard' => array( 'title' => 'B2B Dashboard',  'content' => '[aeropaywall_b2b]' ),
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

		// Ensure B2B corporate subscription demo account exists
		if ( ! username_exists( 'corp_admin_demo' ) ) {
			$demo_id = wp_create_user( 'corp_admin_demo', 'password123', 'admin@corporate-demo.com' );
			if ( ! is_wp_error( $demo_id ) ) {
				update_user_meta( $demo_id, 'first_name', 'Corporate' );
				update_user_meta( $demo_id, 'last_name', 'Demo' );
				update_user_meta( $demo_id, '_aeropaywall_company', 'Demo Corporation' );
				update_user_meta( $demo_id, '_aeropaywall_job_title', 'Director of Technology' );
				update_user_meta( $demo_id, '_aeropaywall_phone', '+1234567890' );
				
				update_user_meta( $demo_id, '_aeropaywall_b2b_role', 'admin' );
				update_user_meta( $demo_id, '_aeropaywall_b2b_domains', array( 'corporate-demo.com' ) );
				update_user_meta( $demo_id, '_aeropaywall_b2b_seats', 10 );
				update_user_meta( $demo_id, '_aeropaywall_expire_date', time() + ( 365 * DAY_IN_SECONDS ) );
				update_user_meta( $demo_id, '_aeropaywall_subscription_status', 'active' );
				
				// Add mock team members
				$m1_id = wp_create_user( 'corp_member_alice', 'password123', 'alice@corporate-demo.com' );
				if ( ! is_wp_error( $m1_id ) ) {
					update_user_meta( $m1_id, 'first_name', 'Alice' );
					update_user_meta( $m1_id, 'last_name', 'Smith' );
					update_user_meta( $m1_id, '_aeropaywall_b2b_parent', $demo_id );
					update_user_meta( $m1_id, '_aeropaywall_expire_date', time() + ( 365 * DAY_IN_SECONDS ) );
					update_user_meta( $m1_id, '_aeropaywall_subscription_status', 'active' );
				}
				$m2_id = wp_create_user( 'corp_member_bob', 'password123', 'bob@corporate-demo.com' );
				if ( ! is_wp_error( $m2_id ) ) {
					update_user_meta( $m2_id, 'first_name', 'Bob' );
					update_user_meta( $m2_id, 'last_name', 'Jones' );
					update_user_meta( $m2_id, '_aeropaywall_b2b_parent', $demo_id );
					update_user_meta( $m2_id, '_aeropaywall_expire_date', time() + ( 365 * DAY_IN_SECONDS ) );
					update_user_meta( $m2_id, '_aeropaywall_subscription_status', 'active' );
				}
			}
		}
	}

	/**
	 * Merge new default settings keys into existing options without overwriting user values.
	 */
	public function merge_default_settings() {
		$settings = get_option( 'aeropaywall_settings', array() );
		$new_keys = array(
			'b2b_discount_threshold' => 10,
			'b2b_discount_low'       => 5,
			'b2b_discount_high'      => 10,
			'b2b_per_seat_price'     => 0,
			'b2c_ngn_price_monthly'    => 7999,
			'b2c_ngn_price_quarterly'  => 19999,
			'b2c_ngn_price_biannually' => 35999,
			'b2c_ngn_price_annually'   => 59999,
			'b2c_ngn_price_lifetime'   => 149999,
			'b2b_ngn_plan_price'       => 39999,
		);
		$changed = false;
		foreach ( $new_keys as $key => $default ) {
			if ( ! isset( $settings[ $key ] ) ) {
				$settings[ $key ] = $default;
				$changed = true;
			}
		}
		if ( $changed ) {
			update_option( 'aeropaywall_settings', $settings );
		}
	}

	/**
	 * Run on plugin activation.
	 */
	public static function activate() {
		// Set default settings
		if ( ! get_option( 'aeropaywall_settings' ) ) {
			$defaults = array(
				'free_limit'        => 3,
				'reset_period'      => 'monthly', // daily, weekly, monthly
				'paywall_title'     => 'Read the full story with AeroPaywall',
				'paywall_message'   => 'You have read your monthly limit of free articles. Register for a free account or upgrade to continue reading.',
				'b2c_price'         => 9.99,
				'b2c_currency'      => 'USD',
				'b2c_cycle'         => 'monthly',
				'b2c_price_monthly'    => 9.99,
				'b2c_price_quarterly'  => 24.99,
				'b2c_price_biannually' => 44.99,
				'b2c_price_annually'   => 79.99,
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
				'b2b_plan_price'         => 49.99,
				'b2b_plan_cycle'         => 'monthly',
				'b2b_plan_features'      => "Unlimited seats whitelist\nAutomated employee invites\nSelf-service corporate portal\nDedicated success manager",
				'b2b_plan_cta'           => 'Register Organization',
				'paywall_categories'     => array(),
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
				'b2b_discount_low'       => 5,    // % discount below threshold
				'b2b_discount_high'      => 10,   // % discount at/above threshold
				'b2b_per_seat_price'     => 0,    // if >0, overrides b2b_plan_price for per-seat calc
				'b2c_ngn_price_monthly'    => 7999,
				'b2c_ngn_price_quarterly'  => 19999,
				'b2c_ngn_price_biannually' => 35999,
				'b2c_ngn_price_annually'   => 59999,
				'b2c_ngn_price_lifetime'   => 149999,
				'b2b_ngn_plan_price'       => 39999,
			);
			update_option( 'aeropaywall_settings', $defaults );
		}

		// Schedule daily cron event for expiration reminders
		if ( ! wp_next_scheduled( 'aeropaywall_daily_cron' ) ) {
			wp_schedule_event( time(), 'daily', 'aeropaywall_daily_cron' );
		}

		// Seed demo categories, posts, and users if not already done
		if ( ! get_option( 'aeropaywall_demo_seeded' ) ) {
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
					'post_content'  => '<p>In this premium enterprise deep dive, we explore how scaling organizational systems require seamless onboarding and bulk team integration. We analyze standard operating procedures, API accesses, and multi-tenant security layers.</p><p>With AeroPaywall B2B features, enterprise customers can easily manage seat distribution, whitelist corporate domains, and access centralized subscription metrics from a beautifully tailored interface.</p>',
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
					'post_title'    => 'Welcome to the AeroPaywall Demo Site',
					'post_content'  => '<p>Welcome! This public story is completely free and accessible. AeroPaywall enables soft-metering, dynamic bypass checks, and responsive subscription gateways.</p><p>Explore the sidebar, read premium entries to trigger the paywall lock, or login with our pre-configured demo users to experience the subscription portals.</p>',
					'post_status'   => 'publish',
					'post_category' => array( $free_cat )
				)
			);

			foreach ( $posts as $pdata ) {
				wp_insert_post( $pdata );
			}

			// Create subscriber users
			$b2c_id = wp_create_user( 'subscriber_demo', 'password123', 'subscriber@example.com' );
			if ( ! is_wp_error( $b2c_id ) ) {
				update_user_meta( $b2c_id, 'first_name', 'Sarah' );
				update_user_meta( $b2c_id, 'last_name', 'Connor' );
				update_user_meta( $b2c_id, '_aeropaywall_expire_date', time() + ( 30 * DAY_IN_SECONDS ) );
				update_user_meta( $b2c_id, '_aeropaywall_subscription_status', 'active' );
			}

			$b2b_id = wp_create_user( 'enterprise_boss', 'password123', 'boss@acme.com' );
			if ( ! is_wp_error( $b2b_id ) ) {
				update_user_meta( $b2b_id, 'first_name', 'Thomas' );
				update_user_meta( $b2b_id, 'last_name', 'Anderson' );
				update_user_meta( $b2b_id, '_aeropaywall_company', 'Acme Corp' );
				update_user_meta( $b2b_id, '_aeropaywall_job_title', 'VP Operations' );
				update_user_meta( $b2b_id, '_aeropaywall_phone', '+15550199' );
				
				update_user_meta( $b2b_id, '_aeropaywall_b2b_role', 'admin' );
				update_user_meta( $b2b_id, '_aeropaywall_b2b_domains', array( 'acme.com' ) );
				update_user_meta( $b2b_id, '_aeropaywall_expire_date', time() + ( 365 * DAY_IN_SECONDS ) );
				update_user_meta( $b2b_id, '_aeropaywall_subscription_status', 'active' );
			}

			// Lock premium categories
			$settings = get_option( 'aeropaywall_settings', array() );
			$settings['paywall_categories'] = array( $premium_cat, $enterprise_cat );
			$settings['global_paywall_enabled'] = 1;
			update_option( 'aeropaywall_settings', $settings );

			// Mark seeded
			update_option( 'aeropaywall_demo_seeded', 1 );
		}
	}


	/**
	 * Run on plugin deactivation.
	 */
	public static function deactivate() {
		// Clear cron jobs
		wp_clear_scheduled_hook( 'aeropaywall_daily_cron' );
	}
}
