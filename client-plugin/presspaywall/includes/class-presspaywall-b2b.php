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
	 * Seat allowance assumed for B2B admins created before seats were recorded (matches the admin panel default).
	 */
	const DEFAULT_SEATS = 10;

	/**
	 * How long a domain-join confirmation link stays valid.
	 */
	const JOIN_LINK_TTL = 2 * DAY_IN_SECONDS;

	/**
	 * Initialize hooks.
	 */
	public function init() {
		// Hook into user registration to auto-assign B2B roles by domain or invite
		add_action( 'user_register', array( $this, 'auto_assign_b2b_on_registration' ), 10, 1 );

		// Confirm domain-based team joins from the emailed link
		add_action( 'init', array( $this, 'maybe_confirm_domain_join' ) );
	}

	/**
	 * Public/free email providers that can never be claimed as a corporate domain.
	 */
	public static function get_free_email_domains() {
		return apply_filters( 'presspaywall_free_email_domains', array(
			'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'ymail.com', 'hotmail.com', 'hotmail.co.uk',
			'outlook.com', 'live.com', 'msn.com', 'aol.com', 'icloud.com', 'me.com', 'mac.com', 'mail.com',
			'gmx.com', 'gmx.net', 'proton.me', 'protonmail.com', 'zoho.com', 'yandex.com', 'yandex.ru',
			'mail.ru', 'qq.com', '163.com', 'fastmail.com', 'tutanota.com', 'hey.com',
		) );
	}

	/**
	 * Whether a B2B admin may whitelist a domain themselves.
	 *
	 * Self-service whitelisting is limited to the admin's own verified mailbox domain (or a subdomain of it),
	 * so an admin can't claim someone else's organisation. Site administrators can add any domain from wp-admin.
	 */
	public static function is_domain_allowed_for_admin( $admin_id, $domain ) {
		$domain = strtolower( trim( (string) $domain ) );
		if ( ! preg_match( '/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain ) ) {
			return false;
		}
		if ( in_array( $domain, self::get_free_email_domains(), true ) ) {
			return false;
		}

		$admin = get_userdata( $admin_id );
		if ( ! $admin ) {
			return false;
		}
		$parts        = explode( '@', strtolower( $admin->user_email ) );
		$admin_domain = isset( $parts[1] ) ? $parts[1] : '';
		if ( '' === $admin_domain || in_array( $admin_domain, self::get_free_email_domains(), true ) ) {
			return false;
		}

		return $domain === $admin_domain || substr( $domain, -strlen( '.' . $admin_domain ) ) === '.' . $admin_domain;
	}

	/**
	 * Keep only the domains this admin may whitelist themselves.
	 */
	public static function filter_allowed_domains( $admin_id, $domains ) {
		$allowed = array();
		foreach ( (array) $domains as $domain ) {
			$domain = strtolower( trim( $domain ) );
			if ( self::is_domain_allowed_for_admin( $admin_id, $domain ) ) {
				$allowed[] = $domain;
			}
		}
		return array_values( array_unique( $allowed ) );
	}

	/**
	 * Paid seat allowance for a B2B admin.
	 */
	public static function get_seat_limit( $admin_id ) {
		$seats = (int) get_user_meta( $admin_id, '_presspaywall_b2b_seats', true );
		return $seats > 0 ? $seats : (int) apply_filters( 'presspaywall_default_b2b_seats', self::DEFAULT_SEATS, $admin_id );
	}

	/**
	 * Whether the admin has a free seat (members + pending invites count against the limit).
	 */
	public function has_free_seat( $admin_id ) {
		$invites = get_user_meta( $admin_id, '_presspaywall_b2b_invites', true );
		$invites = is_array( $invites ) ? $invites : array();
		return ( count( $this->get_team_members( $admin_id ) ) + count( $invites ) ) < self::get_seat_limit( $admin_id );
	}

	/**
	 * Attach a user to a B2B team. Access flows from the parent's subscription (see
	 * PressPaywall_Paywall::user_has_active_access), so the member's own subscription data is left untouched.
	 */
	private function attach_member( $user_id, $parent_id ) {
		update_user_meta( $user_id, '_presspaywall_b2b_role', 'member' );
		update_user_meta( $user_id, '_presspaywall_b2b_parent', $parent_id );
		do_action( 'presspaywall_b2b_member_added', $user_id, $parent_id );
	}

	/**
	 * Automatically assign a B2B group parent when a new user registers.
	 */
	public function auto_assign_b2b_on_registration( $user_id ) {
		$user  = get_userdata( $user_id );
		$email = $user->user_email;

		// 1. Explicit invitation by email: join immediately (the invite went to this address).
		$parent_id = $this->find_parent_by_invite( $email );
		if ( $parent_id ) {
			// The invite already holds a seat, so swap it for the membership.
			$this->remove_invite_record( $parent_id, $email );
			$this->attach_member( $user_id, $parent_id );
			return;
		}

		// 2. Domain whitelist: anyone can type any address at signup, so require proof of mailbox ownership first.
		$parent_id = $this->find_parent_by_domain( $email );
		if ( $parent_id && $this->has_free_seat( $parent_id ) ) {
			$this->send_domain_join_confirmation( $user_id, $parent_id );
		}
	}

	/**
	 * Email a one-time link that proves the registrant controls the whitelisted mailbox.
	 */
	private function send_domain_join_confirmation( $user_id, $parent_id ) {
		$user  = get_userdata( $user_id );
		$token = wp_generate_password( 40, false );

		update_user_meta( $user_id, '_presspaywall_b2b_join_request', array(
			'parent'  => (int) $parent_id,
			'hash'    => wp_hash( $token ),
			'expires' => time() + self::JOIN_LINK_TTL,
		) );

		$url     = add_query_arg( array( 'ap_b2b_join' => $token, 'ap_uid' => (int) $user_id ), home_url( '/' ) );
		$company = get_user_meta( $parent_id, '_presspaywall_company', true );
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$subject = sprintf( '[%s] Confirm your email to join %s', $site, $company ? $company : 'your team' );
		$body    = "Your email address qualifies for corporate access" . ( $company ? " through {$company}" : '' ) . ".\n\n"
			. "Confirm it's you to activate team access:\n{$url}\n\n"
			. "This link expires in 48 hours. If you didn't sign up, ignore this email.";

		wp_mail( $user->user_email, $subject, $body );
	}

	/**
	 * Handle the confirmation link from send_domain_join_confirmation().
	 */
	public function maybe_confirm_domain_join() {
		if ( empty( $_GET['ap_b2b_join'] ) || empty( $_GET['ap_uid'] ) ) {
			return;
		}

		$user_id = (int) $_GET['ap_uid'];
		$token   = sanitize_text_field( wp_unslash( $_GET['ap_b2b_join'] ) );
		$request = get_user_meta( $user_id, '_presspaywall_b2b_join_request', true );

		$fail = home_url( '/' );
		if ( ! is_array( $request ) || empty( $request['hash'] ) || ! hash_equals( $request['hash'], wp_hash( $token ) ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'This confirmation link is invalid.' ), $fail ) );
			exit;
		}

		delete_user_meta( $user_id, '_presspaywall_b2b_join_request' );
		delete_user_meta( $user_id, '_presspaywall_email_unconfirmed' ); // The link proves the mailbox, so the email is confirmed.

		if ( (int) $request['expires'] < time() ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'This confirmation link has expired. Ask your company admin to invite you.' ), $fail ) );
			exit;
		}

		$parent_id = (int) $request['parent'];
		$user      = get_userdata( $user_id );

		// Re-check everything: the whitelist or seats may have changed since the email was sent.
		if ( ! $user || $this->find_parent_by_domain( $user->user_email ) !== $parent_id || ! $this->has_free_seat( $parent_id )
			|| get_user_meta( $user_id, '_presspaywall_b2b_parent', true ) || 'admin' === get_user_meta( $user_id, '_presspaywall_b2b_role', true ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'We could not add you to this team. Ask your company admin to invite you.' ), $fail ) );
			exit;
		}

		$this->attach_member( $user_id, $parent_id );
		wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Your email is confirmed and team access is active.' ), $fail ) );
		exit;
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
			'_presspaywall_b2b_invites',
			'%' . $wpdb->esc_like( $email ) . '%'
		);

		$results = $wpdb->get_col( $query );

		if ( ! empty( $results ) ) {
			foreach ( $results as $admin_id ) {
				$invites = get_user_meta( $admin_id, '_presspaywall_b2b_invites', true );
				if ( is_array( $invites ) && in_array( $email, $invites, true ) ) {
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

		if ( empty( $domain ) || in_array( $domain, self::get_free_email_domains(), true ) ) {
			return 0;
		}

		$query = $wpdb->prepare(
			"SELECT user_id FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value LIKE %s",
			'_presspaywall_b2b_domains',
			'%' . $wpdb->esc_like( $domain ) . '%'
		);

		$results = $wpdb->get_col( $query );

		if ( ! empty( $results ) ) {
			foreach ( $results as $admin_id ) {
				if ( 'admin' !== get_user_meta( $admin_id, '_presspaywall_b2b_role', true ) ) {
					continue;
				}
				$domains = get_user_meta( $admin_id, '_presspaywall_b2b_domains', true );
				if ( is_array( $domains ) && in_array( $domain, $domains, true ) ) {
					return (int) $admin_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Setup a new B2B Admin Account. Used by site administrators in wp-admin (trusted, no payment check).
	 */
	public function setup_b2b_admin( $user_id, $domains = array() ) {
		update_user_meta( $user_id, '_presspaywall_b2b_role', 'admin' );
		update_user_meta( $user_id, '_presspaywall_plan_tier', 'b2b' );
		update_user_meta( $user_id, '_presspaywall_b2b_domains', $domains );
		update_user_meta( $user_id, '_presspaywall_b2b_invites', array() );

		// Set default 1 year corporate expiration
		$settings = get_option( 'presspaywall_settings', array() );
		$duration = isset( $settings['b2b_subscription_duration'] ) ? (int) $settings['b2b_subscription_duration'] : 365;
		update_user_meta( $user_id, '_presspaywall_expire_date', time() + ( $duration * DAY_IN_SECONDS ) );
	}

	/**
	 * Get B2B admin's active team members.
	 */
	public function get_team_members( $admin_id ) {
		$users = get_users( array(
			'meta_key'   => '_presspaywall_b2b_parent',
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
		if ( ! $this->has_free_seat( $admin_id ) ) {
			return new WP_Error( 'seat_limit_exceeded', 'Your corporate seat limit of ' . self::get_seat_limit( $admin_id ) . ' has been reached. Please upgrade your plan to add more members.' );
		}

		// Check if already registered
		$existing_user = get_user_by( 'email', $email );
		if ( $existing_user ) {
			if ( (int) $existing_user->ID === (int) $admin_id ) {
				return new WP_Error( 'self_invite', 'You are already the administrator of this team.' );
			}

			$current_parent = (int) get_user_meta( $existing_user->ID, '_presspaywall_b2b_parent', true );
			$current_role   = get_user_meta( $existing_user->ID, '_presspaywall_b2b_role', true );
			if ( $current_parent === (int) $admin_id ) {
				return true; // Already on this team
			}
			if ( $current_parent || 'admin' === $current_role ) {
				return new WP_Error( 'already_on_team', 'This person already belongs to another corporate account.' );
			}

			// Attach without touching their own subscription: access comes from the team while it's active,
			// and their personal plan (if any) is unaffected when they leave.
			$this->attach_member( $existing_user->ID, $admin_id );
			return true;
		}

		$invites = get_user_meta( $admin_id, '_presspaywall_b2b_invites', true );
		if ( ! is_array( $invites ) ) {
			$invites = array();
		}

		if ( ! in_array( $email, $invites, true ) ) {
			$invites[] = $email;
			update_user_meta( $admin_id, '_presspaywall_b2b_invites', $invites );

			// Trigger invite notification (Sends out registration link to employee)
			do_action( 'presspaywall_b2b_invite_sent', $email, $admin_id );
		}

		return true;
	}

	public function remove_member( $admin_id, $member_id ) {
		$parent = get_user_meta( $member_id, '_presspaywall_b2b_parent', true );
		if ( (int) $parent !== (int) $admin_id ) {
			return false;
		}

		// Detach the user from the B2B team rather than permanently deleting the WordPress account
		delete_user_meta( $member_id, '_presspaywall_b2b_parent' );
		delete_user_meta( $member_id, '_presspaywall_b2b_role' );

		// Older versions copied the parent's expiry onto members. Remove only that inherited copy;
		// a member's own paid subscription must survive leaving the team.
		$member_expire = (int) get_user_meta( $member_id, '_presspaywall_expire_date', true );
		$parent_expire = (int) get_user_meta( $admin_id, '_presspaywall_expire_date', true );
		$own_gateway   = get_user_meta( $member_id, '_presspaywall_subscription_gateway', true );
		if ( $member_expire && $member_expire === $parent_expire && empty( $own_gateway ) ) {
			delete_user_meta( $member_id, '_presspaywall_expire_date' );
			$member_expire = 0;
		}

		if ( $member_expire <= time() ) {
			update_user_meta( $member_id, '_presspaywall_subscription_status', 'inactive' );
		}

		return true;
	}

	/**
	 * Remove an invite email.
	 */
	public function remove_invite_record( $admin_id, $email ) {
		$email   = strtolower( trim( $email ) );
		$invites = get_user_meta( $admin_id, '_presspaywall_b2b_invites', true );
		if ( is_array( $invites ) ) {
			$key = array_search( $email, $invites, true );
			if ( $key !== false ) {
				unset( $invites[ $key ] );
				update_user_meta( $admin_id, '_presspaywall_b2b_invites', array_values( $invites ) );
			}
		}
	}
}
