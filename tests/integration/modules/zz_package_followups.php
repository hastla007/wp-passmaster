<?php
/**
 * Packages / combo tickets: follow-ups of 30.11.2026 (TODO "Pakete/Kombi-Tickets: Folgeaufgaben").
 *
 * (3) Attendee data per package ticket: asked per component ticket in the own checkout (data-components),
 *     at the box office and in the WooCommerce checkout, validated like single tickets of the component type.
 * (7) Quota pools of series, pass capacity and allocations (holds, buyer limits) count only tickets: add-on
 *     products and package lines use no place; the ticket components of a package count like single tickets.
 * (8) Box office: packages as their own table; a sale creates the same order lines as the online checkout.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

use PassCaptain\Allocations\BuyerLimits;
use PassCaptain\Allocations\Capacity as AllocCapacity;
use PassCaptain\Allocations\Holds;
use PassCaptain\Orders;
use PassCaptain\Passes\Capacity as PassCapacity;
use PassCaptain\Passes\Definitions;
use PassCaptain\Sales\Packages;
use PassCaptain\Series\Pools;
use PassCaptain\Settings;

echo "Packages: follow-ups (attendees, pools/allocations, box office)\n";
global $wpdb;
$p = $wpdb->prefix;
$pf_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'auto_refund_cancelled' => 0 ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$pf_user_before = $GLOBALS['wpcap_test_user_id'] ?? null;

/** Saturday day ticket (25 €), Sunday day ticket (30 €), parking add-on on Saturday (10 €), package "Wochenende" (50 €). */
function pf_setup( $sat_seats = 0, $sun_seats = 0 ) {
	global $wpdb;
	$p = $wpdb->prefix;
	$sat = make_type( 0, 10, 2500, $sat_seats );
	$occ_sat = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $sat ) );
	$event = (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $occ_sat ) );
	$wpdb->update( "{$p}wpcap_ticket_types", array( 'tax_rate_bp' => 1900, 'name' => 'Tagesticket Samstag' ), array( 'ticket_type_id' => $sat ) );
	$wpdb->insert( "{$p}wpcap_occurrences", array( 'event_id' => $event, 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + 8 * 86400 ), 'timezone' => 'Europe/Vienna', 'location' => 'Wien', 'capacity' => $sun_seats, 'status' => 'scheduled' ) );
	$occ_sun = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sun, 'name' => 'Tagesticket Sonntag', 'price_minor' => 3000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active', 'tax_rate_bp' => 1900 ) );
	$sun = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active', 'tax_rate_bp' => 700, 'kind' => 'addon', 'attendee_name' => 'off' ) );
	$parking = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Wochenende', 'price_minor' => 5000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'status' => 'active', 'tax_rate_bp' => 0, 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $sat => 1, $sun => 1, $parking => 1 ) ) ) );
	return array( 'sat' => $sat, 'sun' => $sun, 'parking' => $parking, 'package' => (int) $wpdb->insert_id, 'occ_sat' => $occ_sat, 'occ_sun' => $occ_sun, 'event' => $event );
}
function pf_order( array $items, array $attendees = array(), array $internal = array( 'skip_rate_limit' => true ), $email = '' ) {
	$GLOBALS['wpcap_test_transients'] = array();
	$lines = array();
	foreach ( $items as $type => $qty ) { $lines[] = array( 'ticket_type_id' => $type, 'quantity' => $qty ); }
	return Orders::create( array( 'email' => '' !== $email ? $email : 'pf-' . uniqid() . '@example.com', 'items' => $lines, 'attendees' => $attendees, 'idempotency_key' => 'pf-' . wp_generate_uuid4() ), $internal );
}
function pf_lines( $order_id ) {
	global $wpdb;
	$out = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ticket_type_id,quantity,line_total_minor FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND fee_kind='' ORDER BY ticket_type_id", (int) $order_id ) ) as $row ) {
		$out[] = array( (int) $row->ticket_type_id, (int) $row->quantity, (int) $row->line_total_minor );
	}
	return $out;
}
function pf_names( $order_id ) {
	global $wpdb;
	return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT a.attendee_name FROM {$wpdb->prefix}wpcap_ticket_assignments a INNER JOIN {$wpdb->prefix}wpcap_tickets t ON t.ticket_id=a.ticket_id WHERE t.order_id=%d ORDER BY t.ticket_type_id,t.ticket_id", (int) $order_id ) ) );
}

/* ------------------------------------------------------------------------------------------------
 * (3) Attendee data per package ticket.
 * ---------------------------------------------------------------------------------------------- */
$f = pf_setup();
$wpdb->update( "{$p}wpcap_ticket_types", array( 'attendee_name' => 'required' ), array( 'ticket_type_id' => $f['sun'] ) );
$wpdb->insert( "{$p}wpcap_participant_fields", array( 'ticket_type_id' => $f['sat'], 'field_key' => 'groesse', 'label' => 'T-Shirt-Größe', 'field_type' => 'text', 'required' => 1, 'position' => 1, 'status' => 'active' ) );
$pf_field = (int) $wpdb->insert_id;

$pf_missing = pf_order( array( $f['package'] => 1 ) );
check( 'PF3 checkout: a package ticket is validated like a single ticket (required field of the component missing → refused)', is_wp_error( $pf_missing ) && (int) ( $pf_missing->get_error_data()['ticket_type_id'] ?? 0 ) === $f['sat'] );
$pf_no_name = pf_order( array( $f['package'] => 1 ), array( array( 'ticket_type_id' => $f['sat'], 'answers' => array( 'groesse' => 'M' ) ) ) );
check( 'PF3 checkout: "Name required" of a component type applies to its package tickets', is_wp_error( $pf_no_name ) && (int) ( $pf_no_name->get_error_data()['ticket_type_id'] ?? 0 ) === $f['sun'] );
$pf_ok = pf_order( array( $f['package'] => 1 ), array( array( 'ticket_type_id' => $f['sat'], 'name' => 'Ada Samstag', 'answers' => array( 'groesse' => 'M' ) ), array( 'ticket_type_id' => $f['sun'], 'name' => 'Ada Sonntag' ) ) );
if ( ! is_wp_error( $pf_ok ) ) { Orders::confirm_manual_payment( (int) $pf_ok['order_id'] ); }
$pf_sat_ticket = is_wp_error( $pf_ok ) ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d", (int) $pf_ok['order_id'], $f['sat'] ) );
check( 'PF3 checkout: attendee entries with the component type are stored on the package tickets (names, answer)', ! is_wp_error( $pf_ok ) && array( 'Ada Samstag', 'Ada Sonntag' ) === pf_names( (int) $pf_ok['order_id'] ) && 'M' === $wpdb->get_var( $wpdb->prepare( "SELECT answer FROM {$p}wpcap_participant_answers WHERE ticket_id=%d AND field_id=%d", $pf_sat_ticket, $pf_field ) ) );
if ( is_wp_error( $pf_ok ) ) { echo '  note: ' . $pf_ok->get_error_code() . ' ' . $pf_ok->get_error_message() . "\n"; }
$pf_comp = pf_order( array( $f['package'] => 1 ), array(), array( 'skip_rate_limit' => true, 'comp' => true, 'key_namespace' => 'comp', 'source' => 'comp' ) );
check( 'PF3 complimentary tickets: packages keep the comp rule (attendee data may be completed later)', ! is_wp_error( $pf_comp ) || 'wpcap_attendee_required' !== $pf_comp->get_error_code() );

// Card data and template: the package lists its ticket components with their attendee settings.
$pf_listing = PassCaptain\PublicEvents::listing_data( array( (object) array( 'event_id' => $f['event'], 'name' => 'PF Event', 'description' => '', 'occurrence_id' => $f['occ_sat'], 'location' => 'Wien' ) ) );
$pf_card = null;
foreach ( $pf_listing[ $f['occ_sat'] ] ?? array() as $pf_t ) { if ( $f['package'] === (int) $pf_t->ticket_type_id ) { $pf_card = $pf_t; } }
$pf_att = $pf_card ? (array) ( $pf_card->package_attendees ?? array() ) : array();
check( 'PF3 card data: package_attendees = ticket components (no add-on) with quantity, fields and name mode', 2 === count( $pf_att ) && $f['sat'] === $pf_att[0]['type'] && 1 === $pf_att[0]['quantity'] && 'groesse' === ( $pf_att[0]['fields'][0]['key'] ?? '' ) && $f['sun'] === $pf_att[1]['type'] && true === $pf_att[1]['name_required'] && 'required' === $pf_att[1]['attendee_name'] );
$pf_tpl = (string) file_get_contents( WPCAP_PATH . 'templates/event-card.php' );
$pf_js = (string) file_get_contents( WPCAP_PATH . 'assets/checkout.js' );
check( 'PF3 card template: the package input carries data-components; checkout.js renders blocks per component ticket', false !== strpos( $pf_tpl, 'data-components="' ) && false !== strpos( $pf_tpl, 'package_attendees' ) && false !== strpos( $pf_js, 'dataset.components' ) && false !== strpos( $pf_js, 'packageTicket' ) );

// Helpers.
check( 'PF3 Packages::ticket_quantities: a package stands for its ticket components (add-on left out), other types stay', array( $f['sat'] => 2, $f['sun'] => 2 ) == Packages::ticket_quantities( array( $f['package'] => 2 ) ) && array( 99999999 => 1 ) === Packages::ticket_quantities( array( 99999999 => 1 ) ) );
$pf_with = Packages::with_components( array( $f['package'] ) );
sort( $pf_with );
$pf_expect = array( $f['sat'], $f['sun'], $f['parking'], $f['package'] );
sort( $pf_expect );
check( 'PF3 Packages::with_components: package id plus all its component ids', $pf_expect === $pf_with );

// WooCommerce checkout: the requirements of a package product are its component tickets.
$pf_req = PassCaptain\Integrations\WooCommerce\Attendees::requirements( array( $f['package'] => 2 ) );
$pf_req_types = array_column( $pf_req, 'quantity', 'ticket_type_id' );
check( 'PF3 WooCommerce: a package in the cart asks attendee data per component ticket (2 × Samstag with field, 2 × Sonntag with name)', array( $f['sat'] => 2, $f['sun'] => 2 ) == $pf_req_types && ! isset( $pf_req_types[ $f['package'] ] ) );
$pf_norm_bad = PassCaptain\Integrations\WooCommerce\Attendees::normalize( array( $f['sat'] => array( array( 'name' => 'X', 'answers' => array( 'groesse' => 'L' ) ) ) ), array( $f['package'] => 1 ) );
$pf_norm = PassCaptain\Integrations\WooCommerce\Attendees::normalize( array( $f['sat'] => array( array( 'name' => 'X', 'answers' => array( 'groesse' => 'L' ) ) ), $f['sun'] => array( array( 'name' => 'Y' ) ) ), array( $f['package'] => 1 ) );
check( 'PF3 WooCommerce: missing required data of a package ticket is refused, complete data is accepted with the component types', is_wp_error( $pf_norm_bad ) && is_array( $pf_norm ) && array( $f['sat'], $f['sun'] ) === array_column( $pf_norm, 'ticket_type_id' ) );
$pf_wc = make_wc_order( 99811, $f['package'], 1, '50.00', '0' );
$pf_wc->update_meta_data( PassCaptain\Integrations\WooCommerce\OrderAdapter::ATTENDEE_META, $pf_norm );
$pf_wc_core = PassCaptain\Integrations\WooCommerce\OrderAdapter::reserve( $pf_wc );
check( 'PF3 WooCommerce: the reserved order carries the package tickets\' attendee data', is_int( $pf_wc_core ) && 3 === count( array_filter( pf_lines( $pf_wc_core ), static fn( $l ) => $l[2] > 0 ) ) );
if ( ! is_int( $pf_wc_core ) ) { echo '  note woo: ' . ( is_wp_error( $pf_wc_core ) ? $pf_wc_core->get_error_code() . ' ' . $pf_wc_core->get_error_message() : var_export( $pf_wc_core, true ) ) . "\n"; }

/* ------------------------------------------------------------------------------------------------
 * (8) Box office: own table for packages, same order lines as online, attendees per component ticket.
 * ---------------------------------------------------------------------------------------------- */
PassCaptain\Modules\BoxOffice::register();
$GLOBALS['wpcap_test_user_id'] = 1;
$pf_types = PassCaptain\BoxOffice\Service::ticket_types( $f['occ_sat'] );
$pf_pos_pkg = null;
foreach ( $pf_types as $pf_t ) { if ( $f['package'] === $pf_t['ticket_type_id'] ) { $pf_pos_pkg = $pf_t; } }
check( 'PF8 box office data: the package has kind "package", its contents and the ticket components with their fields', $pf_pos_pkg && 'package' === $pf_pos_pkg['kind'] && false !== strpos( $pf_pos_pkg['contents'], 'Parkplatz' ) && 2 === count( $pf_pos_pkg['components'] ) && 'groesse' === ( $pf_pos_pkg['components'][0]['fields'][0]['key'] ?? '' ) && true === $pf_pos_pkg['components'][0]['fields'][0]['required'] );
PassCaptain\BoxOffice\Service::open_session( 0 );
$_GET = array( 'page' => 'wpcap-boxoffice', 'occurrence_id' => (string) $f['occ_sat'] );
ob_start();
try { PassCaptain\BoxOffice\Page::render(); } catch ( Throwable $e ) { echo 'EXCEPTION ' . $e->getMessage(); }
$pf_html = (string) ob_get_clean();
$_GET = array();
$pf_main = preg_match( '#<table class="widefat striped">.*?</table>#s', $pf_html, $pf_m ) ? $pf_m[0] : '';
check( 'PF8 box office page: packages in their own table "Pakete & Kombi-Tickets" (data-kind="package", data-components), not among the ticket types', false !== strpos( $pf_html, 'Pakete &amp; Kombi-Tickets' ) && 1 === preg_match( '#<tr data-type="' . $f['package'] . '" data-kind="package"[^>]*data-components="#', $pf_html ) && false === strpos( $pf_main, 'data-type="' . $f['package'] . '"' ) && false !== strpos( $pf_main, 'data-type="' . $f['sat'] . '"' ) && false === strpos( $pf_html, 'EXCEPTION' ) );
check( 'PF8 box office page: the package row names the package, its contents and the required data per ticket', false !== strpos( $pf_html, 'Wochenende (Paket)' ) && false !== strpos( $pf_html, 'enthält 1 × Tagesticket Samstag' ) && false !== strpos( $pf_html, 'Pflichtangaben je Ticket: T-Shirt-Größe' ) );
$pf_pos_js = (string) file_get_contents( WPCAP_PATH . 'assets/boxoffice/pos.js' );
check( 'PF8 pos.js: package rows render one attendee block per component ticket (attendees[component][n])', false !== strpos( $pf_pos_js, "getAttribute('data-kind') === 'package'" ) && false !== strpos( $pf_pos_js, 'data-components' ) );

$pf_sale_missing = PassCaptain\BoxOffice\Service::sell( PassCaptain\BoxOffice\Page::sale_input( array( 'occurrence_id' => $f['occ_sat'], 'qty' => array( $f['package'] => 1 ), 'method' => 'invoice', 'email' => 'pf-pos@example.com', 'form_key' => 'pf-pos-' . bin2hex( random_bytes( 8 ) ) ) ) );
check( 'PF8 box office: required data of a package ticket is enforced like for single tickets', is_wp_error( $pf_sale_missing ) );
$pf_sale = PassCaptain\BoxOffice\Service::sell( PassCaptain\BoxOffice\Page::sale_input( array(
	'occurrence_id' => $f['occ_sat'],
	'qty' => array( $f['package'] => 1 ),
	'attendees' => array( $f['sat'] => array( array( 'name' => 'Kasse Samstag', 'answers' => array( 'groesse' => 'S' ) ) ), $f['sun'] => array( array( 'name' => 'Kasse Sonntag' ) ) ),
	'method' => 'invoice',
	'email' => 'pf-pos@example.com',
	'form_key' => 'pf-pos-' . bin2hex( random_bytes( 8 ) ),
) ) );
$pf_sale_order = is_wp_error( $pf_sale ) ? 0 : (int) $pf_sale['sale']->order_id;
if ( is_wp_error( $pf_sale ) ) { echo '  note pos: ' . $pf_sale->get_error_code() . ' ' . $pf_sale->get_error_message() . "\n"; }
check( 'PF8 box office: a package sale creates the same order lines as the online checkout (package line 0, components with their shares)', $pf_sale_order && ! is_wp_error( $pf_ok ) && pf_lines( $pf_sale_order ) === pf_lines( (int) $pf_ok['order_id'] ) );
check( 'PF8 box office: the attendee data entered per component ticket is on the tickets', $pf_sale_order && array( 'Kasse Samstag', 'Kasse Sonntag' ) === pf_names( $pf_sale_order ) );
$GLOBALS['wpcap_test_user_id'] = $pf_user_before;

// Without required data on the components a package needs no attendee entries (as before).
$wpdb->update( "{$p}wpcap_participant_fields", array( 'status' => 'inactive' ), array( 'field_id' => $pf_field ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'attendee_name' => 'optional' ), array( 'ticket_type_id' => $f['sun'] ) );
check( 'PF3 checkout: without required data a package is sold without attendee entries', ! is_wp_error( pf_order( array( $f['package'] => 1 ) ) ) );

/* ------------------------------------------------------------------------------------------------
 * (7) Quota pools of a series count tickets only.
 * ---------------------------------------------------------------------------------------------- */
PassCaptain\Modules\Series::register();
$GLOBALS['wpcap_test_user_id'] = 1;
$pf_s = sp_series( array( 11, 12 ), 50, 2500 );
list( $pf_o1, $pf_o2 ) = $pf_s['occurrences'];
$pf_std1 = $pf_s['types'][ $pf_o1 ]['Standard'];
$pf_std2 = $pf_s['types'][ $pf_o2 ]['Standard'];
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $pf_o1, 'name' => 'Parken', 'price_minor' => 500, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active', 'kind' => 'addon', 'attendee_name' => 'off' ) );
$pf_park = (int) $wpdb->insert_id;
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $pf_o1, 'name' => 'Kombi', 'price_minor' => 4500, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $pf_std1 => 1, $pf_std2 => 1, $pf_park => 1 ) ) ) );
$pf_kombi = (int) $wpdb->insert_id;
$pf_pool = Pools::create( $pf_s['series_id'], array( 'name' => 'Gesamt', 'capacity' => '4' ) );
$pf_pool_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_series_pools WHERE pool_id=%d", (int) $pf_pool ) );
$pf_members = $pf_pool_row ? Pools::member_type_ids( $pf_pool_row ) : array();
check( 'PF7 pools: add-on products and packages are never pool members (all-types pool lists the tickets only)', is_int( $pf_pool ) && in_array( $pf_std1, $pf_members, true ) && in_array( $pf_std2, $pf_members, true ) && ! in_array( $pf_park, $pf_members, true ) && ! in_array( $pf_kombi, $pf_members, true ) );
Orders::flush_availability_cache();
$pf_k1 = pf_order( array( $pf_kombi => 1 ) );
Orders::flush_availability_cache();
check( 'PF7 pools: one package uses 2 pool units (its 2 tickets), not 4 (package line and add-on left out)', ! is_wp_error( $pf_k1 ) && 2 === Pools::used( $pf_members, PassCaptain\Clock::mysql() ) && 2 === Orders::availability( $pf_std2 ) );
$pf_k2 = pf_order( array( $pf_kombi => 1 ) );
Orders::flush_availability_cache();
check( 'PF7 pools: a second package fits the pool of 4 exactly (before the fix it counted 8 units)', ! is_wp_error( $pf_k2 ) && 0 === Orders::availability( $pf_std1 ) );
$pf_k3 = pf_order( array( $pf_kombi => 1 ) );
check( 'PF7 pools: the pool still limits the package tickets (third package refused)', is_wp_error( $pf_k3 ) );
$pf_s2 = sp_series( array( 13 ), 50, 2500 );
$pf_o3 = $pf_s2['occurrences'][0];
$pf_std3 = $pf_s2['types'][ $pf_o3 ]['Standard'];
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $pf_o3, 'name' => 'Parken', 'price_minor' => 500, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active', 'kind' => 'addon', 'attendee_name' => 'off' ) );
$pf_park3 = (int) $wpdb->insert_id;
Pools::create( $pf_s2['series_id'], array( 'name' => 'Klein', 'capacity' => '2' ) );
Orders::flush_availability_cache();
$pf_addon_buy = pf_order( array( $pf_std3 => 2, $pf_park3 => 3 ) );
check( 'PF7 pools: single add-on products next to tickets do not use pool units (2 tickets + 3 parking in a pool of 2)', ! is_wp_error( $pf_addon_buy ) );
check( 'PF7 pools: the availability of an add-on product is not limited by a pool', null === Pools::remaining_for_type( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $pf_park3 ) ) ) );
$GLOBALS['wpcap_test_user_id'] = $pf_user_before;

/* ------------------------------------------------------------------------------------------------
 * (7) Pass capacity: add-on products and package lines use no place of a gated occurrence.
 * ---------------------------------------------------------------------------------------------- */
PassCaptain\Modules\Passes::register();
$GLOBALS['wpcap_test_user_id'] = 1;
$pf_pass_f = pf_setup( 0, 3 );
$pf_pass = Definitions::create( array( 'occurrence_id' => $pf_pass_f['occ_sat'], 'name' => 'PF Pass', 'price_minor' => 0, 'occurrence_ids' => array( $pf_pass_f['occ_sat'], $pf_pass_f['occ_sun'] ) ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'components' => Packages::encode( array( $pf_pass_f['sun'] => 1, $pf_pass_f['parking'] => 1 ) ) ), array( 'ticket_type_id' => $pf_pass_f['package'] ) );
// Package and parking on Sunday (the gated date with 3 places): move them there.
$wpdb->update( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $pf_pass_f['occ_sun'] ), array( 'ticket_type_id' => $pf_pass_f['package'] ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $pf_pass_f['occ_sun'] ), array( 'ticket_type_id' => $pf_pass_f['parking'] ) );
$GLOBALS['wpcap_test_user_id'] = 0;
Orders::flush_availability_cache();
$pf_pass_buy = pf_order( array( $pf_pass_f['package'] => 2 ) );
$pf_now = PassCaptain\Clock::mysql();
check( 'PF7 passes: two packages on a gated date of 3 places fit (2 tickets; package line and parking use no place)', ! is_wp_error( $pf_pass ) && ! is_wp_error( $pf_pass_buy ) && 2 === PassCapacity::core_used( $pf_pass_f['occ_sun'], 0, $pf_now ) );
if ( is_wp_error( $pf_pass_buy ) ) { echo '  note pass: ' . $pf_pass_buy->get_error_code() . ' ' . $pf_pass_buy->get_error_message() . "\n"; }
Orders::flush_availability_cache();
check( 'PF7 passes: the free places of the gated date are 1; an add-on product is not limited by them', 1 === PassCapacity::occurrence_remaining( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $pf_pass_f['occ_sun'] ) ) ) && null === Orders::availability( $pf_pass_f['parking'] ) );
$pf_pass_more = pf_order( array( $pf_pass_f['package'] => 2 ) );
check( 'PF7 passes: the date\'s places still limit the package tickets (2 more packages refused)', is_wp_error( $pf_pass_more ) );
$GLOBALS['wpcap_test_user_id'] = $pf_user_before;

/* ------------------------------------------------------------------------------------------------
 * (7) Allocations: holds and buyer limits count tickets only.
 * ---------------------------------------------------------------------------------------------- */
PassCaptain\Modules\Allocations::register();
$GLOBALS['wpcap_test_user_id'] = 1;
$fa = pf_setup( 10, 0 );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'components' => Packages::encode( array( $fa['sat'] => 2, $fa['parking'] => 1 ) ) ), array( 'ticket_type_id' => $fa['package'] ) );
$pf_hold = Holds::create( array( 'occurrence_id' => $fa['occ_sat'], 'name' => 'Künstler', 'quantity' => 5 ) );
$pf_park_hold = Holds::create( array( 'occurrence_id' => $fa['occ_sat'], 'ticket_type_id' => $fa['parking'], 'name' => 'Parken Crew', 'quantity' => 3 ) );
$GLOBALS['wpcap_test_user_id'] = 0;
Orders::flush_availability_cache();
check( 'PF7 allocations: a hold on an add-on product blocks no places of the date (10 - 5 = 5 public places)', is_object( $pf_hold ) && is_object( $pf_park_hold ) && 5 === Orders::availability( $fa['sat'] ) );
$pf_occ_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $fa['occ_sat'] ) );
$pf_holds = array();
foreach ( Holds::for_occurrence( $fa['occ_sat'] ) as $pf_h ) { $pf_holds[ (int) $pf_h->hold_id ] = $pf_h; }
$pf_park_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $fa['parking'] ) );
check( 'PF7 allocations: the free places of the date do not limit an add-on product (unlimited parking stays unlimited)', null === AllocCapacity::public_remaining( $pf_park_row, $pf_occ_row, $pf_holds, PassCaptain\Clock::mysql() ) );
$pf_alloc_buy = pf_order( array( $fa['package'] => 2 ) );
Orders::flush_availability_cache();
check( 'PF7 allocations: two packages use 4 places (2 tickets each), package line and parking left out (5 - 4 = 1)', ! is_wp_error( $pf_alloc_buy ) && 4 === AllocCapacity::occurrence_used( $fa['occ_sat'], 0, PassCaptain\Clock::mysql() ) && 1 === Orders::availability( $fa['sat'] ) );
check( 'PF7 allocations: a hold for all types covers tickets, not add-on products or packages; a hold on the add-on covers it', Holds::covers( $pf_hold, $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $fa['sat'] ) ) ) && ! Holds::covers( $pf_hold, $pf_park_row ) && ! Holds::covers( $pf_hold, $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $fa['package'] ) ) ) && Holds::covers( $pf_park_hold, $pf_park_row ) );
$pf_trusted = Holds::create_order( (int) $pf_hold->hold_id, array( 'email' => 'band@example.com', 'items' => array( array( 'ticket_type_id' => $fa['package'], 'quantity' => 1 ) ), 'idempotency_key' => 'pf-band-' . uniqid() ) );
check( 'PF7 allocations: a package from a hold consumes its 2 tickets, not the package line and parking', ! is_wp_error( $pf_trusted ) && 2 === (int) Holds::get( $pf_hold->hold_id )->used );
if ( is_wp_error( $pf_trusted ) ) { echo '  note hold: ' . $pf_trusted->get_error_code() . ' ' . $pf_trusted->get_error_message() . "\n"; }

$fb = pf_setup();
$GLOBALS['wpcap_test_user_id'] = 1;
BuyerLimits::set( $fb['event'], 0, 2 );
BuyerLimits::flush();
$GLOBALS['wpcap_test_user_id'] = 0;
$pf_lim1 = pf_order( array( $fb['package'] => 1 ), array(), array( 'skip_rate_limit' => true ), 'limit@example.com' );
check( 'PF7 buyer limits: a package (2 tickets + parking + package line) fits a limit of 2 tickets per person', ! is_wp_error( $pf_lim1 ) && 2 === BuyerLimits::count_for( $fb['event'], 'limit@example.com' ) );
if ( is_wp_error( $pf_lim1 ) ) { echo '  note limit: ' . $pf_lim1->get_error_code() . ' ' . $pf_lim1->get_error_message() . "\n"; }
$pf_lim2 = pf_order( array( $fb['sat'] => 1 ), array(), array( 'skip_rate_limit' => true ), 'limit@example.com' );
check( 'PF7 buyer limits: the tickets of the package count (a third ticket is refused)', is_wp_error( $pf_lim2 ) && false !== strpos( $pf_lim2->get_error_message(), 'bereits 2' ) );
$GLOBALS['wpcap_test_user_id'] = $pf_user_before;

Settings::update( $pf_saved );
