<?php
/**
 * Frontend Shortcodes.
 * Provides beautiful, glassmorphic forms for Login, Registration (B2C & B2B),
 * User Profiles (Notification Preferences & Password Changer), and the B2B Corporate Portal.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_Shortcodes {

	/**
	 * Initialize hooks and shortcodes.
	 */
	public function init() {
		// PressPaywall shortcodes
		add_shortcode( 'presspaywall_login', array( $this, 'render_login_shortcode' ) );
		add_shortcode( 'presspaywall_signup', array( $this, 'render_signup_shortcode' ) );
		add_shortcode( 'presspaywall_profile', array( $this, 'render_profile_shortcode' ) );
		add_shortcode( 'presspaywall_b2b', array( $this, 'render_b2b_shortcode' ) );
		add_shortcode( 'presspaywall_pricing', array( $this, 'render_pricing_shortcode' ) );

		// Hook form processors
		add_action( 'template_redirect', array( $this, 'process_login_forms' ) );
		add_action( 'template_redirect', array( $this, 'process_signup_forms' ) );
		add_action( 'template_redirect', array( $this, 'process_profile_forms' ) );
		add_action( 'init', array( $this, 'process_b2b_forms' ) );
		add_action( 'template_redirect', array( $this, 'handle_virtual_logout_redirect' ) );
		add_action( 'template_redirect', array( $this, 'enforce_password_change' ), 5 );

		// Homepage/Navigation menu filters
		add_filter( 'wp_get_nav_menu_items', array( $this, 'filter_nav_menu_items' ), 999, 3 );
		add_filter( 'get_pages', array( $this, 'filter_get_pages' ), 999, 2 );
	}

	/**
	 * RENDER: [presspaywall_login]
	 * Custom frontend login and password recovery.
	 */
	public function render_login_shortcode() {
		if ( is_user_logged_in() ) {
			return '<div class="presspaywall-card"><p>You are already logged in. <a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Log Out</a></p></div>';
		}

		$action = isset( $_GET['action'] ) ? sanitize_text_field( $_GET['action'] ) : 'login';
		$error  = isset( $_GET['ap_error'] ) ? sanitize_text_field( $_GET['ap_error'] ) : '';
		$msg    = isset( $_GET['ap_msg'] ) ? sanitize_text_field( $_GET['ap_msg'] ) : '';

		ob_start();
		?>
		<div class="presspaywall-auth-container">
			<?php if ( ! empty( $error ) ) : ?>
				<div class="presspaywall-alert presspaywall-alert-error"><?php echo esc_html( urldecode( $error ) ); ?></div>
			<?php endif; ?>
			<?php if ( ! empty( $msg ) ) : ?>
				<div class="presspaywall-alert presspaywall-alert-success"><?php echo esc_html( urldecode( $msg ) ); ?></div>
			<?php endif; ?>

			<?php if ( $action === 'forgot' ) : ?>
				<!-- Forgot Password Form -->
				<form action="" method="post" class="presspaywall-form">
					<?php wp_nonce_field( 'ap_forgot_nonce', 'ap_nonce' ); ?>
					<input type="hidden" name="ap_action" value="forgot_password">
					
					<h3 class="presspaywall-form-title">Reset Password</h3>
					<p class="presspaywall-form-subtitle">Enter your email and we'll send you a password reset link.</p>

					<div class="presspaywall-field-group">
						<label for="ap_user_login">Email Address or Username</label>
						<input type="text" name="ap_user_login" id="ap_user_login" required placeholder="name@company.com">
					</div>

					<button type="submit" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block">Send Reset Link</button>

					<div class="presspaywall-form-footer">
						<a href="<?php echo esc_url( remove_query_arg( 'action' ) ); ?>">&larr; Back to Login</a>
					</div>
				</form>

			<?php elseif ( $action === 'reset' && isset( $_GET['key'] ) && isset( $_GET['login'] ) ) : ?>
				<!-- Reset Password Screen -->
				<form action="" method="post" class="presspaywall-form">
					<?php wp_nonce_field( 'ap_reset_nonce', 'ap_nonce' ); ?>
					<input type="hidden" name="ap_action" value="reset_password">
					<input type="hidden" name="ap_key" value="<?php echo esc_attr( $_GET['key'] ); ?>">
					<input type="hidden" name="ap_login" value="<?php echo esc_attr( $_GET['login'] ); ?>">

					<h3 class="presspaywall-form-title">Choose New Password</h3>
					<p class="presspaywall-form-subtitle">Set your secure new account password below.</p>

					<div class="presspaywall-field-group">
						<label for="ap_new_pass">New Password</label>
						<div class="ap-password-input-wrapper">
							<input type="password" name="ap_new_pass" id="ap_new_pass" required placeholder="Minimum 8 characters">
							<button type="button" class="ap-password-toggle-btn" aria-label="Toggle Password Visibility">
								<svg class="ap-eye-open" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.644C3.76 8.5 7.378 6 12 6c4.622 0 8.24 2.5 9.964 5.678a1.012 1.012 0 010 .644C20.24 15.5 16.622 18 12 18c-4.622 0-8.24-2.5-9.964-5.678z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
								<svg class="ap-eye-closed" style="display:none;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M21 21l-18-18m18 18L3 3m18 18l-3.8-3.8M12 9a3 3 0 00-3 3M15.42 15.42A3 3 0 0112 15M21.964 12a10.476 10.476 0 00-1.934-3.4M12 4.5c-1.488 0-2.909.308-4.2.863" /></svg>
							</button>
						</div>
					</div>
					
					<div class="presspaywall-field-group">
						<label for="ap_confirm_pass">Confirm Password</label>
						<div class="ap-password-input-wrapper">
							<input type="password" name="ap_confirm_pass" id="ap_confirm_pass" required placeholder="Repeat password">
							<button type="button" class="ap-password-toggle-btn" aria-label="Toggle Password Visibility">
								<svg class="ap-eye-open" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.644C3.76 8.5 7.378 6 12 6c4.622 0 8.24 2.5 9.964 5.678a1.012 1.012 0 010 .644C20.24 15.5 16.622 18 12 18c-4.622 0-8.24-2.5-9.964-5.678z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
								<svg class="ap-eye-closed" style="display:none;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M21 21l-18-18m18 18L3 3m18 18l-3.8-3.8M12 9a3 3 0 00-3 3M15.42 15.42A3 3 0 0112 15M21.964 12a10.476 10.476 0 00-1.934-3.4M12 4.5c-1.488 0-2.909.308-4.2.863" /></svg>
							</button>
						</div>
					</div>

					<button type="submit" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block">Update Password</button>
				</form>

			<?php else : ?>
				<!-- Main Login Form -->
				<form action="" method="post" class="presspaywall-form">
					<?php wp_nonce_field( 'ap_login_nonce', 'ap_nonce' ); ?>
					<input type="hidden" name="ap_action" value="login">

					<h3 class="presspaywall-form-title">Sign In</h3>
					<p class="presspaywall-form-subtitle">Welcome back! Sign in to read your content.</p>

					<div class="presspaywall-field-group">
						<label for="ap_log">Username or Email</label>
						<input type="text" name="ap_log" id="ap_log" required placeholder="name@company.com">
					</div>

					<div class="presspaywall-field-group">
						<div class="presspaywall-label-row">
							<label for="ap_pwd">Password</label>
							<a href="<?php echo esc_url( add_query_arg( 'action', 'forgot' ) ); ?>" class="presspaywall-forgot-link">Forgot?</a>
						</div>
						<div class="ap-password-input-wrapper">
							<input type="password" name="ap_pwd" id="ap_pwd" required placeholder="••••••••">
							<button type="button" class="ap-password-toggle-btn" aria-label="Toggle Password Visibility">
								<svg class="ap-eye-open" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.644C3.76 8.5 7.378 6 12 6c4.622 0 8.24 2.5 9.964 5.678a1.012 1.012 0 010 .644C20.24 15.5 16.622 18 12 18c-4.622 0-8.24-2.5-9.964-5.678z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
								<svg class="ap-eye-closed" style="display:none;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M21 21l-18-18m18 18L3 3m18 18l-3.8-3.8M12 9a3 3 0 00-3 3M15.42 15.42A3 3 0 0112 15M21.964 12a10.476 10.476 0 00-1.934-3.4M12 4.5c-1.488 0-2.909.308-4.2.863" /></svg>
							</button>
						</div>
					</div>

					<div class="presspaywall-field-group presspaywall-checkbox-group">
						<input type="checkbox" name="ap_remember" id="ap_remember" value="forever" checked>
						<label for="ap_remember">Keep me logged in</label>
					</div>

					<button type="submit" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block">Sign In</button>

					<div class="presspaywall-form-footer">
						<span>Don't have an account?</span>
						<a href="<?php echo esc_url( home_url( '/signup' ) ); ?>">Register Here</a>
					</div>
				</form>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * RENDER: [presspaywall_signup]
	 * Custom Registration for both B2C and B2B subscribers.
	 */
	public function render_signup_shortcode() {
		$reg_success = isset( $_GET['registration_success'] ) ? (int) $_GET['registration_success'] : 0;
		if ( is_user_logged_in() && ! $reg_success ) {
			return '<div class="presspaywall-card"><p>You are already logged in. <a href="' . esc_url( home_url() ) . '">Return to home</a></p></div>';
		}

		if ( $reg_success ) {
			$profile_page_id = $this->find_page_with_shortcode( 'presspaywall_profile' );
			$profile_url = $profile_page_id ? get_permalink( $profile_page_id ) : home_url( '/profile' );
			$profile_url = add_query_arg( 'registered_from_paywall', '1', $profile_url );
			$profile_url .= '#subscribe';

			ob_start();
			?>
			<div id="ap-thank-you-modal" class="ap-promo-modal-backdrop show">
				<div class="ap-promo-modal-box">
					<button type="button" class="ap-promo-modal-close ap-thank-you-modal-close" aria-label="Close modal">&times;</button>
					<div class="ap-promo-modal-content">
						<div class="ap-thank-you-icon" style="font-size: 54px; margin-bottom: 15px; text-shadow: 0 4px 10px rgba(0,0,0,0.1);">🎉</div>
						<h3 class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 24px; color: #0f172a; font-weight: 700;">Thank You for Registering!</h3>
						<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 15px; color: #475569; line-height: 1.6;">Your account has been successfully created. Please select a pricing plan to subscribe and get unlimited access to all of our premium contents.</p>
						<div style="margin-top: 15px; width: 100%;">
							<a href="<?php echo esc_url( $profile_url ); ?>" class="ap-promo-modal-cta-btn ap-thank-you-modal-cta" style="display: block; text-align: center; width: 100%; box-sizing: border-box;">Go to My Account & Subscribe &rarr;</a>
						</div>
					</div>
				</div>
			</div>
			
			<script type="text/javascript">
			jQuery(document).ready(function($) {
				var redirectUrl = <?php echo wp_json_encode( $profile_url ); ?>;
				
				function closeAndRedirect() {
					$('#ap-thank-you-modal').removeClass('show');
					window.location.href = redirectUrl;
				}
				
				$('#ap-thank-you-modal .ap-thank-you-modal-close, #ap-thank-you-modal .ap-thank-you-modal-cta').on('click', function(e) {
					e.preventDefault();
					closeAndRedirect();
				});
				
				$('#ap-thank-you-modal').on('click', function(e) {
					if ($(e.target).hasClass('ap-promo-modal-backdrop')) {
						closeAndRedirect();
					}
				});
			});
			</script>
			
			<div class="presspaywall-card" style="text-align: center; padding: 40px 20px;">
				<h3 style="margin-top: 0; font-family: 'Outfit', sans-serif;">Registration Complete</h3>
				<p style="font-family: 'Outfit', sans-serif; color: #475569;">If you are not redirected, please click the button below:</p>
				<a href="<?php echo esc_url( $profile_url ); ?>" class="presspaywall-btn presspaywall-btn-primary">Proceed to Subscribe</a>
			</div>
			<?php
			return ob_get_clean();
		}

		$error        = isset( $_GET['ap_error'] ) ? sanitize_text_field( $_GET['ap_error'] ) : '';
		$invite_email = isset( $_GET['invite_email'] ) ? sanitize_email( $_GET['invite_email'] ) : '';

		$settings = get_option( 'presspaywall_settings', array() );
		$collect_name    = isset( $settings['reg_collect_name'] ) ? (int) $settings['reg_collect_name'] : 1;
		$collect_company = isset( $settings['reg_collect_company'] ) ? (int) $settings['reg_collect_company'] : 1;
		$collect_job     = isset( $settings['reg_collect_job'] ) ? (int) $settings['reg_collect_job'] : 1;
		$collect_phone   = isset( $settings['reg_collect_phone'] ) ? (int) $settings['reg_collect_phone'] : 1;

		// Fetch enabled tiers
		$b2c_price_monthly    = isset( $settings['b2c_price_monthly'] ) ? (float) $settings['b2c_price_monthly'] : 9.99;
		$b2c_price_quarterly  = isset( $settings['b2c_price_quarterly'] ) ? (float) $settings['b2c_price_quarterly'] : 24.99;
		$b2c_price_biannually = isset( $settings['b2c_price_biannually'] ) ? (float) $settings['b2c_price_biannually'] : 30.00;
		$b2c_price_annually   = isset( $settings['b2c_price_annually'] ) ? (float) $settings['b2c_price_annually'] : 50.00;
		$b2c_price_lifetime   = isset( $settings['b2c_price_lifetime'] ) ? (float) $settings['b2c_price_lifetime'] : 199.99;

		$b2c_ngn_price_monthly    = isset( $settings['b2c_ngn_price_monthly'] ) ? (float) $settings['b2c_ngn_price_monthly'] : 7999;
		$b2c_ngn_price_quarterly  = isset( $settings['b2c_ngn_price_quarterly'] ) ? (float) $settings['b2c_ngn_price_quarterly'] : 19999;
		$b2c_ngn_price_biannually = isset( $settings['b2c_ngn_price_biannually'] ) ? (float) $settings['b2c_ngn_price_biannually'] : 30000;
		$b2c_ngn_price_annually   = isset( $settings['b2c_ngn_price_annually'] ) ? (float) $settings['b2c_ngn_price_annually'] : 50000;
		$b2c_ngn_price_lifetime   = isset( $settings['b2c_ngn_price_lifetime'] ) ? (float) $settings['b2c_ngn_price_lifetime'] : 149999;

		$b2c_enable_monthly    = isset( $settings['b2c_enable_monthly'] ) ? (int) $settings['b2c_enable_monthly'] : 1;
		$b2c_enable_quarterly  = isset( $settings['b2c_enable_quarterly'] ) ? (int) $settings['b2c_enable_quarterly'] : 1;
		$b2c_enable_biannually = isset( $settings['b2c_enable_biannually'] ) ? (int) $settings['b2c_enable_biannually'] : 1;
		$b2c_enable_annually   = isset( $settings['b2c_enable_annually'] ) ? (int) $settings['b2c_enable_annually'] : 1;
		$b2c_enable_lifetime   = isset( $settings['b2c_enable_lifetime'] ) ? (int) $settings['b2c_enable_lifetime'] : 1;

		$enabled_tiers = array();
		if ( $b2c_enable_monthly ) {
			$enabled_tiers['monthly'] = array( 'label' => 'Monthly Plan', 'price' => $b2c_price_monthly );
		}
		if ( $b2c_enable_quarterly ) {
			$enabled_tiers['quarterly'] = array( 'label' => 'Quarterly Plan', 'price' => $b2c_price_quarterly );
		}
		if ( $b2c_enable_biannually ) {
			$enabled_tiers['biannually'] = array( 'label' => 'Bi-Annually Plan', 'price' => $b2c_price_biannually );
		}
		if ( $b2c_enable_annually ) {
			$enabled_tiers['annually'] = array( 'label' => 'Annually Plan', 'price' => $b2c_price_annually );
		}
		if ( $b2c_enable_lifetime ) {
			$enabled_tiers['lifetime'] = array( 'label' => 'Lifetime Access', 'price' => $b2c_price_lifetime );
		}

		$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
		if ( is_array( $custom_plans ) ) {
			foreach ( $custom_plans as $idx => $cplan ) {
				$enabled_tiers[ 'custom_' . $idx ] = array(
					'label' => esc_html( $cplan['name'] ),
					'price' => (float) $cplan['price_usd'],
					'price_ngn' => (float) $cplan['price_ngn'],
					'days' => (int) $cplan['days']
				);
			}
		}

		if ( empty( $enabled_tiers ) ) {
			$enabled_tiers['monthly'] = array( 'label' => 'Monthly Plan', 'price' => 9.99 );
		}
		$tier_keys = array_keys( $enabled_tiers );
		$default_tier = in_array( 'monthly', $tier_keys ) ? 'monthly' : $tier_keys[0];

		ob_start();
		?>
		<div class="presspaywall-auth-container">
			<?php if ( ! empty( $error ) ) : ?>
				<div class="presspaywall-alert presspaywall-alert-error"><?php echo esc_html( urldecode( $error ) ); ?></div>
			<?php endif; ?>

			<form action="" method="post" class="presspaywall-form" id="presspaywall-signup-form">
				<?php wp_nonce_field( 'ap_signup_nonce', 'ap_nonce' ); ?>
				<input type="hidden" name="ap_action" value="signup">
				<input type="hidden" name="ap_account_type" id="ap_account_type" value="b2c">
				<input type="hidden" name="ap_src" value="<?php echo isset( $_GET['ap_src'] ) ? (int) $_GET['ap_src'] : 0; ?>">

				<h3 class="presspaywall-form-title">Create Account</h3>
				<p class="presspaywall-form-subtitle">Register to unlock your articles and join our premium ecosystem.</p>

				<!-- Currency Switcher -->
				<?php $ap_geo_currency = PressPaywall_Geo::currency(); ?>
				<div class="presspaywall-currency-switcher"<?php echo PressPaywall_Geo::currency_locked() ? ' style="display:none"' : ''; ?>>
					<label for="ap_currency_select">Currency:</label>
					<select id="ap_currency_select" name="ap_currency"<?php echo PressPaywall_Geo::currency_locked() ? ' data-locked="1"' : ''; ?>>
						<?php if ( ! PressPaywall_Geo::currency_locked() || 'NGN' === $ap_geo_currency ) : ?><option value="NGN">NGN (&#8358;)</option><?php endif; ?>
						<?php if ( ! PressPaywall_Geo::currency_locked() || 'USD' === $ap_geo_currency ) : ?><option value="USD">USD ($)</option><?php endif; ?>
					</select>
				</div>

				<!-- Tab Switcher Navigation -->
				<?php if ( empty( $invite_email ) && self::b2b_plans_visible() ) : ?>
					<div class="presspaywall-signup-tabs">
						<button type="button" class="signup-tab-btn active" data-tab="individual">Individual</button>
						<button type="button" class="signup-tab-btn" data-tab="corporate">Corporate</button>
					</div>
				<?php endif; ?>

				<!-- Shared Fields -->
				<div class="presspaywall-field-group">
					<label for="ap_username">Username</label>
					<input type="text" name="ap_username" id="ap_username" required placeholder="john_doe">
				</div>

				<?php if ( $collect_name ) : ?>
					<div class="presspaywall-field-group">
						<label for="ap_first_name">First Name</label>
						<input type="text" name="ap_first_name" id="ap_first_name" required placeholder="John">
					</div>
					<div class="presspaywall-field-group">
						<label for="ap_last_name">Last Name</label>
						<input type="text" name="ap_last_name" id="ap_last_name" required placeholder="Doe">
					</div>
				<?php endif; ?>

				<div class="presspaywall-field-group">
					<label for="ap_email">Email Address</label>
					<input type="email" name="ap_email" id="ap_email" value="<?php echo esc_attr( $invite_email ); ?>" required placeholder="john@company.com">
				</div>

				<?php if ( $collect_phone ) : ?>
					<div class="presspaywall-field-group">
						<label for="ap_phone">Phone Number</label>
						<input type="tel" name="ap_phone" id="ap_phone" required placeholder="+234 801 234 5678">
					</div>
				<?php endif; ?>

				<div class="presspaywall-field-group">
					<label for="ap_password">Password</label>
					<div class="ap-password-input-wrapper">
						<input type="password" name="ap_password" id="ap_password" required placeholder="Minimum 8 characters">
						<button type="button" class="ap-password-toggle-btn" aria-label="Toggle Password Visibility">
							<svg class="ap-eye-open" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.644C3.76 8.5 7.378 6 12 6c4.622 0 8.24 2.5 9.964 5.678a1.012 1.012 0 010 .644C20.24 15.5 16.622 18 12 18c-4.622 0-8.24-2.5-9.964-5.678z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
							<svg class="ap-eye-closed" style="display:none;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M21 21l-18-18m18 18L3 3m18 18l-3.8-3.8M12 9a3 3 0 00-3 3M15.42 15.42A3 3 0 0112 15M21.964 12a10.476 10.476 0 00-1.934-3.4M12 4.5c-1.488 0-2.909.308-4.2.863" /></svg>
						</button>
					</div>
				</div>

				<!-- Panel: Individual Reader -->
				<div id="ap-signup-tab-individual" class="ap-signup-tab-panel active">
					<div class="presspaywall-field-group">
						<span class="presspaywall-field-label" id="ap_b2c_tier_label">Select Plan Tier</span>
						<?php
						// Radio cards instead of a <select>: native dropdown menus can't be styled and render
						// oversized and grey on macOS. Same field name/values, so form handling is unchanged.
						?>
						<div class="presspaywall-radio-cards b2c-package-selector" role="radiogroup" aria-labelledby="ap_b2c_tier_label">
							<?php foreach ( $enabled_tiers as $tkey => $tinfo ) :
								$price_usd = (float) $tinfo['price'];
								$price_ngn = isset( $settings[ 'b2c_ngn_price_' . $tkey ] ) ? (float) $settings[ 'b2c_ngn_price_' . $tkey ] : $price_usd * 800;
								$is_default = ( $tkey === $default_tier );
								?>
								<label class="presspaywall-radio-card<?php echo $is_default ? ' active' : ''; ?>">
									<input type="radio" name="ap_b2c_tier" value="<?php echo esc_attr( $tkey ); ?>" <?php checked( $is_default ); ?>>
									<span class="presspaywall-radio-card-label"><?php echo esc_html( $tinfo['label'] ); ?></span>
									<span class="b2c-price-display" data-price-usd="<?php echo esc_attr( $price_usd ); ?>" data-price-ngn="<?php echo esc_attr( $price_ngn ); ?>"><span class="currency-symbol">$</span><span class="price-val"><?php echo esc_html( number_format( $price_usd, 2 ) ); ?></span></span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
				</div>

				<!-- Panel: Corporate Admin -->
				<?php if ( empty( $invite_email ) ) : ?>
					<div id="ap-signup-tab-corporate" class="ap-signup-tab-panel">
						<div class="presspaywall-field-group">
							<label for="ap_company">Company / Organization</label>
							<input type="text" name="ap_company" id="ap_company" placeholder="Acme Corp">
						</div>

						<div class="presspaywall-field-group">
							<label for="ap_job_title">Job Title</label>
							<input type="text" name="ap_job_title" id="ap_job_title" placeholder="VP Operations">
						</div>

						<div class="presspaywall-field-group">
							<label for="ap_b2b_domains">Whitelisted Email Domain(s)</label>
							<input type="text" name="ap_b2b_domains" id="ap_b2b_domains" placeholder="example.com, yourcompany.org">
							<p class="ap-field-hint">Any user registering with these domain(s) will instantly join your plan.</p>
						</div>

						<div class="presspaywall-field-group">
							<label for="ap_b2b_seats">Number of Seats (Users)</label>
							<div class="seats-counter-wrap">
								<input type="number" name="ap_b2b_seats" id="ap_b2b_seats" value="1" min="1" step="1">
							</div>
							<p class="ap-field-hint">Minimum 1 seat is required.</p>
						</div>

						<!-- Config values for JS calculator -->
						<div id="b2b-calc-config" style="display: none;"
							data-price-usd="<?php echo isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 50.00; ?>"
							data-price-ngn="<?php echo isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 50000.0; ?>"
							data-threshold="<?php echo isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10; ?>"
							data-disc-low="<?php echo isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 0; ?>"
							data-disc-high="<?php echo isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 0; ?>">
						</div>

						<!-- Calculator display card -->
						<div class="b2b-calculator-card">
							<h4>Corporate Pricing Calculator</h4>
							<div class="b2b-calc-row">
								<span>Base Price Per Seat:</span>
								<span id="calc-base-price" class="calc-val">$50.00</span>
							</div>
							<div class="b2b-calc-row">
								<span>Number of Seats:</span>
								<span class="calc-val" id="calc-seats">1</span>
							</div>
							<div class="b2b-calc-row">
								<span>Subtotal:</span>
								<span id="calc-subtotal" class="calc-val">$50.00</span>
							</div>
							<div class="b2b-calc-row">
								<span>Volume Discount (<span id="calc-discount-percent">5</span>%):</span>
								<span id="calc-discount-val" class="calc-val">-$2.50</span>
							</div>
							<div class="b2b-calc-row total-row">
								<span>Annual Corporate Total:</span>
								<span id="calc-total" class="calc-val">$47.49</span>
							</div>
						</div>
					</div>
				<?php endif; ?>

				<button type="submit" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block">Create Account</button>

				<div class="presspaywall-form-footer">
					<span>Already registered?</span>
					<a href="<?php echo esc_url( home_url( '/login' ) ); ?>">Sign In Instead</a>
				</div>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * RENDER: [presspaywall_profile]
	 * Profile custom portal containing password adjustments and notifications controls.
	 */
	public function render_profile_shortcode() {
		if ( ! is_user_logged_in() ) {
			return '<div class="presspaywall-card"><p>Please <a href="' . esc_url( home_url( '/login' ) ) . '">Sign In</a> to view your profile and manage notification settings.</p></div>';
		}

		$user_id = get_current_user_id();
		$user    = get_userdata( $user_id );

		$settings     = get_option( 'presspaywall_settings', array() );
		$b2c_currency = PressPaywall_Geo::currency( $settings );
		$b2c_symbol   = esc_html( PressPaywall_Geo::symbol( $b2c_currency ) );
		$b2b_price    = isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 50.00;
		$b2b_cycle    = isset( $settings['b2b_plan_cycle'] ) ? $settings['b2b_plan_cycle'] : 'monthly';
		$stripe_pub   = isset( $settings['stripe_publishable_key'] ) ? trim( $settings['stripe_publishable_key'] ) : '';
		$paypal_cid   = isset( $settings['paypal_client_id'] ) ? trim( $settings['paypal_client_id'] ) : '';
		if ( 'NGN' === PressPaywall_Geo::currency( $settings ) ) {
			$paypal_cid = ''; // PayPal does not support Naira.
		}
		$paystack_pub = isset( $settings['paystack_public_key'] ) ? trim( $settings['paystack_public_key'] ) : '';
		$paystack_on  = isset( $settings['paystack_enabled'] ) ? (int) $settings['paystack_enabled'] : 0;
		$flw_pub      = isset( $settings['flutterwave_public_key'] ) ? trim( $settings['flutterwave_public_key'] ) : '';
		$flw_on       = isset( $settings['flutterwave_enabled'] ) ? (int) $settings['flutterwave_enabled'] : 0;
		if ( PressPaywall_Geo::currency_locked() ) {
			// The visitor's currency is fixed, so only render the gateway that takes it.
			$ap_route_cur = PressPaywall_Geo::currency( $settings );
			if ( ! PressPaywall_Gateways::gateway_allowed_for_currency( 'stripe', $ap_route_cur, $settings ) ) {
				$stripe_pub = '';
			}
			if ( ! PressPaywall_Gateways::gateway_allowed_for_currency( 'paypal', $ap_route_cur, $settings ) ) {
				$paypal_cid = '';
			}
			if ( ! PressPaywall_Gateways::gateway_allowed_for_currency( 'paystack', $ap_route_cur, $settings ) ) {
				$paystack_on = 0;
			}
			if ( ! PressPaywall_Gateways::gateway_allowed_for_currency( 'flutterwave', $ap_route_cur, $settings ) ) {
				$flw_on = 0;
			}
		}
		$error   = isset( $_GET['ap_error'] ) ? sanitize_text_field( $_GET['ap_error'] ) : '';
		$msg     = isset( $_GET['ap_msg'] ) ? sanitize_text_field( $_GET['ap_msg'] ) : '';

		// Get subscriber variables
		$views_count  = (int) get_user_meta( $user_id, '_presspaywall_views_count', true );
		$segment      = get_user_meta( $user_id, '_presspaywall_segment', true );
		$expire_date  = get_user_meta( $user_id, '_presspaywall_expire_date', true );
		$b2b_parent   = get_user_meta( $user_id, '_presspaywall_b2b_parent', true );
		$b2b_role     = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
		
		$sub_status      = get_user_meta( $user_id, '_presspaywall_subscription_status', true );
		$plan_tier       = get_user_meta( $user_id, '_presspaywall_plan_tier', true );
		$stripe_customer = get_user_meta( $user_id, '_presspaywall_stripe_customer_id', true );
		$card_last4      = get_user_meta( $user_id, '_presspaywall_card_last4', true );
		$card_brand      = get_user_meta( $user_id, '_presspaywall_card_brand', true );
		$card_expiry     = get_user_meta( $user_id, '_presspaywall_card_expiry', true );

		$force_change    = get_user_meta( $user_id, '_presspaywall_force_password_change', true );
		$payment_method = 'None';
		if ( ! empty( $card_last4 ) ) {
			$payment_method = ucfirst( $card_brand ) . ' ending in ' . $card_last4 . ( ! empty( $card_expiry ) ? ' (Exp: ' . $card_expiry . ')' : '' );
		} elseif ( ! empty( $stripe_customer ) ) {
			$payment_method = 'Saved Card (Stripe secure)';
		}

		$is_recurring = ( ! empty( $plan_tier ) && $plan_tier !== 'lifetime' );
		$can_cancel   = ( $is_recurring && $sub_status === 'active' && empty( $b2b_parent ) && $b2b_role !== 'admin' && ! empty( $expire_date ) && $expire_date > time() );
		$has_stripe_portal = ( ! empty( $stripe_customer ) );
		
		// Notifications preferences
		$prefs = get_user_meta( $user_id, '_presspaywall_notification_prefs', true );
		if ( ! is_array( $prefs ) ) {
			$prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
		}

		ob_start();
		?>
		<?php
		$is_premium = false;
		if ( ( ! empty( $expire_date ) && $expire_date > time() ) || $b2b_role === 'admin' || ! empty( $b2b_parent ) ) {
			$is_premium = true;
		}
		$show_pricing_popup = isset( $_GET['registered_from_paywall'] ) && ! $is_premium;
		?>
		<div class="presspaywall-profile-container">
			<?php if ( ! empty( $error ) ) : ?>
				<div class="presspaywall-alert presspaywall-alert-error"><?php echo esc_html( urldecode( $error ) ); ?></div>
			<?php endif; ?>
			<?php if ( ! empty( $msg ) ) : ?>
				<div class="presspaywall-alert presspaywall-alert-success"><?php echo esc_html( urldecode( $msg ) ); ?></div>
			<?php endif; ?>

			<?php if ( $show_pricing_popup ) : ?>
				<div id="ap-pricing-modal" class="ap-promo-modal-backdrop show" style="display: flex;">
					<div class="ap-promo-modal-box" style="max-width: 900px; width: 95%;">
						<button type="button" class="ap-promo-modal-close" onclick="document.getElementById('ap-pricing-modal').style.display='none'">&times;</button>
						<div class="ap-promo-modal-content" style="text-align: center; padding: 30px;">
							<h2 style="font-family: 'Outfit', sans-serif; font-weight: 700; color: #0f172a; margin-top: 0; margin-bottom: 8px;">Complete Your Subscription</h2>
							<p style="color: #64748b; margin-top: 0; margin-bottom: 24px;">Choose a plan below to unlock premium access.</p>
							<?php echo $this->render_pricing_shortcode( array( 'type' => 'b2c' ) ); ?>
						</div>
					</div>
				</div>
			<?php endif; ?>

			<div class="presspaywall-profile-grid">
				<!-- Left Column: User Profile Summary & Navigation -->
				<div style="display: flex; flex-direction: column; gap: 20px;">
					<!-- User Info Summary Card -->
					<div class="presspaywall-profile-card profile-info-card" style="padding: 24px;">
						<div class="profile-avatar-row" style="margin-bottom: 0; padding-bottom: 0; border: none;">
							<div class="profile-initial"><?php echo strtoupper( substr( $user->user_login, 0, 1 ) ); ?></div>
							<div class="profile-user-meta">
								<strong style="font-size: 15px;"><?php echo esc_html( $user->display_name ); ?></strong>
								<span style="font-size: 11px;"><?php echo esc_html( $user->user_email ); ?></span>
								<span class="badge badge-<?php echo esc_attr( $segment ? $segment : 'casual' ); ?>" style="margin-top: 6px; width: fit-content;"><?php echo esc_html( ucfirst( $segment ? $segment : 'casual' ) ); ?></span>
								<a href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>" style="font-size: 11px; color: #ef4444; text-decoration: none; margin-top: 8px; display: inline-block; font-weight: 600;">Log Out &rarr;</a>
							</div>
						</div>
					</div>

					<!-- Tab Menu Card -->
					<div class="presspaywall-profile-menu">
						<ul class="ap-profile-tabs">
							<?php if ( ! $force_change ) : ?>
								<li class="active" data-tab="overview">
									<span class="tab-icon">👤</span> Account Overview
								</li>
								<li data-tab="personal">
									<span class="tab-icon">⚙️</span> Personal Details
								</li>
								<li data-tab="notifications">
									<span class="tab-icon">🔔</span> Email Preferences
								</li>
							<?php endif; ?>
							<li class="<?php echo $force_change ? 'active' : ''; ?>" data-tab="security">
								<span class="tab-icon">🔒</span> Security & Password
							</li>
							<?php if ( ! $force_change ) : ?>
								<?php if ( empty( $b2b_role ) && empty( $b2b_parent ) ) : ?>
									<li data-tab="upgrade-account">
										<span class="tab-icon">🚀</span> Upgrade Account
									</li>
								<?php else : ?>
									<li data-tab="subscribe">
										<span class="tab-icon">💳</span> Subscribe
									</li>
								<?php endif; ?>
								<li data-tab="history">
									<span class="tab-icon">📜</span> Subscription History
								</li>
							<?php endif; ?>
							<li class="ap-logout-tab-item" style="border-top: 1px solid #f1f5f9; margin-top: 10px; padding-top: 10px;">
								<a href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>" style="color: #ef4444; text-decoration: none; display: flex; align-items: center; gap: 8px; font-weight: 600;">
									<span class="tab-icon">🚪</span> Log Out
								</a>
							</li>
						</ul>
					</div>
				</div>

				<!-- Right Column: Active Tab Content Area -->
				<div class="presspaywall-profile-content-area">
					
					<!-- TAB 1: ACCOUNT OVERVIEW -->
					<?php if ( ! $force_change ) : ?>
					<div id="ap-tab-overview" class="ap-profile-tab-panel active">
						<div class="presspaywall-profile-card">
							<h3>My Account</h3>
							<p class="section-desc">View your subscription plan type, billing status, and usage analytics.</p>
							
							<?php
							$company   = get_user_meta( $user_id, '_presspaywall_company', true );
							$job_title = get_user_meta( $user_id, '_presspaywall_job_title', true );
							$phone     = get_user_meta( $user_id, '_presspaywall_phone', true );
							?>

							<div class="profile-stats-list" style="margin-top: 20px;">
								<div class="stat-row">
									<span>Segment:</span>
									<span class="badge badge-<?php echo esc_attr( $segment ? $segment : 'casual' ); ?>"><?php echo esc_html( ucfirst( $segment ? $segment : 'casual' ) ); ?></span>
								</div>
								<div class="stat-row">
									<span>Articles Read:</span>
									<strong><?php echo $views_count; ?></strong>
								</div>
								
								<?php if ( $is_premium ) : ?>
									<div class="stat-row" style="border-top: 1px solid #f1f5f9; margin-top: 15px; padding-top: 15px; font-weight: 700; color: #0f172a;">
										<span>Subscription Details</span>
										<span></span>
									</div>
									
									<?php if ( $b2b_role === 'admin' ) : ?>
										<div class="stat-row">
											<span>Access Role:</span>
											<strong>B2B Corporate Admin</strong>
										</div>
										<div class="stat-row">
											<span>Corporate Portal:</span>
											<?php
											$b2b_page_id = $this->find_page_with_shortcode( 'presspaywall_b2b' );
											$b2b_url = $b2b_page_id ? get_permalink( $b2b_page_id ) : home_url( '/b2b-dashboard' );
											?>
											<a href="<?php echo esc_url( $b2b_url ); ?>" class="presspaywall-link-b2b">Open Portal &rarr;</a>
										</div>
									<?php elseif ( ! empty( $b2b_parent ) ) : ?>
										<?php $parent = get_userdata( $b2b_parent ); ?>
										<div class="stat-row">
											<span>Access Status:</span>
											<strong>Corporate Team Member</strong>
										</div>
										<div class="stat-row">
											<span>Linked Account:</span>
											<span><?php echo esc_html( $parent ? $parent->display_name : 'Parent Admin' ); ?></span>
										</div>
									<?php else : ?>
										<div class="stat-row">
											<span>Plan Tier:</span>
											<strong style="text-transform: capitalize;"><?php echo esc_html( $plan_tier ? $plan_tier : 'monthly' ); ?></strong>
										</div>
										<div class="stat-row">
											<span>Billing Type:</span>
											<strong><?php echo ($plan_tier === 'lifetime') ? 'One-Time Payment' : 'Recurring Billing'; ?></strong>
										</div>
									<?php endif; ?>

									<div class="stat-row">
										<span>Status:</span>
										<strong class="<?php echo ( ! empty( $expire_date ) && $expire_date < time() ) ? 'expired-text' : 'active-text'; ?>" style="text-transform: capitalize;">
											<?php echo esc_html( $sub_status ? $sub_status : 'active' ); ?>
										</strong>
									</div>

									<?php if ( ! empty( $expire_date ) ) : ?>
										<div class="stat-row">
											<span>Subscription Ends:</span>
											<strong class="<?php echo $expire_date < time() ? 'expired-text' : 'active-text'; ?>">
												<?php echo ( (float) $expire_date >= 9999999999 ) ? 'Lifetime' : date( get_option( 'date_format' ), (int) $expire_date ); ?>
											</strong>
										</div>
									<?php endif; ?>

									<?php if ( ! empty( $payment_method ) && $payment_method !== 'None' ) : ?>
										<div class="stat-row">
											<span>Payment Method:</span>
											<span style="font-size: 11px; color: #475569; font-weight: 600; text-align: right;"><?php echo esc_html( $payment_method ); ?></span>
										</div>
									<?php endif; ?>

								<?php else : ?>
									<div class="stat-row" style="border-top: 1px solid #f1f5f9; margin-top: 15px; padding-top: 15px;">
										<span>Subscription Status:</span>
										<span>Free Tier</span>
									</div>
								<?php endif; ?>
							</div>

							<?php if ( $can_cancel ) : ?>
								<div class="profile-actions-wrapper" style="margin-top: 20px; border-top: 1px solid #f1f5f9; padding-top: 20px;">
									<form action="" method="post" onsubmit="return confirm('Are you sure you want to cancel your subscription auto-renewal? You will keep premium access until it expires.');">
										<?php wp_nonce_field( 'ap_cancel_nonce', 'ap_nonce' ); ?>
										<input type="hidden" name="ap_action" value="cancel_subscription">
										<button type="submit" class="presspaywall-btn presspaywall-btn-block" style="background: #fef2f2; color: #ef4444; border: 1px solid #fca5a5; font-size: 13px; padding: 10px; cursor: pointer; transition: all 0.2s ease;">Cancel Subscription</button>
									</form>
								</div>
							<?php endif; ?>

							<?php if ( $has_stripe_portal ) : ?>
								<div class="profile-portal-wrapper" style="margin-top: 10px; <?php echo $can_cancel ? '' : 'border-top: 1px solid #f1f5f9; padding-top: 20px;'; ?>">
									<form action="" method="post">
										<?php wp_nonce_field( 'ap_stripe_portal_nonce', 'ap_nonce' ); ?>
										<input type="hidden" name="ap_action" value="stripe_portal">
										<button type="submit" class="presspaywall-btn presspaywall-btn-secondary presspaywall-btn-block" style="font-size: 13px; padding: 10px; cursor: pointer; transition: all 0.2s ease;">Manage Payment Card (Stripe)</button>
									</form>
								</div>
							<?php endif; ?>
						</div>

						<?php if ( ! $is_premium ) : ?>
							<div class="presspaywall-profile-card subscribe-cta-card" style="margin-top: 20px; text-align: center; padding: 24px; background: linear-gradient(135deg, rgba(37,99,235,0.05) 0%, rgba(37,99,235,0) 100%); border: 1px solid rgba(37,99,235,0.1); border-radius: 12px;">
								<div style="font-size: 28px; margin-bottom: 12px;">✨</div>
								<h4 style="margin-top: 0; margin-bottom: 8px; font-weight: 700; color: #0f172a;">Premium Unlimited Access</h4>
								<p class="section-desc" style="margin-bottom: 20px; max-width: 400px; margin-left: auto; margin-right: auto; font-size: 13px;">Unlock unlimited bypass access to all metered articles, premium newsletters, and more.</p>
								<a href="#subscribe" class="presspaywall-btn presspaywall-btn-primary" style="display: inline-block; text-decoration: none;">Subscribe Now</a>
							</div>
						<?php endif; ?>
					</div>
					<?php endif; ?>

					<!-- TAB 2: PERSONAL DETAILS -->
					<?php if ( ! $force_change ) : ?>
					<div id="ap-tab-personal" class="ap-profile-tab-panel">
						<div class="presspaywall-profile-card">
							<form action="" method="post" class="presspaywall-form-embedded">
								<?php wp_nonce_field( 'ap_profile_info_nonce', 'ap_nonce' ); ?>
								<input type="hidden" name="ap_action" value="update_profile_info">

								<h4>Personal Information</h4>
								<p class="section-desc">Manage your identity credentials and contact information.</p>

								<div style="display: flex; gap: 15px; margin-bottom: 15px;">
									<div class="presspaywall-field-group" style="flex: 1; margin-bottom: 0;">
										<label for="first_name">First Name</label>
										<input type="text" name="first_name" id="first_name" value="<?php echo esc_attr( $user->first_name ); ?>" placeholder="Jane">
									</div>
									<div class="presspaywall-field-group" style="flex: 1; margin-bottom: 0;">
										<label for="last_name">Last Name</label>
										<input type="text" name="last_name" id="last_name" value="<?php echo esc_attr( $user->last_name ); ?>" placeholder="Doe">
									</div>
								</div>

								<div class="presspaywall-field-group" style="margin-bottom: 20px;">
									<label for="user_phone">Phone Number</label>
									<input type="text" name="user_phone" id="user_phone" value="<?php echo esc_attr( $phone ); ?>" placeholder="+1 (555) 000-0000">
								</div>

								<?php if ( ! $has_stripe_portal && PressPaywall_Gateways::mock_payments_enabled() ) : ?>
									<!-- Test mode only: never ask real readers for card numbers / CVVs (card data belongs with the payment gateway) -->
									<div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 20px; border-radius: 12px; margin-bottom: 20px;">
										<h5 style="margin-top: 0; font-size: 13px; color: #334155; font-weight: 700;">💳 Mock Payment Card</h5>
										<p class="section-desc" style="margin-bottom: 12px !important;">Specify mock credit details to simulate local card updates.</p>

										<div class="presspaywall-field-group" style="margin-bottom: 12px;">
											<label for="card_number" style="font-size: 11px;">Card Number</label>
											<input type="text" name="card_number" id="card_number" placeholder="4111 2222 3333 4444" style="padding: 10px; font-size: 13px;">
										</div>

										<div style="display: flex; gap: 10px;">
											<div class="presspaywall-field-group" style="flex: 2; margin-bottom: 0;">
												<label for="card_expiry" style="font-size: 11px;">Expiry Date</label>
												<input type="text" name="card_expiry" id="card_expiry" placeholder="MM/YY" style="padding: 10px; font-size: 13px;">
											</div>
											<div class="presspaywall-field-group" style="flex: 1; margin-bottom: 0;">
												<label for="card_cvv" style="font-size: 11px;">CVV</label>
												<input type="text" name="card_cvv" id="card_cvv" placeholder="123" style="padding: 10px; font-size: 13px;">
											</div>
										</div>
									</div>
								<?php endif; ?>

								<button type="submit" class="presspaywall-btn presspaywall-btn-secondary">Save Personal Details</button>
							</form>
						</div>
					</div>
					<?php endif; ?>

					<!-- TAB 3: EMAIL PREFERENCES -->
					<?php if ( ! $force_change ) : ?>
					<div id="ap-tab-notifications" class="ap-profile-tab-panel">
						<div class="presspaywall-profile-card">
							<form action="" method="post" class="presspaywall-form-embedded">
								<?php wp_nonce_field( 'ap_prefs_nonce', 'ap_nonce' ); ?>
								<input type="hidden" name="ap_action" value="update_preferences">

								<h4>Email Notifications Preferences</h4>
								<p class="section-desc">Manage what type of communication you want to receive from us.</p>
								
								<div class="pref-toggles" style="margin-top: 20px;">
									<div class="pref-toggle-item">
										<input type="checkbox" name="pref_welcome" id="pref_welcome" value="1" <?php checked( isset( $prefs['welcome'] ) ? $prefs['welcome'] : 1 ); ?>>
										<div class="pref-label">
											<label for="pref_welcome">Welcome Notification</label>
											<span>Emails explaining your membership and guides upon registering.</span>
										</div>
									</div>

									<div class="pref-toggle-item">
										<input type="checkbox" name="pref_reminder" id="pref_reminder" value="1" <?php checked( isset( $prefs['reminder'] ) ? $prefs['reminder'] : 1 ); ?>>
										<div class="pref-label">
											<label for="pref_reminder">Expiration Reminders</label>
											<span>Alerts detailing expiring meters or plans (sent 3 days and 1 day prior).</span>
										</div>
									</div>

									<?php if ( ! ( empty( $b2b_role ) && empty( $b2b_parent ) ) ) : ?>
										<div class="pref-toggle-item">
											<input type="checkbox" name="pref_invites" id="pref_invites" value="1" <?php checked( isset( $prefs['b2b_invites'] ) ? $prefs['b2b_invites'] : 1 ); ?>>
											<div class="pref-label">
												<label for="pref_invites">B2B Team Invitations</label>
												<span>Invites generated when corporations add you to their wholesale plans.</span>
											</div>
										</div>
									<?php endif; ?>
								</div>

								<button type="submit" class="presspaywall-btn presspaywall-btn-secondary" style="margin-top: 20px;">Save Preferences</button>
							</form>
						</div>
					</div>
					<?php endif; ?>

					<!-- TAB 4: SECURITY & PASSWORD -->
					<div id="ap-tab-security" class="ap-profile-tab-panel <?php echo $force_change ? 'active' : ''; ?>">
						<div class="presspaywall-profile-card">
							<form action="" method="post" class="presspaywall-form-embedded">
								<?php wp_nonce_field( 'ap_pwd_nonce', 'ap_nonce' ); ?>
								<input type="hidden" name="ap_action" value="change_password">

								<h4>Security & Password</h4>
								<p class="section-desc">Keep your account secure by modifying your login credentials.</p>

								<div class="presspaywall-field-group" style="margin-top: 20px;">
									<label for="ap_old_password">Current Password</label>
									<div class="ap-password-input-wrapper">
										<input type="password" name="ap_old_password" id="ap_old_password" required placeholder="••••••••">
										<button type="button" class="ap-password-toggle-btn" aria-label="Toggle Password Visibility">
											<svg class="ap-eye-open" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.644C3.76 8.5 7.378 6 12 6c4.622 0 8.24 2.5 9.964 5.678a1.012 1.012 0 010 .644C20.24 15.5 16.622 18 12 18c-4.622 0-8.24-2.5-9.964-5.678z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
											<svg class="ap-eye-closed" style="display:none;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M21 21l-18-18m18 18L3 3m18 18l-3.8-3.8M12 9a3 3 0 00-3 3M15.42 15.42A3 3 0 0112 15M21.964 12a10.476 10.476 0 00-1.934-3.4M12 4.5c-1.488 0-2.909.308-4.2.863" /></svg>
										</button>
									</div>
								</div>

								<div class="presspaywall-field-group">
									<label for="ap_new_password">New Password</label>
									<div class="ap-password-input-wrapper">
										<input type="password" name="ap_new_password" id="ap_new_password" required placeholder="Minimum 8 characters">
										<button type="button" class="ap-password-toggle-btn" aria-label="Toggle Password Visibility">
											<svg class="ap-eye-open" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.644C3.76 8.5 7.378 6 12 6c4.622 0 8.24 2.5 9.964 5.678a1.012 1.012 0 010 .644C20.24 15.5 16.622 18 12 18c-4.622 0-8.24-2.5-9.964-5.678z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
											<svg class="ap-eye-closed" style="display:none;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M21 21l-18-18m18 18L3 3m18 18l-3.8-3.8M12 9a3 3 0 00-3 3M15.42 15.42A3 3 0 0112 15M21.964 12a10.476 10.476 0 00-1.934-3.4M12 4.5c-1.488 0-2.909.308-4.2.863" /></svg>
										</button>
									</div>
								</div>

								<div class="presspaywall-field-group">
									<label for="ap_confirm_new_password">Confirm New Password</label>
									<div class="ap-password-input-wrapper">
										<input type="password" name="ap_confirm_new_password" id="ap_confirm_new_password" required placeholder="Repeat new password">
										<button type="button" class="ap-password-toggle-btn" aria-label="Toggle Password Visibility">
											<svg class="ap-eye-open" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.644C3.76 8.5 7.378 6 12 6c4.622 0 8.24 2.5 9.964 5.678a1.012 1.012 0 010 .644C20.24 15.5 16.622 18 12 18c-4.622 0-8.24-2.5-9.964-5.678z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
											<svg class="ap-eye-closed" style="display:none;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M21 21l-18-18m18 18L3 3m18 18l-3.8-3.8M12 9a3 3 0 00-3 3M15.42 15.42A3 3 0 0112 15M21.964 12a10.476 10.476 0 00-1.934-3.4M12 4.5c-1.488 0-2.909.308-4.2.863" /></svg>
										</button>
									</div>
								</div>

								<button type="submit" class="presspaywall-btn presspaywall-btn-secondary">Update Security Credentials</button>
							</form>
						</div>
					</div>

					<!-- TAB 5: SUBSCRIBE / PRICING PLANS OR UPGRADE ACCOUNT -->
					<?php if ( ! $force_change ) : ?>
						<?php if ( empty( $b2b_role ) && empty( $b2b_parent ) ) : ?>
							<!-- B2C Upgrade Account Tab -->
							<div id="ap-tab-upgrade-account" class="ap-profile-tab-panel">
								<?php $ap_show_b2b = self::b2b_plans_visible(); ?>
								<?php if ( $ap_show_b2b ) : ?>
								<!-- Sub-navigation Toggle Pills -->
								<div class="ap-upgrade-toggle-container" style="text-align: center; margin-bottom: 30px;">
									<div class="ap-upgrade-toggle-pills" style="display: inline-flex; background: #e2e8f0; padding: 4px; border-radius: 30px; border: 1px solid #cbd5e1;">
										<button type="button" class="ap-upgrade-toggle-btn active" data-target="individual" style="padding: 10px 24px; border: none; background: #6366f1; color: #fff; border-radius: 30px; font-weight: 600; cursor: pointer; transition: all 0.2s; font-size: 14px;">B2C Individual Plan</button>
										<button type="button" class="ap-upgrade-toggle-btn" data-target="corporate" style="padding: 10px 24px; border: none; background: transparent; color: #475569; border-radius: 30px; font-weight: 600; cursor: pointer; transition: all 0.2s; font-size: 14px; margin-left: 4px;">B2B Corporate Plan</button>
									</div>
								</div>
								<?php endif; ?>

								<!-- Section 1: Individual Upgrades -->
								<div id="ap-upgrade-section-individual" class="ap-upgrade-section-panel">
									<div class="presspaywall-profile-card" style="margin: 0; box-shadow: none; border: 1px solid #e2e8f0;">
										<h3 style="margin-top: 0;">Individual Plan Upgrade</h3>
										<p class="section-desc" style="margin-bottom: 25px;">Select a plan tier below to extend or upgrade your individual reader subscription.</p>
										<?php echo $this->render_pricing_shortcode( array( 'type' => 'b2c' ) ); ?>
									</div>
								</div>

								<!-- Section 2: B2B Corporate Upgrade -->
								<?php if ( $ap_show_b2b ) : ?>
								<div id="ap-upgrade-section-corporate" class="ap-upgrade-section-panel" style="display: none;">
									<div class="presspaywall-profile-card profile-checkout-card ap-pricing-card b2b-pricing-card" style="margin: 0 auto; max-width: 650px; box-shadow: none; border: 1px solid #e2e8f0; text-align: left; padding: 30px;">
										<div class="ap-card-badge" style="background: rgba(99, 102, 241, 0.08); color: #6366f1; border-color: rgba(99, 102, 241, 0.15); display: inline-block; margin-bottom: 15px;">B2B Upgrade</div>
										<h3 style="margin-top: 0; margin-bottom: 8px;">Transition to Corporate Plan</h3>
										<p class="section-desc" style="margin-bottom: 20px;">Establish a corporate group account to purchase wholesale seats for your organization and whitelist your domains.</p>
										
										<div class="checkout-pricing-box" style="background: rgba(99, 102, 241, 0.04); border-color: rgba(99, 102, 241, 0.25); margin: 20px 0; padding: 15px; border-radius: 12px; border: 1px solid;">
											<span class="price-amount" id="upgrade-b2b-price-amount" style="color: #6366f1; font-size: 28px; font-weight: 800;" data-price-usd="<?php echo isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 50.00; ?>" data-price-ngn="<?php echo isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 50000.0; ?>"><?php echo $b2c_symbol . number_format( ( 'NGN' === strtoupper( $b2c_currency ) && isset( $settings['b2b_ngn_plan_price'] ) ) ? (float) $settings['b2b_ngn_plan_price'] : ( 'NGN' === strtoupper( $b2c_currency ) ? 50000.0 : $b2b_price ), 2 ); ?></span>
											<span class="price-cycle" style="font-size: 14px; color: #64748b;">/ <?php echo ucfirst( $b2b_cycle ); ?> per seat</span>
										</div>

										<?php
										// Prefill from a corporate request saved at signup (not yet paid)
										$ap_pending_b2b = get_user_meta( $user_id, '_presspaywall_b2b_pending', true );
										$ap_pending_b2b = is_array( $ap_pending_b2b ) ? $ap_pending_b2b : array();
										?>
										<div class="presspaywall-upgrade-b2b-fields" style="text-align: left; margin-bottom: 25px; display: grid; gap: 20px;">
											<div class="presspaywall-field-group" style="margin-bottom: 0;">
												<label for="ap_upgrade_company" style="font-weight: 600; color: #334155; display: block; margin-bottom: 8px;">Company / Organization Name</label>
												<input type="text" id="ap_upgrade_company" value="<?php echo esc_attr( isset( $ap_pending_b2b['company'] ) ? $ap_pending_b2b['company'] : '' ); ?>" placeholder="e.g. Acme Corp" style="width: 100%; padding: 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; box-sizing: border-box;">
											</div>
											<div class="presspaywall-field-group" style="margin-bottom: 0;">
												<label for="ap_upgrade_b2b_domains" style="font-weight: 600; color: #334155; display: block; margin-bottom: 8px;">Whitelisted Email Domain(s)</label>
												<input type="text" id="ap_upgrade_b2b_domains" value="<?php echo esc_attr( ! empty( $ap_pending_b2b['domains'] ) ? implode( ', ', $ap_pending_b2b['domains'] ) : '' ); ?>" placeholder="e.g. acme.com" style="width: 100%; padding: 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; box-sizing: border-box;">
												<p class="ap-field-hint" style="font-size: 12px; color: #64748b; margin-top: 6px; line-height: 1.4;">Comma-separated domains (e.g. company.com, team.org) for automatic employee linkage.</p>
											</div>
											<div class="presspaywall-field-group" style="margin-bottom: 0;">
												<label for="ap_b2b_upgrade_seats" style="font-weight: 600; color: #334155; display: block; margin-bottom: 8px;">Number of Seats (Users)</label>
												<input type="number" id="ap_b2b_upgrade_seats" value="<?php echo esc_attr( ! empty( $ap_pending_b2b['seats'] ) ? (int) $ap_pending_b2b['seats'] : 10 ); ?>" min="1" step="1" style="width: 100%; padding: 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; box-sizing: border-box;">
												<p class="ap-field-hint" style="font-size: 12px; color: #64748b; margin-top: 6px; line-height: 1.4;">Define the total employee allocations capacity.</p>
											</div>
										</div>

										<!-- B2B Upgrade Config values for JS calculator -->
										<div id="b2b-upgrade-calc-config" style="display: none;"
											data-price-usd="<?php echo isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 50.00; ?>"
											data-price-ngn="<?php echo isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 50000.0; ?>"
											data-threshold="<?php echo isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10; ?>"
											data-disc-low="<?php echo isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 0; ?>"
											data-disc-high="<?php echo isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 0; ?>">
										</div>

										<!-- Calculator display card -->
										<div class="b2b-calculator-card" style="margin-top: 15px; margin-bottom: 25px; text-align: left; padding: 20px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; font-size: 14px;">
											<h4 style="margin-top: 0; margin-bottom: 12px; font-size: 15px; font-weight: 700; color: #0f172a;">Corporate Pricing Calculator</h4>
											<div class="b2b-calc-row" style="display: flex; justify-content: space-between; margin-bottom: 8px; color: #475569;">
												<span>Base Price Per Seat:</span>
												<span id="upgrade-calc-base-price" class="calc-val" style="font-weight: 600;">$50.00</span>
											</div>
											<div class="b2b-calc-row" style="display: flex; justify-content: space-between; margin-bottom: 8px; color: #475569;">
												<span>Number of Seats:</span>
												<span class="calc-val" id="upgrade-calc-seats" style="font-weight: 600;">10</span>
											</div>
											<div class="b2b-calc-row" style="display: flex; justify-content: space-between; margin-bottom: 8px; color: #475569;">
												<span>Subtotal:</span>
												<span id="upgrade-calc-subtotal" class="calc-val" style="font-weight: 600;">$499.90</span>
											</div>
											<div class="b2b-calc-row" style="display: flex; justify-content: space-between; margin-bottom: 12px; color: #475569;">
												<span>Volume Discount (<span id="upgrade-calc-discount-percent">10</span>%):</span>
												<span id="upgrade-calc-discount-val" class="calc-val" style="font-weight: 600; color: #10b981;">-$50.00</span>
											</div>
											<div class="b2b-calc-row total-row" style="display: flex; justify-content: space-between; padding-top: 12px; border-top: 1px solid #e2e8f0; font-weight: 700; color: #0f172a; font-size: 16px;">
												<span>Corporate Annual Total:</span>
												<span id="upgrade-calc-total" class="calc-val" style="color: #6366f1;">$449.91</span>
											</div>
										</div>

										<div class="checkout-gateways-container" style="margin-top: 20px; display: grid; gap: 12px;">
											<?php if ( ! empty( $stripe_pub ) ) : ?>
												<form action="" method="post" id="upgrade-b2b-stripe-form" data-ap-gateway="stripe" style="margin-bottom: 0;">
													<?php wp_nonce_field( 'ap_stripe_nonce', 'ap_nonce' ); ?>
													<input type="hidden" name="ap_action" value="stripe_checkout">
													<input type="hidden" name="ap_plan_tier" value="b2b">
													<input type="hidden" class="ap-form-selected-currency" name="ap_currency" value="<?php echo esc_attr( $b2c_currency ); ?>">
													<input type="hidden" name="ap_company" class="b2b-up-company-hid">
													<input type="hidden" name="ap_b2b_domains" class="b2b-up-domains-hid">
													<input type="hidden" name="ap_b2b_seats" class="b2b-up-seats-hid" value="10">
													<button type="submit" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block" style="background: linear-gradient(135deg, #6366f1, #4f46e5) !important; padding: 14px; font-weight: 600; font-size: 15px; border-radius: 8px;">Upgrade via Stripe (Card)</button>
												</form>
											<?php endif; ?>

											<?php if ( empty( $stripe_pub ) && empty( $paypal_cid ) && PressPaywall_Gateways::mock_payments_enabled() ) : ?>
												<form action="" method="post" id="upgrade-b2b-mock-form" style="margin-bottom: 0;">
													<?php wp_nonce_field( 'ap_mock_upgrade_nonce', 'ap_nonce' ); ?>
													<input type="hidden" name="ap_action" value="mock_upgrade">
													<input type="hidden" name="ap_plan_tier" value="b2b">
													<input type="hidden" class="ap-form-selected-currency" name="ap_currency" value="USD">
													<input type="hidden" name="ap_company" class="b2b-up-company-hid">
													<input type="hidden" name="ap_b2b_domains" class="b2b-up-domains-hid">
													<input type="hidden" name="ap_b2b_seats" class="b2b-up-seats-hid" value="10">
													<button type="submit" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block" style="background: linear-gradient(135deg, #6366f1, #4f46e5) !important; padding: 14px; font-weight: 600; font-size: 15px; border-radius: 8px;">Upgrade via Mock Checkout</button>
												</form>
											<?php endif; ?>

											<?php if ( ! empty( $paypal_cid ) ) : ?>
												<div id="presspaywall-b2b-upgrade-paypal-container" data-ap-gateway="paypal" style="margin-top: 5px;"></div>
											<?php endif; ?>

											<?php if ( ! empty( $paystack_pub ) && $paystack_on ) : ?>
												<div data-ap-gateway="paystack">
													<button type="button" id="presspaywall-b2b-upgrade-paystack-btn" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block" style="background: #09a5db !important; color: #fff; border: none; font-weight: 600; padding: 14px; border-radius: 8px; cursor: pointer; transition: background 0.2s; font-size: 15px; width: 100%;">Upgrade via Paystack</button>
												</div>
											<?php endif; ?>

											<?php if ( ! empty( $flw_pub ) && $flw_on ) : ?>
												<div data-ap-gateway="flutterwave">
													<button type="button" id="presspaywall-b2b-upgrade-flutterwave-btn" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block" style="background: #f5a623 !important; color: #fff; border: none; font-weight: 600; padding: 14px; border-radius: 8px; cursor: pointer; transition: background 0.2s; font-size: 15px; width: 100%;">Upgrade via Flutterwave</button>
												</div>
											<?php endif; ?>

											<?php
											// Add-on gateways (Monnify, Squad, Zest, ...) draw their own button through presspaywall_checkout_button.
											foreach ( PressPaywall_Gateways::addon_gateways( $settings ) as $ap_gw => $ap_info ) :
												if ( ! $ap_info['configured'] || ( PressPaywall_Geo::currency_locked() && ! PressPaywall_Gateways::gateway_allowed_for_currency( $ap_gw, PressPaywall_Geo::currency( $settings ), $settings ) ) ) {
													continue;
												}
												$ap_addon_shown = true;
												?>
												<div data-ap-gateway="<?php echo esc_attr( $ap_gw ); ?>" style="margin-top: 10px; margin-bottom: 10px;">
													<?php do_action( 'presspaywall_checkout_button', $ap_gw, array( 'context' => 'b2b-upgrade', 'label' => 'Upgrade', 'currency' => $b2c_currency ) ); ?>
												</div>
											<?php endforeach; ?>
										</div>
									</div>
								</div>
								<?php endif; ?>

								<!-- Dynamic Upgrade Calculator Script -->
								<script>
									(function() {
										function initUpgrade() {
											var $ = jQuery;

											function updateUpgradeCalculator() {
												var $config = $('#b2b-upgrade-calc-config');
												if ($config.length === 0) return;
												var currency = $('#ap_pricing_currency_select').val() || '<?php echo esc_js( PressPaywall_Geo::currency() ); ?>';
												var isNgn = currency === 'NGN';
												var pricePerSeat = isNgn ? parseFloat($config.data('price-ngn')) : parseFloat($config.data('price-usd'));
												var threshold = parseInt($config.data('threshold')) || 10;
												var discLow = parseFloat($config.data('disc-low')) || 0;
												var discHigh = parseFloat($config.data('disc-high')) || 0;
												var seats = parseInt($('#ap_b2b_upgrade_seats').val()) || 1;
												if (seats < 1) seats = 1;
												var subtotal = pricePerSeat * seats;
												var discountPercent = seats >= threshold ? discHigh : discLow;
												var discountAmount = subtotal * (discountPercent / 100);
												var total = subtotal - discountAmount;
												var symbol = isNgn ? '₦' : '$';
												
												$('#upgrade-calc-base-price').text(symbol + pricePerSeat.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
												$('#upgrade-calc-seats').text(seats);
												$('#upgrade-calc-subtotal').text(symbol + subtotal.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
												$('#upgrade-calc-discount-percent').text(discountPercent);
												$('#upgrade-calc-discount-percent').closest('.b2b-calc-row').toggle(discountPercent > 0);
												$('#upgrade-calc-discount-val').text(symbol + discountAmount.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
												$('#upgrade-calc-total').text(symbol + total.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
												
												// Update pricing display amount
												$('#upgrade-b2b-price-amount').text(symbol + total.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
											}

											// Sub-tab toggling logic for Upgrade Account tab using global jQuery event delegation
											$(document).on('click', '.ap-upgrade-toggle-btn', function(e) {
												e.preventDefault();
												$('.ap-upgrade-toggle-btn').removeClass('active').css({
													'background': 'transparent',
													'color': '#475569'
												});
												$(this).addClass('active').css({
													'background': '#6366f1',
													'color': '#fff'
												});
												
												var target = $(this).attr('data-target');
												$('.ap-upgrade-section-panel').hide();
												$('#ap-upgrade-section-' + target).show();
											});

											$(document).on('input keyup change', '#ap_b2b_upgrade_seats', function() {
												updateUpgradeCalculator();
											});

											$(document).on('change', '#ap_pricing_currency_select', function() {
												updateUpgradeCalculator();
											});

											$(document).on('submit', '#upgrade-b2b-stripe-form, #upgrade-b2b-mock-form', function() {
												var company = $('#ap_upgrade_company').val();
												if (!company) {
													alert('Please specify your Company / Organization name.');
													return false;
												}
												var domains = $('#ap_upgrade_b2b_domains').val();
												var seats = $('#ap_b2b_upgrade_seats').val();
												var currency = $('#ap_pricing_currency_select').val() || '<?php echo esc_js( PressPaywall_Geo::currency() ); ?>';
												
												$(this).find('.b2b-up-company-hid').val(company);
												$(this).find('.b2b-up-domains-hid').val(domains);
												$(this).find('.b2b-up-seats-hid').val(seats);
												$(this).find('.ap-form-selected-currency').val(currency);
												return true;
											});

											// Inline Paystack / Flutterwave / PayPal JS upgrades
											$(document).on('click', '#presspaywall-b2b-upgrade-paystack-btn', function(e) {
												e.preventDefault();
												var company = $('#ap_upgrade_company').val();
												if (!company) {
													alert('Please specify your Company / Organization name.');
													return;
												}
												var domains = $('#ap_upgrade_b2b_domains').val();
												var seats = $('#ap_b2b_upgrade_seats').val();
												var currency = $('#ap_pricing_currency_select').val() || '<?php echo esc_js( PressPaywall_Geo::currency() ); ?>';
												
												var $config = $('#b2b-upgrade-calc-config');
												var pricePerSeat = currency === 'NGN' ? parseFloat($config.data('price-ngn')) : parseFloat($config.data('price-usd'));
												var threshold = parseInt($config.data('threshold')) || 10;
												var discLow = parseFloat($config.data('disc-low')) || 0;
												var discHigh = parseFloat($config.data('disc-high')) || 0;
												var discountPercent = parseInt(seats) >= threshold ? discHigh : discLow;
												var subtotal = pricePerSeat * parseInt(seats);
												var discountAmount = subtotal * (discountPercent / 100);
												var totalPrice = subtotal - discountAmount;
												
												$.ajax({
													url: presspaywall_vars.ajax_url,
													type: 'POST',
													data: {
														action: 'presspaywall_save_b2b_upgrade_meta',
														ap_company: company,
														ap_b2b_domains: domains,
														ap_b2b_seats: seats,
														ap_currency: currency,
														nonce: presspaywall_vars.nonce
													},
													success: function(response) {
														if (response.success) {
															var userEmail = '<?php echo esc_js( wp_get_current_user() ? wp_get_current_user()->user_email : "" ); ?>';
															var amountInKobo = Math.round(totalPrice * 100);

															presspaywallStartPayment('paystack', 'b2b', '', currency).then(function(pp) {
																var handler = PaystackPop.setup({
																	key: '<?php echo esc_js( $paystack_pub ); ?>',
																	email: userEmail,
																	amount: Math.round(pp.amount * 100),
																	currency: pp.currency,
																	ref: pp.reference,
																	callback: function(res) {
																		$.ajax({
																			url: presspaywall_vars.ajax_url,
																			type: 'POST',
																			data: {
																				action: 'presspaywall_paystack_complete',
																				reference: res.reference,
																				plan_tier: 'b2b',
																				nonce: presspaywall_vars.nonce
																			},
																			success: function(completeRes) {
																				if (completeRes.success) {
																					window.location.href = window.location.pathname + '?ap_msg=' + encodeURIComponent('Corporate plan upgrade successful!');
																				} else {
																					alert('Upgrade verification failed: ' + completeRes.data.message);
																				}
																			}
																		});
																	}
																});
																handler.openIframe();
															}, function(msg) { alert(msg); });
														} else {
															alert('Failed to save B2B details: ' + response.data.message);
														}
													}
												});
											});

											$(document).on('click', '#presspaywall-b2b-upgrade-flutterwave-btn', function(e) {
												e.preventDefault();
												var company = $('#ap_upgrade_company').val();
												if (!company) {
													alert('Please specify your Company / Organization name.');
													return;
												}
												var domains = $('#ap_upgrade_b2b_domains').val();
												var seats = $('#ap_b2b_upgrade_seats').val();
												var currency = $('#ap_pricing_currency_select').val() || '<?php echo esc_js( PressPaywall_Geo::currency() ); ?>';
												
												var $config = $('#b2b-upgrade-calc-config');
												var pricePerSeat = currency === 'NGN' ? parseFloat($config.data('price-ngn')) : parseFloat($config.data('price-usd'));
												var threshold = parseInt($config.data('threshold')) || 10;
												var discLow = parseFloat($config.data('disc-low')) || 0;
												var discHigh = parseFloat($config.data('disc-high')) || 0;
												var discountPercent = parseInt(seats) >= threshold ? discHigh : discLow;
												var subtotal = pricePerSeat * parseInt(seats);
												var discountAmount = subtotal * (discountPercent / 100);
												var totalPrice = subtotal - discountAmount;
												
												$.ajax({
													url: presspaywall_vars.ajax_url,
													type: 'POST',
													data: {
														action: 'presspaywall_save_b2b_upgrade_meta',
														ap_company: company,
														ap_b2b_domains: domains,
														ap_b2b_seats: seats,
														ap_currency: currency,
														nonce: presspaywall_vars.nonce
													},
													success: function(response) {
														if (response.success) {
															var userEmail = '<?php echo esc_js( wp_get_current_user() ? wp_get_current_user()->user_email : "" ); ?>';
															var userName = '<?php echo esc_js( wp_get_current_user() ? wp_get_current_user()->display_name : "" ); ?>';

															presspaywallStartPayment('flutterwave', 'b2b', '', currency).then(function(pp) {
																FlutterwaveCheckout({
																	public_key: '<?php echo esc_js( $flw_pub ); ?>',
																	tx_ref: pp.reference,
																	amount: pp.amount,
																	currency: pp.currency,
																	payment_options: 'card, banktransfer, ussd',
																	customer: {
																		email: userEmail,
																		name: userName
																	},
																	callback: function(res) {
																		$.ajax({
																			url: presspaywall_vars.ajax_url,
																			type: 'POST',
																			data: {
																				action: 'presspaywall_flutterwave_complete',
																				transaction_id: res.transaction_id || res.tx_ref,
																				plan_tier: 'b2b',
																				nonce: presspaywall_vars.nonce
																			},
																			success: function(completeRes) {
																				if (completeRes.success) {
																					window.location.href = window.location.pathname + '?ap_msg=' + encodeURIComponent('Corporate plan upgrade successful!');
																				} else {
																					alert('Upgrade verification failed: ' + completeRes.data.message);
																				}
																			}
																		});
																	}
																});
															}, function(msg) { alert(msg); });
														} else {
															alert('Failed to save B2B details: ' + response.data.message);
														}
													}
												});
											});

											// Initialize PayPal when SDK is loaded
											function initUpgradePayPal() {
												if (typeof paypal !== 'undefined' && $('#presspaywall-b2b-upgrade-paypal-container').length > 0) {
													paypal.Buttons({
														createOrder: function(data, actions) {
															var company = $('#ap_upgrade_company').val();
															if (!company) {
																alert('Please specify your Company / Organization name.');
																return false;
															}
															var domains = $('#ap_upgrade_b2b_domains').val();
															var seats = $('#ap_b2b_upgrade_seats').val();
															var currency = $('#ap_pricing_currency_select').val() || '<?php echo esc_js( PressPaywall_Geo::currency() ); ?>';
															
															var $config = $('#b2b-upgrade-calc-config');
															var pricePerSeat = currency === 'NGN' ? parseFloat($config.data('price-ngn')) : parseFloat($config.data('price-usd'));
															var threshold = parseInt($config.data('threshold')) || 10;
															var discLow = parseFloat($config.data('disc-low')) || 0;
															var discHigh = parseFloat($config.data('disc-high')) || 0;
															var discountPercent = parseInt(seats) >= threshold ? discHigh : discLow;
															var subtotal = pricePerSeat * parseInt(seats);
															var discountAmount = subtotal * (discountPercent / 100);
															var totalPrice = subtotal - discountAmount;
															
															return new Promise(function(resolve, reject) {
																$.ajax({
																	url: presspaywall_vars.ajax_url,
																	type: 'POST',
																	data: {
																		action: 'presspaywall_save_b2b_upgrade_meta',
																		ap_company: company,
																		ap_b2b_domains: domains,
																		ap_b2b_seats: seats,
																		ap_currency: currency,
																		nonce: presspaywall_vars.nonce
																	}
																}).done(function(res) {
																	if (res && res.success) { resolve(); } else { reject((res && res.data && res.data.message) || 'Failed to save corporate details.'); }
																}).fail(function() { reject('Failed to save corporate details.'); });
															}).then(function() {
																return presspaywallStartPayment('paypal', 'b2b', '', currency);
															}).then(function(pp) {
																return actions.order.create({
																	purchase_units: [{
																		custom_id: pp.reference,
																		amount: { value: pp.amount.toFixed(2), currency_code: pp.currency }
																	}]
																});
															}, function(msg) { alert(msg); throw new Error(msg); });
														},
														onApprove: function(data, actions) {
															return actions.order.capture().then(function(details) {
																$.ajax({
																	url: presspaywall_vars.ajax_url,
																	type: 'POST',
																	data: {
																		action: 'presspaywall_paypal_complete',
																		order_id: data.orderID,
																		plan_tier: 'b2b',
																		nonce: presspaywall_vars.nonce
																	},
																	success: function(response) {
																		if (response.success) {
																			window.location.href = window.location.pathname + '?ap_msg=' + encodeURIComponent('Corporate plan upgrade successful!');
																		} else {
																			alert('Upgrade verification failed: ' + response.data.message);
																		}
																	}
																});
															});
														}
													}).render('#presspaywall-b2b-upgrade-paypal-container');
												}
											}

											updateUpgradeCalculator();
											initUpgradePayPal();
										}

										// Safe polling check for jQuery
										var checkExist = setInterval(function() {
											if (typeof jQuery !== 'undefined') {
												clearInterval(checkExist);
												initUpgrade();
											}
										}, 50);
									})();
								</script>
							</div>
						<?php else : ?>
							<!-- B2B/Corporate Admin Subscribe Tab -->
							<div id="ap-tab-subscribe" class="ap-profile-tab-panel">
								<div class="presspaywall-profile-card">
									<h3>Pricing Plans</h3>
									<p class="section-desc">Choose a billing tier below to upgrade your plan and get unlimited bypass access.</p>
									<?php echo $this->render_pricing_shortcode( array( 'type' => 'b2c' ) ); ?>
								</div>
							</div>
						<?php endif; ?>
					<?php endif; ?>

					<!-- TAB 6: SUBSCRIPTION HISTORY -->
					<?php if ( ! $force_change ) : ?>
					<div id="ap-tab-history" class="ap-profile-tab-panel">
						<div class="presspaywall-profile-card">
							<h3>Subscription History</h3>
							<p class="section-desc">View your past subscription activations, transaction records, and invoice history.</p>
							
							<?php
							$history = get_user_meta( $user_id, '_presspaywall_subscription_history', true );
							if ( ! is_array( $history ) ) {
								$history = array();
							}
							
							// Fallback: If history is empty but the user is currently active or has active subscription meta, seed a record.
							if ( empty( $history ) ) {
								$current_status = get_user_meta( $user_id, '_presspaywall_subscription_status', true );
								$current_expire = get_user_meta( $user_id, '_presspaywall_expire_date', true );
								if ( $current_status === 'active' || ! empty( $current_expire ) ) {
									$current_gateway = get_user_meta( $user_id, '_presspaywall_subscription_gateway', true ) ?: 'mock';
									$current_sub_id  = get_user_meta( $user_id, '_presspaywall_subscription_id', true ) ?: 'n/a';
									$current_start   = get_user_meta( $user_id, '_presspaywall_subscription_start_date', true ) ?: $user->user_registered;
									if ( ! is_numeric( $current_start ) ) {
										$current_start = strtotime( $current_start );
									}
									$current_price   = 9.99; // fallback standard
									$current_tier    = get_user_meta( $user_id, '_presspaywall_plan_tier', true ) ?: 'monthly';
									$current_curr    = get_user_meta( $user_id, '_presspaywall_billing_currency', true ) ?: 'USD';

									$history[] = array(
										'timestamp'       => $current_start,
										'gateway'         => $current_gateway,
										'subscription_id' => $current_sub_id,
										'price'           => $current_price,
										'currency'        => $current_curr,
										'plan_tier'       => $current_tier,
										'expire_date'     => $current_expire
									);
								}
							}
							
							// Sort history so newest is first
							if ( ! empty( $history ) ) {
								usort( $history, function( $a, $b ) {
									return $b['timestamp'] - $a['timestamp'];
								});
							}
							?>

							<?php if ( empty( $history ) ) : ?>
								<div class="ap-empty-history" style="text-align: center; padding: 40px 20px; color: #64748b;">
									<span style="font-size: 40px; display: block; margin-bottom: 10px;">📜</span>
									<strong>No subscription history found.</strong>
									<p style="font-size: 13px; margin: 5px 0 0 0;">You don't have any active or previous subscriptions linked to your account.</p>
								</div>
							<?php else : ?>
								<div style="overflow-x: auto; margin-top: 20px;">
									<table class="ap-history-table" style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13px;">
										<thead>
											<tr style="border-bottom: 2px solid #e2e8f0; color: #0f172a; font-weight: 600;">
												<th style="padding: 12px 8px;">Date</th>
												<th style="padding: 12px 8px;">Plan / Tier</th>
												<th style="padding: 12px 8px;">Payment Method</th>
												<th style="padding: 12px 8px;">Amount Paid</th>
												<th style="padding: 12px 8px;">Expiration Date</th>
												<th style="padding: 12px 8px;">Reference ID</th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ( $history as $entry ) : 
												$date_str = date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $entry['timestamp'] );
												$exp_str  = ( $entry['expire_date'] > 9999999990 ) ? 'Lifetime' : date_i18n( get_option( 'date_format' ), $entry['expire_date'] );
												$sym      = ( strtoupper( $entry['currency'] ) === 'NGN' ) ? '₦' : '$';
												?>
												<tr style="border-bottom: 1px solid #f1f5f9;">
													<td style="padding: 12px 8px; color: #475569; white-space: nowrap;"><?php echo esc_html( $date_str ); ?></td>
													<td style="padding: 12px 8px; font-weight: 600; color: #0f172a;"><?php echo esc_html( ucfirst( str_replace( 'custom_', 'Custom Plan ', $entry['plan_tier'] ) ) ); ?></td>
													<td style="padding: 12px 8px; color: #475569; text-transform: uppercase;"><?php echo esc_html( $entry['gateway'] ); ?></td>
													<td style="padding: 12px 8px; font-weight: 600; color: #0f172a;"><?php echo $sym . number_format( $entry['price'], 2 ); ?></td>
													<td style="padding: 12px 8px; color: #475569;"><?php echo esc_html( $exp_str ); ?></td>
													<td style="padding: 12px 8px; color: #64748b; font-family: monospace; font-size: 11px;"><?php echo esc_html( $entry['subscription_id'] ); ?></td>
												</tr>
											<?php endforeach; ?>
										</tbody>
									</table>
								</div>
							<?php endif; ?>
						</div>
					</div>
					<?php endif; ?>

				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * RENDER: [presspaywall_b2b]
	 * Management console for B2B Corporate Administrators.
	 */
	public function render_b2b_shortcode() {
		if ( is_front_page() || is_home() ) {
			return '';
		}

		if ( ! is_user_logged_in() ) {
			return '<div class="presspaywall-card"><p>Please <a href="' . esc_url( home_url( '/login' ) ) . '">Sign In</a> to view your corporate dashboard.</p></div>';
		}

		$user_id  = get_current_user_id();
		$b2b_role = get_user_meta( $user_id, '_presspaywall_b2b_role', true );

		if ( $b2b_role !== 'admin' ) {
			return '<div class="presspaywall-card"><p class="expired-text">This console is exclusively reserved for B2B Company Administrators. Please visit your standard <a href="' . esc_url( home_url( '/profile' ) ) . '">Reader Profile</a> instead.</p></div>';
		}

		$error = isset( $_GET['ap_error'] ) ? sanitize_text_field( $_GET['ap_error'] ) : '';
		$msg   = isset( $_GET['ap_msg'] ) ? sanitize_text_field( $_GET['ap_msg'] ) : '';

		$domains = get_user_meta( $user_id, '_presspaywall_b2b_domains', true );
		if ( ! is_array( $domains ) ) {
			$domains = array();
		}

		$invites = get_user_meta( $user_id, '_presspaywall_b2b_invites', true );
		if ( ! is_array( $invites ) ) {
			$invites = array();
		}

		// Retrieve active employees/team members
		$b2b_system = new PressPaywall_B2B();
		$members    = $b2b_system->get_team_members( $user_id );

		ob_start();
		?>
		<div class="presspaywall-b2b-container">
			<?php if ( ! empty( $error ) ) : ?>
				<div class="presspaywall-alert presspaywall-alert-error"><?php echo esc_html( urldecode( $error ) ); ?></div>
			<?php endif; ?>
			<?php if ( ! empty( $msg ) ) : ?>
				<div class="presspaywall-alert presspaywall-alert-success"><?php echo esc_html( urldecode( $msg ) ); ?></div>
			<?php endif; ?>

			<div class="b2b-header-row">
				<div>
					<h2>B2B Corporate Administrator Portal</h2>
					<p>Manage email whitelists, invitations, and active corporate members who bypass the metered paywalls under your plan.</p>
				</div>
				<div class="badge badge-power">Corporate Plan Active</div>
			</div>

			<div class="presspaywall-profile-grid">
				<!-- Left Column: Manage Whitelist Domains -->
				<div class="presspaywall-profile-card">
					<h4>Domain Whitelist Registration</h4>
					<p class="section-desc">Any readers register using emails on these domains bypass paywalls automatically under your team allowance.</p>

					<form action="" method="post" class="presspaywall-form-embedded">
						<?php wp_nonce_field( 'ap_b2b_domain_nonce', 'ap_nonce' ); ?>
						<input type="hidden" name="ap_action" value="add_b2b_domain">

						<div class="presspaywall-field-group">
							<input type="text" name="ap_domain" required placeholder="companydomain.com" class="b2b-input-inline">
							<button type="submit" class="presspaywall-btn presspaywall-btn-primary">Add Domain</button>
						</div>
					</form>

					<h5 class="b2b-sub-header">Whitelisted Domains</h5>
					<?php if ( empty( $domains ) ) : ?>
						<p class="no-records-msg">No whitelisted domains found. Add domains above to let employees register seamlessly.</p>
					<?php else : ?>
						<ul class="b2b-list">
							<?php foreach ( $domains as $domain ) : ?>
								<li>
									<span><?php echo esc_html( $domain ); ?></span>
									<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'ap_action' => 'remove_b2b_domain', 'domain' => $domain ) ), 'ap_b2b_domain_remove_nonce', 'ap_nonce' ) ); ?>" class="btn-remove" onclick="return confirm('Remove this domain? Users registered on this domain will lose automatic bypass properties.')">&times;</a>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>

				<!-- Right Column: Invite Employees & Manage Members -->
				<div class="presspaywall-profile-card">
					<h4>Invite Team Members</h4>
					<p class="section-desc">Send automated email invites to individuals outside of your whitelisted domains.</p>

					<form action="" method="post" class="presspaywall-form-embedded">
						<?php wp_nonce_field( 'ap_b2b_invite_nonce', 'ap_nonce' ); ?>
						<input type="hidden" name="ap_action" value="invite_b2b_member">

						<div class="presspaywall-field-group">
							<input type="email" name="ap_invite_email" required placeholder="employee@company.com" class="b2b-input-inline">
							<button type="submit" class="presspaywall-btn presspaywall-btn-primary">Invite Member</button>
						</div>
					</form>

					<h4 style="margin-top: 25px;">Bulk Invite via CSV</h4>
					<p class="section-desc">Onboard multiple employees at once by uploading a CSV file containing their email addresses.</p>

					<form action="" method="post" enctype="multipart/form-data" class="presspaywall-form-embedded" style="margin-bottom: 25px;">
						<?php wp_nonce_field( 'ap_b2b_bulk_nonce', 'ap_nonce' ); ?>
						<input type="hidden" name="ap_action" value="bulk_upload_b2b">

						<div class="presspaywall-field-group">
							<input type="file" name="ap_b2b_csv" accept=".csv" required style="font-size: 13px; font-family: inherit; border: 1px solid #cbd5e1; border-radius: 6px; padding: 6px; background: #ffffff;">
							<button type="submit" class="presspaywall-btn presspaywall-btn-primary">Upload & Invite</button>
						</div>
					</form>

					<h5 class="b2b-sub-header">Active Corporate Members (<?php echo count( $members ); ?>)</h5>
					<?php if ( empty( $members ) ) : ?>
						<p class="no-records-msg">No active members yet. When invited employees register, they show up here.</p>
					<?php else : ?>
						<ul class="b2b-list">
							<?php foreach ( $members as $member ) : ?>
								<li>
									<div class="member-info-col">
										<strong><?php echo esc_html( $member->display_name ); ?></strong>
										<span><?php echo esc_html( $member->user_email ); ?></span>
									</div>
									<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'ap_action' => 'remove_b2b_member', 'member_id' => $member->ID ) ), 'ap_b2b_member_remove_nonce', 'ap_nonce' ) ); ?>" class="btn-remove" onclick="return confirm('Delete this member\'s user account entirely and disconnect them from your corporate plan?')">&times;</a>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>

					<?php if ( ! empty( $invites ) ) : ?>
						<h5 class="b2b-sub-header">Pending Email Invitations (<?php echo count( $invites ); ?>)</h5>
						<ul class="b2b-list b2b-list-pending">
							<?php foreach ( $invites as $pending_email ) : ?>
								<li>
									<span><?php echo esc_html( $pending_email ); ?></span>
									<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'ap_action' => 'remove_b2b_invite', 'invite_email' => $pending_email ) ), 'ap_b2b_invite_remove_nonce', 'ap_nonce' ) ); ?>" class="btn-remove">&times;</a>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * ACTION: Login processing forms (including resets).
	 */
	public function process_login_forms() {
		if ( empty( $_POST['ap_action'] ) || is_user_logged_in() ) {
			return;
		}

		// 1. Process standard Login
		if ( $_POST['ap_action'] === 'login' ) {
			check_admin_referer( 'ap_login_nonce', 'ap_nonce' );

			// Slow down password guessing: 10 failed sign-ins per IP per 15 minutes.
			if ( PressPaywall_Paywall::throttle_exceeded( 'login_fail', 10 ) ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Too many failed sign-in attempts. Please wait 15 minutes and try again.' ) ) );
				exit;
			}

			$info                  = array();
			$info['user_login']    = sanitize_text_field( $_POST['ap_log'] );
			$info['user_password'] = $_POST['ap_pwd'];
			$info['remember']      = true;

			$user_signon = wp_signon( $info, false );

			if ( is_wp_error( $user_signon ) ) {
				PressPaywall_Paywall::throttle_hit( 'login_fail', 15 * MINUTE_IN_SECONDS );

				// Don't reveal whether the username/email exists: one message for every credential failure.
				$code = $user_signon->get_error_code();
				if ( in_array( $code, array( 'empty_username', 'empty_password' ), true ) ) {
					$message = 'Please enter your username or email and your password.';
				} elseif ( in_array( $code, array( 'invalid_username', 'invalid_email', 'incorrect_password', 'authentication_failed' ), true ) ) {
					$message = 'The username/email or password is incorrect.';
				} else {
					$message = wp_strip_all_tags( $user_signon->get_error_message() );
				}
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( $message ) ) );
				exit;
			} else {
				// Login successful, redirect to profile or home
				$profile_page_id = $this->find_page_with_shortcode( 'presspaywall_profile' );
				$redirect = $profile_page_id ? get_permalink( $profile_page_id ) : home_url();
				wp_safe_redirect( $redirect );
				exit;
			}
		}

		// 2. Process password reset link requests
		if ( $_POST['ap_action'] === 'forgot_password' ) {
			check_admin_referer( 'ap_forgot_nonce', 'ap_nonce' );

			$login = sanitize_text_field( $_POST['ap_user_login'] );
			if ( empty( $login ) ) {
				wp_safe_redirect( add_query_arg( array( 'action' => 'forgot', 'ap_error' => rawurlencode( 'Please fill out the username or email field.' ) ) ) );
				exit;
			}

			// Limit reset emails per IP (stops the form being used to spam inboxes or probe accounts).
			if ( PressPaywall_Paywall::throttle_exceeded( 'password_reset', 5 ) ) {
				wp_safe_redirect( add_query_arg( array( 'action' => 'forgot', 'ap_error' => rawurlencode( 'Too many reset requests. Please try again later.' ) ) ) );
				exit;
			}
			PressPaywall_Paywall::throttle_hit( 'password_reset', HOUR_IN_SECONDS );

			// Generate reset key and send native WP core reset email
			retrieve_password( $login );

			// Same response whether or not the account exists, so this form can't be used to discover accounts.
			wp_safe_redirect( add_query_arg( array( 'ap_msg' => rawurlencode( 'If an account matches that username or email, we have sent a password reset link to its email address.' ) ) ) );
			exit;
		}

		// 3. Process actual password resets
		if ( $_POST['ap_action'] === 'reset_password' ) {
			check_admin_referer( 'ap_reset_nonce', 'ap_nonce' );

			$key   = sanitize_text_field( $_POST['ap_key'] );
			$login = sanitize_text_field( $_POST['ap_login'] );
			$pass1 = $_POST['ap_new_pass'];
			$pass2 = $_POST['ap_confirm_pass'];

			if ( empty( $pass1 ) || empty( $pass2 ) ) {
				wp_safe_redirect( add_query_arg( array( 'action' => 'reset', 'key' => $key, 'login' => $login, 'ap_error' => rawurlencode( 'Please provide both password fields.' ) ) ) );
				exit;
			}

			if ( strlen( $pass1 ) < 8 ) {
				wp_safe_redirect( add_query_arg( array( 'action' => 'reset', 'key' => $key, 'login' => $login, 'ap_error' => rawurlencode( 'Your password must be at least 8 characters long.' ) ) ) );
				exit;
			}

			if ( $pass1 !== $pass2 ) {
				wp_safe_redirect( add_query_arg( array( 'action' => 'reset', 'key' => $key, 'login' => $login, 'ap_error' => rawurlencode( 'The two password fields do not match.' ) ) ) );
				exit;
			}

			$user = check_password_reset_key( $key, $login );

			if ( is_wp_error( $user ) ) {
				wp_safe_redirect( add_query_arg( array( 'ap_error' => rawurlencode( 'The reset password key has expired or is invalid.' ) ) ) );
				exit;
			}

			// Clear reset key and save new password
			reset_password( $user, $pass1 );
			delete_user_meta( $user->ID, '_presspaywall_force_password_change' );

			wp_safe_redirect( add_query_arg( array( 'ap_msg' => rawurlencode( 'Your password has been successfully updated. You can now sign in.' ) ) ) );
			exit;
		}
	}

	/**
	 * ACTION: Process custom user registrations (B2C & B2B).
	 */
	public function process_signup_forms() {
		if ( empty( $_POST['ap_action'] ) || $_POST['ap_action'] !== 'signup' || is_user_logged_in() ) {
			return;
		}

		check_admin_referer( 'ap_signup_nonce', 'ap_nonce' );

		$username = sanitize_user( $_POST['ap_username'] );
		$email    = sanitize_email( $_POST['ap_email'] );
		$pass     = $_POST['ap_password'];
		$type     = sanitize_text_field( isset( $_POST['ap_account_type'] ) ? $_POST['ap_account_type'] : 'b2c' );

		if ( empty( $username ) || empty( $email ) || empty( $pass ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Please complete all required fields.' ) ) );
			exit;
		}

		if ( strlen( $pass ) < 8 ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Password must be at least 8 characters long.' ) ) );
			exit;
		}

		$settings = get_option( 'presspaywall_settings', array() );
		$collect_name  = isset( $settings['reg_collect_name'] ) ? (int) $settings['reg_collect_name'] : 1;
		$collect_phone = isset( $settings['reg_collect_phone'] ) ? (int) $settings['reg_collect_phone'] : 1;

		$first_name = '';
		$last_name  = '';
		$phone      = '';

		if ( $collect_name ) {
			$first_name = isset( $_POST['ap_first_name'] ) ? sanitize_text_field( $_POST['ap_first_name'] ) : '';
			$last_name  = isset( $_POST['ap_last_name'] ) ? sanitize_text_field( $_POST['ap_last_name'] ) : '';
			if ( empty( $first_name ) || empty( $last_name ) ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'First and Last Name fields are required.' ) ) );
				exit;
			}
		}

		if ( $collect_phone ) {
			$phone = isset( $_POST['ap_phone'] ) ? sanitize_text_field( $_POST['ap_phone'] ) : '';
			if ( empty( $phone ) ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Phone Number field is required.' ) ) );
				exit;
			}
		}

		// Throttle signup attempts per IP, so the form can't be used at scale to probe which emails have accounts.
		if ( PressPaywall_Paywall::throttle_exceeded( 'register_attempt', 20 ) ) {
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Too many attempts. Please try again later.' ) ) );
			exit;
		}
		PressPaywall_Paywall::throttle_hit( 'register_attempt', HOUR_IN_SECONDS );

		// Create user
		$user_id = wp_create_user( $username, $pass, $email );

		if ( is_wp_error( $user_id ) ) {
			$message = ( 'existing_user_email' === $user_id->get_error_code() )
				? 'We couldn\'t create a new account with that email. If you already have one, please sign in.'
				: wp_strip_all_tags( $user_id->get_error_message() );
			wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( $message ) ) );
			exit;
		}

		// Throwaway-account protection: the registered-reader allowance unlocks once the email is confirmed.
		PressPaywall_Paywall::start_email_confirmation( $user_id );

		// Update User Names
		wp_update_user( array( 
			'ID'           => $user_id, 
			'first_name'   => $first_name,
			'last_name'    => $last_name,
			'display_name' => ! empty( $first_name ) ? $first_name . ' ' . $last_name : $username 
		) );

		if ( $collect_phone ) {
			update_user_meta( $user_id, '_presspaywall_phone', $phone );
		}

		// Set default notifications preferences
		$default_prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
		update_user_meta( $user_id, '_presspaywall_notification_prefs', $default_prefs );

		// Process B2C setup
		if ( $type === 'b2c' ) {
			$plan_tier = isset( $_POST['ap_b2c_tier'] ) ? sanitize_key( $_POST['ap_b2c_tier'] ) : 'monthly';
			update_user_meta( $user_id, '_presspaywall_plan_tier', $plan_tier );

			// Save selected currency
			$selected_currency = PressPaywall_Geo::currency_locked() ? PressPaywall_Geo::currency() : ( isset( $_POST['ap_currency'] ) ? sanitize_text_field( $_POST['ap_currency'] ) : 'USD' );
			update_user_meta( $user_id, '_presspaywall_billing_currency', $selected_currency );

			// Track conversion source post
			$src_post_id = isset( $_POST['ap_src'] ) ? (int) $_POST['ap_src'] : 0;
			if ( $src_post_id ) {
				update_user_meta( $user_id, '_presspaywall_reg_src_post', $src_post_id );
				
				$stats = get_option( 'presspaywall_article_conversions', array() );
				if ( ! isset( $stats[ $src_post_id ] ) ) {
					$stats[ $src_post_id ] = array(
						'title'         => get_post_field( 'post_title', $src_post_id ),
						'registrations' => 0,
						'subscriptions' => 0,
					);
				}
				$stats[ $src_post_id ]['registrations']++;
				update_option( 'presspaywall_article_conversions', $stats );
			}

			// Track discount link registration
			$coupon = isset( $_COOKIE['ap_discount_code'] ) ? sanitize_text_field( $_COOKIE['ap_discount_code'] ) : '';
			if ( ! empty( $coupon ) ) {
				update_user_meta( $user_id, '_presspaywall_discount_code', $coupon );
				$ap_discounts = get_option( 'presspaywall_discounts', array() );
				if ( is_array( $ap_discounts ) && isset( $ap_discounts[ strtoupper( $coupon ) ] ) ) {
					PressPaywall_Counters::increment( 'discount', strtoupper( $coupon ), 'registrations' );
				}
			}

			// Auto log-in
			$creds                  = array();
			$creds['user_login']    = $username;
			$creds['user_password'] = $pass;
			$creds['remember']      = true;
			wp_signon( $creds, false );

			// Redirect back to signup page with registration_success=1 to show welcome modal
			$signup_page_id = $this->find_page_with_shortcode( 'presspaywall_signup' );
			$redirect = $signup_page_id ? get_permalink( $signup_page_id ) : home_url( '/signup' );
			if ( $src_post_id ) {
				$redirect = add_query_arg( 'ap_src', $src_post_id, $redirect );
			}
			$redirect = add_query_arg( 'registration_success', '1', $redirect );
			wp_safe_redirect( $redirect );
			exit;
		}

		// Process B2B setup
		if ( $type === 'corporate' || $type === 'b2b' ) {
			$company   = isset( $_POST['ap_company'] ) ? sanitize_text_field( $_POST['ap_company'] ) : '';
			$job_title = isset( $_POST['ap_job_title'] ) ? sanitize_text_field( $_POST['ap_job_title'] ) : '';
			update_user_meta( $user_id, '_presspaywall_company', $company );
			update_user_meta( $user_id, '_presspaywall_job_title', $job_title );

			$raw_domains = isset( $_POST['ap_b2b_domains'] ) ? sanitize_text_field( $_POST['ap_b2b_domains'] ) : '';
			$seats       = isset( $_POST['ap_b2b_seats'] ) ? (int) $_POST['ap_b2b_seats'] : 1;

			// Record the corporate request only. B2B admin rights, seats and access are granted
			// after a verified payment from the "Upgrade Account" tab.
			PressPaywall_Gateways::save_pending_b2b( $user_id, $company, $raw_domains, $seats );

			// Save selected currency
			$selected_currency = PressPaywall_Geo::currency_locked() ? PressPaywall_Geo::currency() : PressPaywall_Gateways::normalize_currency( isset( $_POST['ap_currency'] ) ? $_POST['ap_currency'] : '' );
			update_user_meta( $user_id, '_presspaywall_billing_currency', $selected_currency ? $selected_currency : 'USD' );

			// Track conversion source post
			$src_post_id = isset( $_POST['ap_src'] ) ? (int) $_POST['ap_src'] : 0;
			if ( $src_post_id ) {
				update_user_meta( $user_id, '_presspaywall_reg_src_post', $src_post_id );
				
				$stats = get_option( 'presspaywall_article_conversions', array() );
				if ( ! isset( $stats[ $src_post_id ] ) ) {
					$stats[ $src_post_id ] = array(
						'title'         => get_post_field( 'post_title', $src_post_id ),
						'registrations' => 0,
						'subscriptions' => 0,
					);
				}
				$stats[ $src_post_id ]['registrations']++;
				update_option( 'presspaywall_article_conversions', $stats );
			}

			// Track discount link registration
			$coupon = isset( $_COOKIE['ap_discount_code'] ) ? sanitize_text_field( $_COOKIE['ap_discount_code'] ) : '';
			if ( ! empty( $coupon ) ) {
				update_user_meta( $user_id, '_presspaywall_discount_code', $coupon );
				$ap_discounts = get_option( 'presspaywall_discounts', array() );
				if ( is_array( $ap_discounts ) && isset( $ap_discounts[ strtoupper( $coupon ) ] ) ) {
					PressPaywall_Counters::increment( 'discount', strtoupper( $coupon ), 'registrations' );
				}
			}

			// Auto log-in
			$creds                  = array();
			$creds['user_login']    = $username;
			$creds['user_password'] = $pass;
			$creds['remember']      = true;
			wp_signon( $creds, false );

			// Redirect back to signup page with registration_success=1 to show welcome modal
			$signup_page_id = $this->find_page_with_shortcode( 'presspaywall_signup' );
			$redirect = $signup_page_id ? get_permalink( $signup_page_id ) : home_url( '/signup' );
			if ( $src_post_id ) {
				$redirect = add_query_arg( 'ap_src', $src_post_id, $redirect );
			}
			$redirect = add_query_arg( 'registration_success', '1', $redirect );
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * ACTION: Process standard profile details changes (Pass and email toggles).
	 */
	public function process_profile_forms() {
		if ( empty( $_POST['ap_action'] ) || ! is_user_logged_in() ) {
			return;
		}

		$user_id = get_current_user_id();

		// 1. Process notifications toggles save
		if ( $_POST['ap_action'] === 'update_preferences' ) {
			check_admin_referer( 'ap_prefs_nonce', 'ap_nonce' );

			$prefs = array(
				'welcome'     => isset( $_POST['pref_welcome'] ) ? 1 : 0,
				'reminder'    => isset( $_POST['pref_reminder'] ) ? 1 : 0,
				'b2b_invites' => isset( $_POST['pref_invites'] ) ? 1 : 0,
			);

			update_user_meta( $user_id, '_presspaywall_notification_prefs', $prefs );

			wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Notification preferences saved successfully.' ) ) . '#notifications' );
			exit;
		}

		// 2. Process Change Password
		if ( $_POST['ap_action'] === 'change_password' ) {
			check_admin_referer( 'ap_pwd_nonce', 'ap_nonce' );

			$old_pass = $_POST['ap_old_password'];
			$new_pass = $_POST['ap_new_password'];
			$conf_pass = $_POST['ap_confirm_new_password'];

			$user = get_userdata( $user_id );

			if ( ! wp_check_password( $old_pass, $user->user_pass, $user->ID ) ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'The current password you provided is incorrect.' ) ) . '#security' );
				exit;
			}

			if ( strlen( $new_pass ) < 8 ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Your new password must be at least 8 characters long.' ) ) . '#security' );
				exit;
			}

			if ( $new_pass !== $conf_pass ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'New password fields do not match.' ) ) . '#security' );
				exit;
			}

			// Update password
			wp_set_password( $new_pass, $user_id );
			delete_user_meta( $user_id, '_presspaywall_force_password_change' );

			// Re-login user to preserve session
			$creds                  = array();
			$creds['user_login']    = $user->user_login;
			$creds['user_password'] = $new_pass;
			$creds['remember']      = true;
			wp_signon( $creds, false );

			wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Your password has been changed successfully.' ) ) . '#security' );
			exit;
		}

		// 3. Process Stripe checkout session redirect
		if ( $_POST['ap_action'] === 'stripe_checkout' ) {
			check_admin_referer( 'ap_stripe_nonce', 'ap_nonce' );

			$plan_tier = isset( $_POST['ap_plan_tier'] ) ? sanitize_key( $_POST['ap_plan_tier'] ) : 'monthly';
			$currency  = isset( $_POST['ap_currency'] ) ? strtoupper( sanitize_key( $_POST['ap_currency'] ) ) : '';
			if ( PressPaywall_Geo::currency_locked() ) {
				$currency = PressPaywall_Geo::currency(); // Geo-pricing decides, not the form.
			}
			if ( in_array( $currency, array( 'USD', 'NGN' ) ) ) {
				update_user_meta( $user_id, '_presspaywall_billing_currency', $currency );
			}

			// Coupon from the checkout form, falling back to a tracked discount link
			$coupon = isset( $_POST['ap_coupon_code'] ) ? sanitize_text_field( $_POST['ap_coupon_code'] ) : '';
			if ( '' === $coupon && isset( $_COOKIE['ap_discount_code'] ) ) {
				$coupon = sanitize_text_field( $_COOKIE['ap_discount_code'] );
			}

			if ( $plan_tier === 'b2b' ) {
				// Pending request only: admin rights and seats are granted by the verified Stripe webhook.
				PressPaywall_Gateways::save_pending_b2b(
					$user_id,
					isset( $_POST['ap_company'] ) ? sanitize_text_field( $_POST['ap_company'] ) : '',
					isset( $_POST['ap_b2b_domains'] ) ? sanitize_text_field( $_POST['ap_b2b_domains'] ) : '',
					isset( $_POST['ap_b2b_seats'] ) ? (int) $_POST['ap_b2b_seats'] : 1
				);
			}

			$gateways = new PressPaywall_Gateways();
			$url      = $gateways->process_stripe_checkout( $user_id, $plan_tier, $coupon );

			if ( is_wp_error( $url ) ) {
				$b2b_role   = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
				$b2b_parent = get_user_meta( $user_id, '_presspaywall_b2b_parent', true );
				$tab        = ( empty( $b2b_role ) && empty( $b2b_parent ) ) ? 'upgrade-account' : 'subscribe';
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( $url->get_error_message() ) ) . '#' . $tab );
				exit;
			}

			// Send the buyer to Stripe's hosted checkout page
			wp_redirect( $url );
			exit;
		}

		// Mock Upgrade action handler — development only (see PressPaywall_Gateways::mock_payments_enabled()).
		if ( $_POST['ap_action'] === 'mock_upgrade' ) {
			check_admin_referer( 'ap_mock_upgrade_nonce', 'ap_nonce' );

			if ( ! PressPaywall_Gateways::mock_payments_enabled() ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Online payments are not available yet. Please contact the site administrator.' ) ) );
				exit;
			}

			$plan_tier = isset( $_POST['ap_plan_tier'] ) ? sanitize_key( $_POST['ap_plan_tier'] ) : 'monthly';
			$currency  = PressPaywall_Gateways::normalize_currency( isset( $_POST['ap_currency'] ) ? $_POST['ap_currency'] : '' );
			if ( '' === $currency ) {
				$currency = PressPaywall_Gateways::normalize_currency( get_user_meta( $user_id, '_presspaywall_billing_currency', true ) ) ?: 'USD';
			}

			if ( $plan_tier === 'b2b' ) {
				PressPaywall_Gateways::save_pending_b2b(
					$user_id,
					isset( $_POST['ap_company'] ) ? sanitize_text_field( $_POST['ap_company'] ) : '',
					isset( $_POST['ap_b2b_domains'] ) ? sanitize_text_field( $_POST['ap_b2b_domains'] ) : '',
					isset( $_POST['ap_b2b_seats'] ) ? (int) $_POST['ap_b2b_seats'] : 1
				);
			}

			$coupon = isset( $_POST['ap_coupon_code'] ) ? sanitize_text_field( $_POST['ap_coupon_code'] ) : '';
			$seats  = ( $plan_tier === 'b2b' ) ? PressPaywall_Gateways::get_requested_b2b_seats( $user_id ) : 0;
			$quote  = PressPaywall_Gateways::get_plan_quote( $user_id, $plan_tier, $currency, $coupon, $seats );

			if ( is_wp_error( $quote ) ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( $quote->get_error_message() ) ) );
				exit;
			}

			PressPaywall_Gateways::complete_purchase( $user_id, $quote, 'mock', 'mock_sub_' . uniqid() );

			wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Your account has been successfully upgraded!' ) ) . '#overview' );
			exit;
		}

		// 4. Process Profile Info Update
		if ( $_POST['ap_action'] === 'update_profile_info' ) {
			check_admin_referer( 'ap_profile_info_nonce', 'ap_nonce' );

			$first_name = isset( $_POST['first_name'] ) ? sanitize_text_field( $_POST['first_name'] ) : '';
			$last_name  = isset( $_POST['last_name'] ) ? sanitize_text_field( $_POST['last_name'] ) : '';
			$phone      = isset( $_POST['user_phone'] ) ? sanitize_text_field( $_POST['user_phone'] ) : '';
			
			// Update core WP user fields
			wp_update_user( array(
				'ID'         => $user_id,
				'first_name' => $first_name,
				'last_name'  => $last_name,
				'display_name' => trim( $first_name . ' ' . $last_name ) ?: get_userdata( $user_id )->user_login
			) );

			// Update custom metadata
			update_user_meta( $user_id, '_presspaywall_phone', $phone );

			// Process mock card details if entered (test mode only)
			$card_number = isset( $_POST['card_number'] ) ? sanitize_text_field( preg_replace( '/\s+/', '', $_POST['card_number'] ) ) : '';
			$card_expiry = isset( $_POST['card_expiry'] ) ? sanitize_text_field( $_POST['card_expiry'] ) : '';

			if ( ! empty( $card_number ) && PressPaywall_Gateways::mock_payments_enabled() ) {
				// Basic brand guessing
				$brand = 'card';
				$first_char = substr( $card_number, 0, 1 );
				if ( $first_char === '4' ) {
					$brand = 'visa';
				} elseif ( $first_char === '5' ) {
					$brand = 'mastercard';
				} elseif ( $first_char === '3' ) {
					$brand = 'amex';
				}

				$last4 = substr( $card_number, -4 );
				update_user_meta( $user_id, '_presspaywall_card_last4', $last4 );
				update_user_meta( $user_id, '_presspaywall_card_brand', $brand );
				
				if ( ! empty( $card_expiry ) ) {
					update_user_meta( $user_id, '_presspaywall_card_expiry', $card_expiry );
				}
			}

			wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Your profile details have been successfully updated.' ) ) . '#personal' );
			exit;
		}

		// 5. Process Subscription Cancellation
		if ( $_POST['ap_action'] === 'cancel_subscription' ) {
			check_admin_referer( 'ap_cancel_nonce', 'ap_nonce' );

			$gateway         = get_user_meta( $user_id, '_presspaywall_subscription_gateway', true );
			$subscription_id = get_user_meta( $user_id, '_presspaywall_subscription_id', true );

			if ( $gateway === 'stripe' && ! empty( $subscription_id ) && strpos( $subscription_id, 'str_one_time_' ) === false ) {
				$settings = get_option( 'presspaywall_settings', array() );
				$sec_key  = isset( $settings['stripe_secret_key'] ) ? trim( $settings['stripe_secret_key'] ) : '';
				if ( ! empty( $sec_key ) ) {
					wp_remote_post(
						'https://api.stripe.com/v1/subscriptions/' . urlencode( $subscription_id ),
						array(
							'headers' => array(
								'Authorization' => 'Bearer ' . $sec_key,
							),
							'method'  => 'DELETE',
							'timeout' => 15,
						)
					);
				}
			}

			// Update local subscription status to cancelled
			update_user_meta( $user_id, '_presspaywall_subscription_status', 'cancelled' );

			wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Your subscription auto-renewal was successfully cancelled. Access remains active until expiration.' ) ) . '#overview' );
			exit;
		}

		// 6. Process Stripe Billing Portal Redirect
		if ( $_POST['ap_action'] === 'stripe_portal' ) {
			check_admin_referer( 'ap_stripe_portal_nonce', 'ap_nonce' );

			$gateways = new PressPaywall_Gateways();
			$url      = $gateways->process_stripe_portal( $user_id );

			if ( is_wp_error( $url ) ) {
				wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( $url->get_error_message() ) ) );
				exit;
			} else {
				wp_redirect( $url );
				exit;
			}
		}
	}

	/**
	 * ACTION: Process B2B corporate settings adjustments.
	 */
	public function process_b2b_forms() {
		// Verify logged in corporate admin
		if ( ! is_user_logged_in() ) {
			return;
		}

		$user_id  = get_current_user_id();
		$b2b_role = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
		if ( $b2b_role !== 'admin' ) {
			return;
		}

		$b2b = new PressPaywall_B2B();

		// Standard POST handlers
		if ( ! empty( $_POST['ap_action'] ) ) {

			// 1. Add corporate domain whitelist
			if ( $_POST['ap_action'] === 'add_b2b_domain' ) {
				check_admin_referer( 'ap_b2b_domain_nonce', 'ap_nonce' );

				$new_domain = strtolower( trim( sanitize_text_field( $_POST['ap_domain'] ) ) );
				if ( empty( $new_domain ) ) {
					wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Domain cannot be empty.' ) ) );
					exit;
				}

				// Admins may only whitelist their own organisation's domain (that of their account email).
				if ( ! PressPaywall_B2B::is_domain_allowed_for_admin( $user_id, $new_domain ) ) {
					wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'You can only whitelist your own company domain (the one in your account email) or its subdomains. Contact support to add other domains.' ) ) );
					exit;
				}

				$domains = get_user_meta( $user_id, '_presspaywall_b2b_domains', true );
				if ( ! is_array( $domains ) ) {
					$domains = array();
				}

				if ( ! in_array( $new_domain, $domains ) ) {
					$domains[] = $new_domain;
					update_user_meta( $user_id, '_presspaywall_b2b_domains', $domains );
				}

				wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Domain ' . $new_domain . ' added to whitelist.' ) ) );
				exit;
			}

			// 2. Invite Corporate Team Member
			if ( $_POST['ap_action'] === 'invite_b2b_member' ) {
				check_admin_referer( 'ap_b2b_invite_nonce', 'ap_nonce' );

				$invite_email = sanitize_email( $_POST['ap_invite_email'] );
				$status       = $b2b->invite_member( $user_id, $invite_email );

				if ( is_wp_error( $status ) ) {
					wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( $status->get_error_message() ) ) );
					exit;
				}

				wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( 'Invitation successfully dispatched to ' . $invite_email ) ) );
				exit;
			}

			// 2b. Bulk CSV Invite
			if ( $_POST['ap_action'] === 'bulk_upload_b2b' ) {
				check_admin_referer( 'ap_b2b_bulk_nonce', 'ap_nonce' );

				if ( empty( $_FILES['ap_b2b_csv'] ) || $_FILES['ap_b2b_csv']['error'] !== UPLOAD_ERR_OK ) {
					wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'CSV upload failed. Please try again.' ) ) );
					exit;
				}

				$tmp_file = $_FILES['ap_b2b_csv']['tmp_name'];
				$handle   = fopen( $tmp_file, 'r' );
				if ( ! $handle ) {
					wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'Unable to read the uploaded file.' ) ) );
					exit;
				}

				$emails = array();
				$header_checked = false;
				$email_col_idx  = -1;

				while ( ( $row = fgetcsv( $handle ) ) !== false ) {
					if ( empty( $row ) ) {
						continue;
					}

					// Clean empty cells
					$row = array_map( 'trim', $row );

					if ( ! $header_checked ) {
						$header_checked = true;
						
						// Try to find an "email" column header (case-insensitive)
						foreach ( $row as $idx => $cell ) {
							$cell_lower = strtolower( $cell );
							if ( $cell_lower === 'email' || $cell_lower === 'e-mail' || $cell_lower === 'email address' || $cell_lower === 'email_address' ) {
								$email_col_idx = $idx;
								break;
							}
						}

						// If we found a column matching header, skip this header row
						if ( $email_col_idx !== -1 ) {
							continue;
						}

						// If no header found, check if first cell is a valid email
						if ( is_email( $row[0] ) ) {
							$email_col_idx = 0;
						} else {
							// Otherwise scan the columns of the first row to find the first valid email cell
							foreach ( $row as $idx => $cell ) {
								if ( is_email( $cell ) ) {
									$email_col_idx = $idx;
									break;
								}
							}
						}

						// If still not found, default to first column (index 0)
						if ( $email_col_idx === -1 ) {
							$email_col_idx = 0;
						}
					}

					if ( isset( $row[ $email_col_idx ] ) ) {
						$email = strtolower( trim( $row[ $email_col_idx ] ) );
						if ( ! empty( $email ) ) {
							$emails[] = $email;
						}
					}
				}
				fclose( $handle );

				if ( empty( $emails ) ) {
					wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( 'No email addresses found in the CSV.' ) ) );
					exit;
				}

				// Fetch current members & invites for validation
				$seats_limit = PressPaywall_B2B::get_seat_limit( $user_id );

				$success_count = 0;
				$skipped_count = 0;
				$failed_limit  = 0;
				$failed_format = 0;

				foreach ( $emails as $email ) {
					$email = sanitize_email( $email );
					if ( empty( $email ) || ! is_email( $email ) ) {
						$failed_format++;
						continue;
					}

					// Check if already active member
					$is_member = false;
					$members   = $b2b->get_team_members( $user_id );
					foreach ( $members as $m ) {
						if ( strtolower( $m->user_email ) === $email ) {
							$is_member = true;
							break;
						}
					}

					// Check if already invited
					$invites = get_user_meta( $user_id, '_presspaywall_b2b_invites', true );
					if ( ! is_array( $invites ) ) {
						$invites = array();
					}
					$is_invited = in_array( $email, $invites );

					if ( $is_member || $is_invited ) {
						$skipped_count++;
						continue;
					}

					// Enforce seat limits
					if ( ( count( $members ) + count( $invites ) ) >= $seats_limit ) {
						$failed_limit++;
						continue;
					}

					// Invite member
					$status = $b2b->invite_member( $user_id, $email );
					if ( is_wp_error( $status ) ) {
						if ( $status->get_error_code() === 'seat_limit_exceeded' ) {
							$failed_limit++;
						} else {
							$failed_format++;
						}
					} else {
						$success_count++;
					}
				}

				// Construct detailed message
				$msg_parts = array();
				if ( $success_count > 0 ) {
					$msg_parts[] = sprintf( '%d successfully invited', $success_count );
				}
				if ( $skipped_count > 0 ) {
					$msg_parts[] = sprintf( '%d skipped (already member/invited)', $skipped_count );
				}
				if ( $failed_limit > 0 ) {
					$msg_parts[] = sprintf( '%d failed due to seat limits', $failed_limit );
				}
				if ( $failed_format > 0 ) {
					$msg_parts[] = sprintf( '%d failed due to invalid format', $failed_format );
				}

				$msg_text = 'Bulk invite processed: ' . implode( ', ', $msg_parts ) . '.';
				
				if ( $success_count > 0 ) {
					wp_safe_redirect( add_query_arg( 'ap_msg', rawurlencode( $msg_text ) ) );
				} else {
					wp_safe_redirect( add_query_arg( 'ap_error', rawurlencode( $msg_text ) ) );
				}
				exit;
			}
		}

		// Standard GET removal handlers
		if ( ! empty( $_GET['ap_action'] ) ) {

			// 3. Remove corporate domain whitelist
			if ( $_GET['ap_action'] === 'remove_b2b_domain' && isset( $_GET['domain'] ) ) {
				check_admin_referer( 'ap_b2b_domain_remove_nonce', 'ap_nonce' );

				$domain  = strtolower( trim( sanitize_text_field( $_GET['domain'] ) ) );
				$domains = get_user_meta( $user_id, '_presspaywall_b2b_domains', true );

				if ( is_array( $domains ) ) {
					$key = array_search( $domain, $domains );
					if ( $key !== false ) {
						unset( $domains[ $key ] );
						update_user_meta( $user_id, '_presspaywall_b2b_domains', array_values( $domains ) );
					}
				}

				// Clean redirect
				$clean = remove_query_arg( array( 'ap_action', 'domain', 'ap_nonce' ) );
				$clean = add_query_arg( 'ap_msg', rawurlencode( 'Domain successfully removed from whitelist.' ), $clean );
				wp_safe_redirect( $clean );
				exit;
			}

			// 4. Remove active corporate team member
			if ( $_GET['ap_action'] === 'remove_b2b_member' && isset( $_GET['member_id'] ) ) {
				check_admin_referer( 'ap_b2b_member_remove_nonce', 'ap_nonce' );

				$member_id = (int) $_GET['member_id'];
				$success   = $b2b->remove_member( $user_id, $member_id );

				$clean = remove_query_arg( array( 'ap_action', 'member_id', 'ap_nonce' ) );
				if ( $success ) {
					$clean = add_query_arg( 'ap_msg', rawurlencode( 'Member user account successfully deleted and removed from plan.' ), $clean );
				} else {
					$clean = add_query_arg( 'ap_error', rawurlencode( 'Failed to remove member. Verify authorization credentials.' ), $clean );
				}
				wp_safe_redirect( $clean );
				exit;
			}

			// 5. Cancel pending corporate invite
			if ( $_GET['ap_action'] === 'remove_b2b_invite' && isset( $_GET['invite_email'] ) ) {
				check_admin_referer( 'ap_b2b_invite_remove_nonce', 'ap_nonce' );

				$pending_email = sanitize_email( $_GET['invite_email'] );
				$b2b->remove_invite_record( $user_id, $pending_email );

				$clean = remove_query_arg( array( 'ap_action', 'invite_email', 'ap_nonce' ) );
				$clean = add_query_arg( 'ap_msg', rawurlencode( 'Invitation revoked successfully.' ), $clean );
				wp_safe_redirect( $clean );
				exit;
			}
		}
	}

	/**
	 * Find a page ID containing a specific shortcode.
	 */
	private function find_page_with_shortcode( $shortcode ) {
		global $wpdb;
		$query = $wpdb->prepare(
			"SELECT ID FROM $wpdb->posts WHERE post_content LIKE %s AND post_status = 'publish' AND post_type = 'page' LIMIT 1",
			'%' . $shortcode . '%'
		);
		return (int) $wpdb->get_var( $query );
	}

	/**
	 * RENDER: [presspaywall_pricing]
	 * Stunning, side-by-side or separate B2C and B2B pricing plan grid.
	 */
	/**
	 * Whether corporate/B2B plans are offered on the frontend ("Show corporate / B2B plans" setting).
	 * Hiding them only affects what new readers see; existing B2B accounts keep working.
	 */
	public static function b2b_plans_visible() {
		$settings = get_option( 'presspaywall_settings', array() );
		return ! isset( $settings['show_b2b_plans'] ) || (int) $settings['show_b2b_plans'] === 1;
	}

	public function render_pricing_shortcode( $atts ) {
		$args = shortcode_atts( array(
			'type' => 'both', // b2c, b2b, both
		), $atts );

		$settings = get_option( 'presspaywall_settings', array() );

		// Load B2C configurations
		// Visitor's currency: geo-priced (Nigeria NGN, elsewhere USD) when enabled, else the site default.
		$b2c_currency = PressPaywall_Geo::currency( $settings );
		$b2c_symbol   = esc_html( PressPaywall_Geo::symbol( $b2c_currency ) );
		
		$b2c_title    = isset( $settings['b2c_plan_title'] ) ? esc_html( $settings['b2c_plan_title'] ) : 'Individual Premium';
		$b2c_desc     = isset( $settings['b2c_plan_desc'] ) ? esc_html( $settings['b2c_plan_desc'] ) : 'Unlock unlimited bypass access to all metered content.';
		$b2c_feats    = isset( $settings['b2c_plan_features'] ) ? $settings['b2c_plan_features'] : '';
		$b2c_cta      = isset( $settings['b2c_plan_cta'] ) ? esc_html( $settings['b2c_plan_cta'] ) : 'Upgrade Now';

		// Load B2C multi-tier configurations
		$b2c_price_monthly    = isset( $settings['b2c_price_monthly'] ) ? (float) $settings['b2c_price_monthly'] : 9.99;
		$b2c_price_quarterly  = isset( $settings['b2c_price_quarterly'] ) ? (float) $settings['b2c_price_quarterly'] : 24.99;
		$b2c_price_biannually = isset( $settings['b2c_price_biannually'] ) ? (float) $settings['b2c_price_biannually'] : 30.00;
		$b2c_price_annually   = isset( $settings['b2c_price_annually'] ) ? (float) $settings['b2c_price_annually'] : 50.00;
		$b2c_price_lifetime   = isset( $settings['b2c_price_lifetime'] ) ? (float) $settings['b2c_price_lifetime'] : 199.99;

		$b2c_enable_monthly    = isset( $settings['b2c_enable_monthly'] ) ? (int) $settings['b2c_enable_monthly'] : 1;
		$b2c_enable_quarterly  = isset( $settings['b2c_enable_quarterly'] ) ? (int) $settings['b2c_enable_quarterly'] : 1;
		$b2c_enable_biannually = isset( $settings['b2c_enable_biannually'] ) ? (int) $settings['b2c_enable_biannually'] : 1;
		$b2c_enable_annually   = isset( $settings['b2c_enable_annually'] ) ? (int) $settings['b2c_enable_annually'] : 1;
		$b2c_enable_lifetime   = isset( $settings['b2c_enable_lifetime'] ) ? (int) $settings['b2c_enable_lifetime'] : 1;

		$enabled_tiers = array();
		if ( $b2c_enable_monthly ) {
			$enabled_tiers['monthly'] = array( 'label' => 'Monthly', 'price' => $b2c_price_monthly );
		}
		if ( $b2c_enable_quarterly ) {
			$enabled_tiers['quarterly'] = array( 'label' => 'Quarterly', 'price' => $b2c_price_quarterly );
		}
		if ( $b2c_enable_biannually ) {
			$enabled_tiers['biannually'] = array( 'label' => 'Bi-Annually', 'price' => $b2c_price_biannually );
		}
		if ( $b2c_enable_annually ) {
			$enabled_tiers['annually'] = array( 'label' => 'Annually', 'price' => $b2c_price_annually );
		}
		if ( $b2c_enable_lifetime ) {
			$enabled_tiers['lifetime'] = array( 'label' => 'Lifetime', 'price' => $b2c_price_lifetime );
		}

		if ( empty( $enabled_tiers ) ) {
			$enabled_tiers['monthly'] = array( 'label' => 'Monthly', 'price' => 9.99 );
		}

		$tier_keys     = array_keys( $enabled_tiers );
		$default_tier  = in_array( 'monthly', $tier_keys ) ? 'monthly' : $tier_keys[0];
		$default_price = $enabled_tiers[ $default_tier ]['price'];
		if ( 'NGN' === $b2c_currency && isset( $settings[ 'b2c_ngn_price_' . $default_tier ] ) ) {
			$default_price = (float) $settings[ 'b2c_ngn_price_' . $default_tier ];
		}

		// Load B2B configurations
		$b2b_price    = isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 50.00;
		$b2b_cycle    = isset( $settings['b2b_plan_cycle'] ) ? $settings['b2b_plan_cycle'] : 'monthly';
		$b2b_title    = isset( $settings['b2b_plan_title'] ) ? esc_html( $settings['b2b_plan_title'] ) : 'Enterprise Corporate';
		$b2b_desc     = isset( $settings['b2b_plan_desc'] ) ? esc_html( $settings['b2b_plan_desc'] ) : 'Sleek organizational bypass access with whitelisted domains.';
		$b2b_feats    = isset( $settings['b2b_plan_features'] ) ? $settings['b2b_plan_features'] : '';
		$b2b_cta      = isset( $settings['b2b_plan_cta'] ) ? esc_html( $settings['b2b_plan_cta'] ) : 'Register Organization';

		$stripe_pub   = isset( $settings['stripe_publishable_key'] ) ? trim( $settings['stripe_publishable_key'] ) : '';
		$paypal_cid   = isset( $settings['paypal_client_id'] ) ? trim( $settings['paypal_client_id'] ) : '';
		if ( 'NGN' === PressPaywall_Geo::currency( $settings ) ) {
			$paypal_cid = ''; // PayPal does not support Naira.
		}
		$paystack_pub = isset( $settings['paystack_public_key'] ) ? trim( $settings['paystack_public_key'] ) : '';
		$paystack_on  = isset( $settings['paystack_enabled'] ) ? (int) $settings['paystack_enabled'] : 0;
		$flw_pub      = isset( $settings['flutterwave_public_key'] ) ? trim( $settings['flutterwave_public_key'] ) : '';
		$flw_on       = isset( $settings['flutterwave_enabled'] ) ? (int) $settings['flutterwave_enabled'] : 0;
		if ( PressPaywall_Geo::currency_locked() ) {
			// The visitor's currency is fixed, so only render the gateway that takes it.
			$ap_route_cur = PressPaywall_Geo::currency( $settings );
			if ( ! PressPaywall_Gateways::gateway_allowed_for_currency( 'stripe', $ap_route_cur, $settings ) ) {
				$stripe_pub = '';
			}
			if ( ! PressPaywall_Gateways::gateway_allowed_for_currency( 'paypal', $ap_route_cur, $settings ) ) {
				$paypal_cid = '';
			}
			if ( ! PressPaywall_Gateways::gateway_allowed_for_currency( 'paystack', $ap_route_cur, $settings ) ) {
				$paystack_on = 0;
			}
			if ( ! PressPaywall_Gateways::gateway_allowed_for_currency( 'flutterwave', $ap_route_cur, $settings ) ) {
				$flw_on = 0;
			}
		}

		$user_id      = get_current_user_id();
		$is_premium   = false;
		$b2b_role     = '';
		$b2b_parent   = '';
		$expire_date  = '';

		if ( is_user_logged_in() ) {
			$expire_date = get_user_meta( $user_id, '_presspaywall_expire_date', true );
			$b2b_parent  = get_user_meta( $user_id, '_presspaywall_b2b_parent', true );
			$b2b_role    = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
			
			if ( ( ! empty( $expire_date ) && $expire_date > time() ) || $b2b_role === 'admin' || ! empty( $b2b_parent ) ) {
				$is_premium = true;
			}
		}

		$signup_url = home_url( '/signup' );
		$signup_page_id = $this->find_page_with_shortcode( 'presspaywall_signup' );
		if ( $signup_page_id ) {
			$signup_url = get_permalink( $signup_page_id );
		}

		ob_start();
		?>
		<div class="presspaywall-pricing-grid-wrap type-<?php echo esc_attr( $args['type'] ); ?>">
			
			<?php if ( $args['type'] === 'both' || $args['type'] === 'b2c' ) : ?>
				<!-- B2C Individual Pricing Plan Card -->
				<div class="presspaywall-profile-card profile-checkout-card ap-pricing-card b2c-pricing-card">
					<div class="ap-card-badge">B2C Reader</div>
					<h4><?php echo $b2c_title; ?></h4>
					<p class="section-desc"><?php echo $b2c_desc; ?></p>

					<!-- Currency Switcher (locked to the visitor's currency when geo-pricing is on) -->
					<?php $ap_saved_currency = PressPaywall_Geo::currency_locked() ? $b2c_currency : get_user_meta( $user_id, '_presspaywall_billing_currency', true ); ?>
					<div class="presspaywall-currency-switcher" style="margin-bottom: 15px; text-align: center;<?php echo PressPaywall_Geo::currency_locked() ? ' display:none;' : ''; ?>">
						<label for="ap_pricing_currency_select" style="font-weight: 600; font-size: 12px; color: #475569; margin-right: 8px;">Currency:</label>
						<select id="ap_pricing_currency_select" name="ap_pricing_currency" data-saved="<?php echo esc_attr( $ap_saved_currency ); ?>"<?php echo PressPaywall_Geo::currency_locked() ? ' data-locked="1"' : ''; ?> style="padding: 6px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-family: inherit; font-size: 13px; font-weight: 600; color: #0f172a; cursor: pointer; outline: none; background-color: #ffffff;">
							<?php if ( ! PressPaywall_Geo::currency_locked() || 'USD' === $b2c_currency ) : ?><option value="USD" <?php selected( $ap_saved_currency, 'USD' ); ?>>USD ($)</option><?php endif; ?>
							<?php if ( ! PressPaywall_Geo::currency_locked() || 'NGN' === $b2c_currency ) : ?><option value="NGN" <?php selected( $ap_saved_currency, 'NGN' ); ?>>NGN (₦)</option><?php endif; ?>
						</select>
					</div>

					<!-- Dynamic Billing Tier Selector pills -->
					<div class="ap-tier-selector-wrap" style="margin: 20px 0; display: flex; flex-wrap: wrap; gap: 4px; justify-content: center; background: #f1f5f9; padding: 4px; border-radius: 10px;">
						<?php foreach ( $enabled_tiers as $tkey => $tinfo ) : 
							$price_usd = $tinfo['price'];
							$price_ngn = isset( $settings[ 'b2c_ngn_price_' . $tkey ] ) ? $settings[ 'b2c_ngn_price_' . $tkey ] : $price_usd * 800;
							?>
							<button type="button" class="ap-tier-pill <?php echo ( $tkey === $default_tier ) ? 'active' : ''; ?>" 
									data-tier="<?php echo esc_attr( $tkey ); ?>" 
									data-price-usd="<?php echo esc_attr( number_format( $price_usd, 2, '.', '' ) ); ?>"
									data-price-ngn="<?php echo esc_attr( number_format( $price_ngn, 2, '.', '' ) ); ?>"
									data-price="<?php echo esc_attr( number_format( $price_usd, 2, '.', '' ) ); ?>"
									data-desc="/ <?php echo esc_attr( $tinfo['label'] ); ?>"
									style="flex-grow: 1; border: none; background: none; font-family: 'Outfit', sans-serif; font-size: 11px; font-weight: 600; padding: 8px 10px; border-radius: 8px; cursor: pointer; color: #475569; transition: all 0.2s ease;">
								<?php echo esc_html( $tinfo['label'] ); ?>
							</button>
						<?php endforeach; ?>
					</div>
					
					<div class="checkout-pricing-box">
						<span class="price-amount" id="b2c-price-amount"><?php echo $b2c_symbol . number_format( $default_price, 2 ); ?></span>
						<span class="price-cycle" id="b2c-price-cycle">/ <?php echo ucfirst( $default_tier ); ?></span>
					</div>

					<input type="hidden" id="ap_selected_tier" name="ap_selected_tier" value="<?php echo esc_attr( $default_tier ); ?>">
					<input type="hidden" id="ap_selected_price" name="ap_selected_price" value="<?php echo esc_attr( number_format( $default_price, 2, '.', '' ) ); ?>">

					<?php echo $this->get_features_list_html( $b2c_feats ); ?>
					
					<div class="ap-discount-code-checkout-wrap" style="margin-top: 15px; padding: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; text-align: left; margin-bottom: 15px;">
						<label style="display: block; font-size: 11px; font-weight: 700; color: #475569; margin-bottom: 5px; text-transform: uppercase;">Have a Promo Code?</label>
						<div style="display: flex; gap: 8px;">
							<input type="text" id="ap_coupon_code_input" placeholder="e.g. SUMMER20" value="<?php echo esc_attr( isset( $_COOKIE['ap_discount_code'] ) ? $_COOKIE['ap_discount_code'] : '' ); ?>" style="flex-grow: 1; padding: 8px; font-size: 13px; border: 1px solid #cbd5e1; border-radius: 8px; font-family: 'Outfit', sans-serif; text-transform: uppercase;">
							<button type="button" id="ap_apply_coupon_btn" style="background: #2563eb; color: #fff; border: none; padding: 8px 12px; font-size: 12px; font-weight: 600; border-radius: 8px; cursor: pointer; font-family: 'Outfit', sans-serif; transition: background 0.2s;">Apply</button>
						</div>
						<div id="ap_coupon_message" style="margin-top: 5px; font-size: 11px; display: none;"></div>
					</div>

					<div class="checkout-gateways-container" style="margin-top: 20px;">
						<?php if ( $is_premium ) : ?>
							<div class="ap-active-plan-status" style="text-align: center; padding: 12px; background: rgba(34, 197, 94, 0.08); border: 1px solid rgba(34, 197, 94, 0.2); border-radius: 8px; color: #22c55e; font-weight: 600; font-size: 13px;">
								✓ Your Plan is Currently Active
							</div>
						<?php elseif ( is_user_logged_in() ) : ?>
							<?php if ( ! empty( $stripe_pub ) ) : ?>
								<form action="" method="post" data-ap-gateway="stripe" style="margin-bottom: 12px;">
									<?php wp_nonce_field( 'ap_stripe_nonce', 'ap_nonce' ); ?>
									<input type="hidden" name="ap_action" value="stripe_checkout">
									<input type="hidden" class="ap-form-selected-tier" name="ap_plan_tier" value="<?php echo esc_attr( $default_tier ); ?>">
									<input type="hidden" class="ap-form-selected-currency" name="ap_currency" value="<?php echo esc_attr( $b2c_currency ); ?>">
									<input type="hidden" class="ap-form-coupon-code" name="ap_coupon_code" value="<?php echo esc_attr( isset( $_COOKIE['ap_discount_code'] ) ? $_COOKIE['ap_discount_code'] : '' ); ?>">
									<button type="submit" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block"><?php echo $b2c_cta; ?> (Card)</button>
								</form>
							<?php endif; ?>

							<?php if ( empty( $stripe_pub ) && empty( $paypal_cid ) && PressPaywall_Gateways::mock_payments_enabled() ) : ?>
								<form action="" method="post" style="margin-bottom: 12px;">
									<?php wp_nonce_field( 'ap_mock_upgrade_nonce', 'ap_nonce' ); ?>
									<input type="hidden" name="ap_action" value="mock_upgrade">
									<input type="hidden" class="ap-form-selected-tier" name="ap_plan_tier" value="<?php echo esc_attr( $default_tier ); ?>">
									<input type="hidden" class="ap-form-selected-currency" name="ap_currency" value="<?php echo esc_attr( $b2c_currency ); ?>">
									<input type="hidden" class="ap-form-coupon-code" name="ap_coupon_code" value="<?php echo esc_attr( isset( $_COOKIE['ap_discount_code'] ) ? $_COOKIE['ap_discount_code'] : '' ); ?>">
									<button type="submit" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block">Activate Plan (Mock Integration)</button>
								</form>
							<?php endif; ?>
							
							<?php if ( ! empty( $paypal_cid ) ) : ?>
								<div id="presspaywall-paypal-button-container" data-ap-gateway="paypal" style="margin-top: 10px;"></div>
								<script src="https://www.paypal.com/sdk/js?client-id=<?php echo esc_attr( $paypal_cid ); ?>&currency=<?php echo esc_attr( $b2c_currency ); ?>"></script>
								<script>
									jQuery(document).ready(function($) {
										if (typeof paypal !== 'undefined') {
											paypal.Buttons({
												createOrder: function(data, actions) {
													var currency = $('#ap_pricing_currency_select').length > 0 ? $('#ap_pricing_currency_select').val() : '<?php echo esc_js( $b2c_currency ); ?>';
													return presspaywallStartPayment('paypal', $('#ap_selected_tier').val() || 'monthly', ($('#ap_coupon_code_input').val() || '').trim(), currency).then(function(pp) {
														return actions.order.create({
															purchase_units: [{
																custom_id: pp.reference,
																amount: { value: pp.amount.toFixed(2), currency_code: pp.currency }
															}]
														});
													}, function(msg) { alert(msg); throw new Error(msg); });
												},
												onApprove: function(data, actions) {
													return actions.order.capture().then(function(details) {
														var selectedTier = $('#ap_selected_tier').val() || 'monthly';
														$.ajax({
															url: presspaywall_vars.ajax_url,
															type: 'POST',
															data: {
																action: 'presspaywall_paypal_complete',
																order_id: data.orderID,
																plan_tier: selectedTier,
																coupon: $('#ap_coupon_code_input').val() ? $('#ap_coupon_code_input').val().trim() : '',
																nonce: presspaywall_vars.nonce
															},
															success: function(response) {
																if (response.success) {
																	window.location.href = (response.data && response.data.redirect) ? response.data.redirect : window.location.pathname + '?ap_msg=' + encodeURIComponent('Payment successful! Your account is upgraded.');
																} else {
																	alert('Payment validation failed: ' + response.data.message);
																}
															}
														});
													});
												}
											}).render('#presspaywall-paypal-button-container');
										}
									});
								</script>
							<?php endif; ?>

							<?php if ( ! empty( $paystack_pub ) && $paystack_on ) : ?>
								<div data-ap-gateway="paystack" style="margin-top: 10px; margin-bottom: 10px;">
									<button type="button" id="presspaywall-paystack-btn" class="presspaywall-btn presspaywall-btn-block" style="background: #09a5db; color: #fff; border: none; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; transition: background 0.2s;"><?php echo $b2c_cta; ?> via Paystack</button>
								</div>
								<script src="https://js.paystack.co/v1/inline.js"></script>
							<?php endif; ?>

							<?php if ( ! empty( $flw_pub ) && $flw_on ) : ?>
								<div data-ap-gateway="flutterwave" style="margin-top: 10px; margin-bottom: 10px;">
									<button type="button" id="presspaywall-flutterwave-btn" class="presspaywall-btn presspaywall-btn-block" style="background: #f5a623; color: #fff; border: none; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; transition: background 0.2s;"><?php echo $b2c_cta; ?> via Flutterwave</button>
								</div>
								<script src="https://checkout.flutterwave.com/v3.js"></script>
							<?php endif; ?>

							<?php $ap_addon_shown = false; ?>
							<?php
							// Add-on gateways (Monnify, Squad, Zest, ...) draw their own button through presspaywall_checkout_button.
							foreach ( PressPaywall_Gateways::addon_gateways( $settings ) as $ap_gw => $ap_info ) :
								if ( ! $ap_info['configured'] || ( PressPaywall_Geo::currency_locked() && ! PressPaywall_Gateways::gateway_allowed_for_currency( $ap_gw, PressPaywall_Geo::currency( $settings ), $settings ) ) ) {
									continue;
								}
								$ap_addon_shown = true;
								?>
								<div data-ap-gateway="<?php echo esc_attr( $ap_gw ); ?>" style="margin-top: 10px; margin-bottom: 10px;">
									<?php do_action( 'presspaywall_checkout_button', $ap_gw, array( 'context' => 'b2c', 'label' => $b2c_cta, 'currency' => $b2c_currency ) ); ?>
								</div>
							<?php endforeach; ?>

							<?php if ( empty( $stripe_pub ) && empty( $paypal_cid ) && ! ( ! empty( $paystack_pub ) && $paystack_on ) && ! ( ! empty( $flw_pub ) && $flw_on ) && ! $ap_addon_shown && ! PressPaywall_Gateways::mock_payments_enabled() ) : ?>
								<p class="presspaywall-no-gateway" style="text-align: center; font-size: 13px; color: #64748b; margin: 10px 0;">Online payment in <?php echo esc_html( 'NGN' === $b2c_currency ? 'Naira' : 'US dollars' ); ?> isn't available right now. Please try again later or contact us.</p>
							<?php endif; ?>

							<?php if ( ( ! empty( $paystack_pub ) && $paystack_on ) || ( ! empty( $flw_pub ) && $flw_on ) ) : ?>
								<script>
									jQuery(document).ready(function($) {
										// Paystack Payment Button Click
										$('#presspaywall-paystack-btn').on('click', function(e) {
											e.preventDefault();
											var selectedTier = $('#ap_selected_tier').val() || 'monthly';
											var selectedPrice = parseFloat($('#ap_selected_price').val() || '9.99');
											var userEmail = '<?php echo esc_js( wp_get_current_user() ? wp_get_current_user()->user_email : "" ); ?>';
											
											if (!userEmail) {
												alert('Please sign in or register to complete payment.');
												return;
											}

											var currency = $('#ap_pricing_currency_select').length > 0 ? $('#ap_pricing_currency_select').val() : '<?php echo esc_js( $b2c_currency ); ?>';
											var amountInKobo = Math.round(selectedPrice * 100);

											presspaywallStartPayment('paystack', selectedTier, ($('#ap_coupon_code_input').val() || '').trim(), currency).then(function(pp) {
												var handler = PaystackPop.setup({
													key: '<?php echo esc_js( $paystack_pub ); ?>',
													email: userEmail,
													amount: Math.round(pp.amount * 100),
													currency: pp.currency,
													ref: pp.reference,
													callback: function(response) {
														$.ajax({
															url: presspaywall_vars.ajax_url,
															type: 'POST',
															data: {
																action: 'presspaywall_paystack_complete',
																reference: response.reference,
																plan_tier: selectedTier,
																coupon: $('#ap_coupon_code_input').val() ? $('#ap_coupon_code_input').val().trim() : '',
																currency: currency,
																nonce: presspaywall_vars.nonce
															},
															success: function(res) {
																if (res.success) {
																	window.location.href = (res.data && res.data.redirect) ? res.data.redirect : window.location.pathname + '?ap_msg=' + encodeURIComponent('Payment successful via Paystack! Your subscription is active.');
																} else {
																	alert('Paystack verification failed: ' + res.data.message);
																}
															}
														});
													},
													onClose: function() {
														alert('Payment window closed.');
													}
												});
												handler.openIframe();
											}, function(msg) { alert(msg); });
										});

										// Flutterwave Payment Button Click
										$('#presspaywall-flutterwave-btn').on('click', function(e) {
											e.preventDefault();
											var selectedTier = $('#ap_selected_tier').val() || 'monthly';
											var selectedPrice = parseFloat($('#ap_selected_price').val() || '9.99');
											var userEmail = '<?php echo esc_js( wp_get_current_user() ? wp_get_current_user()->user_email : "" ); ?>';
											var userName = '<?php echo esc_js( wp_get_current_user() ? wp_get_current_user()->display_name : "" ); ?>';
											
											if (!userEmail) {
												alert('Please sign in or register to complete payment.');
												return;
											}

											var currency = $('#ap_pricing_currency_select').length > 0 ? $('#ap_pricing_currency_select').val() : '<?php echo esc_js( $b2c_currency ); ?>';

											presspaywallStartPayment('flutterwave', selectedTier, ($('#ap_coupon_code_input').val() || '').trim(), currency).then(function(pp) {
												FlutterwaveCheckout({
													public_key: '<?php echo esc_js( $flw_pub ); ?>',
													tx_ref: pp.reference,
													amount: pp.amount,
													currency: pp.currency,
													payment_options: 'card, banktransfer, ussd',
													customer: {
														email: userEmail,
														name: userName
													},
													callback: function(response) {
														$.ajax({
															url: presspaywall_vars.ajax_url,
															type: 'POST',
															data: {
																action: 'presspaywall_flutterwave_complete',
																transaction_id: response.transaction_id || response.tx_ref,
																plan_tier: selectedTier,
																coupon: $('#ap_coupon_code_input').val() ? $('#ap_coupon_code_input').val().trim() : '',
																currency: currency,
																nonce: presspaywall_vars.nonce
															},
															success: function(res) {
																if (res.success) {
																	window.location.href = (res.data && res.data.redirect) ? res.data.redirect : window.location.pathname + '?ap_msg=' + encodeURIComponent('Payment successful via Flutterwave! Your subscription is active.');
																} else {
																	alert('Flutterwave verification failed: ' + res.data.message);
																}
															}
														});
													},
													onClose: function() {
														alert('Payment window closed.');
													}
												});
											}, function(msg) { alert(msg); });
										});
									});
								</script>
							<?php endif; ?>
						<?php else : ?>
							<a href="<?php echo esc_url( add_query_arg( 'action', 'register', $signup_url ) ); ?>" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block">Sign Up to Subscribe</a>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( ( $args['type'] === 'both' || $args['type'] === 'b2b' ) && self::b2b_plans_visible() ) : ?>
				<!-- B2B Enterprise Pricing Plan Card -->
				<div class="presspaywall-profile-card profile-checkout-card ap-pricing-card b2b-pricing-card">
					<div class="ap-card-badge" style="background: rgba(99, 102, 241, 0.08); color: #6366f1; border-color: rgba(99, 102, 241, 0.15);">B2B Teams</div>
					<h4><?php echo $b2b_title; ?></h4>
					<p class="section-desc"><?php echo $b2b_desc; ?></p>
					
					<div class="checkout-pricing-box" style="background: rgba(99, 102, 241, 0.04); border-color: rgba(99, 102, 241, 0.25);">
						<span class="price-amount" id="b2b-price-amount" style="color: #6366f1;" data-price-usd="<?php echo esc_attr( $b2b_price ); ?>" data-price-ngn="<?php echo esc_attr( isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 50000.0 ); ?>"><?php echo $b2c_symbol . number_format( ( 'NGN' === strtoupper( $b2c_currency ) && isset( $settings['b2b_ngn_plan_price'] ) ) ? (float) $settings['b2b_ngn_plan_price'] : ( 'NGN' === strtoupper( $b2c_currency ) ? 50000.0 : $b2b_price ), 2 ); ?></span>
						<span class="price-cycle">/ <?php echo ucfirst( $b2b_cycle ); ?></span>
					</div>

					<?php echo $this->get_features_list_html( $b2b_feats ); ?>

					<div class="checkout-gateways-container" style="margin-top: 20px;">
						<?php if ( is_user_logged_in() && $b2b_role === 'admin' ) : ?>
							<div class="ap-active-plan-status" style="text-align: center; padding: 12px; background: rgba(99, 102, 241, 0.08); border: 1px solid rgba(99, 102, 241, 0.2); border-radius: 8px; color: #6366f1; font-weight: 600; font-size: 13px;">
								✓ Corporate Subscription Managed
							</div>
						<?php else : ?>
							<a href="<?php echo esc_url( add_query_arg( 'ap_account_type', 'b2b', $signup_url ) ); ?>" class="presspaywall-btn presspaywall-btn-primary presspaywall-btn-block" style="background: linear-gradient(135deg, #6366f1, #4f46e5) !important; color: #ffffff !important; box-shadow: 0 4px 12px rgba(99, 102, 241, 0.2) !important;"><?php echo $b2b_cta; ?></a>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>

		</div>

		<?php if ( $args['type'] === 'both' ) : ?>
			<!-- Premium Comparative Plan Grid Matrix -->
			<div class="ap-comparison-matrix-wrap" style="margin-top: 50px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 25px; box-shadow: 0 10px 25px rgba(0,0,0,0.02); max-width: 900px; margin-left: auto; margin-right: auto; width: 100%;">
				<h4 style="text-align: center; margin: 0 0 20px 0; font-size: 16px; font-weight: 700; color: #0f172a;">Plan Benefits Comparison</h4>
				<div style="overflow-x: auto;">
					<table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13px;">
						<thead>
							<tr style="border-bottom: 2px solid #e2e8f0; color: #0f172a; font-weight: 600;">
								<th style="padding: 12px 8px;">Feature / Benefit</th>
								<th style="padding: 12px 8px; text-align: center;">Individual (B2C)</th>
								<th style="padding: 12px 8px; text-align: center;">Corporate Teams (B2B)</th>
							</tr>
						</thead>
						<tbody>
							<tr style="border-bottom: 1px solid #f1f5f9;">
								<td style="padding: 12px 8px; font-weight: 500; color: #334155;">Premium Post Unlock</td>
								<td style="padding: 12px 8px; text-align: center; color: #22c55e; font-weight: 600;">✓ Yes (Unlimited)</td>
								<td style="padding: 12px 8px; text-align: center; color: #22c55e; font-weight: 600;">✓ Yes (Unlimited)</td>
							</tr>
							<tr style="border-bottom: 1px solid #f1f5f9;">
								<td style="padding: 12px 8px; font-weight: 500; color: #334155;">Whitelisted Email Domains</td>
								<td style="padding: 12px 8px; text-align: center; color: #94a3b8;">✕ Individual Only</td>
								<td style="padding: 12px 8px; text-align: center; color: #22c55e; font-weight: 600;">✓ Yes (Automatic whitelist)</td>
							</tr>
							<tr style="border-bottom: 1px solid #f1f5f9;">
								<td style="padding: 12px 8px; font-weight: 500; color: #334155;">Bulk Team Invites</td>
								<td style="padding: 12px 8px; text-align: center; color: #94a3b8;">✕ Individual Only</td>
								<td style="padding: 12px 8px; text-align: center; color: #22c55e; font-weight: 600;">✓ Yes (Invites portal)</td>
							</tr>
							<tr style="border-bottom: 1px solid #f1f5f9;">
								<td style="padding: 12px 8px; font-weight: 500; color: #334155;">Notification Customization</td>
								<td style="padding: 12px 8px; text-align: center; color: #22c55e; font-weight: 600;">✓ Yes</td>
								<td style="padding: 12px 8px; text-align: center; color: #22c55e; font-weight: 600;">✓ Yes</td>
							</tr>
							<tr style="border-bottom: 1px solid #f1f5f9;">
								<td style="padding: 12px 8px; font-weight: 500; color: #334155;">Self-Service Group Portal</td>
								<td style="padding: 12px 8px; text-align: center; color: #94a3b8;">✕ No</td>
								<td style="padding: 12px 8px; text-align: center; color: #22c55e; font-weight: 600;">✓ Yes</td>
							</tr>
						</tbody>
					</table>
				</div>
			</div>
		<?php endif; ?>

		<?php
		return ob_get_clean();
	}

	/**
	 * Render feature list checkmarks dynamically from a newline-separated textarea string.
	 */
	public function get_features_list_html( $features_str ) {
		if ( empty( $features_str ) ) {
			return '';
		}
		$lines = explode( "\n", str_replace( "\r", '', $features_str ) );
		$html  = '<ul class="ap-plan-features" style="list-style: none; padding: 0; margin: 20px 0 10px 0; text-align: left;">';
		foreach ( $lines as $line ) {
			$trimmed = trim( $line );
			if ( ! empty( $trimmed ) ) {
				$html .= '<li style="display: flex; align-items: center; gap: 8px; margin-bottom: 10px; font-size: 13px; color: #475569;">';
				$html .= '<svg class="ap-checkmark-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3" style="width: 15px; height: 15px; color: var(--ap-accent-color, #2563eb); flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>';
				$html .= '<span>' . esc_html( $trimmed ) . '</span>';
				$html .= '</li>';
			}
		}
		$html .= '</ul>';
		return $html;
	}

	/**
	 * Filter navigation menu items dynamically.
	 * Hides login/signup for logged-in users, and profile/b2b/pricing for logged-out users.
	 * Adds a "Logout" submenu under "My Account".
	 */
	public function filter_nav_menu_items( $items, $menu, $args ) {
		if ( is_admin() && ! ( isset( $_REQUEST['action'] ) && $_REQUEST['action'] === 'presspaywall_run_verification_v2' ) ) {
			return $items;
		}

		$is_logged_in = is_user_logged_in();
		$slugs_to_remove = array();
		
		if ( $is_logged_in ) {
			// Logged in: hide Login, Sign Up, B2B Dashboard, Pricing Plans
			$slugs_to_remove = array( 'login', 'signup', 'b2b-dashboard', 'pricing' );
		} else {
			// Logged out: hide My Account (profile), B2B Dashboard, Pricing Plans
			$slugs_to_remove = array( 'profile', 'b2b-dashboard', 'pricing' );
		}

		$filtered = array();
		$my_account_item = null;
		
		// Filter out items
		foreach ( $items as $item ) {
			$remove = false;
			$slug = '';
			if ( $item->object === 'page' ) {
				$page = get_post( $item->object_id );
				if ( $page ) {
					$slug = $page->post_name;
				}
			} else {
				// Parse slug from URL if it's a custom link
				$slug = trim( parse_url( $item->url, PHP_URL_PATH ), '/' );
			}
			
			if ( in_array( $slug, $slugs_to_remove, true ) ) {
				$remove = true;
			}
			
			if ( ! $remove ) {
				$filtered[] = $item;
				if ( $slug === 'profile' ) {
					$my_account_item = $item;
				}
			}
		}

		// If logged in and My Account item is present, inject Logout as sub-menu item
		if ( $is_logged_in && $my_account_item ) {
			$logout_item = new stdClass();
			$logout_item->ID = 999999;
			$logout_item->db_id = 999999;
			$logout_item->title = 'Log Out';
			$logout_item->url = wp_logout_url( home_url() );
			$logout_item->menu_item_parent = $my_account_item->ID;
			$logout_item->object = 'custom';
			$logout_item->type = 'custom';
			$logout_item->classes = array( 'menu-item', 'menu-item-type-custom', 'menu-item-object-custom', 'ap-logout-submenu' );
			$logout_item->menu_order = count( $filtered ) + 1;
			$logout_item->description = '';
			$logout_item->target = '';
			$logout_item->attr_title = '';
			$logout_item->xfn = '';
			
			$filtered[] = $logout_item;
		}

		return $filtered;
	}

	/**
	 * Filter get_pages to match the navigation menu dynamic hide/show states.
	 */
	public function filter_get_pages( $pages, $args ) {
		if ( is_admin() && ! ( isset( $_REQUEST['action'] ) && $_REQUEST['action'] === 'presspaywall_run_verification_v2' ) ) {
			return $pages;
		}
		
		$is_logged_in = is_user_logged_in();
		$slugs_to_remove = array();
		
		if ( $is_logged_in ) {
			$slugs_to_remove = array( 'login', 'signup', 'b2b-dashboard', 'pricing' );
		} else {
			$slugs_to_remove = array( 'profile', 'b2b-dashboard', 'pricing' );
		}
		
		$filtered = array();
		foreach ( $pages as $page ) {
			if ( ! in_array( $page->post_name, $slugs_to_remove, true ) ) {
				$filtered[] = $page;
			}
		}
		return $filtered;
	}

	/**
	 * Redirect logged-in B2B corporate admins visiting the frontend dashboard to their backend portal.
	 */
	public function redirect_frontend_b2b_dashboard() {
		if ( ! is_admin() && is_user_logged_in() ) {
			$user_id = get_current_user_id();
			$b2b_role = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
			if ( $b2b_role === 'admin' ) {
				$b2b_page_id = $this->find_page_with_shortcode( 'presspaywall_b2b' );
				if ( $b2b_page_id && is_page( $b2b_page_id ) ) {
					wp_safe_redirect( admin_url( 'admin.php?page=presspaywall-b2b-dashboard' ) );
					exit;
				}
			}
		}
	}

	/**
	 * Log out user and redirect to home if they visit the virtual logout page.
	 */
	public function handle_virtual_logout_redirect() {
		if ( is_page( 'logout' ) || is_page( 'profile/logout' ) || ( is_singular( 'page' ) && get_post_field( 'post_name' ) === 'logout' ) ) {
			wp_logout();
			wp_safe_redirect( home_url() );
			exit;
		}
	}

	/**
	 * Enforce password change for users who have the force password change flag set.
	 */
	public function enforce_password_change() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		$user_id = get_current_user_id();
		$force_change = get_user_meta( $user_id, '_presspaywall_force_password_change', true );

		if ( ! $force_change ) {
			return;
		}

		// Allow processing the change password post request itself, or logging out
		if ( isset( $_POST['ap_action'] ) && $_POST['ap_action'] === 'change_password' ) {
			return;
		}
		
		if ( isset( $_GET['action'] ) && $_GET['action'] === 'logout' ) {
			return;
		}

		// Find the My Account page ID
		$profile_page_id = $this->find_page_with_shortcode( 'presspaywall_profile' );
		if ( ! $profile_page_id ) {
			return;
		}

		// Check if we are already on the My Account page
		if ( is_page( $profile_page_id ) ) {
			return;
		}

		// Otherwise, redirect to My Account with a query param force_pw=1 and hash #security
		$redirect_url = add_query_arg( array(
			'ap_error' => rawurlencode( 'You must change your password before you can browse the site.' ),
			'force_pw' => 1
		), get_permalink( $profile_page_id ) ) . '#security';

		wp_safe_redirect( $redirect_url );
		exit;
	}

}
