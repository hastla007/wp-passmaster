<?php
/**
 * SET-PC-P3 / SET-PC-P5: regression tests for the review findings (countries/tax/law, operation/language/accessibility).
 */
use PassCaptain\Admin\ProHints;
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
// SET-PC-P4-02: the AT preset's 7 years would shorten the stored 10-year retention of invoices; a preset may
// only extend it, so that row is an error too.
check( 'P3-07: rows with an error are shown, never applied or counted', array( 'hold_minutes', 'retention_financial_years' ) === array_values( array_intersect( array( 'hold_minutes', 'retention_financial_years' ), $p35_err['errors'] ) ) && 2 === count( $p35_err['errors'] ) && ! array_intersect( $p35_err['errors'], $p35_err['apply'] ) && is_wp_error( PassCaptain\Ops\SettingsCli::preset_plan( 'XX' ) ) );
PassCaptain\CountryPresets::apply( 'AT', $p35_plan['apply'] );
check( 'P3-07: applying the plan without --include-legal leaves legal values unchanged', 'DE' === Settings::get( 'seller_country' ) && 0 === (int) Settings::get( 'attendee_retention_days' ) && 'd.m.Y' === Settings::get( 'document_date_format' ) );

// P5-03: checkbox groups (payment methods, modules) are fieldsets with a legend, described by their help text.
$p35_tab = static function ( $tab ) {
	ob_start();
	PassCaptain\Admin\SettingsPage::render( $tab );
	return (string) ob_get_clean();
};
$p35_pay = $p35_tab( 'payments' );
$p35_gen = $p35_general();
check( 'P5-03: "Aktive Zahlungsarten" is a fieldset with legend and linked help text', 1 === preg_match( '#<fieldset id="wpcap-set-enabled_providers" aria-describedby="wpcap-set-enabled_providers-desc"><legend class="screen-reader-text">Aktive Zahlungsarten</legend>#u', $p35_pay ) && false !== strpos( $p35_pay, 'id="wpcap-set-enabled_providers-desc"' ) );
check( 'P5-03: disabled_modules and hidden_modules likewise', 1 === preg_match( '#<fieldset id="wpcap-set-disabled_modules" aria-describedby="wpcap-set-disabled_modules-desc"><legend#', $p35_gen ) && 1 === preg_match( '#<fieldset id="wpcap-set-hidden_modules" aria-describedby="wpcap-set-hidden_modules-desc"><legend#', $p35_gen ) );
$p35_missing = array();
foreach ( array( $p35_pay, $p35_gen, $p35_tab( 'legal' ), $p35_tab( 'invoices' ), $p35_tab( 'privacy' ), $p35_tab( 'advanced' ), $p35_tab( 'admission' ) ) as $p35_page ) {
	preg_match_all( '/<label for="([^"]+)"/', $p35_page, $p35_for );
	foreach ( $p35_for[1] as $p35_id ) { if ( false === strpos( $p35_page, 'id="' . $p35_id . '"' ) ) { $p35_missing[] = $p35_id; } }
}
check( 'P5-03: no label on the settings tabs points to a missing id', array() === $p35_missing );
// P5-04: with the WordPress editor the help text and the error describe the editor's textarea (child process with a wp_editor() stub).
$p35_raw = (string) shell_exec( 'WPCAP_TEST_PREFIX=' . escapeshellarg( $GLOBALS['wpdb']->prefix ) . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/zz_set_pc_p3p5/editor_child.php' ) . ' 2>&1' );
$p35_child = json_decode( trim( $p35_raw ), true );
$p35_ed = is_array( $p35_child ) ? (string) $p35_child['html'] : '';
check( 'P5-04: editor child process ran' . ( '' !== $p35_ed ? '' : ' – ' . substr( $p35_raw, 0, 300 ) ), '' !== $p35_ed );
check( 'P5-04: the editor textarea of a legal text carries aria-describedby (help text, error) and aria-invalid', 1 === preg_match( '#<textarea class="wp-editor-area" id="wpcap_set_terms_text" aria-describedby="wpcap-set-terms_text-desc wpcap-set-terms_text-error" aria-invalid="true" name="terms_text">#', $p35_ed ) && false !== strpos( $p35_ed, 'id="wpcap-set-terms_text-desc"' ) );
check( 'P5-04: the error list links to the editor textarea and its label points to it', false !== strpos( $p35_ed, '<a href="#wpcap_set_terms_text">' ) && false !== strpos( $p35_ed, '<label for="wpcap_set_terms_text">' ) );

// P5-05: number-range and DATEV tables: help text per field, errors linked with aria-describedby/aria-invalid.
$p35_ok_inv = $p35_tab( 'invoices' );
set_transient( PassCaptain\Admin\SettingsPage::FIELD_ERRORS . get_current_user_id(), array( 'invoice_number_digits' => 'Stellen-Fehler.', 'datev_contra_account' => 'Geldkonto-Fehler.', 'datev_accounts' => 'Konten-Fehler.', 'datev_chart' => 'Kontenrahmen-Fehler.' ), 300 );
$p35_inv = $p35_tab( 'invoices' );
check( 'P5-05: every number-range input is described by the help text of its column', 1 === preg_match( '#id="wpcap-set-credit_number_start"[^>]*aria-describedby="wpcap-number-help-start"#', $p35_ok_inv ) && false !== strpos( $p35_ok_inv, 'id="wpcap-number-help-start"><strong>Startnummer:</strong> Erste Nummer' ) && false !== strpos( $p35_ok_inv, 'id="wpcap-number-help-yearly"' ) && false !== strpos( $p35_ok_inv, 'id="wpcap-number-help-digits"' ) && false !== strpos( $p35_ok_inv, 'id="wpcap-number-help-pattern"' ) );
check( 'P5-05: a number-range error is linked to its input (aria-describedby, aria-invalid, error id)', 1 === preg_match( '#id="wpcap-set-invoice_number_digits"[^>]*aria-describedby="wpcap-number-help-digits wpcap-set-invoice_number_digits-error" aria-invalid="true"#', $p35_inv ) && false !== strpos( $p35_inv, 'class="wpcap-field-error" id="wpcap-set-invoice_number_digits-error"' ) );
check( 'P5-05: DATEV chart and money account carry help text and error, the jump link of datev_accounts ends on an input', 1 === preg_match( '#<select name="datev_chart" id="wpcap-set-datev_chart" aria-describedby="wpcap-set-datev_chart-desc wpcap-set-datev_chart-error" aria-invalid="true">#', $p35_inv ) && 1 === preg_match( '#id="wpcap-set-datev_contra_account"[^>]*aria-describedby="wpcap-set-datev_contra_account-desc wpcap-set-datev_contra_account-error" aria-invalid="true"#', $p35_inv ) && 1 === preg_match( '#<input[^>]*id="wpcap-set-datev_accounts"[^>]*aria-describedby="wpcap-set-datev_accounts-desc wpcap-set-datev_accounts-error"#', $p35_inv ) && false !== strpos( $p35_inv, '<a href="#wpcap-set-datev_accounts">' ) );
$p35_unknown = array();
foreach ( array( $p35_inv, $p35_ok_inv ) as $p35_page ) {
	preg_match_all( '/aria-describedby="([^"]+)"/', $p35_page, $p35_db );
	foreach ( $p35_db[1] as $p35_list ) { foreach ( explode( ' ', $p35_list ) as $p35_id ) { if ( false === strpos( $p35_page, 'id="' . $p35_id . '"' ) ) { $p35_unknown[] = $p35_id; } } }
}
check( 'P5-05: every aria-describedby on the invoices tab points to an existing element', array() === array_values( array_unique( $p35_unknown ) ) );

// P5-06: a missing typed confirmation (LÖSCHEN) is a field error, listed in the error summary.
Settings::update( array( 'delete_data_on_uninstall' => 0 ) );
$p35_del = PassCaptain\Admin\SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'delete_data_on_uninstall' => '1', 'delete_data_on_uninstall_confirm' => 'ja' ) );
set_transient( PassCaptain\Admin\SettingsPage::FIELD_ERRORS . get_current_user_id(), $p35_del['field_errors'], 300 );
$p35_adv = $p35_tab( 'advanced' );
check( 'P5-06: the typed confirmation error is a field error and stays in the general errors', isset( $p35_del['field_errors']['delete_data_on_uninstall'] ) && in_array( $p35_del['field_errors']['delete_data_on_uninstall'], $p35_del['errors'], true ) && ! Settings::get( 'delete_data_on_uninstall' ) );
check( 'P5-06: the error list links to the field; checkbox and confirmation input are described by the error', false !== strpos( $p35_adv, '<a href="#wpcap-set-delete_data_on_uninstall">' ) && 1 === preg_match( '#id="wpcap-set-delete_data_on_uninstall"[^>]*aria-describedby="[^"]*wpcap-set-delete_data_on_uninstall-error" aria-invalid="true"#', $p35_adv ) && 1 === preg_match( '#id="wpcap-set-delete-confirm"[^>]*aria-describedby="wpcap-set-delete_data_on_uninstall-error" aria-invalid="true"#', $p35_adv ) );
check( 'P5-06: with LÖSCHEN it is switched on without an error', array() === PassCaptain\Admin\SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'delete_data_on_uninstall' => '1', 'delete_data_on_uninstall_confirm' => 'LÖSCHEN' ) )['field_errors'] && Settings::deletes_data_on_uninstall() );
Settings::update( array( 'delete_data_on_uninstall' => 0 ) );

// P5-07: hidden Pro hints can be shown again per tab; hide and show return to the tab at the hint block.
update_user_option( get_current_user_id(), ProHints::META, array() );
$p35_hints = function () { ob_start(); ProHints::render( 'general' ); return (string) ob_get_clean(); };
check( 'P5-07: without hidden lines there is no "show again" button', false === strpos( $p35_hints(), ProHints::SHOW_ACTION ) );
ProHints::hide( 'pass_pro_white_label_name' );
ProHints::hide( 'pass_pro_waiting_room_enabled' );
ProHints::hide( 'pass_pro_write_api_undo_days' );
$p35_h = $p35_hints();
check( 'P5-07: with every line of the tab hidden, the block offers "Ausgeblendete Hinweise wieder anzeigen" (nonce form, anchor)', false !== strpos( $p35_h, 'id="wpcap-pro-hints" tabindex="-1"' ) && false !== strpos( $p35_h, 'Ausgeblendete Hinweise wieder anzeigen' ) && false !== strpos( $p35_h, 'value="' . ProHints::SHOW_ACTION . '"' ) && false !== strpos( $p35_h, '_wpnonce' ) && false === strpos( $p35_h, 'wpcap-pro-hint-badge' ) );
check( 'P5-07: showing again restores the lines of that tab only', ProHints::show_tab( 'general' ) && array( 'pass_pro_white_label_name', 'pass_pro_waiting_room_enabled' ) === array_column( ProHints::for_tab( 'general' ), 'id' ) && array( 'pass_pro_write_api_undo_days' ) === ProHints::hidden() );
check( 'P5-07: hide and show redirect back to the tab with the anchor of the hint block', str_ends_with( ProHints::return_url( 'advanced' ), '#wpcap-pro-hints' ) && false !== strpos( ProHints::return_url( 'advanced' ), 'tab=advanced' ) && isset( PassCaptain\Admin\Menu::handlers()[ ProHints::SHOW_ACTION ] ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
check( 'P5-07: only manage_options can show hidden lines again', false === ProHints::show_tab( 'advanced' ) && array() === ProHints::hidden_on_tab( 'advanced' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
update_user_option( get_current_user_id(), ProHints::META, array() );

// P5-08: wide settings tables scroll in a named, focusable region (narrow screens).
$p35_scroll = '<div class="wpcap-table-scroll" role="region" tabindex="0" aria-label="';
$_GET['view'] = 'history';
$p35_history = $p35_tab( 'tools' );
unset( $_GET['view'] );
check( 'P5-08: number-range, DATEV, overview, preset, history and retention tables sit in a scroll region', false !== strpos( $p35_inv, $p35_scroll . 'Nummernkreise"><table class="widefat striped wpcap-number-table">' ) && false !== strpos( $p35_inv, $p35_scroll . 'DATEV-Buchungsstapel"><table class="widefat striped wpcap-datev-table">' ) && false !== strpos( $p35_tab( 'tools' ), $p35_scroll . 'Alle Einstellungen"><table' ) && false !== strpos( $p35_render_preset( 'CH' ), $p35_scroll . 'Länderprofil"><table' ) && false !== strpos( $p35_tab( 'privacy' ), $p35_scroll . 'Was wird wann gelöscht"><table' ) && ( false !== strpos( $p35_history, $p35_scroll . 'Verlauf der Einstellungen"><table' ) || false !== strpos( $p35_history, 'Noch keine Änderungen' ) ) );
check( 'P5-08: the admin CSS lets the region scroll horizontally and shows its focus', false !== strpos( PassCaptain\Admin\Menu::ADMIN_CSS, '.wpcap-table-scroll{max-width:100%;overflow-x:auto}' ) && false !== strpos( PassCaptain\Admin\Menu::ADMIN_CSS, '.wpcap-table-scroll:focus{outline' ) );
// Found by tests/a11y/narrow.js at 320 px: the DATEV chart select (long option texts) widened the invoices page to 412 px.
check( 'P5-08: selects on the plugin screens never get wider than their container (320 px)', false !== strpos( PassCaptain\Admin\Menu::ADMIN_CSS, '#wpbody-content .wpcap-admin select{max-width:100%}' ) );

update_option( Settings::OPTION, $p35_saved );
Settings::flush();
