<?php
/**
 * Shared Central Backend API Client for Unboxing Proof Shield (Zero Demo Data).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UPS_Shield_API {

	const DEFAULT_API_URL = 'https://unboxing-proof-shield.onrender.com';

	public static function get_settings() {
		$defaults = array(
			'api_base_url'   => self::DEFAULT_API_URL,
			'api_key'        => '',
			'brand_color'    => '#0b6b53',
			'slip_text'      => 'Scan before you open. Record your unboxing to protect your refund.',
			'page_text'      => 'Record your unboxing to protect your refund.',
			'notify_email'   => get_option( 'admin_email' ),
			'plan_tier'      => 'free',
			'retention_days' => 7,
		);
		$saved = wp_parse_args( get_option( 'ups_shield_settings', array() ), $defaults );
		if ( empty( $saved['api_base_url'] ) || false !== strpos( $saved['api_base_url'], 'localhost:3080' ) ) {
			$saved['api_base_url'] = self::DEFAULT_API_URL;
		}
		return $saved;
	}

	private static function request( $method, $path, $body = null, $raw_response = false, $override_url = null, $override_key = null, $timeout = 30 ) {
		$settings = self::get_settings();
		$base_url = untrailingslashit( esc_url_raw( $override_url ?: $settings['api_base_url'] ) );
		if ( empty( $base_url ) ) {
			$base_url = self::DEFAULT_API_URL;
		}
		$api_key  = sanitize_text_field( null !== $override_key ? $override_key : $settings['api_key'] );
		$args     = array(
			'method'  => $method,
			'timeout' => absint( $timeout ) ?: 30,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'X-UPS-API-Key' => $api_key,
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = wp_remote_request( $base_url . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		if ( $code >= 400 ) {
			$json = json_decode( $raw, true );
			$msg  = ( is_array( $json ) && ! empty( $json['error'] ) ) ? $json['error'] : ( 'HTTP ' . $code );
			return new WP_Error( 'ups_api_http', $msg );
		}
		if ( $raw_response ) {
			return array(
				'body'         => $raw,
				'content_type' => wp_remote_retrieve_header( $response, 'content-type' ),
			);
		}
		$json = json_decode( $raw, true );
		return is_array( $json ) ? $json : array();
	}

	/**
	 * Auto-registers this WooCommerce store on the central backend and returns its Store API Key.
	 */
	public static function connect_store( $override_url = null ) {
		$domain = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( empty( $domain ) ) {
			$domain = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? 'localhost' ) );
		}
		return self::request(
			'POST',
			'/api/stores/connect',
			array(
				'name'       => get_bloginfo( 'name' ) ?: $domain,
				'domain'     => $domain,
				'platform'   => 'woocommerce',
				'ownerEmail' => get_option( 'admin_email' ),
			),
			false,
			$override_url,
			'',
			45
		);
	}

	/**
	 * Verifies API key & retrieves live store/plan status from the Central Backend.
	 */
	public static function verify_connection() {
		return self::request( 'GET', '/api/stores/verify', null, false, null, null, 25 );
	}

	/**
	 * Registers a WooCommerce order on the central backend and returns a unique QR token & URL.
	 */
	public static function sync_order( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_name();
		}
		return self::request(
			'POST',
			'/api/webhooks/woocommerce/order-created',
			array(
				'id'              => $order->get_id(),
				'order_number'    => $order->get_order_number(),
				'customer_name'   => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'customer_email'  => $order->get_billing_email(),
				'product_summary' => implode( ', ', array_slice( $items, 0, 3 ) ),
				'total'           => $order->get_total(),
			)
		);
	}

	/**
	 * Creates a manual order & QR link directly from WordPress Admin.
	 */
	public static function create_order( $data ) {
		return self::request( 'POST', '/api/orders', $data );
	}

	/**
	 * Fetches live orders & videos stored on the Central Backend for this WooCommerce store.
	 */
	public static function get_orders( $params = array() ) {
		$query = '';
		if ( ! empty( $params ) ) {
			$clean = array_filter( $params );
			if ( ! empty( $clean ) ) {
				$query = '?' . http_build_query( $clean );
			}
		}
		return self::request( 'GET', '/api/orders' . $query );
	}

	/**
	 * Fetches notifications / email alerts log for this store.
	 */
	public static function get_notifications() {
		return self::request( 'GET', '/api/notifications' );
	}

	/**
	 * Marks all notifications as read.
	 */
	public static function mark_notifications_read() {
		return self::request( 'POST', '/api/notifications/read-all' );
	}

	/**
	 * Downloads Export CSV directly via authenticated X-UPS-API-Key header.
	 */
	public static function export_csv() {
		return self::request( 'GET', '/api/orders/export/csv', null, true );
	}

	/**
	 * Downloads Bulk A6 QR Slips PDF directly via authenticated X-UPS-API-Key header.
	 */
	public static function bulk_qr_pdf() {
		return self::request( 'GET', '/api/orders/bulk-qr-slips.pdf', null, true );
	}

	/**
	 * Syncs branding settings to the Central Backend.
	 */
	public static function push_settings( $settings, $override_url = null, $override_key = null ) {
		return self::request(
			'PUT',
			'/api/store/settings',
			array(
				'name'       => get_bloginfo( 'name' ),
				'brandColor' => $settings['brand_color'],
				'slipText'   => $settings['slip_text'],
				'pageText'   => $settings['page_text'],
				'ownerEmail' => $settings['notify_email'],
				'domain'     => wp_parse_url( home_url(), PHP_URL_HOST ),
			),
			false,
			$override_url,
			$override_key
		);
	}

	public static function flag_claim( $remote_order_id, $reason = 'No unboxing proof submitted' ) {
		return self::request(
			'POST',
			'/api/orders/' . rawurlencode( $remote_order_id ) . '/flag',
			array( 'reason' => sanitize_text_field( $reason ) )
		);
	}

	public static function unflag_claim( $remote_order_id ) {
		return self::request(
			'POST',
			'/api/orders/' . rawurlencode( $remote_order_id ) . '/unflag'
		);
	}

	public static function delete_video( $remote_order_id ) {
		return self::request(
			'DELETE',
			'/api/orders/' . rawurlencode( $remote_order_id ) . '/video'
		);
	}
}
