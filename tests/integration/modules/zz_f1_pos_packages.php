<?php
/**
 * Box office and packages (owner decisions 08.12.2026):
 * - A1: storno of whole packages at the box office (Service::storno_packages(), admin-post
 *   wpcap_pos_storno_packages): same refund as "Ganze Pakete erstatten" (Sales\PackageRefunds, add-on share,
 *   line units), payout booked into the shift, idempotent per form key, refund capability, checked-in tickets
 *   only with an override reason, online only;
 * - A3: optional seat choice for seated package components at the box office (input `seats`, staff seat data
 *   Reservations::availability( …, true ), picker with data-partial); automatic assignment stays the default;
 * - A4: automatic seats of a package's components prefer a block side by side in one row (never enforced).
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\BoxOffice\Page as F1Page;
use PassCaptain\BoxOffice\Service as F1Pos;
use PassCaptain\Modules\Seating as F1Seating;
use PassCaptain\Orders;
use PassCaptain\Refunds;
use PassCaptain\Sales\Packages;
use PassCaptain\Seating\AdminPage as F1SeatingAdmin;
use PassCaptain\Seating\Layouts;
use PassCaptain\Seating\Reservations;
use PassCaptain\Settings;

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
if ( ! defined( 'WPCAP_URL' ) ) { define( 'WPCAP_URL', 'https://example.test/wp-content/plugins/pass-captain/' ); }
if ( ! function_exists( 'rest_url' ) ) { function rest_url( $p = '' ) { return 'https://example.test/wp-json/' . ltrim( $p, '/' ); } }

echo "F1: box office and packages (package storno, seat choice, seats side by side)\n";
global $wpdb;
$p = $wpdb->prefix;
$f1_saved = Settings::all();
Settings::update( array( 'seller_country' => 'CH', 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'require_terms' => 0, 'refund_four_eyes_approvers' => 0, 'boxoffice_terminals' => '' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
PassCaptain\Modules\BoxOffice::register();
F1Seating::register();
$f1_opened = null;
if ( ! F1Pos::open_session_for( 1 ) ) { $f1_opened = F1Pos::open_session( 0 ); } // Closed at the end of the module.
$f1_shift = F1Pos::open_session_for( 1 );

/** Package type row (kind package). */
function f1_package( $occ, $name, $price, array $components ) {
	global $wpdb;
	$wpdb->insert( "{$wpdb->prefix}wpcap_ticket_types", array( 'occurrence_id' => $occ, 'name' => $name, 'price_minor' => $price, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 5, 'tax_rate_bp' => 1900, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( $components ) ) );
	return (int) $wpdb->insert_id;
}
function f1_line( $order_id, $type_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d ORDER BY item_id LIMIT 1", (int) $order_id, (int) $type_id ) );
}
function f1_open( $order_id, $type_id ) {
	global $wpdb;
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d AND status='valid' AND refunded=0 ORDER BY ticket_id", (int) $order_id, (int) $type_id ) ) );
}
function f1_render_row( $sale ) {
	ob_start();
	( new ReflectionMethod( F1Page::class, 'render_sale_row' ) )->invoke( null, $sale );
	return (string) ob_get_clean();
}

// ================================================================ A1: whole packages at the box office
// Weekend 50 € = Saturday 25 € + Sunday 30 € + parking 10 € (add-on), as in pk2.
$f1_event = ex_event( 'F1 Wochenende' );
$f1_sat_occ = ex_occ( $f1_event, 0, 170 );
$f1_sun_occ = ex_occ( $f1_event, 0, 194 );
$f1_sat = ex_type( $f1_sat_occ, 'Samstag', 2500, 0, 1900 );
$f1_sun = ex_type( $f1_sun_occ, 'Sonntag', 3000, 0, 1900 );
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $f1_sat_occ, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 20, 'max_per_order' => 10, 'tax_rate_bp' => 700, 'status' => 'active', 'kind' => 'addon', 'attendee_name' => 'off' ) );
$f1_parking = (int) $wpdb->insert_id;
$f1_weekend = f1_package( $f1_sat_occ, 'Wochenende', 5000, array( $f1_sat => 1, $f1_sun => 1, $f1_parking => 1 ) );

wpcap_test_reset_transients();
$f1_sale_r = F1Pos::sell( array( 'occurrence_id' => $f1_sat_occ, 'quantities' => array( $f1_weekend => 2 ), 'method' => 'cash', 'tendered_minor' => 10000, 'form_key' => wpb_key() ) );
$f1_sale = is_wp_error( $f1_sale_r ) ? null : $f1_sale_r['sale'];
check( 'F1 A1 setup: two weekend packages sold at the box office (cash, 100 €, 4 tickets)', $f1_sale && 'completed' === $f1_sale->status && 10000 === (int) $f1_sale->total_minor && 4 === count( tickets( $f1_sale->order_id, 'valid' ) ) );
$f1_order = (int) $f1_sale->order_id;

$f1_over = F1Pos::storno_packages_overview( $f1_sale );
check( 'F1 A1 overview: both packages can be stornoed as a whole, with the payout for 1 and 2 packages (50 € / 100 €)', isset( $f1_over[ $f1_weekend ] ) && 2 === $f1_over[ $f1_weekend ]['refundable'] && array( 5000, 10000 ) === $f1_over[ $f1_weekend ]['amounts'] );
$f1_html = f1_render_row( $f1_sale );
check( 'F1 A1 sale row: "Ganze Pakete stornieren" form (online only, own nonce, number field max 2, form key) next to the ticket storno', false !== strpos( $f1_html, 'Ganze Pakete stornieren' ) && 1 === preg_match( '/<form[^>]*data-wpcap-pos-online="1"[^>]*>\s*<input type="hidden" name="action" value="wpcap_pos_storno_packages">/', $f1_html ) && 1 === preg_match( '/name="packages\[' . $f1_weekend . '\]" min="0" max="2"/', $f1_html ) && false !== strpos( $f1_html, 'name="form_key"' ) && false !== strpos( $f1_html, 'value="wpcap_pos_storno"' ) );
$f1_plain = Orders::get( $f1_order );
$f1_single_sale = F1Pos::sell( array( 'occurrence_id' => $f1_sat_occ, 'quantities' => array( $f1_sat => 1 ), 'method' => 'cash', 'form_key' => wpb_key() ) );
check( 'F1 A1 sale row: a sale without packages offers no package storno', ! is_wp_error( $f1_single_sale ) && array() === F1Pos::storno_packages_overview( $f1_single_sale['sale'] ) && false === strpos( f1_render_row( $f1_single_sale['sale'] ), 'Ganze Pakete stornieren' ) );

$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_refund', 'wpcap_approve_refunds' );
$f1_denied = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 1 ), 'Ohne Recht', '', wpb_key() );
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'F1 A1 rights: the package storno needs the refund capability (enforced by Refunds), nothing is refunded', is_wp_error( $f1_denied ) && array() === Refunds::for_order( $f1_order ) );
$GLOBALS['wpcap_test_user_id'] = 2;
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options', 'wpcap_approve_refunds' );
$f1_other = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 1 ), 'Fremd', '', wpb_key() );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
check( 'F1 A1 rights: another cashier cannot storno packages of the sale (same rule as the ticket storno)', is_wp_error( $f1_other ) && 'wpcap_forbidden' === $f1_other->get_error_code() );
$f1_none = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 0 ), '', '', wpb_key() );
$f1_three = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 3 ), '', '', wpb_key() );
check( 'F1 A1 input: no number (400 wpcap_pos_storno_packages) and more packages than sold (409 wpcap_refund_package_count) are refused', is_wp_error( $f1_none ) && 'wpcap_pos_storno_packages' === $f1_none->get_error_code() && is_wp_error( $f1_three ) && 'wpcap_refund_package_count' === $f1_three->get_error_code() && array() === Refunds::for_order( $f1_order ) );

$f1_key = wpb_key();
$f1_moves_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_boxoffice_movements WHERE shift_id=%d", (int) $f1_shift->session_id ) );
$f1_one = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 1 ), 'Ein Paket zurück', '', $f1_key );
$f1_refunds = Refunds::for_order( $f1_order );
$f1_refund = $f1_refunds[0] ?? array();
check( 'F1 A1 storno: one whole package is refunded at the till (50 € incl. parking share, completed), the sale stays booked', ! is_wp_error( $f1_one ) && 'completed' === $f1_one->status && 1 === count( $f1_refunds ) && 'completed' === $f1_refund['status'] && 5000 === (int) $f1_refund['amount_minor'] && 0 === strpos( (string) $f1_refund['reason'], 'POS-Storno ' . $f1_sale->receipt_number ) );
check( 'F1 A1 storno: same logic as the admin form – one Saturday and one Sunday ticket refunded, parking and package line booked (1 of 2)', 1 === count( f1_open( $f1_order, $f1_sat ) ) && 1 === count( f1_open( $f1_order, $f1_sun ) ) && 1 === (int) f1_line( $f1_order, $f1_parking )->refunded_quantity && 1 === (int) f1_line( $f1_order, $f1_weekend )->refunded_quantity && array( $f1_weekend => 1 ) === PassCaptain\Sales\PackageRefunds::decode( Refunds::get( (int) $f1_refund['refund_id'] ) )['packages'] );
$f1_move = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_boxoffice_movements WHERE refund_id=%d", (int) $f1_refund['refund_id'] ) );
check( 'F1 A1 shift: the payout is booked into the open shift (−50 € cash, with a payout receipt number) like other stornos', $f1_move && (int) $f1_move->shift_id === (int) $f1_shift->session_id && -5000 === (int) $f1_move->amount_minor && 'cash' === $f1_move->method && '' !== (string) $f1_move->receipt_number && $f1_moves_before + 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_boxoffice_movements WHERE shift_id=%d", (int) $f1_shift->session_id ) ) );
$f1_replay = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 1 ), 'Ein Paket zurück', '', $f1_key );
check( 'F1 A1 idempotency: resubmitting the same storno form refunds nothing twice', ! is_wp_error( $f1_replay ) && 1 === count( Refunds::for_order( $f1_order ) ) && 1 === count( f1_open( $f1_order, $f1_sat ) ) );
check( 'F1 A1 audit: the package storno is logged (pos_storno_packages)', 1 <= (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='pos_storno_packages' AND object_id=%d", $f1_order ) ) );
$f1_over2 = F1Pos::storno_packages_overview( PassCaptain\BoxOffice\Service::sale( $f1_sale->sale_id ) );
check( 'F1 A1 overview: one package is left', 1 === $f1_over2[ $f1_weekend ]['refundable'] && 1 === $f1_over2[ $f1_weekend ]['refunded'] );

// Checked-in ticket of the remaining package: only with the override capability and a reason.
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_tickets SET status='checked_in' WHERE ticket_id=%d", f1_open( $f1_order, $f1_sat )[0] ) );
$f1_used = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 1 ), 'Eingecheckt', '', wpb_key() );
check( 'F1 A1 check-in: a package with a checked-in ticket needs an override reason (409 wpcap_pos_checked_in)', is_wp_error( $f1_used ) && 'wpcap_pos_checked_in' === $f1_used->get_error_code() && 1 === count( Refunds::for_order( $f1_order ) ) );
$f1_html2 = f1_render_row( F1Pos::sale( $f1_sale->sale_id ) );
check( 'F1 A1 sale row: with a checked-in ticket the package form asks for the override reason', 1 === preg_match( '/wpcap_pos_storno_packages.*name="override_reason"/s', $f1_html2 ) );
$f1_last = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 1 ), 'Rest', 'Gast musste gehen', wpb_key() );
$f1_after = F1Pos::sale( $f1_sale->sale_id );
check( 'F1 A1 last package: with the override the rest is refunded, the sale is voided with a storno receipt number (like a full storno)', ! is_wp_error( $f1_last ) && 'voided' === $f1_after->status && '' !== (string) $f1_after->storno_receipt_number && 2 === count( Refunds::for_order( $f1_order ) ) && 10000 === (int) Orders::get( $f1_order )->refunded_minor );
check( 'F1 A1 audit: the override is logged (pos_storno_override)', 1 <= (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='pos_storno_override' AND object_id=%d", $f1_order ) ) );
$f1_voided = F1Pos::storno_packages( $f1_sale->sale_id, array( $f1_weekend => 1 ), '', '', wpb_key() );
check( 'F1 A1 voided: no package storno on a voided sale (409)', is_wp_error( $f1_voided ) && 'wpcap_pos_storno_packages_state' === $f1_voided->get_error_code() && array() === F1Pos::storno_packages_overview( $f1_after ) );
check( 'F1 A1 form input: packages[<id>] → id => number (> 0, whole numbers only)', array( 5 => 1, 7 => 12 ) === F1Page::package_counts( array( 'packages' => array( 5 => '1', 6 => '0', 7 => '12', 8 => '-1', 9 => 'x', 0 => '2' ) ) ) && array() === F1Page::package_counts( array( 'packages' => '5:1' ) ) );
$f1_handlers = PassCaptain\Modules\BoxOffice::admin_handlers();
check( 'F1 A1 handler: admin-post wpcap_pos_storno_packages is registered (box office only, not in the buyer portal)', array( F1Page::class, 'handle_storno_packages' ) === ( $f1_handlers['wpcap_pos_storno_packages'] ?? null ) && false === strpos( (string) file_get_contents( WPCAP_PATH . 'src/Sales/SelfService.php' ), 'storno_packages' ) );

// ================================================================ A3/A4: seats of package components
/** Seat map: Reihe A a1–a4 and Reihe B b1–b4 (parkett), Reihe C c1–c2 (balkon); no wheelchair spaces. */
function f1_draft() {
	$seats = array();
	foreach ( array( 'a' => 60, 'b' => 120 ) as $row => $y ) {
		foreach ( array( 1, 2, 3, 4 ) as $n ) { $seats[] = array( 'key' => $row . $n, 'group' => 'g' . $row, 'row' => 'Reihe ' . strtoupper( $row ), 'label' => (string) $n, 'x' => 40 + 30 * $n, 'y' => $y, 'zone' => 'parkett', 'category' => 'kat1' ); }
	}
	foreach ( array( 1, 2 ) as $n ) { $seats[] = array( 'key' => 'c' . $n, 'group' => 'gc', 'row' => 'Reihe C', 'label' => (string) $n, 'x' => 40 + 30 * $n, 'y' => 200, 'zone' => 'balkon', 'category' => 'kat1' ); }
	return array(
		'width' => 800, 'height' => 500,
		'zones' => array( array( 'key' => 'parkett', 'name' => 'Parkett', 'color' => '#2271b1' ), array( 'key' => 'balkon', 'name' => 'Balkon', 'color' => '#d63638' ) ),
		'categories' => array( array( 'key' => 'kat1', 'name' => 'Kategorie 1', 'color' => '#00a32a' ) ),
		'groups' => array( array( 'key' => 'ga', 'type' => 'row', 'label' => '' ), array( 'key' => 'gb', 'type' => 'row', 'label' => '' ), array( 'key' => 'gc', 'type' => 'row', 'label' => '' ) ),
		'seats' => $seats,
	);
}
/** One date with the seat map: Erwachsene and Kind (parkett), Balkon (balkon); packages Duo (2 × Erwachsene),
 * Familie (Erwachsene + Kind), Kombi (2 × Erwachsene + Balkon). */
function f1_seat_setup() {
	global $wpdb;
	$event = ex_event( 'F1 Saal' );
	$occ = ex_occ( $event, 0, 170 );
	$adult = ex_type( $occ, 'Erwachsene', 3000, 0, 1900 );
	$child = ex_type( $occ, 'Kind', 1500, 0, 1900 );
	$balcony = ex_type( $occ, 'Balkon', 2000, 0, 1900 );
	$duo = f1_package( $occ, 'Duo', 5500, array( $adult => 2 ) );
	$family = f1_package( $occ, 'Familie', 4000, array( $adult => 1, $child => 1 ) );
	$combo = f1_package( $occ, 'Kombi', 7500, array( $adult => 2, $balcony => 1 ) );
	$layout = F1SeatingAdmin::create( array( 'event_id' => $event, 'name' => 'F1 Saal' ) );
	$pub = F1SeatingAdmin::save( array( 'layout_id' => $layout['layout_id'], 'draft' => json_encode( f1_draft() ), 'do' => 'publish', 'upgrade_links' => '1' ) );
	$version = (int) $pub['version_id'];
	F1SeatingAdmin::link( array( 'occurrence_id' => $occ, 'version_id' => $version, 'zones' => array( $adult => array( 'parkett' ), $child => array( 'parkett' ), $balcony => array( 'balkon' ) ) ) );
	Orders::flush_availability_cache();
	Reservations::flush_free();
	$seat = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT seat_id,seat_key FROM ' . Layouts::table( 'seats' ) . ' WHERE version_id=%d', $version ) ) as $row ) { $seat[ $row->seat_key ] = (int) $row->seat_id; }
	return compact( 'event', 'occ', 'adult', 'child', 'balcony', 'duo', 'family', 'combo', 'version', 'seat' );
}
/** Online order holding the given seats of one type (blocks them). */
function f1_block( array $f, $type, array $keys ) {
	wpcap_test_reset_transients();
	$ids = array_map( static fn( $k ) => $f['seat'][ $k ], $keys );
	return Orders::create( array( 'email' => 'f1-block-' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => count( $ids ) ) ), 'seats' => array( $type => $ids ), 'idempotency_key' => 'f1-b-' . wp_generate_uuid4() ) );
}
/** Box office sale; returns the sale row or the error. */
function f1_sell( array $f, array $quantities, array $seats = array() ) {
	wpcap_test_reset_transients();
	$r = F1Pos::sell( array( 'occurrence_id' => $f['occ'], 'quantities' => $quantities, 'method' => 'cash', 'form_key' => wpb_key(), 'seats' => $seats ) );
	return is_wp_error( $r ) ? $r : $r['sale'];
}
/** Seat keys of an order: type id => sorted keys. */
function f1_seats_of( $order_id ) {
	global $wpdb;
	$out = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT c.ticket_type_id,c.seat_key FROM ' . Layouts::table( 'claims' ) . ' c WHERE c.order_id=%d AND c.active_key IS NOT NULL ORDER BY c.seat_key', (int) $order_id ) ) as $row ) { $out[ (int) $row->ticket_type_id ][] = $row->seat_key; }
	ksort( $out );
	return $out;
}
$f1_reason = static fn( $r ) => is_wp_error( $r ) ? (string) ( $r->get_error_data()['reason'] ?? $r->get_error_code() ) : 'ok';

// ---- A4: side by side for package components (automatic assignment)
$s = f1_seat_setup();
$f1_b = f1_block( $s, $s['adult'], array( 'a2' ) );
$f1_duo = f1_sell( $s, array( $s['duo'] => 1 ) );
check( 'F1 A4 Duo: with a2 taken the two package tickets get a3 + a4 side by side (not the best single seats a1 + a3)', is_array( $f1_b ) && is_object( $f1_duo ) && array( $s['adult'] => array( 'a3', 'a4' ) ) === f1_seats_of( $f1_duo->order_id ) );
$f1_two = f1_sell( $s, array( $s['adult'] => 2 ) );
check( 'F1 A4 single tickets: two single tickets keep the best free seats as before (a1 + b1, no block preference)', is_object( $f1_two ) && array( $s['adult'] => array( 'a1', 'b1' ) ) === f1_seats_of( $f1_two->order_id ) );
$f1_fam = f1_sell( $s, array( $s['family'] => 1 ) );
$f1_fam_seats = is_object( $f1_fam ) ? f1_seats_of( $f1_fam->order_id ) : array();
check( 'F1 A4 Familie: the components of different ticket types sit together (b2 + b3, one per type)', is_object( $f1_fam ) && 1 === count( $f1_fam_seats[ $s['adult'] ] ?? array() ) && 1 === count( $f1_fam_seats[ $s['child'] ] ?? array() ) && array( 'b2', 'b3' ) === array( min( $f1_fam_seats[ $s['adult'] ][0], $f1_fam_seats[ $s['child'] ][0] ), max( $f1_fam_seats[ $s['adult'] ][0], $f1_fam_seats[ $s['child'] ][0] ) ) );

$s = f1_seat_setup();
f1_block( $s, $s['adult'], array( 'a2', 'a4', 'b2', 'b4' ) );
$f1_fb = f1_sell( $s, array( $s['duo'] => 1 ) );
check( 'F1 A4 fallback: without two free seats side by side the package still gets the best free seats (a1 + a3) – only preferred, never enforced', is_object( $f1_fb ) && array( $s['adult'] => array( 'a1', 'a3' ) ) === f1_seats_of( $f1_fb->order_id ) );

$s = f1_seat_setup();
f1_block( $s, $s['adult'], array( 'a2' ) );
$f1_combo = f1_sell( $s, array( $s['combo'] => 1 ) );
check( 'F1 A4 Kombi: components of different zones cannot share a row – the two Parkett tickets still sit together (a3 + a4), Balkon c1', is_object( $f1_combo ) && array( $s['adult'] => array( 'a3', 'a4' ), $s['balcony'] => array( 'c1' ) ) === f1_seats_of( $f1_combo->order_id ) );
wpcap_test_reset_transients();
$f1_woo = Orders::create( array( 'email' => 'f1-woo@example.com', 'items' => array( array( 'ticket_type_id' => $s['duo'], 'quantity' => 1 ) ), 'idempotency_key' => 'f1-w-' . wp_generate_uuid4() ), array( 'external' => true, 'key_namespace' => 'woocommerce', 'source' => 'woocommerce', 'skip_rate_limit' => true ) );
check( 'F1 A4 other trusted channels: a WooCommerce package gets the block b1 + b2 the same way', is_array( $f1_woo ) && array( $s['adult'] => array( 'b1', 'b2' ) ) === f1_seats_of( $f1_woo['order_id'] ) );

// A type sold on its own and in a package in one order: seats for all its tickets (all lines of the type).
$s = f1_seat_setup();
$f1_both = f1_sell( $s, array( $s['adult'] => 1, $s['duo'] => 1 ) );
check( 'F1 A4 single + package of the same type: three seats for three tickets (all lines of the type count)', is_object( $f1_both ) && 3 === count( f1_seats_of( $f1_both->order_id )[ $s['adult'] ] ?? array() ) && 3 === count( tickets( $f1_both->order_id, 'valid' ) ) );
$f1_both_pick = f1_sell( $s, array( $s['adult'] => 1, $s['duo'] => 1 ), array( $s['adult'] => array( $s['seat']['b1'], $s['seat']['b2'] ) ) );
check( 'F1 A3 single + package of the same type: the seat choice must cover all tickets of the type (seat_quantity_mismatch for 2 of 3)', 'seat_quantity_mismatch' === $f1_reason( $f1_both_pick ) );

// ---- A3: seat choice at the box office
$s = f1_seat_setup();
$f1_rows = array();
foreach ( F1Pos::ticket_types( $s['occ'] ) as $f1_t ) { $f1_rows[ $f1_t['ticket_type_id'] ] = $f1_t; }
check( 'F1 A3 sale table: packages list their components and seated components (data for the seat choice), single tickets none', array( array( 'ticket_type_id' => $s['adult'], 'occurrence_id' => $s['occ'], 'quantity' => 2 ) ) === $f1_rows[ $s['duo'] ]['seat_components'] && $s['adult'] === $f1_rows[ $s['duo'] ]['components'][0]['ticket_type_id'] && array() === $f1_rows[ $s['adult'] ]['seat_components'] && array() === $f1_rows[ $s['adult'] ]['components'] );
$f1_pick = f1_sell( $s, array( $s['duo'] => 1 ), array( $s['adult'] => array( $s['seat']['b3'], $s['seat']['b4'] ) ) );
check( 'F1 A3 manual: the cashier\'s seats for a package component are taken (b3 + b4 instead of a1 + a2)', is_object( $f1_pick ) && array( $s['adult'] => array( 'b3', 'b4' ) ) === f1_seats_of( $f1_pick->order_id ) );
$f1_mixed = f1_sell( $s, array( $s['combo'] => 1 ), array( $s['balcony'] => array( $s['seat']['c2'] ) ) );
check( 'F1 A3 per component: Balkon chosen (c2), the Parkett component without a choice is assigned automatically side by side (a1 + a2)', is_object( $f1_mixed ) && array( $s['adult'] => array( 'a1', 'a2' ), $s['balcony'] => array( 'c2' ) ) === f1_seats_of( $f1_mixed->order_id ) );
$f1_taken = f1_sell( $s, array( $s['duo'] => 1 ), array( $s['adult'] => array( $s['seat']['b3'], $s['seat']['a3'] ) ) );
$f1_count = f1_sell( $s, array( $s['duo'] => 1 ), array( $s['adult'] => array( $s['seat']['a3'] ) ) );
$f1_zone = f1_sell( $s, array( $s['duo'] => 1 ), array( $s['adult'] => array( $s['seat']['c1'], $s['seat']['a3'] ) ) );
check( 'F1 A3 checks: a taken seat (seat_unavailable), too few seats (seat_quantity_mismatch) and a seat of another zone (seat_zone_mismatch) are refused like online', 'seat_unavailable' === $f1_reason( $f1_taken ) && 'seat_quantity_mismatch' === $f1_reason( $f1_count ) && 'seat_zone_mismatch' === $f1_reason( $f1_zone ) );
$f1_single = f1_sell( $s, array( $s['adult'] => 1 ), array( $s['adult'] => array( $s['seat']['a3'] ) ) );
check( 'F1 A3 scope: seats can only be chosen for the tickets of a package (single ticket: 400 wpcap_pos_seats), no sale is left', is_wp_error( $f1_single ) && 'wpcap_pos_seats' === $f1_single->get_error_code() && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_boxoffice_sales WHERE occurrence_id=%d AND status='pending'", $s['occ'] ) ) );
$f1_in = F1Page::sale_input( array( 'occurrence_id' => (string) $s['occ'], 'qty' => array( $s['duo'] => '1' ), 'method' => 'cash', 'form_key' => 'abcdefabcdefabcdef', 'seat_manual' => '1', 'seats' => wp_json_encode( array( $s['adult'] => array( $s['seat']['a3'], (string) $s['seat']['a4'], 'x' ), 'y' => array( 1 ), $s['child'] => 'z' ) ) ) );
$f1_off = F1Page::sale_input( array( 'occurrence_id' => (string) $s['occ'], 'qty' => array( $s['duo'] => '1' ), 'method' => 'cash', 'form_key' => 'abcdefabcdefabcdef', 'seats' => wp_json_encode( array( $s['adult'] => array( $s['seat']['a3'] ) ) ) ) );
check( 'F1 A3 form: `seats` (JSON from the pickers) is read only while "selbst wählen" is ticked; automatic stays the default', array( $s['adult'] => array( $s['seat']['a3'], $s['seat']['a4'] ) ) === $f1_in['seats'] && array() === $f1_off['seats'] && array() === F1Page::seats_input( '{bad' ) );

ob_start();
( new ReflectionMethod( F1Page::class, 'render_seat_choice' ) )->invoke( null, array( $s['occ'] => array( $s['adult'] => $s['adult'] ) ) );
$f1_choice = (string) ob_get_clean();
check( 'F1 A3 form: off by default (unticked box, hidden pickers); one staff picker per date (package-only, data-partial) with seat data from admin-post wpcap_pos_seats', false !== strpos( $f1_choice, 'name="seat_manual" value="1" aria-controls' ) && false === strpos( $f1_choice, 'checked' ) && false !== strpos( $f1_choice, '<div id="wpcap-pos-seats" hidden>' ) && 1 === preg_match( '/data-occurrence="' . $s['occ'] . '"[^>]*data-url="[^"]*action=wpcap_pos_seats[^"]*"[^>]*data-package-only="1" data-package-types="\[' . $s['adult'] . '\]" hidden data-partial="1"/', $f1_choice ) && false !== strpos( $f1_choice, 'name="seats"' ) );
ob_start();
( new ReflectionMethod( F1Page::class, 'render_seat_choice' ) )->invoke( null, array() );
check( 'F1 A3 form: no seated package components – no seat choice', '' === (string) ob_get_clean() );

$wpdb->update( "{$p}wpcap_events", array( 'status' => 'draft' ), array( 'event_id' => $s['event'] ) );
$f1_staff = Reservations::availability( $s['occ'], true );
check( 'F1 A3 seat data: the box office gets the seat map also for an unpublished event (staff), the public endpoint not; seats sold at the till show as taken', null === Reservations::availability( $s['occ'] ) && is_array( $f1_staff ) && 10 === count( $f1_staff['seats'] ) && 'taken' === array_column( $f1_staff['seats'], 'status', 'id' )[ $s['seat']['b3'] ] && 'free' === array_column( $f1_staff['seats'], 'status', 'id' )[ $s['seat']['a3'] ] );
$wpdb->update( "{$p}wpcap_events", array( 'status' => 'cancelled' ), array( 'event_id' => $s['event'] ) );
check( 'F1 A3 seat data: a cancelled event has no seat data for the box office either', null === Reservations::availability( $s['occ'], true ) );
$wpdb->update( "{$p}wpcap_events", array( 'status' => 'published' ), array( 'event_id' => $s['event'] ) );
check( 'F1 A3 handler: admin-post wpcap_pos_seats is registered (box office capability, nonce wpcap_pos)', array( F1Page::class, 'handle_seats' ) === ( $f1_handlers['wpcap_pos_seats'] ?? null ) );

if ( $f1_opened && ! is_wp_error( $f1_opened ) ) {
	F1Pos::close_session( (int) $f1_opened->session_id, F1Pos::session_totals( (int) $f1_opened->session_id )['cash']['expected'] ?? 0, 'Testende' );
}
Settings::update( $f1_saved );
