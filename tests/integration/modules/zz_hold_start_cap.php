<?php
// phpcs:ignoreFile
/**
 * Bank transfer holds end at the start of the date at the latest, also when seconds pass between computing the
 * hold minutes (Orders\Holds::minutes()) and writing the hold (finding of the Pass Captain Pro E2E, 07.12.2026:
 * hold end one second after the start). Included from run.php.
 */

use PassCaptain\Clock;
use PassCaptain\Orders;
use PassCaptain\Settings;

echo "Bank transfer hold never ends after the start (clock moves during the order)\n";
global $wpdb;
$p = $wpdb->prefix;
$hs_saved = array();
foreach ( array( 'manual_hold_hours', 'manual_cutoff_hours', 'manual_hold_max_percent', 'manual_hold_max_event_tickets' ) as $hs_key ) { $hs_saved[ $hs_key ] = Settings::get( $hs_key ); }
Settings::update( array( 'manual_hold_hours' => 72, 'manual_cutoff_hours' => 0, 'manual_hold_max_percent' => 0, 'manual_hold_max_event_tickets' => 0 ) );

$hs_base = Clock::now();
$hs_type = make_type( 0, 10, 1000 );
$hs_occ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $hs_type ) );
$hs_start = $hs_base + 2 * HOUR_IN_SECONDS; // exact multiple of 60 seconds from "now"
$wpdb->update( "{$p}wpcap_occurrences", array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $hs_start ) ), array( 'occurrence_id' => $hs_occ ) );

$hs_now = $hs_base;
$hs_clock = static function () use ( &$hs_now ) { return $hs_now; };
add_filter( 'wpcap_now', $hs_clock );
$hs_minutes = Orders::manual_hold_minutes( array( $hs_type ) );
check( 'HS: the hold minutes reach exactly the start (120)', 120 === $hs_minutes );
$hs_now = $hs_base + 7; // seconds pass before the order is written
wpcap_test_reset_transients();
$hs_order = Orders::create( array( 'email' => 'hs-' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $hs_type, 'quantity' => 1 ) ), 'idempotency_key' => 'hs-' . uniqid() ), array( 'payment_provider' => 'manual', 'hold_minutes' => $hs_minutes ) );
$hs_id = is_array( $hs_order ) ? (int) $hs_order['order_id'] : 0;
$hs_end = $hs_id ? (int) strtotime( (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(expires_at) FROM {$p}wpcap_reservations WHERE order_id=%d", $hs_id ) ) . ' UTC' ) : 0;
check( 'HS: the hold ends at the start, not 7 seconds after it', $hs_id > 0 && $hs_end === $hs_start );
check( 'HS: capped_end() caps now + minutes at the earliest start', $hs_start === Orders\Holds::capped_end( array( $hs_type ), $hs_minutes ) && $hs_now + 60 === Orders\Holds::capped_end( array( $hs_type ), 1 ) && $hs_now + 600 === Orders\Holds::capped_end( array(), 10 ) );
// Delayed payment extension (A577) uses the same cap.
$hs_until = $hs_id ? Orders\Holds::extend_for_delayed_payment( $hs_id ) : 0;
check( 'HS: the delayed payment extension also ends at the start at the latest', $hs_id > 0 && $hs_until <= $hs_start && Orders::hold_end( $hs_id ) <= $hs_start );
remove_filter( 'wpcap_now', $hs_clock );
Settings::update( $hs_saved );
