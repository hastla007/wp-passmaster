<?php
/**
 * Passes – owner decisions of 30.11.2026 ("Sinnvolle Standards"):
 *  - online sale end per pass: start of the LAST included date (default; the anchor follows the next
 *    date) or of the FIRST; optional pro-rata price after dates began (default off);
 *  - offline "N of M": package fields for the device-side check (pass_used, descriptor), over-use found
 *    at sync is an open admission conflict "pass_limit_reached";
 *  - cancellation of an included date: M reduced, N capped, buyer informed, day refund only for usable
 *    dates actually lost;
 *  - upgrade: passes stored before the options keep their former sale end ('first').
 * Included from run.php (uses check(), ticket_code_for()).
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Admission\Conflicts;
use PassCaptain\Admission\ConflictsPage;
use PassCaptain\Checkin;
use PassCaptain\Modules\Passes;
use PassCaptain\OccurrenceCancellation;
use PassCaptain\OfflineScanner\Package;
use PassCaptain\Orders;
use PassCaptain\Passes\AdminPage as PassAdmin;
use PassCaptain\Passes\Cancellation as PassCancellation;
use PassCaptain\Passes\Definitions;
use PassCaptain\Passes\Display;
use PassCaptain\Passes\Offline as PassOffline;
use PassCaptain\Passes\Sales as PassSales;
use PassCaptain\Settings;

Passes::register();
global $wpdb;
$p = $wpdb->prefix;
$pd_user_before = $GLOBALS['wpcap_test_user_id'] ?? null;
$pd_auto_before = Settings::get( 'auto_refund_cancelled' );
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_filters']['wpcap_admission_day_cutoff_hour'] = 0;
Settings::update( array( 'auto_refund_cancelled' => 0, 'refund_approval_threshold' => 0, 'require_2fa_for_refunds' => 0 ) );

function pd_utc( $local ) { return gmdate( 'Y-m-d H:i:s', ( new DateTimeImmutable( $local, new DateTimeZone( 'Europe/Vienna' ) ) )->getTimestamp() ); }
function pd_at( $local ) { if ( null === $local ) { unset( $GLOBALS['wpcap_test_filters']['wpcap_now'] ); return; } $GLOBALS['wpcap_test_filters']['wpcap_now'] = strtotime( pd_utc( $local ) . ' UTC' ); }
function pd_event( $name ) {
	global $wpdb;
	$now = gmdate( 'Y-m-d H:i:s' );
	$wpdb->insert( "{$wpdb->prefix}wpcap_events", array( 'name' => $name, 'slug' => 'pd' . uniqid(), 'description' => '', 'status' => 'published', 'created_at' => $now, 'updated_at' => $now ) );
	return (int) $wpdb->insert_id;
}
function pd_occ( $event, $day, $capacity = 0 ) {
	global $wpdb;
	$wpdb->insert( "{$wpdb->prefix}wpcap_occurrences", array( 'event_id' => $event, 'starts_at' => pd_utc( "$day 14:00" ), 'ends_at' => pd_utc( "$day 23:00" ), 'timezone' => 'Europe/Vienna', 'location' => 'Gelände', 'capacity' => $capacity, 'status' => 'scheduled' ) );
	return (int) $wpdb->insert_id;
}
function pd_pass( $anchor, array $occurrences, array $options = array(), $price = 0, $name = 'Pass' ) {
	$r = Definitions::create( array_merge( array( 'occurrence_id' => $anchor, 'name' => $name, 'price_minor' => $price, 'occurrence_ids' => $occurrences ), $options ) );
	return is_wp_error( $r ) ? 0 : (int) $r;
}
function pd_buy( $type, $qty = 1, $email = null, array $internal = array() ) {
	$GLOBALS['wpcap_test_transients'] = array();
	return Orders::create( array( 'email' => $email ?: 'pd' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => $qty ) ), 'idempotency_key' => 'pd-' . uniqid( '', true ) ), $internal + array( 'skip_rate_limit' => true ) );
}
function pd_anchor( $type ) { global $wpdb; return (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$wpdb->prefix}wpcap_ticket_types WHERE ticket_type_id=%d", $type ) ); }
function pd_code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : 'ok'; }

/* ================================================================ upgrade */

echo "Passes 30.11.: schema and upgrade\n";
$pd_cols = array_map( 'strtolower', $wpdb->get_col( "SHOW COLUMNS FROM {$p}wpcap_pass_types" ) );
check( 'pass types have the columns sale_end and prorate', in_array( 'sale_end', $pd_cols, true ) && in_array( 'prorate', $pd_cols, true ) );
$pd_ev0 = pd_event( 'Upgrade-Festival' );
$pd_u1 = pd_occ( $pd_ev0, '2028-05-01' );
$pd_u2 = pd_occ( $pd_ev0, '2028-05-02' );
$pd_legacy = pd_pass( $pd_u1, array( $pd_u1, $pd_u2 ), array(), 0, 'Altpass' );
// An install from before the options: drop the columns, re-add them like dbDelta (ADD COLUMN with default).
$wpdb->query( "ALTER TABLE {$p}wpcap_pass_types DROP COLUMN sale_end, DROP COLUMN prorate" );
$pd_create = '';
foreach ( Passes::schema( $p, '' ) as $pd_sql ) { if ( false !== strpos( $pd_sql, "CREATE TABLE {$p}wpcap_pass_types " ) ) { $pd_create = $pd_sql; } }
foreach ( preg_split( '/\r?\n/', $pd_create ) as $pd_line ) {
	$pd_line = trim( rtrim( trim( $pd_line ), ',' ) );
	if ( preg_match( '/^(sale_end|prorate)\s/', $pd_line ) ) { $wpdb->query( "ALTER TABLE {$p}wpcap_pass_types ADD COLUMN $pd_line" ); }
}
Definitions::flush();
$pd_lc = Definitions::get( $pd_legacy );
check( 'upgrade: a pass stored before the options keeps its former sale end (first date) and full price', $pd_lc && 'first' === $pd_lc->sale_end && 0 === $pd_lc->prorate && '' === (string) $wpdb->get_var( "SELECT sale_end FROM {$p}wpcap_pass_types WHERE type_id=$pd_legacy" ) );
$pd_new = pd_pass( $pd_u1, array( $pd_u1, $pd_u2 ), array(), 0, 'Neupass' );
check( 'new passes default to "start of the last date", pro rata off', 'last' === Definitions::get( $pd_new )->sale_end && 0 === Definitions::get( $pd_new )->prorate );
check( 'saving other options keeps sale end and pro rata', ! is_wp_error( Definitions::save( $pd_new, array( 'prorate' => 1 ) ) ) && ! is_wp_error( Definitions::save( $pd_new, array( 'entry_mode' => 'reentry' ) ) ) && 'last' === Definitions::get( $pd_new )->sale_end && 1 === Definitions::get( $pd_new )->prorate );
$pd_admin = PassAdmin::save( array( 'ticket_type_id' => $pd_new, 'occurrence_ids' => array( $pd_u1, $pd_u2 ), 'sale_end' => 'first' ) );
check( 'admin form: sale end is chosen, an unticked pro-rata box switches it off', ! is_wp_error( $pd_admin ) && 'first' === Definitions::get( $pd_new )->sale_end && 0 === Definitions::get( $pd_new )->prorate );

/* ================================================================ sale end "last" */

echo "Passes 30.11.: online sale until the start of the last date\n";
$pd_ev = pd_event( 'Sommerfestival' );
$pd_d1 = pd_occ( $pd_ev, '2028-06-01', 50 );
$pd_d2 = pd_occ( $pd_ev, '2028-06-02', 50 );
$pd_d3 = pd_occ( $pd_ev, '2028-06-03', 50 );
$pd_last = pd_pass( $pd_d1, array( $pd_d1, $pd_d2, $pd_d3 ), array(), 0, 'Festivalpass' );
check( 'online sale ends at the start of the last date', pd_utc( '2028-06-03 14:00' ) === PassSales::online_until( $pd_last ) );
pd_at( '2028-05-31 12:00' );
check( 'before the festival the pass is sold on its anchor', 'ok' === pd_code( pd_buy( $pd_last ) ) && 0 === PassSales::advance() && $pd_d1 === pd_anchor( $pd_last ) );
pd_at( '2028-06-01 13:55' );
check( 'shortly before the first date the anchor moves to the next date (cron, lead time)', 1 === PassSales::advance() && $pd_d2 === pd_anchor( $pd_last ) );
$pd_moved = $wpdb->get_row( "SELECT * FROM {$p}wpcap_audit_logs WHERE action='pass_reanchored' ORDER BY audit_id DESC LIMIT 1" );
check( 'the move is audited (reason sale_end_last) and idempotent', $pd_moved && $pd_d1 === (int) $pd_moved->object_id && false !== strpos( (string) $pd_moved->details, 'sale_end_last' ) && 0 === PassSales::advance() );
pd_at( '2028-06-01 18:00' );
$pd_o2 = pd_buy( $pd_last, 2 );
check( 'on the first festival day the pass is still sold online', 'ok' === pd_code( $pd_o2 ) );
$pd_codes = is_wp_error( $pd_o2 ) ? array() : ticket_code_for( $pd_o2['order_id'] );
$GLOBALS['wpcap_test_filters']['wpcap_checkin_now'] = strtotime( pd_utc( '2028-06-01 19:00' ) . ' UTC' );
$pd_in = $pd_codes ? Checkin::perform( $pd_codes[0], array( 'occurrence_id' => $pd_d1, 'idempotency_key' => 'pd-in-1' ) ) : null;
unset( $GLOBALS['wpcap_test_filters']['wpcap_checkin_now'] );
check( 'a pass bought during the first day admits on that day (pass binding, not the anchor)', is_array( $pd_in ) && 'checked_in' === ( $pd_in['status'] ?? '' ) );
check( 'capacity: the sold passes count in every remaining date after the move', 3 === Definitions::sold_units( $pd_last ) && 47 === Orders::availability( $pd_last ) );
pd_at( '2028-06-02 14:05' );
check( 'a missed run catches up: the anchor goes to the last date', 1 === PassSales::advance() && $pd_d3 === pd_anchor( $pd_last ) && 'ok' === pd_code( pd_buy( $pd_last ) ) );
pd_at( '2028-06-03 14:01' );
check( 'after the start of the last date no further move and no online sale', 0 === PassSales::advance() && 'ok' !== pd_code( pd_buy( $pd_last ) ) );

// A full first day blocks the pass while it runs, not after it is over.
$pd_evf = pd_event( 'Vollfestival' );
$pd_f1 = pd_occ( $pd_evf, '2028-06-11', 1 );
$pd_f2 = pd_occ( $pd_evf, '2028-06-12', 50 );
$pd_ff = pd_pass( $pd_f2, array( $pd_f1, $pd_f2 ), array(), 0, 'Pass mit vollem Tag' );
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $pd_f1, 'name' => 'Tag 1', 'price_minor' => 0, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active' ) );
$pd_day1 = (int) $wpdb->insert_id;
pd_at( '2028-06-10 12:00' );
check( 'the only place of day 1 is sold as day ticket', 'ok' === pd_code( pd_buy( $pd_day1 ) ) && 'ok' !== pd_code( pd_buy( $pd_ff ) ) );
pd_at( '2028-06-11 23:30' );
check( 'after day 1 is over its full capacity no longer blocks the pass', 'ok' === pd_code( pd_buy( $pd_ff ) ) );

/* ================================================================ sale end "first" */

echo "Passes 30.11.: online sale until the start of the first date\n";
$pd_ev2 = pd_event( 'Frühlingsfestival' );
$pd_s0 = pd_occ( $pd_ev2, '2028-07-01' );
$pd_s1 = pd_occ( $pd_ev2, '2028-07-02' );
$pd_s2 = pd_occ( $pd_ev2, '2028-07-03' );
// Sold on the second date (anchor), valid for all three: without the option the sale would run until the anchor starts.
$pd_first = pd_pass( $pd_s1, array( $pd_s0, $pd_s1, $pd_s2 ), array( 'sale_end' => 'first' ), 0, 'Frühpass' );
pd_at( '2028-06-30 12:00' );
check( '"first": sold before the first date', 'ok' === pd_code( pd_buy( $pd_first ) ) );
pd_at( '2028-07-01 15:00' );
$pd_closed = pd_buy( $pd_first );
check( '"first": refused online after the first date began, with a clear reason', is_wp_error( $pd_closed ) && 409 === ( $pd_closed->get_error_data()['status'] ?? 0 ) && false !== strpos( $pd_closed->get_error_message(), 'ersten enthaltenen Termins' ) );
check( '"first": no anchor move', 0 === PassSales::advance() && $pd_s1 === pd_anchor( $pd_first ) );
check( '"first": door sales (box office) are not limited by the online sale end', 'ok' === pd_code( pd_buy( $pd_first, 1, null, array( 'allow_door_sales' => true, 'source' => 'pos' ) ) ) );
$wpdb->update( "{$p}wpcap_occurrences", array( 'status' => 'cancelled' ), array( 'occurrence_id' => $pd_s0 ) );
Definitions::flush();
check( '"first": a cancelled first date does not count – the sale ends with the next one', pd_utc( '2028-07-02 14:00' ) === PassSales::online_until( $pd_first ) && 'ok' === pd_code( pd_buy( $pd_first ) ) );

/* ================================================================ pro rata */

echo "Passes 30.11.: pro-rata price\n";
$pd_ev3 = pd_event( 'Herbstfestival' );
$pd_r1 = pd_occ( $pd_ev3, '2028-09-01' );
$pd_r2 = pd_occ( $pd_ev3, '2028-09-02' );
$pd_r3 = pd_occ( $pd_ev3, '2028-09-03' );
$pd_pro = pd_pass( $pd_r1, array( $pd_r1, $pd_r2, $pd_r3 ), array( 'prorate' => 1 ), 9000, 'Anteilspass' );
$pd_full = pd_pass( $pd_r1, array( $pd_r1, $pd_r2, $pd_r3 ), array(), 9000, 'Vollpreispass' );
pd_at( '2028-08-31 12:00' );
check( 'pro rata: full price before the first date', 9000 === Orders::unit_price( $pd_pro ) && '' === Orders::price_label( Definitions::type_row( $pd_pro ) ) );
pd_at( '2028-09-01 15:00' );
check( 'pro rata: two of three dates left → two thirds of the price, with label', 6000 === Orders::unit_price( $pd_pro ) && 'Anteilig: 2 von 3 Terminen' === Orders::price_label( Definitions::type_row( $pd_pro ) ) );
check( 'pro rata is off by default (full price)', 9000 === Orders::unit_price( $pd_full ) );
PassSales::advance();
$pd_po = pd_buy( $pd_pro );
check( 'the order is charged the pro-rata price', ! is_wp_error( $pd_po ) && 6000 === (int) Orders::get( $pd_po['order_id'] )->total_minor );
$wpdb->update( "{$p}wpcap_occurrences", array( 'status' => 'cancelled' ), array( 'occurrence_id' => $pd_r3 ) );
Definitions::flush();
check( 'pro rata counts only dates that are not cancelled (1 of 2 left)', 4500 === Orders::unit_price( $pd_pro ) );
pd_at( null );

/* ================================================================ cancellation */

echo "Passes 30.11.: cancellation adjusts the allowance\n";
$pd_ev4 = pd_event( 'Absagefestival 30.11.' );
$pd_c = array();
foreach ( array( '2028-10-01', '2028-10-02', '2028-10-03', '2028-10-04' ) as $pd_day ) { $pd_c[] = pd_occ( $pd_ev4, $pd_day ); }
$pd_nm = pd_pass( $pd_c[0], $pd_c, array( 'max_occurrences' => 2, 'refund_per_day_minor' => 1000 ), 8000, 'Wahlpass 2 aus 4' );
$pd_co = pd_buy( $pd_nm, 1, 'wahlpass@example.com' );
Orders::confirm_manual_payment( $pd_co['order_id'] );
$pd_cancel = static function ( $occ ) use ( $wpdb, $p ) {
	$wpdb->update( "{$p}wpcap_occurrences", array( 'status' => 'cancelled' ), array( 'occurrence_id' => $occ ) );
	Definitions::flush();
	add_action( 'wpcap_occurrence_cancelled', array( OccurrenceCancellation::class, 'handle' ), 10, 1 );
	do_action( 'wpcap_occurrence_cancelled', $occ, 0 );
	remove_action( 'wpcap_occurrence_cancelled', array( OccurrenceCancellation::class, 'handle' ), 10 );
};
$pd_mail = static function () {
	foreach ( array_reverse( $GLOBALS['wpcap_test_mails'] ) as $m ) { if ( 'wahlpass@example.com' === $m['to'] ) { return (string) $m['body']; } }
	return '';
};
$pd_preview = PassCancellation::preview( array(), $pd_c[3] );
check( 'preview: 2 of 4 keeps its allowance (2 of 3), no refund', 1 === count( $pd_preview ) && false !== strpos( $pd_preview[0]['effect'], 'keine Erstattung' ) && false !== strpos( $pd_preview[0]['effect'], '2 aus 3' ) );
$GLOBALS['wpcap_test_mails'] = array();
$pd_cancel( $pd_c[3] );
check( 'N of M: M is reduced (2 of 3), no day refund while N still fits', array( 'n' => 2, 'm' => 3, 'limited' => true ) === Definitions::allowance( $pd_nm ) && 0 === (int) Orders::get( $pd_co['order_id'] )->refunded_minor && 0 === (int) PassCancellation::last_summary( $pd_c[3] )['day_refunds'] );
check( 'the buyer is told the remaining allowance', false !== strpos( $pd_mail(), 'an 2 von 3 Terminen nutzen' ) );
check( 'the pass labels show the new allowance', false !== strpos( Display::valid_for( $pd_nm ), '(2 aus 3 Terminen frei wählbar)' ) );
$pd_cancel( $pd_c[2] );
check( 'N reaches M: all remaining dates usable, still nothing lost', array( 'n' => 2, 'm' => 2, 'limited' => false ) === Definitions::allowance( $pd_nm ) && 0 === (int) Orders::get( $pd_co['order_id'] )->refunded_minor && false === strpos( Display::valid_for( $pd_nm ), 'frei wählbar' ) );
$GLOBALS['wpcap_test_mails'] = array();
$pd_cancel( $pd_c[1] );
check( 'N is capped to the remaining date: one usable date lost → one day refund', array( 'n' => 1, 'm' => 1, 'limited' => false ) === Definitions::allowance( $pd_nm ) && 1000 === (int) Orders::get( $pd_co['order_id'] )->refunded_minor );
check( 'the buyer is informed about the remaining date and the refund', false !== strpos( $pd_mail(), 'verbleibenden 1 Termin' ) && false !== strpos( $pd_mail(), 'erstatten wir dir' ) );
$pd_cancel( $pd_c[1] );
check( 'a repeated run refunds nothing twice', 1000 === (int) Orders::get( $pd_co['order_id'] )->refunded_minor );
check( 'the allowance change is audited', (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='pass_allowance_adjusted' AND object_id=" . (int) $pd_c[3] ) );

/* ================================================================ offline */

echo "Passes 30.11.: offline N of M\n";
$GLOBALS['wpcap_test_filters']['wpcap_offline_refresh_interval'] = 0;
$pd_ev5 = pd_event( 'Offlinefestival' );
$pd_f = array();
foreach ( array( '2028-11-01', '2028-11-02', '2028-11-03' ) as $pd_day ) { $pd_f[] = pd_occ( $pd_ev5, $pd_day ); }
$pd_off = pd_pass( $pd_f[0], $pd_f, array( 'max_occurrences' => 2 ), 0, 'Offlinepass 2 aus 3' );
$pd_oo = pd_buy( $pd_off, 1 );
$pd_ocode = is_wp_error( $pd_oo ) ? '' : ( ticket_code_for( $pd_oo['order_id'] )[0] ?? '' );
$pd_tid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE token_hash=%s", hash( 'sha256', $pd_ocode ) ) );
$GLOBALS['wpcap_test_filters']['wpcap_checkin_now'] = strtotime( pd_utc( '2028-11-01 15:00' ) . ' UTC' );
Checkin::perform( $pd_ocode, array( 'occurrence_id' => $pd_f[0], 'idempotency_key' => 'pd-off-1' ) );
unset( $GLOBALS['wpcap_test_filters']['wpcap_checkin_now'] );
$pd_occ_row = static function ( $occ ) use ( $wpdb, $p ) { return $wpdb->get_row( "SELECT o.*,e.name AS event_name,e.status AS event_status FROM {$p}wpcap_occurrences o JOIN {$p}wpcap_events e ON e.event_id=o.event_id WHERE o.occurrence_id=" . (int) $occ ); };
$pd_extra = PassOffline::package_extra( array(), $pd_occ_row( $pd_f[2] ), array( array( 'hash' => hash( 'sha256', $pd_ocode ), 'ticket_id' => $pd_tid, 'ticket_type_id' => $pd_off ) ) );
check( 'package field pass_used lists the other date already used (hash prefix → dates)', array( substr( hash( 'sha256', $pd_ocode ), 0, 32 ) => array( $pd_f[0] ) ) === ( $pd_extra['pass_used'] ?? null ) );
Package::refresh( $pd_f[2], false, true );
$pd_v1 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT version FROM {$p}wpcap_offline_entries WHERE occurrence_id=%d AND token_hash=%s", $pd_f[2], hash( 'sha256', $pd_ocode ) ) );
$GLOBALS['wpcap_test_filters']['wpcap_checkin_now'] = strtotime( pd_utc( '2028-11-02 15:00' ) . ' UTC' );
Checkin::perform( $pd_ocode, array( 'occurrence_id' => $pd_f[1], 'idempotency_key' => 'pd-off-2' ) );
unset( $GLOBALS['wpcap_test_filters']['wpcap_checkin_now'] );
Package::refresh( $pd_f[2], false, true );
$pd_row = $wpdb->get_row( $wpdb->prepare( "SELECT version,status FROM {$p}wpcap_offline_entries WHERE occurrence_id=%d AND token_hash=%s", $pd_f[2], hash( 'sha256', $pd_ocode ) ) );
check( 'a new entry elsewhere changes the snapshot row (delta) – here it is used up and shipped as used', $pd_row && (int) $pd_row->version > $pd_v1 && 'checked_in' === $pd_row->status );
if ( function_exists( 'wp_salt' ) ) {
	$pd_pkg = Package::build( (object) array( 'device_id' => 0, 'public_id' => 'pd-device' ), $pd_occ_row( $pd_f[1] ) );
	$pd_payload = json_decode( $pd_pkg['payload'], true );
	$pd_desc = array_values( array_filter( $pd_payload['ticket_types'], static fn( $t ) => $t['id'] === $pd_off ) );
	check( 'signed package: the N-of-M descriptor carries N and the included dates, pass_used the other used date', 1 === count( $pd_desc ) && 2 === ( $pd_desc[0]['max_occurrences'] ?? 0 ) && $pd_f === ( $pd_desc[0]['occurrence_ids'] ?? array() ) && array( $pd_f[0] ) === ( $pd_payload['pass_used'][ substr( hash( 'sha256', $pd_ocode ), 0, 32 ) ] ?? null ) );
}
// Over-use across devices: a device admitted the pass offline at the third date; the server refuses at sync.
$GLOBALS['wpcap_test_filters']['wpcap_checkin_now'] = strtotime( pd_utc( '2028-11-03 15:00' ) . ' UTC' );
$pd_sync = Checkin::perform( $pd_ocode, array( 'occurrence_id' => $pd_f[2], 'source' => 'offline', 'idempotency_key' => 'pd-off-3', 'scanned_at' => pd_utc( '2028-11-03 15:00' ) ) );
unset( $GLOBALS['wpcap_test_filters']['wpcap_checkin_now'] );
$pd_data = is_wp_error( $pd_sync ) ? (array) $pd_sync->get_error_data() : array();
$pd_conflict = ! empty( $pd_data['conflict_id'] ) ? Conflicts::get( (int) $pd_data['conflict_id'] ) : null;
check( 'sync: the over-use is refused and recorded as open admission conflict "pass_limit_reached"', $pd_conflict && 'open' === $pd_conflict->status && 'pass_limit_reached' === $pd_conflict->result && 'entry_limit_reached' === ( $pd_data['result'] ?? '' ) );
check( 'the conflict list names the cause', 'Pass „N aus M“ überschritten (offline eingelassen)' === ConflictsPage::result_label( 'pass_limit_reached' ) );
PassCaptain\OfflineScanner\AdminPage::save_rules( array( 'event_id' => $pd_ev5, 'enabled' => '1', 'max_offline_hours' => '48', 'duplicate_policy' => 'first_sync_wins' ) );
$pd_applied = PassCaptain\OfflineScanner\Sync::apply( array( array( 'ok' => false, 'result' => 'entry_limit_reached', 'conflict' => true, 'conflict_id' => (int) ( $pd_conflict->conflict_id ?? 0 ), 'double_admission' => true ) ), array( array( 'scanned_at' => pd_utc( '2028-11-03 15:00' ) ) ), (object) array( 'device_id' => 0 ) );
check( 'sync rules: an over-use is no double scan (never auto-resolved by "first sync wins")', empty( $pd_applied[0]['double_admission'] ) && ! empty( $pd_applied[0]['pass_limit_reached'] ) && 'open' === Conflicts::get( (int) ( $pd_conflict->conflict_id ?? 0 ) )->status );
check( 'other refusals keep their result code', 'entry_limit_reached' === PassOffline::conflict_result( 'entry_limit_reached', $pd_tid, $pd_f[0] ) && 'already_checked_in' === PassOffline::conflict_result( 'already_checked_in', $pd_tid, $pd_f[2] ) );

unset( $GLOBALS['wpcap_test_filters']['wpcap_offline_refresh_interval'] );
pd_at( null );
Settings::update( array( 'auto_refund_cancelled' => $pd_auto_before ) );
$GLOBALS['wpcap_test_user_id'] = $pd_user_before;
unset( $GLOBALS['wpcap_test_filters']['wpcap_admission_day_cutoff_hour'] );
