<?php
/**
 * A299 (decision 30.11.2026, "Serien-Modul ist der Weg"): the weekly repetition of the event form
 * creates a series of the module "Serientermine" (first date = template and member, the module creates
 * and manages the other dates); without the module it falls back to plain weekly occurrences. The
 * series page has no own menu entry any more (reached from the event screen). Existing occurrences
 * are not migrated.
 * Included from run.php (uses check()).
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Admin\EventsPage;
use PassCaptain\Admin\Menu;
use PassCaptain\Modules;
use PassCaptain\Settings;

require_once __DIR__ . '/zz_r6_stubs.inc';

global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
$a299s_disabled_before = Settings::get( 'disabled_modules' );

echo "A299: weekly repetition creates a series\n";
$a299s_day = gmdate( 'Y-m-d', time() + 20 * 86400 );
$a299s_base = array( 'name' => 'A299 Wochenkurs', 'timezone' => 'Europe/Vienna', 'starts_at' => $a299s_day . 'T18:30', 'ends_at' => $a299s_day . 'T20:00', 'location' => 'Studio', 'event_capacity' => '20', 'ticket_name' => 'Kursplatz', 'price' => '15', 'currency' => 'EUR', 'tax_rate' => '10', 'ticket_capacity' => '0', 'status' => 'draft', 'repeat_frequency' => 'weekly', 'repeat_count' => '4' );
check( 'A299: the series module is on by default', EventsPage::series_available() );
$a299s_series_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_series" );
$a299s = EventsPage::create_event( $a299s_base );
$a299s_event = is_wp_error( $a299s ) ? 0 : (int) $a299s['event_id'];
$a299s_occ = $wpdb->get_results( $wpdb->prepare( "SELECT occurrence_id,starts_at,ends_at,location,capacity FROM {$p}wpcap_occurrences WHERE event_id=%d ORDER BY starts_at", $a299s_event ) );
$a299s_local = array_map( static fn( $o ) => ( new DateTimeImmutable( $o->starts_at, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'Europe/Vienna' ) )->format( 'Y-m-d H:i' ), $a299s_occ );
$a299s_expect = array_map( static fn( $i ) => gmdate( 'Y-m-d', strtotime( $a299s_day . ' 12:00 UTC' ) + $i * 7 * 86400 ) . ' 18:30', range( 0, 3 ) );
check( 'A299: four weekly dates exist, one week apart, at the same local time', $a299s_expect === $a299s_local );
$a299s_series = ! is_wp_error( $a299s ) ? (int) ( $a299s['series_id'] ?? 0 ) : 0;
check( 'A299: the result names the series; one series record was stored', $a299s_series > 0 && $a299s_series_before + 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_series" ) && $a299s_event === (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_series WHERE series_id=%d", $a299s_series ) ) );
$a299s_members = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_series_occurrences WHERE series_id=%d ORDER BY starts_at", $a299s_series ) ) );
check( 'A299: all four dates (incl. the first date) are members of the series', array_map( static fn( $o ) => (int) $o->occurrence_id, $a299s_occ ) === $a299s_members );
$a299s_def = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT definition FROM {$p}wpcap_series WHERE series_id=%d", $a299s_series ) ), true );
check( 'A299: the series rule is weekly on the weekday of the first date, 4 dates, 90 minutes, first date as template', 'weekly' === ( $a299s_def['rule']['freq'] ?? '' ) && 4 === ( $a299s_def['rule']['count'] ?? 0 ) && 90 === ( $a299s_def['rule']['duration_minutes'] ?? 0 ) && '18:30' === ( $a299s_def['rule']['time'] ?? '' ) && (int) $a299s_occ[0]->occurrence_id === (int) ( $a299s_def['template_occurrence_id'] ?? 0 ) && array( (int) gmdate( 'N', strtotime( $a299s_day ) ) ) === ( $a299s_def['rule']['weekdays'] ?? array() ) );
$a299s_types = $wpdb->get_results( $wpdb->prepare( "SELECT tt.occurrence_id,tt.name,tt.price_minor,tt.tax_rate_bp FROM {$p}wpcap_ticket_types tt INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE o.event_id=%d ORDER BY o.starts_at", $a299s_event ) );
check( 'A299: every date has the ticket type of the first date (copied by the series)', 4 === count( $a299s_types ) && 1 === count( array_unique( array_map( static fn( $t ) => $t->name . '|' . $t->price_minor . '|' . $t->tax_rate_bp, $a299s_types ) ) ) && 'Kursplatz' === $a299s_types[0]->name );
check( 'A299: location, capacity and end come from the first date', 'Studio' === $a299s_occ[3]->location && 20 === (int) $a299s_occ[3]->capacity && 90 * 60 === strtotime( $a299s_occ[3]->ends_at . ' UTC' ) - strtotime( $a299s_occ[3]->starts_at . ' UTC' ) );
$a299s_audit = $wpdb->get_var( $wpdb->prepare( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='event_created' AND object_id=%d ORDER BY audit_id DESC LIMIT 1", $a299s_event ) );
check( 'A299: the audit entry counts all dates and names the series', $a299s_audit && false !== strpos( $a299s_audit, '"occurrences":4' ) && false !== strpos( $a299s_audit, '"series_id":' . $a299s_series ) );

$a299s_single = EventsPage::create_event( array( 'repeat_count' => '1', 'name' => 'A299 Einzeltermin' ) + $a299s_base );
check( 'A299: weekly with one date creates no series', ! is_wp_error( $a299s_single ) && ! isset( $a299s_single['series_id'] ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_occurrences WHERE event_id=%d", $a299s_single['event_id'] ) ) );
$a299s_events = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_events" );
$a299s_long = EventsPage::create_event( array( 'name' => 'A299 Zu lang', 'ends_at' => gmdate( 'Y-m-d', strtotime( $a299s_day ) + 20 * 86400 ) . 'T20:00' ) + $a299s_base );
check( 'A299: a repetition the series cannot represent (over 14 days long) is refused before anything is saved', is_wp_error( $a299s_long ) && 'wpcap_series_duration' === $a299s_long->get_error_code() && $a299s_events === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_events" ) );

echo "A299: without the series module\n";
Settings::update( array( 'disabled_modules' => array( 'Series' ) ) );
check( 'A299: module switched off', ! Modules::enabled( 'PassCaptain\\Modules\\Series' ) && ! EventsPage::series_available() );
$a299s_series_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_series" );
$a299s_plain = EventsPage::create_event( array( 'name' => 'A299 Ohne Modul' ) + $a299s_base );
$a299s_plain_occ = is_wp_error( $a299s_plain ) ? array() : $wpdb->get_col( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_occurrences WHERE event_id=%d", $a299s_plain['event_id'] ) );
check( 'A299: fallback creates four plain weekly dates with their own ticket types, no series', 4 === count( $a299s_plain_occ ) && ! isset( $a299s_plain['series_id'] ) && $a299s_series_count === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_series" ) && 4 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_ticket_types WHERE occurrence_id IN (" . implode( ',', array_map( 'intval', $a299s_plain_occ ?: array( 0 ) ) ) . ')' ) );
$_GET = array( "page" => "pass-captain" ); ob_start(); try { EventsPage::render(); } catch ( Throwable $e ) { echo "EXCEPTION " . $e->getMessage(); } $a299s_html = (string) ob_get_clean(); $_GET = array();
check( 'A299: the form explains the fallback', false !== strpos( $a299s_html, 'Modul „Serientermine“ ist abgeschaltet' ) );
Settings::update( array( 'disabled_modules' => (array) $a299s_disabled_before ) );
check( 'A299: existing plain dates are not migrated into a series when the module is on again', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_series_occurrences WHERE occurrence_id IN (" . implode( ',', array_map( 'intval', $a299s_plain_occ ?: array( 0 ) ) ) . ')' ) );
$_GET = array( "page" => "pass-captain" ); ob_start(); try { EventsPage::render(); } catch ( Throwable $e ) { echo "EXCEPTION " . $e->getMessage(); } $a299s_html = (string) ob_get_clean(); $_GET = array();
check( 'A299: with the module the form explains that a series is created', false !== strpos( $a299s_html, 'Wöchentlich legt eine Terminserie an' ) );

echo "A299: one way into series\n";
require_once dirname( __DIR__ ) . '/lib/menu_stubs.php';
check( 'A299: the series page is a linked page of the events entry', EventsPage::SLUG === ( Menu::linked_pages()['wpcap-series'] ?? '' ) );
check( 'A299: the series page has no own menu entry', ! in_array( 'wpcap-series', array_column( Menu::entries(), 0 ), true ) );
$GLOBALS['submenu'] = array();
Menu::add_menus();
check( 'A299: the series page stays registered without menu entry (links and bookmarks keep working)', in_array( 'wpcap-series', array_column( (array) ( $GLOBALS['submenu'][''] ?? array() ), 2 ), true ) );
