<?php
/**
 * SaaS License Client Manager.
 * Handles license verification, transient caching, and paywall bypass on client sites.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_SaaS_Client {

	/**
	 * Initialize hooks.
	 */
	public function init() {
		// Periodically validate license status
		add_action( 'init', array( $this, 'maybe_validate_license' ) );

		// Process manual license activation form submission
		add_action( 'admin_init', array( $this, 'process_client_activation' ) );
		
		// Process manual license deactivation
		add_action( 'admin_init', array( $this, 'process_client_deactivation' ) );

		// Process manual support ticket submission
		add_action( 'admin_init', array( $this, 'process_support_ticket_submission' ) );
	}

	/**
	 * Whether licensing applies to this install. Off only when PRESSPAYWALL_LICENSING_ENABLED is
	 * defined as false (this site's presspaywall.php); otherwise licensing works as normal.
	 */
	public static function licensing_enabled() {
		return ! defined( 'PRESSPAYWALL_LICENSING_ENABLED' ) || PRESSPAYWALL_LICENSING_ENABLED;
	}

	/**
	 * Always verify the licensing server's TLS certificate, including when WP_DEBUG is on (many live
	 * sites leave it on). To test against a server with a self-signed certificate, opt out explicitly:
	 *     add_filter( 'aeropaywall_saas_sslverify', '__return_false' );
	 */
	private static function ssl_verify() {
		return (bool) apply_filters( 'aeropaywall_saas_sslverify', true );
	}

	/**
	 * Licence calls must use HTTPS, except on local/development installs (wp_get_environment_type()).
	 */
	private static function server_url_allowed( $url ) {
		if ( strpos( strtolower( $url ), 'https://' ) === 0 ) {
			return true;
		}
		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/**
	 * This site's activation token from the licensing server. Stored in its own option (not in
	 * aeropaywall_settings, which the settings form overwrites) and never shown in the admin.
	 */
	public static function get_activation_token() {
		return (string) get_option( 'aeropaywall_saas_activation_token', '' );
	}

	private static function save_activation_token( $token ) {
		$token = sanitize_text_field( (string) $token );
		if ( $token === '' ) {
			delete_option( 'aeropaywall_saas_activation_token' );
		} else {
			update_option( 'aeropaywall_saas_activation_token', $token, false );
		}
	}

	/**
	 * Check if the client site has a valid active license.
	 */
	public function is_license_valid() {
		if ( ! self::licensing_enabled() ) {
			return true; // Licensing switched off for this install.
		}

		$settings = get_option( 'aeropaywall_settings', array() );
		$mode     = isset( $settings['saas_mode'] ) ? $settings['saas_mode'] : 'client';

		// If running in Server Mode or standalone (none), license is implicitly valid
		if ( $mode !== 'client' ) {
			return true;
		}

		$status = get_transient( 'aeropaywall_license_valid' );

		if ( $status === 'valid' ) {
			return true;
		}

		if ( $status === 'invalid' ) {
			return false;
		}

		// Transient expired, run validation check
		return $this->validate_license_with_server();
	}

	/**
	 * Run validation request against central server.
	 */
	public function validate_license_with_server() {
		$settings   = get_option( 'aeropaywall_settings', array() );
		$server_url = isset( $settings['saas_server_url'] ) ? esc_url_raw( $settings['saas_server_url'] ) : '';
		$license_key = isset( $settings['saas_license_key'] ) ? sanitize_text_field( $settings['saas_license_key'] ) : '';

		if ( empty( $server_url ) || empty( $license_key ) ) {
			set_transient( 'aeropaywall_license_valid', 'invalid', 12 * HOUR_IN_SECONDS );
			return false;
		}

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );

		// Request validation endpoint
		$response = wp_remote_post(
			$server_url . '/wp-json/aeropaywall/v1/validate',
			array(
				'timeout'   => 10,
				'sslverify' => self::ssl_verify(),
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => json_encode( array(
					'license_key'      => $license_key,
					'client_domain'    => $domain,
					'activation_token' => self::get_activation_token(),
				) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			// Server is offline: Fall back to local grace cache to avoid breaking client site
			$grace_count = (int) get_option( 'aeropaywall_license_grace_count', 0 );
			if ( $grace_count < 5 ) {
				// Allow reading for up to 5 validation intervals (2.5 days total offline limit)
				update_option( 'aeropaywall_license_grace_count', $grace_count + 1 );
				set_transient( 'aeropaywall_license_valid', 'valid', 12 * HOUR_IN_SECONDS );
				return true;
			}
			set_transient( 'aeropaywall_license_valid', 'invalid', 12 * HOUR_IN_SECONDS );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! empty( $body['valid'] ) && $body['valid'] === true ) {
			// Validation succeeded
			delete_option( 'aeropaywall_license_grace_count' );

			// Sites activated before activation tokens existed are issued one on check-in.
			if ( ! empty( $body['activation_token'] ) ) {
				self::save_activation_token( $body['activation_token'] );
			}
			
			// Store expiration date returned
			if ( isset( $body['expire_date'] ) ) {
				$settings['saas_license_expiry'] = $body['expire_date'];
				update_option( 'aeropaywall_settings', $settings );
			}

			set_transient( 'aeropaywall_license_valid', 'valid', 12 * HOUR_IN_SECONDS );
			return true;
		}

		// Validation failed
		set_transient( 'aeropaywall_license_valid', 'invalid', 12 * HOUR_IN_SECONDS );
		return false;
	}

	/**
	 * Run check validation on page loads periodically.
	 */
	public function maybe_validate_license() {
		if ( ! self::licensing_enabled() ) {
			return; // No calls to a licensing server.
		}

		// Run a silent check. If invalid, the main loader can check this function.
		$this->is_license_valid();
	}

	/**
	 * Handle manual client activation form submission.
	 */
	public function process_client_activation() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( empty( $_POST['ap_client_action'] ) || $_POST['ap_client_action'] !== 'activate_license' ) {
			return;
		}

		check_admin_referer( 'ap_client_activate_nonce' );

		$server_url  = isset( $_POST['saas_server_url'] ) ? esc_url_raw( trim( $_POST['saas_server_url'] ) ) : '';
		$license_key = isset( $_POST['saas_license_key'] ) ? sanitize_text_field( trim( $_POST['saas_license_key'] ) ) : '';

		if ( empty( $server_url ) || empty( $license_key ) ) {
			wp_redirect( add_query_arg( array( 'ap_error' => urlencode( 'Server URL and License Key are required.' ) ) ) );
			exit;
		}

		if ( ! self::server_url_allowed( $server_url ) ) {
			wp_redirect( add_query_arg( array( 'ap_error' => urlencode( 'The licensing server URL must start with https://.' ) ) ) );
			exit;
		}

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );

		// Call central activate route
		$response = wp_remote_post(
			$server_url . '/wp-json/aeropaywall/v1/activate',
			array(
				'timeout'   => 15,
				'sslverify' => self::ssl_verify(),
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => json_encode( array(
					'license_key'      => $license_key,
					'client_domain'    => $domain,
					'activation_token' => self::get_activation_token(),
				) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			wp_redirect( add_query_arg( array( 'ap_error' => urlencode( 'Connection error: ' . $response->get_error_message() ) ) ) );
			exit;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status_code !== 200 || empty( $body['success'] ) ) {
			$msg = isset( $body['message'] ) ? $body['message'] : 'Activation failed.';
			wp_redirect( add_query_arg( array( 'ap_error' => urlencode( $msg ) ) ) );
			exit;
		}

		// Activation succeeded! Keep this site's activation token (needed for validation and deactivation).
		self::save_activation_token( isset( $body['activation_token'] ) ? $body['activation_token'] : '' );

		// Save settings
		$settings = get_option( 'aeropaywall_settings', array() );
		$settings['saas_server_url']     = $server_url;
		$settings['saas_license_key']    = $license_key;
		$settings['saas_license_status'] = 'active';
		$settings['saas_license_expiry'] = isset( $body['expire_date'] ) ? $body['expire_date'] : '';
		$settings['saas_plan_tier']      = isset( $body['plan_tier'] ) ? $body['plan_tier'] : 'Standard SaaS';

		update_option( 'aeropaywall_settings', $settings );
		set_transient( 'aeropaywall_license_valid', 'valid', 12 * HOUR_IN_SECONDS );
		delete_option( 'aeropaywall_license_grace_count' );

		wp_redirect( add_query_arg( array( 'ap_success' => urlencode( 'License activated successfully!' ) ) ) );
		exit;
	}

	/**
	 * Handle manual client deactivation form submission.
	 */
	public function process_client_deactivation() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( empty( $_POST['ap_client_action'] ) || $_POST['ap_client_action'] !== 'deactivate_license' ) {
			return;
		}

		check_admin_referer( 'ap_client_deactivate_nonce' );

		$settings   = get_option( 'aeropaywall_settings', array() );
		$server_url = isset( $settings['saas_server_url'] ) ? esc_url_raw( $settings['saas_server_url'] ) : '';
		$license_key = isset( $settings['saas_license_key'] ) ? sanitize_text_field( $settings['saas_license_key'] ) : '';

		if ( ! empty( $server_url ) && ! empty( $license_key ) ) {
			$domain = wp_parse_url( home_url(), PHP_URL_HOST );

			// Call central deactivate endpoint (un-binds domain)
			wp_remote_post(
				$server_url . '/wp-json/aeropaywall/v1/deactivate',
				array(
					'timeout'   => 10,
					'sslverify' => self::ssl_verify(),
					'headers'   => array( 'Content-Type' => 'application/json' ),
					'body'      => json_encode( array(
						'license_key'      => $license_key,
						'client_domain'    => $domain,
						'activation_token' => self::get_activation_token(),
					) ),
				)
			);
		}

		// Clear local values
		delete_option( 'aeropaywall_saas_activation_token' );
		$settings['saas_license_key']    = '';
		$settings['saas_license_status'] = 'inactive';
		$settings['saas_license_expiry'] = '';
		$settings['saas_plan_tier']      = '';
		update_option( 'aeropaywall_settings', $settings );
		delete_transient( 'aeropaywall_license_valid' );
		delete_option( 'aeropaywall_license_grace_count' );

		wp_redirect( add_query_arg( array( 'ap_success' => urlencode( 'License key deactivated successfully.' ) ) ) );
		exit;
	}

	/**
	 * Handle manual client support ticket submission.
	 */
	public function process_support_ticket_submission() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( empty( $_POST['ap_client_action'] ) || $_POST['ap_client_action'] !== 'submit_support_ticket' ) {
			return;
		}

		check_admin_referer( 'ap_client_support_nonce' );

		$settings   = get_option( 'aeropaywall_settings', array() );
		$server_url = isset( $settings['saas_server_url'] ) ? esc_url_raw( $settings['saas_server_url'] ) : '';
		$license_key = isset( $settings['saas_license_key'] ) ? sanitize_text_field( $settings['saas_license_key'] ) : '';

		$subject     = isset( $_POST['support_subject'] ) ? sanitize_text_field( $_POST['support_subject'] ) : '';
		$description = isset( $_POST['support_description'] ) ? sanitize_textarea_field( $_POST['support_description'] ) : '';
		$priority    = isset( $_POST['support_priority'] ) ? sanitize_text_field( $_POST['support_priority'] ) : 'medium';

		if ( empty( $server_url ) || empty( $license_key ) || empty( $subject ) || empty( $description ) ) {
			wp_redirect( add_query_arg( array( 'ap_error' => urlencode( 'All fields are required.' ) ) ) );
			exit;
		}

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );

		// Call central create ticket route
		$response = wp_remote_post(
			$server_url . '/wp-json/aeropaywall/v1/tickets/create',
			array(
				'timeout'   => 15,
				'sslverify' => self::ssl_verify(),
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => json_encode( array(
					'license_key'   => $license_key,
					'client_domain' => $domain,
					'subject'       => $subject,
					'description'   => $description,
					'priority'      => $priority,
				) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			wp_redirect( add_query_arg( array( 'ap_error' => urlencode( 'Connection error: ' . $response->get_error_message() ) ) ) );
			exit;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status_code !== 200 || empty( $body['success'] ) ) {
			$msg = isset( $body['message'] ) ? $body['message'] : 'Failed to submit support ticket.';
			wp_redirect( add_query_arg( array( 'ap_error' => urlencode( $msg ) ) ) );
			exit;
		}

		wp_redirect( add_query_arg( array( 'ap_success' => urlencode( 'Support ticket submitted successfully!' ) ) ) );
		exit;
	}

	/**
	 * Fetch active support tickets list from central server.
	 */
	public function get_client_support_tickets() {
		$settings   = get_option( 'aeropaywall_settings', array() );
		$server_url = isset( $settings['saas_server_url'] ) ? esc_url_raw( $settings['saas_server_url'] ) : '';
		$license_key = isset( $settings['saas_license_key'] ) ? sanitize_text_field( $settings['saas_license_key'] ) : '';

		if ( empty( $server_url ) || empty( $license_key ) ) {
			return array();
		}

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );

		$response = wp_remote_post(
			$server_url . '/wp-json/aeropaywall/v1/tickets/list',
			array(
				'timeout'   => 8,
				'sslverify' => self::ssl_verify(),
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => json_encode( array(
					'license_key'   => $license_key,
					'client_domain' => $domain,
				) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return isset( $body['tickets'] ) ? $body['tickets'] : array();
	}
}

// Backward compatibility class alias
if ( ! class_exists( 'AeroPaywall_SaaS_Client' ) ) {
	class_alias( 'PressPaywall_SaaS_Client', 'AeroPaywall_SaaS_Client' );
}
