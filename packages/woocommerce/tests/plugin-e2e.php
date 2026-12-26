<?php
/**
 * End-to-end checks of the WooCommerce plugin in a real WordPress + WooCommerce (run by run-docker-e2e.sh with
 * `wp eval-file`). The GembaPay API is replaced by a stub (pre_http_request on https://api.gembapay.com); webhooks are
 * real signed HTTP requests to the shop's /?wc-api=gembapay_webhook endpoint.
 *
 * Covers audit 26.12.2026: A26-11 (refund currency), A26-44 (payment.refund_failed, pending refunds), A26-59 (events of
 * another payment attempt), A26-99 (key of the paid attempt's mode, Idempotency-Key per shop + retry), A26-100 (amountPaid
 * only in the same currency), A26-136 (deleted order, unique attempt ids). Not part of the plugin zip.
 *
 * @package GembaPay
 */

// phpcs:disable

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

const GP_SECRET   = 'whsec_e2e_secret_value';
const GP_LIVE_KEY = 'gembapay_live_e2eLIVEkey000000000000';
const GP_TEST_KEY = 'gembapay_test_e2eTESTkey000000000000';
// The WordPress container's name (run-docker-e2e.sh passes it; PREFIX changes it) — a fixed name broke every webhook
// check (status 0) whenever the suite ran with another PREFIX.
define( 'GP_HOOK_URL', 'http://' . ( getenv( 'GP_WP_HOST' ) ? getenv( 'GP_WP_HOST' ) : 'gpw2a-wp' ) . '/?wc-api=gembapay_webhook' );

$GLOBALS['gp_pass'] = 0;
$GLOBALS['gp_fail'] = array();
$GLOBALS['gp_calls'] = array();
$GLOBALS['gp_next']  = array();

function gp_ok( $cond, $name ) {
	if ( $cond ) {
		$GLOBALS['gp_pass']++;
		echo "ok   - $name\n";
	} else {
		$GLOBALS['gp_fail'][] = $name;
		echo "FAIL - $name\n";
	}
}

// ── GembaPay API stub ──
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://api.gembapay.com' ) ) {
			return $pre;
		}
		$GLOBALS['gp_calls'][] = array(
			'url'     => $url,
			'headers' => $args['headers'],
			'body'    => isset( $args['body'] ) ? json_decode( $args['body'], true ) : null,
		);
		$r = array_shift( $GLOBALS['gp_next'] );
		if ( null === $r ) {
			return new WP_Error( 'http_request_failed', 'no stubbed response' );
		}
		if ( $r instanceof WP_Error ) {
			return $r;
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $r['body'] ),
			'response' => array( 'code' => $r['code'], 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

function gp_gateway() {
	$gws = WC()->payment_gateways()->payment_gateways();
	return $gws['gembapay'];
}

function gp_fresh( $id ) {
	wp_cache_flush();
	$o = wc_get_order( $id );
	$o->read_meta_data( true );
	return $o;
}

function gp_notes( $id ) {
	wp_cache_flush();
	return array_map(
		function ( $n ) {
			return $n->content;
		},
		wc_get_order_notes( array( 'order_id' => $id ) )
	);
}

function gp_has_note( $id, $needle ) {
	foreach ( gp_notes( $id ) as $n ) {
		if ( false !== strpos( $n, $needle ) ) {
			return true;
		}
	}
	return false;
}

function gp_count_notes( $id, $needle ) {
	return count(
		array_filter(
			gp_notes( $id ),
			function ( $n ) use ( $needle ) {
				return false !== strpos( $n, $needle );
			}
		)
	);
}

function gp_order( $currency, $total ) {
	$p = new WC_Product_Simple();
	$p->set_name( 'Item ' . wp_generate_password( 4, false ) );
	$p->set_regular_price( (string) $total );
	$p->save();
	$o = wc_create_order();
	$o->add_product( $p, 1 );
	$o->set_currency( $currency );
	$o->set_payment_method( 'gembapay' );
	$o->calculate_totals( false );
	$o->save();
	return $o->get_id();
}

// One payment attempt through the real process_payment (the API answer is stubbed). Returns the GembaPay order id.
function gp_attempt( $order_id, $mode = 'test' ) {
	wp_cache_flush();
	$gw           = gp_gateway();
	$gw->testmode = ( 'test' === $mode );
	$GLOBALS['gp_next'][] = array( 'code' => 201, 'body' => array( 'paymentUrl' => 'https://payment.gembapay.com/pay/x', 'expiresAt' => gmdate( 'c', time() + 3600 ), 'amountUsd' => '1' ) );
	$r = $gw->process_payment( $order_id );
	return 'success' === $r['result'] ? (string) gp_fresh( $order_id )->get_meta( '_gembapay_order_id' ) : '';
}

function gp_hook( $event ) {
	static $n = 0;
	if ( ! isset( $event['eventId'] ) ) {
		$event['eventId'] = 'evt_e2e_' . ( ++$n ) . '_' . wp_generate_password( 6, false );
	}
	$body = wp_json_encode( $event );
	$t    = time();
	$sig  = hash_hmac( 'sha256', $t . '.' . $body, GP_SECRET );
	$r    = wp_remote_post( GP_HOOK_URL, array( 'body' => $body, 'timeout' => 30, 'headers' => array( 'Content-Type' => 'application/json', 'X-GembaPay-Signature-V2' => "t=$t,v1=$sig" ) ) );
	if ( is_wp_error( $r ) ) {
		return array( 0, $r->get_error_message() );
	}
	return array( wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ) );
}

function gp_completed( $gp_id, $p, $test_mode = true ) {
	return gp_hook( array( 'event' => 'payment.completed', 'testMode' => $test_mode, 'payment' => array_merge( array( 'orderId' => $gp_id, 'status' => 'completed', 'txHash' => 'REF-' . wp_generate_password( 6, false ) ), $p ) ) );
}

function gp_refund( $order_id, $amount ) {
	wp_cache_flush(); // every admin refund is a fresh request; this process is long-lived (stale order caches)
	return wc_create_refund( array( 'order_id' => $order_id, 'amount' => $amount, 'reason' => 'e2e', 'refund_payment' => true ) );
}

function gp_last_call() {
	return end( $GLOBALS['gp_calls'] );
}

// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$gws = WC()->payment_gateways()->payment_gateways();
if ( empty( $gws['gembapay'] ) ) {
	echo "FAIL - the GembaPay gateway is not registered (is the plugin active?)\n";
	exit( 1 );
}

echo "# A26-11: RON order, PayPal charged EUR\n";
$o1  = gp_order( 'RON', 500 );
$a1  = gp_attempt( $o1 );
$res = gp_completed( $a1, array( 'amount' => 100.5, 'currency' => 'EUR', 'amountOriginal' => 500, 'currencyOriginal' => 'RON', 'paymentProvider' => 'paypal', 'network' => 'paypal' ) );
gp_ok( 200 === $res[0], 'payment.completed accepted (' . $res[0] . ')' );
gp_ok( gp_fresh( $o1 )->has_status( 'processing' ), 'RON order paid in EUR is processing' );
gp_ok( 'EUR' === gp_fresh( $o1 )->get_meta( '_gembapay_charge_currency' ), 'the charge currency (EUR) is remembered' );

$calls = count( $GLOBALS['gp_calls'] );
$r     = gp_refund( $o1, 50 );
gp_ok( is_wp_error( $r ), 'partial refund of 50 RON on an EUR charge is refused' );
gp_ok( count( $GLOBALS['gp_calls'] ) === $calls, 'partial cross-currency refund: no API call (nothing refunded as EUR)' );
gp_ok( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'EUR' ), 'the refusal names the charge currency' );

$GLOBALS['gp_next'][] = array( 'code' => 201, 'body' => array( 'success' => true, 'refund' => array( 'id' => 'rf-full-1', 'amount' => 100.5, 'currency' => 'EUR', 'status' => 'succeeded', 'source' => 'api' ) ) );
$r    = gp_refund( $o1, 500 );
$call = gp_last_call();
gp_ok( ! is_wp_error( $r ), 'full refund of the RON order works' . ( is_wp_error( $r ) ? ' (' . $r->get_error_message() . ')' : '' ) );
gp_ok( isset( $call['body']['currency'] ) && 'EUR' === $call['body']['currency'], 'full refund sends currency EUR' );
gp_ok( ! isset( $call['body']['amount'] ), 'full refund sends no amount (everything left, in EUR)' );
gp_ok( gp_fresh( $o1 )->has_status( 'refunded' ), 'order is refunded' );

echo "# A26-11: incoming refunds in EUR on a RON order\n";
$o6 = gp_order( 'RON', 500 );
$a6 = gp_attempt( $o6 );
gp_completed( $a6, array( 'amount' => 100.5, 'currency' => 'EUR', 'amountOriginal' => 500, 'currencyOriginal' => 'RON', 'paymentProvider' => 'paypal' ) );
$res = gp_hook( array( 'event' => 'payment.refunded', 'testMode' => true, 'refund' => array( 'id' => 'rf-in-1', 'orderId' => $a6, 'amount' => 10, 'currency' => 'EUR', 'status' => 'succeeded', 'source' => 'dashboard' ), 'payment' => array( 'orderId' => $a6, 'amount' => 100.5, 'currency' => 'EUR', 'refundedTotal' => 10, 'remaining' => 90.5, 'fullyRefunded' => false ) ) );
gp_ok( 200 === $res[0], 'payment.refunded (partial, EUR) accepted' );
gp_ok( 0 === count( gp_fresh( $o6 )->get_refunds() ), 'a partial EUR refund is NOT recorded as 10 RON' );
gp_ok( gp_has_note( $o6, 'not recorded automatically' ), 'a note asks the merchant to record it' );
$res = gp_hook( array( 'event' => 'payment.refunded', 'testMode' => true, 'refund' => array( 'id' => 'rf-in-2', 'orderId' => $a6, 'amount' => 90.5, 'currency' => 'EUR', 'status' => 'succeeded', 'source' => 'dashboard' ), 'payment' => array( 'orderId' => $a6, 'amount' => 100.5, 'currency' => 'EUR', 'refundedTotal' => 100.5, 'remaining' => 0, 'fullyRefunded' => true ) ) );
$o   = gp_fresh( $o6 );
gp_ok( abs( (float) $o->get_total_refunded() - 500 ) < 0.001, 'fully refunded in EUR → the whole RON order is recorded refunded (' . $o->get_total_refunded() . ')' );
gp_ok( $o->has_status( 'refunded' ), 'order status refunded' );

echo "# Same currency (EUR): partial refund, key format, pending answer, payment.refund_failed\n";
$o2 = gp_order( 'EUR', 80 );
$a2 = gp_attempt( $o2 );
gp_completed( $a2, array( 'amount' => 80, 'currency' => 'EUR', 'amountOriginal' => 80, 'currencyOriginal' => 'EUR', 'amountPaid' => 80, 'currencyPaid' => 'EUR', 'paymentProvider' => 'stripe', 'paymentMethod' => 'card' ) );
gp_ok( gp_fresh( $o2 )->has_status( 'processing' ), 'EUR order processing (amountPaid in the same currency covers the total)' );
$GLOBALS['gp_next'][] = array( 'code' => 201, 'body' => array( 'refund' => array( 'id' => 'rf-eur-1', 'amount' => 10, 'currency' => 'EUR', 'status' => 'succeeded' ) ) );
$r    = gp_refund( $o2, 10 );
$call = gp_last_call();
gp_ok( ! is_wp_error( $r ), 'partial refund 10 EUR works' );
gp_ok( '10.00' === ( $call['body']['amount'] ?? null ) && 'EUR' === ( $call['body']['currency'] ?? null ), 'sends amount 10.00 + currency EUR' );
$key = $call['headers']['Idempotency-Key'] ?? '';
gp_ok( 1 === preg_match( '/^wc-[0-9a-f]{10}-' . $o2 . '-1-10\.00-[a-z0-9]{12}$/', $key ), 'Idempotency-Key = site hash + order + count + amount + random (' . $key . ')' );

$GLOBALS['gp_next'][] = array( 'code' => 201, 'body' => array( 'refund' => array( 'id' => 'rf-pend-1', 'amount' => 5, 'currency' => 'EUR', 'status' => 'pending', 'failureReason' => 'Sent to the payment provider and waiting for its confirmation.' ) ) );
gp_refund( $o2, 5 );
gp_ok( gp_has_note( $o2, 'has not confirmed it yet' ), 'a pending refund says so in its note' );

$failed = array( 'event' => 'payment.refund_failed', 'eventId' => 'evt_refund_failed_rf-pend-1', 'testMode' => true, 'previousStatus' => 'pending', 'refund' => array( 'id' => 'rf-pend-1', 'orderId' => $a2, 'amount' => 5, 'currency' => 'EUR', 'status' => 'failed', 'source' => 'api', 'failureCode' => 'provider_reported_failure', 'failureReason' => 'The payment provider reported that the refund failed. The money was not returned to the customer.', 'providerFailureCode' => 'expired_or_canceled_card' ), 'payment' => array( 'orderId' => $a2, 'amount' => 80, 'currency' => 'EUR', 'refundedTotal' => 10, 'remaining' => 70, 'fullyRefunded' => false ) );
$status_before = gp_fresh( $o2 )->get_status();
$refunds_before = count( gp_fresh( $o2 )->get_refunds() );
$res = gp_hook( $failed );
gp_ok( 200 === $res[0], 'payment.refund_failed accepted (' . $res[0] . ')' );
gp_ok( gp_has_note( $o2, 'FAILED at the payment provider' ) && gp_has_note( $o2, 'expired_or_canceled_card' ), 'payment.refund_failed → order note with the provider reason code' );
gp_ok( gp_fresh( $o2 )->get_status() === $status_before, 'status stays (' . $status_before . ')' );
gp_ok( count( gp_fresh( $o2 )->get_refunds() ) === $refunds_before, 'the WooCommerce refund records are not touched' );
$res = gp_hook( $failed );
gp_ok( 200 === $res[0] && false !== strpos( $res[1], 'Already processed' ), 'the same delivery again → "Already processed"' );
$failed['eventId'] = 'evt_other_id';
gp_hook( $failed );
gp_ok( 1 === gp_count_notes( $o2, 'FAILED at the payment provider' ), 'one note only, also for a second event id of the same refund' );

echo "# A26-99: retry key only while the outcome is unknown\n";
$o3 = gp_order( 'EUR', 40 );
$a3 = gp_attempt( $o3 );
gp_completed( $a3, array( 'amount' => 40, 'currency' => 'EUR', 'amountOriginal' => 40, 'currencyOriginal' => 'EUR', 'paymentProvider' => 'stripe' ) );
$GLOBALS['gp_next'][] = new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
$r  = gp_refund( $o3, 7 );
$k1 = gp_last_call()['headers']['Idempotency-Key'];
gp_ok( is_wp_error( $r ), 'no answer → error to the merchant' );
$GLOBALS['gp_next'][] = array( 'code' => 201, 'body' => array( 'refund' => array( 'id' => 'rf-retry', 'amount' => 7, 'currency' => 'EUR', 'status' => 'succeeded' ) ) );
gp_refund( $o3, 7 );
gp_ok( gp_last_call()['headers']['Idempotency-Key'] === $k1, 'retrying the same refund reuses the key (never refunded twice)' );
$GLOBALS['gp_next'][] = array( 'code' => 400, 'body' => array( 'error' => 'The payment provider declined the request.', 'code' => 'provider_declined' ) );
gp_refund( $o3, 3 );
$k2 = gp_last_call()['headers']['Idempotency-Key'];
$GLOBALS['gp_next'][] = array( 'code' => 201, 'body' => array( 'refund' => array( 'id' => 'rf-after-400', 'amount' => 3, 'currency' => 'EUR', 'status' => 'succeeded' ) ) );
$r = gp_refund( $o3, 3 );
gp_ok( gp_last_call()['headers']['Idempotency-Key'] !== $k2, 'after a definite 4xx a new attempt gets a new key (no stored 400 for 24 h)' );
gp_ok( ! is_wp_error( $r ), 'and succeeds' );

echo "# A26-99: refund with the key of the PAID attempt's mode\n";
$o4 = gp_order( 'EUR', 20 );
$a4 = gp_attempt( $o4, 'live' );
$b4 = gp_attempt( $o4, 'test' );
gp_completed( $a4, array( 'amount' => 20, 'currency' => 'EUR', 'amountOriginal' => 20, 'currencyOriginal' => 'EUR', 'paymentProvider' => 'stripe' ), false );
gp_ok( gp_fresh( $o4 )->has_status( 'processing' ), 'live attempt paid (the last attempt was test)' );
$GLOBALS['gp_next'][] = array( 'code' => 201, 'body' => array( 'refund' => array( 'id' => 'rf-live', 'amount' => 1, 'currency' => 'EUR', 'status' => 'succeeded' ) ) );
gp_refund( $o4, 1 );
gp_ok( 'Bearer ' . GP_LIVE_KEY === gp_last_call()['headers']['Authorization'], 'refund used the LIVE key' );
gp_ok( $a4 === ( gp_last_call()['body']['orderId'] ?? '' ), 'refund targets the paid attempt' );

echo "# A26-59: events of another payment attempt (duplicate payment)\n";
$o5 = gp_order( 'EUR', 30 );
$a5 = gp_attempt( $o5 );
$b5 = gp_attempt( $o5 );
gp_completed( $a5, array( 'amount' => 30, 'currency' => 'EUR', 'amountOriginal' => 30, 'currencyOriginal' => 'EUR', 'paymentProvider' => 'stripe' ) );
gp_completed( $b5, array( 'amount' => 30, 'currency' => 'EUR', 'amountOriginal' => 30, 'currencyOriginal' => 'EUR', 'paymentProvider' => 'stripe' ) );
gp_ok( gp_has_note( $o5, 'SECOND payment' ), 'duplicate payment noted' );
gp_ok( $a5 === gp_fresh( $o5 )->get_meta( '_gembapay_paid_order_id' ), 'the first payment stays the paid one' );
gp_hook( array( 'event' => 'payment.refunded', 'testMode' => true, 'refund' => array( 'id' => 'rf-dup', 'orderId' => $b5, 'amount' => 30, 'currency' => 'EUR', 'status' => 'succeeded', 'source' => 'dashboard' ), 'payment' => array( 'orderId' => $b5, 'amount' => 30, 'currency' => 'EUR', 'refundedTotal' => 30, 'remaining' => 0, 'fullyRefunded' => true ) ) );
$o = gp_fresh( $o5 );
gp_ok( $o->has_status( 'processing' ), 'refunding the duplicate does NOT mark the order refunded (' . $o->get_status() . ')' );
gp_ok( 0 === count( $o->get_refunds() ), 'no WooCommerce refund for the duplicate' );
gp_ok( gp_has_note( $o5, 'another payment attempt' ), 'a note explains it' );
gp_hook( array( 'event' => 'dispute.created', 'testMode' => true, 'dispute' => array( 'id' => 'dp-dup', 'orderId' => $b5, 'amount' => 30, 'currency' => 'EUR', 'reason' => 'duplicate', 'provider' => 'stripe' ), 'payment' => array( 'orderId' => $b5 ) ) );
gp_ok( gp_fresh( $o5 )->has_status( 'processing' ), 'a dispute on the duplicate does not put the order on hold' );
gp_hook( array( 'event' => 'dispute.created', 'testMode' => true, 'dispute' => array( 'id' => 'dp-real', 'orderId' => $a5, 'amount' => 30, 'currency' => 'EUR', 'reason' => 'fraudulent', 'provider' => 'stripe' ), 'payment' => array( 'orderId' => $a5 ) ) );
gp_ok( gp_fresh( $o5 )->has_status( 'on-hold' ), 'a dispute on the paid payment puts it on hold' );
// SP-07: a late second payment.completed must not lift the dispute hold.
gp_completed( $b5, array( 'amount' => 30, 'currency' => 'EUR', 'amountOriginal' => 30, 'currencyOriginal' => 'EUR', 'paymentProvider' => 'stripe' ) );
$o = gp_fresh( $o5 );
gp_ok( $o->has_status( 'on-hold' ), 'a second payment.completed does not lift the dispute hold (' . $o->get_status() . ')' );
gp_ok( $a5 === $o->get_meta( '_gembapay_paid_order_id' ), 'and does not replace the paid attempt' );

echo "# A26-100: amountPaid below the total (same currency) → on hold\n";
$o8 = gp_order( 'EUR', 80 );
$a8 = gp_attempt( $o8 );
gp_completed( $a8, array( 'amount' => 80, 'currency' => 'EUR', 'amountOriginal' => 80, 'currencyOriginal' => 'EUR', 'amountPaid' => 70, 'currencyPaid' => 'EUR', 'paymentProvider' => 'stripe' ) );
gp_ok( gp_fresh( $o8 )->has_status( 'on-hold' ), 'charged 70 EUR for 80 EUR → on hold' );

echo "# A26-136: deleted order, unique attempt ids\n";
$res = gp_hook( array( 'event' => 'payment.expired', 'testMode' => true, 'payment' => array( 'orderId' => 'WC-987654-1766000000', 'status' => 'expired' ) ) );
gp_ok( 200 === $res[0], 'webhook for a deleted order → 200, not 404 (' . $res[0] . ')' );
$x = GembaPay_API::generate_order_id( 5 );
$y = GembaPay_API::generate_order_id( 5 );
gp_ok( $x !== $y && 1 === preg_match( '/^WC-5-\d+-[a-z0-9]{6}$/', $x ), 'two ids in the same second differ (' . $x . ', ' . $y . ')' );

echo "\n# pass " . $GLOBALS['gp_pass'] . "\n# fail " . count( $GLOBALS['gp_fail'] ) . "\n";
if ( $GLOBALS['gp_fail'] ) {
	echo "FAILED:\n - " . implode( "\n - ", $GLOBALS['gp_fail'] ) . "\n";
	exit( 1 );
}
