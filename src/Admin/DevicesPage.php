<?php
/**
 * Scanner devices for the mobile app: create a one-time pairing QR, list and revoke devices.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Admin;

use PassCaptain\Admission\Areas;
use PassCaptain\Mobile\Devices;
use PassCaptain\QrCode;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class DevicesPage {
	const SLUG = 'wpcap-devices';
	const CAP = 'wpcap_checkin';

	/** Transient key holding the freshly created pairing (shown once). */

	/** Creates a pairing for the current user. */
	public static function create_pairing( array $in ) {
		$events = isset( $in['event_ids'] ) && is_array( $in['event_ids'] ) ? $in['event_ids'] : array();
		$result = Devices::create_pairing( $events, Forms::text( $in, 'label', 190 ), Forms::int( $in, 'hours' ), Forms::int( $in, 'area_id' ) );
		if ( ! is_wp_error( $result ) ) {
			\PassCaptain\Security\OneTimeSecret::put( 'pairing', $result, Devices::PAIRING_MINUTES * MINUTE_IN_SECONDS ); // A507
		}
		return $result;
	}

	public static function revoke_device( array $in ) {
		return Devices::revoke( Forms::int( $in, 'device_id' ) );
	}

	public static function handle_create_pairing() {
		$in = Forms::post();
		Forms::verify( 'wpcap_create_pairing' );
		Forms::finish( self::create_pairing( $in ), __( 'Kopplungscode erstellt. Jetzt mit der App scannen.', 'pass-captain' ), Forms::page_url( self::SLUG ) );
	}

	public static function handle_revoke_device() {
		$in = Forms::post();
		Forms::verify( 'wpcap_revoke_device_' . Forms::int( $in, 'device_id' ) );
		Forms::finish( self::revoke_device( $in ), __( 'Gerät widerrufen.', 'pass-captain' ), Forms::page_url( self::SLUG ) );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		global $wpdb;
		$scope = Queries::event_ids_for( array( self::CAP ) );
		$where = "status='published'" . Queries::scope_sql( $scope, 'event_id' );
		$events = $wpdb->get_results( $wpdb->prepare( "SELECT event_id,name FROM %i WHERE {$where} ORDER BY name LIMIT 200", $wpdb->prefix . 'wpcap_events' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where: literal condition and integer scope.
		$pairing = \PassCaptain\Security\OneTimeSecret::take( 'pairing' );
		$devices = Devices::list_for_current_user();
		$names = array();
		foreach ( $events as $event ) { $names[ (int) $event->event_id ] = $event->name; }
		$max = max( 1, (int) \PassCaptain\Settings::get( 'device_max_hours' ) );
		$areas = Areas::selectable( null === $scope ? null : $scope );
		$status = Areas::device_status( array_map( static function ( $d ) { return (int) $d->device_id; }, $devices ) );
		$packages = self::package_status( $devices );
		?>
		<div class="wrap wpcap-admin">
		<h1><?php esc_html_e( 'Scanner-Geräte', 'pass-captain' ); ?></h1>
		<?php Forms::render_notices(); ?>
		<p><?php esc_html_e( 'Koppelt eine Scanner-App mit deinem Konto. Das Gerät erhält einen persönlichen, ablaufenden Zugang nur für die gewählten Events und kann jederzeit widerrufen werden.', 'pass-captain' ); ?></p>
		<?php if ( is_array( $pairing ) ) : $qr = QrCode::data_uri( $pairing['qr_payload'] ); ?>
			<div class="notice notice-success inline"><p><strong><?php esc_html_e( 'Kopplungscode (nur einmal gültig):', 'pass-captain' ); ?></strong> <code><?php echo esc_html( implode( '-', str_split( $pairing['code'], 4 ) ) ); ?></code><br><?php echo esc_html( sprintf( /* translators: %s: time */ __( 'Gültig bis %s.', 'pass-captain' ), Forms::datetime( $pairing['expires_at'], wp_timezone_string() ) ) ); ?></p>
			<?php if ( $qr ) : ?><p><img src="<?php echo esc_attr( $qr ); ?>" width="220" height="220" alt="<?php esc_attr_e( 'Kopplungs-QR-Code', 'pass-captain' ); ?>"></p><?php else : ?><p><?php esc_html_e( 'QR-Bibliothek nicht installiert – den Code in der App manuell eingeben.', 'pass-captain' ); ?></p><?php endif; ?>
			<?php if ( ! empty( $pairing['pwa_url'] ) && \PassCaptain\Modules::enabled( \PassCaptain\Modules\OfflineScanner::class ) ) : $pwa_qr = QrCode::data_uri( $pairing['pwa_url'] ); // A597: open and pair the offline scanner with one scan. ?>
				<p><strong><?php esc_html_e( 'Offline-Scanner (Web-App) direkt koppeln:', 'pass-captain' ); ?></strong> <?php esc_html_e( 'Mit der Kamera des Aushilfs-Smartphones scannen – die Web-App öffnet sich und wird sofort gekoppelt.', 'pass-captain' ); ?></p>
				<?php if ( $pwa_qr ) : ?><p><img src="<?php echo esc_attr( $pwa_qr ); ?>" width="220" height="220" alt="<?php esc_attr_e( 'QR-Code: Offline-Scanner öffnen und koppeln', 'pass-captain' ); ?>"></p><?php endif; ?>
				<p><a href="<?php echo esc_url( $pairing['pwa_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Offline-Scanner auf diesem Gerät öffnen und koppeln', 'pass-captain' ); ?></a></p>
			<?php endif; ?></div>
			
		<?php endif; ?>
		<h2><?php esc_html_e( 'Neues Gerät koppeln', 'pass-captain' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpcap_create_pairing"><?php wp_nonce_field( 'wpcap_create_pairing' ); ?>
			<fieldset><legend><?php esc_html_e( 'Events', 'pass-captain' ); ?></legend>
				<?php foreach ( $events as $event ) : ?><label style="display:block"><input type="checkbox" name="event_ids[]" value="<?php echo esc_attr( $event->event_id ); ?>"> <?php echo esc_html( $event->name ); ?></label><?php endforeach; ?>
				<?php if ( ! $events ) : ?><p><?php esc_html_e( 'Keine veröffentlichten Events mit Einlassberechtigung.', 'pass-captain' ); ?></p><?php endif; ?>
			</fieldset>
			<?php if ( $areas ) : ?><p><label><?php esc_html_e( 'Einlassbereich', 'pass-captain' ); ?> <select name="area_id"><option value="0"><?php esc_html_e( 'Kein fester Bereich', 'pass-captain' ); ?></option><?php foreach ( $areas as $area ) : ?><option value="<?php echo esc_attr( $area->area_id ); ?>"><?php echo esc_html( $area->event_name . ' – ' . $area->name ); ?></option><?php endforeach; ?></select></label></p><?php endif; ?>
			<p><label><?php esc_html_e( 'Gerätename', 'pass-captain' ); ?> <input type="text" name="label" maxlength="190" placeholder="<?php esc_attr_e( 'z. B. Einlass Nord', 'pass-captain' ); ?>"></label>
			<label><?php esc_html_e( 'Gültig (Stunden)', 'pass-captain' ); ?> <input type="number" name="hours" min="1" max="<?php echo esc_attr( $max ); ?>" value="<?php echo esc_attr( $max ); ?>"></label></p>
			<?php submit_button( __( 'Kopplungs-QR erstellen', 'pass-captain' ), 'primary', 'submit', false ); ?>
		</form>
		<h2><?php esc_html_e( 'Gekoppelte Geräte', 'pass-captain' ); ?></h2>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Gerät', 'pass-captain' ); ?></th><th><?php esc_html_e( 'Person', 'pass-captain' ); ?></th><th><?php esc_html_e( 'Events', 'pass-captain' ); ?></th><th><?php esc_html_e( 'Bereich', 'pass-captain' ); ?></th><th><?php esc_html_e( 'Zuletzt aktiv', 'pass-captain' ); ?></th><th><?php esc_html_e( 'Letzte Synchronisierung', 'pass-captain' ); ?></th><th><?php esc_html_e( 'Offene Konflikte', 'pass-captain' ); ?></th><th><?php esc_html_e( 'Offline-Paket', 'pass-captain' ); ?></th><th><?php esc_html_e( 'Status', 'pass-captain' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Aktionen', 'pass-captain' ); ?></span></th></tr></thead><tbody>
		<?php foreach ( $devices as $device ) :
			$active = ! $device->revoked_at && ( ! $device->expires_at || $device->expires_at > \PassCaptain\Clock::mysql() );
			$sync = $status[ (int) $device->device_id ];
			$event_names = array_map( static function ( $id ) use ( $names ) { return $names[ $id ] ?? '#' . $id; }, Devices::event_ids( $device ) );
			?>
			<tr><td><?php echo esc_html( ( $device->label ?: __( 'Ohne Namen', 'pass-captain' ) ) . ( $device->platform ? ' · ' . $device->platform : '' ) . ( $device->app_version ? ' ' . $device->app_version : '' ) ); ?></td><td><?php echo esc_html( $device->display_name ); ?></td><td><?php echo esc_html( implode( ', ', $event_names ) ); ?></td><td><?php echo esc_html( $sync['area_name'] ?: '—' ); ?></td><td><?php echo esc_html( $device->last_seen_at ? Forms::datetime( $device->last_seen_at, wp_timezone_string() ) : '—' ); ?></td><td><?php echo esc_html( $sync['last_sync_at'] ? Forms::datetime( $sync['last_sync_at'], wp_timezone_string() ) . ' (' . sprintf( /* translators: %d: number of scans */ _n( '%d Scan', '%d Scans', $sync['last_sync_scans'], 'pass-captain' ), $sync['last_sync_scans'] ) . ')' : '—' ); ?></td><td><?php if ( $sync['open_conflicts'] ) : ?><a href="<?php echo esc_url( Forms::page_url( \PassCaptain\Admission\ConflictsPage::SLUG ) ); ?>"><span class="awaiting-mod"><?php echo esc_html( (string) $sync['open_conflicts'] ); ?></span></a><?php else : ?>0<?php endif; ?></td><td><?php echo esc_html( self::package_label( $packages[ (int) $device->device_id ] ?? null ) ); ?></td><td><?php echo esc_html( $device->revoked_at ? __( 'widerrufen', 'pass-captain' ) : ( $active ? ( $device->expires_at ? sprintf( /* translators: %s: date and time */ __( 'aktiv bis %s', 'pass-captain' ), Forms::datetime( $device->expires_at, wp_timezone_string() ) ) : __( 'aktiv', 'pass-captain' ) ) : __( 'abgelaufen', 'pass-captain' ) ) ); ?></td><td><?php if ( $active ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="wpcap_revoke_device"><input type="hidden" name="device_id" value="<?php echo esc_attr( $device->device_id ); ?>"><?php wp_nonce_field( 'wpcap_revoke_device_' . $device->device_id ); ?><button class="button"><?php esc_html_e( 'Widerrufen', 'pass-captain' ); ?></button></form><?php endif; ?></td></tr>
		<?php endforeach; ?>
		<?php if ( ! $devices ) : ?><tr><td colspan="10"><?php esc_html_e( 'Noch keine Geräte gekoppelt.', 'pass-captain' ); ?></td></tr><?php endif; ?>
		</tbody></table>
		<p><?php echo esc_html( __( 'API-Basis für Apps:', 'pass-captain' ) . ' ' . rest_url( 'pass-captain/v1/app/' ) ); ?></p>
		<?php self::render_web_scanners(); ?>
		</div>
		<?php
	}

	/** A688: offline package state of the listed devices (empty without the offline scanner module). */
	public static function package_status( array $devices ) {
		if ( ! class_exists( \PassCaptain\OfflineScanner\Assignments::class ) || ! \PassCaptain\Modules::enabled( \PassCaptain\Modules\OfflineScanner::class ) || ! \PassCaptain\Privacy::has_table( 'wpcap_offline_assignments' ) ) { return array(); }
		return \PassCaptain\OfflineScanner\Assignments::package_status( array_map( static function ( $d ) { return (int) $d->device_id; }, $devices ) );
	}

	/** A688: text of the offline package column ("gültig bis …", "abgelaufen am …", "kein Paket geladen", "—"). */
	public static function package_label( $status ) {
		if ( ! is_array( $status ) || ! $status['assignments'] ) { return '—'; }
		if ( '' !== $status['valid_until'] ) {
			/* translators: %s: date and time */
			return sprintf( __( 'gültig bis %s', 'pass-captain' ), Forms::datetime( $status['valid_until'], wp_timezone_string() ) );
		}
		if ( $status['all_expired'] ) {
			/* translators: %s: date and time */
			return sprintf( __( 'abgelaufen am %s – vor dem Einsatz neu laden', 'pass-captain' ), Forms::datetime( $status['expired_at'], wp_timezone_string() ) );
		}
		return __( 'kein Paket geladen', 'pass-captain' );
	}

	/**
	 * Scanning without the native app (A292): the web scanner shortcode (an existing page is
	 * linked) and the installable offline scanner (PWA) when its module is on.
	 */
	public static function render_web_scanners() {
		$pages = GettingStarted::frontend_pages();
		echo '<h2 id="wpcap-web-scanner">' . esc_html__( 'Ohne App scannen', 'pass-captain' ) . '</h2>';
		echo '<ul class="ul-disc">';
		echo '<li><strong>' . esc_html__( 'Web-Scanner:', 'pass-captain' ) . '</strong> ';
		/* translators: %s: shortcode */
		echo esc_html( sprintf( __( 'Shortcode %s auf einer Seite einfügen. Die Seite funktioniert im Browser jedes Smartphones (Kamera oder Code-Eingabe) und nur für angemeldete Personen mit Einlassberechtigung.', 'pass-captain' ), '[wpcap_scanner]' ) );
		if ( $pages['scanner_page_id'] ) {
			echo ' <a href="' . esc_url( (string) get_permalink( $pages['scanner_page_id'] ) ) . '">' . esc_html__( 'Scanner-Seite öffnen', 'pass-captain' ) . '</a>';
		}
		echo '</li>';
		if ( class_exists( \PassCaptain\OfflineScanner\AdminPage::class ) && \PassCaptain\Modules::enabled( \PassCaptain\Modules\OfflineScanner::class ) ) {
			echo '<li><strong>' . esc_html__( 'Offline-Scanner (Web-App):', 'pass-captain' ) . '</strong> ' . esc_html__( 'Installierbare Web-App, die auch ohne Verbindung prüft. Das Gerät wird hier gekoppelt; Freigabe je Event unter „Offline-Scanner“.', 'pass-captain' );
			echo ' <a href="' . esc_url( \PassCaptain\OfflineScanner\AdminPage::app_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Offline-Scanner öffnen', 'pass-captain' ) . '</a>';
			if ( current_user_can( \PassCaptain\OfflineScanner\AdminPage::CAP ) ) {
				echo ' · <a href="' . esc_url( Forms::page_url( \PassCaptain\OfflineScanner\AdminPage::SLUG ) ) . '">' . esc_html__( 'Offline-Scanner einrichten', 'pass-captain' ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}
}
