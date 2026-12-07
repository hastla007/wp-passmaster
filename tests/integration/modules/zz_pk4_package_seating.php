<?php
/**
 * Packages with seat map components (follow-up 4 of packages/combo tickets, pk4).
 *
 * A package line gets no seat; each ticket component mapped to zones of the seat map of its date needs one seat
 * per ticket: chosen in the checkout (payload `seats`, keyed by the component's ticket_type_id; seats keyed by
 * the package are refused with seat_package_type) or assigned as best free seats on trusted channels (box
 * office, WooCommerce, wpcap_create_order() without `seats`). Holds, sale, ticket assignment, release on
 * cancel/expiry/refund, late-payment recovery and exchange are those of single seated tickets. A package type
 * itself cannot be mapped to zones (wpcap_seating_package). wpcap_create_order() takes `seats` (additive) and
 * names seat refusals (seat_* reasons); REST /events and the event catalog mark seated components (`seated`);
 * the event card renders a seat picker per date with seated components; the box office marks such packages.
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Api\Actions;
use PassCaptain\Exchange\Service as Exchange;
use PassCaptain\Modules\Exchange as ExchangeModule;
use PassCaptain\Modules\Seating;
use PassCaptain\Orders;
use PassCaptain\Sales\Packages;
use PassCaptain\Seating\AdminPage as SeatingAdmin;
use PassCaptain\Seating\Layouts;
use PassCaptain\Seating\Reservations;
use PassCaptain\Refunds;
use PassCaptain\Seating\PackageSeats;
use PassCaptain\Seating\Picker;
use PassCaptain\Settings;

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once WPCAP_PATH . 'src/functions.php';
require_once dirname( __DIR__, 2 ) . '/contracts/shape.php';
if ( ! defined( 'WPCAP_URL' ) ) { define( 'WPCAP_URL', 'https://example.test/wp-content/plugins/pass-captain/' ); }
if ( ! function_exists( 'rest_url' ) ) { function rest_url( $p = '' ) { return 'https://example.test/wp-json/' . ltrim( $p, '/' ); } }

echo "PK4: packages with seat map components\n";
global $wpdb;
$p = $wpdb->prefix;
$pk4_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'require_terms' => 0 ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
Seating::register();
ExchangeModule::register();
ex_policy( array() );

/**
 * Event with dates A, B and C linked to one seat map (seating_draft(): parkett a1–a4, a4 wheelchair; balkon
 * b1–b2; standing area of 3). Types: "Parkett" 30 € (parkett) on A and on C, "Balkon" 20 € (balkon) on B,
 * parking (add-on) on A, "Freie Platzwahl" 15 € on A (not mapped, no seat); package "Kombi" 80 € on A =
 * 2 × Parkett A + 1 × Balkon B + parking + 1 × Freie Platzwahl.
 */
function pk4_setup() {
	global $wpdb;
	$p = $wpdb->prefix;
	$event = ex_event( 'PK4 Kombi mit Saalplan' );
	$occ_a = ex_occ( $event, 0, 170 );
	$occ_b = ex_occ( $event, 0, 194 );
	$occ_c = ex_occ( $event, 0, 218 );
	$parkett = ex_type( $occ_a, 'Parkett', 3000, 0, 1900 );
	$balkon = ex_type( $occ_b, 'Balkon', 2000, 0, 1900 );
	$free = ex_type( $occ_a, 'Freie Platzwahl', 1500, 0, 1900 );
	$parkett_c = ex_type( $occ_c, 'Parkett', 3000, 0, 1900 );
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_a, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'tax_rate_bp' => 700, 'status' => 'active', 'kind' => 'addon', 'attendee_name' => 'off' ) );
	$parking = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_a, 'name' => 'Kombi', 'price_minor' => 8000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'tax_rate_bp' => 1900, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $parkett => 2, $balkon => 1, $parking => 1, $free => 1 ) ) ) );
	$package = (int) $wpdb->insert_id;
	$layout = SeatingAdmin::create( array( 'event_id' => $event, 'name' => 'PK4 Saal' ) );
	$pub = SeatingAdmin::save( array( 'layout_id' => $layout['layout_id'], 'draft' => json_encode( seating_draft() ), 'do' => 'publish', 'upgrade_links' => '1' ) );
	$version = (int) $pub['version_id'];
	SeatingAdmin::link( array( 'occurrence_id' => $occ_a, 'version_id' => $version, 'zones' => array( $parkett => array( 'parkett' ) ) ) );
	SeatingAdmin::link( array( 'occurrence_id' => $occ_b, 'version_id' => $version, 'zones' => array( $balkon => array( 'balkon' ) ) ) );
	SeatingAdmin::link( array( 'occurrence_id' => $occ_c, 'version_id' => $version, 'zones' => array( $parkett_c => array( 'parkett' ) ) ) );
	Orders::flush_availability_cache();
	Reservations::flush_free();
	$seat = array();
	foreach ( array( 'a1', 'a2', 'a3', 'a4', 'b1', 'b2' ) as $key ) { $seat[ $key ] = pk4_seat( $version, $key ); }
	return compact( 'event', 'occ_a', 'occ_b', 'occ_c', 'parkett_c', 'parkett', 'balkon', 'free', 'parking', 'package', 'version', 'seat' );
}
function pk4_seat( $version_id, $key ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT seat_id FROM ' . Layouts::table( 'seats' ) . ' WHERE version_id=%d AND seat_key=%s', $version_id, $key ) );
}
function pk4_order( array $items, $seats = null, array $internal = array() ) {
	wpcap_test_reset_transients();
	$lines = array();
	foreach ( $items as $type => $qty ) { $lines[] = array( 'ticket_type_id' => $type, 'quantity' => $qty ); }
	$payload = array( 'email' => 'pk4-' . uniqid() . '@example.com', 'items' => $lines, 'idempotency_key' => 'pk4-' . wp_generate_uuid4() );
	if ( null !== $seats ) { $payload['seats'] = $seats; }
	return Orders::create( $payload, $internal );
}
$pk4_reason = static fn( $r ) => is_wp_error( $r ) ? (string) ( $r->get_error_data()['reason'] ?? $r->get_error_code() ) : 'ok';
$pk4_claims = static function ( $order_id ) {
	global $wpdb;
	$out = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ticket_type_id,seat_id,status FROM ' . Layouts::table( 'claims' ) . ' WHERE order_id=%d AND active_key IS NOT NULL ORDER BY seat_id', (int) $order_id ) ) as $row ) { $out[ (int) $row->seat_id ] = (int) $row->ticket_type_id; }
	return $out;
};

$pk4_status = static function ( $occurrence_id ) {
	$out = array();
	foreach ( Reservations::availability( $occurrence_id )['seats'] ?? array() as $seat ) { $out[ $seat['id'] ] = $seat['status']; }
	return $out;
};
$pk4_avail = static function ( $type_id ) { Orders::flush_availability_cache(); Reservations::flush_free(); return Orders::availability( $type_id ); };
$pk4_seat_of = static function ( $ticket_id ) {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT seat_key FROM ' . Layouts::table( 'ticket_seats' ) . " WHERE ticket_id=%d AND status='assigned'", (int) $ticket_id ) );
};

// ---- admin: a package gets no seats of its own
$f = pk4_setup();
$pk4_map_pkg = SeatingAdmin::link( array( 'occurrence_id' => $f['occ_a'], 'version_id' => $f['version'], 'zones' => array( $f['parkett'] => array( 'parkett' ), $f['package'] => array( 'parkett' ) ) ) );
check( 'PK4 admin: mapping a package type to zones is refused (wpcap_seating_package), the mapping stays', is_wp_error( $pk4_map_pkg ) && 'wpcap_seating_package' === $pk4_map_pkg->get_error_code() && 400 === $pk4_map_pkg->get_error_data()['status'] && array( $f['parkett'] => array( 'parkett' ) ) === Layouts::type_zones( $f['occ_a'] ) );
$pk4_map_empty = SeatingAdmin::link( array( 'occurrence_id' => $f['occ_a'], 'version_id' => $f['version'], 'zones' => array( $f['parkett'] => array( 'parkett' ), $f['package'] => array() ) ) );
check( 'PK4 admin: the link form may send the package without zones (no seats = allowed)', ! is_wp_error( $pk4_map_empty ) );
$_GET['layout_id'] = 0;
ob_start();
( new ReflectionMethod( SeatingAdmin::class, 'render_editor' ) )->invoke( null, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT layout_id FROM ' . Layouts::table( 'links' ) . ' WHERE occurrence_id=%d', $f['occ_a'] ) ) );
$pk4_admin = (string) ob_get_clean();
unset( $_GET['layout_id'] );
check( 'PK4 admin form: the package row has no zone checkboxes but a note that seats are chosen per component', false === strpos( $pk4_admin, 'name="zones[' . $f['package'] . '][]"' ) && false !== strpos( $pk4_admin, 'name="zones[' . $f['parkett'] . '][]"' ) && false !== strpos( $pk4_admin, 'Paket: keine eigenen Plätze' ) );

// ---- seated components are known
check( 'PK4 seated types: Parkett (A, C) and Balkon (B) need a seat, the package, the free-seating ticket and the add-on not', array( $f['parkett'] => $f['occ_a'], $f['balkon'] => $f['occ_b'] ) === PackageSeats::seated_types( array( $f['parkett'], $f['balkon'], $f['free'], $f['parking'], $f['package'] ) ) );
$pk4_pkg_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $f['package'] ) );
check( 'PK4 seated components of the package: 2 × Parkett on A, 1 × Balkon on B', array( $f['package'] => array( array( 'ticket_type_id' => $f['parkett'], 'occurrence_id' => $f['occ_a'], 'quantity' => 2 ), array( 'ticket_type_id' => $f['balkon'], 'occurrence_id' => $f['occ_b'], 'quantity' => 1 ) ) ) === PackageSeats::seated_components( array( $pk4_pkg_row ) ) );

// ---- availability: limited by the free seats of the components (parkett 4 seats / 2 per package, balkon 2)
check( 'PK4 availability: the package sells at most the free seats of its seated components (min(4/2, 2/1) = 2)', 2 === $pk4_avail( $f['package'] ) );

// ---- public checkout
$orders_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_orders" );
$r = pk4_order( array( $f['package'] => 1 ) );
check( 'PK4 checkout: a package with seated components needs a seat per component ticket (seat_quantity_mismatch)', 'seat_quantity_mismatch' === $pk4_reason( $r ) );
$r = pk4_order( array( $f['package'] => 1 ), array( $f['package'] => array( $f['seat']['a1'], $f['seat']['a2'], $f['seat']['b1'] ) ) );
check( 'PK4 checkout: seats sent for the package itself are refused (seat_package_type) with a clear message', 'seat_package_type' === $pk4_reason( $r ) && false !== strpos( $r->get_error_message(), 'je Bestandteil' ) );
$r = pk4_order( array( $f['package'] => 1 ), array( $f['parkett'] => array( $f['seat']['a1'] ), $f['balkon'] => array( $f['seat']['b1'] ) ) );
check( 'PK4 checkout: one seat for two Parkett tickets of the package is refused (seat_quantity_mismatch)', 'seat_quantity_mismatch' === $pk4_reason( $r ) );
$r = pk4_order( array( $f['package'] => 1 ), array( $f['parkett'] => array( $f['seat']['a1'], $f['seat']['b2'] ), $f['balkon'] => array( $f['seat']['b1'] ) ) );
check( 'PK4 checkout: a balcony seat for a Parkett component is refused (seat_zone_mismatch)', 'seat_zone_mismatch' === $pk4_reason( $r ) );
$r = pk4_order( array( $f['package'] => 1 ), array( $f['parkett'] => array( $f['seat']['a1'], $f['seat']['a2'] ), $f['balkon'] => array( $f['seat']['b1'] ), $f['free'] => array( $f['seat']['a3'] ) ) );
check( 'PK4 checkout: a seat for the unmapped free-seating component is refused (seat_zone_mismatch)', 'seat_zone_mismatch' === $pk4_reason( $r ) );
check( 'PK4 checkout: refused checkouts leave no order and no claim', $orders_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_orders" ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Layouts::table( 'claims' ) . ' WHERE occurrence_id IN (%d,%d)', $f['occ_a'], $f['occ_b'] ) ) );

$o1 = pk4_order( array( $f['package'] => 1 ), array( $f['parkett'] => array( $f['seat']['a1'], $f['seat']['a2'] ), $f['balkon'] => array( $f['seat']['b1'] ) ) );
check( 'PK4 checkout: with one seat per component ticket the package is held; claims per component type, none for package, add-on and free seating', is_array( $o1 ) && array( $f['seat']['a1'] => $f['parkett'], $f['seat']['a2'] => $f['parkett'], $f['seat']['b1'] => $f['balkon'] ) === $pk4_claims( $o1['order_id'] ) );
check( 'PK4 holds: the seats show as taken on both dates', 'taken' === $pk4_status( $f['occ_a'] )[ $f['seat']['a1'] ] && 'taken' === $pk4_status( $f['occ_a'] )[ $f['seat']['a2'] ] && 'taken' === $pk4_status( $f['occ_b'] )[ $f['seat']['b1'] ] && 'free' === $pk4_status( $f['occ_b'] )[ $f['seat']['b2'] ] );
check( 'PK4 holds: the package now sells at most one more (Parkett 2 free / 2, Balkon 1)', 1 === $pk4_avail( $f['package'] ) );
$r = pk4_order( array( $f['package'] => 1 ), array( $f['parkett'] => array( $f['seat']['a2'], $f['seat']['a3'] ), $f['balkon'] => array( $f['seat']['b2'] ) ) );
check( 'PK4 holds: a held seat cannot be chosen again for another package (seat_unavailable), nothing else is held', 'seat_unavailable' === $pk4_reason( $r ) && 'free' === $pk4_status( $f['occ_b'] )[ $f['seat']['b2'] ] );

// ---- payment: tickets get their seats
Orders::confirm_manual_payment( (int) $o1['order_id'] );
$pk4_t_parkett = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d ORDER BY ticket_id", $o1['order_id'], $f['parkett'] ) ) );
$pk4_t_balkon = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d", $o1['order_id'], $f['balkon'] ) );
$pk4_t_free = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d", $o1['order_id'], $f['free'] ) );
check( 'PK4 paid: each component ticket carries its seat (a1, a2, b1), the free-seating ticket none, the seats are sold', 2 === count( $pk4_t_parkett ) && array( 'a1', 'a2' ) === array( $pk4_seat_of( $pk4_t_parkett[0] ), $pk4_seat_of( $pk4_t_parkett[1] ) ) && 'b1' === $pk4_seat_of( $pk4_t_balkon ) && $pk4_t_free > 0 && '' === $pk4_seat_of( $pk4_t_free ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Layouts::table( 'claims' ) . " WHERE order_id=%d AND active_key IS NOT NULL AND status<>'sold'", $o1['order_id'] ) ) );
check( 'PK4 paid: the seat label of a package ticket is that of its seat (ticket, mail, PDF)', 'Reihe A, Platz 1' === Reservations::seat_label( '', $pk4_t_parkett[0] ) );

// ---- refund of one seated package ticket frees its seat, the others keep theirs
$pk4_refund = Refunds::request( (int) $o1['order_id'], array( $pk4_t_parkett[1] ), 'Eine Person verhindert', 'pk4-r1-' . $o1['order_id'] );
check( 'PK4 refund: refunding one Parkett ticket of the package frees its seat (a2); a1 and b1 stay sold', ! is_wp_error( $pk4_refund ) && 'free' === $pk4_status( $f['occ_a'] )[ $f['seat']['a2'] ] && 'taken' === $pk4_status( $f['occ_a'] )[ $f['seat']['a1'] ] && 'taken' === $pk4_status( $f['occ_b'] )[ $f['seat']['b1'] ] && '' === $pk4_seat_of( $pk4_t_parkett[1] ) );

// ---- exchange of a seated package ticket (same ticket type on date C, owner decision 07.12.2026)
$pk4_x = Exchange::request( $pk4_t_parkett[0], $f['parkett_c'], array( 'channel' => 'admin', 'seat_id' => $f['seat']['a3'] ) );
$pk4_new = is_array( $pk4_x ) ? (int) ( $pk4_x['new_ticket_id'] ?? 0 ) : 0;
check( 'PK4 exchange: a seated package ticket is exchanged to the same type on date C with the chosen seat; the old seat on A is free', is_array( $pk4_x ) && 'completed' === ( $pk4_x['status'] ?? '' ) && 'a3' === $pk4_seat_of( $pk4_new ) && 'taken' === $pk4_status( $f['occ_c'] )[ $f['seat']['a3'] ] && 'free' === $pk4_status( $f['occ_a'] )[ $f['seat']['a1'] ] );
$pk4_mark = $pk4_new ? Exchange::package_mark( Exchange::ticket( $pk4_new ) ) : null;
check( 'PK4 exchange: the package reference moves to the new line', is_array( $pk4_mark ) && $f['package'] === (int) $pk4_mark['package_id'] );
$pk4_x2 = Exchange::request( $pk4_t_balkon, $f['parkett_c'], array( 'channel' => 'admin' ) );
check( 'PK4 exchange: into another ticket type stays refused for package tickets (wpcap_exchange_package)', is_wp_error( $pk4_x2 ) && 'wpcap_exchange_package' === $pk4_x2->get_error_code() );

// ---- cancel and expiry release all seats of the package
$f = pk4_setup();
$o2 = pk4_order( array( $f['package'] => 1 ), array( $f['parkett'] => array( $f['seat']['a3'], $f['seat']['a4'] ), $f['balkon'] => array( $f['seat']['b2'] ) ) );
Orders::cancel_order( (int) $o2['order_id'], 'test' );
check( 'PK4 cancel: a cancelled package order releases the seats of all components (order_cancelled)', is_array( $o2 ) && array() === $pk4_claims( $o2['order_id'] ) && array( 'order_cancelled' ) === array_values( array_unique( $wpdb->get_col( $wpdb->prepare( 'SELECT release_reason FROM ' . Layouts::table( 'claims' ) . ' WHERE order_id=%d', $o2['order_id'] ) ) ) ) && 'free' === $pk4_status( $f['occ_b'] )[ $f['seat']['b2'] ] );
$o3 = pk4_order( array( $f['package'] => 1 ), array( $f['parkett'] => array( $f['seat']['a1'], $f['seat']['a2'] ), $f['balkon'] => array( $f['seat']['b1'] ) ) );
expire_holds_of( (int) $o3['order_id'] );
$wpdb->query( $wpdb->prepare( 'UPDATE ' . Layouts::table( 'claims' ) . ' SET expires_at=%s WHERE order_id=%d', gmdate( 'Y-m-d H:i:s', time() - 60 ), $o3['order_id'] ) );
check( 'PK4 expiry: a lapsed package hold no longer blocks its seats', 'free' === $pk4_status( $f['occ_a'] )[ $f['seat']['a1'] ] && 'free' === $pk4_status( $f['occ_b'] )[ $f['seat']['b1'] ] );
Orders::expire_holds();
check( 'PK4 expiry: the expiry job releases the claims of all components (expired)', array() === $pk4_claims( $o3['order_id'] ) && array( 'expired' ) === array_values( array_unique( $wpdb->get_col( $wpdb->prepare( 'SELECT release_reason FROM ' . Layouts::table( 'claims' ) . ' WHERE order_id=%d', $o3['order_id'] ) ) ) ) );
Orders::confirm_external_payment( (int) $o3['order_id'], 'late' );
$pk4_late = array();
foreach ( tickets( (int) $o3['order_id'], 'valid' ) as $pk4_ticket ) { $pk4_late[] = $pk4_seat_of( $pk4_ticket->ticket_id ); }
sort( $pk4_late );
check( 'PK4 late payment: the package gets its previous seats again (a1, a2, b1), the free-seating ticket none', array( '', 'a1', 'a2', 'b1' ) === $pk4_late );

// ---- trusted channels: best free seats per component
$f = pk4_setup();
$pk4_pos = pk4_order( array( $f['package'] => 1 ), null, array( 'key_namespace' => 'pos', 'skip_rate_limit' => true, 'source' => 'pos' ) );
check( 'PK4 box office: a package without seat choice gets the best free seats of each seated component (a1, a2, b1; no wheelchair space)', is_array( $pk4_pos ) && array( $f['seat']['a1'] => $f['parkett'], $f['seat']['a2'] => $f['parkett'], $f['seat']['b1'] => $f['balkon'] ) === $pk4_claims( $pk4_pos['order_id'] ) );
$pk4_woo = pk4_order( array( $f['package'] => 1 ), null, array( 'external' => true, 'key_namespace' => 'woocommerce', 'source' => 'woocommerce', 'skip_rate_limit' => true ) );
check( 'PK4 WooCommerce: the second package gets a3 and b2 – and fails, because a4 (wheelchair) is kept: seat_sold_out, nothing held', 'seat_sold_out' === $pk4_reason( $pk4_woo ) && 3 === count( $wpdb->get_col( 'SELECT claim_id FROM ' . Layouts::table( 'claims' ) . ' WHERE active_key IS NOT NULL AND occurrence_id IN (' . (int) $f['occ_a'] . ',' . (int) $f['occ_b'] . ')' ) ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_ticket_types SET components=%s WHERE ticket_type_id=%d", Packages::encode( array( $f['parkett'] => 1, $f['balkon'] => 1, $f['parking'] => 1 ) ), $f['package'] ) );
$pk4_woo = pk4_order( array( $f['package'] => 1 ), null, array( 'external' => true, 'key_namespace' => 'woocommerce', 'source' => 'woocommerce', 'skip_rate_limit' => true ) );
check( 'PK4 WooCommerce: a package (1 × Parkett + 1 × Balkon) gets the best free seats automatically (a3, b2)', is_array( $pk4_woo ) && array( $f['seat']['a3'] => $f['parkett'], $f['seat']['b2'] => $f['balkon'] ) === $pk4_claims( $pk4_woo['order_id'] ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_ticket_types SET components=%s WHERE ticket_type_id=%d", Packages::encode( array( $f['parkett'] => 2, $f['balkon'] => 1, $f['parking'] => 1, $f['free'] => 1 ) ), $f['package'] ) );

// ---- box office sale table
$pk4_pos_types = PassCaptain\BoxOffice\Service::ticket_types( $f['occ_a'] );
$pk4_pos_by = array();
foreach ( $pk4_pos_types as $pk4_row ) { $pk4_pos_by[ $pk4_row['ticket_type_id'] ] = $pk4_row; }
check( 'PK4 box office: the package is marked as seated (best free seats are assigned), the free-seating type not', true === $pk4_pos_by[ $f['package'] ]['seated'] && true === $pk4_pos_by[ $f['parkett'] ]['seated'] && false === $pk4_pos_by[ $f['free'] ]['seated'] );

// ---- wpcap_create_order(): seats (additive) and seat reasons
$f = pk4_setup();
$pk4_key = static fn( $s ) => 'pk4-api-' . $s . '-' . wp_generate_uuid4();
$pk4_api_order = static fn( array $extra = array() ) => $extra + array( 'email' => 'pk4-api@example.com', 'items' => array( array( 'ticket_type_id' => $f['package'], 'quantity' => 1 ) ) );
wpcap_test_reset_transients();
$pk4_api = wpcap_create_order( $pk4_api_order( array( 'seats' => array( $f['parkett'] => array( $f['seat']['a2'], $f['seat']['a3'] ) ) ) ), array( 'idempotency_key' => $pk4_key( 'a' ) ) );
$pk4_api_id = is_array( $pk4_api ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$p}wpcap_orders WHERE public_id=%s", $pk4_api['order_id'] ) ) : 0;
check( 'PK4 create_order: `seats` picks the seats of a component (a2, a3); a seated component without seats gets the best free one (b1)', is_array( $pk4_api ) && array( $f['seat']['a2'] => $f['parkett'], $f['seat']['a3'] => $f['parkett'], $f['seat']['b1'] => $f['balkon'] ) === $pk4_claims( $pk4_api_id ) );
wpcap_test_reset_transients();
$pk4_api_taken = wpcap_create_order( $pk4_api_order( array( 'seats' => array( array( 'ticket_type_id' => $f['parkett'], 'seat_id' => $f['seat']['a2'] ), array( 'ticket_type_id' => $f['parkett'], 'seat_id' => $f['seat']['a1'] ) ) ) ), array( 'idempotency_key' => $pk4_key( 'b' ) ) );
check( 'PK4 create_order: a taken seat is refused with reason seat_unavailable (rejected, 409); the list form is accepted', is_wp_error( $pk4_api_taken ) && 'wpcap_action_order_rejected' === $pk4_api_taken->get_error_code() && 'seat_unavailable' === ( $pk4_api_taken->get_error_data()['reason'] ?? '' ) && 409 === $pk4_api_taken->get_error_data()['status'] );
wpcap_test_reset_transients();
$pk4_api_pkg = wpcap_create_order( $pk4_api_order( array( 'seats' => array( $f['package'] => array( $f['seat']['a1'] ) ) ) ), array( 'idempotency_key' => $pk4_key( 'c' ) ) );
$pk4_api_zone = wpcap_create_order( $pk4_api_order( array( 'seats' => array( $f['parkett'] => array( $f['seat']['a1'], $f['seat']['a4'] ), $f['balkon'] => array( $f['seat']['a2'] ) ) ) ), array( 'idempotency_key' => $pk4_key( 'd' ) ) );
$pk4_api_bad = wpcap_create_order( $pk4_api_order( array( 'seats' => 'a1' ) ), array( 'idempotency_key' => $pk4_key( 'e' ) ) );
check( 'PK4 create_order: seats of the package itself (seat_package_type), a seat of another zone (seat_zone_mismatch) are invalid (400); a non-list is wpcap_action_invalid arg seats', is_wp_error( $pk4_api_pkg ) && 'seat_package_type' === ( $pk4_api_pkg->get_error_data()['reason'] ?? '' ) && 'wpcap_action_order_invalid' === $pk4_api_pkg->get_error_code() && is_wp_error( $pk4_api_zone ) && 'seat_zone_mismatch' === ( $pk4_api_zone->get_error_data()['reason'] ?? '' ) && is_wp_error( $pk4_api_bad ) && 'wpcap_action_invalid' === $pk4_api_bad->get_error_code() && 'seats' === ( $pk4_api_bad->get_error_data()['arg'] ?? '' ) );
wpcap_test_reset_transients();
$pk4_api_sold = wpcap_create_order( $pk4_api_order(), array( 'idempotency_key' => $pk4_key( 'f' ) ) );
check( 'PK4 create_order: without enough free seats the order is refused with reason seat_sold_out (rejected)', is_wp_error( $pk4_api_sold ) && 'seat_sold_out' === ( $pk4_api_sold->get_error_data()['reason'] ?? '' ) && 'wpcap_action_order_rejected' === $pk4_api_sold->get_error_code() );
$pk4_fx = wpcap_contract_fixture( 'actions' );
check( 'PK4 contract: the actions fixture lists the seat reasons and the optional order field seats', $pk4_fx['endpoints']['create_order']['reasons'] === Actions::ORDER_REASONS && 'rejected' === Actions::ORDER_REASONS['seat_unavailable'] && 'invalid' === Actions::ORDER_REASONS['seat_package_type'] && isset( $pk4_fx['endpoints']['create_order']['request']['order']['?seats'] ) && in_array( 'seats', Actions::ORDER_FIELDS, true ) );

// ---- REST /events and the event catalog mark seated components
// The listing is paged by start: the package's date starts first (as in zz_packages).
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_occurrences SET starts_at=%s WHERE occurrence_id=%d", gmdate( 'Y-m-d H:i:s', time() + 90 ), $f['occ_a'] ) );
$pk4_req = new WP_REST_Request( 'GET', '/pass-captain/v1/events' );
$pk4_rest = PassCaptain\Rest\Controller::events( $pk4_req );
$pk4_rest_pkg = null;
foreach ( (array) ( is_object( $pk4_rest ) && method_exists( $pk4_rest, 'get_data' ) ? $pk4_rest->get_data() : $pk4_rest ) as $pk4_ev ) {
	foreach ( (array) ( $pk4_ev['tickets'] ?? array() ) as $pk4_tt ) { if ( $f['package'] === $pk4_tt['ticket_type_id'] ) { $pk4_rest_pkg = $pk4_tt; } }
}
$pk4_seated_flags = array();
foreach ( (array) ( $pk4_rest_pkg['components'] ?? array() ) as $pk4_c ) { $pk4_seated_flags[ $pk4_c['ticket_type_id'] ] = $pk4_c['seated'] ?? null; }
check( 'PK4 REST /events: seated package components carry `seated` true (Parkett, Balkon); others have no key (free seating, parking)', array( $f['parkett'] => true, $f['balkon'] => true, $f['parking'] => null, $f['free'] => null ) === $pk4_seated_flags );
$pk4_public = wpcap_contract_fixture( 'public' );
check( 'PK4 REST contract: `seated` is an optional bool of the components in the public fixture', is_array( $pk4_rest_pkg ) && array() === wpcap_contract_violations( $pk4_public['endpoints']['GET /events']['response'][0]['tickets'][0], $pk4_rest_pkg ) && 'bool' === ( $pk4_public['endpoints']['GET /events']['response'][0]['tickets'][0]['components'][0]['?seated'] ?? '' ) );
$pk4_catalog = wpcap_get_event_catalog( array( 'after' => $f['event'] - 1, 'limit' => 1 ) );
$pk4_cat_flags = array();
foreach ( (array) ( $pk4_catalog['events'] ?? array() ) as $pk4_ev ) {
	foreach ( (array) ( $pk4_ev['ticket_types'] ?? array() ) as $pk4_tt ) {
		foreach ( (array) ( $pk4_tt['components'] ?? array() ) as $pk4_c ) { $pk4_cat_flags[ $pk4_c['ticket_type_id'] ] = $pk4_c['seated'] ?? null; }
	}
}
check( 'PK4 event catalog: seated package components carry `seated` true as well', array( $f['parkett'] => true, $f['balkon'] => true, $f['parking'] => null, $f['free'] => null ) === $pk4_cat_flags );

// ---- event card: one seat picker per date with seated components
$pk4_card_types = array( (object) array( 'ticket_type_id' => $f['parkett'], 'occurrence_id' => $f['occ_a'], 'kind' => 'ticket' ), (object) array( 'ticket_type_id' => $f['package'], 'occurrence_id' => $f['occ_a'], 'kind' => 'package', 'package_components' => Packages::describe( array( $pk4_pkg_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $f['package'] ) ) ) )[ $f['package'] ] ) );
ob_start();
Picker::render( (object) array( 'occurrence_id' => $f['occ_a'] ), $pk4_card_types );
$pk4_html = (string) ob_get_clean();
check( 'PK4 event card: the card picker of date A and a hidden package-only picker of date B (Balkon) are rendered', 1 === substr_count( $pk4_html, 'data-occurrence="' . $f['occ_a'] . '"' ) && 1 === preg_match( '/data-occurrence="' . $f['occ_b'] . '"[^>]*data-package-only="1" data-package-types="\[' . $f['balkon'] . '\]" hidden/', $pk4_html ) && false !== strpos( $pk4_html, 'Sitzplätze für Paket-Tickets am ' ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Layouts::table( 'type_zones' ) . ' WHERE occurrence_id=%d', $f['occ_a'] ) );
ob_start();
Picker::render( (object) array( 'occurrence_id' => $f['occ_a'] ), array( $pk4_card_types[1] ) );
$pk4_html2 = (string) ob_get_clean();
check( 'PK4 event card: without a seat map on the card date only the package-only picker of B is rendered', false === strpos( $pk4_html2, 'data-occurrence="' . $f['occ_a'] . '"' ) && false !== strpos( $pk4_html2, 'data-occurrence="' . $f['occ_b'] . '"' ) );
ob_start();
Picker::render( (object) array( 'occurrence_id' => $f['occ_a'] ), array( $pk4_card_types[0] ) );
check( 'PK4 event card: a card without packages and without seat map renders no picker', '' === (string) ob_get_clean() );

Settings::update( $pk4_saved );
