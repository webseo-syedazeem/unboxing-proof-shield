<?php
/**
 * WordPress Admin Dashboard — Complete Merchant Tools Inside WordPress.
 * Orders, Videos, Bulk QR Slips (PDF), Export CSV, Alerts, and Branding
 * all stay inside WordPress Admin (never on the public marketing website).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UPS_Shield_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'add_privacy_policy_content' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		// Secure authenticated actions inside WordPress Admin.
		add_action( 'admin_post_ups_shield_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_ups_shield_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_ups_shield_sync_wc', array( __CLASS__, 'handle_sync_wc_orders' ) );
		add_action( 'admin_post_ups_shield_export_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'admin_post_ups_shield_bulk_pdf', array( __CLASS__, 'handle_bulk_pdf' ) );
		add_action( 'admin_post_ups_shield_new_order', array( __CLASS__, 'handle_new_order' ) );
		add_action( 'admin_post_ups_shield_flag', array( __CLASS__, 'handle_flag' ) );
		add_action( 'admin_post_ups_shield_unflag', array( __CLASS__, 'handle_unflag' ) );
		add_action( 'admin_post_ups_shield_delete_video', array( __CLASS__, 'handle_delete_video' ) );
		add_action( 'admin_post_ups_shield_read_alerts', array( __CLASS__, 'handle_read_alerts' ) );
	}

	private static function check_admin_access( $nonce_action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'unboxing-proof-shield' ) );
		}
		check_admin_referer( $nonce_action );
	}

	private static function redirect_notice( $type, $message, $tab = 'orders' ) {
		$url = add_query_arg(
			array(
				'page'       => 'unboxing-proof-shield',
				'tab'        => sanitize_key( $tab ),
				'ups_notice' => rawurlencode( $message ),
				'ups_type'   => sanitize_key( $type ),
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	private static function get_local_wc_orders( $limit = 10 ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'limit'   => absint( $limit ),
				'orderby' => 'date',
				'order'   => 'DESC',
				'type'    => 'shop_order',
			)
		);
		if ( ! is_array( $orders ) ) {
			return array();
		}
		return array_values(
			array_filter(
				$orders,
				function ( $o ) {
					return $o instanceof WC_Order;
				}
			)
		);
	}

	private static function get_local_wc_order_count() {
		if ( ! function_exists( 'wc_orders_count' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
			return 0;
		}
		$total = 0;
		foreach ( array_keys( wc_get_order_statuses() ) as $wc_status ) {
			$key    = 0 === strpos( $wc_status, 'wc-' ) ? substr( $wc_status, 3 ) : $wc_status;
			$total += (int) wc_orders_count( $key );
		}
		return $total;
	}

	public static function handle_connect() {
		self::check_admin_access( 'ups_shield_connect' );
		$return_tab = sanitize_key( wp_unslash( $_POST['return_tab'] ?? 'orders' ) );
		if ( ! in_array( $return_tab, array( 'orders', 'settings', 'alerts' ), true ) ) {
			$return_tab = 'orders';
		}

		$s = UPS_Shield_API::get_settings();
		if ( ! empty( $_POST['api_base_url'] ) ) {
			$posted_url = trim( esc_url_raw( wp_unslash( $_POST['api_base_url'] ) ) );
			if ( ! empty( $posted_url ) ) {
				$s['api_base_url'] = untrailingslashit( $posted_url );
			}
		}
		if ( empty( $s['api_base_url'] ) || false !== strpos( $s['api_base_url'], 'localhost:3080' ) ) {
			$s['api_base_url'] = UPS_Shield_API::DEFAULT_API_URL;
		}
		update_option( 'ups_shield_settings', $s );

		$res = UPS_Shield_API::connect_store( $s['api_base_url'] );
		if ( is_wp_error( $res ) ) {
			self::redirect_notice(
				'error',
				sprintf(
					/* translators: %s: error message */
					__( 'Connection failed: %s. Please try again in a few seconds (cloud backend may be waking up).', 'unboxing-proof-shield' ),
					$res->get_error_message()
				),
				$return_tab
			);
		}
		if ( ! empty( $res['apiKey'] ) ) {
			$s['api_key'] = sanitize_text_field( $res['apiKey'] );
			update_option( 'ups_shield_settings', $s );
			UPS_Shield_API::push_settings( $s, $s['api_base_url'], $s['api_key'] );

			// Automatically sync recent WooCommerce orders right after connecting so data appears immediately.
			$sync = UPS_Shield_Orders::sync_existing_orders( 25 );
			if ( $sync['synced'] > 0 ) {
				/* translators: %d: number of synced orders */
				$msg = sprintf( __( 'Connected! Synced %d WooCommerce orders and generated unique QR links.', 'unboxing-proof-shield' ), $sync['synced'] );
			} else {
				$msg = __( 'Connected! Your WooCommerce store is now live with Unboxing Proof Shield.', 'unboxing-proof-shield' );
			}
			self::redirect_notice( 'success', $msg, 'orders' );
		}
		self::redirect_notice( 'error', __( 'Could not retrieve Store API Key from backend.', 'unboxing-proof-shield' ), $return_tab );
	}

	public static function handle_disconnect() {
		self::check_admin_access( 'ups_shield_disconnect' );
		$s            = UPS_Shield_API::get_settings();
		$s['api_key'] = '';
		update_option( 'ups_shield_settings', $s );
		self::redirect_notice( 'success', __( 'Store disconnected. You can reconnect anytime with 1 click.', 'unboxing-proof-shield' ), 'settings' );
	}

	public static function handle_sync_wc_orders() {
		self::check_admin_access( 'ups_shield_sync_wc' );
		$s = UPS_Shield_API::get_settings();
		if ( empty( $s['api_key'] ) ) {
			self::redirect_notice( 'error', __( 'Please connect your store first before syncing orders.', 'unboxing-proof-shield' ), 'orders' );
		}
		$sync = UPS_Shield_Orders::sync_existing_orders( 50 );
		if ( $sync['failed'] > 0 && 0 === $sync['synced'] ) {
			self::redirect_notice(
				'error',
				sprintf(
					/* translators: %s: error message */
					__( 'Order sync failed: %s', 'unboxing-proof-shield' ),
					$sync['error']
				),
				'orders'
			);
		}
		$msg = sprintf(
			/* translators: 1: synced count, 2: updated count, 3: skipped count */
			__( 'Sync complete: %1$d new order(s) synced, %2$d status(es) updated, %3$d already linked.', 'unboxing-proof-shield' ),
			$sync['synced'],
			$sync['updated'],
			$sync['skipped']
		);
		self::redirect_notice( 'success', $msg, 'orders' );
	}

	public static function handle_export_csv() {
		self::check_admin_access( 'ups_shield_export_csv' );
		$res = UPS_Shield_API::export_csv();
		if ( is_wp_error( $res ) ) {
			self::redirect_notice( 'error', $res->get_error_message(), 'orders' );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="unboxing-proof-orders.csv"' );
		echo $res['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function handle_bulk_pdf() {
		self::check_admin_access( 'ups_shield_bulk_pdf' );
		$res = UPS_Shield_API::bulk_qr_pdf();
		if ( is_wp_error( $res ) ) {
			self::redirect_notice( 'error', $res->get_error_message(), 'orders' );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="bulk-qr-slips.pdf"' );
		echo $res['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function handle_new_order() {
		self::check_admin_access( 'ups_shield_new_order' );
		$order_number = sanitize_text_field( wp_unslash( $_POST['order_number'] ?? '' ) );
		if ( empty( $order_number ) ) {
			self::redirect_notice( 'error', __( 'Order number is required.', 'unboxing-proof-shield' ), 'orders' );
		}
		$res = UPS_Shield_API::create_order(
			array(
				'orderNumber'   => $order_number,
				'customerName'  => sanitize_text_field( wp_unslash( $_POST['customer_name'] ?? 'Customer' ) ),
				'customerEmail' => sanitize_email( wp_unslash( $_POST['customer_email'] ?? '' ) ),
				'product'       => sanitize_text_field( wp_unslash( $_POST['product'] ?? 'Order Item' ) ),
				'total'         => sanitize_text_field( wp_unslash( $_POST['total'] ?? '$0.00' ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			self::redirect_notice( 'error', $res->get_error_message(), 'orders' );
		}
		self::redirect_notice(
			'success',
			sprintf(
				/* translators: %s: order number */
				__( 'Order #%s created with unique QR link.', 'unboxing-proof-shield' ),
				$order_number
			),
			'orders'
		);
	}

	public static function handle_flag() {
		self::check_admin_access( 'ups_shield_order_action' );
		$id  = sanitize_text_field( wp_unslash( $_GET['order_id'] ?? '' ) );
		$res = UPS_Shield_API::flag_claim( $id, 'No unboxing proof submitted' );
		if ( is_wp_error( $res ) ) {
			self::redirect_notice( 'error', $res->get_error_message(), 'orders' );
		}
		self::redirect_notice( 'success', __( 'Claim flagged.', 'unboxing-proof-shield' ), 'orders' );
	}

	public static function handle_unflag() {
		self::check_admin_access( 'ups_shield_order_action' );
		$id  = sanitize_text_field( wp_unslash( $_GET['order_id'] ?? '' ) );
		$res = UPS_Shield_API::unflag_claim( $id );
		if ( is_wp_error( $res ) ) {
			self::redirect_notice( 'error', $res->get_error_message(), 'orders' );
		}
		self::redirect_notice( 'success', __( 'Claim unflagged.', 'unboxing-proof-shield' ), 'orders' );
	}

	public static function handle_delete_video() {
		self::check_admin_access( 'ups_shield_order_action' );
		$id  = sanitize_text_field( wp_unslash( $_GET['order_id'] ?? '' ) );
		$res = UPS_Shield_API::delete_video( $id );
		if ( is_wp_error( $res ) ) {
			self::redirect_notice( 'error', $res->get_error_message(), 'orders' );
		}
		self::redirect_notice( 'success', __( 'Video deleted permanently (GDPR).', 'unboxing-proof-shield' ), 'orders' );
	}

	public static function handle_read_alerts() {
		self::check_admin_access( 'ups_shield_read_alerts' );
		UPS_Shield_API::mark_notifications_read();
		self::redirect_notice( 'success', __( 'All alerts marked read.', 'unboxing-proof-shield' ), 'alerts' );
	}

	public static function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = wp_kses_post(
			'<p>' . __( 'Unboxing Proof Shield generates a unique QR code per order and sends minimal order metadata to your configured central cloud backend so customers can upload a voluntary unboxing proof video.', 'unboxing-proof-shield' ) . '</p>'
			. '<p>' . __( 'Videos are never stored on this WordPress site. Customers accept GDPR consent before recording. Videos auto-delete after the plan retention window (7 days Free, 90 days Pro, 365 days Pro+).', 'unboxing-proof-shield' ) . '</p>'
		);
		wp_add_privacy_policy_content( __( 'Unboxing Proof Shield', 'unboxing-proof-shield' ), $content );
	}

	public static function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'unboxing-proof-shield' ) && 'edit.php' !== $hook && 'post.php' !== $hook && 'woocommerce_page_wc-orders' !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'ups-shield-admin',
			UPS_SHIELD_PLUGIN_URL . 'assets/admin.css',
			array(),
			UPS_SHIELD_VERSION
		);
	}

	public static function register_menu() {
		add_menu_page(
			__( 'Proof Shield', 'unboxing-proof-shield' ),
			__( 'Proof Shield', 'unboxing-proof-shield' ),
			'manage_woocommerce',
			'unboxing-proof-shield',
			array( __CLASS__, 'render_settings_page' ),
			'dashicons-shield',
			56
		);
	}

	public static function register_settings() {
		register_setting(
			'ups_shield_settings_group',
			'ups_shield_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
			)
		);
	}

	public static function sanitize_settings( $input ) {
		if ( ! is_array( $input ) ) {
			$input = array();
		}
		$raw_url = trim( (string) ( $input['api_base_url'] ?? UPS_Shield_API::DEFAULT_API_URL ) );
		if ( empty( $raw_url ) || false !== strpos( $raw_url, 'localhost:3080' ) ) {
			$raw_url = UPS_Shield_API::DEFAULT_API_URL;
		}
		$clean = array(
			'api_base_url'   => untrailingslashit( esc_url_raw( $raw_url ) ),
			'api_key'        => sanitize_text_field( trim( (string) ( $input['api_key'] ?? '' ) ) ),
			'brand_color'    => sanitize_hex_color( $input['brand_color'] ?? '#0b6b53' ) ?: '#0b6b53',
			'slip_text'      => sanitize_textarea_field( $input['slip_text'] ?? '' ),
			'page_text'      => sanitize_textarea_field( $input['page_text'] ?? '' ),
			'notify_email'   => sanitize_email( $input['notify_email'] ?? get_option( 'admin_email' ) ),
			'plan_tier'      => sanitize_text_field( $input['plan_tier'] ?? 'free' ),
			'retention_days' => absint( $input['retention_days'] ?? 7 ),
		);
		// IMPORTANT: Never call update_option() inside sanitize_callback — that causes infinite recursion in WordPress options.php!
		if ( ! empty( $clean['api_key'] ) && ! empty( $clean['api_base_url'] ) ) {
			UPS_Shield_API::push_settings( $clean, $clean['api_base_url'], $clean['api_key'] );
		}
		return $clean;
	}

	private static function shield_svg( $size = 26 ) {
		return sprintf(
			'<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M12 2L4 5.5V11.2C4 16.4 7.4 21.1 12 22.5C16.6 21.1 20 16.4 20 11.2V5.5L12 2Z" fill="rgba(52,211,153,0.22)" stroke="#34d399" stroke-width="1.8" stroke-linejoin="round"/><path d="M8.8 12.2L11 14.4L15.6 9.8" stroke="#ecfdf5" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
			absint( $size )
		);
	}

	public static function render_settings_page() {
		$s            = UPS_Shield_API::get_settings();
		$base_url     = untrailingslashit( esc_url_raw( $s['api_base_url'] ) );
		$conn         = ! empty( $s['api_key'] ) ? UPS_Shield_API::verify_connection() : new WP_Error( 'no_key', __( 'Store is not connected yet. Click "Connect & Sync Orders" below to activate your private Store API Key.', 'unboxing-proof-shield' ) );
		$is_live      = ! is_wp_error( $conn ) && ! empty( $conn['ok'] );
		$tab          = sanitize_key( wp_unslash( $_GET['tab'] ?? 'orders' ) );
		if ( ! in_array( $tab, array( 'orders', 'alerts', 'settings' ), true ) ) {
			$tab = 'orders';
		}
		$q            = sanitize_text_field( wp_unslash( $_GET['ups_q'] ?? '' ) );
		$status       = sanitize_text_field( wp_unslash( $_GET['ups_status'] ?? '' ) );
		$orders       = $is_live ? UPS_Shield_API::get_orders( array( 'q' => $q, 'status' => $status ) ) : array();
		$orders_error = ( $is_live && is_wp_error( $orders ) ) ? $orders->get_error_message() : '';
		$alerts       = $is_live ? UPS_Shield_API::get_notifications() : array();
		$unread_count = ( ! is_wp_error( $alerts ) && isset( $alerts['unreadCount'] ) ) ? absint( $alerts['unreadCount'] ) : 0;
		$stats        = ( ! is_wp_error( $orders ) && ! empty( $orders['stats'] ) )
			? $orders['stats']
			: array( 'total' => 0, 'videoReceived' => 0, 'noVideo' => 0, 'claimFlagged' => 0 );
		$can_pdf      = $is_live && ! empty( $conn['plan']['evidencePdf'] );
		$notice       = sanitize_text_field( wp_unslash( $_GET['ups_notice'] ?? '' ) );
		$n_type       = sanitize_key( wp_unslash( $_GET['ups_type'] ?? 'success' ) );
		$export_url   = wp_nonce_url( admin_url( 'admin-post.php?action=ups_shield_export_csv' ), 'ups_shield_export_csv' );
		$bulk_url     = wp_nonce_url( admin_url( 'admin-post.php?action=ups_shield_bulk_pdf' ), 'ups_shield_bulk_pdf' );
		$base_page    = admin_url( 'admin.php?page=unboxing-proof-shield' );
		$local_count  = self::get_local_wc_order_count();
		$local_orders = ( ! $is_live || empty( $orders['orders'] ) ) ? self::get_local_wc_orders( 10 ) : array();
		$hpos_enabled = UPS_Shield_Orders::is_hpos_enabled();
		$store_domain = wp_parse_url( home_url(), PHP_URL_HOST ) ?: home_url();
		$order_badge  = $is_live ? absint( $stats['total'] ?? count( $orders['orders'] ?? array() ) ) : $local_count;
		$plan_name    = $is_live ? ( $conn['plan']['name'] ?? 'Free' ) : 'Free';
		$used_videos  = $is_live ? absint( $conn['store']['monthlyVideosUsed'] ?? 0 ) : 0;
		$video_limit  = $is_live ? ( $conn['plan']['monthlyVideoLimit'] ?? null ) : null;
		$usage_pct    = ( null !== $video_limit && $video_limit > 0 ) ? min( 100, round( ( $used_videos / $video_limit ) * 100 ) ) : 0;
		?>
		<div class="wrap ups-wrap">
			<!-- WordPress header anchor: keeps all third-party admin notices OUTSIDE our hero card -->
			<h1 class="screen-reader-text"><?php esc_html_e( 'Unboxing Proof Shield', 'unboxing-proof-shield' ); ?></h1>
			<hr class="wp-header-end" />

			<header class="ups-hero">
				<div class="ups-hero-main">
					<div class="ups-brand">
						<div class="ups-logo-box"><?php echo self::shield_svg( 26 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
						<div>
							<div class="ups-title-row">
								<div class="ups-hero-title"><?php esc_html_e( 'Unboxing Proof Shield', 'unboxing-proof-shield' ); ?></div>
								<span class="ups-version">v<?php echo esc_html( UPS_SHIELD_VERSION ); ?></span>
							</div>
							<p class="ups-hero-sub"><?php esc_html_e( 'Manage WooCommerce orders, unboxing videos, A6 QR slips, exports & alerts directly inside WordPress. Videos stay privately in cloud storage.', 'unboxing-proof-shield' ); ?></p>
						</div>
					</div>
					<div class="ups-hero-right">
						<?php if ( $is_live ) : ?>
							<span class="ups-status-pill is-live">
								<span class="ups-pulse"></span>
								<?php
								printf(
									/* translators: %s: plan name */
									esc_html__( 'Connected Live · %s Plan', 'unboxing-proof-shield' ),
									esc_html( $plan_name )
								);
								?>
							</span>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ups-inline-form">
								<?php wp_nonce_field( 'ups_shield_sync_wc' ); ?>
								<input type="hidden" name="action" value="ups_shield_sync_wc">
								<button type="submit" class="ups-hero-btn">
									<span class="dashicons dashicons-update"></span>
									<?php esc_html_e( 'Sync Orders', 'unboxing-proof-shield' ); ?>
								</button>
							</form>
						<?php else : ?>
							<span class="ups-status-pill is-offline">
								<span class="ups-dot"></span>
								<?php esc_html_e( 'Not Connected', 'unboxing-proof-shield' ); ?>
							</span>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ups-inline-form">
								<?php wp_nonce_field( 'ups_shield_connect' ); ?>
								<input type="hidden" name="action" value="ups_shield_connect">
								<input type="hidden" name="return_tab" value="<?php echo esc_attr( $tab ); ?>">
								<input type="hidden" name="api_base_url" value="<?php echo esc_attr( $base_url ); ?>">
								<button type="submit" class="ups-hero-btn is-primary">
									<span class="dashicons dashicons-admin-links"></span>
									<?php esc_html_e( 'Connect Now', 'unboxing-proof-shield' ); ?>
								</button>
							</form>
						<?php endif; ?>
					</div>
				</div>
			</header>

			<?php if ( $notice ) : ?>
				<div class="ups-banner inline <?php echo 'error' === $n_type ? 'is-error' : 'is-success'; ?>">
					<span class="dashicons <?php echo 'error' === $n_type ? 'dashicons-warning' : 'dashicons-yes-alt'; ?>"></span>
					<span><?php echo esc_html( $notice ); ?></span>
				</div>
			<?php endif; ?>

			<nav class="ups-tabs" aria-label="<?php esc_attr_e( 'Proof Shield Sections', 'unboxing-proof-shield' ); ?>">
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'orders', $base_page ) ); ?>" class="ups-tab <?php echo 'orders' === $tab ? 'is-active' : ''; ?>">
					<span class="dashicons dashicons-video-alt3"></span>
					<?php esc_html_e( 'Orders & Videos', 'unboxing-proof-shield' ); ?>
					<span class="ups-tab-badge"><?php echo esc_html( $order_badge ); ?></span>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'alerts', $base_page ) ); ?>" class="ups-tab <?php echo 'alerts' === $tab ? 'is-active' : ''; ?>">
					<span class="dashicons dashicons-bell"></span>
					<?php esc_html_e( 'Alerts', 'unboxing-proof-shield' ); ?>
					<?php if ( $unread_count > 0 ) : ?>
						<span class="ups-tab-badge is-alert"><?php echo esc_html( $unread_count ); ?></span>
					<?php endif; ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'settings', $base_page ) ); ?>" class="ups-tab <?php echo 'settings' === $tab ? 'is-active' : ''; ?>">
					<span class="dashicons dashicons-admin-settings"></span>
					<?php esc_html_e( 'Connection & Branding', 'unboxing-proof-shield' ); ?>
				</a>
			</nav>

			<?php if ( 'orders' === $tab ) : ?>
				<?php if ( ! $is_live ) : ?>
					<div class="ups-grid-2">
						<section class="ups-card ups-connect-card">
							<div class="ups-card-eyebrow"><?php esc_html_e( '1-Click Activation', 'unboxing-proof-shield' ); ?></div>
							<h2 class="ups-card-title"><?php esc_html_e( 'Connect This WooCommerce Store', 'unboxing-proof-shield' ); ?></h2>
							<p class="ups-card-desc"><?php esc_html_e( 'Generate your private Store API Key automatically, link your WooCommerce orders, and start issuing unique unboxing QR links right inside WordPress.', 'unboxing-proof-shield' ); ?></p>

							<?php if ( is_wp_error( $conn ) && 'no_key' !== $conn->get_error_code() ) : ?>
								<div class="ups-inline-alert is-error">
									<span class="dashicons dashicons-warning"></span>
									<div>
										<strong><?php esc_html_e( 'Connection Error:', 'unboxing-proof-shield' ); ?></strong>
										<?php echo esc_html( $conn->get_error_message() ); ?>
									</div>
								</div>
							<?php endif; ?>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ups-connect-form">
								<?php wp_nonce_field( 'ups_shield_connect' ); ?>
								<input type="hidden" name="action" value="ups_shield_connect">
								<input type="hidden" name="return_tab" value="orders">
								<label class="ups-field-label" for="ups_quick_api_url"><?php esc_html_e( 'Cloud Backend URL', 'unboxing-proof-shield' ); ?></label>
								<div class="ups-connect-row">
									<input type="url" id="ups_quick_api_url" name="api_base_url" value="<?php echo esc_attr( $base_url ); ?>" class="ups-input" required>
									<button type="submit" class="ups-btn ups-btn-primary">
										<span class="dashicons dashicons-admin-links"></span>
										<?php esc_html_e( 'Connect & Sync Orders', 'unboxing-proof-shield' ); ?>
									</button>
								</div>
							</form>

							<div class="ups-connect-foot">
								<span><?php esc_html_e( 'Already have a Store API Key?', 'unboxing-proof-shield' ); ?></span>
								<a href="<?php echo esc_url( add_query_arg( 'tab', 'settings', $base_page ) ); ?>"><?php esc_html_e( 'Enter key manually →', 'unboxing-proof-shield' ); ?></a>
							</div>
						</section>

						<section class="ups-card ups-store-overview">
							<div class="ups-card-eyebrow"><?php esc_html_e( 'Store Readiness', 'unboxing-proof-shield' ); ?></div>
							<h2 class="ups-card-title"><?php echo esc_html( get_bloginfo( 'name' ) ?: $store_domain ); ?></h2>
							<div class="ups-mini-stats">
								<div class="ups-mini-stat">
									<small><?php esc_html_e( 'WooCommerce Orders', 'unboxing-proof-shield' ); ?></small>
									<strong><?php echo esc_html( $local_count ); ?></strong>
								</div>
								<div class="ups-mini-stat">
									<small><?php esc_html_e( 'Order Storage', 'unboxing-proof-shield' ); ?></small>
									<strong><?php echo esc_html( $hpos_enabled ? 'HPOS' : 'Legacy' ); ?></strong>
								</div>
								<div class="ups-mini-stat">
									<small><?php esc_html_e( 'Store Domain', 'unboxing-proof-shield' ); ?></small>
									<strong class="ups-domain-text"><?php echo esc_html( $store_domain ); ?></strong>
								</div>
							</div>
							<ol class="ups-steps">
								<li><strong><?php esc_html_e( 'Connect Store:', 'unboxing-proof-shield' ); ?></strong> <?php esc_html_e( 'Click "Connect & Sync Orders" to register securely.', 'unboxing-proof-shield' ); ?></li>
								<li><strong><?php esc_html_e( 'Auto-Sync & QR Slips:', 'unboxing-proof-shield' ); ?></strong> <?php esc_html_e( 'Your recent orders sync automatically and get printable A6 QR slips.', 'unboxing-proof-shield' ); ?></li>
								<li><strong><?php esc_html_e( 'Review Video Proof:', 'unboxing-proof-shield' ); ?></strong> <?php esc_html_e( 'Watch customer unboxing videos and export evidence PDFs right here.', 'unboxing-proof-shield' ); ?></li>
							</ol>
						</section>
					</div>

					<section class="ups-card">
						<div class="ups-toolbar">
							<div>
								<h2 class="ups-card-title" style="margin:0"><?php esc_html_e( 'Local WooCommerce Orders Preview', 'unboxing-proof-shield' ); ?></h2>
								<p class="ups-muted" style="margin:3px 0 0"><?php esc_html_e( 'These orders are already in WooCommerce. Connect above to sync them and generate QR upload links.', 'unboxing-proof-shield' ); ?></p>
							</div>
							<a class="ups-btn" href="<?php echo esc_url( admin_url( $hpos_enabled ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order' ) ); ?>">
								<?php esc_html_e( 'Open WooCommerce Orders', 'unboxing-proof-shield' ); ?>
							</a>
						</div>
						<div class="ups-table-wrap">
							<table class="ups-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Order', 'unboxing-proof-shield' ); ?></th>
										<th><?php esc_html_e( 'Customer', 'unboxing-proof-shield' ); ?></th>
										<th><?php esc_html_e( 'WC Status', 'unboxing-proof-shield' ); ?></th>
										<th><?php esc_html_e( 'Total', 'unboxing-proof-shield' ); ?></th>
										<th><?php esc_html_e( 'Proof Status', 'unboxing-proof-shield' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php if ( empty( $local_orders ) ) : ?>
										<tr>
											<td colspan="5" class="ups-empty-cell">
												<?php esc_html_e( 'No WooCommerce orders found on this store yet. Once you connect and receive an order, it will appear here automatically.', 'unboxing-proof-shield' ); ?>
											</td>
										</tr>
									<?php else : ?>
										<?php foreach ( $local_orders as $wc_ord ) : ?>
											<?php
											$wc_name  = trim( $wc_ord->get_billing_first_name() . ' ' . $wc_ord->get_billing_last_name() );
											$wc_email = $wc_ord->get_billing_email();
											$wc_date  = $wc_ord->get_date_created() ? $wc_ord->get_date_created()->date_i18n( 'M j, Y' ) : '—';
											$items    = array();
											foreach ( $wc_ord->get_items() as $item ) {
												$items[] = $item->get_name();
											}
											$product_text = ! empty( $items ) ? implode( ', ', array_slice( $items, 0, 2 ) ) : '—';
											$local_stat   = $wc_ord->get_meta( '_ups_remote_order_id' ) ? ( $wc_ord->get_meta( '_ups_status' ) ?: 'No video' ) : __( 'Pending sync', 'unboxing-proof-shield' );
											?>
											<tr>
												<td>
													<strong>#<?php echo esc_html( $wc_ord->get_order_number() ); ?></strong>
													<div class="ups-sub"><?php echo esc_html( $wc_date ); ?></div>
												</td>
												<td>
													<strong><?php echo esc_html( $wc_name ?: __( 'Guest Customer', 'unboxing-proof-shield' ) ); ?></strong>
													<div class="ups-sub"><?php echo esc_html( $wc_email ? $wc_email . ' · ' : '' ); ?><?php echo esc_html( $product_text ); ?></div>
												</td>
												<td><span class="ups-tag ups-tag-neutral"><?php echo esc_html( wc_get_order_status_name( $wc_ord->get_status() ) ); ?></span></td>
												<td><strong><?php echo wp_kses_post( $wc_ord->get_formatted_order_total() ); ?></strong></td>
												<td><span class="ups-tag ups-tag-n"><span class="ups-dot"></span><?php echo esc_html( $local_stat ); ?></span></td>
											</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								</tbody>
							</table>
						</div>
					</section>
				<?php else : ?>
					<div class="ups-stats">
						<div class="ups-stat">
							<div class="ups-stat-head">
								<small><?php esc_html_e( 'Total Synced Orders', 'unboxing-proof-shield' ); ?></small>
								<span class="ups-stat-icon is-slate dashicons dashicons-cart"></span>
							</div>
							<strong><?php echo esc_html( $stats['total'] ?? ( $stats['videoReceived'] + $stats['noVideo'] + $stats['claimFlagged'] ) ); ?></strong>
							<span>
								<?php
								printf(
									/* translators: %d: WooCommerce order count */
									esc_html__( '%d total in WooCommerce', 'unboxing-proof-shield' ),
									absint( $local_count )
								);
								?>
							</span>
						</div>
						<div class="ups-stat">
							<div class="ups-stat-head">
								<small><?php esc_html_e( 'Videos Received', 'unboxing-proof-shield' ); ?></small>
								<span class="ups-stat-icon is-green dashicons dashicons-yes-alt"></span>
							</div>
							<strong><?php echo esc_html( $stats['videoReceived'] ); ?></strong>
							<span><?php esc_html_e( 'Verified SHA-256 proof ready', 'unboxing-proof-shield' ); ?></span>
						</div>
						<div class="ups-stat">
							<div class="ups-stat-head">
								<small><?php esc_html_e( 'Waiting for Video', 'unboxing-proof-shield' ); ?></small>
								<span class="ups-stat-icon is-amber dashicons dashicons-clock"></span>
							</div>
							<strong><?php echo esc_html( $stats['noVideo'] ); ?></strong>
							<span><?php esc_html_e( 'Unique QR upload link active', 'unboxing-proof-shield' ); ?></span>
						</div>
						<div class="ups-stat">
							<div class="ups-stat-head">
								<small><?php esc_html_e( 'Claims Flagged', 'unboxing-proof-shield' ); ?></small>
								<span class="ups-stat-icon is-red dashicons dashicons-flag"></span>
							</div>
							<strong><?php echo esc_html( $stats['claimFlagged'] ); ?></strong>
							<span><?php esc_html_e( 'Flagged for dispute review', 'unboxing-proof-shield' ); ?></span>
						</div>
						<div class="ups-stat">
							<div class="ups-stat-head">
								<small><?php esc_html_e( 'Plan & Monthly Usage', 'unboxing-proof-shield' ); ?></small>
								<span class="ups-stat-icon is-teal dashicons dashicons-shield"></span>
							</div>
							<strong><?php echo esc_html( $plan_name ); ?></strong>
							<?php if ( null === $video_limit ) : ?>
								<span>
									<?php
									printf(
										/* translators: %d: videos used */
										esc_html__( '%d videos used (Unlimited)', 'unboxing-proof-shield' ),
										$used_videos
									);
									?>
								</span>
							<?php else : ?>
								<span>
									<?php
									printf(
										/* translators: 1: used, 2: limit */
										esc_html__( '%1$d / %2$d videos this month', 'unboxing-proof-shield' ),
										$used_videos,
										absint( $video_limit )
									);
									?>
								</span>
								<div class="ups-progress"><div class="ups-progress-bar" style="width:<?php echo esc_attr( $usage_pct ); ?>%"></div></div>
							<?php endif; ?>
						</div>
					</div>

					<section class="ups-card">
						<?php if ( ! empty( $orders_error ) ) : ?>
							<div class="ups-inline-alert is-error" style="margin-bottom:14px">
								<span class="dashicons dashicons-warning"></span>
								<div>
									<strong><?php esc_html_e( 'Could not load orders from cloud backend:', 'unboxing-proof-shield' ); ?></strong>
									<?php echo esc_html( $orders_error ); ?>
								</div>
							</div>
						<?php endif; ?>

						<div class="ups-toolbar">
							<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="ups-filter-form">
								<input type="hidden" name="page" value="unboxing-proof-shield">
								<input type="hidden" name="tab" value="orders">
								<input type="search" name="ups_q" class="ups-input ups-search" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Search order #, customer, email, product...', 'unboxing-proof-shield' ); ?>">
								<select name="ups_status" class="ups-select">
									<option value=""><?php esc_html_e( 'All statuses', 'unboxing-proof-shield' ); ?></option>
									<option value="Video received" <?php selected( $status, 'Video received' ); ?>><?php esc_html_e( 'Video received', 'unboxing-proof-shield' ); ?></option>
									<option value="No video" <?php selected( $status, 'No video' ); ?>><?php esc_html_e( 'No video', 'unboxing-proof-shield' ); ?></option>
									<option value="Claim flagged" <?php selected( $status, 'Claim flagged' ); ?>><?php esc_html_e( 'Claim flagged', 'unboxing-proof-shield' ); ?></option>
								</select>
								<button type="submit" class="ups-btn"><?php esc_html_e( 'Filter', 'unboxing-proof-shield' ); ?></button>
								<?php if ( '' !== $q || '' !== $status ) : ?>
									<a class="ups-btn ups-btn-ghost" href="<?php echo esc_url( add_query_arg( 'tab', 'orders', $base_page ) ); ?>"><?php esc_html_e( 'Reset', 'unboxing-proof-shield' ); ?></a>
								<?php endif; ?>
							</form>
							<div class="ups-actions">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ups-inline-form">
									<?php wp_nonce_field( 'ups_shield_sync_wc' ); ?>
									<input type="hidden" name="action" value="ups_shield_sync_wc">
									<button type="submit" class="ups-btn">
										<span class="dashicons dashicons-update"></span>
										<?php esc_html_e( 'Sync WC Orders', 'unboxing-proof-shield' ); ?>
									</button>
								</form>
								<a class="ups-btn" href="<?php echo esc_url( $bulk_url ); ?>" target="_blank" rel="noopener">
									<span class="dashicons dashicons-printer"></span>
									<?php esc_html_e( 'Bulk QR PDF', 'unboxing-proof-shield' ); ?>
								</a>
								<a class="ups-btn" href="<?php echo esc_url( $export_url ); ?>">
									<span class="dashicons dashicons-download"></span>
									<?php esc_html_e( 'Export CSV', 'unboxing-proof-shield' ); ?>
								</a>
								<button type="button" class="ups-btn ups-btn-primary" onclick="document.getElementById('ups-new-order-modal').showModal()">
									<span class="dashicons dashicons-plus-alt2"></span>
									<?php esc_html_e( 'New Order & QR', 'unboxing-proof-shield' ); ?>
								</button>
							</div>
						</div>

						<div class="ups-table-wrap">
							<table class="ups-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Order', 'unboxing-proof-shield' ); ?></th>
										<th><?php esc_html_e( 'Customer & Product', 'unboxing-proof-shield' ); ?></th>
										<th><?php esc_html_e( 'Status', 'unboxing-proof-shield' ); ?></th>
										<th><?php esc_html_e( 'Proof / Integrity', 'unboxing-proof-shield' ); ?></th>
										<th style="text-align:right"><?php esc_html_e( 'Actions', 'unboxing-proof-shield' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php if ( is_wp_error( $orders ) || empty( $orders['orders'] ) ) : ?>
										<tr>
											<td colspan="5" class="ups-empty-cell">
												<div class="ups-empty-state">
													<span class="dashicons dashicons-media-video"></span>
													<h3><?php esc_html_e( 'No orders synced yet', 'unboxing-proof-shield' ); ?></h3>
													<p>
														<?php
														if ( $local_count > 0 ) {
															printf(
																/* translators: %d: WooCommerce order count */
																esc_html__( 'We found %d existing order(s) in WooCommerce. Click "Sync WC Orders" to import them and generate unique QR links right away.', 'unboxing-proof-shield' ),
																absint( $local_count )
															);
														} else {
															esc_html_e( 'Place a WooCommerce order or create a manual order with "+ New Order & QR" to generate your first unboxing proof link.', 'unboxing-proof-shield' );
														}
														?>
													</p>
													<div class="ups-empty-actions">
														<?php if ( $local_count > 0 ) : ?>
															<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ups-inline-form">
																<?php wp_nonce_field( 'ups_shield_sync_wc' ); ?>
																<input type="hidden" name="action" value="ups_shield_sync_wc">
																<button type="submit" class="ups-btn ups-btn-primary">
																	<span class="dashicons dashicons-update"></span>
																	<?php esc_html_e( 'Sync WooCommerce Orders Now', 'unboxing-proof-shield' ); ?>
																</button>
															</form>
														<?php endif; ?>
														<button type="button" class="ups-btn" onclick="document.getElementById('ups-new-order-modal').showModal()">
															<?php esc_html_e( '+ New Order & QR', 'unboxing-proof-shield' ); ?>
														</button>
													</div>
												</div>
											</td>
										</tr>
									<?php else : ?>
										<?php foreach ( $orders['orders'] as $ord ) : ?>
											<?php
											$cls = 'ups-tag-n';
											if ( 'Video received' === $ord['status'] ) {
												$cls = 'ups-tag-v';
											} elseif ( 'Claim flagged' === $ord['status'] ) {
												$cls = 'ups-tag-f';
											}
											$flag_url   = wp_nonce_url( admin_url( 'admin-post.php?action=ups_shield_flag&order_id=' . rawurlencode( $ord['id'] ) ), 'ups_shield_order_action' );
											$unflag_url = wp_nonce_url( admin_url( 'admin-post.php?action=ups_shield_unflag&order_id=' . rawurlencode( $ord['id'] ) ), 'ups_shield_order_action' );
											$del_url    = wp_nonce_url( admin_url( 'admin-post.php?action=ups_shield_delete_video&order_id=' . rawurlencode( $ord['id'] ) ), 'ups_shield_order_action' );
											$sha_short  = ! empty( $ord['video']['sha256'] ) ? substr( $ord['video']['sha256'], 0, 12 ) . '…' : '';
											$dur        = ! empty( $ord['video']['durationSec'] ) ? absint( $ord['video']['durationSec'] ) . 's' : '';
											?>
											<tr>
												<td>
													<strong>#<?php echo esc_html( $ord['orderNumber'] ); ?></strong>
													<div class="ups-sub"><?php echo esc_html( $ord['orderDate'] . ' · ' . $ord['total'] ); ?></div>
												</td>
												<td>
													<strong><?php echo esc_html( $ord['customerName'] ); ?></strong>
													<div class="ups-sub"><?php echo esc_html( ! empty( $ord['customerEmail'] ) ? $ord['customerEmail'] . ' · ' : '' ); ?><?php echo esc_html( $ord['product'] ); ?></div>
												</td>
												<td>
													<span class="ups-tag <?php echo esc_attr( $cls ); ?>">
														<span class="ups-dot"></span>
														<?php echo esc_html( $ord['status'] ); ?>
													</span>
												</td>
												<td>
													<?php if ( ! empty( $ord['videoUrl'] ) ) : ?>
														<span class="ups-proof-meta"><?php echo esc_html( $dur ? $dur . ' video' : __( 'Video saved', 'unboxing-proof-shield' ) ); ?></span>
														<?php if ( $sha_short ) : ?>
															<div class="ups-sub ups-mono">SHA-256: <?php echo esc_html( $sha_short ); ?></div>
														<?php endif; ?>
													<?php else : ?>
														<span class="ups-muted"><?php esc_html_e( 'Awaiting scan', 'unboxing-proof-shield' ); ?></span>
													<?php endif; ?>
												</td>
												<td>
													<div class="ups-row-actions">
														<?php if ( ! empty( $ord['videoUrl'] ) ) : ?>
															<button type="button" class="ups-btn ups-btn-sm ups-btn-primary" onclick="upsPlayVideo('<?php echo esc_js( $base_url . $ord['videoUrl'] ); ?>','<?php echo esc_js( $ord['orderNumber'] ); ?>','<?php echo esc_js( $ord['video']['sha256'] ?? '' ); ?>')">
																<?php esc_html_e( '▶ Watch', 'unboxing-proof-shield' ); ?>
															</button>
															<a class="ups-btn ups-btn-sm ups-btn-danger" href="<?php echo esc_url( $del_url ); ?>" onclick="return confirm('Permanently delete this video (GDPR)?')"><?php esc_html_e( 'Delete', 'unboxing-proof-shield' ); ?></a>
														<?php endif; ?>
														<?php if ( 'Claim flagged' === $ord['status'] ) : ?>
															<a class="ups-btn ups-btn-sm" href="<?php echo esc_url( $unflag_url ); ?>"><?php esc_html_e( 'Unflag', 'unboxing-proof-shield' ); ?></a>
														<?php else : ?>
															<a class="ups-btn ups-btn-sm" href="<?php echo esc_url( $flag_url ); ?>"><?php esc_html_e( 'Flag', 'unboxing-proof-shield' ); ?></a>
														<?php endif; ?>
														<a class="ups-btn ups-btn-sm" target="_blank" rel="noopener" href="<?php echo esc_url( $base_url . $ord['qrSlipPdfUrl'] ); ?>"><?php esc_html_e( 'QR PDF', 'unboxing-proof-shield' ); ?></a>
														<a class="ups-btn ups-btn-sm" target="_blank" rel="noopener" href="<?php echo esc_url( $ord['uploadUrl'] ); ?>"><?php esc_html_e( 'Upload ↗', 'unboxing-proof-shield' ); ?></a>
														<?php if ( $can_pdf ) : ?>
															<a class="ups-btn ups-btn-sm" target="_blank" rel="noopener" href="<?php echo esc_url( $base_url . $ord['evidencePdfUrl'] ); ?>"><?php esc_html_e( 'Evidence PDF', 'unboxing-proof-shield' ); ?></a>
														<?php endif; ?>
													</div>
												</td>
											</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								</tbody>
							</table>
						</div>
					</section>

					<dialog id="ups-new-order-modal" class="ups-modal">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'ups_shield_new_order' ); ?>
							<input type="hidden" name="action" value="ups_shield_new_order">
							<div class="ups-modal-head">
								<h3><?php esc_html_e( 'Create Order & QR Link', 'unboxing-proof-shield' ); ?></h3>
								<button type="button" class="ups-modal-close" onclick="this.closest('dialog').close()" aria-label="<?php esc_attr_e( 'Close', 'unboxing-proof-shield' ); ?>">&times;</button>
							</div>
							<div class="ups-modal-body">
								<label class="ups-field"><span><?php esc_html_e( 'Order Number *', 'unboxing-proof-shield' ); ?></span><input type="text" name="order_number" class="ups-input" required placeholder="e.g. 10912"></label>
								<label class="ups-field"><span><?php esc_html_e( 'Customer Name', 'unboxing-proof-shield' ); ?></span><input type="text" name="customer_name" class="ups-input" placeholder="Customer name"></label>
								<label class="ups-field"><span><?php esc_html_e( 'Customer Email', 'unboxing-proof-shield' ); ?></span><input type="email" name="customer_email" class="ups-input" placeholder="customer@example.com"></label>
								<div class="ups-field-row">
									<label class="ups-field"><span><?php esc_html_e( 'Product', 'unboxing-proof-shield' ); ?></span><input type="text" name="product" class="ups-input" placeholder="Product name"></label>
									<label class="ups-field"><span><?php esc_html_e( 'Total', 'unboxing-proof-shield' ); ?></span><input type="text" name="total" class="ups-input" value="$0.00"></label>
								</div>
							</div>
							<div class="ups-modal-foot">
								<button type="button" class="ups-btn" onclick="this.closest('dialog').close()"><?php esc_html_e( 'Cancel', 'unboxing-proof-shield' ); ?></button>
								<button type="submit" class="ups-btn ups-btn-primary"><?php esc_html_e( 'Create & Generate QR', 'unboxing-proof-shield' ); ?></button>
							</div>
						</form>
					</dialog>

					<dialog id="ups-video-modal" class="ups-modal ups-modal-lg">
						<div class="ups-modal-head">
							<h3 id="ups-video-title"><?php esc_html_e( 'Unboxing Video Proof', 'unboxing-proof-shield' ); ?></h3>
							<button type="button" class="ups-modal-close" onclick="upsCloseVideo()" aria-label="<?php esc_attr_e( 'Close', 'unboxing-proof-shield' ); ?>">&times;</button>
						</div>
						<div class="ups-modal-body">
							<video id="ups-video-player" controls playsinline style="width:100%;max-height:420px;background:#000;border-radius:10px"></video>
							<p id="ups-video-hash" class="ups-hash"></p>
						</div>
						<div class="ups-modal-foot">
							<button type="button" class="ups-btn ups-btn-primary" onclick="upsCloseVideo()"><?php esc_html_e( 'Close', 'unboxing-proof-shield' ); ?></button>
						</div>
					</dialog>

					<script>
						function upsPlayVideo(url, orderNum, hash) {
							document.getElementById('ups-video-title').textContent = 'Order #' + orderNum + ' — Unboxing Video';
							var v = document.getElementById('ups-video-player');
							v.src = url;
							document.getElementById('ups-video-hash').textContent = hash ? ('SHA-256: ' + hash) : '';
							document.getElementById('ups-video-modal').showModal();
						}
						function upsCloseVideo() {
							var v = document.getElementById('ups-video-player');
							v.pause();
							v.src = '';
							document.getElementById('ups-video-modal').close();
						}
					</script>
				<?php endif; ?>

			<?php elseif ( 'alerts' === $tab ) : ?>
				<section class="ups-card">
					<div class="ups-toolbar">
						<div>
							<h2 class="ups-card-title" style="margin:0"><?php esc_html_e( 'Alerts & Email Notification Log', 'unboxing-proof-shield' ); ?></h2>
							<p class="ups-muted" style="margin:3px 0 0"><?php esc_html_e( 'Track uploaded unboxing videos, flagged claims, and plan quota notifications.', 'unboxing-proof-shield' ); ?></p>
						</div>
						<?php if ( $is_live && $unread_count > 0 ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'ups_shield_read_alerts' ); ?>
								<input type="hidden" name="action" value="ups_shield_read_alerts">
								<button type="submit" class="ups-btn"><?php esc_html_e( 'Mark All Read', 'unboxing-proof-shield' ); ?></button>
							</form>
						<?php endif; ?>
					</div>
					<?php if ( ! $is_live || is_wp_error( $alerts ) || empty( $alerts['notifications'] ) ) : ?>
						<div class="ups-empty-state">
							<span class="dashicons dashicons-bell"></span>
							<h3><?php esc_html_e( 'No alerts yet', 'unboxing-proof-shield' ); ?></h3>
							<p><?php echo esc_html( $is_live ? __( 'Video uploads and flagged claims will appear here automatically.', 'unboxing-proof-shield' ) : __( 'Connect your store first to receive real-time video and dispute alerts.', 'unboxing-proof-shield' ) ); ?></p>
						</div>
					<?php else : ?>
						<div class="ups-alert-list">
							<?php foreach ( $alerts['notifications'] as $n ) : ?>
								<div class="ups-alert-item <?php echo empty( $n['read'] ) ? 'is-unread' : ''; ?>">
									<div class="ups-alert-head">
										<strong><?php echo esc_html( $n['subject'] ); ?></strong>
										<span class="ups-sub"><?php echo esc_html( $n['createdAt'] ); ?></span>
									</div>
									<p><?php echo esc_html( $n['body'] ); ?></p>
								</div>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</section>

			<?php else : ?>
				<div class="ups-grid-2">
					<section class="ups-card">
						<div class="ups-card-eyebrow"><?php esc_html_e( 'Cloud Backend Connection', 'unboxing-proof-shield' ); ?></div>
						<h2 class="ups-card-title"><?php esc_html_e( 'API Connection & Store Status', 'unboxing-proof-shield' ); ?></h2>

						<?php if ( ! $is_live ) : ?>
							<?php if ( is_wp_error( $conn ) && 'no_key' !== $conn->get_error_code() ) : ?>
								<div class="ups-inline-alert is-error" style="margin-bottom:14px">
									<span class="dashicons dashicons-warning"></span>
									<div><strong><?php esc_html_e( 'Connection Error:', 'unboxing-proof-shield' ); ?></strong> <?php echo esc_html( $conn->get_error_message() ); ?></div>
								</div>
							<?php endif; ?>
							<div class="ups-quick-box">
								<strong><?php esc_html_e( 'Quick 1-Click Connection', 'unboxing-proof-shield' ); ?></strong>
								<p class="ups-muted" style="margin:4px 0 10px"><?php esc_html_e( 'Automatically register this WooCommerce site and sync your recent orders.', 'unboxing-proof-shield' ); ?></p>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ups-connect-row">
									<?php wp_nonce_field( 'ups_shield_connect' ); ?>
									<input type="hidden" name="action" value="ups_shield_connect">
									<input type="hidden" name="return_tab" value="settings">
									<input type="url" name="api_base_url" value="<?php echo esc_attr( $base_url ); ?>" class="ups-input" required>
									<button type="submit" class="ups-btn ups-btn-primary"><?php esc_html_e( 'Connect Automatically', 'unboxing-proof-shield' ); ?></button>
								</form>
							</div>
						<?php else : ?>
							<div class="ups-inline-alert is-success" style="margin-bottom:14px">
								<span class="dashicons dashicons-yes-alt"></span>
								<div>
									<strong><?php esc_html_e( 'Store is live and verified.', 'unboxing-proof-shield' ); ?></strong>
									<?php echo esc_html( $store_domain ); ?> · <?php echo esc_html( $plan_name ); ?> Plan
								</div>
							</div>
						<?php endif; ?>

						<form method="post" action="options.php" id="ups-settings-form">
							<?php settings_fields( 'ups_shield_settings_group' ); ?>
							<div class="ups-form-grid">
								<label class="ups-field">
									<span><?php esc_html_e( 'Central Backend API URL', 'unboxing-proof-shield' ); ?></span>
									<input type="url" id="ups_api_base_url" name="ups_shield_settings[api_base_url]" value="<?php echo esc_attr( $s['api_base_url'] ); ?>" class="ups-input">
								</label>
								<label class="ups-field">
									<span><?php esc_html_e( 'Store API Key', 'unboxing-proof-shield' ); ?></span>
									<input type="text" id="ups_api_key" name="ups_shield_settings[api_key]" value="<?php echo esc_attr( $s['api_key'] ); ?>" class="ups-input ups-mono" placeholder="ups_live_...">
								</label>
								<label class="ups-field">
									<span><?php esc_html_e( 'Owner Notification Email', 'unboxing-proof-shield' ); ?></span>
									<input type="email" id="ups_notify_email" name="ups_shield_settings[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>" class="ups-input">
								</label>
								<label class="ups-field">
									<span><?php esc_html_e( 'Brand Color', 'unboxing-proof-shield' ); ?></span>
									<div class="ups-color-row">
										<input type="color" id="ups_brand_color" name="ups_shield_settings[brand_color]" value="<?php echo esc_attr( $s['brand_color'] ); ?>" class="ups-color-input" oninput="document.getElementById('ups-preview-bar').style.background=this.value;document.getElementById('ups-color-hex').textContent=this.value;">
										<code id="ups-color-hex"><?php echo esc_html( $s['brand_color'] ); ?></code>
									</div>
								</label>
								<label class="ups-field">
									<span><?php esc_html_e( 'Custom Text on A6 QR Slip', 'unboxing-proof-shield' ); ?></span>
									<textarea id="ups_slip_text" name="ups_shield_settings[slip_text]" rows="3" class="ups-input" oninput="document.getElementById('ups-preview-slip').textContent=this.value || 'Scan before you open.';"><?php echo esc_textarea( $s['slip_text'] ); ?></textarea>
								</label>
								<label class="ups-field">
									<span><?php esc_html_e( 'Custom Text on Video Upload Page', 'unboxing-proof-shield' ); ?></span>
									<textarea id="ups_page_text" name="ups_shield_settings[page_text]" rows="3" class="ups-input"><?php echo esc_textarea( $s['page_text'] ); ?></textarea>
								</label>
							</div>
							<div class="ups-form-actions">
								<button type="submit" class="ups-btn ups-btn-primary">
									<span class="dashicons dashicons-saved"></span>
									<?php esc_html_e( 'Save & Sync Settings', 'unboxing-proof-shield' ); ?>
								</button>
							</div>
						</form>

						<?php if ( ! empty( $s['api_key'] ) ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ups-disconnect-row">
								<?php wp_nonce_field( 'ups_shield_disconnect' ); ?>
								<input type="hidden" name="action" value="ups_shield_disconnect">
								<button type="submit" class="ups-btn ups-btn-danger ups-btn-sm" onclick="return confirm('Disconnect this store API key from WordPress?')"><?php esc_html_e( 'Disconnect Store', 'unboxing-proof-shield' ); ?></button>
							</form>
						<?php endif; ?>
					</section>

					<section class="ups-card">
						<div class="ups-card-eyebrow"><?php esc_html_e( 'Live Preview', 'unboxing-proof-shield' ); ?></div>
						<h2 class="ups-card-title"><?php esc_html_e( 'A6 QR Slip Preview', 'unboxing-proof-shield' ); ?></h2>
						<p class="ups-muted"><?php esc_html_e( 'How your printable parcel slip looks when customers scan it before unboxing.', 'unboxing-proof-shield' ); ?></p>

						<div class="ups-slip-preview">
							<div id="ups-preview-bar" class="ups-slip-top" style="background:<?php echo esc_attr( $s['brand_color'] ); ?>">
								<strong><?php echo esc_html( get_bloginfo( 'name' ) ?: 'Your Store' ); ?></strong>
								<span><?php esc_html_e( 'Order #10912', 'unboxing-proof-shield' ); ?></span>
							</div>
							<div class="ups-slip-body">
								<div class="ups-slip-qr" aria-hidden="true">
									<svg width="108" height="108" viewBox="0 0 24 24" fill="#0f172a">
										<path d="M3 3h8v8H3V3zm2 2v4h4V5H5zm8-2h8v8h-8V3zm2 2v4h4V5h-4zM3 13h8v8H3v-8zm2 2v4h4v-4H5zm8-2h2v2h-2v-2zm4 0h2v2h-2v-2zm2 2h2v2h-2v-2zm-4 2h2v2h-2v-2zm2 2h2v2h-2v-2zm-4 0h2v2h-2v-2zm4-4h2v2h-2v-2zm2 4h2v2h-2v-2z"/>
									</svg>
								</div>
								<p id="ups-preview-slip" class="ups-slip-msg"><?php echo esc_html( $s['slip_text'] ); ?></p>
								<div class="ups-slip-foot"><?php esc_html_e( 'Protected by Unboxing Proof Shield · GDPR Consent Required', 'unboxing-proof-shield' ); ?></div>
							</div>
						</div>

						<div class="ups-info-list">
							<div><span><?php esc_html_e( 'Plugin Version', 'unboxing-proof-shield' ); ?></span><strong><?php echo esc_html( UPS_SHIELD_VERSION ); ?></strong></div>
							<div><span><?php esc_html_e( 'WooCommerce HPOS', 'unboxing-proof-shield' ); ?></span><strong><?php echo esc_html( $hpos_enabled ? 'Enabled' : 'Legacy CPT' ); ?></strong></div>
							<div><span><?php esc_html_e( 'Video Storage', 'unboxing-proof-shield' ); ?></span><strong><?php esc_html_e( 'Private Cloud (Zero WP disk)', 'unboxing-proof-shield' ); ?></strong></div>
						</div>
					</section>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
