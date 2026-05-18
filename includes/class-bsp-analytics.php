<?php
/**
 * Product, profit, campaign, and funnel analytics.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Offline analytics query service.
 */
class BSP_Analytics {

	/**
	 * Fraud service.
	 *
	 * @var BOS_Fraud
	 */
	private $fraud;

	/**
	 * Constructor.
	 *
	 * @param BOS_Fraud $fraud Fraud service.
	 */
	public function __construct( $fraud ) {
		$this->fraud = $fraud;
	}

	/**
	 * Funnel table name.
	 *
	 * @return string
	 */
	public static function funnel_table_name() {
		global $wpdb;

		return $wpdb->prefix . 'borbila_funnel_events';
	}

	/**
	 * Gets dashboard cards for the main dashboard.
	 *
	 * @return array
	 */
	public function get_dashboard_cards() {
		$args          = array();
		$event_counts  = $this->get_event_counts( $args );
		$profit        = $this->get_profit_summary( $args );
		$product_rows  = $this->get_product_analytics( array( 'per_page' => 200 ) );
		$orders        = $event_counts['order_created'];
		$views         = $event_counts['product_view'];
		$returned      = $event_counts['order_returned'];
		$conversion    = $views > 0 ? round( $orders / $views * 100, 2 ) : 0;
		$return_rate   = $orders > 0 ? round( $returned / $orders * 100, 2 ) : 0;
		$best_selling  = '-';
		$highest_profit= '-';
		$highest_return= '-';
		$best_orders   = -1;
		$best_profit   = null;
		$best_return   = -1;

		foreach ( $product_rows['rows'] as $row ) {
			if ( $row['orders'] > $best_orders ) {
				$best_orders  = $row['orders'];
				$best_selling = $row['product_name'];
			}

			if ( null === $best_profit || $row['net_profit'] > $best_profit ) {
				$best_profit    = $row['net_profit'];
				$highest_profit = $row['product_name'];
			}

			if ( $row['return_rate'] > $best_return ) {
				$best_return    = $row['return_rate'];
				$highest_return = $row['product_name'];
			}
		}

		return array(
			array( 'label' => __( 'Total revenue', 'borbila-safeorder' ), 'value' => wp_strip_all_tags( wc_price( $profit['revenue'] ) ), 'tone' => 'success' ),
			array( 'label' => __( 'Net profit', 'borbila-safeorder' ), 'value' => wp_strip_all_tags( wc_price( $profit['net_profit'] ) ), 'tone' => 'success' ),
			array( 'label' => __( 'Total product views', 'borbila-safeorder' ), 'value' => number_format_i18n( $views ), 'tone' => 'neutral' ),
			array( 'label' => __( 'Add to cart count', 'borbila-safeorder' ), 'value' => number_format_i18n( $event_counts['add_to_cart'] ), 'tone' => 'neutral' ),
			array( 'label' => __( 'Checkout visits', 'borbila-safeorder' ), 'value' => number_format_i18n( $event_counts['checkout_visit'] ), 'tone' => 'neutral' ),
			array( 'label' => __( 'Orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $orders ), 'tone' => 'warning' ),
			array( 'label' => __( 'Delivered orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $event_counts['order_completed'] ), 'tone' => 'success' ),
			array( 'label' => __( 'Returned orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $returned ), 'tone' => 'danger' ),
			array( 'label' => __( 'Overall conversion rate', 'borbila-safeorder' ), 'value' => $conversion . '%', 'tone' => 'warning' ),
			array( 'label' => __( 'Overall return rate', 'borbila-safeorder' ), 'value' => $return_rate . '%', 'tone' => 'danger' ),
			array( 'label' => __( 'Best selling product', 'borbila-safeorder' ), 'value' => $best_selling, 'tone' => 'neutral' ),
			array( 'label' => __( 'Highest profit product', 'borbila-safeorder' ), 'value' => $highest_profit, 'tone' => 'success' ),
			array( 'label' => __( 'Highest return product', 'borbila-safeorder' ), 'value' => $highest_return, 'tone' => 'danger' ),
		);
	}

	/**
	 * Gets product analytics rows.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public function get_product_analytics( $args = array() ) {
		$args       = $this->normalize_args( $args );
		$event_data = $this->get_product_event_counts( $args );
		$order_data = $this->aggregate_product_orders( $args );
		$product_ids = array_unique( array_merge( array_keys( $event_data ), array_keys( $order_data ) ) );

		if ( $args['search'] ) {
			$product_ids = $this->filter_product_ids_by_search( $product_ids, $args['search'] );
		}

		sort( $product_ids );
		$total  = count( $product_ids );
		$offset = ( $args['paged'] - 1 ) * $args['per_page'];
		$page_product_ids = array_slice( $product_ids, $offset, $args['per_page'] );
		$rows = array();

		foreach ( $page_product_ids as $product_id ) {
			$product = wc_get_product( $product_id );

			if ( ! $product ) {
				continue;
			}

			$events    = isset( $event_data[ $product_id ] ) ? $event_data[ $product_id ] : array( 'views' => 0, 'add_to_cart' => 0 );
			$orders    = isset( $order_data[ $product_id ] ) ? $order_data[ $product_id ] : $this->empty_product_order_data();
			$conversion= $events['views'] > 0 ? round( $orders['orders'] / $events['views'] * 100, 2 ) : 0;
			$return    = $orders['orders'] > 0 ? round( $orders['returned'] / $orders['orders'] * 100, 2 ) : 0;
			$risk      = $this->get_product_risk( $product_id, $orders, $events );

			$rows[] = array(
				'product_id'    => $product_id,
				'product_name'  => $product->get_name(),
				'views'         => absint( $events['views'] ),
				'add_to_cart'   => absint( $events['add_to_cart'] ),
				'orders'        => absint( $orders['orders'] ),
				'delivered'     => absint( $orders['delivered'] ),
				'cancelled'     => absint( $orders['cancelled'] ),
				'returned'      => absint( $orders['returned'] ),
				'return_rate'   => $return,
				'conversion'    => $conversion,
				'revenue'       => (float) $orders['revenue'],
				'net_profit'    => (float) $orders['net_profit'],
				'risk_label'    => $risk['label'],
				'risk_level'    => $risk['level'],
			);
		}

		return array(
			'rows'  => $rows,
			'total' => $total,
			'args'  => $args,
		);
	}

	/**
	 * Gets profit summary.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public function get_profit_summary( $args = array() ) {
		$orders  = $this->get_orders_for_range( $args, 1000 );
		$summary = array(
			'revenue'          => 0,
			'product_cost'     => 0,
			'packaging_cost'   => 0,
			'courier_charge'   => 0,
			'return_loss'      => 0,
			'transaction_cost' => 0,
			'net_profit'       => 0,
			'orders'           => 0,
		);

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			++$summary['orders'];
			$summary['revenue']          += (float) $order->get_meta( '_borbila_revenue', true );
			$summary['product_cost']     += (float) $order->get_meta( '_borbila_product_cost_total', true );
			$summary['packaging_cost']   += (float) $order->get_meta( '_borbila_packaging_cost_total', true );
			$summary['courier_charge']   += (float) $order->get_meta( '_borbila_courier_charge_total', true );
			$summary['return_loss']      += (float) $order->get_meta( '_borbila_return_loss', true );
			$summary['transaction_cost'] += (float) $order->get_meta( '_borbila_transaction_cost', true );
			$summary['net_profit']       += (float) $order->get_meta( '_borbila_net_profit', true );
		}

		return $summary;
	}

	/**
	 * Gets paginated profit report rows.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public function get_profit_orders( $args = array() ) {
		$args   = $this->normalize_args( $args );
		$orders = $this->get_orders_for_range( $args, -1 );
		$total  = count( $orders );
		$orders = array_slice( $orders, ( $args['paged'] - 1 ) * $args['per_page'], $args['per_page'] );
		$rows   = array();

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			$rows[] = array(
				'order_id'          => $order->get_id(),
				'date'              => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'M j, Y H:i' ) : '',
				'revenue'           => (float) $order->get_meta( '_borbila_revenue', true ),
				'product_cost'      => (float) $order->get_meta( '_borbila_product_cost_total', true ),
				'packaging_cost'    => (float) $order->get_meta( '_borbila_packaging_cost_total', true ),
				'courier_charge'    => (float) $order->get_meta( '_borbila_courier_charge_total', true ),
				'return_loss'       => (float) $order->get_meta( '_borbila_return_loss', true ),
				'transaction_cost'  => (float) $order->get_meta( '_borbila_transaction_cost', true ),
				'net_profit'        => (float) $order->get_meta( '_borbila_net_profit', true ),
			);
		}

		return array(
			'rows'  => $rows,
			'total' => $total,
			'args'  => $args,
		);
	}

	/**
	 * Gets campaign analytics.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public function get_campaign_tracking( $args = array() ) {
		$args      = $this->normalize_args( $args );
		$orders    = $this->get_orders_for_range( $args, 1000 );
		$sources   = array();
		$campaigns = array();
		$recent    = array();
		$views_by_source = $this->get_views_by_source( $args );

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			$source   = $order->get_meta( '_borbila_traffic_source', true );
			$campaign = $order->get_meta( '_borbila_utm_campaign', true );
			$source   = $source ? $source : __( 'Organic/Direct', 'borbila-safeorder' );

			if ( $args['source'] && $source !== $args['source'] ) {
				continue;
			}

			if ( $args['campaign'] && false === stripos( $campaign, $args['campaign'] ) ) {
				continue;
			}

			if ( ! isset( $sources[ $source ] ) ) {
				$sources[ $source ] = array(
					'source'      => $source,
					'orders'      => 0,
					'revenue'     => 0,
					'net_profit'  => 0,
					'views'       => isset( $views_by_source[ $source ] ) ? absint( $views_by_source[ $source ] ) : 0,
					'conversion'  => 0,
				);
			}

			++$sources[ $source ]['orders'];
			$sources[ $source ]['revenue']    += (float) $order->get_meta( '_borbila_revenue', true );
			$sources[ $source ]['net_profit'] += (float) $order->get_meta( '_borbila_net_profit', true );

			if ( $campaign ) {
				if ( ! isset( $campaigns[ $campaign ] ) ) {
					$campaigns[ $campaign ] = array( 'campaign' => $campaign, 'orders' => 0, 'revenue' => 0, 'net_profit' => 0 );
				}

				++$campaigns[ $campaign ]['orders'];
				$campaigns[ $campaign ]['revenue']    += (float) $order->get_meta( '_borbila_revenue', true );
				$campaigns[ $campaign ]['net_profit'] += (float) $order->get_meta( '_borbila_net_profit', true );
			}

			$recent[] = array(
				'order_id'    => $order->get_id(),
				'date'        => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'M j, Y H:i' ) : '',
				'source'      => $source,
				'campaign'    => $campaign,
				'revenue'     => (float) $order->get_meta( '_borbila_revenue', true ),
				'net_profit'  => (float) $order->get_meta( '_borbila_net_profit', true ),
			);
		}

		foreach ( $sources as $source => $row ) {
			$sources[ $source ]['conversion'] = $row['views'] > 0 ? round( $row['orders'] / $row['views'] * 100, 2 ) : 0;
		}

		usort(
			$campaigns,
			function ( $a, $b ) {
				return $b['orders'] <=> $a['orders'];
			}
		);

		return array(
			'sources'   => array_values( $sources ),
			'campaigns' => array_slice( array_values( $campaigns ), 0, 10 ),
			'recent'    => array_slice( $recent, 0, 20 ),
			'args'      => $args,
		);
	}

	/**
	 * Gets conversion funnel summary.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public function get_funnel_summary( $args = array() ) {
		$args  = $this->normalize_args( $args );
		$steps = array(
			'product_view'    => __( 'View', 'borbila-safeorder' ),
			'add_to_cart'     => __( 'Add to Cart', 'borbila-safeorder' ),
			'checkout_visit'  => __( 'Checkout', 'borbila-safeorder' ),
			'order_created'   => __( 'Order', 'borbila-safeorder' ),
			'order_completed' => __( 'Delivered', 'borbila-safeorder' ),
		);
		$counts = array();
		$first  = 0;
		$prev   = 0;
		$rows   = array();

		foreach ( $steps as $event => $label ) {
			$count = $this->count_events( $event, $args );

			if ( ! $first ) {
				$first = $count;
			}

			$counts[ $event ] = $count;
			$rows[] = array(
				'event'      => $event,
				'label'      => $label,
				'count'      => $count,
				'dropoff'    => $prev > 0 ? max( 0, round( ( $prev - $count ) / $prev * 100, 2 ) ) : 0,
				'conversion' => $first > 0 ? round( $count / $first * 100, 2 ) : 0,
			);
			$prev = $count;
		}

		return array(
			'rows'   => $rows,
			'counts' => $counts,
			'args'   => $args,
		);
	}

	/**
	 * Gets event counts.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public function get_event_counts( $args = array() ) {
		$types  = array( 'product_view', 'add_to_cart', 'checkout_visit', 'order_created', 'order_completed', 'order_cancelled', 'order_returned' );
		$counts = array();

		foreach ( $types as $type ) {
			$counts[ $type ] = $this->count_events( $type, $args );
		}

		return $counts;
	}

	/**
	 * Counts events.
	 *
	 * @param string $event_type Event type.
	 * @param array  $args       Query args.
	 * @return int
	 */
	public function count_events( $event_type, $args = array() ) {
		global $wpdb;

		$args        = $this->normalize_args( $args );
		$where       = $this->build_event_where( $args, $event_type );
		$order_event = in_array( $event_type, array( 'order_created', 'order_completed', 'order_cancelled', 'order_returned' ), true );

		if ( $order_event ) {
			$where['sql'] .= ' AND order_id > 0';
		}

		$select = $order_event ? 'COUNT(DISTINCT order_id)' : 'COUNT(*)';
		$query  = 'SELECT ' . $select . ' FROM ' . self::funnel_table_name() . " WHERE {$where['sql']}";

		if ( ! empty( $where['params'] ) ) {
			$query = $wpdb->prepare( $query, $where['params'] );
		}

		return (int) $wpdb->get_var( $query );
	}

	/**
	 * Gets product event counts.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	private function get_product_event_counts( $args ) {
		global $wpdb;

		$args  = $this->normalize_args( $args );
		$where = $this->build_event_where( $args, '' );
		$query = 'SELECT product_id,
			SUM(CASE WHEN event_type = "product_view" THEN 1 ELSE 0 END) AS views,
			SUM(CASE WHEN event_type = "add_to_cart" THEN 1 ELSE 0 END) AS add_to_cart
			FROM ' . self::funnel_table_name() . " WHERE {$where['sql']} AND product_id > 0 GROUP BY product_id";

		if ( ! empty( $where['params'] ) ) {
			$query = $wpdb->prepare( $query, $where['params'] );
		}

		$rows = $wpdb->get_results( $query );
		$data = array();

		foreach ( $rows as $row ) {
			$data[ absint( $row->product_id ) ] = array(
				'views'       => absint( $row->views ),
				'add_to_cart' => absint( $row->add_to_cart ),
			);
		}

		return $data;
	}

	/**
	 * Aggregates order line data by product.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	private function aggregate_product_orders( $args ) {
		$orders = $this->get_orders_for_range( $args, 1000 );
		$data   = array();

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			$status = $order->get_status();

			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}

				$product_id = absint( $item->get_product_id() );

				if ( ! $product_id ) {
					continue;
				}

				if ( ! isset( $data[ $product_id ] ) ) {
					$data[ $product_id ] = $this->empty_product_order_data();
				}

				$quantity = max( 1, absint( $item->get_quantity() ) );
				$costs    = class_exists( 'BSP_Product_Cost' ) ? BSP_Product_Cost::get_costs_for_product( $item->get_variation_id() ? $item->get_variation_id() : $product_id ) : array_fill_keys( array( 'product_cost', 'packaging_cost', 'courier_charge', 'return_loss' ), 0 );
				$line_revenue = (float) $item->get_total();
				$line_profit  = $line_revenue - ( (float) $costs['product_cost'] * $quantity ) - ( (float) $costs['packaging_cost'] * $quantity ) - ( (float) $costs['courier_charge'] * $quantity );

				if ( in_array( $status, array( 'refunded', 'returned' ), true ) || false !== strpos( $status, 'return' ) ) {
					$line_profit -= (float) $costs['return_loss'] * $quantity;
				}

				++$data[ $product_id ]['orders'];
				$data[ $product_id ]['revenue'] += $line_revenue;
				$data[ $product_id ]['net_profit'] += $line_profit;

				if ( 'completed' === $status ) {
					++$data[ $product_id ]['delivered'];
				} elseif ( 'cancelled' === $status ) {
					++$data[ $product_id ]['cancelled'];
				} elseif ( in_array( $status, array( 'refunded', 'returned' ), true ) || false !== strpos( $status, 'return' ) ) {
					++$data[ $product_id ]['returned'];
				}

				if ( $this->fraud && $this->fraud->is_order_suspicious( $order ) ) {
					++$data[ $product_id ]['suspicious'];
				}
			}
		}

		return $data;
	}

	/**
	 * Gets orders for a range.
	 *
	 * @param array $args  Query args.
	 * @param int   $limit Limit.
	 * @return array
	 */
	private function get_orders_for_range( $args = array(), $limit = 1000 ) {
		$args  = $this->normalize_args( $args );
		$range = $this->get_date_range( $args );
		$query = array(
			'type'    => 'shop_order',
			'limit'   => $limit,
			'orderby' => 'date',
			'order'   => 'DESC',
			'return'  => 'objects',
			'status'  => array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-returned', 'wc-partially-paid' ),
		);

		if ( $range['after_ts'] && $range['before_ts'] ) {
			$query['date_created'] = $range['after_ts'] . '...' . $range['before_ts'];
		}

		return wc_get_orders( $query );
	}

	/**
	 * Gets views by source.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private function get_views_by_source( $args ) {
		global $wpdb;

		$where = $this->build_event_where( $args, 'product_view' );
		$query = 'SELECT traffic_source, COUNT(*) as total FROM ' . self::funnel_table_name() . " WHERE {$where['sql']} GROUP BY traffic_source";

		if ( ! empty( $where['params'] ) ) {
			$query = $wpdb->prepare( $query, $where['params'] );
		}

		$rows = $wpdb->get_results( $query );
		$data = array();

		foreach ( $rows as $row ) {
			$source          = $row->traffic_source ? $row->traffic_source : __( 'Organic/Direct', 'borbila-safeorder' );
			$data[ $source ] = absint( $row->total );
		}

		return $data;
	}

	/**
	 * Builds event WHERE SQL.
	 *
	 * @param array  $args       Args.
	 * @param string $event_type Event type.
	 * @return array
	 */
	private function build_event_where( $args, $event_type = '' ) {
		global $wpdb;

		$args   = $this->normalize_args( $args );
		$range  = $this->get_date_range( $args );
		$sql    = array( '1=1' );
		$params = array();

		if ( $event_type ) {
			$sql[]    = 'event_type = %s';
			$params[] = sanitize_key( $event_type );
		}

		if ( $range['after'] ) {
			$sql[]    = 'created_at >= %s';
			$params[] = $range['after'];
		}

		if ( $range['before'] ) {
			$sql[]    = 'created_at <= %s';
			$params[] = $range['before'];
		}

		if ( $args['product_id'] ) {
			$sql[]    = 'product_id = %d';
			$params[] = $args['product_id'];
		}

		if ( $args['source'] ) {
			$sql[]    = 'traffic_source = %s';
			$params[] = $args['source'];
		}

		if ( $args['campaign'] ) {
			$sql[]    = 'utm_campaign LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $args['campaign'] ) . '%';
		}

		return array(
			'sql'    => implode( ' AND ', $sql ),
			'params' => $params,
		);
	}

	/**
	 * Gets product risk label.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $orders     Order aggregate.
	 * @param array $events     Event aggregate.
	 * @return array
	 */
	public function get_product_risk( $product_id, $orders = array(), $events = array() ) {
		$orders = wp_parse_args( $orders, $this->empty_product_order_data() );
		$score  = 0;
		$return_rate = $orders['orders'] > 0 ? ( $orders['returned'] / $orders['orders'] * 100 ) : 0;
		$cancel_rate = $orders['orders'] > 0 ? ( $orders['cancelled'] / $orders['orders'] * 100 ) : 0;
		$delivery_rate = $orders['orders'] > 0 ? ( $orders['delivered'] / $orders['orders'] * 100 ) : 100;

		if ( $return_rate >= 20 ) {
			$score += 35;
		} elseif ( $return_rate >= 10 ) {
			$score += 20;
		}

		if ( $cancel_rate >= 20 ) {
			$score += 30;
		} elseif ( $cancel_rate >= 10 ) {
			$score += 15;
		}

		if ( $orders['suspicious'] > 0 ) {
			$score += 25;
		}

		if ( $delivery_rate < 50 && $orders['orders'] >= 3 ) {
			$score += 25;
		} elseif ( $delivery_rate < 70 && $orders['orders'] >= 3 ) {
			$score += 15;
		}

		/**
		 * Filters the product risk score before the label is assigned.
		 */
		$score = (float) apply_filters( 'borbila_safeorder_risk_score', $score, $product_id, $orders, $events );

		if ( $score >= 60 ) {
			return array( 'label' => __( 'High Risk', 'borbila-safeorder' ), 'level' => 'high' );
		}

		if ( $score >= 30 ) {
			return array( 'label' => __( 'Medium Risk', 'borbila-safeorder' ), 'level' => 'medium' );
		}

		return array( 'label' => __( 'Low Risk', 'borbila-safeorder' ), 'level' => 'low' );
	}

	/**
	 * Filters product IDs by search.
	 *
	 * @param array  $product_ids Product IDs.
	 * @param string $search      Search.
	 * @return array
	 */
	private function filter_product_ids_by_search( $product_ids, $search ) {
		$matched = wc_get_products(
			array(
				'limit'  => 200,
				'return' => 'ids',
				's'      => sanitize_text_field( $search ),
			)
		);

		return array_values( array_intersect( array_map( 'absint', $product_ids ), array_map( 'absint', $matched ) ) );
	}

	/**
	 * Empty product order aggregate.
	 *
	 * @return array
	 */
	private function empty_product_order_data() {
		return array(
			'orders'     => 0,
			'delivered'  => 0,
			'cancelled'  => 0,
			'returned'   => 0,
			'revenue'    => 0,
			'net_profit' => 0,
			'suspicious' => 0,
		);
	}

	/**
	 * Normalizes query args.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	public function normalize_args( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'date_from'  => '',
				'date_to'    => '',
				'search'     => '',
				'source'     => '',
				'campaign'   => '',
				'product_id' => 0,
				'paged'      => 1,
				'per_page'   => 20,
			)
		);

		$args['date_from']  = sanitize_text_field( $args['date_from'] );
		$args['date_to']    = sanitize_text_field( $args['date_to'] );
		$args['search']     = sanitize_text_field( $args['search'] );
		$args['source']     = sanitize_text_field( $args['source'] );
		$args['campaign']   = sanitize_text_field( $args['campaign'] );
		$args['product_id'] = absint( $args['product_id'] );
		$args['paged']      = max( 1, absint( $args['paged'] ) );
		$args['per_page']   = max( 1, min( 200, absint( $args['per_page'] ) ) );

		return $args;
	}

	/**
	 * Gets date range values.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	public function get_date_range( $args = array() ) {
		$args = $this->normalize_args( $args );
		$from = $args['date_from'] ? $args['date_from'] : date( 'Y-m-d', current_time( 'timestamp' ) - 30 * DAY_IN_SECONDS );
		$to   = $args['date_to'] ? $args['date_to'] : current_time( 'Y-m-d' );
		$after_ts  = strtotime( $from . ' 00:00:00' );
		$before_ts = strtotime( $to . ' 23:59:59' );

		return array(
			'after'     => date( 'Y-m-d H:i:s', $after_ts ),
			'before'    => date( 'Y-m-d H:i:s', $before_ts ),
			'after_ts'  => $after_ts,
			'before_ts' => $before_ts,
		);
	}
}
