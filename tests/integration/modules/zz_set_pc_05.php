<?php
/**
 * SET-PC-05 (owner decision 30.11.2026, E3): box office fiscal lock per country instead of a fixed DE/AT
 * list – setting boxoffice_fiscal_required_countries, proposal list from the fiscal adapters, typed
 * confirmation per country (user, time, text, audit), filter wp_pass_captain_boxoffice_fiscal_required_v1.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

use PassCaptain\BoxOffice\Page as Pc05Page;
use PassCaptain\BoxOffice\Service as Pc05Pos;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

PassCaptain\Modules\BoxOffice::register();

global $wpdb;
$p = $wpdb->prefix;

echo "SET-PC-05: box office fiscal lock per country\n";
$pc05_saved = array(
	'seller_country' => Settings::get( 'seller_country' ),
	'boxoffice_cash_confirmed' => Settings::get( 'boxoffice_cash_confirmed' ),
	'boxoffice_fiscal_required_countries' => Settings::get( 'boxoffice_fiscal_required_countries', 'DE,AT' ),
);
$pc05_option = get_option( Pc05Pos::FISCAL_CONFIRMATIONS_OPTION, array() );
update_option( Pc05Pos::FISCAL_CONFIRMATIONS_OPTION, array() );
// No fiscal integration in this file (a full run may have active POS profiles from earlier files).
add_filter( 'wpcap_boxoffice_fiscal_ready', $pc05_not_ready = static function () { return false; } );
$pc05_audit = static function ( $action ) use ( $wpdb, $p ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_audit_logs WHERE action=%s ORDER BY audit_id DESC LIMIT 1", $action ) );
};

// Default: behaviour before SET-PC-05 (DE, AT).
Settings::update( array( 'boxoffice_cash_confirmed' => 0, 'boxoffice_fiscal_required_countries' => 'DE,AT' ) );
check( 'SET-PC-05: default countries are DE and AT', array( 'DE', 'AT' ) === Pc05Pos::fiscal_required_countries( 'DE' ) && 'DE,AT' === PassCaptain\Modules\BoxOffice::settings_defaults()['boxoffice_fiscal_required_countries'] );
foreach ( array( 'DE' => true, 'AT' => true, 'IT' => false, 'FR' => false, 'HU' => false, 'CH' => false ) as $pc05_country => $pc05_locked ) {
	Settings::update( array( 'seller_country' => $pc05_country ) );
	check( "SET-PC-05: default list – $pc05_country " . ( $pc05_locked ? 'locked' : 'free' ), $pc05_locked === Pc05Pos::fiscal_block() && $pc05_locked === ! isset( Pc05Pos::sale_methods()['cash'] ) );
}

// Proposal list: countries of the fiscal adapters.
$pc05_proposal = Pc05Pos::fiscal_proposal_countries();
check( 'SET-PC-05: proposal list contains IT, FR, HU (fiscal adapters) and is sorted', ! array_diff( array( 'IT', 'FR', 'HU', 'DE', 'AT', 'PT', 'ES' ), $pc05_proposal ) && ! in_array( 'CH', $pc05_proposal, true ) && $pc05_proposal === array_values( array_unique( $pc05_proposal ) ) && $pc05_proposal === ( static function ( $a ) { sort( $a ); return $a; } )( $pc05_proposal ) );
$pc05_entry = SettingsSchema::get( 'boxoffice_fiscal_required_countries' );
check( 'SET-PC-05: setting is in the register as countries, marked for legal review, help names the proposal', 'countries' === $pc05_entry['type'] && true === $pc05_entry['legal'] && false !== strpos( $pc05_entry['help'], 'IT' ) && false !== strpos( $pc05_entry['help'], 'HU' ) && false !== strpos( $pc05_entry['help'], 'Rechtsprüfung' ) && in_array( 'boxoffice_fiscal_required_countries', SettingsSchema::LEGAL, true ) );
check( 'SET-PC-05: validation normalises and rejects invalid codes', 'IT,FR,HU' === SettingsSchema::validate( 'boxoffice_fiscal_required_countries', 'it, fr;hu it' ) && is_wp_error( SettingsSchema::validate( 'boxoffice_fiscal_required_countries', 'ITA' ) ) );

// IT, FR, HU locked through the setting.
Settings::update( array( 'boxoffice_fiscal_required_countries' => 'DE,AT,IT,FR,HU' ) );
foreach ( array( 'IT', 'FR', 'HU' ) as $pc05_country ) {
	Settings::update( array( 'seller_country' => $pc05_country ) );
	check( "SET-PC-05: $pc05_country in the list – cash/card locked, free/invoice stay", Pc05Pos::fiscal_block() && ! isset( Pc05Pos::sale_methods()['cash'] ) && ! isset( Pc05Pos::sale_methods()['card'] ) && isset( Pc05Pos::sale_methods()['invoice'] ) && 'locked' === Pc05Pos::fiscal_status( $pc05_country ) );
}
check( 'SET-PC-05: the earlier global confirmation does not unlock other countries (only DE/AT)', ( static function () {
	Settings::update( array( 'boxoffice_cash_confirmed' => 1, 'seller_country' => 'IT' ) );
	$it = Pc05Pos::fiscal_block();
	Settings::update( array( 'seller_country' => 'AT' ) );
	$at = Pc05Pos::fiscal_block();
	Settings::update( array( 'boxoffice_cash_confirmed' => 0 ) );
	return $it && ! $at && 'legacy' !== Pc05Pos::fiscal_status( 'IT' );
} )() );

// Confirmation path.
Settings::update( array( 'seller_country' => 'IT' ) );
$pc05_text = Pc05Pos::fiscal_confirmation_text( 'IT' );
check( 'SET-PC-05: confirmation text per country names the country and the responsibility', false !== strpos( $pc05_text, 'Italien' ) && false !== strpos( $pc05_text, '(IT)' ) && false !== strpos( $pc05_text, 'Verantwortung' ) && $pc05_text !== Pc05Pos::fiscal_confirmation_text( 'FR' ) && false !== strpos( Pc05Pos::fiscal_confirmation_text( 'HU' ), 'Ungarn' ) );
$pc05_wrong = Pc05Pos::confirm_fiscal_country( 'IT', 'ja' );
$pc05_other = Pc05Pos::confirm_fiscal_country( 'IT', 'BESTÄTIGT FR' );
check( 'SET-PC-05: wrong or missing typed phrase is refused and nothing is stored', is_wp_error( $pc05_wrong ) && 'wpcap_pos_fiscal_phrase' === $pc05_wrong->get_error_code() && is_wp_error( $pc05_other ) && null === Pc05Pos::fiscal_confirmation( 'IT' ) && Pc05Pos::fiscal_block() );
check( 'SET-PC-05: invalid country code is refused', is_wp_error( Pc05Pos::confirm_fiscal_country( 'ITA', 'BESTÄTIGT ITA' ) ) );
$GLOBALS['wpcap_test_user_id'] = 7205;
$pc05_record = Pc05Pos::confirm_fiscal_country( 'it', '  bestätigt   it ' );
check( 'SET-PC-05: typed phrase (case/spacing ignored) stores user, time, text and hash', is_array( $pc05_record ) && 7205 === (int) $pc05_record['user_id'] && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $pc05_record['confirmed_at'] ) && $pc05_text === $pc05_record['text'] && hash( 'sha256', $pc05_text ) === $pc05_record['text_hash'] && isset( get_option( Pc05Pos::FISCAL_CONFIRMATIONS_OPTION )['IT'] ) );
check( 'SET-PC-05: after the confirmation IT is free, FR and HU stay locked', ! Pc05Pos::fiscal_block() && isset( Pc05Pos::sale_methods()['cash'] ) && 'confirmed' === Pc05Pos::fiscal_status( 'IT' ) && 'locked' === Pc05Pos::fiscal_status( 'FR' ) && 'locked' === Pc05Pos::fiscal_status( 'HU' ) );
$pc05_log = $pc05_audit( 'boxoffice_fiscal_confirmed' );
$pc05_details = $pc05_log ? (array) json_decode( (string) $pc05_log->details, true ) : array();
check( 'SET-PC-05: audit boxoffice_fiscal_confirmed with country, user, time, text and hash reference', $pc05_log && 7205 === (int) $pc05_log->user_id && 'IT' === ( $pc05_details['country'] ?? '' ) && substr( $pc05_record['text_hash'], 0, 16 ) === ( $pc05_details['text_ref'] ?? '' ) && $pc05_text === ( $pc05_details['text'] ?? '' ) && $pc05_record['confirmed_at'] === ( $pc05_details['confirmed_at'] ?? '' ) );
check( 'SET-PC-05: English phrase is accepted too (FR)', is_array( Pc05Pos::confirm_fiscal_country( 'FR', 'CONFIRMED FR' ) ) && 'confirmed' === Pc05Pos::fiscal_status( 'FR' ) );
check( 'SET-PC-05: withdrawing the confirmation locks again and is audited', true === Pc05Pos::revoke_fiscal_country( 'IT' ) && Pc05Pos::fiscal_block() && 'IT' === ( (array) json_decode( (string) $pc05_audit( 'boxoffice_fiscal_revoked' )->details, true ) )['country'] && false === Pc05Pos::revoke_fiscal_country( 'IT' ) );

// Fiscal profile path: a fiscal integration unlocks without confirmation.
add_filter( 'wpcap_boxoffice_fiscal_ready', $pc05_ready = static function ( $ready, $country ) { return 'HU' === $country ? true : $ready; }, 20, 2 );
Settings::update( array( 'seller_country' => 'HU' ) );
check( 'SET-PC-05: an active fiscalisation (wpcap_boxoffice_fiscal_ready) unlocks HU without confirmation', ! Pc05Pos::fiscal_block() && 'fiscal' === Pc05Pos::fiscal_status( 'HU' ) );
remove_filter( 'wpcap_boxoffice_fiscal_ready', $pc05_ready, 20 );

// Filter wp_pass_captain_boxoffice_fiscal_required_v1.
Settings::update( array( 'seller_country' => 'HU' ) );
add_filter( 'wp_pass_captain_boxoffice_fiscal_required_v1', $pc05_filter = static function ( $list, $country ) { $GLOBALS['pc05_filter_country'] = $country; return array_diff( $list, array( 'HU' ) ); }, 10, 2 );
check( 'SET-PC-05: filter can remove a country (HU free) and gets the seller country', ! Pc05Pos::fiscal_block() && 'HU' === ( $GLOBALS['pc05_filter_country'] ?? '' ) );
remove_filter( 'wp_pass_captain_boxoffice_fiscal_required_v1', $pc05_filter );
Settings::update( array( 'boxoffice_fiscal_required_countries' => 'DE,AT', 'seller_country' => 'PT' ) );
add_filter( 'wp_pass_captain_boxoffice_fiscal_required_v1', $pc05_add = static function ( $list ) { return array_merge( $list, array( 'pt', 'bad-code' ) ); } );
check( 'SET-PC-05: filter can add a country (PT locked); invalid entries are dropped', Pc05Pos::fiscal_block() && array( 'DE', 'AT', 'PT' ) === Pc05Pos::fiscal_required_countries() );
remove_filter( 'wp_pass_captain_boxoffice_fiscal_required_v1', $pc05_add );
Settings::update( array( 'boxoffice_fiscal_required_countries' => '', 'seller_country' => 'DE' ) );
check( 'SET-PC-05: an empty list locks no country', ! Pc05Pos::fiscal_block() );

// Settings screen: lock state, confirmation text and typed phrase field.
Settings::update( array( 'boxoffice_fiscal_required_countries' => 'IT,FR', 'seller_country' => 'IT' ) );
$pc05_render = new ReflectionMethod( Pc05Page::class, 'render_fiscal_confirmations' );
$pc05_render->setAccessible( true );
ob_start();
$pc05_render->invoke( null );
$pc05_html = (string) ob_get_clean();
check( 'SET-PC-05: settings screen lists the countries, the text and the phrase to type', false !== strpos( $pc05_html, 'Italien (IT)' ) && false !== strpos( $pc05_html, 'wpcap_pos_fiscal_confirm' ) && false !== strpos( $pc05_html, 'BESTÄTIGT IT' ) && false !== strpos( $pc05_html, 'Rechtsprüfung' ) && false !== strpos( $pc05_html, 'Bestätigung zurücknehmen' ) );
check( 'SET-PC-05: the confirm handler is registered with step-up', isset( PassCaptain\Modules\BoxOffice::admin_handlers()['wpcap_pos_fiscal_confirm'] ) && isset( PassCaptain\Security\StepUp::ADMIN_ACTIONS['wpcap_pos_fiscal_confirm'] ) );

remove_filter( 'wpcap_boxoffice_fiscal_ready', $pc05_not_ready );
update_option( Pc05Pos::FISCAL_CONFIRMATIONS_OPTION, $pc05_option );
Settings::update( $pc05_saved );
