<?php
/**
 * SET-PC-35 (owner decision E5, 30.11.2026): the per-ticket service fee is a fixed amount (default,
 * unchanged) or a percentage of the ticket price with a minimum and maximum (minor units of the default
 * currency). It applies wherever the fee is computed: shown prices (card, REST display_price_minor),
 * order totals and fee lines (tax like the ticket), refunds and partner settlements.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

use PassCaptain\Frontend\Format;
use PassCaptain\Orders;
use PassCaptain\Partners\Repository as Partners;
use PassCaptain\Partners\Settlements;
use PassCaptain\Refunds;
use PassCaptain\ServiceFee;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

if ( ! function_exists( 'locate_template' ) ) { function locate_template( $t ) { return ''; } }
if ( ! function_exists( 'wpautop' ) ) { function wpautop( $t ) { return '<p>' . $t . '</p>'; } }
if ( ! function_exists( 'wp_enqueue_script' ) ) { function wp_enqueue_script( ...$a ) {} }
if ( ! function_exists( 'wp_enqueue_style' ) ) { function wp_enqueue_style( ...$a ) {} }

echo "SET-PC-35: percentage service fee\n";
global $wpdb;
$p = $wpdb->prefix;
$sp_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 150, 'service_fee_order_minor' => 0, 'service_fee_tax' => 'ticket', 'service_fee_refund' => 'refund', 'service_fee_to_partner' => 0 ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
ServiceFee::register();

$sp_defaults = Settings::defaults();
check( 'SET-PC-35: default stays the fixed fee (mode fixed, no percent, no bounds)', 'fixed' === $sp_defaults['service_fee_ticket_mode'] && '' === $sp_defaults['service_fee_ticket_percent'] && 0 === $sp_defaults['service_fee_ticket_min_minor'] && 0 === $sp_defaults['service_fee_ticket_max_minor'] );
function sp_type( $price ) {
	global $wpdb;
	$id = make_type( 100, 10, $price );
	$wpdb->update( $wpdb->prefix . 'wpcap_ticket_types', array( 'tax_rate_bp' => 2000 ), array( 'ticket_type_id' => $id ) );
	return $id;
}
function sp_order( $type, $qty ) {
	$GLOBALS['wpcap_test_transients'] = array();
	$order = Orders::create( array( 'email' => 'sp-' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => $qty ) ), 'idempotency_key' => 'sp-' . wp_generate_uuid4() ) );
	if ( is_wp_error( $order ) ) { return $order; }
	Orders::confirm_manual_payment( (int) $order['order_id'] );
	return $order;
}
function sp_fee_lines( $order_id ) {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND fee_kind<>'' ORDER BY item_id", (int) $order_id ) );
}
$sp_mid = sp_type( 2500 );
$sp_low = sp_type( 800 );
$sp_high = sp_type( 9000 );
$sp_type_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $sp_mid ) );
check( 'SET-PC-35: fixed mode unchanged (1,50 per ticket whatever the price)', 150 === ServiceFee::per_ticket( $sp_type_row ) && 2650 === ServiceFee::shown_unit( $sp_type_row ) );

// Settings register: choice, percent text and bounds in the default currency.
check( 'SET-PC-35: the register validates the mode and the percent', is_wp_error( SettingsSchema::validate_complete( 'service_fee_ticket_mode', 'tiered' ) ) && '7,5' === SettingsSchema::validate_complete( 'service_fee_ticket_percent', '7.5' ) && is_wp_error( SettingsSchema::validate_complete( 'service_fee_ticket_percent', '150' ) ) && 120 === SettingsSchema::validate_complete( 'service_fee_ticket_min_minor', '1,20' ) );
$sp_jpy_settings = array( 'default_currency' => Settings::get( 'default_currency' ), 'currencies' => Settings::get( 'currencies' ) );
Settings::update( array( 'currencies' => 'EUR,JPY', 'default_currency' => 'JPY' ) );
check( 'SET-PC-35: amounts are entered in the default currency\'s decimals (JPY 0: "150" = 150)', 150 === SettingsSchema::validate( 'service_fee_ticket_max_minor', '150' ) && 150 === SettingsSchema::validate( 'service_fee_ticket_minor', '150' ) );
Settings::update( $sp_jpy_settings );
check( 'SET-PC-35: EUR keeps two decimals ("1,50" = 150)', 150 === SettingsSchema::validate( 'service_fee_ticket_min_minor', '1,50' ) );

// 10 %, at least 1,00, at most 5,00.
Settings::update( array( 'service_fee_ticket_mode' => 'percent', 'service_fee_ticket_percent' => '10', 'service_fee_ticket_min_minor' => 100, 'service_fee_ticket_max_minor' => 500 ) );
$sp_cfg = ServiceFee::config();
check( 'SET-PC-35: config reads mode, rate and bounds', 'percent' === $sp_cfg['ticket_mode'] && 1000 === $sp_cfg['ticket_bp'] && 100 === $sp_cfg['ticket_min_minor'] && 500 === $sp_cfg['ticket_max_minor'] );
check( 'SET-PC-35: 10 % of 25,00 = 2,50; minimum 1,00 for 8,00; maximum 5,00 for 90,00; free = 0', 250 === ServiceFee::percent_fee( 2500, $sp_cfg ) && 100 === ServiceFee::percent_fee( 800, $sp_cfg ) && 500 === ServiceFee::percent_fee( 9000, $sp_cfg ) && 0 === ServiceFee::percent_fee( 0, $sp_cfg ) );
check( 'SET-PC-35: rounding half up to the minor unit (7,5 % of 10,10 = 0,7575 → 0,76)', 76 === ServiceFee::percent_fee( 1010, array( 'ticket_bp' => 750, 'ticket_min_minor' => 0, 'ticket_max_minor' => 0 ) ) );
check( 'SET-PC-35: an own fixed fee of the ticket type wins over the percentage', 90 === ServiceFee::per_ticket( (object) array( 'price_minor' => 2500, 'service_fee_minor' => 90 ) ) && 0 === ServiceFee::per_ticket( (object) array( 'price_minor' => 2500, 'service_fee_minor' => 0 ) ) );
check( 'SET-PC-35: admin label names rate and bounds', false !== strpos( ServiceFee::setting_label( 'EUR' ), '10 %' ) && false !== strpos( ServiceFee::setting_label( 'EUR' ), 'mind.' ) && false !== strpos( ServiceFee::setting_label( 'EUR' ), 'höchstens' ) );

// Display: shown unit price and REST display_price_minor follow the percentage of the current price.
check( 'SET-PC-35: shown price incl. 10 % (25,00 → 27,50) and for a price rule unit (20,00 → 22,00)', 2750 === ServiceFee::shown_unit( $sp_type_row ) && 2200 === ServiceFee::shown_unit( $sp_type_row, 2000 ) );
$sp_occ = (int) $sp_type_row->occurrence_id;
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_occurrences SET starts_at=%s WHERE occurrence_id=%d", gmdate( 'Y-m-d H:i:s', time() + 120 ), $sp_occ ) ); // First upcoming date (REST lists 100).
Orders::flush_availability_cache();
$sp_rest = PassCaptain\Rest\Controller::events( new WP_REST_Request( 'GET', '/pass-captain/v1/events' ) );
$sp_rest = $sp_rest instanceof WP_REST_Response ? $sp_rest->get_data() : $sp_rest;
$sp_ticket = null;
foreach ( (array) $sp_rest as $sp_e ) {
	if ( (int) ( $sp_e['occurrence_id'] ?? 0 ) !== $sp_occ ) { continue; }
	foreach ( $sp_e['tickets'] as $sp_t ) { if ( $sp_mid === $sp_t['ticket_type_id'] ) { $sp_ticket = $sp_t; } }
}
check( 'SET-PC-35: REST /events display_price_minor and service_fee_minor follow the percentage', is_array( $sp_ticket ) && 2500 === $sp_ticket['price_minor'] && 250 === $sp_ticket['service_fee_minor'] && 2750 === $sp_ticket['display_price_minor'] );
$sp_html = PassCaptain\PublicEvents::render_shortcode( array( 'occurrence' => $sp_occ ) );
check( 'SET-PC-35: the event card shows the price incl. the percentage fee', false !== strpos( $sp_html, Format::money( 2750, 'EUR' ) ) && false !== strpos( $sp_html, 'inkl. ' . Format::money( 250, 'EUR' ) . ' Servicegebühr' ) );

// Order totals and fee lines (tax like the ticket line).
$sp_o1 = sp_order( $sp_mid, 2 );
$sp_lines = is_wp_error( $sp_o1 ) ? array() : sp_fee_lines( $sp_o1['order_id'] );
check( 'SET-PC-35: order 2 × 25,00 + 2 × 2,50 = 55,00 with one fee line (unit 2,50, VAT of the ticket)', ! is_wp_error( $sp_o1 ) && 5500 === (int) $sp_o1['total_minor'] && 500 === (int) $sp_o1['service_fee_minor'] && 1 === count( $sp_lines ) && 250 === (int) $sp_lines[0]->unit_price_minor && 500 === (int) $sp_lines[0]->line_total_minor && 2000 === (int) $sp_lines[0]->tax_rate_bp && Orders::gross_tax( 500, 2000 ) === (int) $sp_lines[0]->tax_minor );
$sp_o2 = sp_order( $sp_low, 1 );
$sp_o3 = sp_order( $sp_high, 1 );
check( 'SET-PC-35: minimum and maximum apply at checkout (8,00 + 1,00; 90,00 + 5,00)', ! is_wp_error( $sp_o2 ) && 900 === (int) $sp_o2['total_minor'] && ! is_wp_error( $sp_o3 ) && 9500 === (int) $sp_o3['total_minor'] );
$sp_snap = json_decode( (string) Orders::get( (int) $sp_o1['order_id'] )->price_snapshot, true );
check( 'SET-PC-35: the fee is frozen in the price snapshot', 500 === (int) ( $sp_snap['service_fee']['ticket_minor'] ?? 0 ) );
$sp_inv = PassCaptain\Invoices::issue_for_order( (int) $sp_o1['order_id'] );
$sp_inv_lines = is_array( $sp_inv ) ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_invoice_lines WHERE invoice_id=%d ORDER BY invoice_line_id", (int) $sp_inv['invoice_id'] ) ) : array();
check( 'SET-PC-35: the invoice lines add up to 55,00 incl. the fee position', 2 === count( $sp_inv_lines ) && 5500 === array_sum( array_map( static fn( $l ) => (int) $l->total_minor, $sp_inv_lines ) ) );

// Refund on the buyer's wish with "mit erstatten": the percentage fee of the ticket goes back.
$sp_t = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE order_id=%d ORDER BY ticket_id", (int) $sp_o1['order_id'] ) ) );
$sp_r = Refunds::request( (int) $sp_o1['order_id'], array( $sp_t[0] ), 'Kulanz', 'sp-r1' );
check( 'SET-PC-35: refund of one ticket returns 25,00 + its 2,50 fee', is_array( $sp_r ) && 2750 === (int) $sp_r['amount_minor'] && 250 === (int) $sp_r['fee_minor'] );
Settings::update( array( 'service_fee_refund' => 'retain' ) );
$sp_r2 = Refunds::request( (int) $sp_o1['order_id'], array(), 'Rest', 'sp-r2' );
check( 'SET-PC-35: with "einbehalten" the percentage fee is kept (25,00 back, 2,50 kept)', is_array( $sp_r2 ) && 2500 === (int) $sp_r2['amount_minor'] && 250 === (int) $sp_r2['fee_kept_minor'] );

// Partner settlement: the percentage fee is operator revenue and shown separately.
$sp_month = gmdate( 'Y-m' );
$sp_event = (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $sp_high ) ) ) );
$sp_partner_id = Partners::save( array( 'name' => 'SP Veranstalter', 'currency' => 'EUR', 'commission_bp' => 0, 'settlement_start' => $sp_month . '-01' ) );
Partners::set_events( $sp_partner_id, array( $sp_event ) );
$sp_calc = Settlements::compute( Partners::get( $sp_partner_id ), $sp_month );
check( 'SET-PC-35: settlement counts the ticket (90,00) and shows the 5,00 fee separately', 9000 === (int) $sp_calc['totals']['sales_gross'] && 500 === (int) $sp_calc['totals']['service_fee']['gross'] );

update_option( Settings::OPTION, $sp_saved );
Settings::flush();
