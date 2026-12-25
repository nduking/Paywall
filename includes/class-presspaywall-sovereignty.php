<?php
/**
 * Sovereignty Call Extensions for PressPaywall
 *
 * Handles:
 * - Protected per-post / per-edition PDF uploads & authenticated downloads
 * - Founding 150 cap (150 members), unique membership numbers, 3-year rate lock
 * - Founding 150 CSV backfill migration tool
 * - Downloadable / printable Founding Member certificates & public verification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_Sovereignty {

	const FOUNDING_CAP = 150;

	public function init() {
		// Meta box for edition PDF & metadata
		add_action( 'add_meta_boxes', array( $this, 'register_edition_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_edition_meta_box' ) );
		add_action( 'post_edit_form_tag', array( $this, 'add_multipart_enctype' ) );

		// Protected PDF download & Certificate endpoints
		add_action( 'init', array( $this, 'handle_protected_pdf_download' ) );
		add_action( 'init', array( $this, 'handle_certificate_render' ) );

		// Inject PDF download box on gated posts/products & Founding badge on /profile/
		add_filter( 'the_content', array( $this, 'append_edition_pdf_box' ), 110 );
		add_filter( 'the_content', array( $this, 'prepend_founding_member_profile_card' ), 15 );

		// Admin submenu for Founding 150 & Backfill Importer
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 25 );

		// Public shortcodes
		add_shortcode( 'sovereignty_founding_members', array( $this, 'shortcode_founding_members' ) );
		add_shortcode( 'sovereignty_verify_certificate', array( $this, 'shortcode_verify_certificate' ) );
		add_shortcode( 'sovereignty_member_card', array( $this, 'shortcode_member_card' ) );
	}

	/**
	 * Ensure multipart/form-data on post edit forms for direct PDF uploads.
	 */
	public function add_multipart_enctype() {
		echo ' enctype="multipart/form-data"';
	}

	/**
	 * Register Edition PDF & Metadata meta box on posts and products.
	 */
	public function register_edition_meta_box() {
		add_meta_box(
			'presspaywall_edition_pdf',
			__( 'Sovereignty Call — Edition PDF & Release Info', 'presspaywall' ),
			array( $this, 'render_edition_meta_box' ),
			array( 'post', 'product' ),
			'side',
			'high'
		);
	}

	/**
	 * Render Edition PDF meta box.
	 */
	public function render_edition_meta_box( $post ) {
		wp_nonce_field( 'presspaywall_edition_pdf_save', 'presspaywall_edition_pdf_nonce' );
		$pdf_filename   = get_post_meta( $post->ID, '_presspaywall_pdf_file', true );
		$edition_number = get_post_meta( $post->ID, '_presspaywall_edition_number', true );
		$release_date   = get_post_meta( $post->ID, '_presspaywall_release_date', true );
		?>
		<p>
			<label for="presspaywall_edition_number"><strong><?php esc_html_e( 'Edition Number', 'presspaywall' ); ?></strong></label><br>
			<input type="text" id="presspaywall_edition_number" name="presspaywall_edition_number" value="<?php echo esc_attr( $edition_number ); ?>" placeholder="e.g. Vol. 1, No. 1" style="width:100%;">
		</p>
		<p>
			<label for="presspaywall_release_date"><strong><?php esc_html_e( 'Scheduled Release Date', 'presspaywall' ); ?></strong></label><br>
			<input type="date" id="presspaywall_release_date" name="presspaywall_release_date" value="<?php echo esc_attr( $release_date ); ?>" style="width:100%;">
		</p>
		<p>
			<label for="presspaywall_pdf_upload"><strong><?php esc_html_e( 'Subscriber-Only Edition PDF', 'presspaywall' ); ?></strong></label><br>
			<?php if ( $pdf_filename ) : ?>
				<span style="display:block; margin-bottom:6px; color:#005b96; font-size:12px;">
					Current: <code><?php echo esc_html( basename( $pdf_filename ) ); ?></code>
				</span>
				<label style="font-size:12px;"><input type="checkbox" name="presspaywall_remove_pdf" value="1"> <?php esc_html_e( 'Remove current PDF', 'presspaywall' ); ?></label><br><br>
			<?php endif; ?>
			<input type="file" id="presspaywall_pdf_upload" name="presspaywall_pdf_upload" accept="application/pdf,.pdf" style="width:100%;">
			<span class="description" style="font-size:11px;"><?php esc_html_e( 'Stored in a protected directory; only active subscribers can download.', 'presspaywall' ); ?></span>
		</p>
		<?php
	}

	/**
	 * Get or create the protected PDF storage directory with .htaccess protection.
	 */
	public function get_protected_pdf_dir() {
		$upload_dir = wp_upload_dir();
		$pdf_dir    = trailingslashit( $upload_dir['basedir'] ) . 'presspaywall-pdfs';
		if ( ! file_exists( $pdf_dir ) ) {
			wp_mkdir_p( $pdf_dir );
		}
		$htaccess = trailingslashit( $pdf_dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" );
		}
		$index = trailingslashit( $pdf_dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php // Silence is golden.\n" );
		}
		return $pdf_dir;
	}

	/**
	 * Save Edition PDF & metadata.
	 */
	public function save_edition_meta_box( $post_id ) {
		if ( ! isset( $_POST['presspaywall_edition_pdf_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['presspaywall_edition_pdf_nonce'] ) ), 'presspaywall_edition_pdf_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['presspaywall_edition_number'] ) ) {
			update_post_meta( $post_id, '_presspaywall_edition_number', sanitize_text_field( wp_unslash( $_POST['presspaywall_edition_number'] ) ) );
		}
		if ( isset( $_POST['presspaywall_release_date'] ) ) {
			update_post_meta( $post_id, '_presspaywall_release_date', sanitize_text_field( wp_unslash( $_POST['presspaywall_release_date'] ) ) );
		}

		if ( ! empty( $_POST['presspaywall_remove_pdf'] ) ) {
			$existing = get_post_meta( $post_id, '_presspaywall_pdf_file', true );
			if ( $existing && file_exists( $existing ) ) {
				@unlink( $existing );
			}
			delete_post_meta( $post_id, '_presspaywall_pdf_file' );
		}

		if ( ! empty( $_FILES['presspaywall_pdf_upload']['tmp_name'] ) && is_uploaded_file( $_FILES['presspaywall_pdf_upload']['tmp_name'] ) ) {
			$file_name = sanitize_file_name( wp_unslash( $_FILES['presspaywall_pdf_upload']['name'] ) );
			$ext       = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
			$tmp_handle = fopen( $_FILES['presspaywall_pdf_upload']['tmp_name'], 'rb' );
			$magic      = $tmp_handle ? fread( $tmp_handle, 5 ) : '';
			if ( $tmp_handle ) {
				fclose( $tmp_handle );
			}
			if ( 'pdf' === $ext && '%PDF-' === $magic ) { // Real PDFs only, not a renamed file.
				$dir         = $this->get_protected_pdf_dir();
				$target_name = 'edition-' . intval( $post_id ) . '-' . wp_generate_password( 8, false, false ) . '.pdf';
				$target_path = trailingslashit( $dir ) . $target_name;
				if ( move_uploaded_file( $_FILES['presspaywall_pdf_upload']['tmp_name'], $target_path ) ) {
					$old = get_post_meta( $post_id, '_presspaywall_pdf_file', true );
					if ( $old && $old !== $target_path && file_exists( $old ) ) {
						@unlink( $old );
					}
					update_post_meta( $post_id, '_presspaywall_pdf_file', $target_path );
				}
			}
		}
	}

	/**
	 * Check whether the current user can download edition PDFs.
	 */
	public function current_user_can_download_pdf() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( class_exists( 'PressPaywall' ) ) {
			return PressPaywall::get_instance()->paywall->is_active_subscriber();
		}
		return false;
	}

	/**
	 * Handle authenticated PDF download requests.
	 */
	public function handle_protected_pdf_download() {
		if ( empty( $_GET['presspaywall_download_pdf'] ) ) {
			return;
		}

		$post_id = absint( $_GET['presspaywall_download_pdf'] );
		$nonce   = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'presspaywall_download_pdf_' . $post_id ) ) {
			wp_die( esc_html__( 'Invalid or expired download link.', 'presspaywall' ), 403 );
		}

		if ( ! $this->current_user_can_download_pdf() ) {
			$pricing_url = home_url( '/pricing/' );
			wp_die(
				wp_kses_post(
					sprintf(
						__( 'An active Sovereignty Call subscription is required to download this PDF. <a href="%s">Subscribe or renew here</a>.', 'presspaywall' ),
						esc_url( $pricing_url )
					)
				),
				403
			);
		}

		$pdf_path = get_post_meta( $post_id, '_presspaywall_pdf_file', true );
		if ( ! $pdf_path || ! file_exists( $pdf_path ) ) {
			wp_die( esc_html__( 'Edition PDF not found.', 'presspaywall' ), 404 );
		}

		$slug          = sanitize_title( get_the_title( $post_id ) );
		$download_name = ( $slug ? $slug : 'sovereignty-call-edition-' . $post_id ) . '.pdf';

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $download_name . '"' );
		header( 'Content-Length: ' . filesize( $pdf_path ) );
		readfile( $pdf_path );
		exit;
	}

	/**
	 * Append protected PDF download box on single posts & products.
	 */
	public function append_edition_pdf_box( $content ) {
		if ( ! is_singular( array( 'post', 'product' ) ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$post_id  = get_the_ID();
		$pdf_path = get_post_meta( $post_id, '_presspaywall_pdf_file', true );
		if ( ! $pdf_path || ! file_exists( $pdf_path ) ) {
			return $content;
		}

		$edition_number = get_post_meta( $post_id, '_presspaywall_edition_number', true );
		$meta_label     = $edition_number ? ' (' . esc_html( $edition_number ) . ')' : '';

		if ( $this->current_user_can_download_pdf() ) {
			$download_url = wp_nonce_url(
				add_query_arg( 'presspaywall_download_pdf', $post_id, home_url( '/' ) ),
				'presspaywall_download_pdf_' . $post_id
			);
			$box = '<div class="sc-pdf-box sc-pdf-unlocked" style="margin:2rem 0;padding:1.25rem 1.5rem;border:1px solid #005b96;border-left:5px solid #005b96;background:#f4f8fb;border-radius:6px;">
				<h4 style="margin:0 0 0.4rem;color:#005b96;">Edition PDF Download' . $meta_label . '</h4>
				<p style="margin:0 0 0.9rem;color:#272727;">As an active subscriber, you can download the full formatted PDF edition for offline reading.</p>
				<a href="' . esc_url( $download_url ) . '" class="btn-primary" style="margin-top:0;background:#005b96;">Download Edition PDF</a>
			</div>';
		} else {
			$box = '<div class="sc-pdf-box sc-pdf-locked" style="margin:2rem 0;padding:1.25rem 1.5rem;border:1px solid #dedede;border-left:5px solid #e53935;background:#fff8f8;border-radius:6px;">
				<h4 style="margin:0 0 0.4rem;color:#1c1c1c;">Subscriber-Only PDF Edition' . $meta_label . '</h4>
				<p style="margin:0 0 0.9rem;color:#555;">PDF downloads are reserved for active Sovereignty Call subscribers.</p>
				<a href="' . esc_url( home_url( '/pricing/' ) ) . '" class="btn-primary" style="margin-top:0;">View Subscription Plans</a>
			</div>';
		}

		return $content . $box;
	}

	/**
	 * Count current Founding 150 members.
	 */
	public function get_founding_members( $only_public = false ) {
		$args = array(
			'meta_key'   => '_presspaywall_founding_member',
			'meta_value' => '1',
			'orderby'    => 'meta_value',
			'meta_type'  => 'CHAR',
			'order'      => 'ASC',
			'number'     => 200,
		);
		$users = get_users( $args );
		if ( ! $only_public ) {
			return $users;
		}
		return array_values( array_filter( $users, function ( $u ) {
			return '1' === get_user_meta( $u->ID, '_presspaywall_founding_consent', true );
		} ) );
	}

	/**
	 * Get next available Founding 150 membership number (SC-F100-001 .. SC-F100-150; the SC-F100 prefix is kept from the original 100-member cohort so issued certificates stay valid).
	 */
	public function allocate_next_founding_number() {
		$members = $this->get_founding_members( false );
		if ( count( $members ) >= self::FOUNDING_CAP ) {
			return false;
		}
		$used = array();
		foreach ( $members as $m ) {
			$num = get_user_meta( $m->ID, '_presspaywall_founding_number', true );
			if ( $num ) {
				$used[ $num ] = true;
			}
		}
		for ( $i = 1; $i <= self::FOUNDING_CAP; $i++ ) {
			$candidate = sprintf( 'SC-F100-%03d', $i );
			if ( ! isset( $used[ $candidate ] ) ) {
				return $candidate;
			}
		}
		return false;
	}

	/**
	 * Register Founding 150 admin page under PressPaywall.
	 */
	public function register_admin_menu() {
		add_submenu_page(
			'presspaywall',
			__( 'Founding 150', 'presspaywall' ),
			__( 'Founding 150', 'presspaywall' ),
			'manage_options',
			'presspaywall-founding100',
			array( $this, 'render_founding100_admin_page' )
		);
	}

	/**
	 * Render Founding 150 Admin Page + CSV Backfill Importer.
	 */
	public function render_founding100_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Sample CSV download
		if ( isset( $_GET['download_f100_sample'] ) && '1' === $_GET['download_f100_sample'] ) {
			check_admin_referer( 'presspaywall_f100_sample' );
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename=sovereignty-call-founding100-backfill-sample.csv' );
			$out = fopen( 'php://output', 'w' );
			fputcsv( $out, array( 'email', 'first_name', 'last_name', 'country', 'currency', 'admission_date', 'expire_date', 'founding_number', 'public_consent' ) );
			fputcsv( $out, array( 'ada.obi@example.ng', 'Ada', 'Obi', 'Nigeria', 'NGN', '2026-11-18', '2027-11-18', 'SC-F100-001', '1' ) );
			fputcsv( $out, array( 'kwame.mensah@example.com', 'Kwame', 'Mensah', 'United Kingdom', 'USD', '2026-11-20', '2027-11-20', 'SC-F100-002', '1' ) );
			fclose( $out );
			exit;
		}

		$notice = '';
		$error  = '';

		// Handle CSV Backfill Import
		if ( isset( $_POST['presspaywall_f100_import'] ) ) {
			check_admin_referer( 'presspaywall_f100_import_nonce', 'presspaywall_f100_nonce' );
			if ( empty( $_FILES['f100_csv']['tmp_name'] ) ) {
				$error = __( 'Please select a CSV file to upload.', 'presspaywall' );
			} else {
				$handle  = fopen( $_FILES['f100_csv']['tmp_name'], 'r' );
				$header  = fgetcsv( $handle );
				$added   = 0;
				$updated = 0;
				$skipped = 0;

				while ( ( $row = fgetcsv( $handle ) ) !== false ) {
					if ( count( $row ) < 2 ) {
						continue;
					}
					$data = array();
					foreach ( $header as $idx => $col ) {
						$data[ trim( strtolower( $col ) ) ] = isset( $row[ $idx ] ) ? trim( $row[ $idx ] ) : '';
					}

					$email = sanitize_email( isset( $data['email'] ) ? $data['email'] : '' );
					if ( ! is_email( $email ) ) {
						$skipped++;
						continue;
					}

					$existing_user = get_user_by( 'email', $email );
					$is_already_f100 = $existing_user && '1' === get_user_meta( $existing_user->ID, '_presspaywall_founding_member', true );

					if ( ! $is_already_f100 && count( $this->get_founding_members( false ) ) >= self::FOUNDING_CAP ) {
						$skipped++;
						continue;
					}

					if ( $existing_user ) {
						$user_id = $existing_user->ID;
						$updated++;
					} else {
						$username = sanitize_user( current( explode( '@', $email ) ), true );
						if ( username_exists( $username ) ) {
							$username .= '_' . wp_rand( 100, 999 );
						}
						$user_id = wp_insert_user( array(
							'user_login' => $username,
							'user_email' => $email,
							'user_pass'  => wp_generate_password( 16, true ),
							'first_name' => sanitize_text_field( $data['first_name'] ?? '' ),
							'last_name'  => sanitize_text_field( $data['last_name'] ?? '' ),
							'role'       => 'subscriber',
						) );
						if ( is_wp_error( $user_id ) ) {
							$skipped++;
							continue;
						}
						$added++;
					}

					$admitted_at = ! empty( $data['admission_date'] ) ? sanitize_text_field( $data['admission_date'] ) : current_time( 'Y-m-d' );
					$expire_ts   = ! empty( $data['expire_date'] ) ? strtotime( $data['expire_date'] . ' 23:59:59' ) : strtotime( $admitted_at . ' +1 year' );
					$rate_lock   = gmdate( 'Y-m-d', strtotime( $admitted_at . ' +3 years' ) );

					$f_number = ! empty( $data['founding_number'] ) ? sanitize_text_field( $data['founding_number'] ) : get_user_meta( $user_id, '_presspaywall_founding_number', true );
					if ( empty( $f_number ) ) {
						$f_number = $this->allocate_next_founding_number();
					}
					if ( ! $f_number ) {
						$skipped++;
						continue;
					}

					$cert_ref = get_user_meta( $user_id, '_presspaywall_cert_ref', true );
					if ( empty( $cert_ref ) ) {
						$cert_ref = 'SC-' . strtoupper( substr( md5( $user_id . '|' . $f_number . '|' . $email ), 0, 10 ) );
					}

					update_user_meta( $user_id, '_presspaywall_expire_date', $expire_ts );
					update_user_meta( $user_id, '_presspaywall_founding_member', '1' );
					update_user_meta( $user_id, '_presspaywall_founding_number', $f_number );
					update_user_meta( $user_id, '_presspaywall_founding_admitted_at', $admitted_at );
					update_user_meta( $user_id, '_presspaywall_rate_lock_until', $rate_lock );
					update_user_meta( $user_id, '_presspaywall_founding_consent', ( ! empty( $data['public_consent'] ) && '1' === $data['public_consent'] ) ? '1' : '0' );
					update_user_meta( $user_id, '_presspaywall_cert_ref', $cert_ref );
					update_user_meta( $user_id, '_presspaywall_country', sanitize_text_field( $data['country'] ?? 'Nigeria' ) );
					update_user_meta( $user_id, '_presspaywall_currency', sanitize_text_field( $data['currency'] ?? 'NGN' ) );
				}
				fclose( $handle );
				$notice = sprintf( __( 'Backfill complete: %1$d created, %2$d updated, %3$d skipped (invalid or over %4$d-member cap).', 'presspaywall' ), $added, $updated, $skipped, self::FOUNDING_CAP );
			}
		}

		$members   = $this->get_founding_members( false );
		$count     = count( $members );
		$remaining = max( 0, self::FOUNDING_CAP - $count );
		$sample_url = wp_nonce_url( add_query_arg( array( 'page' => 'presspaywall-founding100', 'download_f100_sample' => '1' ), admin_url( 'admin.php' ) ), 'presspaywall_f100_sample' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Sovereignty Call — Founding 150 Management & Backfill', 'presspaywall' ); ?></h1>

			<?php if ( $notice ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>
			<?php if ( $error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<div style="display:flex;gap:16px;margin:16px 0;">
				<div style="background:#fff;border:1px solid #ccd0d4;padding:16px 24px;border-radius:6px;">
					<div style="font-size:12px;color:#666;text-transform:uppercase;">Founding 150 Filled</div>
					<div style="font-size:28px;font-weight:700;color:#005b96;"><?php echo esc_html( $count ); ?> / <?php echo esc_html( self::FOUNDING_CAP ); ?></div>
				</div>
				<div style="background:#fff;border:1px solid #ccd0d4;padding:16px 24px;border-radius:6px;">
					<div style="font-size:12px;color:#666;text-transform:uppercase;">Remaining Slots</div>
					<div style="font-size:28px;font-weight:700;color:#e53935;"><?php echo esc_html( $remaining ); ?></div>
				</div>
			</div>

			<div style="background:#fff;border:1px solid #ccd0d4;padding:20px;border-radius:6px;margin-bottom:24px;max-width:780px;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Backfill Migration — Import Pre-Collected Founding 150 Sign-Ups', 'presspaywall' ); ?></h2>
				<p><?php esc_html_e( 'Upload a CSV of your pre-collected Founding 150 members. Preserves admission dates, assigns unique membership numbers, enforces the founding member cap, applies the 3-year rate lock, and generates verification references.', 'presspaywall' ); ?></p>
				<p><a href="<?php echo esc_url( $sample_url ); ?>" class="button"><?php esc_html_e( 'Download Sample Backfill CSV', 'presspaywall' ); ?></a></p>
				<form method="post" enctype="multipart/form-data">
					<?php wp_nonce_field( 'presspaywall_f100_import_nonce', 'presspaywall_f100_nonce' ); ?>
					<input type="file" name="f100_csv" accept=".csv" required>
					<button type="submit" name="presspaywall_f100_import" class="button button-primary"><?php esc_html_e( 'Import Founding 150 CSV', 'presspaywall' ); ?></button>
				</form>
			</div>

			<h2><?php esc_html_e( 'Founding 150 Registry', 'presspaywall' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th>Member #</th>
						<th>Name</th>
						<th>Email</th>
						<th>Country / Currency</th>
						<th>Admitted</th>
						<th>Rate Lock Until</th>
						<th>Expires</th>
						<th>Verification Ref</th>
						<th>Certificate</th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $members ) ) : ?>
						<tr><td colspan="9"><?php esc_html_e( 'No Founding 150 members imported or registered yet.', 'presspaywall' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $members as $m ) :
							$num       = get_user_meta( $m->ID, '_presspaywall_founding_number', true );
							$admitted  = get_user_meta( $m->ID, '_presspaywall_founding_admitted_at', true );
							$rate_lock = get_user_meta( $m->ID, '_presspaywall_rate_lock_until', true );
							$exp_ts    = get_user_meta( $m->ID, '_presspaywall_expire_date', true );
							$cert_ref  = get_user_meta( $m->ID, '_presspaywall_cert_ref', true );
							$country   = get_user_meta( $m->ID, '_presspaywall_country', true );
							$currency  = get_user_meta( $m->ID, '_presspaywall_currency', true );
							$cert_url  = add_query_arg( array( 'presspaywall_certificate' => '1', 'user_id' => $m->ID ), home_url( '/' ) );
						?>
						<tr>
							<td><strong><?php echo esc_html( $num ); ?></strong></td>
							<td><?php echo esc_html( trim( $m->first_name . ' ' . $m->last_name ) ?: $m->display_name ); ?></td>
							<td><?php echo esc_html( $m->user_email ); ?></td>
							<td><?php echo esc_html( $country . ' (' . $currency . ')' ); ?></td>
							<td><?php echo esc_html( $admitted ); ?></td>
							<td><?php echo esc_html( $rate_lock ); ?></td>
							<td><?php echo $exp_ts ? esc_html( gmdate( 'Y-m-d', (int) $exp_ts ) ) : '—'; ?></td>
							<td><code><?php echo esc_html( $cert_ref ); ?></code></td>
							<td><a href="<?php echo esc_url( $cert_url ); ?>" target="_blank" class="button button-small">View Certificate</a></td>
						</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render printable/downloadable Founding Member Certificate (?presspaywall_certificate=1).
	 */
	public function handle_certificate_render() {
		if ( empty( $_GET['presspaywall_certificate'] ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( home_url( '/login/' ) );
			exit;
		}

		$target_user_id = get_current_user_id();
		if ( ! empty( $_GET['user_id'] ) && current_user_can( 'manage_options' ) ) {
			$target_user_id = absint( $_GET['user_id'] );
		}

		if ( '1' !== get_user_meta( $target_user_id, '_presspaywall_founding_member', true ) ) {
			wp_die( esc_html__( 'This account is not registered as a Founding 150 Member.', 'presspaywall' ), 403 );
		}

		$user      = get_userdata( $target_user_id );
		$full_name = trim( $user->first_name . ' ' . $user->last_name ) ?: $user->display_name;
		$f_number  = get_user_meta( $target_user_id, '_presspaywall_founding_number', true );
		$admitted  = get_user_meta( $target_user_id, '_presspaywall_founding_admitted_at', true );
		$rate_lock = get_user_meta( $target_user_id, '_presspaywall_rate_lock_until', true );
		$cert_ref  = get_user_meta( $target_user_id, '_presspaywall_cert_ref', true );
		$logo_url  = get_template_directory_uri() . '/assets/sundiatapost-logo-2026.jpg';
		?>
		<!doctype html>
		<html lang="en">
		<head>
			<meta charset="utf-8">
			<title>Founding Member Certificate — <?php echo esc_html( $f_number ); ?></title>
			<style>
				body { font-family: 'Georgia', serif; background: #f2f4f7; margin: 0; padding: 32px; color: #1c1c1c; }
				.actions { text-align: center; margin-bottom: 20px; }
				.btn { background: #005b96; color: #fff; border: 0; padding: 10px 22px; font-size: 14px; border-radius: 4px; cursor: pointer; font-family: sans-serif; }
				.cert { max-width: 820px; margin: 0 auto; background: #fff; border: 12px double #005b96; padding: 48px 56px; text-align: center; box-shadow: 0 10px 30px rgba(0,0,0,0.08); }
				.cert-logo { height: 52px; margin-bottom: 12px; }
				.eyebrow { font-family: sans-serif; letter-spacing: 3px; text-transform: uppercase; font-size: 12px; color: #e53935; font-weight: 700; }
				h1 { font-size: 34px; margin: 10px 0 6px; color: #005b96; }
				.tagline { font-style: italic; color: #555; margin-bottom: 28px; }
				.member-name { font-size: 32px; font-weight: 700; border-bottom: 2px solid #dedede; display: inline-block; padding: 0 28px 8px; margin: 14px 0; }
				.meta-grid { display: flex; justify-content: space-between; gap: 16px; margin-top: 36px; padding-top: 20px; border-top: 1px solid #dedede; font-family: sans-serif; font-size: 13px; text-align: left; }
				@media print { .actions { display: none; } body { background: #fff; padding: 0; } .cert { box-shadow: none; } }
			</style>
		</head>
		<body>
			<div class="actions">
				<button class="btn" onclick="window.print()">Print / Save as PDF</button>
			</div>
			<div class="cert">
				<img src="<?php echo esc_url( $logo_url ); ?>" alt="Sundiata Post" class="cert-logo">
				<div class="eyebrow">Sovereignty Call &bull; Founding 150 Cohort</div>
				<h1>Certificate of Founding Membership</h1>
				<div class="tagline">Ideas That Govern &mdash; A Sundiata Post Publication</div>
				<p>This certifies that</p>
				<div class="member-name"><?php echo esc_html( $full_name ); ?></div>
				<p>is an admitted Member of the <strong>Sovereignty Call Founding 150</strong>, entitled to all twelve annual editions, protected founding-rate privileges through <strong><?php echo esc_html( $rate_lock ); ?></strong>, and full archive access.</p>
				<div class="meta-grid">
					<div><strong>Membership No.</strong><br><?php echo esc_html( $f_number ); ?></div>
					<div><strong>Date of Admission</strong><br><?php echo esc_html( $admitted ); ?></div>
					<div><strong>Verification Reference</strong><br><code><?php echo esc_html( $cert_ref ); ?></code></div>
				</div>
			</div>
		</body>
		</html>
		<?php
		exit;
	}

	/**
	 * Prepend Founding Member card to /profile/ page content.
	 */
	public function prepend_founding_member_profile_card( $content ) {
		if ( ! is_page( 'profile' ) || ! is_user_logged_in() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		return $this->shortcode_member_card() . $content;
	}

	/**
	 * Shortcode: [sovereignty_member_card]
	 */
	public function shortcode_member_card() {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$user_id = get_current_user_id();
		if ( '1' !== get_user_meta( $user_id, '_presspaywall_founding_member', true ) ) {
			return '';
		}
		$f_number  = get_user_meta( $user_id, '_presspaywall_founding_number', true );
		$rate_lock = get_user_meta( $user_id, '_presspaywall_rate_lock_until', true );
		$cert_ref  = get_user_meta( $user_id, '_presspaywall_cert_ref', true );
		$cert_url  = add_query_arg( 'presspaywall_certificate', '1', home_url( '/' ) );

		return '<div style="margin:0 0 1.5rem;padding:1.25rem 1.5rem;border:1px solid #005b96;border-left:5px solid #e53935;background:#f4f8fb;border-radius:6px;">
			<div style="font-size:12px;text-transform:uppercase;letter-spacing:1px;color:#e53935;font-weight:700;">Founding 150 Member</div>
			<h3 style="margin:4px 0 8px;color:#005b96;">Membership No: ' . esc_html( $f_number ) . '</h3>
			<p style="margin:0 0 12px;">3-Year Protected Rate Lock through <strong>' . esc_html( $rate_lock ) . '</strong> &bull; Verification Ref: <code>' . esc_html( $cert_ref ) . '</code></p>
			<a href="' . esc_url( $cert_url ) . '" target="_blank" class="btn-primary" style="margin-top:0;background:#005b96;">View / Download Certificate (PDF)</a>
		</div>';
	}

	/**
	 * Shortcode: [sovereignty_founding_members]
	 */
	public function shortcode_founding_members() {
		$all_members    = $this->get_founding_members( false );
		$public_members = $this->get_founding_members( true );
		$remaining      = max( 0, self::FOUNDING_CAP - count( $all_members ) );

		ob_start();
		?>
		<div class="sc-founding-directory" style="background:#fff;border:1px solid #dedede;border-radius:8px;padding:1.5rem;">
			<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;margin-bottom:1rem;">
				<div>
					<h2 style="margin:0;color:#005b96;">Founding 150 Roll</h2>
					<p style="margin:4px 0 0;color:#555;">Capped at <?php echo esc_html( self::FOUNDING_CAP ); ?> members across Nigeria and the diaspora, with a 3-year rate lock.</p>
				</div>
				<div style="background:#005b96;color:#fff;padding:0.6rem 1rem;border-radius:6px;font-weight:700;">
					<?php echo esc_html( count( $all_members ) ); ?> / <?php echo esc_html( self::FOUNDING_CAP ); ?> Claimed (<?php echo esc_html( $remaining ); ?> left)
				</div>
			</div>
			<?php if ( empty( $public_members ) ) : ?>
				<p style="color:#666;">Opted-in Founding Members will appear here once admitted.</p>
			<?php else : ?>
				<ul style="list-style:none;padding:0;margin:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:0.75rem;">
					<?php foreach ( $public_members as $m ) :
						$num  = get_user_meta( $m->ID, '_presspaywall_founding_number', true );
						$name = trim( $m->first_name . ' ' . $m->last_name ) ?: $m->display_name;
					?>
						<li style="padding:0.75rem;border:1px solid #e7e7e7;border-radius:6px;background:#f7f7f7;">
							<strong style="color:#005b96;"><?php echo esc_html( $num ); ?></strong><br>
							<span><?php echo esc_html( $name ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Shortcode: [sovereignty_verify_certificate]
	 */
	public function shortcode_verify_certificate() {
		$ref = isset( $_GET['ref'] ) ? sanitize_text_field( wp_unslash( $_GET['ref'] ) ) : '';
		ob_start();
		?>
		<div style="background:#fff;border:1px solid #dedede;border-radius:8px;padding:1.5rem;max-width:640px;">
			<h3 style="margin-top:0;color:#005b96;">Verify Founding Member Certificate</h3>
			<form method="get" style="display:flex;gap:8px;margin-bottom:1rem;">
				<input type="text" name="ref" value="<?php echo esc_attr( $ref ); ?>" placeholder="Enter Verification Ref (e.g. SC-XXXXXXXXXX)" style="flex:1;padding:0.6rem;border:1px solid #ccc;border-radius:4px;" required>
				<button type="submit" class="btn-primary" style="margin-top:0;border:0;cursor:pointer;">Verify</button>
			</form>
			<?php
			if ( $ref ) {
				$matched = get_users( array(
					'meta_key'   => '_presspaywall_cert_ref',
					'meta_value' => $ref,
					'number'     => 1,
				) );
				if ( ! empty( $matched ) ) {
					$u        = $matched[0];
					$name     = trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name;
					$num      = get_user_meta( $u->ID, '_presspaywall_founding_number', true );
					$admitted = get_user_meta( $u->ID, '_presspaywall_founding_admitted_at', true );
					echo '<div style="padding:0.9rem;background:#eef8f0;border:1px solid #2e7d32;border-radius:4px;color:#1b5e20;">
						<strong>Verified Founding Member</strong><br>
						Name: ' . esc_html( $name ) . '<br>
						Membership No: ' . esc_html( $num ) . '<br>
						Admitted: ' . esc_html( $admitted ) . '
					</div>';
				} else {
					echo '<div style="padding:0.9rem;background:#fff5f5;border:1px solid #e53935;border-radius:4px;color:#b71c1c;">No Founding Member certificate matches reference <code>' . esc_html( $ref ) . '</code>.</div>';
				}
			}
			?>
		</div>
		<?php
		return ob_get_clean();
	}
}
