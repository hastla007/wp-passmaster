<?php
/** Admin screen "Kasse" and its admin-post handlers. */
namespace PassCaptain\BoxOffice;

use PassCaptain\Admin\Forms;
use PassCaptain\Audit;
use PassCaptain\Admin\Queries;
use PassCaptain\Orders;
use PassCaptain\Printing\Templates;
use PassCaptain\Reports\Scope;
use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Page {
	const SLUG = 'wpcap-boxoffice';

	/** Whether the current user may see a sale (receipt): cashier of the sale, order managers in scope or finance. */
	public static function can_view_sale( $sale ) {
		if ( ! $sale ) { return false; }
		if ( current_user_can( 'manage_options' ) || ( current_user_can( 'wpcap_view_finance' ) && \PassCaptain\Access::order_in_scope( $sale->order_id ) ) ) { return true; }
		if ( (int) $sale->cashier_id === get_current_user_id() && current_user_can( Service::CAP ) ) { return true; }
		return Scope::can_order( $sale->order_id, Service::CAP );
	}

	/**
	 * Ticket PDF for a sale. New codes are issued for the valid tickets (only hashes are stored), so
	 * codes sent by e-mail before become invalid.
	 *
	 * @return array{pdf:string,filename:string}|\WP_Error
	 */
	public static function tickets_pdf( $sale_id ) {
		$sale = Service::sale( $sale_id );
		if ( ! $sale || ! Scope::can_order( $sale->order_id, Service::CAP ) ) { return Forms::forbidden(); }
		if ( 'completed' !== $sale->status ) { return Forms::error( 'wpcap_pos_voided', __( 'Für stornierte Verkäufe werden keine Tickets gedruckt.', 'pass-captain' ), 409 ); }
		$tickets = array_values( array_filter( Orders::tickets_for_order( $sale->order_id ), static function ( $t ) { return 'valid' === $t->status; } ) );
		$tokens = Templates::rotate_codes( array_map( static function ( $t ) { return (int) $t->ticket_id; }, $tickets ), 'pos_print' );
		global $wpdb;
		$items = array();
		foreach ( $tickets as $t ) {
			$t->attendee_name = (string) $wpdb->get_var( $wpdb->prepare( "SELECT attendee_name FROM {$wpdb->prefix}wpcap_ticket_assignments WHERE ticket_id=%d", $t->ticket_id ) );
			$items[] = Templates::values( $t, $tokens[ (int) $t->ticket_id ] ?? '' );
		}
		$event_id = Scope::occurrence_event( (int) $sale->occurrence_id );
		return array( 'pdf' => Templates::render( 'ticket', $items, Templates::body_for_event( $event_id, 'ticket' ) ), 'filename' => 'tickets-' . $sale->receipt_number . '.pdf' );
	}

	/** Tabs of the box office screen (registers only for administrators). */
	public static function tabs() {
		$tabs = array(
			'sale' => __( 'Verkauf', 'pass-captain' ),
			'shift' => __( 'Schicht', 'pass-captain' ),
			'shifts' => __( 'Schichten & Z-Berichte', 'pass-captain' ),
		);
		if ( Registers::can_manage() ) { $tabs['registers'] = __( 'Kassen', 'pass-captain' ); }
		return $tabs;
	}

	public static function render() {
		if ( ! current_user_can( Service::CAP ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		$tabs = self::tabs();
		$tab = Forms::query_arg( 'tab', 'sale' );
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'sale';
		echo '<div class="wrap wpcap-admin wpcap-pos"><h1>' . esc_html__( 'Kasse', 'pass-captain' ) . '</h1>';
		self::render_fiscal_notice();
		Forms::render_notices();
		ShiftPage::render_open_payouts_notice();
		self::enqueue_offline_guard();
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Kassenbereiche', 'pass-captain' ) . '">';
		foreach ( $tabs as $key => $label ) {
			echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '" href="' . esc_url( ShiftPage::url( $key ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'shift' === $tab ) { ShiftPage::render_shift(); echo '</div>'; return; }
		if ( 'shifts' === $tab ) { ShiftPage::render_shifts(); echo '</div>'; return; }
		if ( 'registers' === $tab ) {
			ShiftPage::render_registers();
			if ( current_user_can( 'manage_options' ) ) { self::render_admin_settings(); }
			echo '</div>';
			return;
		}
		$session = Service::open_session_for( get_current_user_id() );
		$device_state = self::device_state_for_request();
		$last = absint( $_GET['sale'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $device_state && 'succeeded' === $device_state['status'] ) { $last = (int) $device_state['sale_id']; }
		$last_sale = $last ? Service::sale( $last ) : null;
		if ( $last_sale && Service::is_booked( $last_sale ) && self::can_view_sale( $last_sale ) ) {
			$receipt = add_query_arg( array( 'action' => 'wpcap_pos_receipt', 'sale_id' => $last ), admin_url( 'admin-post.php' ) );
			echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( /* translators: 1: receipt number, 2: amount */ __( 'Verkauf gebucht: Beleg %1$s über %2$s.', 'pass-captain' ), $last_sale->receipt_number, Scope::money( $last_sale->total_minor, $last_sale->currency ) ) ) . ' <a class="button" target="_blank" href="' . esc_url( $receipt ) . '">' . esc_html__( 'Beleg drucken', 'pass-captain' ) . '</a> ';
			Forms::open_form( 'wpcap_pos_tickets', 'wpcap_pos_tickets_' . $last, 'target="_blank" style="display:inline"' );
			Forms::hidden( 'sale_id', $last );
			echo '<button class="button">' . esc_html__( 'Tickets drucken (PDF)', 'pass-captain' ) . '</button></form></p></div>';
		}
		if ( $device_state && 'succeeded' !== $device_state['status'] ) { self::render_device_status( $device_state ); }
		if ( ! $session ) {
			$active = Shifts::current_for_user( get_current_user_id() );
			if ( $active ) {
				echo '<p>' . esc_html__( 'Deine Schicht wird gerade gezählt; Verkäufe sind erst in der nächsten Schicht möglich.', 'pass-captain' ) . ' <a class="button" href="' . esc_url( ShiftPage::url( 'shift' ) ) . '">' . esc_html__( 'Zum Kassenabschluss', 'pass-captain' ) . '</a></p>';
			} else {
				ShiftPage::render_open_forms();
			}
			self::render_lookup();
			echo '</div>';
			return;
		}
		$register = Registers::get( $session->register_id );
		$occurrences = \PassCaptain\Printing\Page::occurrence_options( Service::CAP, false );
		if ( $register && (int) $register->event_id ) {
			$occurrences = array_filter( $occurrences, static function ( $label, $id ) use ( $register ) { return Scope::occurrence_event( $id ) === (int) $register->event_id; }, ARRAY_FILTER_USE_BOTH );
		}
		$occurrence_id = absint( $_GET['occurrence_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $occurrences[ $occurrence_id ] ) ) { $occurrence_id = (int) array_key_first( $occurrences ); }
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><p><label>' . esc_html__( 'Termin', 'pass-captain' ) . ' ';
		// No submit on change: with the keyboard every arrow key would reload the page (A314).
		Forms::select( 'occurrence_id', $occurrences, $occurrence_id );
		echo '</label> <button type="submit" class="button">' . esc_html__( 'Anzeigen', 'pass-captain' ) . '</button></p></form>';
		if ( $occurrence_id ) {
			$types = Service::ticket_types( $occurrence_id );
			Forms::open_form( 'wpcap_pos_sell', null, 'id="wpcap-pos-form" ' . self::ONLINE_ONLY );
			Forms::hidden( 'occurrence_id', $occurrence_id );
			Forms::hidden( 'form_key', wp_generate_uuid4() );
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Ticketart', 'pass-captain' ) . '</th><th>' . esc_html__( 'Preis', 'pass-captain' ) . '</th><th>' . esc_html__( 'Verfügbar', 'pass-captain' ) . '</th><th>' . esc_html__( 'Anzahl', 'pass-captain' ) . '</th></tr></thead><tbody>';
			$any_seated = false;
			$seat_dates = array(); // Packages: occurrence id => seated component types (optional seat choice).
			foreach ( $types as $t ) {
				$max = null === $t['available'] ? $t['max_per_order'] : min( $t['max_per_order'], $t['available'] );
				$any_seated = $any_seated || $t['seated'];
				$required = array_values( array_filter( $t['fields'], static function ( $f ) { return $f['required']; } ) );
				$hints = array();
				// Packages (contents, tickets of the components) and add-on products (no ticket) are marked.
				$kind = (string) ( $t['kind'] ?? 'ticket' );
				$label = 'package' === $kind ? \PassCaptain\Sales\Packages::line_label( $t['name'] ) : ( 'addon' === $kind ? \PassCaptain\Sales\Addons::line_label( $t['name'] ) : $t['name'] );
				if ( '' !== (string) ( $t['contents'] ?? '' ) ) { $hints[] = (string) $t['contents']; }
				if ( '' !== $t['price_rule'] ) { $hints[] = $t['price_rule']; }
				if ( $t['seated'] ) {
					$hints[] = ! empty( $t['seat_components'] )
						? __( 'Saalplan: Sitzplätze werden automatisch zugewiesen (beste freie Plätze, nach Möglichkeit nebeneinander) oder unten selbst gewählt.', 'pass-captain' )
						: __( 'Saalplan: Sitzplätze werden automatisch zugewiesen (beste freie Plätze).', 'pass-captain' );
				}
				foreach ( (array) ( $t['seat_components'] ?? array() ) as $component ) { $seat_dates[ (int) $component['occurrence_id'] ][ (int) $component['ticket_type_id'] ] = (int) $component['ticket_type_id']; }
				/* translators: %s: list of field labels */
				if ( $required ) { $hints[] = sprintf( __( 'Pflichtangaben je Ticket: %s', 'pass-captain' ), implode( ', ', array_map( static function ( $f ) { return $f['label']; }, $required ) ) ); }
				echo '<tr data-type="' . (int) $t['ticket_type_id'] . '" data-price="' . (int) $t['price_minor'] . '" data-name="' . esc_attr( $t['name'] ) . '" data-fields="' . esc_attr( wp_json_encode( $t['fields'] ) ) . '" data-kind="' . esc_attr( $kind ) . '"><td>' . esc_html( $label ) . ( $hints ? '<br><small class="description">' . esc_html( implode( ' · ', $hints ) ) . '</small>' : '' ) . '</td><td>' . esc_html( Scope::money( $t['price_minor'], $t['currency'] ) ) . '</td><td class="wpcap-pos-avail">' . esc_html( null === $t['available'] ? '∞' : (string) $t['available'] ) . '</td>';
				// wpcap-qty + data-*: the quantities read by the seat picker (assets/seating/picker.js) for the seat choice of packages.
				$components_attr = 'package' === $kind ? ' data-components="' . esc_attr( (string) wp_json_encode( array_values( (array) ( $t['components'] ?? array() ) ) ) ) . '"' : '';
				echo '<td><input type="number" class="small-text wpcap-pos-qty wpcap-qty" min="0" max="' . (int) max( 0, $max ) . '" name="qty[' . (int) $t['ticket_type_id'] . ']" value="0" data-type="' . (int) $t['ticket_type_id'] . '" data-kind="' . esc_attr( $kind ) . '" data-name="' . esc_attr( $t['name'] ) . '"' . $components_attr . ' aria-label="' . esc_attr( sprintf( /* translators: %s: ticket type */ __( 'Anzahl %s', 'pass-captain' ), $t['name'] ) ) . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $components_attr is escaped above.
			}
			echo '</tbody></table>';
			if ( $any_seated ) {
				echo '<p class="description">' . esc_html__( 'An der Kasse kann kein Platz im Saalplan gewählt werden: Für Ticketarten mit Saalplan werden die besten freien Plätze automatisch vergeben und auf den Tickets angegeben. Für Wunschplätze bitte die Online-Buchung nutzen.', 'pass-captain' ) . '</p>';
			}
			self::render_seat_choice( $seat_dates );
			echo '<div id="wpcap-pos-attendees" class="wpcap-pos-attendees"></div>';
			echo '<noscript><p class="description">' . esc_html__( 'Für Teilnehmerangaben wird JavaScript benötigt.', 'pass-captain' ) . '</p></noscript>';
			echo '<p><strong>' . esc_html__( 'Summe:', 'pass-captain' ) . ' <span id="wpcap-pos-total">' . esc_html( \PassCaptain\Money::number( 0, $session->currency ) ) . '</span> ' . esc_html( $session->currency ) . '</strong> <span id="wpcap-pos-rounded"></span></p><p>';
			$sale_methods = Service::sale_methods();
			$first = (string) array_key_first( $sale_methods );
			foreach ( $sale_methods as $key => $def ) {
				if ( 'free' === $key && ! Service::can_give_free() ) { continue; }
				echo '<label style="margin-right:1em"><input type="radio" name="method" value="' . esc_attr( $key ) . '"' . ( $first === $key ? ' checked' : '' ) . '> ' . esc_html( $def['label'] ) . '</label>';
			}
			if ( Service::fiscal_block() ) {
				/* translators: %s: country name */
				echo '<br><span class="description">' . esc_html( sprintf( __( 'Bar und Karte sind gesperrt: In %s brauchen diese Verkäufe eine Kassenlösung, die die dortigen Pflichten erfüllt (Fiskalisierung oder Bestätigung in den Kassen- und Belegeinstellungen).', 'pass-captain' ), Service::country_name( (string) \PassCaptain\Partners\SalesModel::platform_seller()['country'] ) ) ) . '</span>';
			}
			// Card terminals of an add-on (DeviceGatewayInterface): only when at least one is registered for this register.
			$devices = Service::fiscal_block() ? array() : Devices::for_session( $session );
			if ( $devices ) {
				echo '<label style="margin-right:1em"><input type="radio" name="method" value="' . esc_attr( Service::DEVICE_METHOD ) . '"> ' . esc_html( Service::method_label( Service::DEVICE_METHOD ) ) . '</label>';
				echo '<label for="wpcap-pos-device-select">' . esc_html__( 'Kartenterminal', 'pass-captain' ) . '</label> <select id="wpcap-pos-device-select" name="device">';
				foreach ( $devices as $device_id => $gateway ) {
					echo '<option value="' . esc_attr( $device_id ) . '">' . esc_html( Devices::label( $gateway, $device_id ) ) . '</option>';
				}
				echo '</select>';
			}
			echo '</p><p><label>' . esc_html__( 'Gegeben (bar)', 'pass-captain' ) . ' <input type="text" inputmode="decimal" name="tendered" size="8"></label> <span id="wpcap-pos-change"></span> ';
			echo '<label>' . esc_html__( 'Terminal-Referenz', 'pass-captain' ) . ' <input type="text" name="reference" size="14" maxlength="100"></label> ';
			echo '<label>' . esc_html__( 'E-Mail Käufer (optional, Pflicht bei Rechnung)', 'pass-captain' ) . ' <input type="email" name="email" size="28"></label></p>';
			self::render_billing_fields();
			echo '<p><button class="button button-primary button-hero">' . esc_html__( 'Verkauf buchen', 'pass-captain' ) . '</button></p></form>';
			$availability_url = add_query_arg( array( 'action' => 'wpcap_pos_availability', 'occurrence_id' => $occurrence_id, '_wpnonce' => wp_create_nonce( 'wpcap_pos' ) ), admin_url( 'admin-post.php' ) );
			wp_enqueue_script( 'wpcap-pos', plugins_url( 'assets/boxoffice/pos.js', WPCAP_FILE ), array(), WPCAP_VERSION, true );
			\PassCaptain\Assets::inline_script( 'wpcap-pos', 'window.wpcapPos=' . wp_json_encode( array(
				'availabilityUrl' => $availability_url,
				'changeLabel' => __( 'Rückgeld:', 'pass-captain' ),
				// SET-PC-23: rounding step of cash payments (minor units, 0 = none) and its label.
				'roundingStep' => CashRounding::step( (string) $session->currency ),
				'roundedLabel' => __( 'Bar zu zahlen (gerundet):', 'pass-captain' ),
				/* translators: 1: running ticket number, 2: ticket type */
				'attendee' => __( 'Ticket %1$d · %2$s', 'pass-captain' ),
				'name' => __( 'Name', 'pass-captain' ),
				'email' => __( 'E-Mail (optional)', 'pass-captain' ),
				'heading' => __( 'Teilnehmerangaben', 'pass-captain' ),
				'consentVersion' => __( 'Version', 'pass-captain' ),
				// A403: amounts like Money::number() (currency minor unit, site number format).
				'decimals' => \PassCaptain\Money::decimals( $session->currency ),
				'decimalPoint' => \PassCaptain\Frontend\Format::js_config()['decimal'],
				'thousandsSep' => \PassCaptain\Frontend\Format::js_config()['thousands'],
			) ) . ';', 'before' );
		}
		self::render_session( $session );
		self::render_lookup();
		echo '</div>';
	}

	/**
	 * Packages follow-up (08.12.2026): optional seat choice for the seated ticket components of packages. Off by
	 * default (best free seats, side by side where possible); switched on, one seat picker per date of such
	 * components (Seating\Picker::staff_box(), seat data from admin-post wpcap_pos_seats). pos.js collects
	 * the chosen seats into the field `seats` on submit; a component without chosen seats is assigned
	 * automatically.
	 *
	 * @param array<int,int[]> $seat_dates Occurrence id => seated component types.
	 */
	private static function render_seat_choice( array $seat_dates ) {
		if ( ! $seat_dates || ! \PassCaptain\Seating\PackageSeats::enabled() ) { return; }
		global $wpdb;
		$ids = array_map( 'intval', array_keys( $seat_dates ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- the IN list holds integers only.
		$rows = (array) $wpdb->get_results( 'SELECT occurrence_id,starts_at,timezone FROM ' . $wpdb->prefix . 'wpcap_occurrences WHERE occurrence_id IN (' . implode( ',', $ids ) . ') ORDER BY starts_at,occurrence_id' );
		echo '<fieldset class="wpcap-pos-seat-choice"><legend class="screen-reader-text">' . esc_html__( 'Sitzplätze für Pakete', 'pass-captain' ) . '</legend>';
		echo '<p><label><input type="checkbox" name="seat_manual" value="1" aria-controls="wpcap-pos-seats"> ' . esc_html__( 'Sitzplätze für Paket-Tickets selbst wählen', 'pass-captain' ) . '</label><br><span class="description">' . esc_html__( 'Ohne Auswahl vergibt die Kasse die besten freien Plätze, für die Tickets eines Pakets nach Möglichkeit nebeneinander. Bestandteile ohne gewählte Plätze werden ebenso automatisch vergeben.', 'pass-captain' ) . '</span></p>';
		echo '<input type="hidden" name="seats" value="">';
		echo '<div id="wpcap-pos-seats" hidden><p id="wpcap-pos-seat-error" class="wpcap-pos-seat-error" role="alert"></p>';
		$nonce = wp_create_nonce( 'wpcap_pos' );
		foreach ( $rows as $row ) {
			$url = add_query_arg( array( 'action' => 'wpcap_pos_seats', 'occurrence_id' => (int) $row->occurrence_id, '_wpnonce' => $nonce ), admin_url( 'admin-post.php' ) );
			/* translators: %s: date and time of the package component's occurrence */
			\PassCaptain\Seating\Picker::staff_box( (int) $row->occurrence_id, sprintf( __( 'Sitzplätze für Paket-Tickets am %s', 'pass-captain' ), \PassCaptain\Frontend\Format::local( (string) $row->starts_at, (string) $row->timezone ) ), array_values( $seat_dates[ (int) $row->occurrence_id ] ), $url );
		}
		echo '</div></fieldset>';
	}

	/**
	 * State of the terminal sale named by ?device_sale= (polled once, so a reload without JavaScript
	 * also advances it); null when absent, not a terminal sale or not the user's.
	 */
	private static function device_state_for_request() {
		$sale_id = absint( $_GET['device_sale'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- status view with permission check; the poll changes nothing the user could not trigger.
		if ( ! $sale_id ) { return null; }
		$sale = Service::sale( $sale_id );
		if ( ! $sale || Service::DEVICE_METHOD !== $sale->payment_method || ! self::own_or_admin( $sale ) ) { return null; }
		$state = Service::poll_device_payment( $sale_id );
		return is_wp_error( $state ) ? null : $state;
	}

	/** Status box of a terminal payment: live region, cancel button (JS polls via admin-ajax). */
	private static function render_device_status( array $state ) {
		$sale = Service::sale( $state['sale_id'] );
		$order = $sale ? Orders::get( $sale->order_id ) : null;
		$pending = 'pending' === $state['status'];
		$class = $pending ? 'notice-info' : ( 'unbooked' === $state['status'] ? 'notice-warning' : 'notice-error' );
		/* translators: %s: amount with currency */
		$text = $pending ? sprintf( __( 'Am Terminal bezahlen … %s', 'pass-captain' ), $order ? Scope::money( $order->total_minor, $order->currency ) : '' ) : $state['message'];
		echo '<div id="wpcap-pos-device" class="notice ' . esc_attr( $class ) . ' inline wpcap-pos-device" data-status="' . esc_attr( $state['status'] ) . '">';
		echo '<p id="wpcap-pos-device-status" role="status" aria-live="polite" aria-atomic="true" tabindex="-1" style="font-size:1.2em"><strong>' . esc_html( $text ) . '</strong></p>';
		if ( ! $pending ) {
			echo '<p>' . esc_html( 'unbooked' === $state['status'] ? __( 'Die Zahlung ist erfolgt. Bitte den Verkauf in der Liste unten später „Nachbuchen“.', 'pass-captain' ) : __( 'Der Verkauf kann unten mit derselben oder einer anderen Zahlart neu erfasst werden.', 'pass-captain' ) ) . '</p></div>';
			return;
		}
		echo '<p id="wpcap-pos-device-hint">' . esc_html__( 'Bitte die Karte am Terminal vorlegen. Die Anzeige aktualisiert sich automatisch.', 'pass-captain' ) . '</p>';
		echo '<noscript><p><a class="button" href="' . esc_url( self::back( array( 'device_sale' => (int) $state['sale_id'] ) ) ) . '">' . esc_html__( 'Status aktualisieren', 'pass-captain' ) . '</a></p></noscript>';
		Forms::open_form( 'wpcap_pos_device_cancel', 'wpcap_pos_device_' . (int) $state['sale_id'], 'id="wpcap-pos-device-cancel-form"' );
		Forms::hidden( 'sale_id', (int) $state['sale_id'] );
		echo '<p><button type="submit" class="button" id="wpcap-pos-device-cancel">' . esc_html__( 'Zahlung am Terminal abbrechen', 'pass-captain' ) . '</button></p></form></div>';
		wp_enqueue_script( 'wpcap-pos', plugins_url( 'assets/boxoffice/pos.js', WPCAP_FILE ), array(), WPCAP_VERSION, true );
		wp_add_inline_script( 'wpcap-pos', 'window.wpcapPosDevice=' . wp_json_encode( array(
			'saleId' => (int) $state['sale_id'],
			'url' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'wpcap_pos_device_' . (int) $state['sale_id'] ),
			'interval' => 2000,
			'cancelling' => __( 'Zahlung wird am Terminal abgebrochen …', 'pass-captain' ),
			'offline' => __( 'Keine Verbindung zum Server. Der Status wird erneut abgefragt …', 'pass-captain' ),
			'booked' => __( 'Zahlung erfolgreich. Der Verkauf wird gebucht …', 'pass-captain' ),
			'again' => __( 'Der Verkauf kann unten mit derselben oder einer anderen Zahlart neu erfasst werden.', 'pass-captain' ),
		) ) . ';', 'before' );
	}

	private static function render_admin_settings() {
		echo '<details class="wpcap-boxoffice-admin-settings"><summary>' . esc_html__( 'Kassen- und Belegeinstellungen', 'pass-captain' ) . '</summary>';
		Forms::open_form( 'wpcap_pos_settings' );
		echo '<p><label>' . esc_html__( 'Präfix Belegnummer', 'pass-captain' ) . ' <input type="text" name="boxoffice_receipt_prefix" size="6" value="' . esc_attr( (string) Settings::get( 'boxoffice_receipt_prefix' ) ) . '"></label> <label>' . esc_html__( 'Fußzeile', 'pass-captain' ) . ' <input type="text" name="boxoffice_receipt_footer" size="50" value="' . esc_attr( (string) Settings::get( 'boxoffice_receipt_footer' ) ) . '"></label> <label>' . esc_html__( 'Bediener auf Kundenbelegen', 'pass-captain' ) . ' <select name="boxoffice_receipt_cashier">' . implode( '', array_map( static function ( $value, $label ) { return '<option value="' . esc_attr( $value ) . '"' . selected( (string) Settings::get( 'boxoffice_receipt_cashier' ), $value, false ) . '>' . esc_html( $label ) . '</option>'; }, array( 'id', 'initials', 'name' ), array( __( 'Bedienernummer', 'pass-captain' ), __( 'Initialen', 'pass-captain' ), __( 'Vollständiger Name', 'pass-captain' ) ) ) ) . '</select></label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- option values and labels are escaped inside the closure.
		// SET-PC-05: countries with a fiscal lock (confirmations per country in a separate form below).
		echo '<p><label>' . esc_html__( 'Kassenpflicht: Länder mit Sperre für Bar und Karte', 'pass-captain' ) . ' <input type="text" name="boxoffice_fiscal_required_countries" size="30" value="' . esc_attr( implode( ', ', Service::country_list( Settings::get( 'boxoffice_fiscal_required_countries', 'DE,AT' ) ) ) ) . '"></label><br><span class="description">' . esc_html( \PassCaptain\Modules\BoxOffice::fiscal_countries_help() ) . '</span></p>';
		if ( Settings::get( 'boxoffice_cash_confirmed' ) ) {
			// Earlier global confirmation (before SET-PC-05): still valid for DE and AT until it is withdrawn here.
			echo '<p><input type="hidden" name="boxoffice_cash_confirmed_shown" value="1"><label><input type="checkbox" name="boxoffice_cash_confirmed" value="1" checked> ' . esc_html__( 'Frühere Bestätigung beibehalten: Bar- und Kartenverkäufe werden zusätzlich in einer eigenen zertifizierten Kasse (TSE/RKSV) erfasst (gilt nur für DE und AT)', 'pass-captain' ) . '</label></p>';
		}
		// SET-PC-39: shift rules.
		echo '<fieldset><legend><strong>' . esc_html__( 'Schichtregeln', 'pass-captain' ) . '</strong></legend><p><label>' . esc_html__( 'Kassendifferenz ohne Begründung bis', 'pass-captain' ) . ' <input type="text" inputmode="decimal" name="boxoffice_difference_tolerance_minor" size="8" value="' . esc_attr( \PassCaptain\Money::number( (int) Settings::get( 'boxoffice_difference_tolerance_minor', 0 ), \PassCaptain\Localization::default_currency() ) ) . '"></label> <label>' . esc_html__( 'Zählpflicht', 'pass-captain' ) . ' ';
		Forms::select( 'boxoffice_count_mode', array( 'amount' => __( 'Betrag oder Stückelung', 'pass-captain' ), 'denominations' => __( 'Stückelung Pflicht', 'pass-captain' ) ), (string) Settings::get( 'boxoffice_count_mode', 'amount' ) );
		echo '</label> <label>' . esc_html__( 'Sprache der Kassenbons', 'pass-captain' ) . ' <input type="text" name="boxoffice_receipt_locale" size="8" placeholder="de_DE" value="' . esc_attr( (string) Settings::get( 'boxoffice_receipt_locale', '' ) ) . '"></label></p>';
		echo '<p><label><input type="checkbox" name="boxoffice_blind_default" value="1"' . checked( (bool) Settings::get( 'boxoffice_blind_default', 1 ), true, false ) . '> ' . esc_html__( 'Blindzählung als Standard für neue Kassen', 'pass-captain' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="boxoffice_fiscal_closing" value="1"' . checked( (bool) Settings::get( 'boxoffice_fiscal_closing', 0 ), true, false ) . '> ' . esc_html__( 'Schichtabschluss an den Fiskal-Anbieter melden', 'pass-captain' ) . '</label><br><span class="description">' . esc_html__( 'Beim Kassenabschluss wird der Abschluss je Rechtsträger an den Fiskal-Anbieter übermittelt, sofern dessen Adapter das unterstützt. Ergebnis, Referenz und Signatur stehen im Z-Bericht und im Fiskal-Ereignisprotokoll. Nur mit aktivem Modul Fiskalisierung.', 'pass-captain' ) . '</span></p>';
		echo '<p><label>' . esc_html__( 'Automatische Wiederholungen eines fehlgeschlagenen Kassenabschlusses', 'pass-captain' ) . ' <input type="number" name="boxoffice_fiscal_closing_retries" min="0" max="' . (int) \PassCaptain\Fiscalization\ShiftClosing::MAX_AUTO_RETRIES . '" class="small-text" value="' . (int) Settings::get( 'boxoffice_fiscal_closing_retries', 0 ) . '"></label><br><span class="description">' . esc_html( \PassCaptain\Modules\BoxOffice::closing_retries_help() ) . '</span></p>';
		echo '<p class="description">' . esc_html__( 'Differenzen bis zum genannten Betrag brauchen beim Abschluss und bei der Übergabe keinen Grund (0 = jede Differenz). „Stückelung Pflicht“: Anfangsbestand, Zählung und Übergabe nach Scheinen und Münzen. Sprache leer = Sprache der Kassenoberfläche.', 'pass-captain' ) . '</p></fieldset>';
		// SET-PC-23: cash rounding and denominations per currency.
		echo '<fieldset><legend><strong>' . esc_html__( 'Bargeld-Rundung und Stückelung', 'pass-captain' ) . '</strong></legend>';
		echo '<p><label>' . esc_html__( 'Bargeld-Rundung je Währung', 'pass-captain' ) . '<br><textarea name="boxoffice_cash_rounding" rows="3" cols="40" maxlength="' . (int) CashRounding::MAX_LENGTH . '" placeholder="CHF = 0,05">' . esc_textarea( (string) Settings::get( 'boxoffice_cash_rounding', '' ) ) . '</textarea></label><br><span class="description">' . esc_html( \PassCaptain\Modules\BoxOffice::cash_rounding_help() ) . '</span></p>';
		if ( '' !== trim( (string) Settings::get( 'boxoffice_cash_rounding', '' ) ) && CashRounding::fiscal_blocked() ) {
			echo '<p class="notice notice-warning inline">' . esc_html__( 'Die Bargeld-Rundung ist derzeit ausgesetzt, weil eine Fiskalisierung die Kassenbelege signiert.', 'pass-captain' ) . '</p>';
		}
		echo '<p><label>' . esc_html__( 'Stückelung je Währung', 'pass-captain' ) . '<br><textarea name="boxoffice_denominations" rows="3" cols="70" maxlength="' . (int) CashRounding::MAX_LENGTH . '">' . esc_textarea( (string) Settings::get( 'boxoffice_denominations', '' ) ) . '</textarea></label><br><span class="description">' . esc_html( \PassCaptain\Modules\BoxOffice::denominations_help() ) . '</span></p></fieldset>';
		echo '<p><label>' . esc_html__( 'Zugelassene Kassenregister (eine Zeile je Register)', 'pass-captain' ) . '<br><textarea name="boxoffice_terminals" rows="5" cols="70" maxlength="10000">' . esc_textarea( TerminalRegistry::raw() ) . '</textarea></label><br><span class="description">' . esc_html__( 'Format: Standort-ID|Kassen-ID|Anzeigename. Beispiel: 23|BOX-01|Abendkassa Haupteingang. Sobald Einträge gespeichert sind, können Kassierer nur noch ein freigegebenes Register wählen.', 'pass-captain' ) . '</span></p>';
		echo '<p><button class="button">' . esc_html__( 'Kassen- und Belegeinstellungen speichern', 'pass-captain' ) . '</button></p></form>';
		self::render_fiscal_confirmations();
		echo '</details>';
	}

	/**
	 * SET-PC-05: state of the fiscal lock per country and the confirmation form (typed phrase, text per
	 * country, stored with user and time, audited).
	 */
	private static function render_fiscal_confirmations() {
		$countries = Service::fiscal_required_countries();
		echo '<fieldset class="wpcap-pos-fiscal-countries"><legend><strong>' . esc_html__( 'Kassenpflicht je Land', 'pass-captain' ) . '</strong></legend>';
		if ( ! $countries ) {
			echo '<p class="description">' . esc_html__( 'Für kein Land ist eine Sperre eingestellt.', 'pass-captain' ) . '</p></fieldset>';
			return;
		}
		$labels = array(
			'fiscal' => __( 'frei: Fiskalisierung aktiv', 'pass-captain' ),
			'legacy' => __( 'frei: frühere Bestätigung (TSE/RKSV)', 'pass-captain' ),
			'locked' => __( 'gesperrt', 'pass-captain' ),
		);
		echo '<ul>';
		foreach ( $countries as $country ) {
			$status = Service::fiscal_status( $country );
			$confirmation = Service::fiscal_confirmation( $country );
			if ( 'confirmed' === $status && $confirmation ) {
				$user = get_userdata( (int) $confirmation['user_id'] );
				/* translators: 1: user name, 2: date and time */
				$label = sprintf( __( 'frei: bestätigt von %1$s am %2$s', 'pass-captain' ), $user ? $user->display_name : (string) $confirmation['user_login'], \PassCaptain\Frontend\Format::local( (string) $confirmation['confirmed_at'] ) );
			} else {
				$label = $labels[ $status ] ?? $status;
			}
			echo '<li><strong>' . esc_html( Service::country_name( $country ) . ' (' . $country . ')' ) . ':</strong> ' . esc_html( $label );
			if ( 'confirmed' === $status ) {
				Forms::open_form( 'wpcap_pos_fiscal_confirm', null, 'style="display:inline"' );
				echo '<input type="hidden" name="country" value="' . esc_attr( $country ) . '"><input type="hidden" name="revoke" value="1"> <button class="button-link">' . esc_html__( 'Bestätigung zurücknehmen', 'pass-captain' ) . '</button></form>';
			}
			echo '</li>';
		}
		echo '</ul>';
		$open = array_values( array_filter( $countries, static function ( $country ) { return 'locked' === Service::fiscal_status( $country ); } ) );
		foreach ( $open as $country ) {
			Forms::open_form( 'wpcap_pos_fiscal_confirm' );
			echo '<input type="hidden" name="country" value="' . esc_attr( $country ) . '">';
			echo '<p class="wpcap-pos-fiscal-text">' . esc_html( Service::fiscal_confirmation_text( $country ) ) . '</p>';
			/* translators: %s: phrase to type, e.g. BESTÄTIGT IT */
			echo '<p><label>' . esc_html( sprintf( __( 'Zum Bestätigen „%s“ eintippen', 'pass-captain' ), Service::fiscal_confirmation_phrase( $country ) ) ) . ' <input type="text" name="phrase" size="20" autocomplete="off" spellcheck="false"></label> <button class="button">' . esc_html__( 'Für dieses Land bestätigen', 'pass-captain' ) . '</button></p></form>';
		}
		echo '<p class="description">' . esc_html__( 'Die Bestätigung wird mit Benutzer, Zeitpunkt und Text gespeichert und im Audit-Log protokolliert. Rechtsprüfung: Texte und Länder sind nicht rechtlich geprüft.', 'pass-captain' ) . '</p></fieldset>';
	}

	/**
	 * Receipt lookup: finds a booked sale by receipt number (also of closed shifts) so that it can
	 * be stornoed (in full or per ticket) into the current open shift.
	 */
	private static function render_lookup() {
		$number = Forms::query_arg( 'receipt', '' );
		echo '<h3>' . esc_html__( 'Beleg suchen (Storno früherer Schichten)', 'pass-captain' ) . '</h3><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><p><label>' . esc_html__( 'Belegnummer', 'pass-captain' ) . ' <input type="text" name="receipt" size="22" value="' . esc_attr( $number ) . '"></label> <button class="button">' . esc_html__( 'Suchen', 'pass-captain' ) . '</button></p></form>';
		if ( '' === $number ) { return; }
		global $wpdb;
		$sale = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_boxoffice_sales WHERE receipt_number=%s", $number ) );
		if ( ! $sale || ! Service::is_booked( $sale ) || ! self::can_view_sale( $sale ) ) {
			echo '<p>' . esc_html__( 'Kein Beleg mit dieser Nummer gefunden.', 'pass-captain' ) . '</p>';
			return;
		}
		\PassCaptain\Privacy\AccessLog::view( 'pos_sale', 'pos_sale', (int) $sale->sale_id );
		echo '<table class="widefat striped"><tbody>';
		self::render_sale_row( $sale );
		echo '</tbody></table>';
	}

	private static function render_session( $session ) {
		global $wpdb;
		$view = Shifts::view( $session->session_id );
		$totals = $view['totals'];
		$cur = $session->currency;
		$register = $view['register'];
		/* translators: 1: register, 2: shift id, 3: time */
		echo '<h2>' . esc_html( sprintf( __( 'Kasse „%1$s“ · Schicht #%2$d (seit %3$s)', 'pass-captain' ), $register ? $register->name : '–', $session->session_id, Scope::local( $session->opened_at, Scope::site_timezone() ) ) ) . '</h2>';
		if ( (int) ( $session->location_id ?? 0 ) || '' !== (string) ( $session->fiscal_register_id ?? '' ) ) {
			/* translators: 1: location ID, 2: register ID */
			echo '<p>' . esc_html( sprintf( __( 'Standort %1$d · Kasse %2$s', 'pass-captain' ), (int) $session->location_id, '' !== (string) $session->fiscal_register_id ? (string) $session->fiscal_register_id : __( 'Standard', 'pass-captain' ) ) ) . '</p>';
		}
		if ( $view['masked'] ) {
			echo '<p>' . esc_html( sprintf( /* translators: 1: sales, 2: stornos */ __( 'Verkäufe %1$d · Stornos %2$d. Blindzählung: Beträge und Soll-Bestand werden erst nach der Zählung angezeigt.', 'pass-captain' ), $totals['counts']['sales'], $totals['counts']['stornos'] + $totals['counts']['refunds'] ) ) . '</p>';
		} else {
			echo '<table class="widefat" style="max-width:40rem"><thead><tr><th>' . esc_html__( 'Zahlart', 'pass-captain' ) . '</th><th>' . esc_html__( 'Verkäufe', 'pass-captain' ) . '</th><th>' . esc_html__( 'Stornos/Erstattungen', 'pass-captain' ) . '</th><th>' . esc_html__( 'Netto-Umsatz', 'pass-captain' ) . '</th></tr></thead><tbody>';
			foreach ( $totals['methods'] as $m => $t ) {
				echo '<tr><td>' . esc_html( Service::method_label( $m ) ) . '</td><td>' . (int) $t['sales_count'] . '</td><td>' . (int) $t['refund_count'] . '</td><td>' . esc_html( Scope::money( $t['net'], $cur ) ) . '</td></tr>';
			}
			echo '</tbody></table><p>' . esc_html( sprintf( /* translators: 1: opening cash, 2: expected cash */ __( 'Anfangsbestand %1$s · erwarteter Kassenbestand (bar) %2$s', 'pass-captain' ), Scope::money( $session->opening_float_minor, $cur ), Scope::money( $totals['expected_cash'], $cur ) ) ) . '</p>';
		}

		$sales = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_boxoffice_sales WHERE session_id=%d AND status <> 'failed' ORDER BY sale_id DESC LIMIT 50", $session->session_id ) );
		if ( $sales ) {
			echo '<h3>' . esc_html__( 'Verkäufe dieser Schicht', 'pass-captain' ) . '</h3><table class="widefat striped"><tbody>';
			foreach ( $sales as $s ) { self::render_sale_row( $s ); }
			echo '</tbody></table>';
		}
		echo '<p><a class="button" href="' . esc_url( ShiftPage::url( 'shift' ) ) . '">' . esc_html__( 'Einlage/Entnahme, Zählung und Kassenabschluss', 'pass-captain' ) . '</a></p>';
	}

	/** One sale with receipt links and actions (book, reject storno, storno in full or per ticket). */
	private static function render_sale_row( $s ) {
		global $wpdb;
		$url = add_query_arg( array( 'action' => 'wpcap_pos_receipt', 'sale_id' => (int) $s->sale_id ), admin_url( 'admin-post.php' ) );
		$booked = Service::is_booked( $s );
		echo '<tr><td>' . esc_html( $s->receipt_number ?: __( '(nicht gebucht)', 'pass-captain' ) ) . '</td><td>' . esc_html( Scope::local( $s->created_at, Scope::site_timezone(), 'd.m. H:i' ) ) . '</td><td>' . esc_html( Service::method_label( $s->payment_method ) ) . '</td><td>' . esc_html( $booked ? Scope::money( $s->total_minor, $s->currency ) : '–' ) . '</td><td>' . esc_html( Forms::status_label( $s->status ) ) . '</td><td>' . ( $booked ? '<a target="_blank" href="' . esc_url( $url ) . '">' . esc_html__( 'Beleg', 'pass-captain' ) . '</a>' : '' );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT movement_id,receipt_number FROM {$wpdb->prefix}wpcap_boxoffice_movements WHERE sale_id=%d AND receipt_number IS NOT NULL ORDER BY movement_id", (int) $s->sale_id ) ) as $mv ) {
			echo ' · <a target="_blank" href="' . esc_url( add_query_arg( array( 'action' => 'wpcap_pos_payout_receipt', 'movement_id' => (int) $mv->movement_id ), admin_url( 'admin-post.php' ) ) ) . '">' . esc_html( $mv->receipt_number ) . '</a>';
		}
		if ( 'pending' === $s->status ) {
			echo ' ';
			Forms::open_form( 'wpcap_pos_finalize', 'wpcap_pos_finalize_' . (int) $s->sale_id, 'style="display:inline" ' . self::ONLINE_ONLY );
			Forms::hidden( 'sale_id', (int) $s->sale_id );
			echo '<button class="button button-small">' . esc_html__( 'Nachbuchen', 'pass-captain' ) . '</button></form>';
		} elseif ( 'storno_pending' === $s->status && current_user_can( \PassCaptain\Refunds::APPROVE_CAP ) ) {
			echo ' ';
			Forms::open_form( 'wpcap_pos_storno_reject', 'wpcap_pos_storno_reject_' . (int) $s->sale_id, 'style="display:inline"' );
			Forms::hidden( 'sale_id', (int) $s->sale_id );
			echo '<button class="button button-small">' . esc_html__( 'Storno ablehnen', 'pass-captain' ) . '</button></form>';
		} elseif ( 'voided' === $s->status && '' !== (string) $s->storno_receipt_number ) {
			echo ' · <a target="_blank" href="' . esc_url( add_query_arg( 'storno', 1, $url ) ) . '">' . esc_html__( 'Stornobeleg', 'pass-captain' ) . '</a>';
		} elseif ( 'completed' === $s->status ) {
			$tickets = $wpdb->get_results( $wpdb->prepare( "SELECT t.ticket_id,t.status,tt.name FROM {$wpdb->prefix}wpcap_tickets t LEFT JOIN {$wpdb->prefix}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id WHERE t.order_id=%d AND t.refunded=0 ORDER BY t.ticket_id", (int) $s->order_id ) );
			$any_checked_in = (bool) array_filter( $tickets, static function ( $t ) { return 'checked_in' === $t->status; } );
			echo ' ';
			Forms::open_form( 'wpcap_pos_storno', 'wpcap_pos_storno_' . (int) $s->sale_id, 'style="display:inline" ' . self::ONLINE_ONLY . ' data-wpcap-confirm="' . esc_attr( __( 'Wirklich stornieren?', 'pass-captain' ) ) . '"' );
			Forms::hidden( 'sale_id', (int) $s->sale_id );
			echo '<input type="text" name="reason" size="12" placeholder="' . esc_attr__( 'Grund', 'pass-captain' ) . '" aria-label="' . esc_attr__( 'Grund', 'pass-captain' ) . '"> <button class="button-link-delete">' . esc_html__( 'Stornieren', 'pass-captain' ) . '</button>';
			if ( count( $tickets ) > 1 || $any_checked_in ) {
				echo '<details><summary>' . esc_html__( 'Nur einzelne Tickets stornieren', 'pass-captain' ) . '</summary>';
				foreach ( $tickets as $t ) {
					echo '<label style="display:block"><input type="checkbox" name="ticket_ids[]" value="' . (int) $t->ticket_id . '"> #' . (int) $t->ticket_id . ' ' . esc_html( (string) $t->name ) . ( 'checked_in' === $t->status ? ' (' . esc_html__( 'eingecheckt', 'pass-captain' ) . ')' : '' ) . '</label>';
				}
				echo '</details>';
			}
			if ( $any_checked_in && Service::can_override_checkin() ) {
				echo '<label style="display:block">' . esc_html__( 'Ausnahme für eingecheckte Tickets, Grund:', 'pass-captain' ) . ' <input type="text" name="override_reason" size="20" maxlength="200"></label>';
			}
			echo '</form>';
			self::render_package_storno( $s, $any_checked_in );
		}
		echo '</td></tr>';
	}

	/**
	 * Packages follow-up (08.12.2026): "Ganze Pakete stornieren" of a booked sale – the number of whole packages
	 * per package (at most the refundable ones), with the amount per number; same refund as "Ganze Pakete
	 * erstatten" on the order screen (Service::storno_packages()). Online only, like every storno.
	 */
	private static function render_package_storno( $s, $any_checked_in ) {
		$packages = Service::storno_packages_overview( $s );
		if ( ! $packages ) { return; }
		echo '<details class="wpcap-pos-package-storno"><summary>' . esc_html__( 'Ganze Pakete stornieren', 'pass-captain' ) . '</summary>';
		Forms::open_form( 'wpcap_pos_storno_packages', 'wpcap_pos_storno_packages_' . (int) $s->sale_id, self::ONLINE_ONLY . ' data-wpcap-confirm="' . esc_attr( __( 'Diese Pakete wirklich stornieren?', 'pass-captain' ) ) . '"' );
		Forms::hidden( 'sale_id', (int) $s->sale_id );
		Forms::hidden( 'form_key', wp_generate_uuid4() );
		foreach ( $packages as $package_id => $package ) {
			$amounts = array_map( static function ( $minor ) use ( $s ) { return Scope::money( (int) $minor, $s->currency ); }, $package['amounts'] );
			/* translators: 1: package name, 2: number of packages that can still be stornoed */
			echo '<label style="display:block">' . esc_html( sprintf( __( '%1$s (noch %2$d offen)', 'pass-captain' ), \PassCaptain\Sales\Packages::line_label( (string) $package['name'] ), (int) $package['refundable'] ) ) . ' <input type="number" class="small-text" name="packages[' . (int) $package_id . ']" min="0" max="' . (int) $package['refundable'] . '" value="0"></label>';
			if ( $amounts ) {
				/* translators: %s: amounts for 1, 2, … packages */
				echo '<small class="description">' . esc_html( sprintf( __( 'Auszahlung für 1, 2, … Pakete: %s', 'pass-captain' ), implode( ' / ', $amounts ) ) ) . '</small>';
			}
		}
		echo '<label style="display:block">' . esc_html__( 'Grund', 'pass-captain' ) . ' <input type="text" name="reason" size="16"></label>';
		if ( $any_checked_in && Service::can_override_checkin() ) {
			echo '<label style="display:block">' . esc_html__( 'Ausnahme für eingecheckte Tickets, Grund:', 'pass-captain' ) . ' <input type="text" name="override_reason" size="20" maxlength="200"></label>';
		}
		echo '<button class="button button-small">' . esc_html__( 'Pakete stornieren', 'pass-captain' ) . '</button></form></details>';
	}

	const FISCAL_NOTICE_META = 'wpcap_pos_fiscal_notice_dismissed';

	/**
	 * Marks a form that books money (sale, "Nachbuchen", storno, payout of a refund; on the shift tabs
	 * also opening/handover, cash in/out, count, closing and Z correction): pos.js disables its submit
	 * while the browser is offline (A527, decision E-13: without network only admissions via the scanner
	 * app; sales, refunds and shift bookings are never queued offline).
	 */
	const ONLINE_ONLY = 'data-wpcap-pos-online="1"';

	/** pos.js with the texts of the offline banner (every tab: sales, stornos and payouts need the network). */
	public static function enqueue_offline_guard() {
		wp_enqueue_script( 'wpcap-pos', plugins_url( 'assets/boxoffice/pos.js', WPCAP_FILE ), array(), WPCAP_VERSION, true );
		\PassCaptain\Assets::inline_script( 'wpcap-pos', 'window.wpcapPosOffline=' . wp_json_encode( array(
			'offline' => __( 'Keine Netzverbindung: Verkäufe, Stornos, Auszahlungen und Schichtbuchungen (Einlage, Entnahme, Zählung, Abschluss) sind gesperrt, bis die Verbindung wieder steht; nichts davon wird zwischengespeichert. Ohne Netz sind nur Einlässe mit der Scanner-App möglich.', 'pass-captain' ),
			'online' => __( 'Wieder online: Verkäufe, Stornos und Auszahlungen sind wieder möglich.', 'pass-captain' ),
			'blocked' => __( 'Ohne Netzverbindung gesperrt', 'pass-captain' ),
		) ) . ';', 'before' );
	}

	/** Where the fiscal-law notice links to (filter `wpcap_boxoffice_fiscal_docs_url`). */
	public static function fiscal_docs_url() {
		return (string) apply_filters( 'wpcap_boxoffice_fiscal_docs_url', 'https://github.com/hastla007/wp-passmaster/blob/main/docs/OPERATIONS.md#kasse-keine-registrierkasse' );
	}

	/**
	 * Prominent notice: the box office is not a certified cash register (RKSV / KassenSichV). It can
	 * be dismissed per user and site (?wpcap_dismiss_fiscal_notice=1 with nonce; stored as user option
	 * with the site prefix, A470: each site of a network may run its own box office; a dismissal of
	 * earlier versions, stored network-wide, still counts). Not shown once a fiscal integration signs the
	 * receipts (A257: Service::fiscal_ready(), filter `wpcap_boxoffice_fiscal_ready`).
	 */
	public static function render_fiscal_notice() {
		if ( Service::fiscal_ready() ) { return; }
		$user_id = get_current_user_id();
		if ( isset( $_GET['wpcap_dismiss_fiscal_notice'] ) && $user_id && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), self::FISCAL_NOTICE_META ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified here.
			update_user_option( $user_id, self::FISCAL_NOTICE_META, 1 );
		}
		if ( $user_id && get_user_option( self::FISCAL_NOTICE_META, $user_id ) ) { return; }
		$dismiss = wp_nonce_url( add_query_arg( 'wpcap_dismiss_fiscal_notice', '1', self::back() ), self::FISCAL_NOTICE_META );
		echo '<div class="notice notice-warning wpcap-fiscal-notice" role="note" style="border-left-width:6px;padding:12px 16px"><p style="font-size:1.05em"><strong>' . esc_html__( 'Wichtiger Hinweis:', 'pass-captain' ) . '</strong> '
			. esc_html__( 'Die Kasse ist keine Registrierkasse im Sinne von RKSV (AT) bzw. KassenSichV/TSE (DE). Für Bar- und Kartenzahlungen vor Ort ist eine zertifizierte Signatureinheit nötig.', 'pass-captain' ) . '</p><p>'
			. '<a href="' . esc_url( self::fiscal_docs_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Mehr dazu in der Dokumentation', 'pass-captain' ) . '<span class="screen-reader-text"> ' . esc_html__( '(öffnet in neuem Tab)', 'pass-captain' ) . '</span></a>'
			. ' · <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Hinweis für mich ausblenden', 'pass-captain' ) . '</a></p></div>';
	}

	/* ------------------------------------------------------------------ handlers */

	public static function back( array $args = array() ) {
		return Forms::page_url( self::SLUG, $args );
	}

	/** Optional "Rechnung auf Firma" fields (collapsed); empty fields mean no billing data. */
	private static function render_billing_fields() {
		echo \PassCaptain\Billing::fields_html( 'wpcap-pos-billing' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Billing::fields_html().
	}

	/** Maps the POS form to Service::sell() input. */
	public static function sale_input( array $in ) {
		$tendered = '' !== trim( (string) ( $in['tendered'] ?? '' ) ) ? Forms::parse_money( $in['tendered'] ) : null;
		$quantities = array();
		foreach ( (array) ( $in['qty'] ?? array() ) as $type_id => $qty ) {
			if ( is_scalar( $qty ) && absint( $qty ) ) { $quantities[ absint( $type_id ) ] = absint( $qty ); }
		}
		$names = array();
		foreach ( (array) ( $in['names'] ?? array() ) as $type_id => $text ) {
			if ( is_scalar( $text ) ) { $names[ absint( $type_id ) ] = preg_split( '/\r\n|\r|\n/', (string) $text ); }
		}
		// attendees[type_id][index][name|email|answers][field_key], rendered per ticket by pos.js.
		$attendees = array();
		foreach ( is_array( $in['attendees'] ?? null ) ? $in['attendees'] : array() as $type_id => $entries ) {
			if ( ! isset( $quantities[ absint( $type_id ) ] ) || ! is_array( $entries ) ) { continue; }
			ksort( $entries, SORT_NUMERIC );
			foreach ( array_slice( array_values( $entries ), 0, $quantities[ absint( $type_id ) ] ) as $entry ) {
				$entry = is_array( $entry ) ? $entry : array();
				$answers = array();
				foreach ( is_array( $entry['answers'] ?? null ) ? $entry['answers'] : array() as $key => $value ) {
					if ( is_scalar( $value ) ) { $answers[ sanitize_key( (string) $key ) ] = (string) $value; }
					// A680: a multi-select sends a list of chosen labels (validated against the choices).
					elseif ( is_array( $value ) ) { $answers[ sanitize_key( (string) $key ) ] = array_values( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ); }
				}
				$attendees[ absint( $type_id ) ][] = array(
					'name' => is_scalar( $entry['name'] ?? null ) ? (string) $entry['name'] : '',
					'email' => is_scalar( $entry['email'] ?? null ) ? (string) $entry['email'] : '',
					'answers' => $answers,
				);
			}
		}
		return array(
			'occurrence_id' => Forms::int( $in, 'occurrence_id' ),
			'quantities' => $quantities,
			'names' => $names,
			'attendees' => $attendees,
			'email' => Forms::text( $in, 'email' ),
				'method' => Forms::choice( $in, 'method', array_keys( Service::all_methods() ), '' ),
			'device' => Forms::text( $in, 'device', 40 ),
			'tendered_minor' => $tendered,
			'reference' => Forms::text( $in, 'reference', 100 ),
			'form_key' => Forms::text( $in, 'form_key', 64 ),
			'billing' => self::billing_input( $in ),
			// Optional seat choice for package components (only while "selbst wählen" is ticked).
			'seats' => Forms::flag( $in, 'seat_manual' ) ? self::seats_input( $in['seats'] ?? '' ) : array(),
		);
	}

	/**
	 * Field `seats` of the sale form (JSON {ticket_type_id: [seat_id, …]}, written by pos.js from the seat
	 * pickers) → ticket type id => seat ids; anything else is ignored (no seat choice).
	 *
	 * @param mixed $raw Field value.
	 * @return array<int,int[]>
	 */
	public static function seats_input( $raw ) {
		$data = is_string( $raw ) && strlen( $raw ) <= 4000 ? json_decode( $raw, true ) : null;
		$out = array();
		foreach ( is_array( $data ) ? $data : array() as $type_id => $seat_ids ) {
			if ( ! absint( $type_id ) || ! is_array( $seat_ids ) ) { continue; }
			$ids = array_values( array_filter( array_map( static function ( $id ) { return is_scalar( $id ) ? absint( $id ) : 0; }, $seat_ids ) ) );
			if ( $ids ) { $out[ absint( $type_id ) ] = $ids; }
		}
		return $out;
	}

	/** Billing fields of the POS form; null when only the preselected country is set. */
	private static function billing_input( array $in ) {
		$raw = is_array( $in['billing'] ?? null ) ? $in['billing'] : array();
		$billing = \PassCaptain\Billing::sanitize( $raw );
		$filled = array_filter( array_diff_key( $billing, array( 'country' => true ) ), 'strlen' );
		return $filled ? array( 'enabled' => true ) + $billing : null;
	}

	public static function handle_sell() {
		Forms::verify( 'wpcap_pos_sell' );
		$input = self::sale_input( Forms::post() );
		$result = Service::sell( $input );
		if ( is_wp_error( $result ) ) {
			Forms::finish( $result, '', self::back( array( 'occurrence_id' => $input['occurrence_id'] ) ) );
		}
		if ( ! empty( $result['device_pending'] ) ) {
			// Terminal payment running: the page shows its status (polled by pos.js).
			Forms::redirect( self::back( array( 'occurrence_id' => $input['occurrence_id'], 'device_sale' => (int) $result['sale']->sale_id ) ) );
		}
		Forms::redirect( self::back( array( 'occurrence_id' => $input['occurrence_id'], 'sale' => (int) $result['sale']->sale_id ) ) );
	}

	public static function handle_storno() {
		Forms::require_any_cap( array( Service::CAP ) ); // A145: no lookup before the capability check.
		$in = Forms::post();
		$sale_id = Forms::int( $in, 'sale_id' );
		Forms::verify( 'wpcap_pos_storno_' . $sale_id );
		$result = Service::storno( $sale_id, Forms::text( $in, 'reason' ), Forms::ids( $in, 'ticket_ids' ), Forms::text( $in, 'override_reason', 200 ) );
		$message = ! is_wp_error( $result ) && 'storno_pending' === $result->status ? __( 'Storno angelegt; es wartet auf Freigabe.', 'pass-captain' ) : __( 'Storno gebucht. Bitte Betrag auszahlen bzw. am Kartenterminal gutschreiben und den Stornobeleg drucken.', 'pass-captain' );
		Forms::finish( $result, $message, self::back() );
	}

	/** admin-post wpcap_pos_storno_packages: storno of whole packages of a sale (Service::storno_packages()). */
	public static function handle_storno_packages() {
		Forms::require_any_cap( array( Service::CAP ) ); // A145: no lookup before the capability check.
		$in = Forms::post();
		$sale_id = Forms::int( $in, 'sale_id' );
		Forms::verify( 'wpcap_pos_storno_packages_' . $sale_id );
		$result = Service::storno_packages( $sale_id, self::package_counts( $in ), Forms::text( $in, 'reason' ), Forms::text( $in, 'override_reason', 200 ), Forms::text( $in, 'form_key', 64 ) );
		$pending = ! is_wp_error( $result ) && (bool) array_filter( \PassCaptain\Refunds::for_order( (int) $result->order_id ), static function ( $refund ) { return 'pending_approval' === $refund['status']; } );
		$message = $pending ? __( 'Paket-Storno angelegt; er wartet auf Freigabe.', 'pass-captain' ) : __( 'Pakete storniert. Bitte Betrag auszahlen bzw. am Kartenterminal gutschreiben und den Auszahlungsbeleg drucken.', 'pass-captain' );
		Forms::finish( $result, $message, self::back() );
	}

	/** Field `packages[<id>]` of the package storno form → package id => number (> 0). */
	public static function package_counts( array $in ) {
		$out = array();
		foreach ( is_array( $in['packages'] ?? null ) ? $in['packages'] : array() as $package_id => $count ) {
			if ( absint( $package_id ) && is_scalar( $count ) && preg_match( '/^\d{1,4}$/', trim( (string) $count ) ) && (int) $count > 0 ) { $out[ absint( $package_id ) ] = (int) $count; }
		}
		return $out;
	}

	/**
	 * admin-post wpcap_pos_seats (GET, nonce wpcap_pos): seat data of a date for the seat choice of package
	 * components at the box office – the public seat map data (no order or customer data), also for dates whose
	 * online sale is over (Seating\Reservations::availability() for staff).
	 */
	public static function handle_seats() {
		check_admin_referer( 'wpcap_pos' );
		$occurrence_id = absint( $_GET['occurrence_id'] ?? 0 );
		if ( ! current_user_can( Service::CAP ) || ! Scope::can_occurrence( $occurrence_id, Service::CAP ) ) { wp_send_json_error( null, 403 ); }
		$data = \PassCaptain\Seating\PackageSeats::enabled() ? \PassCaptain\Seating\Reservations::availability( $occurrence_id, true ) : null;
		if ( null === $data ) { wp_send_json_error( null, 404 ); }
		nocache_headers();
		wp_send_json( $data );
	}

	/** Whether the current user may act on a sale of the given session (cashier or administrator). */
	private static function own_or_admin( $sale ) {
		if ( ! $sale ) { return false; }
		$session = Service::session( $sale->session_id );
		return $session && ( Shifts::is_cashier( $session, get_current_user_id() ) || current_user_can( 'manage_options' ) ) && Scope::can_order( $sale->order_id, Service::CAP );
	}

	public static function handle_finalize() {
		$sale_id = Forms::int( Forms::post(), 'sale_id' );
		Forms::verify( 'wpcap_pos_finalize_' . $sale_id );
		$sale = Service::sale( $sale_id );
		$result = self::own_or_admin( $sale ) ? Service::finalize( $sale_id ) : Forms::forbidden();
		Forms::finish( $result, __( 'Verkauf gebucht.', 'pass-captain' ), self::back( is_wp_error( $result ) ? array() : array( 'sale' => $sale_id ) ) );
	}

	/** admin-post fallback (no JavaScript): cancel a running terminal payment. */
	public static function handle_device_cancel() {
		$sale_id = Forms::int( Forms::post(), 'sale_id' );
		Forms::verify( 'wpcap_pos_device_' . $sale_id );
		$sale = Service::sale( $sale_id );
		$result = current_user_can( Service::CAP ) && self::own_or_admin( $sale ) ? Service::cancel_device_payment( $sale_id ) : Forms::forbidden();
		if ( is_array( $result ) && 'succeeded' === $result['status'] ) { Forms::redirect( self::back( array( 'occurrence_id' => (int) $sale->occurrence_id, 'sale' => $sale_id ) ) ); }
		$message = is_array( $result ) ? $result['message'] : '';
		Forms::finish( $result, '' !== $message ? $message : __( 'Zahlung am Terminal abgebrochen.', 'pass-captain' ), self::back( $sale ? array( 'occurrence_id' => (int) $sale->occurrence_id ) : array() ) );
	}

	/** admin-ajax wpcap_pos_device_status: polls the terminal payment of a sale (cashier or administrator). */
	public static function ajax_device_status() {
		$sale_id = absint( $_REQUEST['sale_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is per sale and verified on the next line.
		check_ajax_referer( 'wpcap_pos_device_' . $sale_id );
		$sale = self::device_sale_or_forbidden( $sale_id );
		self::send_device_state( Service::poll_device_payment( $sale_id ), $sale );
	}

	/** admin-ajax wpcap_pos_device_cancel: cancels the running terminal payment of a sale. */
	public static function ajax_device_cancel() {
		$sale_id = absint( $_REQUEST['sale_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is per sale and verified on the next line.
		check_ajax_referer( 'wpcap_pos_device_' . $sale_id );
		$sale = self::device_sale_or_forbidden( $sale_id );
		self::send_device_state( Service::cancel_device_payment( $sale_id ), $sale );
	}

	private static function device_sale_or_forbidden( $sale_id ) {
		$sale = Service::sale( $sale_id );
		if ( ! current_user_can( Service::CAP ) || ! self::own_or_admin( $sale ) ) {
			wp_send_json_error( array( 'message' => __( 'Keine Berechtigung.', 'pass-captain' ) ), 403 );
		}
		return $sale;
	}

	private static function send_device_state( $state, $sale ) {
		if ( is_wp_error( $state ) ) {
			$data = $state->get_error_data();
			wp_send_json_error( array( 'message' => $state->get_error_message() ), is_array( $data ) ? (int) ( $data['status'] ?? 400 ) : 400 );
		}
		if ( 'succeeded' === $state['status'] ) { $state['redirect'] = self::back( array( 'occurrence_id' => (int) $sale->occurrence_id, 'sale' => (int) $sale->sale_id ) ); }
		wp_send_json_success( $state );
	}

	public static function handle_storno_reject() {
		Forms::require_any_cap( array( Service::CAP ) );
		$sale_id = Forms::int( Forms::post(), 'sale_id' );
		Forms::verify( 'wpcap_pos_storno_reject_' . $sale_id );
		Forms::finish( Service::reject_storno( $sale_id ), __( 'Storno abgelehnt; der Verkauf bleibt bestehen.', 'pass-captain' ), self::back() );
	}

	public static function handle_receipt() {
		$sale = Service::sale( absint( $_GET['sale_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view with permission check.
		if ( ! self::can_view_sale( $sale ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		if ( ! Service::is_booked( $sale ) ) { wp_die( esc_html__( 'Für diesen Verkauf gibt es keinen Beleg, weil er nicht gebucht wurde.', 'pass-captain' ), 404 ); }
		\PassCaptain\Privacy\AccessLog::export( 'pos_receipt', 'pos_sale', (int) $sale->sale_id, array( 'storno' => ! empty( $_GET['storno'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		nocache_headers();
		echo Service::receipt_html( $sale->sale_id, ! empty( $_GET['storno'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.Security.NonceVerification.Recommended -- escaped in receipt_html.
		\PassCaptain\Http::end();
	}

	public static function handle_tickets() {
		$sale_id = Forms::int( Forms::post(), 'sale_id' );
		Forms::verify( 'wpcap_pos_tickets_' . $sale_id );
		$result = self::tickets_pdf( $sale_id );
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), 403 ); }
		\PassCaptain\Privacy\AccessLog::export( 'pos_tickets_pdf', 'pos_sale', $sale_id );
		Scope::send_download( $result['pdf'], $result['filename'], 'application/pdf' );
	}

	public static function handle_availability() {
		check_admin_referer( 'wpcap_pos' );
		$occurrence_id = absint( $_GET['occurrence_id'] ?? 0 );
		if ( ! Scope::can_occurrence( $occurrence_id, Service::CAP ) ) { wp_send_json_error( null, 403 ); }
		$out = array();
		foreach ( Service::ticket_types( $occurrence_id ) as $t ) { $out[ $t['ticket_type_id'] ] = $t['available']; }
		wp_send_json_success( $out );
	}

	/**
	 * SET-PC-39: checks the shift rules of the settings form through the settings register (tolerance,
	 * count mode, receipt language, blind count default); errors are reported, not corrected.
	 *
	 * @return array|\WP_Error key => value to store.
	 */
	/** Tolerance input in major units of the default currency → minor units; unreadable input stays text (reported by the register). */
	private static function tolerance_minor( $raw ) {
		$raw = is_scalar( $raw ) && '' !== trim( (string) $raw ) ? (string) $raw : '0';
		$minor = Forms::parse_money( $raw, Forms::currency_decimals( \PassCaptain\Localization::default_currency() ) );
		return null === $minor ? $raw : (int) $minor;
	}

	public static function check_shift_rules( array $in ) {
		$locale = trim( is_scalar( $in['boxoffice_receipt_locale'] ?? null ) ? (string) $in['boxoffice_receipt_locale'] : '' );
		if ( '' !== $locale && '' === \PassCaptain\Mail\Mailer::normalize_locale( $locale ) ) {
			return Forms::error( 'wpcap_pos_receipt_locale', __( '„Sprache der Kassenbons“: Bitte einen Sprachcode wie de_DE oder en_US angeben oder das Feld leer lassen.', 'pass-captain' ) );
		}
		$checked = \PassCaptain\SettingsSchema::check_many( array(
			// Form input in major units of the default currency (shown with Money::number in that currency).
			'boxoffice_difference_tolerance_minor' => self::tolerance_minor( $in['boxoffice_difference_tolerance_minor'] ?? '0' ),
			'boxoffice_count_mode' => $in['boxoffice_count_mode'] ?? 'amount',
			'boxoffice_receipt_locale' => $locale,
			'boxoffice_blind_default' => Forms::flag( $in, 'boxoffice_blind_default' ) ? 1 : 0,
		) );
		if ( is_wp_error( $checked ) ) { return $checked; }
		if ( (int) $checked['boxoffice_difference_tolerance_minor'] < 0 ) {
			return Forms::error( 'wpcap_pos_tolerance', __( '„Kassendifferenz ohne Begründung bis“ darf nicht negativ sein.', 'pass-captain' ) );
		}
		return $checked;
	}

	/**
	 * SET-PC-23 and the closing retries: checks cash rounding, denominations and the number of automatic
	 * retries through the settings register (errors are reported, not corrected).
	 *
	 * @return array|\WP_Error key => value to store.
	 */
	public static function check_cash_rules( array $in ) {
		$out = array();
		foreach ( array( 'boxoffice_cash_rounding', 'boxoffice_denominations' ) as $key ) {
			$value = \PassCaptain\SettingsSchema::validate_complete( $key, Forms::textarea( $in, $key, CashRounding::MAX_LENGTH + 1 ) );
			if ( is_wp_error( $value ) ) { return $value; }
			$out[ $key ] = $value;
		}
		$retries = \PassCaptain\SettingsSchema::validate( 'boxoffice_fiscal_closing_retries', $in['boxoffice_fiscal_closing_retries'] ?? 0 );
		if ( is_wp_error( $retries ) ) { return $retries; }
		$out['boxoffice_fiscal_closing_retries'] = (int) $retries;
		return $out;
	}

	public static function handle_settings() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		Forms::verify( 'wpcap_pos_settings' );
		$in = Forms::post();
		// SET-PC-P1-03: the same checks as import and WP-CLI (register entries of Modules\BoxOffice).
		$terminals = \PassCaptain\SettingsSchema::validate_complete( 'boxoffice_terminals', Forms::textarea( $in, 'boxoffice_terminals', TerminalRegistry::MAX_LENGTH + 1 ) );
		if ( is_wp_error( $terminals ) ) { Forms::finish( $terminals, '', self::back() ); }
		$footer = \PassCaptain\SettingsSchema::validate_complete( 'boxoffice_receipt_footer', Forms::text( $in, 'boxoffice_receipt_footer', 301 ) );
		if ( is_wp_error( $footer ) ) { Forms::finish( $footer, '', self::back() ); }
		$cashier = \PassCaptain\SettingsSchema::validate( 'boxoffice_receipt_cashier', $in['boxoffice_receipt_cashier'] ?? 'id' ); // SET-PC-01
		if ( is_wp_error( $cashier ) ) { Forms::finish( $cashier, '', self::back() ); }
		$rules = self::check_shift_rules( $in );
		if ( is_wp_error( $rules ) ) { Forms::finish( $rules, '', self::back() ); }
		$fiscal_countries = \PassCaptain\SettingsSchema::validate( 'boxoffice_fiscal_required_countries', $in['boxoffice_fiscal_required_countries'] ?? '' ); // SET-PC-05
		if ( is_wp_error( $fiscal_countries ) ) { Forms::finish( $fiscal_countries, '', self::back() ); }
		$cash = self::check_cash_rules( $in ); // SET-PC-23 and closing retries.
		if ( is_wp_error( $cash ) ) { Forms::finish( $cash, '', self::back() ); }
		// The earlier global confirmation is only shown (and can only be withdrawn) while it is on; it is never set again here.
		$legacy = Forms::flag( $in, 'boxoffice_cash_confirmed_shown' ) && ! Forms::flag( $in, 'boxoffice_cash_confirmed' ) ? array( 'boxoffice_cash_confirmed' => 0 ) : array();
		Settings::update( $rules + $cash + array(
			'boxoffice_receipt_prefix' => Service::clean_receipt_prefix( Forms::text( $in, 'boxoffice_receipt_prefix', 190 ) ),
			'boxoffice_receipt_footer' => $footer,
			'boxoffice_terminals' => $terminals,
			'boxoffice_receipt_cashier' => $cashier,
			'boxoffice_fiscal_closing' => Forms::flag( $in, 'boxoffice_fiscal_closing' ) ? 1 : 0,
			'boxoffice_fiscal_required_countries' => $fiscal_countries,
		) + $legacy );
		Audit::record( 'boxoffice_settings_saved', 'settings', 0, array( 'cash_confirmed' => (bool) Settings::get( 'boxoffice_cash_confirmed' ), 'fiscal_closing' => (bool) Settings::get( 'boxoffice_fiscal_closing' ), 'fiscal_closing_retries' => (int) Settings::get( 'boxoffice_fiscal_closing_retries', 0 ), 'fiscal_required_countries' => (string) Settings::get( 'boxoffice_fiscal_required_countries' ), 'cash_rounding' => (string) Settings::get( 'boxoffice_cash_rounding', '' ) ) );
		Forms::finish( true, __( 'Einstellungen gespeichert.', 'pass-captain' ), self::back() );
	}

	/** admin-post wpcap_pos_fiscal_confirm (SET-PC-05): confirms or withdraws the fiscal confirmation of one country. */
	public static function handle_fiscal_confirm() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		Forms::verify( 'wpcap_pos_fiscal_confirm' );
		$in = Forms::post();
		$country = strtoupper( Forms::text( $in, 'country', 2 ) );
		if ( Forms::flag( $in, 'revoke' ) ) {
			Service::revoke_fiscal_country( $country );
			Forms::finish( true, __( 'Bestätigung zurückgenommen.', 'pass-captain' ), self::back() );
		}
		$result = Service::confirm_fiscal_country( $country, Forms::text( $in, 'phrase', 60 ) );
		Forms::finish( is_wp_error( $result ) ? $result : true, __( 'Bestätigung gespeichert.', 'pass-captain' ), self::back() );
	}
}
