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
		$licenses = AeroPaywall_SaaS_DB::get_all_licenses();
		$success  = isset( $_GET['success_msg'] ) ? sanitize_text_field( $_GET['success_msg'] ) : '';
		$error    = isset( $_GET['error_msg'] ) ? sanitize_text_field( $_GET['error_msg'] ) : '';
		?>
		<div class="wrap" style="max-width:1200px;">
			<h1 style="font-family:'Outfit', sans-serif; font-weight:700; margin-bottom:20px;">AeroPaywall SaaS Central Server</h1>
			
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
					<a href="<?php echo esc_url( AEROPAYWALL_SAAS_SERVER_URL . 'saas-dashboard/index.html' ); ?>" target="_blank" class="button button-primary" style="background:#2563eb; border-color:#2563eb; color:#fff; font-weight:600; padding:6px 20px; height:auto; line-height:2.2; border-radius:6px; font-size:14px;">Launch Dashboard Portal 🔌</a>
				</div>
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
				wp_redirect( add_query_arg( array( 'error_msg' => urlencode( 'Owner email is required.' ) ), admin_url( 'admin.php?page=aeropaywall-saas' ) ) );
				exit;
			}

			// Generate Key format AP-XXXX-XXXX-XXXX-XXXX
			$randHex = function() {
				return str_toUpperCase( substr( md5( uniqid( rand(), true ) ), 0, 4 ) );
			};
			$key = "AP-{$randHex()}-{$randHex()}-{$randHex()}-{$randHex()}";

			$result = AeroPaywall_SaaS_DB::add_license( $key, $email, $plan, $duration );

			if ( $result ) {
				wp_redirect( add_query_arg( array( 'success_msg' => urlencode( 'License key generated successfully: ' . $key ) ), admin_url( 'admin.php?page=aeropaywall-saas' ) ) );
			} else {
				wp_redirect( add_query_arg( array( 'error_msg' => urlencode( 'Database insertion failed.' ) ), admin_url( 'admin.php?page=aeropaywall-saas' ) ) );
			}
			exit;
		}

		// 2. Toggle Status Action
		if ( $action === 'toggle_status' ) {
			check_admin_referer( 'saas_action_nonce' );

			$id      = isset( $_GET['license_id'] ) ? (int) $_GET['license_id'] : 0;
			$table   = AeroPaywall_SaaS_DB::get_table_name();
			global $wpdb;

			$license = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ) );

			if ( $license ) {
				$new_status = $license->status === 'suspended' ? ( $license->client_domain ? 'active' : 'inactive' ) : 'suspended';
				$wpdb->update( $table, array( 'status' => $new_status ), array( 'id' => $id ) );
				wp_redirect( add_query_arg( array( 'success_msg' => urlencode( 'License status updated to: ' . $new_status ) ), admin_url( 'admin.php?page=aeropaywall-saas' ) ) );
			} else {
				wp_redirect( add_query_arg( array( 'error_msg' => urlencode( 'License not found.' ) ), admin_url( 'admin.php?page=aeropaywall-saas' ) ) );
			}
			exit;
		}

		// Reset activation: unbind from its site (e.g. the site was rebuilt and lost its activation token)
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

// Backward compatibility class alias
if ( ! class_exists( 'AeroPaywall_SaaS_Admin' ) ) {
	class_alias( 'PressPaywall_SaaS_Admin', 'AeroPaywall_SaaS_Admin' );
}
