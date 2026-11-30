<?php
/**
 * A107: translation consistency.
 *
 * For every languages/*.po file:
 * - no fuzzy entries (machine-matched suggestions must be reviewed) and no untranslated entries,
 * - printf placeholders (%s, %d, %1$s, %%) are the same as in the msgid (as a multiset; positional
 *   order may change), {placeholders} and HTML tags are kept, plural forms complete,
 * - the .po and the .pot have the same msgids, and the .mo is up to date (compiled from the .po).
 * - de_DE_formal: no "du" pronouns and no "du" imperatives ("Wähle", "Bitte gib" …), also not through an
 *   empty or unchanged msgstr that would show the "du" source text (P5-01, wpcap_du_imperative()).
 * - with --fresh-pot=<file> (a .pot just generated from the code with `wp i18n make-pot`): the committed
 *   .pot has exactly the same msgids, i.e. no source string was added or changed without updating it.
 * Usage: php tests/i18n-check.php [--allow-incomplete] [--fresh-pot=<file>]
 */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$root = dirname( __DIR__ );
$allow_incomplete = in_array( '--allow-incomplete', $argv, true );

function wpcap_po_parse( $file ) {
	$entries = array(); $cur = null; $field = null;
	$flush = static function () use ( &$entries, &$cur ) { if ( $cur && ( '' !== $cur['msgid'] || isset( $cur['msgstr'][0] ) ) ) { $entries[] = $cur; } };
	foreach ( file( $file, FILE_IGNORE_NEW_LINES ) as $line ) {
		if ( '' === trim( $line ) ) { $flush(); $cur = null; $field = null; continue; }
		if ( 0 === strpos( $line, '#~' ) ) { continue; }
		if ( ! $cur ) { $cur = array( 'flags' => '', 'msgctxt' => null, 'msgid' => '', 'msgid_plural' => null, 'msgstr' => array() ); }
		if ( 0 === strpos( $line, '#,' ) ) { $cur['flags'] .= $line; continue; }
		if ( '#' === ( $line[0] ?? '' ) ) { continue; }
		if ( preg_match( '/^(msgctxt|msgid_plural|msgid|msgstr)(?:\[(\d+)\])?\s+"(.*)"$/', $line, $m ) ) {
			$field = array( $m[1], '' === $m[2] ? null : (int) $m[2] );
			$val = stripcslashes( $m[3] );
			if ( 'msgstr' === $m[1] ) { $cur['msgstr'][ $field[1] ?? 0 ] = $val; } else { $cur[ $m[1] ] = $val; }
			continue;
		}
		if ( preg_match( '/^"(.*)"$/', $line, $m ) && $field ) {
			$val = stripcslashes( $m[1] );
			if ( 'msgstr' === $field[0] ) { $cur['msgstr'][ $field[1] ?? 0 ] .= $val; } else { $cur[ $field[0] ] .= $val; }
		}
	}
	$flush();
	return $entries;
}
function wpcap_placeholders( $s ) {
	// N14: no space flag. Prose such as "in % des Ticketwerts" or "20 % günstiger" is not a placeholder;
	// the plugin never uses the printf space flag, so "% d" was only ever a false alarm.
	preg_match_all( '/%(?:\d+\$)?[-+0#]*\d*(?:\.\d+)?[sdfFuxXeEgGc]|%%/', $s, $p );
	$printf = array_map( static fn( $x ) => preg_replace( '/^%\d+\$/', '%', $x ), $p[0] );
	sort( $printf );
	preg_match_all( '/\{[a-z_][a-z0-9_]*\}/', $s, $b );
	$braces = $b[0]; sort( $braces );
	preg_match_all( '/<\/?(a|abbr|b|br|code|em|i|kbd|li|mark|ol|p|small|span|strong|sub|sup|u|ul)\b[^>]*>/i', $s, $h );
	$tags = array_map( 'strtolower', $h[1] ); sort( $tags );
	return array( 'printf' => $printf, 'braces' => $braces, 'tags' => $tags );
}
/**
 * P5-01: whether a German text addresses the reader with a "du" imperative ("Wähle …", "Bitte gib …",
 * "… und lege …"). Only verbs that are no common noun at the start of a sentence count there; words that
 * are also nouns ("Teile", "Stelle", "Versuche") only after "und", "oder", "bitte" in lower case, so
 * "Teile des Betrags" or "An erster Stelle" stay clean. Pronouns (du, dein …) are checked separately.
 */
function wpcap_du_imperative( $s ) {
	static $re = null;
	if ( null === $re ) {
		$verbs = array( 'Aktiviere', 'Ändere', 'Beachte', 'Bearbeite', 'Begrenze', 'Bestätige', 'Bewahre', 'Deaktiviere', 'Entferne', 'Ergänze', 'Erhöhe', 'Erlaube', 'Erstatte', 'Erstelle', 'Exportiere', 'Füge', 'Geh', 'Gehe', 'Gib', 'Hinterlege', 'Importiere', 'Klicke', 'Kontaktiere', 'Kopiere', 'Lade', 'Lege', 'Lies', 'Lösche', 'Melde', 'Nutze', 'Öffne', 'Prüfe', 'Schau', 'Scanne', 'Schließe', 'Sende', 'Setze', 'Sieh', 'Speichere', 'Starte', 'Tippe', 'Trage', 'Verwende', 'Verwirf', 'Wähle', 'Widerrufe', 'Wiederhole' );
		$lower_only = array( 'achte', 'drucke', 'frage', 'stelle', 'teile', 'versuche', 'wende' );
		$low = implode( '|', array_merge( array_map( static fn( $v ) => mb_strtolower( $v ), $verbs ), $lower_only ) );
		$re = '/(?:^|[.!?:;–]\s+)(?:' . implode( '|', $verbs ) . '|Stelle\s+(?:erst|zuerst|sicher))\b|\b(?:und|oder|[Bb]itte|dann|zuerst|danach)\s+(?:' . $low . ')\b/u';
	}
	return (bool) preg_match( $re, (string) $s );
}
// Self-test of the rule above: planted du forms are found, formal forms and nouns are not.
foreach ( array( 'Bewahre diesen Link sicher auf.' => true, 'Code gesendet. Bitte gib ihn ein.' => true, 'Prüfe die Einträge und versuche es erneut.' => true, 'Geht er verloren, widerrufe ihn und lege einen neuen an.' => true, 'Stelle erst auf „Live“, wenn alles stimmt.' => true, 'Bewahren Sie diesen Link sicher auf.' => false, 'Bitte geben Sie ihn ein.' => false, 'Teile des Betrags werden erstattet.' => false, 'An erster Stelle steht der Name.' => false, 'Versuche: 3' => false, 'Die Suche ergab nichts.' => false ) as $sample => $expected ) {
	if ( wpcap_du_imperative( $sample ) !== $expected ) { echo "FAIL self-test of the du-imperative rule: \"$sample\"\n"; exit( 1 ); }
}
$fail = 0;
$pot = wpcap_po_parse( $root . '/languages/pass-captain.pot' );
$pot_ids = array();
foreach ( $pot as $e ) { if ( '' !== $e['msgid'] ) { $pot_ids[ ( $e['msgctxt'] ?? '' ) . "\x04" . $e['msgid'] ] = true; } }
foreach ( $argv as $arg ) {
	if ( 0 !== strpos( $arg, '--fresh-pot=' ) ) { continue; }
	$fresh = array();
	foreach ( wpcap_po_parse( substr( $arg, 12 ) ) as $e ) { if ( '' !== $e['msgid'] ) { $fresh[ ( $e['msgctxt'] ?? '' ) . "\x04" . $e['msgid'] ] = true; } }
	$new_ids = array_diff_key( $fresh, $pot_ids );
	$gone_ids = array_diff_key( $pot_ids, $fresh );
	if ( $new_ids || $gone_ids ) {
		$fail = 1;
		echo 'FAIL languages/pass-captain.pot is outdated: ' . count( $new_ids ) . ' new, ' . count( $gone_ids ) . " removed source strings (regenerate with wp i18n make-pot, then msgmerge)\n";
		foreach ( array_slice( array_keys( $new_ids ), 0, 10 ) as $k ) { echo '     + ' . str_replace( "\x04", ' | ', $k ) . "\n"; }
	} else {
		echo "ok   languages/pass-captain.pot matches the source strings\n";
	}
}
// SET-PC-09: source strings address the reader with "du" only (de_DE); "Sie" lives in de_DE_formal.
$formal_re = '/\b(Ihnen|Ihr|Ihre|Ihren|Ihrem|Ihrer|Ihres)\b|(?<![.:!?–]\s)(?<!^)\bSie\b/u';
$informal_re = '/\b(du|dich|dir|dein|deine|deinen|deinem|deiner|deines|Du|Dich|Dir|Dein|Deine|Deinen|Deinem|Deiner|Deines)\b/u';
$formal_src = array();
foreach ( $pot as $e ) {
	if ( '' !== $e['msgid'] && ( preg_match( $formal_re, $e['msgid'] ) || ( null !== $e['msgid_plural'] && preg_match( $formal_re, $e['msgid_plural'] ) ) ) ) { $formal_src[] = $e['msgid']; }
}
if ( $formal_src ) {
	$fail = 1;
	echo 'FAIL ' . count( $formal_src ) . " source string(s) use the formal address (Sie/Ihr); de_DE uses \"du\" (SET-PC-09)\n";
	foreach ( array_slice( $formal_src, 0, 10 ) as $s ) { echo '     - ' . mb_substr( $s, 0, 140 ) . "\n"; }
} else {
	echo "ok   source strings use the informal address only (SET-PC-09)\n";
}
foreach ( glob( $root . '/languages/pass-captain-*.po' ) as $po ) {
	$locale = preg_replace( '/^.*pass-captain-(.+)\.po$/', '$1', $po );
	$problems = array(); $fuzzy = 0; $untranslated = 0; $ids = array();
	foreach ( wpcap_po_parse( $po ) as $e ) {
		if ( '' === $e['msgid'] ) { continue; }
		$ids[ ( $e['msgctxt'] ?? '' ) . "\x04" . $e['msgid'] ] = true;
		if ( false !== strpos( $e['flags'], 'fuzzy' ) ) { ++$fuzzy; continue; }
		$strs = $e['msgstr'];
		if ( 'de_DE_formal' === $locale ) {
			// P5-01: an untranslated or unchanged entry shows the "du" source text in the formal locale.
			foreach ( array_filter( array( $e['msgid'], $e['msgid_plural'] ) ) as $i => $source ) {
				$str = (string) ( $strs[ $i ] ?? ( $strs[0] ?? '' ) );
				if ( ( '' === $str || $str === $source ) && ( preg_match( $informal_re, $source ) || wpcap_du_imperative( $source ) ) ) { $problems[] = "du form not translated in the formal translation: \"$source\""; break; }
				if ( '' !== $str && $str !== $source && wpcap_du_imperative( $str ) ) { $problems[] = "du imperative in the formal translation: \"$str\""; break; }
			}
		}
		if ( ! $strs || in_array( '', $strs, true ) ) { ++$untranslated; continue; }
		$want = wpcap_placeholders( $e['msgid'] );
		$want_plural = null !== $e['msgid_plural'] ? wpcap_placeholders( $e['msgid_plural'] ) : null;
		foreach ( $strs as $i => $str ) {
			$got = wpcap_placeholders( $str );
			// Only strings that go through sprintf (php-format) have placeholders; a "%" elsewhere is text.
			$ok_printf = false === strpos( $e['flags'], 'php-format' ) || $got['printf'] === $want['printf'] || ( $want_plural && $got['printf'] === $want_plural['printf'] )
				// Singular forms may drop a lone %d ("one ticket"), as gettext allows.
				|| ( $want_plural && array_values( array_diff( $want_plural['printf'], array( '%d' ) ) ) === $got['printf'] );
			if ( ! $ok_printf ) { $problems[] = "printf placeholders differ: \"{$e['msgid']}\" → \"$str\""; }
			if ( $got['braces'] !== $want['braces'] && ( ! $want_plural || $got['braces'] !== $want_plural['braces'] ) ) { $problems[] = "{placeholders} differ: \"{$e['msgid']}\" → \"$str\""; }
			if ( 'de_DE_formal' === $locale && preg_match( $informal_re, $str ) ) { $problems[] = "informal address in the formal translation: \"$str\""; }
			if ( $got['tags'] !== $want['tags'] && ( ! $want_plural || $got['tags'] !== $want_plural['tags'] ) ) { $problems[] = "HTML tags differ: \"{$e['msgid']}\" → \"$str\""; }
		}
	}
	$missing = array_diff_key( $pot_ids, $ids );
	$extra = array_diff_key( $ids, $pot_ids );
	if ( $missing ) { $problems[] = count( $missing ) . ' msgids of the .pot are missing (run msgmerge)'; }
	if ( $extra ) { $problems[] = count( $extra ) . ' msgids are not in the .pot (obsolete, run msgmerge)'; }
	if ( ! $allow_incomplete && ( $fuzzy || $untranslated ) ) { $problems[] = "$fuzzy fuzzy and $untranslated untranslated entries"; }
	$mo = substr( $po, 0, -3 ) . '.mo';
	$tmp = tempnam( sys_get_temp_dir(), 'mo' );
	passthru( 'php ' . escapeshellarg( $root . '/build/compile-mo.php' ) . ' ' . escapeshellarg( $po ) . ' ' . escapeshellarg( $tmp ) . ' >/dev/null', $rc );
	if ( 0 !== $rc || ! is_file( $mo ) || file_get_contents( $tmp ) !== file_get_contents( $mo ) ) { $problems[] = basename( $mo ) . ' is not compiled from the current .po (php build/compile-mo.php)'; }
	unlink( $tmp );
	if ( $problems ) {
		$fail = 1;
		echo "FAIL $locale: " . count( $problems ) . " problem(s)\n";
		foreach ( array_slice( $problems, 0, 25 ) as $p ) { echo "     - $p\n"; }
	} else {
		echo "ok   $locale: " . ( $fuzzy || $untranslated ? "$untranslated untranslated, $fuzzy fuzzy (allowed)" : 'complete' ) . ", placeholders and tags consistent, .mo up to date\n";
	}
}
exit( $fail );
