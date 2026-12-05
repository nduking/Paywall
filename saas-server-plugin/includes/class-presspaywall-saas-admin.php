<?php
/**
 * SaaS License Server Admin Coordinator.
 * Handles manual key generation, status overrides, and launches the standalone dashboard.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_SaaS_Admin {

	/**
	 * Initialize admin hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_saas_menu' ) );
		add_action( 'admin_init', array( $this, 'process_admin_actions' ) );
	}

	/**
	 * Register the SaaS Server menu.
	 */
	public function add_saas_menu() {
		add_menu_page(
			'PressPaywall SaaS',
			'PressPaywall SaaS',
			'manage_options',
			'presspaywall-saas',
			array( $this, 'render_saas_dashboard' ),
			'dashicons-cloud-saved',
			84
		);
	}

	/**
	 * Render the server dashboard in WP-Admin.
	 */
	public function render_saas_dashboard() {
		$licenses = PressPaywall_SaaS_DB::get_all_licenses();
		$success  = isset( $_GET['success_msg'] ) ? sanitize_text_field( $_GET['success_msg'] ) : '';
		$error    = isset( $_GET['error_msg'] ) ? sanitize_text_field( $_GET['error_msg'] ) : '';
		?>
		<div class="wrap" style="max-width:1200px;">
			<h1 style="font-family:'Outfit', sans-serif; font-weight:700; margin-bottom:20px;">PressPaywall SaaS Central Server</h1>
			
			<?php if ( ! empty( $success ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $success ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $error ) ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<!-- 1. Standalone App Link Header Card -->
			<div style="background:#0f172a; color:#fff; padding:30px; border-radius:12px; margin-bottom:30px; box-shadow:0 10px 15px -3px rgba(0,0,0,0.1);">
				<div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:20px;">
					<div>
						<h2 style="color:#fff; margin-top:0; font-family:'Outfit', sans-serif; font-size:24px; font-weight:600;">Standalone Super Admin Control Center</h2>
						<p style="color:#94a3b8; font-size:14px; max-width:650px; margin-bottom:0;">
							Open the premium standalone dashboard page. Featuring beautiful dark-theme interfaces, real-time activation telemetry charts, API latency monitors, and billing stats.
						</p>
					</div>
					<a href="<?php echo esc_url( PRESSPAYWALL_SAAS_SERVER_URL . 'saas-dashboard/index.html' ); ?>" target="_blank" class="button button-primary" style="background:#2563eb; border-color:#2563eb; color:#fff; font-weight:600; padding:6px 20px; height:auto; line-height:2.2; border-radius:6px; font-size:14px;">Launch Dashboard Portal 🔌</a>
				</div>
			</div>

			<!-- Dashboard admin token: the standalone dashboard sends it as a Bearer token for admin-only APIs -->
			<?php
			$new_token = get_transient( 'presspaywall_saas_new_admin_token_' . get_current_user_id() );
			if ( $new_token ) {
				delete_transient( 'presspaywall_saas_new_admin_token_' . get_current_user_id() );
			}
			$has_token = (bool) get_option( PressPaywall_SaaS_Server::ADMIN_TOKEN_OPTION );
			?>
			<div style="background:#fff; border:1px solid #e2e8f0; padding:20px; border-radius:12px; margin-bottom:30px;">
				<h2 style="margin-top:0;">Dashboard Admin Token</h2>
				<p style="color:#475569; max-width:760px;">
					The standalone dashboard needs this token to list all tickets and post support replies.
					Paste it into the dashboard's "SaaS Access Token" field. It is shown once; generating a new one revokes the old one.
				</p>
				<?php if ( $new_token ) : ?>
					<p><code style="font-size:14px; padding:6px 10px; display:inline-block; user-select:all;"><?php echo esc_html( $new_token ); ?></code></p>
					<p style="color:#b45309;"><strong>Copy it now.</strong> It won't be shown again.</p>
				<?php elseif ( $has_token ) : ?>
					<p style="color:#16a34a;">A token is active.</p>
				<?php else : ?>
					<p style="color:#b45309;">No token yet: the dashboard can't post replies until you generate one.</p>
				<?php endif; ?>
				<form method="post" style="margin:0;">
					<?php wp_nonce_field( 'saas_token_nonce' ); ?>
					<input type="hidden" name="saas_action" value="regenerate_admin_token">
					<button type="submit" class="button" onclick="return <?php echo $has_token ? "confirm('This revokes the current token. Continue?')" : 'true'; ?>;"><?php echo $has_token ? 'Regenerate token' : 'Generate token'; ?></button>
				</form>
			</div>

			<div style="display:grid; grid-template-columns: 2fr 1fr; gap:30px;">
				
				<!-- Left Column: Licenses Directory List -->
				<div>
					<div class="card" style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
						<h2 style="margin-top:0; font-family:'Outfit', sans-serif; font-size:18px; font-weight:600; border-bottom:1px solid #f1f5f9; padding-bottom:10px;">Licenses Directory</h2>
						
						<table class="wp-list-table widefat fixed striped" style="border:none; font-size:13px;">
							<thead>
								<tr>
									<th>License Key</th>
									<th>Plan Tier</th>
									<th>Linked Domain</th>
									<th>Owner Email</th>
									<th>Status</th>
									<th>Actions</th>
								</tr>
							</thead>
							<tbody>
								<?php if ( empty( $licenses ) ) : ?>
									<tr><td colspan="6" style="text-align:center; font-style:italic; padding:20px;">No license keys generated. Use the form on the right to create one.</td></tr>
								<?php else : ?>
									<?php foreach ( $licenses as $lic ) : ?>
										<tr>
											<td><code style="font-family:monospace; font-weight:600; color:#2563eb;"><?php echo esc_html( $lic->license_key ); ?></code></td>
											<td><?php echo esc_html( $lic->plan_tier ); ?></td>
											<td><?php echo $lic->client_domain ? esc_html( $lic->client_domain ) : '<span style="color:#94a3b8; font-style:italic;">Unassigned</span>'; ?></td>
											<td><?php echo esc_html( $lic->owner_email ); ?></td>
											<td>
												<span style="font-weight:600; color:<?php
													if ( $lic->status === 'active' ) echo '#10b981';
													elseif ( $lic->status === 'suspended' ) echo '#ef4444';
													elseif ( $lic->status === 'expired' ) echo '#f59e0b';
													else echo '#64748b';
												?>;"><?php echo esc_html( $lic->status ); ?></span>
											</td>
											<td>
												<a href="<?php echo wp_nonce_url( add_query_arg( array( 'saas_action' => 'toggle_status', 'license_id' => $lic->id ) ), 'saas_action_nonce' ); ?>" class="button button-small"><?php echo $lic->status === 'suspended' ? 'Unsuspend' : 'Suspend'; ?></a>
												<?php if ( ! empty( $lic->client_domain ) ) : ?>
													<a href="<?php echo wp_nonce_url( add_query_arg( array( 'saas_action' => 'reset_activation', 'license_id' => $lic->id ) ), 'saas_action_nonce' ); ?>" class="button button-small" onclick="return confirm('Unbind this key from <?php echo esc_js( $lic->client_domain ); ?>? That site will stop validating until it is activated again.');">Reset activation</a>
												<?php endif; ?>
												<a href="<?php echo wp_nonce_url( add_query_arg( array( 'saas_action' => 'delete_key', 'license_id' => $lic->id ) ), 'saas_action_nonce' ); ?>" class="button button-small button-link-delete" onclick="return confirm('Delete key permanently?');" style="color:#ef4444;">Delete</a>
											</td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</div>

				<!-- Right Column: Issue Key Form -->
				<div>
					<div class="card" style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
						<h2 style="margin-top:0; font-family:'Outfit', sans-serif; font-size:18px; font-weight:600; border-bottom:1px solid #f1f5f9; padding-bottom:10px;">Issue License Key</h2>
						
						<form method="post" action="">
							<?php wp_nonce_field( 'saas_issue_nonce' ); ?>
							<input type="hidden" name="saas_action" value="issue_key">
							
							<p>
								<label for="new_email"><strong>Licensee Email</strong></label><br>
								<input type="email" name="new_email" id="new_email" class="regular-text" style="width:100%;" required placeholder="client@site.com">
							</p>
							
							<p>
								<label for="new_plan"><strong>Plan Tier</strong></label><br>
								<select name="new_plan" id="new_plan" style="width:100%;">
									<option value="Standard SaaS">Standard SaaS - $199/yr</option>
									<option value="Developer SaaS">Developer SaaS - $499/yr</option>
									<option value="Enterprise SaaS">Enterprise SaaS - $999/yr</option>
								</select>
							</p>

							<p>
								<label for="new_duration"><strong>Duration (Days)</strong></label><br>
								<input type="number" name="new_duration" id="new_duration" value="365" min="1" class="small-text" required>
							</p>

							<p style="margin-top:20px;">
								<button type="submit" class="button button-primary" style="width:100%; text-align:center; font-weight:600;">＋ Generate License Key</button>
							</p>
						</form>
					</div>
				</div>

			</div>
		</div>
		<?php
	}

	/**
	 * Process form actions.
	 */
	public function process_admin_actions() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action = isset( $_REQUEST['saas_action'] ) ? sanitize_text_field( $_REQUEST['saas_action'] ) : '';
		if ( empty( $action ) ) {
			return;
		}

		// 1. Issue Key Action
		if ( $action === 'issue_key' ) {
			check_admin_referer( 'saas_issue_nonce' );

			$email    = isset( $_POST['new_email'] ) ? sanitize_email( $_POST['new_email'] ) : '';
			$plan     = isset( $_POST['new_plan'] ) ? sanitize_text_field( $_POST['new_plan'] ) : 'Standard SaaS';
			$duration = isset( $_POST['new_duration'] ) ? (int) $_POST['new_duration'] : 365;

			if ( empty( $email ) ) {
				wp_redirect( add_query_arg( array( 'error_msg' => urlencode( 'Owner email is required.' ) ), admin_url( 'admin.php?page=presspaywall-saas' ) ) );
				exit;
			}

			// Generate Key format AP-XXXX-XXXX-XXXX-XXXX (CSPRNG)
			$key = PressPaywall_SaaS_DB::generate_license_key();

			$result = PressPaywall_SaaS_DB::add_license( $key, $email, $plan, $duration );

			if ( $result ) {
				wp_redirect( add_query_arg( array( 'success_msg' => urlencode( 'License key generated successfully: ' . $key ) ), admin_url( 'admin.php?page=presspaywall-saas' ) ) );
			} else {
				wp_redirect( add_query_arg( array( 'error_msg' => urlencode( 'Database insertion failed.' ) ), admin_url( 'admin.php?page=presspaywall-saas' ) ) );
			}
			exit;
		}

		// 1b. Regenerate the dashboard admin token (plaintext shown once via a short-lived per-user transient)
		if ( $action === 'regenerate_admin_token' ) {
			check_admin_referer( 'saas_token_nonce' );
			$token = PressPaywall_SaaS_Server::regenerate_admin_token();
			set_transient( 'presspaywall_saas_new_admin_token_' . get_current_user_id(), $token, 5 * MINUTE_IN_SECONDS );
			wp_redirect( add_query_arg( array( 'success_msg' => urlencode( 'New dashboard admin token generated.' ) ), admin_url( 'admin.php?page=presspaywall-saas' ) ) );
			exit;
		}

		// 2. Toggle Status Action
		if ( $action === 'toggle_status' ) {
			check_admin_referer( 'saas_action_nonce' );

			$id      = isset( $_GET['license_id'] ) ? (int) $_GET['license_id'] : 0;
			$table   = PressPaywall_SaaS_DB::get_table_name();
			global $wpdb;

			$license = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ) );

			if ( $license ) {
				$new_status = $license->status === 'suspended' ? ( $license->client_domain ? 'active' : 'inactive' ) : 'suspended';
				$wpdb->update( $table, array( 'status' => $new_status ), array( 'id' => $id ) );
				wp_redirect( add_query_arg( array( 'success_msg' => urlencode( 'License status updated to: ' . $new_status ) ), admin_url( 'admin.php?page=presspaywall-saas' ) ) );
			} else {
				wp_redirect( add_query_arg( array( 'error_msg' => urlencode( 'License not found.' ) ), admin_url( 'admin.php?page=presspaywall-saas' ) ) );
			}
			exit;
		}

		// Reset Activation: unbind the key from its site (e.g. the site lost its activation secret).
		if ( $action === 'reset_activation' ) {
			check_admin_referer( 'saas_action_nonce' );

			$id = isset( $_GET['license_id'] ) ? (int) $_GET['license_id'] : 0;
			PressPaywall_SaaS_DB::reset_activation( $id );
			wp_redirect( add_query_arg( array( 'success_msg' => urlencode( 'Activation reset. The key can now be activated on a site again.' ) ), admin_url( 'admin.php?page=presspaywall-saas' ) ) );
			exit;
		}

		// 3. Delete Key Action
		if ( $action === 'delete_key' ) {
			check_admin_referer( 'saas_action_nonce' );

			$id = isset( $_GET['license_id'] ) ? (int) $_GET['license_id'] : 0;
			PressPaywall_SaaS_DB::delete_license( $id );
			wp_redirect( add_query_arg( array( 'success_msg' => urlencode( 'License key deleted permanently.' ) ), admin_url( 'admin.php?page=presspaywall-saas' ) ) );
			exit;
		}
	}
}
