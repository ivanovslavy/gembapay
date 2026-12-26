<?php
/**
 * GembaPay Webhook Handler
 *
 * @package GembaPay
 */

defined( 'ABSPATH' ) || exit;

/**
 * GembaPay Webhook Class
 *
 * Endpoint: /wc-api/gembapay_webhook/
 * Handles: payment.completed, payment.refunded, payment.refund_failed, payment.failed, payment.expired,
 *          dispute.created, dispute.closed (the event names of the GembaPay backend,
 *          config/webhookEvents.js). Everything else is acknowledged and ignored.
 * Order status mapping:
 *   payment.completed     → processing/completed (payment_complete), on-hold if amount, currency or mode differ
 *   payment.refunded      → WooCommerce refund (full refund → refunded)
 *   payment.refund_failed → note only (the status stays; the merchant decides)
 *   payment.failed        → note only (the customer may still pay)
 *   payment.expired       → cancelled (never a paid order)
 *   dispute.created       → on-hold; dispute.closed → previous status when won, note when lost
 * Refunds, failed refunds and disputes of a payment attempt that is NOT the one that paid the order (e.g. a duplicate
 * payment from a second browser tab) only add a note (since 1.6.7).
 */
class GembaPay_Webhook {

	/**
	 * How many processed event ids are remembered per order (duplicate deliveries are skipped).
	 */
	const MAX_EVENT_IDS = 50;

	/**
	 * How long a delivery waits for another delivery of the same order to finish (seconds).
	 * GembaPay retries a delivery that has not answered within 15 seconds, so two deliveries can overlap.
	 */
	const LOCK_WAIT = 10;

	/**
	 * Handle incoming webhook
	 */
	public static function handle() {
		$gateway = self::get_gateway();

		if ( ! $gateway ) {
			self::send_response( 500, 'Gateway not configured' );
			return;
		}

		// Raw body exactly as received — the signature covers these bytes.
		$payload = file_get_contents( 'php://input' );

		if ( empty( $payload ) ) {
			self::log( 'Empty webhook payload received' );
			self::send_response( 400, 'Empty payload' );
			return;
		}

		$signature_v2 = isset( $_SERVER['HTTP_X_GEMBAPAY_SIGNATURE_V2'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_GEMBAPAY_SIGNATURE_V2'] ) ) : '';
		$signature    = isset( $_SERVER['HTTP_X_GEMBAPAY_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_GEMBAPAY_SIGNATURE'] ) ) : '';
		$secret       = $gateway->get_webhook_secret();

		if ( '' === $secret ) {
			self::log( 'Webhook refused: no webhook secret configured (WooCommerce → Settings → Payments → GembaPay)' );
			self::send_response( 401, 'Webhook secret not configured' );
			return;
		}

		// GembaPay signs every webhook with X-GembaPay-Signature-V2 (timestamped, replay-protected).
		// The legacy header alone is accepted only if a site opts in with this filter.
		if ( '' !== $signature_v2 ) {
			$valid = GembaPay_API::verify_webhook_signature_v2( $payload, $signature_v2, $secret );
		} else {
			$valid = apply_filters( 'gembapay_accept_legacy_signature', false ) && GembaPay_API::verify_webhook_signature( $payload, $signature, $secret );
		}

		if ( ! $valid ) {
			self::log( '' === $signature_v2 ? 'Webhook refused: no X-GembaPay-Signature-V2 header' : 'Invalid webhook signature (wrong secret, altered body or timestamp older than 5 minutes)' );
			self::send_response( 401, 'Invalid signature' );
			return;
		}

		$data = json_decode( $payload, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
			self::log( 'Invalid JSON payload' );
			self::send_response( 400, 'Invalid JSON' );
			return;
		}

		$event    = isset( $data['event'] ) ? sanitize_text_field( $data['event'] ) : '';
		$event_id = isset( $data['eventId'] ) ? sanitize_text_field( $data['eventId'] ) : '';
		$payment  = isset( $data['payment'] ) && is_array( $data['payment'] ) ? $data['payment'] : array();

		self::log( 'Webhook received: ' . $event . ' ' . $event_id );

		// Dashboard "Send test" samples: acknowledge, never touch an order.
		if ( ! empty( $data['test'] ) ) {
			self::send_response( 200, 'Test event received' );
			return;
		}

		// Events without a one-off payment (e.g. subscription.*) are not handled by this plugin.
		if ( empty( $payment['orderId'] ) ) {
			self::send_response( 200, 'Ignored: no order' );
			return;
		}

		$gembapay_order_id = sanitize_text_field( $payment['orderId'] );

		// Orders created by this plugin are "WC-<id>-<time>". Other orders of the same GembaPay account
		// (another shop, an invoice, a payment link) are acknowledged, so GembaPay does not retry them.
		if ( ! preg_match( '/^WC-\d+-/', $gembapay_order_id ) ) {
			self::send_response( 200, 'Ignored: not a WooCommerce order' );
			return;
		}

		$order = self::get_order_by_gembapay_id( $gembapay_order_id );

		if ( ! $order ) {
			// A deleted order (since 1.6.7): acknowledge it, so GembaPay does not retry for 72 hours and e-mail about it.
			if ( preg_match( '/^WC-(\d+)-/', $gembapay_order_id, $m ) && ! wc_get_order( (int) $m[1] ) ) {
				self::log( 'Order ' . (int) $m[1] . ' no longer exists — ' . $event . ' for ' . $gembapay_order_id . ' ignored' );
				self::send_response( 200, 'Ignored: order deleted' );
				return;
			}
			self::log( 'Order not found for GembaPay ID: ' . $gembapay_order_id );
			self::send_response( 404, 'Order not found' );
			return;
		}

		// One delivery at a time per order (since 1.6.6): a retried delivery that overlaps the first one
		// waits for it, then sees the event as processed — a refund is never recorded twice.
		$lock = self::lock_order( $order->get_id() );
		if ( false === $lock ) {
			self::log( 'Order ' . $order->get_id() . ' is busy with another GembaPay delivery — asked GembaPay to retry' );
			self::send_response( 409, 'Busy, retry later' );
			return;
		}

		// Fresh copy: the other delivery may have changed the order while we waited.
		$order = wc_get_order( $order->get_id() );
		$order->read_meta_data( true );

		// At-least-once delivery: skip an event that was already processed for this order.
		$seen = array_filter( (array) $order->get_meta( '_gembapay_event_ids' ) );
		if ( '' !== $event_id && in_array( $event_id, $seen, true ) ) {
			self::unlock_order( $lock );
			self::send_response( 200, 'Already processed' );
			return;
		}

		switch ( $event ) {
			case 'payment.completed':
				self::handle_payment_completed( $order, $payment, $data );
				break;
			case 'payment.refunded':
				self::handle_payment_refunded( $order, $data, $gembapay_order_id );
				break;
			case 'payment.refund_failed':
				self::handle_refund_failed( $order, $data, $gembapay_order_id );
				break;
			case 'payment.failed':
				self::handle_payment_failed( $order, $payment );
				break;
			case 'payment.expired':
				self::handle_payment_expired( $order, $gembapay_order_id );
				break;
			case 'dispute.created':
			case 'dispute.closed':
				$dispute = isset( $data['dispute'] ) ? (array) $data['dispute'] : array();
				if ( self::is_other_attempt( $order, $gembapay_order_id ) ) {
					self::note_other_attempt( $order, $gembapay_order_id, 'dispute.created' === $event ? __( 'the customer disputed it', 'ivanov-payment-gateway-with-gembapay' ) : __( 'its dispute was closed', 'ivanov-payment-gateway-with-gembapay' ) );
				} elseif ( 'dispute.created' === $event ) {
					self::handle_dispute_created( $order, $dispute );
				} else {
					self::handle_dispute_closed( $order, $dispute );
				}
				break;
			default:
				self::log( 'Unhandled event type: ' . $event );
				break;
		}

		if ( '' !== $event_id ) {
			$order = wc_get_order( $order->get_id() );
			$order->read_meta_data( true );
			$seen   = array_filter( (array) $order->get_meta( '_gembapay_event_ids' ) );
			$seen[] = $event_id;
			$order->update_meta_data( '_gembapay_event_ids', array_slice( array_values( array_unique( $seen ) ), -self::MAX_EVENT_IDS ) );
			$order->save();
		}

		self::unlock_order( $lock );
		self::send_response( 200, 'OK' );
	}

	/**
	 * Take the per-order lock (MySQL/MariaDB GET_LOCK: held by this database connection, released
	 * automatically if the request dies, so a crash never leaves the order locked).
	 *
	 * @param int $order_id Order ID.
	 * @return string|null|false Lock name; null when the database has no named locks (the delivery goes on unlocked); false when busy.
	 */
	private static function lock_order( $order_id ) {
		global $wpdb;
		// Lock names are server-wide: include the site's database and table prefix. At most 64 characters.
		$name = 'gembapay_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 16 ) . '_' . absint( $order_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_WAIT ) );
		if ( null === $got || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return '1' === (string) $got ? $name : false;
	}

	/**
	 * Release the per-order lock.
	 *
	 * @param string|null $name Lock name from lock_order().
	 */
	private static function unlock_order( $name ) {
		global $wpdb;
		if ( is_string( $name ) && '' !== $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Payment completed: store the details, check the amount, mark the order paid.
	 *
	 * @param WC_Order $order   Order object.
	 * @param array    $payment Payment data.
	 * @param array    $data    Whole event.
	 */
	private static function handle_payment_completed( $order, $payment, $data ) {
		$paid_id = sanitize_text_field( (string) $payment['orderId'] );

		// Paid already — also when the paid order is now on hold (dispute), refunded or completed by hand (since 1.6.7:
		// the paid flag and the paid date, not only the status) — or held because a payment arrived after the order had
		// been cancelled (since 1.6.6). A second payment never completes it again.
		$paid_before = $order->is_paid() || 'yes' === $order->get_meta( '_gembapay_paid' ) || null !== $order->get_date_paid();
		if ( $paid_before || ( $order->get_meta( '_gembapay_paid_after_cancel' ) && $order->has_status( 'on-hold' ) ) ) {
			$first = $order->get_meta( '_gembapay_paid_order_id' );
			if ( $first && $first !== $paid_id ) {
				// The customer paid a second checkout of the same order (e.g. two tabs).
				$order->add_order_note(
					sprintf(
						/* translators: 1: GembaPay order id of the second payment, 2: first one */
						__( 'GembaPay: a SECOND payment was completed for this order (%1$s; the order was already paid with %2$s). Refund the duplicate in the GembaPay dashboard.', 'ivanov-payment-gateway-with-gembapay' ),
						$paid_id,
						$first
					)
				);
			}
			self::log( 'Order ' . $order->get_id() . ' already paid' );
			return;
		}

		// A test payment must never complete a live order (and the other way round). The mode is the one of the
		// attempt that was paid (since 1.6.6; older orders only know the mode of the last attempt). A webhook
		// without testMode is not trusted for an order whose mode is known.
		$modes      = (array) $order->get_meta( '_gembapay_order_modes' );
		$order_mode = isset( $modes[ $paid_id ] ) ? (string) $modes[ $paid_id ] : (string) $order->get_meta( '_gembapay_mode' );
		if ( $order_mode && ( ! isset( $data['testMode'] ) || ( (bool) $data['testMode'] ) !== ( 'test' === $order_mode ) ) ) {
			$order->update_status(
				'on-hold',
				isset( $data['testMode'] )
					? __( 'GembaPay payment received, but its test/live mode does not match this order. Check before fulfilling.', 'ivanov-payment-gateway-with-gembapay' )
					: __( 'GembaPay payment received without its test/live mode, so it cannot be matched to this order. Check in the GembaPay dashboard before fulfilling.', 'ivanov-payment-gateway-with-gembapay' )
			);
			return;
		}

		$reference = '';
		if ( ! empty( $payment['txHash'] ) ) {
			$reference = sanitize_text_field( $payment['txHash'] );
		} elseif ( ! empty( $payment['reference'] ) ) {
			$reference = sanitize_text_field( $payment['reference'] );
		}

		$fields = array(
			'_gembapay_reference'      => $reference,
			'_gembapay_network'        => isset( $payment['network'] ) ? sanitize_text_field( $payment['network'] ) : '',
			'_gembapay_provider'       => isset( $payment['paymentProvider'] ) ? sanitize_text_field( $payment['paymentProvider'] ) : '',
			'_gembapay_payment_method' => isset( $payment['paymentMethod'] ) ? sanitize_text_field( (string) $payment['paymentMethod'] ) : '',
			'_gembapay_usd_amount'     => isset( $payment['usdAmount'] ) ? sanitize_text_field( (string) $payment['usdAmount'] ) : '',
		);
		foreach ( $fields as $key => $value ) {
			if ( '' !== $value ) {
				$order->update_meta_data( $key, $value );
			}
		}
		$order->save();

		// What was asked (the order): amountOriginal / currencyOriginal.
		$paid_amount   = isset( $payment['amountOriginal'] ) ? (float) $payment['amountOriginal'] : ( isset( $payment['amount'] ) ? (float) $payment['amount'] : 0.0 );
		$paid_currency = strtoupper( sanitize_text_field( isset( $payment['currencyOriginal'] ) ? (string) $payment['currencyOriginal'] : ( isset( $payment['currency'] ) ? (string) $payment['currency'] : '' ) ) );
		// What was CHARGED: amountPaid / currencyPaid when GembaPay sends them (only when the charge was made in the order
		// currency — docs/webhooks.md), else amount / currency (e.g. a RON order PayPal took in EUR). Refunds are made in
		// this currency (since 1.6.7).
		$charge_currency = strtoupper( sanitize_text_field( (string) ( ! empty( $payment['currencyPaid'] ) ? $payment['currencyPaid'] : ( isset( $payment['currency'] ) ? $payment['currency'] : '' ) ) ) );
		$charge_amount   = isset( $payment['amountPaid'] ) && is_numeric( $payment['amountPaid'] ) ? (float) $payment['amountPaid'] : ( isset( $payment['amount'] ) && is_numeric( $payment['amount'] ) ? (float) $payment['amount'] : null );
		// The charged amount must cover the order too — compared only in the same currency (never EUR against RON).
		if ( isset( $payment['amountPaid'] ) && is_numeric( $payment['amountPaid'] ) && $charge_currency === $paid_currency ) {
			$paid_amount = min( $paid_amount, (float) $payment['amountPaid'] );
		}
		$label = GembaPay_Gateway::payment_method_label( $order );
		// Half of the smallest unit of the shop's prices (0.005 for 2 decimals, 0.0005 for 3).
		$tolerance = 0.5 * pow( 10, -max( 0, (int) wc_get_price_decimals() ) );

		// The attempt that took the money and its charge — the target of a refund from WooCommerce. Written before a
		// hold only when the order has no paid attempt yet; the successful payment below always writes it (since 1.6.7).
		$remember = function ( $overwrite ) use ( $order, $paid_id, $charge_currency, $charge_amount ) {
			if ( ! $overwrite && $order->get_meta( '_gembapay_paid_order_id' ) ) {
				return;
			}
			$order->update_meta_data( '_gembapay_paid_order_id', $paid_id );
			if ( preg_match( '/^[A-Z]{3}$/', $charge_currency ) && null !== $charge_amount ) {
				$order->update_meta_data( '_gembapay_charge_currency', $charge_currency );
				$order->update_meta_data( '_gembapay_charge_amount', (string) $charge_amount );
			}
			$order->save();
		};

		// Never ship for less than the order total or in another currency.
		if ( $paid_currency !== strtoupper( $order->get_currency() ) || $paid_amount + $tolerance < (float) $order->get_total() ) {
			$remember( false );
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: paid amount, 2: paid currency, 3: order total, 4: order currency */
					__( 'GembaPay payment received but the amount does not match: paid %1$s %2$s, order total %3$s %4$s. Check before fulfilling.', 'ivanov-payment-gateway-with-gembapay' ),
					$paid_amount,
					$paid_currency,
					$order->get_total(),
					$order->get_currency()
				)
			);
			self::log( 'Order ' . $order->get_id() . ' amount mismatch — on hold' );
			return;
		}

		// Paid after the order was cancelled (e.g. expired, and the stock may be sold): hold it for the merchant
		// instead of reviving it (since 1.6.6).
		if ( $order->has_status( 'cancelled' ) ) {
			$remember( true );
			$order->update_meta_data( '_gembapay_paid_after_cancel', 'yes' );
			$order->set_transaction_id( $reference );
			$order->save();
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: amount, 2: currency, 3: provider reference */
					__( 'GembaPay payment of %1$s %2$s received AFTER this order was cancelled (reference: %3$s). Check the stock, then set the order to Processing — or refund the payment.', 'ivanov-payment-gateway-with-gembapay' ),
					$paid_amount,
					$paid_currency,
					$reference
				)
			);
			self::log( 'Order ' . $order->get_id() . ' paid after cancellation — on hold' );
			return;
		}

		$remember( true );
		$order->update_meta_data( '_gembapay_paid', 'yes' );
		$order->save();
		$order->payment_complete( $reference );
		$order->add_order_note(
			sprintf(
				/* translators: 1: payment method (e.g. Google Pay), 2: amount, 3: currency, 4: provider reference */
				__( 'GembaPay payment completed via %1$s: %2$s %3$s. Reference: %4$s.', 'ivanov-payment-gateway-with-gembapay' ),
				$label ? $label : __( 'GembaPay', 'ivanov-payment-gateway-with-gembapay' ),
				$paid_amount,
				$paid_currency,
				$reference
			) . ( preg_match( '/^[A-Z]{3}$/', $charge_currency ) && $charge_currency !== $paid_currency && null !== $charge_amount
				? ' ' . sprintf(
					/* translators: 1: charged amount, 2: charge currency, 3: order currency */
					__( 'The customer was charged %1$s %2$s (the payment provider does not take %3$s); refunds of this order are made in %2$s.', 'ivanov-payment-gateway-with-gembapay' ),
					$charge_amount,
					$charge_currency,
					$paid_currency
				)
				: '' )
		);
		self::log( 'Order ' . $order->get_id() . ' marked as paid' );
	}

	/**
	 * Refund (full or partial) — from GembaPay, the GembaPay dashboard or the Stripe/PayPal account.
	 * Refunds started from this WooCommerce shop are already recorded and are skipped.
	 *
	 * @param WC_Order $order             Order object.
	 * @param array    $data              Event data.
	 * @param string   $gembapay_order_id The GembaPay order id (payment attempt) the refund is about.
	 */
	private static function handle_payment_refunded( $order, $data, $gembapay_order_id = '' ) {
		$refund  = isset( $data['refund'] ) && is_array( $data['refund'] ) ? $data['refund'] : array();
		$payment = isset( $data['payment'] ) && is_array( $data['payment'] ) ? $data['payment'] : array();
		$id      = isset( $refund['id'] ) ? sanitize_text_field( $refund['id'] ) : '';
		$amount  = isset( $refund['amount'] ) ? (float) $refund['amount'] : 0.0;
		$known   = array_filter( (array) $order->get_meta( '_gembapay_refund_ids' ) );

		if ( '' === $id || in_array( $id, $known, true ) ) {
			return;
		}

		// The refund of a duplicate payment (since 1.6.7): the order itself was paid with another attempt — only a note.
		if ( self::is_other_attempt( $order, $gembapay_order_id ) ) {
			$known[] = $id;
			$order->update_meta_data( '_gembapay_refund_ids', array_values( array_unique( $known ) ) );
			$order->save();
			self::note_other_attempt(
				$order,
				$gembapay_order_id,
				sprintf(
					/* translators: 1: amount, 2: currency */
					__( '%1$s %2$s of it were refunded', 'ivanov-payment-gateway-with-gembapay' ),
					$amount,
					isset( $refund['currency'] ) ? sanitize_text_field( (string) $refund['currency'] ) : ''
				)
			);
			return;
		}

		// A refund started from this shop: GembaPay sends this webhook before it answers our refund
		// request, so the WooCommerce refund already exists — only link the id, never record it twice.
		$pending = GembaPay_Gateway::prune_pending_refunds( (array) $order->get_meta( '_gembapay_refunds_pending' ) );
		if ( isset( $refund['source'] ) && 'api' === $refund['source'] ) {
			foreach ( $pending as $key => $p ) {
				if ( null === $p['amount'] || abs( (float) $p['amount'] - $amount ) < 0.005 ) {
					unset( $pending[ $key ] );
					$known[] = $id;
					$order->update_meta_data( '_gembapay_refunds_pending', $pending );
					$order->update_meta_data( '_gembapay_refund_ids', array_values( array_unique( $known ) ) );
					$order->save();
					self::log( 'Order ' . $order->get_id() . ' refund ' . $id . ' (started in WooCommerce) confirmed' );
					return;
				}
			}
		}

		// Remember the refund id BEFORE recording it, so an overlapping delivery can never record it a second time.
		$known[] = $id;
		$order->update_meta_data( '_gembapay_refund_ids', array_values( array_unique( $known ) ) );
		$order->save();

		$reason = isset( $refund['reason'] ) && $refund['reason'] ? sanitize_text_field( $refund['reason'] ) : __( 'Refunded via GembaPay', 'ivanov-payment-gateway-with-gembapay' );
		$wc     = null;
		// The refund is in the CHARGE currency (since 1.6.7). In another currency than the order (a RON order PayPal took
		// in EUR) the amount cannot be recorded as it is: the whole payment refunded → the rest of the order; a part →
		// a note for the merchant, never "100.50 EUR" recorded as 100.50 RON.
		$refund_currency = isset( $refund['currency'] ) ? strtoupper( sanitize_text_field( (string) $refund['currency'] ) ) : '';
		$other_currency  = '' !== $refund_currency && strtoupper( (string) $order->get_currency() ) !== $refund_currency;
		$record          = $amount;
		$extra           = '';
		if ( $other_currency && ! empty( $payment['fullyRefunded'] ) && (float) $order->get_remaining_refund_amount() <= 0 ) {
			$record = 0.0; // nothing left to record on the order.
		} elseif ( $other_currency ) {
			$record = ! empty( $payment['fullyRefunded'] ) ? (float) $order->get_remaining_refund_amount() : 0.0;
			$extra  = $record > 0
				? ' ' . sprintf(
					/* translators: 1: amount in the order currency, 2: order currency */
					__( 'The whole payment is refunded, so the rest of the order (%1$s %2$s) is recorded as refunded.', 'ivanov-payment-gateway-with-gembapay' ),
					$record,
					$order->get_currency()
				)
				: ' ' . sprintf(
					/* translators: %s: order currency */
					__( 'The refund is in another currency than the order (%s), so it was not recorded automatically — record it with "Refund manually" for the matching amount.', 'ivanov-payment-gateway-with-gembapay' ),
					$order->get_currency()
				);
		}
		if ( $record > 0 && $record <= (float) $order->get_remaining_refund_amount() + 0.0001 ) {
			$wc = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => $record,
					'reason'         => $reason,
					'refund_payment' => false, // the money has already been returned by GembaPay.
					'restock_items'  => false,
				)
			);
		}

		$order = wc_get_order( $order->get_id() ); // reload after the refund.
		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: currency, 3: where the refund was made, 4: refund id */
				__( 'GembaPay refund of %1$s %2$s (made in: %3$s, refund ID: %4$s).', 'ivanov-payment-gateway-with-gembapay' ),
				$amount,
				'' !== $refund_currency ? $refund_currency : $order->get_currency(),
				isset( $refund['source'] ) ? sanitize_text_field( $refund['source'] ) : '',
				$id
			) . $extra . ( ( is_wp_error( $wc ) || ( null === $wc && ! $other_currency ) || ( null === $wc && $record > 0 ) ) ? ' ' . __( 'Could not be recorded as a WooCommerce refund automatically — please check the order.', 'ivanov-payment-gateway-with-gembapay' ) : '' )
		);
		if ( ! empty( $payment['fullyRefunded'] ) && ! $order->has_status( 'refunded' ) && ( null === $wc || is_wp_error( $wc ) ) ) {
			$order->update_status( 'refunded' );
		}
		$order->save();
		self::log( 'Order ' . $order->get_id() . ' refund ' . $id . ' recorded' );
	}

	/**
	 * A refund GembaPay announced (payment.refunded, or a "pending" answer to a refund made here) has FAILED at Stripe or
	 * PayPal: the money did not reach the customer (since 1.6.7). Only a note — the order status and the WooCommerce refund
	 * record stay as they are; the merchant decides (refund again, or contact the customer).
	 *
	 * @param WC_Order $order             Order object.
	 * @param array    $data              Event data (refund, payment, previousStatus).
	 * @param string   $gembapay_order_id The GembaPay order id (payment attempt) the refund is about.
	 */
	private static function handle_refund_failed( $order, $data, $gembapay_order_id = '' ) {
		$refund = isset( $data['refund'] ) && is_array( $data['refund'] ) ? $data['refund'] : array();
		$id     = isset( $refund['id'] ) ? sanitize_text_field( (string) $refund['id'] ) : '';
		$failed = array_filter( (array) $order->get_meta( '_gembapay_failed_refund_ids' ) );
		if ( '' === $id || in_array( $id, $failed, true ) ) {
			return;
		}
		$failed[] = $id;
		$order->update_meta_data( '_gembapay_failed_refund_ids', array_slice( array_values( array_unique( $failed ) ), -self::MAX_EVENT_IDS ) );
		$order->save();

		$amount   = isset( $refund['amount'] ) ? (float) $refund['amount'] : 0.0;
		$currency = isset( $refund['currency'] ) ? sanitize_text_field( (string) $refund['currency'] ) : '';
		if ( self::is_other_attempt( $order, $gembapay_order_id ) ) {
			self::note_other_attempt(
				$order,
				$gembapay_order_id,
				sprintf(
					/* translators: 1: amount, 2: currency */
					__( 'a refund of %1$s %2$s of it FAILED — the money did not reach the customer', 'ivanov-payment-gateway-with-gembapay' ),
					$amount,
					$currency
				)
			);
			return;
		}
		$reason = isset( $refund['failureReason'] ) && $refund['failureReason'] ? sanitize_text_field( (string) $refund['failureReason'] ) : '';
		$code   = isset( $refund['providerFailureCode'] ) && is_string( $refund['providerFailureCode'] ) && preg_match( '/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $refund['providerFailureCode'] ) ? $refund['providerFailureCode'] : '';
		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: currency, 3: refund id, 4: reason from GembaPay */
				__( 'GembaPay: the refund of %1$s %2$s (refund ID: %3$s) FAILED at the payment provider — the money was NOT returned to the customer. %4$s The order and the refund recorded here were not changed: refund again (Refund button or GembaPay dashboard) or contact the customer.', 'ivanov-payment-gateway-with-gembapay' ),
				$amount,
				$currency,
				$id,
				trim( $reason . ( '' !== $code && false === strpos( $reason, '[' . $code . ']' ) ? ' [' . $code . ']' : '' ) )
			)
		);
		self::log( 'Order ' . $order->get_id() . ' refund ' . $id . ' failed at the provider (note added)' );
	}

	/**
	 * Is the event about a payment attempt other than the one that paid the order (since 1.6.7)?
	 *
	 * @param WC_Order $order             Order object.
	 * @param string   $gembapay_order_id GembaPay order id from the event.
	 * @return bool
	 */
	private static function is_other_attempt( $order, $gembapay_order_id ) {
		$paid = (string) $order->get_meta( '_gembapay_paid_order_id' );
		return '' !== $paid && '' !== (string) $gembapay_order_id && $paid !== (string) $gembapay_order_id;
	}

	/**
	 * Note for an event of another payment attempt: the order is not changed.
	 *
	 * @param WC_Order $order             Order object.
	 * @param string   $gembapay_order_id GembaPay order id of that attempt.
	 * @param string   $what              What happened to it.
	 */
	private static function note_other_attempt( $order, $gembapay_order_id, $what ) {
		$order->add_order_note(
			sprintf(
				/* translators: 1: GembaPay order id of the other attempt, 2: what happened, 3: GembaPay order id that paid the order */
				__( 'GembaPay: another payment attempt of this order (%1$s, not the payment of this order, %3$s): %2$s. The order was not changed.', 'ivanov-payment-gateway-with-gembapay' ),
				sanitize_text_field( (string) $gembapay_order_id ),
				$what,
				(string) $order->get_meta( '_gembapay_paid_order_id' )
			)
		);
		self::log( 'Order ' . $order->get_id() . ': event for the other attempt ' . $gembapay_order_id . ' noted only' );
	}

	/**
	 * Declined attempt: not final (the customer can try again), so only a note.
	 *
	 * @param WC_Order $order   Order object.
	 * @param array    $payment Payment data.
	 */
	private static function handle_payment_failed( $order, $payment ) {
		if ( $order->is_paid() ) {
			return;
		}
		$order->add_order_note(
			sprintf(
				/* translators: %s: decline reason */
				__( 'GembaPay: a payment attempt was declined (%s). The customer can still pay until the payment request expires.', 'ivanov-payment-gateway-with-gembapay' ),
				sanitize_text_field( ! empty( $payment['failureMessage'] ) ? $payment['failureMessage'] : ( ! empty( $payment['failureCode'] ) ? $payment['failureCode'] : 'declined' ) )
			)
		);
	}

	/**
	 * Payment request expired unpaid: cancel the order (never a paid one) — but only when it is the order's CURRENT
	 * payment attempt. Every attempt has its own GembaPay order id; an older attempt expiring while the customer is paying
	 * through a newer one must not cancel the order (since 1.6.2).
	 *
	 * @param WC_Order $order             Order object.
	 * @param string   $gembapay_order_id The GembaPay order id the event is about.
	 */
	private static function handle_payment_expired( $order, $gembapay_order_id = '' ) {
		if ( $order->is_paid() || $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			return;
		}
		$current = (string) $order->get_meta( '_gembapay_order_id' );
		if ( '' !== $current && '' !== $gembapay_order_id && $current !== $gembapay_order_id ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: GembaPay order id of the older attempt */
					__( 'GembaPay: an earlier payment attempt (%s) expired; the order stays open for the current attempt.', 'ivanov-payment-gateway-with-gembapay' ),
					sanitize_text_field( $gembapay_order_id )
				)
			);
			return;
		}
		$order->update_status( 'cancelled', __( 'GembaPay payment request expired without payment.', 'ivanov-payment-gateway-with-gembapay' ) );
		self::log( 'Order ' . $order->get_id() . ' cancelled (expired)' );
	}

	/**
	 * Dispute opened: note + hold the order (remember the status to restore if the dispute is won).
	 *
	 * @param WC_Order $order   Order object.
	 * @param array    $dispute Dispute data.
	 */
	private static function handle_dispute_created( $order, $dispute ) {
		$note = sprintf(
			/* translators: 1: amount, 2: currency, 3: reason, 4: provider */
			__( 'GembaPay: the customer disputed this payment (%1$s %2$s, reason: %3$s). Respond in your %4$s account before the deadline.', 'ivanov-payment-gateway-with-gembapay' ),
			isset( $dispute['amount'] ) ? (float) $dispute['amount'] : '',
			isset( $dispute['currency'] ) ? sanitize_text_field( (string) $dispute['currency'] ) : '',
			isset( $dispute['reason'] ) ? sanitize_text_field( (string) $dispute['reason'] ) : '',
			( isset( $dispute['provider'] ) && 'paypal' === $dispute['provider'] ) ? 'PayPal' : 'Stripe'
		);
		$order->update_meta_data( '_gembapay_dispute_id', isset( $dispute['id'] ) ? sanitize_text_field( $dispute['id'] ) : '' );
		if ( $order->has_status( array( 'processing', 'completed' ) ) ) {
			$order->update_meta_data( '_gembapay_status_before_dispute', $order->get_status() );
			$order->save();
			$order->update_status( 'on-hold', $note );
		} else {
			$order->add_order_note( $note );
			$order->save();
		}
	}

	/**
	 * Dispute decided: restore the status when won, note the result when lost.
	 *
	 * @param WC_Order $order   Order object.
	 * @param array    $dispute Dispute data.
	 */
	private static function handle_dispute_closed( $order, $dispute ) {
		$outcome = isset( $dispute['outcome'] ) ? sanitize_text_field( (string) $dispute['outcome'] ) : 'other';
		$before  = $order->get_meta( '_gembapay_status_before_dispute' );
		if ( 'won' === $outcome ) {
			$note = __( 'GembaPay: dispute won — the money stays with you.', 'ivanov-payment-gateway-with-gembapay' );
			if ( $before && $order->has_status( 'on-hold' ) ) {
				$order->update_status( $before, $note );
			} else {
				$order->add_order_note( $note );
			}
		} elseif ( 'lost' === $outcome ) {
			$order->add_order_note( __( 'GembaPay: dispute lost — the money was returned to the customer.', 'ivanov-payment-gateway-with-gembapay' ) );
		} else {
			$order->add_order_note( __( 'GembaPay: dispute closed.', 'ivanov-payment-gateway-with-gembapay' ) );
		}
		$order->delete_meta_data( '_gembapay_status_before_dispute' );
		$order->save();
	}

	/**
	 * Get WooCommerce order by GembaPay order ID
	 *
	 * @param string $gembapay_order_id GembaPay order ID.
	 * @return WC_Order|null
	 */
	private static function get_order_by_gembapay_id( $gembapay_order_id ) {
		// Format: WC-{id}-{timestamp}[-{random}]; the stored id must match exactly.
		if ( preg_match( '/^WC-(\d+)-/', $gembapay_order_id, $matches ) ) {
			$order = wc_get_order( (int) $matches[1] );
			if ( $order && ( $order->get_meta( '_gembapay_order_id' ) === $gembapay_order_id || in_array( $gembapay_order_id, array_filter( (array) $order->get_meta( '_gembapay_order_ids' ) ), true ) ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Get gateway instance
	 *
	 * @return GembaPay_Gateway|null
	 */
	private static function get_gateway() {
		$gateways = WC()->payment_gateways()->payment_gateways();
		return isset( $gateways['gembapay'] ) ? $gateways['gembapay'] : null;
	}

	/**
	 * Send JSON response
	 *
	 * @param int    $status  HTTP status code.
	 * @param string $message Response message.
	 */
	private static function send_response( $status, $message ) {
		status_header( $status );
		header( 'Content-Type: application/json' );
		echo wp_json_encode(
			array(
				'status'  => $status,
				'message' => $message,
			)
		);
		exit;
	}

	/**
	 * Log message
	 *
	 * @param string $message Message to log.
	 */
	private static function log( $message ) {
		$gateway = self::get_gateway();
		if ( $gateway ) {
			$gateway->log( $message );
		}
	}
}
