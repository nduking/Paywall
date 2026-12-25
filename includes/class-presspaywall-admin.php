<?php
/**
 * Admin Panel & Settings Dashboard.
 * Integrates WordPress admin pages, creates global settings, and compiles premium dynamic SVG-based analytics dashboards.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_Admin {

	public function init() {
		add_action( 'admin_menu', array( $this, 'add_admin_pages' ) );
		add_action( 'admin_init', array( $this, 'register_settings_options' ) );
		add_action( 'admin_init', array( $this, 'handle_file_downloads' ), 1 );
		add_action( 'wp_dashboard_setup', array( $this, 'register_b2b_dashboard_widget' ) );
	}

	/**
	 * Serve CSV downloads before WordPress prints any admin HTML.
	 *
	 * The export code lives in the page render callbacks, but by the time those run the admin header
	 * and menu have already been sent, so the file could never be delivered (and the CSV landed at
	 * the bottom of a truncated admin page). Download requests are routed here instead; each export
	 * branch sends its own headers and exits, and its nonce/capability checks still apply.
	 */
	public function handle_file_downloads() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 0 !== strpos( $page, 'presspaywall' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$post_action    = isset( $_POST['ap_admin_action'] ) ? sanitize_key( wp_unslash( $_POST['ap_admin_action'] ) ) : '';
		$export_actions = array( 'export_users', 'export_funnel', 'export_top_reads', 'export_channels' );
		$is_export      = in_array( $post_action, $export_actions, true )
			|| ( isset( $_GET['action'] ) && 'export_users' === $_GET['action'] );

		if ( $is_export ) {
			ob_start();
			$this->render_admin_users(); // Its export branches run first and exit.
			ob_end_clean();
			return;
		}

		if ( 'presspaywall-import' === $page && isset( $_GET['download_template'] ) && '1' === $_GET['download_template'] ) {
			ob_start();
			$this->render_admin_import(); // Exits after sending the template.
			ob_end_clean();
		}
	}

	/**
	 * Register the main menu and submenus.
	 */
	public function add_admin_pages() {
		$user_id = get_current_user_id();
		$b2b_role = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
		$is_b2b_admin = ( $b2b_role === 'admin' );
		$is_site_admin = current_user_can( 'manage_options' );

		if ( $is_site_admin ) {
			add_menu_page(
				'PressPaywall',
				'PressPaywall',
				'manage_options',
				'presspaywall',
				array( $this, 'render_admin_dashboard' ),
				'dashicons-lock',
				85
			);

			add_submenu_page(
				'presspaywall',
				'Dashboard',
				'Dashboard',
				'manage_options',
				'presspaywall'
			);

			add_submenu_page(
				'presspaywall',
				'Settings',
				'Settings',
				'manage_options',
				'presspaywall-settings',
				array( $this, 'render_admin_settings' )
			);

			add_submenu_page(
				'presspaywall',
				'User Manager',
				'User Manager',
				'manage_options',
				'presspaywall-users',
				array( $this, 'render_admin_users' )
			);

			add_submenu_page(
				'presspaywall',
				'Migrate Users',
				'Migrate Users',
				'manage_options',
				'presspaywall-import',
				array( $this, 'render_admin_import' )
			);

			add_submenu_page(
				'presspaywall',
				'B2B Corporate Directory',
				'B2B Directory',
				'manage_options',
				'presspaywall-b2b-directory',
				array( $this, 'render_admin_b2b_directory' )
			);
		}

		if ( $is_site_admin ) {
			add_menu_page(
				'B2B Dashboard',
				'B2B Dashboard',
				'manage_options',
				'presspaywall-b2b-dashboard',
				array( $this, 'render_backend_b2b_dashboard' ),
				'dashicons-groups',
				86
			);
		}
	}

	/**
	 * RENDER: Backend B2B Dashboard for Corporate Administrators.
	 */
	public function render_backend_b2b_dashboard() {
		?>
		<div class="wrap presspaywall-admin-wrap" style="background: #ffffff; padding: 30px; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-top: 20px; max-width: 1200px;">
			<?php
			$shortcodes = new PressPaywall_Shortcodes();
			echo $shortcodes->render_b2b_shortcode();
			?>
		</div>
		<?php
	}

	/**
	 * Register default settings group.
	 */
	public function register_settings_options() {
		register_setting( 'presspaywall_options_group', 'presspaywall_settings', array(
			'sanitize_callback' => array( $this, 'preserve_unlisted_settings' ),
		) );
	}

	/**
	 * Settings that live in presspaywall_settings but are not fields of the main settings form
	 * (they are written by the SaaS licence activate/deactivate handlers, or set directly).
	 */
	const SETTINGS_NOT_ON_FORM = array(
		'saas_mode',
		'saas_server_url',
		'saas_license_key',
		'saas_license_status',
		'saas_license_expiry',
		'saas_plan_tier',
	);

	/**
	 * options.php replaces the whole option with the submitted form fields, which wiped the
	 * licence key and server URL on every settings save. Carry those keys over when a save omits them;
	 * code that sets them explicitly (e.g. licence deactivation clearing the key) is unaffected.
	 */
	public function preserve_unlisted_settings( $new ) {
		if ( ! is_array( $new ) ) {
			return $new;
		}
		$old = get_option( 'presspaywall_settings', array() );
		if ( ! is_array( $old ) ) {
			return $new;
		}
		foreach ( self::SETTINGS_NOT_ON_FORM as $key ) {
			if ( ! array_key_exists( $key, $new ) && array_key_exists( $key, $old ) ) {
				$new[ $key ] = $old[ $key ];
			}
		}
		return $new;
	}

	/**
	 * Revenue totals from every buyer's payment history, kept separate per currency (NGN and USD are never
	 * added together). Cached briefly; a new payment clears the cache.
	 *
	 * @return array {
	 *     gross, last30, mrr: array( 'NGN' => float, 'USD' => float ),
	 *     sales: array( gateway => count ), paying_active: int, show_usd: bool
	 * }
	 */
	private function get_revenue_summary() {
		$cached = get_transient( 'presspaywall_revenue_summary' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$now     = time();
		$since30 = $now - 30 * DAY_IN_SECONDS;
		$summary = array(
			'gross'         => array( 'NGN' => 0.0, 'USD' => 0.0 ),
			'last30'        => array( 'NGN' => 0.0, 'USD' => 0.0 ),
			'mrr'           => array( 'NGN' => 0.0, 'USD' => 0.0 ),
			'sales'         => array(),
			'paying_active' => 0,
			'show_usd'      => false,
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT h.user_id, h.meta_value AS history, e.meta_value AS expire
				 FROM {$wpdb->usermeta} h
				 LEFT JOIN {$wpdb->usermeta} e ON e.user_id = h.user_id AND e.meta_key = %s
				 WHERE h.meta_key = %s",
				'_presspaywall_expire_date',
				'_presspaywall_subscription_history'
			)
		);

		foreach ( (array) $rows as $row ) {
			$history = maybe_unserialize( $row->history );
			if ( ! is_array( $history ) ) {
				continue;
			}

			$latest_paid = null;
			foreach ( $history as $entry ) {
				$price = isset( $entry['price'] ) ? (float) $entry['price'] : 0.0;
				if ( $price <= 0 ) {
					continue; // refunds / revocations are logged with a zero price
				}
				$currency = strtoupper( isset( $entry['currency'] ) ? (string) $entry['currency'] : 'USD' );
				if ( ! isset( $summary['gross'][ $currency ] ) ) {
					continue; // only NGN and USD are priced
				}
				$ts = isset( $entry['timestamp'] ) ? (int) $entry['timestamp'] : 0;

				$summary['gross'][ $currency ] += $price;
				if ( $ts >= $since30 ) {
					$summary['last30'][ $currency ] += $price;
				}
				$gateway                      = sanitize_key( isset( $entry['gateway'] ) ? $entry['gateway'] : 'other' );
				$summary['sales'][ $gateway ] = ( isset( $summary['sales'][ $gateway ] ) ? $summary['sales'][ $gateway ] : 0 ) + 1;
				if ( 'USD' === $currency ) {
					$summary['show_usd'] = true;
				}
				if ( null === $latest_paid || $ts >= (int) $latest_paid['timestamp'] ) {
					$latest_paid = array( 'timestamp' => $ts, 'price' => $price, 'currency' => $currency, 'entry' => $entry );
				}
			}

			// Monthly recurring revenue: the latest payment of a reader who still has access, spread over the months it paid for.
			if ( $latest_paid && (int) $row->expire > $now ) {
				$entry  = $latest_paid['entry'];
				$tier   = isset( $entry['plan_tier'] ) ? (string) $entry['plan_tier'] : '';
				$paid_to = isset( $entry['expire_date'] ) ? (int) $entry['expire_date'] : 0;
				$days   = $paid_to > $latest_paid['timestamp'] ? ( $paid_to - $latest_paid['timestamp'] ) / DAY_IN_SECONDS : 30;
				if ( 'lifetime' !== $tier && $days <= 5 * 366 ) {
					$months = max( 1, round( $days / 30.44 ) );
					$summary['mrr'][ $latest_paid['currency'] ] += $latest_paid['price'] / $months;
					$summary['paying_active']++;
				}
			}
		}

		arsort( $summary['sales'] );
		set_transient( 'presspaywall_revenue_summary', $summary, 5 * MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * Format an amount with its currency symbol, e.g. ₦7,999.00 or $9.99.
	 */
	private function format_money( $amount, $currency ) {
		$symbol = ( 'NGN' === $currency ) ? "\u{20A6}" : '$';
		return $symbol . number_format( (float) $amount, 2 );
	}

	/**
	 * Render the unified tab navigation header across all plugin admin screens.
	 */
	private function render_admin_tabs_header( $active_key ) {
		?>
		<div class="presspaywall-admin-header">
			<div class="header-logo-row">
				<span class="logo-badge">Press</span>
				<h1>PressPaywall Management Portal</h1>
			</div>
			<p class="subtitle">Real-time metrics, automated segmentation data, and gatekeepers performance.</p>
		</div>

		<h2 class="nav-tab-wrapper" style="margin-bottom: 25px; border-bottom: 1px solid #cbd5e1; padding-bottom: 0; display: flex; flex-wrap: wrap; gap: 4px;">
			<a href="?page=presspaywall&tab=overview" class="nav-tab <?php echo $active_key === 'overview' ? 'nav-tab-active' : ''; ?>" style="font-weight: 600; margin-left: 0;">Overview & Revenue</a>
			<a href="?page=presspaywall&tab=reading-journeys" class="nav-tab <?php echo $active_key === 'reading-journeys' ? 'nav-tab-active' : ''; ?>" style="font-weight: 600;">Reading History & User Journeys</a>
			<a href="?page=presspaywall&tab=reports" class="nav-tab <?php echo $active_key === 'reports' ? 'nav-tab-active' : ''; ?>" style="font-weight: 600;">Reports & Funnels</a>
			<a href="?page=presspaywall&tab=promotions" class="nav-tab <?php echo $active_key === 'promotions' ? 'nav-tab-active' : ''; ?>" style="font-weight: 600;">Discounts & Promotions</a>
			<a href="?page=presspaywall-settings" class="nav-tab <?php echo $active_key === 'settings' ? 'nav-tab-active' : ''; ?>" style="font-weight: 600;">Settings</a>
			<a href="?page=presspaywall-users" class="nav-tab <?php echo $active_key === 'users' ? 'nav-tab-active' : ''; ?>" style="font-weight: 600;">User Manager</a>
			<a href="?page=presspaywall-import" class="nav-tab <?php echo $active_key === 'import' ? 'nav-tab-active' : ''; ?>" style="font-weight: 600;">Migrate Users</a>
			<a href="?page=presspaywall-b2b-directory" class="nav-tab <?php echo $active_key === 'b2b-directory' ? 'nav-tab-active' : ''; ?>" style="font-weight: 600;">B2B Directory</a>
		</h2>
		<?php
	}

	/**
	 * RENDER: Admin Dashboard with Stats and interactive charts.
	 */
	public function render_admin_dashboard() {
		global $wpdb;

		// Handle reset stats action
		if ( isset( $_POST['ap_reset_promo_stats'] ) && isset( $_POST['ap_reset_promo_nonce'] ) ) {
			if ( wp_verify_nonce( $_POST['ap_reset_promo_nonce'], 'presspaywall_reset_promo_stats' ) ) {
				delete_option( 'presspaywall_promo_stats' );
				echo '<div class="notice notice-success is-dismissible" style="margin-top: 15px;"><p>Promotional modal tracking statistics have been reset successfully.</p></div>';
			}
		}

		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview';

		// 1. Gather stats from UserMeta (Fast index-based counts)
		$total_readers = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->users" );
		
		$casual_count  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s", '_presspaywall_segment', 'casual' ) );
		$engaged_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s", '_presspaywall_segment', 'engaged' ) );
		$power_count   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s", '_presspaywall_segment', 'power' ) );

		// If segments aren't set yet (or user just started), casual represents general readers
		$unsegmented = $total_readers - ( $casual_count + $engaged_count + $power_count );
		$casual_count += $unsegmented;

		$b2b_admins  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s", '_presspaywall_b2b_role', 'admin' ) );
		$b2b_members = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s", '_presspaywall_b2b_role', 'member' ) );

		// Active paid/cron subscribers broken down into segments
		$now = time();
		$three_days_later = $now + ( 3 * DAY_IN_SECONDS );

		$active_subs = (int) $wpdb->get_var( $wpdb->prepare( 
			"SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = '_presspaywall_expire_date' AND CAST(meta_value AS UNSIGNED) > %d", 
			$three_days_later 
		) );

		$expiring_subs = (int) $wpdb->get_var( $wpdb->prepare( 
			"SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = '_presspaywall_expire_date' AND CAST(meta_value AS UNSIGNED) > %d AND CAST(meta_value AS UNSIGNED) <= %d", 
			$now, 
			$three_days_later 
		) );

		$expired_subs = (int) $wpdb->get_var( $wpdb->prepare( 
			"SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = '_presspaywall_expire_date' AND CAST(meta_value AS UNSIGNED) <= %d AND CAST(meta_value AS UNSIGNED) > 0", 
			$now 
		) );

		$total_active = $active_subs + $expiring_subs;

		// Calculate financial numbers (per currency; Naira is the default display currency)
		$revenue = $this->get_revenue_summary();

		// 2. Fetch daily traffic view stats
		$stats = get_option( 'presspaywall_stats', array() );
		ksort( $stats );

		// Compute sums
		$total_views   = 0;
		$total_blocked = 0;
		foreach ( $stats as $day => $data ) {
			$total_views   += isset( $data['views'] ) ? $data['views'] : 0;
			$total_blocked += isset( $data['blocked'] ) ? $data['blocked'] : 0;
		}

		// 7 days data for Chart.js
		$last_7_days = array_slice( $stats, -7, null, true );
		$labels_7d = array();
		$views_7d  = array();
		$blocked_7d = array();
		foreach ( $last_7_days as $day => $d ) {
			$labels_7d[]  = date( 'D (M j)', strtotime( $day ) );
			$views_7d[]   = isset( $d['views'] ) ? (int) $d['views'] : 0;
			$blocked_7d[] = isset( $d['blocked'] ) ? (int) $d['blocked'] : 0;
		}

		// 30 days data for Chart.js
		$last_30_days = array_slice( $stats, -30, null, true );
		$labels_30d = array();
		$views_30d  = array();
		$blocked_30d = array();
		foreach ( $last_30_days as $day => $d ) {
			$labels_30d[]  = date( 'M j', strtotime( $day ) );
			$views_30d[]   = isset( $d['views'] ) ? (int) $d['views'] : 0;
			$blocked_30d[] = isset( $d['blocked'] ) ? (int) $d['blocked'] : 0;
		}

		?>
		<div class="wrap presspaywall-admin-wrap">
			<?php $this->render_admin_tabs_header( $active_tab ); ?>

			<?php if ( $active_tab === 'reading-journeys' ) : 
				$this->render_admin_reading_journeys();
			elseif ( $active_tab === 'reports' ) :
				$this->render_admin_reports_tab();
			elseif ( $active_tab === 'promotions' ) :
				$this->render_admin_promotions_tab();
			else : ?>

			<!-- Quick Stat Grid -->
			<div class="presspaywall-stats-grid">
				<div class="stat-card">
					<div class="stat-card-header">
						<span>Subscribers Breakdown</span>
						<div class="stat-icon icon-users"></div>
					</div>
					<h3><?php echo number_format( $total_active ); ?> <span style="font-size: 14px; font-weight: 500; color: #64748b;">Active</span></h3>
					<div class="stat-sub">
						<span style="color: #22c55e; font-weight: 600;">● <?php echo $active_subs; ?> OK</span> | 
						<span style="color: #f97316; font-weight: 600;">● <?php echo $expiring_subs; ?> Alert</span> | 
						<span style="color: #ef4444; font-weight: 600;">● <?php echo $expired_subs; ?> Exp</span>
					</div>
				</div>

				<div class="stat-card">
					<div class="stat-card-header">
						<span>Monthly Recurring Revenue</span>
						<div class="stat-icon icon-b2b"></div>
					</div>
					<h3><?php echo esc_html( $this->format_money( $revenue['mrr']['NGN'], 'NGN' ) ); ?></h3>
					<?php if ( $revenue['show_usd'] ) : ?>
						<div class="presspaywall-revenue-secondary"><?php echo esc_html( $this->format_money( $revenue['mrr']['USD'], 'USD' ) ); ?></div>
					<?php endif; ?>
					<div class="stat-sub">
						<span title="What active subscribers paid, spread per month. Lifetime plans and manually granted access are not included.">From <strong><?php echo (int) $revenue['paying_active']; ?></strong> paying subscribers | B2B Portals: <strong><?php echo (int) $b2b_admins; ?></strong></span>
					</div>
				</div>

				<div class="stat-card">
					<div class="stat-card-header">
						<span>Gross Revenue Collected</span>
						<div class="stat-icon icon-views"></div>
					</div>
					<h3><?php echo esc_html( $this->format_money( $revenue['gross']['NGN'], 'NGN' ) ); ?></h3>
					<?php if ( $revenue['show_usd'] ) : ?>
						<div class="presspaywall-revenue-secondary"><?php echo esc_html( $this->format_money( $revenue['gross']['USD'], 'USD' ) ); ?></div>
					<?php endif; ?>
					<div class="stat-sub">
						<span>Last 30 days: <strong><?php echo esc_html( $this->format_money( $revenue['last30']['NGN'], 'NGN' ) ); ?></strong><?php if ( $revenue['show_usd'] ) : ?> + <strong><?php echo esc_html( $this->format_money( $revenue['last30']['USD'], 'USD' ) ); ?></strong><?php endif; ?></span><br>
						<span>
							<?php
							$ap_gw_labels = array( 'paystack' => 'Paystack', 'flutterwave' => 'Flutterwave', 'stripe' => 'Stripe', 'paypal' => 'PayPal' );
							$ap_gw_parts  = array();
							foreach ( $ap_gw_labels as $ap_gw => $ap_label ) {
								$ap_gw_parts[] = $ap_label . ': <strong>' . (int) ( isset( $revenue['sales'][ $ap_gw ] ) ? $revenue['sales'][ $ap_gw ] : 0 ) . '</strong>';
							}
							echo implode( ' | ', $ap_gw_parts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static labels and integers
							?>
						</span>
					</div>
				</div>

				<div class="stat-card">
					<div class="stat-card-header">
						<span>Paywall Locks Tripped</span>
						<div class="stat-icon icon-locks"></div>
					</div>
					<h3><?php echo number_format( $total_blocked ); ?></h3>
					<div class="stat-sub text-warning">
						<span>Conversion Ratio: <strong><?php echo $total_views > 0 ? round( ( $total_blocked / $total_views ) * 100, 1 ) : 0; ?>%</strong></span>
					</div>
				</div>
			</div>

			<div class="presspaywall-main-grid">
				<!-- Left Column: Interactive Line Chart -->
				<div class="dashboard-panel panel-chart">
					<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center;">
						<h4 id="traffic-chart-title">Traffic & Paywall Blocks (Last 7 Days)</h4>
						<div style="display: flex; gap: 5px;">
							<button type="button" id="btn-7d" class="button button-primary" onclick="switchTrafficChart('7d')">7 Days</button>
							<button type="button" id="btn-30d" class="button" onclick="switchTrafficChart('30d')">30 Days</button>
						</div>
					</div>
					
					<div class="chart-container" style="position: relative; height: 320px; padding: 15px 0;">
						<canvas id="trafficChart"></canvas>
					</div>
				</div>

				<!-- Right Column: Reader Segmentation Doughnut -->
				<div class="dashboard-panel panel-segments">
					<div class="panel-header">
						<h4>Reader Segmentation</h4>
					</div>
					<div class="chart-container" style="position: relative; height: 240px; display: flex; align-items: center; justify-content: center; padding: 10px;">
						<canvas id="segmentChart"></canvas>
					</div>
					<div class="segment-info-box" style="margin-top: 15px; background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px; border-radius: 8px; font-size: 11px;">
						<p style="margin: 0; line-height: 1.4; color: #475569;">
							💡 <strong>Segmentation Rules:</strong> Readers segment automatically based on their lifetime article reads. Casual (1-3 reads), Engaged (4-8 reads), Power (9+ reads).
						</p>
					</div>
				</div>
			</div>

			<script>
			document.addEventListener("DOMContentLoaded", function() {
				// 1. Traffic Chart (Line Chart)
				var ctxTraffic = document.getElementById('trafficChart').getContext('2d');
				
				var trafficData = {
					'7d': {
						labels: <?php echo json_encode( $labels_7d ); ?>,
						views: <?php echo json_encode( $views_7d ); ?>,
						blocked: <?php echo json_encode( $blocked_7d ); ?>
					},
					'30d': {
						labels: <?php echo json_encode( $labels_30d ); ?>,
						views: <?php echo json_encode( $views_30d ); ?>,
						blocked: <?php echo json_encode( $blocked_30d ); ?>
					}
				};

				window.trafficChartObj = new Chart(ctxTraffic, {
					type: 'line',
					data: {
						labels: trafficData['7d'].labels,
						datasets: [
							{
								label: 'Total Pageviews',
								data: trafficData['7d'].views,
								borderColor: '#3b82f6',
								backgroundColor: 'rgba(59, 130, 246, 0.05)',
								fill: true,
								tension: 0.35,
								borderWidth: 3,
								pointBackgroundColor: '#3b82f6',
								pointHoverRadius: 6
							},
							{
								label: 'Paywall Blocked',
								data: trafficData['7d'].blocked,
								borderColor: '#f43f5e',
								backgroundColor: 'rgba(244, 63, 94, 0.05)',
								fill: true,
								tension: 0.35,
								borderWidth: 3,
								pointBackgroundColor: '#f43f5e',
								pointHoverRadius: 6
							}
						]
					},
					options: {
						responsive: true,
						maintainAspectRatio: false,
						plugins: {
							legend: {
								position: 'bottom',
								labels: { font: { family: 'Outfit', size: 11 } }
							},
							tooltip: {
								mode: 'index',
								intersect: false,
								bodyFont: { family: 'Outfit' },
								titleFont: { family: 'Outfit', weight: 'bold' }
							}
						},
						scales: {
							x: {
								grid: { display: false },
								ticks: { font: { family: 'Outfit', size: 10 } }
							},
							y: {
								beginAtZero: true,
								grid: { color: '#f1f5f9' },
								ticks: { font: { family: 'Outfit', size: 10 } }
							}
						}
					}
				});

				window.switchTrafficChart = function(range) {
					var btn7d = document.getElementById('btn-7d');
					var btn30d = document.getElementById('btn-30d');
					var title = document.getElementById('traffic-chart-title');
					
					if (range === '7d') {
						btn7d.classList.add('button-primary');
						btn30d.classList.remove('button-primary');
						title.innerText = 'Traffic & Paywall Blocks (Last 7 Days)';
						window.trafficChartObj.data.labels = trafficData['7d'].labels;
						window.trafficChartObj.data.datasets[0].data = trafficData['7d'].views;
						window.trafficChartObj.data.datasets[1].data = trafficData['7d'].blocked;
					} else {
						btn30d.classList.add('button-primary');
						btn7d.classList.remove('button-primary');
						title.innerText = 'Traffic & Paywall Blocks (Last 30 Days)';
						window.trafficChartObj.data.labels = trafficData['30d'].labels;
						window.trafficChartObj.data.datasets[0].data = trafficData['30d'].views;
						window.trafficChartObj.data.datasets[1].data = trafficData['30d'].blocked;
					}
					window.trafficChartObj.update();
				};

				// 2. Segment Chart (Doughnut Chart)
				var ctxSegment = document.getElementById('segmentChart').getContext('2d');
				new Chart(ctxSegment, {
					type: 'doughnut',
					data: {
						labels: ['Casual Readers', 'Engaged Readers', 'Power Readers'],
						datasets: [{
							data: [
								<?php echo $casual_count; ?>,
								<?php echo $engaged_count; ?>,
								<?php echo $power_count; ?>
							],
							backgroundColor: ['#64748b', '#3b82f6', '#8b5cf6'],
							hoverOffset: 4
						}]
					},
					options: {
						responsive: true,
						maintainAspectRatio: false,
						plugins: {
							legend: {
								position: 'bottom',
								labels: { font: { family: 'Outfit', size: 11 } }
							},
							tooltip: {
								bodyFont: { family: 'Outfit' },
								callbacks: {
									label: function(context) {
										var value = context.raw;
										var total = context.dataset.data.reduce((a, b) => a + b, 0);
										var percentage = Math.round((value / total) * 100);
										return context.label + ': ' + value + ' (' + percentage + '%)';
									}
								}
							}
						},
						cutout: '65%'
					}
				});
			});
			</script>

			<!-- Article Conversion Performance Panel -->
			<div class="dashboard-panel panel-article-conversions" style="margin-bottom: 30px;">
				<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center;">
					<h4>Article Registration & Subscription Source Tracking</h4>
				</div>
				<div style="padding: 24px;">
					<?php
					$article_stats = get_option( 'presspaywall_article_conversions', array() );
					if ( empty( $article_stats ) ) :
					?>
						<p style="color: #64748b; font-style: italic; margin: 0;">No article conversion data tracked yet. Users registering or subscribing from paywall pages will be logged here.</p>
					<?php else : ?>
					<table class="wp-list-table widefat fixed striped" style="border: none; box-shadow: none;">
						<thead>
							<tr>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px; width: 50%;">Article Title</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px; width: 25%;">Registrations (Signups)</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px; width: 25%;">Subscriptions (Upgrades)</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $article_stats as $post_id => $data ) :
								$title = isset( $data['title'] ) ? $data['title'] : get_the_title( $post_id );
								$regs = isset( $data['registrations'] ) ? (int) $data['registrations'] : 0;
								$subs = isset( $data['subscriptions'] ) ? (int) $data['subscriptions'] : 0;
								?>
								<tr>
									<td style="padding: 12px 16px; font-weight: 600;">
										<a href="<?php echo esc_url( get_edit_post_link( $post_id ) ); ?>" target="_blank" style="text-decoration: none; color: #2563eb;"><?php echo esc_html( $title ); ?></a>
									</td>
									<td style="padding: 12px 16px; font-size: 14px; font-weight: 500; color: #334155;"><?php echo number_format( $regs ); ?></td>
									<td style="padding: 12px 16px; font-size: 14px; font-weight: 500; color: #334155;"><?php echo number_format( $subs ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<?php endif; ?>
				</div>
			</div>

			<!-- Helper Shortcode Cheat Sheet -->
			<div class="presspaywall-panel-cheatsheet">
				<h4>PressPaywall Shortcodes Guide</h4>
				<p>Embed these shortcodes on page templates to customize the subscriber workflow completely on your front end:</p>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th style="width: 25%;">Shortcode</th>
							<th style="width: 35%;">Description</th>
							<th style="width: 40%;">Best Practices</th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td><code>[presspaywall_login]</code></td>
							<td>Displays Custom Login, Forgot and Reset forms.</td>
							<td>Create a page slugged <code>/login</code> and add this code.</td>
						</tr>
						<tr>
							<td><code>[presspaywall_signup]</code></td>
							<td>Sign up portal for B2C Readers & B2B Corp Admins.</td>
							<td>Create a page slugged <code>/signup</code> and add this code.</td>
						</tr>
						<tr>
							<td><code>[presspaywall_profile]</code></td>
							<td>Security credentials & dynamic notification preferences toggles.</td>
							<td>Create a page slugged <code>/profile</code> and add this code.</td>
						</tr>
						<tr>
							<td><code>[presspaywall_b2b]</code></td>
							<td>Corporate management dashboard for domains & team invites.</td>
							<td>Create a page slugged <code>/b2b-dashboard</code> and add this code.</td>
						</tr>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * RENDER: Reading history & Subscriber user journeys tab.
	 */
	public function render_admin_reading_journeys() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'presspaywall_article_reads';

		// Create table if not exists (self-heal fallback)
		$paywall = new PressPaywall_Paywall();
		$paywall->ensure_views_table();

		// 1. Period-based Most Read Articles
		$period = isset( $_GET['period'] ) ? sanitize_key( $_GET['period'] ) : 'week';
		$start_time = '';
		switch ( $period ) {
			case 'day':
				$start_time = date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
				break;
			case 'month':
				$start_time = date( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
				break;
			case 'year':
				$start_time = date( 'Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS );
				break;
			case 'week':
			default:
				$start_time = date( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
				break;
		}

		$most_read = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, COUNT(id) as total_views, COUNT(DISTINCT user_id) as unique_readers
			FROM $table_name
			WHERE viewed_at >= %s
			GROUP BY post_id
			ORDER BY total_views DESC
			LIMIT 5",
			$start_time
		) );

		// 2. Latest Reading Activity Feed
		$recent_reads = $wpdb->get_results(
			"SELECT r.*, u.user_login, u.display_name
			FROM $table_name r
			LEFT JOIN $wpdb->users u ON r.user_id = u.ID
			ORDER BY r.viewed_at DESC
			LIMIT 10"
		);

		// 3. Subscribers Directory (Searchable)
		$search_query = isset( $_GET['search_subscriber'] ) ? sanitize_text_field( $_GET['search_subscriber'] ) : '';
		
		// Find users with B2C active/expired or B2B subscriptions
		$args = array(
			'number' => 20,
		);
		if ( ! empty( $search_query ) ) {
			$args['search'] = '*' . esc_attr( $search_query ) . '*';
			$args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
		}
		
		$subscribers_query = new WP_User_Query( array_merge( $args, array(
			'meta_query' => array(
				'relation' => 'OR',
				array(
					'key'     => '_presspaywall_expire_date',
					'compare' => 'EXISTS',
				),
				array(
					'key'     => '_presspaywall_b2b_role',
					'compare' => 'EXISTS',
				)
			)
		) ) );
		$subscribers = $subscribers_query->get_results();

		// 4. Handle Selected User Journey
		$selected_user_id = isset( $_GET['journey_user_id'] ) ? (int) $_GET['journey_user_id'] : 0;
		$selected_user    = $selected_user_id ? get_userdata( $selected_user_id ) : null;
		$user_journey     = array();

		if ( $selected_user ) {
			$reg_date    = $selected_user->user_registered;
			$reg_src     = get_user_meta( $selected_user_id, '_presspaywall_reg_src_post', true );
			$discount    = get_user_meta( $selected_user_id, '_presspaywall_discount_code', true );
			$gateway     = get_user_meta( $selected_user_id, '_presspaywall_subscription_gateway', true );
			$sub_id      = get_user_meta( $selected_user_id, '_presspaywall_subscription_id', true );
			$expire_date = get_user_meta( $selected_user_id, '_presspaywall_expire_date', true );
			$b2b_role    = get_user_meta( $selected_user_id, '_presspaywall_b2b_role', true );
			$b2b_parent  = get_user_meta( $selected_user_id, '_presspaywall_b2b_parent', true );

			// Get all reads for this user
			$user_reads = $wpdb->get_results( $wpdb->prepare(
				"SELECT post_id, viewed_at, user_ip
				FROM $table_name
				WHERE user_id = %d
				ORDER BY viewed_at DESC",
				$selected_user_id
			) );

			// Build journey items
			// A. Registration Event
			$reg_source_title = 'Direct Signup';
			if ( $reg_src ) {
				$reg_source_title = get_the_title( $reg_src ) ? get_the_title( $reg_src ) : 'Article ID: ' . $reg_src;
			}
			$user_journey[] = array(
				'type'        => 'registration',
				'time'        => $reg_date,
				'title'       => 'User Registered',
				'description' => 'Signed up from: <strong>' . esc_html( $reg_source_title ) . '</strong>' . ( ! empty( $discount ) ? ' using coupon <code>' . esc_html( $discount ) . '</code>' : '' ),
				'icon'        => '🔐'
			);

			// B. Subscription Event (if subscribed)
			if ( $expire_date || $b2b_role === 'admin' || $b2b_parent ) {
				$sub_desc = '';
				if ( $b2b_role === 'admin' ) {
					$sub_desc = 'Created a B2B corporate group subscription.';
				} elseif ( $b2b_parent ) {
					$parent = get_userdata( $b2b_parent );
					$sub_desc = 'Added to a B2B corporate team by ' . ( $parent ? $parent->display_name : 'Admin #' . $b2b_parent );
				} else {
					$sub_desc = 'Paid via <strong>' . esc_html( ucfirst( $gateway ? $gateway : 'gateway' ) ) . '</strong>' . ( $sub_id ? ' (Subscription ID: <code>' . esc_html( $sub_id ) . '</code>)' : '' ) . '. Expires on ' . date( 'Y-m-d H:i:s', (int)$expire_date );
				}

				$sub_time = $reg_date; 
				$user_journey[] = array(
					'type'        => 'subscription',
					'time'        => $sub_time,
					'title'       => 'Subscribed / Activated',
					'description' => $sub_desc,
					'icon'        => '💳'
				);
			}

			// C. Reads Events
			foreach ( $user_reads as $read ) {
				$post_title = get_the_title( $read->post_id ) ? get_the_title( $read->post_id ) : 'Article ID: ' . $read->post_id;
				$user_journey[] = array(
					'type'        => 'read',
					'time'        => $read->viewed_at,
					'title'       => 'Read Article',
					'description' => 'Viewed <a href="' . esc_url( get_permalink( $read->post_id ) ) . '" target="_blank"><strong>' . esc_html( $post_title ) . '</strong></a> (IP: <code>' . esc_html( $read->user_ip ) . '</code>)',
					'icon'        => '📄'
				);
			}

			// Sort journey items chronologically (descending)
			usort( $user_journey, function( $a, $b ) {
				return strtotime( $b['time'] ) - strtotime( $a['time'] );
			} );
		}

		?>
		<div class="presspaywall-main-grid" style="grid-template-columns: 2fr 1fr; margin-top: 20px;">
			
			<!-- Left Column: Reading Stats & Selected User Journey -->
			<div style="display: flex; flex-direction: column; gap: 20px;">
				
				<?php if ( $selected_user ) : ?>
					<!-- SELECT USER JOURNEY VIEW -->
					<div class="dashboard-panel" style="border: 1px solid #3b82f6;">
						<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center;">
							<h4 style="margin: 0; color: #1e3a8a;">Subscriber Journey: <?php echo esc_html( $selected_user->display_name ); ?></h4>
							<a href="<?php echo esc_url( remove_query_arg( 'journey_user_id' ) ); ?>" class="button button-small">Back to Analytics</a>
						</div>
						
						<!-- Timeline Grid -->
						<div class="user-journey-timeline" style="margin-top: 20px; position: relative; padding-left: 30px;">
							<!-- Timeline line -->
							<div style="position: absolute; left: 9px; top: 10px; bottom: 10px; width: 2px; background: #e2e8f0; z-index: 1;"></div>
							
							<?php if ( empty( $user_journey ) ) : ?>
								<p style="color: #64748b; font-style: italic;">No journey timeline events tracked for this reader.</p>
							<?php else : ?>
								<?php foreach ( $user_journey as $event ) : ?>
									<div class="timeline-item" style="position: relative; margin-bottom: 25px; z-index: 2;">
										<!-- Dot icon -->
										<div style="position: absolute; left: -30px; top: 0; width: 20px; height: 20px; border-radius: 50%; background: #ffffff; border: 2px solid #3b82f6; display: flex; align-items: center; justify-content: center; font-size: 10px; box-shadow: 0 2px 4px rgba(0,0,0,0.05); z-index: 3;">
											<?php echo $event['icon']; ?>
										</div>
										<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.02);">
											<span style="font-size: 11px; color: #94a3b8; font-weight: 500;"><?php echo esc_html( $event['time'] ); ?></span>
											<h5 style="margin: 3px 0 6px 0; font-size: 14px; font-weight: 700; color: #1e293b;"><?php echo esc_html( $event['title'] ); ?></h5>
											<p style="margin: 0; font-size: 13px; color: #4b5563; line-height: 1.5;"><?php echo $event['description']; ?></p>
										</div>
									</div>
								<?php endforeach; ?>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>

				<!-- MOST READ ARTICLES -->
				<div class="dashboard-panel">
					<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center;">
						<h4 style="margin: 0;">Most Read Articles</h4>
						<div style="display: flex; gap: 5px;">
							<a href="<?php echo esc_url( add_query_arg( 'period', 'day' ) ); ?>" class="button <?php echo $period === 'day' ? 'button-primary' : ''; ?>">Today</a>
							<a href="<?php echo esc_url( add_query_arg( 'period', 'week' ) ); ?>" class="button <?php echo $period === 'week' ? 'button-primary' : ''; ?>">Week</a>
							<a href="<?php echo esc_url( add_query_arg( 'period', 'month' ) ); ?>" class="button <?php echo $period === 'month' ? 'button-primary' : ''; ?>">Month</a>
							<a href="<?php echo esc_url( add_query_arg( 'period', 'year' ) ); ?>" class="button <?php echo $period === 'year' ? 'button-primary' : ''; ?>">Year</a>
						</div>
					</div>
					
					<table class="wp-list-table widefat fixed striped" style="margin-top: 15px; border: none; box-shadow: none;">
						<thead>
							<tr>
								<th style="width: 50%; font-weight: 700;">Article Title</th>
								<th style="width: 25%; font-weight: 700;">Total Views</th>
								<th style="width: 25%; font-weight: 700;">Unique Readers</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $most_read ) ) : ?>
								<tr>
									<td colspan="3" style="text-align: center; color: #94a3b8; padding: 20px;">No reading activity recorded in this period yet.</td>
								</tr>
							<?php else : ?>
								<?php foreach ( $most_read as $row ) : 
									$title = get_the_title( $row->post_id ) ? get_the_title( $row->post_id ) : 'Article ID: ' . $row->post_id;
									?>
									<tr>
										<td><a href="<?php echo esc_url( get_permalink( $row->post_id ) ); ?>" target="_blank" style="font-weight: 600; text-decoration: none; color: #2563eb;"><?php echo esc_html( $title ); ?></a></td>
										<td><strong><?php echo number_format( $row->total_views ); ?></strong></td>
										<td><?php echo number_format( $row->unique_readers ); ?></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>

				<!-- LATEST READING ACTIVITY FEED -->
				<div class="dashboard-panel">
					<div class="panel-header">
						<h4 style="margin: 0;">Live Reading Feed</h4>
					</div>
					
					<table class="wp-list-table widefat fixed striped" style="margin-top: 15px; border: none; box-shadow: none;">
						<thead>
							<tr>
								<th style="width: 25%; font-weight: 700;">Time</th>
								<th style="width: 25%; font-weight: 700;">Reader</th>
								<th style="width: 35%; font-weight: 700;">Article Title</th>
								<th style="width: 15%; font-weight: 700;">IP Address</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $recent_reads ) ) : ?>
								<tr>
									<td colspan="4" style="text-align: center; color: #94a3b8; padding: 20px;">No Live reading activity recorded yet.</td>
								</tr>
							<?php else : ?>
								<?php foreach ( $recent_reads as $row ) : 
									$title = get_the_title( $row->post_id ) ? get_the_title( $row->post_id ) : 'Article ID: ' . $row->post_id;
									$reader = $row->user_id ? ( $row->display_name ? $row->display_name : $row->user_login ) : 'Guest Visitor';
									$is_guest = ( $row->user_id == 0 );
									?>
									<tr>
										<td><span style="font-size: 11px; color: #64748b;"><?php echo esc_html( $row->viewed_at ); ?></span></td>
										<td>
											<?php if ( ! $is_guest ) : ?>
												<a href="<?php echo esc_url( add_query_arg( 'journey_user_id', $row->user_id ) ); ?>" style="font-weight: 600; text-decoration: none; color: #1e293b; border-bottom: 1px dashed #cbd5e1;"><?php echo esc_html( $reader ); ?></a>
											<?php else : ?>
												<span style="color: #64748b; font-style: italic;"><?php echo esc_html( $reader ); ?></span>
											<?php endif; ?>
										</td>
										<td><a href="<?php echo esc_url( get_permalink( $row->post_id ) ); ?>" target="_blank" style="text-decoration: none; color: #2563eb;"><?php echo esc_html( $title ); ?></a></td>
										<td><code><?php echo esc_html( $row->user_ip ); ?></code></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>

			</div>
			
			<!-- Right Column: Premium Subscribers Directory -->
			<div class="dashboard-panel">
				<div class="panel-header">
					<h4 style="margin: 0;">Subscribers Directory</h4>
				</div>
				<p class="description" style="font-size: 12px; margin-top: 5px; color: #64748b;">Click on a subscriber to load their chronological user journey timeline.</p>
				
				<form method="get" style="margin-top: 15px; display: flex; gap: 5px;">
					<input type="hidden" name="page" value="presspaywall">
					<input type="hidden" name="tab" value="reading-journeys">
					<input type="text" name="search_subscriber" value="<?php echo esc_attr( $search_query ); ?>" placeholder="Search by name/email..." style="flex: 1; padding: 5px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px;">
					<button type="submit" class="button">Search</button>
				</form>
				
				<div style="margin-top: 15px; max-height: 500px; overflow-y: auto; display: flex; flex-direction: column; gap: 8px;">
					<?php if ( empty( $subscribers ) ) : ?>
						<p style="text-align: center; color: #94a3b8; font-style: italic; padding: 20px 0;">No matching premium subscribers found.</p>
					<?php else : ?>
						<?php foreach ( $subscribers as $sub ) : 
							$sub_b2b_role = get_user_meta( $sub->ID, '_presspaywall_b2b_role', true );
							$sub_expire   = get_user_meta( $sub->ID, '_presspaywall_expire_date', true );
							
							$status_label = 'Free Account';
							$status_class = 'casual';
							if ( $sub_b2b_role === 'admin' ) {
								$status_label = 'B2B Corporate Admin';
								$status_class = 'power';
							} elseif ( $sub_b2b_role === 'member' ) {
								$status_label = 'Corporate Member';
								$status_class = 'engaged';
							} elseif ( ! empty( $sub_expire ) && (int) $sub_expire > time() ) {
								$status_label = 'Active B2C';
								$status_class = 'engaged';
							} elseif ( ! empty( $sub_expire ) ) {
								$status_label = 'Expired B2C';
								$status_class = 'casual';
							}
							
							$active_user_class = ( $selected_user_id === $sub->ID ) ? 'background: #eff6ff; border-color: #3b82f6;' : '';
							?>
							<div style="border: 1px solid #e2e8f0; padding: 12px; border-radius: 8px; display: flex; justify-content: space-between; align-items: center; <?php echo $active_user_class; ?>">
								<div style="display: flex; flex-direction: column; gap: 3px;">
									<strong style="font-size: 13px; color: #0f172a;"><?php echo esc_html( $sub->display_name ); ?></strong>
									<span style="font-size: 11px; color: #64748b;"><?php echo esc_html( $sub->user_email ); ?></span>
									<span class="badge badge-<?php echo $status_class; ?>" style="font-size: 9px; padding: 2px 6px; width: fit-content; margin-top: 2px;"><?php echo esc_html( $status_label ); ?></span>
								</div>
								<div style="display: flex; gap: 4px;">
									<a href="<?php echo esc_url( add_query_arg( 'journey_user_id', $sub->ID ) ); ?>" class="button button-small" style="font-size: 11px;">Journey</a>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=presspaywall-users&action=edit&user_id=' . $sub->ID ) ); ?>" class="button button-small" style="font-size: 11px;">Manage</a>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>
			</div>

		</div>
		<?php
	}

	/**
	 * RENDER: Reports & Funnels Tab.
	 */
	public function render_admin_reports_tab() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'presspaywall_article_reads';

		// 1. Period-based Most Read Articles data
		$period = isset( $_GET['report_period'] ) ? sanitize_key( $_GET['report_period'] ) : 'month';
		$start_time = '';
		switch ( $period ) {
			case 'day':
				$start_time = date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
				break;
			case 'week':
				$start_time = date( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
				break;
			case 'year':
				$start_time = date( 'Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS );
				break;
			case 'month':
			default:
				$start_time = date( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
				break;
		}

		$most_read = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, COUNT(id) as total_views, COUNT(DISTINCT user_id) as unique_readers
			FROM $table_name
			WHERE viewed_at >= %s
			GROUP BY post_id
			ORDER BY total_views DESC
			LIMIT 5",
			$start_time
		) );

		$mr_titles = array();
		$mr_views  = array();
		foreach ( $most_read as $row ) {
			$post_title = get_the_title( $row->post_id );
			$mr_titles[] = $post_title ? wp_html_excerpt( $post_title, 25 ) . '...' : 'ID: ' . $row->post_id;
			$mr_views[]  = (int) $row->total_views;
		}

		// 2. User registrations over time (Last 30 Days)
		$registrations_over_time = $wpdb->get_results( "
			SELECT DATE(user_registered) as reg_date, COUNT(*) as count 
			FROM $wpdb->users 
			WHERE user_registered >= DATE_SUB(NOW(), INTERVAL 30 DAY)
			GROUP BY reg_date
			ORDER BY reg_date ASC
		" );

		$reg_dates = array();
		$reg_counts = array();
		$days_map = array();
		for ( $d = 29; $d >= 0; $d-- ) {
			$date_str = date( 'Y-m-d', time() - $d * DAY_IN_SECONDS );
			$days_map[ $date_str ] = 0;
		}
		foreach ( $registrations_over_time as $r ) {
			$days_map[ $r->reg_date ] = (int) $r->count;
		}
		foreach ( $days_map as $date => $cnt ) {
			$reg_dates[]  = date( 'M j', strtotime( $date ) );
			$reg_counts[] = $cnt;
		}

		// 3. Payment Gateway counts
		$gateway_stripe = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s",
			'_presspaywall_subscription_gateway',
			'stripe'
		) );
		$gateway_paypal = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s",
			'_presspaywall_subscription_gateway',
			'paypal'
		) );
		$gateway_corporate = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s",
			'_presspaywall_b2b_role',
			'admin'
		) );

		// 4. Conversions from Metered Wall Funnel (Entry to Exit)
		$funnel_views = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table_name" );
		
		$stats = get_option( 'presspaywall_stats', array() );
		$funnel_blocked = 0;
		foreach ( $stats as $day => $d ) {
			$funnel_blocked += isset( $d['blocked'] ) ? (int) $d['blocked'] : 0;
		}

		$funnel_registered = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->users" );
		
		// Active paid count (active B2C + B2B parents & members)
		$now = time();
		$active_subs = (int) $wpdb->get_var( $wpdb->prepare( 
			"SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = '_presspaywall_expire_date' AND CAST(meta_value AS UNSIGNED) > %d", 
			$now 
		) );
		$funnel_subscribed = $active_subs + $gateway_corporate;

		// Calculate step percentages
		$safe_views = max( 1, $funnel_views );
		$safe_blocked = max( 1, $funnel_blocked );
		$safe_registered = max( 1, $funnel_registered );

		$pct_blocked_of_views = round( ( $funnel_blocked / $safe_views ) * 100, 1 );
		$pct_reg_of_blocked   = round( ( $funnel_registered / $safe_blocked ) * 100, 1 );
		$pct_sub_of_reg       = round( ( $funnel_subscribed / $safe_registered ) * 100, 1 );

		// Exits (drop-offs)
		$exit_blocked = max( 0, $funnel_blocked - $funnel_registered );
		$pct_exit_blocked = round( ( $exit_blocked / $safe_blocked ) * 100, 1 );

		$exit_reg = max( 0, $funnel_registered - $funnel_subscribed );
		$pct_exit_reg = round( ( $exit_reg / $safe_registered ) * 100, 1 );

		$overall_conversion = round( ( $funnel_subscribed / $safe_views ) * 100, 2 );
		?>
		<div class="presspaywall-main-grid" style="grid-template-columns: 2fr 1fr; margin-top: 20px;">
			
			<!-- Left Column: Charts and Funnels -->
			<div style="display: flex; flex-direction: column; gap: 20px;">
				
				<!-- Metered Wall Conversion Funnel (Visual Flow) -->
				<div class="dashboard-panel">
					<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
						<h4 style="margin: 0;">Metered Wall Conversion Funnel (Entry to Exit)</h4>
						<form method="post" action="" style="display: flex; align-items: center; gap: 5px; margin: 0;">
							<?php wp_nonce_field( 'ap_funnel_export_nonce', 'ap_nonce' ); ?>
							<input type="hidden" name="ap_admin_action" value="export_funnel">
							<label style="font-size: 11px; color: #64748b; font-weight: 500;">From:</label>
							<input type="date" name="ap_funnel_start_date" style="font-size: 11px; padding: 3px 6px; border-radius: 6px; border: 1px solid #cbd5e1; height: 28px; box-sizing: border-box;">
							<label style="font-size: 11px; color: #64748b; font-weight: 500;">To:</label>
							<input type="date" name="ap_funnel_end_date" style="font-size: 11px; padding: 3px 6px; border-radius: 6px; border: 1px solid #cbd5e1; height: 28px; box-sizing: border-box;">
							<button type="submit" class="button button-small button-primary" style="font-size: 11px; height: 28px; padding: 0 12px; line-height: 26px; font-weight: 600; display: inline-flex; align-items: center;">Export CSV</button>
						</form>
					</div>
					
					<div style="padding: 20px 10px; display: flex; flex-direction: column; gap: 15px; align-items: center;">
						<!-- Funnel Stage 1 -->
						<div style="width: 100%; max-width: 500px; background: linear-gradient(135deg, #3b82f6, #1d4ed8); color: white; padding: 15px; border-radius: 12px; text-align: center; position: relative; box-shadow: 0 4px 6px rgba(0,0,0,0.05); transition: transform 0.2s;" onmouseover="this.style.transform='scale(1.02)'" onmouseout="this.style.transform='scale(1)'">
							<strong style="font-size: 15px;">Stage 1: Reader Entry (Pageviews)</strong>
							<h3 style="margin: 5px 0 0 0; font-size: 24px; color: white;"><?php echo number_format( $funnel_views ); ?></h3>
							<span style="font-size: 12px; opacity: 0.9;">Total tracked article reads across guests & subscribers</span>
						</div>

						<!-- Arrow down with conversion rate -->
						<div style="display: flex; flex-direction: column; align-items: center; color: #64748b; font-size: 12px; font-weight: 600;">
							<span>↓ <?php echo $pct_blocked_of_views; ?>% rate to paywall</span>
						</div>

						<!-- Funnel Stage 2 -->
						<div style="width: 90%; max-width: 450px; background: linear-gradient(135deg, #f43f5e, #be123c); color: white; padding: 15px; border-radius: 12px; text-align: center; position: relative; box-shadow: 0 4px 6px rgba(0,0,0,0.05); transition: transform 0.2s;" onmouseover="this.style.transform='scale(1.02)'" onmouseout="this.style.transform='scale(1)'">
							<strong style="font-size: 15px;">Stage 2: Paywall Encountered (Blocked)</strong>
							<h3 style="margin: 5px 0 0 0; font-size: 24px; color: white;"><?php echo number_format( $funnel_blocked ); ?></h3>
							<span style="font-size: 12px; opacity: 0.9;">Free limit exceeded & paywall blocks shown</span>
							
							<!-- Drop-off indicator -->
							<div style="position: absolute; right: -80px; top: 15px; background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 4px 8px; border-radius: 6px; font-size: 10px; font-weight: 700; width: 65px; text-align: center; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
								Exit/Bounce<br><?php echo $pct_exit_blocked; ?>%
							</div>
						</div>

						<!-- Arrow down with conversion rate -->
						<div style="display: flex; flex-direction: column; align-items: center; color: #64748b; font-size: 12px; font-weight: 600;">
							<span>↓ <?php echo $pct_reg_of_blocked; ?>% sign-up conversion</span>
						</div>

						<!-- Funnel Stage 3 -->
						<div style="width: 80%; max-width: 400px; background: linear-gradient(135deg, #f59e0b, #d97706); color: white; padding: 15px; border-radius: 12px; text-align: center; position: relative; box-shadow: 0 4px 6px rgba(0,0,0,0.05); transition: transform 0.2s;" onmouseover="this.style.transform='scale(1.02)'" onmouseout="this.style.transform='scale(1)'">
							<strong style="font-size: 15px;">Stage 3: Account Registered (Free Users)</strong>
							<h3 style="margin: 5px 0 0 0; font-size: 24px; color: white;"><?php echo number_format( $funnel_registered ); ?></h3>
							<span style="font-size: 12px; opacity: 0.9;">Accounts registered to obtain secondary free meters</span>

							<!-- Drop-off indicator -->
							<div style="position: absolute; right: -80px; top: 15px; background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 4px 8px; border-radius: 6px; font-size: 10px; font-weight: 700; width: 65px; text-align: center; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
								Exit/Free<br><?php echo $pct_exit_reg; ?>%
							</div>
						</div>

						<!-- Arrow down with conversion rate -->
						<div style="display: flex; flex-direction: column; align-items: center; color: #64748b; font-size: 12px; font-weight: 600;">
							<span>↓ <?php echo $pct_sub_of_reg; ?>% premium upgrade conversion</span>
						</div>

						<!-- Funnel Stage 4 -->
						<div style="width: 70%; max-width: 350px; background: linear-gradient(135deg, #10b981, #047857); color: white; padding: 15px; border-radius: 12px; text-align: center; position: relative; box-shadow: 0 4px 6px rgba(0,0,0,0.05); transition: transform 0.2s;" onmouseover="this.style.transform='scale(1.02)'" onmouseout="this.style.transform='scale(1)'">
							<strong style="font-size: 15px;">Stage 4: Paid Subscriptions (Success)</strong>
							<h3 style="margin: 5px 0 0 0; font-size: 24px; color: white;"><?php echo number_format( $funnel_subscribed ); ?></h3>
							<span style="font-size: 12px; opacity: 0.9;">Active B2C & B2B paid subscribers</span>
						</div>
					</div>

					<div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 15px; text-align: center; margin-top: 10px;">
						<span style="font-size: 14px; font-weight: 600; color: #1e3a8a;">Overall Funnel Conversion Rate: <strong style="font-size: 18px; color: #10b981;"><?php echo $overall_conversion; ?>%</strong></span>
					</div>
				</div>

				<!-- Subscriber Signups Over Time (Last 30 Days) -->
				<div class="dashboard-panel">
					<div class="panel-header">
						<h4>Subscriber Growth (Last 30 Days)</h4>
					</div>
					<div class="chart-container" style="position: relative; height: 300px; padding: 15px 0;">
						<canvas id="growthChart"></canvas>
					</div>
				</div>

			</div>

			<!-- Right Column: Most Read Article horizontal chart & Payment Gateways distribution -->
			<div style="display: flex; flex-direction: column; gap: 20px;">

				<!-- Most Read Articles Bar Chart -->
				<div class="dashboard-panel">
					<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
						<h4 style="margin: 0;">Top Read Articles</h4>
						<form method="post" action="" style="display: flex; align-items: center; gap: 5px; margin: 0;">
							<?php wp_nonce_field( 'ap_top_reads_export_nonce', 'ap_nonce' ); ?>
							<input type="hidden" name="ap_admin_action" value="export_top_reads">
							<label style="font-size: 11px; color: #64748b; font-weight: 500;">From:</label>
							<input type="date" name="ap_top_reads_start_date" style="font-size: 11px; padding: 3px 6px; border-radius: 6px; border: 1px solid #cbd5e1; height: 28px; box-sizing: border-box;">
							<label style="font-size: 11px; color: #64748b; font-weight: 500;">To:</label>
							<input type="date" name="ap_top_reads_end_date" style="font-size: 11px; padding: 3px 6px; border-radius: 6px; border: 1px solid #cbd5e1; height: 28px; box-sizing: border-box;">
							<button type="submit" class="button button-small button-primary" style="font-size: 11px; height: 28px; padding: 0 12px; line-height: 26px; font-weight: 600; display: inline-flex; align-items: center;">Export CSV</button>
						</form>
						<div style="display: flex; gap: 3px;">
							<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'reports', 'report_period' => 'day' ) ) ); ?>" class="button button-small <?php echo $period === 'day' ? 'button-primary' : ''; ?>" style="font-size: 10px; padding: 2px 6px;">Day</a>
							<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'reports', 'report_period' => 'week' ) ) ); ?>" class="button button-small <?php echo $period === 'week' ? 'button-primary' : ''; ?>" style="font-size: 10px; padding: 2px 6px;">Week</a>
							<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'reports', 'report_period' => 'month' ) ) ); ?>" class="button button-small <?php echo $period === 'month' ? 'button-primary' : ''; ?>" style="font-size: 10px; padding: 2px 6px;">Month</a>
						</div>
					</div>

					<div class="chart-container" style="position: relative; height: 260px; padding: 24px;">
						<?php if ( empty( $most_read ) ) : ?>
							<p style="text-align: center; color: #94a3b8; font-style: italic; padding: 50px 0;">No reading activity recorded yet.</p>
						<?php else : ?>
							<canvas id="mostReadChart"></canvas>
						<?php endif; ?>
					</div>
				</div>

				<!-- Gateway Distribution -->
				<div class="dashboard-panel">
					<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
						<h4 style="margin: 0;">Subscription Channels</h4>
						<form method="post" action="" style="display: flex; align-items: center; gap: 5px; margin: 0;">
							<?php wp_nonce_field( 'ap_channels_export_nonce', 'ap_nonce' ); ?>
							<input type="hidden" name="ap_admin_action" value="export_channels">
							<label style="font-size: 11px; color: #64748b; font-weight: 500;">From:</label>
							<input type="date" name="ap_channels_start_date" style="font-size: 11px; padding: 3px 6px; border-radius: 6px; border: 1px solid #cbd5e1; height: 28px; box-sizing: border-box;">
							<label style="font-size: 11px; color: #64748b; font-weight: 500;">To:</label>
							<input type="date" name="ap_channels_end_date" style="font-size: 11px; padding: 3px 6px; border-radius: 6px; border: 1px solid #cbd5e1; height: 28px; box-sizing: border-box;">
							<button type="submit" class="button button-small button-primary" style="font-size: 11px; height: 28px; padding: 0 12px; line-height: 26px; font-weight: 600; display: inline-flex; align-items: center;">Export CSV</button>
						</form>
					</div>
					<div class="chart-container" style="position: relative; height: 220px; display: flex; align-items: center; justify-content: center; padding: 24px;">
						<canvas id="gatewayChart"></canvas>
					</div>
					<div style="margin: 15px 24px 24px 24px; display: flex; flex-direction: column; gap: 6px; font-size: 12px; color: #475569;">
						<div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #f1f5f9; padding-bottom: 4px;">
							<span>💳 Stripe B2C:</span>
							<strong><?php echo $gateway_stripe; ?></strong>
						</div>
						<div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #f1f5f9; padding-bottom: 4px;">
							<span>🅿️ PayPal B2C:</span>
							<strong><?php echo $gateway_paypal; ?></strong>
						</div>
						<div style="display: flex; justify-content: space-between; align-items: center; padding-bottom: 4px;">
							<span>🏢 B2B Corporate parent groups:</span>
							<strong><?php echo $gateway_corporate; ?></strong>
						</div>
					</div>
				</div>

			</div>

		</div>

		<script>
		document.addEventListener("DOMContentLoaded", function() {
			// 1. Growth Chart (Line Chart for User Growth)
			var ctxGrowth = document.getElementById('growthChart').getContext('2d');
			new Chart(ctxGrowth, {
				type: 'line',
				data: {
					labels: <?php echo json_encode( $reg_dates ); ?>,
					datasets: [{
						label: 'New Registrations',
						data: <?php echo json_encode( $reg_counts ); ?>,
						borderColor: '#10b981',
						backgroundColor: 'rgba(16, 185, 129, 0.05)',
						fill: true,
						tension: 0.35,
						borderWidth: 3,
						pointBackgroundColor: '#10b981',
						pointHoverRadius: 6
					}]
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					plugins: {
						legend: { display: false },
						tooltip: { bodyFont: { family: 'Outfit' } }
					},
					scales: {
						x: {
							grid: { display: false },
							ticks: { font: { family: 'Outfit', size: 10 } }
						},
						y: {
							beginAtZero: true,
							grid: { color: '#f1f5f9' },
							ticks: { font: { family: 'Outfit', size: 10 }, stepSize: 1 }
						}
					}
				}
			});

			// 2. Gateway Distribution Doughnut
			var ctxGateway = document.getElementById('gatewayChart').getContext('2d');
			new Chart(ctxGateway, {
				type: 'doughnut',
				data: {
					labels: ['Stripe', 'PayPal', 'B2B Corporate'],
					datasets: [{
						data: [
							<?php echo $gateway_stripe; ?>,
							<?php echo $gateway_paypal; ?>,
							<?php echo $gateway_corporate; ?>
						],
						backgroundColor: ['#6366f1', '#06b6d4', '#f97316'],
						hoverOffset: 4
					}]
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					plugins: {
						legend: {
							position: 'bottom',
							labels: { font: { family: 'Outfit', size: 11 } }
						},
						tooltip: { bodyFont: { family: 'Outfit' } }
					},
					cutout: '65%'
				}
			});

			<?php if ( ! empty( $most_read ) ) : ?>
			// 3. Most Read Articles (Horizontal Bar Chart)
			var ctxMostRead = document.getElementById('mostReadChart').getContext('2d');
			new Chart(ctxMostRead, {
				type: 'bar',
				data: {
					labels: <?php echo json_encode( $mr_titles ); ?>,
					datasets: [{
						data: <?php echo json_encode( $mr_views ); ?>,
						backgroundColor: '#3b82f6',
						borderRadius: 6,
						barThickness: 15
					}]
				},
				options: {
					indexAxis: 'y',
					responsive: true,
					maintainAspectRatio: false,
					plugins: {
						legend: { display: false },
						tooltip: { bodyFont: { family: 'Outfit' } }
					},
					scales: {
						x: {
							beginAtZero: true,
							grid: { color: '#f1f5f9' },
							ticks: { font: { family: 'Outfit', size: 10 } }
						},
						y: {
							grid: { display: false },
							ticks: { font: { family: 'Outfit', size: 10 } }
						}
					}
				}
			});
			<?php endif; ?>
		});
		</script>
		<?php
	}

	/**
	 * RENDER: Admin Discounts & Promotions Tab.
	 */
	public function render_admin_promotions_tab() {
		global $wpdb;

		// (Reset promo stats is handled once in render_admin_dashboard(), which renders this tab.)

		// Handle Create Discount Code
		if ( isset( $_POST['ap_create_discount'] ) && isset( $_POST['ap_discount_nonce'] ) ) {
			if ( wp_verify_nonce( $_POST['ap_discount_nonce'], 'presspaywall_create_discount' ) ) {
				$code   = strtoupper( sanitize_key( $_POST['discount_code'] ) );
				$type   = sanitize_text_field( $_POST['discount_type'] );
				$value  = (float) $_POST['discount_value'];
				$expiry = sanitize_text_field( $_POST['discount_expiry'] );
				$status = sanitize_text_field( $_POST['discount_status'] );
				$type   = ( 'fixed' === $type ) ? 'fixed' : 'percentage';
				// Fixed-amount coupons only apply to purchases in this currency
				$currency = PressPaywall_Gateways::normalize_currency( isset( $_POST['discount_currency'] ) ? $_POST['discount_currency'] : '' );
				if ( empty( $code ) || $value <= 0 ) {
					echo '<div class="notice notice-error is-dismissible" style="margin-top: 15px;"><p>Please enter a valid coupon code and positive discount value.</p></div>';
				} elseif ( 'percentage' === $type && $value > 100 ) {
					// Reject rather than quietly capping: a typo like 150 must not become a 100%-off (free) coupon.
					echo '<div class="notice notice-error is-dismissible" style="margin-top: 15px;"><p>A percentage discount cannot be more than 100%. The coupon was not created.</p></div>';
				} else {
					$discounts = get_option( 'presspaywall_discounts', array() );
					$discounts[ $code ] = array(
						'code'   => $code,
						'type'   => $type,
						'value'  => $value,
						'expiry' => $expiry,
						'status' => $status,
					);
					if ( 'fixed' === $type ) {
						$discounts[ $code ]['currency'] = $currency ? $currency : 'USD';
					}
					update_option( 'presspaywall_discounts', $discounts );
					
					// Initialize stats tracking for this code
					// (adding 0 creates the rows so the code shows up in the tracking table straight away)
					foreach ( array( 'clicks', 'registrations', 'subscriptions' ) as $ap_metric ) {
						PressPaywall_Counters::increment( 'discount', $code, $ap_metric, 0 );
					}

					echo '<div class="notice notice-success is-dismissible" style="margin-top: 15px;"><p>Discount coupon <strong>' . esc_html( $code ) . '</strong> created successfully!</p></div>';
				}
			}
		}

		// Handle Delete Discount Code
		if ( isset( $_GET['delete_discount'] ) && isset( $_GET['ap_nonce'] ) ) {
			if ( wp_verify_nonce( $_GET['ap_nonce'], 'presspaywall_delete_discount' ) ) {
				$del_code = strtoupper( sanitize_key( $_GET['delete_discount'] ) );
				$discounts = get_option( 'presspaywall_discounts', array() );
				if ( isset( $discounts[ $del_code ] ) ) {
					unset( $discounts[ $del_code ] );
					update_option( 'presspaywall_discounts', $discounts );
					echo '<div class="notice notice-success is-dismissible" style="margin-top: 15px;"><p>Discount coupon has been deleted.</p></div>';
				}
			}
		}
		?>
		<div class="wrap" style="padding-top: 10px;">
			<!-- Onboarding Card / Instructions -->
			<div class="dashboard-panel" style="margin-bottom: 30px; background: #faf5ff; border: 1px solid #d8b4fe; border-radius: 16px;">
				<div class="panel-header" style="background: rgba(168, 85, 247, 0.04); border-bottom: 1px solid rgba(168, 85, 247, 0.15); padding: 20px 24px;">
					<h4 style="color: #7c3aed; margin: 0; font-size: 16px; font-weight: 700;">How Campaign Discounts & Coupons Work</h4>
				</div>
				<div style="padding: 24px; line-height: 1.6; font-size: 13px; color: #475569;">
					<p style="margin-top: 0; font-weight: 500; font-size: 14px; color: #1e1b4b;">You can easily track promotional campaign performances by appending coupon parameters to your URLs:</p>
					<ul style="list-style-type: disc; margin-left: 20px; margin-bottom: 15px; display: flex; flex-direction: column; gap: 8px;">
						<li><strong>Format:</strong> <code>https://yourwebsite.com/?discount=MYCODE</code> or <code>https://yourwebsite.com/?coupon=MYCODE</code></li>
						<li><strong>Click Tracking:</strong> The system automatically logs when visitors click the link.</li>
						<li><strong>Session Sticky:</strong> A cookie stores the discount code for 30 days.</li>
						<li><strong>Conversion Funnel:</strong> If they register or subscribe while the cookie is active, their user account is tagged, and conversions are aggregated in the report below.</li>
					</ul>
					<p style="margin-bottom: 0;">Configure modal layouts, target rules, and promo text under the <a href="?page=presspaywall-settings&tab=promotions" style="color: #7c3aed; font-weight: 600; text-decoration: underline;">Settings &rarr; Promotions & Popups</a> tab.</p>
				</div>
			</div>

			<!-- Create & Manage Campaign Discounts Panel -->
			<div class="presspaywall-main-grid" style="grid-template-columns: 1fr 2fr; gap: 30px; margin-bottom: 30px; display: grid;">
				<!-- Left Card: Create Discount -->
				<div class="dashboard-panel" style="padding: 24px;">
					<div class="panel-header" style="padding: 0 0 15px 0; border-bottom: 1px solid #f1f5f9; margin-bottom: 15px;">
						<h4 style="margin: 0; font-size: 15px; font-weight: 700;">Create Discount Coupon</h4>
					</div>
					<form method="post" action="">
						<?php wp_nonce_field( 'presspaywall_create_discount', 'ap_discount_nonce' ); ?>
						<input type="hidden" name="ap_create_discount" value="1">
						
						<div style="margin-bottom: 15px;">
							<label style="display: block; font-weight: 600; margin-bottom: 5px; font-size: 13px;">Coupon Code</label>
							<input type="text" name="discount_code" required placeholder="e.g. SUMMER50" style="width: 100%; text-transform: uppercase; font-family: 'Outfit', sans-serif;">
							<p class="description" style="font-size: 11px;">Alphanumeric identifier (e.g. SAVE20).</p>
						</div>

						<div style="margin-bottom: 15px;">
							<label style="display: block; font-weight: 600; margin-bottom: 5px; font-size: 13px;">Discount Type</label>
							<select name="discount_type" style="width: 100%;">
								<option value="percentage">Percentage (%)</option>
								<option value="fixed">Fixed Amount</option>
							</select>
						</div>

						<div style="margin-bottom: 15px;">
							<label style="display: block; font-weight: 600; margin-bottom: 5px; font-size: 13px;">Currency (Fixed Amount only)</label>
							<select name="discount_currency" style="width: 100%;">
								<option value="USD">USD ($)</option>
								<option value="NGN">NGN (&#8358;)</option>
							</select>
							<p class="description" style="font-size: 11px;">A fixed-amount coupon only applies when the reader pays in this currency.</p>
						</div>

						<div style="margin-bottom: 15px;">
							<label style="display: block; font-weight: 600; margin-bottom: 5px; font-size: 13px;">Discount Value</label>
							<input type="number" name="discount_value" required step="0.01" min="0.01" placeholder="e.g. 20 (percentage: max 100)" style="width: 100%;">
							<p class="description" style="font-size: 11px;">Percentage rate (e.g. 20 for 20%) or dollar value.</p>
						</div>

						<div style="margin-bottom: 15px;">
							<label style="display: block; font-weight: 600; margin-bottom: 5px; font-size: 13px;">Expiry Date (Optional)</label>
							<input type="date" name="discount_expiry" style="width: 100%;">
						</div>

						<div style="margin-bottom: 20px;">
							<label style="display: block; font-weight: 600; margin-bottom: 5px; font-size: 13px;">Status</label>
							<select name="discount_status" style="width: 100%;">
								<option value="active">Active</option>
								<option value="disabled">Disabled</option>
							</select>
						</div>

						<button type="submit" class="button button-primary" style="width: 100%; padding: 6px; font-weight: 600;">＋ Generate Discount Code</button>
					</form>
				</div>

				<!-- Right Card: Active Coupons List -->
				<div class="dashboard-panel" style="padding: 24px;">
					<div class="panel-header" style="padding: 0 0 15px 0; border-bottom: 1px solid #f1f5f9; margin-bottom: 15px;">
						<h4 style="margin: 0; font-size: 15px; font-weight: 700;">Active Promotional Coupons</h4>
					</div>
					
					<?php
					$discounts = get_option( 'presspaywall_discounts', array() );
					if ( empty( $discounts ) ) :
					?>
						<p style="color: #64748b; font-style: italic; text-align: center; padding: 30px 0; margin: 0;">No coupon codes generated yet. Use the creation builder on the left to get started.</p>
					<?php else : ?>
						<table class="wp-list-table widefat fixed striped" style="border: none; box-shadow: none;">
							<thead>
								<tr>
									<th style="font-weight: 700; color: #0f172a; padding: 12px 8px; width: 25%;">Code</th>
									<th style="font-weight: 700; color: #0f172a; padding: 12px 8px; width: 20%;">Discount</th>
									<th style="font-weight: 700; color: #0f172a; padding: 12px 8px; width: 20%;">Expiry</th>
									<th style="font-weight: 700; color: #0f172a; padding: 12px 8px; width: 15%;">Status</th>
									<th style="font-weight: 700; color: #0f172a; padding: 12px 8px; width: 20%;">Actions</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $discounts as $code => $disc ) : 
									$type_lbl = $disc['type'] === 'percentage' ? '%' : ' ' . PressPaywall_Gateways::get_coupon_currency( $disc );
									$expiry_lbl = ! empty( $disc['expiry'] ) ? date( 'Y-m-d', strtotime( $disc['expiry'] ) ) : 'Never';
									$is_expired = ! empty( $disc['expiry'] ) && time() > strtotime( $disc['expiry'] . ' 23:59:59' );
									
									$badge_class = 'badge-casual';
									$status_lbl  = 'Active';
									if ( $disc['status'] === 'disabled' ) {
										$badge_class = 'badge-power';
										$status_lbl  = 'Disabled';
									} elseif ( $is_expired ) {
										$badge_class = 'badge-power';
										$status_lbl  = 'Expired';
									}
								?>
									<tr>
										<td style="padding: 12px 8px; font-weight: 700; color: #7c3aed;">
											<code><?php echo esc_html( $code ); ?></code>
										</td>
										<td style="padding: 12px 8px; font-weight: 600; color: #334155;">
											<?php echo esc_html( $disc['value'] . $type_lbl ); ?> Off
										</td>
										<td style="padding: 12px 8px; color: <?php echo $is_expired ? '#ef4444' : '#475569'; ?>;">
											<?php echo esc_html($expiry_lbl); ?>
										</td>
										<td style="padding: 12px 8px;">
											<span class="badge <?php echo $badge_class; ?>" style="font-size: 10px; padding: 2px 8px;"><?php echo $status_lbl; ?></span>
										</td>
										<td style="padding: 12px 8px;">
											<button type="button" class="button button-small ap-copy-link-btn" data-code="<?php echo esc_attr( $code ); ?>" style="font-weight: 500; padding: 2px 6px;">Copy Link</button>
											<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'delete_discount' => $code ) ), 'presspaywall_delete_discount', 'ap_nonce' ) ); ?>" class="button button-small button-link-delete" onclick="return confirm('Permanently delete this discount coupon?');" style="color: #ef4444; margin-left: 2px; padding: 2px 6px;">Delete</a>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<script>
							jQuery(document).ready(function($) {
								$('.ap-copy-link-btn').on('click', function() {
									var code = $(this).data('code');
									var promoUrl = '<?php echo esc_js( home_url( '/' ) ); ?>?discount=' + code;
									
									var temp = $('<input>');
									$('body').append(temp);
									temp.val(promoUrl).select();
									document.execCommand('copy');
									temp.remove();
									
									var originalText = $(this).text();
									var $btn = $(this);
									$btn.text('Copied!').css('background', '#22c55e').css('color', '#fff');
									setTimeout(function() {
										$btn.text(originalText).css('background', '').css('color', '');
									}, 1500);
								});
							});
						</script>
					<?php endif; ?>
				</div>
			</div>

			<!-- Promotions & Conversion Performance Panel -->
			<div class="dashboard-panel panel-promotions" style="margin-bottom: 30px;">
				<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center;">
					<h4>Promotions & Conversion Performance</h4>
					<form method="post" action="" style="margin: 0;">
						<?php wp_nonce_field( 'presspaywall_reset_promo_stats', 'ap_reset_promo_nonce' ); ?>
						<input type="submit" name="ap_reset_promo_stats" class="button button-link-delete" value="Reset Stats" onclick="return confirm('Are you sure you want to reset all promotional modal tracking statistics?');" style="color: #ef4444; text-decoration: none; font-size: 13px; font-weight: 500; cursor: pointer; background: none; border: none; padding: 0;">
					</form>
				</div>
				<div style="padding: 24px;">
					<?php
					$promo_stats = get_option( 'presspaywall_promo_stats', array() );
					$segments_def = array(
						'guest'         => array(
							'label' => 'Guests (Default)',
							'color' => '#64748b',
						),
						'free'          => array(
							'label' => 'Registered Free Users',
							'color' => '#3b82f6',
						),
						'expired'       => array(
							'label' => 'Expired Premium Users',
							'color' => '#ef4444',
						),
						'about_expire'  => array(
							'label' => 'About-To-Expire Premium Users',
							'color' => '#f97316',
						),
					);

					$total_promo_impressions = 0;
					$total_promo_clicks      = 0;

					foreach ( $segments_def as $key => $data ) {
						$impressions = isset( $promo_stats[ $key ]['impressions'] ) ? (int) $promo_stats[ $key ]['impressions'] : 0;
						$clicks      = isset( $promo_stats[ $key ]['clicks'] ) ? (int) $promo_stats[ $key ]['clicks'] : 0;
						$total_promo_impressions += $impressions;
						$total_promo_clicks      += $clicks;
					}
					?>
					<table class="wp-list-table widefat fixed striped" style="border: none; box-shadow: none;">
						<thead>
							<tr>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px; width: 35%;">Target Segment</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px; width: 20%;">Impressions</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px; width: 20%;">Clicks (CTA)</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px; width: 25%;">Click-Through Rate (CTR)</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $segments_def as $key => $data ) :
								$impressions = isset( $promo_stats[ $key ]['impressions'] ) ? (int) $promo_stats[ $key ]['impressions'] : 0;
								$clicks      = isset( $promo_stats[ $key ]['clicks'] ) ? (int) $promo_stats[ $key ]['clicks'] : 0;
								$ctr         = $impressions > 0 ? round( ( $clicks / $impressions ) * 100, 1 ) : 0.0;
								?>
								<tr>
									<td style="padding: 12px 16px; font-weight: 600;">
										<span style="display: inline-block; width: 8px; height: 8px; border-radius: 50%; background-color: <?php echo esc_attr( $data['color'] ); ?>; margin-right: 8px;"></span>
										<?php echo esc_html( $data['label'] ); ?>
									</td>
									<td style="padding: 12px 16px; font-size: 14px; font-weight: 500; color: #334155;">
										<?php echo number_format( $impressions ); ?>
									</td>
									<td style="padding: 12px 16px; font-size: 14px; font-weight: 500; color: #334155;">
										<?php echo number_format( $clicks ); ?>
									</td>
									<td style="padding: 12px 16px;">
										<div style="display: flex; align-items: center; gap: 8px;">
											<span style="font-size: 14px; font-weight: 700; color: #0f172a; min-width: 48px;"><?php echo $ctr; ?>%</span>
											<div style="background-color: #f1f5f9; border-radius: 9999px; height: 6px; width: 100px; overflow: hidden; display: inline-block;">
												<div style="background-color: <?php echo esc_attr( $data['color'] ); ?>; height: 100%; width: <?php echo min( 100, $ctr ); ?>%;"></div>
											</div>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
							<?php
							$total_ctr = $total_promo_impressions > 0 ? round( ( $total_promo_clicks / $total_promo_impressions ) * 100, 1 ) : 0.0;
							?>
							<tr style="background-color: #f8fafc; font-weight: 700; border-top: 2px solid #e2e8f0;">
								<td style="padding: 14px 16px; font-weight: 700; color: #0f172a;">Total / Performance Summary</td>
								<td style="padding: 14px 16px; font-size: 15px; font-weight: 700; color: #0f172a;"><?php echo number_format( $total_promo_impressions ); ?></td>
								<td style="padding: 14px 16px; font-size: 15px; font-weight: 700; color: #0f172a;"><?php echo number_format( $total_promo_clicks ); ?></td>
								<td style="padding: 14px 16px;">
									<div style="display: flex; align-items: center; gap: 8px;">
										<span style="font-size: 15px; font-weight: 700; color: #0f172a; min-width: 48px;"><?php echo $total_ctr; ?>%</span>
										<div style="background-color: #e2e8f0; border-radius: 9999px; height: 8px; width: 100px; overflow: hidden; display: inline-block;">
											<div style="background-color: #0f172a; height: 100%; width: <?php echo min( 100, $total_ctr ); ?>%;"></div>
										</div>
									</div>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</div>

			<!-- Discount Links Performance Panel -->
			<div class="dashboard-panel panel-discounts" style="margin-bottom: 30px;">
				<div class="panel-header" style="display: flex; justify-content: space-between; align-items: center;">
					<h4>Discount Link Tracking & Performance</h4>
				</div>
				<div style="padding: 24px;">
					<?php
					$discount_stats = get_option( 'presspaywall_discount_stats', array() );
					if ( empty( $discount_stats ) ) :
					?>
						<p style="color: #64748b; font-style: italic; margin: 0;">No discount links tracked yet. Share a link containing ?discount=CODE or ?coupon=CODE to track clicks and conversions.</p>
					<?php else : ?>
					<table class="wp-list-table widefat fixed striped" style="border: none; box-shadow: none;">
						<thead>
							<tr>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px;">Discount Code</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px;">Clicks</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px;">Registrations</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px;">Subscriptions</th>
								<th style="font-weight: 700; color: #0f172a; padding: 12px 16px;">Conversion Rate</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $discount_stats as $code => $data ) :
								$clicks = isset( $data['clicks'] ) ? (int) $data['clicks'] : 0;
								$regs = isset( $data['registrations'] ) ? (int) $data['registrations'] : 0;
								$subs = isset( $data['subscriptions'] ) ? (int) $data['subscriptions'] : 0;
								$conv = $clicks > 0 ? round( ( $subs / $clicks ) * 100, 1 ) : 0.0;
								?>
								<tr>
									<td style="padding: 12px 16px; font-weight: 600; color: #0f172a;"><?php echo esc_html( $code ); ?></td>
									<td style="padding: 12px 16px; font-size: 14px; color: #334155;"><?php echo number_format( $clicks ); ?></td>
									<td style="padding: 12px 16px; font-size: 14px; color: #334155;"><?php echo number_format( $regs ); ?></td>
									<td style="padding: 12px 16px; font-size: 14px; color: #334155;"><?php echo number_format( $subs ); ?></td>
									<td style="padding: 12px 16px; font-size: 14px; font-weight: 700; color: #10b981;"><?php echo $conv; ?>%</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * RENDER: Admin Settings Page wrapper dashboard layout.
	 */
	public function render_admin_settings() {
		$settings = get_option( 'presspaywall_settings', array() );

		// Set default fallbacks if missing
		$limit          = isset( $settings['free_limit'] ) ? (int) $settings['free_limit'] : 3;
		$period         = isset( $settings['reset_period'] ) ? $settings['reset_period'] : 'monthly';
		$title          = isset( $settings['paywall_title'] ) ? esc_attr( $settings['paywall_title'] ) : 'Read the full story with PressPaywall';
		$message        = isset( $settings['paywall_message'] ) ? esc_textarea( $settings['paywall_message'] ) : 'You have read your limit of free articles. Register to continue reading.';

		// Load custom transactional email templates with premium default fallbacks
		$default_welcome_subject = 'Welcome to {site_title}!';
		$default_welcome_title   = 'Welcome to Your Free Reader Account';
		$default_welcome_body    = "<p>Hello {username},</p>\n<p>Thank you for registering with <strong>{site_title}</strong>! We are thrilled to welcome you to our community of readers.</p>\n<p>With your new free account, you can read up to <strong>{free_limit} articles</strong> for free every <strong>{reset_period}</strong>.</p>\n<p>To view your reading progress, update your preferences, or change your password, simply log in and visit your profile dashboard.</p>\n<p style=\"text-align: center; margin: 30px 0;\">\n  <a href=\"{site_url}\" class=\"email-btn\" style=\"display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;\">Start Reading Now</a>\n</p>\n<p>Enjoy your reading!</p>";

		$default_success_subject = 'Your Premium Access Receipt - {invoice_id}';
		$default_success_title   = 'Subscription Payment Confirmed';
		$default_success_body    = "<p>Hello {username},</p>\n<p>Your payment has been successfully processed, and your premium subscription is now fully active! Thank you for supporting our journalism.</p>\n<table style=\"width: 100%; border-collapse: collapse; margin: 25px 0; font-size: 14px; border-top: 1px solid #f1f5f9;\">\n  <tr style=\"border-bottom: 1px solid #f1f5f9;\"><td style=\"padding: 10px 0; color: #64748b;\">Invoice Reference:</td><td style=\"padding: 10px 0; text-align: right; font-weight: 600;\">{invoice_id}</td></tr>\n  <tr style=\"border-bottom: 1px solid #f1f5f9;\"><td style=\"padding: 10px 0; color: #64748b;\">Payment Channel:</td><td style=\"padding: 10px 0; text-align: right; font-weight: 600;\">{gateway}</td></tr>\n  <tr style=\"border-bottom: 1px solid #f1f5f9;\"><td style=\"padding: 10px 0; color: #64748b;\">Amount Charged:</td><td style=\"padding: 10px 0; text-align: right; font-weight: 600; font-size: 16px; color: #0f172a;\">{amount} ({currency})</td></tr>\n  <tr style=\"border-bottom: 1px solid #f1f5f9;\"><td style=\"padding: 10px 0; color: #64748b;\">Billing Cycle:</td><td style=\"padding: 10px 0; text-align: right; font-weight: 600;\">{interval}</td></tr>\n  <tr style=\"border-bottom: 1px solid #f1f5f9;\"><td style=\"padding: 10px 0; color: #64748b;\">Valid Until:</td><td style=\"padding: 10px 0; text-align: right; font-weight: 600; color: #10b981;\">{expire_date}</td></tr>\n</table>\n<p>You now have unlimited bypass access to all articles and corporate features across the site.</p>\n<p style=\"text-align: center; margin: 30px 0;\">\n  <a href=\"{site_url}\" class=\"email-btn\" style=\"display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;\">Return to Reading</a>\n</p>";

		$default_reminder_subject = 'Action Required: Your subscription expires in {days} days';
		$default_reminder_title   = 'Renew Your Premium Access';
		$default_reminder_body    = "<p>Hello {username},</p>\n<p>This is a notification that your premium bypass subscription on <strong>{site_title}</strong> is set to expire in <strong>{days} days</strong> on <strong>{expire_date}</strong>.</p>\n<p>To prevent any disruption to your reading experience and keep enjoying unlimited access, please renew your subscription today.</p>\n<p style=\"text-align: center; margin: 30px 0;\">\n  <a href=\"{renew_url}\" class=\"email-btn\" style=\"display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;\">Renew Subscription Now</a>\n</p>";

		$default_expired_subject = 'Your Premium Access Has Expired - Resubscribe Today';
		$default_expired_title   = 'Subscription Expired';
		$default_expired_body    = "<p>Hello {username},</p>\n<p>Your premium bypass subscription on <strong>{site_title}</strong> expired on <strong>{expire_date}</strong>.</p>\n<p>As a result, your access has returned to the standard free tier limit. To restore unlimited access and remove all metered locks, please resubscribe today using the button below:</p>\n<p style=\"text-align: center; margin: 30px 0;\">\n  <a href=\"{renew_url}\" class=\"email-btn\" style=\"display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;\">Resubscribe Now</a>\n</p>";

		$default_reset_subject = 'Password Reset Request';
		$default_reset_title   = 'Reset Your Password';
		$default_reset_body    = "<p>Hello {username},</p>\n<p>We received a request to reset the password for your account on <strong>{site_title}</strong>.</p>\n<p>Click the button below to choose a new password:</p>\n<p style=\"text-align: center; margin: 30px 0;\">\n  <a href=\"{reset_url}\" class=\"email-btn\" style=\"display: inline-block; padding: 12px 30px; background-color: #3b82f6; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;\">Reset My Password</a>\n</p>\n<p>Or copy and paste this link into your browser:<br><a href=\"{reset_url}\">{reset_url}</a></p>\n<p>If you did not make this request, you can safely ignore this email. Your password will remain unchanged.</p>";

		$email_welcome_subject = ( isset( $settings['email_welcome_subject'] ) && '' !== trim( $settings['email_welcome_subject'] ) ) ? esc_attr( $settings['email_welcome_subject'] ) : esc_attr( $default_welcome_subject );
		$email_welcome_title   = ( isset( $settings['email_welcome_title'] ) && '' !== trim( $settings['email_welcome_title'] ) ) ? esc_attr( $settings['email_welcome_title'] ) : esc_attr( $default_welcome_title );
		$email_welcome_body    = ( isset( $settings['email_welcome_body'] ) && '' !== trim( $settings['email_welcome_body'] ) ) ? esc_textarea( $settings['email_welcome_body'] ) : esc_textarea( $default_welcome_body );

		$email_success_subject = ( isset( $settings['email_success_subject'] ) && '' !== trim( $settings['email_success_subject'] ) ) ? esc_attr( $settings['email_success_subject'] ) : esc_attr( $default_success_subject );
		$email_success_title   = ( isset( $settings['email_success_title'] ) && '' !== trim( $settings['email_success_title'] ) ) ? esc_attr( $settings['email_success_title'] ) : esc_attr( $default_success_title );
		$email_success_body    = ( isset( $settings['email_success_body'] ) && '' !== trim( $settings['email_success_body'] ) ) ? esc_textarea( $settings['email_success_body'] ) : esc_textarea( $default_success_body );

		$email_reminder_subject = ( isset( $settings['email_reminder_subject'] ) && '' !== trim( $settings['email_reminder_subject'] ) ) ? esc_attr( $settings['email_reminder_subject'] ) : esc_attr( $default_reminder_subject );
		$email_reminder_title   = ( isset( $settings['email_reminder_title'] ) && '' !== trim( $settings['email_reminder_title'] ) ) ? esc_attr( $settings['email_reminder_title'] ) : esc_attr( $default_reminder_title );
		$email_reminder_body    = ( isset( $settings['email_reminder_body'] ) && '' !== trim( $settings['email_reminder_body'] ) ) ? esc_textarea( $settings['email_reminder_body'] ) : esc_textarea( $default_reminder_body );

		$email_expired_subject = ( isset( $settings['email_expired_subject'] ) && '' !== trim( $settings['email_expired_subject'] ) ) ? esc_attr( $settings['email_expired_subject'] ) : esc_attr( $default_expired_subject );
		$email_expired_title   = ( isset( $settings['email_expired_title'] ) && '' !== trim( $settings['email_expired_title'] ) ) ? esc_attr( $settings['email_expired_title'] ) : esc_attr( $default_expired_title );
		$email_expired_body    = ( isset( $settings['email_expired_body'] ) && '' !== trim( $settings['email_expired_body'] ) ) ? esc_textarea( $settings['email_expired_body'] ) : esc_textarea( $default_expired_body );

		$email_reset_subject = ( isset( $settings['email_reset_subject'] ) && '' !== trim( $settings['email_reset_subject'] ) ) ? esc_attr( $settings['email_reset_subject'] ) : esc_attr( $default_reset_subject );
		$email_reset_title   = ( isset( $settings['email_reset_title'] ) && '' !== trim( $settings['email_reset_title'] ) ) ? esc_attr( $settings['email_reset_title'] ) : esc_attr( $default_reset_title );
		$email_reset_body    = ( isset( $settings['email_reset_body'] ) && '' !== trim( $settings['email_reset_body'] ) ) ? esc_textarea( $settings['email_reset_body'] ) : esc_textarea( $default_reset_body );
		
		// Master switches
		$global_enabled = isset( $settings['global_paywall_enabled'] ) ? (int) $settings['global_paywall_enabled'] : 1;
		$enable_metered = isset( $settings['enable_metered_wall'] ) ? (int) $settings['enable_metered_wall'] : 1;

		// GUI Customizer variables
		$accent_color = isset( $settings['paywall_accent_color'] ) ? esc_attr( $settings['paywall_accent_color'] ) : '#2563eb';
		$text_color   = isset( $settings['paywall_btn_text_color'] ) ? esc_attr( $settings['paywall_btn_text_color'] ) : '#ffffff';
		$bg_color     = isset( $settings['paywall_bg_color'] ) ? esc_attr( $settings['paywall_bg_color'] ) : '#0f172a';
		$logo_url     = isset( $settings['paywall_logo_url'] ) ? esc_url( $settings['paywall_logo_url'] ) : '';
		$opacity      = isset( $settings['paywall_opacity'] ) ? (float) $settings['paywall_opacity'] : 0.95;
		
		// Pricing configurations
		$b2c_price    = isset( $settings['b2c_price'] ) ? (float) $settings['b2c_price'] : 9.99;
		$b2c_currency = isset( $settings['b2c_currency'] ) ? $settings['b2c_currency'] : 'USD';
		$b2c_cycle    = isset( $settings['b2c_cycle'] ) ? $settings['b2c_cycle'] : 'monthly';

		// Multi-tier configurations
		$b2c_price_monthly    = isset( $settings['b2c_price_monthly'] ) ? (float) $settings['b2c_price_monthly'] : 9.99;
		$b2c_price_quarterly  = isset( $settings['b2c_price_quarterly'] ) ? (float) $settings['b2c_price_quarterly'] : 24.99;
		$b2c_price_biannually = isset( $settings['b2c_price_biannually'] ) ? (float) $settings['b2c_price_biannually'] : 44.99;
		$b2c_price_annually   = isset( $settings['b2c_price_annually'] ) ? (float) $settings['b2c_price_annually'] : 50.00;
		$b2c_price_lifetime   = isset( $settings['b2c_price_lifetime'] ) ? (float) $settings['b2c_price_lifetime'] : 199.99;

		$b2c_ngn_price_monthly    = isset( $settings['b2c_ngn_price_monthly'] ) ? (float) $settings['b2c_ngn_price_monthly'] : 7999;
		$b2c_ngn_price_quarterly  = isset( $settings['b2c_ngn_price_quarterly'] ) ? (float) $settings['b2c_ngn_price_quarterly'] : 19999;
		$b2c_ngn_price_biannually = isset( $settings['b2c_ngn_price_biannually'] ) ? (float) $settings['b2c_ngn_price_biannually'] : 35999;
		$b2c_ngn_price_annually   = isset( $settings['b2c_ngn_price_annually'] ) ? (float) $settings['b2c_ngn_price_annually'] : 50000;
		$b2c_ngn_price_lifetime   = isset( $settings['b2c_ngn_price_lifetime'] ) ? (float) $settings['b2c_ngn_price_lifetime'] : 149999;

		$b2c_enable_monthly    = isset( $settings['b2c_enable_monthly'] ) ? (int) $settings['b2c_enable_monthly'] : 1;
		$b2c_enable_quarterly  = isset( $settings['b2c_enable_quarterly'] ) ? (int) $settings['b2c_enable_quarterly'] : 1;
		$b2c_enable_biannually = isset( $settings['b2c_enable_biannually'] ) ? (int) $settings['b2c_enable_biannually'] : 1;
		$b2c_enable_annually   = isset( $settings['b2c_enable_annually'] ) ? (int) $settings['b2c_enable_annually'] : 1;
		$b2c_enable_lifetime   = isset( $settings['b2c_enable_lifetime'] ) ? (int) $settings['b2c_enable_lifetime'] : 1;

		// Stripe configurations
		$stripe_sec    = isset( $settings['stripe_secret_key'] ) ? esc_attr( $settings['stripe_secret_key'] ) : '';
		$stripe_pub    = isset( $settings['stripe_publishable_key'] ) ? esc_attr( $settings['stripe_publishable_key'] ) : '';
		$stripe_web    = isset( $settings['stripe_webhook_secret'] ) ? esc_attr( $settings['stripe_webhook_secret'] ) : '';

		// PayPal configurations
		$paypal_cid    = isset( $settings['paypal_client_id'] ) ? esc_attr( $settings['paypal_client_id'] ) : '';
		$paypal_sec    = isset( $settings['paypal_secret'] ) ? esc_attr( $settings['paypal_secret'] ) : '';
		$paypal_sand   = isset( $settings['paypal_sandbox'] ) ? (int) $settings['paypal_sandbox'] : 1;
		$paypal_hook   = isset( $settings['paypal_webhook_id'] ) ? esc_attr( $settings['paypal_webhook_id'] ) : '';

		// Paystack configurations
		$paystack_pub  = isset( $settings['paystack_public_key'] ) ? esc_attr( $settings['paystack_public_key'] ) : '';
		$paystack_sec  = isset( $settings['paystack_secret_key'] ) ? esc_attr( $settings['paystack_secret_key'] ) : '';
		$paystack_on   = isset( $settings['paystack_enabled'] ) ? (int) $settings['paystack_enabled'] : 0;

		// Flutterwave configurations
		$flutterwave_pub  = isset( $settings['flutterwave_public_key'] ) ? esc_attr( $settings['flutterwave_public_key'] ) : '';
		$flutterwave_sec  = isset( $settings['flutterwave_secret_key'] ) ? esc_attr( $settings['flutterwave_secret_key'] ) : '';
		$flutterwave_on   = isset( $settings['flutterwave_enabled'] ) ? (int) $settings['flutterwave_enabled'] : 0;
		$flutterwave_hash = isset( $settings['flutterwave_webhook_hash'] ) ? esc_attr( $settings['flutterwave_webhook_hash'] ) : '';

		$b2b_pricing    = isset( $settings['b2b_pricing_url'] ) ? esc_url( $settings['b2b_pricing_url'] ) : '';
		$b2b_duration   = isset( $settings['b2b_subscription_duration'] ) ? (int) $settings['b2b_subscription_duration'] : 365;
		$enable_segments = isset( $settings['enable_segments'] ) ? (int) $settings['enable_segments'] : 1;
		$casual_limit   = isset( $settings['segment_casual'] ) ? (int) $settings['segment_casual'] : 3;
		$engaged_limit  = isset( $settings['segment_engaged'] ) ? (int) $settings['segment_engaged'] : 8;

		$webhook_endpoint = PressPaywall_Gateways::webhook_url( 'stripe' );
		$webhook_style    = 'background: #f1f5f9; padding: 4px 8px; border-radius: 4px; font-size: 11px; user-select: all;';

		// B2C Plan Customizer options
		$b2c_plan_title    = isset( $settings['b2c_plan_title'] ) ? esc_attr( $settings['b2c_plan_title'] ) : 'Individual Premium';
		$b2c_plan_desc     = isset( $settings['b2c_plan_desc'] ) ? esc_attr( $settings['b2c_plan_desc'] ) : '';
		$b2c_plan_features = isset( $settings['b2c_plan_features'] ) ? esc_textarea( $settings['b2c_plan_features'] ) : '';
		$b2c_plan_cta      = isset( $settings['b2c_plan_cta'] ) ? esc_attr( $settings['b2c_plan_cta'] ) : 'Upgrade Now';

		// B2B Plan Customizer options
		$b2b_plan_title    = isset( $settings['b2b_plan_title'] ) ? esc_attr( $settings['b2b_plan_title'] ) : 'Enterprise Corporate';
		$b2b_plan_desc     = isset( $settings['b2b_plan_desc'] ) ? esc_attr( $settings['b2b_plan_desc'] ) : '';
		$b2b_plan_price    = isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99;
		$b2b_ngn_plan_price = isset( $settings['b2b_ngn_plan_price'] ) ? (float) $settings['b2b_ngn_plan_price'] : 39999.0;
		$b2b_plan_cycle    = isset( $settings['b2b_plan_cycle'] ) ? $settings['b2b_plan_cycle'] : 'monthly';
		$b2b_plan_features = isset( $settings['b2b_plan_features'] ) ? esc_textarea( $settings['b2b_plan_features'] ) : '';
		$b2b_plan_cta      = isset( $settings['b2b_plan_cta'] ) ? esc_attr( $settings['b2b_plan_cta'] ) : 'Register Organization';

		// Category & Tag locks & Registration fields
		$paywall_cats        = isset( $settings['paywall_categories'] ) ? (array) $settings['paywall_categories'] : array();
		$paywall_tags        = isset( $settings['paywall_tags'] ) ? (array) $settings['paywall_tags'] : array();
		$high_traffic_mode   = isset( $settings['high_traffic_mode'] ) ? (int) $settings['high_traffic_mode'] : 0;
		$paywall_scope       = isset( $settings['paywall_scope'] ) ? $settings['paywall_scope'] : 'restricted_only';
		$reg_collect_name    = isset( $settings['reg_collect_name'] ) ? (int) $settings['reg_collect_name'] : 1;
		$reg_collect_company = isset( $settings['reg_collect_company'] ) ? (int) $settings['reg_collect_company'] : 1;
		$reg_collect_job     = isset( $settings['reg_collect_job'] ) ? (int) $settings['reg_collect_job'] : 1;
		$reg_collect_phone   = isset( $settings['reg_collect_phone'] ) ? (int) $settings['reg_collect_phone'] : 1;

		// Promotional Announcement Modal settings
		$promo_enabled   = isset( $settings['promo_modal_enabled'] ) ? (int) $settings['promo_modal_enabled'] : 0;
		$promo_banner    = isset( $settings['promo_banner_url'] ) ? esc_url( $settings['promo_banner_url'] ) : '';
		$promo_text      = isset( $settings['promo_text'] ) ? $settings['promo_text'] : 'Check out our new updates!';
		$promo_cta_text  = isset( $settings['promo_cta_text'] ) ? esc_attr( $settings['promo_cta_text'] ) : 'Learn More';
		$promo_cta_url   = isset( $settings['promo_cta_url'] ) ? esc_url( $settings['promo_cta_url'] ) : '';
		if ( '#' === $promo_cta_url ) {
			$promo_cta_url = ''; // The old '#' default isn't a valid URL and would block the settings form from submitting.
		}

		// Targeted Messaging & Discount Modals Settings
		$promo_enabled_free        = isset( $settings['promo_enabled_free'] ) ? (int) $settings['promo_enabled_free'] : 0;
		$promo_banner_free         = isset( $settings['promo_banner_free'] ) ? esc_url( $settings['promo_banner_free'] ) : '';
		$promo_text_free           = isset( $settings['promo_text_free'] ) ? $settings['promo_text_free'] : 'Unlock the full power of premium insights! Upgrade to an Individual Plan today and get unlimited bypass access to all metered articles.';
		$promo_cta_text_free       = isset( $settings['promo_cta_text_free'] ) ? esc_attr( $settings['promo_cta_text_free'] ) : 'View Subscription Plans';
		$promo_cta_url_free        = isset( $settings['promo_cta_url_free'] ) ? esc_url( $settings['promo_cta_url_free'] ) : '';

		$promo_enabled_expired     = isset( $settings['promo_enabled_expired'] ) ? (int) $settings['promo_enabled_expired'] : 0;
		$promo_banner_expired      = isset( $settings['promo_banner_expired'] ) ? esc_url( $settings['promo_banner_expired'] ) : '';
		$promo_text_expired        = isset( $settings['promo_text_expired'] ) ? $settings['promo_text_expired'] : 'Your Premium Access has Expired! Re-subscribe today with our special renewal discount and continue enjoying unlimited bypass access.';
		$promo_cta_text_expired    = isset( $settings['promo_cta_text_expired'] ) ? esc_attr( $settings['promo_cta_text_expired'] ) : 'Renew Premium Plan';
		$promo_cta_url_expired     = isset( $settings['promo_cta_url_expired'] ) ? esc_url( $settings['promo_cta_url_expired'] ) : '';

		$promo_enabled_about_expire  = isset( $settings['promo_enabled_about_expire'] ) ? (int) $settings['promo_enabled_about_expire'] : 0;
		$promo_banner_about_expire   = isset( $settings['promo_banner_about_expire'] ) ? esc_url( $settings['promo_banner_about_expire'] ) : '';
		$promo_text_about_expire     = isset( $settings['promo_text_about_expire'] ) ? $settings['promo_text_about_expire'] : 'Don\'t lose your premium access! Your plan is set to expire soon. Extend your subscription today and keep reading uninterrupted.';
		$promo_cta_text_about_expire = isset( $settings['promo_cta_text_about_expire'] ) ? esc_attr( $settings['promo_cta_text_about_expire'] ) : 'Extend Subscription';
		$promo_cta_url_about_expire  = isset( $settings['promo_cta_url_about_expire'] ) ? esc_url( $settings['promo_cta_url_about_expire'] ) : '';


		?>
		<div class="wrap presspaywall-admin-wrap">
			<?php $this->render_admin_tabs_header( 'settings' ); ?>

			<?php
			// Custom admin pages don't print the options.php "Settings saved." message on their own.
			settings_errors();
			?>

			<!-- User-Friendly Settings Tabs Navigation -->
			<div class="settings-tabs-nav">
				<button type="button" class="tab-btn active" data-tab="general">General & Paywalls</button>
				<button type="button" class="tab-btn" data-tab="plans">Subscription Plans</button>
				<button type="button" class="tab-btn" data-tab="gateways">Payment Gateways</button>
				<button type="button" class="tab-btn" data-tab="branding">Branding & Style</button>
				<button type="button" class="tab-btn" data-tab="promotions">Promotions & Popups</button>
				<button type="button" class="tab-btn" data-tab="emails">Email Templates</button>
				<button type="button" class="tab-btn" data-tab="saas">SaaS Licensing</button>
			</div>

			<form method="post" action="options.php" class="presspaywall-settings-form">
				<?php settings_fields( 'presspaywall_options_group' ); ?>
				
				<!-- TAB 1: GENERAL & PAYWALLS -->
				<div class="tab-content active" id="tab-general">
					
					<!-- Panel 1: Master Lock & Toggles -->
					<div class="settings-panel">
						<h3>1. Master Lock & Metered Paywall Toggles</h3>
						<table class="form-table">
							<tr>
								<th scope="row">Master Paywall Switch</th>
								<td>
									<input type="hidden" name="presspaywall_settings[global_paywall_enabled]" value="0">
									<input name="presspaywall_settings[global_paywall_enabled]" type="checkbox" id="global_paywall_enabled" value="1" <?php checked( $global_enabled, 1 ); ?>>
									<label for="global_paywall_enabled"><strong>Enable Paywall locks globally across the site</strong></label>
									<p class="description">Turn off to completely deactivate the paywall, leaving all premium content open and accessible to all readers.</p>
								</td>
							</tr>
							<tr>
								<th scope="row">Metered Paywall Switch</th>
								<td>
									<input type="hidden" name="presspaywall_settings[enable_metered_wall]" value="0">
									<input name="presspaywall_settings[enable_metered_wall]" type="checkbox" id="enable_metered_wall" value="1" <?php checked( $enable_metered, 1 ); ?>>
									<label for="enable_metered_wall"><strong>Enable soft metered reading limits</strong></label>
									<p class="description">If enabled, readers receive a configurable number of free views. If disabled, non-subscribers are met with an **instant subscription lockout overlay** on any premium/restricted content.</p>
								</td>
							</tr>
							<tr class="metered-settings-row" <?php echo ! $enable_metered ? 'style="display:none;"' : ''; ?>>
								<th scope="row"><label for="free_limit">Free Article Limit</label></th>
								<td>
									<input name="presspaywall_settings[free_limit]" type="number" id="free_limit" value="<?php echo $limit; ?>" class="small-text" min="1" required>
									<p class="description">Number of free articles a guest or logged-in standard reader receives per tracking cycle.</p>
								</td>
							</tr>
							<tr class="metered-settings-row" <?php echo ! $enable_metered ? 'style="display:none;"' : ''; ?>>
								<th scope="row"><label for="guest_ip_view_cap">Guest Reads per Network</label></th>
								<td>
									<input name="presspaywall_settings[guest_ip_view_cap]" type="number" id="guest_ip_view_cap" value="<?php echo isset( $settings['guest_ip_view_cap'] ) ? (int) $settings['guest_ip_view_cap'] : 10; ?>" class="small-text" min="0">
									<p class="description">Most different articles that guests and unconfirmed accounts on one IP address can open per tracking cycle, so clearing cookies doesn't reset the free article. Offices and mobile networks share IPs, so keep this generous. 0 turns it off.</p>
								</td>
							</tr>
							<tr class="metered-settings-row" <?php echo ! $enable_metered ? 'style="display:none;"' : ''; ?>>
								<th scope="row"><label for="reset_period">Tracking Cycle Duration</label></th>
								<td>
									<select name="presspaywall_settings[reset_period]" id="reset_period">
										<option value="daily" <?php selected( $period, 'daily' ); ?>>Daily (24 Hours)</option>
										<option value="weekly" <?php selected( $period, 'weekly' ); ?>>Weekly (7 Days)</option>
										<option value="monthly" <?php selected( $period, 'monthly' ); ?>>Monthly (30 Days)</option>
									</select>
									<p class="description">How frequently article meters reset back to zero.</p>
								</td>
							</tr>
							<tr>
								<th scope="row">Paywall Categories Restriction</th>
								<td>
									<div class="ap-categories-checker-list" style="max-height: 200px; overflow-y: auto; border: 1px solid #cbd5e1; padding: 12px; border-radius: 8px; background: #fafafa; max-width: 500px;">
										<?php 
										$categories = get_categories( array( 'hide_empty' => false ) );
										if ( empty( $categories ) ) {
											echo '<span style="color:#64748b; font-size:12px;">No categories found. Create categories in Posts &rarr; Categories first.</span>';
										} else {
											foreach ( $categories as $cat ) {
												$checked = in_array( $cat->term_id, $paywall_cats ) ? 'checked' : '';
												echo '<label style="display:block; margin-bottom: 6px; font-size:13px; color:#334155; cursor:pointer;">';
												echo '<input type="checkbox" name="presspaywall_settings[paywall_categories][]" value="' . esc_attr( $cat->term_id ) . '" ' . $checked . ' style="margin-right: 8px;">';
												echo esc_html( $cat->name ) . ' <span style="color:#94a3b8; font-size:11px;">(' . $cat->count . ' posts)</span>';
												echo '</label>';
											}
										}
										?>
									</div>
									<p class="description">Select which post categories are subject to the paywall. **Leave all unchecked** to automatically apply the paywall locks to all post categories across the entire site (free access to posts outside unchecked selections).</p>
								</td>
							</tr>
							<tr>
								<th scope="row">Paywall Tags Restriction</th>
								<td>
									<div class="ap-tags-checker-list" style="max-height: 200px; overflow-y: auto; border: 1px solid #cbd5e1; padding: 12px; border-radius: 8px; background: #fafafa; max-width: 500px;">
										<?php 
										$tags = get_tags( array( 'hide_empty' => false ) );
										if ( empty( $tags ) ) {
											echo '<span style="color:#64748b; font-size:12px;">No tags found. Add tags in Posts &rarr; Tags first.</span>';
										} else {
											foreach ( $tags as $tag ) {
												$checked = in_array( $tag->term_id, $paywall_tags ) ? 'checked' : '';
												echo '<label style="display:block; margin-bottom: 6px; font-size:13px; color:#334155; cursor:pointer;">';
												echo '<input type="checkbox" name="presspaywall_settings[paywall_tags][]" value="' . esc_attr( $tag->term_id ) . '" ' . $checked . ' style="margin-right: 8px;">';
												echo esc_html( $tag->name ) . ' <span style="color:#94a3b8; font-size:11px;">(' . $tag->count . ' posts)</span>';
												echo '</label>';
											}
										}
										?>
									</div>
									<p class="description">Select which post tags are subject to the paywall. Posts that match any selected category OR tag will be locked behind the paywall.</p>
								</td>
							</tr>
							<tr>
								<th scope="row">Meter Scope & Lock Mode</th>
								<td>
									<select name="presspaywall_settings[paywall_scope]" id="paywall_scope">
										<option value="restricted_only" <?php selected( $paywall_scope, 'restricted_only' ); ?>>Lock Restricted Categories Only (Ignore Free Content)</option>
										<option value="hybrid_meter" <?php selected( $paywall_scope, 'hybrid_meter' ); ?>>Count All Views, But Lock Restricted Categories Only</option>
										<option value="global_lock" <?php selected( $paywall_scope, 'global_lock' ); ?>>Count All Views, and Lock All Content Globally</option>
									</select>
									<p class="description">Determine how the Metered Paywall interacts with Free vs. Restricted content:
										<br>• <strong>Lock Restricted Only:</strong> The meter only counts views on restricted categories, and only locks those categories.
										<br>• <strong>Count All, Lock Restricted:</strong> Views on both free and restricted posts increment the meter, but only restricted posts are locked once the limit is reached.
										<br>• <strong>Global Lock:</strong> Views on all posts increment the meter. Once the limit is reached, all posts (both free and restricted categories) are locked.
									</p>
								</td>
							</tr>
							<tr>
								<th scope="row">High-Traffic Cache-Safe Mode</th>
								<td>
									<input type="hidden" name="presspaywall_settings[high_traffic_mode]" value="0">
									<input name="presspaywall_settings[high_traffic_mode]" type="checkbox" id="high_traffic_mode" value="1" <?php checked( $high_traffic_mode, 1 ); ?>>
									<label for="high_traffic_mode"><strong>Enable High-Traffic Cache-Safe Hybrid Paywall</strong></label>
									<p class="description">Recommended for websites with high volume and server traffic using Page Caching (Cloudflare, Nginx, Varnish, Redis, or WP Super Cache).
										<br>• <strong>How it works:</strong> Instead of executing full content checks server-side (which gets cached incorrectly), the server output is rendered in a cache-safe, obfuscated format. Fast client-side JavaScript then performs access verification.
										<br>• <strong>Zero Server Load:</strong> For logged-in active subscribers, access is validated instantly in the browser via a secure local check (no database queries or AJAX requests needed).
									</p>
								</td>
							</tr>
						</table>
					</div>

					<script>
						jQuery(document).ready(function($) {
							$('#enable_metered_wall').on('change', function() {
								if ($(this).is(':checked')) {
									$('.metered-settings-row').fadeIn(200);
								} else {
									$('.metered-settings-row').fadeOut(150);
								}
							});
						});
					</script>

					<!-- Panel 2: Paywall Gate Display -->
					<div class="settings-panel">
						<h3>2. Paywall Gate Display</h3>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="paywall_title">Paywall Lock Title</label></th>
								<td>
									<input name="presspaywall_settings[paywall_title]" type="text" id="paywall_title" value="<?php echo esc_attr( $title ); ?>" class="regular-text" required>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paywall_message">Paywall Lock Message</label></th>
								<td>
									<textarea name="presspaywall_settings[paywall_message]" id="paywall_message" rows="4" class="large-text" required><?php echo esc_textarea( $message ); ?></textarea>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 3: Automated Audience Segmentation -->
					<div class="settings-panel">
						<h3>3. Automated Audience Segmentation</h3>
						<table class="form-table">
							<tr>
								<th scope="row">Enable Segmentation</th>
								<td>
									<input type="hidden" name="presspaywall_settings[enable_segments]" value="0">
									<input name="presspaywall_settings[enable_segments]" type="checkbox" id="enable_segments" value="1" <?php checked( $enable_segments, 1 ); ?>>
									<label for="enable_segments">Track reader segments dynamically</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="segment_casual">Casual Segment Threshold (Reads)</label></th>
								<td>
									<input name="presspaywall_settings[segment_casual]" type="number" id="segment_casual" value="<?php echo $casual_limit; ?>" class="small-text" min="1" required>
									<p class="description">Maximum lifetime article reads to classify as a "Casual Reader" (e.g. 3 reads).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="segment_engaged">Engaged Segment Threshold (Reads)</label></th>
								<td>
									<input name="presspaywall_settings[segment_engaged]" type="number" id="segment_engaged" value="<?php echo $engaged_limit; ?>" class="small-text" min="1" required>
									<p class="description">Maximum lifetime article reads to classify as an "Engaged Reader" (above this limit defaults to "Power Reader").</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 4: User Registration Custom Fields Builder -->
					<div class="settings-panel">
						<h3>4. User Registration Custom Fields Builder</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">Select which custom fields to collect from B2C and B2B subscribers on the dynamic signup forms.</p>
						<table class="form-table">
							<tr>
								<th scope="row">Collect Full Name</th>
								<td>
									<input type="hidden" name="presspaywall_settings[reg_collect_name]" value="0">
									<input name="presspaywall_settings[reg_collect_name]" type="checkbox" id="reg_collect_name" value="1" <?php checked( $reg_collect_name, 1 ); ?>>
									<label for="reg_collect_name"><strong>Require First Name & Last Name</strong></label>
								</td>
							</tr>
							<tr>
								<th scope="row">Collect Company Name</th>
								<td>
									<input type="hidden" name="presspaywall_settings[reg_collect_company]" value="0">
									<input name="presspaywall_settings[reg_collect_company]" type="checkbox" id="reg_collect_company" value="1" <?php checked( $reg_collect_company, 1 ); ?>>
									<label for="reg_collect_company"><strong>Require Company / Organization Name</strong></label>
								</td>
							</tr>
							<tr>
								<th scope="row">Collect Job Title</th>
								<td>
									<input type="hidden" name="presspaywall_settings[reg_collect_job]" value="0">
									<input name="presspaywall_settings[reg_collect_job]" type="checkbox" id="reg_collect_job" value="1" <?php checked( $reg_collect_job, 1 ); ?>>
									<label for="reg_collect_job"><strong>Require Professional Job Title</strong></label>
								</td>
							</tr>
							<tr>
								<th scope="row">Collect Phone Number</th>
								<td>
									<input type="hidden" name="presspaywall_settings[reg_collect_phone]" value="0">
									<input name="presspaywall_settings[reg_collect_phone]" type="checkbox" id="reg_collect_phone" value="1" <?php checked( $reg_collect_phone, 1 ); ?>>
									<label for="reg_collect_phone"><strong>Require Phone Number</strong></label>
								</td>
							</tr>
						</table>
					</div>

				</div>

				<!-- TAB 2: SUBSCRIPTION PLANS -->
				<div class="tab-content" id="tab-plans">
					
					<!-- Panel 5: B2C Subscriber Plan Builder -->
					<div class="settings-panel">
						<h3>5. B2C Subscriber Plan Builder</h3>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="b2c_plan_title">B2C Plan Title</label></th>
								<td>
									<input name="presspaywall_settings[b2c_plan_title]" type="text" id="b2c_plan_title" value="<?php echo $b2c_plan_title; ?>" class="regular-text" required placeholder="Individual Premium">
									<p class="description">Main title displayed on your B2C Individual subscription card.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2c_plan_desc">B2C Plan Description</label></th>
								<td>
									<input name="presspaywall_settings[b2c_plan_desc]" type="text" id="b2c_plan_desc" value="<?php echo $b2c_plan_desc; ?>" class="large-text" placeholder="Unlock unlimited bypass access to all metered content." style="width: 100%; max-width: 500px;">
									<p class="description">Detailed subtitle explaining what individual readers get.</p>
								</td>
							</tr>
							<tr>
								<th scope="row">Plan Tiers Configurations</th>
								<td>
									<div class="ap-tiers-editor-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; max-width: 900px;">
										
										<div class="ap-tier-editor-card" style="border: 1px solid #cbd5e1; padding: 12px; border-radius: 8px; background: #f8fafc;">
											<label style="display: flex; align-items: center; gap: 8px; font-weight: 600; margin-bottom: 8px; color: #0f172a; font-size:13px; cursor:pointer;">
												<input type="hidden" name="presspaywall_settings[b2c_enable_monthly]" value="0">
												<input name="presspaywall_settings[b2c_enable_monthly]" type="checkbox" id="b2c_enable_monthly" value="1" <?php checked( $b2c_enable_monthly, 1 ); ?>>
												Monthly Plan
											</label>
											<div style="display: flex; flex-direction: column; gap: 6px;">
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">USD:</span>
													<input name="presspaywall_settings[b2c_price_monthly]" type="number" step="0.01" value="<?php echo $b2c_price_monthly; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">NGN:</span>
													<input name="presspaywall_settings[b2c_ngn_price_monthly]" type="number" step="1" value="<?php echo $b2c_ngn_price_monthly; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
											</div>
										</div>

										<div class="ap-tier-editor-card" style="border: 1px solid #cbd5e1; padding: 12px; border-radius: 8px; background: #f8fafc;">
											<label style="display: flex; align-items: center; gap: 8px; font-weight: 600; margin-bottom: 8px; color: #0f172a; font-size:13px; cursor:pointer;">
												<input type="hidden" name="presspaywall_settings[b2c_enable_quarterly]" value="0">
												<input name="presspaywall_settings[b2c_enable_quarterly]" type="checkbox" id="b2c_enable_quarterly" value="1" <?php checked( $b2c_enable_quarterly, 1 ); ?>>
												Quarterly Plan
											</label>
											<div style="display: flex; flex-direction: column; gap: 6px;">
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">USD:</span>
													<input name="presspaywall_settings[b2c_price_quarterly]" type="number" step="0.01" value="<?php echo $b2c_price_quarterly; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">NGN:</span>
													<input name="presspaywall_settings[b2c_ngn_price_quarterly]" type="number" step="1" value="<?php echo $b2c_ngn_price_quarterly; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
											</div>
										</div>

										<div class="ap-tier-editor-card" style="border: 1px solid #cbd5e1; padding: 12px; border-radius: 8px; background: #f8fafc;">
											<label style="display: flex; align-items: center; gap: 8px; font-weight: 600; margin-bottom: 8px; color: #0f172a; font-size:13px; cursor:pointer;">
												<input type="hidden" name="presspaywall_settings[b2c_enable_biannually]" value="0">
												<input name="presspaywall_settings[b2c_enable_biannually]" type="checkbox" id="b2c_enable_biannually" value="1" <?php checked( $b2c_enable_biannually, 1 ); ?>>
												Bi-Annually Plan
											</label>
											<div style="display: flex; flex-direction: column; gap: 6px;">
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">USD:</span>
													<input name="presspaywall_settings[b2c_price_biannually]" type="number" step="0.01" value="<?php echo $b2c_price_biannually; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">NGN:</span>
													<input name="presspaywall_settings[b2c_ngn_price_biannually]" type="number" step="1" value="<?php echo $b2c_ngn_price_biannually; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
											</div>
										</div>

										<div class="ap-tier-editor-card" style="border: 1px solid #cbd5e1; padding: 12px; border-radius: 8px; background: #f8fafc;">
											<label style="display: flex; align-items: center; gap: 8px; font-weight: 600; margin-bottom: 8px; color: #0f172a; font-size:13px; cursor:pointer;">
												<input type="hidden" name="presspaywall_settings[b2c_enable_annually]" value="0">
												<input name="presspaywall_settings[b2c_enable_annually]" type="checkbox" id="b2c_enable_annually" value="1" <?php checked( $b2c_enable_annually, 1 ); ?>>
												Annually Plan
											</label>
											<div style="display: flex; flex-direction: column; gap: 6px;">
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">USD:</span>
													<input name="presspaywall_settings[b2c_price_annually]" type="number" step="0.01" value="<?php echo $b2c_price_annually; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">NGN:</span>
													<input name="presspaywall_settings[b2c_ngn_price_annually]" type="number" step="1" value="<?php echo $b2c_ngn_price_annually; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
											</div>
										</div>

										<div class="ap-tier-editor-card" style="border: 1px solid #cbd5e1; padding: 12px; border-radius: 8px; background: #f8fafc;">
											<label style="display: flex; align-items: center; gap: 8px; font-weight: 600; margin-bottom: 8px; color: #0f172a; font-size:13px; cursor:pointer;">
												<input type="hidden" name="presspaywall_settings[b2c_enable_lifetime]" value="0">
												<input name="presspaywall_settings[b2c_enable_lifetime]" type="checkbox" id="b2c_enable_lifetime" value="1" <?php checked( $b2c_enable_lifetime, 1 ); ?>>
												Lifetime Plan
											</label>
											<div style="display: flex; flex-direction: column; gap: 6px;">
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">USD:</span>
													<input name="presspaywall_settings[b2c_price_lifetime]" type="number" step="0.01" value="<?php echo $b2c_price_lifetime; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
												<div style="display: flex; align-items: center; gap: 6px;">
													<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">NGN:</span>
													<input name="presspaywall_settings[b2c_ngn_price_lifetime]" type="number" step="1" value="<?php echo $b2c_ngn_price_lifetime; ?>" style="width: 80px; padding: 4px; font-size:12px;" required>
												</div>
											</div>
										</div>
										<?php
										$custom_plans = isset( $settings['custom_plans'] ) ? $settings['custom_plans'] : array();
										if ( is_array( $custom_plans ) ) {
											foreach ( $custom_plans as $idx => $cplan ) {
												?>
												<div class="ap-tier-editor-card custom-tier-card" style="border: 1px solid #10b981; padding: 12px; border-radius: 8px; background: #ecfdf5; position: relative;">
													<button type="button" class="ap-delete-custom-plan" style="position: absolute; right: 8px; top: 8px; background: none; border: none; color: #ef4444; font-weight: bold; cursor: pointer; font-size: 14px; padding: 0;">&times;</button>
													<div style="margin-bottom: 8px; padding-right: 15px;">
														<input name="presspaywall_settings[custom_plans][<?php echo $idx; ?>][name]" type="text" value="<?php echo esc_attr( $cplan['name'] ); ?>" placeholder="Plan Name (e.g. Weekly)" style="width: 100%; font-size:12px; font-weight:600; padding: 4px;" required>
													</div>
													<div style="display: flex; flex-direction: column; gap: 6px;">
														<div style="display: flex; align-items: center; gap: 6px;">
															<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">Days:</span>
															<input name="presspaywall_settings[custom_plans][<?php echo $idx; ?>][days]" type="number" min="1" value="<?php echo (int) $cplan['days']; ?>" placeholder="7" style="width: 80px; padding: 4px; font-size:12px;" required>
														</div>
														<div style="display: flex; align-items: center; gap: 6px;">
															<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">USD:</span>
															<input name="presspaywall_settings[custom_plans][<?php echo $idx; ?>][price_usd]" type="number" step="0.01" value="<?php echo (float) $cplan['price_usd']; ?>" placeholder="2.99" style="width: 80px; padding: 4px; font-size:12px;" required>
														</div>
														<div style="display: flex; align-items: center; gap: 6px;">
															<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">NGN:</span>
															<input name="presspaywall_settings[custom_plans][<?php echo $idx; ?>][price_ngn]" type="number" step="1" value="<?php echo (float) $cplan['price_ngn']; ?>" placeholder="2500" style="width: 80px; padding: 4px; font-size:12px;" required>
														</div>
													</div>
												</div>
												<?php
											}
										}
										?>

									</div>
									<div style="margin-top: 15px;">
										<button type="button" id="ap-add-custom-plan-btn" class="button" style="background: #ecfdf5; border-color: #10b981; color: #047857; font-weight: 600;">＋ Add Custom Plan Tier</button>
									</div>
									<p class="description">Select which plan options to enable for B2C readers and customize their pricing rates. You can also add more custom subscription plans using the button above.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2c_currency">B2C Currency Code</label></th>
								<td>
									<select name="presspaywall_settings[b2c_currency]" id="b2c_currency">
										<option value="USD" <?php selected( $b2c_currency, 'USD' ); ?>>USD ($)</option>
										<option value="EUR" <?php selected( $b2c_currency, 'EUR' ); ?>>EUR (&euro;)</option>
										<option value="GBP" <?php selected( $b2c_currency, 'GBP' ); ?>>GBP (&pound;)</option>
										<option value="NGN" <?php selected( $b2c_currency, 'NGN' ); ?>>NGN (&#8358;)</option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2c_plan_features">B2C Features List</label></th>
								<td>
									<textarea name="presspaywall_settings[b2c_plan_features]" id="b2c_plan_features" rows="5" class="large-text" placeholder="Unlimited article views&#10;Ad-free experience" style="width: 100%; max-width: 500px;"><?php echo $b2c_plan_features; ?></textarea>
									<p class="description">Features included in this plan (enter **one feature per line** to render beautiful checkmarks).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2c_plan_cta">B2C Button CTA Label</label></th>
								<td>
									<input name="presspaywall_settings[b2c_plan_cta]" type="text" id="b2c_plan_cta" value="<?php echo $b2c_plan_cta; ?>" class="regular-text" required placeholder="Upgrade Now">
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 6: B2B Corporate Plan Builder -->
					<div class="settings-panel">
						<h3>6. B2B Corporate Plan Builder</h3>
						<table class="form-table">
							<?php $show_b2b_plans = ! isset( $settings['show_b2b_plans'] ) || (int) $settings['show_b2b_plans'] === 1; ?>
							<tr>
								<th scope="row">Show Corporate / B2B Plans</th>
								<td>
									<!-- Hidden 0 so that unticking the box is actually saved -->
									<input type="hidden" name="presspaywall_settings[show_b2b_plans]" value="0">
									<input name="presspaywall_settings[show_b2b_plans]" type="checkbox" id="show_b2b_plans" value="1" <?php checked( $show_b2b_plans ); ?>>
									<label for="show_b2b_plans"><strong>Display the corporate / B2B subscription plan on the frontend</strong></label>
									<p class="description">Untick to hide the B2B plan from the pricing page, the "Corporate" option on the signup form and the B2B option in the reader's Upgrade Account tab. Existing corporate accounts and their teams keep working.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_plan_title">B2B Plan Title</label></th>
								<td>
									<input name="presspaywall_settings[b2b_plan_title]" type="text" id="b2b_plan_title" value="<?php echo $b2b_plan_title; ?>" class="regular-text" required placeholder="Enterprise Corporate">
									<p class="description">Main title displayed on your B2B Corporate subscription card.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_plan_desc">B2B Plan Description</label></th>
								<td>
									<input name="presspaywall_settings[b2b_plan_desc]" type="text" id="b2b_plan_desc" value="<?php echo $b2b_plan_desc; ?>" class="large-text" placeholder="Sleek organizational bypass access with whitelisted domains." style="width: 100%; max-width: 500px;">
									<p class="description">Detailed subtitle explaining corporate seat benefits.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_plan_price">B2B Price Per Seat (USD)</label></th>
								<td>
									<input name="presspaywall_settings[b2b_plan_price]" type="number" step="0.01" id="b2b_plan_price" value="<?php echo $b2b_plan_price; ?>" class="small-text" required>
									<span style="margin-left: 10px; font-size: 13px; color: #64748b; vertical-align: middle;">USD base price per user seat.</span>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_ngn_plan_price">B2B Price Per Seat (NGN)</label></th>
								<td>
									<input name="presspaywall_settings[b2b_ngn_plan_price]" type="number" step="1" id="b2b_ngn_plan_price" value="<?php echo $b2b_ngn_plan_price; ?>" class="small-text" required>
									<span style="margin-left: 10px; font-size: 13px; color: #64748b; vertical-align: middle;">NGN base price per user seat.</span>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_discount_threshold">B2B Discount Threshold (Seats)</label></th>
								<td>
									<input name="presspaywall_settings[b2b_discount_threshold]" type="number" id="b2b_discount_threshold" value="<?php echo isset( $settings['b2b_discount_threshold'] ) ? (int) $settings['b2b_discount_threshold'] : 10; ?>" class="small-text" required>
									<span style="margin-left: 10px; font-size: 13px; color: #64748b; vertical-align: middle;">Seat count threshold where high volume discount takes effect.</span>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_discount_low">Discount % Below Threshold</label></th>
								<td>
									<input name="presspaywall_settings[b2b_discount_low]" type="number" step="0.1" id="b2b_discount_low" value="<?php echo isset( $settings['b2b_discount_low'] ) ? (float) $settings['b2b_discount_low'] : 5.0; ?>" class="small-text" required>%
									<span style="margin-left: 10px; font-size: 13px; color: #64748b; vertical-align: middle;">Discount applied for user counts below threshold.</span>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_discount_high">Discount % At/Above Threshold</label></th>
								<td>
									<input name="presspaywall_settings[b2b_discount_high]" type="number" step="0.1" id="b2b_discount_high" value="<?php echo isset( $settings['b2b_discount_high'] ) ? (float) $settings['b2b_discount_high'] : 10.0; ?>" class="small-text" required>%
									<span style="margin-left: 10px; font-size: 13px; color: #64748b; vertical-align: middle;">Discount applied for user counts at or above threshold.</span>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_plan_cycle">B2B Billing Cycle</label></th>
								<td>
									<select name="presspaywall_settings[b2b_plan_cycle]" id="b2b_plan_cycle">
										<option value="monthly" <?php selected( $b2b_plan_cycle, 'monthly' ); ?>>Monthly</option>
										<option value="yearly" <?php selected( $b2b_plan_cycle, 'yearly' ); ?>>Yearly</option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_plan_features">B2B Features List</label></th>
								<td>
									<textarea name="presspaywall_settings[b2b_plan_features]" id="b2b_plan_features" rows="5" class="large-text" placeholder="Unlimited seats whitelist&#10;Self-service portal" style="width: 100%; max-width: 500px;"><?php echo $b2b_plan_features; ?></textarea>
									<p class="description">Features included in B2B plan (enter **one feature per line**).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_plan_cta">B2B Button CTA Label</label></th>
								<td>
									<input name="presspaywall_settings[b2b_plan_cta]" type="text" id="b2b_plan_cta" value="<?php echo $b2b_plan_cta; ?>" class="regular-text" required placeholder="Register Organization">
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 7: B2B / Corporate Account Preferences -->
					<div class="settings-panel">
						<h3>7. B2B / Corporate Account Preferences</h3>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="b2b_pricing_url">B2B Corporate Page URL</label></th>
								<td>
									<input name="presspaywall_settings[b2b_pricing_url]" type="url" id="b2b_pricing_url" value="<?php echo esc_url( $b2b_pricing ); ?>" class="regular-text" placeholder="https://yoursite.com/pricing-corporate">
									<p class="description">If set, a corporate pitch/purchase button is integrated directly inside the paywall lock overlays.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="b2b_subscription_duration">B2B Subscription Duration (Days)</label></th>
								<td>
									<input name="presspaywall_settings[b2b_subscription_duration]" type="number" id="b2b_subscription_duration" value="<?php echo $b2b_duration; ?>" class="small-text" min="1" required>
									<p class="description">Validity period for corporate organization accounts upon B2B registration (defaults to 365 days).</p>
								</td>
							</tr>
						</table>
					</div>

				</div>

				<!-- TAB 3: PAYMENT GATEWAYS -->
				<div class="tab-content" id="tab-gateways">

					<!-- Currency routing: one gateway per currency -->
					<?php $ap_gateways = PressPaywall_Gateways::payment_gateways( $settings ); ?>
					<div class="settings-panel">
						<h3>Payment Gateway per Currency</h3>
						<p class="description">Readers paying in Naira and readers paying in US dollars each see only the gateway chosen here; the other gateways are hidden for that currency and refused by the server. Each list shows the gateways that can collect that currency.</p>
						<table class="form-table">
							<?php foreach ( array( 'NGN' => 'Naira (NGN) payments', 'USD' => 'US dollar (USD) payments' ) as $ap_cur => $ap_label ) :
								$ap_key      = 'gateway_' . strtolower( $ap_cur );
								$ap_selected = PressPaywall_Gateways::gateway_for_currency( $ap_cur, $settings );
								?>
								<tr>
									<th scope="row"><label for="<?php echo esc_attr( $ap_key ); ?>"><?php echo esc_html( $ap_label ); ?></label></th>
									<td>
										<select name="presspaywall_settings[<?php echo esc_attr( $ap_key ); ?>]" id="<?php echo esc_attr( $ap_key ); ?>">
											<?php foreach ( $ap_gateways as $ap_gw => $ap_info ) :
												if ( ! in_array( $ap_cur, $ap_info['currencies'], true ) ) {
													continue;
												}
												?>
												<option value="<?php echo esc_attr( $ap_gw ); ?>" <?php selected( $ap_selected, $ap_gw ); ?>><?php echo esc_html( $ap_info['label'] . ( $ap_info['configured'] ? '' : ' (not set up)' ) ); ?></option>
											<?php endforeach; ?>
											<option value="any" <?php selected( $ap_selected, '' ); ?>>Any enabled gateway</option>
										</select>
										<?php if ( '' !== $ap_selected && empty( $ap_gateways[ $ap_selected ]['configured'] ) ) : ?>
											<p class="description" style="color: #b91c1c;"><strong><?php echo esc_html( $ap_gateways[ $ap_selected ]['label'] ); ?> is not set up yet</strong>: add its keys (and enable it), or readers paying in <?php echo esc_html( $ap_cur ); ?> will have no way to pay.</p>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</table>
						<p class="description">Other gateways (for example Monnify, Squad or Zest) appear in these lists once their PressPaywall add-on is installed. Paystack and Flutterwave can collect US dollars once the gateway has enabled USD on your account.</p>
					</div>

					<!-- Panel 8: Stripe -->
					<div class="settings-panel">
						<h3>8. Stripe Payment Gateway Configurations</h3>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="stripe_secret_key">Secret API Key</label></th>
								<td>
									<input name="presspaywall_settings[stripe_secret_key]" type="password" id="stripe_secret_key" value="<?php echo $stripe_sec; ?>" class="regular-text">
									<p class="description">Stripe Account Secret Key (starts with <code>sk_</code>).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="stripe_publishable_key">Publishable API Key</label></th>
								<td>
									<input name="presspaywall_settings[stripe_publishable_key]" type="text" id="stripe_publishable_key" value="<?php echo $stripe_pub; ?>" class="regular-text">
									<p class="description">Stripe Account Publishable Key (starts with <code>pk_</code>).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="stripe_webhook_secret">Webhook Signing Secret</label></th>
								<td>
									<input name="presspaywall_settings[stripe_webhook_secret]" type="password" id="stripe_webhook_secret" value="<?php echo $stripe_web; ?>" class="regular-text">
									<p class="description">Configure Stripe Webhook redirects to target your site's endpoint below. Signing Secret starts with <code>whsec_</code>.</p>
									<p style="margin-top: 10px;"><code>Webhook Target Endpoint:</code> <strong style="<?php echo esc_attr( $webhook_style ); ?>"><?php echo esc_html( $webhook_endpoint ); ?></strong></p>
									<p class="description">Events to send: <code>checkout.session.completed</code>, <code>checkout.session.async_payment_succeeded</code>, <code>invoice.paid</code>, <code>customer.subscription.deleted</code>, <code>charge.refunded</code>, <code>charge.dispute.created</code>. (Older setups pointing at <code>/wp-json/presspaywall/v1/webhook</code> keep working.)</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 9: PayPal -->
					<div class="settings-panel">
						<h3>9. PayPal Payment Gateway Configurations</h3>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="paypal_client_id">Client ID</label></th>
								<td>
									<input name="presspaywall_settings[paypal_client_id]" type="text" id="paypal_client_id" value="<?php echo $paypal_cid; ?>" class="regular-text">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paypal_secret">Client Secret</label></th>
								<td>
									<input name="presspaywall_settings[paypal_secret]" type="password" id="paypal_secret" value="<?php echo $paypal_sec; ?>" class="regular-text">
								</td>
							</tr>
							<tr>
								<th scope="row">Developer Sandbox</th>
								<td>
									<input type="hidden" name="presspaywall_settings[paypal_sandbox]" value="0">
									<input name="presspaywall_settings[paypal_sandbox]" type="checkbox" id="paypal_sandbox" value="1" <?php checked( $paypal_sand, 1 ); ?>>
									<label for="paypal_sandbox">Enable Sandbox/Testing Mode</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paypal_webhook_id">Webhook ID</label></th>
								<td>
									<input name="presspaywall_settings[paypal_webhook_id]" type="text" id="paypal_webhook_id" value="<?php echo $paypal_hook; ?>" class="regular-text">
									<p class="description">In the PayPal Developer Dashboard, open your app, add a webhook with the URL below, then paste the <strong>Webhook ID</strong> it shows here. Payments are applied even if the reader closes the tab, and refunds and disputes remove access.</p>
									<p style="margin-top: 10px;"><code>Webhook URL:</code> <strong style="<?php echo esc_attr( $webhook_style ); ?>"><?php echo esc_html( PressPaywall_Gateways::webhook_url( 'paypal' ) ); ?></strong></p>
									<p class="description">Events to send: <code>Payment capture completed</code>, <code>Payment capture refunded</code>, <code>Payment capture reversed</code>, <code>Customer dispute created</code>.</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 9b: Paystack -->
					<div class="settings-panel">
						<h3>9b. Paystack Payment Gateway Configurations</h3>
						<table class="form-table">
							<tr>
								<th scope="row">Enable Paystack</th>
								<td>
									<input type="hidden" name="presspaywall_settings[paystack_enabled]" value="0">
									<input name="presspaywall_settings[paystack_enabled]" type="checkbox" id="paystack_enabled" value="1" <?php checked( $paystack_on, 1 ); ?>>
									<label for="paystack_enabled"><strong>Enable Paystack payment option</strong></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paystack_public_key">Public API Key</label></th>
								<td>
									<input name="presspaywall_settings[paystack_public_key]" type="text" id="paystack_public_key" value="<?php echo $paystack_pub; ?>" class="regular-text">
									<p class="description">Paystack Public API Key (starts with <code>pk_</code>).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paystack_secret_key">Secret API Key</label></th>
								<td>
									<input name="presspaywall_settings[paystack_secret_key]" type="password" id="paystack_secret_key" value="<?php echo $paystack_sec; ?>" class="regular-text">
									<p class="description">Paystack Secret API Key (starts with <code>sk_</code>).</p>
								</td>
							</tr>
							<tr>
								<th scope="row">Webhook URL</th>
								<td>
									<strong style="<?php echo esc_attr( $webhook_style ); ?>"><?php echo esc_html( PressPaywall_Gateways::webhook_url( 'paystack' ) ); ?></strong>
									<p class="description">Paste this into Paystack under <strong>Settings → API Keys &amp; Webhooks → Webhook URL</strong>. Paystack signs each event with your secret key, so nothing else is needed. Successful charges are applied even if the reader closes the tab, and refunds remove access.</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 9c: Flutterwave -->
					<div class="settings-panel">
						<h3>9c. Flutterwave Payment Gateway Configurations</h3>
						<table class="form-table">
							<tr>
								<th scope="row">Enable Flutterwave</th>
								<td>
									<input type="hidden" name="presspaywall_settings[flutterwave_enabled]" value="0">
									<input name="presspaywall_settings[flutterwave_enabled]" type="checkbox" id="flutterwave_enabled" value="1" <?php checked( $flutterwave_on, 1 ); ?>>
									<label for="flutterwave_enabled"><strong>Enable Flutterwave payment option</strong></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="flutterwave_public_key">Public API Key</label></th>
								<td>
									<input name="presspaywall_settings[flutterwave_public_key]" type="text" id="flutterwave_public_key" value="<?php echo $flutterwave_pub; ?>" class="regular-text">
									<p class="description">Flutterwave Public API Key (starts with <code>FLWPUBK-</code>).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="flutterwave_secret_key">Secret API Key</label></th>
								<td>
									<input name="presspaywall_settings[flutterwave_secret_key]" type="password" id="flutterwave_secret_key" value="<?php echo $flutterwave_sec; ?>" class="regular-text">
									<p class="description">Flutterwave Secret API Key (starts with <code>FLWSECK-</code>).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="flutterwave_webhook_hash">Webhook Secret Hash</label></th>
								<td>
									<input name="presspaywall_settings[flutterwave_webhook_hash]" type="password" id="flutterwave_webhook_hash" value="<?php echo $flutterwave_hash; ?>" class="regular-text" autocomplete="new-password">
									<p class="description">In Flutterwave, go to <strong>Settings → Webhooks</strong>, paste the URL below, make up a long random <strong>Secret hash</strong>, and enter the same value here. Each payment is double-checked with Flutterwave before it is applied.</p>
									<p style="margin-top: 10px;"><code>Webhook URL:</code> <strong style="<?php echo esc_attr( $webhook_style ); ?>"><?php echo esc_html( PressPaywall_Gateways::webhook_url( 'flutterwave' ) ); ?></strong></p>
								</td>
							</tr>
						</table>
					</div>

				</div>

				<!-- TAB 4: BRANDING & STYLE -->
				<div class="tab-content" id="tab-branding">
					
					<!-- Panel 10: Custom Branding -->
					<div class="settings-panel">
						<h3>10. Paywall Theme & Custom Branding Builder</h3>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="paywall_logo_url">Custom Branding Logo URL</label></th>
								<td>
									<input name="presspaywall_settings[paywall_logo_url]" type="url" id="paywall_logo_url" value="<?php echo esc_url( $logo_url ); ?>" class="large-text" placeholder="https://yoursite.com/logo.png" style="width:100%; max-width: 500px;">
									<p class="description">Upload a logo image to the Media Library, copy the URL, and paste it here. It will replace the padlock icon at the top of the paywall overlay box.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paywall_accent_color">Primary Theme Color</label></th>
								<td>
									<input name="presspaywall_settings[paywall_accent_color]" type="color" id="paywall_accent_color" value="<?php echo $accent_color; ?>" style="width: 60px; height: 35px; padding: 2px; border: 1px solid #ccc; border-radius: 4px; cursor: pointer;">
									<span style="margin-left: 10px; font-size: 13px; color: #64748b; vertical-align: middle;">Choose your brand's highlight color (used for lock icons, action buttons, and links).</span>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paywall_btn_text_color">Primary Button Text Color</label></th>
								<td>
									<input name="presspaywall_settings[paywall_btn_text_color]" type="color" id="paywall_btn_text_color" value="<?php echo $text_color; ?>" style="width: 60px; height: 35px; padding: 2px; border: 1px solid #ccc; border-radius: 4px; cursor: pointer;">
									<span style="margin-left: 10px; font-size: 13px; color: #64748b; vertical-align: middle;">Text color for primary action button labels.</span>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paywall_bg_color">Overlay Backdrop Color</label></th>
								<td>
									<input name="presspaywall_settings[paywall_bg_color]" type="color" id="paywall_bg_color" value="<?php echo $bg_color; ?>" style="width: 60px; height: 35px; padding: 2px; border: 1px solid #ccc; border-radius: 4px; cursor: pointer;">
									<span style="margin-left: 10px; font-size: 13px; color: #64748b; vertical-align: middle;">The underlying backdrop tint for premium post locks mask overlays.</span>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="paywall_opacity">Overlay Backdrop Opacity</label></th>
								<td>
									<input name="presspaywall_settings[paywall_opacity]" type="range" id="paywall_opacity" min="0.0" max="1.0" step="0.05" value="<?php echo $opacity; ?>" style="width: 200px; vertical-align: middle;">
									<span id="opacity_val" style="margin-left: 10px; font-size: 13px; font-weight: 600; color: #334155; vertical-align: middle;"><?php echo number_format($opacity, 2); ?></span>
									<p class="description">Set background opacity. `1.0` is completely solid, `0.0` is invisible overlay blur.</p>
									<script>
										jQuery(document).ready(function($) {
											$('#paywall_opacity').on('input', function() {
												$('#opacity_val').text(parseFloat($(this).val()).toFixed(2));
											});
										});
									</script>
								</td>
							</tr>
						</table>
					</div>

				</div>

				<!-- TAB 5: PROMOTIONS & POPUPS -->
				<div class="tab-content" id="tab-promotions">
					
					<!-- Panel 11: Promotional Announcements Modal Widget -->
					<div class="settings-panel">
						<h3>11. Promotional & Announcement Modal Widget</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">Configure a site-wide promotional modal popup to announce special discounts, new releases, or newsletters with high-impact visuals.</p>
						<table class="form-table">
							<tr>
								<th scope="row">Enable Popup Modal</th>
								<td>
									<input type="hidden" name="presspaywall_settings[promo_modal_enabled]" value="0">
									<input name="presspaywall_settings[promo_modal_enabled]" type="checkbox" id="promo_modal_enabled" value="1" <?php checked( $promo_enabled, 1 ); ?>>
									<label for="promo_modal_enabled"><strong>Display promotional modal popup to visitors</strong></label>
									<p class="description">If checked, a premium announcement pop-up will overlay the site after a brief delay. Displays once per reader session (24h cookie/localStorage based).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_banner_url">Promo Banner Image</label></th>
								<td>
									<input name="presspaywall_settings[promo_banner_url]" type="url" id="promo_banner_url" value="<?php echo esc_url( $promo_banner ); ?>" class="large-text" placeholder="https://yoursite.com/banner.png" style="width:70%; max-width: 500px;">
									<button type="button" class="button button-secondary" id="presspaywall_upload_banner_btn">Upload Image</button>
									<div id="promo_banner_preview_container" style="margin-top: 10px; <?php echo empty( $promo_banner ) ? 'display: none;' : ''; ?>">
										<img id="promo_banner_preview" src="<?php echo esc_url( $promo_banner ); ?>" style="max-height: 120px; border-radius: 8px; border: 1px solid #cbd5e1; object-fit: cover;">
									</div>
									<p class="description">Select or upload a banner image for the promotional popup from the media library or paste a custom URL.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_text">Announcement Text</label></th>
								<td>
									<textarea name="presspaywall_settings[promo_text]" id="promo_text" rows="4" class="large-text" placeholder="Special Offer: Use code PRESS50 to get 50% off premium individual plans today!" style="width: 100%; max-width: 500px;"><?php echo esc_textarea( $promo_text ); ?></textarea>
									<p class="description">Brief description or copy displayed inside the popup message box.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_cta_text">Button CTA Text</label></th>
								<td>
									<input name="presspaywall_settings[promo_cta_text]" type="text" id="promo_cta_text" value="<?php echo $promo_cta_text; ?>" class="regular-text" placeholder="Learn More">
									<p class="description">Text label displayed on the main Call-To-Action (CTA) link button inside the popup.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_cta_url">Button CTA Link URL</label></th>
								<td>
									<input name="presspaywall_settings[promo_cta_url]" type="url" id="promo_cta_url" value="<?php echo esc_url( $promo_cta_url ); ?>" class="regular-text" placeholder="https://yoursite.com/offer" style="width: 100%; max-width: 500px;">
									<p class="description">Hyperlink target for the button click (e.g. checkout link or landing page).</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 11b: Targeted Marketing for Registered Free Users -->
					<div class="settings-panel">
						<h3>11b. Targeted Promotional Modal - Registered Free Users</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">Announce special discounts or premium feature upgrades exclusively to registered readers who are currently on the Free tier.</p>
						<table class="form-table">
							<tr>
								<th scope="row">Enable Custom Free Modal</th>
								<td>
									<input type="hidden" name="presspaywall_settings[promo_enabled_free]" value="0">
									<input name="presspaywall_settings[promo_enabled_free]" type="checkbox" id="promo_enabled_free" value="1" <?php checked( $promo_enabled_free, 1 ); ?>>
									<label for="promo_enabled_free"><strong>Display custom promotional modal to Free users</strong></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_banner_url_free">Promo Banner Image</label></th>
								<td>
									<input name="presspaywall_settings[promo_banner_free]" type="url" id="promo_banner_url_free" value="<?php echo esc_url( $promo_banner_free ); ?>" class="large-text" placeholder="https://yoursite.com/banner.png" style="width:70%; max-width: 500px;">
									<button type="button" class="button button-secondary" id="presspaywall_upload_banner_btn_free">Upload Image</button>
									<div id="promo_banner_preview_container_free" style="margin-top: 10px; <?php echo empty( $promo_banner_free ) ? 'display: none;' : ''; ?>">
										<img id="promo_banner_preview_free" src="<?php echo esc_url( $promo_banner_free ); ?>" style="max-height: 120px; border-radius: 8px; border: 1px solid #cbd5e1; object-fit: cover;">
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_text_free">Announcement Text</label></th>
								<td>
									<textarea name="presspaywall_settings[promo_text_free]" id="promo_text_free" rows="4" class="large-text" placeholder="Upgrade to Individual Premium today!" style="width: 100%; max-width: 500px;"><?php echo esc_textarea( $promo_text_free ); ?></textarea>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_cta_text_free">Button CTA Text</label></th>
								<td>
									<input name="presspaywall_settings[promo_cta_text_free]" type="text" id="promo_cta_text_free" value="<?php echo $promo_cta_text_free; ?>" class="regular-text" placeholder="Upgrade Now">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_cta_url_free">Button CTA Link URL</label></th>
								<td>
									<input name="presspaywall_settings[promo_cta_url_free]" type="url" id="promo_cta_url_free" value="<?php echo esc_url( $promo_cta_url_free ); ?>" class="regular-text" placeholder="https://yoursite.com/pricing" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 11c: Targeted Marketing for Expired Premium Users -->
					<div class="settings-panel">
						<h3>11c. Targeted Promotional Modal - Expired Premium Users</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">Promote special renewal offers and discounts to readers whose premium subscriptions have already expired.</p>
						<table class="form-table">
							<tr>
								<th scope="row">Enable Custom Expired Modal</th>
								<td>
									<input type="hidden" name="presspaywall_settings[promo_enabled_expired]" value="0">
									<input name="presspaywall_settings[promo_enabled_expired]" type="checkbox" id="promo_enabled_expired" value="1" <?php checked( $promo_enabled_expired, 1 ); ?>>
									<label for="promo_enabled_expired"><strong>Display custom promotional modal to Expired users</strong></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_banner_url_expired">Promo Banner Image</label></th>
								<td>
									<input name="presspaywall_settings[promo_banner_expired]" type="url" id="promo_banner_url_expired" value="<?php echo esc_url( $promo_banner_expired ); ?>" class="large-text" placeholder="https://yoursite.com/banner.png" style="width:70%; max-width: 500px;">
									<button type="button" class="button button-secondary" id="presspaywall_upload_banner_btn_expired">Upload Image</button>
									<div id="promo_banner_preview_container_expired" style="margin-top: 10px; <?php echo empty( $promo_banner_expired ) ? 'display: none;' : ''; ?>">
										<img id="promo_banner_preview_expired" src="<?php echo esc_url( $promo_banner_expired ); ?>" style="max-height: 120px; border-radius: 8px; border: 1px solid #cbd5e1; object-fit: cover;">
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_text_expired">Announcement Text</label></th>
								<td>
									<textarea name="presspaywall_settings[promo_text_expired]" id="promo_text_expired" rows="4" class="large-text" placeholder="Renew your Individual Premium today!" style="width: 100%; max-width: 500px;"><?php echo esc_textarea( $promo_text_expired ); ?></textarea>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_cta_text_expired">Button CTA Text</label></th>
								<td>
									<input name="presspaywall_settings[promo_cta_text_expired]" type="text" id="promo_cta_text_expired" value="<?php echo $promo_cta_text_expired; ?>" class="regular-text" placeholder="Renew Now">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_cta_url_expired">Button CTA Link URL</label></th>
								<td>
									<input name="presspaywall_settings[promo_cta_url_expired]" type="url" id="promo_cta_url_expired" value="<?php echo esc_url( $promo_cta_url_expired ); ?>" class="regular-text" placeholder="https://yoursite.com/pricing" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 11d: Targeted Marketing for About-To-Expire Premium Users -->
					<div class="settings-panel">
						<h3>11d. Targeted Promotional Modal - About-To-Expire Premium Users</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">Display alert messages and early renewal incentives to premium readers whose subscriptions expire within 3 days.</p>
						<table class="form-table">
							<tr>
								<th scope="row">Enable Custom Expiry Warning Modal</th>
								<td>
									<input type="hidden" name="presspaywall_settings[promo_enabled_about_expire]" value="0">
									<input name="presspaywall_settings[promo_enabled_about_expire]" type="checkbox" id="promo_enabled_about_expire" value="1" <?php checked( $promo_enabled_about_expire, 1 ); ?>>
									<label for="promo_enabled_about_expire"><strong>Display warning promotional modal to users expiring soon</strong></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_banner_url_about_expire">Promo Banner Image</label></th>
								<td>
									<input name="presspaywall_settings[promo_banner_about_expire]" type="url" id="promo_banner_url_about_expire" value="<?php echo esc_url( $promo_banner_about_expire ); ?>" class="large-text" placeholder="https://yoursite.com/banner.png" style="width:70%; max-width: 500px;">
									<button type="button" class="button button-secondary" id="presspaywall_upload_banner_btn_about_expire">Upload Image</button>
									<div id="promo_banner_preview_container_about_expire" style="margin-top: 10px; <?php echo empty( $promo_banner_about_expire ) ? 'display: none;' : ''; ?>">
										<img id="promo_banner_preview_about_expire" src="<?php echo esc_url( $promo_banner_about_expire ); ?>" style="max-height: 120px; border-radius: 8px; border: 1px solid #cbd5e1; object-fit: cover;">
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_text_about_expire">Announcement Text</label></th>
								<td>
									<textarea name="presspaywall_settings[promo_text_about_expire]" id="promo_text_about_expire" rows="4" class="large-text" placeholder="Your subscription is expiring soon. Extend access today!" style="width: 100%; max-width: 500px;"><?php echo esc_textarea( $promo_text_about_expire ); ?></textarea>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_cta_text_about_expire">Button CTA Text</label></th>
								<td>
									<input name="presspaywall_settings[promo_cta_text_about_expire]" type="text" id="promo_cta_text_about_expire" value="<?php echo $promo_cta_text_about_expire; ?>" class="regular-text" placeholder="Extend Access">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="promo_cta_url_about_expire">Button CTA Link URL</label></th>
								<td>
									<input name="presspaywall_settings[promo_cta_url_about_expire]" type="url" id="promo_cta_url_about_expire" value="<?php echo esc_url( $promo_cta_url_about_expire ); ?>" class="regular-text" placeholder="https://yoursite.com/pricing" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
						</table>
					</div>

				</div>

				<!-- TAB 6: EMAIL TEMPLATES -->
				<div class="tab-content" id="tab-emails">
					
					<!-- Panel 12a: Registration Welcome Email -->
					<div class="settings-panel">
						<h3>12a. Registration Welcome Email</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">This email is sent immediately when a guest or standard reader creates an account.</p>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="email_welcome_subject">Email Subject</label></th>
								<td>
									<input name="presspaywall_settings[email_welcome_subject]" type="text" id="email_welcome_subject" value="<?php echo $email_welcome_subject; ?>" class="regular-text" placeholder="Welcome to PressPaywall! (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_welcome_title">Banner Title</label></th>
								<td>
									<input name="presspaywall_settings[email_welcome_title]" type="text" id="email_welcome_title" value="<?php echo $email_welcome_title; ?>" class="regular-text" placeholder="Welcome to Your Free Reader Account (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_welcome_body">HTML Body Content</label></th>
								<td>
									<textarea name="presspaywall_settings[email_welcome_body]" id="email_welcome_body" rows="8" class="large-text" placeholder="Custom email body content here..." style="width: 100%; max-width: 650px; font-family: monospace; font-size: 13px;"><?php echo $email_welcome_body; ?></textarea>
									<p class="description">
										<strong>Available Placeholders:</strong> <code>{username}</code>, <code>{email}</code>, <code>{free_limit}</code>, <code>{reset_period}</code>, <code>{site_title}</code>, <code>{site_url}</code>
									</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 12b: Subscription Success Email -->
					<div class="settings-panel">
						<h3>12b. Subscription Success Email</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">This receipt/invoice email is sent immediately after a B2C or B2B subscription is successfully activated/renewed.</p>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="email_success_subject">Email Subject</label></th>
								<td>
									<input name="presspaywall_settings[email_success_subject]" type="text" id="email_success_subject" value="<?php echo $email_success_subject; ?>" class="regular-text" placeholder="Your Premium Access Invoice Receipt! (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_success_title">Banner Title</label></th>
								<td>
									<input name="presspaywall_settings[email_success_title]" type="text" id="email_success_title" value="<?php echo $email_success_title; ?>" class="regular-text" placeholder="Premium Access Subscription Receipt (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_success_body">HTML Body Content</label></th>
								<td>
									<textarea name="presspaywall_settings[email_success_body]" id="email_success_body" rows="8" class="large-text" placeholder="Custom email body content here..." style="width: 100%; max-width: 650px; font-family: monospace; font-size: 13px;"><?php echo $email_success_body; ?></textarea>
									<p class="description">
										<strong>Available Placeholders:</strong> <code>{username}</code>, <code>{email}</code>, <code>{invoice_id}</code>, <code>{gateway}</code>, <code>{amount}</code>, <code>{currency}</code>, <code>{interval}</code>, <code>{expire_date}</code>, <code>{site_title}</code>, <code>{site_url}</code>
									</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 12c: Renewal Reminder Email -->
					<div class="settings-panel">
						<h3>12c. Renewal Reminder Email</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">This email is sent automatically via daily cron 3 days and 1 day before expiration.</p>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="email_reminder_subject">Email Subject</label></th>
								<td>
									<input name="presspaywall_settings[email_reminder_subject]" type="text" id="email_reminder_subject" value="<?php echo $email_reminder_subject; ?>" class="regular-text" placeholder="Your Subscription Expires in {days} Days! (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_reminder_title">Banner Title</label></th>
								<td>
									<input name="presspaywall_settings[email_reminder_title]" type="text" id="email_reminder_title" value="<?php echo $email_reminder_title; ?>" class="regular-text" placeholder="Renew Your Premium Access (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_reminder_body">HTML Body Content</label></th>
								<td>
									<textarea name="presspaywall_settings[email_reminder_body]" id="email_reminder_body" rows="8" class="large-text" placeholder="Custom email body content here..." style="width: 100%; max-width: 650px; font-family: monospace; font-size: 13px;"><?php echo $email_reminder_body; ?></textarea>
									<p class="description">
										<strong>Available Placeholders:</strong> <code>{username}</code>, <code>{email}</code>, <code>{days}</code>, <code>{expire_date}</code>, <code>{renew_url}</code>, <code>{site_title}</code>, <code>{site_url}</code>
									</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 12d: Subscription Expired Email -->
					<div class="settings-panel">
						<h3>12d. Subscription Expired Email</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">This email is sent automatically via daily cron immediately after a subscription expire date passes.</p>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="email_expired_subject">Email Subject</label></th>
								<td>
									<input name="presspaywall_settings[email_expired_subject]" type="text" id="email_expired_subject" value="<?php echo $email_expired_subject; ?>" class="regular-text" placeholder="Your Premium Access Has Expired! (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_expired_title">Banner Title</label></th>
								<td>
									<input name="presspaywall_settings[email_expired_title]" type="text" id="email_expired_title" value="<?php echo $email_expired_title; ?>" class="regular-text" placeholder="Your Subscription Has Expired (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_expired_body">HTML Body Content</label></th>
								<td>
									<textarea name="presspaywall_settings[email_expired_body]" id="email_expired_body" rows="8" class="large-text" placeholder="Custom email body content here..." style="width: 100%; max-width: 650px; font-family: monospace; font-size: 13px;"><?php echo $email_expired_body; ?></textarea>
									<p class="description">
										<strong>Available Placeholders:</strong> <code>{username}</code>, <code>{email}</code>, <code>{expire_date}</code>, <code>{renew_url}</code>, <code>{site_title}</code>, <code>{site_url}</code>
									</p>
								</td>
							</tr>
						</table>
					</div>

					<!-- Panel 12e: Password Reset Email -->
					<div class="settings-panel">
						<h3>12e. Password Reset Email</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">This branded email is sent when a user requests a password reset or when an admin clicks "Send Reset Link".</p>
						<table class="form-table">
							<tr>
								<th scope="row"><label for="email_reset_subject">Email Subject</label></th>
								<td>
									<input name="presspaywall_settings[email_reset_subject]" type="text" id="email_reset_subject" value="<?php echo $email_reset_subject; ?>" class="regular-text" placeholder="Password Reset Request (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_reset_title">Banner Title</label></th>
								<td>
									<input name="presspaywall_settings[email_reset_title]" type="text" id="email_reset_title" value="<?php echo $email_reset_title; ?>" class="regular-text" placeholder="Reset Your Password (Default)" style="width: 100%; max-width: 500px;">
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="email_reset_body">HTML Body Content</label></th>
								<td>
									<textarea name="presspaywall_settings[email_reset_body]" id="email_reset_body" rows="8" class="large-text" placeholder="Custom email body content here..." style="width: 100%; max-width: 650px; font-family: monospace; font-size: 13px;"><?php echo $email_reset_body; ?></textarea>
									<p class="description">
										<strong>Available Placeholders:</strong> <code>{username}</code>, <code>{email}</code>, <code>{reset_url}</code>, <code>{site_title}</code>, <code>{site_url}</code>
									</p>
								</td>
							</tr>
						</table>
					</div>

				</div>

				<?php submit_button( 'Save Paywall Configurations' ); ?>
			</form>

			<!-- TAB 7: SAAS LICENSING (Outside main options form to avoid nested form actions) -->
			<div class="tab-content" id="tab-saas">
				<div class="settings-panel">
					<h3>7a. Client License Activation & Status</h3>
					<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">
						Activate this website against your centralized licensing server to unlock paywall controls.
					</p>

					<?php
					$client_key    = isset( $settings['saas_license_key'] ) ? esc_attr( $settings['saas_license_key'] ) : '';
					$client_url    = isset( $settings['saas_server_url'] ) ? esc_url( $settings['saas_server_url'] ) : '';
					$client_status = isset( $settings['saas_license_status'] ) ? esc_html( $settings['saas_license_status'] ) : 'inactive';
					$client_expiry = isset( $settings['saas_license_expiry'] ) ? esc_html( $settings['saas_license_expiry'] ) : 'N/A';
					$client_plan   = isset( $settings['saas_plan_tier'] ) ? esc_html( $settings['saas_plan_tier'] ) : 'N/A';
					?>

					<div style="margin-bottom: 20px; padding: 15px; border-radius: 8px; border: 1px solid <?php echo $client_status === 'active' ? '#bbf7d0' : '#fecdd3'; ?>; background: <?php echo $client_status === 'active' ? '#f0fdf4' : '#fff5f5'; ?>;">
						<p style="margin:0; font-size:13px; color:#1e293b;">
							<strong>Activation Status:</strong> 
							<span style="text-transform:uppercase; font-weight:700; color:<?php echo $client_status === 'active' ? '#10b981' : '#ef4444'; ?>;"><?php echo $client_status; ?></span>
							<?php if ( $client_status === 'active' ) : ?>
								(Plan: <strong><?php echo $client_plan; ?></strong>, Expires: <strong><?php echo $client_expiry; ?></strong>)
							<?php endif; ?>
						</p>
					</div>

					<?php if ( $client_status !== 'active' ) : ?>
						<!-- Activation Form -->
						<form method="post" action="">
							<?php wp_nonce_field( 'ap_client_activate_nonce' ); ?>
							<input type="hidden" name="ap_client_action" value="activate_license">
							
							<table class="form-table">
								<tr>
									<th scope="row"><label for="saas_server_url">Licensing Server URL</label></th>
									<td>
										<input name="saas_server_url" type="url" id="saas_server_url" value="<?php echo $client_url ? $client_url : 'https://corporate-demo.com'; ?>" class="regular-text" placeholder="https://central-saas-server.com" style="width:100%; max-width:450px;" required>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="saas_license_key">License Activation Key</label></th>
									<td>
										<input name="saas_license_key" type="text" id="saas_license_key" value="<?php echo $client_key; ?>" class="regular-text" placeholder="AP-XXXX-XXXX-XXXX-XXXX" style="width:100%; max-width:450px;" required>
									</td>
								</tr>
							</table>
							
							<p style="margin-top:20px;">
								<button type="submit" class="button button-primary">Save & Activate License ⚡</button>
							</p>
						</form>
					<?php else : ?>
						<!-- Deactivation Form -->
						<form method="post" action="">
							<?php wp_nonce_field( 'ap_client_deactivate_nonce' ); ?>
							<input type="hidden" name="ap_client_action" value="deactivate_license">
							
							<div style="padding:10px 0;">
								<p style="font-size:13px; color:#475569; margin-bottom:15px;">Your license key <code><?php echo $client_key; ?></code> is active. To transfer this license or unbind this domain, trigger deactivation below.</p>
								<input type="submit" class="button button-secondary" style="color:#ef4444; border-color:#fca5a5;" value="Deactivate Site License" onclick="return confirm('Are you sure you want to deactivate this site license? Paywall limits will be disabled.');">
							</div>
						</form>
					<?php endif; ?>
				</div>

				<?php if ( $client_status === 'active' ) : ?>
					<!-- SaaS Support Ticketing Section -->
					<div class="settings-panel" style="margin-top:30px;">
						<h3>7b. SaaS Customer Help & Support Tickets</h3>
						<p class="description" style="margin-top:-10px; margin-bottom:15px; color:#64748b;">
							Need help with your subscription or paywall setup? Submit a support ticket directly to the central SaaS platform.
						</p>

						<form method="post" action="">
							<?php wp_nonce_field( 'ap_client_support_nonce' ); ?>
							<input type="hidden" name="ap_client_action" value="submit_support_ticket">
							<table class="form-table">
								<tr>
									<th scope="row"><label for="support_subject">Ticket Subject</label></th>
									<td>
										<input name="support_subject" type="text" id="support_subject" class="regular-text" style="width:100%; max-width:500px;" required placeholder="e.g. License domain mismatch issue or Gateway setup question">
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="support_priority">Ticket Priority</label></th>
									<td>
										<select name="support_priority" id="support_priority" style="width: 100%; max-width: 150px;">
											<option value="low">Low Priority</option>
											<option value="medium" selected>Medium Priority</option>
											<option value="high">High Priority</option>
										</select>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="support_description">Problem Description</label></th>
									<td>
										<textarea name="support_description" id="support_description" rows="5" class="large-text" style="width:100%; max-width:650px;" required placeholder="Please describe your issue in detail. Include any console errors or gateway codes."></textarea>
									</td>
								</tr>
							</table>
							<p style="margin-top:20px;">
								<button type="submit" class="button button-primary">Submit Support Ticket</button>
							</p>
						</form>

						<!-- Active Tickets List -->
						<h4 style="font-size:14px; margin-top:40px; margin-bottom:15px;">Your Support Ticket History</h4>
						<table class="wp-list-table widefat fixed striped" style="font-size:12px;">
							<thead>
								<tr>
									<th>Ticket ID</th>
									<th>Created Date</th>
									<th>Subject</th>
									<th>Priority</th>
									<th>Status</th>
									<th>Admin Reply</th>
								</tr>
							</thead>
							<tbody>
								<?php
								$tickets = PressPaywall::get_instance()->saas_client->get_client_support_tickets();
								if ( empty( $tickets ) ) :
								?>
									<tr><td colspan="6" style="text-align:center; font-style:italic; padding:15px;">No support tickets logged.</td></tr>
								<?php
								else :
									foreach ( $tickets as $t ) :
										$t = (object) $t;
								?>
									<tr>
										<td><code>#<?php echo esc_html( $t->id ); ?></code></td>
										<td><?php echo esc_html( explode( ' ', $t->created_at )[0] ); ?></td>
										<td><strong><?php echo esc_html( $t->subject ); ?></strong><br><span style="color:#64748b; font-size:11px;"><?php echo esc_html( $t->description ); ?></span></td>
										<td><span style="text-transform:uppercase; font-size:10px; font-weight:600;"><?php echo esc_html( $t->priority ); ?></span></td>
										<td>
											<span style="font-weight:600; color:<?php
												if ( $t->status === 'open' ) echo '#2563eb';
												elseif ( $t->status === 'replied' ) echo '#10b981';
												else echo '#64748b';
											?>;"><?php echo esc_html( $t->status ); ?></span>
										</td>
										<td>
											<?php if ( ! empty( $t->admin_reply ) ) : ?>
												<div style="background:#f8fafc; padding:8px; border-left:3px solid #10b981; font-style:italic;">
													<?php echo esc_html( $t->admin_reply ); ?>
												</div>
											<?php else : ?>
												<span style="color:#94a3b8; font-style:italic;">Pending response</span>
											<?php endif; ?>
										</td>
									</tr>
								<?php
									endforeach;
								endif;
								?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * RENDER & PROCESS: Admin User Manager page (Add, Edit, Reset manual tools).
	 */
	public function render_admin_users() {
		global $wpdb;

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have sufficient permissions to access this page.' );
		}

		$msg   = '';
		$error = '';

		// ----------------------------------------------------
		// 1. Process Actions (Form submissions)
		// ----------------------------------------------------
		if ( isset( $_POST['ap_admin_action'] ) ) {

			// EXPORT: METERED WALL CONVERSION FUNNEL
			if ( $_POST['ap_admin_action'] === 'export_funnel' ) {
				check_admin_referer( 'ap_funnel_export_nonce', 'ap_nonce' );

				$filter_start = isset( $_POST['ap_funnel_start_date'] ) ? sanitize_text_field( $_POST['ap_funnel_start_date'] ) : '';
				$filter_end   = isset( $_POST['ap_funnel_end_date'] ) ? sanitize_text_field( $_POST['ap_funnel_end_date'] ) : '';

				$start_date_str = ! empty( $filter_start ) ? $filter_start . ' 00:00:00' : '1970-01-01 00:00:00';
				$end_date_str   = ! empty( $filter_end ) ? $filter_end . ' 23:59:59' : date('Y-m-d H:i:s');

				$start_timestamp = ! empty( $filter_start ) ? strtotime( $filter_start . ' 00:00:00' ) : 0;
				$end_timestamp   = ! empty( $filter_end ) ? strtotime( $filter_end . ' 23:59:59' ) : time();

				global $wpdb;
				$table_name = $wpdb->prefix . 'presspaywall_article_reads';

				// Pageviews
				$funnel_views = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(*) FROM $table_name WHERE viewed_at >= %s AND viewed_at <= %s",
					$start_date_str,
					$end_date_str
				) );

				// Blocked
				$stats = get_option( 'presspaywall_stats', array() );
				$funnel_blocked = 0;
				foreach ( $stats as $day => $d ) {
					if ( ( empty( $filter_start ) || $day >= $filter_start ) && ( empty( $filter_end ) || $day <= $filter_end ) ) {
						$funnel_blocked += isset( $d['blocked'] ) ? (int) $d['blocked'] : 0;
					}
				}

				// Registered
				$funnel_registered = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(*) FROM $wpdb->users WHERE user_registered >= %s AND user_registered <= %s",
					$start_date_str,
					$end_date_str
				) );

				// Subscribed
				$funnel_subscribed = 0;
				$users = get_users();
				foreach ( $users as $u ) {
					$history = get_user_meta( $u->ID, '_presspaywall_subscription_history', true );
					if ( is_array( $history ) ) {
						foreach ( $history as $h ) {
							$ts = isset( $h['timestamp'] ) ? (int) $h['timestamp'] : 0;
							if ( $ts >= $start_timestamp && $ts <= $end_timestamp ) {
								$funnel_subscribed++;
								break;
							}
						}
					} else {
						// Fallback B2B parent start date
						$b2b_role = get_user_meta( $u->ID, '_presspaywall_b2b_role', true );
						if ( $b2b_role === 'admin' ) {
							$start_ts = (int) get_user_meta( $u->ID, '_presspaywall_subscription_start_date', true );
							if ( empty( $start_ts ) ) {
								$start_ts = strtotime( $u->user_registered );
							}
							if ( $start_ts >= $start_timestamp && $start_ts <= $end_timestamp ) {
								$funnel_subscribed++;
							}
						}
					}
				}

				$safe_views = max( 1, $funnel_views );
				$safe_blocked = max( 1, $funnel_blocked );
				$safe_registered = max( 1, $funnel_registered );

				$pct_blocked_of_views = round( ( $funnel_blocked / $safe_views ) * 100, 1 );
				$pct_reg_of_blocked   = round( ( $funnel_registered / $safe_blocked ) * 100, 1 );
				$pct_sub_of_reg       = round( ( $funnel_subscribed / $safe_registered ) * 100, 1 );

				$exit_blocked = max( 0, $funnel_blocked - $funnel_registered );
				$pct_exit_blocked = round( ( $exit_blocked / $safe_blocked ) * 100, 1 );

				$exit_reg = max( 0, $funnel_registered - $funnel_subscribed );
				$pct_exit_reg = round( ( $exit_reg / $safe_registered ) * 100, 1 );

				$overall_conversion = round( ( $funnel_subscribed / $safe_views ) * 100, 2 );

				if ( ob_get_length() ) {
					ob_end_clean();
				}
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename=presspaywall_conversion_funnel_export_' . date('Ymd_His') . '.csv' );

				$out = fopen( 'php://output', 'w' );
				fputcsv( $out, array( 'Funnel Stage', 'Event Count', 'Conversion Rate', 'Exit/Drop-off Count', 'Exit/Drop-off Rate' ) );
				fputcsv( $out, array( 'Stage 1: Reader Entry (Pageviews)', $funnel_views, '100%', '-', '-' ) );
				fputcsv( $out, array( 'Stage 2: Paywall Encountered (Blocked)', $funnel_blocked, $pct_blocked_of_views . '%', $exit_blocked, $pct_exit_blocked . '%' ) );
				fputcsv( $out, array( 'Stage 3: Account Registered (Free Users)', $funnel_registered, $pct_reg_of_blocked . '%', $exit_reg, $pct_exit_reg . '%' ) );
				fputcsv( $out, array( 'Stage 4: Paid Subscriptions (Success)', $funnel_subscribed, $pct_sub_of_reg . '%', '-', '-' ) );
				fputcsv( $out, array( 'Overall Funnel Conversion Rate', '-', $overall_conversion . '%', '-', '-' ) );
				fclose( $out );
				exit;
			}

			// EXPORT: TOP READS REPORT
			if ( $_POST['ap_admin_action'] === 'export_top_reads' ) {
				check_admin_referer( 'ap_top_reads_export_nonce', 'ap_nonce' );

				$filter_start = isset( $_POST['ap_top_reads_start_date'] ) ? sanitize_text_field( $_POST['ap_top_reads_start_date'] ) : '';
				$filter_end   = isset( $_POST['ap_top_reads_end_date'] ) ? sanitize_text_field( $_POST['ap_top_reads_end_date'] ) : '';

				$start_date_str = ! empty( $filter_start ) ? $filter_start . ' 00:00:00' : '1970-01-01 00:00:00';
				$end_date_str   = ! empty( $filter_end ) ? $filter_end . ' 23:59:59' : date('Y-m-d H:i:s');

				global $wpdb;
				$table_name = $wpdb->prefix . 'presspaywall_article_reads';

				$most_read = $wpdb->get_results( $wpdb->prepare(
					"SELECT post_id, COUNT(id) as total_views, COUNT(DISTINCT user_id) as unique_readers
					FROM $table_name
					WHERE viewed_at >= %s AND viewed_at <= %s
					GROUP BY post_id
					ORDER BY total_views DESC",
					$start_date_str,
					$end_date_str
				) );

				if ( ob_get_length() ) {
					ob_end_clean();
				}
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename=presspaywall_top_reads_export_' . date('Ymd_His') . '.csv' );

				$out = fopen( 'php://output', 'w' );
				fputcsv( $out, array( 'Rank', 'Article ID', 'Article Title', 'Permalink', 'Total Views', 'Unique Readers' ) );
				$rank = 1;
				foreach ( $most_read as $row ) {
					$post_title = get_the_title( $row->post_id ) ?: 'Deleted Article';
					$permalink  = get_permalink( $row->post_id ) ?: '';
					fputcsv( $out, array( $rank, $row->post_id, $post_title, $permalink, $row->total_views, $row->unique_readers ) );
					$rank++;
				}
				fclose( $out );
				exit;
			}

			// EXPORT: SUBSCRIPTION CHANNELS
			if ( $_POST['ap_admin_action'] === 'export_channels' ) {
				check_admin_referer( 'ap_channels_export_nonce', 'ap_nonce' );

				$filter_start = isset( $_POST['ap_channels_start_date'] ) ? sanitize_text_field( $_POST['ap_channels_start_date'] ) : '';
				$filter_end   = isset( $_POST['ap_channels_end_date'] ) ? sanitize_text_field( $_POST['ap_channels_end_date'] ) : '';

				$start_timestamp = ! empty( $filter_start ) ? strtotime( $filter_start . ' 00:00:00' ) : 0;
				$end_timestamp   = ! empty( $filter_end ) ? strtotime( $filter_end . ' 23:59:59' ) : time();

				$channels_data = array();
				$users = get_users();
				foreach ( $users as $u ) {
					$history = get_user_meta( $u->ID, '_presspaywall_subscription_history', true );
					if ( is_array( $history ) ) {
						foreach ( $history as $h ) {
							$ts = isset( $h['timestamp'] ) ? (int) $h['timestamp'] : 0;
							if ( $ts >= $start_timestamp && $ts <= $end_timestamp ) {
								$gw = isset( $h['gateway'] ) ? sanitize_key( $h['gateway'] ) : 'mock';
								$cur = isset( $h['currency'] ) ? strtoupper( $h['currency'] ) : 'USD';
								$pr = isset( $h['price'] ) ? (float) $h['price'] : 9.99;

								$key = $gw . '_' . $cur;
								if ( ! isset( $channels_data[$key] ) ) {
									$channels_data[$key] = array(
										'channel' => ucfirst($gw),
										'currency' => $cur,
										'count' => 0,
										'revenue' => 0.0
									);
								}
								$channels_data[$key]['count']++;
								$channels_data[$key]['revenue'] += $pr;
							}
						}
					} else {
						// Check B2B parent registration/start date
						$b2b_role = get_user_meta( $u->ID, '_presspaywall_b2b_role', true );
						if ( $b2b_role === 'admin' ) {
							$start_ts = (int) get_user_meta( $u->ID, '_presspaywall_subscription_start_date', true );
							if ( empty( $start_ts ) ) {
								$start_ts = strtotime( $u->user_registered );
							}
							if ( $start_ts >= $start_timestamp && $start_ts <= $end_timestamp ) {
								$seats = (int) get_user_meta( $u->ID, '_presspaywall_b2b_seats', true ) ?: 10;
								$settings = get_option( 'presspaywall_settings', array() );
								$price_per_seat = isset( $settings['b2b_plan_price'] ) ? (float) $settings['b2b_plan_price'] : 49.99;
								$currency = isset( $settings['b2b_currency'] ) ? strtoupper( $settings['b2b_currency'] ) : 'USD';
								$rev = $price_per_seat * $seats;

								$key = 'b2b_' . $currency;
								if ( ! isset( $channels_data[$key] ) ) {
									$channels_data[$key] = array(
										'channel' => 'B2B Corporate',
										'currency' => $currency,
										'count' => 0,
										'revenue' => 0.0
									);
								}
								$channels_data[$key]['count']++;
								$channels_data[$key]['revenue'] += $rev;
							}
						}
					}
				}

				if ( ob_get_length() ) {
					ob_end_clean();
				}
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename=presspaywall_subscription_channels_export_' . date('Ymd_His') . '.csv' );

				$out = fopen( 'php://output', 'w' );
				fputcsv( $out, array( 'Channel Name', 'Currency', 'Subscriptions Count', 'Total Revenue' ) );
				foreach ( $channels_data as $data ) {
					fputcsv( $out, array( $data['channel'], $data['currency'], $data['count'], number_format($data['revenue'], 2) ) );
				}
				fclose( $out );
				exit;
			}

			// EXPORT DIRECTORY USERS (POST)
			if ( $_POST['ap_admin_action'] === 'export_users' ) {
				check_admin_referer( 'ap_admin_export_nonce', 'ap_nonce' );

				$segment = isset( $_POST['ap_export_segment'] ) ? sanitize_key( $_POST['ap_export_segment'] ) : 'all';
				$format  = isset( $_POST['ap_export_format'] ) ? sanitize_key( $_POST['ap_export_format'] ) : 'standard';

				$filter_start = isset( $_POST['ap_export_start_date'] ) ? sanitize_text_field( $_POST['ap_export_start_date'] ) : '';
				$filter_end   = isset( $_POST['ap_export_end_date'] ) ? sanitize_text_field( $_POST['ap_export_end_date'] ) : '';

				$start_timestamp = ! empty( $filter_start ) ? strtotime( $filter_start . ' 00:00:00' ) : 0;
				$end_timestamp   = ! empty( $filter_end ) ? strtotime( $filter_end . ' 23:59:59' ) : 0;

				$this->generate_users_csv_export( $segment, $format, $start_timestamp, $end_timestamp );
				exit;
			}

			// AA. BULK REGISTER USERS (PASTE LIST)
			if ( $_POST['ap_admin_action'] === 'bulk_register' ) {
				check_admin_referer( 'ap_admin_bulk_nonce', 'ap_nonce' );

				$raw_list = isset( $_POST['ap_bulk_emails'] ) ? trim( $_POST['ap_bulk_emails'] ) : '';
				$role     = isset( $_POST['ap_bulk_role'] ) ? sanitize_text_field( $_POST['ap_bulk_role'] ) : 'subscriber';
				$exp_days = isset( $_POST['ap_bulk_expire_days'] ) ? (int) $_POST['ap_bulk_expire_days'] : 30;

				if ( empty( $raw_list ) ) {
					$error = 'Please paste at least one email address.';
				} else {
					$lines = explode( "\n", str_replace( "\r", '', $raw_list ) );
					$imported = 0;
					$failed_lines = array();

					foreach ( $lines as $line ) {
						$trimmed = trim( $line );
						if ( empty( $trimmed ) ) {
							continue;
						}

						// Support either "bob@company.com" or "username,email,password"
						$parts = explode( ',', $trimmed );
						if ( count( $parts ) >= 2 ) {
							$username = sanitize_user( trim( $parts[0] ) );
							$email    = sanitize_email( trim( $parts[1] ) );
							$password = isset( $parts[2] ) ? trim( $parts[2] ) : wp_generate_password();
						} else {
							$email    = sanitize_email( $trimmed );
							// derive username from email address
							$username = sanitize_user( current( explode( '@', $email ) ) );
							$password = wp_generate_password();
						}

						if ( empty( $username ) || empty( $email ) || ! is_email( $email ) ) {
							$failed_lines[] = "{$trimmed} (Invalid format or email)";
							continue;
						}

						if ( username_exists( $username ) || email_exists( $email ) ) {
							$failed_lines[] = "{$email} (Username or email already exists)";
							continue;
						}

						$user_id = wp_create_user( $username, $password, $email );
						if ( is_wp_error( $user_id ) ) {
							$failed_lines[] = "{$email} (" . $user_id->get_error_message() . ")";
						} else {
							// Successfully registered!
							wp_update_user( array( 'ID' => $user_id, 'display_name' => $username ) );
							
							$default_prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
							update_user_meta( $user_id, '_presspaywall_notification_prefs', $default_prefs );

							if ( $role === 'b2b_admin' || $role === 'b2b' ) {
								update_user_meta( $user_id, '_presspaywall_b2b_role', 'admin' );
								update_user_meta( $user_id, '_presspaywall_plan_tier', 'b2b' );
								$expire_ts = time() + ( 365 * DAY_IN_SECONDS );
							} else {
								$expire_ts = time() + ( $exp_days * DAY_IN_SECONDS );
							}

							update_user_meta( $user_id, '_presspaywall_expire_date', $expire_ts );
							update_user_meta( $user_id, '_presspaywall_subscription_status', 'active' );

							$imported++;
						}
					}

					if ( empty( $failed_lines ) ) {
						$msg = "Bulk registration complete! Successfully registered {$imported} users.";
					} else {
						$msg = "Bulk registration processed. Registered: {$imported} users. " . count( $failed_lines ) . " records failed: " . implode( ', ', $failed_lines );
					}
				}
			}

			// A. ADD USER
			if ( $_POST['ap_admin_action'] === 'add_user' ) {
				check_admin_referer( 'ap_admin_user_nonce', 'ap_nonce' );

				$username = sanitize_user( $_POST['user_login'] );
				$email    = sanitize_email( $_POST['user_email'] );
				$password = $_POST['user_pass'];
				$type     = sanitize_text_field( $_POST['user_type'] );
				$exp_days = isset( $_POST['user_expire_days'] ) ? (int) $_POST['user_expire_days'] : 0;

				if ( empty( $username ) || empty( $email ) || empty( $password ) ) {
					$error = 'All fields are required for manual user creation.';
				} elseif ( username_exists( $username ) ) {
					$error = 'Username already exists.';
				} elseif ( email_exists( $email ) ) {
					$error = 'Email address already registered.';
				} else {
					// Create User
					$user_id = wp_create_user( $username, $password, $email );

					if ( is_wp_error( $user_id ) ) {
						$error = $user_id->get_error_message();
					} else {
						// Set default details
						wp_update_user( array( 'ID' => $user_id, 'display_name' => $username ) );
						
						$default_prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
						update_user_meta( $user_id, '_presspaywall_notification_prefs', $default_prefs );

						if ( $type === 'b2b' ) {
							// Setup B2B Admin role and Whitelists
							$raw_domains = isset( $_POST['b2b_domains'] ) ? sanitize_text_field( $_POST['b2b_domains'] ) : '';
							$domains     = array();

							if ( ! empty( $raw_domains ) ) {
								$exploded = explode( ',', $raw_domains );
								foreach ( $exploded as $domain ) {
									$domains[] = strtolower( trim( $domain ) );
								}
							}

							$b2b = new PressPaywall_B2B();
							$b2b->setup_b2b_admin( $user_id, $domains );
							
							// B2B defaults to 365 days
							$expire_ts = time() + ( 365 * DAY_IN_SECONDS );
							update_user_meta( $user_id, '_presspaywall_expire_date', $expire_ts );
							update_user_meta( $user_id, '_presspaywall_subscription_status', 'active' );
						} else {
							// B2C Standard User
							if ( $exp_days > 0 ) {
								$expire_ts = time() + ( $exp_days * DAY_IN_SECONDS );
								update_user_meta( $user_id, '_presspaywall_expire_date', $expire_ts );
								update_user_meta( $user_id, '_presspaywall_subscription_status', 'active' );
							}
						}

						$msg = 'User "' . $username . '" successfully created!';
					}
				}
			}

			// B. EDIT / RESET USER
			if ( $_POST['ap_admin_action'] === 'edit_user' ) {
				check_admin_referer( 'ap_admin_user_nonce', 'ap_nonce' );

				$user_id  = (int) $_POST['user_id'];
				$new_pass = $_POST['user_pass'];
				$email    = sanitize_email( $_POST['user_email'] );
				$exp_days = isset( $_POST['user_expire_days'] ) ? $_POST['user_expire_days'] : '';

				if ( $user_id ) {
					// Update Email
					if ( ! empty( $email ) ) {
						wp_update_user( array( 'ID' => $user_id, 'user_email' => $email ) );
					}

					// Reset Password
					if ( ! empty( $new_pass ) ) {
						wp_set_password( $new_pass, $user_id );
					}

					// "Require user to change password on next login" (the checkbox reflects the saved state)
					if ( ! empty( $_POST['force_password_change'] ) ) {
						update_user_meta( $user_id, '_presspaywall_force_password_change', 1 );
					} else {
						delete_user_meta( $user_id, '_presspaywall_force_password_change' );
					}

					// Update Expiration
					if ( $exp_days === '0' || $exp_days === '' ) {
						// Free Account
						delete_user_meta( $user_id, '_presspaywall_expire_date' );
						delete_user_meta( $user_id, '_presspaywall_subscription_status' );
					} else {
						$expire_ts = time() + ( (int) $exp_days * DAY_IN_SECONDS );
						update_user_meta( $user_id, '_presspaywall_expire_date', $expire_ts );
						update_user_meta( $user_id, '_presspaywall_subscription_status', 'active' );
					}

					$msg = 'User credentials and subscription parameters successfully updated!';
				}
			}

			// D. ADMIN DIRECT SET PASSWORD
			if ( $_POST['ap_admin_action'] === 'admin_set_password' ) {
				check_admin_referer( 'ap_admin_set_pwd_nonce', 'ap_nonce' );

				$target_uid  = (int) $_POST['user_id'];
				$new_pass    = isset( $_POST['new_password'] ) ? trim( $_POST['new_password'] ) : '';
				$force_chg   = ! empty( $_POST['force_password_change'] );
				$target_user = get_userdata( $target_uid );

				if ( ! $target_user ) {
					$error = 'Target user not found.';
				} elseif ( empty( $new_pass ) ) {
					$error = 'Please enter a valid new password.';
				} elseif ( strlen( $new_pass ) < 6 ) {
					$error = 'Password must be at least 6 characters long.';
				} else {
					wp_set_password( $new_pass, $target_uid );
					if ( $force_chg ) {
						update_user_meta( $target_uid, '_presspaywall_force_password_change', 1 );
					} else {
						delete_user_meta( $target_uid, '_presspaywall_force_password_change' );
					}
					$msg = sprintf( 'Password for user "%s" (%s) was updated successfully!', esc_html( $target_user->user_login ), esc_html( $target_user->user_email ) );
				}
			}

			// E. ADMIN SEND RESET LINK (POST)
			if ( $_POST['ap_admin_action'] === 'admin_send_reset_link' ) {
				check_admin_referer( 'ap_admin_send_reset_nonce', 'ap_nonce' );

				$target_uid  = (int) $_POST['user_id'];
				$target_user = get_userdata( $target_uid );

				if ( ! $target_user ) {
					$error = 'Target user not found.';
				} else {
					if ( ! function_exists( 'retrieve_password' ) ) {
						require_once ABSPATH . 'wp-login.php';
					}
					$result = retrieve_password( $target_user->user_login );
					if ( is_wp_error( $result ) ) {
						$error = 'Failed to send password reset email: ' . wp_strip_all_tags( $result->get_error_message() );
					} else {
						$msg = sprintf( 'A password reset email with secure link was successfully sent to %s (%s)!', esc_html( $target_user->user_login ), esc_html( $target_user->user_email ) );
					}
				}
			}
		}

		// SEND RESET LINK VIA GET ACTION
		if ( isset( $_GET['action'] ) && $_GET['action'] === 'send_reset_link' && isset( $_GET['user_id'] ) ) {
			check_admin_referer( 'ap_admin_send_reset_nonce', 'ap_nonce' );

			$target_uid  = (int) $_GET['user_id'];
			$target_user = get_userdata( $target_uid );

			if ( ! $target_user ) {
				$error = 'User not found.';
			} else {
				if ( ! function_exists( 'retrieve_password' ) ) {
					require_once ABSPATH . 'wp-login.php';
				}
				$result = retrieve_password( $target_user->user_login );
				if ( is_wp_error( $result ) ) {
					$error = 'Failed to send password reset email: ' . wp_strip_all_tags( $result->get_error_message() );
				} else {
					$msg = sprintf( 'Password reset email with secure link sent to %s (%s)!', esc_html( $target_user->user_login ), esc_html( $target_user->user_email ) );
				}
			}
		}

		// C. DELETE USER
		if ( isset( $_GET['action'] ) && $_GET['action'] === 'delete' && isset( $_GET['user_id'] ) ) {
			check_admin_referer( 'ap_admin_delete_nonce', 'ap_nonce' );

			$del_user_id = (int) $_GET['user_id'];
			
			if ( $del_user_id === get_current_user_id() ) {
				$error = 'You cannot delete your own logged-in administrator account.';
			} else {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $del_user_id );
				$msg = 'User record permanently purged from database.';
			}
		}

		// D. EXPORT DIRECTORY USERS VIA GET ACTION (TOOLBAR QUICK EXPORTS)
		if ( isset( $_GET['action'] ) && $_GET['action'] === 'export_users' ) {
			check_admin_referer( 'ap_admin_export_nonce', 'ap_nonce' );

			$segment         = isset( $_GET['segment'] ) ? sanitize_key( $_GET['segment'] ) : 'all';
			$format          = isset( $_GET['format'] ) ? sanitize_key( $_GET['format'] ) : 'standard';
			$start_timestamp = isset( $_GET['start_date'] ) && ! empty( $_GET['start_date'] ) ? strtotime( sanitize_text_field( $_GET['start_date'] ) . ' 00:00:00' ) : 0;
			$end_timestamp   = isset( $_GET['end_date'] ) && ! empty( $_GET['end_date'] ) ? strtotime( sanitize_text_field( $_GET['end_date'] ) . ' 23:59:59' ) : 0;

			$this->generate_users_csv_export( $segment, $format, $start_timestamp, $end_timestamp );
			exit;
		}

		// ----------------------------------------------------
		// 2. Fetch User Directory Details with Category Filters
		// ----------------------------------------------------
		$status_filter = isset( $_GET['status_filter'] ) ? sanitize_key( $_GET['status_filter'] ) : 'all';

		$users = get_users( array( 'orderby' => 'ID', 'order' => 'DESC' ) );
		$now = time();
		$three_days_later = $now + ( 3 * DAY_IN_SECONDS );

		$filtered_users = array();
		$count_all          = 0;
		$count_registered   = 0;
		$count_metered      = 0;
		$count_active_b2c   = 0;
		$count_expired      = 0;
		$count_about_expire = 0;
		$count_b2b          = 0;
		$count_expired_b2b  = 0;

		foreach ( $users as $user ) {
			$user_id     = $user->ID;
			$expire_date = get_user_meta( $user_id, '_presspaywall_expire_date', true );
			$b2b_role    = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
			$b2b_parent  = get_user_meta( $user_id, '_presspaywall_b2b_parent', true );

			$is_corporate = ( $b2b_role === 'admin' || ! empty( $b2b_parent ) );
			$parent_expire = 0;
			if ( ! empty( $b2b_parent ) ) {
				$parent_expire = get_user_meta( $b2b_parent, '_presspaywall_expire_date', true );
			}
			$effective_expire = $is_corporate ? ( $b2b_role === 'admin' ? $expire_date : $parent_expire ) : $expire_date;

			$cat = '';

			if ( $is_corporate ) {
				if ( ! empty( $effective_expire ) && $effective_expire <= $now ) {
					$cat = 'expired_b2b';
					$count_expired_b2b++;
				} else {
					$cat = 'b2b';
					$count_b2b++;
				}
			} else {
				if ( empty( $effective_expire ) ) {
					$views_count = (int) get_user_meta( $user_id, '_presspaywall_views_count', true );
					$views_array = get_user_meta( $user_id, '_presspaywall_views', true );
					if ( $views_count > 0 || ( is_array( $views_array ) && ! empty( $views_array ) ) ) {
						$cat = 'metered';
						$count_metered++;
					} else {
						$cat = 'registered';
						$count_registered++;
					}
				} else {
					if ( $effective_expire > $three_days_later ) {
						$cat = 'active_b2c';
						$count_active_b2c++;
					} elseif ( $effective_expire > $now ) {
						$cat = 'about_expire';
						$count_about_expire++;
					} else {
						$cat = 'expired';
						$count_expired++;
					}
				}
			}
			$count_all++;

			if ( $status_filter === 'all' ) {
				$filtered_users[] = $user;
			} elseif ( $status_filter === $cat ) {
				$filtered_users[] = $user;
			}
		}

		// Preload details if Edit form is triggered
		$edit_user = null;
		if ( isset( $_GET['action'] ) && $_GET['action'] === 'edit' && isset( $_GET['user_id'] ) ) {
			$edit_user_id = (int) $_GET['user_id'];
			$edit_user    = get_userdata( $edit_user_id );
		}

		$status_title = 'All';
		if ( $status_filter === 'registered' ) {
			$status_title = 'Registered Users';
		} elseif ( $status_filter === 'metered' ) {
			$status_title = 'Metered Users';
		} elseif ( $status_filter === 'active_b2c' ) {
			$status_title = 'Active B2C Users';
		} elseif ( $status_filter === 'about_expire' ) {
			$status_title = 'About to Expire';
		} elseif ( $status_filter === 'expired' ) {
			$status_title = 'Expired';
		} elseif ( $status_filter === 'b2b' ) {
			$status_title = 'B2B Users';
		} elseif ( $status_filter === 'expired_b2b' ) {
			$status_title = 'Expired B2B (Corporate Subscription)';
		}

		?>
		<div class="wrap presspaywall-admin-wrap">
			<?php $this->render_admin_tabs_header( 'users' ); ?>

			<?php if ( ! empty( $error ) ) : ?>
				<div class="notice notice-error is-dismissible" style="margin: 0 0 20px 0;"><p><strong>Error:</strong> <?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $msg ) ) : ?>
				<div class="notice notice-success is-dismissible" style="margin: 0 0 20px 0;"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>

			<div class="presspaywall-main-grid" style="grid-template-columns: 2fr 1fr;">
				
				<!-- Left Column: Registered Subscribers Table -->
				<div class="dashboard-panel">
					<div class="panel-header">
						<h4>Active Directory Users (Category: <?php echo esc_html( $status_title ); ?>)</h4>
					</div>

					<div style="padding: 15px 24px 0 24px;">
						<ul class="subsubsub" style="margin: 0; padding: 0; list-style: none; font-size: 12px; color: #64748b; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px; line-height: 1.5;">
							<li><a href="?page=presspaywall-users&status_filter=all" style="text-decoration: none; font-weight: <?php echo $status_filter === 'all' ? '700' : '500'; ?>; color: <?php echo $status_filter === 'all' ? '#2563eb' : '#475569'; ?>;">All (<?php echo $count_all; ?>)</a> |</li>
							<li><a href="?page=presspaywall-users&status_filter=registered" style="text-decoration: none; font-weight: <?php echo $status_filter === 'registered' ? '700' : '500'; ?>; color: <?php echo $status_filter === 'registered' ? '#2563eb' : '#475569'; ?>;">Registered Users (<?php echo $count_registered; ?>)</a> |</li>
							<li><a href="?page=presspaywall-users&status_filter=metered" style="text-decoration: none; font-weight: <?php echo $status_filter === 'metered' ? '700' : '500'; ?>; color: <?php echo $status_filter === 'metered' ? '#2563eb' : '#475569'; ?>;">Metered Users (<?php echo $count_metered; ?>)</a> |</li>
							<li><a href="?page=presspaywall-users&status_filter=active_b2c" style="text-decoration: none; font-weight: <?php echo $status_filter === 'active_b2c' ? '700' : '500'; ?>; color: <?php echo $status_filter === 'active_b2c' ? '#2563eb' : '#475569'; ?>;">Active B2C Users (<?php echo $count_active_b2c; ?>)</a> |</li>
							<li><a href="?page=presspaywall-users&status_filter=about_expire" style="text-decoration: none; font-weight: <?php echo $status_filter === 'about_expire' ? '700' : '500'; ?>; color: <?php echo $status_filter === 'about_expire' ? '#2563eb' : '#475569'; ?>;">About to Expire (<?php echo $count_about_expire; ?>)</a> |</li>
							<li><a href="?page=presspaywall-users&status_filter=expired" style="text-decoration: none; font-weight: <?php echo $status_filter === 'expired' ? '700' : '500'; ?>; color: <?php echo $status_filter === 'expired' ? '#2563eb' : '#475569'; ?>;">Expired (<?php echo $count_expired; ?>)</a> |</li>
							<li><a href="?page=presspaywall-users&status_filter=b2b" style="text-decoration: none; font-weight: <?php echo $status_filter === 'b2b' ? '700' : '500'; ?>; color: <?php echo $status_filter === 'b2b' ? '#2563eb' : '#475569'; ?>;">B2B Users (<?php echo $count_b2b; ?>)</a> |</li>
							<li><a href="?page=presspaywall-users&status_filter=expired_b2b" style="text-decoration: none; font-weight: <?php echo $status_filter === 'expired_b2b' ? '700' : '500'; ?>; color: <?php echo $status_filter === 'expired_b2b' ? '#2563eb' : '#475569'; ?>;">Expired B2B (Corporate Subscription) (<?php echo $count_expired_b2b; ?>)</a></li>
						</ul>
					</div>

					<!-- Quick CSV Export Toolbar -->
					<div style="margin: 15px 24px 0 24px; padding: 12px 16px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px;">
						<div style="font-size: 13px; font-weight: 600; color: #334155; display: flex; align-items: center; gap: 6px;">
							<span class="dashicons dashicons-download" style="color: #2563eb; font-size: 18px; width: 18px; height: 18px;"></span>
							<span>Export User Lists:</span>
						</div>
						<div style="display: flex; gap: 8px; flex-wrap: wrap;">
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=presspaywall-users&action=export_users&segment=active' ), 'ap_admin_export_nonce', 'ap_nonce' ) ); ?>" class="button button-secondary" style="font-size: 11px; font-weight: 600; color: #166534; border-color: #86efac; background: #f0fdf4;" title="Export all active subscribers (B2C & B2B)">
								📥 Active Subscribers (<?php echo ( $count_active_b2c + $count_b2b + $count_about_expire ); ?>)
							</a>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=presspaywall-users&action=export_users&segment=about_expire' ), 'ap_admin_export_nonce', 'ap_nonce' ) ); ?>" class="button button-secondary" style="font-size: 11px; font-weight: 600; color: #854d0e; border-color: #fde047; background: #fefce8;" title="Export subscribers expiring in the next 3 days">
								📥 About to Expire (<?php echo $count_about_expire; ?>)
							</a>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=presspaywall-users&action=export_users&segment=expired' ), 'ap_admin_export_nonce', 'ap_nonce' ) ); ?>" class="button button-secondary" style="font-size: 11px; font-weight: 600; color: #991b1b; border-color: #fca5a5; background: #fef2f2;" title="Export all expired subscribers (B2C & B2B)">
								📥 Expired Subscribers (<?php echo ( $count_expired + $count_expired_b2b ); ?>)
							</a>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=presspaywall-users&action=export_users&segment=all' ), 'ap_admin_export_nonce', 'ap_nonce' ) ); ?>" class="button button-secondary" style="font-size: 11px; font-weight: 600;" title="Export complete user directory">
								📥 All Users (<?php echo $count_all; ?>)
							</a>
						</div>
					</div>

					<table class="wp-list-table widefat fixed striped" style="margin-top: 15px;">
						<thead>
							<tr>
								<th style="width: 25%;">User Info</th>
								<th style="width: 20%;">Membership Role</th>
								<th style="width: 25%;">Expiration Overrides</th>
								<th style="width: 15%;">Status</th>
								<th style="width: 15%;">Actions</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $filtered_users ) ) : ?>
								<tr><td colspan="5">No users found in this category.</td></tr>
							<?php else : 
								$now = time();
								$three_days_later = $now + ( 3 * DAY_IN_SECONDS );

								foreach ( $filtered_users as $user ) : 
									$user_id     = $user->ID;
									$expire_date = get_user_meta( $user_id, '_presspaywall_expire_date', true );
									$b2b_role    = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
									$b2b_parent  = get_user_meta( $user_id, '_presspaywall_b2b_parent', true );

									$is_corporate = ( $b2b_role === 'admin' || ! empty( $b2b_parent ) );
									$parent_expire = 0;
									if ( ! empty( $b2b_parent ) ) {
										$parent_expire = get_user_meta( $b2b_parent, '_presspaywall_expire_date', true );
									}
									$effective_expire = $is_corporate ? ( $b2b_role === 'admin' ? $expire_date : $parent_expire ) : $expire_date;

									// Role string
									$role_str = 'Registered User';
									if ( $b2b_role === 'admin' ) {
										$role_str = 'B2B Admin';
									} elseif ( ! empty( $b2b_parent ) ) {
										$role_str = 'B2B Member';
									} elseif ( ! empty( $expire_date ) ) {
										if ( $expire_date > time() ) {
											$role_str = 'B2C Subscriber';
										} else {
											$role_str = 'Expired B2C Subscriber';
										}
									} else {
										$views_count = (int) get_user_meta( $user_id, '_presspaywall_views_count', true );
										$views_array = get_user_meta( $user_id, '_presspaywall_views', true );
										if ( $views_count > 0 || ( is_array( $views_array ) && ! empty( $views_array ) ) ) {
											$role_str = 'Metered Free Reader';
										} else {
											$role_str = 'Registered Free Reader';
										}
									}

									// Status badge
									$badge_class = 'badge-casual';
									$status_str  = 'Registered';

									if ( $is_corporate ) {
										if ( ! empty( $effective_expire ) && $effective_expire <= $now ) {
											$badge_class = 'badge-power';
											$status_str  = 'Expired B2B';
										} else {
											$badge_class = 'badge-casual';
											$status_str  = 'Active B2B';
										}
									} elseif ( ! empty( $expire_date ) ) {
										if ( $expire_date > $three_days_later ) {
											$badge_class = 'badge-casual';
											$status_str  = 'Active B2C';
										} elseif ( $expire_date > $now ) {
											$badge_class = 'badge-engaged';
											$status_str  = 'About to Expire';
										} else {
											$badge_class = 'badge-power';
											$status_str  = 'Expired';
										}
									} else {
										$views_count = (int) get_user_meta( $user_id, '_presspaywall_views_count', true );
										$views_array = get_user_meta( $user_id, '_presspaywall_views', true );
										if ( $views_count > 0 || ( is_array( $views_array ) && ! empty( $views_array ) ) ) {
											$badge_class = 'badge-engaged';
											$status_str  = 'Metered';
										} else {
											$badge_class = 'badge-casual';
											$status_str  = 'Registered';
										}
									}

									$first_name = get_user_meta( $user_id, 'first_name', true );
									$last_name  = get_user_meta( $user_id, 'last_name', true );
									$company    = get_user_meta( $user_id, '_presspaywall_company', true );
									$job_title  = get_user_meta( $user_id, '_presspaywall_job_title', true );
									$phone      = get_user_meta( $user_id, '_presspaywall_phone', true );
									?>
								<tr>
									<td>
										<strong><?php echo esc_html( $user->user_login ); ?></strong>
										<?php if ( ! empty( $first_name ) || ! empty( $last_name ) ) : ?>
											<span style="font-size: 11px; color:#475569; display:block;">Name: <?php echo esc_html( trim( $first_name . ' ' . $last_name ) ); ?></span>
										<?php endif; ?>
										<span style="font-size: 11px; color: #64748b; display:block;"><?php echo esc_html( $user->user_email ); ?></span>
										<?php if ( ! empty( $company ) || ! empty( $job_title ) ) : ?>
											<span style="font-size: 11px; color:#6366f1; font-weight: 500; display:block; margin-top:2px;">
												🏢 <?php echo esc_html( trim( $job_title . ( ! empty( $company ) ? ' @ ' . $company : '' ) ) ); ?>
											</span>
										<?php endif; ?>
										<?php if ( ! empty( $phone ) ) : ?>
											<span style="font-size: 10px; color:#64748b; display:block;">📞 <?php echo esc_html( $phone ); ?></span>
										<?php endif; ?>
									</td>
									<td>
										<span style="font-size: 12px; font-weight: 500; color: #334155;"><?php echo $role_str; ?></span>
									</td>
									<td>
										<?php if ( ! empty( $b2b_parent ) ) : ?>
											<span style="font-size: 11px; color: #64748b;">Inherits Parent Bypass</span>
										<?php elseif ( ! empty( $expire_date ) ) : ?>
											<span style="font-size: 12px; font-weight: 600;"><?php echo ( (float) $expire_date >= 9999999999 ) ? 'Lifetime' : date( get_option( 'date_format' ), (int) $expire_date ); ?></span>
										<?php else : ?>
											<span style="font-size: 11px; color: #94a3b8; font-style: italic;">Unset (No Meter Bypass)</span>
										<?php endif; ?>
									</td>
									<td>
										<span class="badge <?php echo $badge_class; ?>"><?php echo $status_str; ?></span>
									</td>
									<td>
										<div style="display: flex; gap: 4px; flex-wrap: wrap;">
											<a href="<?php echo esc_url( add_query_arg( array( 'action' => 'edit', 'user_id' => $user_id ) ) ); ?>" class="button button-small">Manage</a>
											<button type="button" class="button button-small ap-open-pwd-modal-btn" data-user-id="<?php echo esc_attr( $user_id ); ?>" data-username="<?php echo esc_attr( $user->user_login ); ?>" data-email="<?php echo esc_attr( $user->user_email ); ?>" style="font-size: 11px;">Set Password</button>
											<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'send_reset_link', 'user_id' => $user_id ) ), 'ap_admin_send_reset_nonce', 'ap_nonce' ) ); ?>" class="button button-small" onclick="return confirm('Send a password reset email link to <?php echo esc_js( $user->user_email ); ?>?');" style="font-size: 11px;" title="Send an email with a secure password reset link to this user">Send Reset Link</a>
											<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'delete', 'user_id' => $user_id ) ), 'ap_admin_delete_nonce', 'ap_nonce' ) ); ?>" class="button button-small button-link-delete" onclick="return confirm('Purge user <?php echo esc_js($user->user_login); ?> permanently from system? This operation is irreversible.')">Delete</a>
										</div>
									</td>
								</tr>
							<?php endforeach; endif; ?>
						</tbody>
					</table>
				</div>

				<!-- Right Column: Context Action Forms (Add / Edit Panels) -->
				<div>
					<?php if ( $edit_user ) : 
						$user_expire = get_user_meta( $edit_user->ID, '_presspaywall_expire_date', true );
						$remain_days = 0;
						if ( ! empty( $user_expire ) && $user_expire > time() ) {
							$remain_days = ceil( ( $user_expire - time() ) / DAY_IN_SECONDS );
						}
					?>
						<!-- Edit / Reset Credentials Box -->
						<div class="dashboard-panel" style="border: 1px solid #3b82f6;">
							<div class="panel-header" style="background: rgba(59, 130, 246, 0.05); padding: 15px 24px; border-bottom: 1px solid rgba(59, 130, 246, 0.2);">
								<h4 style="color: #2563eb; margin: 0;">Edit User: <?php echo esc_html( $edit_user->user_login ); ?></h4>
							</div>
							<div style="padding: 24px;">
								<form method="post" action="<?php echo esc_url( remove_query_arg( array( 'action', 'user_id' ) ) ); ?>">
									<?php wp_nonce_field( 'ap_admin_user_nonce', 'ap_nonce' ); ?>
									<input type="hidden" name="ap_admin_action" value="edit_user">
									<input type="hidden" name="user_id" value="<?php echo $edit_user->ID; ?>">

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Email Address</label>
										<input type="email" name="user_email" value="<?php echo esc_attr( $edit_user->user_email ); ?>" required class="regular-text" style="width: 100%;">
									</div>

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Set New Password</label>
										<div style="display: flex; gap: 6px;">
											<input type="password" id="ap_edit_user_pass" name="user_pass" placeholder="Leave blank to keep current" class="regular-text" style="flex: 1;">
											<button type="button" class="button button-secondary" onclick="var p=Math.random().toString(36).slice(-10)+Math.random().toString(36).toUpperCase().slice(-4)+'!@'; document.getElementById('ap_edit_user_pass').value=p; document.getElementById('ap_edit_user_pass').type='text';">Generate</button>
										</div>
										<p class="description" style="font-size: 11px; margin-top: 4px;">Set a new password directly for this user. Click "Generate" to create a strong password.</p>
										<label style="display: flex; align-items: center; gap: 6px; font-size: 12px; margin-top: 6px; color: #475569;">
											<input type="checkbox" name="force_password_change" value="1" <?php checked( (int) get_user_meta( $edit_user->ID, '_presspaywall_force_password_change', true ), 1 ); ?>>
											Require user to change password on next login
										</label>
									</div>

									<div style="margin-bottom: 20px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Add Subscription Bypass (Days)</label>
										<input type="number" name="user_expire_days" value="<?php echo $remain_days; ?>" min="0" class="small-text" style="width: 100px;">
										<p class="description" style="font-size: 11px;">Add override days from today (e.g. 30 days). Set to 0 to make reader Free.</p>
									</div>

									<button type="submit" class="button button-primary">Update Credentials & Plan</button>
									<a href="<?php echo esc_url( remove_query_arg( array( 'action', 'user_id' ) ) ); ?>" class="button" style="margin-left: 5px;">Cancel</a>
								</form>

								<hr style="border: 0; border-top: 1px solid #e2e8f0; margin: 25px 0 20px 0;">

								<!-- Send Password Reset Link Form -->
								<div>
									<h5 style="margin: 0 0 6px 0; font-size: 13px; color: #0f172a;">Send Reset Link by Email</h5>
									<p style="font-size: 12px; color: #64748b; margin-top: 0; margin-bottom: 12px; line-height: 1.4;">Dispatches an official WordPress email to <strong><?php echo esc_html( $edit_user->user_email ); ?></strong> containing a one-time secure password reset link.</p>
									<form method="post" action="<?php echo esc_url( remove_query_arg( array( 'action', 'user_id' ) ) ); ?>">
										<?php wp_nonce_field( 'ap_admin_send_reset_nonce', 'ap_nonce' ); ?>
										<input type="hidden" name="ap_admin_action" value="admin_send_reset_link">
										<input type="hidden" name="user_id" value="<?php echo $edit_user->ID; ?>">
										<button type="submit" class="button button-secondary" onclick="return confirm('Send a password reset email link to <?php echo esc_js( $edit_user->user_email ); ?>?');">
											✉️ Send Password Reset Email
										</button>
									</form>
								</div>
							</div>
						</div>

					<?php else : ?>
						<!-- Manual User Addition Box -->
						<div class="dashboard-panel">
							<div class="panel-header">
								<h4>Add Member manually</h4>
							</div>
							<div style="padding: 24px;">
								<form method="post" action="">
									<?php wp_nonce_field( 'ap_admin_user_nonce', 'ap_nonce' ); ?>
									<input type="hidden" name="ap_admin_action" value="add_user">

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Username</label>
										<input type="text" name="user_login" required placeholder="john_doe" style="width: 100%;">
									</div>

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Email Address</label>
										<input type="email" name="user_email" required placeholder="john@company.com" style="width: 100%;">
									</div>

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Password</label>
										<input type="password" name="user_pass" required placeholder="Minimum 8 characters" style="width: 100%;">
									</div>

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Membership Category</label>
										<select name="user_type" id="man_user_type" style="width: 100%;">
											<option value="b2c">B2C Standard Reader</option>
											<option value="b2b">B2B Corporate Administrator</option>
										</select>
									</div>

									<!-- Dynamic field: Expiration override only for B2C -->
									<div id="man_b2c_fields" style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Subscription Validity (Days)</label>
										<input type="number" name="user_expire_days" value="0" min="0" style="width: 100px;">
										<p class="description" style="font-size: 11px;">E.g. 30. Leave 0 to start as Free.</p>
									</div>

									<!-- Dynamic field: Whitelists only for B2B -->
									<div id="man_b2b_fields" style="margin-bottom: 15px; display: none;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Corporate Email Whitelist Domains</label>
										<input type="text" name="b2b_domains" placeholder="company.com, corporation.org" style="width: 100%;">
										<p class="description" style="font-size: 11px;">Comma-separated values.</p>
									</div>

									<button type="submit" class="button button-primary">Manually Add User</button>
								</form>
							</div>

							<script>
								jQuery(document).ready(function($) {
									$('#man_user_type').on('change', function() {
										if ($(this).val() === 'b2b') {
											$('#man_b2b_fields').slideDown(200);
											$('#man_b2c_fields').slideUp(150);
										} else {
											$('#man_b2b_fields').slideUp(150);
											$('#man_b2c_fields').slideDown(200);
										}
									});
								});
							</script>
						</div>

						<!-- Bulk Copy-Paste Registration Box -->
						<div class="dashboard-panel" style="margin-top: 20px;">
							<div class="panel-header">
								<h4>Bulk Add Users (Paste List)</h4>
							</div>
							<div style="padding: 24px;">
								<form method="post" action="">
									<?php wp_nonce_field( 'ap_admin_bulk_nonce', 'ap_nonce' ); ?>
									<input type="hidden" name="ap_admin_action" value="bulk_register">

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Paste List of Users</label>
										<textarea name="ap_bulk_emails" rows="6" placeholder="john@company.com&#10;jane@company.com&#10;username,email,password" style="width: 100%; font-family: monospace; font-size: 12px;"></textarea>
										<p class="description" style="font-size: 11px;">Enter one user per line. You can paste a list of raw email addresses, or comma-separated values (CSV style): <code>username,email,password</code></p>
									</div>

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Membership Category</label>
										<select name="ap_bulk_role" style="width: 100%;">
											<option value="subscriber">B2C Standard Reader</option>
											<option value="b2b_admin">B2B Corporate Administrator</option>
										</select>
									</div>

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Bypass Validity Duration (Days)</label>
										<input type="number" name="ap_bulk_expire_days" value="30" min="1" style="width: 100px;">
										<p class="description" style="font-size: 11px;">Applies to standard readers (B2C).</p>
									</div>

									<button type="submit" class="button button-primary">Bulk Register List</button>
								</form>
							</div>
						</div>

						<!-- Export Users Box -->
						<div class="dashboard-panel" style="margin-top: 20px;">
							<div class="panel-header">
								<h4>Export Directory Users</h4>
							</div>
							<div style="padding: 24px;">
								<form method="post" action="">
									<?php wp_nonce_field( 'ap_admin_export_nonce', 'ap_nonce' ); ?>
									<input type="hidden" name="ap_admin_action" value="export_users">

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Filter Segment to Export</label>
										<select name="ap_export_segment" style="width: 100%;">
											<option value="all">All Directory Users</option>
											<option value="active">Active Subscribers (All: B2C & B2B)</option>
											<option value="about_expire">About to Expire Subscribers (within 3 days)</option>
											<option value="expired">Expired Subscribers (All: B2C & B2B)</option>
											<option value="active_b2c">Active B2C Users Only</option>
											<option value="b2b">Active B2B Users Only</option>
											<option value="expired_b2c">Expired B2C Users Only</option>
											<option value="expired_b2b">Expired B2B (Corporate Subscription)</option>
											<option value="registered">Registered Users (Free / No Meter Views)</option>
											<option value="metered">Metered Users (Free / With Meter Views)</option>
										</select>
										<p class="description" style="font-size: 11px;">Downloads a CSV export matching the selected membership status.</p>
									</div>

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Select Export Format</label>
										<select name="ap_export_format" style="width: 100%;">
											<option value="standard">Standard Export (Profile & Metadata)</option>
											<option value="lifecycle">Subscription Lifecycle (Status, Start & End Dates)</option>
											<option value="migration">Full Migration Backup (Includes Password Hashes)</option>
										</select>
										<p class="description" style="font-size: 11px;">Select Standard details, Lifecycle (status, start/end dates), or Migration backup with passwords.</p>
									</div>

									<div style="margin-bottom: 15px;">
										<label style="display: block; font-weight: 600; margin-bottom: 5px;">Filter by Registration Date Range (Optional)</label>
										<div style="display: flex; gap: 10px;">
											<div style="flex: 1;">
												<span style="font-size: 11px; color: #475569; display: block; margin-bottom: 3px;">From Date</span>
												<input type="date" name="ap_export_start_date" style="width: 100%; padding: 5px; border-radius: 6px; border: 1px solid #cbd5e1; font-family: inherit; font-size: 12px; height: auto;">
											</div>
											<div style="flex: 1;">
												<span style="font-size: 11px; color: #475569; display: block; margin-bottom: 3px;">To Date</span>
												<input type="date" name="ap_export_end_date" style="width: 100%; padding: 5px; border-radius: 6px; border: 1px solid #cbd5e1; font-family: inherit; font-size: 12px; height: auto;">
											</div>
										</div>
										<p class="description" style="font-size: 11px; margin-top: 5px;">Specify start and end registration dates to narrow your export.</p>
									</div>

									<button type="submit" class="button button-primary">Download CSV Export</button>
								</form>
							</div>
						</div>
					<?php endif; ?>
				</div>

			</div>
		</div>

		<!-- Set Password Modal Popup -->
		<div id="ap-admin-pwd-modal" style="display: none; position: fixed; z-index: 100000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(15, 23, 42, 0.6); backdrop-filter: blur(2px);">
			<div style="background-color: #ffffff; margin: 10% auto; padding: 25px; border-radius: 12px; width: 100%; max-width: 440px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.2); position: relative; border: 1px solid #e2e8f0; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
				<div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px; margin-bottom: 18px;">
					<h3 style="margin: 0; font-size: 16px; color: #0f172a;">Set User Password</h3>
					<span id="ap-pwd-modal-close" style="font-size: 22px; cursor: pointer; color: #94a3b8; line-height: 1;">&times;</span>
				</div>

				<form method="post" action="">
					<?php wp_nonce_field( 'ap_admin_set_pwd_nonce', 'ap_nonce' ); ?>
					<input type="hidden" name="ap_admin_action" value="admin_set_password">
					<input type="hidden" id="ap-modal-user-id" name="user_id" value="">

					<div style="margin-bottom: 12px; background: #f8fafc; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0; font-size: 13px;">
						<span style="color: #64748b;">User:</span> <strong id="ap-modal-username-display" style="color: #0f172a;"></strong> 
						<span id="ap-modal-email-display" style="color: #64748b; font-size: 12px; display: block; margin-top: 2px;"></span>
					</div>

					<div style="margin-bottom: 15px;">
						<label style="display: block; font-weight: 600; font-size: 13px; color: #334155; margin-bottom: 6px;">New Password</label>
						<div style="display: flex; gap: 6px;">
							<input type="password" id="ap-modal-password-input" name="new_password" required placeholder="Minimum 6 characters" style="flex: 1; padding: 6px 10px; border-radius: 6px; border: 1px solid #cbd5e1; font-size: 13px;">
							<button type="button" class="button" id="ap-modal-generate-btn" style="font-size: 12px;">Generate</button>
						</div>
					</div>

					<div style="margin-bottom: 20px;">
						<label style="display: flex; align-items: center; gap: 6px; font-size: 12px; color: #475569; cursor: pointer;">
							<input type="checkbox" name="force_password_change" value="1" checked>
							Require user to change password on next login
						</label>
					</div>

					<div style="display: flex; justify-content: flex-end; gap: 8px;">
						<button type="button" class="button" id="ap-modal-cancel-btn">Cancel</button>
						<button type="submit" class="button button-primary">Set Password</button>
					</div>
				</form>
			</div>
		</div>

		<script>
		document.addEventListener('DOMContentLoaded', function() {
			var modal = document.getElementById('ap-admin-pwd-modal');
			var closeBtn = document.getElementById('ap-pwd-modal-close');
			var cancelBtn = document.getElementById('ap-modal-cancel-btn');
			var generateBtn = document.getElementById('ap-modal-generate-btn');
			var pwdInput = document.getElementById('ap-modal-password-input');

			function closeModal() {
				if (modal) modal.style.display = 'none';
			}

			if (closeBtn) closeBtn.addEventListener('click', closeModal);
			if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

			window.addEventListener('click', function(e) {
				if (e.target === modal) {
					closeModal();
				}
			});

			if (generateBtn && pwdInput) {
				generateBtn.addEventListener('click', function() {
					var chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%&*';
					var pass = '';
					for (var i = 0; i < 14; i++) {
						pass += chars.charAt(Math.floor(Math.random() * chars.length));
					}
					pwdInput.value = pass;
					pwdInput.type = 'text';
				});
			}

			// Open modal triggers
			var openButtons = document.querySelectorAll('.ap-open-pwd-modal-btn');
			openButtons.forEach(function(btn) {
				btn.addEventListener('click', function() {
					var uid = this.getAttribute('data-user-id');
					var uname = this.getAttribute('data-username');
					var email = this.getAttribute('data-email');

					document.getElementById('ap-modal-user-id').value = uid;
					document.getElementById('ap-modal-username-display').textContent = uname;
					document.getElementById('ap-modal-email-display').textContent = email ? '(' + email + ')' : '';
					pwdInput.value = '';
					pwdInput.type = 'password';

					modal.style.display = 'block';
				});
			});
		});
		</script>
		<?php
	}

	/**
	 * RENDER & PROCESS: Admin CSV User Importer & Migrator Tool.
	 */
	public function render_admin_import() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have sufficient permissions to access this page.' );
		}

		// Handle template download link
		if ( isset( $_GET['download_template'] ) && $_GET['download_template'] === '1' ) {
			if ( ob_get_length() ) {
				ob_end_clean();
			}
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename=presspaywall_users_import_template.csv' );
			$out = fopen( 'php://output', 'w' );
			fputcsv( $out, array( 'username', 'email', 'password', 'first_name', 'last_name', 'company', 'job_title', 'phone', 'role', 'expire_date' ) );
			fputcsv( $out, array( 'corporate_bob', 'bob@company.com', 'raw_or_hashed_password', 'Bob', 'Johnson', 'Acme Corp', 'VP Marketing', '+15551234', 'b2b_admin', '2027-12-31' ) );
			fputcsv( $out, array( 'reader_alice', 'alice@gmail.com', 'raw_or_hashed_password', 'Alice', 'Smith', '', '', '', 'subscriber', '2026-08-15' ) );
			fclose( $out );
			exit;
		}

		$error     = '';
		$msg       = '';
		$log_lines = array();

		// Handle upload form submission
		if ( isset( $_POST['ap_import_submit'] ) ) {
			check_admin_referer( 'ap_import_nonce', 'ap_nonce' );

			if ( empty( $_FILES['import_csv']['tmp_name'] ) ) {
				$error = 'Please select a valid CSV file to upload.';
			} else {
				$file = $_FILES['import_csv']['tmp_name'];
				$handle = fopen( $file, 'r' );
				if ( $handle === false ) {
					$error = 'Could not open the uploaded CSV file.';
				} else {
					$headers = fgetcsv( $handle );
					if ( empty( $headers ) ) {
						$error = 'CSV file has no headers.';
					} else {
						// Normalize headers
						$headers = array_map( 'strtolower', array_map( 'trim', $headers ) );

						$imported  = 0;
						$updated   = 0;
						$skipped   = 0;
						$failed    = 0;
						$row_index = 1;

						while ( ( $row = fgetcsv( $handle ) ) !== false ) {
							$row_index++;
							if ( count( $row ) < 2 ) {
								continue;
							}

							$data = array_combine( $headers, array_pad( $row, count( $headers ), '' ) );

							$username = isset( $data['username'] ) ? sanitize_user( trim( $data['username'] ) ) : '';
							$email    = isset( $data['email'] ) ? sanitize_email( trim( $data['email'] ) ) : '';
							$password = isset( $data['password'] ) ? trim( $data['password'] ) : '';

							$force_temp_pass = isset( $_POST['ap_force_temp_pass'] ) && $_POST['ap_force_temp_pass'] === '1';
							if ( $force_temp_pass ) {
								$password = 'TempPass2026!';
							}

							if ( empty( $username ) || empty( $email ) ) {
								$failed++;
								$log_lines[] = "Row {$row_index}: Skipped due to missing username or email.";
								continue;
							}

							// Check if user already exists
							$existing_by_email = get_user_by( 'email', $email );
							$existing_by_name  = get_user_by( 'login', $username );
							$existing_user     = $existing_by_email ? $existing_by_email : $existing_by_name;

							$is_new = false;
							if ( $existing_user ) {
								if ( $_POST['ap_existing_action'] === 'skip' ) {
									$skipped++;
									$log_lines[] = "Row {$row_index}: Skipped user '{$username}' (already exists).";
									continue;
								} else {
									$user_id = $existing_user->ID;
									
									// Update password if provided
									if ( ! empty( $password ) ) {
										global $wpdb;
										if ( preg_match( '/^\$[2P]\$/', $password ) || strlen( $password ) === 32 || preg_match( '/^\$2y\$/', $password ) ) {
											$wpdb->update(
												$wpdb->users,
												array( 'user_pass' => $password ),
												array( 'ID' => $user_id )
											);
										} else {
											wp_set_password( $password, $user_id );
										}
									}
									$updated++;
								}
							} else {
								$is_new = true;
								// Create new user
								$dummy_pass = empty( $password ) ? wp_generate_password() : $password;
								$user_id    = wp_create_user( $username, $dummy_pass, $email );

								if ( is_wp_error( $user_id ) ) {
									$failed++;
									$log_lines[] = "Row {$row_index}: Failed to create user '{$username}': " . $user_id->get_error_message();
									continue;
								}

								// Override with old platform pre-hashed passwords if present
								if ( ! empty( $password ) && ( preg_match( '/^\$[2P]\$/', $password ) || strlen( $password ) === 32 || preg_match( '/^\$2y\$/', $password ) ) ) {
									global $wpdb;
									$wpdb->update(
										$wpdb->users,
										array( 'user_pass' => $password ),
										array( 'ID' => $user_id )
									);
								}
								$imported++;
							}

							// Save metadata
							$first_name = isset( $data['first_name'] ) ? sanitize_text_field( $data['first_name'] ) : '';
							$last_name  = isset( $data['last_name'] ) ? sanitize_text_field( $data['last_name'] ) : '';
							$company    = isset( $data['company'] ) ? sanitize_text_field( $data['company'] ) : '';
							$job_title  = isset( $data['job_title'] ) ? sanitize_text_field( $data['job_title'] ) : '';
							$phone      = isset( $data['phone'] ) ? sanitize_text_field( $data['phone'] ) : '';
							$role       = isset( $data['role'] ) ? sanitize_text_field( $data['role'] ) : 'subscriber';
							$expire     = isset( $data['expire_date'] ) ? sanitize_text_field( $data['expire_date'] ) : '';

							wp_update_user( array(
								'ID'           => $user_id,
								'first_name'   => $first_name,
								'last_name'    => $last_name,
								'display_name' => ! empty( $first_name ) ? $first_name . ' ' . $last_name : $username
							) );

							if ( ! empty( $company ) ) {
								update_user_meta( $user_id, '_presspaywall_company', $company );
							}
							if ( ! empty( $job_title ) ) {
								update_user_meta( $user_id, '_presspaywall_job_title', $job_title );
							}
							if ( ! empty( $phone ) ) {
								update_user_meta( $user_id, '_presspaywall_phone', $phone );
							}

							// Expiration overrides
							if ( ! empty( $expire ) ) {
								$expire_ts = is_numeric( $expire ) ? (int) $expire : strtotime( $expire );
								if ( $expire_ts ) {
									update_user_meta( $user_id, '_presspaywall_expire_date', $expire_ts );
								}
							}

							// Preferences & default segmentation
							$default_prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
							update_user_meta( $user_id, '_presspaywall_notification_prefs', $default_prefs );

							if ( $role === 'b2b_admin' || $role === 'b2b' ) {
								update_user_meta( $user_id, '_presspaywall_b2b_role', 'admin' );
								update_user_meta( $user_id, '_presspaywall_plan_tier', 'b2b' );
							}

							// Force password change check
							if ( $force_temp_pass ) {
								update_user_meta( $user_id, '_presspaywall_force_password_change', 1 );

								$emails = new PressPaywall_Emails();
								$subject = 'Your account has been migrated - Action Required';
								$title   = 'Account Migrated';
								$login_url = home_url( '/login' );
								$body_content  = '<p>Hello ' . esc_html( $username ) . ',</p>';
								$body_content .= '<p>Your account has been successfully migrated to our new subscription management system.</p>';
								$body_content .= '<p>A temporary password has been set for your account. You will be required to change it upon your first login.</p>';
								$body_content .= '<p><strong>Temporary Password:</strong> <code>TempPass2026!</code></p>';
								$body_content .= '<p style="margin-top: 25px;"><a href="' . esc_url( $login_url ) . '" class="email-btn">Sign In & Change Password</a></p>';

								$emails->send_html_email( $email, $subject, $title, $body_content );
							}

							$log_lines[] = $is_new ? 
								"Row {$row_index}: Imported '{$username}' successfully." :
								"Row {$row_index}: Updated existing user '{$username}' successfully.";
						}
						fclose( $handle );
						$msg = "Migration complete! Imported: {$imported}, Updated: {$updated}, Skipped: {$skipped}, Failed: {$failed}.";
					}
				}
			}
		}

		?>
		<div class="wrap presspaywall-admin-wrap">
			<?php $this->render_admin_tabs_header( 'import' ); ?>

			<?php if ( ! empty( $error ) ) : ?>
				<div class="notice notice-error is-dismissible" style="margin: 0 0 20px 0;"><p><strong>Error:</strong> <?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $msg ) ) : ?>
				<div class="notice notice-success is-dismissible" style="margin: 0 0 20px 0;"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>

			<div class="presspaywall-main-grid" style="grid-template-columns: 2fr 1fr;">
				
				<!-- Left Column: Upload Form -->
				<div class="dashboard-panel">
					<div class="panel-header">
						<h4>CSV Platform Migrator</h4>
					</div>
					<div style="padding: 24px;">
						<form method="post" enctype="multipart/form-data">
							<?php wp_nonce_field( 'ap_import_nonce', 'ap_nonce' ); ?>
							
							<div style="margin-bottom: 20px;">
								<label style="display: block; font-weight: 600; margin-bottom: 8px; font-size: 14px;">Select CSV Migration File</label>
								<input type="file" name="import_csv" accept=".csv" required style="border: 1px solid #cbd5e1; padding: 8px; border-radius: 6px; width: 100%; max-width: 400px; background: #fff;">
								<p class="description">Select a standard CSV user export file. Download the default template for the exact column formatting.</p>
							</div>

							<div style="margin-bottom: 20px;">
								<label style="display: block; font-weight: 600; margin-bottom: 8px; font-size: 14px;">If User Username or Email Already Exists</label>
								<select name="ap_existing_action" style="padding: 6px; border-radius: 6px; width: 100%; max-width: 400px;">
									<option value="skip">Skip the record (Retain existing user intact)</option>
									<option value="update">Update password & metadata (Overwrite with CSV values)</option>
								</select>
							</div>

							<div style="margin-bottom: 20px;">
								<label style="display: flex; align-items: center; font-weight: 600; font-size: 14px; cursor: pointer;">
									<input type="checkbox" name="ap_force_temp_pass" value="1" style="margin-right: 8px; width: auto; height: auto; margin-top: 0;">
									Assign default password & force password change on login
								</label>
								<p class="description" style="margin-left: 24px; font-size: 11px;">If checked, ignores any CSV passwords, resets user passwords to <code>TempPass2026!</code>, emails them the credentials, and forces a password reset on first login.</p>
							</div>

							<div style="margin-top: 25px;">
								<button type="submit" name="ap_import_submit" class="button button-primary" style="padding: 6px 15px; height: auto; font-size: 13px;">Execute Migration Import</button>
								<a href="<?php echo esc_url( add_query_arg( 'download_template', '1' ) ); ?>" class="button" style="padding: 6px 15px; height: auto; font-size: 13px; margin-left: 10px;">Download Template CSV</a>
							</div>
						</form>

						<?php if ( ! empty( $log_lines ) ) : ?>
							<div style="margin-top: 30px; border-top: 1px solid #e2e8f0; padding-top: 20px;">
								<h5 style="margin: 0 0 10px 0; font-size: 14px; font-weight: 600; color: #1e293b;">Migration Log Output</h5>
								<div style="background: #0f172a; color: #38bdf8; font-family: monospace; font-size: 12px; padding: 15px; border-radius: 8px; max-height: 250px; overflow-y: auto; line-height: 1.6;">
									<?php foreach ( $log_lines as $line ) {
										echo esc_html( $line ) . "<br>";
									} ?>
								</div>
							</div>
						<?php endif; ?>
					</div>
				</div>

				<!-- Right Column: Info Guide -->
				<div class="dashboard-panel">
					<div class="panel-header">
						<h4>Migration Instructions</h4>
					</div>
					<div style="padding: 24px; font-size: 13px; line-height: 1.6; color: #334155;">
						<p><strong>Supported Passwords:</strong></p>
						<ul style="list-style: disc; margin-left: 15px; padding: 0;">
							<li style="margin-bottom: 8px;"><strong>Plain Text:</strong> Standard readable string; automatically hashed securely upon import.</li>
							<li style="margin-bottom: 8px;"><strong>Pre-Hashed (WordPress/phpBB):</strong> MD5 or Portable phpass hashes (e.g. starting with <code>$P$</code> or standard 32-character hashes) are directly injected without double-hashing!</li>
							<li style="margin-bottom: 8px;"><strong>Bcrypt Hashes:</strong> Hashes starting with <code>$2y$</code> are natively saved and match standard modern server structures.</li>
						</ul>

						<p style="margin-top: 20px;"><strong>Supported Roles:</strong></p>
						<ul style="list-style: disc; margin-left: 15px; padding: 0;">
							<li style="margin-bottom: 6px;"><code>subscriber</code> &rarr; Standard B2C Subscriber</li>
							<li style="margin-bottom: 6px;"><code>b2b_admin</code> &rarr; Corporate group owner</li>
						</ul>
					</div>
				</div>

			</div>
		</div>
		<?php
	}

	/**
	 * RENDER & PROCESS: Admin B2B Corporate Directory.
	 */
	public function render_admin_b2b_directory() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have sufficient permissions to access this page.' );
		}

		$error = '';
		$msg   = '';

		$b2b = new PressPaywall_B2B();

		// ----------------------------------------------------
		// 1. Process POST Actions
		// ----------------------------------------------------
		if ( isset( $_POST['ap_admin_b2b_dir_action'] ) && $_POST['ap_admin_b2b_dir_action'] === 'add_corporate_member' ) {
			check_admin_referer( 'ap_admin_b2b_dir_nonce', 'ap_nonce' );

			$parent_id = (int) $_POST['corporate_parent_id'];
			$email     = strtolower( trim( sanitize_email( $_POST['member_email'] ) ) );
			$name      = sanitize_text_field( $_POST['member_name'] );
			$password  = $_POST['member_pass'];

			if ( empty( $parent_id ) || empty( $email ) || ! is_email( $email ) ) {
				$error = 'Please provide a valid B2B Corporate Parent and Email address.';
			} else {
				$parent_user = get_userdata( $parent_id );
				$parent_role = get_user_meta( $parent_id, '_presspaywall_b2b_role', true );

				if ( ! $parent_user || $parent_role !== 'admin' ) {
					$error = 'The selected Corporate Parent is invalid.';
				} else {
					// Check if user already exists
					$existing_user = get_user_by( 'email', $email );

					// Sync/inherit expiration date from parent
					$parent_expire = get_user_meta( $parent_id, '_presspaywall_expire_date', true );
					if ( empty( $parent_expire ) ) {
						// Fallback to 1 year
						$parent_expire = time() + ( 365 * DAY_IN_SECONDS );
					}

					if ( $existing_user ) {
						// Link existing user
						update_user_meta( $existing_user->ID, '_presspaywall_b2b_role', 'member' );
						update_user_meta( $existing_user->ID, '_presspaywall_b2b_parent', $parent_id );
						update_user_meta( $existing_user->ID, '_presspaywall_expire_date', $parent_expire );
						update_user_meta( $existing_user->ID, '_presspaywall_subscription_status', 'active' );

						// Also remove from pending invites of this parent if exists
						$b2b->remove_invite_record( $parent_id, $email );

						$msg = sprintf( 'Successfully linked existing user "%s" to corporate parent "%s".', $email, $parent_user->display_name );
					} else {
						// Create new user
						$username = sanitize_user( current( explode( '@', $email ) ) );
						
						// Handle duplicate username edge cases
						$orig_username = $username;
						$count = 1;
						while ( username_exists( $username ) ) {
							$username = $orig_username . $count;
							$count++;
						}

						if ( empty( $password ) ) {
							$password = wp_generate_password();
						}

						$new_user_id = wp_create_user( $username, $password, $email );

						if ( is_wp_error( $new_user_id ) ) {
							$error = $new_user_id->get_error_message();
						} else {
							wp_update_user( array(
								'ID'           => $new_user_id,
								'display_name' => ! empty( $name ) ? $name : $username,
							) );

							$default_prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
							update_user_meta( $new_user_id, '_presspaywall_notification_prefs', $default_prefs );

							update_user_meta( $new_user_id, '_presspaywall_b2b_role', 'member' );
							update_user_meta( $new_user_id, '_presspaywall_b2b_parent', $parent_id );
							update_user_meta( $new_user_id, '_presspaywall_expire_date', $parent_expire );
							update_user_meta( $new_user_id, '_presspaywall_subscription_status', 'active' );

							// Remove from pending invites of this parent if exists
							$b2b->remove_invite_record( $parent_id, $email );

							$msg = sprintf( 'Successfully created new user "%s" (Username: %s) and linked to corporate parent "%s".', $email, $username, $parent_user->display_name );
						}
					}
				}
			}
		}

		// Action: Add Corporate Company
		if ( isset( $_POST['ap_admin_b2b_dir_action'] ) && $_POST['ap_admin_b2b_dir_action'] === 'add_corporate_company' ) {
			check_admin_referer( 'ap_admin_b2b_dir_company_nonce', 'ap_nonce' );

			$company_name   = sanitize_text_field( $_POST['company_name'] );
			$admin_username = sanitize_user( trim( $_POST['admin_username'] ) );
			$admin_email    = strtolower( trim( sanitize_email( $_POST['admin_email'] ) ) );
			$admin_pass     = $_POST['admin_pass'];
			$seats          = (int) $_POST['company_seats'];
			$domains_raw    = sanitize_text_field( $_POST['company_domains'] );
			$duration       = isset( $_POST['company_duration'] ) ? (int) $_POST['company_duration'] : 365;

			if ( empty( $company_name ) || empty( $admin_username ) || empty( $admin_email ) || ! is_email( $admin_email ) || $seats < 1 ) {
				$error = 'Please provide a valid Company Name, Admin Username, Admin Email, and Number of Seats (minimum 1).';
			} else {
				if ( email_exists( $admin_email ) ) {
					$error = 'The admin email address is already registered.';
				} elseif ( username_exists( $admin_username ) ) {
					$error = 'The admin username is already registered.';
				} else {
					if ( empty( $admin_pass ) ) {
						$admin_pass = wp_generate_password();
					}

					$new_admin_id = wp_create_user( $admin_username, $admin_pass, $admin_email );

					if ( is_wp_error( $new_admin_id ) ) {
						$error = $new_admin_id->get_error_message();
					} else {
						// Parse domains list
						$domains = array();
						if ( ! empty( $domains_raw ) ) {
							$parts = explode( ',', $domains_raw );
							foreach ( $parts as $part ) {
								$d = strtolower( trim( $part ) );
								if ( ! empty( $d ) ) {
									$domains[] = $d;
								}
							}
						}

						// Save metadata for B2B Corporate Parent
						update_user_meta( $new_admin_id, '_presspaywall_b2b_role', 'admin' );
						update_user_meta( $new_admin_id, '_presspaywall_b2b_company', $company_name );
						update_user_meta( $new_admin_id, '_presspaywall_company', $company_name );
						update_user_meta( $new_admin_id, '_presspaywall_b2b_seats', $seats );
						update_user_meta( $new_admin_id, '_presspaywall_b2b_domains', $domains );
						update_user_meta( $new_admin_id, '_presspaywall_expire_date', time() + ( $duration * DAY_IN_SECONDS ) );
						update_user_meta( $new_admin_id, '_presspaywall_subscription_status', 'active' );
						update_user_meta( $new_admin_id, '_presspaywall_subscription_start_date', time() );

						wp_update_user( array(
							'ID'           => $new_admin_id,
							'display_name' => $company_name,
						) );

						$default_prefs = array( 'welcome' => 1, 'reminder' => 1, 'b2b_invites' => 1 );
						update_user_meta( $new_admin_id, '_presspaywall_notification_prefs', $default_prefs );

						$msg = sprintf( 'Successfully registered B2B corporate company "%s". Admin account "%s" created with %d seats allocation.', $company_name, $admin_email, $seats );
					}
				}
			}
		}

		// ----------------------------------------------------
		// 2. Process GET Actions
		// ----------------------------------------------------
		if ( isset( $_GET['ap_action'] ) ) {

			// A. UNLINK/REMOVE/DELETE CORPORATE MEMBER
			if ( $_GET['ap_action'] === 'unlink_corporate_member' && isset( $_GET['member_id'] ) && isset( $_GET['parent_id'] ) ) {
				check_admin_referer( 'ap_admin_b2b_dir_unlink_nonce', 'ap_nonce' );

				$member_id = (int) $_GET['member_id'];
				$parent_id = (int) $_GET['parent_id'];

				$success = $b2b->remove_member( $parent_id, $member_id );

				$clean = remove_query_arg( array( 'ap_action', 'member_id', 'parent_id', 'ap_nonce' ) );
				if ( $success ) {
					$clean = add_query_arg( 'ap_msg', rawurlencode( 'Member user account successfully deleted and unlinked from corporate group.' ), $clean );
				} else {
					$clean = add_query_arg( 'ap_error', rawurlencode( 'Failed to unlink corporate member. Check permissions.' ), $clean );
				}
				wp_safe_redirect( $clean );
				exit;
			}

			// B. REVOKE/CANCEL CORPORATE PENDING INVITE
			if ( $_GET['ap_action'] === 'revoke_corporate_invite' && isset( $_GET['invite_email'] ) && isset( $_GET['parent_id'] ) ) {
				check_admin_referer( 'ap_admin_b2b_dir_revoke_nonce', 'ap_nonce' );

				$invite_email = sanitize_email( $_GET['invite_email'] );
				$parent_id    = (int) $_GET['parent_id'];

				$b2b->remove_invite_record( $parent_id, $invite_email );

				$clean = remove_query_arg( array( 'ap_action', 'invite_email', 'parent_id', 'ap_nonce' ) );
				$clean = add_query_arg( 'ap_msg', rawurlencode( 'Corporate email invitation revoked successfully.' ), $clean );
				wp_safe_redirect( $clean );
				exit;
			}
		}

		// Fetch all corporate parents (B2B Admin accounts)
		$parents = get_users( array(
			'meta_key'   => '_presspaywall_b2b_role',
			'meta_value' => 'admin',
			'orderby'    => 'ID',
			'order'      => 'DESC',
		) );

		?>
		<div class="wrap presspaywall-admin-wrap">
			<?php $this->render_admin_tabs_header( 'b2b-directory' ); ?>

			<?php if ( ! empty( $error ) ) : ?>
				<div class="notice notice-error is-dismissible" style="margin: 0 0 20px 0;"><p><strong>Error:</strong> <?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $msg ) ) : ?>
				<div class="notice notice-success is-dismissible" style="margin: 0 0 20px 0;"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>

			<div class="presspaywall-main-grid" style="grid-template-columns: 2fr 1fr;">
				
				<!-- Left Column: Active Corporate Accounts Directory -->
				<div class="dashboard-panel">
					<div class="panel-header">
						<h4>Active Corporate Parent Groups (<?php echo count( $parents ); ?>)</h4>
					</div>

					<div style="padding: 20px;">
						<?php if ( empty( $parents ) ) : ?>
							<p style="color: #64748b; font-style: italic;">No active B2B corporate parent accounts found. Create a user with "B2B Admin" type in the User Manager first.</p>
						<?php else : ?>
							<table class="wp-list-table widefat fixed striped">
								<thead>
									<tr>
										<th style="width: 30%;">Corporate Parent (Admin)</th>
										<th style="width: 20%;">Seats Allocation</th>
										<th style="width: 25%;">Domains Whitelisted</th>
										<th style="width: 25%;">Actions / Members View</th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $parents as $parent ) :
										$parent_id = $parent->ID;
										$seats_limit = (int) get_user_meta( $parent_id, '_presspaywall_b2b_seats', true );
										$domains = get_user_meta( $parent_id, '_presspaywall_b2b_domains', true );
										if ( ! is_array( $domains ) ) {
											$domains = array();
										}
										$members = $b2b->get_team_members( $parent_id );
										$invites = get_user_meta( $parent_id, '_presspaywall_b2b_invites', true );
										if ( ! is_array( $invites ) ) {
											$invites = array();
										}
										$used_seats = count( $members ) + count( $invites );
										$seats_display = $seats_limit > 0 ? sprintf( '%d / %d seats used', $used_seats, $seats_limit ) : sprintf( '%d seats (Unlimited)', $used_seats );
										?>
										<tr style="vertical-align: top;">
											<td>
												<strong><?php echo esc_html( $parent->display_name ); ?></strong><br>
												<span style="font-size: 12px; color: #64748b;"><?php echo esc_html( $parent->user_email ); ?></span>
											</td>
											<td>
												<span class="badge <?php echo ( $seats_limit > 0 && $used_seats >= $seats_limit ) ? 'badge-power' : 'badge-casual'; ?>">
													<?php echo esc_html( $seats_display ); ?>
												</span>
											</td>
											<td>
												<?php if ( empty( $domains ) ) : ?>
													<span style="color: #94a3b8; font-style: italic;">None</span>
												<?php else : ?>
													<code><?php echo esc_html( implode( ', ', $domains ) ); ?></code>
												<?php endif; ?>
											</td>
											<td>
												<details style="cursor: pointer; font-size: 13px; color: #2563eb; outline: none;">
													<summary style="font-weight: 600; outline: none; margin-bottom: 5px;">View Details (<?php echo $used_seats; ?> total)</summary>
													<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px; cursor: default; margin-top: 5px; color: #334155;">
														
														<!-- Active Members -->
														<h5 style="margin: 0 0 5px 0; font-size: 12px; color: #0f172a;">Active Corporate Members (<?php echo count($members); ?>)</h5>
														<?php if ( empty( $members ) ) : ?>
															<p style="font-size: 11px; color: #94a3b8; margin: 0 0 10px 0;">No active members linked yet.</p>
														<?php else : ?>
															<ul style="margin: 0 0 10px 0; padding-left: 15px; list-style: disc; font-size: 12px;">
																<?php foreach ( $members as $member ) : ?>
																	<li style="margin-bottom: 4px;">
																		<?php echo esc_html( $member->display_name ); ?> (<code><?php echo esc_html( $member->user_email ); ?></code>)
																		- <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'ap_action' => 'unlink_corporate_member', 'member_id' => $member->ID, 'parent_id' => $parent_id ) ), 'ap_admin_b2b_dir_unlink_nonce', 'ap_nonce' ) ); ?>" style="color: #dc2626; text-decoration: none;" onclick="return confirm('Delete this user account entirely and unlink from corporate plan?')">Delete & Unlink</a>
																	</li>
																<?php endforeach; ?>
															</ul>
														<?php endif; ?>

														<!-- Pending Invites -->
														<h5 style="margin: 5px 0 5px 0; font-size: 12px; color: #0f172a;">Pending Email Invites (<?php echo count($invites); ?>)</h5>
														<?php if ( empty( $invites ) ) : ?>
															<p style="font-size: 11px; color: #94a3b8; margin: 0;">No pending invitations.</p>
														<?php else : ?>
															<ul style="margin: 0; padding-left: 15px; list-style: disc; font-size: 12px;">
																<?php foreach ( $invites as $pending_email ) : ?>
																	<li style="margin-bottom: 4px;">
																		<code><?php echo esc_html( $pending_email ); ?></code>
																		- <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'ap_action' => 'revoke_corporate_invite', 'invite_email' => $pending_email, 'parent_id' => $parent_id ) ), 'ap_admin_b2b_dir_revoke_nonce', 'ap_nonce' ) ); ?>" style="color: #dc2626; text-decoration: none;">Revoke Invite</a>
																	</li>
																<?php endforeach; ?>
															</ul>
														<?php endif; ?>

													</div>
												</details>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						<?php endif; ?>
					</div>
				</div>

				<!-- Right Column: B2B Administrative Actions -->
				<div style="display: flex; flex-direction: column; gap: 25px;">
					
					<!-- Link Member Form -->
					<div class="dashboard-panel">
					<div class="panel-header">
						<h4>Link Member Manually</h4>
					</div>
					<div style="padding: 20px;">
						<p style="font-size: 13px; color: #64748b; margin-top: 0; line-height: 1.5;">Bind any existing user or register a new user under a B2B Corporate Parent account.</p>
						
						<form action="" method="post" style="display: flex; flex-direction: column; gap: 15px;">
							<?php wp_nonce_field( 'ap_admin_b2b_dir_nonce', 'ap_nonce' ); ?>
							<input type="hidden" name="ap_admin_b2b_dir_action" value="add_corporate_member">

							<div style="display: flex; flex-direction: column;">
								<label for="corporate_parent_id" style="font-weight: 500; font-size: 13px;">Corporate Parent Group</label>
								<select name="corporate_parent_id" id="corporate_parent_id" required style="width: 100%; margin-top: 4px;">
									<option value="">-- Select Corporate Parent --</option>
									<?php foreach ( $parents as $parent ) : ?>
										<option value="<?php echo $parent->ID; ?>">
											<?php echo esc_html( $parent->display_name ); ?> (<?php echo esc_html( $parent->user_email ); ?>)
										</option>
									<?php endforeach; ?>
								</select>
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="member_email" style="font-weight: 500; font-size: 13px;">Member Email Address</label>
								<input type="email" name="member_email" id="member_email" required placeholder="member@company.com" style="width: 100%; margin-top: 4px;">
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="member_name" style="font-weight: 500; font-size: 13px;">Display Name (Optional)</label>
								<input type="text" name="member_name" id="member_name" placeholder="John Doe" style="width: 100%; margin-top: 4px;">
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="member_pass" style="font-weight: 500; font-size: 13px;">Account Password (Optional)</label>
								<input type="password" name="member_pass" id="member_pass" placeholder="Leave blank to auto-generate" style="width: 100%; margin-top: 4px;">
							</div>

							<button type="submit" class="button button-primary" style="align-self: flex-start; margin-top: 5px;">Link Member to Corporate Account</button>
						</form>
					</div>
				</div>

				<!-- Register Corporate Company Group -->
				<div class="dashboard-panel">
					<div class="panel-header">
						<h4>Register Corporate Company Group</h4>
					</div>
					<div style="padding: 20px;">
						<p style="font-size: 13px; color: #64748b; margin-top: 0; line-height: 1.5;">Create a new B2B Corporate Parent account (Admin) and define seat limit allocations and whitelisted email domains.</p>
						
						<form action="" method="post" style="display: flex; flex-direction: column; gap: 15px;">
							<?php wp_nonce_field( 'ap_admin_b2b_dir_company_nonce', 'ap_nonce' ); ?>
							<input type="hidden" name="ap_admin_b2b_dir_action" value="add_corporate_company">

							<div style="display: flex; flex-direction: column;">
								<label for="company_name" style="font-weight: 500; font-size: 13px;">Company Name</label>
								<input type="text" name="company_name" id="company_name" required placeholder="e.g. Acme Corporation" style="width: 100%; margin-top: 4px;">
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="admin_username" style="font-weight: 500; font-size: 13px;">Admin Username</label>
								<input type="text" name="admin_username" id="admin_username" required placeholder="e.g. acme_admin" style="width: 100%; margin-top: 4px;">
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="admin_email" style="font-weight: 500; font-size: 13px;">Admin Email Address</label>
								<input type="email" name="admin_email" id="admin_email" required placeholder="admin@acme.com" style="width: 100%; margin-top: 4px;">
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="admin_pass" style="font-weight: 500; font-size: 13px;">Admin Password (Optional)</label>
								<input type="password" name="admin_pass" id="admin_pass" placeholder="Leave blank to auto-generate" style="width: 100%; margin-top: 4px;">
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="company_seats" style="font-weight: 500; font-size: 13px;">Number of Seats (User Allocations)</label>
								<input type="number" name="company_seats" id="company_seats" min="1" step="1" value="10" required style="width: 100%; margin-top: 4px;">
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="company_domains" style="font-weight: 500; font-size: 13px;">Whitelisted Email Domains (Optional)</label>
								<input type="text" name="company_domains" id="company_domains" placeholder="acme.com, acme.co" style="width: 100%; margin-top: 4px;">
								<span style="font-size: 11px; color: #64748b; margin-top: 2px;">Comma-separated list. Users registering with these domains will instantly join the B2B group access.</span>
							</div>

							<div style="display: flex; flex-direction: column;">
								<label for="company_duration" style="font-weight: 500; font-size: 13px;">Subscription Duration (Days)</label>
								<input type="number" name="company_duration" id="company_duration" min="1" step="1" value="365" required style="width: 100%; margin-top: 4px;">
							</div>

							<button type="submit" class="button button-primary" style="align-self: flex-start; margin-top: 5px;">Register Company Group</button>
						</form>
					</div>
				</div>

			</div> <!-- End Right Column Wrapper -->
		</div> <!-- End Main Grid Wrapper -->
	</div> <!-- End Wrap Container -->
		<?php
	}

	/**
	 * Generate and stream CSV export of directory users by segment.
	 */
	public function generate_users_csv_export( $segment = 'all', $format = 'standard', $start_timestamp = 0, $end_timestamp = 0 ) {
		$all_users   = get_users();
		$export_rows = array();
		$now         = time();

		$headers = array();
		if ( $format === 'lifecycle' ) {
			$headers = array( 'ID', 'Username', 'Email', 'Subscription Status', 'Start Date', 'End Date' );
		} elseif ( $format === 'migration' ) {
			$headers = array( 'ID', 'Username', 'Email', 'Password Hash', 'Display Name', 'First Name', 'Last Name', 'Phone', 'Company/Org', 'Membership Role', 'Expiration Date', 'B2B Parent ID' );
		} else {
			$headers = array( 'ID', 'Username', 'Email', 'Display Name', 'First Name', 'Last Name', 'Phone', 'Company/Org', 'Membership Role', 'Expiration Date', 'B2B Parent ID' );
		}

		foreach ( $all_users as $user ) {
			$user_id = $user->ID;

			// Date range filter
			$registered_ts = strtotime( $user->user_registered );
			if ( $start_timestamp > 0 && $registered_ts < $start_timestamp ) {
				continue;
			}
			if ( $end_timestamp > 0 && $registered_ts > $end_timestamp ) {
				continue;
			}

			$expire_date = get_user_meta( $user_id, '_presspaywall_expire_date', true );
			$b2b_role    = get_user_meta( $user_id, '_presspaywall_b2b_role', true );
			$b2b_parent  = get_user_meta( $user_id, '_presspaywall_b2b_parent', true );

			// Determine segment
			$is_corporate  = ( $b2b_role === 'admin' || ! empty( $b2b_parent ) );
			$parent_expire = 0;
			if ( ! empty( $b2b_parent ) ) {
				$parent_expire = get_user_meta( $b2b_parent, '_presspaywall_expire_date', true );
			}
			$effective_expire = $is_corporate ? ( $b2b_role === 'admin' ? $expire_date : $parent_expire ) : $expire_date;

			$cat = '';
			$three_days_later = $now + ( 3 * DAY_IN_SECONDS );

			if ( $is_corporate ) {
				if ( ! empty( $effective_expire ) && $effective_expire <= $now ) {
					$cat = 'expired_b2b';
				} else {
					$cat = 'b2b';
				}
			} else {
				if ( empty( $effective_expire ) ) {
					$views_count = (int) get_user_meta( $user_id, '_presspaywall_views_count', true );
					$views_array = get_user_meta( $user_id, '_presspaywall_views', true );
					if ( $views_count > 0 || ( is_array( $views_array ) && ! empty( $views_array ) ) ) {
						$cat = 'metered';
					} else {
						$cat = 'registered';
					}
				} else {
					if ( $effective_expire > $three_days_later ) {
						$cat = 'active_b2c';
					} elseif ( $effective_expire > $now ) {
						$cat = 'about_expire';
					} else {
						$cat = 'expired';
					}
				}
			}

			// Filter by requested segment
			$match = false;
			if ( $segment === 'all' ) {
				$match = true;
			} elseif ( $segment === 'active' ) {
				$match = ( $cat === 'active_b2c' || $cat === 'b2b' || $cat === 'about_expire' );
			} elseif ( $segment === 'about_expire' ) {
				$match = ( $cat === 'about_expire' );
			} elseif ( $segment === 'expired' ) {
				$match = ( $cat === 'expired' || $cat === 'expired_b2b' );
			} elseif ( $segment === 'expired_b2c' ) {
				$match = ( $cat === 'expired' );
			} else {
				$match = ( $segment === $cat );
			}

			if ( ! $match ) {
				continue;
			}

			// Map role string
			$role_str = 'B2C Free Reader';
			if ( $cat === 'registered' ) {
				$role_str = 'Registered User';
			} elseif ( $cat === 'metered' ) {
				$role_str = 'Metered User';
			} elseif ( $cat === 'active_b2c' ) {
				$role_str = 'Active B2C User';
			} elseif ( $cat === 'about_expire' ) {
				$role_str = 'About to Expire B2C';
			} elseif ( $cat === 'expired' ) {
				$role_str = 'Expired B2C';
			} elseif ( $cat === 'b2b' ) {
				$role_str = 'B2B Admin/Member';
			} elseif ( $cat === 'expired_b2b' ) {
				$role_str = 'Expired B2B';
			}

			// Map expiration date string
			$expire_str = ! empty( $expire_date ) ? date( 'Y-m-d H:i:s', $expire_date ) : 'N/A';

			// Fetch other details
			$first_name = get_user_meta( $user_id, 'first_name', true );
			$last_name  = get_user_meta( $user_id, 'last_name', true );
			$company    = get_user_meta( $user_id, '_presspaywall_b2b_company', true );
			if ( empty( $company ) && ! empty( $b2b_parent ) ) {
				$company = get_user_meta( $b2b_parent, '_presspaywall_b2b_company', true );
			}
			$phone = get_user_meta( $user_id, '_presspaywall_phone', true );

			// Resolve start date
			$start_ts = get_user_meta( $user_id, '_presspaywall_subscription_start_date', true );
			if ( empty( $start_ts ) ) {
				$start_str = $user->user_registered;
			} else {
				$start_str = date( 'Y-m-d H:i:s', (int) $start_ts );
			}

			// Map status for lifecycle
			$lifecycle_status = 'Free Reader';
			if ( $cat === 'active_b2c' ) {
				$lifecycle_status = 'Active B2C';
			} elseif ( $cat === 'expired' ) {
				$lifecycle_status = 'Expired B2C';
			} elseif ( $cat === 'about_expire' ) {
				$lifecycle_status = 'About to Expire B2C';
			} elseif ( $cat === 'b2b' ) {
				$lifecycle_status = 'Active B2B';
			} elseif ( $cat === 'expired_b2b' ) {
				$lifecycle_status = 'Expired B2B';
			} elseif ( $cat === 'metered' ) {
				$lifecycle_status = 'Metered Free';
			} elseif ( $cat === 'registered' ) {
				$lifecycle_status = 'Registered Free';
			}

			if ( $format === 'lifecycle' ) {
				$export_rows[] = array(
					'ID'                  => $user_id,
					'Username'            => $user->user_login,
					'Email'               => $user->user_email,
					'Subscription Status' => $lifecycle_status,
					'Start Date'          => $start_str,
					'End Date'            => $expire_str,
				);
			} elseif ( $format === 'migration' ) {
				$export_rows[] = array(
					'ID'              => $user_id,
					'Username'        => $user->user_login,
					'Email'           => $user->user_email,
					'Password Hash'   => $user->user_pass,
					'Display Name'    => $user->display_name,
					'First Name'      => $first_name,
					'Last Name'       => $last_name,
					'Phone'           => $phone,
					'Company/Org'     => $company,
					'Membership Role' => $role_str,
					'Expiration Date' => $expire_str,
					'B2B Parent ID'   => $b2b_parent ? $b2b_parent : '',
				);
			} else {
				$export_rows[] = array(
					'ID'              => $user_id,
					'Username'        => $user->user_login,
					'Email'           => $user->user_email,
					'Display Name'    => $user->display_name,
					'First Name'      => $first_name,
					'Last Name'       => $last_name,
					'Phone'           => $phone,
					'Company/Org'     => $company,
					'Membership Role' => $role_str,
					'Expiration Date' => $expire_str,
					'B2B Parent ID'   => $b2b_parent ? $b2b_parent : '',
				);
			}
		}

		if ( ob_get_length() ) {
			ob_end_clean();
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=presspaywall_users_export_' . $segment . '_' . $format . '_' . date( 'Ymd_His' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, $headers );
		foreach ( $export_rows as $row ) {
			fputcsv( $out, $row );
		}
		fclose( $out );
		exit;
	}

	/**
	 * Register the B2B dashboard widget.
	 */
	public function register_b2b_dashboard_widget() {
		if ( ! function_exists( 'wp_add_dashboard_widget' ) ) {
			if ( ! function_exists( 'add_meta_box' ) ) {
				require_once ABSPATH . 'wp-admin/includes/template.php';
			}
			if ( ! function_exists( 'get_current_screen' ) ) {
				require_once ABSPATH . 'wp-admin/includes/screen.php';
			}
			require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		}
		wp_add_dashboard_widget(
			'presspaywall_b2b_dashboard_widget',
			'PressPaywall - B2B Corporate Overview',
			array( $this, 'render_b2b_dashboard_widget' )
		);
	}

	/**
	 * RENDER: B2B dashboard widget content.
	 */
	public function render_b2b_dashboard_widget() {
		$parents = get_users( array(
			'meta_key'   => '_presspaywall_b2b_role',
			'meta_value' => 'admin',
		) );
		$parent_count = count( $parents );

		$members = get_users( array(
			'meta_key'   => '_presspaywall_b2b_role',
			'meta_value' => 'member',
		) );
		$member_count = count( $members );

		$all_domains = array();
		foreach ( $parents as $p ) {
			$domains = get_user_meta( $p->ID, '_presspaywall_b2b_domains', true );
			if ( is_array( $domains ) ) {
				$all_domains = array_merge( $all_domains, $domains );
			}
		}
		$unique_domains = array_unique( array_filter( $all_domains ) );
		$domain_count = count( $unique_domains );
		?>
		<div class="presspaywall-widget-container" style="font-family: inherit;">
			<p style="color: #64748b; margin-top: 0; font-size: 13px;">Quick statistics for corporate B2B subscriptions managed under PressPaywall.</p>
			<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 15px;">
				<div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px; border-radius: 8px;">
					<span style="font-size: 10px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;">Corporate Groups</span>
					<h3 style="margin: 5px 0 0 0; font-size: 22px; font-weight: 700; color: #0f172a;"><?php echo $parent_count; ?></h3>
				</div>
				<div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px; border-radius: 8px;">
					<span style="font-size: 10px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;">Active Members</span>
					<h3 style="margin: 5px 0 0 0; font-size: 22px; font-weight: 700; color: #0f172a;"><?php echo $member_count; ?></h3>
				</div>
				<div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px; border-radius: 8px; grid-column: span 2;">
					<span style="font-size: 10px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;">Whitelisted Domains (<?php echo $domain_count; ?>)</span>
					<div style="margin-top: 5px; font-size: 13px; font-weight: 600; color: #0f172a;">
						<?php if ( empty( $unique_domains ) ) : ?>
							<span style="color: #94a3b8; font-style: italic; font-weight: normal;">None</span>
						<?php else : ?>
							<code><?php echo esc_html( implode( ', ', array_slice( $unique_domains, 0, 4 ) ) . ( count( $unique_domains ) > 4 ? '...' : '' ) ); ?></code>
						<?php endif; ?>
					</div>
				</div>
			</div>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=presspaywall-b2b-directory' ) ); ?>" class="button button-primary" style="display: inline-block; background: linear-gradient(135deg, #2563eb, #1d4ed8) !important; border: none !important; border-radius: 6px !important; box-shadow: 0 4px 10px rgba(37, 99, 235, 0.15) !important; color: #ffffff !important; padding: 6px 14px !important; height: auto !important; font-size: 12px !important; text-decoration: none !important; line-height: 1.5 !important;">Manage B2B Corporate Directory &rarr;</a>
		</div>
		<?php
	}
}

