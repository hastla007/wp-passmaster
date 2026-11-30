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

// P3-06: money settings use the decimals of the default currency (JPY 0, KWD 3) for input and display.
$p35_general = static function () {
	ob_start();
	PassCaptain\Admin\SettingsPage::render( 'general' );
	return (string) ob_get_clean();
};
Settings::update( array( 'currencies' => 'JPY,EUR,KWD', 'default_currency' => 'JPY' ) );
$p35_jpy = SettingsSchema::validate( 'service_fee_ticket_minor', '200' );
Settings::update( array( 'service_fee_ticket_minor' => $p35_jpy ) );
$p35_html = $p35_general();
check( 'P3-06: JPY service fee "200" is stored as 200 (not 20000) and shown as "200 JPY"', 200 === $p35_jpy && 1 === preg_match( '/id="wpcap-set-service_fee_ticket_minor"[^>]*value="200"> <span class="wpcap-money-currency">JPY</', $p35_html ) );
check( 'P3-06: JPY round trip of the form value', 200 === SettingsSchema::validate( 'service_fee_ticket_minor', PassCaptain\Admin\Forms::money_input( 200, SettingsSchema::money_decimals() ) ) && 0 === SettingsSchema::money_decimals() );
Settings::update( array( 'default_currency' => 'KWD' ) );
$p35_kwd = SettingsSchema::validate( 'service_fee_order_minor', '1,250' );
Settings::update( array( 'service_fee_order_minor' => $p35_kwd ) );
check( 'P3-06: KWD amounts have three decimals (1,250 = 1250 fils) and survive the round trip', 1250 === $p35_kwd && 3 === SettingsSchema::money_decimals() && 1 === preg_match( '/id="wpcap-set-service_fee_order_minor"[^>]*value="1,250">/', $p35_general() ) && 1250 === SettingsSchema::validate( 'service_fee_order_minor', PassCaptain\Admin\Forms::money_input( 1250, 3 ) ) );
check( 'P3-06: values in minor units (import, CLI) stay unchanged', 40000 === SettingsSchema::validate( 'billing_required_threshold_minor', 40000 ) );
Settings::update( array( 'default_currency' => 'EUR', 'currencies' => '' ) );
check( 'P3-06: EUR keeps two decimals', 1250 === SettingsSchema::validate( 'refund_approval_threshold', '12,50' ) );

// P5-09: decimal separator of the admin language; the error list does not repeat the label.
Settings::update( array( 'service_fee_ticket_minor' => 123450 ) );
$p35_locale_was = $GLOBALS['wp_locale'] ?? null;
$GLOBALS['wp_locale'] = (object) array( 'number_format' => array( 'decimal_point' => '.', 'thousands_sep' => ',' ) );
$p35_html_en = $p35_general();
$GLOBALS['wp_locale'] = $p35_locale_was;
check( 'P5-09: English admin language shows "1234.50", German "1234,50"; both are read back', 1 === preg_match( '/id="wpcap-set-service_fee_ticket_minor"[^>]*value="1234\.50"/', $p35_html_en ) && 1 === preg_match( '/id="wpcap-set-service_fee_ticket_minor"[^>]*value="1234,50"/', $p35_general() ) && 123450 === SettingsSchema::validate( 'service_fee_ticket_minor', '1234.50' ) && 123450 === SettingsSchema::validate( 'service_fee_ticket_minor', '1234,50' ) );
$p35_save = PassCaptain\Admin\SettingsPage::save( array( 'wpcap_tab' => 'general', 'service_fee_ticket_minor' => 'abc' ) );
set_transient( PassCaptain\Admin\SettingsPage::FIELD_ERRORS . get_current_user_id(), $p35_save['field_errors'], 300 );
$p35_html = $p35_general();
preg_match( '#<div class="notice notice-error inline wpcap-error-summary".*?</div>#s', $p35_html, $p35_m );
check( 'P5-09: the error list names the field once (the message already contains the label)', isset( $p35_m[0] ) && 1 === substr_count( $p35_m[0], 'Servicegebühr je Ticket' ) && false !== strpos( $p35_m[0], 'href="#wpcap-set-service_fee_ticket_minor">„Servicegebühr je Ticket“ ist kein gültiger Betrag.</a>' ) );

// P3-02: a group value shows only its changed sub-values (SMS prefix of AT/CH), readable.
Settings::update( array( 'default_currency' => 'EUR', 'currencies' => '', 'billing_required_threshold_minor' => 25000 ) );
Settings::update( array( 'sms' => array_merge( (array) Settings::get( 'sms' ), array( 'default_country_code' => '+49' ) ) ) );
foreach ( array( 'AT' => '+43', 'CH' => '+41' ) as $p35_code => $p35_prefix ) {
	$p35_sms = array_column( CountryPresets::diff( $p35_code ), null, 'key' )['sms'] ?? null;
	$p35_pair = $p35_sms ? SettingsTools::value_pair( 'sms', $p35_sms['old'], $p35_sms['new'] ) : array( '', '' );
	check( "P3-02: $p35_code preview shows the changed SMS prefix only (+49 → $p35_prefix)", array( 'Standard-Ländervorwahl: +49', 'Standard-Ländervorwahl: ' . $p35_prefix ) === $p35_pair );
}
$p35_ch = $p35_render_preset( 'CH' );
check( 'P3-02: the CH preset form shows the prefix change, not the cut JSON of the group', false !== strpos( $p35_ch, '<td>Standard-Ländervorwahl: +49</td><td>Standard-Ländervorwahl: +41</td>' ) && false === strpos( $p35_ch, '{&quot;provider' ) && false === strpos( $p35_ch, '{"provider' ) );
check( 'P3-02: scalar values keep their usual text', array( 'DE', 'AT' ) === SettingsTools::value_pair( 'seller_country', 'DE', 'AT' ) );
// P3-03 (display): the CH threshold is shown in CHF, the currency the preset makes the default.
check( 'P3-03: the CH preview shows the buyer-address threshold in CHF (old value in the current default currency)', 'CHF' === CountryPresets::currency( 'CH' ) && 'EUR' === CountryPresets::currency( 'EU' ) && 1 === preg_match( '/id="wpcap-preset-billing_required_threshold_minor".*?<\/td><td>250,00 EUR<\/td><td>400,00 CHF<\/td>/su', $p35_ch ) );

// P3-05: preset texts are built in the site language; the withdrawal notices exist per language.
$p35_seen = array();
$p35_spy = static function ( $presets ) use ( &$p35_seen ) { $p35_seen[] = PassCaptain\Mail\Mailer::active_locale(); return $presets; };
$p35_default_fr = static function () { return 'fr_FR'; };
add_filter( 'wp_pass_captain_country_presets_v1', $p35_spy );
add_filter( 'wpcap_legal_default_locale', $p35_default_fr );
$GLOBALS['wpcap_test_locale'] = 'en_US'; // Admin user language differs from the site language.
CountryPresets::diff( 'AT' );
remove_filter( 'wp_pass_captain_country_presets_v1', $p35_spy );
remove_filter( 'wpcap_legal_default_locale', $p35_default_fr );
unset( $GLOBALS['wpcap_test_locale'] );
check( 'P3-05: preset values are built in the legal default (site) language, not the admin language', array( 'fr_FR' ) === $p35_seen );
check( 'P3-05: withdrawal_notice_text and withdrawal_right_text have versions per language (TEXT_KEYS, HTML kept)', in_array( 'withdrawal_notice_text', Settings::TEXT_KEYS, true ) && in_array( 'withdrawal_right_text', Settings::TEXT_KEYS, true ) && array( 'fr_FR' => array( 'withdrawal_notice_text' => '<p>Pas de droit de rétractation.</p>' ) ) === PassCaptain\Admin\SettingsPage::sanitize_legal_texts( array( 'fr_FR' => array( 'withdrawal_notice_text' => '<p>Pas de droit de rétractation.</p>' ) ) ) );
Settings::update( array( 'withdrawal_notice' => 1, 'withdrawal_notice_text' => 'Kein Widerrufsrecht.', 'legal_texts' => array( 'fr_FR' => array( 'withdrawal_notice_text' => 'Pas de droit de rétractation.', 'withdrawal_right_text' => 'Droit de rétractation.' ) ) ) );
$p35_default_de = static function () { return 'de_DE'; };
add_filter( 'wpcap_legal_default_locale', $p35_default_de );
$GLOBALS['wpcap_test_locale'] = 'fr_FR';
$p35_fr = array( PassCaptain\Frontend\LegalNotice::withdrawal( true )['text'], PassCaptain\Frontend\LegalNotice::withdrawal( false )['text'] );
unset( $GLOBALS['wpcap_test_locale'] );
check( 'P3-05: the checkout shows the withdrawal notices of the buyer language, else the default text', array( 'Pas de droit de rétractation.', 'Droit de rétractation.' ) === $p35_fr && 'Kein Widerrufsrecht.' === PassCaptain\Frontend\LegalNotice::withdrawal( true )['text'] );
remove_filter( 'wpcap_legal_default_locale', $p35_default_de );
ob_start();
PassCaptain\Admin\SettingsPage::render( 'legal' );
$p35_legal = (string) ob_get_clean();
check( 'P3-05: the legal tab offers the withdrawal notices per language', false !== strpos( $p35_legal, 'name="legal_texts[fr_FR][withdrawal_notice_text]"' ) && false !== strpos( $p35_legal, 'name="legal_texts[fr_FR][withdrawal_right_text]"' ) );

// P3-07: the CLI shows the review status and note and applies legal-review values only with --include-legal.
Settings::update( array( 'seller_country' => 'DE', 'retention_order_years' => 10, 'attendee_retention_days' => 0, 'document_date_format' => '', 'sms' => array_merge( (array) Settings::get( 'sms' ), array( 'default_country_code' => '+49' ) ) ) );
$p35_plan = PassCaptain\Ops\SettingsCli::preset_plan( 'at' );
$p35_actions = array_column( $p35_plan['rows'], 'action', 'key' );
check( 'P3-07: the CLI plan carries review status and note of the preset', 'Rechts- und Steuerprüfung vor dem Verkaufsstart' === $p35_plan['review'] && '' !== $p35_plan['note'] );
check( 'P3-07: legal-review values are skipped without --include-legal and listed', in_array( 'seller_country', $p35_plan['skipped_legal'], true ) && in_array( 'attendee_retention_days', $p35_plan['skipped_legal'], true ) && 'apply' === ( $p35_actions['document_date_format'] ?? '' ) && ! array_intersect( $p35_plan['apply'], $p35_plan['skipped_legal'] ) );
check( 'P3-07: the CLI shows the changed SMS prefix and an error column', 'Standard-Ländervorwahl: +43' === ( array_column( $p35_plan['rows'], 'new', 'key' )['sms'] ?? '' ) && array_key_exists( 'error', $p35_plan['rows'][0] ) );
$p35_all = PassCaptain\Ops\SettingsCli::preset_plan( 'AT', true );
check( 'P3-07: --include-legal applies them too; --keys restricts the rows', in_array( 'seller_country', $p35_all['apply'], true ) && array() === $p35_all['skipped_legal'] && array( 'seller_country' ) === array_column( PassCaptain\Ops\SettingsCli::preset_plan( 'AT', true, array( 'seller_country' ) )['rows'], 'key' ) );
$p35_bad = static function ( $p ) { $p['AT']['values']['hold_minutes'] = 999; return $p; };
add_filter( 'wp_pass_captain_country_presets_v1', $p35_bad );
$p35_err = PassCaptain\Ops\SettingsCli::preset_plan( 'AT', true );
remove_filter( 'wp_pass_captain_country_presets_v1', $p35_bad );
check( 'P3-07: rows with an error are shown, never applied or counted', array( 'hold_minutes' ) === $p35_err['errors'] && ! in_array( 'hold_minutes', $p35_err['apply'], true ) && is_wp_error( PassCaptain\Ops\SettingsCli::preset_plan( 'XX' ) ) );
PassCaptain\CountryPresets::apply( 'AT', $p35_plan['apply'] );
check( 'P3-07: applying the plan without --include-legal leaves legal values unchanged', 'DE' === Settings::get( 'seller_country' ) && 0 === (int) Settings::get( 'attendee_retention_days' ) && 'd.m.Y' === Settings::get( 'document_date_format' ) );

update_option( Settings::OPTION, $p35_saved );
Settings::flush();
