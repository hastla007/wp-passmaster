<?php
/**
 * Findings of the premium add-on team, round 4 (7.12.2026) against contract 1.12.0/1.13.0:
 * - settings of an add-on (or of unknown origin) without their own 'capability' are administrator-only, so a core
 *   update does not open add-on fields (possibly secrets of older add-on versions) to wpcap_manage_settings;
 * - wpcap_create_order() names a package conflict as its own reason package_component_conflict (actions 1.3.0;
 *   since packages follow-up 1 the order is accepted and the reason is no longer emitted);
 * - wpcap_get_event_catalog() lists the components of a package.
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\SettingsAccess;
use PassCaptain\Api\Actions;
use PassCaptain\Api\TicketDetails;
use PassCaptain\Sales\Packages;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

require_once WPCAP_PATH . 'src/functions.php';

global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
wpcap_test_reset_transients();

echo "Pro round 4 (7.12.2026): add-on settings administrator-only, package conflict reason, catalogue components\n";

// ---- 1. Add-on settings default to manage_options
$r4_def = static function ( $d ) { $d['r4_addon_plain'] = 'x'; $d['r4_addon_own'] = 'y'; $d['r4_addon_undescribed'] = 'z'; return $d; };
$r4_sch = static function ( $e ) {
	$e['r4_addon_plain'] = array( 'type' => 'text', 'label' => 'Add-on Text', 'help' => 'Hilfe' );
	$e['r4_addon_own'] = array( 'type' => 'text', 'label' => 'Add-on frei', 'help' => 'Hilfe', 'capability' => SettingsAccess::CAP );
	return $e;
};
add_filter( 'wp_pass_captain_settings_defaults_v1', $r4_def );
add_filter( 'wp_pass_captain_settings_schema_v1', $r4_sch );
Settings::flush();
$r4_plain = SettingsSchema::get( 'r4_addon_plain' );
$r4_own = SettingsSchema::get( 'r4_addon_own' );
$r4_unknown = SettingsSchema::get( 'r4_addon_undescribed' );
check( 'R4-1: an add-on setting without its own capability is administrator-only (manage_options)', is_array( $r4_plain ) && 'addon' === $r4_plain['source'] && SettingsAccess::ADMIN_CAP === $r4_plain['capability'] );
check( 'R4-1: a setting of unknown origin (defaults filter only) is administrator-only', is_array( $r4_unknown ) && 'unknown' === $r4_unknown['source'] && SettingsAccess::ADMIN_CAP === $r4_unknown['capability'] );
check( 'R4-1: an add-on can open its field to wpcap_manage_settings with its own capability', is_array( $r4_own ) && SettingsAccess::CAP === $r4_own['capability'] );
check( 'R4-1: core settings keep wpcap_manage_settings', SettingsAccess::CAP === SettingsSchema::get( 'hold_minutes' )['capability'] );
remove_filter( 'wp_pass_captain_settings_defaults_v1', $r4_def );
remove_filter( 'wp_pass_captain_settings_schema_v1', $r4_sch );
Settings::flush();

// ---- 2. Package conflict as its own reason
$r4_sat = make_type( 0, 10, 2500 );
$r4_occ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $r4_sat ) );
$r4_event = (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $r4_occ ) );
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $r4_occ, 'name' => 'R4 Paket', 'price_minor' => 2000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'status' => 'active', 'tax_rate_bp' => 0, 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $r4_sat => 1 ) ) ) );
$r4_pkg = (int) $wpdb->insert_id;
wpcap_test_reset_transients();
$r4_conflict = wpcap_create_order( array( 'email' => 'r4@example.com', 'items' => array( array( 'ticket_type_id' => $r4_sat, 'quantity' => 1 ), array( 'ticket_type_id' => $r4_pkg, 'quantity' => 1 ) ), 'payment_provider' => 'manual' ), array( 'idempotency_key' => 'r4-' . uniqid( '', true ) ) );
// Packages follow-up 1 (pk1, schema 3.18.7): the order is accepted (one line each); the reason stays in the closed list.
check( 'R4-2 (pk1): a component on its own and in a package is accepted; package_component_conflict stays a known reason (rejected)', is_array( $r4_conflict ) && 2 === (int) ( $r4_conflict['admission_ticket_count'] ?? 0 ) && 'rejected' === ( Actions::ORDER_REASONS['package_component_conflict'] ?? '' ) );
check( 'R4-2: actions 1.3.0 (constant, Contracts, fixture)', version_compare( Actions::VERSION, '1.3.0', '>=' ) && Actions::VERSION === PassCaptain\Contracts::version( 'actions' ) );

// ---- 3. Catalogue lists the components
$r4_cat = wpcap_get_event_catalog( array( 'after' => $r4_event - 1, 'limit' => 1 ) );
$r4_types = array();
foreach ( (array) ( $r4_cat['events'][0]['ticket_types'] ?? array() ) as $r4_t ) { $r4_types[ $r4_t['ticket_type_id'] ] = $r4_t; }
check( 'R4-3: the catalogue lists a package with kind package and its components', 'package' === ( $r4_types[ $r4_pkg ]['kind'] ?? '' ) && array( array( 'ticket_type_id' => $r4_sat, 'name' => (string) $wpdb->get_var( "SELECT name FROM {$p}wpcap_ticket_types WHERE ticket_type_id=$r4_sat" ), 'kind' => 'ticket', 'quantity' => 1 ) ) === ( $r4_types[ $r4_pkg ]['components'] ?? null ) );
check( 'R4-3: other ticket types have components []', array() === ( $r4_types[ $r4_sat ]['components'] ?? null ) && in_array( 'components', TicketDetails::CATALOG_TYPE_KEYS, true ) );
