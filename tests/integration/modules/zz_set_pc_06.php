<?php
/**
 * SET-PC-06: Pro hint lines – static text, hideable per person, replaced by an add-on field with the same id.
 */
use PassCaptain\Admin\ProHints;

echo "SET-PC-06: Pro hint lines\n";
update_user_option( get_current_user_id(), ProHints::META, array() );
$sp06_ids = array_column( ProHints::all(), 'tab', 'id' );
check( 'SET-PC-06: exactly the three approved lines ship (30.11.2026), none for e-invoicing or the card terminal', array( 'pass_pro_white_label_name' => 'general', 'pass_pro_waiting_room_enabled' => 'general', 'pass_pro_write_api_undo_days' => 'advanced' ) === $sp06_ids );
$sp06_ok = true;
foreach ( ProHints::all() as $sp06_hint ) {
	$sp06_ok = $sp06_ok && '' !== trim( (string) $sp06_hint['title'] ) && '' !== trim( (string) $sp06_hint['text'] ) && isset( PassCaptain\Admin\SettingsPage::core_tabs()[ $sp06_hint['tab'] ] );
}
check( 'SET-PC-06: every shipped line has a title, a text and a core tab', $sp06_ok );
check( 'SET-PC-06: the shipped lines show on their own tab only', array( 'pass_pro_white_label_name', 'pass_pro_waiting_room_enabled' ) === array_column( ProHints::for_tab( 'general' ), 'id' ) && array( 'pass_pro_write_api_undo_days' ) === array_column( ProHints::for_tab( 'advanced' ), 'id' ) && array() === ProHints::for_tab( 'payments' ) );
ob_start();
PassCaptain\Admin\SettingsPage::render( 'advanced' );
$sp06_page = ob_get_clean();
check( 'SET-PC-06: the settings tab renders its line with the "Pro" marker and a hide button, no field', false !== strpos( $sp06_page, 'wpcap-pro-hint-badge' ) && false !== strpos( $sp06_page, 'Schreib-API' ) && false !== strpos( $sp06_page, 'value="pass_pro_write_api_undo_days"' ) && false === strpos( $sp06_page, 'name="pass_pro_write_api_undo_days"' ) );
ProHints::hide( 'pass_pro_waiting_room_enabled' );
check( 'SET-PC-06: a shipped line can be hidden per person', array( 'pass_pro_white_label_name' ) === array_column( ProHints::for_tab( 'general' ), 'id' ) );
update_user_option( get_current_user_id(), ProHints::META, array() );
$sp06_addon = static function ( $sections ) { $sections['pass_pro_sp06'] = array( 'title' => 'Pass Captain Pro', 'tab' => 'general', 'fields' => array( 'pass_pro_white_label_name' => array( 'type' => 'text', 'label' => 'Name' ) ) ); return $sections; };
add_filter( 'wp_pass_captain_settings_sections_v1', $sp06_addon );
check( 'SET-PC-06: the add-on field with the same id replaces the shipped line', array( 'pass_pro_waiting_room_enabled' ) === array_column( ProHints::for_tab( 'general' ), 'id' ) );
remove_filter( 'wp_pass_captain_settings_sections_v1', $sp06_addon );
$sp06_hints = array( array( 'id' => 'pro_sp06_designer', 'tab' => 'general', 'title' => 'Ticketdesigner', 'text' => 'Gestalte Tickets frei.', 'link' => 'https://example.com/pro' ) );
check( 'SET-PC-06: a hint shows on its tab only', 1 === count( ProHints::for_tab( 'general', $sp06_hints ) ) && array() === ProHints::for_tab( 'payments', $sp06_hints ) );
ob_start();
ProHints::render( 'general', $sp06_hints );
$sp06_html = ob_get_clean();
check( 'SET-PC-06: the line is plain text with a hide button, no form field for the function', false !== strpos( $sp06_html, 'Ticketdesigner' ) && false !== strpos( $sp06_html, 'wpcap_pro_hint_hide' ) && false === strpos( $sp06_html, 'name="pro_sp06_designer"' ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
check( 'SET-PC-06: only manage_options sees hint lines', array() === ProHints::for_tab( 'general', $sp06_hints ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$sp06_f = static function ( $sections ) { $sections['addon_sp06'] = array( 'title' => 'Pro', 'tab' => 'general', 'addon' => true, 'fields' => array( 'pro_sp06_designer' => array( 'type' => 'bool', 'label' => 'Designer' ) ) ); return $sections; };
add_filter( 'wp_pass_captain_settings_sections_v1', $sp06_f );
check( 'SET-PC-06: an add-on field with the same id replaces the line', array() === ProHints::for_tab( 'general', $sp06_hints ) );
remove_filter( 'wp_pass_captain_settings_sections_v1', $sp06_f );
ProHints::hide( 'pro_sp06_designer' );
check( 'SET-PC-06: a hidden line stays hidden for this person', array() === ProHints::for_tab( 'general', $sp06_hints ) && in_array( 'pro_sp06_designer', ProHints::hidden(), true ) );
update_user_option( get_current_user_id(), ProHints::META, array() );
$sp06_src = (string) file_get_contents( WPCAP_PATH . 'src/Admin/ProHints.php' );
check( 'SET-PC-06: the hint list contains no licence or entitlement code', ! preg_match( '/licen[cs]e_?(key|client|check)|entitlement|allows_|wplc/i', $sp06_src ) );
