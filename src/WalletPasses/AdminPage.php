<?php
/** "Wallet" admin screen: configuration, status (certificate validity), test pass download, device log. */
namespace PassCaptain\WalletPasses;

use PassCaptain\Admin\Forms;
use PassCaptain\Audit;
use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class AdminPage {
	const SLUG = 'wpcap-wallet';
	const CAP = 'manage_options';
	const SECRETS = array( 'apple_pass_cert', 'apple_pass_key', 'apple_pass_key_password', 'apple_wwdr_cert', 'google_wallet_service_account' );

	/**
	 * Where a secret comes from: 'constant', 'env', 'settings' (encrypted store), 'undecryptable'
	 * (stored but unreadable with the configured key) or ''.
	 */
	public static function secret_source( $key ) {
		$source = \PassCaptain\Secrets::source( $key );
		return 'vault' === $source ? 'settings' : $source;
	}

	/** Apple push servers (production, sandbox): the only addresses that receive push tokens and the pass JWT. */
	const APNS_HOSTS = array( 'https://api.push.apple.com', 'https://api.sandbox.push.apple.com' );

	/** Pass colours and their defaults. */
	const COLORS = array( 'wallet_background_color' => '#1d2327', 'wallet_foreground_color' => '#ffffff', 'wallet_label_color' => '#c3c4c7' );

	/**
	 * Checks one Wallet setting like the Wallet page does; also the register's sanitizer for import and WP-CLI
	 * (SET-PC-P1-03). Empty colours and an empty push server fall back to the default.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Submitted value.
	 * @return string|\WP_Error
	 */
	public static function check_field( $key, $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		switch ( (string) $key ) {
			case 'wallet_apple_pass_type_id':
				if ( '' !== $value && ! preg_match( '/^pass\.[A-Za-z0-9.\-]+$/', $value ) ) {
					return Forms::error( 'wpcap_wallet_pass_type', __( 'Die Pass Type ID muss mit "pass." beginnen.', 'pass-captain' ) );
				}
				return $value;
			case 'wallet_apple_team_id':
				$value = strtoupper( $value );
				if ( '' !== $value && ! preg_match( '/^[A-Z0-9]{10}$/', $value ) ) {
					return Forms::error( 'wpcap_wallet_team', __( 'Die Team-ID besteht aus 10 Zeichen.', 'pass-captain' ) );
				}
				return $value;
			case 'wallet_google_issuer_id':
				if ( '' !== $value && ! ctype_digit( $value ) ) {
					return Forms::error( 'wpcap_wallet_issuer', __( 'Die Google-Aussteller-ID ist numerisch.', 'pass-captain' ) );
				}
				return $value;
			case 'wallet_google_logo_url':
				$url = esc_url_raw( $value );
				if ( '' !== $value && ( '' === $url || 0 !== stripos( $url, 'https://' ) ) ) {
					return Forms::error( 'wpcap_wallet_logo_url', __( 'Die Logo-Adresse für Google Wallet muss mit https:// beginnen.', 'pass-captain' ) );
				}
				return $url;
			case 'wallet_apns_host':
				$host = '' === $value ? self::APNS_HOSTS[0] : rtrim( strtolower( $value ), '/' );
				if ( ! in_array( $host, self::APNS_HOSTS, true ) ) {
					return Forms::error( 'wpcap_wallet_apns_host', __( '„Apple Push-Server“: Erlaubt sind nur https://api.push.apple.com (Produktion) und https://api.sandbox.push.apple.com (Sandbox).', 'pass-captain' ) );
				}
				return $host;
		}
		if ( isset( self::COLORS[ $key ] ) ) {
			$color = strtolower( $value );
			if ( '' === $color ) { return self::COLORS[ $key ]; }
			if ( ! preg_match( '/^#[0-9a-f]{6}$/', $color ) ) {
				return Forms::error( 'wpcap_wallet_color', __( 'Farben der Pässe bitte als Hex-Wert mit sechs Stellen angeben, z. B. #1e3a8a.', 'pass-captain' ) );
			}
			return $color;
		}
		return $value;
	}

	/** Validates and stores the form. */
	public static function save( array $in ) {
		if ( ! current_user_can( self::CAP ) ) { return Forms::forbidden(); }
		$values = array(
			'wallet_apple_enabled' => (int) Forms::flag( $in, 'wallet_apple_enabled' ),
			'wallet_google_enabled' => (int) Forms::flag( $in, 'wallet_google_enabled' ),
			'wallet_apple_delivery' => Forms::choice( $in, 'wallet_apple_delivery', array( 'attachment', 'link' ), 'attachment' ),
			'wallet_organization_name' => Forms::text( $in, 'wallet_organization_name', 64 ),
			'wallet_apple_icon_path' => Forms::text( $in, 'wallet_apple_icon_path', 500 ),
			'wallet_apple_logo_path' => Forms::text( $in, 'wallet_apple_logo_path', 500 ),
		);
		// SET-PC-P1-03: the same checks as import and WP-CLI (check_field(), register of Modules\Wallet).
		foreach ( array_merge( array( 'wallet_google_logo_url', 'wallet_apple_pass_type_id', 'wallet_apple_team_id', 'wallet_google_issuer_id', 'wallet_apns_host' ), array_keys( self::COLORS ) ) as $key ) {
			$checked = self::check_field( $key, Forms::text( $in, $key, 500 ) );
			if ( is_wp_error( $checked ) ) { return $checked; }
			$values[ $key ] = $checked;
		}
		foreach ( self::SECRETS as $key ) {
			if ( in_array( self::secret_source( $key ), array( 'constant', 'env' ), true ) ) { continue; }
			if ( Forms::flag( $in, $key . '_clear' ) ) { $values[ $key ] = ''; continue; }
			$value = trim( str_replace( "\r\n", "\n", (string) ( $in[ $key ] ?? '' ) ) );
			if ( '' !== $value ) { $values[ $key ] = \PassCaptain\Text::cut( $value, 20000 ); }
		}
		Settings::update( $values );
		Audit::record( 'wallet_settings_saved', 'settings', 0, array( 'apple' => $values['wallet_apple_enabled'], 'google' => $values['wallet_google_enabled'] ) );
		return array( 'saved' => true );
	}

	/** Configuration status for display. */
	public static function status() {
		$apple = Credentials::apple();
		$apple_material = is_wp_error( $apple ) && 'wpcap_wallet_apple_cert_expired' === $apple->get_error_code() ? Credentials::apple( false ) : $apple;
		$google = Credentials::google();
		$status = array(
			'extensions' => array(
				'openssl' => extension_loaded( 'openssl' ),
				'sodium' => function_exists( 'sodium_crypto_secretbox' ),
				'zip' => class_exists( '\ZipArchive' ),
				'gd' => function_exists( 'imagecreatetruecolor' ),
				'curl_http2' => function_exists( 'curl_version' ) && defined( 'CURL_VERSION_HTTP2' ) && ( curl_version()['features'] & CURL_VERSION_HTTP2 ),
			),
			'apple' => array( 'enabled' => (bool) Settings::get( 'wallet_apple_enabled' ), 'configured' => ( new AppleProvider() )->is_configured(), 'error' => is_wp_error( $apple ) ? \PassCaptain\Redact::text( $apple->get_error_message() ) : '', 'cert' => null, 'wwdr' => null ),
			'google' => array( 'enabled' => (bool) Settings::get( 'wallet_google_enabled' ), 'configured' => ( new GoogleProvider() )->is_configured(), 'error' => is_wp_error( $google ) ? \PassCaptain\Redact::text( $google->get_error_message() ) : '', 'account' => is_array( $google ) ? $google['client_email'] : '' ),
		);
		if ( is_array( $apple_material ) ) {
			$status['apple']['cert'] = Credentials::describe_cert( $apple_material['cert'] );
			$status['apple']['wwdr'] = Credentials::describe_cert( $apple_material['wwdr'] );
			$uid = (string) ( $status['apple']['cert']['uid'] ?? '' );
			if ( '' !== $uid && $uid !== Settings::get( 'wallet_apple_pass_type_id' ) ) {
				/* translators: %s: pass type id from the certificate */
				$status['apple']['error'] = sprintf( __( 'Das Zertifikat gehört zur Pass Type ID %s.', 'pass-captain' ), $uid );
			}
		}
		return $status;
	}

	/** Sample pass with placeholder data (no web service, so it never updates). */
	public static function test_pass() {
		if ( ! current_user_can( self::CAP ) ) { return Forms::forbidden(); }
		$credentials = Credentials::apple();
		if ( is_wp_error( $credentials ) ) { return $credentials; }
		$provider = new AppleProvider();
		$ticket = array(
			'ticket_id' => 0, 'public_id' => 'test-' . bin2hex( random_bytes( 8 ) ), 'event_name' => __( 'Testveranstaltung', 'pass-captain' ), 'ticket_name' => __( 'Standard', 'pass-captain' ),
			'starts_at' => gmdate( 'Y-m-d H:i:s', \PassCaptain\Clock::now() + 7 * DAY_IN_SECONDS ), 'ends_at' => null, 'timezone' => function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC', 'location' => __( 'Testort', 'pass-captain' ),
			'seat' => '', 'attendee_name' => '', 'voided' => false, 'code' => 'TEST-' . bin2hex( random_bytes( 6 ) ), 'auth_token' => null, 'occurrence_status' => 'scheduled', 'event_status' => 'published',
		);
		try {
			return $provider->bundle( $provider->pass_json( $ticket ), $credentials );
		} catch ( \Throwable $e ) {
			return Forms::error( 'wpcap_wallet_test_pass', __( 'Der Test-Pass konnte nicht signiert werden.', 'pass-captain' ) . ' (' . \PassCaptain\Redact::text( $e->getMessage() ) . ')', 500 );
		}
	}

	/**
	 * Passes for tickets issued before the module was switched on (Service::backfill()): first batch now,
	 * the rest through the job queue. Audited; no mail to buyers.
	 *
	 * @return array{queued:int,skipped:int,more:bool,last_id:int}|\WP_Error
	 */
	public static function backfill() {
		if ( ! current_user_can( self::CAP ) ) { return Forms::forbidden(); }
		$result = Service::backfill();
		if ( is_wp_error( $result ) ) { return $result; }
		Audit::record( 'wallet_backfill_started', 'settings', 0, array( 'queued' => $result['queued'], 'skipped' => $result['skipped'], 'more' => (int) $result['more'] ) );
		return $result;
	}

	/** Notice text for a backfill result. */
	public static function backfill_message( array $result ) {
		/* translators: %d: number of tickets */
		$text = sprintf( _n( 'Wallet-Pässe für %d bestehendes Ticket werden erzeugt.', 'Wallet-Pässe für %d bestehende Tickets werden erzeugt.', (int) $result['queued'], 'pass-captain' ), (int) $result['queued'] );
		if ( ! empty( $result['more'] ) ) { $text .= ' ' . __( 'Weitere Tickets folgen im Hintergrund.', 'pass-captain' ); }
		if ( ! empty( $result['skipped'] ) ) {
			/* translators: %d: number of tickets */
			$text .= ' ' . sprintf( _n( '%d Ticket übersprungen: sein gespeicherter Code ist nicht lesbar.', '%d Tickets übersprungen: ihr gespeicherter Code ist nicht lesbar.', (int) $result['skipped'], 'pass-captain' ), (int) $result['skipped'] );
		}
		return $text;
	}

	public static function handle_backfill() {
		Forms::verify( 'wpcap_wallet_backfill' );
		$result = self::backfill();
		Forms::finish( $result, is_wp_error( $result ) ? '' : self::backfill_message( $result ), Forms::page_url( self::SLUG ) );
	}

	public static function handle_save() {
		Forms::verify( 'wpcap_wallet_save' );
		Forms::finish( self::save( Forms::post() ), __( 'Wallet-Einstellungen gespeichert.', 'pass-captain' ), Forms::page_url( self::SLUG ) );
	}

	public static function handle_test_pass() {
		Forms::verify( 'wpcap_wallet_test_pass' );
		$bytes = self::test_pass();
		if ( is_wp_error( $bytes ) ) { Forms::finish( $bytes, '', Forms::page_url( self::SLUG ) ); }
		nocache_headers();
		header( 'Content-Type: application/vnd.apple.pkpass' );
		header( 'Content-Disposition: attachment; filename="test.pkpass"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput -- binary pkpass.
		\PassCaptain\Http::end();
	}

	private static function yes_no( $flag ) {
		return $flag ? '<span style="color:#007017">' . esc_html__( 'ja', 'pass-captain' ) . '</span>' : '<span style="color:#b32d2e">' . esc_html__( 'nein', 'pass-captain' ) . '</span>';
	}

	private static function cert_row( $label, $cert ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td>';
		if ( ! $cert ) { echo '—'; } else {
			$expired = $cert['valid_to'] < \PassCaptain\Clock::real();
			$soon = ! $expired && $cert['valid_to'] < \PassCaptain\Clock::real() + Credentials::EXPIRY_WARNING_DAYS * DAY_IN_SECONDS;
			echo esc_html( $cert['subject'] ) . '<br>' . esc_html( sprintf( /* translators: 1: from date, 2: to date */ __( 'gültig von %1$s bis %2$s', 'pass-captain' ), wp_date( \PassCaptain\Frontend\Format::date_format(), (int) $cert['valid_from'], new \DateTimeZone( 'UTC' ) ), wp_date( \PassCaptain\Frontend\Format::date_format(), (int) $cert['valid_to'], new \DateTimeZone( 'UTC' ) ) ) );
			if ( $expired || $soon ) { echo ' <strong style="color:#b32d2e">' . esc_html( $expired ? __( 'abgelaufen', 'pass-captain' ) : __( 'läuft bald ab', 'pass-captain' ) ) . '</strong>'; }
		}
		echo '</td></tr>';
	}

	private static function text_row( $key, $label, $value, $help = '' ) {
		echo '<tr><th><label for="wpcap-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input class="regular-text" id="wpcap-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">' . ( $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</td></tr>';
	}

	private static function secret_row( $key, $label ) {
		echo '<tr><th><label for="wpcap-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		\PassCaptain\Secrets::render_field( $key, 'wpcap-' . $key, $key . '_clear', true );
		echo '</td></tr>';
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		$s = Settings::all();
		$status = self::status();
		echo '<div class="wrap wpcap-admin"><h1>' . esc_html__( 'Wallet', 'pass-captain' ) . '</h1>';
		Forms::render_notices();
		echo '<h2>' . esc_html__( 'Status', 'pass-captain' ) . '</h2><table class="widefat striped" style="max-width:900px"><tbody>';
		foreach ( $status['extensions'] as $ext => $ok ) { echo '<tr><th>' . esc_html( $ext ) . '</th><td>' . self::yes_no( $ok ) . '</td></tr>'; } // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in yes_no.
		echo '<tr><th>' . esc_html__( 'Apple Wallet einsatzbereit', 'pass-captain' ) . '</th><td>' . self::yes_no( $status['apple']['configured'] ) . ( $status['apple']['error'] ? ' ' . esc_html( $status['apple']['error'] ) : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::cert_row( __( 'Pass-Type-ID-Zertifikat', 'pass-captain' ), $status['apple']['cert'] );
		self::cert_row( __( 'Apple WWDR-Zertifikat', 'pass-captain' ), $status['apple']['wwdr'] );
		$key_label = 'constant' === Store::key_source() ? __( 'eigene Konstante WPCAP_WALLET_ENCRYPTION_KEY', 'pass-captain' ) : __( 'aus den WordPress-Salts abgeleitet – bei neuen Salts nicht mehr lesbar; empfohlen: WPCAP_WALLET_ENCRYPTION_KEY', 'pass-captain' );
		echo '<tr><th>' . esc_html__( 'Schlüssel für Ticketcodes', 'pass-captain' ) . '</th><td>' . esc_html( $key_label ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Web-Service-URL', 'pass-captain' ) . '</th><td><code>' . esc_html( AppleProvider::web_service_url() ) . '</code></td></tr>';
		echo '<tr><th>' . esc_html__( 'Google Wallet einsatzbereit', 'pass-captain' ) . '</th><td>' . self::yes_no( $status['google']['configured'] ) . ( $status['google']['error'] ? ' ' . esc_html( $status['google']['error'] ) : '' ) . ( $status['google']['account'] ? ' <code>' . esc_html( $status['google']['account'] ) . '</code>' : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</tbody></table>';
		if ( is_array( Credentials::apple() ) ) {
			Forms::open_form( 'wpcap_wallet_test_pass' );
			echo '<p><button class="button">' . esc_html__( 'Test-Pass herunterladen', 'pass-captain' ) . '</button></p></form>';
		}
		if ( $status['apple']['configured'] || $status['google']['configured'] ) {
			echo '<h2>' . esc_html__( 'Bestehende Tickets', 'pass-captain' ) . '</h2>';
			echo '<p>' . esc_html__( 'Tickets, die vor dem Einschalten von Wallet ausgestellt wurden, erhalten ihre Pässe mit dem bisherigen Code; das Ticket bleibt gültig. Die Pässe erscheinen im Bestellportal, es wird keine E-Mail versendet.', 'pass-captain' ) . '</p>';
			$without = Service::backfill_without_code();
			if ( $without ) {
				/* translators: %d: number of tickets */
				echo '<p class="description">' . esc_html( sprintf( _n( '%d Ticket hat keinen gespeicherten Code und erhält einen Pass erst mit „Tickets erneut senden“ (neuer Code).', '%d Tickets haben keinen gespeicherten Code und erhalten einen Pass erst mit „Tickets erneut senden“ (neuer Code).', $without, 'pass-captain' ), $without ) ) . '</p>';
			}
			Forms::open_form( 'wpcap_wallet_backfill' );
			echo '<p><button class="button">' . esc_html__( 'Pässe für bestehende Tickets erzeugen', 'pass-captain' ) . '</button></p></form>';
		}
		Forms::open_form( 'wpcap_wallet_save' );
		echo '<h2>' . esc_html__( 'Allgemein', 'pass-captain' ) . '</h2><table class="form-table"><tbody>';
		self::text_row( 'wallet_organization_name', __( 'Organisation auf dem Pass', 'pass-captain' ), $s['wallet_organization_name'], __( 'Leer: Name der Website.', 'pass-captain' ) );
		self::text_row( 'wallet_background_color', __( 'Hintergrundfarbe', 'pass-captain' ), $s['wallet_background_color'] );
		self::text_row( 'wallet_foreground_color', __( 'Textfarbe', 'pass-captain' ), $s['wallet_foreground_color'] );
		self::text_row( 'wallet_label_color', __( 'Beschriftungsfarbe', 'pass-captain' ), $s['wallet_label_color'] );
		echo '</tbody></table><h2>' . esc_html__( 'Apple Wallet', 'pass-captain' ) . '</h2><table class="form-table"><tbody>';
		echo '<tr><th>' . esc_html__( 'Aktiv', 'pass-captain' ) . '</th><td><label><input type="checkbox" name="wallet_apple_enabled" value="1"' . checked( (int) $s['wallet_apple_enabled'], 1, false ) . '> ' . esc_html__( '.pkpass für neue Tickets erzeugen', 'pass-captain' ) . '</label></td></tr>';
		self::text_row( 'wallet_apple_pass_type_id', __( 'Pass Type ID', 'pass-captain' ), $s['wallet_apple_pass_type_id'], 'pass.com.example.tickets' );
		self::text_row( 'wallet_apple_team_id', __( 'Team-ID', 'pass-captain' ), $s['wallet_apple_team_id'] );
		echo '<tr><th><label for="wpcap-wallet-apple-delivery">' . esc_html__( 'Versand', 'pass-captain' ) . '</label></th><td>';
		Forms::select( 'wallet_apple_delivery', array( 'attachment' => __( 'Als Anhang (.pkpass)', 'pass-captain' ), 'link' => __( 'Als Download-Link', 'pass-captain' ) ), $s['wallet_apple_delivery'], 'wpcap-wallet-apple-delivery' );
		echo '</td></tr><tr><th><label for="wpcap-wallet-apns-host">' . esc_html__( 'APNs', 'pass-captain' ) . '</label></th><td>';
		Forms::select( 'wallet_apns_host', array( 'https://api.push.apple.com' => __( 'Produktion', 'pass-captain' ), 'https://api.sandbox.push.apple.com' => __( 'Sandbox', 'pass-captain' ) ), $s['wallet_apns_host'], 'wpcap-wallet-apns-host' );
		echo '</td></tr>';
		self::text_row( 'wallet_apple_icon_path', __( 'Eigenes Icon (PNG-Pfad, 29×29)', 'pass-captain' ), $s['wallet_apple_icon_path'], __( 'Optional; …@2x.png daneben wird mitverwendet. Ohne Angabe wird ein Icon erzeugt.', 'pass-captain' ) );
		self::text_row( 'wallet_apple_logo_path', __( 'Eigenes Logo (PNG-Pfad, max. 160×50)', 'pass-captain' ), $s['wallet_apple_logo_path'], __( 'Optional. Ohne Logo zeigt Wallet nur den Namen des Veranstalters.', 'pass-captain' ) );
		self::secret_row( 'apple_pass_cert', __( 'Pass-Type-ID-Zertifikat (PEM oder .p12)', 'pass-captain' ) );
		self::secret_row( 'apple_pass_key', __( 'Privater Schlüssel (PEM)', 'pass-captain' ) );
		self::secret_row( 'apple_pass_key_password', __( 'Schlüssel-Passwort', 'pass-captain' ) );
		self::secret_row( 'apple_wwdr_cert', __( 'Apple WWDR-Zwischenzertifikat (PEM)', 'pass-captain' ) );
		echo '</tbody></table><h2>' . esc_html__( 'Google Wallet', 'pass-captain' ) . '</h2><table class="form-table"><tbody>';
		echo '<tr><th>' . esc_html__( 'Aktiv', 'pass-captain' ) . '</th><td><label><input type="checkbox" name="wallet_google_enabled" value="1"' . checked( (int) $s['wallet_google_enabled'], 1, false ) . '> ' . esc_html__( '„In Google Wallet speichern“-Link versenden', 'pass-captain' ) . '</label></td></tr>';
		self::text_row( 'wallet_google_issuer_id', __( 'Aussteller-ID (Issuer ID)', 'pass-captain' ), $s['wallet_google_issuer_id'] );
		self::text_row( 'wallet_google_logo_url', __( 'Logo (öffentliche HTTPS-Adresse)', 'pass-captain' ), (string) ( $s['wallet_google_logo_url'] ?? '' ), __( 'Optional; quadratisch, mindestens 660×660 Pixel. Ohne Angabe wird das Logo des E-Mail-Layouts bzw. das Website-Icon verwendet.', 'pass-captain' ) );
		self::secret_row( 'google_wallet_service_account', __( 'Servicekonto-Schlüssel (JSON)', 'pass-captain' ) );
		echo '</tbody></table>';
		submit_button( __( 'Speichern', 'pass-captain' ) );
		echo '</form>';
		$logs = array(
			Service::LOG_OPTION => __( 'Protokoll', 'pass-captain' ),
			Service::DEVICE_LOG_OPTION => __( 'Meldungen von Geräten (ungeprüft)', 'pass-captain' ),
		);
		foreach ( $logs as $option => $title ) {
			$log = get_option( $option, array() );
			if ( ! is_array( $log ) || ! $log ) { continue; }
			echo '<h2>' . esc_html( $title ) . '</h2><table class="widefat striped" style="max-width:900px"><tbody>';
			foreach ( array_reverse( $log ) as $entry ) {
				echo '<tr><td>' . esc_html( (string) wp_date( \PassCaptain\Frontend\Format::datetime_format(), (int) $entry['time'], new \DateTimeZone( 'UTC' ) ) ) . ' UTC</td><td>' . esc_html( $entry['code'] ) . '</td><td>' . esc_html( $entry['message'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
