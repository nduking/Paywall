<?php
/**
 * Email Notifications and CRON Scheduler.
 * Renders high-end HTML transactional emails, verifies preferences, and handles subscription reminder cron events.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_Emails {

	/**
	 * Initialize hooks.
	 */
	public function init() {
		// Cron worker hooks (new and legacy)
		add_action( 'presspaywall_daily_cron', array( $this, 'check_and_send_expirations' ) );
		add_action( 'aeropaywall_daily_cron', array( $this, 'check_and_send_expirations' ) );

		// Register hooks for triggers
		add_action( 'user_register', array( $this, 'trigger_welcome_email' ), 20, 1 );
		add_action( 'presspaywall_b2b_member_added', array( $this, 'trigger_b2b_member_welcome' ), 10, 2 );
		add_action( 'aeropaywall_b2b_member_added', array( $this, 'trigger_b2b_member_welcome' ), 10, 2 );
		add_action( 'presspaywall_b2b_invite_sent', array( $this, 'trigger_b2b_invite_email' ), 10, 2 );
		add_action( 'aeropaywall_b2b_invite_sent', array( $this, 'trigger_b2b_invite_email' ), 10, 2 );
		add_action( 'presspaywall_subscription_activated', array( $this, 'trigger_subscription_invoice' ), 10, 4 );
		add_action( 'aeropaywall_subscription_activated', array( $this, 'trigger_subscription_invoice' ), 10, 4 );

		// Custom Password Reset Email Filter
		add_filter( 'retrieve_password_notification_email', array( $this, 'filter_password_reset_email' ), 10, 4 );
	}

	/**
	 * Send welcome emails to newly registered standard readers.
	 */
	public function trigger_welcome_email( $user_id ) {
		// Prevent trigger if they are already B2B auto-assigned (they get the team welcome instead)
		$parent = get_user_meta( $user_id, '_aeropaywall_b2b_parent', true );
		if ( ! empty( $parent ) ) {
			return;
		}

		$user     = get_userdata( $user_id );
		$settings = get_option( 'aeropaywall_settings', array() );
		$limit    = isset( $settings['free_limit'] ) ? (int) $settings['free_limit'] : 3;
		$period   = isset( $settings['reset_period'] ) ? $settings['reset_period'] : 'monthly';

		$subject = isset( $settings['email_welcome_subject'] ) && ! empty( $settings['email_welcome_subject'] ) 
			? $settings['email_welcome_subject'] 
			: 'Welcome to PressPaywall!';
		$title   = isset( $settings['email_welcome_title'] ) && ! empty( $settings['email_welcome_title'] ) 
			? $settings['email_welcome_title'] 
			: 'Welcome to Your Free Reader Account';

		$vars = array(
			'username'     => esc_html( $user->display_name ),
			'email'        => esc_html( $user->user_email ),
			'free_limit'   => $limit,
			'reset_period' => $period,
			'site_title'   => esc_html( get_bloginfo( 'name' ) ),
			'site_url'     => esc_url( home_url() )
		);

		$subject = $this->replace_placeholders( $subject, $vars );
		$title   = $this->replace_placeholders( $title, $vars );

		if ( isset( $settings['email_welcome_body'] ) && ! empty( trim( $settings['email_welcome_body'] ) ) ) {
			$body = $this->replace_placeholders( $settings['email_welcome_body'], $vars );
		} else {
			$body  = '<p>Hello ' . esc_html( $user->display_name ) . ',</p>';
			$body .= '<p>Thank you for creating your account! We are excited to have you as part of our reading community.</p>';
			$body .= '<p>With your free account, you receive <strong>' . $limit . ' free articles</strong> every <strong>' . $period . '</strong>.</p>';
			$body .= '<p>You can track your views and manage your password or communication preferences anytime by logging in and visiting your reader profile.</p>';
			$body .= '<p style="text-align: center; margin: 30px 0;"><a href="' . esc_url( home_url() ) . '" class="email-btn">Start Reading Now</a></p>';
		}

		$this->send_html_email( $user->user_email, $subject, $title, $body, 'welcome', $user_id );
	}

	/**
	 * Send welcome email to a new corporate/B2B team member.
	 */
	public function trigger_b2b_member_welcome( $user_id, $parent_id ) {
		$user   = get_userdata( $user_id );
		$parent = get_userdata( $parent_id );

		$subject = 'Welcome to your ' . esc_html( $parent->display_name ) . ' Corporate Account!';
		$title   = 'You\'re Added to the Corporate Team';

		$body  = '<p>Hello ' . esc_html( $user->display_name ) . ',</p>';
		$body .= '<p>Your account has been successfully linked to the <strong>' . esc_html( $parent->display_name ) . '</strong> group subscription.</p>';
		$body .= '<p>You now enjoy <strong>unlimited access</strong> to all premium content. You will not see metered paywalls as long as you are logged into this account.</p>';
		$body .= '<p style="text-align: center; margin: 30px 0;"><a href="' . esc_url( home_url() ) . '" class="email-btn">Explore Premium Stories</a></p>';

		$this->send_html_email( $user->user_email, $subject, $title, $body, 'welcome', $user_id );
	}

	/**
	 * Send registration invitation email to pending B2B employees.
	 */
	public function trigger_b2b_invite_email( $email, $admin_id ) {
		$admin = get_userdata( $admin_id );

		$signup_page_id = $this->find_page_with_shortcode( 'aeropaywall_signup' );
		if ( $signup_page_id ) {
			$signup_url = get_permalink( $signup_page_id );
		} else {
			$signup_url = add_query_arg( 'action', 'register', wp_login_url() );
		}

		// Append email to pre-fill the form
		$signup_url = add_query_arg( 'invite_email', rawurlencode( $email ), $signup_url );

		$subject = 'Invitation to join ' . esc_html( $admin->display_name ) . ' team on ' . get_bloginfo( 'name' );
		$title   = 'You\'re Invited!';

		$body  = '<p>Hello,</p>';
		$body .= '<p>The administrator of <strong>' . esc_html( $admin->display_name ) . '</strong> has invited you to join their group subscription on <strong>' . esc_html( get_bloginfo( 'name' ) ) . '</strong>.</p>';
		$body .= '<p>By registering through this invitation, you will automatically receive full premium access to our platform at no cost to you.</p>';
		$body .= '<p style="text-align: center; margin: 30px 0;"><a href="' . esc_url( $signup_url ) . '" class="email-btn">Accept Invitation & Register</a></p>';
		$body .= '<p style="font-size: 12px; color: #888888;">If you did not expect this invitation, please ignore this email.</p>';

		$this->send_html_email( $email, $subject, $title, $body, 'b2b_invites' );
	}

	/**
	 * Send reminder emails when a subscription is expiring (daily Cron hook).
	 */
	public function check_and_send_expirations() {
		global $wpdb;

		// Query users whose expiration date is set
		$query = "SELECT user_id, meta_value FROM $wpdb->usermeta WHERE meta_key = '_aeropaywall_expire_date'";
		$results = $wpdb->get_results( $query );

		if ( empty( $results ) ) {
			return;
		}

		$now = time();

		foreach ( $results as $row ) {
			$user_id     = (int) $row->user_id;
			$expire_date = (int) $row->meta_value;

			// If no expire set, skip
			if ( ! $expire_date ) {
				continue;
			}

			$user = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}

			// If expired:
			if ( $expire_date <= $now ) {
				$sent_expired = get_user_meta( $user_id, '_aeropaywall_sent_expired_email', true );
				if ( ! $sent_expired ) {
					$this->send_expired_email( $user );
					update_user_meta( $user_id, '_aeropaywall_sent_expired_email', 1 );
				}
				continue;
			}

			$time_left = $expire_date - $now;

			// Check 30 Days (1 Month) Reminder
			if ( $time_left <= 30 * DAY_IN_SECONDS && $time_left > 29 * DAY_IN_SECONDS ) {
				$sent = get_user_meta( $user_id, '_aeropaywall_sent_30d_reminder', true );
				if ( ! $sent ) {
					$this->send_expiration_email( $user, 30 );
					update_user_meta( $user_id, '_aeropaywall_sent_30d_reminder', 1 );
				}
			}

			// Check 14 Days (2 Weeks) Reminder
			if ( $time_left <= 14 * DAY_IN_SECONDS && $time_left > 13 * DAY_IN_SECONDS ) {
				$sent = get_user_meta( $user_id, '_aeropaywall_sent_14d_reminder', true );
				if ( ! $sent ) {
					$this->send_expiration_email( $user, 14 );
					update_user_meta( $user_id, '_aeropaywall_sent_14d_reminder', 1 );
				}
			}

			// Check 7 Days (1 Week) Reminder
			if ( $time_left <= 7 * DAY_IN_SECONDS && $time_left > 6 * DAY_IN_SECONDS ) {
				$sent = get_user_meta( $user_id, '_aeropaywall_sent_7d_reminder', true );
				if ( ! $sent ) {
					$this->send_expiration_email( $user, 7 );
					update_user_meta( $user_id, '_aeropaywall_sent_7d_reminder', 1 );
				}
			}

			// Check 3 Days Reminder
			if ( $time_left <= 3 * DAY_IN_SECONDS && $time_left > 2 * DAY_IN_SECONDS ) {
				$sent = get_user_meta( $user_id, '_aeropaywall_sent_3d_reminder', true );
				if ( ! $sent ) {
					$this->send_expiration_email( $user, 3 );
					update_user_meta( $user_id, '_aeropaywall_sent_3d_reminder', 1 );
				}
			}

			// Check 1 Day Reminder
			if ( $time_left <= DAY_IN_SECONDS && $time_left > 0 ) {
				$sent = get_user_meta( $user_id, '_aeropaywall_sent_1d_reminder', true );
				if ( ! $sent ) {
					$this->send_expiration_email( $user, 1 );
					update_user_meta( $user_id, '_aeropaywall_sent_1d_reminder', 1 );
				}
			}
		}
	}

	/**
	 * Send expiration notification email.
	 */
	/**
	 * Send expiration notification email.
	 */
	private function send_expiration_email( $user, $days ) {
		$settings = get_option( 'aeropaywall_settings', array() );
		$expire_date_raw = (int) get_user_meta( $user->ID, '_aeropaywall_expire_date', true );
		$exp_text = date( get_option( 'date_format' ), $expire_date_raw );

		$profile_page_id = $this->find_page_with_shortcode( 'aeropaywall_profile' );
		$renew_url = $profile_page_id ? get_permalink( $profile_page_id ) : home_url();
		$renew_url = esc_url( $renew_url . '#subscribe' );

		$subject = isset( $settings['email_reminder_subject'] ) && ! empty( trim( $settings['email_reminder_subject'] ) ) 
			? $settings['email_reminder_subject'] 
			: 'Action Required: Your subscription expires in {days} days';
		$title   = isset( $settings['email_reminder_title'] ) && ! empty( trim( $settings['email_reminder_title'] ) ) 
			? $settings['email_reminder_title'] 
			: 'Renew Your Premium Access';

		$vars = array(
			'username'    => esc_html( $user->display_name ),
			'email'       => esc_html( $user->user_email ),
			'days'        => $days,
			'expire_date' => $exp_text,
			'renew_url'   => $renew_url,
			'site_title'  => esc_html( get_bloginfo( 'name' ) ),
			'site_url'    => esc_url( home_url() )
		);

		$subject = $this->replace_placeholders( $subject, $vars );
		$title   = $this->replace_placeholders( $title, $vars );

		if ( isset( $settings['email_reminder_body'] ) && ! empty( trim( $settings['email_reminder_body'] ) ) ) {
			$body = $settings['email_reminder_body'];
		} else {
			$body  = '<p>Hello {username},</p>';
			$body .= '<p>This is a notification that your premium bypass subscription on <strong>{site_title}</strong> is set to expire in <strong>{days} days</strong> on <strong>{expire_date}</strong>.</p>';
			$body .= '<p>To prevent any disruption to your reading experience and keep enjoying unlimited access, please renew your subscription today.</p>';
			$body .= '<p style="text-align: center; margin: 30px 0;"><a href="{renew_url}" class="email-btn" style="display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">Renew Subscription Now</a></p>';
		}
		$body = $this->replace_placeholders( $body, $vars );

		$this->send_html_email( $user->user_email, $subject, $title, $body, 'reminder', $user->ID );
	}

	/**
	 * Send subscription expired notification email.
	 */
	public function send_expired_email( $user ) {
		$settings = get_option( 'aeropaywall_settings', array() );
		$expire_date_raw = (int) get_user_meta( $user->ID, '_aeropaywall_expire_date', true );
		$exp_text = date( get_option( 'date_format' ), $expire_date_raw );

		$profile_page_id = $this->find_page_with_shortcode( 'aeropaywall_profile' );
		$renew_url = $profile_page_id ? get_permalink( $profile_page_id ) : home_url();
		$renew_url = esc_url( $renew_url . '#subscribe' );

		$subject = isset( $settings['email_expired_subject'] ) && ! empty( trim( $settings['email_expired_subject'] ) ) 
			? $settings['email_expired_subject'] 
			: 'Your Premium Access Has Expired - Resubscribe Today';
		$title   = isset( $settings['email_expired_title'] ) && ! empty( trim( $settings['email_expired_title'] ) ) 
			? $settings['email_expired_title'] 
			: 'Subscription Expired';

		$vars = array(
			'username'    => esc_html( $user->display_name ),
			'email'       => esc_html( $user->user_email ),
			'expire_date' => $exp_text,
			'renew_url'   => $renew_url,
			'site_title'  => esc_html( get_bloginfo( 'name' ) ),
			'site_url'    => esc_url( home_url() )
		);

		$subject = $this->replace_placeholders( $subject, $vars );
		$title   = $this->replace_placeholders( $title, $vars );

		if ( isset( $settings['email_expired_body'] ) && ! empty( trim( $settings['email_expired_body'] ) ) ) {
			$body = $settings['email_expired_body'];
		} else {
			$body  = '<p>Hello {username},</p>';
			$body .= '<p>Your premium bypass subscription on <strong>{site_title}</strong> expired on <strong>{expire_date}</strong>.</p>';
			$body .= '<p>As a result, your access has returned to the standard free tier limit. To restore unlimited access and remove all metered locks, please resubscribe today using the button below:</p>';
			$body .= '<p style="text-align: center; margin: 30px 0;"><a href="{renew_url}" class="email-btn" style="display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">Resubscribe Now</a></p>';
		}
		$body = $this->replace_placeholders( $body, $vars );

		$this->send_html_email( $user->user_email, $subject, $title, $body, 'reminder', $user->ID );
	}

	/**
	 * Main core handler for HTML emails with user preference filtering.
	 */
	public function send_html_email( $to, $subject, $title, $body_content, $preference_key = '', $user_id = 0 ) {
		// If user_id is provided, check preference opt-outs
		if ( $user_id && ! empty( $preference_key ) ) {
			$prefs = get_user_meta( $user_id, '_aeropaywall_notification_prefs', true );
			if ( is_array( $prefs ) && isset( $prefs[ $preference_key ] ) && ! $prefs[ $preference_key ] ) {
				// User explicitly opted out of this specific notification type
				return false;
			}
		}

		$blog_name = get_bloginfo( 'name' );

		// Elegant premium styled HTML template
		$html  = '<!DOCTYPE html><html><head>';
		$html .= '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">';
		$html .= '<style>';
		$html .= 'body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background-color: #f7f9fc; color: #333333; margin: 0; padding: 20px; -webkit-font-smoothing: antialiased; }';
		$html .= '.email-wrapper { max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.03); border: 1px solid #eef2f6; }';
		$html .= '.email-header { background: linear-gradient(135deg, #1e293b, #0f172a); padding: 40px 30px; text-align: center; color: #ffffff; }';
		$html .= '.email-header h1 { margin: 0; font-size: 24px; font-weight: 700; letter-spacing: -0.5px; }';
		$html .= '.email-content { padding: 40px 35px; line-height: 1.6; font-size: 15px; color: #4b5563; }';
		$html .= '.email-content p { margin: 0 0 20px 0; }';
		$html .= '.email-btn { display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px; transition: background-color 0.2s; }';
		$html .= '.email-footer { background-color: #f8fafc; padding: 30px; text-align: center; font-size: 12px; color: #94a3b8; border-top: 1px solid #e2e8f0; }';
		$html .= '.email-footer a { color: #64748b; text-decoration: underline; }';
		$html .= '</style>';
		$html .= '</head><body>';
		$html .= '<div class="email-wrapper">';
		$html .= '  <div class="email-header"><h1>' . esc_html( $title ) . '</h1></div>';
		$html .= '  <div class="email-content">' . $body_content . '</div>';
		$html .= '  <div class="email-footer">';
		$html .= '    <p>&copy; ' . date( 'Y' ) . ' ' . esc_html( $blog_name ) . '. All rights reserved.</p>';
		
		if ( $user_id ) {
			$profile_page_id = $this->find_page_with_shortcode( 'aeropaywall_profile' );
			if ( $profile_page_id ) {
				$prefs_url = esc_url( get_permalink( $profile_page_id ) );
				$html .= '    <p>You received this email because of your notification settings. <a href="' . $prefs_url . '">Manage email preferences</a></p>';
			}
		}

		$html .= '  </div>';
		$html .= '</div>';
		$html .= '</body></html>';

		// Set HTML email headers
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		return wp_mail( $to, $subject, $html, $headers );
	}

	/**
	 * Send transaction invoice receipt upon B2C Premium activation.
	 */
	public function trigger_subscription_invoice( $user_id, $expire_timestamp, $gateway, $subscription_id ) {
		$user     = get_userdata( $user_id );
		$settings = get_option( 'aeropaywall_settings', array() );
		$currency = get_user_meta( $user_id, '_aeropaywall_billing_currency', true );
		if ( empty( $currency ) ) {
			$currency = isset( $settings['b2c_currency'] ) ? strtoupper( $settings['b2c_currency'] ) : 'USD';
		}
		$currency = strtoupper( $currency );
		
		$plan_tier = get_user_meta( $user_id, '_aeropaywall_plan_tier', true );
		if ( $plan_tier === 'b2b' ) {
			$b2b_price = isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99;
			if ( $currency === 'NGN' ) {
				$b2b_price = isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0;
			}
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
			$cycle            = 'yearly';
		} else {
			$plan_tier = ! empty( $plan_tier ) ? $plan_tier : 'monthly';
			if ( $currency === 'NGN' ) {
				$price = isset( $settings[ 'b2c_ngn_price_' . $plan_tier ] ) ? (float) $settings[ 'b2c_ngn_price_' . $plan_tier ] : 7999.0;
			} else {
				$price = isset( $settings[ 'b2c_price_' . $plan_tier ] ) ? (float) $settings[ 'b2c_price_' . $plan_tier ] : 9.99;
			}
			$cycle = isset( $settings['b2c_cycle'] ) ? $settings['b2c_cycle'] : 'monthly';
		}

		$symbol   = ( $currency === 'EUR' ) ? '€' : ( ( $currency === 'GBP' ) ? '£' : ( ( $currency === 'NGN' ) ? '₦' : '$' ) );
		$amount_str = $symbol . number_format( $price, 2 );
		$exp_text = ( (float) $expire_timestamp >= 9999999999 ) ? 'Lifetime (Never Expires)' : date( get_option( 'date_format' ), (int) $expire_timestamp );

		$subject = isset( $settings['email_success_subject'] ) && ! empty( $settings['email_success_subject'] ) 
			? $settings['email_success_subject'] 
			: 'Your Premium Access Invoice Receipt!';
		$title   = isset( $settings['email_success_title'] ) && ! empty( $settings['email_success_title'] ) 
			? $settings['email_success_title'] 
			: 'Premium Access Subscription Receipt';

		$vars = array(
			'username'    => esc_html( $user->display_name ),
			'email'       => esc_html( $user->user_email ),
			'invoice_id'  => esc_html( $subscription_id ),
			'gateway'     => ucfirst( esc_html( $gateway ) ),
			'amount'      => $amount_str,
			'currency'    => $currency,
			'interval'    => ucfirst( $cycle ),
			'expire_date' => $exp_text,
			'site_title'  => esc_html( get_bloginfo( 'name' ) ),
			'site_url'    => esc_url( home_url() )
		);

		$subject = $this->replace_placeholders( $subject, $vars );
		$title   = $this->replace_placeholders( $title, $vars );

		if ( isset( $settings['email_success_body'] ) && ! empty( trim( $settings['email_success_body'] ) ) ) {
			$body = $this->replace_placeholders( $settings['email_success_body'], $vars );
		} else {
			$body  = '<p>Hello ' . esc_html( $user->display_name ) . ',</p>';
			$body .= '<p>Thank you for subscribing to our premium plan! Your payment has been successfully processed.</p>';
			$body .= '<table style="width: 100%; border-collapse: collapse; margin: 25px 0; font-size: 14px;">';
			$body .= '<tr style="border-bottom: 1px solid #eef2f6;"><td style="padding: 10px 0; color: #64748b;">Invoice ID:</td><td style="padding: 10px 0; text-align: right; font-weight: 600;">' . esc_html( $subscription_id ) . '</td></tr>';
			$body .= '<tr style="border-bottom: 1px solid #eef2f6;"><td style="padding: 10px 0; color: #64748b;">Gateway:</td><td style="padding: 10px 0; text-align: right; font-weight: 600; text-transform: capitalize;">' . esc_html( $gateway ) . '</td></tr>';
			$body .= '<tr style="border-bottom: 1px solid #eef2f6;"><td style="padding: 10px 0; color: #64748b;">Amount Paid:</td><td style="padding: 10px 0; text-align: right; font-weight: 600;">' . $amount_str . ' (' . $currency . ')</td></tr>';
			$body .= '<tr style="border-bottom: 1px solid #eef2f6;"><td style="padding: 10px 0; color: #64748b;">Billing Interval:</td><td style="padding: 10px 0; text-align: right; font-weight: 600;">' . ucfirst( $cycle ) . '</td></tr>';
			$body .= '<tr><td style="padding: 10px 0; color: #64748b;">Expiration Date:</td><td style="padding: 10px 0; text-align: right; font-weight: 600; color: #10b981;">' . $exp_text . '</td></tr>';
			$body .= '</table>';
			$body .= '<p>Your account now enjoys <strong>unlimited access</strong> to our premium content. Keep exploring!</p>';
			$body .= '<p style="text-align: center; margin: 30px 0;"><a href="' . esc_url( home_url() ) . '" class="email-btn">Return to Reading</a></p>';
		}

		$this->send_html_email( $user->user_email, $subject, $title, $body, 'welcome', $user_id );
	}

	/**
	 * Intercept WordPress password reset emails and format with AeroPaywall HTML template.
	 */
	public function filter_password_reset_email( $defaults, $key, $user_login, $user_data ) {
		$settings = get_option( 'aeropaywall_settings', array() );

		$reset_url = network_site_url( "wp-login.php?action=rp&key=$key&login=" . rawurlencode( $user_login ), 'login' );

		$subject = isset( $settings['email_reset_subject'] ) && ! empty( trim( $settings['email_reset_subject'] ) )
			? $settings['email_reset_subject']
			: 'Password Reset Request';
		$title   = isset( $settings['email_reset_title'] ) && ! empty( trim( $settings['email_reset_title'] ) )
			? $settings['email_reset_title']
			: 'Reset Your Password';

		$vars = array(
			'username'   => esc_html( ! empty( $user_data->display_name ) ? $user_data->display_name : $user_login ),
			'user_login' => esc_html( $user_login ),
			'email'      => esc_html( $user_data->user_email ),
			'reset_url'  => esc_url( $reset_url ),
			'site_title' => esc_html( get_bloginfo( 'name' ) ),
			'site_url'   => esc_url( home_url() ),
		);

		$subject = $this->replace_placeholders( $subject, $vars );
		$title   = $this->replace_placeholders( $title, $vars );

		if ( isset( $settings['email_reset_body'] ) && ! empty( trim( $settings['email_reset_body'] ) ) ) {
			$body = $settings['email_reset_body'];
		} else {
			$body  = '<p>Hello {username},</p>';
			$body .= '<p>We received a request to reset the password for your account on <strong>{site_title}</strong>.</p>';
			$body .= '<p>Click the button below to choose a new password:</p>';
			$body .= '<p style="text-align: center; margin: 30px 0;"><a href="{reset_url}" class="email-btn" style="display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">Reset My Password</a></p>';
			$body .= '<p>Or copy and paste this link into your browser:<br><a href="{reset_url}">{reset_url}</a></p>';
			$body .= '<p style="font-size: 12px; color: #888888; margin-top: 25px;">If you did not make this request, you can safely ignore this email. Your password will remain unchanged.</p>';
		}
		$body = $this->replace_placeholders( $body, $vars );

		$blog_name = get_bloginfo( 'name' );

		// Assemble high-end HTML email
		$html  = '<!DOCTYPE html><html><head>';
		$html .= '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">';
		$html .= '<style>';
		$html .= 'body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background-color: #f7f9fc; color: #333333; margin: 0; padding: 20px; -webkit-font-smoothing: antialiased; }';
		$html .= '.email-wrapper { max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.03); border: 1px solid #eef2f6; }';
		$html .= '.email-header { background: linear-gradient(135deg, #1e293b, #0f172a); padding: 40px 30px; text-align: center; color: #ffffff; }';
		$html .= '.email-header h1 { margin: 0; font-size: 24px; font-weight: 700; letter-spacing: -0.5px; }';
		$html .= '.email-content { padding: 40px 35px; line-height: 1.6; font-size: 15px; color: #4b5563; }';
		$html .= '.email-content p { margin: 0 0 20px 0; }';
		$html .= '.email-btn { display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px; }';
		$html .= '.email-footer { background-color: #f8fafc; padding: 30px; text-align: center; font-size: 12px; color: #94a3b8; border-top: 1px solid #e2e8f0; }';
		$html .= '</style>';
		$html .= '</head><body>';
		$html .= '<div class="email-wrapper">';
		$html .= '  <div class="email-header"><h1>' . esc_html( $title ) . '</h1></div>';
		$html .= '  <div class="email-content">' . $body . '</div>';
		$html .= '  <div class="email-footer">';
		$html .= '    <p>&copy; ' . date( 'Y' ) . ' ' . esc_html( $blog_name ) . '. All rights reserved.</p>';
		$html .= '  </div>';
		$html .= '</div>';
		$html .= '</body></html>';

		$defaults['subject'] = $subject;
		$defaults['message'] = $html;
		$defaults['headers'] = array( 'Content-Type: text/html; charset=UTF-8' );

		return $defaults;
	}

	/**
	 * Programmatically trigger a password reset email for a user.
	 */
	public function send_password_reset_email( $user_id_or_user ) {
		$user = is_numeric( $user_id_or_user ) ? get_userdata( (int) $user_id_or_user ) : $user_id_or_user;
		if ( ! $user || ! ( $user instanceof WP_User ) ) {
			return false;
		}

		if ( ! function_exists( 'retrieve_password' ) ) {
			require_once ABSPATH . 'wp-login.php';
		}

		return retrieve_password( $user->user_login );
	}

	/**
	 * Helper function to replace dynamic placeholders in email templates.
	 */
	private function replace_placeholders( $text, $vars ) {
		foreach ( $vars as $key => $val ) {
			$text = str_replace( '{' . $key . '}', $val, $text );
		}
		return $text;
	}

	/**
	 * Find a page ID containing a specific shortcode.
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
if ( ! class_exists( 'AeroPaywall_Emails' ) ) {
	class_alias( 'PressPaywall_Emails', 'AeroPaywall_Emails' );
}
