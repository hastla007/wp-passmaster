<?php
/**
 * PASS-FE-05 (remaining scope): the ticket list filters and sorts across several events and dates – events
 * (one or several), date range, ticket type by name over all dates, ticket status (incl. refunded), check-in
 * state; sort by name, event, date, ticket type, status and check-in time; the CSV export of the list holds the
 * same tickets in the same order, in the user's scope and with the two access levels (full vs. basic without
 * contact data). A few hundred tickets check that pages and the export need no query per ticket.
 * Included from run.php (uses check(), make_type()).
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

use PassCaptain\Admin\Queries;
use PassCaptain\Admin\TicketsPage;
use PassCaptain\Orders;

if ( ! function_exists( 'wp_die' ) ) { function wp_die( $m = '', $t = '', $a = array() ) { throw new RuntimeException( 'wp_die: ' . $m ); } }
if ( ! function_exists( 'check_admin_referer' ) ) { function check_admin_referer( $action = -1 ) { $GLOBALS['wpcap_test_nonce_checks'][] = $action; return 1; } }
if ( ! function_exists( 'wp_nonce_url' ) ) { function wp_nonce_url( $u, $a = -1 ) { return $u . '&_wpnonce=n'; } }
if ( ! function_exists( 'wp_timezone_string' ) ) { function wp_timezone_string() { return 'UTC'; } }

echo "PASS-FE-05: ticket list filters, sorting and CSV over several events\n";
global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
unset( $GLOBALS['wpcap_test_user_can'] );

/* ---------------------------------------------------------------- fixture */
$f31_mark = 'F31-' . uniqid();
$f31_event = static function ( $name, $days ) use ( $wpdb, $p ) {
	$now = gmdate( 'Y-m-d H:i:s' );
	$wpdb->insert( "{$p}wpcap_events", array( 'name' => $name, 'slug' => 'f31' . uniqid(), 'description' => '', 'status' => 'published', 'created_at' => $now, 'updated_at' => $now ) );
	$event = (int) $wpdb->insert_id;
	return array( $event, $GLOBALS['f31_occ']( $event, $days ) );
};
$GLOBALS['f31_occ'] = static function ( $event, $days ) use ( $wpdb, $p ) {
	$wpdb->insert( "{$p}wpcap_occurrences", array( 'event_id' => $event, 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ), 'timezone' => 'Europe/Vienna', 'location' => 'Wien', 'capacity' => 0, 'status' => 'scheduled' ) );
	return (int) $wpdb->insert_id;
};
$f31_type = static function ( $occ, $name ) use ( $wpdb, $p ) {
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ, 'name' => $name, 'price_minor' => 0, 'currency' => 'EUR', 'capacity' => 500, 'max_per_order' => 50, 'status' => 'active' ) );
	return (int) $wpdb->insert_id;
};
$f31_buy = static function ( $type, $qty, array $names = array() ) {
	wpcap_test_reset_transients();
	$attendees = array();
	foreach ( $names as $name ) { $attendees[] = array( 'ticket_type_id' => $type, 'name' => $name ); }
	$r = Orders::create( array( 'email' => 'f31-' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => $qty ) ), 'idempotency_key' => 'f31-' . uniqid( '', true ), 'attendees' => $attendees ) );
	return is_wp_error( $r ) ? 0 : (int) $r['order_id'];
};
list( $f31_a, $f31_a1 ) = $f31_event( "Alpha $f31_mark", 10 );
$f31_a2 = $GLOBALS['f31_occ']( $f31_a, 40 );
list( $f31_b, $f31_b1 ) = $f31_event( "Beta $f31_mark", 20 );
list( $f31_c, $f31_c1 ) = $f31_event( "Gamma $f31_mark", 15 );
$f31_ta1 = $f31_type( $f31_a1, 'Standard' );
$f31_ta2 = $f31_type( $f31_a2, 'Standard' );
$f31_tvip = $f31_type( $f31_a2, 'VIP' );
$f31_tb1 = $f31_type( $f31_b1, 'Standard' );
$f31_tc1 = $f31_type( $f31_c1, 'Standard' );
$f31_orders = array(
	$f31_buy( $f31_ta1, 3, array( 'Carla Zeh', 'Anton Berg', 'Mia Ost' ) ),
	$f31_buy( $f31_ta2, 2, array( 'Bruno Fink', 'Dora Lind' ) ),
	$f31_buy( $f31_tvip, 1, array( 'Emil Vogt' ) ),
	$f31_buy( $f31_tb1, 2, array( 'Fritz Gans', 'Gina Holm' ) ),
	$f31_buy( $f31_tc1, 1, array( 'Hugo Ilg' ) ),
);
$f31_ids = static function ( $type ) use ( $wpdb, $p ) {
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE ticket_type_id=%d ORDER BY ticket_id", $type ) ) );
};
$f31_a1_ids = $f31_ids( $f31_ta1 );
$f31_a2_ids = $f31_ids( $f31_ta2 );
$f31_b1_ids = $f31_ids( $f31_tb1 );
// A1: first revoked, second checked in (earlier); A2: first refunded (revoked + flag); B1: first checked in (later).
$wpdb->update( "{$p}wpcap_tickets", array( 'status' => 'revoked' ), array( 'ticket_id' => $f31_a1_ids[0] ) );
$wpdb->update( "{$p}wpcap_tickets", array( 'status' => 'revoked', 'refunded' => 1 ), array( 'ticket_id' => $f31_a2_ids[0] ) );
foreach ( array( array( $f31_a1_ids[1], $f31_a, 3600 ), array( $f31_b1_ids[0], $f31_b, 60 ) ) as $f31_ci ) {
	$wpdb->update( "{$p}wpcap_tickets", array( 'status' => 'checked_in' ), array( 'ticket_id' => $f31_ci[0] ) );
	$wpdb->insert( "{$p}wpcap_checkins", array( 'ticket_id' => $f31_ci[0], 'event_id' => $f31_ci[1], 'occurrence_day_id' => 0, 'user_id' => 1, 'result' => 'checked_in', 'device_id' => 0, 'source' => 'admin', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $f31_ci[2] ) ) );
}
check( 'fixture: three events, Alpha with two dates (Standard on both, VIP on the second), nine tickets', 5 === count( array_filter( $f31_orders ) ) && 3 === count( $f31_a1_ids ) && 2 === count( $f31_a2_ids ) && 2 === count( $f31_b1_ids ) );

/* ---------------------------------------------------------------- request filters */
$f31_f = TicketsPage::filters( array( 'event_ids' => array( (string) $f31_a, (string) $f31_b, 'x', '0' ), 'type_name' => ' Standard ', 'date_from' => '2026-02-30', 'date_to' => '2027-01-05', 'status' => 'refunded', 'checkin' => 'yes', 'orderby' => 'checkin', 'order' => 'desc' ) );
check( 'FE-05 filters: several events (array), type name with several events, invalid date dropped, refunded, check-in, check-in sort', array( $f31_a, $f31_b ) === $f31_f['event_ids'] && 0 === $f31_f['event_id'] && 'Standard' === $f31_f['type_name'] && '' === $f31_f['date_from'] && '2027-01-05' === $f31_f['date_to'] && 'refunded' === $f31_f['status'] && 'yes' === $f31_f['checkin'] && 'checkin' === $f31_f['orderby'] && '' === $f31_f['order'] );
$f31_one = TicketsPage::filters( array( 'event_ids' => array( (string) $f31_a ) ) );
$f31_comma = TicketsPage::filters( array( 'event_ids' => "$f31_a,$f31_b,$f31_a" ) );
$f31_nested = TicketsPage::filters( array( 'event_ids' => array( "$f31_a,$f31_b" ), 'event_id' => (string) $f31_b ) );
$f31_many = TicketsPage::filters( array( 'event_ids' => implode( ',', range( 1, 80 ) ) ) );
$f31_bad = TicketsPage::filters( array( 'checkin' => 'maybe', 'status' => 'deleted', 'date_to' => '2027-13-01', 'type_name' => array( 'x' ) ) );
check( 'FE-05 filters: one chosen event stays event_id (dates/types of one event), comma list, unique, at most 50, unknown values dropped', $f31_a === $f31_one['event_id'] && array( $f31_a, $f31_b ) === $f31_comma['event_ids'] && array( $f31_b, $f31_a ) === $f31_nested['event_ids'] && 50 === count( $f31_many['event_ids'] ) && '' === $f31_bad['checkin'] && '' === $f31_bad['status'] && '' === $f31_bad['date_to'] && '' === $f31_bad['type_name'] && ! TicketsPage::has_filter( $f31_bad ) );
$f31_args = TicketsPage::list_args( $f31_f );
$f31_round = TicketsPage::filters( array( 'event_ids' => $f31_args['event_ids'] ?? '', 'type_name' => $f31_args['type_name'] ?? '', 'date_to' => $f31_args['date_to'] ?? '', 'status' => $f31_args['status'] ?? '', 'checkin' => $f31_args['checkin'] ?? '', 'orderby' => $f31_args['orderby'] ?? '' ) );
check( 'FE-05 URL state: several events as a comma list, every filter survives the round trip (pagination, views, CSV link)', "$f31_a,$f31_b" === ( $f31_args['event_ids'] ?? '' ) && ! isset( $f31_args['event_id'] ) && $f31_round === $f31_f && array( 'event_id' => $f31_a ) === TicketsPage::list_args( $f31_one ) );
check( 'FE-05 filters: date range, check-in state or several events alone count as a filter', TicketsPage::has_filter( TicketsPage::filters( array( 'date_from' => '2027-01-01' ) ) ) && TicketsPage::has_filter( TicketsPage::filters( array( 'checkin' => 'no' ) ) ) && TicketsPage::has_filter( $f31_comma ) );
$f31_back = new ReflectionMethod( TicketsPage::class, 'back_url' );
$f31_back->setAccessible( true );
parse_str( (string) wp_parse_url( $f31_back->invoke( null, array( 'return_event_ids' => "$f31_a,$f31_b", 'return_date_from' => '2027-01-01', 'return_date_to' => 'bogus', 'return_checkin' => 'no', 'return_status' => 'refunded', 'return_type_name' => 'Standard' ) ), PHP_URL_QUERY ), $f31_q );
check( 'FE-05 A414: events, date range, check-in state and status "refunded" survive an action (invalid date dropped)', "$f31_a,$f31_b" === ( $f31_q['event_ids'] ?? '' ) && '2027-01-01' === ( $f31_q['date_from'] ?? '' ) && ! isset( $f31_q['date_to'] ) && 'no' === ( $f31_q['checkin'] ?? '' ) && 'refunded' === ( $f31_q['status'] ?? '' ) && 'Standard' === ( $f31_q['type_name'] ?? '' ) );

/* ---------------------------------------------------------------- filter combinations (administrator) */
$f31_search = static function ( array $q, $page = 1, $per_page = 100 ) {
	return TicketsPage::search( TicketsPage::filters( $q ), $page, $per_page );
};
$f31_ab = array( 'event_ids' => array( $f31_a, $f31_b ) );
$f31_total = static function ( array $q ) use ( $f31_search, $f31_ab ) { return $f31_search( $f31_ab + $q )['total']; };
$f31_later = gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS );
$f31_mid = gmdate( 'Y-m-d', time() + 25 * DAY_IN_SECONDS );
check( 'FE-05: two events at once (Gamma left out), total and rows agree', 8 === $f31_total( array() ) && 8 === count( $f31_search( $f31_ab )['rows'] ) && ! in_array( $f31_c, array_map( static fn( $r ) => (int) $r->event_id, $f31_search( $f31_ab )['rows'] ), true ) );
check( 'FE-05: ticket type by name over the dates of both events', 7 === $f31_total( array( 'type_name' => 'Standard' ) ) && 1 === $f31_total( array( 'type_name' => 'VIP' ) ) );
check( 'FE-05: date range of the start of the date (from, to, both)', 3 === $f31_total( array( 'date_from' => $f31_later ) ) && 5 === $f31_total( array( 'date_to' => $f31_mid ) ) && 2 === $f31_total( array( 'date_from' => gmdate( 'Y-m-d', time() + 12 * DAY_IN_SECONDS ), 'date_to' => $f31_mid ) ) );
check( 'FE-05: status filters (refunded is the flag, revoked includes the refunded ticket)', 1 === $f31_total( array( 'status' => 'refunded' ) ) && 2 === $f31_total( array( 'status' => 'revoked' ) ) && 2 === $f31_total( array( 'status' => 'checked_in' ) ) && 4 === $f31_total( array( 'status' => 'valid' ) ) );
check( 'FE-05: check-in state (as in the attendance figures)', 2 === $f31_total( array( 'checkin' => 'yes' ) ) && 6 === $f31_total( array( 'checkin' => 'no' ) ) );
check( 'FE-05: combination – Standard, valid, not checked in, dates up to day 25 (one ticket each on A1 and B1)', 2 === $f31_total( array( 'type_name' => 'Standard', 'status' => 'valid', 'checkin' => 'no', 'date_to' => $f31_mid ) ) && 0 === $f31_total( array( 'type_name' => 'VIP', 'date_to' => $f31_mid ) ) );
check( 'FE-05: a date of one event with several events chosen is ignored by the request filter (needs exactly one event)', 0 === TicketsPage::filters( $f31_ab + array( 'occurrence_id' => $f31_a2 ) )['occurrence_id'] && 2 === $f31_search( array( 'event_ids' => array( $f31_a ), 'occurrence_id' => $f31_a2, 'type_name' => 'Standard' ) )['total'] );

/* ---------------------------------------------------------------- sorting and pagination */
$f31_col = static function ( $orderby, $field, $order = '' ) use ( $f31_search, $f31_ab ) {
	return array_map( static fn( $r ) => $r->$field, $f31_search( $f31_ab + array( 'orderby' => $orderby, 'order' => $order ) )['rows'] );
};
$f31_names = $f31_col( 'name', 'attendee_name' );
check( 'FE-05 sort: by name (alphabetical over both events)', array( 'Anton Berg', 'Bruno Fink', 'Carla Zeh', 'Dora Lind', 'Emil Vogt', 'Fritz Gans', 'Gina Holm', 'Mia Ost' ) === $f31_names );
$f31_ev = $f31_col( 'event', 'event_id' );
check( 'FE-05 sort: by event (Alpha before Beta), within Alpha by date', array( $f31_a, $f31_a, $f31_a, $f31_a, $f31_a, $f31_a, $f31_b, $f31_b ) === array_map( 'intval', $f31_ev ) && array( $f31_a1, $f31_a1, $f31_a1, $f31_a2, $f31_a2, $f31_a2 ) === array_map( 'intval', array_slice( $f31_col( 'event', 'occurrence_id' ), 0, 6 ) ) );
check( 'FE-05 sort: by date in both directions', $f31_a1 === (int) $f31_col( 'date', 'occurrence_id' )[0] && $f31_a2 === (int) $f31_col( 'date', 'occurrence_id', 'desc' )[0] );
check( 'FE-05 sort: by ticket type (Standard before VIP)', 'VIP' === $f31_col( 'type', 'ticket_name' )[7] && 'Standard' === $f31_col( 'type', 'ticket_name' )[0] );
check( 'FE-05 sort: by status (valid, checked in, revoked)', array( 'valid', 'valid', 'valid', 'valid', 'checked_in', 'checked_in', 'revoked', 'revoked' ) === $f31_col( 'status', 'status' ) );
$f31_ci_sorted = array_map( 'intval', $f31_col( 'checkin', 'ticket_id' ) );
check( 'FE-05 sort: by check-in time, latest admission first, tickets without one after it', array( $f31_b1_ids[0], $f31_a1_ids[1] ) === array_slice( $f31_ci_sorted, 0, 2 ) && 8 === count( array_unique( $f31_ci_sorted ) ) && null !== $f31_search( $f31_ab + array( 'orderby' => 'checkin' ) )['rows'][0]->last_checkin_at && isset( Queries::ticket_orders()['checkin'] ) );
$f31_full = array_map( static fn( $r ) => (int) $r->ticket_id, $f31_search( $f31_ab + array( 'orderby' => 'name' ) )['rows'] );
$f31_paged = array();
for ( $f31_pg = 1; $f31_pg <= 3; $f31_pg++ ) {
	$f31_page = $f31_search( $f31_ab + array( 'orderby' => 'name' ), $f31_pg, 3 );
	$f31_paged = array_merge( $f31_paged, array_map( static fn( $r ) => (int) $r->ticket_id, $f31_page['rows'] ) );
}
check( 'FE-05 pagination: three pages of three give the whole sorted list once, total on every page', $f31_full === $f31_paged && 8 === $f31_page['total'] && 2 === count( $f31_page['rows'] ) );

/* ---------------------------------------------------------------- CSV equals list, access levels */
$f31_csv = static function ( array $q ) {
	$export = TicketsPage::csv_export( TicketsPage::filters( $q ) );
	return array( 'level' => $export['level'], 'header' => $export['header'], 'rows' => iterator_to_array( $export['rows'], false ), 'total' => $export['total'] );
};
$f31_q = $f31_ab + array( 'orderby' => 'name', 'status' => '' );
$f31_admin_csv = $f31_csv( $f31_q );
$f31_list_pub = array_map( static fn( $r ) => (string) $r->public_id, $f31_search( $f31_q )['rows'] );
check( 'FE-05 CSV equals list: same tickets in the same order, same total', $f31_list_pub === array_column( $f31_admin_csv['rows'], 0 ) && 8 === $f31_admin_csv['total'] );
$f31_list_rows = $f31_search( $f31_q )['rows'];
$f31_same = true;
foreach ( $f31_list_rows as $f31_i => $f31_r ) {
	$f31_c = $f31_admin_csv['rows'][ $f31_i ];
	$f31_same = $f31_same && $f31_c[1] === $f31_r->event_name && $f31_c[3] === $f31_r->ticket_name && 0 === strpos( $f31_c[4], PassCaptain\Admin\Forms::status_label( $f31_r->status, 'ticket' ) ) && $f31_c[5] === (string) $f31_r->attendee_name && ( $f31_r->last_checkin_at ? '' !== end( $f31_c ) : '' === end( $f31_c ) );
}
check( 'FE-05 CSV equals list: event, ticket type, status, name and check-in time per row', $f31_same && 1 === count( array_filter( array_column( $f31_admin_csv['rows'], 4 ), static fn( $s ) => false !== strpos( $s, '(erstattet)' ) ) ) );
check( 'FE-05 CSV (administrator): full level with attendee and buyer e-mail and order', 'full' === $f31_admin_csv['level'] && in_array( 'E-Mail Besteller', $f31_admin_csv['header'], true ) && count( $f31_admin_csv['header'] ) === count( $f31_admin_csv['rows'][0] ) && false !== strpos( wp_json_encode( $f31_admin_csv['rows'] ), 'f31-' ) );
$f31_filtered = $f31_csv( $f31_ab + array( 'type_name' => 'Standard', 'checkin' => 'no', 'orderby' => 'event' ) );
check( 'FE-05 CSV honours every filter and the sort order of the list', array_map( static fn( $r ) => (string) $r->public_id, $f31_search( $f31_ab + array( 'type_name' => 'Standard', 'checkin' => 'no', 'orderby' => 'event' ) )['rows'] ) === array_column( $f31_filtered['rows'], 0 ) && 5 === count( $f31_filtered['rows'] ) );
$f31_chunk = static fn() => 3;
add_filter( 'wpcap_attendee_list_chunk', $f31_chunk );
$f31_chunked = $f31_csv( $f31_q );
remove_filter( 'wpcap_attendee_list_chunk', $f31_chunk );
check( 'FE-05 CSV is read block by block (blocks of 3) with the same result', $f31_chunked['rows'] === $f31_admin_csv['rows'] );

// Staff: door staff (check-in only) of Alpha and Beta → basic level; order staff of Beta only → scope.
$f31_all_caps = array( 'manage_options', 'wpcap_manage_orders', 'wpcap_manage_events', 'wpcap_checkin', 'wpcap_view_reports', 'wpcap_view_finance', 'wpcap_refund', 'wpcap_approve_refunds' );
$f31_as = static function ( $user_id, array $caps, callable $fn ) use ( $f31_all_caps ) {
	$GLOBALS['wpcap_test_user_id'] = $user_id;
	$GLOBALS['wpcap_test_denied_caps'] = array_values( array_diff( $f31_all_caps, $caps ) );
	try { return $fn(); } finally { $GLOBALS['wpcap_test_denied_caps'] = array(); $GLOBALS['wpcap_test_user_id'] = 1; }
};
$f31_door = 9331;
$f31_office = 9332;
$wpdb->query( "DELETE FROM {$p}wpcap_event_staff WHERE user_id IN ($f31_door,$f31_office)" );
foreach ( array( $f31_a, $f31_b ) as $f31_e ) { $wpdb->insert( "{$p}wpcap_event_staff", array( 'event_id' => $f31_e, 'user_id' => $f31_door, 'capability' => 'wpcap_checkin' ) ); }
$wpdb->insert( "{$p}wpcap_event_staff", array( 'event_id' => $f31_b, 'user_id' => $f31_office, 'capability' => 'wpcap_manage_orders' ) );
$f31_door_csv = $f31_as( $f31_door, array( 'wpcap_checkin' ), static fn() => $f31_csv( $f31_q ) );
check( 'FE-05 CSV limited level (door staff): no e-mail or order columns, no address in the rows, same tickets', 'basic' === $f31_door_csv['level'] && ! in_array( 'E-Mail Teilnehmer', $f31_door_csv['header'], true ) && ! in_array( 'Bestellung', $f31_door_csv['header'], true ) && false === strpos( wp_json_encode( $f31_door_csv['rows'] ), '@' ) && array_column( $f31_door_csv['rows'], 0 ) === array_column( $f31_admin_csv['rows'], 0 ) && count( $f31_door_csv['header'] ) === count( $f31_door_csv['rows'][0] ) );
$f31_office_list = $f31_as( $f31_office, array( 'wpcap_manage_orders' ), static fn() => $f31_search( $f31_ab ) );
$f31_office_a = $f31_as( $f31_office, array( 'wpcap_manage_orders' ), static fn() => $f31_search( array( 'event_ids' => array( $f31_a ) ) ) );
$f31_office_csv = $f31_as( $f31_office, array( 'wpcap_manage_orders' ), static fn() => $f31_csv( $f31_ab ) );
$f31_alpha_pub = array_map( 'strval', $wpdb->get_col( "SELECT t.public_id FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id WHERE tt.occurrence_id IN ($f31_a1,$f31_a2)" ) );
check( 'FE-05 scope: staff of Beta only filtering Alpha and Beta sees the Beta tickets only, Alpha alone gives none', 2 === $f31_office_list['total'] && array( $f31_b ) === array_values( array_unique( array_map( static fn( $r ) => (int) $r->event_id, $f31_office_list['rows'] ) ) ) && 0 === $f31_office_a['total'] );
check( 'FE-05 scope: … and the CSV of that user holds no Alpha ticket (basic level: no full list right)', 2 === count( $f31_office_csv['rows'] ) && ! array_intersect( $f31_alpha_pub, array_column( $f31_office_csv['rows'], 0 ) ) && 'basic' === $f31_office_csv['level'] );
check( 'FE-05 level: full only when every date of the result has the full list', 'full' === TicketsPage::csv_level( array( $f31_a1, $f31_b1 ) ) && 'basic' === TicketsPage::csv_level( array() ) && 'basic' === TicketsPage::csv_level( array( $f31_a1, $f31_b1 ), 1 ) );

/* ---------------------------------------------------------------- handler, page, accessibility */
$f31_end = static function () { throw new RuntimeException( 'f31-end' ); };
add_action( 'wpcap_response_end', $f31_end );
$_GET = array( 'event_ids' => "$f31_a,$f31_b", 'orderby' => 'name', '_wpnonce' => 'n' );
$GLOBALS['wpcap_test_nonce_checks'] = array();
ob_start();
try { TicketsPage::handle_csv(); } catch ( RuntimeException $e ) { /* response end */ }
$f31_out = (string) ob_get_clean();
$f31_audit = $wpdb->get_row( "SELECT * FROM {$p}wpcap_audit_logs WHERE action='pii_exported' ORDER BY audit_id DESC LIMIT 1" );
$_GET = array();
ob_start();
$f31_died = '';
try { TicketsPage::handle_csv(); } catch ( Throwable $e ) { $f31_died = $e->getMessage(); }
ob_end_clean();
remove_filter( 'wpcap_response_end', $f31_end );
check( 'FE-05 handler: nonce checked, CSV with header and the list rows, export logged (kind, level, row count, no search terms)', in_array( TicketsPage::CSV_ACTION, (array) $GLOBALS['wpcap_test_nonce_checks'], true ) && false !== strpos( $f31_out, 'Ticket;Event;Termin;Ticketart;Status;Name' ) && false !== strpos( $f31_out, $f31_list_pub[0] ) && $f31_audit && false !== strpos( (string) $f31_audit->details, 'ticket_list_csv' ) && false !== strpos( (string) $f31_audit->details, '"rows":8' ) );
check( 'FE-05 handler: without a filter there is no export of every ticket', false !== strpos( $f31_died, 'Filter' ) );
check( 'FE-05: export action registered with step-up category "exports"', isset( PassCaptain\Admin\Menu::handlers()[ TicketsPage::CSV_ACTION ] ) && array( 'exports' ) === ( PassCaptain\Security\StepUp::ADMIN_ACTIONS['wpcap_tickets_csv'] ?? null ) );

$_GET = array( 'page' => TicketsPage::SLUG, 'event_ids' => array( (string) $f31_a, (string) $f31_b ), 'date_to' => $f31_mid, 'checkin' => 'no', 'status' => 'valid' );
ob_start();
try { TicketsPage::render(); } catch ( Throwable $e ) { echo 'EXCEPTION ' . $e->getMessage(); }
$f31_html = (string) ob_get_clean();
$_GET = array();
check( 'FE-05 page: labelled multiple event select with both events chosen, labelled date fields and check-in filter', false === strpos( $f31_html, 'EXCEPTION' ) && false !== strpos( $f31_html, '<label for="wpcap-ticket-events">' ) && false !== strpos( $f31_html, 'name="event_ids[]" id="wpcap-ticket-events" multiple' ) && false !== strpos( $f31_html, 'value="' . $f31_a . '" selected' ) && false !== strpos( $f31_html, 'value="' . $f31_b . '" selected' ) && (bool) preg_match( '#<label>[^<]+<input type="date" name="date_to" value="' . preg_quote( $f31_mid, '#' ) . '">#', $f31_html ) && false !== strpos( $f31_html, 'name="checkin"' ) && false !== strpos( $f31_html, 'aria-label="Check-in"' ) );
check( 'FE-05 page: result count announced (role=status), reset link to the bare list, CSV link with the same filters', (bool) preg_match( '#<p class="wpcap-result-count" role="status" aria-live="polite">2 Tickets gefunden</p>#', $f31_html ) && false !== strpos( $f31_html, 'Filter zurücksetzen' ) && false !== strpos( $f31_html, 'href="' . esc_url( PassCaptain\Admin\Forms::page_url( TicketsPage::SLUG ) ) . '"' ) && false !== strpos( $f31_html, 'action=wpcap_tickets_csv' ) && false !== strpos( $f31_html, 'checkin=no' ) && (bool) preg_match( '#event_ids=' . $f31_a . '(%2C|,)' . $f31_b . '#', $f31_html ) );
$f31_bare = ( static function () { $_GET = array( 'page' => TicketsPage::SLUG ); ob_start(); try { TicketsPage::render(); } catch ( Throwable $e ) { echo 'EXCEPTION'; } $_GET = array(); return (string) ob_get_clean(); } )();
check( 'FE-05 page: without a filter no reset link, no count and no CSV link', false === strpos( $f31_bare, 'Filter zurücksetzen' ) && false === strpos( $f31_bare, 'wpcap-result-count' ) && false === strpos( $f31_bare, 'wpcap_tickets_csv' ) );

/* ---------------------------------------------------------------- a few hundred tickets: no query per ticket */
list( $f31_d, $f31_d1 ) = $f31_event( "Delta $f31_mark", 5 );
$f31_td = $f31_type( $f31_d1, 'Standard' );
for ( $f31_k = 0; $f31_k < 6; $f31_k++ ) { $f31_buy( $f31_td, 50 ); }
$f31_d_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_tickets WHERE ticket_type_id=$f31_td" );
$f31_staff = 9333;
$wpdb->query( "DELETE FROM {$p}wpcap_event_staff WHERE user_id=$f31_staff" );
foreach ( array( 'wpcap_manage_orders', 'wpcap_checkin' ) as $f31_cap ) { $wpdb->insert( "{$p}wpcap_event_staff", array( 'event_id' => $f31_d, 'user_id' => $f31_staff, 'capability' => $f31_cap ) ); }
$f31_page_queries = static function ( $per_page ) use ( $f31_d ) {
	global $wpdb;
	$filters = TicketsPage::filters( array( 'event_ids' => array( $f31_d ), 'orderby' => 'name' ) );
	$before = $wpdb->num_queries;
	$data = TicketsPage::list_data( $filters, 1, $per_page );
	foreach ( $data['rows'] as $row ) {
		TicketsPage::checkbox_cell( $row );
		foreach ( array_keys( TicketsPage::list_columns() ) as $column ) { TicketsPage::list_cell( $column, $row, $filters, 1, false ); }
	}
	return array( $wpdb->num_queries - $before, count( $data['rows'] ) );
};
list( $f31_q50, $f31_n50 ) = $f31_as( $f31_staff, array( 'wpcap_manage_orders', 'wpcap_checkin' ), static fn() => $f31_page_queries( 50 ) );
list( $f31_q200, $f31_n200 ) = $f31_as( $f31_staff, array( 'wpcap_manage_orders', 'wpcap_checkin' ), static fn() => $f31_page_queries( 200 ) );
check( "FE-05 performance: $f31_d_count tickets; a page of 200 rows with all cells needs no query per ticket (50 rows: $f31_q50, 200 rows: $f31_q200 queries)", 300 === $f31_d_count && 50 === $f31_n50 && 200 === $f31_n200 && $f31_q200 - $f31_q50 <= 5 );
$f31_before = $wpdb->num_queries;
$f31_started = microtime( true );
$f31_big = $f31_as( $f31_staff, array( 'wpcap_manage_orders', 'wpcap_checkin' ), static fn() => $f31_csv( array( 'event_ids' => array( $f31_d ), 'orderby' => 'checkin' ) ) );
$f31_big_q = $wpdb->num_queries - $f31_before;
$f31_ms = (int) round( ( microtime( true ) - $f31_started ) * 1000 );
check( "FE-05 performance: CSV of 300 tickets in blocks ($f31_big_q queries, $f31_ms ms), basic level for staff without the full list", 300 === count( $f31_big['rows'] ) && 300 === count( array_unique( array_column( $f31_big['rows'], 0 ) ) ) && $f31_big_q <= 30 && 'basic' === $f31_big['level'] );
$f31_explain = $wpdb->get_results( 'EXPLAIN ' . $wpdb->prepare( "SELECT t.ticket_id FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE o.event_id IN (%d,%d) AND tt.name=%s", $f31_a, $f31_b, 'Standard' ) );
$f31_full_scan = array_filter( (array) $f31_explain, static fn( $r ) => 'ALL' === strtoupper( (string) ( $r->type ?? '' ) ) && false !== strpos( (string) ( $r->table ?? '' ), 'tickets' ) );
check( 'FE-05 performance: events/type filter reads the tickets through an index (no full scan of the ticket table)', ! $f31_full_scan );

// Cleanup: cancel the free orders so no counters stay behind.
foreach ( $wpdb->get_col( "SELECT DISTINCT t.order_id FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id WHERE tt.ticket_type_id IN ($f31_ta1,$f31_ta2,$f31_tvip,$f31_tb1,$f31_tc1,$f31_td)" ) as $f31_o ) {
	Orders::cancel_order( (int) $f31_o, 'f31_cleanup' );
}
$wpdb->query( "DELETE FROM {$p}wpcap_event_staff WHERE user_id IN ($f31_door,$f31_office,$f31_staff)" );
