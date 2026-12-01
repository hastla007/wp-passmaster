<?php
/**
 * Worker for tests/integration/modules/zz_set_pc_27_30.php (SET-PC-30), in its own process: multisite
 * functions, per-site options and network options are stubbed here. Prints one JSON object
 * label => bool on its last line.
 */
// phpcs:ignoreFile
require dirname( __DIR__, 2 ) . '/bootstrap.php';
require_once dirname( __DIR__, 2 ) . '/lib/fixtures_admin.php';
require_once dirname( __DIR__, 2 ) . '/lib/fixtures_wp.php';
require_once dirname( __DIR__, 2 ) . '/lib/fixtures_modules.php';
require_once dirname( __DIR__, 2 ) . '/lib/wp_stubs.php';
require_once dirname( __DIR__, 2 ) . '/lib/menu_stubs.php';

use PassCaptain\Admin\NetworkSettingsPage;
use PassCaptain\Admin\SettingsPage;
use PassCaptain\Admin\SettingsTools;
use PassCaptain\NetworkDefaults;
use PassCaptain\Settings;

$GLOBALS['sp30_blog'] = 1;
$GLOBALS['sp30_site_options'] = array( 'active_sitewide_plugins' => array( 'pass-captain/pass-captain.php' => time() ) );
$GLOBALS['sp30_options'] = array( 1 => $GLOBALS['wpcap_test_options'] ?? array() );
// Site 2 exists with own settings; site 3 is created later and gets Pass Captain for the first time.
$GLOBALS['sp30_options'][2] = array( 'wpcap_db_version' => PassCaptain\Installer::DB_VERSION, Settings::OPTION => array( 'hold_minutes' => 30, 'price_entry' => 'gross' ) );
function is_multisite() { return true; }
function get_current_blog_id() { return $GLOBALS['sp30_blog']; }
// Site 3 gets its own table prefix like a real network site, so its first installation never touches the shared test tables.
$GLOBALS['sp30_base_prefix'] = $GLOBALS['wpdb']->prefix;
function sp30_swap( $id ) {
	$GLOBALS['sp30_options'][ $GLOBALS['sp30_blog'] ] = $GLOBALS['wpcap_test_options'];
	$GLOBALS['sp30_blog'] = (int) $id;
	$GLOBALS['wpdb']->prefix = 3 === (int) $id ? $GLOBALS['sp30_base_prefix'] . 's3_' : $GLOBALS['sp30_base_prefix'];
	$GLOBALS['wpcap_test_options'] = $GLOBALS['sp30_options'][ (int) $id ] ?? array();
	Settings::flush();
	PassCaptain\SettingsSchema::flush();
}
function switch_to_blog( $id ) { $GLOBALS['sp30_stack'][] = $GLOBALS['sp30_blog']; sp30_swap( $id ); return true; }
function restore_current_blog() { sp30_swap( array_pop( $GLOBALS['sp30_stack'] ) ); return true; }
function get_site_option( $k, $d = false ) { return $GLOBALS['sp30_site_options'][ $k ] ?? $d; }
function update_site_option( $k, $v ) { $GLOBALS['sp30_site_options'][ $k ] = $v; return true; }
function delete_site_option( $k ) { unset( $GLOBALS['sp30_site_options'][ $k ] ); return true; }
function plugin_basename( $f ) { return 'pass-captain/' . basename( $f ); }
function network_admin_url( $path = '' ) { return 'https://example.test/wp-admin/network/' . ltrim( (string) $path, '/' ); }

PassCaptain\Security\Policy::register();
$out = array();
$saved_events = array();
$applied_events = array();
add_action( 'wp_pass_captain_network_settings_saved_v1', static function ( $data, $previous ) use ( &$saved_events ) { $saved_events[] = array( $data, $previous ); }, 10, 2 );
add_action( 'wp_pass_captain_network_defaults_applied_v1', static function ( $site_id, $values ) use ( &$applied_events ) { $applied_events[] = array( $site_id, $values ); }, 10, 2 );
add_action( 'wp_pass_captain_network_settings_form_v1', static function () { echo '<p id="sp30-addon">Verteilen (Add-on)</p>'; } );

// Menu: below the network menu of Pass Captain (network activated).
NetworkSettingsPage::add_menu();
$entry = array_values( array_filter( (array) ( $GLOBALS['submenu']['wpcap-network'] ?? array() ), static fn( $e ) => NetworkSettingsPage::SLUG === $e[2] ) );
$out['the network page sits in the Pass Captain network menu and needs manage_network_options'] = 1 === count( $entry ) && 'manage_network_options' === $entry[0][1];

// Not a network administrator: refused.
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_network_options' );
$out['saving needs manage_network_options'] = is_wp_error( NetworkSettingsPage::save_request( array( 'set' => array( 'hold_minutes' => 1 ), 'values' => array( 'hold_minutes' => 45 ) ) ) ) && array() === NetworkDefaults::get()['values'];
$GLOBALS['wpcap_test_denied_caps'] = array();

// Invalid value: nothing stored.
$bad = NetworkSettingsPage::save_request( array( 'set' => array( 'hold_minutes' => 1, 'price_entry' => 1 ), 'values' => array( 'hold_minutes' => 999, 'price_entry' => 'net' ) ) );
$out['an invalid value is reported and nothing is stored'] = is_wp_error( $bad ) && false !== strpos( $bad->get_error_message(), '120' ) && array() === NetworkDefaults::get()['values'];

$eligible = NetworkDefaults::eligible();
$out['secrets, lists, the uninstall choice and number starts are neither presettable nor lockable'] = ! isset( $eligible['stripe_secret_key'] ) && ! isset( $eligible['delete_data_on_uninstall'] ) && ! isset( $eligible['enabled_providers'] ) && ! isset( $eligible['invoice_number_start'] ) && ! isset( $eligible['waitlist'] ) && isset( $eligible['hold_minutes'], $eligible['retention_order_years'], $eligible['checkout_roles'] );

$data = NetworkSettingsPage::save_request( array(
	'set' => array( 'hold_minutes' => 1, 'price_entry' => 1, 'retention_order_years' => 1, 'checkout_roles' => 1, 'stripe_secret_key' => 1, 'delete_data_on_uninstall' => 1 ),
	'values' => array( 'hold_minutes' => '45', 'price_entry' => 'net', 'retention_order_years' => '8', 'checkout_roles' => array( 'wpcap_box_office' ), 'stripe_secret_key' => 'sk_live_x', 'delete_data_on_uninstall' => 1 ),
	'locked' => array( 'hold_minutes' => 1, 'checkout_roles' => 1, 'seller_name' => 1 ),
) );
$out['network defaults are stored in a network option, checked through the register'] = is_array( $data ) && array( 'checkout_roles' => 'wpcap_box_office', 'hold_minutes' => 45, 'price_entry' => 'net', 'retention_order_years' => 8 ) === $data['values'] && array( 'checkout_roles', 'hold_minutes' ) === $data['locked'] && isset( $GLOBALS['sp30_site_options'][ NetworkDefaults::OPTION ] );
$out['the saved action carries the new and the previous data (hook for distribution by an add-on)'] = 1 === count( $saved_events ) && $saved_events[0][0]['values'] === $data['values'] && array() === $saved_events[0][1]['values'];

// Existing site 2: locked values apply at once, unlocked presets do not change the site.
switch_to_blog( 2 );
$out['on an existing site a locked value is the effective value'] = 45 === (int) Settings::get( 'hold_minutes' ) && 'wpcap_box_office' === Settings::get( 'checkout_roles' );
$out['on an existing site unlocked presets do not change anything'] = 'gross' === Settings::get( 'price_entry' ) && 8 !== (int) Settings::get( 'retention_order_years' );
$r = SettingsPage::save( array( 'wpcap_tab' => 'general', 'hold_minutes' => '50' ) );
$out['the site settings page refuses a locked value (also for site administrators)'] = is_array( $r ) && isset( $r['field_errors']['hold_minutes'] ) && false !== strpos( $r['field_errors']['hold_minutes'], 'Netzwerk-Vorgaben' ) && 45 === (int) Settings::get( 'hold_minutes' );
ob_start();
SettingsPage::render( 'general' );
$html = (string) ob_get_clean();
$out['site administrators see a locked value read-only with a note'] = false !== strpos( $html, 'id="wpcap-set-hold_minutes" data-locked="network_locked"' ) && false === strpos( $html, 'name="hold_minutes"' ) && false !== strpos( $html, 'Netzwerkweit festgelegt' );
$export = PassCaptain\SettingsManager::export();
$export['settings']['hold_minutes'] = 20;
$export['settings']['price_entry'] = 'net';
$preview = SettingsTools::import_step( array( 'do' => 'preview' ), array( 'content' => wp_json_encode( $export ) ) );
$import = SettingsTools::import_step( array( 'do' => 'confirm' ) );
$out['an import skips locked values and takes the others'] = is_array( $preview ) && 'network_locked' === ( $preview['skipped']['hold_minutes'] ?? '' ) && is_array( $import ) && 45 === (int) Settings::get( 'hold_minutes' ) && 'net' === Settings::get( 'price_entry' );
$out['reset leaves locked values alone (tools and WP-CLI scopes)'] = ! in_array( 'hold_minutes', PassCaptain\SettingsManager::scope_keys( 'all' ), true ) && is_wp_error( SettingsTools::reset_step( array( 'scope' => 'key:hold_minutes' ) ) );
$cli = PassCaptain\Ops\SettingsCli::set_value( 'hold_minutes', '12' );
$out['WP-CLI refuses a locked value'] = is_wp_error( $cli ) && 45 === (int) Settings::get( 'hold_minutes' ) && 12 === (int) PassCaptain\Ops\SettingsCli::set_value( 'occurrence_default_duration_hours', '12' );
$lock_row = array_values( array_filter( (array) PassCaptain\CountryPresets::diff( 'CH' ), static fn( $row ) => 'checkout_roles' === $row['key'] ) );
$out['country presets never apply a locked value'] = ! is_wp_error( PassCaptain\CountryPresets::diff( 'CH' ) ) && ( ! $lock_row || '' !== $lock_row[0]['error'] );
restore_current_blog();

// New site 3: Pass Captain is installed there for the first time.
$GLOBALS['sp30_options'][3] = array();
switch_to_blog( 3 );
$installed = PassCaptain\Installer::install();
$out['a new site starts with the network defaults when Pass Captain is installed there'] = false !== $installed && 45 === (int) Settings::get( 'hold_minutes' ) && 'net' === Settings::get( 'price_entry' ) && 8 === (int) Settings::get( 'retention_order_years' ) && 8 === (int) ( get_option( Settings::OPTION )['retention_order_years'] ?? 0 );
$out['the applied action names the new site'] = 1 === count( $applied_events ) && 3 === $applied_events[0][0] && 45 === (int) $applied_events[0][1]['hold_minutes'];
$history = PassCaptain\SettingsManager::history( array( 'key' => 'price_entry', 'limit' => 1 ) );
$out['the site history shows the source "network"'] = 'network' === ( $history[0]['source'] ?? '' );
PassCaptain\Installer::install();
$out['a later upgrade of the site does not apply the defaults again'] = 1 === count( $applied_events );
restore_current_blog();

// Unlock: site 2 follows its own value again.
NetworkSettingsPage::save_request( array( 'set' => array( 'hold_minutes' => 1 ), 'values' => array( 'hold_minutes' => '45' ) ) );
switch_to_blog( 2 );
$out['after unlocking, an existing site uses its own value again'] = 30 === (int) Settings::get( 'hold_minutes' ) && in_array( 'hold_minutes', PassCaptain\SettingsManager::scope_keys( 'all' ), true );
restore_current_blog();

$page = NetworkSettingsPage::render_html( array( 'updated' => 1 ) );
$out['the network page lists presets and locks and leaves room for an add-on'] = false !== strpos( $page, 'name="set[hold_minutes]" value="1" checked' ) && false !== strpos( $page, 'name="locked[hold_minutes]"' ) && false === strpos( $page, 'name="set[stripe_secret_key]"' ) && false !== strpos( $page, 'id="sp30-addon"' ) && false !== strpos( $page, 'Netzwerk-Vorgaben gespeichert.' );

// Remove the tables of site 3.
foreach ( (array) $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', str_replace( '_', '\\_', $GLOBALS['sp30_base_prefix'] . 's3_' ) . '%' ) ) as $sp30_table ) {
	$GLOBALS['wpdb']->query( 'DROP TABLE IF EXISTS `' . $sp30_table . '`' );
}

echo "\n" . json_encode( $out );
