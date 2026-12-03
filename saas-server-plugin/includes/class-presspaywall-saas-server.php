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

		// Add activation-token columns to existing licence tables after an update
		add_action( 'init', array( 'PressPaywall_SaaS_DB', 'maybe_upgrade_schema' ) );
	}

	/**
	 * Register licensing API routes.
	 */
	public function register_routes() {
		register_rest_route( 'aeropaywall/v1', '/activate', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_activate' ),
			'permission_callback' => '__return_true', // Public validation endpoint
		) );

		register_rest_route( 'aeropaywall/v1', '/validate', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_validate' ),
			'permission_callback' => '__return_true',
		) );

		register_rest_route( 'aeropaywall/v1', '/deactivate', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_deactivate' ),
			'permission_callback' => '__return_true',
		) );

		register_rest_route( 'aeropaywall/v1', '/tickets/create', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_create_ticket' ),
			'permission_callback' => '__return_true',
		) );

		register_rest_route( 'aeropaywall/v1', '/tickets/list', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_list_tickets' ),
			'permission_callback' => '__return_true',
		) );

		// Super-admin only. Authenticate with a WordPress Application Password
		// (Authorization: Basic base64("username:application password")) or a logged-in cookie + REST nonce.
		register_rest_route( 'aeropaywall/v1', '/tickets/reply', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_reply_ticket' ),
			'permission_callback' => array( $this, 'can_manage_saas' ),
		) );

		// Lets the SaaS dashboard check admin credentials at sign-in.
		register_rest_route( 'aeropaywall/v1', '/admin/whoami', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( $this, 'handle_admin_whoami' ),
			'permission_callback' => array( $this, 'can_manage_saas' ),
		) );
	}

	/**
	 * Only site administrators of the licensing server may act as "Super Admin".
	 */
	public function can_manage_saas() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			'Super Admin access requires a WordPress administrator account (use an Application Password).',
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	/**
	 * Handle GET /admin/whoami
	 */
	public function handle_admin_whoami() {
		$user = wp_get_current_user();
		return new WP_REST_Response( array(
			'success'      => true,
			'display_name' => $user->display_name,
		), 200 );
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

		$result = AeroPaywall_SaaS_DB::activate_license( $license_key, $domain, (string) $request->get_param( 'activation_token' ) );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => $result->get_error_message(),
			), 400 );
		}

		$license = AeroPaywall_SaaS_DB::get_license( $license_key );

		return new WP_REST_Response( array(
			'success'     => true,
			'message'     => 'License key activated successfully.',
			'expire_date'      => $license->expire_date,
			'plan_tier'        => $license->plan_tier,
			'activation_token' => $result, // Secret for this site only: send it with /validate and /deactivate.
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

		$result = AeroPaywall_SaaS_DB::validate_license( $license_key, $domain, (string) $request->get_param( 'activation_token' ) );

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Handle POST /deactivate
	 */
	public function handle_deactivate( WP_REST_Request $request ) {
		$license_key = $request->get_param( 'license_key' );
		$domain      = $request->get_param( 'client_domain' );

		if ( empty( $license_key ) || empty( $domain ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Missing license key or client domain parameter.',
			), 400 );
		}

		$result = AeroPaywall_SaaS_DB::deactivate_license( $license_key, $domain, (string) $request->get_param( 'activation_token' ) );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => $result->get_error_message(),
			), 400 );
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
	 */
	public function handle_list_tickets( WP_REST_Request $request ) {
		$license_key = $request->get_param( 'license_key' );
		$domain      = $request->get_param( 'client_domain' );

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
	 * Handle POST /tickets/reply
	 */
	public function handle_reply_ticket( WP_REST_Request $request ) {
		$ticket_id = (int) $request->get_param( 'ticket_id' );
		$reply     = (string) $request->get_param( 'admin_reply' );

		if ( empty( $ticket_id ) || trim( $reply ) === '' ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Missing ticket_id or admin_reply parameter.',
			), 400 );
		}

		if ( ! AeroPaywall_SaaS_DB::get_ticket( $ticket_id ) ) {
			return new WP_REST_Response( array(
				'success' => false,
				'message' => 'Ticket not found.',
			), 404 );
		}

		$result = AeroPaywall_SaaS_DB::reply_to_ticket( $ticket_id, $reply );

		if ( false === $result ) { // 0 rows changed (same reply re-sent) is not an error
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
