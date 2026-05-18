<?php
/**
 * WooCommerce cart snapshot helpers.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates compact JSON snapshots of cart contents.
 */
class BOS_Cart_Snapshot {

	/**
	 * Gets current cart snapshot.
	 *
	 * @return array
	 */
	public static function get_current() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}

		$items = array();

		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			$product = isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product ? $cart_item['data'] : null;

			if ( ! $product ) {
				continue;
			}

			$items[] = array(
				'key'          => sanitize_key( $cart_item_key ),
				'product_id'   => isset( $cart_item['product_id'] ) ? absint( $cart_item['product_id'] ) : 0,
				'variation_id' => isset( $cart_item['variation_id'] ) ? absint( $cart_item['variation_id'] ) : 0,
				'name'         => wp_strip_all_tags( $product->get_name() ),
				'quantity'     => isset( $cart_item['quantity'] ) ? absint( $cart_item['quantity'] ) : 0,
				'line_total'   => isset( $cart_item['line_total'] ) ? (float) $cart_item['line_total'] : 0,
				'line_subtotal'=> isset( $cart_item['line_subtotal'] ) ? (float) $cart_item['line_subtotal'] : 0,
			);
		}

		return array(
			'items' => $items,
			'total' => self::get_current_total(),
		);
	}

	/**
	 * Gets current cart total as a number.
	 *
	 * @return float
	 */
	public static function get_current_total() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}

		return (float) wc_format_decimal( WC()->cart->get_total( 'edit' ) );
	}

	/**
	 * Encodes cart snapshot data.
	 *
	 * @param array $snapshot Snapshot data.
	 * @return string
	 */
	public static function encode( $snapshot ) {
		$json = wp_json_encode( $snapshot );

		return false === $json ? '{}' : $json;
	}

	/**
	 * Decodes stored cart JSON.
	 *
	 * @param string $json JSON.
	 * @return array
	 */
	public static function decode( $json ) {
		$data = json_decode( (string) $json, true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Gets a readable items string.
	 *
	 * @param string $json Stored cart JSON.
	 * @return string
	 */
	public static function format_items( $json ) {
		$data  = self::decode( $json );
		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
		$names = array();

		foreach ( $items as $item ) {
			$name     = isset( $item['name'] ) ? sanitize_text_field( $item['name'] ) : '';
			$quantity = isset( $item['quantity'] ) ? absint( $item['quantity'] ) : 0;

			if ( $name ) {
				$names[] = sprintf(
					'%1$s x %2$d',
					$name,
					$quantity
				);
			}
		}

		return implode( ', ', $names );
	}
}
