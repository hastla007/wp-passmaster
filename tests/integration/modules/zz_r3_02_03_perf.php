<?php
/**
 * R3-02: the public slot list (ServiceBookings::public_slots(), REST service-slots) and
 * ServiceBookingFlow::rebook_options() without N+1 queries – a query budget with many slots and an
 * old-vs-new comparison against the per-slot implementation (booked(), rule_error(),
 * blocking_slot(), bookable_slot() per slot).
 * R3-03: event / occurrence / ticket type changes with many wallet tickets are synced by the
 * wallet_scope_sync job in batches instead of inside the admin request; bursts are deduplicated and
 * every pass is pushed exactly once.
 * Self-contained (WPCAP_TEST_ONLY='^zz_r3_02_03_perf$').
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Clock;
use PassCaptain\Jobs;
use PassCaptain\ServiceBookingFlow;
use PassCaptain\ServiceBookings;
use PassCaptain\ServiceProviders;
use PassCaptain\WalletPasses\Service as WalletService;
use PassCaptain\WalletPasses\Store as WalletStore;

require_once dirname( __DIR__ ) . '/lib/fixtures_modules.php';
require_once dirname( __DIR__ ) . '/lib/fixtures_payments.php';
global $wpdb;
$p = $wpdb->prefix;
$r3p_saved_user = $GLOBALS['wpcap_test_user_id'] ?? null;
$r3p_saved_denied = $GLOBALS['wpcap_test_denied_caps'] ?? array();
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_transients'] = array();

echo "R3-02: public slot list without N+1 queries\n";
ServiceBookings::flush_schema_cache();

/** UTC 'Y-m-d H:i:s' of day +$days at $hm. */
function r3p_at( $days, $hm ) {
	return gmdate( 'Y-m-d', time() + $days * DAY_IN_SECONDS ) . ' ' . $hm . ':00';
}
function r3p_slot( $resource, $starts, $ends, $capacity ) {
	global $wpdb;
	$wpdb->insert( "{$wpdb->prefix}wpcap_service_slots", array( 'resource_id' => $resource, 'starts_at' => $starts, 'ends_at' => $ends, 'capacity' => $capacity, 'status' => 'open' ) );
	return (int) $wpdb->insert_id;
}
function r3p_book( $slot, $email, $qty, $status = 'confirmed', $expires = null ) {
	global $wpdb;
	$wpdb->insert( "{$wpdb->prefix}wpcap_service_bookings", array( 'slot_id' => $slot, 'customer_email' => $email, 'idempotency_key' => hash( 'sha256', uniqid( 'r3p', true ) ), 'quantity' => $qty, 'status' => $status, 'expires_at' => $expires, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	return (int) $wpdb->insert_id;
}

/** The per-slot implementation of public_slots() before R3-02 (reference for the comparison). */
function r3p_old_public_slots( $event_id, array $filter = array() ) {
	global $wpdb;
	$p = $wpdb->prefix;
	$where = '';
	$args = array( absint( $event_id ), Clock::mysql() );
	if ( ! empty( $filter['resource_id'] ) ) { $where .= ' AND s.resource_id=%d'; $args[] = absint( $filter['resource_id'] ); }
	foreach ( array( 'from' => '>=', 'to' => '<' ) as $key => $op ) {
		if ( ! empty( $filter[ $key ] ) ) { $where .= " AND s.starts_at$op%s"; $args[] = (string) $filter[ $key ]; }
	}
	$limit = min( 100, max( 1, absint( $filter['limit'] ?? 100 ) ) );
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.*,r.event_id,r.name AS resource_name,r.buffer_before,r.buffer_after,r.rules FROM {$p}wpcap_service_slots s INNER JOIN {$p}wpcap_resources r ON r.resource_id=s.resource_id INNER JOIN {$p}wpcap_events e ON e.event_id=r.event_id WHERE r.event_id=%d AND r.status='active' AND e.status='published' AND s.status='open' AND s.starts_at>%s$where ORDER BY s.starts_at,s.slot_id LIMIT 300", ...$args ) );
	$out = array();
	foreach ( $rows as $slot ) {
		$available = (int) $slot->capacity - ServiceBookings::booked( (int) $slot->slot_id );
		if ( $available <= 0 || ServiceBookings::rule_error( $slot, '' ) || ServiceBookings::blocking_slot( $slot ) ) { continue; }
		$out[] = array( 'slot_id' => (int) $slot->slot_id, 'resource_id' => (int) $slot->resource_id, 'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at, 'capacity' => (int) $slot->capacity, 'resource_name' => (string) $slot->resource_name, 'available' => $available );
		if ( count( $out ) >= $limit ) { break; }
	}
	return $out;
}

/** The per-slot implementation of ServiceBookingFlow::rebook_options() before R3-02. */
function r3p_old_rebook_options( $booking ) {
	global $wpdb;
	$same_type = null;
	if ( (int) $booking->order_id && ServiceBookings::flow_ready() ) {
		$same_type = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_type_id FROM {$wpdb->prefix}wpcap_resources WHERE resource_id=%d", (int) $booking->resource_id ) );
	}
	$out = array();
	foreach ( r3p_old_public_slots( (int) $booking->event_id ) as $slot ) {
		if ( (int) $slot['slot_id'] === (int) $booking->slot_id || (int) $slot['available'] < (int) $booking->quantity ) { continue; }
		if ( null !== $same_type && $same_type !== (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_type_id FROM {$wpdb->prefix}wpcap_resources WHERE resource_id=%d", (int) $slot['resource_id'] ) ) ) { continue; }
		$row = ServiceBookings::bookable_slot( (int) $slot['slot_id'] );
		if ( ! $row || ServiceBookings::rule_error( $row, (string) $booking->customer_email, (int) $booking->booking_id, (int) $booking->quantity ) || ServiceBookings::blocking_slot( $row, (int) $booking->booking_id ) ) { continue; }
		$out[] = $slot;
		if ( count( $out ) >= 50 ) { break; }
	}
	return $out;
}

/** [queries, result] of a callback. */
function r3p_count( callable $fn ) {
	global $wpdb;
	$before = $wpdb->num_queries;
	$out = $fn();
	return array( $wpdb->num_queries - $before, $out );
}

$r3p_event = ex_event( 'R3-02 Bootsverleih' );
ex_occ( $r3p_event );
// R1: buffers 15/15, at most 3 places per customer and day; R2: 3 h booking cutoff, bookable 20 days
// ahead; R3 shares a provider with R2 (provider conflicts across resources).
$r3p_r1 = ServiceBookings::create_resource( $r3p_event, array( 'name' => 'Boot', 'capacity' => 3, 'buffer_before' => 15, 'buffer_after' => 15 ) );
$r3p_r2 = ServiceBookings::create_resource( $r3p_event, array( 'name' => 'Kajak', 'capacity' => 1, 'buffer_before' => 0, 'buffer_after' => 30 ) );
$r3p_r3 = ServiceBookings::create_resource( $r3p_event, array( 'name' => 'Kanu', 'capacity' => 2, 'buffer_before' => 10, 'buffer_after' => 0 ) );
$wpdb->update( "{$p}wpcap_resources", array( 'rules' => wp_json_encode( array( 'cutoff_minutes' => 0, 'max_per_customer' => 3, 'max_period' => 'day' ) ) ), array( 'resource_id' => $r3p_r1 ) );
$wpdb->update( "{$p}wpcap_resources", array( 'rules' => wp_json_encode( array( 'cutoff_minutes' => 180, 'opens_days' => 20 ) ) ), array( 'resource_id' => $r3p_r2 ) );
$r3p_provider = ServiceProviders::save( array( 'name' => 'R3 Guide', 'email' => 'r3-guide@example.com', 'user_id' => '0' ) );
check( 'R3-02 setup: resources and a provider shared by Kajak and Kanu', is_int( $r3p_r1 ) && is_int( $r3p_r2 ) && is_int( $r3p_r3 ) && is_int( $r3p_provider ) && true === ServiceProviders::assign( $r3p_r2, array( $r3p_provider ) ) && true === ServiceProviders::assign( $r3p_r3, array( $r3p_provider ) ) );

// 40 days × 6 slots + 2 slots within the next hours = 242 slots (main query LIMIT 300).
$r3p_slots = array();
$r3p_slots['soon_r1'] = r3p_slot( $r3p_r1, gmdate( 'Y-m-d H:i:s', time() + 3600 ), gmdate( 'Y-m-d H:i:s', time() + 7200 ), 3 );
$r3p_slots['soon_r2'] = r3p_slot( $r3p_r2, gmdate( 'Y-m-d H:i:s', time() + 3600 ), gmdate( 'Y-m-d H:i:s', time() + 7200 ), 1 );
for ( $d = 1; $d <= 40; $d++ ) {
	$a = r3p_slot( $r3p_r1, r3p_at( $d, '08:00' ), r3p_at( $d, '09:00' ), 3 );
	$b = r3p_slot( $r3p_r1, r3p_at( $d, '09:10' ), r3p_at( $d, '10:00' ), 3 ); // buffer conflict with $a
	$c = r3p_slot( $r3p_r2, r3p_at( $d, '10:00' ), r3p_at( $d, '11:00' ), 1 );
	$e = r3p_slot( $r3p_r2, r3p_at( $d, '13:00' ), r3p_at( $d, '14:00' ), 1 );
	$f = r3p_slot( $r3p_r3, r3p_at( $d, '10:00' ), r3p_at( $d, '11:00' ), 2 ); // provider conflict with $c
	$g = r3p_slot( $r3p_r3, r3p_at( $d, '11:20' ), r3p_at( $d, '12:00' ), 2 ); // provider conflict with $c through the buffers
	$r3p_slots[ $d ] = array( $a, $b, $c, $e, $f, $g );
	if ( 0 === $d % 3 ) { r3p_book( $a, "r3p-a$d@example.com", 1 ); }                         // blocks $b
	if ( 0 === $d % 4 ) { r3p_book( $c, "r3p-c$d@example.com", 1 ); }                         // full, blocks $f and $g
	if ( 0 === $d % 5 ) { r3p_book( $b, "r3p-b$d@example.com", 3, 'pending_confirmation' ); } // full
	if ( 0 === $d % 7 ) { r3p_book( $e, "r3p-e$d@example.com", 1, 'held', gmdate( 'Y-m-d H:i:s', time() - 60 ) ); }   // expired: neither counts nor blocks
	if ( 0 === $d % 6 ) { r3p_book( $f, "r3p-f$d@example.com", 1, 'held', gmdate( 'Y-m-d H:i:s', time() + 900 ) ); }  // active hold: 1 of 2 left
	if ( 0 === $d % 9 ) { r3p_book( $g, "r3p-g$d@example.com", 1, 'cancelled' ); }            // does not count
}
$r3p_filters = array(
	'all' => array(),
	'resource R1' => array( 'resource_id' => $r3p_r1 ),
	'resource R2 limit 7' => array( 'resource_id' => $r3p_r2, 'limit' => 7 ),
	'resource R3' => array( 'resource_id' => $r3p_r3 ),
	'week range' => array( 'from' => r3p_at( 10, '00:00' ), 'to' => r3p_at( 17, '00:00' ) ),
	'from day 30' => array( 'from' => r3p_at( 30, '00:00' ) ),
	'limit 1' => array( 'limit' => 1 ),
	'limit 1 R3' => array( 'resource_id' => $r3p_r3, 'limit' => 1 ),
);
$r3p_same = true;
$r3p_diff = '';
foreach ( $r3p_filters as $label => $filter ) {
	$old = r3p_old_public_slots( $r3p_event, $filter );
	$new = ServiceBookings::public_slots( $r3p_event, $filter );
	if ( $old !== $new ) { $r3p_same = false; $r3p_diff .= " $label (" . count( $old ) . ' vs ' . count( $new ) . ')'; }
}
check( 'R3-02: public_slots() returns exactly the old per-slot result (same slots, order, availability) for every filter' . $r3p_diff, $r3p_same );
$r3p_all = ServiceBookings::public_slots( $r3p_event );
$r3p_ids = array_column( $r3p_all, 'slot_id' );
$r3p_avail = array_column( $r3p_all, 'available', 'slot_id' );
check( 'R3-02: the comparison covers every rule (full, buffer, provider, cutoff, expired/active holds)', 100 === count( $r3p_all )
	&& in_array( $r3p_slots['soon_r1'], $r3p_ids, true ) && ! in_array( $r3p_slots['soon_r2'], $r3p_ids, true )
	&& ! in_array( $r3p_slots[3][1], $r3p_ids, true ) && in_array( $r3p_slots[1][1], $r3p_ids, true )
	&& ! in_array( $r3p_slots[4][2], $r3p_ids, true ) && ! in_array( $r3p_slots[4][4], $r3p_ids, true ) && ! in_array( $r3p_slots[4][5], $r3p_ids, true )
	&& in_array( $r3p_slots[7][3], $r3p_ids, true ) && 1 === ( $r3p_avail[ $r3p_slots[7][3] ] ?? 0 )
	&& 1 === ( $r3p_avail[ $r3p_slots[6][4] ] ?? 0 ) && 2 === ( $r3p_avail[ $r3p_slots[1][4] ] ?? 0 ) );
$r3p_r2_ids = array_column( ServiceBookings::public_slots( $r3p_event, array( 'resource_id' => $r3p_r2 ) ), 'starts_at' );
check( 'R3-02: booking window of the resource (opens_days 20) still applies', $r3p_r2_ids && max( $r3p_r2_ids ) < r3p_at( 21, '00:00' ) );

list( $r3p_q_old ) = r3p_count( static function () use ( $r3p_event ) { return r3p_old_public_slots( $r3p_event ); } );
list( $r3p_q_new ) = r3p_count( static function () use ( $r3p_event ) { return ServiceBookings::public_slots( $r3p_event ); } );
list( $r3p_q_one ) = r3p_count( static function () use ( $r3p_event ) { return ServiceBookings::public_slots( $r3p_event, array( 'limit' => 1 ) ); } );
check( "R3-02: public_slots() with 242 slots stays within a fixed query budget ($r3p_q_new queries, before $r3p_q_old)", $r3p_q_new <= 8 && $r3p_q_old > 200 );
check( "R3-02: the query count does not depend on the number of listed slots (limit 1: $r3p_q_one, limit 100: $r3p_q_new)", $r3p_q_one <= $r3p_q_new && $r3p_q_new <= 8 );
$r3p_req = new WP_REST_Request( 'GET' );
$r3p_req->set_param( 'event_id', $r3p_event );
list( $r3p_q_rest, $r3p_rest ) = r3p_count( static function () use ( $r3p_req ) { return PassCaptain\Rest\Controller::service_slots( $r3p_req ); } );
$r3p_rest_data = is_object( $r3p_rest ) && method_exists( $r3p_rest, 'get_data' ) ? $r3p_rest->get_data() : $r3p_rest;
check( "R3-02: REST service-slots with many slots within the query budget ($r3p_q_rest queries) and same output", $r3p_q_rest <= 8 && r3p_old_public_slots( $r3p_event ) === $r3p_rest_data );
$r3p_req_r = new WP_REST_Request( 'GET' );
$r3p_req_r->set_param( 'event_id', $r3p_event );
$r3p_req_r->set_param( 'resource', $r3p_r3 );
list( $r3p_q_rest_r, $r3p_rest_r ) = r3p_count( static function () use ( $r3p_req_r ) { return PassCaptain\Rest\Controller::service_slots( $r3p_req_r ); } );
$r3p_rest_r = is_object( $r3p_rest_r ) && method_exists( $r3p_rest_r, 'get_data' ) ? $r3p_rest_r->get_data() : $r3p_rest_r;
check( "R3-02: REST service-slots filtered by resource ($r3p_q_rest_r queries) equals the old result", $r3p_q_rest_r <= 8 && r3p_old_public_slots( $r3p_event, array( 'resource_id' => $r3p_r3 ) ) === $r3p_rest_r );
// blocked_slot_ids() agrees with blocking_slot() slot by slot (also with an excluded booking).
$r3p_rows = array_values( ServiceBookings::bookable_slots( array_merge( ...array_values( array_filter( $r3p_slots, 'is_array' ) ) ) ) );
$r3p_blocked = ServiceBookings::blocked_slot_ids( $r3p_rows );
$r3p_excl_booking = (int) $wpdb->get_var( $wpdb->prepare( "SELECT booking_id FROM {$p}wpcap_service_bookings WHERE slot_id=%d", $r3p_slots[4][2] ) );
$r3p_blocked_x = ServiceBookings::blocked_slot_ids( $r3p_rows, $r3p_excl_booking );
$r3p_agree = 240 === count( $r3p_rows );
foreach ( $r3p_rows as $row ) {
	$r3p_agree = $r3p_agree && ( null !== ServiceBookings::blocking_slot( $row ) ) === isset( $r3p_blocked[ (int) $row->slot_id ] ) && ( null !== ServiceBookings::blocking_slot( $row, $r3p_excl_booking ) ) === isset( $r3p_blocked_x[ (int) $row->slot_id ] );
}
check( 'R3-02: blocked_slot_ids() matches blocking_slot() for all 240 slots, with and without an excluded booking', $r3p_agree && isset( $r3p_blocked[ $r3p_slots[4][4] ] ) && ! isset( $r3p_blocked_x[ $r3p_slots[4][4] ] ) );
check( 'R3-02: booked_map() equals booked() per slot', ( static function () use ( $r3p_slots ) {
	$ids = array_merge( ...array_values( array_filter( $r3p_slots, 'is_array' ) ) );
	$map = ServiceBookings::booked_map( $ids );
	foreach ( $ids as $id ) { if ( ServiceBookings::booked( $id ) !== ( $map[ $id ] ?? 0 ) ) { return false; } }
	return true;
} )() );

echo "R3-02: rebook options without N+1 queries\n";
// Customer with a booking on day 2 (R1) and 3 places on day 6 (R1 limit 3 per day: day 6 is not offered).
$r3p_cust = 'r3p-kunde@example.com';
$r3p_bid = r3p_book( $r3p_slots[2][0], $r3p_cust, 1 );
r3p_book( $r3p_slots[6][0], $r3p_cust, 2 );
r3p_book( $r3p_slots[6][1], $r3p_cust, 1 );
$r3p_booking = ServiceBookings::booking( $r3p_bid );
$r3p_booking->event_id = $r3p_event;
$r3p_old_opts = r3p_old_rebook_options( $r3p_booking );
list( $r3p_q_opts, $r3p_new_opts ) = r3p_count( static function () use ( $r3p_booking ) { return ServiceBookingFlow::rebook_options( $r3p_booking ); } );
list( $r3p_q_opts_old ) =r3p_count( static function () use ( $r3p_booking ) { return r3p_old_rebook_options( $r3p_booking ); } );
$r3p_opt_ids = array_column( $r3p_new_opts, 'slot_id' );
check( 'R3-02: rebook_options() equals the old result (free booking)', $r3p_old_opts === $r3p_new_opts && 50 === count( $r3p_new_opts ) && ! in_array( $r3p_slots[2][0], $r3p_opt_ids, true ) && ! in_array( $r3p_slots[6][0], $r3p_opt_ids, true ) );
check( "R3-02: rebook_options() within a fixed query budget ($r3p_q_opts queries, before $r3p_q_opts_old)", $r3p_q_opts <= 12 && $r3p_q_opts_old > 100 );
// Paid booking: only resources with the same ticket type.
if ( ServiceBookings::flow_ready() ) {
	$wpdb->update( "{$p}wpcap_resources", array( 'ticket_type_id' => 9101 ), array( 'resource_id' => $r3p_r1 ) );
	$wpdb->update( "{$p}wpcap_resources", array( 'ticket_type_id' => 9101 ), array( 'resource_id' => $r3p_r3 ) );
	$wpdb->update( "{$p}wpcap_resources", array( 'ticket_type_id' => 9102 ), array( 'resource_id' => $r3p_r2 ) );
	$r3p_booking->order_id = 987654;
	$r3p_old_paid = r3p_old_rebook_options( $r3p_booking );
	list( $r3p_q_paid, $r3p_new_paid ) = r3p_count( static function () use ( $r3p_booking ) { return ServiceBookingFlow::rebook_options( $r3p_booking ); } );
	$r3p_paid_res = array_unique( array_column( $r3p_new_paid, 'resource_id' ) );
	sort( $r3p_paid_res );
	check( 'R3-02: paid booking – same ticket type only, equal to the old result', $r3p_old_paid === $r3p_new_paid && $r3p_new_paid && array( min( $r3p_r1, $r3p_r3 ), max( $r3p_r1, $r3p_r3 ) ) === array_values( $r3p_paid_res ) );
	check( "R3-02: paid booking within the query budget ($r3p_q_paid queries)", $r3p_q_paid <= 12 );
	$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_resources SET ticket_type_id=0 WHERE resource_id IN (%d,%d,%d)", $r3p_r1, $r3p_r2, $r3p_r3 ) );
}
// Quantity 2: slots with one place left drop out in both implementations.
$wpdb->update( "{$p}wpcap_service_bookings", array( 'quantity' => 2 ), array( 'booking_id' => $r3p_bid ) );
$r3p_booking = ServiceBookings::booking( $r3p_bid );
$r3p_booking->event_id = $r3p_event;
check( 'R3-02: rebook_options() with 2 places equals the old result', r3p_old_rebook_options( $r3p_booking ) === ServiceBookingFlow::rebook_options( $r3p_booking ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_events SET status='draft' WHERE event_id=%d", $r3p_event ) );

echo "R3-03: wallet passes of large events are synced by a batch job\n";
require_once __DIR__ . '/r7/wallet_fixture.php';
$r3w = wpr7_wallet_enable();
$r3w_type = make_type( 100, 10, 0 );
$r3w_event = (int) $wpdb->get_var( "SELECT o.event_id FROM {$p}wpcap_ticket_types tt INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=$r3w_type" );
for ( $i = 0; $i < 3; $i++ ) {
	$GLOBALS['wpcap_test_transients'] = array();
	PassCaptain\Orders::create( array( 'email' => "r3w-$i@example.com", 'items' => array( array( 'ticket_type_id' => $r3w_type, 'quantity' => 10 ) ), 'idempotency_key' => 'r3w-' . $i . '-' . uniqid() ) );
}
WalletService::flush();
/** Runs queued wallet jobs until none is due. */
$r3w_drain = static function () use ( $wpdb, $p ) {
	for ( $i = 0; $i < 30; $i++ ) {
		if ( ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_jobs WHERE job_type LIKE 'wallet\\_%' AND status='queued' AND run_after<=UTC_TIMESTAMP()" ) ) { return true; }
		Jobs::process_due( 50 );
	}
	return false;
};
$r3w_drain();
$r3w_ids = WalletService::scope_ticket_ids( 'event', $r3w_event );
check( 'R3-03 setup: 30 wallet tickets of one event', 30 === count( $r3w_ids ) );
$r3w_tags = static function () use ( $r3w_ids ) { $out = array(); foreach ( $r3w_ids as $id ) { $out[ $id ] = (int) WalletStore::state( $id )->update_tag; } return $out; };
$r3w_before = $r3w_tags();
$r3w_mark = (int) $wpdb->get_var( "SELECT COALESCE(MAX(job_id),0) FROM {$p}wpcap_jobs" );
$r3w_scope_jobs = static function ( $status = 'queued' ) use ( $wpdb, $p, $r3w_mark ) { return (array) $wpdb->get_results( $wpdb->prepare( "SELECT job_id,payload FROM {$p}wpcap_jobs WHERE job_type=%s AND status=%s AND job_id>%d", WalletService::SCOPE_JOB, $status, $r3w_mark ) ); };

// Burst: the event is renamed twice in two "requests"; the admin request syncs nothing itself.
$wpdb->update( "{$p}wpcap_events", array( 'name' => 'R3 Festival neu' ), array( 'event_id' => $r3w_event ) );
list( $r3w_q1 ) = r3p_count( static function () use ( $r3w_event ) { do_action( 'wpcap_event_updated', $r3w_event ); WalletService::flush_on_shutdown(); return null; } );
check( "R3-03: event change with 30 wallet tickets: bounded queries in the request ($r3w_q1), no pass touched yet, one job queued", $r3w_q1 <= 6 && $r3w_before === $r3w_tags() && 1 === count( $r3w_scope_jobs() ) );
$wpdb->update( "{$p}wpcap_events", array( 'name' => 'R3 Festival final' ), array( 'event_id' => $r3w_event ) );
list( $r3w_q2 ) = r3p_count( static function () use ( $r3w_event ) { do_action( 'wpcap_event_updated', $r3w_event ); do_action( 'wpcap_event_updated', $r3w_event ); WalletService::flush_on_shutdown(); return null; } );
check( "R3-03: repeated changes before the job ran are deduplicated (still one job; $r3w_q2 queries)", $r3w_q2 <= 6 && 1 === count( $r3w_scope_jobs() ) );
// The ticket type and the occurrence change in the same burst: own jobs (other scope), still bounded.
$r3w_occ = (int) $wpdb->get_var( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=$r3w_type" );
// Only the wallet listeners are measured: in the full suite earlier modules leave other listeners of
// wpcap_occurrence_changed registered (webhooks, waitlists, page cache; some several times), whose own
// queries are not part of the wallet budget.
$r3w_hooks_saved = $GLOBALS['wpcap_test_hooks'];
foreach ( array( 'wpcap_ticket_type_updated', 'wpcap_occurrence_changed' ) as $r3w_hook ) {
	foreach ( (array) ( $GLOBALS['wpcap_test_hooks'][ $r3w_hook ] ?? array() ) as $r3w_prio => $r3w_cbs ) {
		$GLOBALS['wpcap_test_hooks'][ $r3w_hook ][ $r3w_prio ] = array_values( array_filter( $r3w_cbs, static fn( $e ) => is_array( $e[0] ) && WalletService::class === $e[0][0] ) );
	}
}
list( $r3w_q3 ) = r3p_count( static function () use ( $r3w_type, $r3w_occ ) { do_action( 'wpcap_ticket_type_updated', $r3w_type ); do_action( 'wpcap_occurrence_changed', $r3w_occ, array(), 1 ); WalletService::flush_on_shutdown(); return null; } );
$GLOBALS['wpcap_test_hooks'] = $r3w_hooks_saved;
check( "R3-03: ticket type and occurrence changes queue their own jobs ($r3w_q3 queries)", $r3w_q3 <= 10 && 3 === count( $r3w_scope_jobs() ) );

$r3w_drain();
$r3w_after = $r3w_tags();
$r3w_bumped = 0;
foreach ( $r3w_after as $id => $tag ) { if ( $tag > $r3w_before[ $id ] ) { ++$r3w_bumped; } }
$r3w_pushes = array();
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT payload FROM {$p}wpcap_jobs WHERE job_type=%s AND job_id>%d", WalletService::JOB, $r3w_mark ) ) as $payload ) {
	foreach ( array_intersect( array_map( 'intval', (array) ( json_decode( $payload, true )['ticket_ids'] ?? array() ) ), $r3w_ids ) as $id ) { $r3w_pushes[ $id ] = ( $r3w_pushes[ $id ] ?? 0 ) + 1; }
}
$r3w_classes = array();
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT payload FROM {$p}wpcap_jobs WHERE job_type=%s AND job_id>%d", WalletService::JOB, $r3w_mark ) ) as $payload ) {
	$r3w_classes = array_merge( $r3w_classes, array_map( 'intval', (array) ( json_decode( $payload, true )['occurrence_ids'] ?? array() ) ) );
}
$r3w_pj = wpr7_served_pass( $r3w_ids[29] );
check( 'R3-03: running the jobs syncs all 30 passes (new pass content)', 30 === $r3w_bumped && 'R3 Festival final' === ( $r3w_pj['eventTicket']['primaryFields'][0]['value'] ?? '' ) );
check( 'R3-03: each pass is pushed exactly once for the whole burst (event, type, occurrence)', 30 === count( $r3w_pushes ) && array( 1 ) === array_values( array_unique( $r3w_pushes ) ) );
check( 'R3-03: the Google class of the occurrence is queued for an update', in_array( $r3w_occ, $r3w_classes, true ) );
check( 'R3-03: all scope jobs completed, nothing queued', 0 === count( $r3w_scope_jobs() ) && 3 === count( $r3w_scope_jobs( 'complete' ) ) );

// A change after the job ran queues a new job (the next burst), with one push per pass again.
$wpdb->update( "{$p}wpcap_events", array( 'name' => 'R3 Festival zwei' ), array( 'event_id' => $r3w_event ) );
do_action( 'wpcap_event_updated', $r3w_event );
WalletService::flush_on_shutdown();
check( 'R3-03: a change after the job ran queues a new job', 1 === count( $r3w_scope_jobs() ) );
// Time budget: an exhausted budget stops after the first ticket and queues the rest as a follow-up job.
$r3w_job = $r3w_scope_jobs()[0];
$wpdb->update( "{$p}wpcap_jobs", array( 'status' => 'complete' ), array( 'job_id' => (int) $r3w_job->job_id ) );
$r3w_tb = new ReflectionProperty( PassCaptain\Jobs\TimeBudget::class, 'deadline' );
$r3w_tb->setAccessible( true );
$r3w_tb->setValue( null, microtime( true ) - 1 );
$r3w_before = $r3w_tags();
$r3w_ok = WalletService::sync_scope( 'event', $r3w_event, 0 );
$r3w_tb->setValue( null, null );
$r3w_mid = $r3w_tags();
$r3w_follow = array_map( static function ( $j ) { return json_decode( $j->payload, true ); }, $r3w_scope_jobs() );
check( 'R3-03: exhausted time budget: one ticket synced, the rest queued after it', true === $r3w_ok && $r3w_mid[ $r3w_ids[0] ] > $r3w_before[ $r3w_ids[0] ] && $r3w_mid[ $r3w_ids[1] ] === $r3w_before[ $r3w_ids[1] ] && 1 === count( $r3w_follow ) && $r3w_ids[0] === (int) $r3w_follow[0]['after'] );
$r3w_drain();
$r3w_after = $r3w_tags();
$r3w_rest = 0;
foreach ( $r3w_ids as $id ) { if ( $r3w_after[ $id ] > $r3w_before[ $id ] ) { ++$r3w_rest; } }
check( 'R3-03: the follow-up job syncs the remaining passes', 30 === $r3w_rest && 0 === count( $r3w_scope_jobs() ) );

// Small events keep the inline sync (unchanged behaviour up to the limit).
$GLOBALS['wpcap_test_filters']['wpcap_wallet_scope_inline_limit'] = 50;
$wpdb->update( "{$p}wpcap_events", array( 'name' => 'R3 Festival inline' ), array( 'event_id' => $r3w_event ) );
$r3w_before = $r3w_tags();
do_action( 'wpcap_event_updated', $r3w_event );
$r3w_inline = $r3w_tags();
WalletService::flush_on_shutdown();
unset( $GLOBALS['wpcap_test_filters']['wpcap_wallet_scope_inline_limit'] );
$r3w_changed = 0;
foreach ( $r3w_ids as $id ) { if ( $r3w_inline[ $id ] > $r3w_before[ $id ] ) { ++$r3w_changed; } }
check( 'R3-03: up to the inline limit the passes are synced in the request as before (no scope job)', 30 === $r3w_changed && 0 === count( $r3w_scope_jobs() ) );
$r3w_drain();
wpr7_wallet_disable();

$GLOBALS['wpcap_test_user_id'] = $r3p_saved_user;
$GLOBALS['wpcap_test_denied_caps'] = $r3p_saved_denied;
