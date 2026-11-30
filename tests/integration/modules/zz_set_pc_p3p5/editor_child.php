<?php
/**
 * Worker for tests/integration/modules/zz_set_pc_p3p5.php (SET-PC-P5-04): renders the legal tab with a
 * wp_editor() stub (the main test run has no editor) and prints the HTML of the terms field and the error list.
 */
// phpcs:ignoreFile
require dirname( __DIR__, 2 ) . '/bootstrap.php';
require_once dirname( __DIR__, 2 ) . '/lib/fixtures_wp.php';
require_once dirname( __DIR__, 2 ) . '/lib/fixtures_modules.php';
require_once dirname( __DIR__, 2 ) . '/lib/wp_stubs.php';
require_once dirname( __DIR__ ) . '/zz_r6_stubs.inc';

function wp_editor( $content, $id, $settings = array() ) {
	echo '<div id="wp-' . esc_attr( $id ) . '-wrap" class="wp-editor-wrap"><textarea class="wp-editor-area" id="' . esc_attr( $id ) . '" name="' . esc_attr( (string) ( $settings['textarea_name'] ?? $id ) ) . '">' . esc_textarea( (string) $content ) . '</textarea></div>';
}

$GLOBALS['wpcap_test_user_id'] = 1;
set_transient( PassCaptain\Admin\SettingsPage::FIELD_ERRORS . get_current_user_id(), array( 'terms_text' => 'Testfehler am AGB-Text.' ), 300 );
ob_start();
PassCaptain\Admin\SettingsPage::render( 'legal' );
echo json_encode( array( 'html' => (string) ob_get_clean() ) );
