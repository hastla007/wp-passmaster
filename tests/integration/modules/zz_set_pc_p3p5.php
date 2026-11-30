<?php
/**
 * SET-PC-P3 / SET-PC-P5: regression tests for the review findings (countries/tax/law, operation/language/accessibility).
 */
use PassCaptain\Admin\SettingsTools;
use PassCaptain\CountryPresets;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

echo "SET-PC-P3/P5: review findings\n";
$p35_saved = get_option( Settings::OPTION, array() );
$p35_render_preset = static function ( $code ) {
	$_GET['view'] = 'preset';
	$_GET['preset'] = strtolower( $code );
	ob_start();
	SettingsTools::render();
	$html = (string) ob_get_clean();
	unset( $_GET['view'], $_GET['preset'] );
	return $html;
};

// P3-01: the deletion period for attendee data is a legal-review value, never pre-selected.
Settings::update( array( 'attendee_retention_days' => 0 ) );
$p35_rows = array_column( CountryPresets::diff( 'OTHER' ), null, 'key' );
check( 'P3-01: attendee_retention_days is flagged for legal review (the proposed 365 days stay)', true === SettingsSchema::get( 'attendee_retention_days' )['legal'] && true === ( $p35_rows['attendee_retention_days']['legal'] ?? null ) && 365 === (int) ( $p35_rows['attendee_retention_days']['new'] ?? 0 ) );
check( 'P3-01: the preset form does not pre-select it and shows "Rechtsprüfung"', 1 === preg_match( '/<tr><td><input type="checkbox" id="wpcap-preset-attendee_retention_days"[^>]*value="attendee_retention_days">.*?Rechtsprüfung/u', $p35_render_preset( 'OTHER' ) ) );

// P3-09: the "country" flag follows the built-in presets (no separate, drifting list).
$p35_preset_keys = array();
foreach ( CountryPresets::builtin() as $p35_p ) { $p35_preset_keys = array_merge( $p35_preset_keys, array_keys( $p35_p['values'] ) ); }
$p35_flagged = array_keys( array_filter( SettingsSchema::all(), static fn( $e ) => $e['country'] ) );
check( 'P3-09: exactly the keys of the built-in presets carry the flag "country"', array() === array_diff( array_unique( $p35_preset_keys ), $p35_flagged ) && array() === array_diff( $p35_flagged, $p35_preset_keys ) && ! SettingsSchema::get( 'invoice_prefix' )['country'] && SettingsSchema::get( 'calendar' )['country'] );
check( 'P3-09: the unused list SettingsSchema::COUNTRY is gone', ! defined( SettingsSchema::class . '::COUNTRY' ) );

update_option( Settings::OPTION, $p35_saved );
Settings::flush();
