<?php
/**
 * SaaS Database Manager.
 * Handles custom DB table creation and CRUD operations for client license activations.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_SaaS_DB {

	/**
	 * Get the full custom licenses table name with prefix.
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'presspaywall_licenses';
	}

	/**
	 * Get the full custom tickets table name with prefix.
	 */
	public static function get_tickets_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'presspaywall_tickets';
	}

	/**
	 * Create/Upgrade custom database tables using dbDelta.
	 */
	public static function create_tables() {
		global $wpdb;
		$table_name      = self::get_table_name();
		$tickets_table   = self::get_tickets_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql_licenses = "CREATE TABLE $table_name (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			license_key varchar(100) NOT NULL,
			client_domain varchar(255) NOT NULL DEFAULT '',
			status varchar(50) NOT NULL DEFAULT 'inactive',
			owner_email varchar(100) NOT NULL DEFAULT '',
			plan_tier varchar(100) NOT NULL DEFAULT 'Standard SaaS',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			expire_date datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			last_validated datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			activation_secret varchar(64) NOT NULL DEFAULT '',
			activation_count int(11) NOT NULL DEFAULT 0,
			activation_window_start datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY license_key (license_key),
			KEY client_domain (client_domain(191))
		) $charset_collate;";

		$sql_tickets = "CREATE TABLE $tickets_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			license_key varchar(100) NOT NULL,
			client_domain varchar(255) NOT NULL,
			subject varchar(255) NOT NULL,
			description text NOT NULL,
			priority varchar(50) NOT NULL DEFAULT 'medium',
			status varchar(50) NOT NULL DEFAULT 'open',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			admin_reply text NOT NULL,
			PRIMARY KEY  (id),
			KEY license_key (license_key),
			KEY client_domain (client_domain(191))
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_licenses );
		dbDelta( $sql_tickets );

		update_option( 'presspaywall_saas_db_version', self::DB_VERSION );
	}

	/**
	 * Schema version; bump when create_tables() changes so existing installs are upgraded.
	 */
	const DB_VERSION = '3';

	/**
	 * Run create_tables() when the stored schema is older than the code (activation hooks don't run on updates).
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'presspaywall_saas_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
		}
	}

	/**
	 * Generate a license key: AP-XXXX-XXXX-XXXX-XXXX from a CSPRNG (64 bits).
	 */
	public static function generate_license_key() {
		$groups = str_split( strtoupper( bin2hex( random_bytes( 8 ) ) ), 4 );
		return 'AP-' . implode( '-', $groups );
	}

	/**
	 * Fetch a license record by key.
	 */
	public static function get_license( $license_key ) {
		global $wpdb;
		$table = self::get_table_name();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM $table WHERE license_key = %s LIMIT 1", sanitize_text_field( $license_key ) )
		);
	}

	/**
	 * Create a new license key in database.
	 */
	public static function add_license( $license_key, $owner_email, $plan_tier = 'Standard SaaS', $duration_days = 365 ) {
		global $wpdb;
		$table = self::get_table_name();

		$inserted = $wpdb->insert(
			$table,
			array(
				'license_key'    => sanitize_text_field( $license_key ),
				'client_domain'  => '',
				'status'         => 'inactive',
				'owner_email'    => sanitize_email( $owner_email ),
				'plan_tier'      => sanitize_text_field( $plan_tier ),
				'created_at'     => current_time( 'mysql' ),
				'expire_date'    => date( 'Y-m-d H:i:s', time() + ( $duration_days * DAY_IN_SECONDS ) ),
				'last_validated' => '0000-00-00 00:00:00',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return $inserted ? $wpdb->insert_id : false;
	}

	/**
	 * How many times a key may be activated on a new site in any 30-day window.
	 */
	private static function max_activations_per_30_days() {
		return max( 1, (int) apply_filters( 'presspaywall_saas_max_activations_per_30_days', 3 ) );
	}

	/**
	 * Whether $secret is the one issued to the site this licence is bound to. Licences activated
	 * before secrets existed have none and pass until they adopt one (see validate_license()).
	 */
	private static function activation_secret_matches( $license, $secret ) {
		if ( empty( $license->activation_secret ) ) {
			return true;
		}
		return is_string( $secret ) && '' !== $secret && hash_equals( $license->activation_secret, hash( 'sha256', $secret ) );
	}

	/**
	 * Admin reset: unbind a licence from its site so it can be activated again (e.g. the site lost its secret).
	 */
	public static function reset_activation( $id ) {
		global $wpdb;
		return $wpdb->update(
			self::get_table_name(),
			array( 'client_domain' => '', 'activation_secret' => '', 'status' => 'inactive' ),
			array( 'id' => (int) $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Activate a license for a specific domain.
	 * Returns the new per-site activation secret (string) on success; the site sends it with later
	 * /validate and /deactivate calls.
	 */
	public static function activate_license( $license_key, $domain, $activation_secret = '' ) {
		global $wpdb;
		$table   = self::get_table_name();
		$license = self::get_license( $license_key );

		if ( ! $license ) {
			return new WP_Error( 'invalid_key', 'The provided license key is invalid.' );
		}

		if ( $license->status === 'suspended' ) {
			return new WP_Error( 'suspended', 'This license has been suspended by the administrator.' );
		}

		$clean_domain = self::clean_domain( $domain );
		if ( '' === $clean_domain ) {
			return new WP_Error( 'invalid_domain', 'A client domain is required.' );
		}

		// Check if already active on a different domain
		if ( ! empty( $license->client_domain ) && self::clean_domain( $license->client_domain ) !== $clean_domain ) {
			return new WP_Error( 'domain_mismatch', 'This license key is already active on another domain: ' . esc_html( $license->client_domain ) );
		}

		$already_on_this_domain = ! empty( $license->client_domain );

		// Re-activating an active site needs that site's secret; otherwise anyone with the key could
		// re-activate, replace the secret and lock the real site out.
		if ( $already_on_this_domain && ! self::activation_secret_matches( $license, $activation_secret ) ) {
			return new WP_Error( 'already_active', 'This license is already active on this domain. Re-activate from the site that activated it, or contact support to reset the activation.' );
		}

		// Moving onto a new site: limit how often, so one key can't be rotated between many sites.
		$count        = (int) $license->activation_count;
		$window_start = strtotime( $license->activation_window_start . ' UTC' ); // stored with gmdate()
		if ( ! $already_on_this_domain ) {
			if ( ! $window_start || $window_start < time() - 30 * DAY_IN_SECONDS ) {
				$count        = 0;
				$window_start = time();
			}
			if ( $count >= self::max_activations_per_30_days() ) {
				return new WP_Error( 'activation_limit', sprintf( 'This license has been activated on a new site %d times in the last 30 days. Please contact support.', self::max_activations_per_30_days() ) );
			}
			$count++;
		}

		// Fresh secret on every activation. Only the activating site receives it, and it is required to
		// deactivate, so knowing a key and its (public) domain is no longer enough to unbind someone's license.
		$secret = bin2hex( random_bytes( 32 ) );

		$updated = $wpdb->update(
			$table,
			array(
				'client_domain'     => $clean_domain,
				'status'            => 'active',
				'last_validated'    => current_time( 'mysql' ),
				'activation_secret' => hash( 'sha256', $secret ),
				'activation_count'        => $count,
				'activation_window_start' => gmdate( 'Y-m-d H:i:s', $window_start ? $window_start : time() ),
			),
			array( 'license_key' => $license->license_key ),
			array( '%s', '%s', '%s', '%s', '%d', '%s' ),
			array( '%s' )
		);

		return ( $updated !== false ) ? $secret : new WP_Error( 'db_error', 'Activation could not be saved.' );
	}

	/**
	 * Deactivate/Unbind a license.
	 */
	public static function deactivate_license( $license_key, $domain, $activation_secret = '' ) {
		global $wpdb;
		$table   = self::get_table_name();
		$license = self::get_license( $license_key );

		if ( ! $license ) {
			return new WP_Error( 'invalid_key', 'The provided license key is invalid.' );
		}

		$clean_domain = self::clean_domain( $domain );
		if ( self::clean_domain( $license->client_domain ) !== $clean_domain ) {
			return new WP_Error( 'domain_mismatch', 'Domain mismatch. Key is not registered to this site.' );
		}

		// Activations made since secrets were introduced must present the secret issued to that site.
		// (Older activations have none; they gain one the next time the site re-activates.)
		if ( ! empty( $license->activation_secret ) ) {
			if ( empty( $activation_secret ) || ! hash_equals( $license->activation_secret, hash( 'sha256', (string) $activation_secret ) ) ) {
				return new WP_Error( 'forbidden', 'This site is not authorised to deactivate the license.' );
			}
		}

		$updated = $wpdb->update(
			$table,
			array(
				'client_domain'     => '',
				'status'            => 'inactive',
				'activation_secret' => '',
			),
			array( 'license_key' => $license->license_key ),
			array( '%s', '%s', '%s' ),
			array( '%s' )
		);

		return ( $updated !== false );
	}

	/**
	 * Validate domain binding and expiration status.
	 */
	public static function validate_license( $license_key, $domain, $activation_secret = '' ) {
		global $wpdb;
		$table   = self::get_table_name();
		$license = self::get_license( $license_key );

		if ( ! $license ) {
			return array(
				'valid'   => false,
				'status'  => 'invalid',
				'message' => 'License key is invalid.',
			);
		}

		$clean_domain = self::clean_domain( $domain );
		if ( self::clean_domain( $license->client_domain ) !== $clean_domain ) {
			return array(
				'valid'   => false,
				'status'  => 'mismatch',
				'message' => 'License key is active on another domain.',
			);
		}

		if ( ! self::activation_secret_matches( $license, $activation_secret ) ) {
			return array(
				'valid'   => false,
				'status'  => 'unverified',
				'message' => 'This site\'s activation could not be verified. Re-activate from the site that activated the license, or contact support.',
			);
		}

		if ( $license->status !== 'active' ) {
			return array(
				'valid'   => false,
				'status'  => $license->status,
				'message' => 'License is currently ' . esc_html( $license->status ) . '.',
			);
		}

		if ( strtotime( $license->expire_date ) < time() ) {
			// Update status to expired
			$wpdb->update(
				$table,
				array( 'status' => 'expired' ),
				array( 'id' => $license->id ),
				array( '%s' ),
				array( '%d' )
			);

			return array(
				'valid'   => false,
				'status'  => 'expired',
				'message' => 'License key expired on ' . $license->expire_date . '.',
			);
		}

		$update = array( 'last_validated' => current_time( 'mysql' ) );
		$result = array(
			'valid'       => true,
			'status'      => 'active',
			'plan_tier'   => $license->plan_tier,
			'expire_date' => $license->expire_date,
			'message'     => 'License is active and valid.',
		);

		// Sites activated before secrets existed adopt one on their next check-in.
		if ( empty( $license->activation_secret ) ) {
			$new_secret                  = bin2hex( random_bytes( 32 ) );
			$update['activation_secret'] = hash( 'sha256', $new_secret );
			$result['activation_secret'] = $new_secret;
		}

		$wpdb->update( $table, $update, array( 'id' => $license->id ), null, array( '%d' ) );

		return $result;
	}

	/**
	 * Fetch all license records.
	 */
	public static function get_all_licenses() {
		global $wpdb;
		$table = self::get_table_name();
		return $wpdb->get_results( "SELECT * FROM $table ORDER BY created_at DESC" );
	}

	/**
	 * Update license properties.
	 */
	public static function update_license( $id, $data ) {
		global $wpdb;
		$table = self::get_table_name();
		return $wpdb->update(
			$table,
			$data,
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Delete a license record.
	 */
	public static function delete_license( $id ) {
		global $wpdb;
		$table = self::get_table_name();
		return $wpdb->delete( $table, array( 'id' => (int) $id ) );
	}

	/**
	 * Clean and normalize a domain string.
	 */
	private static function clean_domain( $domain ) {
		$domain = trim( strtolower( $domain ) );
		$domain = str_replace( array( 'http://', 'https://', 'www.' ), '', $domain );
		$parts  = explode( '/', $domain );
		return sanitize_text_field( $parts[0] );
	}

	/**
	 * Run checks on expiring licenses and dispatch notifications.
	 */
	public static function process_yearly_renewals() {
		global $wpdb;
		$table = self::get_table_name();

		// Fetch active licenses
		$licenses = $wpdb->get_results( "SELECT * FROM $table WHERE status = 'active'" );
		$today    = time();

		foreach ( $licenses as $license ) {
			$expire_time = strtotime( $license->expire_date );
			$diff_days   = (int) round( ( $expire_time - $today ) / DAY_IN_SECONDS );

			if ( $expire_time < $today ) {
				// Expired: suspend access
				$wpdb->update(
					$table,
					array( 'status' => 'expired' ),
					array( 'id' => $license->id ),
					array( '%s' ),
					array( '%d' )
				);

				// Send expired notification
				self::send_renewal_email( $license, 'expired' );
			} elseif ( $diff_days === 30 || $diff_days === 7 || $diff_days === 1 ) {
				// Renewal Warnings (30 days, 7 days, 1 day prior)
				self::send_renewal_email( $license, 'warning', $diff_days );
			}
		}
	}

	/**
	 * Send renewal warning/expired emails to key owners.
	 */
	private static function send_renewal_email( $license, $type, $days = 0 ) {
		$to      = $license->owner_email;
		$subject = '';
		$body    = '';

		if ( $type === 'expired' ) {
			$subject = '[PressPaywall] Your License Key Has Expired';
			$body    = sprintf(
				"<p>Hello,</p><p>Your PressPaywall license key (<code>%s</code>) for domain <strong>%s</strong> expired on %s.</p>" .
				"<p>All paywall protections on your website are currently disabled. Please click the button below to renew your plan for another year:</p>" .
				"<p><a href='%s' style='background:#2563eb;color:#fff;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;font-weight:bold;'>Renew License Now</a></p>" .
				"<p>Thank you,<br>PressPaywall SaaS Team</p>",
				esc_html( $license->license_key ),
				esc_html( $license->client_domain ),
				esc_html( $license->expire_date ),
				esc_url( home_url( '/renew-license?key=' . $license->license_key ) )
			);
		} else {
			$subject = sprintf( '[PressPaywall] Action Required: License Expires in %d Days', $days );
			$body    = sprintf(
				"<p>Hello,</p><p>This is a reminder that your PressPaywall license key (<code>%s</code>) for domain <strong>%s</strong> will expire in %d days on %s.</p>" .
				"<p>To keep paywalls and visitor limits running uninterrupted, renew your subscription below:</p>" .
				"<p><a href='%s' style='background:#2563eb;color:#fff;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;font-weight:bold;'>Renew Subscription</a></p>" .
				"<p>Thank you,<br>PressPaywall SaaS Team</p>",
				esc_html( $license->license_key ),
				esc_html( $license->client_domain ),
				$days,
				esc_html( $license->expire_date ),
				esc_url( home_url( '/renew-license?key=' . $license->license_key ) )
			);
		}

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		wp_mail( $to, $subject, $body, $headers );
	}

	/**
	 * Log a client support ticket in database.
	 */
	public static function create_ticket( $license_key, $client_domain, $subject, $description, $priority = 'medium' ) {
		global $wpdb;
		$table = self::get_tickets_table_name();

		$inserted = $wpdb->insert(
			$table,
			array(
				'license_key'   => sanitize_text_field( $license_key ),
				'client_domain' => sanitize_text_field( $client_domain ),
				'subject'       => sanitize_text_field( $subject ),
				'description'   => sanitize_textarea_field( $description ),
				'priority'      => sanitize_text_field( $priority ),
				'status'        => 'open',
				'created_at'    => current_time( 'mysql' ),
				'admin_reply'   => '',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return $inserted ? $wpdb->insert_id : false;
	}

	/**
	 * Fetch all support tickets in database.
	 */
	public static function get_all_tickets() {
		global $wpdb;
		$table = self::get_tickets_table_name();
		return $wpdb->get_results( "SELECT * FROM $table ORDER BY created_at DESC" );
	}

	/**
	 * Fetch support tickets filtered by license key.
	 */
	public static function get_tickets_by_key( $license_key ) {
		global $wpdb;
		$table = self::get_tickets_table_name();
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM $table WHERE license_key = %s ORDER BY created_at DESC", sanitize_text_field( $license_key ) )
		);
	}

	/**
	 * Fetch a single ticket record.
	 */
	public static function get_ticket( $id ) {
		global $wpdb;
		$table = self::get_tickets_table_name();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM $table WHERE id = %d LIMIT 1", (int) $id )
		);
	}

	/**
	 * Update super-admin reply content on a support ticket.
	 */
	public static function reply_to_ticket( $id, $reply_content ) {
		global $wpdb;
		$table = self::get_tickets_table_name();

		return $wpdb->update(
			$table,
			array(
				'admin_reply' => sanitize_textarea_field( $reply_content ),
				'status'      => 'replied',
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Close a support ticket.
	 */
	public static function close_ticket( $id ) {
		global $wpdb;
		$table = self::get_tickets_table_name();

		return $wpdb->update(
			$table,
			array( 'status' => 'closed' ),
			array( 'id' => (int) $id ),
			array( '%s' ),
			array( '%d' )
		);
	}
}
