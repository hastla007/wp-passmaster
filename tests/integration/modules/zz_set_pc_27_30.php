<?php
// phpcs:ignoreFile
/**
 * SET-PC-27 (own capability wpcap_manage_settings, administrator-only values, role selections) and
 * SET-PC-30 (network defaults on multisite; the multisite part runs in a child process, see
 * zz_set_pc_27_30/child.php). Owner decisions E6/E7 of 30.11.2026.
 */

use PassCaptain\Admin\SettingsPage;
use PassCaptain\Admin\SettingsTools;
use PassCaptain\Capabilities;
use PassCaptain\Installer;
use PassCaptain\Settings;
use PassCaptain\SettingsAccess;
use PassCaptain\SettingsSchema;

echo "SET-PC-27: capability wpcap_manage_settings\n";
require_once dirname( __DIR__ ) . '/lib/menu_stubs.php';
PassCaptain\Security\Policy::register(); // Role fields checkout_roles/undo_roles (registered by the plugin bootstrap).

$sp27_option_before = get_option( Settings::OPTION );
$sp27_policy_before = get_option( Settings::UNINSTALL_POLICY );
$sp27_reset = static function () {
	$GLOBALS['wpcap_test_denied_caps'] = array();
	unset( $GLOBALS['wpcap_test_user_can'] );
	$GLOBALS['wpcap_test_user_id'] = 1;
};
// Event manager who was given wpcap_manage_settings: every capability except manage_options.
$sp27_manager = static function () { $GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' ); };
$sp27_nobody = static function () { $GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options', 'wpcap_manage_settings' ); };
$sp27_reset();

/* ------------------------------------------------------------------ Capability and roles */

check( 'SET-PC-27: wpcap_manage_settings is a core capability of the role packages and in the uninstall list', in_array( 'wpcap_manage_settings', Capabilities::CORE, true ) && Capabilities::MANAGE_SETTINGS === 'wpcap_manage_settings' && in_array( 'wpcap_manage_settings', Capabilities::all(), true ) && in_array( 'wpcap_manage_settings', Installer::CAPABILITIES, true ) );
$sp27_defs = Installer::role_definitions();
check( 'SET-PC-27: the ticket admin package holds it, event managers and door staff do not by default', in_array( 'wpcap_manage_settings', $sp27_defs['wpcap_ticket_admin'][1], true ) && ! in_array( 'wpcap_manage_settings', $sp27_defs['wpcap_event_manager'][1], true ) && ! in_array( 'wpcap_manage_settings', $sp27_defs['wpcap_checkin_staff'][1], true ) );

final class Sp27_Role {
	public $capabilities;
	public function __construct( array $caps ) { $this->capabilities = $caps; }
	public function add_cap( $cap, $grant = true ) { $this->capabilities[ $cap ] = $grant; }
	public function remove_cap( $cap ) { unset( $this->capabilities[ $cap ] ); }
}
final class Sp27_Roles {
	public $roles = array();
	public $objects = array();
	public function __construct( array $map ) { foreach ( $map as $slug => $caps ) { $this->roles[ $slug ] = array( 'capabilities' => $caps ); $this->objects[ $slug ] = new Sp27_Role( $caps ); } }
	public function get_role( $slug ) { return $this->objects[ $slug ] ?? null; }
}
delete_option( Installer::SETTINGS_CAP_OPTION );
$sp27_roles = new Sp27_Roles( array( 'administrator' => array( 'manage_options' => true ), 'shop_boss' => array( 'manage_options' => true ), 'editor' => array( 'edit_posts' => true ), 'wpcap_ticket_admin' => array( 'wpcap_manage_events' => true ), 'wpcap_event_manager' => array( 'wpcap_manage_events' => true ) ) );
Installer::grant_settings_capability( $sp27_roles );
$sp27_has = static fn( $slug ) => ! empty( $sp27_roles->objects[ $slug ]->capabilities['wpcap_manage_settings'] );
check( 'SET-PC-27: the upgrade grants it once to every role with manage_options and to the ticket admin package', $sp27_has( 'administrator' ) && $sp27_has( 'shop_boss' ) && $sp27_has( 'wpcap_ticket_admin' ) && ! $sp27_has( 'editor' ) && ! $sp27_has( 'wpcap_event_manager' ) && get_option( Installer::SETTINGS_CAP_OPTION ) );
$sp27_roles->objects['wpcap_ticket_admin']->remove_cap( 'wpcap_manage_settings' );
Installer::grant_settings_capability( $sp27_roles );
check( 'SET-PC-27: an operator who later takes it away is not overruled', ! $sp27_has( 'wpcap_ticket_admin' ) );
check( 'SET-PC-27: user_has_cap gives administrators wpcap_manage_settings even without the role grant', array( 'manage_options' => true, 'wpcap_manage_settings' => true ) === SettingsAccess::imply_for_administrators( array( 'manage_options' => true ) ) && array( 'edit_posts' => true ) === SettingsAccess::imply_for_administrators( array( 'edit_posts' => true ) ) );

/* ------------------------------------------------------------------ Register */

$sp27_cap = static fn( $key ) => (string) ( SettingsSchema::get( $key )['capability'] ?? '' );
check( 'SET-PC-27: normal values need wpcap_manage_settings', 'wpcap_manage_settings' === $sp27_cap( 'hold_minutes' ) && 'wpcap_manage_settings' === $sp27_cap( 'seller_name' ) && 'wpcap_manage_settings' === $sp27_cap( 'checkout_roles' ) && 'wpcap_manage_settings' === $sp27_cap( 'waitlist' ) );
$sp27_admin_only = array( 'delete_data_on_uninstall', 'retention_order_years', 'retention_financial_years', 'attendee_retention_days', 'log_retention_days', 'fiscal_allow_local_service', 'disabled_modules', 'hidden_modules', 'stripe_secret_key', 'paypal_client_secret', 'mollie_api_key', 'twilio_auth_token', 'trusted_proxies', 'mfa_settings', 'audit_read_access', 'support_access_max_hours', 'boxoffice_fiscal_required_countries', 'boxoffice_cash_confirmed' );
$sp27_wrong = array_values( array_filter( $sp27_admin_only, static fn( $key ) => null !== SettingsSchema::get( $key ) && 'manage_options' !== $sp27_cap( $key ) ) );
check( 'SET-PC-27: dangerous values stay manage_options in the register' . ( $sp27_wrong ? ' – ' . implode( ', ', $sp27_wrong ) : '' ), ! $sp27_wrong );
$sp27_secret_ok = true;
foreach ( SettingsSchema::all() as $sp27_key => $sp27_entry ) { if ( $sp27_entry['secret'] && 'manage_options' !== $sp27_entry['capability'] ) { $sp27_secret_ok = false; } }
check( 'SET-PC-27: every secret of the register is administrator-only', $sp27_secret_ok );
$sp27_addon = static function ( $sections ) {
	$sections['sp27_addon'] = array( 'title' => 'SP27', 'tab' => 'advanced', 'fields' => array( 'sp27_addon_flag' => array( 'type' => 'bool', 'label' => 'SP27 flag', 'capability' => 'manage_options' ), 'sp27_addon_text' => array( 'type' => 'text', 'label' => 'SP27 text', 'description' => 'x' ) ) );
	return $sections;
};
$sp27_addon_defaults = static fn( $d ) => (array) $d + array( 'sp27_addon_flag' => 0, 'sp27_addon_text' => '' );
add_filter( 'wp_pass_captain_settings_sections_v1', $sp27_addon );
add_filter( 'wp_pass_captain_settings_defaults_v1', $sp27_addon_defaults );
Settings::flush();
check( 'SET-PC-27: an add-on field can mark itself administrator-only with the field attribute capability', 'manage_options' === $sp27_cap( 'sp27_addon_flag' ) );
check( 'SET-PC-27 (owner decision 01.12.2026): add-on fields without an own capability are administrator-only (all Pass Captain Pro fields incl. waiting room)', 'manage_options' === $sp27_cap( 'sp27_addon_text' ) && 'addon' === (string) ( SettingsSchema::get( 'sp27_addon_text' )['source'] ?? '' ) );
remove_filter( 'wp_pass_captain_settings_sections_v1', $sp27_addon );
remove_filter( 'wp_pass_captain_settings_defaults_v1', $sp27_addon_defaults );
Settings::flush();

/* ------------------------------------------------------------------ Menu and access */

$sp27_settings_entry = array_values( array_filter( PassCaptain\Admin\Menu::entries(), static fn( $e ) => SettingsPage::SLUG === ( $e[0] ?? '' ) ) );
check( 'SET-PC-27: the settings menu entry needs wpcap_manage_settings', 1 === count( $sp27_settings_entry ) && 'wpcap_manage_settings' === $sp27_settings_entry[0][3] );
$sp27_module_caps = array();
foreach ( array( PassCaptain\Modules\Calendar::class, PassCaptain\Modules\Reminders::class, PassCaptain\Modules\Sms::class, PassCaptain\Modules\Mollie::class ) as $sp27_class ) {
	foreach ( $sp27_class::admin_pages() as $sp27_page ) { $sp27_module_caps[] = (string) $sp27_page[2]; }
}
check( 'SET-PC-27: the module settings pages (calendar, reminders, SMS, Mollie) need wpcap_manage_settings', array( 'wpcap_manage_settings' ) === array_values( array_unique( $sp27_module_caps ) ) && 'wpcap_manage_settings' === PassCaptain\Mail\Admin::CAP && 'wpcap_manage_settings' === PassCaptain\Waitlists\AdminPage::SETTINGS_CAP );
check( 'SET-PC-27: developer API, webhooks and Pro hint lines stay manage_options', 'manage_options' === PassCaptain\Admin\DeveloperKeysPage::CAP && 'manage_options' === PassCaptain\Modules\Webhooks::CAP && false !== strpos( (string) file_get_contents( WPCAP_PATH . 'src/Admin/ProHints.php' ), "current_user_can( 'manage_options' )" ) );

$sp27_manager();
check( 'SET-PC-27: an event manager with wpcap_manage_settings may open the settings', SettingsAccess::can_manage() && SettingsAccess::can_edit( 'hold_minutes' ) && ! SettingsAccess::can_edit( 'retention_order_years' ) && ! SettingsAccess::can_edit( 'stripe_secret_key' ) );
ob_start();
$sp27_died = false;
try { SettingsPage::render( 'general' ); } catch ( Wpcap_Test_Die $e ) { $sp27_died = true; }
$sp27_html = (string) ob_get_clean();
check( 'SET-PC-27: the general tab renders with editable fields for the event manager', ! $sp27_died && false !== strpos( $sp27_html, 'name="hold_minutes"' ) );
ob_start();
SettingsPage::render( 'privacy' );
$sp27_html = (string) ob_get_clean();
check( 'SET-PC-27: retention periods are shown read-only with a note, without a form field', false !== strpos( $sp27_html, 'id="wpcap-set-retention_order_years" data-locked="admin_only"' ) && false === strpos( $sp27_html, 'name="retention_order_years"' ) && false !== strpos( $sp27_html, 'Nur Administrator:innen können diesen Wert ändern.' ) );
ob_start();
SettingsPage::render( 'payments', 'stripe' );
$sp27_html = (string) ob_get_clean();
check( 'SET-PC-27: secrets show only their status for non-administrators', false === strpos( $sp27_html, 'name="stripe_secret_key"' ) && false === strpos( $sp27_html, 'name="stripe_secret_key__clear"' ) );

$sp27_nobody();
check( 'SET-PC-27: without the capability the settings are refused (page, save, tools, modules)', ! SettingsAccess::can_manage() && is_wp_error( SettingsPage::save( array( 'wpcap_tab' => 'general', 'hold_minutes' => '20' ) ) ) && is_wp_error( SettingsTools::reset_step( array( 'scope' => 'key:hold_minutes' ) ) ) && is_wp_error( SettingsTools::preset_step( array( 'preset' => 'DE', 'keys' => array( 'seller_country' ) ) ) ) && is_wp_error( PassCaptain\Modules\Calendar::save( array() ) ) && is_wp_error( PassCaptain\Waitlists\AdminPage::save_settings( array() ) ) );
$sp27_died = false;
ob_start();
try { SettingsPage::render( 'general' ); } catch ( Wpcap_Test_Die $e ) { $sp27_died = true; }
ob_end_clean();
check( 'SET-PC-27: the settings page dies without the capability', $sp27_died );
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_manage_settings' );
check( 'SET-PC-27: administrators always may, even without the new capability on their role', SettingsAccess::can_manage() && SettingsAccess::can_edit( 'retention_order_years' ) );

/* ------------------------------------------------------------------ Saving: normal values yes, admin-only no */

$sp27_reset();
Settings::update( array( 'hold_minutes' => 15, 'retention_order_years' => 10, 'fiscal_allow_local_service' => 0 ) );
update_option( Settings::UNINSTALL_POLICY, 'keep' );
$sp27_manager();
$sp27_r = SettingsPage::save( array( 'wpcap_tab' => 'general', 'hold_minutes' => '25' ) );
check( 'SET-PC-27: the event manager saves a normal field', is_array( $sp27_r ) && ! $sp27_r['errors'] && 25 === (int) Settings::get( 'hold_minutes' ) );
$sp27_r = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_order_years' => '3' ) );
check( 'SET-PC-27: a posted retention period is refused server-side and stays unchanged', is_array( $sp27_r ) && isset( $sp27_r['field_errors']['retention_order_years'] ) && 10 === (int) Settings::get( 'retention_order_years' ) );
$sp27_r = SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'delete_data_on_uninstall' => '1', 'delete_data_on_uninstall_confirm' => 'LÖSCHEN', 'fiscal_allow_local_service' => '1' ) );
check( 'SET-PC-27: the uninstall choice and the local fiscal service are refused even when posted', is_array( $sp27_r ) && isset( $sp27_r['field_errors']['delete_data_on_uninstall'], $sp27_r['field_errors']['fiscal_allow_local_service'] ) && ! Settings::deletes_data_on_uninstall() && 0 === (int) Settings::get( 'fiscal_allow_local_service' ) );
$sp27_secret_before = PassCaptain\Secrets::stored( 'stripe_secret_key' );
$sp27_r = SettingsPage::save( array( 'wpcap_tab' => 'payments', 'wpcap_section' => 'stripe', 'stripe_secret_key' => 'sk_test_sp27_not_allowed', 'stripe_mode' => 'test' ) );
check( 'SET-PC-27: a posted secret is refused and the stored one kept', is_array( $sp27_r ) && isset( $sp27_r['field_errors']['stripe_secret_key'] ) && $sp27_secret_before === PassCaptain\Secrets::stored( 'stripe_secret_key' ) );
$sp27_r = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_order_years' => '10' ) );
check( 'SET-PC-27: an unchanged administrator-only value in the request is no error', is_array( $sp27_r ) && ! isset( $sp27_r['field_errors']['retention_order_years'] ) );
check( 'SET-PC-27: modules refuse secrets from non-administrators (SMS, Mollie)', is_wp_error( PassCaptain\Modules\Sms::save( array( 'twilio_auth_token' => 'tok-sp27' ) ) ) && is_wp_error( PassCaptain\Modules\Mollie::save( array( 'mollie_api_key' => 'test_' . str_repeat( 'a', 30 ) ) ) ) );

// Import, reset and presets.
$sp27_export = PassCaptain\SettingsManager::export();
$sp27_export['settings'] = array_merge( $sp27_export['settings'], array( 'hold_minutes' => 33, 'retention_order_years' => 4 ) );
$sp27_doc = (string) wp_json_encode( $sp27_export );
$sp27_preview = SettingsTools::import_step( array( 'do' => 'preview' ), array( 'content' => $sp27_doc ) );
check( 'SET-PC-27: the import preview skips administrator-only values for the event manager', is_array( $sp27_preview ) && 'admin_only' === ( $sp27_preview['skipped']['retention_order_years'] ?? '' ) && in_array( 'hold_minutes', array_column( $sp27_preview['rows'], 'key' ), true ) );
$sp27_import = SettingsTools::import_step( array( 'do' => 'confirm' ) );
check( 'SET-PC-27: the import takes over the normal value only', is_array( $sp27_import ) && 33 === (int) Settings::get( 'hold_minutes' ) && 10 === (int) Settings::get( 'retention_order_years' ) );
check( 'SET-PC-27: resetting a single administrator-only value is refused', is_wp_error( SettingsTools::reset_step( array( 'scope' => 'key:retention_order_years' ) ) ) && 10 === (int) Settings::get( 'retention_order_years' ) );
$sp27_section = (string) SettingsSchema::get( 'retention_order_years' )['section'];
SettingsTools::reset_step( array( 'scope' => 'section:' . $sp27_section, 'confirm' => 1 ) );
check( 'SET-PC-27: a section reset leaves administrator-only values untouched', 10 === (int) Settings::get( 'retention_order_years' ) );
check( 'SET-PC-27: a country preset with an administrator-only value is refused', is_wp_error( SettingsTools::preset_step( array( 'preset' => 'AT', 'keys' => array( 'retention_financial_years' ) ) ) ) );
check( 'SET-PC-27: WP-CLI runs without the capability check', 7 === (int) PassCaptain\Ops\SettingsCli::set_value( 'retention_order_years', '7' ) );

/* ------------------------------------------------------------------ Role fields as selection */

$sp27_reset();
$sp27_manager();
ob_start();
SettingsPage::render( 'admission' );
$sp27_html = (string) ob_get_clean();
check( 'SET-PC-27: role fields are a selection of WordPress roles, not free text', false !== strpos( $sp27_html, 'name="checkout_roles[]" value="wpcap_event_manager"' ) && false !== strpos( $sp27_html, 'name="undo_roles[]" value="wpcap_box_office"' ) && false === strpos( $sp27_html, 'type="text" id="wpcap-set-checkout_roles"' ) );
$sp27_r = SettingsPage::save( array( 'wpcap_tab' => 'admission', 'checkout_roles' => array( 'wpcap_box_office', 'wpcap_event_manager' ), 'checkout_roles__present' => '1' ) );
check( 'SET-PC-27: chosen roles are stored comma-separated as before', is_array( $sp27_r ) && 'wpcap_box_office,wpcap_event_manager' === Settings::get( 'checkout_roles' ) );
$sp27_r = SettingsPage::save( array( 'wpcap_tab' => 'admission', 'checkout_roles' => array( 'no_such_role' ), 'checkout_roles__present' => '1' ) );
check( 'SET-PC-27: an unknown role is refused with a message', is_array( $sp27_r ) && isset( $sp27_r['field_errors']['checkout_roles'] ) && 'wpcap_box_office,wpcap_event_manager' === Settings::get( 'checkout_roles' ) );
$sp27_r = SettingsPage::save( array( 'wpcap_tab' => 'admission', 'checkout_roles__present' => '1' ) );
check( 'SET-PC-27: no role ticked clears the list', is_array( $sp27_r ) && '' === Settings::get( 'checkout_roles' ) );
check( 'SET-PC-27: the register validates role lists (CLI/import)', 'wpcap_finance' === SettingsSchema::validate( 'undo_roles', 'wpcap_finance' ) && is_wp_error( SettingsSchema::validate( 'undo_roles', 'wpcap_finance,ghost' ) ) );

/* ------------------------------------------------------------------ Translations: hint to Loco Translate / Poedit */

ob_start();
PassCaptain\Admin\TranslationStatus::render();
$sp27_html = (string) ob_get_clean();
check( 'Translations (decision 30.11.2026): the status screen points to Loco Translate/Poedit and the docs', false !== strpos( $sp27_html, 'Loco Translate' ) && false !== strpos( $sp27_html, 'Poedit' ) && false !== strpos( $sp27_html, 'TRANSLATIONS.md' ) );
check( 'Translations: docs/TRANSLATIONS.md explains how to override texts', false !== strpos( (string) file_get_contents( WPCAP_PATH . 'docs/TRANSLATIONS.md' ), '## Texte anpassen (Loco Translate, Poedit, Sprachdateien)' ) );

/* ------------------------------------------------------------------ SET-PC-30 in a child process */

echo "SET-PC-30: network defaults (multisite)\n";
$sp30_raw = (string) shell_exec( 'WPCAP_TEST_PREFIX=' . escapeshellarg( $GLOBALS['wpdb']->prefix ) . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/zz_set_pc_27_30/child.php' ) . ' 2>&1' );
$sp30 = json_decode( trim( (string) substr( $sp30_raw, (int) strrpos( $sp30_raw, "\n{" ) ) ), true );
check( 'SET-PC-30: network child process ran' . ( is_array( $sp30 ) ? '' : ' – ' . substr( $sp30_raw, -600 ) ), is_array( $sp30 ) );
foreach ( is_array( $sp30 ) ? $sp30 : array() as $sp30_label => $sp30_ok ) {
	check( 'SET-PC-30: ' . $sp30_label, true === $sp30_ok );
}

/* ------------------------------------------------------------------ Restore */

$sp27_reset();
update_option( Settings::OPTION, $sp27_option_before );
if ( false === $sp27_policy_before ) { delete_option( Settings::UNINSTALL_POLICY ); } else { update_option( Settings::UNINSTALL_POLICY, $sp27_policy_before ); }
delete_transient( SettingsTools::PREVIEW_KEY . get_current_user_id() );
Settings::flush();
