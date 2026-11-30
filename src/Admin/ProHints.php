<?php
/**
 * Pro hint lines (SET-PC-06, owner decisions E1 = (a), S1, E8/S5 of 23.11.2026).
 *
 * A grey plain-text line at the end of a settings tab names a sold Pass Captain Pro function. It has no
 * field, no switch, no function code and no licence check; every person can hide it (and show the hidden
 * lines of a tab again, SET-PC-P5-07). When an add-on
 * registers a settings field with the same id (filter wp_pass_captain_settings_sections_v1 or the settings
 * register), the field replaces the line.
 *
 * The list is a static text list in this file. A line is only added once the function is actually sold
 * (E8/S5); the owner approved the three current lines on 30.11.2026. Free/Pro rule 4 (docs/FREE-PREMIUM.md)
 * allows exactly this list: text only, no feature or licence code. E-invoicing and the card terminal are
 * withheld and get no line.
 *
 * Entry: id (settings key the add-on will use), tab, title, text, link.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class ProHints {
	/** User meta with the hidden hint ids. */
	const META = 'wpcap_hidden_pro_hints';
	const ACTION = 'wpcap_pro_hint_hide';
	/** SET-PC-P5-07: shows the hidden lines of a tab again. */
	const SHOW_ACTION = 'wpcap_pro_hint_show';
	/** Anchor of the hint block (redirect target after hiding or showing). */
	const ANCHOR = 'wpcap-pro-hints';

	/**
	 * Hint lines of sold Pro functions (E8/S5; approved by the owner on 30.11.2026). The id is the settings key
	 * the add-on registers for the function; its field then replaces the line.
	 *
	 * @return array<int, array{id:string,tab:string,title:string,text:string,link:string}>
	 */
	public static function all() {
		return array(
			array(
				'id' => 'pass_pro_white_label_name',
				'tab' => 'general',
				'title' => __( 'White Label', 'pass-captain' ),
				'text' => __( 'Eigener Name statt „Pass Captain“ in Portal, Mails und Vorlagen', 'pass-captain' ),
				'link' => '',
			),
			array(
				'id' => 'pass_pro_waiting_room_enabled',
				'tab' => 'general',
				'title' => __( 'Warteraum', 'pass-captain' ),
				'text' => __( 'Warteraum bei großem Andrang vor dem Verkaufsstart', 'pass-captain' ),
				'link' => '',
			),
			array(
				'id' => 'pass_pro_write_api_undo_days',
				'tab' => 'advanced',
				'title' => __( 'Einlass-Rücknahme über die Schreib-API', 'pass-captain' ),
				'text' => __( 'Wie viele Tage nach dem Einlass ein Check-in über die Schreib-API zurückgenommen werden darf', 'pass-captain' ),
				'link' => '',
			),
		);
	}

	/**
	 * Lines to show on a tab for the current person: not hidden and not replaced by an add-on field.
	 *
	 * @param string     $tab   Settings tab.
	 * @param array|null $hints Hint list (tests; default all()).
	 * @return array[]
	 */
	public static function for_tab( $tab, $hints = null ) {
		if ( ! current_user_can( 'manage_options' ) ) { return array(); }
		$hidden = self::hidden();
		$out = array();
		foreach ( null === $hints ? self::all() : $hints as $hint ) {
			$id = (string) ( $hint['id'] ?? '' );
			if ( '' === $id || ( $hint['tab'] ?? '' ) !== $tab || in_array( $id, $hidden, true ) ) { continue; }
			if ( self::replaced( $id ) ) { continue; } // The add-on's field replaces the line.
			$out[] = $hint;
		}
		return $out;
	}

	/** Whether an add-on registers a settings field with this id (its field replaces the line). */
	private static function replaced( $id ) {
		foreach ( SettingsPage::all_sections() as $section ) {
			if ( array_key_exists( $id, (array) ( $section['fields'] ?? array() ) ) ) { return true; }
		}
		return null !== \PassCaptain\SettingsSchema::get( $id );
	}

	/**
	 * Lines of a tab the current person has hidden (and that no add-on field replaces).
	 *
	 * @param string     $tab   Settings tab.
	 * @param array|null $hints Hint list (tests; default all()).
	 * @return string[] Hint ids.
	 */
	public static function hidden_on_tab( $tab, $hints = null ) {
		if ( ! current_user_can( 'manage_options' ) ) { return array(); }
		$hidden = self::hidden();
		$out = array();
		foreach ( null === $hints ? self::all() : $hints as $hint ) {
			$id = (string) ( $hint['id'] ?? '' );
			if ( '' !== $id && ( $hint['tab'] ?? '' ) === $tab && in_array( $id, $hidden, true ) && ! self::replaced( $id ) ) { $out[] = $id; }
		}
		return $out;
	}

	/** Ids the current person has hidden. */
	public static function hidden() {
		$hidden = get_user_option( self::META );
		return is_array( $hidden ) ? array_values( array_map( 'strval', $hidden ) ) : array();
	}

	/** Hides one line for the current person. */
	public static function hide( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id || ! current_user_can( 'manage_options' ) ) { return false; }
		$hidden = self::hidden();
		if ( ! in_array( $id, $hidden, true ) ) { $hidden[] = $id; }
		update_user_option( get_current_user_id(), self::META, $hidden );
		return true;
	}

	/**
	 * SET-PC-P5-07: shows the hidden lines of a tab again for the current person.
	 *
	 * @param string     $tab   Settings tab.
	 * @param array|null $hints Hint list (tests; default all()).
	 * @return bool
	 */
	public static function show_tab( $tab, $hints = null ) {
		if ( ! current_user_can( 'manage_options' ) ) { return false; }
		$ids = array();
		foreach ( null === $hints ? self::all() : $hints as $hint ) {
			if ( ( $hint['tab'] ?? '' ) === $tab ) { $ids[] = (string) ( $hint['id'] ?? '' ); }
		}
		update_user_option( get_current_user_id(), self::META, array_values( array_diff( self::hidden(), $ids ) ) );
		return true;
	}

	/** Back to the tab, at the hint block (keyboard users keep their place). */
	public static function return_url( $tab ) {
		return Forms::page_url( SettingsPage::SLUG, array( 'tab' => sanitize_key( (string) $tab ) ) ) . '#' . self::ANCHOR;
	}

	public static function handle_hide() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		Forms::verify( self::ACTION );
		$in = Forms::post();
		self::hide( (string) ( $in['hint'] ?? '' ) );
		Forms::redirect( self::return_url( (string) ( $in['tab'] ?? '' ) ) );
	}

	public static function handle_show() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		Forms::verify( self::SHOW_ACTION );
		$in = Forms::post();
		$tab = sanitize_key( (string) ( $in['tab'] ?? '' ) );
		self::show_tab( $tab );
		Forms::redirect( self::return_url( $tab ) );
	}

	/**
	 * Block "Erweiterungen" at the end of a tab (plain text, grey, hideable).
	 *
	 * @param string     $tab   Settings tab.
	 * @param array|null $hints Hint list (tests).
	 */
	public static function render( $tab, $hints = null ) {
		$lines = self::for_tab( $tab, $hints );
		$hidden = self::hidden_on_tab( $tab, $hints );
		if ( ! $lines && ! $hidden ) { return; }
		echo '<div class="wpcap-pro-hints" id="' . esc_attr( self::ANCHOR ) . '" tabindex="-1"><h2 class="screen-reader-text">' . esc_html__( 'Erweiterungen', 'pass-captain' ) . '</h2>';
		foreach ( $lines as $hint ) {
			// S1: the line carries a visible "Pro" marker in front of the plain text.
			echo '<p class="wpcap-pro-hint description"><span class="wpcap-pro-hint-badge">' . esc_html( _x( 'Pro', 'marker in front of a Pass Captain Pro hint line', 'pass-captain' ) ) . '</span> ' . esc_html( (string) $hint['title'] . ': ' . (string) $hint['text'] );
			if ( '' !== (string) ( $hint['link'] ?? '' ) ) { echo ' <a href="' . esc_url( (string) $hint['link'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Mehr erfahren', 'pass-captain' ) . '</a>'; }
			echo '</p>';
			Forms::open_form( self::ACTION, null, 'class="wpcap-pro-hint-hide"' );
			Forms::hidden( 'hint', (string) $hint['id'] );
			Forms::hidden( 'tab', $tab );
			/* translators: %s: title of the hint */
			echo '<button type="submit" class="button-link" aria-label="' . esc_attr( sprintf( __( 'Hinweis „%s“ ausblenden', 'pass-captain' ), (string) $hint['title'] ) ) . '">' . esc_html__( 'Ausblenden', 'pass-captain' ) . '</button></form>';
		}
		if ( $hidden ) {
			// SET-PC-P5-07: hiding can be undone per tab.
			Forms::open_form( self::SHOW_ACTION, null, 'class="wpcap-pro-hint-show"' );
			Forms::hidden( 'tab', $tab );
			echo '<p class="description"><button type="submit" class="button-link">' . esc_html__( 'Ausgeblendete Hinweise wieder anzeigen', 'pass-captain' ) . '</button></p></form>';
		}
		echo '</div>';
	}
}
