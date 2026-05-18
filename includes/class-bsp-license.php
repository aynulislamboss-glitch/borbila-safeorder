<?php
/**
 * License-ready placeholder.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Future license module shell.
 *
 * No API requests are made in this version, and no feature is restricted by license state.
 */
class BSP_License {

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'borbila_safeorder_license_status', array( $this, 'get_status' ) );
	}

	/**
	 * Returns inactive placeholder status.
	 *
	 * @return array
	 */
	public function get_status() {
		return array(
			'active'  => false,
			'message' => __( 'License system is not active in this version.', 'borbila-safeorder' ),
		);
	}
}
