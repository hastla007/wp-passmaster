<?php
/**
 * SET-PC-16 (owner decision E5, 30.11.2026: "Frist + ein Wert frei, Staffeln Pro"): buyer
 * self-cancellation in the order portal with a deadline and ONE cancellation fee (fixed per ticket or a
 * percentage of the ticket price), overridable per event; time tiers through the filter
 * wpcap_cancellation_fee. The fee is kept from the refund (refund engine, approval rules, correction
 * document for the refunded part only), shown before confirming, and a repeated submit cancels nothing
 * twice.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

use PassCaptain\BuyerCancellation as BC;
use PassCaptain\EventOverrides;
use PassCaptain\Invoices;
use PassCaptain\Orders;
use PassCaptain\PortalSelfService;
use PassCaptain\Refunds;
use PassCaptain\ServiceFee;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

if ( ! function_exists( 'wp_create_nonce' ) ) { function wp_create_nonce( $a = -1 ) { return 'n'; } }
if ( ! function_exists( 'wp_verify_nonce' ) ) { function wp_verify_nonce( $n, $a = -1 ) { return 'n' === $n ? 1 : false; } }
if ( ! function_exists( 'esc_url' ) ) { function esc_url( $u ) { return (string) $u; } }

echo "SET-PC-16: buyer self-cancellation with cancellation fee\n";
global $wpdb;
$p = $wpdb->prefix;
$bc_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'portal_refund_request_hours' => 0, 'service_fee_ticket_mode' => 'fixed', 'service_fee_ticket_minor' => 150, 'service_fee_order_minor' => 0, 'service_fee_tax' => 'ticket', 'service_fee_refund' => 'retain' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_transients'] = array();
ServiceFee::register();

/** Paid public-checkout order of $qty tickets (25,00 + 1,50 service fee each, 20 % VAT) with a known access token. */
function bc_order( $type, $qty = 2 ) {
	global $wpdb;
	$GLOBALS['wpcap_test_transients'] = array();
	$order = Orders::create( array( 'email' => 'bc-' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => $qty ) ), 'idempotency_key' => 'bc-' . wp_generate_uuid4() ) );
	$id = (int) $order['order_id'];
	Orders::confirm_manual_payment( $id );
	$token = bin2hex( random_bytes( 32 ) );
	$wpdb->update( "{$wpdb->prefix}wpcap_orders", array( 'access_token_hash' => hash( 'sha256', $token ), 'access_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ), array( 'order_id' => $id ) );
	return array( $id, (string) Orders::get( $id )->public_id, $token );
}
function bc_type( $hours_ahead = 168 ) {
	global $wpdb;
	$id = make_type( 100, 10, 2500 );
	$wpdb->update( $wpdb->prefix . 'wpcap_ticket_types', array( 'tax_rate_bp' => 2000 ), array( 'ticket_type_id' => $id ) );
	$occ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$wpdb->prefix}wpcap_ticket_types WHERE ticket_type_id=%d", $id ) );
	$wpdb->update( $wpdb->prefix . 'wpcap_occurrences', array( 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + $hours_ahead * 3600 ) ), array( 'occurrence_id' => $occ ) );
	return $id;
}
function bc_event( $type ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT o.event_id FROM {$wpdb->prefix}wpcap_ticket_types t INNER JOIN {$wpdb->prefix}wpcap_occurrences o ON o.occurrence_id=t.occurrence_id WHERE t.ticket_type_id=%d", $type ) );
}
function bc_tickets( $order_id ) {
	return PortalSelfService::tickets( Orders::get( $order_id ) );
}
function bc_refunds( $order_id ) {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_refunds WHERE order_id=%d ORDER BY refund_id", (int) $order_id ) );
}
function bc_key() { return str_replace( '-', '', wp_generate_uuid4() ); }
function bc_code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : ''; }

// Defaults: off, register entries marked for legal review.
$bc_def = Settings::defaults();
check( 'SET-PC-16: self-cancellation is off by default (previous behaviour)', 0 === $bc_def['portal_self_cancel'] && ! BC::enabled() && 'fixed' === $bc_def['portal_cancel_fee_type'] && 0 === $bc_def['portal_cancel_fee_minor'] && '' === $bc_def['portal_cancel_fee_percent'] );
$bc_legal = true;
foreach ( array( 'portal_self_cancel', 'portal_cancel_hours', 'portal_cancel_fee_type', 'portal_cancel_fee_minor', 'portal_cancel_fee_percent', 'portal_cancel_note' ) as $bc_k ) { $bc_legal = $bc_legal && ! empty( SettingsSchema::get( $bc_k )['legal'] ); }
check( 'SET-PC-16: deadline, fee and note are marked "Rechtsprüfung" in the settings register', $bc_legal );
check( 'SET-PC-16: register validates the fee type and percent', is_wp_error( SettingsSchema::validate_complete( 'portal_cancel_fee_type', 'tiered' ) ) && '12,5' === SettingsSchema::validate_complete( 'portal_cancel_fee_percent', '12,5' ) && is_wp_error( SettingsSchema::validate_complete( 'portal_cancel_fee_percent', 'zehn' ) ) && 500 === SettingsSchema::validate_complete( 'portal_cancel_fee_minor', '5,00' ) );

$bc_type = bc_type();
list( $bc_o, $bc_pub, $bc_tok ) = bc_order( $bc_type );
$bc_rows = bc_tickets( $bc_o );
$bc_html_off = PortalSelfService::portal_html( Orders::get( $bc_o ), $bc_tok, $bc_rows );
check( 'SET-PC-16: off → no self-cancellation card, cancel refused', false === strpos( $bc_html_off, 'wpcap-cancel-form' ) && 'wpcap_cancel_disabled' === bc_code( BC::cancel( $bc_pub, $bc_tok, array( 'idempotency_key' => bc_key(), 'expected_refund_minor' => 0, 'ticket_public_ids' => array( $bc_rows[0]->public_id ) ) ) ) );

// Fixed fee 5,00 per ticket, 48 h deadline.
Settings::update( array( 'portal_self_cancel' => 1, 'portal_cancel_hours' => 48, 'portal_cancel_fee_type' => 'fixed', 'portal_cancel_fee_minor' => 500 ) );
Invoices::issue_for_order( $bc_o );
$bc_order = Orders::get( $bc_o );
$bc_q = BC::quote( $bc_order, array( $bc_rows[0] ) );
check( 'SET-PC-16: quote (fixed): ticket 25,00, service fee 1,50 kept, cancellation fee 5,00, refund 20,00', is_array( $bc_q ) && 2500 === $bc_q['ticket_value_minor'] && 150 === $bc_q['service_fee_kept_minor'] && 500 === $bc_q['cancellation_fee_minor'] && 2000 === $bc_q['refund_minor'] && false === $bc_q['needs_approval'] );
$bc_html = PortalSelfService::portal_html( $bc_order, $bc_tok, $bc_rows );
check( 'SET-PC-16: portal shows the card with deadline, fee and both tickets', false !== strpos( $bc_html, 'class="wpcap-cancel-form"' ) && 2 === substr_count( $bc_html, 'name="ticket_public_ids[]"' ) && false !== strpos( $bc_html, 'stornierbar bis' ) && false !== strpos( $bc_html, 'Stornogebühr: 5,00' ) && false !== strpos( $bc_html, 'wpcap-cancel-quote' ) && false !== strpos( $bc_html, 'Servicegebühr wird bei einer Stornierung' ) );
$bc_qr = BC::quote_request( $bc_pub, $bc_tok, array( 'ticket_public_ids' => array( $bc_rows[0]->public_id ) ) );
check( 'SET-PC-16: quote endpoint answers with the formatted fee and refund', is_array( $bc_qr ) && 2000 === $bc_qr['refund_minor'] && false !== strpos( $bc_qr['refund_formatted'], '20,00' ) && false !== strpos( $bc_qr['cancellation_fee_formatted'], '5,00' ) );
check( 'SET-PC-16: wrong access token is refused', 'wpcap_order_access_denied' === bc_code( BC::quote_request( $bc_pub, str_repeat( 'a', 64 ), array( 'ticket_public_ids' => array( $bc_rows[0]->public_id ) ) ) ) );

$bc_key = bc_key();
check( 'SET-PC-16: without the confirmed amount nothing happens', 'wpcap_cancel_confirm' === bc_code( BC::cancel( $bc_pub, $bc_tok, array( 'idempotency_key' => $bc_key, 'ticket_public_ids' => array( $bc_rows[0]->public_id ) ) ) ) && ! bc_refunds( $bc_o ) );
$bc_changed = BC::cancel( $bc_pub, $bc_tok, array( 'idempotency_key' => $bc_key, 'expected_refund_minor' => 2500, 'ticket_public_ids' => array( $bc_rows[0]->public_id ) ) );
check( 'SET-PC-16: a different confirmed amount → 409 with the current quote, nothing cancelled', 'wpcap_cancel_amount_changed' === bc_code( $bc_changed ) && 2000 === (int) ( $bc_changed->get_error_data()['quote']['refund_minor'] ?? 0 ) && ! bc_refunds( $bc_o ) );
$bc_r = BC::cancel( $bc_pub, $bc_tok, array( 'idempotency_key' => $bc_key, 'expected_refund_minor' => 2000, 'ticket_public_ids' => array( $bc_rows[0]->public_id ) ) );
$bc_rows_db = bc_refunds( $bc_o );
check( 'SET-PC-16: self-cancellation completes without approval: 20,00 back, 5,00 fee + 1,50 service fee kept', is_array( $bc_r ) && 'completed' === $bc_r['status'] && 2000 === $bc_r['amount_minor'] && 500 === $bc_r['cancellation_fee_minor'] && 1 === count( $bc_rows_db ) && 650 === (int) $bc_rows_db[0]->deducted_minor && 150 === (int) $bc_rows_db[0]->fee_kept_minor && BC::SOURCE === (string) $bc_rows_db[0]->source && false !== strpos( (string) $bc_rows_db[0]->reason, 'Stornogebühr' ) );
$bc_t0 = $wpdb->get_row( $wpdb->prepare( "SELECT status,refunded FROM {$p}wpcap_tickets WHERE ticket_id=%d", (int) $bc_rows[0]->ticket_id ) );
check( 'SET-PC-16: the cancelled ticket is refunded/revoked, the other stays valid', 1 === (int) $bc_t0->refunded && 'valid' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$p}wpcap_tickets WHERE ticket_id=%d", (int) $bc_rows[1]->ticket_id ) ) );
check( 'SET-PC-16: order refunded amount = 20,00; audit tickets_self_cancelled with the fee', 2000 === (int) Orders::get( $bc_o )->refunded_minor && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='tickets_self_cancelled' AND object_id=%d", $bc_o ) ) );
$bc_again = BC::cancel( $bc_pub, $bc_tok, array( 'idempotency_key' => $bc_key, 'expected_refund_minor' => 2000, 'ticket_public_ids' => array( $bc_rows[0]->public_id ) ) );
check( 'SET-PC-16: double click (same form key) returns the same cancellation, nothing twice', is_array( $bc_again ) && ! empty( $bc_again['reused'] ) && 2000 === $bc_again['amount_minor'] && 1 === count( bc_refunds( $bc_o ) ) && 2000 === (int) Orders::get( $bc_o )->refunded_minor );
$bc_cn = Invoices::credit_note_for_refund( (int) $bc_rows_db[0]->refund_id );
check( 'SET-PC-16: the correction document covers the refunded 20,00 only (fee is kept revenue)', is_array( $bc_cn ) && 2000 === (int) $bc_cn['total_minor'] );
$bc_rows = bc_tickets( $bc_o );
$bc_last = BC::quote( Orders::get( $bc_o ), array( $bc_rows[1] ) );
check( 'SET-PC-16: the last ticket refunds 20,00 again (earlier kept fees are never returned)', is_array( $bc_last ) && 2000 === $bc_last['refund_minor'] && 500 === $bc_last['cancellation_fee_minor'] );
$bc_r2 = BC::cancel( $bc_pub, $bc_tok, array( 'idempotency_key' => bc_key(), 'expected_refund_minor' => 2000, 'ticket_public_ids' => array( $bc_rows[1]->public_id ) ) );
$bc_sum_tax = 0;
foreach ( bc_refunds( $bc_o ) as $bc_x ) { $bc_sum_tax += (int) $bc_x->amount_minor; }
check( 'SET-PC-16: both tickets cancelled: 40,00 refunded of 53,00 (10,00 fees + 3,00 service fee kept)', is_array( $bc_r2 ) && 'completed' === $bc_r2['status'] && 4000 === $bc_sum_tax && 4000 === (int) Orders::get( $bc_o )->refunded_minor );

// Percentage of the ticket price.
Settings::update( array( 'portal_cancel_fee_type' => 'percent', 'portal_cancel_fee_percent' => '10' ) );
list( $bc_p, $bc_p_pub, $bc_p_tok ) = bc_order( $bc_type, 1 );
$bc_p_rows = bc_tickets( $bc_p );
$bc_pq = BC::quote( Orders::get( $bc_p ), $bc_p_rows );
check( 'SET-PC-16: quote (percent): 10 % of 25,00 = 2,50, refund 22,50 (service fee kept)', is_array( $bc_pq ) && 250 === $bc_pq['cancellation_fee_minor'] && 2250 === $bc_pq['refund_minor'] );
Settings::update( array( 'service_fee_refund' => 'refund' ) );
$bc_pq2 = BC::quote( Orders::get( $bc_p ), $bc_p_rows );
check( 'SET-PC-16: with "Servicegebühr mit erstatten" the fee is on the ticket price only: 2,50 fee, refund 24,00', is_array( $bc_pq2 ) && 250 === $bc_pq2['cancellation_fee_minor'] && 2400 === $bc_pq2['refund_minor'] && 2500 === $bc_pq2['ticket_value_minor'] );
$bc_pr = BC::cancel( $bc_p_pub, $bc_p_tok, array( 'idempotency_key' => bc_key(), 'expected_refund_minor' => 2400, 'ticket_public_ids' => array( $bc_p_rows[0]->public_id ) ) );
check( 'SET-PC-16: percent cancellation pays out 24,00 (service fee 1,50 refunded)', is_array( $bc_pr ) && 2400 === $bc_pr['amount_minor'] && 150 === (int) bc_refunds( $bc_p )[0]->fee_minor && 250 === $bc_pr['cancellation_fee_minor'] );
Settings::update( array( 'service_fee_refund' => 'retain' ) );

// After the deadline: start in 10 h, deadline 48 h.
$bc_soon = bc_type( 10 );
list( $bc_s, $bc_s_pub, $bc_s_tok ) = bc_order( $bc_soon, 1 );
$bc_s_rows = bc_tickets( $bc_s );
check( 'SET-PC-16: after the deadline the ticket is blocked (too_late)', 'too_late' === BC::ticket_block( $bc_s_rows[0], Orders::get( $bc_s ), array() ) );
check( 'SET-PC-16: cancel after the deadline → 409 too_late, nothing refunded', 'wpcap_cancel_ticket_too_late' === bc_code( BC::cancel( $bc_s_pub, $bc_s_tok, array( 'idempotency_key' => bc_key(), 'expected_refund_minor' => 0, 'ticket_public_ids' => array( $bc_s_rows[0]->public_id ) ) ) ) && ! bc_refunds( $bc_s ) );
$bc_s_html = PortalSelfService::portal_html( Orders::get( $bc_s ), $bc_s_tok, $bc_s_rows );
check( 'SET-PC-16: portal explains the deadline instead of offering the ticket', false === strpos( $bc_s_html, 'class="wpcap-cancel-form"' ) && false !== strpos( $bc_s_html, 'Selbst stornieren kannst du nur bis 48 Stunden vor Beginn.' ) );

// Per-event override: 2 h deadline and a fixed 1,00 fee for this event.
$bc_saved_ev = BC::save_event( array( 'event_id' => bc_event( $bc_soon ), 'hours' => '2', 'fee_type' => 'fixed', 'fee' => '1,00' ) );
$bc_cfg = BC::config( bc_event( $bc_soon ) );
check( 'SET-PC-16: event override is saved (EventOverrides area cancellation)', is_array( $bc_saved_ev ) && array( 'hours' => 2, 'fee_type' => 'fixed', 'fee_minor' => 100 ) === EventOverrides::get( bc_event( $bc_soon ), 'cancellation' ) && 2 === $bc_cfg['hours'] && 100 === $bc_cfg['fee_minor'] && $bc_cfg['own'] );
check( 'SET-PC-16: invalid override values are refused', is_wp_error( BC::save_event( array( 'event_id' => bc_event( $bc_soon ), 'hours' => 'x' ) ) ) && is_wp_error( BC::save_event( array( 'event_id' => bc_event( $bc_soon ), 'fee_type' => 'percent', 'fee_percent' => '120' ) ) ) );
check( 'SET-PC-16: other events keep the settings (percent 10 %, 48 h)', 'percent' === BC::config( bc_event( $bc_type ) )['fee_type'] && 48 === BC::config( bc_event( $bc_type ) )['hours'] );
$bc_sq = BC::quote( Orders::get( $bc_s ), $bc_s_rows );
check( 'SET-PC-16: with the event override the ticket can be cancelled for 1,00 (refund 24,00)', '' === BC::ticket_block( $bc_s_rows[0], Orders::get( $bc_s ), array() ) && is_array( $bc_sq ) && 100 === $bc_sq['cancellation_fee_minor'] && 2400 === $bc_sq['refund_minor'] );

// Filter (Pro: time tiers) gets the hours before the start; its result is capped at the ticket value.
$bc_seen = array();
$bc_tier = static function ( $fee, $context, $hours ) use ( &$bc_seen ) {
	$bc_seen = array( $fee, $context, $hours );
	return $hours < 24 ? (int) round( $context['value_minor'] / 2 ) : $fee;
};
add_filter( 'wpcap_cancellation_fee', $bc_tier, 10, 3 );
$bc_fq = BC::quote( Orders::get( $bc_s ), $bc_s_rows );
check( 'SET-PC-16: wpcap_cancellation_fee receives fee, context (event, value, tickets, config) and hours before start', 100 === $bc_seen[0] && bc_event( $bc_soon ) === $bc_seen[1]['event_id'] && 2500 === $bc_seen[1]['value_minor'] && array( (int) $bc_s_rows[0]->ticket_id ) === $bc_seen[1]['ticket_ids'] && 'fixed' === $bc_seen[1]['config']['fee_type'] && $bc_seen[2] > 9 && $bc_seen[2] <= 10 );
check( 'SET-PC-16: a filter tier (50 % within 24 h) replaces the fee: 12,50 → refund 12,50', is_array( $bc_fq ) && 1250 === $bc_fq['cancellation_fee_minor'] && 1250 === $bc_fq['refund_minor'] );
remove_filter( 'wpcap_cancellation_fee', $bc_tier, 10 );
$bc_cap = static function () { return 999999; };
add_filter( 'wpcap_cancellation_fee', $bc_cap );
$bc_cq = BC::quote( Orders::get( $bc_s ), $bc_s_rows );
check( 'SET-PC-16: a filter fee above the ticket value is capped (refund 0,00)', is_array( $bc_cq ) && 2500 === $bc_cq['cancellation_fee_minor'] && 0 === $bc_cq['refund_minor'] );
remove_filter( 'wpcap_cancellation_fee', $bc_cap );
EventOverrides::save( bc_event( $bc_soon ), 'cancellation', array() );

// Fixed fee in the default currency: an order in another currency cannot be self-cancelled.
Settings::update( array( 'portal_cancel_fee_type' => 'fixed', 'portal_cancel_fee_minor' => 500 ) );
list( $bc_c ) = bc_order( $bc_type, 1 );
$bc_c_order = Orders::get( $bc_c );
$bc_c_order->currency = 'USD';
check( 'SET-PC-16: fixed fee and an order in another currency → blocked (currency), request stays possible', 'currency' === BC::ticket_block( bc_tickets( $bc_c )[0], $bc_c_order, array() ) );

// Approval threshold applies: above it the cancellation waits for an approver, tickets stay valid.
Settings::update( array( 'refund_approval_threshold' => 1000 ) );
list( $bc_a, $bc_a_pub, $bc_a_tok ) = bc_order( $bc_type, 1 );
$bc_a_rows = bc_tickets( $bc_a );
$bc_aq = BC::quote( Orders::get( $bc_a ), $bc_a_rows );
$bc_ar = BC::cancel( $bc_a_pub, $bc_a_tok, array( 'idempotency_key' => bc_key(), 'expected_refund_minor' => 2000, 'ticket_public_ids' => array( $bc_a_rows[0]->public_id ) ) );
check( 'SET-PC-16: above the approval threshold the quote says so and the cancellation waits (ticket stays valid)', is_array( $bc_aq ) && true === $bc_aq['needs_approval'] && is_array( $bc_ar ) && 'pending_approval' === $bc_ar['status'] && false !== strpos( $bc_ar['message'], 'Prüfung' ) && 'valid' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$p}wpcap_tickets WHERE ticket_id=%d", (int) $bc_a_rows[0]->ticket_id ) ) );
$bc_a_html = PortalSelfService::portal_html( Orders::get( $bc_a ), $bc_a_tok, bc_tickets( $bc_a ) );
check( 'SET-PC-16: the pending ticket is not offered again', false === strpos( $bc_a_html, 'class="wpcap-cancel-form"' ) );
Settings::update( array( 'refund_approval_threshold' => 0 ) );

// Coexistence with cancellation requests: tickets that can be cancelled directly are not offered as request.
Settings::update( array( 'portal_refund_request_hours' => 2 ) );
list( $bc_m, $bc_m_pub, $bc_m_tok ) = bc_order( $bc_soon, 1 );
list( $bc_n, $bc_n_pub, $bc_n_tok ) = bc_order( $bc_type, 1 );
$bc_m_html = PortalSelfService::portal_html( Orders::get( $bc_m ), $bc_m_tok, bc_tickets( $bc_m ) );
$bc_n_html = PortalSelfService::portal_html( Orders::get( $bc_n ), $bc_n_tok, bc_tickets( $bc_n ) );
check( 'SET-PC-16: after the self-cancel deadline the ticket can still be requested (request form)', false !== strpos( $bc_m_html, 'class="wpcap-refund-form"' ) && false === strpos( $bc_m_html, 'class="wpcap-cancel-form"' ) );
check( 'SET-PC-16: a ticket that can be cancelled directly is not offered as request', false !== strpos( $bc_n_html, 'class="wpcap-cancel-form"' ) && false === strpos( $bc_n_html, 'class="wpcap-refund-form"' ) );
$wpdb->update( "{$p}wpcap_events", array( 'refund_policy' => wp_json_encode( array( 'hours_before' => 1, 'fee_bp' => 1000 ) ) ), array( 'event_id' => bc_event( $bc_type ) ) );
$wpdb->update( "{$p}wpcap_events", array( 'refund_policy' => wp_json_encode( array( 'hours_before' => 1, 'fee_bp' => 1000 ) ) ), array( 'event_id' => bc_event( $bc_soon ) ) );
check( 'SET-PC-16: the event-rule request (Sales\\SelfService) leaves out directly cancellable tickets, keeps the others', array() === PassCaptain\Sales\SelfService::eligible( Orders::get( $bc_n ) ) && 1 === count( PassCaptain\Sales\SelfService::eligible( Orders::get( $bc_m ) ) ) );
check( 'SET-PC-16: portal script has quote/cancel endpoints and the confirmation texts', false !== strpos( (string) file_get_contents( WPCAP_PATH . 'src/OrderPortal.php' ), "cancelQuote:" ) && isset( BC::script_strings()['cancelConfirm'] ) );

update_option( Settings::OPTION, $bc_saved );
Settings::flush();
