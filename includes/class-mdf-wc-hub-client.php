<?php
/**
 * Hub Client
 *
 * Sends attributed WooCommerce sales to the MDF Hub at flux.marques-de-france.fr.
 *
 * Sync strategy:
 *   1. Primary: immediate wp_remote_post() once the order is paid (timeout 5s). The
 *      order was recorded as pending at checkout; a failed or abandoned payment is
 *      never sent, so Marques de France never reports it as a sale.
 *   2. Fallback: if the HTTP request fails, schedule an async Action Scheduler retry.
 *   3. Safety-net: `mdfcforwc_flush_unsynced_sales` AS recurring action (hourly) catches
 *      any sales that slipped through (e.g. server restart, Hub downtime).
 *
 * Status sync:
 *   When a sent order is cancelled, refunded or its payment fails, send a status
 *   update to the Hub so the MDF dashboard reflects the correct revenue.
 *
 * @package MDFCFORWC_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MDFCFORWC_Hub_Client {

	const SYNC_TIMEOUT = 5; // seconds for immediate sync

	/**
	 * State of the one-off check of the sales recorded before 1.6.0: '1' once the upgrade
	 * asks for it, 'scheduled' once queued, 'done' at the end (and from the start on a
	 * new installation, see MDFCFORWC_Activator).
	 */
	const UNPAID_CHECK_OPTION = 'mdfcforwc_check_unpaid_sales';

	/** Rows checked per background run of check_unpaid_sales(). */
	const UNPAID_CHECK_BATCH = 100;

	private static ?self $instance = null;

	private string $hub_url;
	private string $site_url;
	private string $token;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->hub_url  = MDFCFORWC_Settings::get_hub_url();
		$this->site_url = MDFCFORWC_Settings::get_site_url();
		$this->token    = MDFCFORWC_Settings::get_secure_token();

		$this->register_action_scheduler_hooks();
	}

	// ---------------------------------------------------------------------------
	// Action Scheduler hook registration
	// ---------------------------------------------------------------------------

	private function register_action_scheduler_hooks() {
		// Retry single sale
		add_action( 'mdfcforwc_retry_hub_sync', [ $this, 'as_retry_sale' ] );

		// Hourly flush of all unsynced sales
		add_action( 'mdfcforwc_flush_unsynced_sales', [ $this, 'flush_unsynced_sales' ] );

		// Payment → the pending row becomes a sale and is sent to the Hub. Both hooks:
		// a manual change (bank transfer marked as paid) only fires the first, and a
		// gateway may complete the payment with a status of its own.
		add_action( 'woocommerce_order_status_changed', [ $this, 'on_order_status_changed' ], 10, 3 );
		add_action( 'woocommerce_payment_complete',     [ $this, 'on_order_paid' ] );

		// Order status transitions → Hub status update
		add_action( 'woocommerce_order_status_cancelled', [ $this, 'on_order_cancelled' ] );
		add_action( 'woocommerce_order_status_refunded',  [ $this, 'on_order_refunded' ] );
		add_action( 'woocommerce_order_status_failed',    [ $this, 'on_order_failed' ] );

		// One-off check of the sales recorded before 1.6.0
		add_action( 'init', [ $this, 'maybe_schedule_unpaid_sales_check' ], 20 );
		add_action( 'mdfcforwc_check_unpaid_sales', [ $this, 'check_unpaid_sales' ] );
	}

	// ---------------------------------------------------------------------------
	// Payment: the order recorded at checkout becomes a sale
	// ---------------------------------------------------------------------------

	public function on_order_status_changed( $order_id, $from, $to ) {
		$paid_statuses = wc_get_is_paid_statuses();

		// Processing → completed is not a new payment.
		if ( in_array( $to, $paid_statuses, true ) && ! in_array( $from, $paid_statuses, true ) ) {
			$this->on_order_paid( $order_id );
		}
	}

	/**
	 * Confirms the order's pending row and sends the sale to the Hub, which tells the
	 * brand by e-mail. Safe to call several times for the same payment.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public function on_order_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		global $wpdb;
		$table    = esc_sql( $wpdb->prefix . 'mdfcforwc_sales' );
		$local_id = (string) $order->get_id();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$status = $wpdb->get_var(
			$wpdb->prepare( "SELECT status FROM `{$table}` WHERE order_id = %s LIMIT 1", $local_id )
		);

		if ( null === $status ) {
			// No row, yet the order meta says Marques de France brought it: the row recorded
			// at checkout was wiped in between, for instance by "Restore sales from Marques
			// de France", which empties the table before reloading the Hub's sales.
			if ( '1' !== $order->get_meta( MDFCFORWC_Attribution::META_ATTRIBUTED ) ) {
				return;
			}
			MDFCFORWC_Attribution::insert_sale_row( $order, MDFCFORWC_Attribution::signals_from_order_meta( $order ), 'pending' );
		} elseif ( 'pending' !== $status ) {
			return;
		}

		// Only the request that moves the row from pending to confirmed sends it, so a
		// payment reported twice (the gateway's notification and the customer's return)
		// is sent once. Figures are read again from the paid order, and the date becomes
		// the payment's, as on Marques de France.
		$confirmed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = 'confirmed', order_number = %s, amount = %f, net_amount = %f, currency = %s, created_at = CURRENT_TIMESTAMP WHERE order_id = %s AND status = 'pending'",
				$order->get_order_number(),
				(float) $order->get_total(),
				MDFCFORWC_Attribution::compute_net_amount( $order ),
				$order->get_currency(),
				$local_id
			)
		);
		// phpcs:enable

		if ( 1 !== $confirmed ) {
			return;
		}

		$this->sync_sale( $order );
	}

	// ---------------------------------------------------------------------------
	// Immediate sync (called from MDFCFORWC_Attribution after recording local sale)
	// ---------------------------------------------------------------------------

	/**
	 * Attempt to sync a WC order to the Hub.
	 * On failure, schedules an AS retry.
	 */
	public function sync_sale( WC_Order $order ) {
		$attribution = MDFCFORWC_Attribution::get_order_attribution( $order );

		$payload = [
			'shopUrl'           => $this->site_url,
			'orderId'           => (string) $order->get_id(),
			'orderReference'    => $order->get_order_key(),
			'orderName'         => $order->get_order_number(),
			'amount'            => (float) $order->get_total(),
			'netAmount'         => MDFCFORWC_Attribution::compute_net_amount( $order ),
			'currency'          => $order->get_currency(),
			'attributionSource' => $attribution['source'] ?? '',
			'utmSource'         => $attribution['utm_source'] ?? '',
			'utmMedium'         => $attribution['utm_medium'] ?? '',
			'utmCampaign'       => $attribution['utm_campaign'] ?? '',
			'utmContent'        => $attribution['utm_content'] ?? '',
			'utmTerm'           => $attribution['utm_term'] ?? '',
			'landingSite'       => $attribution['landing_site'] ?? '',
			'referringSite'     => $attribution['referring_site'] ?? '',
			'landingSiteRef'    => $attribution['landing_ref'] ?? '',
			'clickId'           => $attribution['click_id'] ?? '',
		];

		$response = $this->post( '/api/wc/sales', $payload, self::SYNC_TIMEOUT );

		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) >= 400 ) {
			$message = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_body( $response );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[MDF-WC] Hub sync failed for order ' . $order->get_id() . ': ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			$this->schedule_retry( $order->get_id() );
		} else {
			$this->mark_synced( (string) $order->get_id() );
			$this->store_commission_from_response( (string) $order->get_id(), $response );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[MDF-WC] Hub sync successful for order ' . $order->get_id() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	// ---------------------------------------------------------------------------
	// Action Scheduler callbacks
	// ---------------------------------------------------------------------------

	/**
	 * AS retry: called with order_id as argument.
	 */
	public function as_retry_sale( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( $order ) {
			$this->sync_sale( $order );
			return;
		}

		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'mdfcforwc_sales' );

		// Fallback for local rows that were recorded in wp_mdfcforwc_sales but do not
		// have a live WooCommerce order object anymore (for example test/fake rows).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sale = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE order_id = %s LIMIT 1", (string) $order_id )
		);
		// phpcs:enable

		if ( $sale ) {
			$this->sync_sale_from_record( $sale );
		}
	}

	/**
	 * Hourly flush: find all unsynced orders and attempt sync.
	 * Processes up to 50 per run to avoid timeouts.
	 * Skips rows that have reached the max attempt threshold (dead letter).
	 */
	public function flush_unsynced_sales() {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'mdfcforwc_sales' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Exclude dead-lettered rows (>= 5 failed attempts).
		$rows = $wpdb->get_results(
			"SELECT order_id FROM `{$table}` WHERE hub_synced = 0 AND status = 'confirmed' AND hub_sync_attempts < 5 ORDER BY created_at ASC LIMIT 50"
		);
		// phpcs:enable

		if ( empty( $rows ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			$order = wc_get_order( absint( $row->order_id ) );
			if ( $order ) {
				$this->sync_sale( $order );
			} else {
				// Fallback: local DB rows may exist even when the WC order object is gone.
				// Sync them directly from the stored sale record so the hourly flush works.
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sale = $wpdb->get_row(
					$wpdb->prepare( "SELECT * FROM `{$table}` WHERE order_id = %s LIMIT 1", (string) $row->order_id )
				);
				// phpcs:enable

				if ( $sale ) {
					$this->sync_sale_from_record( $sale );
				} else {
					continue;
				}
			}

			// If still unsynced after this attempt, increment the counter.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$synced = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT hub_synced FROM `{$table}` WHERE order_id = %s",
					$row->order_id
				)
			);

			if ( ! $synced ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE `{$table}` SET hub_sync_attempts = hub_sync_attempts + 1 WHERE order_id = %s",
						$row->order_id
					)
				);
			}
			// phpcs:enable
		}
	}

	// ---------------------------------------------------------------------------
	// Order status change: notify Hub of cancellation or refund
	// ---------------------------------------------------------------------------

	public function on_order_cancelled( $order_id ) {
		$this->update_sale_status( $order_id, 'cancelled' );
	}

	public function on_order_refunded( $order_id ) {
		$this->update_sale_status( $order_id, 'refunded' );
	}

	/**
	 * A failed payment on an order already sent: in practice an order recorded by 1.5.2
	 * or earlier, which sent every order at checkout, before its payment. A pending row
	 * is left alone: the customer can still pay a failed order.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public function on_order_failed( $order_id ) {
		$this->update_sale_status( $order_id, 'cancelled' );
	}

	private function update_sale_status( $order_id, string $status ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'mdfcforwc_sales' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$local_status = $wpdb->get_var(
			$wpdb->prepare( "SELECT status FROM `{$table}` WHERE order_id = %s LIMIT 1", (string) $order_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// No row: Marques de France did not bring the order, the Hub does not know it.
		// Pending: the order was never paid, so never sent, and it is not a sale.
		if ( null === $local_status || 'pending' === $local_status ) {
			return;
		}

		$response = $this->post(
			'/api/wc/sales/' . rawurlencode( (string) $order_id ) . '/status',
			[ 'shopUrl' => $this->site_url, 'status' => $status ],
			self::SYNC_TIMEOUT
		);

		if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) < 400 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				[ 'status' => $status ],
				[ 'order_id' => (string) $order_id ],
				[ '%s' ],
				[ '%s' ]
			);
		} else {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[MDF-WC] Failed to update Hub status for order ' . $order_id . ' to ' . $status ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	// ---------------------------------------------------------------------------
	// One-off check of the sales recorded before 1.6.0
	// ---------------------------------------------------------------------------

	public function maybe_schedule_unpaid_sales_check() {
		if ( '1' !== get_option( self::UNPAID_CHECK_OPTION ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		// Queued once: each batch queues the next one and the last one closes the check.
		// Never queued again, so a batch that keeps failing cannot loop.
		update_option( self::UNPAID_CHECK_OPTION, 'scheduled' );

		if ( ! as_has_scheduled_action( 'mdfcforwc_check_unpaid_sales' ) ) {
			as_enqueue_async_action( 'mdfcforwc_check_unpaid_sales', [ 0 ] );
		}
	}

	/**
	 * Up to 1.5.2, every attributed order was sent to the Hub at checkout, before its
	 * payment, so failed or abandoned payments were reported as sales. Each such sale
	 * is cancelled here and on Marques de France. Runs once in the background after
	 * the update, one batch per run.
	 *
	 * @param int $after_id Last local row id checked by the previous batch.
	 */
	public function check_unpaid_sales( $after_id = 0 ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'mdfcforwc_sales' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, order_id FROM `{$table}` WHERE status = 'confirmed' AND id > %d ORDER BY id ASC LIMIT %d",
				absint( $after_id ),
				self::UNPAID_CHECK_BATCH
			)
		);
		// phpcs:enable

		foreach ( $rows as $row ) {
			$order = wc_get_order( absint( $row->order_id ) );
			if ( $order instanceof WC_Order && self::is_unpaid_order( $order ) ) {
				$this->update_sale_status( $row->order_id, 'cancelled' );
			}
		}

		if ( count( $rows ) < self::UNPAID_CHECK_BATCH ) {
			update_option( self::UNPAID_CHECK_OPTION, 'done' );
			return;
		}

		as_enqueue_async_action( 'mdfcforwc_check_unpaid_sales', [ (int) end( $rows )->id ] );
	}

	/**
	 * An order that is not a sale: its payment failed, it was cancelled, or it is still
	 * awaiting payment two days after checkout (abandoned at the payment page).
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return bool
	 */
	private static function is_unpaid_order( WC_Order $order ): bool {
		if ( $order->has_status( [ 'failed', 'cancelled' ] ) ) {
			return true;
		}

		if ( ! $order->has_status( [ 'pending', 'checkout-draft' ] ) ) {
			return false;
		}

		$created = $order->get_date_created();

		return $created && $created->getTimestamp() < time() - 2 * DAY_IN_SECONDS;
	}

	// ---------------------------------------------------------------------------
	// Internal helpers
	// ---------------------------------------------------------------------------

	private function post( string $endpoint, array $body, int $timeout = 10 ) {
		$url = $this->hub_url . $endpoint;

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[MDF-WC] POST ' . $url ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[MDF-WC]   X-MDF-Shop  : ' . $this->site_url ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[MDF-WC]   X-MDF-Token : ' . substr( $this->token, 0, 8 ) . '…' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		$headers = [
			'Content-Type'     => 'application/json',
			'X-MDF-Shop'       => $this->site_url,
			'X-Plugin-Version' => MDFCFORWC_VERSION,
		];

		if ( '' !== trim( $this->token ) ) {
			$headers['X-MDF-Token'] = $this->token;
		}

		$response = wp_remote_post( $url, [
			'timeout'   => $timeout,
			'sslverify' => ! ( defined( 'MDFCFORWC_DISABLE_SSL_VERIFY' ) && MDFCFORWC_DISABLE_SSL_VERIFY ),
			'headers'   => $headers,
			'body'      => wp_json_encode( $body ),
		] );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			if ( is_wp_error( $response ) ) {
				error_log( '[MDF-WC]   ERROR: ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			} else {
				$code      = wp_remote_retrieve_response_code( $response );
				$resp_body = wp_remote_retrieve_body( $response );
				error_log( '[MDF-WC]   HTTP ' . $code . ' — ' . $resp_body ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		return $response;
	}

	private function sync_sale_from_record( $sale ) {
		$signals = json_decode( (string) ( $sale->signals_json ?? '{}' ), true );
		if ( ! is_array( $signals ) ) {
			$signals = [];
		}

		$payload = [
			'shopUrl'           => $this->site_url,
			'orderId'           => (string) $sale->order_id,
			'orderReference'    => $sale->order_key ?? '',
			'orderName'         => $sale->order_number ?? (string) $sale->order_id,
			'amount'            => (float) $sale->amount,
			'netAmount'         => isset( $sale->net_amount ) && null !== $sale->net_amount ? (float) $sale->net_amount : null,
			'currency'          => $sale->currency ?? 'EUR',
			'attributionSource' => $sale->attribution_source ?? ( $signals['source'] ?? '' ),
			'utmSource'         => $sale->utm_source ?? ( $signals['utm_source'] ?? '' ),
			'utmMedium'         => $sale->utm_medium ?? ( $signals['utm_medium'] ?? '' ),
			'utmCampaign'       => $sale->utm_campaign ?? ( $signals['utm_campaign'] ?? '' ),
			'utmContent'        => $sale->utm_content ?? ( $signals['utm_content'] ?? '' ),
			'utmTerm'           => $sale->utm_term ?? ( $signals['utm_term'] ?? '' ),
			'landingSite'       => $sale->landing_site ?? ( $signals['landing_site'] ?? '' ),
			'referringSite'     => $sale->referring_site ?? ( $signals['referring_site'] ?? '' ),
			'landingSiteRef'    => $sale->landing_ref ?? ( $signals['landing_ref'] ?? '' ),
			'clickId'           => $sale->click_id ?? ( $signals['click_id'] ?? '' ),
		];

		$response = $this->post( '/api/wc/sales', $payload, self::SYNC_TIMEOUT );

		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) >= 400 ) {
			$message = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_body( $response );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[MDF-WC] Hub sync failed for local row ' . $sale->order_id . ': ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return;
		}

		$this->mark_synced( (string) $sale->order_id );
		$this->store_commission_from_response( (string) $sale->order_id, $response );
	}

	/**
	 * Parse commissionAmount / commissionRate from a Hub /sales response and persist
	 * them on the matching local sales row. The Hub owns the affiliation rate and
	 * returns a computed snapshot; a null/absent value clears nothing existing but
	 * is stored as-is so the display reflects the Hub's decision.
	 *
	 * @param string $order_id Local order_id key.
	 * @param mixed  $response wp_remote_post response.
	 */
	private function store_commission_from_response( string $order_id, $response ) {
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! array_key_exists( 'commissionAmount', $body ) ) {
			return;
		}

		$commission_amount = ( null === $body['commissionAmount'] ) ? null : (float) $body['commissionAmount'];
		$commission_rate   = ( isset( $body['commissionRate'] ) && null !== $body['commissionRate'] )
			? (float) $body['commissionRate']
			: null;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'mdfcforwc_sales',
			[
				'commission_amount' => $commission_amount,
				'commission_rate'   => $commission_rate,
			],
			[ 'order_id' => $order_id ],
			[ '%f', '%f' ],
			[ '%s' ]
		);
	}

	private function schedule_retry( $order_id ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		// Check if a retry is already scheduled for this order.
		if ( as_has_scheduled_action( 'mdfcforwc_retry_hub_sync', [ (int) $order_id ] ) ) {
			return;
		}

		as_enqueue_async_action( 'mdfcforwc_retry_hub_sync', [ (int) $order_id ] );
	}

	private function mark_synced( string $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'mdfcforwc_sales',
			[ 'hub_synced' => 1 ],
			[ 'order_id' => $order_id ],
			[ '%d' ],
			[ '%s' ]
		);
		// Invalidate the admin notice cache so the notice disappears immediately.
		delete_transient( 'mdfcforwc_unsynced_notice_count' );
	}
}
