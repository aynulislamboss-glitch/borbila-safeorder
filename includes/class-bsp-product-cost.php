<?php
/**
 * Product cost fields.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds cost fields to WooCommerce products and variations.
 */
class BSP_Product_Cost {

	const PRODUCT_COST  = '_borbila_product_cost';
	const PACKAGING     = '_borbila_packaging_cost';
	const COURIER       = '_borbila_courier_charge';
	const RETURN_LOSS   = '_borbila_return_loss';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'render_product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_fields' ) );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'render_variation_fields' ), 20, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_fields' ), 20, 2 );
	}

	/**
	 * Renders simple/variable product cost fields.
	 *
	 * @return void
	 */
	public function render_product_fields() {
		echo '<div class="options_group">';
		echo '<p class="form-field"><strong>' . esc_html__( 'Borbila Profit Calculator', 'borbila-safeorder' ) . '</strong></p>';
		$this->render_number_input( self::PRODUCT_COST, __( 'Product cost', 'borbila-safeorder' ) );
		$this->render_number_input( self::PACKAGING, __( 'Packaging cost', 'borbila-safeorder' ) );
		$this->render_number_input( self::COURIER, __( 'Default courier charge', 'borbila-safeorder' ) );
		$this->render_number_input( self::RETURN_LOSS, __( 'Return loss amount', 'borbila-safeorder' ) );
		echo '</div>';
	}

	/**
	 * Saves simple/variable product cost fields.
	 *
	 * @param WC_Product $product Product.
	 * @return void
	 */
	public function save_product_fields( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		foreach ( self::meta_keys() as $key ) {
			$value = isset( $_POST[ $key ] ) ? wc_format_decimal( wp_unslash( $_POST[ $key ] ) ) : '';
			$product->update_meta_data( $key, $value );
		}
	}

	/**
	 * Renders variation-level cost fields.
	 *
	 * @param int     $loop           Loop index.
	 * @param array   $variation_data Variation data.
	 * @param WP_Post $variation      Variation post.
	 * @return void
	 */
	public function render_variation_fields( $loop, $variation_data, $variation ) {
		$variation_id = absint( $variation->ID );
		$fields       = array(
			self::PRODUCT_COST => __( 'Product cost', 'borbila-safeorder' ),
			self::PACKAGING    => __( 'Packaging cost', 'borbila-safeorder' ),
			self::COURIER      => __( 'Courier charge', 'borbila-safeorder' ),
			self::RETURN_LOSS  => __( 'Return loss', 'borbila-safeorder' ),
		);

		echo '<div class="form-row form-row-full bos-variation-costs">';
		echo '<p><strong>' . esc_html__( 'Borbila Profit Calculator', 'borbila-safeorder' ) . '</strong></p>';

		foreach ( $fields as $key => $label ) {
			woocommerce_wp_text_input(
				array(
					'id'                => 'variable_' . str_replace( '_borbila_', 'borbila_', $key ) . '[' . $variation_id . ']',
					'name'              => 'variable_' . str_replace( '_borbila_', 'borbila_', $key ) . '[' . $variation_id . ']',
					'value'             => get_post_meta( $variation_id, $key, true ),
					'label'             => $label,
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
					'wrapper_class'     => 'form-row form-row-first',
				)
			);
		}

		echo '</div>';
	}

	/**
	 * Saves variation-level fields.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $loop         Loop index.
	 * @return void
	 */
	public function save_variation_fields( $variation_id, $loop ) {
		$map = array(
			self::PRODUCT_COST => 'variable_borbila_product_cost',
			self::PACKAGING    => 'variable_borbila_packaging_cost',
			self::COURIER      => 'variable_borbila_courier_charge',
			self::RETURN_LOSS  => 'variable_borbila_return_loss',
		);

		foreach ( $map as $meta_key => $field_name ) {
			if ( isset( $_POST[ $field_name ][ $variation_id ] ) ) {
				update_post_meta( $variation_id, $meta_key, wc_format_decimal( wp_unslash( $_POST[ $field_name ][ $variation_id ] ) ) );
			}
		}
	}

	/**
	 * Gets costs for product or variation, falling back to parent product.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array
	 */
	public static function get_costs_for_product( $product_id ) {
		$product_id = absint( $product_id );
		$product    = wc_get_product( $product_id );
		$parent_id  = $product && $product->is_type( 'variation' ) ? absint( $product->get_parent_id() ) : 0;
		$data       = array();

		foreach ( self::meta_keys() as $key ) {
			$value = get_post_meta( $product_id, $key, true );

			if ( '' === $value && $parent_id ) {
				$value = get_post_meta( $parent_id, $key, true );
			}

			$data[ str_replace( '_borbila_', '', $key ) ] = (float) wc_format_decimal( $value );
		}

		return array(
			'product_cost'   => isset( $data['product_cost'] ) ? $data['product_cost'] : 0,
			'packaging_cost' => isset( $data['packaging_cost'] ) ? $data['packaging_cost'] : 0,
			'courier_charge' => isset( $data['courier_charge'] ) ? $data['courier_charge'] : 0,
			'return_loss'    => isset( $data['return_loss'] ) ? $data['return_loss'] : 0,
		);
	}

	/**
	 * Meta keys list.
	 *
	 * @return array
	 */
	public static function meta_keys() {
		return array( self::PRODUCT_COST, self::PACKAGING, self::COURIER, self::RETURN_LOSS );
	}

	/**
	 * Renders WooCommerce number input.
	 *
	 * @param string $id    Field ID.
	 * @param string $label Field label.
	 * @return void
	 */
	private function render_number_input( $id, $label ) {
		woocommerce_wp_text_input(
			array(
				'id'                => $id,
				'label'             => $label,
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '0.01',
					'min'  => '0',
				),
			)
		);
	}
}
