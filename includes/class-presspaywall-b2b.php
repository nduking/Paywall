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
	 * Initialize hooks.
	 */
	public function init() {
		// Hook into user registration to auto-assign B2B roles by domain or invite
		add_action( 'user_register', array( $this, 'auto_assign_b2b_on_registration' ), 10, 1 );
	}

	/**
	 * Automatically assign a B2B group parent when a new user registers.
	 */
	public function auto_assign_b2b_on_registration( $user_id ) {
		$user  = get_userdata( $user_id );
		$email = $user->user_email;

		// 1. Check if invited by email
		$parent_id = $this->find_parent_by_invite( $email );

		// 2. If not invited, check if domain matches any corporate domain whitelist
		if ( ! $parent_id ) {
			$parent_id = $this->find_parent_by_domain( $email );
		}

		if ( $parent_id ) {
			// Check seat limit first!
			$seats_limit = (int) get_user_meta( $parent_id, '_aeropaywall_b2b_seats', true );
			if ( $seats_limit > 0 ) {
				$members = $this->get_team_members( $parent_id );
				$invites = get_user_meta( $parent_id, '_aeropaywall_b2b_invites', true );
				if ( ! is_array( $invites ) ) {
					$invites = array();
				}
				if ( ( count( $members ) + count( $invites ) ) >= $seats_limit ) {
					return; // B2B seat limit exceeded, do not assign
				}
			}

			// Add user as B2B team member
			update_user_meta( $user_id, '_aeropaywall_b2b_role', 'member' );
			update_user_meta( $user_id, '_aeropaywall_b2b_parent', $parent_id );

			// Remove email from pending invites if exists
			$this->remove_invite_record( $parent_id, $email );

			// Fire welcome team member notification email
			do_action( 'aeropaywall_b2b_member_added', $user_id, $parent_id );
		}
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

		// Simple list of free email providers to never match
		$ignored_domains = array( 'gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'aol.com', 'icloud.com', 'mail.com' );
		if ( in_array( $domain, $ignored_domains ) ) {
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
				if ( is_array( $domains ) && in_array( $domain, $domains ) ) {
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
			// Auto assign to B2B
			update_user_meta( $existing_user->ID, '_aeropaywall_b2b_role', 'member' );
			update_user_meta( $existing_user->ID, '_aeropaywall_b2b_parent', $admin_id );
			
			// Inherit expiration from parent
			$parent_expire = get_user_meta( $admin_id, '_aeropaywall_expire_date', true );
			if ( ! empty( $parent_expire ) ) {
				update_user_meta( $existing_user->ID, '_aeropaywall_expire_date', $parent_expire );
			}
			update_user_meta( $existing_user->ID, '_aeropaywall_subscription_status', 'active' );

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
		delete_user_meta( $member_id, '_aeropaywall_expire_date' );
		update_user_meta( $member_id, '_aeropaywall_subscription_status', 'inactive' );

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
