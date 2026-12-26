<?php
/**
 * WooCommerce HPOS-compatible Order Hooks, Columns, Sync & Metaboxes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UPS_Shield_Orders {

	public static function init() {
		// Generate QR token when an order is created.
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'handle_new_order' ), 20, 1 );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'handle_new_order' ), 20, 1 );

		// Order list columns (both HPOS and legacy CPT).
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_order_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'render_order_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_order_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_legacy_order_column' ), 10, 2 );

		// Order Edit Metabox (HPOS compatible).
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_metabox' ) );

		// Inject QR reminder in WooCommerce order emails.
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'add_qr_to_email' ), 10, 4 );
	}

	public static function is_hpos_enabled() {
		return class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
			&& wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled();
	}

	/**
	 * Syncs a single WC_Order to the central backend and saves its remote metadata.
	 *
	 * @param WC_Order $order WooCommerce order object.
	 * @return true|WP_Error
	 */
	public static function sync_single_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'invalid_order', __( 'Invalid WooCommerce order.', 'unboxing-proof-shield' ) );
		}
		$result = UPS_Shield_API::sync_order( $order );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! empty( $result['order_id'] ) ) {
			$order->update_meta_data( '_ups_remote_order_id', sanitize_text_field( $result['order_id'] ) );
		}
		if ( ! empty( $result['token'] ) ) {
			$order->update_meta_data( '_ups_token', sanitize_text_field( $result['token'] ) );
		}
		if ( ! empty( $result['upload_url'] ) ) {
			$order->update_meta_data( '_ups_upload_url', esc_url_raw( $result['upload_url'] ) );
		}
		if ( ! $order->get_meta( '_ups_status' ) ) {
			$order->update_meta_data( '_ups_status', 'No video' );
		}
		$order->save();
		return true;
	}

	/**
	 * Batch-syncs recent existing WooCommerce orders to the central backend
	 * and pulls live video/flag statuses back to WooCommerce order meta.
	 *
	 * @param int $limit Maximum number of recent orders to inspect.
	 * @return array{synced:int, skipped:int, updated:int, failed:int, error:string}
	 */
	public static function sync_existing_orders( $limit = 30 ) {
		$summary = array(
			'synced'  => 0,
			'skipped' => 0,
			'updated' => 0,
			'failed'  => 0,
			'error'   => '',
		);

		if ( ! function_exists( 'wc_get_orders' ) ) {
			$summary['error'] = __( 'WooCommerce is not active.', 'unboxing-proof-shield' );
			return $summary;
		}

		$wc_orders = wc_get_orders(
			array(
				'limit'   => absint( $limit ),
				'orderby' => 'date',
				'order'   => 'DESC',
				'type'    => 'shop_order',
			)
		);

		if ( is_array( $wc_orders ) ) {
			foreach ( $wc_orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				if ( $order->get_meta( '_ups_remote_order_id' ) ) {
					$summary['skipped']++;
					continue;
				}
				$res = self::sync_single_order( $order );
				if ( is_wp_error( $res ) ) {
					$summary['failed']++;
					if ( empty( $summary['error'] ) ) {
						$summary['error'] = $res->get_error_message();
					}
				} else {
					$summary['synced']++;
				}
			}
		}

		// Pull latest statuses from backend back into local WooCommerce order meta.
		$remote = UPS_Shield_API::get_orders();
		if ( ! is_wp_error( $remote ) && ! empty( $remote['orders'] ) && is_array( $remote['orders'] ) ) {
			$status_map = array();
			foreach ( $remote['orders'] as $ro ) {
				if ( ! empty( $ro['orderNumber'] ) ) {
					$status_map[ (string) $ro['orderNumber'] ] = $ro;
				}
			}
			if ( is_array( $wc_orders ) ) {
				foreach ( $wc_orders as $order ) {
					if ( ! $order instanceof WC_Order ) {
						continue;
					}
					$num = (string) $order->get_order_number();
					if ( isset( $status_map[ $num ] ) ) {
						$ro      = $status_map[ $num ];
						$changed = false;
						if ( ! empty( $ro['status'] ) && $order->get_meta( '_ups_status' ) !== $ro['status'] ) {
							$order->update_meta_data( '_ups_status', sanitize_text_field( $ro['status'] ) );
							$changed = true;
						}
						if ( ! empty( $ro['id'] ) && $order->get_meta( '_ups_remote_order_id' ) !== $ro['id'] ) {
							$order->update_meta_data( '_ups_remote_order_id', sanitize_text_field( $ro['id'] ) );
							$changed = true;
						}
						if ( ! empty( $ro['uploadUrl'] ) && $order->get_meta( '_ups_upload_url' ) !== $ro['uploadUrl'] ) {
							$order->update_meta_data( '_ups_upload_url', esc_url_raw( $ro['uploadUrl'] ) );
							$changed = true;
						}
						if ( $changed ) {
							$order->save();
							$summary['updated']++;
						}
					}
				}
			}
		}

		return $summary;
	}

	public static function handle_new_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( $order->get_meta( '_ups_remote_order_id' ) ) {
			return;
		}

		$settings = UPS_Shield_API::get_settings();
		if ( ! empty( $settings['api_key'] ) ) {
			$result = self::sync_single_order( $order );
			if ( true === $result ) {
				return;
			}
		}

		// Fallback local token so the order still displays a unique link if backend is offline.
		if ( ! $order->get_meta( '_ups_token' ) ) {
			$fallback_token = 'wc-' . $order->get_order_number() . '-' . wp_generate_password( 10, false, false );
			$order->update_meta_data( '_ups_token', $fallback_token );
			$order->update_meta_data( '_ups_status', 'No video' );
			$order->save();
		}
	}

	public static function add_order_column( $columns ) {
		$columns['ups_proof_status'] = __( 'Unboxing Proof', 'unboxing-proof-shield' );
		return $columns;
	}

	public static function render_legacy_order_column( $column, $post_id ) {
		if ( 'ups_proof_status' === $column ) {
			self::render_order_column( $column, wc_get_order( $post_id ) );
		}
	}

	public static function render_order_column( $column, $order ) {
		if ( 'ups_proof_status' !== $column || ! $order ) {
			return;
		}
		$status = $order->get_meta( '_ups_status' ) ?: 'No video';
		$class  = 'ups-tag-n';
		if ( 'Video received' === $status ) {
			$class = 'ups-tag-v';
		} elseif ( 'Claim flagged' === $status ) {
			$class = 'ups-tag-f';
		}
		printf( '<span class="ups-tag %s"><span class="ups-dot"></span>%s</span>', esc_attr( $class ), esc_html( $status ) );
	}

	public static function register_metabox() {
		$screen = self::is_hpos_enabled() ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box(
			'ups_shield_order_box',
			__( 'Unboxing Proof Shield', 'unboxing-proof-shield' ),
			array( __CLASS__, 'render_metabox' ),
			$screen,
			'side',
			'high'
		);
	}

	public static function render_metabox( $post_or_order ) {
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}

		$settings   = UPS_Shield_API::get_settings();
		$base_url   = untrailingslashit( esc_url_raw( $settings['api_base_url'] ) );
		$upload_url = $order->get_meta( '_ups_upload_url' );
		$remote_id  = $order->get_meta( '_ups_remote_order_id' );

		echo '<div class="ups-metabox">';
		echo '<p><strong>' . esc_html__( 'Proof Status:', 'unboxing-proof-shield' ) . '</strong><br>';
		self::render_order_column( 'ups_proof_status', $order );
		echo '</p>';

		if ( $remote_id ) {
			$pdf_url = $base_url . '/api/orders/' . rawurlencode( $remote_id ) . '/qr-slip.pdf';
			echo '<p><a class="button button-primary" target="_blank" href="' . esc_url( $pdf_url ) . '">' . esc_html__( 'Print A6 QR Slip (PDF)', 'unboxing-proof-shield' ) . '</a></p>';
		}
		if ( $upload_url ) {
			echo '<p><a class="button" target="_blank" href="' . esc_url( $upload_url ) . '">' . esc_html__( 'Open Customer Upload Page', 'unboxing-proof-shield' ) . '</a></p>';
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=unboxing-proof-shield&tab=orders' ) ) . '">' . esc_html__( 'Manage All Orders & Videos →', 'unboxing-proof-shield' ) . '</a></p>';
		echo '</div>';
	}

	public static function add_qr_to_email( $order, $sent_to_admin, $plain_text, $email ) {
		if ( $sent_to_admin ) {
			return;
		}
		$upload_url = $order->get_meta( '_ups_upload_url' );
		if ( ! $upload_url ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Protect your order! Record a quick unboxing video before opening your parcel: ', 'unboxing-proof-shield' ) . esc_url( $upload_url ) . "\n";
		} else {
			echo '<div style="margin:20px 0;padding:16px;border:1px solid #d1e7dd;background:#e8f3ef;border-radius:10px;text-align:center">';
			echo '<strong style="color:#0b6b53;display:block;margin-bottom:6px">' . esc_html__( 'Unboxing Proof Shield', 'unboxing-proof-shield' ) . '</strong>';
			echo '<p style="margin:0 0 10px;font-size:13px">' . esc_html__( 'Record a quick 60-second video before opening your parcel to protect your refund.', 'unboxing-proof-shield' ) . '</p>';
			echo '<a href="' . esc_url( $upload_url ) . '" style="display:inline-block;padding:10px 18px;background:#0b6b53;color:#fff;text-decoration:none;border-radius:8px;font-weight:600">' . esc_html__( 'Record Unboxing Video', 'unboxing-proof-shield' ) . '</a>';
			echo '</div>';
		}
	}
}
