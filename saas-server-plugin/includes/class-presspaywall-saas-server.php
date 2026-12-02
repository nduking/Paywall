<?php
/**
 * SaaS REST API Server and Cron Coordinator.
 * Exposes license activation, validation, and deactivation routes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_SaaS_Server {

	/**
	 * Option holding the SHA-256 hash of the dashboard admin access token.
	 */
	const ADMIN_TOKEN_OPTION = 'presspaywall_saas_admin_token_hash';

	/**
	 * Public endpoint budget per client IP.
	 */
	const RATE_LIMIT_REQUESTS = 60;
	const RATE_LIMIT_WINDOW   = 600; // seconds

	/**
	 * Initialize the API server hooks and cron tasks.
	 */
	public function init() {
		// Register REST API endpoints
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// Register daily cron hook for renewals
		add_action( 'presspaywall_saas_daily_cron', array( 'PressPaywall_SaaS_DB', 'process_yearly_renewals' ) );
		add_action( 'aeropaywall_saas_daily_cron', array( 'PressPaywall_SaaS_DB', 'process_yearly_renewals' ) );

		// Ensure cron event is scheduled on init
		add_action( 'init', array( $this, 'schedule_saas_cron' ) );

		// Bring the license table schema up to date after plugin updates
		add_action( 'init', array( 'PressPaywall_SaaS_DB', 'maybe_upgrade' ) );
	}

	/**
	 * Register licensing API routes.
	 */
	public function register_routes() {
		$public = array( $this, 'permit_public_request' );
		$admin  = array( $this, 'permit_admin_request' );

		register_rest_route( 'aeropaywall/v1', '/activate', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_activate' ),
			'permission_callback' => $public,
		) );

		register_rest_route( 'aeropaywall/v1', '/validate', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_validate' ),
			'permission_callback' => $public,
		) );

		register_rest_route( 'aeropaywall/v1', '/deactivate', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_deactivate' ),
			'permission_callback' => $public,
		) );

		register_rest_route( 'aeropaywall/v1', '/tickets/create', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_create_ticket' ),
			'permission_callback' => $public,
		) );

		register_rest_route( 'aeropaywall/v1', '/tickets/list', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_list_tickets' ),
			'permission_callback' => $public,
		) );

		// Replying as support staff is an administrator action.
		register_rest_route( 'aeropaywall/v1', '/tickets/reply', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_reply_ticket' ),
			'permission_callback' => $admin,
		) );
	}

	/**
	 * Client IP used for rate limiting.
	 */
	private function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) : '';
		return $ip ? $ip : 'unknown';
	}

	/**
	 * Fixed-window rate limit for the unauthenticated endpoints (slows license-key guessing and ticket spam).
	 */
	public function permit_public_request( WP_REST_Request $request ) {
		$limit = (int) apply_filters( 'presspaywall_saas_rate_limit', self::RATE_LIMIT_REQUESTS );
		if ( $limit <= 0 || $this->is_admin_request( $request ) ) {
			return true;
		}

		$key   = 'ap_saas_rl_' . md5( $this->client_ip() );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return new WP_Error( 'rate_limited', 'Too many requests. Please try again in a few minutes.', array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, self::RATE_LIMIT_WINDOW );

		return true;
	}

	/**
	 * Only site administrators (cookie auth) or holders of the dashboard admin token.
	 */
	public function permit_admin_request( WP_REST_Request $request ) {
		if ( $this->is_admin_request( $request ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', 'Administrator authentication required.', array( 'status' => 401 ) );
	}

	/**
	 * Whether the request is authenticated as a SaaS administrator.
	 */
	private function is_admin_request( WP_REST_Request $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$header = (string) $request->get_header( 'authorization' );
		if ( 0 !== stripos( $header, 'Bearer ' ) ) {
			return false;
		}
		$token       = trim( substr( $header, 7 ) );
		$stored_hash = (string) get_option( self::ADMIN_TOKEN_OPTION, '' );

		return '' !== $token && '' !== $stored_hash && hash_equals( $stored_hash, hash( 'sha256', $token ) );
	}

	/**
	 * Create a new dashboard admin token, store only its hash, and return the plaintext once.
	 */
	public static function regenerate_admin_token() {
		$token = 'apadm_' . bin2hex( random_bytes( 24 ) );
		update_option( self::ADMIN_TOKEN_OPTION, hash( 'sha256', $token ), false );
		return $token;
	}

	/**
	 * Handle POST /activate
	 */
	public function handle_activate( WP_REST_Request $request ) {
		$license_key = $request->get_param( 'license_key' );
		$domain      = $request->get_param( 'client_domain' );

		if ( empty( $license_key ) || empty( $domain ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Missing license key or client domain parameter.',
			), 400 );
		}

		$result = AeroPaywall_SaaS_DB::activate_license( $license_key, $domain );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => $result->get_error_message(),
			), 400 );
		}

		if ( false === $result ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'License activation could not be saved.',
			), 500 );
		}

		$license = AeroPaywall_SaaS_DB::get_license( $license_key );

		return new WP_REST_Response( array(
			'success'           => true,
			'message'           => 'License key activated successfully.',
			'expire_date'       => $license->expire_date,
			'plan_tier'         => $license->plan_tier,
			'activation_secret' => $result, // Store this; it is required to deactivate
		), 200 );
	}

	/**
	 * Handle POST /validate
	 */
	public function handle_validate( WP_REST_Request $request ) {
		$license_key = $request->get_param( 'license_key' );
		$domain      = $request->get_param( 'client_domain' );

		if ( empty( $license_key ) || empty( $domain ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Missing license key or client domain parameter.',
			), 400 );
		}

		$result = AeroPaywall_SaaS_DB::validate_license( $license_key, $domain );

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Handle POST /deactivate
	 */
	public function handle_deactivate( WP_REST_Request $request ) {
		$license_key = $request->get_param( 'license_key' );
		$domain      = $request->get_param( 'client_domain' );
		$secret      = (string) $request->get_param( 'activation_secret' );

		if ( empty( $license_key ) || empty( $domain ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Missing license key or client domain parameter.',
			), 400 );
		}

		$result = AeroPaywall_SaaS_DB::deactivate_license( $license_key, $domain, $secret );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => $result->get_error_message(),
			), 'forbidden' === $result->get_error_code() ? 403 : 400 );
		}

		return new WP_REST_Response( array(
			'success' => true,
			'message' => 'License key deactivated successfully.',
		), 200 );
	}

	/**
	 * Handle POST /tickets/create
	 */
	public function handle_create_ticket( WP_REST_Request $request ) {
		$license_key = $request->get_param( 'license_key' );
		$domain      = $request->get_param( 'client_domain' );
		$subject     = $request->get_param( 'subject' );
		$description = $request->get_param( 'description' );
		$priority    = $request->get_param( 'priority' );

		if ( empty( $license_key ) || empty( $domain ) || empty( $subject ) || empty( $description ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Missing required ticket fields (license_key, client_domain, subject, description).',
			), 400 );
		}

		// Verify license is active for this domain before registering tickets
		$license = AeroPaywall_SaaS_DB::get_license( $license_key );
		if ( ! $license || $license->status !== 'active' ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Support requests require an active, validated license key.',
			), 403 );
		}

		$ticket_id = AeroPaywall_SaaS_DB::create_ticket( $license_key, $domain, $subject, $description, $priority );

		if ( ! $ticket_id ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Database ticket creation failed.',
			), 500 );
		}

		return new WP_REST_Response( array(
			'success'   => true,
			'message'   => 'Support ticket submitted successfully.',
			'ticket_id' => $ticket_id,
		), 200 );
	}

	/**
	 * Handle POST /tickets/list
	 * Customers see the tickets for their license key; authenticated admins see every ticket.
	 */
	public function handle_list_tickets( WP_REST_Request $request ) {
		if ( $this->is_admin_request( $request ) ) {
			return new WP_REST_Response( array(
				'success' => true,
				'tickets' => AeroPaywall_SaaS_DB::get_all_tickets(),
			), 200 );
		}

		$license_key = $request->get_param( 'license_key' );

		if ( empty( $license_key ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Missing license key parameter.',
			), 400 );
		}

		$tickets = AeroPaywall_SaaS_DB::get_tickets_by_key( $license_key );

		return new WP_REST_Response( array(
			'success' => true,
			'tickets' => $tickets,
		), 200 );
	}

	/**
	 * Handle POST /tickets/reply (administrators only, see permit_admin_request()).
	 */
	public function handle_reply_ticket( WP_REST_Request $request ) {
		$ticket_id = (int) $request->get_param( 'ticket_id' );
		$reply     = $request->get_param( 'admin_reply' );

		if ( empty( $ticket_id ) || empty( $reply ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Missing ticket_id or admin_reply parameter.',
			), 400 );
		}

		$result = AeroPaywall_SaaS_DB::reply_to_ticket( $ticket_id, $reply );

		if ( ! $result ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Ticket reply database save failed.',
			), 500 );
		}

		return new WP_REST_Response( array(
			'success' => true,
			'message' => 'Super Admin ticket reply posted successfully.',
		), 200 );
	}

	/**
	 * Schedule server-side yearly renewal cron checks.
	 */
	public function schedule_saas_cron() {
		if ( ! wp_next_scheduled( 'presspaywall_saas_daily_cron' ) ) {
			wp_schedule_event( time(), 'daily', 'presspaywall_saas_daily_cron' );
		}
	}
}

// Backward compatibility class alias
if ( ! class_exists( 'AeroPaywall_SaaS_Server' ) ) {
	class_alias( 'PressPaywall_SaaS_Server', 'AeroPaywall_SaaS_Server' );
}
