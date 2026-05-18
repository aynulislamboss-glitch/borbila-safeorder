<?php
/**
 * Courier ratio API helper.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fetches and normalizes courier ratio data.
 */
class BSP_Courier_Ratio {

	/**
	 * Gets courier ratio by phone.
	 *
	 * @param string $raw_phone Raw phone.
	 * @return array|WP_Error
	 */
	public static function get_result( $raw_phone, $args = array() ) {
		$phone = BOS_Fraud::normalize_phone( $raw_phone );

		if ( ! $phone ) {
			return new WP_Error( 'bsp_invalid_ratio_phone', __( 'Enter a valid Bangladesh phone number.', 'borbila-safeorder' ) );
		}

		$args = wp_parse_args(
			$args,
			array(
				'timeout' => 45,
				'retry'   => true,
			)
		);

		$config   = self::get_config();
		$base_url = $config['base_url'];
		$endpoint = $config['endpoint'];
		$api_key  = $config['api_key'];

		if ( '' === $base_url || '' === $api_key ) {
			return new WP_Error( 'bsp_courier_api_missing', __( 'Add your Courier API key before checking courier ratio.', 'borbila-safeorder' ) );
		}

		$cache_key = 'bsp_courier_ratio_' . md5( $base_url . $endpoint . '|' . md5( $api_key ) . '|' . $phone );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = self::request( $base_url, $endpoint, $api_key, $phone, absint( $args['timeout'] ) );

		if ( is_wp_error( $response ) && ! empty( $args['retry'] ) ) {
			$response = self::request( $base_url, $endpoint, $api_key, $phone, absint( $args['timeout'] ) );
		}

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_courier_api_request_failed', self::get_error_message( $response ) );
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'bsp_courier_api_invalid_json', __( 'Courier API returned an invalid response.', 'borbila-safeorder' ) );
		}

		if ( $code < 200 || $code >= 300 ) {
			$message = ! empty( $data['message'] ) ? sanitize_text_field( $data['message'] ) : __( 'Courier API request failed.', 'borbila-safeorder' );

			return new WP_Error( 'bsp_courier_api_error', $message );
		}

		$result = self::normalize_payload( $phone, $data );
		set_transient( $cache_key, $result, 10 * MINUTE_IN_SECONDS );

		return $result;
	}

	/**
	 * Gets compact stats from a result.
	 *
	 * @param array $result Result.
	 * @return array
	 */
	public static function compact_stats( $result ) {
		$summary = isset( $result['summary'] ) && is_array( $result['summary'] ) ? $result['summary'] : array();
		$total   = isset( $summary['total'] ) ? (float) $summary['total'] : 0;
		$success = isset( $summary['delivered'] ) ? (float) $summary['delivered'] : 0;
		$cancel  = isset( $summary['cancelled'] ) ? (float) $summary['cancelled'] : 0;
		$rate    = $total > 0 ? round( $success / $total * 100, 1 ) : ( isset( $summary['success_ratio'] ) ? (float) $summary['success_ratio'] : 0 );

		return array(
			'total'   => $total,
			'success' => $success,
			'cancel'  => $cancel,
			'rate'    => max( 0, min( 100, $rate ) ),
		);
	}

	/**
	 * Gets private courier API config.
	 *
	 * @return array
	 */
	private static function get_config() {
		$defaults = array(
			'base_url' => 'https://api.bdcourier.com',
			'endpoint' => '/courier-check',
			'api_key'  => '',
		);
		$settings = class_exists( 'BOS_Settings' ) ? BOS_Settings::get_settings() : array();
		$user_key = ! empty( $settings['courier_api_key'] ) ? sanitize_text_field( $settings['courier_api_key'] ) : '';

		$config = array(
			'base_url'      => $defaults['base_url'],
			'endpoint'      => $defaults['endpoint'],
			'api_key'       => $user_key,
			'using_builtin' => false,
		);

		/**
		 * Filters courier API config.
		 *
		 * Return keys: base_url, endpoint, api_key.
		 */
		$config = (array) apply_filters( 'borbila_safeorder_courier_api_config', $config );

		return array(
			'base_url'      => ! empty( $config['base_url'] ) ? untrailingslashit( esc_url_raw( $config['base_url'] ) ) : '',
			'endpoint'      => ! empty( $config['endpoint'] ) ? '/' . ltrim( sanitize_text_field( $config['endpoint'] ), '/' ) : '/courier-check',
			'api_key'       => ! empty( $config['api_key'] ) ? sanitize_text_field( $config['api_key'] ) : '',
			'using_builtin' => false,
		);
	}

	/**
	 * Performs one courier API request.
	 *
	 * @param string $base_url API base URL.
	 * @param string $endpoint API endpoint.
	 * @param string $api_key  API key.
	 * @param string $phone    Phone.
	 * @return array|WP_Error
	 */
	private static function request( $base_url, $endpoint, $api_key, $phone, $timeout = 45 ) {
		return wp_remote_post(
			esc_url_raw( $base_url . $endpoint ),
			array(
				'timeout'     => max( 8, absint( $timeout ) ),
				'redirection' => 2,
				'headers'     => array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'        => wp_json_encode(
					array(
						'phone' => $phone,
					)
				),
			)
		);
	}

	/**
	 * Converts transport errors to clean admin messages.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 */
	private static function get_error_message( $error ) {
		$message = $error->get_error_message();

		if ( false !== stripos( $message, 'cURL error 28' ) || false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' ) ) {
			return __( 'Courier server response time too long. Please try again after a moment.', 'borbila-safeorder' );
		}

		if ( false !== stripos( $message, 'SSL' ) ) {
			return __( 'Courier server SSL connection failed temporarily. Please try again.', 'borbila-safeorder' );
		}

		return sprintf(
			/* translators: %s: transport error message. */
			__( 'Courier API connection failed: %s', 'borbila-safeorder' ),
			$message
		);
	}

	/**
	 * Normalizes courier API response so UI can show all courier data safely.
	 *
	 * @param string $phone   Phone.
	 * @param array  $payload API payload.
	 * @return array
	 */
	private static function normalize_payload( $phone, $payload ) {
		$container = $payload;

		foreach ( array( 'couriers', 'data', 'result', 'results' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				$container = $payload[ $key ];
				break;
			}
		}

		foreach ( array( 'couriers', 'courier_data', 'courierData' ) as $key ) {
			if ( ! empty( $container[ $key ] ) && is_array( $container[ $key ] ) ) {
				$container = $container[ $key ];
				break;
			}
		}

		$couriers = array();
		$skip     = array( 'summary', 'report', 'reports', 'phone', 'status', 'message' );

		foreach ( $container as $key => $row ) {
			if ( in_array( sanitize_key( $key ), $skip, true ) || ! is_array( $row ) ) {
				continue;
			}

			$couriers[] = self::normalize_courier_row( $key, $row );
		}

		$summary = self::normalize_summary( $payload, $container, $couriers );
		$risk    = self::normalize_risk( $payload, $summary );

		return array(
			'value'    => $phone,
			'summary'  => $summary,
			'risk'     => $risk,
			'couriers' => $couriers,
			'payload'  => $payload,
		);
	}

	/**
	 * Normalizes a courier row.
	 *
	 * @param string $key Courier key.
	 * @param array  $row API row.
	 * @return array
	 */
	private static function normalize_courier_row( $key, $row ) {
		$name          = ! empty( $row['name'] ) ? sanitize_text_field( $row['name'] ) : ucwords( str_replace( array( '_', '-' ), ' ', sanitize_key( $key ) ) );
		$logo          = ! empty( $row['logo'] ) ? esc_url_raw( $row['logo'] ) : '';
		$total         = self::first_numeric_value( $row, self::metric_keys( 'total' ) );
		$delivered     = self::first_numeric_value( $row, self::metric_keys( 'delivered' ) );
		$cancelled     = self::first_numeric_value( $row, self::metric_keys( 'cancelled' ) );
		$success_ratio = self::first_numeric_value( $row, self::metric_keys( 'success_ratio' ) );
		$cancel_ratio  = self::first_numeric_value( $row, self::metric_keys( 'cancel_ratio' ) );

		if ( $total > 0 && 0 === (float) $delivered && $success_ratio > 0 ) {
			$delivered = round( $total * $success_ratio / 100 );
		}

		if ( $total > 0 && 0 === (float) $cancelled && $cancel_ratio > 0 ) {
			$cancelled = round( $total * $cancel_ratio / 100 );
		}

		if ( $total > 0 && 0 === (float) $success_ratio && $delivered > 0 ) {
			$success_ratio = round( $delivered / $total * 100, 2 );
		}

		if ( $total > 0 && 0 === (float) $cancel_ratio && $cancelled > 0 ) {
			$cancel_ratio = round( $cancelled / $total * 100, 2 );
		}

		return array(
			'key'           => sanitize_key( $key ),
			'name'          => $name,
			'logo'          => $logo,
			'total'         => $total,
			'delivered'     => $delivered,
			'cancelled'     => $cancelled,
			'success_ratio' => $success_ratio,
			'cancel_ratio'  => $cancel_ratio,
			'raw'           => $row,
		);
	}

	/**
	 * Normalizes response summary.
	 *
	 * @param array $payload   Full payload.
	 * @param array $container Courier container.
	 * @param array $couriers  Normalized couriers.
	 * @return array
	 */
	private static function normalize_summary( $payload, $container, $couriers ) {
		$summary_source = array();

		foreach ( array( 'summary', 'report', 'reports' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				$summary_source = $payload[ $key ];
				break;
			}
			if ( ! empty( $container[ $key ] ) && is_array( $container[ $key ] ) ) {
				$summary_source = $container[ $key ];
				break;
			}
		}

		$total     = self::first_numeric_value( $summary_source, self::metric_keys( 'total' ) );
		$delivered = self::first_numeric_value( $summary_source, self::metric_keys( 'delivered' ) );
		$cancelled = self::first_numeric_value( $summary_source, self::metric_keys( 'cancelled' ) );

		if ( ! empty( $couriers ) ) {
			$courier_total     = 0;
			$courier_delivered = 0;
			$courier_cancelled = 0;

			foreach ( $couriers as $courier ) {
				$courier_total     += (float) $courier['total'];
				$courier_delivered += (float) $courier['delivered'];
				$courier_cancelled += (float) $courier['cancelled'];
			}

			if ( 0 === (float) $total ) {
				$total = $courier_total;
			}

			if ( 0 === (float) $delivered && $courier_delivered > 0 ) {
				$delivered = $courier_delivered;
			}

			if ( 0 === (float) $cancelled && $courier_cancelled > 0 ) {
				$cancelled = $courier_cancelled;
			}
		}

		$success_ratio = self::first_numeric_value( $summary_source, self::metric_keys( 'success_ratio' ) );
		$cancel_ratio  = self::first_numeric_value( $summary_source, self::metric_keys( 'cancel_ratio' ) );

		if ( $total > 0 ) {
			$success_ratio = $success_ratio > 0 ? $success_ratio : round( $delivered / $total * 100, 2 );
			$cancel_ratio  = $cancel_ratio > 0 ? $cancel_ratio : round( $cancelled / $total * 100, 2 );
		}

		return array(
			'total'         => $total,
			'delivered'     => $delivered,
			'cancelled'     => $cancelled,
			'success_ratio' => $success_ratio,
			'cancel_ratio'  => $cancel_ratio,
		);
	}

	/**
	 * Normalizes risk/report data.
	 *
	 * @param array $payload API payload.
	 * @param array $summary Summary.
	 * @return array
	 */
	private static function normalize_risk( $payload, $summary ) {
		$report = array();

		foreach ( array( 'report', 'reports' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				$report = $payload[ $key ];
				break;
			}
		}

		$risk_text = '';
		foreach ( array( 'risk', 'risk_level', 'level', 'overall_type' ) as $key ) {
			if ( ! empty( $report[ $key ] ) && ! is_array( $report[ $key ] ) ) {
				$risk_text = sanitize_text_field( $report[ $key ] );
				break;
			}
		}

		$level = 'neutral';
		$label = $risk_text ? ucwords( str_replace( array( '_', '-' ), ' ', $risk_text ) ) : __( 'No Data', 'borbila-safeorder' );

		if ( false !== stripos( $risk_text, 'high' ) || (float) $summary['cancel_ratio'] >= 50 ) {
			$level = 'high';
			$label = __( 'High Risk', 'borbila-safeorder' );
		} elseif ( false !== stripos( $risk_text, 'medium' ) || (float) $summary['cancel_ratio'] >= 25 ) {
			$level = 'medium';
			$label = __( 'Medium Risk', 'borbila-safeorder' );
		} elseif ( false !== stripos( $risk_text, 'low' ) || (float) $summary['total'] > 0 ) {
			$level = 'low';
			$label = __( 'Low Risk', 'borbila-safeorder' );
		}

		return array(
			'label'  => $label,
			'level'  => $level,
			'report' => $report,
		);
	}

	/**
	 * Gets known API key aliases for courier metrics.
	 *
	 * @param string $metric Metric name.
	 * @return array
	 */
	private static function metric_keys( $metric ) {
		$keys = array(
			'total'         => array( 'total_parcel', 'total_parcels', 'totalParcel', 'totalParcels', 'total_order', 'total_orders', 'totalOrder', 'totalOrders', 'total_count', 'totalCount', 'parcel_count', 'parcelCount', 'orders', 'parcels', 'total' ),
			'delivered'     => array( 'success_parcel', 'success_parcels', 'successParcel', 'successParcels', 'successful_parcel', 'successful_parcels', 'successfulParcel', 'successfulParcels', 'total_success_parcel', 'total_success_parcels', 'totalSuccessParcel', 'totalSuccessParcels', 'total_successful_parcel', 'total_successful_parcels', 'totalSuccessfulParcel', 'totalSuccessfulParcels', 'total_delivered', 'total_delivery', 'totalDelivered', 'totalDelivery', 'delivered_parcel', 'delivered_parcels', 'deliveredParcel', 'deliveredParcels', 'delivered_count', 'deliveredCount', 'success_count', 'successCount', 'successful_count', 'successfulCount', 'successful', 'delivered', 'delivery', 'success', 'total_success', 'totalSuccess' ),
			'cancelled'     => array( 'cancel_parcel', 'cancel_parcels', 'cancelParcel', 'cancelParcels', 'cancelled_parcel', 'cancelled_parcels', 'cancelledParcel', 'cancelledParcels', 'canceled_parcel', 'canceled_parcels', 'canceledParcel', 'canceledParcels', 'total_cancelled_parcel', 'total_cancelled_parcels', 'totalCancelledParcel', 'totalCancelledParcels', 'total_cancel_parcel', 'total_cancel_parcels', 'totalCancelParcel', 'totalCancelParcels', 'total_cancelled', 'total_cancel', 'totalCancelled', 'totalCancel', 'cancelled_count', 'cancelledCount', 'cancel_count', 'cancelCount', 'failed_parcel', 'failed_parcels', 'failedParcel', 'failedParcels', 'failed_count', 'failedCount', 'cancelled', 'cancel', 'canceled', 'failed' ),
			'success_ratio' => array( 'success_ratio', 'success_rate', 'successRatio', 'successRate', 'delivery_ratio', 'deliveryRatio', 'delivery_rate', 'deliveryRate', 'delivered_ratio', 'deliveredRatio', 'delivered_rate', 'deliveredRate' ),
			'cancel_ratio'  => array( 'cancel_ratio', 'cancel_rate', 'cancelRatio', 'cancelRate', 'cancelled_ratio', 'cancelledRatio', 'cancelled_rate', 'cancelledRate', 'failed_ratio', 'failedRatio', 'failed_rate', 'failedRate' ),
		);

		return isset( $keys[ $metric ] ) ? $keys[ $metric ] : array();
	}

	/**
	 * Gets first numeric field from an array.
	 *
	 * @param array $data Data.
	 * @param array $keys Possible keys.
	 * @return float
	 */
	private static function first_numeric_value( $data, $keys ) {
		if ( ! is_array( $data ) ) {
			return 0;
		}

		$normalized_keys = array();

		foreach ( $keys as $key ) {
			$normalized_keys[ self::normalize_metric_key( $key ) ] = true;
		}

		return self::find_numeric_metric_value( $data, $normalized_keys );
	}

	/**
	 * Finds a numeric metric value in nested API data.
	 *
	 * @param array $data            API data.
	 * @param array $normalized_keys Allowed normalized keys.
	 * @return float
	 */
	private static function find_numeric_metric_value( $data, $normalized_keys ) {
		foreach ( $data as $key => $value ) {
			$normalized_key = self::normalize_metric_key( $key );

			if ( isset( $normalized_keys[ $normalized_key ] ) ) {
				if ( is_numeric( $value ) ) {
					return (float) $value;
				}

				if ( is_array( $value ) ) {
					$nested_value = self::first_numeric_in_array( $value );

					if ( null !== $nested_value ) {
						return (float) $nested_value;
					}
				}
			}

			if ( is_array( $value ) ) {
				$nested = self::find_numeric_metric_value( $value, $normalized_keys );

				if ( 0 !== (float) $nested ) {
					return (float) $nested;
				}
			}
		}

		return 0;
	}

	/**
	 * Gets first numeric value from any nested array.
	 *
	 * @param array $data API data.
	 * @return float|null
	 */
	private static function first_numeric_in_array( $data ) {
		foreach ( $data as $value ) {
			if ( is_numeric( $value ) ) {
				return (float) $value;
			}

			if ( is_array( $value ) ) {
				$nested = self::first_numeric_in_array( $value );

				if ( null !== $nested ) {
					return (float) $nested;
				}
			}
		}

		return null;
	}

	/**
	 * Normalizes courier API response keys for matching.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function normalize_metric_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9]+/', '', (string) $key ) );
	}
}
