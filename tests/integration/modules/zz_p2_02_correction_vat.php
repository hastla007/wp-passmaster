<?php
/**
 * P2-02 (Pass-Captain-Pro review, 23.11.2026): the document API (Api\Invoices::get( $id, 'correction' ))
 * reports net/VAT per rate of a correction exactly as the ledger wpcap_credit_note_lines (print view,
 * PDF, accounting export) – the VAT is no longer apportioned by gross share, so a 0 % rate never gets VAT.
 * Without (usable) ledger rows the breakdown of the print view (Invoices::credit_rates()) is used.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

use PassCaptain\Api\Invoices as P202Api;
use PassCaptain\Invoices;
use PassCaptain\Orders;
use PassCaptain\Refunds;
use PassCaptain\Sales\TaxProfiles;
use PassCaptain\Settings;

echo "P2-02: correction VAT per rate from the ledger\n";
global $wpdb;
$p = $wpdb->prefix;
$p202_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0 ) );

// One occurrence with three ticket types: 11,90 at 19 %, 10,70 at 7 %, 5,00 at 0 %.
$p202_t19 = make_type( 100, 10, 1190 );
$wpdb->update( $p . 'wpcap_ticket_types', array( 'tax_rate_bp' => 1900 ), array( 'ticket_type_id' => $p202_t19 ) );
$p202_occ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $p202_t19 ) );
$wpdb->insert( $p . 'wpcap_ticket_types', array( 'occurrence_id' => $p202_occ, 'name' => 'Ermäßigt', 'price_minor' => 1070, 'currency' => 'EUR', 'capacity' => 100, 'max_per_order' => 10, 'tax_rate_bp' => 700, 'status' => 'active' ) );
$p202_t7 = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'wpcap_ticket_types', array( 'occurrence_id' => $p202_occ, 'name' => 'Spende', 'price_minor' => 500, 'currency' => 'EUR', 'capacity' => 100, 'max_per_order' => 10, 'tax_rate_bp' => 0, 'status' => 'active' ) );
$p202_t0 = (int) $wpdb->insert_id;
// Own place of supply (LU, no profile for the standard class) so the rates of the ticket types apply.
TaxProfiles::set_event_country( (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $p202_occ ) ), 'LU' );

/** Paid, invoiced order 2 × 19 %, 1 × 7 %, 1 × 0 %; returns [order_id, tickets by type]. */
function p202_order() {
	global $p202_t19, $p202_t7, $p202_t0;
	wpcap_test_reset_transients();
	$order = Orders::create( array( 'email' => 'p202-' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $p202_t19, 'quantity' => 2 ), array( 'ticket_type_id' => $p202_t7, 'quantity' => 1 ), array( 'ticket_type_id' => $p202_t0, 'quantity' => 1 ) ), 'idempotency_key' => 'p202-' . wp_generate_uuid4() ) );
	if ( is_wp_error( $order ) ) { return array( 0, array() ); }
	Orders::confirm_manual_payment( $order['order_id'] );
	Invoices::issue_for_order( $order['order_id'] );
	$by_type = array();
	foreach ( tickets( $order['order_id'] ) as $t ) { $by_type[ (int) $t->ticket_type_id ][] = (int) $t->ticket_id; }
	return array( (int) $order['order_id'], $by_type );
}

/** Credit note row of a refund (created on demand, idempotent). */
function p202_credit( $refund ) {
	if ( ! is_array( $refund ) || empty( $refund['refund_id'] ) ) { return null; }
	$credit = Invoices::credit_note_for_refund( (int) $refund['refund_id'] );
	return is_array( $credit ) ? $credit : null;
}

/** Ledger rows per rate (string rate => [net, vat, gross]). */
function p202_ledger( $credit_note_id ) {
	$out = array();
	foreach ( (array) ( Invoices::credit_note_lines( array( $credit_note_id ) )[ $credit_note_id ] ?? array() ) as $row ) {
		$key = (string) ( (int) $row->tax_rate_bp / 100 );
		$prev = $out[ $key ] ?? array( 0, 0, 0 );
		$out[ $key ] = array( $prev[0] + (int) $row->net_minor, $prev[1] + (int) $row->tax_minor, $prev[2] + (int) $row->total_minor );
	}
	return $out;
}

/** API lines per rate as positive amounts (string rate => [net, vat, gross]). */
function p202_api( array $doc, $field = 'lines' ) {
	$out = array();
	foreach ( (array) ( $doc[ $field ] ?? array() ) as $line ) {
		$key = (string) $line['vat_rate'];
		$prev = $out[ $key ] ?? array( 0, 0, 0 );
		$out[ $key ] = array( $prev[0] - (int) $line['net_minor'], $prev[1] - (int) $line['vat_minor'], $prev[2] - (int) $line['gross_minor'] );
	}
	return $out;
}

/** Lines and breakdown add up to the header totals. */
function p202_consistent( array $doc ) {
	foreach ( array( 'lines', 'vat_breakdown' ) as $field ) {
		foreach ( array( 'net_minor', 'vat_minor', 'gross_minor' ) as $col ) {
			if ( array_sum( array_column( $doc[ $field ], $col ) ) !== (int) $doc['totals'][ $col ] ) { return false; }
		}
	}
	return true;
}

// (1) Reviewer reproduction: refund one 19 % ticket and the 7 % ticket.
list( $p202_o1, $p202_k1 ) = p202_order();
$p202_r1 = Refunds::request( $p202_o1, array( $p202_k1[ $p202_t19 ][0] ?? 0, $p202_k1[ $p202_t7 ][0] ?? 0 ), 'P2-02', 'p202-r1', array( 'system' => true ) );
$p202_c1 = p202_credit( $p202_r1 );
$p202_l1 = $p202_c1 ? p202_ledger( (int) $p202_c1['credit_note_id'] ) : array();
$p202_d1 = $p202_c1 ? P202Api::get( (int) $p202_c1['credit_note_id'], 'correction' ) : null;
$p202_a1 = is_array( $p202_d1 ) ? p202_api( $p202_d1 ) : array();
check( 'P2-02: ticket refund 19 % + 7 % completed with a correction of 22,60 / VAT 2,60', is_array( $p202_r1 ) && 'completed' === $p202_r1['status'] && $p202_c1 && 2260 === (int) $p202_c1['total_minor'] && 260 === (int) $p202_c1['tax_minor'] );
check( 'P2-02: ledger 19 %: net 10,00 / VAT 1,90; 7 %: net 10,00 / VAT 0,70', array( '7' => array( 1000, 70, 1070 ), '19' => array( 1000, 190, 1190 ) ) === $p202_l1 );
check( 'P2-02: API lines per rate equal the ledger (VAT 19 % = 190, 7 % = 70, no 0 % line)', $p202_l1 && $p202_l1 === $p202_a1 && 190 === ( $p202_a1['19'][1] ?? null ) && 70 === ( $p202_a1['7'][1] ?? null ) && ! isset( $p202_a1['0'] ) );
check( 'P2-02: API VAT breakdown equals the ledger and lines/breakdown add up to the totals', is_array( $p202_d1 ) && $p202_l1 === p202_api( $p202_d1, 'vat_breakdown' ) && p202_consistent( $p202_d1 ) && -2260 === $p202_d1['totals']['gross_minor'] && -260 === $p202_d1['totals']['vat_minor'] && true === $p202_d1['lines_allocated'] );

// (2) Refund the 7 % and the 0 % ticket: the 0 % line carries no VAT.
list( $p202_o2, $p202_k2 ) = p202_order();
$p202_r2 = Refunds::request( $p202_o2, array( $p202_k2[ $p202_t7 ][0] ?? 0, $p202_k2[ $p202_t0 ][0] ?? 0 ), 'P2-02', 'p202-r2', array( 'system' => true ) );
$p202_c2 = p202_credit( $p202_r2 );
$p202_l2 = $p202_c2 ? p202_ledger( (int) $p202_c2['credit_note_id'] ) : array();
$p202_d2 = $p202_c2 ? P202Api::get( (int) $p202_c2['credit_note_id'], 'correction' ) : null;
$p202_a2 = is_array( $p202_d2 ) ? p202_api( $p202_d2 ) : array();
check( 'P2-02: ledger 7 % + 0 %: 0 % without VAT', array( '0' => array( 500, 0, 500 ), '7' => array( 1000, 70, 1070 ) ) === $p202_l2 );
check( 'P2-02: API 7 % + 0 % equals the ledger, the 0 % line has 0 VAT', $p202_l2 && $p202_l2 === $p202_a2 && 0 === ( $p202_a2['0'][1] ?? null ) && 500 === ( $p202_a2['0'][2] ?? null ) && is_array( $p202_d2 ) && p202_consistent( $p202_d2 ) );

// (3) Amount-only refund across all three rates.
list( $p202_o3 ) = p202_order();
$p202_r3 = Refunds::request_amount( $p202_o3, 1500, 'P2-02 Kulanz', 'p202-r3', array( 'system' => true ) );
$p202_c3 = p202_credit( $p202_r3 );
$p202_l3 = $p202_c3 ? p202_ledger( (int) $p202_c3['credit_note_id'] ) : array();
$p202_d3 = $p202_c3 ? P202Api::get( (int) $p202_c3['credit_note_id'], 'correction' ) : null;
$p202_a3 = is_array( $p202_d3 ) ? p202_api( $p202_d3 ) : array();
check( 'P2-02: amount-only refund is split onto several rates in the ledger', count( $p202_l3 ) >= 2 && 1500 === array_sum( array_column( $p202_l3, 2 ) ) && 0 === ( $p202_l3['0'][1] ?? 0 ) );
check( 'P2-02: amount-only refund – API lines per rate equal the ledger rows', $p202_l3 && $p202_l3 === $p202_a3 && is_array( $p202_d3 ) && $p202_l3 === p202_api( $p202_d3, 'vat_breakdown' ) && p202_consistent( $p202_d3 ) );

// (4) Without ledger rows (old document / deferred upgrade): the print view's breakdown, still no VAT on 0 %.
if ( $p202_c2 ) {
	$p202_cid = (int) $p202_c2['credit_note_id'];
	$p202_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_credit_note_lines WHERE credit_note_id=%d", $p202_cid ), ARRAY_A );
	$wpdb->delete( $p . 'wpcap_credit_note_lines', array( 'credit_note_id' => $p202_cid ) );
	$p202_d4 = P202Api::get( $p202_cid, 'correction' );
	$p202_print = array();
	foreach ( Invoices::credit_rates( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_credit_notes WHERE credit_note_id=%d", $p202_cid ) ) ) as $r ) { $p202_print[ (string) ( $r['rate_bp'] / 100 ) ] = array( $r['net'], $r['tax'], $r['gross'] ); }
	check( 'P2-02: without ledger rows the API follows the print view breakdown (0 % without VAT) and adds up', is_array( $p202_d4 ) && $p202_print === p202_api( $p202_d4 ) && 0 === ( p202_api( $p202_d4 )['0'][1] ?? null ) && p202_consistent( $p202_d4 ) );
	// Ledger rows that do not add up to the header are not used.
	foreach ( $p202_rows as $row ) { unset( $row['credit_note_line_id'] ); $wpdb->insert( $p . 'wpcap_credit_note_lines', $row ); }
	$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_credit_note_lines SET tax_minor=tax_minor+5,net_minor=net_minor-5 WHERE credit_note_id=%d AND tax_rate_bp=700", $p202_cid ) );
	$p202_d5 = P202Api::get( $p202_cid, 'correction' );
	check( 'P2-02: ledger rows that do not add up to the header are ignored (print view breakdown)', is_array( $p202_d5 ) && $p202_print === p202_api( $p202_d5 ) && p202_consistent( $p202_d5 ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_credit_note_lines SET tax_minor=tax_minor-5,net_minor=net_minor+5 WHERE credit_note_id=%d AND tax_rate_bp=700", $p202_cid ) );
	check( 'P2-02: restored ledger rows are used again', p202_ledger( $p202_cid ) === p202_api( (array) P202Api::get( $p202_cid, 'correction' ) ) );
}

update_option( Settings::OPTION, $p202_saved );
Settings::flush();
