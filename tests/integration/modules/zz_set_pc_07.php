<?php
/**
 * SET-PC-07 (core side): what an add-on needs on the core settings screen – the tab of an add-on section,
 * the action after saving (wp_pass_captain_settings_saved_v1), fields the add-on stores itself
 * ('storage' => 'external', also on reset) and defaults resolved after init (translated add-on defaults).
 */
use PassCaptain\Admin\SettingsPage;
use PassCaptain\Settings;
use PassCaptain\SettingsManager;

echo "SET-PC-07: add-on sections, save action, external fields, late defaults\n";
$sp07_saved_option = get_option( Settings::OPTION, array() );
$sp07_store = array( 'sp07_ext_limit' => 7 );
$sp07_defaults = static function ( $defaults ) { return $defaults + array( 'sp07_mode' => 'basic', 'sp07_note' => '', 'sp07_ext_limit' => 3, 'sp07_lost' => '', 'sp07_token' => '' ); };
$sp07_secrets = static function ( $keys ) { $keys[] = 'sp07_token'; return $keys; };
add_filter( 'wpcap_secret_settings', $sp07_secrets );
$sp07_sections = static function ( $sections ) use ( &$sp07_store ) {
	$sections['sp07_admission'] = array( 'title' => 'SP07 Einlass', 'tab' => 'admission', 'fields' => array( 'sp07_mode' => array( 'type' => 'choice', 'label' => 'Modus', 'options' => array( 'basic' => 'Basic', 'pro' => 'Pro' ) ) ) );
	$sections['sp07_advanced'] = array(
		'title' => 'SP07 Erweitert',
		'tab' => 'advanced',
		'fields' => array(
			'sp07_note' => array( 'type' => 'text', 'label' => 'Notiz' ),
			'sp07_ext_limit' => array( 'type' => 'int', 'label' => 'Grenze', 'min' => 1, 'max' => 30, 'storage' => 'external', 'value' => static function ( $key ) use ( &$sp07_store ) { return $sp07_store[ $key ] ?? 3; } ),
			'sp07_token' => array( 'type' => 'secret', 'label' => 'kein externes Geheimnis', 'storage' => 'external' ),
		),
	);
	$sections['sp07_lost'] = array( 'title' => 'SP07 ohne Reiter', 'tab' => 'no-such-tab', 'fields' => array( 'sp07_lost' => array( 'type' => 'text', 'label' => 'Verloren' ) ) );
	$sections['sp07_pay'] = array( 'title' => 'SP07 Zahlung', 'tab' => 'payments', 'fields' => array( 'sp07_lost' => array( 'type' => 'text', 'label' => 'Zahlung' ) ) );
	return $sections;
};
add_filter( 'wp_pass_captain_settings_defaults_v1', $sp07_defaults );
add_filter( 'wp_pass_captain_settings_sections_v1', $sp07_sections );
Settings::flush();

// 1. Tab of an add-on section.
$sp07_all = SettingsPage::all_sections();
check( 'SET-PC-07: an add-on section keeps its tab', 'admission' === ( $sp07_all['sp07_admission']['tab'] ?? '' ) && 'advanced' === ( $sp07_all['sp07_advanced']['tab'] ?? '' ) );
check( 'SET-PC-07: an unknown tab, the payments tab and the tools tab fall back to "general"', 'general' === ( $sp07_all['sp07_lost']['tab'] ?? '' ) && 'general' === ( $sp07_all['sp07_pay']['tab'] ?? '' ) && 'general' === SettingsPage::addon_section_tab( 'tools' ) && 'privacy' === SettingsPage::addon_section_tab( 'privacy' ) );
check( 'SET-PC-07: the section is shown and saved on its tab only', isset( SettingsPage::scoped_sections( 'admission' )['sp07_admission'] ) && ! isset( SettingsPage::scoped_sections( 'general' )['sp07_admission'] ) && isset( SettingsPage::scoped_sections( 'general' )['sp07_lost'] ) );
check( 'SET-PC-07: the register knows the tab of the add-on field', 'admission' === ( \PassCaptain\SettingsSchema::get( 'sp07_mode' )['tab'] ?? '' ) );

// 2. Save action and external fields.
$sp07_calls = array();
$sp07_hook = static function ( $tab, $values ) use ( &$sp07_calls, &$sp07_store ) {
	$sp07_calls[] = array( $tab, $values );
	if ( array_key_exists( 'sp07_ext_limit', $values ) ) { $sp07_store['sp07_ext_limit'] = $values['sp07_ext_limit']; }
};
add_action( 'wp_pass_captain_settings_saved_v1', $sp07_hook, 10, 2 );
check( 'SET-PC-07: a secret field cannot be external', ! isset( SettingsPage::external_fields()['sp07_token'] ) && isset( SettingsPage::external_fields()['sp07_ext_limit'] ) );
ob_start();
SettingsPage::render( 'advanced' );
$sp07_html = ob_get_clean();
check( 'SET-PC-07: the form shows the value of the external field from the add-on', (bool) preg_match( '/name="sp07_ext_limit"[^>]*value="7"|value="7"[^>]*name="sp07_ext_limit"/', $sp07_html ) );
$sp07_result = SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'sp07_note' => 'Hallo', 'sp07_ext_limit' => '12', 'sp07_token' => 'sk_test_sp07secret' ) );
$sp07_raw = get_option( Settings::OPTION, array() );
check( 'SET-PC-07: the save action fires once with the tab and the checked values', 1 === count( $sp07_calls ) && 'advanced' === $sp07_calls[0][0] && 'Hallo' === ( $sp07_calls[0][1]['sp07_note'] ?? null ) && 12 === ( $sp07_calls[0][1]['sp07_ext_limit'] ?? null ) );
check( 'SET-PC-07: the action never carries a secret', in_array( 'sp07_token', $sp07_result['saved']['secrets_updated'] ?? array(), true ) && ! array_key_exists( 'sp07_token', $sp07_calls[0][1] ?? array() ) && false === strpos( (string) wp_json_encode( $sp07_calls ), 'sk_test_sp07secret' ) );
check( 'SET-PC-07: an external field is not written to wpcap_settings, a normal add-on field is', ! array_key_exists( 'sp07_ext_limit', $sp07_raw ) && 'Hallo' === ( $sp07_raw['sp07_note'] ?? null ) && 12 === $sp07_store['sp07_ext_limit'] );
$sp07_calls = array();
$sp07_result = SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'sp07_note' => 'Hallo', 'sp07_ext_limit' => '99' ) );
check( 'SET-PC-07: the core checks an external field (limit) and leaves it out of the action when invalid', isset( $sp07_result['field_errors']['sp07_ext_limit'] ) && 1 === count( $sp07_calls ) && ! array_key_exists( 'sp07_ext_limit', $sp07_calls[0][1] ) && 12 === $sp07_store['sp07_ext_limit'] );
check( 'SET-PC-07: an external field is not exported', ! in_array( 'sp07_ext_limit', SettingsManager::exportable_keys(), true ) && in_array( 'sp07_note', SettingsManager::exportable_keys(), true ) );

// Reset to default: the add-on receives the default of its external field.
$sp07_calls = array();
$sp07_reset = SettingsManager::reset( array( 'sp07_ext_limit', 'sp07_note' ) );
check( 'SET-PC-07: reset fires the action with the default of the external field', is_array( $sp07_reset ) && in_array( 'sp07_ext_limit', $sp07_reset, true ) && 1 === count( $sp07_calls ) && 'advanced' === $sp07_calls[0][0] && array( 'sp07_ext_limit' => 3 ) === $sp07_calls[0][1] && 3 === $sp07_store['sp07_ext_limit'] );
check( 'SET-PC-07: reset removes the stored add-on value as before', ! array_key_exists( 'sp07_note', (array) get_option( Settings::OPTION, array() ) ) );
remove_action( 'wp_pass_captain_settings_saved_v1', $sp07_hook, 10 );
remove_filter( 'wp_pass_captain_settings_sections_v1', $sp07_sections );
remove_filter( 'wp_pass_captain_settings_defaults_v1', $sp07_defaults );
remove_filter( 'wpcap_secret_settings', $sp07_secrets );
update_option( Settings::OPTION, $sp07_saved_option );
Settings::flush();

// 3. Defaults resolved lazily: a default (translated label) registered after plugins_loaded is honoured once init ran.
$GLOBALS['wpcap_test_before_init'] = true; // did_action( 'init' ) is 0 until reset below.
Settings::flush();
check( 'SET-PC-07: Settings::get() works before init', 10 === Settings::defaults()['hold_minutes'] && null !== Settings::get( 'hold_minutes' ) && null === Settings::get( 'sp07_late' ) );
// The add-on registers its default after plugins_loaded; its translation only exists once it loaded its text
// domain on init (the stub __() does not translate, so a catalogue variable stands in for it).
$sp07_catalogue = array();
$sp07_late = static function ( $defaults ) use ( &$sp07_catalogue ) { return $defaults + array( 'sp07_late' => $sp07_catalogue['Late label'] ?? 'Late label' ); };
add_filter( 'wp_pass_captain_settings_defaults_v1', $sp07_late );
check( 'SET-PC-07: before init the provisional defaults are reused (no rebuild per call)', ! array_key_exists( 'sp07_late', Settings::defaults() ) );
$sp07_catalogue = array( 'Late label' => 'Später Text' ); // init: the add-on loads its text domain.
unset( $GLOBALS['wpcap_test_before_init'] );
check( 'SET-PC-07: after init the defaults are resolved again, with the translated add-on default', 'Später Text' === ( Settings::defaults()['sp07_late'] ?? null ) && 'Später Text' === Settings::get( 'sp07_late' ) );
check( 'SET-PC-07: the register follows the rebuilt defaults', null !== \PassCaptain\SettingsSchema::get( 'sp07_late' ) );
remove_filter( 'wp_pass_captain_settings_defaults_v1', $sp07_late );
Settings::flush();
