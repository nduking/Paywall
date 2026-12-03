<?php
/**
 * B2B Account Management.
 * Manages parent/child organization relationships, domain whitelists, invitations, and paywall bypasses.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_B2B {

	/**
	 * Free email providers: never usable as a corporate domain.
	 */
	const FREE_EMAIL_DOMAINS = array(
		'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'ymail.com', 'hotmail.com', 'outlook.com',
		'live.com', 'msn.com', 'aol.com', 'icloud.com', 'me.com', 'mail.com', 'gmx.com', 'proton.me',
		'protonmail.com', 'zoho.com', 'yandex.com',
	);

	/**
	 * Initialize hooks.
	 */
	public function init() {
		// Hook into user registration to auto-assign B2B roles by domain or invite
		add_action( 'user_register', array( $this, 'auto_assign_b2b_on_registration' ), 10, 1 );

		// Confirmation link for people joining a team through a whitelisted email domain
		add_action( 'init', array( $this, 'handle_domain_join_confirmation' ) );
	}

	/**
	 * Whether a user is a corporate admin with an unexpired, paid (or admin-granted) subscription.
	 */
	public static function is_active_b2b_admin( $user_id ) {
		if ( ! $user_id || 'admin' !== get_user_meta( $user_id, '_aeropaywall_b2b_role', true ) ) {
			return false;
		}
		$expire = (int) get_user_meta( $user_id, '_aeropaywall_expire_date', true );
		return $expire > time();
	}

	/**
	 * Single source of truth for paid access: an unexpired personal subscription,
	 * an active corporate admin, or a member of an active corporate account.
	 */
	public static function user_has_active_access( $user_id ) {
		if ( ! $user_id ) {
			return false;
		}

		$parent_id = (int) get_user_meta( $user_id, '_aeropaywall_b2b_parent', true );
		if ( $parent_id && self::is_active_b2b_admin( $parent_id ) ) {
			return true;
		}

		$expire = (int) get_user_meta( $user_id, '_aeropaywall_expire_date', true );
		return $expire > time();
	}

	/**
	 * Automatically assign a B2B group parent when a new user registers.
	 */
	public function auto_assign_b2b_on_registration( $user_id ) {
		$user  = get_userdata( $user_id );
		$email = $user->user_email;

		// 1. Invited by email: the company admin chose this exact address, so enrol straight away.
		$parent_id = $this->find_parent_by_invite( $email );
		if ( $parent_id ) {
			if ( self::is_active_b2b_admin( $parent_id ) && $this->has_free_seat( $parent_id, $email ) ) {
				$this->add_member( $user_id, $parent_id );
			}
			return;
		}

		// 2. Domain whitelist: anyone can type any address at signup, so they must prove they
		//    own it by clicking a link sent to it before they take a seat.
		$parent_id = $this->find_parent_by_domain( $email );
		if ( $parent_id && self::is_active_b2b_admin( $parent_id ) && $this->has_free_seat( $parent_id ) ) {
			$this->send_domain_join_confirmation( $user_id, $parent_id );
		}
	}

	/**
	 * Whether a corporate account has a free seat. Pending invites hold seats; pass the
	 * invited email to exclude its own reserved seat when that person is joining.
	 */
	public function has_free_seat( $parent_id, $joining_email = '' ) {
		$seats_limit = (int) get_user_meta( $parent_id, '_aeropaywall_b2b_seats', true );
		if ( $seats_limit <= 0 ) {
			return true; // No limit set (site-admin created account).
		}

		$invites = get_user_meta( $parent_id, '_aeropaywall_b2b_invites', true );
		$invites = is_array( $invites ) ? $invites : array();
		if ( $joining_email !== '' ) {
			$invites = array_diff( $invites, array( strtolower( trim( $joining_email ) ) ) );
		}

		return ( count( $this->get_team_members( $parent_id ) ) + count( $invites ) ) < $seats_limit;
	}

	/**
	 * Attach a user to a corporate team.
	 */
	private function add_member( $user_id, $parent_id ) {
		update_user_meta( $user_id, '_aeropaywall_b2b_role', 'member' );
		update_user_meta( $user_id, '_aeropaywall_b2b_parent', $parent_id );

		$this->remove_invite_record( $parent_id, get_userdata( $user_id )->user_email );

		// Fire welcome team member notification email
		do_action( 'aeropaywall_b2b_member_added', $user_id, $parent_id );
	}

	/**
	 * Email a domain-matched new user a link that proves they own the address.
	 */
	private function send_domain_join_confirmation( $user_id, $parent_id ) {
		$token = wp_generate_password( 32, false );
		update_user_meta( $user_id, '_aeropaywall_b2b_join_request', array(
			'parent'  => (int) $parent_id,
			'hash'    => self::hash_join_token( $token ),
			'expires' => time() + 7 * DAY_IN_SECONDS,
		) );

		$url     = add_query_arg( array( 'ap_b2b_join' => $user_id, 'ap_token' => $token ), home_url( '/' ) );
		$company = get_user_meta( $parent_id, '_aeropaywall_company', true );
		$company = $company ? $company : __( 'your organisation', 'presspaywall' );

		$body  = '<p>' . sprintf( esc_html__( '%s has a corporate subscription that includes your email domain.', 'presspaywall' ), esc_html( $company ) ) . '</p>';
		$body .= '<p>' . esc_html__( 'Confirm this is your email address to join the team and get full access:', 'presspaywall' ) . '</p>';
		$body .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Confirm and join the team', 'presspaywall' ) . '</a></p>';
		$body .= '<p style="color:#64748b;font-size:13px;">' . esc_html__( 'This link expires in 7 days. If you did not sign up, you can ignore this email.', 'presspaywall' ) . '</p>';

		$emails = new PressPaywall_Emails();
		$emails->send_html_email( get_userdata( $user_id )->user_email, __( 'Confirm your email to join your team', 'presspaywall' ), __( 'Join your corporate team', 'presspaywall' ), $body );
	}

	private static function hash_join_token( $token ) {
		return hash_hmac( 'sha256', (string) $token, wp_salt( 'auth' ) );
	}

	/**
	 * Handle the confirmation link from send_domain_join_confirmation().
	 */
	public function handle_domain_join_confirmation() {
		if ( empty( $_GET['ap_b2b_join'] ) || empty( $_GET['ap_token'] ) ) {
			return;
		}

		$user_id = absint( $_GET['ap_b2b_join'] );
		$token   = sanitize_text_field( wp_unslash( $_GET['ap_token'] ) );
		$request = get_user_meta( $user_id, '_aeropaywall_b2b_join_request', true );
		$user    = get_userdata( $user_id );

		$valid = $user && is_array( $request ) && ! empty( $request['hash'] )
			&& hash_equals( $request['hash'], self::hash_join_token( $token ) )
			&& (int) $request['expires'] > time();

		$redirect = $this->profile_url();

		if ( ! $valid ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'This confirmation link is invalid or has expired.' ), $redirect ) );
			exit;
		}

		delete_user_meta( $user_id, '_aeropaywall_b2b_join_request' );
		delete_user_meta( $user_id, PressPaywall_Paywall::UNCONFIRMED_META ); // The link proves they own the inbox.
		$parent_id = (int) $request['parent'];

		// The whitelist, the subscription and the seats may all have changed since the email was sent.
		$domains = get_user_meta( $parent_id, '_aeropaywall_b2b_domains', true );
		$still_eligible = self::is_active_b2b_admin( $parent_id )
			&& is_array( $domains ) && in_array( self::email_domain( $user->user_email ), $domains, true )
			&& $this->has_free_seat( $parent_id );

		if ( ! $still_eligible ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'This team is no longer accepting members from your domain, or has no free seats. Please contact your account administrator.' ), $redirect ) );
			exit;
		}

		$this->add_member( $user_id, $parent_id );
		wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Your email is confirmed and you have joined your corporate team.' ), $redirect ) );
		exit;
	}

	private function profile_url() {
		global $wpdb;
		$page_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT ID FROM $wpdb->posts WHERE (post_content LIKE %s OR post_content LIKE %s) AND post_status = 'publish' AND post_type = 'page' LIMIT 1",
			'%[aeropaywall_profile%',
			'%[presspaywall_profile%'
		) );
		return $page_id ? get_permalink( $page_id ) : home_url( '/' );
	}

	/**
	 * Lower-cased domain part of an email address ('' if none).
	 */
	public static function email_domain( $email ) {
		$parts = explode( '@', strtolower( trim( (string) $email ) ) );
		return count( $parts ) === 2 ? $parts[1] : '';
	}

	/**
	 * The only domain a company admin may whitelist themselves: the domain of their own login
	 * email, unless it is a free email provider. Returns '' if there is none. Other domains
	 * can still be added by a site administrator in WP Admin.
	 */
	public static function self_service_domain( $user_id ) {
		$user   = get_userdata( $user_id );
		$domain = $user ? self::email_domain( $user->user_email ) : '';
		return ( $domain !== '' && ! in_array( $domain, self::FREE_EMAIL_DOMAINS, true ) ) ? $domain : '';
	}

	/**
	 * Query B2B admins to check if this email matches any pending invitations.
	 */
	public function find_parent_by_invite( $email ) {
		global $wpdb;
		$email = strtolower( trim( $email ) );

		// Query user meta to find any B2B admins with this email in their invites
		$query = $wpdb->prepare(
			"SELECT user_id FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value LIKE %s",
			'_aeropaywall_b2b_invites',
			'%' . $wpdb->esc_like( $email ) . '%'
		);

		$results = $wpdb->get_col( $query );

		if ( ! empty( $results ) ) {
			foreach ( $results as $admin_id ) {
				$invites = get_user_meta( $admin_id, '_aeropaywall_b2b_invites', true );
				if ( is_array( $invites ) && in_array( $email, $invites ) ) {
					return (int) $admin_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Query B2B admins to check if email domain matches their whitelist.
	 */
	public function find_parent_by_domain( $email ) {
		global $wpdb;
		$parts  = explode( '@', $email );
		$domain = isset( $parts[1] ) ? strtolower( trim( $parts[1] ) ) : '';

		if ( empty( $domain ) ) {
			return 0;
		}

		// Free email providers never match a corporate whitelist
		if ( in_array( $domain, self::FREE_EMAIL_DOMAINS, true ) ) {
			return 0;
		}

		$query = $wpdb->prepare(
			"SELECT user_id FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value LIKE %s",
			'_aeropaywall_b2b_domains',
			'%' . $wpdb->esc_like( $domain ) . '%'
		);

		$results = $wpdb->get_col( $query );

		if ( ! empty( $results ) ) {
			foreach ( $results as $admin_id ) {
				$domains = get_user_meta( $admin_id, '_aeropaywall_b2b_domains', true );
				// Only active, paid corporate accounts may auto-enrol members by domain.
				if ( is_array( $domains ) && in_array( $domain, $domains, true ) && self::is_active_b2b_admin( (int) $admin_id ) ) {
					return (int) $admin_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Setup a new B2B Admin Account.
	 */
	public function setup_b2b_admin( $user_id, $domains = array() ) {
		update_user_meta( $user_id, '_aeropaywall_b2b_role', 'admin' );
		update_user_meta( $user_id, '_aeropaywall_b2b_domains', $domains );
		update_user_meta( $user_id, '_aeropaywall_b2b_invites', array() );

		// Set default 1 year corporate expiration
		$settings = get_option( 'aeropaywall_settings', array() );
		$duration = isset( $settings['b2b_subscription_duration'] ) ? (int) $settings['b2b_subscription_duration'] : 365;
		update_user_meta( $user_id, '_aeropaywall_expire_date', time() + ( $duration * DAY_IN_SECONDS ) );
	}

	/**
	 * Get B2B admin's active team members.
	 */
	public function get_team_members( $admin_id ) {
		$users = get_users( array(
			'meta_key'   => '_aeropaywall_b2b_parent',
			'meta_value' => $admin_id,
		) );
		return $users;
	}

	/**
	 * Invite a team member by email.
	 */
	public function invite_member( $admin_id, $email ) {
		$email = strtolower( trim( $email ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', 'Please provide a valid email address.' );
		}

		// Enforce seat limits
		$seats_limit = (int) get_user_meta( $admin_id, '_aeropaywall_b2b_seats', true );
		if ( $seats_limit > 0 ) {
			$members = $this->get_team_members( $admin_id );
			$invites = get_user_meta( $admin_id, '_aeropaywall_b2b_invites', true );
			if ( ! is_array( $invites ) ) {
				$invites = array();
			}
			if ( ( count( $members ) + count( $invites ) ) >= $seats_limit ) {
				return new WP_Error( 'seat_limit_exceeded', 'Your corporate seat limit of ' . $seats_limit . ' has been reached. Please upgrade your plan to add more members.' );
			}
		}

		// Check if already registered
		$existing_user = get_user_by( 'email', $email );
		if ( $existing_user ) {
			// Never pull in another company's admin or another team's member.
			$existing_parent = (int) get_user_meta( $existing_user->ID, '_aeropaywall_b2b_parent', true );
			if ( (int) $existing_user->ID === (int) $admin_id
				|| get_user_meta( $existing_user->ID, '_aeropaywall_b2b_role', true ) === 'admin'
				|| ( $existing_parent && $existing_parent !== (int) $admin_id ) ) {
				return new WP_Error( 'already_in_team', 'This person already belongs to another corporate account.' );
			}

			// Auto assign to B2B. Access comes from the company's subscription
			// (PressPaywall_B2B::user_has_active_access), so the member's own expiry is left alone.
			update_user_meta( $existing_user->ID, '_aeropaywall_b2b_role', 'member' );
			update_user_meta( $existing_user->ID, '_aeropaywall_b2b_parent', $admin_id );

			// Fire invite email
			do_action( 'aeropaywall_b2b_member_added', $existing_user->ID, $admin_id );
			return true;
		}

		$invites = get_user_meta( $admin_id, '_aeropaywall_b2b_invites', true );
		if ( ! is_array( $invites ) ) {
			$invites = array();
		}

		if ( ! in_array( $email, $invites ) ) {
			$invites[] = $email;
			update_user_meta( $admin_id, '_aeropaywall_b2b_invites', $invites );

			// Trigger invite notification (Sends out registration link to employee)
			do_action( 'aeropaywall_b2b_invite_sent', $email, $admin_id );
		}

		return true;
	}

	public function remove_member( $admin_id, $member_id ) {
		$parent = get_user_meta( $member_id, '_aeropaywall_b2b_parent', true );
		if ( (int) $parent !== (int) $admin_id ) {
			return false;
		}

		// Detach the user from the B2B team rather than permanently deleting the WordPress account
		delete_user_meta( $member_id, '_aeropaywall_b2b_parent' );
		delete_user_meta( $member_id, '_aeropaywall_b2b_role' );

		// Older versions copied the company's expiry onto members. Clear that copy so a removed
		// member doesn't keep access, but keep any subscription the member paid for themselves.
		$member_expire = (int) get_user_meta( $member_id, '_aeropaywall_expire_date', true );
		$parent_expire = (int) get_user_meta( $admin_id, '_aeropaywall_expire_date', true );
		if ( $member_expire && $member_expire === $parent_expire ) {
			delete_user_meta( $member_id, '_aeropaywall_expire_date' );
		}
		if ( ! PressPaywall_B2B::user_has_active_access( $member_id ) ) {
			update_user_meta( $member_id, '_aeropaywall_subscription_status', 'inactive' );
		}

		return true;
	}

	/**
	 * Remove an invite email.
	 */
	public function remove_invite_record( $admin_id, $email ) {
		$email   = strtolower( trim( $email ) );
		$invites = get_user_meta( $admin_id, '_aeropaywall_b2b_invites', true );
		if ( is_array( $invites ) ) {
			$key = array_search( $email, $invites );
			if ( $key !== false ) {
				unset( $invites[ $key ] );
				update_user_meta( $admin_id, '_aeropaywall_b2b_invites', array_values( $invites ) );
			}
		}
	}
}

// Backward compatibility class alias
if ( ! class_exists( 'AeroPaywall_B2B' ) ) {
	class_alias( 'PressPaywall_B2B', 'AeroPaywall_B2B' );
}
