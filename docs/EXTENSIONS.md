# Erweiterungen, Kern frei und Premium-Add-on

Pass Captain ist als Kern-Plugin vollständig frei (GPL-2.0-or-later): ohne Lizenzprüfung, ohne gesperrte oder zeitlich begrenzte Funktionen und ohne eigenen Update-Server – Updates kommen von WordPress.org. Alles, was der Kern heute ausliefert, bleibt dauerhaft frei (Inventar und Regeln: [FREE-PREMIUM.md](FREE-PREMIUM.md), Entscheidung vom 13.11.2026). Premiumfunktionen gibt es nur im **separaten Add-on** `pass-captain-pro` mit eigenem Shop, eigenem Updater und eigener Lizenz; **nur das Add-on spricht mit WP License Captain**. Der Kern enthält keinen Lizenzclient, keine Route `wplc/v1`, keinen Header `Update URI` und keine eigenen Update-Filter – `tests/license-guard.php` erzwingt das in der CI.

Das Add-on und andere Erweiterungen docken nur über öffentliche, versionierte Schnittstellen an: die öffentliche Add-on-API (Einstieg `wpcap_loaded`, Admin-Seiten, Einstellungs-Tabs, Checkout, Berichte, Exporte, PDF, Mail und REST; [HOOKS.md](HOOKS.md#öffentliche-add-on-api), Vertrag `addon` 1.0.0), Adapter-Verträge ([CONTRACTS.md](CONTRACTS.md)) und den Connector-Vertrag `PassCaptain\Integrations\ConnectorInterface`; Adapter werden über `wp_pass_captain_connectors_v1` registriert und nur ausgeführt, wenn ihr Schlüssel in der site-lokalen Option `wpcap_enabled_connectors` freigegeben wurde (geschaltet seit Vertrag 1.4.0 über `wpcap_set_connector_enabled()`, nicht durch Schreiben der Option). Erweiterungen dürfen bestehende Tickets und Einlass nie sperren – auch nicht, wenn ein externer Dienst, der Lizenzserver oder die Add-on-Lizenz ausfällt; dann ist nur die jeweilige Add-on-Funktion aus.

Hintergrundadapter können idempotente Jobs über `PassCaptain\Jobs::enqueue()` einplanen. Ein Handler registriert einen Filter auf `wpcap_process_job` und gibt `true` zurück, wenn der Job erfolgreich und wiederholbar verarbeitet wurde; andernfalls (auch bei einer Exception) wird er mit Backoff erneut versucht und nach acht Läufen als `dead_letter` markiert. Jobs laufen mindestens einmal – Handler müssen idempotent sein (siehe [OPERATIONS.md](OPERATIONS.md#garantien-bei-worker-fehlern-und-neustarts-a188)).

## Erweiterungen und Add-ons: Grundsätze

Pass Captain ist als Kern-Plugin vollständig frei (GPL-2.0-or-later) und hängt von keinem externen
Lizenzserver ab. Premiumfunktionen gehören in ein **getrenntes Add-on-Plugin**, das nur über die hier
beschriebenen Erweiterungspunkte andockt (Entscheidung vom 13.11.2026, siehe
[FREE-PREMIUM.md](FREE-PREMIUM.md)). Das Kern-Plugin enthält keinen Lizenzclient, keine Rechteprüfung,
keinen eigenen Updater und keinen kommerziellen Feature-Schalter; der Wächtertest
`tests/guard/no-license-code.php` sichert das in der CI ab.

Grundsätze für Add-ons:

- Nur öffentliche Hooks, Verträge und Klassen dieser Seite und aus [HOOKS.md](HOOKS.md) verwenden, keine
  direkten Schreibzugriffe auf `wpcap_*`-Tabellen. Zahlungs- und Ticketzustände ändern sich ausschließlich über
  `Orders::confirm_external_payment()`, `Orders::cancel_order()` und die Dienste unten.
- Hooks mit Suffix `_v1` sind versionierte Verträge: inkompatible Änderungen bekommen einen neuen Namen
  (`_v2`), der alte bleibt mindestens eine Hauptversion lang erhalten. Hooks mit Präfix `wpcap_` sind stabile
  Erweiterungspunkte; Änderungen stehen im `CHANGELOG.md`.
- Fällt das Add-on, seine Lizenz oder ein externer Dienst aus, dürfen Tickets, Einlass und Daten des Kerns
  nicht gesperrt werden. Das Add-on schaltet dann nur seine eigenen Funktionen ab.
- Ladezeitpunkt: Der Kern registriert seine Module auf `plugins_loaded` (Priorität 10). Filter wie
  `wpcap_modules`, `wpcap_payment_gateways` oder `wpcap_sms_providers` registriert das Add-on deshalb direkt
  beim Laden seiner Hauptdatei oder spätestens auf `plugins_loaded` mit Priorität < 10.
- Mindestversion des Kerns prüfen: `defined( 'WPCAP_VERSION' ) && version_compare( WPCAP_VERSION, 'x.y', '>=' )`;
  sonst mit Admin-Hinweis aussteigen. Welche Version welchen Erweiterungspunkt bringt, steht unter
  [Versionen der Erweiterungspunkte](#versionen-der-erweiterungspunkte).

## Versionen der Erweiterungspunkte

Ein Add-on erkennt die vorhandenen Erweiterungspunkte an zwei Konstanten der Hauptdatei `pass-captain.php`:

- `WPCAP_VERSION` ist die Plugin-Version. Die Tabelle unten nennt zu jedem versionierten Erweiterungspunkt
  die Plugin-Version, seit der er besteht. Wer einen Punkt mit „seit 1.5.0“ braucht, setzt Pass Captain 1.5.0 voraus.
- `WPCAP_CONTRACT_VERSION` ist die Version des Erweiterungsvertrags (seit 1.5.0 definiert; fehlt die Konstante,
  läuft Plugin 1.4.0 oder älter). Die erste Stelle steigt, wenn ein Erweiterungspunkt entfernt oder unverträglich
  geändert wird; die zweite Stelle steigt, wenn Erweiterungspunkte dazukommen; die dritte bei Klarstellungen ohne
  Änderung des Verhaltens.
- Abkündigung (Suite-Regel R-3.7, Suite-Spezifikation 1.0.0 vom 30.11.2026): Eine abgekündigte Action bleibt mindestens
  zwei MINOR-Versionen von `WPCAP_CONTRACT_VERSION` **und** mindestens sechs Monate bestehen und feuert in dieser Zeit
  weiter über `do_action_deprecated()`; es gilt, was später endet. Erst danach darf sie mit einem MAJOR-Sprung entfallen.

| `WPCAP_CONTRACT_VERSION` | Plugin-Version | Inhalt |
|---|---|---|
| 1.0.0 (nachträglich benannt, Konstante fehlt) | bis 1.4.0 | die Erweiterungspunkte mit „seit“ kleiner als 1.5.0 |
| 1.1.0 | 1.5.0 | zusätzlich alle Erweiterungspunkte mit „seit 1.5.0“ |
| 1.2.0 | 1.6.0 | zusätzlich das Leistungsdatum in `Api\Invoices::get()`: `service_date` (Y-m-d, nur wenn alle Positionen dasselbe Datum haben, sonst leer) und `service_period` (`start`/`end`, immer gesetzt) je Dokument, `service_date`/`service_date_end` je Position (PASS-INV-15; lokales Datum des Termins). Rechnungen vor 1.2.0 nehmen den Zeitraum aus den Terminen der Bestellung, ohne Datum je Position. |
| 1.3.0 | 1.6.0 | zusätzlich die [Lesefassade für Zustände](#lesefassade-für-zustände) (`PassCaptain\Api\ReadFacade`, `wpcap_get_*_state()`); additiv, deshalb nur die zweite Stelle |
| 1.4.0 | 1.7.0 | zusätzlich der Gutschein-Abgleich `PassCaptain\Integrations\Vouchers\Reconciliation::orders()` (`Reconciliation::VERSION` 1, [VOUCHERS.md](VOUCHERS.md#abgleich-für-das-gutscheinsystem-reconciliation-vertrag-v1)); der [Lesedienst für Connectoren](#lesedienst-für-connectoren) (`PassCaptain\Api\TicketDetails`, `wpcap_get_ticket_details()`, `wpcap_get_order_ticket_details()`; Capability `wpcap_read_holder_email`), der [Protokolleintrag eines Connectors](#protokolleintrag-eines-connectors) (`wpcap_connector_audit()`) und die [Freigabe eines Connectors](#freigabe-eines-connectors-opt-in) (`wpcap_set_connector_enabled()`, `wpcap_is_connector_enabled()`) (PASS-E17-01); außerdem die öffentlichen Aktionsfunktionen `wpcap_resend_ticket_mail()`, `wpcap_revoke_ticket()`, `wpcap_cancel_event()`, `wpcap_reschedule_occurrence()`, `wpcap_confirm_attendance()` (`PassCaptain\Api\Actions`, Vertrag `actions` 1.0.0, [CONTRACTS.md](CONTRACTS.md#öffentliche-aktionsfunktionen-pc-7)); die Filter `wp_pass_captain_settings_schema_v1` (Einstellungsregister), `wp_pass_captain_country_presets_v1` (Länderprofile, [HOOKS.md](HOOKS.md)) und `wp_pass_captain_payment_rules_v1` (Regeln für Zahlungsarten, [HOOKS.md](HOOKS.md)) sowie `wp_pass_captain_invoice_number_v1` (Belegnummer nach dem Nummernmuster, SET-PC-03, [HOOKS.md](HOOKS.md#rechnungsdaten)). Entfernt (Suite-Entscheidung D13, PC-7): der Workflow-Providervertrag `wp_pass_captain_workflow_provider_v1` samt Workflow-Commands und Mail-Übergabe – er wurde von Workflow Captain nie genutzt (dessen Adapter arbeitet nur mit den Actions und der Lesefassade); deshalb kein Sprung der ersten Stelle |
| 1.5.0 | 1.7.0 | zusätzlich im [Lesedienst für Connectoren](#lesedienst-für-connectoren) (C9, Wunsch des LearnBoating-Ticket-Connectors): auf Anfrage der Veranstaltungsort am Termin (`include_location` → `location`, `venue_country`) und das Kennzeichen „Inhaber gewechselt“ (`include_holder_changes` → `holder_changed`, `holder_change_count`); die Ticket-IDs je Termin, Event oder Ticketart `wpcap_get_ticket_ids()` (`TicketDetails::ticket_ids()`) und die Liste der Events mit Ticketarten, auch ohne künftige Termine, `wpcap_get_event_catalog()` (`TicketDetails::catalog()`). Additiv: ohne die neuen Argumente liefern `wpcap_get_ticket_details()` und `wpcap_get_order_ticket_details()` genau die Arrays von 1.4.0 |
| 1.6.0 | 1.7.0 | zusätzlich (P6-06, damit Pass Captain Pro keine Kern-Interna mehr aufruft) die öffentlichen Aktionsfunktionen `wpcap_reissue_ticket()`, `wpcap_undo_checkin()` und `wpcap_check_in_code()` (Vertrag `actions` 1.1.0, [CONTRACTS.md](CONTRACTS.md#öffentliche-aktionsfunktionen-pc-7)), die Lesefunktionen `wpcap_get_payment_instructions()` und `wpcap_get_order_limits()` (`PassCaptain\Api\OrderInfo`, [unten](#zahlungshinweis-und-bestellgrenzen)) sowie in der [Lesefassade](#lesefassade-für-zustände) der Schlüssel `order_reference` (kurze Bestellnummer) in `wpcap_get_order_state()`; außerdem (P6-06b, gleicher Schritt) die Aktionen `wpcap_create_order()` und `wpcap_cancel_order()` (Bestellung im Auftrag einer Käuferin über den regulären Checkout-Dienst mit Idempotenz bzw. Stornierung unbezahlter Bestellungen; auch mit geprüftem API-Key `api_request`), die Lesefunktionen `wpcap_get_order_items()` und `wpcap_get_checkout_options()` ([unten](#bestellen-für-add-ons-p6-06b)) und `wpcap_api_request_key()` (der von `wpcap_api_request_can()` geprüfte Key, nie das Geheimnis). Additiv: bestehende Funktionen und Schlüssel bleiben unverändert |
| 1.7.0 | 1.7.0 | zusätzlich für die Einstellungsseite die Aktion `wp_pass_captain_settings_saved_v1` (nach dem Speichern), das Feldmerkmal `storage` => `external` und das Merkmal `tab` von Add-on-Abschnitten in `wp_pass_captain_settings_sections_v1` (SET-PC-07); die [Werbe-Einwilligung beim Kauf](#werbe-einwilligung-beim-kauf) `wpcap_has_marketing_consent()`, `wpcap_withdraw_marketing_consent()` und die Action `wpcap_marketing_consent_changed`; Vertrag `actions` 1.2.0 ([CONTRACTS.md](CONTRACTS.md#öffentliche-aktionsfunktionen-pc-7)): `wpcap_revoke_ticket()` mit `$args['release_capacity']` (Ergebnis `capacity_released`), `retry_after` (Sekunden oder `null`) in Scanergebnissen von `wpcap_check_in_code()` mit `retry_later` und in Fehlern mit Status 503; der Filter `wpcap_connector_audit_limit` für das Ratenlimit von `wpcap_connector_audit()` ([unten](#protokolleintrag-eines-connectors)). Additiv: ohne die neuen Argumente verhalten sich alle Funktionen wie in 1.6.0 |
| 1.8.0 | 1.7.0 | zusätzlich aus der Prüfphase der Einstellungen (SET-PC-P1 bis P6): der Filter `wpcap_financial_retention_minimum( int $minimum, string $country )` (Untergrenze der Aufbewahrung von Rechnungen je Verkäuferland), das Registermerkmal `max_length` für Textfelder (längere Werte sind ein Fehler statt still gekürzt) und Felder vom Typ `secret` aus Add-on-Abschnitten werden immer verschlüsselt gespeichert (siehe „Feldtyp `secret`“ unter „Ohne Modulklasse: Menü und Einstellungen“); `Settings::get()` liefert für solche Add-on-Geheimnisse den entschlüsselten Wert; außerdem für Add-ons `wpcap_get_checkout_options()` mit Mindestalter (`age_confirmation`, `min_age`, `age_confirmation_text`) und `legacy_idempotency.key` bis 191 Zeichen |
| 1.9.0 | 1.7.0 | zusätzlich in der Beleg-Schnittstelle der eigene Stornobeleg stornierter Rechnungskorrekturen (P2-05): Typ `correction_reversal` (`Api\Invoices::TYPE_CORRECTION_REVERSAL`), Status `reversed` (`STATUS_REVERSED`), Felder `reversal_number`/`reversed_at` der Korrektur, `correction_reversals[]` der Rechnung und der Typ `correction_reversal` in `wp_pass_captain_invoice_created_v1` |
| 1.10.0 | 1.7.0 | zusätzlich Tickets im Kundenkonto (PASS-FE-04): Shortcode `[wpcap_my_tickets]`, Filter `wpcap_account_tickets_endpoint` (Endpunkt in „Mein Konto“ von WooCommerce), Kontext `account_tickets` für `wpcap_page_no_store`; Selbstbedienungsregeln für Teilnehmername und -E-Mail (Fehler `wpcap_attendee_field_locked`) |
| 1.11.0 | 1.7.0 | zusätzlich (Pro-Prüfung Runde 3): Zugangscodes in `campaign_codes` auf vertrauten Kanälen (u. a. `api`) angenommen; `field_key`/`ticket_type_id`/`position`/`index` in Teilnehmerfehlern von `wpcap_create_order()`; `outside_entry_window` nach Fensterende dauerhaft (`retry_later` false); `retry_after` beim Hilfscode-Limit (429); `min_age` in `wpcap_get_checkout_options()` auch ohne Altersbestätigung |
| 1.12.0 | 1.7.0 | zusätzlich (Entscheidungen der Inhaberin vom 30.11.): Filter `wpcap_cancellation_fee`, REST `POST /orders/{id}/cancel-quote` und `/cancel` (Fehler `wpcap_cancel_amount_changed`, `wpcap_refund_amount_changed`), `ServiceFee::config()`-Schlüssel `ticket_*`; Ticketart-Typ `package` mit `components` (öffentlicher REST-Vertrag 1.4, Fehler `wpcap_package_component_conflict`); Offline-Vertrag 1.2 (Pässe, `pass_limit_reached`, Filter `wpcap_offline_package_extra`, `wpcap_offline_conflict_result`); Kassensperre `wp_pass_captain_boxoffice_fiscal_required_v1`, `wpcap_boxoffice_fiscal_ready`, `wpcap_swiss_qr_bill_data`; Capability `wpcap_manage_settings`, Feldtyp `roles`, Klasse `PassCaptain\NetworkDefaults` mit vier Netzwerk-Hooks `wp_pass_captain_network_*_v1`, `wpcap_translation_docs_url`; `wpcap_service_refund_external`, Store-API-Daten `wpcap_service`; `wpcap_attendee_list_chunk` auch für die Ticketlisten-CSV |
| 1.13.0 | 1.7.0 | zusätzlich (Pro-Prüfung zu 1.11.0): `not_valid_today` und `daily_limit_reached` ohne weiteren gültigen Tag dauerhaft (`retry_later` false, `retry_after` null); Konstante `Actions::SCAN_RESULTS_MAY_BE_FINAL` nennt die `later`-Ergebnisse, die dauerhaft werden können |
| 1.14.0 | 1.7.0 | zusätzlich (Pro-Prüfung zu 1.12.0/1.13.0): Einstellungsfelder von Add-ons (Quelle `addon`/`unknown`) ohne eigene `capability` verlangen `manage_options`; `wpcap_create_order()` nennt den Grund `package_component_conflict` (`actions` 1.3.0, vorher `not_allowed`); `wpcap_get_event_catalog()` liefert je Ticketart `components`; Rechnungslinks von Add-ons (`wp_pass_captain_invoice_links_v1`, Ziel `account_tickets` mit `user_id`) in „Mein Konto → Tickets“ und Prüfung `Api\Invoices::for_account_user()` (Entscheidung der Inhaberin vom 07.12.2026) |
| 1.15.0 | 1.7.0 | Webhook-Bestellfeld `order_type` (E18-3), Berichtsdaten `noshow_fees`, `swiss_qr` mit `payable` in `Api\Invoices::get()`, Leistungsdatum an Korrektur- und Stornopositionen (PASS-INV-15); Teilnehmereinträge mit Paket-ID abgelehnt (`reason` `package_attendee`), Druck-Platzhalter `{field:}` folgen `wpcap_pii_can_view_answer`, .ics bei Übertragung, Zuweisung und Umbuchung, Kassenzeilen `kind`/`contents` |
| 1.16.0 | 1.7.0 | eine Schutzklasse für ausgehende Anfragen `OutboundHttp` (`validate_url()`, `fetch()`, `pin_entries()`, `is_local_ip()`, Richtlinien `allow_local`/`no_exceptions`/`max_timeout`; `Security\OutboundHttp` veraltet; `wpcap_outbound_http_exceptions` gilt nicht für vom Admin eingetragene Ziele) (N03); WooCommerce-Zeitfenster: `ServiceSlotPicker`, `ServiceSlotOrders`, Store-API-Produktdaten `extensions.wpcap.service_slots`, REST-Bestellposition `_wpcap_service_slot_id` (`wpcap_service_slot_invalid`, `wpcap_service_slot_locked`), Teilnehmerfelder für Zeitfensterzeilen (FE17-W1 bis W3) |
| 1.17.0 | 1.7.0 | Entscheidungen der Inhaberin vom 07.12.2026: No-Show-Gebühren außerhalb des Abrechnungsumsatzes (`totals.noshow_fees`), Leistungszeitraum der Abrechnung (`service_period`, Leistungsdatum je Position), Partner-API `/reports` `noshow_fees`, `/orders` `order_type`, `/settlements` `service_period` und `noshow_fees`, Netzwerkbericht `noshow_fees`, Connector-Vertrag 1.3.0 (`order_type`); Umtausch von Paket-Tickets nur innerhalb ihrer Ticketart (`wpcap_exchange_package`, `package_line_conflict`), WooCommerce-Paketsteuer nach Bestandteilen, `admission_ticket_count` (`actions` 1.4.0) |
| 1.18.0 | 1.7.0 | Pakete: Ticketart einzeln und im Paket in einer Bestellung (Schema 3.18.7 `wpcap_tickets.item_id`, `package_id` in `wpcap_get_order_items()`, `package_component_conflict` entfällt), ganze Pakete erstatten (Schema 3.18.8 `wpcap_refunds.line_units`, Webhook `refund.packages`), Webhook `admission_ticket_count` (`order.paid`/`order.cancelled`/`refund.reversed` 1.2, `order.refunded` 1.3), Platzwahl je Saalplan-Bestandteil (`seats` in `wpcap_create_order()`, sieben Gründe `seat_*`, `components[].seated`; `actions` 1.5.0, `public` 1.5); Kauf-Ereignis fürs Tracking auf der Rückkehrseite |
| 1.19.0 | 1.7.0 | Fiskalisierung: fehlgeschlagenen Kassenabschluss erneut senden (automatische Wiederholungen `boxoffice_fiscal_closing_retries`), Fiskal-Profilvorlagen je Land und Kanal (Filter `wp_pass_captain_fiscal_profile_templates_v1`, REST `GET /fiscal/profile-templates`), Bargeld-Rundung und Stückelung je Währung (`rounding_minor` an Kassenverkauf und -bewegung), Rechnungslayout und Pflichtangaben (Schlüssel `layout` der Rechnungsdaten), zusätzliche Einwilligungen im Checkout (`public` 1.6: `checkout_consents` in `POST /checkout`, 400 `wpcap_consent_required`; Store API `extensions.wpcap.checkout_consents`). Nur Ergänzungen. |
| 1.20.0 | 1.7.0 | Einwilligungsstatus lesen (PC-4b): `wpcap_get_order_consent_state()`, `wpcap_get_ticket_consent_state()` (`ReadFacade::order_consents()`/`ticket_consents()`) – nur Status (`granted`/`withdrawn`/`never_given`), Textversion und Zeitpunkt, keine Kontaktdaten; Widerruf von Checkout-Einwilligungen im Bestellportal und im Admin (Protokoll in `wpcap_consent_log`). Nur Ergänzungen. |
| 1.21.0 | 1.7.0 | Rechtstexte (Entscheidungen der Inhaberin vom 08.12.2026): Kleinunternehmer-Hinweis außerhalb DE/AT als Pflichteingabe (SET-PC-25, Fehler `wpcap_small_business_note_required` beim Speichern von Einstellungen und Veranstaltern), Widerrufshinweis bei neuen Installationen leer mit Admin-Hinweis, Schwelle der Rechnungsadresse je Währung (`billing_required_threshold_by_currency`; der Filter `wpcap_billing_required_threshold` erhält den Wert der Währung, falls gesetzt), Veranstalter-Schnappschuss je Bestellung (§ 312f BGB). Nur Ergänzungen. |
| 1.22.0 | 1.7.0 | Ein Einwilligungsprotokoll für beide Arten von Einwilligungsfeldern (E-17, Entscheidung der Inhaberin vom 25.11.2026, Schema 3.18.9): `wpcap_consent_granted`/`wpcap_consent_withdrawn` feuern auch für Felder vom Typ „Einwilligung“ und erhalten als zweites Argument den Einwilligungsdatensatz (`object $consent`); Webhooks `consent.*` für beide Feldarten; Connector-Vertrag 1.4.0 (`consent_granted`, `consent_withdrawn`). Die öffentlichen Methoden von `Sales\Consents` bleiben als Hüllen über dem Protokoll bestehen (`consent_id` = Protokoll-ID der Erteilung, `subject_email` leer). Nur Ergänzungen. |
| 1.23.0 | 1.7.0 | Die [Kundenübersicht für Helpdesk-Plugins](#kundenübersicht-für-helpdesk-plugins-customer-360) (Schema 3.18.10, `PassCaptain\Api\Customers`): `wpcap_get_customer_tickets()` (Tickets und Festivalpässe einer Kundin nach E-Mail oder Benutzer-ID), `wpcap_get_member_passes()` (Mitgliedspässe einer E-Mail-Adresse ohne die Grenze der 200 neuesten Pässe), `wpcap_extend_member_pass()` (Verlängerung mit Vier-Augen-Prinzip wie beim Ausstellen; Fehler `wpcap_forbidden`, `wpcap_invalid_customer`, `wpcap_pass_not_found`, `wpcap_reason_required`, `wpcap_invalid_date`, `wpcap_pass_not_extendable`), die Action `wpcap_member_pass_extended`, an `GET /member-passes` der Parameter `email` und das Feld `pending_extension`; `POST /member-passes/{id}/approve` bzw. `/reject` entscheiden auch über eine beantragte Verlängerung (Antwort `status` `extended` mit `valid_until`). Nur Ergänzungen. |

**Jede Erweiterung hebt die zweite Stelle (ab Vertrag 1.7.0):** Ab jetzt bekommt jeder neue Hook, jedes neue Argument
oder Ergebnisfeld einer öffentlichen Funktion und jedes neue Merkmal eines Feldes oder Abschnitts einen eigenen
MINOR-Schritt von `WPCAP_CONTRACT_VERSION`, auch wenn die Plugin-Version gleich bleibt – nichts wird mehr in eine schon
genannte Version nachgetragen (wie bisher die Einstellungspunkte am Ende von 1.6.0). Ein Add-on wie Pass Captain Pro
erkennt eine Funktion damit allein über `version_compare( WPCAP_CONTRACT_VERSION, 'x.y.0', '>=' )`.

**Eine Bedeutung je Version (PC-8):** `1.2.0` bedeutet nur das Leistungsdatum in `Api\Invoices::get()`, `1.3.0` die
Lesefassade `wpcap_get_*_state()`. Der Arbeitsstand `claude/plugin-todo-liste-2a83v4`, auf dem `1.2.0` schon „Lesefassade“
hieß, wurde nie veröffentlicht; maßgeblich ist allein diese Tabelle. Wer die Lesefassade braucht, prüft auf `1.3.0` (und
zusätzlich `function_exists( 'wpcap_get_ticket_state' )`), nicht auf `1.2.0`.

```php
$ok = defined( 'WPCAP_VERSION' ) && version_compare( WPCAP_VERSION, '1.5.0', '>=' )
	&& defined( 'WPCAP_CONTRACT_VERSION' ) && version_compare( WPCAP_CONTRACT_VERSION, '2.0.0', '<' );
```

Die Lesefassade kam als Nachtrag in den noch nicht veröffentlichten Stand 1.5.0. Wer sie braucht, prüft deshalb die
Vertragsversion, nicht die Plugin-Version:

```php
$has_read_facade = defined( 'WPCAP_CONTRACT_VERSION' ) && version_compare( WPCAP_CONTRACT_VERSION, '1.3.0', '>=' )
	&& version_compare( WPCAP_CONTRACT_VERSION, '2.0.0', '<' );
```

Der Kern fragt umgekehrt nie, ob ein Add-on aktiv oder lizenziert ist: Er feuert seine Hooks immer und verhält
sich ohne Callbacks unverändert. Der Test `tests/integration/modules/zzzzzzzz_r16_contract.php` prüft, dass diese
Tabelle jeden versionierten Hook des Codes enthält und keinen nennt, den es nicht gibt.

| Erweiterungspunkt | seit Plugin-Version |
|---|---|
| `wp_pass_captain_admin_menu_built_v1` | 1.5.0 |
| `wp_pass_captain_admin_menu_icon_v1` | 1.5.0 |
| `wp_pass_captain_admin_menu_title_v1` | 1.5.0 |
| `wp_pass_captain_admin_menu_v1` | 1.5.0 |
| `wp_pass_captain_admin_occurrence_sections_v1` | 1.5.0 |
| `wp_pass_captain_api_scopes_v1` | 1.5.0 |
| `wp_pass_captain_availability_changed_v1` | 1.5.0 |
| `wp_pass_captain_brand_logo_v1` | 1.5.0 |
| `wp_pass_captain_brand_name_v1` | 1.5.0 |
| `wp_pass_captain_checkin_service_v1` | 1.2.0 |
| `wp_pass_captain_checkout_allowed_v1` | 1.5.0 |
| `wp_pass_captain_checkout_legal_html_v1` | 1.5.0 |
| `wp_pass_captain_connector_error_v1` | 0.3.0 |
| `wp_pass_captain_connectors_v1` | 0.3.0 |
| `wp_pass_captain_currencies_v1` | 1.5.0 |
| `wp_pass_captain_delayed_payment_hold_minutes_v1` | 1.5.0 |
| `wp_pass_captain_email_template_v1` | 0.2.0 |
| `wp_pass_captain_event_card_html_v1` | 1.5.0 |
| `wp_pass_captain_export_rows_v1` | 1.5.0 |
| `wp_pass_captain_export_types_v1` | 1.5.0 |
| `wp_pass_captain_http_connector_data_v1` | 1.5.0 |
| `wp_pass_captain_invoice_created_v1` | 1.5.0 |
| `wp_pass_captain_invoice_links_v1` | 1.5.0 |
| `wp_pass_captain_invoice_mail_attachments_v1` | 1.5.0 |
| `wp_pass_captain_lock_wait_timeout_v1` | 1.5.0 |
| `wp_pass_captain_pos_device_payment_completed_v1` | 1.5.0 |
| `wp_pass_captain_pos_device_payment_failed_v1` | 1.5.0 |
| `wp_pass_captain_pos_device_payment_started_v1` | 1.5.0 |
| `wp_pass_captain_pos_device_timeout_v1` | 1.5.0 |
| `wp_pass_captain_pos_payment_devices_v1` | 1.5.0 |
| `wp_pass_captain_print_batch_limit_v1` | 1.5.0 |
| `wp_pass_captain_process_job_v1` | 0.3.0 |
| `wp_pass_captain_qr_key_rotated_v1` | 1.5.0 |
| `wp_pass_captain_refund_failed_v1` | 1.5.0 |
| `wp_pass_captain_report_data_v1` | 1.5.0 |
| `wp_pass_captain_report_metrics_v1` | 1.5.0 |
| `wp_pass_captain_report_tabs_v1` | 1.5.0 |
| `wp_pass_captain_review_provider_v1` | 1.5.0 |
| `wp_pass_captain_scanner_adapters_v1` | 1.5.0 |
| `wp_pass_captain_settings_defaults_v1` | 1.5.0 |
| `wp_pass_captain_settings_sections_v1` | 1.5.0 |
| `wp_pass_captain_settings_saved_v1` | 1.7.0 |
| `wp_pass_captain_network_settings_saved_v1` | 1.7.0 |
| `wp_pass_captain_network_settings_form_v1` | 1.7.0 |
| `wp_pass_captain_network_defaults_for_site_v1` | 1.7.0 |
| `wp_pass_captain_network_defaults_applied_v1` | 1.7.0 |
| `wp_pass_captain_settings_schema_v1` | 1.7.0 |
| `wp_pass_captain_country_presets_v1` | 1.7.0 |
| `wp_pass_captain_payment_rules_v1` | 1.7.0 |
| `wp_pass_captain_invoice_number_v1` | 1.7.0 |
| `wp_pass_captain_boxoffice_fiscal_required_v1` | 1.7.0 |
| `wp_pass_captain_fiscal_profile_templates_v1` | 1.7.0 |
| `wp_pass_captain_ticket_mail_inline_max_v1` | 1.5.0 |
| `wp_pass_captain_ticket_read_v1` | 1.5.0 |
| `wp_pass_captain_ticket_mail_list_max_v1` | 1.5.0 |
| `wp_pass_captain_ticket_pdf_limits_v1` | 1.5.0 |
| `wp_pass_captain_ticket_pdf_max_tickets_v1` | 1.5.0 |
| `wp_pass_captain_ticket_service_v1` | 1.0.0 |
| `wp_pass_captain_voucher_provider_v1` | 0.1.0 |
| `wp_pass_captain_voucher_tickets_revoked_v1` | 1.2.0 |
| `wp_pass_captain_waitlist_ip_limit_v1` | 1.5.0 |
| `wp_pass_captain_wallet_provider_v1` | 0.2.0 |
| `PassCaptain\Api\Invoices` (`get()`, `VERSION`), `wpcap_get_invoice()` | 1.5.0 |
| `PassCaptain\Api\Tickets::get()`, `wpcap_get_ticket()` (Vertrag `ticket_read`, [CONTRACTS.md](CONTRACTS.md#ticket-lesevertrag-v1)) | 1.5.0 |
| `PassCaptain\Api\ReadFacade` (`order()`, `ticket()`, `refund()`, `occurrence()`, `event()`, `VERSION`), `wpcap_get_order_state()`, `wpcap_get_ticket_state()`, `wpcap_get_refund_state()`, `wpcap_get_occurrence_state()`, `wpcap_get_event_state()` | 1.5.0 (Vertrag 1.3.0) |
| `PassCaptain\Api\TicketDetails` (`ticket()`, `order()`, `VERSION`, `EMAIL_CAP`), `wpcap_get_ticket_details()`, `wpcap_get_order_ticket_details()` | 1.6.0 (Vertrag 1.4.0) |
| `PassCaptain\Api\TicketDetails::ticket_ids()`, `catalog()`, `wpcap_get_ticket_ids()`, `wpcap_get_event_catalog()`; Argumente `include_location`, `include_holder_changes` | 1.7.0 (Vertrag 1.5.0) |
| `PassCaptain\Integrations\ConnectorAudit::record()`, `wpcap_connector_audit()` | 1.6.0 (Vertrag 1.4.0) |
| `PassCaptain\Integrations\ConnectorRegistry::set_enabled()`, `is_enabled()`, `is_registered()`, `wpcap_set_connector_enabled()`, `wpcap_is_connector_enabled()` | 1.6.0 (Vertrag 1.4.0) |
| `PassCaptain\Api\Actions` (`resend_ticket_mail()`, `revoke_ticket()`, `cancel_event()`, `reschedule_occurrence()`, `confirm_attendance()`, `VERSION`), `wpcap_resend_ticket_mail()`, `wpcap_revoke_ticket()`, `wpcap_cancel_event()`, `wpcap_reschedule_occurrence()`, `wpcap_confirm_attendance()` | 1.7.0 (Vertrag 1.4.0) |
| `wpcap_has_marketing_consent()`, `wpcap_withdraw_marketing_consent()`, Action `wpcap_marketing_consent_changed` ([Werbe-Einwilligung](#werbe-einwilligung-beim-kauf)) | 1.7.0 (Vertrag 1.7.0) |
| `wp_pass_captain_settings_saved_v1`, Feldmerkmal `storage` => `external`, Merkmal `tab` von Add-on-Abschnitten | 1.7.0 (Vertrag 1.7.0) |
| `wpcap_revoke_ticket()` mit `release_capacity`, `retry_after` (Vertrag `actions` 1.2.0), Filter `wpcap_connector_audit_limit` | 1.7.0 (Vertrag 1.7.0) |
| `PassCaptain\Api\Auth::request_can()`, `wpcap_api_request_can()` | 1.5.0 |
| `PassCaptain\Integrations\Vouchers\Reconciliation` (`orders()`, `VERSION`, `MAX_LIMIT`) | 1.6.0 (Vertrag 1.4.0) |
| `PassCaptain\BoxOffice\DeviceGatewayInterface` | 1.5.0 |
| `PassCaptain\BoxOffice\Service::confirm_device_payment()`, `wpcap_confirm_pos_payment()` | 1.5.0 |
| `PassCaptain\Orders::request_fingerprint()` | 1.5.0 |
| `PassCaptain\Access::can_access_occurrence()` | 1.5.0 |
| `PassCaptain\Orders::confirm_external_payment()` | 1.4.0 oder früher |

Hooks mit dem Präfix `wpcap_` (ohne Versionssuffix) stehen mit Argumenten in [HOOKS.md](HOOKS.md); Änderungen an
ihnen stehen im `CHANGELOG.md`.

## Übersicht der Andockpunkte

| Bereich | Andockpunkt | Art | Ort im Code |
|---|---|---|---|
| Admin-Navigation | `wpcap_modules` → Methode `admin_pages()` oder `wp_pass_captain_admin_menu_v1` | Filter + Modulvertrag / versionierter Filter | `src/Modules.php`, `src/Admin/Menu.php` |
| Admin-Formulare | `wpcap_modules` → Methode `admin_handlers()` | Modulvertrag (`admin-post`-Aktionen) | `src/Admin/Menu.php` |
| Einstellungen | `wpcap_modules` → `settings_defaults()` oder `wp_pass_captain_settings_defaults_v1`; Felder auf der Kern-Einstellungsseite über `wp_pass_captain_settings_sections_v1` (Reiter `tab`, externe Felder `storage`), nach dem Speichern `wp_pass_captain_settings_saved_v1`; Beschreibung im Einstellungs-Register (`PassCaptain\SettingsSchema`, Modulmethode `settings_schema()` oder `wp_pass_captain_settings_schema_v1`); lesen über `PassCaptain\Settings::get()` | Modulvertrag / versionierte Filter | `src/Settings.php`, `src/Admin/SettingsPage.php` |
| Eigene Tabellen | `wpcap_modules` → Methode `schema( $prefix, $charset )` | Modulvertrag (dbDelta) | `src/Modules.php`, `src/Installer.php` |
| Hooks registrieren | `wpcap_modules` → Methode `register()` | Modulvertrag | `src/Modules.php` |
| Zahlungsadapter | `wpcap_payment_gateways` + `PassCaptain\Payments\GatewayInterface` | Filter + Interface | `src/Payments/Registry.php` |
| SMS-Adapter | `wpcap_sms_providers` + `PassCaptain\Sms\ProviderInterface` | Filter + Interface | `src/Sms/Service.php` |
| Wallet-Anbieter | `wp_pass_captain_wallet_provider_v1` + `PassCaptain\Wallet\ProviderInterface` | Versionierter Filter | `src/Wallet/Bridge.php` |
| Gutschein-Anbieter | `wp_pass_captain_voucher_provider_v1` + `PassCaptain\Integrations\Vouchers\ProviderInterface` | Versionierter Filter | `src/Integrations/Vouchers/Bridge.php` |
| Scanner-Adapter (fremde Codes im Kern-Scanner) | `wp_pass_captain_scanner_adapters_v1` | Versionierter Filter (Registry) | `src/ScannerAdapters.php`, `src/Checkin.php` |
| Scanner (fremde Geräte/Apps) | `wp_pass_captain_checkin_service_v1` (Dienst abrufen), Mobile-REST-API | Versionierter Dienst | `src/Integrations/Vouchers/CheckinService.php`, [MOBILE-API.md](MOBILE-API.md) |
| Ticketausgabe von außen | `wp_pass_captain_ticket_service_v1` (Dienst abrufen) | Versionierter Dienst | `src/Integrations/Vouchers/TicketService.php` |
| Gutschein-Abgleich (nur lesend) | `PassCaptain\Integrations\Vouchers\Reconciliation::orders()` | Versionierte PHP-API (`VERSION`) | `src/Integrations/Vouchers/Reconciliation.php` |
| Connectoren (CRM, Kalender, Buchhaltung) | `wp_pass_captain_connectors_v1` + `PassCaptain\Integrations\ConnectorInterface` | Versionierter Filter | `src/Integrations/ConnectorRegistry.php` |
| Protokolleintrag eines Connectors | `wpcap_connector_audit()` | Funktion (Vertrag 1.4.0) | `src/Integrations/ConnectorAudit.php` |
| Connector ein- und ausschalten (Opt-in) | `wpcap_set_connector_enabled()`, `wpcap_is_connector_enabled()` | Funktion (Vertrag 1.4.0) | `src/Integrations/ConnectorRegistry.php` |
| Hintergrundjobs | `PassCaptain\Jobs::enqueue()` + `wp_pass_captain_process_job_v1` | Versionierter Filter | `src/Jobs.php` |
| E-Mail-Typen | `wpcap_mail_types`, `wpcap_mail`, `wpcap_mail_before_send` | Filter/Action | `src/Mail/Types.php`, `src/Mail/Mailer.php` |
| Checkout-Felder | `wpcap_checkout_form_fields`, `wpcap_checkout_payload_keys`, `wpcap_order_creating` | Action/Filter | `templates/event-card.php`, `src/Orders.php` |
| Preise und Kontingente | `wpcap_ticket_unit_price`, `wpcap_ticket_price_label`, `wpcap_reserve_capacity`, `wpcap_ticket_availability` | Filter | `src/Orders.php` |
| Lebenszyklus-Ereignisse | `wpcap_order_paid`, `wpcap_tickets_issued`, `wpcap_ticket_checked_in`, `wpcap_refund_completed` u. a. | Actions | siehe [HOOKS.md](HOOKS.md) |
| Externe Systeme ohne PHP | Signierte ausgehende Webhooks; HTTP/JSON-Connector mit Feldzuordnung; Kalender-Abo-Feeds | HTTP | [WEBHOOKS.md](WEBHOOKS.md), [Mitgelieferte Connectoren](#mitgelieferte-connectoren) |
| Berichte | `wp_pass_captain_report_data_v1`, `wp_pass_captain_report_metrics_v1`, `wp_pass_captain_report_tabs_v1` | Versionierte Filter | `src/Reports/Data.php`, `src/Reports/Page.php` |
| Exporte | `wp_pass_captain_export_rows_v1` (Spalten/Zeilen), `wp_pass_captain_export_types_v1` (weitere Exporte) | Versionierte Filter | `src/Reports/Exports.php`, `src/Invoices.php` |
| Protokoll | `wpcap_log` (Action), `wpcap_log_to_error_log` | Action/Filter | `src/Log.php` |
| Admin-Menü fertig (Add-on-Seiten) | `wp_pass_captain_admin_menu_built_v1` | Versionierte Action | `src/Admin/Menu.php` |
| Rechnungen, Korrekturen, Abrechnungen | `wp_pass_captain_invoice_created_v1`, `PassCaptain\Api\Invoices::get()` / `wpcap_get_invoice()`, `wp_pass_captain_invoice_mail_attachments_v1`, `wp_pass_captain_invoice_links_v1` | Action, Lese-API, Filter | `src/Api/Invoices.php` |
| White Label | `wp_pass_captain_brand_name_v1`, `wp_pass_captain_brand_logo_v1`, `wp_pass_captain_admin_menu_title_v1`, `wp_pass_captain_admin_menu_icon_v1` | Versionierte Filter | `src/Brand.php` |
| Zugangsschranke vor dem Kauf (Warteraum) | `wp_pass_captain_checkout_allowed_v1` | Versionierter Filter | `src/Sales/CheckoutGate.php`, `src/Integrations/WooCommerce/CheckoutGate.php` |
| Zustand von Bestellung, Ticket, Erstattung, Termin, Event lesen | `PassCaptain\Api\ReadFacade`, `wpcap_get_*_state()` | Lese-API (Vertrag 1.3.0) | `src/Api/ReadFacade.php`, `src/functions.php` |
| Ticket oder Bestellung mit Termin, Event, Inhaber und Check-ins lesen (Connectoren) | `PassCaptain\Api\TicketDetails`, `wpcap_get_ticket_details()`, `wpcap_get_order_ticket_details()` | Lese-API (Vertrag 1.4.0) | `src/Api/TicketDetails.php`, `src/functions.php` |
| Ticket-IDs je Termin, Event oder Ticketart; Events und Ticketarten auch ohne künftige Termine (Connectoren) | `wpcap_get_ticket_ids()`, `wpcap_get_event_catalog()` (`PassCaptain\Api\TicketDetails`) | Lese-API (Vertrag 1.5.0) | `src/Api/TicketDetails.php`, `src/functions.php` |
| Aktionen ausführen (Ticketmail erneut senden, Ticket widerrufen, Event absagen, Termin verschieben, Teilnahme bestätigen) | `wpcap_resend_ticket_mail()`, `wpcap_revoke_ticket()`, `wpcap_cancel_event()`, `wpcap_reschedule_occurrence()`, `wpcap_confirm_attendance()` (`PassCaptain\Api\Actions`) | Schreib-API mit Capability, Audit, optionalem Idempotency-Key (Vertrag 1.4.0) | `src/Api/Actions.php`, `src/functions.php` |
| Werbe-Einwilligung beim Kauf abfragen und widerrufen (Workflow Captain, Newsletter) | `wpcap_has_marketing_consent()`, `wpcap_withdraw_marketing_consent()`, Action `wpcap_marketing_consent_changed` | Funktion + Action (Vertrag 1.7.0) | `src/MarketingConsent.php`, `src/functions.php` |
| API-Scopes für eigene REST-Routen | `wp_pass_captain_api_scopes_v1`, `PassCaptain\Api\Auth::request_can()` / `wpcap_api_request_can()` | Filter + Prüf-API | `src/DeveloperKeys.php`, `src/Api/Auth.php` |

## Module: Admin-Navigation, Einstellungen, Tabellen

Ein Add-on bringt seine Funktionen als **Modulklasse** mit und hängt sie über den Filter `wpcap_modules`
an die Liste der Kernmodule (statische Liste `Modules::MANIFEST`, eine Klasse je Datei in `src/Modules/`;
Kernmodule werden erst geladen, wenn eine ihrer Methoden gebraucht wird). Add-on-Module werden mit
`method_exists()` geprüft. `admin_handlers()` wird nur in Admin-Anfragen (`is_admin()`, z. B.
`admin-post.php`) abgefragt. Jede Methode ist optional:

| Methode | Rückgabe | Wirkung |
|---|---|---|
| `register()` | – | Wird auf `plugins_loaded` aufgerufen; hier eigene Hooks registrieren. |
| `schema( $prefix, $charset )` | `string[]` CREATE-TABLE-Anweisungen (dbDelta-Format) | Tabellen werden mit dem Kernschema angelegt und aktualisiert; Änderungen werden über einen Hash erkannt. |
| `settings_schema()` | `array` Schlüssel → Register-Eintrag (`type`, `label`, `help`, optional `min`/`max`, `max_length` (Text/Textarea: längere Werte werden abgelehnt statt gekürzt), `sanitize` (Callable `( $value, $current )` → Wert oder `WP_Error`), `options`, `page`, `legal`, `country`, `capability`) | Beschreibt die Einstellungen des Moduls im Einstellungs-Register (`PassCaptain\SettingsSchema`, SET-PC-01): eine Quelle für Formulare, Prüfung, Export/Import und WP-CLI. Jeder Schlüssel aus `settings_defaults()` braucht eine Beschreibung. Prüft die Modulseite einen Wert genauer als der Typ, gehört dieselbe Prüfung als `sanitize` in den Eintrag, sonst umgehen Import und WP-CLI sie (SET-PC-P1-03). |
| `settings_defaults()` | `array` Schlüssel → Standardwert | Wird in `Settings::defaults()` übernommen; Werte liest das Add-on mit `Settings::get( $key )`. Modul-Einstellungen erscheinen **nicht** auf der Kern-Einstellungsseite, sondern werden auf der eigenen Seite des Moduls bearbeitet (`Settings::update()`). |
| `admin_pages()` | Liste von `[ slug, title, capability, callable ]` | Unterseiten im Menü **Pass Captain** (vor „Einstellungen“). |
| `admin_handlers()` | `array` `admin-post`-Aktion → callable | Formular-Handler (`admin_post_{action}`). Nonce und Rechte prüft der Handler selbst. |

```php
add_filter( 'wpcap_modules', static function ( array $classes ) {
	$classes[] = \MyAddon\Module::class;
	return $classes;
} );
```

### Ohne Modulklasse: Menü und Einstellungen

Für Add-ons ohne Modulklasse gibt es versionierte Filter:

```php
// Unterseite im Menü „Pass Captain“ (vor „Einstellungen“); Kern-Slugs werden ignoriert.
add_filter( 'wp_pass_captain_admin_menu_v1', static function ( array $pages ) {
	$pages[] = array( 'myaddon-dashboard', __( 'Pro-Übersicht', 'myaddon' ), 'manage_options', array( \MyAddon\Dashboard::class, 'render' ) );
	return $pages;
} );

// Eigene Einstellungen: Standardwerte registrieren …
add_filter( 'wp_pass_captain_settings_defaults_v1', static function ( array $defaults ) {
	return $defaults + array( 'myaddon_mode' => 'basic', 'myaddon_limit' => 10 );
} );
// … und als Abschnitt auf der Kern-Einstellungsseite bearbeiten (gespeichert mit dem Kernformular).
add_filter( 'wp_pass_captain_settings_sections_v1', static function ( array $sections ) {
	$sections['myaddon'] = array(
		'title'  => __( 'Mein Add-on', 'myaddon' ),
		'fields' => array(
			'myaddon_mode'  => array( 'type' => 'choice', 'label' => __( 'Modus', 'myaddon' ), 'options' => array( 'basic' => 'Basic', 'pro' => 'Pro' ) ),
			'myaddon_limit' => array( 'type' => 'int', 'label' => __( 'Limit', 'myaddon' ), 'min' => 1, 'max' => 100, 'sanitize' => static fn( $v ) => $v > 50 ? new WP_Error( 'x', __( 'Höchstens 50.', 'myaddon' ) ) : $v ),
		),
	);
	return $sections;
} );
```

Feldtypen: `int`, `bool`, `choice`, `text`, `textarea`, `html`, `money`, `secret`, `roles` (Auswahl der WordPress-Rollen,
gespeichert kommagetrennt). Optional `capability` (Recht zum Ändern, siehe
[Recht für Einstellungen](#recht-für-einstellungen-und-netzwerk-vorgaben-set-pc-27-set-pc-30-30112026)). Ein Abschnitt mit der ID eines
Kernabschnitts ergänzt dort nur neue Felder; Kernfelder können weder entfernt noch umtypisiert werden.

**Feldtyp `secret` (SET-PC-P4-01/-06, 30.11.2026):** Jedes Feld vom Typ `secret` gilt automatisch als Geheimnis,
auch ohne zusätzlichen Eintrag über `wpcap_secret_settings` (der Filter bleibt für Schlüssel ohne Formularfeld):

- Der Wert liegt nur verschlüsselt (`pcv1:…`, `Security\Vault`) in `wpcap_settings`, nie im Klartext. Er fehlt in
  Export, Import, Zurücksetzen und in der Aktion `wp_pass_captain_settings_saved_v1`; das Änderungsprotokoll
  schreibt nur „geändert“ bzw. „entfernt“. Das Formular zeigt „gespeichert ••••1234“ (die letzten vier Zeichen
  erst ab 16 Zeichen).
- Lesen mit `Settings::secret( $key )` (Konstante/Umgebungsvariable `WPCAP_<SCHLÜSSEL>` vor dem gespeicherten Wert)
  oder `Settings::get( $key )` (entschlüsselter gespeicherter Wert); `Settings::all()` enthält nur den
  verschlüsselten Wert.
- Klartextwerte aus früheren Versionen werden beim nächsten Admin-Aufruf bzw. Plugin-Update verschlüsselt
  (`Vault::migrate()`, idempotent; Audit-Eintrag `settings_secrets_encrypted` nur mit den Schlüsselnamen).
- Gespeichert wird der Wert Byte für Byte; nur Leerraum am Anfang und Ende fällt weg. Enthält er einen
  Zeilenumbruch oder ein anderes Steuerzeichen oder ist er länger als 4096 Bytes, meldet das Formular (ebenso
  WP-CLI `settings set`) einen Fehler und behält den bisherigen Wert (`SettingsSchema::check_secret()`).
- `'storage' => 'external'` ist für Geheimnisse nicht möglich; das Feld wird dann normal (verschlüsselt) gespeichert.

**Reiter, Speichern, externe Felder, späte Standardwerte (SET-PC-07, 30.11.2026):**

- `tab` legt den Reiter eines neuen Abschnitts fest: `general` (Standard), `admission`, `legal`, `invoices`,
  `privacy` oder `advanced`. Unbekannte Reiter, `payments` (dort stehen nur die Abschnitte der Zahlungsarten) und
  `tools` fallen auf `general` zurück. Eigene Reiter mit eigenem Formular gibt es weiter über `wpcap_settings_tabs`.
- Nach dem Speichern eines Reiters feuert die Aktion `wp_pass_captain_settings_saved_v1( string $tab, array $values )`
  mit den geprüften, jetzt übernommenen Werten (Geheimnisse fehlen immer).
- Ein Feld mit `'storage' => 'external'` prüft und bereinigt der Kern wie jedes andere Feld (Typ, Grenzen,
  `sanitize`), schreibt es aber **nicht** in die Option `wpcap_settings`: Das Add-on speichert den Wert aus der
  Aktion selbst und gibt den aktuellen Wert für das Formular über `'value' => callable( string $key )` zurück
  (ohne `value` zeigt das Formular den Standardwert). „Auf Standard zurücksetzen“ (Werkzeuge) feuert die Aktion
  für externe Felder mit ihren Standardwerten. Externe Felder fehlen im Export/Import der Einstellungen; Felder
  vom Typ `secret` können nicht extern sein (siehe oben, Feldtyp `secret`).
- WP-CLI und die Übersicht unter „Werkzeuge“ zeigen bei externen Feldern den Wert aus `value` (Spalte `storage` =
  `external` bzw. Hinweis „gespeichert von der Erweiterung“). `wp pass-captain settings set` prüft den Wert wie das
  Formular und feuert dann `wp_pass_captain_settings_saved_v1` für den Reiter des Felds mit genau diesem Wert; danach
  wird über `value` nachgelesen. Fehlt `value` oder ein Handler der Aktion, oder übernimmt das Add-on den Wert nicht,
  meldet die CLI einen Fehler statt eines Erfolgs (SET-PC-P1-02).
- Standardwerte (`wp_pass_captain_settings_defaults_v1`) werden spät aufgelöst: Was vor oder während `init`
  abgefragt wurde, gilt nur vorläufig und wird danach neu gebaut. Übersetzte Standardwerte eines Add-ons, das
  seine Textdomain auf `init` lädt, kommen damit an; `Settings::get()` funktioniert auch vorher (dann ohne diese
  Übersetzungen).

```php
add_filter( 'wp_pass_captain_settings_sections_v1', static function ( array $sections ) {
	$sections['myaddon_api'] = array(
		'title'  => __( 'Mein Add-on: Schnittstelle', 'myaddon' ),
		'tab'    => 'advanced',
		'fields' => array(
			'myaddon_undo_days' => array(
				'type' => 'int', 'label' => __( 'Rücknahme bis (Tage)', 'myaddon' ), 'min' => 0, 'max' => 30,
				'storage' => 'external',
				'value'   => static fn( $key ) => (int) get_option( 'myaddon_undo_days', 7 ),
			),
		),
	);
	return $sections;
} );
add_action( 'wp_pass_captain_settings_saved_v1', static function ( $tab, array $values ) {
	if ( array_key_exists( 'myaddon_undo_days', $values ) ) { update_option( 'myaddon_undo_days', (int) $values['myaddon_undo_days'] ); }
}, 10, 2 );
```

Der Menü-Slug des Kerns ist `wp-pass-captain` (`PassCaptain\Admin\Menu::SLUG`). Seiten-Slugs des Add-ons
sollten ein eigenes Präfix tragen; Präfix `wpcap` lädt die kleinen Admin-Stilkorrekturen des Kerns mit.

### Recht für Einstellungen und Netzwerk-Vorgaben (SET-PC-27, SET-PC-30, 30.11.2026)

**Recht `wpcap_manage_settings`:** Einstellungsseite, Werkzeuge und die Einstellungsseiten der Module verlangen
`wpcap_manage_settings` statt `manage_options` (Administrator:innen dürfen immer). Gefährliche Werte bleiben
`manage_options`: Ein Feld trägt dafür im Register das Merkmal `'capability' => 'manage_options'` – in
`wp_pass_captain_settings_sections_v1`, `settings_schema()` eines Moduls oder `wp_pass_captain_settings_schema_v1`.
Ohne Angabe gilt `manage_options` für Geheimnisse, Schlüssel mit `retention_`, `SettingsSchema::ADMIN_ONLY` und
seit Vertrag 1.14.0 für jedes Feld eines Add-ons (Quelle `addon` oder `unknown`: Abschnitte aus
`wp_pass_captain_settings_sections_v1`, Einträge aus `wp_pass_captain_settings_schema_v1`, nur über die Vorgaben
registrierte Schlüssel), damit ein Kern-Update keine Add-on-Felder still für Nicht-Admins öffnet; sonst
`wpcap_manage_settings`. Ein Add-on öffnet ein Feld mit `'capability' => 'wpcap_manage_settings'`. Wer das Recht nicht hat, sieht den Wert lesend mit Hinweis; Speichern, Import,
Zurücksetzen und Länderprofile lehnen ihn serverseitig ab. Eigene Reiter (`wpcap_settings_tabs`) behalten
`manage_options` als Standard; ein Add-on kann `'capability' => 'wpcap_manage_settings'` angeben. Neuer Feldtyp
`roles`: Auswahl der WordPress-Rollen der Website, gespeichert kommagetrennt (wie zuvor Freitext).

**Netzwerk-Vorgaben (Multisite):** Die Netzwerkverwaltung legt Werte für neue Websites fest und kann einzelne Werte
netzwerkweit sperren (Seite „Pass Captain – Netzwerk-Vorgaben“, Netzwerk-Option `wpcap_network_settings`,
Klasse `PassCaptain\NetworkDefaults`). Der Kern übernimmt die Vorgaben nur, wenn Pass Captain auf einer Website zum
ersten Mal eingerichtet wird; gesperrte Werte gelten sofort überall. **Verteilen auf bestehende Websites ist eine
Add-on-Funktion** (Entscheidung der Inhaberin 30.11.2026). Andockpunkte dafür:

| Andockpunkt | Art | Zweck |
|---|---|---|
| `wp_pass_captain_network_settings_saved_v1` | Action `( array $data, array $previous )` | Nach dem Speichern der Netzwerk-Vorgaben; `$data` = `values` (Schlüssel → Wert), `locked` (Schlüssel), `updated_at`, `updated_by`. |
| `wp_pass_captain_network_settings_form_v1` | Action `( array $data )` | Unter dem Formular der Netzwerk-Seite, z. B. für einen Knopf „Auf bestehende Websites verteilen“ (eigenes Formular, eigener Nonce, `manage_network_options` selbst prüfen). |
| `wp_pass_captain_network_defaults_for_site_v1` | Filter `( array $values, int $site_id )` | Werte, die gleich in die Einstellungen einer Website geschrieben werden. |
| `wp_pass_captain_network_defaults_applied_v1` | Action `( int $site_id, array $values )` | Nachdem Vorgaben in eine Website geschrieben wurden. |
| `NetworkDefaults::get()` | Methode | `values`, `locked`, `updated_at`, `updated_by` lesen. |
| `NetworkDefaults::apply_to_current_site( ?array $keys )` | Methode | Vorgaben (alle oder die genannten Schlüssel) in die aktuelle Website schreiben – je Website innerhalb von `switch_to_blog()`; Verlaufsquelle „Netzwerk-Vorgaben“. |

```php
add_action( 'wp_pass_captain_network_settings_saved_v1', static function ( array $data ) {
	// Beispiel eines Add-ons: in kleinen Schritten per Cron verteilen, nie im Speicher-Request.
	wp_schedule_single_event( time() + 10, 'myaddon_distribute_network_defaults', array( array_keys( $data['values'] ) ) );
} );
```

Die neuen Andockpunkte sind noch nicht Teil einer Vertragsversion: `WPCAP_CONTRACT_VERSION` wird gesammelt mit den
übrigen Erweiterungen angehoben.

## Zahlungsadapter

Der Filter `wpcap_payment_gateways` erhält die Liste der eingebauten Adapter (`manual`, `stripe`, `paypal`,
mit Modulen auch `mollie` und die Kassen-Zahlarten) und nimmt weitere Objekte mit
`PassCaptain\Payments\GatewayInterface` auf: `id()`, `title()`, `is_available( $currency )`,
`create_payment( $order, $items )`, `verify_webhook( WP_REST_Request )`, `supports_refunds()`,
`refund( $order, $amount_minor, $idempotency_key )`.

- Aktivierung über die Kern-Einstellung „Zahlungsarten“ (`enabled_providers`); dort erscheinen alle
  registrierten Adapter automatisch.
- Webhooks des Anbieters laufen über `POST /wp-json/pass-captain/v1/payments/{id}/webhook`; der Kern
  dedupliziert Ereignisse (`wpcap_payment_events`) und bestätigt Zahlungen nur bei passendem Betrag und
  passender Währung.
- Weitere Filter: `wpcap_payment_return_url`.

## SMS- und Wallet-Anbieter

- `wpcap_sms_providers`: Objekte mit `PassCaptain\Sms\ProviderInterface` (`id()`, `title()`,
  `is_configured()`, `send( $to, $body, $reference )`).
- `wp_pass_captain_wallet_provider_v1`: `( $provider, $provider_key, $version )`, Rückgabe eines Objekts mit
  `PassCaptain\Wallet\ProviderInterface` (`create_pass()`, `update_pass()`, `revoke_pass()`). Der Kern
  registriert seinen eigenen Anbieter mit Priorität 5.

## Scanner

**Scanner-Adapter-Registry.** Codes, die kein Pass-Captain-Ticket sind (z. B. Karten eines fremden
Zutrittssystems), kann ein Add-on in den Kern-Scannern (Web-Scanner, Mobile-API – alles, was über
`Checkin::perform()`/`Checkin::preview()` läuft) selbst behandeln:

```php
add_filter( 'wp_pass_captain_scanner_adapters_v1', static function ( array $adapters ) {
	$adapters['myaddon_cards'] = array(
		'label'      => __( 'Mitgliedskarten', 'myaddon' ),
		'recognizes' => static fn( string $code ) => str_starts_with( $code, 'MC-' ),
		'check_in'   => static fn( string $code, array $context ) => array( 'status' => 'checked_in', 'label' => '…' ), // oder WP_Error
		'preview'    => static fn( string $code, array $context ) => array( 'status' => 'valid' ),                   // optional
		'capability' => 'wpcap_checkin',                                                                              // optional
	);
	return $adapters;
} );
```

Kern-Tickets haben immer Vorrang: Ein Adapter wird nur für Codes gefragt, die kein Ticket sind; der erste
Adapter, dessen `recognizes` `true` liefert, übernimmt. Rückgaben sind ein Array mit `status` oder ein
`WP_Error`; Exceptions werden zu einem Fehler (`wpcap_scanner_adapter_failed`). Das Ergebnis trägt `adapter`
(ID). Das Recht `capability` (Standard `wpcap_checkin`) prüft der Kern vor dem Aufruf.

Ein Add-on, das einen eigenen Scanner mitbringt, nutzt umgekehrt den Check-in-Dienst des Kerns statt eigener
Prüflogik:

```php
$service = apply_filters( 'wp_pass_captain_checkin_service_v1', null, 1 );
if ( $service && $service->recognizes( $code ) ) {
	$result = $service->check_in( $code, $idempotency_key ); // prüft das Recht wpcap_checkin selbst
}
```

Externe Geräte und Apps verwenden die Mobile-API (`/wp-json/pass-captain/v1/app/`, siehe
[MOBILE-API.md](MOBILE-API.md)) und den Offline-Scanner ([OFFLINE-SCANNER.md](OFFLINE-SCANNER.md)).
Ereignisse: `wpcap_ticket_checked_in`, `wpcap_ticket_checked_out`.

## Connectoren

Der Connector-Vertrag `PassCaptain\Integrations\ConnectorInterface` (`key()`, `version()`,
`capabilities()`, `deliver( $event_name, $payload, $idempotency_key )`) ist versioniert: Vertrag `connector`
**1.4.0** (`PassCaptain\Integrations\ConnectorEvents::CONTRACT_VERSION`, im Payload `contract_version`; Tabelle in
[CONTRACTS.md](CONTRACTS.md)). 1.0.0 umfasste die acht Ereignisse bis 1.4.0; 1.1.0 (Plugin 1.5.0) ergänzt
`voucher_redeemed`, `ticket_revoked`, den Grund als Code bei `order_cancelled`/`order_refunded` und das Feld
`contract_version`; 1.2.0 ergänzt `ticket_checked_out`, `event_cancelled`, `attendance_confirmed` und
`ticket_transferred` (bisher nur als Webhooks); 1.4.0 ergänzt `consent_granted` und `consent_withdrawn` (Einwilligungen in
Teilnehmerfeldern, beide Feldarten, E-17). Eine Minor-Version fügt nur Ereignisse oder Felder hinzu; Connectoren ignorieren unbekannte
Ereignisse und Felder. Das Feld `order_type` (E18-3, Entscheidung der Inhaberin vom 07.12.2026) in allen
Bestell-Payloads (`order_paid`, `order_refunded`, `order_cancelled`, `tickets_issued`, `voucher_redeemed`) und in
`refund_completed` ist eine solche Ergänzung (Connector-Vertrag 1.3.0 seit `WPCAP_CONTRACT_VERSION` 1.17.0). Adapter werden über
`wp_pass_captain_connectors_v1` registriert und nur ausgeführt, wenn ihr Schlüssel in der site-lokalen Option
`wpcap_enabled_connectors` freigegeben wurde; ein- und ausgeschaltet wird über
[`wpcap_set_connector_enabled()`](#freigabe-eines-connectors-opt-in), nicht durch Schreiben der Option. Fehler meldet
`wp_pass_captain_connector_error_v1`.

Der Kern liefert seine Domänenereignisse über die Job-Queue an alle freigegebenen Connectoren
(`PassCaptain\Integrations\ConnectorEvents`, Jobtyp `connector_delivery`). Je Ereignis und Connector entsteht
ein eigener Job: Ein ausfallender Connector wird mit Backoff wiederholt (nach acht Versuchen `dead_letter`),
ohne dass die anderen das Ereignis doppelt erhalten. Solange kein Connector freigegeben ist, wird nichts
eingeplant.

| Ereignis (`$event_name`) | Auslöser (Action) | `data` |
|---|---|---|
| `order_paid` | `wpcap_order_paid` | Bestellung: `order_id`, `public_id`, `status`, `payment_status`, `payment_provider`, `currency`, `total_minor`, `refunded_minor`, `created_at`, `order_type` (E18-3, Ergänzung: `noshow_fee` für die Zahlungsbestellung einer No-Show-Gebühr – keine Tickets, kein Ticketumsatz –, sonst `standard`; wie im Webhook-Bestellobjekt) |
| `order_refunded` | `wpcap_order_refunded` | Bestellung + `reason` (Code) |
| `order_cancelled` | `wpcap_order_cancelled` | Bestellung + `reason` (Code; `expired` beim Ablauf einer Reservierung) – seit 1.1.0 |
| `refund_completed` | `wpcap_refund_completed` | `refund_id`, `order_id`, `amount_minor`, `tax_minor`, `currency`, `ticket_ids`, `order_type` (E18-3, Ergänzung; Bestellart der erstatteten Bestellung) |
| `tickets_issued` | `wpcap_tickets_issued` | Bestellung + `issued_count`, `tickets` (`ticket_id`, `public_id`, `ticket_type_id`, `status`) |
| `voucher_redeemed` | `wpcap_tickets_issued` einer Bestellung, die der Ticketdienst `wp_pass_captain_ticket_service_v1` für einen eingelösten Gutschein angelegt hat (`payment_provider` `voucher`) – seit 1.1.0 | Bestellung + `voucher_provider`, `voucher_id`, `voucher_purpose` (`single`/`multi`), `voucher_amount_minor`, `tickets`; einmal je Einlösung, auch wenn ein wiederholter Aufruf Lücken füllt. Kein Gutscheincode, keine Code-Endung, kein Einlöseschlüssel |
| `ticket_revoked` | `wpcap_ticket_revoked` – seit 1.1.0 | `ticket_id`, `public_id`, `order_id`, `ticket_type_id`, `occurrence_id`, `status`, `reason` (Code) |
| `ticket_checked_in` | `wpcap_ticket_checked_in` | `ticket_id`, `public_id`, `order_id`, `ticket_type_id`, `occurrence_id`, `source`, `device_id`, `area_id` |
| `occurrence_rescheduled` | `wpcap_occurrence_rescheduled` | Termin (`occurrence_id`, `event_id`, `starts_at`, `timezone`, `status`) + `old_starts_at`, `new_starts_at` |
| `occurrence_cancelled` | `wpcap_occurrence_cancelled` | Termin + `issued_tickets` |
| `ticket_checked_out` | `wpcap_ticket_checked_out` (je Auslass) – seit 1.2.0 | `ticket_id`, `public_id`, `order_id`, `ticket_type_id`, `occurrence_id`, `source`, `device_id`, `area_id` |
| `event_cancelled` | `wpcap_event_cancelled` (einmal je Absage; jeder Termin sendet zusätzlich `occurrence_cancelled`) – seit 1.2.0 | `event_id`, `status`, `occurrence_ids` |
| `attendance_confirmed` | erster `wpcap_ticket_checked_in` eines Tickets (`method` `check_in`) oder `wpcap_attendance_confirmed` (`wpcap_confirm_attendance()`); einmal je Ticket – seit 1.2.0 | `ticket_id`, `public_id`, `order_id`, `ticket_type_id`, `occurrence_id`, `method`, `source` |
| `ticket_transferred` | `wpcap_ticket_transferred` (Übertragung im Bestellportal, Inhaberwechsel bei der Zuweisung, „Inhaber ändern“ im Admin) – seit 1.2.0 | `ticket_id`, `public_id`, `order_id`, `ticket_type_id`, `occurrence_id`, `source` (`portal`, `assign`, `admin`), `holder_changes`; keine Adressen, kein Code |
| `consent_granted` | `wpcap_consent_granted` (Einwilligung eines Teilnehmerfelds erteilt, Checkbox mit „Einwilligung“ oder Feldtyp „Einwilligung (protokolliert)“) – seit 1.4.0 | `log_id` (Kennung des Protokolleintrags, Idempotenz), `ticket_id`, `public_id`, `order_id`, `occurrence_id`, `field_id`, `field_key`, `field_type` (`checkbox`/`consent`), `text_version` (SHA-256 der Textfassung), `source`, `at` (UTC), `state` `granted`; keine Adresse, kein Text |
| `consent_withdrawn` | `wpcap_consent_withdrawn` (Widerruf, Ende durch Inhaberwechsel oder Übertragung, Datenlöschung) – seit 1.4.0 | wie `consent_granted`, `state` `withdrawn`, `source` z. B. `portal`, `admin`, `holder_change`, `transfer`, `privacy_erasure` |

`$payload` = `[ 'version' => 1, 'contract_version' => ConnectorEvents::CONTRACT_VERSION (heute '1.4.0'), 'event', 'occurred_at' (ISO 8601, UTC), 'site',
'data' ]`; `version` bleibt für alle 1.x-Vertragsversionen 1. Payloads enthalten nur Kennungen und Zustände –
keine Namen, E-Mail-Adressen, Ticket- oder Gutscheincodes. Ein Grund (`reason`) ist immer ein Code
(`refund_12`, `order_cancelled`, `woocommerce_order_trash` …); Freitext eines Admins, Partners oder
Gutscheinsystems wird zu `other` (siehe [HOOKS.md](HOOKS.md#suite-katalog-seit-welcher-version-zeitpunkt-grund)).
Weitere Angaben lädt der Connector über die [Lesefassade](#lesefassade-für-zustände). Je Einlass entsteht ein
Ereignis (Schlüssel aus dem Idempotenzschlüssel des Scans, sonst der Check-in-Zeile). `$idempotency_key` ist je Ereignis und
Connector stabil (`sha256( Ereignisschlüssel . '|' . Connector-Schlüssel )`) und bleibt bei Wiederholungen
gleich; der Connector dedupliziert damit. `deliver()` gilt als erfolgreich, wenn es weder `false` noch ein
`WP_Error` zurückgibt und keine Exception wirft; sonst wird der Job wiederholt und
`wp_pass_captain_connector_error_v1` ausgelöst.

**Suite-Status (A705):** „Betrieb“ → Abschnitt „Captain-Suite“ listet unter „Connectoren“ jeden über
`wp_pass_captain_connectors_v1` registrierten Connector mit Schlüssel, eigener `version()`, Freigabe (Opt-in) und
`capabilities()`, die Vertragsversion des Kerns sowie offene und endgültig gescheiterte Zustellungen
(`ConnectorEvents::registered()`, `ConnectorEvents::backlog()`). Einen Lizenzstatus zeigt der Kern nicht: Er prüft
keine Lizenz; ein lizenzpflichtiger Connector zeigt seinen Zustand selbst. Beleg:
`tests/integration/modules/zz_a705_a708.php` (Stub-Connector: Kauf, Gutschein → Ticket, Erstattung/Widerruf,
Einlass, Opt-in, Idempotenz, Wiederholung, keine personenbezogenen Daten, Suite-Status ohne Lizenz).

Der mitgelieferte HTTP/JSON-Connector bietet weiterhin die acht Ereignisse des Vertrags 1.0.0 zur Auswahl an;
`voucher_redeemed` und `ticket_revoked` erreichen ihn nicht (er bestätigt nicht gewählte Ereignisse ohne Versand).

### Protokolleintrag eines Connectors

Seit `WPCAP_CONTRACT_VERSION` 1.4.0 (Plugin 1.6.0, PASS-E17-01) schreibt ein Connector Einträge ins Audit-Log des Kerns über
eine öffentliche Funktion statt über die interne Klasse `PassCaptain\Audit` (die bleibt intern und ohne
Versionszusage): `wpcap_connector_audit( $source, $action, $object_type = '', $object_id = 0, $details = [] )`
(`PassCaptain\Integrations\ConnectorAudit::record()`), Rückgabe `true` oder `WP_Error`.

```php
$result = wpcap_connector_audit( 'my_connector', 'course_access_granted', 'ticket', $ticket_id, array( 'course_id' => 12, 'result' => 'ok' ) );
if ( is_wp_error( $result ) ) { /* wpcap_connector_audit_source | _invalid | _rate_limited | _failed */ }
```

| Parameter | Regel |
|---|---|
| `$source` | Schlüssel eines über `wp_pass_captain_connectors_v1` registrierten Connectors (freigegeben oder nicht); steht im Eintrag als Angabe `source` |
| `$action` | Code (`a-z`, `0-9`, `_`, 2–48 Zeichen, beginnt mit einem Buchstaben); gespeichert als `connector_log_<action>`, damit ein Connector nie wie der Kern schreibt (der Kern selbst nutzt dieses Präfix nicht) |
| `$object_type` | `connector` (Vorgabe bei `''`), `order`, `ticket`, `occurrence`, `event`, `refund` |
| `$object_id` | nicht negative ganze Zahl (0 für `connector`) |
| `$details` | höchstens 10 flache Angaben; Schlüssel sind Codes (`a-z`, `0-9`, `_`, höchstens 32 Zeichen) ohne Teile wie `email`, `mail`, `name`, `phone`, `address`, `ip`, `token`, `code`, `source` (`ConnectorAudit::FORBIDDEN_KEY_PARTS`); Werte sind Ganzzahlen, Kommazahlen, Wahrheitswerte, `null` oder Codes (Buchstaben, Ziffern, `_ . : -`, höchstens 64 Zeichen – also kein Leerzeichen, kein `@`, kein Freitext) |

Verstößt ein Teil gegen die Regeln, wird der ganze Eintrag mit `WP_Error` abgelehnt (`wpcap_connector_audit_source`
oder `wpcap_connector_audit_invalid` mit `field`, Status 400); nichts wird stillschweigend gekürzt. Je Connector und
Minute sind höchstens 60 Einträge möglich (`ConnectorAudit::RATE_LIMIT`), danach `wpcap_connector_audit_rate_limited`
(Status 429). Seit Vertrag 1.7.0 ändert der Filter `wpcap_connector_audit_limit( int $limit, string $source )` das
Limit eines Connectors; der Kern begrenzt es auf 1–6000 je Minute (`ConnectorAudit::MAX_RATE_LIMIT`). Ein Connector
hebt damit nur sein eigenes Limit an – Pass Captain Pro, das jede Aktion seiner API protokolliert, setzt für seine
Quelle `pass-captain-pro` ein höheres Limit, statt Einträge zu verlieren:

```php
add_filter( 'wpcap_connector_audit_limit', static function ( $limit, $source ) {
	return 'pass-captain-pro' === $source ? 1200 : $limit;
}, 10, 2 );
```
 Der Eintrag trägt wie jeder Audit-Eintrag den angemeldeten Benutzer (in Hintergrundjobs 0) und läuft
durch dieselbe Schwärzung. Die Einträge erscheinen unter „Audit-Log“ mit der Aktion `connector_log_…`. Personenbezogene
Daten gehören nicht hinein; wer eine Person meint, nennt das Ticket oder die Bestellung über `$object_type` und
`$object_id`.

### Freigabe eines Connectors (Opt-in)

Seit `WPCAP_CONTRACT_VERSION` 1.4.0 (Plugin 1.6.0, PASS-E17-01) schaltet ein Connector-Plugin seine Freigabe über zwei
öffentliche Funktionen, statt die Option `wpcap_enabled_connectors` selbst zu schreiben. Die Option, ihr Name und
ihr Format gehören **nicht** zum Vertrag: Nur der Kern schreibt sie (`ConnectorRegistry::OPTION`), unter einer
Datenbanksperre, damit zwei gleichzeitige Änderungen sich nicht gegenseitig überschreiben.

| Funktion | Rückgabe | Regeln |
|---|---|---|
| `wpcap_set_connector_enabled( $key, $enabled )` | `true` oder `WP_Error` | Schlüssel `a-z`, `0-9`, `_`, `-` (höchstens 64 Zeichen, sonst `wpcap_connector_invalid`, 400); nur mit `manage_options` oder unter WP-CLI (sonst `wpcap_connector_forbidden`, 403); Einschalten nur für einen über `wp_pass_captain_connectors_v1` registrierten Connector (sonst `wpcap_connector_unknown`, 404), Ausschalten auch für einen nicht mehr registrierten; ist die Sperre belegt, `wpcap_connector_busy` (409). Idempotent; jede Änderung steht im Audit-Log (`connector_enabled` / `connector_disabled`, Angabe `connector`) |
| `wpcap_is_connector_enabled( $key )` | `bool` | ob der Schlüssel freigegeben ist (unabhängig davon, ob der Connector gerade registriert ist) |

Üblich ist der Aufruf beim Speichern der eigenen Einstellungsseite (nach Nonce-Prüfung) oder beim Deaktivieren des
Connector-Plugins (`wpcap_set_connector_enabled( 'my_connector', false )`). Die Freigabe bleibt eine Entscheidung der
Betreiberin: Der Kern schaltet keinen Connector von selbst ein.

### Mitgelieferte Connectoren

Das Modul `Connectors` (Admin-Seite **Konnektoren**, Recht `manage_options`, Aktion `wpcap_connector_action`)
bringt zwei konkrete Adapter auf diesem Vertrag mit.

#### HTTP/JSON-Connector

Für CRM, Zapier, Make, n8n oder eigene Dienste; beliebig viele Endpunkte (`wpcap_connector_endpoints`). Jeder
aktive Endpunkt ist ein eigener Connector mit dem Schlüssel `http_json_{id}`, wird über
`wp_pass_captain_connectors_v1` registriert und beim Speichern in `wpcap_enabled_connectors` ein- bzw.
ausgetragen. Zustellung also über die Job-Queue (ein Job je Ereignis und Endpunkt, Backoff, nach acht Versuchen
`dead_letter`); nicht gewählte Ereignisse werden ohne Anfrage quittiert.

- **Ziel:** nur HTTPS über den Ausgangs-Guard `OutboundHttp::fetch()` (öffentliche Adressen, festgelegte Verbindung, keine Weiterleitungen, Prüfung beim
  Speichern und vor jedem Versand, Antwort max. 64 KB, Timeout 10 s). Erfolg = HTTP 2xx.
- **Authentifizierung:** ein frei benannter Header (Standard `Authorization`, reservierte Header wie `Host`,
  `Content-Type`, `Idempotency-Key` sind gesperrt); der Wert (z. B. `Bearer …`) liegt im Vault (Kontext
  `connector_http_secret`) und wird nicht wieder angezeigt.
- **Anfrage:** `POST` mit `Content-Type: application/json`, `Idempotency-Key`, `X-PassCaptain-Event` und dem Body

  ```json
  { "contract_version": 1, "event": "order_paid", "occurred_at": "2026-11-14T10:00:00+00:00",
    "idempotency_key": "…64 hex…", "data": { … } }
  ```

- **Feldzuordnung:** ohne Zuordnung ist `data` die Kern-Payload (nur Kennungen und Zustände, siehe Tabelle oben).
  Mit Zuordnung enthält `data` genau die gewählten Felder unter den gewählten JSON-Schlüsseln (Punkt =
  Verschachtelung, z. B. `customer.email`; max. 50 Zeilen). Felder: Bestellung (`order.id`, `order.status`,
  `order.payment_status`, `order.payment_provider`, `order.currency`, `order.total_minor`, `order.refunded_minor`,
  `order.locale`, `order.created_at`, `order.customer_email`*), Event/Termin (`event.id`, `event.name`,
  `occurrence.id`, `occurrence.starts_at`, `occurrence.timezone`, `occurrence.location`, `occurrence.status`),
  Ticket/Teilnehmer (`ticket.id`, `ticket.status`, `ticket.type`, `ticket.type_id`, `attendee.name`*,
  `attendee.email`*), Erstattung (`refund.amount_minor`, `refund.currency`) und Check-in (`checkin.source`,
  `checkin.area_id`). Ticket- und Teilnehmerfelder stehen je Ticket in `data.tickets[]` (bei
  `ticket_checked_in` nur das gescannte Ticket, bei `refund_completed` die erstatteten, sonst alle Tickets der
  Bestellung); Event/Termin bei Bestellereignissen = Termin des ersten Tickets. Filter
  `wp_pass_captain_http_connector_data_v1`.
- **Personenbezogene Daten (*)** werden nur gesendet, wenn der Endpunkt das Opt-in „Personenbezogene Daten“ hat;
  ohne Opt-in werden diese Zeilen beim Versand verworfen (die Admin-Seite weist beim Speichern darauf hin).
- **Idempotenz und Protokoll:** `wpcap_connector_deliveries` je Endpunkt und Idempotency-Key mit Status
  `delivered`, `retrying` (die Job-Queue wiederholt), `failed` (Versuche aufgebraucht), Versuchen, HTTP-Status und
  redigierter Fehlermeldung. Ein bereits zugestelltes Ereignis wird ohne zweite Anfrage quittiert (Job-Neustart,
  doppelte Einplanung). Das Protokoll speichert nur die Kern-Payload, nie den gemappten Body; „Jetzt wiederholen“
  sendet erneut mit demselben Schlüssel. Aufbewahrung 30 Tage (Filter `wpcap_connector_log_days`).
- **Test senden:** synthetisches Ereignis `test` (keine gespeicherten Daten, nur die Zuordnung als Beispiel),
  ebenfalls protokolliert.

#### Kalender-Abo-Feeds (iCalendar)

Geheime Abo-URLs `?wpcap_ics=feed&token=…` (auch als `webcal://`) für **ein Event**, **einen Veranstalter**
(Partner, alle seine Events) oder **alle Events** – für Kalender-Apps, CRM oder Intranet
(`PassCaptain\Integrations\CalendarFeeds`, Tabellen `wpcap_calendar_feeds`, `wpcap_calendar_sequences`).

- Token: 32 Zufallsbytes (64 Hex), gespeichert nur als SHA-256, einmalig angezeigt. „Neue URL“ (Rotation) und
  „Widerrufen“ machen die bisherige URL sofort ungültig (404). Audit: `calendar_feed_created`, `_rotated`,
  `_revoked`.
- Inhalt: Termine veröffentlichter und abgesagter Events ab 30 Tagen in der Vergangenheit (max. 1000) als
  `VEVENT` über `Calendar\Ics` (UTC, stabile UID je Termin, `REFRESH-INTERVAL` 60 Minuten). Entwürfe nie, keine
  Käufer- oder Teilnehmerdaten.
- Aktualisierung: jeder Eintrag hat `SEQUENCE` und `LAST-MODIFIED`. Die Sequenz steigt bei
  `wpcap_occurrence_rescheduled`/`wpcap_occurrence_cancelled` und immer dann, wenn ein Abruf geänderte Daten
  (Beginn, Ende, Ort, Status, Titel) erkennt; abgesagte Termine/Events erscheinen als `STATUS:CANCELLED`.

## Hintergrundjobs

Hintergrundadapter können idempotente Jobs über `PassCaptain\Jobs::enqueue()` einplanen. Ein Handler
registriert einen Filter auf `wp_pass_captain_process_job_v1` und gibt `true` zurück, wenn der Job erfolgreich
und wiederholbar verarbeitet wurde; andernfalls wird er mit Backoff erneut versucht und nach acht Versuchen
als `dead_letter` markiert.

## Berichte und Exporte

```php
// Eigene Kennzahl berechnen (Zeitraum/Event aus $filters, erlaubte Events aus $scope) …
add_filter( 'wp_pass_captain_report_data_v1', static function ( array $report, array $filters, $scope ) {
	$report['extra']['myaddon_upsells'] = \MyAddon\Stats::upsells( $filters, $scope );
	return $report;
}, 10, 3 );
// … in der Übersichtstabelle anzeigen,
add_filter( 'wp_pass_captain_report_metrics_v1', static function ( array $rows, array $report ) {
	$rows[ __( 'Zusatzverkäufe', 'myaddon' ) ] = (string) ( $report['extra']['myaddon_upsells'] ?? 0 );
	return $rows;
}, 10, 2 );
// … als eigener Reiter,
add_filter( 'wp_pass_captain_report_tabs_v1', static function ( array $tabs ) {
	$tabs['myaddon'] = array( 'label' => __( 'Pro', 'myaddon' ), 'capability' => 'wpcap_view_finance', 'callback' => array( \MyAddon\Reports::class, 'render_tab' ) );
	return $tabs;
} );
// … als Spalte im Berichts-CSV oder Buchhaltungsexport,
add_filter( 'wp_pass_captain_export_rows_v1', static function ( array $rows, string $type ) {
	if ( 'accounting' === $type ) { foreach ( $rows as $i => $row ) { $rows[ $i ][] = 0 === $i ? 'Kostenstelle' : '4711'; } }
	return $rows;
}, 10, 2 );
// … oder als eigener Export (Schaltfläche auf der Berichtsseite, Nonce und Recht prüft der Kern).
add_filter( 'wp_pass_captain_export_types_v1', static function ( array $types ) {
	$types['myaddon_attendees'] = array( 'label' => __( 'Teilnehmerliste (Pro)', 'myaddon' ), 'capability' => 'wpcap_view_reports', 'rows' => array( \MyAddon\Export::class, 'rows' ) );
	return $types;
} );
```

Alle CSV-Zellen laufen bei der Ausgabe durch den Formelschutz (`Reports\Scope::csv_cell()`).
`PassCaptain\Reports\Data` und `PassCaptain\Reports\Scope` selbst bleiben interne Klassen ohne Versionszusage;
Add-ons verwenden die Filter.

## Lesefassade für Zustände

Seit Vertragsversion 1.3.0 (Plugin 1.5.0) liest ein Add-on den Zustand von Bestellungen, Tickets, Erstattungen,
Terminen und Events über eine dokumentierte Lese-API statt über interne Klassen wie `Orders::get()` oder
`Admin\Queries::ticket_context()` (die bleiben intern und ohne Versionszusage). Jede Funktion liefert ein flaches
Array oder `null`, wenn es den Datensatz nicht gibt oder die ID ungültig ist.

| Funktion | Methode | ID-Argument | seit |
|---|---|---|---|
| `wpcap_get_order_state( $id )` | `PassCaptain\Api\ReadFacade::order( $id )` | `order_id` (int oder Ziffernfolge) oder `public_id` (32 Hex-Zeichen) | 1.5.0 (Vertrag 1.3.0) |
| `wpcap_get_ticket_state( $id )` | `ReadFacade::ticket( $id )` | `ticket_id` oder `public_id` (32 Hex-Zeichen) | 1.5.0 (Vertrag 1.3.0) |
| `wpcap_get_refund_state( $id )` | `ReadFacade::refund( $id )` | `refund_id` (Erstattungen haben keine `public_id`) | 1.5.0 (Vertrag 1.3.0) |
| `wpcap_get_occurrence_state( $id )` | `ReadFacade::occurrence( $id )` | `occurrence_id` | 1.5.0 (Vertrag 1.3.0) |
| `wpcap_get_event_state( $id )` | `ReadFacade::event( $id )` | `event_id` | 1.5.0 (Vertrag 1.3.0) |

Rückgabe (alle Schlüssel immer vorhanden, `version` = `ReadFacade::VERSION` = 1; Beträge sind Ganzzahlen in
Kleinsteinheiten von `currency`; Zeitpunkte in UTC als RFC 3339 mit `Z` oder `null`; Benutzer-IDs `null`, wenn
keine gesetzt ist):

| Funktion | Schlüssel |
|---|---|
| Bestellung | `version`, `order_id`, `public_id`, `status`, `payment_status`, `payment_provider` (Schlüssel des Anbieters), `currency`, `total_minor`, `subtotal_minor`, `discount_minor`, `tax_minor`, `refunded_minor`, `ticket_count` (alle Tickets der Bestellung; gezählt werden ausgestellte Tickets, Paketzeilen und Zusatzprodukte haben keine – ein eigenes `admission_ticket_count` ist hier daher nicht nötig), `checked_in_count`, `customer_user_id`, `created_at`, `updated_at`, `order_reference` (seit Vertrag 1.6.0: kurze Bestellnummer wie in Mails und als Zahlungsreferenz, z. B. `3F2A-9C1E`, aus der `public_id` abgeleitet; `Frontend\Format::order_reference()`) |
| Ticket | `version`, `ticket_id`, `public_id`, `order_id`, `order_public_id`, `ticket_type_id`, `occurrence_id`, `event_id`, `status`, `checked_in` (bool, Status `checked_in`), `refunded` (bool), `issued_at` |
| Erstattung | `version`, `refund_id`, `order_id`, `order_public_id`, `status`, `currency`, `amount_minor`, `tax_minor`, `deducted_minor`, `ticket_count`, `requested_by_user_id`, `approved_by_user_id`, `created_at`, `updated_at` |
| Termin | `version`, `occurrence_id`, `event_id`, `status`, `starts_at`, `ends_at`, `timezone`, `capacity`, `issued_ticket_count` (gültige und eingecheckte Tickets), `rescheduled_at` |
| Event | `version`, `event_id`, `status`, `occurrence_count`, `created_at`, `updated_at` |

Regeln:

- **Keine personenbezogenen Daten, keine Codes, kein Freitext.** Nie enthalten sind Namen, E-Mail-Adressen,
  Rechnungs- und Postanschriften, Teilnehmerangaben und -antworten, Ticketcodes und deren Hashes, QR- und
  Barcode-Werte, Zugangstoken, Referenzen der Zahlungsanbieter, Gründe und Fehlermeldungen von Erstattungen,
  Ort, Name, Slug und Beschreibung von Terminen und Events. Die Abfragen nennen ihre Spalten einzeln; diese Werte
  werden gar nicht erst geladen.
- **Nur lesen.** Je Aufruf eine SELECT-Abfrage, keine Schreibzugriffe, kein Cache, keine Hooks. Das Ergebnis ist
  der Stand der Datenbank im Moment des Aufrufs; zum Gegenlesen nach einem Ereignis (etwa einer Terminverschiebung)
  genügt ein erneuter Aufruf.
- **Keine Rechteprüfung.** Die Fassade ist eine PHP-API für Plugins auf derselben Website und prüft weder den
  angemeldeten Benutzer noch eine Capability. Wer das Ergebnis anzeigt oder weitergibt, prüft selbst, wer es sehen
  darf (zum Beispiel mit `PassCaptain\Access::can_access_occurrence()`). Die `public_id` einer Bestellung allein
  gewährt keinen Zugriff auf das Bestellportal.
- **Stabil innerhalb von Version 1.** Neue Schlüssel können dazukommen (zweite Stelle der Vertragsversion),
  bestehende Schlüssel behalten Namen, Typ und Bedeutung. `ReadFacade::VERSION` bleibt deshalb 1, auch mit `order_reference`
  (Vertrag 1.6.0); wer den Schlüssel braucht, prüft `WPCAP_CONTRACT_VERSION` >= 1.6.0 oder `isset( $state['order_reference'] )`.
- **Nicht enthalten:** Kontaktdaten zu einem Ticket (Name, E-Mail-Adresse) – auch nicht im
  [Einwilligungsstatus](#einwilligungsstatus-pc-4b), der nur den Stand der Einwilligungen liefert (PC-4b,
  Entscheidung der Inhaberin vom 08.12.2026).

```php
add_action( 'wpcap_ticket_checked_in', static function ( int $ticket_id ) {
	$ticket = function_exists( 'wpcap_get_ticket_state' ) ? wpcap_get_ticket_state( $ticket_id ) : null;
	if ( null === $ticket ) { return; }
	$occurrence = wpcap_get_occurrence_state( (int) $ticket['occurrence_id'] );
	// $ticket['public_id'], $ticket['event_id'], $occurrence['starts_at'] … – keine Namen, keine Codes.
} );
```

Test: `tests/integration/modules/zzzzzzzz_pc4_read_facade.php` (Positivliste der Schlüssel, beide ID-Arten,
unbekannte IDs, Markierungswerte für E-Mail, Name, Code und Freitext erscheinen nicht, nur SELECT-Abfragen).

### Einwilligungsstatus (PC-4b)

Entscheidung der Inhaberin vom 08.12.2026 (Antwort auf F-13, Aufgabe PC-4b): Die Lesefassade liefert zu einer
Bestellung oder einem Ticket den **Stand der Einwilligungen** – und nur diesen. Kontaktdaten gibt sie nicht heraus.
Nur Ergänzung, seit Vertrag 1.20.0.

| Funktion | Methode | ID-Argument |
|---|---|---|
| `wpcap_get_order_consent_state( $id )` | `PassCaptain\Api\ReadFacade::order_consents( $id )` | `order_id` oder `public_id` (32 Hex-Zeichen) |
| `wpcap_get_ticket_consent_state( $id )` | `ReadFacade::ticket_consents( $id )` | `ticket_id` oder `public_id` (32 Hex-Zeichen) |

Rückgabe (`null` für unbekannte oder ungültige IDs; alle Schlüssel immer vorhanden):

| Ergebnis | Schlüssel |
|---|---|
| Bestellung | `version` (1), `order_id`, `order_public_id`, `consents` (Einwilligungen der Bestellung im Checkout und aller ihrer Tickets) |
| Ticket | `version` (1), `ticket_id`, `ticket_public_id`, `order_id`, `order_public_id`, `consents` (Einwilligungen des Tickets und die Checkout-Einwilligungen seiner Bestellung) |
| Eintrag in `consents` | `key` (Kennung: bei `checkout` die Kennung aus `checkout_consents`, sonst der `field_key` des Teilnehmerfelds), `kind` (`checkout` = zusätzliche Einwilligung im Checkout, SET-PC-17; `participant_field` = als Einwilligung markiertes Teilnehmerfeld, A116; `consent_field` = Feld vom Typ „Einwilligung“, `Sales\Consents`), `ticket_id` (`null` bei `checkout`), `status` (`granted`, `withdrawn`, `never_given`), `text_version` (Version des erteilten Texts – SHA-256 bei `checkout`/`participant_field`, die vergebene Textversion bei `consent_field`; `null` bei `never_given`), `at` (Zeitpunkt des aktuellen Stands in UTC, RFC 3339 mit `Z`: Erteilung bzw. Widerruf; `null` bei `never_given`) |

- **Stand:** maßgeblich ist der jüngste Nachweis je Kennung (und Ticket). `never_given` steht bei einer aktiven
  Checkout-Einwilligung, die für die Events der Bestellung gilt, und bei einem aktiven Einwilligungsfeld der Ticketart,
  zu denen es keinen Nachweis gibt (wie `Sales\Consents::missing_for_ticket()`). Ein widerrufener Nachweis bleibt
  `withdrawn`, auch wenn die Einwilligung inzwischen abgeschaltet ist; eine Pflicht-Einwilligung kann `withdrawn` sein,
  ohne dass sich an Bestellung oder Tickets etwas ändert.
- **Keine Kontaktdaten:** nie E-Mail-Adresse, Name, Personen- oder IP-Hash, Einwilligungstext, Notiz, Quelle oder
  Benutzer-ID. Die Abfragen nennen ihre Spalten einzeln; diese Werte werden nicht geladen.
- **Nur lesen:** mehrere SELECT-Abfragen je Aufruf (Bestellung bzw. Ticket, Nachweise, Felder), keine
  Schreibzugriffe, kein Cache, keine Hooks des Plugins, keine Rechteprüfung (wie die übrige Lesefassade).

Test: `tests/integration/modules/zzzzzzzz_f2_consent_state.php` (Positivliste der Schlüssel, alle drei Arten und Stände,
Markierungswerte für E-Mail, Name und Text erscheinen nicht, nur lesende Abfragen).

### Zahlungshinweis und Bestellgrenzen

Seit Vertragsversion 1.6.0 (P6-06) liest ein Add-on – etwa die schreibende Bestell-API von Pass Captain Pro – den
Zahlungshinweis einer Überweisung und die Grenzen einer Bestellung über zwei Funktionen statt über
`Payments\Registry::get( 'manual' )->create_payment()`, `Orders::max_lines()` und `Orders::max_line_quantity()`
(die bleiben intern):

| Funktion | Methode | Rückgabe |
|---|---|---|
| `wpcap_get_payment_instructions( $order )` | `PassCaptain\Api\OrderInfo::payment_instructions()` | Hinweistext der manuellen Zahlart (Einstellung „Zahlungshinweis“ `manual_instructions`, sonst der Standardtext) für eine Bestellung mit `payment_provider` = `manual`; `null` für unbekannte Bestellungen (ID oder `public_id`) und andere Zahlarten |
| `wpcap_get_order_limits( $ticket_type_ids = [] )` | `OrderInfo::limits()` | `max_lines` (verschiedene Ticketarten je Bestellung, Filter `wpcap_max_lines`, 1–100, Standard 10; mehr Positionen lehnt der Checkout mit `wpcap_invalid_checkout` ab), `max_line_quantity` (Menge je Position, Einstellung `max_line_quantity`, Standard 100, Filter `wpcap_max_line_quantity`; mehr: `wpcap_invalid_item`, 400); mit Ticketart-IDs zusätzlich `ticket_types` (ID ⇒ `max_per_order` der Ticketart und `max_quantity`, der kleinere der beiden Werte; mehr als `max_per_order` lehnt der Checkout mit `wpcap_checkout_failed`, `data.reason` `quantity_limit`, 409 ab); unbekannte IDs fehlen, höchstens 100 IDs |

- **Ohne Nebenwirkung.** Anders als `create_payment()` eines Gateways legt `wpcap_get_payment_instructions()` nichts
  an: kein Zahlungsversuch, kein Datensatz, kein Audit, kein Hook (auch der Kern-Gateway `create_payment()` schreibt
  nichts; beide nutzen denselben Text `ManualGateway::instructions()`). Kontodaten, Fälligkeit und GiroCode bleiben im
  Bestellportal und in der Mail (`BankTransfer::details()`).
- **Keine Rechteprüfung** wie bei der Lesefassade: Der Text ist der Hinweis der Verkäuferin (kann ihre Bankverbindung
  nennen), keine Daten der Käuferin; wer ihn weitergibt, prüft selbst, wer ihn sehen darf.

Test: `tests/integration/modules/zz_p606_actions.php`.

### Bestellen für Add-ons (P6-06b)

Seit Vertragsversion 1.6.0 (P6-06b, gleicher Schritt wie P6-06) legt ein Add-on – etwa die schreibende Bestell-API von
Pass Captain Pro – Bestellungen an und storniert sie, ohne `Orders::create()`, `Orders::request_fingerprint()`,
`Orders::get()`, `Orders::cancel_order()`, `Settings::get()`, `Api\Auth::key_for()` oder `Admin\Queries::ticket_context()`
aufzurufen:

| Bisheriger Aufruf (intern) | Öffentliche Entsprechung |
|---|---|
| `Orders::create()` + `Orders::request_fingerprint()` | `wpcap_create_order( $order, $args )` – Aktion (Vertrag `actions` 1.1.0, [CONTRACTS.md](CONTRACTS.md#öffentliche-aktionsfunktionen-pc-7)): regulärer Checkout-Dienst mit allen Prüfungen, Zahlart `manual` oder `free`, `idempotency_key` Pflicht (gleicher Key + gleiche Bestellung = dieselbe Bestellung, andere Angaben = `wpcap_action_idempotency_conflict`) |
| `Orders::cancel_order()` | `wpcap_cancel_order( $order, $args )` – Aktion: nur unbezahlte Bestellungen; bezahlte → `wpcap_action_order_paid` (409), dann Erstattung |
| `Orders::get()` (Status, Zahlung, Beträge) | `wpcap_get_order_state()` ([Lesefassade](#lesefassade-für-zustände), mit `order_reference`) |
| `Orders::get()`/`Orders::items_for_order()` (Positionen, Reservierung) | `wpcap_get_order_items( $order )` (unten) |
| `Settings::get( 'enabled_providers' )`, `Settings::get( 'manual_hold_hours' )` | `wpcap_get_checkout_options( $args = [] )` (unten) |
| `Api\Auth::key_for( $request )` | `wpcap_api_request_key( $request )` (unten); für die Prüfung selbst weiter `wpcap_api_request_can()` |
| `Admin\Queries::ticket_context( $ticket_id )` | `wpcap_get_ticket( $ticket )` (Ticket, Ticketart-Name, Termin mit Beginn/Zeitzone, Event, öffentliche Bestell-ID; [Ticket-Lesevertrag](CONTRACTS.md#ticket-lesevertrag-v1)) bzw. `wpcap_get_ticket_details()`; die Käufer-E-Mail nur über `wpcap_get_ticket_details( $id, array( 'include_email' => true ) )` mit der Capability `wpcap_read_holder_email` (auditiert) |
| `BoxOffice\Service::confirm_device_payment()` | `wpcap_confirm_pos_payment()` (seit Vertrag 1.1.0, [Kartenterminals](#kartenterminals-an-der-kasse-box-office)) |
| `Audit::record()` (eigene Einträge) | `wpcap_connector_audit( 'pass-captain-pro', $action, … )` ([Protokolleintrag eines Connectors](#protokolleintrag-eines-connectors)): Pro registriert sich als Connector-Quelle `pass-captain-pro`; Einträge ohne Personendaten, je Connector ratenbegrenzt (Standard 60 je Minute; Pro hebt sein eigenes Limit seit Vertrag 1.7.0 über den Filter `wpcap_connector_audit_limit` an). Die Aktionen selbst schreiben schon `api_action` (mit `developer_key_id` bei `api_request`) |

| Funktion | Methode | Rückgabe |
|---|---|---|
| `wpcap_get_order_items( $order )` | `PassCaptain\Api\OrderInfo::items()` | `order_id` (öffentliche ID), `currency`, `items` (je Bestellzeile `ticket_type_id`, `occurrence_id`, `event_id`, `quantity`, `refunded_quantity`, `unit_price_minor`, `line_total_minor`, `discount_minor`, `tax_minor`, `package_id` – seit Schema 3.18.7 (Paket-Folgeaufgabe 1, nur Ergänzung): Paket einer Bestandteil-Zeile, sonst 0; eine Ticketart kann zweimal vorkommen, einzeln und als Paket-Bestandteil), `ticket_count` (Summe der Mengen, Paketzeilen und Zusatzprodukte eingeschlossen), `admission_ticket_count` (nur Positionen mit Einlass: Tickets, auch die Ticket-Bestandteile eines Pakets; ohne Paketzeilen und Zusatzprodukte – neu, nur Ergänzung; ein Paket aus 1 Ticket + Parkplatz zählt `ticket_count` 3, `admission_ticket_count` 1), `refunded_quantity` bei Zusatzprodukt- und Paketzeilen: seit Schema 3.18.8 die mit ganzen Paketen erstatteten Einheiten (Erstattung „ganzes Paket“, vorher immer 0; Ticketzeilen unverändert: erstattete Tickets), `service_fee_minor` (Servicegebühr-Positionen als Summe), `hold_expires_at` (Ende der aktiven Reservierung, UTC, ISO 8601, sonst `null`); `null` für unbekannte Bestellungen (ID oder `public_id`). Keine Namen, keine E-Mail |
| `wpcap_get_checkout_options( $args = [] )` | `OrderInfo::checkout_options()` | `currency` (`$args['currency']`, sonst `default_currency`), `providers` (Zahlarten, die eine Käuferin jetzt wählen kann: aktiviert und für die Währung eingerichtet; nur `id` und `title`), `order_providers` (was `wpcap_create_order()` gerade annimmt: `manual` nur, wenn die Überweisung nutzbar ist, und `free`), `hold_minutes`, `manual_hold_hours`, `manual_cutoff_hours`, `require_terms` (bool), `terms_version`, `locale` (`$args['locale']`, sonst Website-Sprache) und seit Vertrag 1.8.0 `min_age` (mit `$args['ticket_type_ids']`: höchstes Mindestalter dieser Ticketarten, informativ und unabhängig von der Einstellung `min_age_checkbox`; ohne Ticketarten 0), `age_confirmation` (bool: der Checkout verlangt für diese Ticketarten die Bestätigung `confirm_age` – nur bei eingeschalteter Einstellung `min_age_checkbox` und `min_age` > 0) und `age_confirmation_text` (Bestätigungstext in `locale`, nur wenn `age_confirmation` true ist, sonst `null`; Pro-Prüfung Runde 3). Keine Geheimnisse, keine Kontodaten |
| `wpcap_api_request_key( WP_REST_Request $request )` | `Api\Auth::key_for()` | der Key, den `wpcap_api_request_can()` für genau diese Anfrage geprüft hat: `api_key_id`, `user_id` (Inhaberin), `event_id`, `scopes` (alle Scopes des Keys), `scope` (der geprüfte); `null` ohne geprüften Key. Nie das Geheimnis oder sein Hash |

- **Rechte:** `wpcap_create_order()`/`wpcap_cancel_order()` prüfen `wpcap_manage_orders` mit Event-Recht – oder, in
  einer Add-on-Route mit Entwickler-API-Key, die geprüfte Anfrage als `$args['api_request']` (die Aktion läuft dann als
  Key-Inhaberin und nur für das Event des Keys). So braucht die Route kein eigenes Rechte-Mapping:

```php
$allowed = wpcap_api_request_can( $request, 'orders.write' ); // in der permission_callback
// im Callback:
$result = wpcap_create_order( array(
	'email'            => $request['email'],
	'items'            => $request['items'],
	'payment_provider' => 'manual',
	'accept_terms'     => (bool) $request['accept_terms'],
), array( 'idempotency_key' => $request->get_header( 'idempotency-key' ), 'api_request' => $request ) );
```

- **Sitzplätze (Paket-Folgeaufgabe 4, `actions` 1.5.0 seit Vertrag 1.18.0):** optionales Feld `seats` der Bestellung in derselben
  Form wie im Checkout – `{"<ticket_type_id>": [seat_id, …]}` oder `[{ticket_type_id, seat_id}, …]`, höchstens 20 Plätze.
  Für ein Paket wird die `ticket_type_id` des **Bestandteils** mit Saalplan angegeben (nie die des Pakets:
  `seat_package_type`). Ticketarten mit Saalplan ohne Eintrag in `seats` bekommen wie bisher automatisch die besten
  freien Plätze (keine Rollstuhl- und Begleitplätze). `seats` gehört zum Fingerabdruck der Idempotenz; ohne aktives
  Saalplan-Modul ist ein nicht leeres `seats` `wpcap_action_invalid` (`arg` `seats`). Die Sitz-IDs liefert
  `GET /pass-captain/v1/seating/occurrences/{id}` (`seats[].id`, `types`). Ablehnungen: `seat_unavailable`,
  `seat_sold_out` (rejected) und `seat_selection_invalid`, `seat_quantity_mismatch`, `seat_zone_mismatch`,
  `seat_companion_only`, `seat_package_type` (invalid).
- **Ablehnungen** tragen einen `data.reason` der geschlossenen Liste `Actions::ORDER_REASONS`
  ([CONTRACTS.md](CONTRACTS.md#ablehnungsgründe-von-wpcap_create_order)), z. B. `terms_required`, `terms_outdated`,
  `age_required`, `sold_out`, `quantity_limit`; unbekannte Gründe werden `not_allowed` bzw. `invalid`.
- **Umstieg:** Bestellungen, die das Add-on früher selbst mit `Orders::create()` angelegt hat, findet
  `$args['legacy_idempotency'] = array( 'namespace' => 'pcpro_api', 'key' => 'k<api_key_id>:<Header>' )` als
  Wiederholung (nur im Rahmen des Keys bzw. Benutzers; andere Angaben → Konflikt).
- **Zahlarten:** `manual` (Überweisung; Hinweistext im Ergebnis `payment_instructions`, Bankdaten in der Bestellmail
  und im Bestellportal) und `free`. Online-Zahlarten bietet die Aktion nicht an: deren Zahlungsseite braucht den
  Browser der Käuferin; dafür bleibt der Checkout (`POST /pass-captain/v1/checkout`).
- **Lesefunktionen** ohne Rechteprüfung und ohne Nebenwirkung wie die Lesefassade.

Test: `tests/integration/modules/zz_p606b_orders.php`.

## Lesedienst für Connectoren

Seit `WPCAP_CONTRACT_VERSION` 1.4.0 (Plugin 1.6.0, PASS-E17-01) liest ein Connector ein Ticket oder eine Bestellung samt
Termin, Event, Inhaber und Check-ins über einen versionierten Dienst, statt Tabellen von Pass Captain direkt
abzufragen. Er baut auf der [Lesefassade](#lesefassade-für-zustände) auf: `ticket`, `order`, `occurrence` und
`event` sind genau deren Arrays; Tabellen- oder Spaltennamen kommen nicht vor.

| Funktion | Methode | ID-Argument | seit |
|---|---|---|---|
| `wpcap_get_ticket_details( $id, $args = [] )` | `PassCaptain\Api\TicketDetails::ticket( $id, $args )` | `ticket_id` oder `public_id` (32 Hex-Zeichen) | 1.6.0 (Vertrag 1.4.0) |
| `wpcap_get_order_ticket_details( $id, $args = [] )` | `TicketDetails::order( $id, $args )` | `order_id` oder `public_id` (32 Hex-Zeichen) | 1.6.0 (Vertrag 1.4.0) |
| `wpcap_get_ticket_ids( $args = [] )` | `TicketDetails::ticket_ids( $args )` | genau eins von `occurrence_id`, `event_id`, `ticket_type_id` in `$args` | 1.7.0 (Vertrag 1.5.0) |
| `wpcap_get_event_catalog( $args = [] )` | `TicketDetails::catalog( $args )` | – | 1.7.0 (Vertrag 1.5.0) |

Rückgabe (`null`, wenn es den Datensatz nicht gibt; alle Schlüssel immer vorhanden; `version` =
`TicketDetails::VERSION` = 1):

| Teil | Schlüssel |
|---|---|
| Ticket-Ergebnis | `version`, `ticket`, `occurrence`, `event`, `holder`, `checkins` |
| Bestellungs-Ergebnis | `version`, `order` (Bestellung der Lesefassade), `tickets` (Liste von Ticket-Ergebnissen, nach Ticket-ID, höchstens 500) |
| `ticket` | Ticket der Lesefassade (`version`, `ticket_id`, `public_id`, `order_id`, `order_public_id`, `ticket_type_id`, `occurrence_id`, `event_id`, `status`, `checked_in`, `refunded`, `issued_at`) |
| `occurrence` | Termin der Lesefassade (`starts_at`, `ends_at`, `timezone`, `status`, `rescheduled_at` …) + `cancelled` (bool, Status `cancelled`), `rescheduled` (bool, `rescheduled_at` gesetzt); `null` ohne Termin |
| `event` | Event der Lesefassade + `cancelled` (bool); `null` ohne Event |
| `holder` | `user_id` (WordPress-Konto des Inhabers: ohne eigene Teilnehmer-E-Mail das Konto der Bestellung, sonst das Konto mit der Teilnehmer-E-Mail; `null`, wenn es keins gibt), `is_buyer` (bool), `email_included` (bool), `email` (nur mit Berechtigung, sonst `null`) |
| `checkins` | Liste der Einlass-Einträge (`checked_in`, `checked_out`, `undone`), älteste zuerst, höchstens 200: `checkin_id`, `result`, `at` (UTC, RFC 3339), `source` (z. B. `web`, `app`), `device_id` (`null` ohne Gerät) |

`$args`:

- `include_email` (bool): die E-Mail-Adresse des Inhabers anfordern. Sie kommt nur, wenn der lesende Benutzer die
  eigene Capability **`wpcap_read_holder_email`** (`TicketDetails::EMAIL_CAP`) hat. Der Kern vergibt sie an keine
  Rolle, auch nicht an Administratoren; die Betreiberin vergibt sie bewusst, etwa an den Dienstbenutzer eines
  Connectors. Jede Herausgabe schreibt einen Eintrag ins Audit-Log (Aktion `holder_email_read`, Objekt Ticket,
  Details `source` und `reader_user_id`, nie die Adresse).
- `user_id` (int): der lesende Benutzer, Vorgabe der angemeldete Benutzer. In Hintergrundjobs (Zustellung der
  Connector-Ereignisse) ist niemand angemeldet; der Connector nennt dann seinen Dienstbenutzer.
- `source` (string): Kennung des Aufrufers für das Audit-Log, üblicherweise der Connector-Schlüssel.

Sonst gelten die Regeln der Lesefassade: keine Namen, keine Codes, kein Freitext, keine Rechteprüfung außer für die
E-Mail-Adresse, stabil innerhalb von Version 1 (neue Schlüssel nur mit neuer zweiter Stelle der Vertragsversion).
Nicht enthalten sind die Kennung des scannenden Mitarbeiters und die Teilnehmerangaben.

```php
$ok = defined( 'WPCAP_CONTRACT_VERSION' ) && version_compare( WPCAP_CONTRACT_VERSION, '1.4.0', '>=' )
	&& version_compare( WPCAP_CONTRACT_VERSION, '2.0.0', '<' );
$details = $ok ? wpcap_get_ticket_details( $ticket_id, array( 'source' => 'my_connector' ) ) : null;
if ( $details && ! $details['occurrence']['cancelled'] ) {
	$user_id = $details['holder']['user_id']; // Kurszugang für dieses Konto …
}
```

Test: `tests/integration/modules/zz_e17_connector_api.php`.

### Erweiterungen in Vertrag 1.5.0

Seit Vertragsversion 1.5.0 (Plugin 1.7.0, C9, Wunsch des LearnBoating-Ticket-Connectors) kommen vier Teile dazu,
alle additiv: Ohne die neuen Argumente liefern `wpcap_get_ticket_details()` und `wpcap_get_order_ticket_details()`
genau die Arrays von 1.4.0 (gleiche Schlüssel in gleicher Reihenfolge), `version` bleibt 1. Wie bisher prüft der
Dienst keine Rechte außer für die E-Mail-Adresse (`wpcap_read_holder_email`); die neuen Teile enthalten keine
E-Mail-Adressen, Namen von Personen oder andere personenbezogenen Daten.

Neue `$args` für `wpcap_get_ticket_details()` und `wpcap_get_order_ticket_details()`:

- `include_location` (bool): `occurrence` bekommt `location` (Veranstaltungsort des Termins als Text, `null`
  wenn leer) und `venue_country` (ISO-Ländercode des Veranstaltungsorts, `null` wenn nicht gesetzt)
  (`TicketDetails::LOCATION_KEYS`).
- `include_holder_changes` (bool): `holder` bekommt `holder_changed` (bool: Wurde der Inhaber je gewechselt?) und
  `holder_change_count` (int: Zahl der Inhaberwechsel durch Zuweisung an eine andere Person plus Übertragungen,
  wie beim Limit `max_holder_changes`) (`TicketDetails::HOLDER_CHANGE_KEYS`). Nur die Zahl, nie frühere Inhaber.

**`wpcap_get_ticket_ids( $args )`** liefert die öffentlichen IDs (`public_id`) der Tickets eines Termins, Events
oder einer Ticketart, nach Ticket-ID sortiert, seitenweise. `null`, wenn die Argumente ungültig sind oder es den
Termin, das Event bzw. die Ticketart nicht gibt.

| Argument | Bedeutung |
|---|---|
| `occurrence_id`, `event_id`, `ticket_type_id` | genau eins davon (positive ID) |
| `statuses` | Liste von Ticketstatus (z. B. `valid`, `checked_in`, `revoked`) oder `'any'`; ohne Angabe nur gültige und eingecheckte, nicht erstattete Tickets |
| `limit` | Tickets je Seite, Vorgabe 100, höchstens 1000 |
| `after` | Ticket-ID, nach der die Seite beginnt (Vorgabe 0); für die nächste Seite `next_after` der vorigen übergeben |

Rückgabe (`TicketDetails::TICKET_IDS_KEYS`): `version`, `scope` (`occurrence_id`, `event_id` oder
`ticket_type_id`), `scope_id`, `statuses` (die angewandte Liste, leer bei `'any'`), `ticket_ids` (Liste der
`public_id`), `next_after` (int für die nächste Seite, `null` auf der letzten Seite).

**`wpcap_get_event_catalog( $args )`** liefert die Events mit ihren Ticketarten, auch Events und Ticketarten ohne
künftige Termine, nach Event-ID sortiert, seitenweise. Argumente: `statuses` (Liste von Eventstatus, z. B.
`published`, `draft`, `cancelled`; Vorgabe alle), `limit` (Events je Seite, Vorgabe 50, höchstens 200), `after`
(Event-ID). `null` bei ungültigen Argumenten.

| Teil | Schlüssel |
|---|---|
| Ergebnis (`CATALOG_KEYS`) | `version`, `events`, `next_after` |
| je Event (`CATALOG_EVENT_KEYS`) | `event_id`, `name`, `status`, `cancelled` (bool), `occurrence_count`, `next_starts_at` (Beginn des nächsten nicht abgesagten künftigen Termins, UTC, RFC 3339; `null` ohne künftigen Termin), `ticket_types` |
| je Ticketart (`CATALOG_TYPE_KEYS`) | `ticket_type_id`, `occurrence_id`, `name`, `status`, `kind` (`ticket`, `addon` für eine Zusatzleistung oder `package`), `visibility`, `currency`, `price_minor`, seit Vertrag 1.14.0 `components` (bei einem Paket je Bestandteil `ticket_type_id`, `name`, `kind`, `quantity` wie im öffentlichen REST-Vertrag 1.4, sonst `[]`; Paket-Folgeaufgabe 4, seit öffentlichem Vertrag 1.5 (Vertrag 1.18.0): ein Bestandteil mit Saalplan trägt zusätzlich `seated` = `true`, andere haben den Schlüssel nicht) |

Nicht enthalten: Beschreibungen, Slugs, Bilder, Zugangscodes, Mitarbeiterhinweise, Kontingente und Steuerangaben. Die
Namen von Event und Ticketart sind Rohtext; der Connector maskiert sie bei der Ausgabe selbst.

```php
$ok = defined( 'WPCAP_CONTRACT_VERSION' ) && version_compare( WPCAP_CONTRACT_VERSION, '1.5.0', '>=' )
	&& version_compare( WPCAP_CONTRACT_VERSION, '2.0.0', '<' );
$after = 0;
do {
	$page = $ok ? wpcap_get_ticket_ids( array( 'event_id' => $event_id, 'after' => $after ) ) : null;
	foreach ( $page ? $page['ticket_ids'] : array() as $public_id ) {
		$details = wpcap_get_ticket_details( $public_id, array( 'include_location' => true, 'include_holder_changes' => true, 'source' => 'my_connector' ) );
	}
	$after = $page ? $page['next_after'] : null;
} while ( null !== $after );
```

Test: `tests/integration/modules/zz_c9_read_contract.php`.

## Kundenübersicht für Helpdesk-Plugins (Customer 360)

Seit `WPCAP_CONTRACT_VERSION` 1.23.0 (Wunsch von Support Captain Pro für die Seitenleiste „Customer 360“ an
Helpdesk-Tickets). Ein Helpdesk-Plugin liest die Tickets und Pässe einer Kundin und verlängert Mitgliedspässe nur über
diese Funktionen (`src/functions.php`, Klasse `PassCaptain\Api\Customers`), **nie über die Tabellen** von Pass Captain.
Die Ergebnisse enthalten keine Ticketcodes, QR- oder Passgeheimnisse, keine Teilnehmernamen und keine Anschriften.

**Recht und Sichtbereich.** Die abfragende Person (`viewer`, bei der Verlängerung `actor_id`; Standard der aktuelle
Benutzer) braucht `wpcap_manage_orders` wie die Bestell- und Ticketseiten im Admin und die REST-Liste der
Mitgliedspässe; sonst `WP_Error` `wpcap_forbidden` (403), ebenso bei einer unbekannten Benutzer-ID. Die Funktion läuft
für die Dauer des Aufrufs als diese Person (danach ist der vorherige Benutzer wieder aktiv). Es gilt ihr
Event-Sichtbereich (`Access`, wie die Ticketliste im Admin: Event-Zuweisung, Termin-Zuweisung, Orts- und
Partner-Bereich): Tickets anderer Events fehlen in `items` **und** in `total`. Mitgliedspässe erscheinen nur, wenn alle
ihre Regeln im Sichtbereich liegen (wie `GET /member-passes`). Administrator:innen sehen alles.

| Funktion | Rückgabe |
|---|---|
| `wpcap_get_customer_tickets( int\|string $email_or_user_id, array $args = array() )` | `array` mit `items`, `total` (alle Treffer im Sichtbereich), `truncated` (`total` > Anzahl `items`) oder `WP_Error` `wpcap_forbidden` (403), `wpcap_invalid_customer` (400). `$args`: `limit` (Standard 20, höchstens 100; ungültige Werte = Standard), `viewer` (Benutzer-ID). |
| `wpcap_get_member_passes( string $email, array $args = array() )` | `array` mit `items`, `total`, `truncated` oder `WP_Error` `wpcap_forbidden`, `wpcap_invalid_customer` (ungültige Adresse). `$args`: `limit` (Standard 50, höchstens 200), `viewer`. Betrachtet werden höchstens die 1.000 neuesten Pässe einer Adresse. |
| `wpcap_extend_member_pass( int $pass_id, string $valid_until, array $args = array() )` | `array` mit `pass_id` (int), `valid_until` (UTC, `Y-m-d H:i:s`), `status` (`extended`, `pending_approval`, `unchanged`) oder `WP_Error` `wpcap_forbidden` (403), `wpcap_pass_not_found` (404), `wpcap_reason_required` (400), `wpcap_invalid_date` (400), `wpcap_pass_not_extendable` (409; 503 während eines ausstehenden Datenbank-Updates). `$args`: `reason` (Pflicht, bis 255 Zeichen), `actor_id` (Benutzer-ID). |

**Wer ist die Kundin?** Eine E-Mail-Adresse wird getrimmt und ohne Rücksicht auf Groß-/Kleinschreibung verglichen.
Treffer sind Tickets, deren Bestellung sie gekauft hat (`customer_email`), die auf sie ausgestellt sind (E-Mail am
Ticket) oder ihr zugewiesen wurden (Ticketzuweisung). Eine Benutzer-ID steht für das Konto: dessen Bestellungen
(Bestellung mit diesem Konto, wie „Meine Tickets“ und die Käuferlimits) **und** alle Treffer der E-Mail-Adresse des
Kontos. Eine bloße E-Mail-Adresse findet keine Kontobestellungen mit anderer Adresse. Ein Konto ohne E-Mail-Adresse
findet nur seine Bestellungen.

Ein Eintrag von `items` (neueste zuerst, nach Ticket-ID absteigend):

| Feld | Typ | Bedeutung |
|---|---|---|
| `ticket_id` | int | interne Ticket-ID (für `wpcap_get_ticket()`, `wpcap_get_ticket_details()`) |
| `kind` | string | `ticket` (Ticket eines Termins) oder `pass` (Festival-/Mehrtagespass, Modul Pässe, [PASSES.md](PASSES.md)) |
| `event_id`, `event_title` | int, string | Event des Termins; bei Pässen das Event des Verkaufstermins (Anker) |
| `occurrence_id` | int\|null | Termin des Tickets; `null` bei Pässen (sie gelten für mehrere Termine) |
| `starts_at` | string\|null | Beginn in UTC, ISO 8601 (`2027-05-01T17:00:00Z`); bei Pässen der erste enthaltene Termin |
| `status` | string | `valid`, `checked_in`, `revoked` oder `refunded` (erstattet, unabhängig vom gespeicherten Status) |
| `order_id` | int\|null | interne Bestell-ID |
| `checked_in` | bool | eingelassen (Status `checked_in` oder mehr Einlässe als Rücknahmen; bei Pässen ein Einlass an einem enthaltenen Termin) |

Ein Eintrag von `wpcap_get_member_passes()` hat dieselben Felder wie ein Eintrag von `GET /member-passes`: `pass_id`,
`email`, `status` (`pending`, `active`, `revoked`, `rejected`), `valid_from`, `valid_until` (UTC, `Y-m-d H:i:s`),
`requested_by`, `approved_by` (Benutzer-IDs), `uses` (Einlösungen gesamt), `rules` (je Regel `event_id`,
`ticket_type_id`, `uses_total`, `uses_per_day`; 0 = unbegrenzt) und seit Contract 1.23.0 `pending_extension` (`null` oder
`valid_until`, `requested_by`, `requested_at`, `reason` einer beantragten Verlängerung). Einen Tarif- oder Planname
haben Mitgliedspässe nicht; was ein Pass erlaubt, steht in `rules`. Passcode und Code-Hash gibt es nie.
`GET /pass-captain/v1/member-passes` nimmt seit Contract 1.23.0 den Parameter `email` (gültige E-Mail-Adresse, sonst 400
`rest_invalid_param`; getrimmt, klein geschrieben) und filtert damit auf dem Server, ohne die Grenze der 200 neuesten
Pässe aller Adressen.

**Verlängern.** `$valid_until` ist `Y-m-d` (Ende dieses Tages in der Zeitzone der Website, wie beim Ausstellen) oder
`Y-m-d H:i:s` (UTC) und muss nach dem bisherigen Ende liegen (sonst `wpcap_invalid_date`). Verlängert werden nur aktive
Pässe, auch bereits abgelaufene; widerrufene, abgelehnte und noch nicht freigegebene Pässe ergeben
`wpcap_pass_not_extendable`. Recht wie beim Widerrufen: `wpcap_manage_orders` und jede Regel im eigenen Bereich. Es gilt
das **Vier-Augen-Prinzip wie beim Ausstellen** ([PASSES.md](PASSES.md#mitgliedspässe-kern-srcmembershipsphp)):

- Administrator:innen (`manage_options`) verlängern direkt: `status` `extended`, Audit `member_pass_extended`, Action
  `wpcap_member_pass_extended` ([HOOKS.md](HOOKS.md)). Eine offene beantragte Verlängerung wird dabei verworfen.
- Alle anderen beantragen nur: `status` `pending_approval`, `valid_until` = beantragtes Ende, Audit
  `member_pass_extension_requested`. Der Pass bleibt aktiv und gilt bis zu seinem bisherigen Ende. Ein neuer Antrag
  ersetzt einen offenen; derselbe Antrag noch einmal ändert nichts (`status` `unchanged`).
- Eine zweite Person mit `wpcap_approve_comps` und Event-Zuweisung für jede Regel gibt frei oder lehnt ab:
  `POST /member-passes/{id}/approve` (Antwort `{"pass_id", "status": "extended", "valid_until"}`) bzw. `/reject`
  (Antwort `{"status": "rejected"}`) oder die Liste „Beantragte Verlängerungen“ auf der Admin-Seite
  **Mitgliedspässe**. Die beantragende Person kann nie selbst freigeben (`wpcap_pass_four_eyes`). Audit
  `member_pass_extension_approved` bzw. `member_pass_extension_rejected`; die Action feuert nur bei der Freigabe.

## Werbe-Einwilligung beim Kauf

Owner-Entscheidung vom 30.11.2026 (Antwort auf die Suite-Entscheidung F-13/S11): Pass Captain bietet im eigenen
Checkout und im WooCommerce-Checkout (klassisch und Block) eine **freiwillige** Werbe-Einwilligung an
(Einstellung `marketing_optin`, Standard aus; Text `marketing_optin_text` je Sprache, Rechtsprüfung). Das Kästchen
ist nie vorangekreuzt und keine Pflicht. Ohne Einwilligung bleiben Kontakte rein transaktional; Pass Captain selbst
verschickt keine Werbung.

Nachweis (ein Einwilligungsmodell, E-17): jede Erteilung und jeder Widerruf ist eine Zeile in `wpcap_consent_log`
(`ticket_id` 0, `field_id` 0, `field_key` `marketing`) mit Bestellung, exaktem Text samt Version (SHA-256,
`wpcap_consent_texts`), Sprache, Zeitpunkt (UTC), Quelle (`checkout`, `woocommerce`, `portal`, `api`,
`workflow_unsubscribe`, `privacy_erasure`) und der Person nur als verschlüsseltem Hash der E-Mail-Adresse. Keine
Schemaänderung. Der aktuelle Stand einer Adresse ist die letzte Zeile.

Öffentliche Schnittstelle (Vertrag 1.7.0, additiv):

| Andockpunkt | Rückgabe | Bedeutung |
|---|---|---|
| `wpcap_has_marketing_consent( string $email )` | `bool` | `true`, wenn die letzte Zeile der Adresse eine Erteilung ist (erteilt und nicht widerrufen). |
| `wpcap_withdraw_marketing_consent( string $email, array $args = array() )` | `true` oder `WP_Error` (`wpcap_marketing_invalid_email`) | Erfasst den Widerruf; idempotent (`true` auch ohne Einwilligung). `$args`: `source` (Standard `api`), `note`. Audit-Eintrag ohne Klartext-Adresse (gekürzter Hash). |
| Action `wpcap_marketing_consent_changed( string $email_hash, bool $granted, array $context )` | – | Nach jeder Erteilung und jedem Widerruf. `$email_hash` ist der seitenspezifische, verschlüsselte Hash (HMAC) der Adresse – keine Adresse im Klartext. `$context`: `log_id`, `order_id`, `source`, `locale`, `text_version`, `at` (UTC). |

Brücke zu Workflow Captain (`src/Integrations/WorkflowCaptain/Consent.php`): Pass Captain beantwortet den Filter
`workflow_captain_has_consent_v1( false, int $user_id, array $context )` mit `true`, wenn für den WordPress-Nutzer
eine aktive Einwilligung besteht (Konto-E-Mail, E-Mail eigener Bestellungen oder angemeldet erteilter
Einwilligungen); ein `true` eines anderen Plugins bleibt `true`, sonst bleibt der Wert unverändert. Die Action
`workflow_captain_unsubscribed_v1( int $user_id, array $context )` (Abmeldelink von Workflow Captain, S11) widerruft
die Einwilligungen dieses Nutzers (Quelle `workflow_unsubscribe`, idempotent; im Multisite nur für die eigene
`site_id`). Workflow Captain erreicht derzeit nur Nutzerkonten; die Einwilligung von Gastkäufern ist per E-Mail
nachgewiesen und über `wpcap_has_marketing_consent()` abfragbar. In der Bestellübersicht steht der Stand mit der
Schaltfläche „Werbe-E-Mails abbestellen“. Datenschutz: eigener Exporter und Löscher (Löschen = Widerruf und
Anonymisieren), Aufbewahrung wie die Käuferdaten in Bestellungen (`retention_order_years` nach dem Widerruf).

## Zusätzliche Einwilligungen im Checkout

SET-PC-17 (Mechanismus ohne Vorentscheidung; Texte und Pflicht-Kennzeichen legt der Betreiber nach Rechtsprüfung fest):
Die Einstellung „Zusätzliche Einwilligungen im Checkout“ (`checkout_consents`, Reiter „Rechtliches“, im Register mit
**Rechtsprüfung** markiert, Standard leer = bisheriges Verhalten) enthält bis zu 20 Einwilligungen, je mit Kennung
(`[a-z][a-z0-9_]`, höchstens 40 Zeichen), Text (Klartext, höchstens 190 Zeichen) und Übersetzungen je Sprache,
Pflicht-Kennzeichen, Reihenfolge, Event-Auswahl (leer = alle Events) und Aktiv-Schalter. Gespeichert wird sie als
Map `kennung => { label, translations, required, position, events, active }` (Import und WP-CLI nehmen dieselbe Form;
Prüfung über das Register, `CheckoutConsents::sanitize()`).

- **Eigener Checkout:** Die Event-Karte zeigt die Kästchen der Events vor dem Bestellknopf, **nie vorangekreuzt**;
  Pflicht-Kästchen tragen `required`. Die REST-Bestellung (`POST /checkout`) nimmt `checkout_consents` als Objekt
  `kennung => Textversion` (die angezeigte Version, SHA-256; `true`/`"1"` = aktuelle Version). Fehlt eine
  Pflicht-Einwilligung, lehnt der Server mit `wpcap_consent_required` ab (Status 400, `data.field`
  `checkout_consent_<kennung>`, `data.consent`). Kasse, Gästeliste, Wartelisten-Angebote und vertraute Adapter werden
  nicht gefragt (wie die Altersbestätigung); `wpcap_create_order()` ist ein vertrauter Kanal und fragt ebenfalls nicht.
- **WooCommerce:** klassischer Checkout (Felder `wpcap_checkout_consents[kennung]` und
  `wpcap_checkout_consents_version[kennung]`, Prüfung in `woocommerce_after_checkout_validation`) und Checkout-Block
  (Warenkorb-Daten `extensions.wpcap.checkout_consents`: Liste aus `key`, `label`, `version`, `required`;
  Checkout-Daten `extensions.wpcap.checkout_consents`: `kennung => Textversion`; fehlt eine Pflicht-Einwilligung,
  bricht die Store API mit `wpcap_consent_required` ab). Die angekreuzten Einwilligungen liegen als Bestellmeta
  `_wpcap_checkout_consents` an der WooCommerce-Bestellung und werden mit jeder Pass-Bestellung (je Verkäufer)
  nachgewiesen, deren Events sie betreffen.
- **Nachweis:** je angekreuzter Einwilligung eine Zeile in `wpcap_consent_log` (`ticket_id` 0, `field_id` 0,
  `field_key` `checkout_consent:<kennung>`) mit Bestellung, exaktem Text samt Version (`wpcap_consent_texts`,
  Zweck `checkout_consent:<kennung>`), Sprache, Zeitpunkt (UTC), Quelle (`checkout` oder `woocommerce`),
  `note` `required`/`optional` und der Person nur als verschlüsseltem Hash der E-Mail-Adresse; Audit
  `checkout_consent_granted` ohne Adresse. Keine Schemaänderung. Sichtbar in der Bestelldetailansicht
  („Einwilligungen im Checkout“), im Datenschutz-Export (Exporter `pass-captain-checkout-consents`); der Löscher
  und die Aufbewahrung (`retention_order_years`) entfernen den Personenbezug, der Nachweis bleibt anonym.
- **Widerruf** (Entscheidung der Inhaberin vom 08.12.2026): im Bestellportal (Karte „Einwilligungen“, Quelle
  `portal`) und in der Bestelldetailansicht („Widerruf erfassen“, Quelle `admin` mit Benutzer-ID). Jeder Widerruf
  ist eine eigene Zeile (`action` `withdrawn`, Textversion, Sprache und Personen-Hash der Erteilung, Zeitpunkt,
  Quelle, `note` wie bei der Erteilung); nichts wird gelöscht oder geändert, maßgeblich ist die jüngste Zeile je
  Bestellung und Kennung. Audit `checkout_consent_withdrawn`. Auch Pflicht-Einwilligungen (Vertragsbestandteil)
  lassen sich widerrufen; der Widerruf wird nur protokolliert, Bestellung und Tickets bleiben bestehen
  (Rechtsprüfung). Die Bestelldetailansicht zeigt den aktuellen Stand, der Datenschutz-Export auch den Widerruf.
  Kein neuer Hook.
- **Lesefunktion:** nur der Stand (ohne Kontaktdaten) über den [Einwilligungsstatus](#einwilligungsstatus-pc-4b)
  der Lesefassade.

## Pass Captain Pro / Add-on-Schnittstellen

Andockpunkte, die für das Premium-Add-on „Pass Captain Pro“ entstanden sind (Repository `hastla007/captain-pro`,
Ordner `addons/pass-captain-pro`) und jedem anderen Add-on genauso offenstehen; alle bestehen seit Plugin 1.5.0. Der Kern implementiert die
Premiumfunktionen **nicht** (keine E-Rechnung, kein Warteraum, kein White Label, keine schreibenden API-Routen) –
nur stabile, getestete Schnittstellen (`tests/integration/modules/zzzzz_x5_addon_hooks.php`). Ohne Callbacks
verhält sich der Kern unverändert. Alle Hooks: [HOOKS.md](HOOKS.md).

| Vorgeschlagener Name | Umsetzung im Kern |
|---|---|
| `wp_pass_captain_admin_menu_built_v1( $parent_slug )` | unverändert übernommen |
| `…_invoice_created_v1( $invoice_id, $type )` | `wp_pass_captain_invoice_created_v1( int $id, string $type, array $context )` |
| `PassCaptain\Api\Invoices::get( $id )`, `wpcap_get_invoice( $id )` | beide, mit optionalem zweitem Argument `$type` (`invoice`, `correction`, `settlement`, seit P2-05 auch `correction_reversal`) |
| `…_invoice_mail_attachments_v1` | `wp_pass_captain_invoice_mail_attachments_v1( array $files, int $id, string $type, array $context )` |
| `…_invoice_links_v1` | `wp_pass_captain_invoice_links_v1( array $links, int $id, string $type, array $context )` |
| `…_brand_name_v1`, `…_brand_logo_v1` | `wp_pass_captain_brand_name_v1( $name, $context )`, `wp_pass_captain_brand_logo_v1( $url, $context )` |
| Filter für Titel und Icon des Admin-Menüs | `wp_pass_captain_admin_menu_title_v1`, `wp_pass_captain_admin_menu_icon_v1` |
| `…_checkout_allowed_v1( true, $context )` | `wp_pass_captain_checkout_allowed_v1( true, array $context )` |
| `…_api_scopes_v1` | `wp_pass_captain_api_scopes_v1( array $scopes )` |
| `PassCaptain\Api\Auth::request_can( $r, $scope )`, `wpcap_api_request_can()` | beide, mit optionalem drittem Argument `$event_id` |

### Admin-Menü

```php
add_action( 'wp_pass_captain_admin_menu_built_v1', static function ( string $parent_slug ) {
	add_submenu_page( $parent_slug, __( 'Pro', 'pc-pro' ), __( 'Pro', 'pc-pro' ), 'manage_options', 'pcpro-dashboard', array( \PcPro\Dashboard::class, 'render' ) );
} );
```

Feuert am Ende des Kernmenüs (Hook `admin_menu`) mit dem Slug `wp-pass-captain`, unabhängig von Modulen; die
Seiten stehen nach „Einstellungen“. Wer seine Seite vor „Einstellungen“ braucht, nutzt weiterhin
`wp_pass_captain_admin_menu_v1` (siehe oben).

### Rechnungen: Ereignis, Lese-API, Anhänge, Links (E-Rechnung XRechnung/ZUGFeRD)

```php
// Nach jedem neuen Beleg (Commit erfolgt): z. B. XRechnung erzeugen und ablegen.
add_action( 'wp_pass_captain_invoice_created_v1', static function ( int $id, string $type, array $context ) {
	$doc = PassCaptain\Api\Invoices::get( $id, $type ); // oder wpcap_get_invoice( $id, $type )
	if ( $doc ) { \PcPro\EInvoice::store( $doc ); }
}, 10, 3 );

// XML an die Ticket-Mail (Rechnung) bzw. die Erstattungsbestätigung (Rechnungskorrektur) anhängen.
add_filter( 'wp_pass_captain_invoice_mail_attachments_v1', static function ( array $files, int $id, string $type, array $context ) {
	$file = PassCaptain\Api\Invoices::temp_file( 'xrechnung-' . $id . '.xml', \PcPro\EInvoice::xml( $id, $type ) );
	if ( '' !== $file ) { $files[] = $file; }
	return $files;
}, 10, 4 );

// Download-Link neben „Rechnung anzeigen“ (Admin, Rechnungsansicht, Bestellportal, Abrechnung).
add_filter( 'wp_pass_captain_invoice_links_v1', static function ( array $links, int $id, string $type, array $context ) {
	$args = array( 'pcpro_xml' => $id, 'type' => $type );
	if ( 'customer' === $context['audience'] ) {
		$args += array( 'order' => $context['order_public_id'], 'access' => $context['access_token'] ); // Prüfung: Api\Invoices::for_order_access()
	}
	$links[] = array( 'label' => __( 'E-Rechnung (XML)', 'pc-pro' ), 'url' => add_query_arg( $args, home_url( '/' ) ), 'download' => true );
	return $links;
}, 10, 4 );
```

Belegarten: `invoice` (Kundenrechnung, ID = `invoice_id`), `correction` (Rechnungskorrektur zu einer Erstattung,
ID = `credit_note_id`), `settlement` (abgeschlossene Veranstalter-Abrechnung, ID = `settlement_id`; Entwürfe sind
keine Belege, `get()` liefert `null`), `correction_reversal` (Stornobeleg einer Rechnungskorrektur, P2-05, ID =
`credit_note_id` der stornierten Korrektur; `null`, solange die Korrektur nicht storniert ist). Der Download-Handler des Add-ons prüft selbst: im Admin mit
`Api\Invoices::current_user_can_view( $id, $type )`, beim Käufer mit `Api\Invoices::for_order_access( $public_id, $token )`
(liefert die Rechnungs-ID oder 0).

Seit Vertrag 1.14.0 (Entscheidung der Inhaberin vom 07.12.2026) zeigt auch „Mein Konto → Tickets“
(`[wpcap_my_tickets]` bzw. der WooCommerce-Endpunkt) die Links zur Rechnung einer Bestellung: `location` =
`account_tickets`, `audience` = `customer`, `access_token` = `''` (das Konto gibt keinen Portalzugang, E-19), dafür
`user_id` = angemeldete Person. Der Download-Handler prüft dann mit
`Api\Invoices::for_account_user( $public_id, $user_id )` (Rechnungs-ID oder 0; 0, wenn `$user_id` nicht die
angemeldete Person ist oder die Bestellung nicht zu ihrem Konto gehört). Ein Link für dieses Ziel darf also
keinen Zugangsschlüssel tragen, sondern `order` und die Anmeldung.

Anhänge sind **temporäre Dateien**: Der Kern löscht sie nach dem Versand (`temp_file()` legt sie in einem nicht
erratbaren privaten Verzeichnis an, das spätestens am Ende der Anfrage entfernt wird). Ticket-Mails tragen
Add-on-Anhänge nur, wenn die Bestellung beim Versand bereits eine Rechnung hat (mit „Rechnung automatisch erstellen“
bei bezahlten Bestellungen immer). Fehlerhafte Callbacks von `…_invoice_created_v1` werden protokolliert und brechen
die Belegerstellung nicht ab.

`Api\Invoices::get()` liefert (Vertragsversion 1; neue Schlüssel können hinzukommen, bestehende ändern sich nicht):

| Schlüssel | Inhalt |
|---|---|
| `version`, `id`, `type`, `number`, `status` | `1`, Beleg-ID, Belegart, Belegnummer, `issued` bzw. `finalized`/`paid`; Korrektur: `issued` oder `reversed` (storniert, siehe unten) |
| `reversal_number`, `reversed_at` | (Korrektur, seit P2-05) Nummer des Stornobelegs und Zeitpunkt der Stornierung (ISO 8601 UTC); `''`, solange nicht storniert |
| `date`, `issued_at` | Belegdatum `Y-m-d` (Website-Zeitzone), Zeitpunkt ISO 8601 UTC |
| `service_date`, `service_period` | (seit Vertrag 1.2.0, PASS-INV-15; Entscheidung E-15: Leistungsdatum = Termin der Veranstaltung) `service_date` = lokales Datum `Y-m-d`, nur wenn alle Positionen dasselbe Datum (Beginn und Ende) haben, sonst `''`; `service_period` = `{ "start", "end" }` über alle Positionen (immer vorhanden, `''` wenn unbekannt). Korrektur und Stornobeleg übernehmen die Werte ihrer Rechnung. Abrechnungen (`settlement`, Ergänzung D07a, Entscheidung der Inhaberin vom 07.12.2026): Leistungszeitraum = abgerechneter Kalendermonat (`service_period` = erster bis letzter Tag, `service_date` daher `''`), ebenso je Position und in `settlement.self_billing`. |
| `currency`, `currency_decimals` | ISO-Code, Nachkommastellen (alle Beträge sind Ganzzahlen in Kleinsteinheiten, z. B. Cent) |
| `seller`, `buyer` (, `agent`) | Partei: `name`, `company`, `address_lines[]`, `street`, `postcode`, `city`, `country`, `vat_id`, `tax_number`, `email`, `small_business`. Der Rechnungssteller hat eine Freitext-Anschrift (nur `address_lines`); der Käufer die strukturierten Rechnungsangaben. `agent` = Plattform bei Vermittler-Rechnungen (sonst `null`). Bei Abrechnungen trägt die Partei des Veranstalters dessen Kontakt-E-Mail aus der festgeschriebenen Abrechnung (`email`, BT-49/BT-34). |
| `lines[]` | `position`, `description`, `quantity`, `unit_gross_minor`, `discount_minor`, `net_minor`, `vat_rate` (Prozent, float), `vat_minor`, `gross_minor`; Rechnung (seit 1.2.0) zusätzlich `service_date`, `service_date_end` (lokale Daten von Beginn und Ende des Termins der Position; `''` ohne Termin, siehe unten); Korrektur und Stornobeleg (Ergänzung, ohne neue Vertragsversion) `service_date`/`service_date_end` = Zeitraum der Rechnungspositionen mit demselben Steuersatz (sonst der Zeitraum der Rechnung) |
| `vat_breakdown[]` | je Steuersatz `vat_rate`, `net_minor`, `vat_minor`, `gross_minor` |
| `totals` | `net_minor`, `vat_minor`, `gross_minor`, `discount_minor`, `voucher_payments_minor` (Mehrzweckgutscheine), `paid_minor`, `due_minor` |
| `references` | `order_id`, `order_public_id`, `buyer_reference` (Bestell-/Referenznummer des Käufers, z. B. Leitweg-ID), `terms_version`; Korrektur zusätzlich `invoice_id`, `invoice_number`, `invoice_date`, `refund_id`, `reason`; Stornobeleg wie die Korrektur und zusätzlich `correction_id`, `correction_number`, `correction_date`, `reversal_reason` (`provider_refund_failed`); Abrechnung `settlement_id`, `partner_id`, `period`, `payment_reference` |
| `swiss_qr` | (nur Rechnung; Ergänzung ohne neue Vertragsversion, Entscheidung der Inhaberin 07.12.2026: Zahlungsdaten für ZUGFeRD/XRechnung des Add-ons) Zahlungsdaten der Schweizer QR-Rechnung (SET-PC-42) oder `null`: `iban` (IBAN oder QR-IBAN), `reference_type` (`QRR`, `SCOR`, `NON`), `reference` (`''` bei `NON`), `amount_minor` (int; `null` nur bei offenem Betrag, den der Kern nicht erzeugt), `currency` (`CHF`/`EUR`), `creditor` und `debtor` (`name`, `street`, `building_number`, `postal_code`, `city`, `country`; `debtor` = `null` ohne strukturierte Käuferadresse), `additional_information` (Mitteilung, höchstens 140 Zeichen), `payable` (bool: `true`, solange die Bestellung auf die Überweisung wartet – genau dann zeigen Rechnungsansicht und PDF den Zahlteil). Dieselben Daten wie der Zahlteil (`SwissQrBill::invoice_data()`, Filter `wpcap_swiss_qr_bill_data`), aber **unabhängig vom Zahlungsstand**: Dieselbe Rechnung liefert vor und nach der Zahlung dieselben Zahlungsdaten (nur `payable` wechselt), damit eine später erneut erzeugte E-Rechnung gleich bleibt. `null` nur ohne QR-Rechnung: Einstellung „QR-Rechnung“ aus, Rechnungssteller nicht in CH/LI, Währung nicht CHF/EUR, kein CH/LI-Konto, keine strukturierte Adresse oder der Filter blendet sie aus. Auch eine per Karte bezahlte Rechnung trägt die Daten dann mit `payable` = `false`. Korrekturen, Stornobelege und Abrechnungen haben den Schlüssel nicht. |
| `layout` | (Rechnung, Korrektur, Stornobeleg; SET-PC-14, additiv) Layout und Pflichtangaben, die beim Ausstellen der Rechnung aus der Einstellung „Rechnungslayout“ (`invoice_layout`) festgeschrieben wurden, oder `null` (Rechnung ohne Layout, z. B. vor SET-PC-14 oder solange die Einstellung leer ist): `language` (Locale der Rechnung, `''` = Sprache der Person, die sie ansieht), `logo_id` (Mediathek-ID, 0 = keins), `footer` (Fußzeile, Klartext mit Zeilenumbrüchen), `payment_days` (Zahlungsziel in Tagen, 0 = keins), `due_date` (Y-m-d, `''` = keins; Rechnungsdatum in der Zeitzone der Website plus Tage), `payment_terms` (die gedruckte Zahlungszeile in der Sprache der Rechnung, `''` = keine), `seller_identifiers` (Liste aus `label`/`value`, z. B. Handelsregister). Korrekturen und Stornobelege tragen das Layout ihrer Rechnung ohne Zahlungsziel (`payment_days` 0, `due_date`/`payment_terms` leer). Im Vermittlungsmodell (Agentur) enthält es nur Sprache und Zahlungsziel – Logo, Fußzeile und Kennungen gehören der Plattform, nicht dem Veranstalter. Abrechnungen haben den Schlüssel nicht. Ein später ersetztes Logo-Bild wird mit seiner Mediathek-ID angezeigt (nur die ID ist festgeschrieben). |
| `notes[]`, `sales_model` | Hinweise des Belegs (Kleinunternehmer, Vermittlung, Leistungsort, Reverse Charge), Verkaufsmodell |
| `corrections[]` | (Rechnung) IDs der Rechnungskorrekturen |
| `correction_reversals[]` | (Rechnung, seit P2-05) IDs der Stornobelege (= `credit_note_id` der stornierten Korrekturen) |
| `lines_allocated` | (Korrektur, Stornobeleg) `true`, wenn der Korrekturbetrag auf mehrere Steuersätze verteilt ist |
| `settlement` | (Abrechnung) `document_type`, `reverse_charge`, `ticket_revenue_gross_minor`, `ticket_revenue_vat_minor`, `payout_minor`, `self_billing` (Gutschrift bei Eigenhändler-Veranstaltern: `number`, `seller`, `buyer`, `vat_breakdown`, `totals`, `reverse_charge`, `small_business`, seit D07a `service_date`/`service_period`, sonst `null`), `noshow_fees` (E18-3, Ergänzung D07a: No-Show-Gebühren der Events des Veranstalters im Monat – kein Ticketumsatz, in keinem Betrag des Dokuments enthalten: `orders`, `gross_minor`, `tax_minor`, `net_minor`, `refunded_minor`, `refunded_tax_minor`, `revenue_minor`, `revenue_tax_minor`, `revenue_net_minor`, `rates[]` mit `tax_rate_bp`, `gross_minor`, `tax_minor`, `refunded_minor`, `refunded_tax_minor`; USt wie berechnet, steuerliche Behandlung offen E18-2) |

**Leistungsdatum (PASS-INV-15, E-15).** Positionen mit Termin tragen das lokale Datum des Termins in dessen
Zeitzone (mehrtägige Termine: `service_date` = Beginn, `service_date_end` = Ende). Die Daten werden beim
Ausstellen der Rechnung festgeschrieben; Rechnungen von vor Vertrag 1.2.0 liefern den Zeitraum aus den Terminen
der Bestellung, ohne Datum je Position. Die Zeile einer No-Show-Gebühr trägt das Datum des versäumten
Zeitfensters (`wpcap_invoice_items`). Für Positionen **ohne** Termin (Pässe, Gutscheine, Gebühren ohne Datum)
ist das Leistungsdatum nicht entschieden (SET-PC-15, Rechtsprüfung): Die Einstellung „Leistungsdatum für
Positionen ohne Termin“ (`invoice_service_date_fallback`) wählt `none` (Standard: `''`), Zahlungsdatum,
Gültigkeitsbeginn oder Gültigkeitszeitraum; ein Add-on, das BT-72 braucht, behandelt `''` als „kein
Leistungsdatum angegeben“. `wpcap_get_invoice()` liefert dasselbe Array.

Korrekturen tragen negative Beträge; ihre Positionen (Netto, USt, Brutto je Steuersatz) entsprechen den Zeilen
des Belegs (`wpcap_credit_note_lines`, wie Druckansicht, PDF und Buchhaltungsexport). Fehlen diese Zeilen (ältere
Belege) oder ergeben sie nicht die Belegsummen, gilt die Aufteilung der Druckansicht (`Invoices::credit_rates()`).
Abrechnungen beschreiben die Rechnung über Plattformgebühren (Provision, Ticketgebühren) von der Plattform an den
Veranstalter.

**Stornierte Rechnungskorrekturen (P2-05, Entscheidung der Inhaberin 30.11.2026: „Eigener Stornobeleg“).** Scheitert
eine bereits verbuchte Erstattung nachträglich beim Zahlungsanbieter (A348), wird ihre Rechnungskorrektur durch einen
eigenen Beleg storniert. Die Korrektur selbst bleibt unverändert (Nummer, Datum, negative Beträge) und meldet nur
`status` = `reversed` mit `reversal_number` und `reversed_at`. Der Stornobeleg (`correction_reversal`) hat eine
eigene Nummer aus dem lückenlosen Nummernkreis der Rechnungskorrekturen (gleiche Einstellungen „Nummernkreise →
Rechnungskorrekturen“, gleicher Zähler; die Lückenprüfung zählt Stornonummern mit), als Datum den Zeitpunkt der
Stornierung, die Positionen der Korrektur mit umgekehrtem Vorzeichen (also **positive** Beträge, Summe = Betrag der
Korrektur) und Bezüge auf Korrektur und Rechnung. `wp_pass_captain_invoice_created_v1` feuert dafür genau einmal mit
`$type` = `correction_reversal` (Kontext `invoice_id`, `refund_id`, `order_id`, `number`, `correction_id`,
`correction_number`). Druckansicht und PDF zeigen den Stornobeleg nach der Korrektur, der Buchhaltungs- und
DATEV-Export bucht ihn unter seiner Nummer am Stornotag. Korrekturen, die vor Schema 3.10.11 nur als „storniert“
markiert wurden (Spalte `status` = `voided`), melden ebenfalls `reversed` mit `reversed_at`, aber ohne
`reversal_number` und ohne Stornobeleg; das gilt auch während eines aufgeschobenen Upgrades. Der Wortlaut des
Stornobelegs („Stornobeleg“, „Storno der Rechnungskorrektur …“, „Stornobetrag“, Grund) steht unter
**Rechtsprüfung** (TODO P2-05). Vertragsstand: additive Erweiterung der Lese-API Version 1; die Vertragsversion
(`WPCAP_CONTRACT_VERSION`) hebt der nächste Vertragsschritt.

### White Label

```php
add_filter( 'wp_pass_captain_brand_name_v1', static fn( string $name, string $context ) => 'Tixx', 10, 2 );
add_filter( 'wp_pass_captain_brand_logo_v1', static fn( string $url, string $context ) => 'https://example.com/tixx.png', 10, 2 );
add_filter( 'wp_pass_captain_admin_menu_icon_v1', static fn() => 'data:image/svg+xml;base64,' . base64_encode( $svg ) );
```

Wirkung: Admin-Hauptmenü (Titel und Icon, auch Netzwerk-Admin), alle übersetzten Texte der Textdomain mit
„Pass Captain“ (Admin-Hinweise, Admin-Mails, Einstellungen, Systemstatus-Widget, Web-Scanner-Überschrift,
Offline-Scanner-Texte – über die gettext-Filter, ohne geänderte Quelltexte), Datenschutz-Leitfaden, Offline-Scanner
(Seitentitel, Logo in der Kopfzeile, Web-App-Manifest über `GET /app/offline/manifest`), Web-Scanner-Shortcode,
Bestellportal und Ticketseite (Logo), PDF-Metadaten (Producer). Kunden-Mails nennen kein Produkt: Absenderadresse,
Absendername und Antwortadresse kommen aus **Einstellungen → E-Mail-Versand** (`mail_from_email`, `mail_from_name`,
`mail_reply_to`; leerer Name = Website-Titel), die Fußzeile aus dem Mail-Layout. Ohne eingestellte Absenderadresse
setzt das Plugin keinen From-Header: dann gilt der WordPress-Standard `wordpress@<host>` bzw. der Absender eines
SMTP-Plugins (siehe docs/MAIL-TEMPLATES.md, „Absender und Zustellbarkeit“). Bereits vorhandene Filter für den Rest:

| Ort | Filter / Einstellung |
|---|---|
| Absender (Adresse, Name, Reply-To) | Einstellungen „E-Mail-Versand“ |
| Name der Website in Kunden-Mails (`{site_name}`) | `wpcap_sender_name` |
| Mail-Layout (Logo, Farbe, Fußzeile) | Einstellung „E-Mail-Vorlagen → HTML-Layout“, Filter `wpcap_mail_layout_html` |
| Wallet-Pässe (Apple/Google) | Einstellung `wallet_organization_name`, `wpcap_wallet_apple_pass_json`, `wpcap_wallet_apple_images`, `wpcap_wallet_google_class`, `wpcap_wallet_google_object` |

Nicht umbenannt werden technische Kennungen (Textdomain, Menü-Slug `wp-pass-captain`, REST-Namensraum, iCalendar-PRODID,
WP-CLI-Befehle, Fehlerprotokoll-Präfix) und die mitgelieferten Icons des Offline-Scanners. Ein Logo im Offline-Scanner
muss von derselben Herkunft kommen (CSP `img-src 'self'`).

### Zugangsschranke vor dem Kauf (virtueller Warteraum)

```php
add_filter( 'wp_pass_captain_checkout_allowed_v1', static function ( $allowed, array $context ) {
	if ( true !== $allowed || ! \PcPro\WaitingRoom::active_for( $context['occurrence_ids'] ) ) { return $allowed; }
	if ( \PcPro\WaitingRoom::admitted( $context['request'] ) ) { return true; }
	return new WP_Error( 'pcpro_waiting_room', __( 'Du bist in der Warteschlange – bitte gleich erneut versuchen.', 'pc-pro' ), array( 'status' => 429, 'retry_after' => 30 ) );
}, 10, 2 );
```

Gefragt wird bei: nativem Checkout (REST `POST /checkout` und jedem öffentlichen `Orders::create()`), Kunden-
Servicebuchungen (`POST /service-slots/{id}/bookings`, Buchungen mit Mitgliedspass), WooCommerce „In den Warenkorb“
(klassisch und Store API), Absenden des klassischen Woo-Checkouts und Store-API-Checkout (vor der Reservierung).
**Nicht** gefragt bei Kasse/Box Office, Admin-Aktionen, Wartelisten-Angeboten (das Kontingent ist schon reserviert),
Gutschein-Umwandlung, WooCommerce-Bestellverarbeitung nach dem Checkout (Zahlung, Statuswechsel, im Admin angelegte
Bestellungen) und Wiederholungen bereits angelegter Bestellungen (gleicher Idempotency-Key). Der Fehler erreicht den
Käufer mit Status (Standard 503) und Meldung; `retry_after` wird bei REST-Antworten zum Header `Retry-After`.
Exceptions des Callbacks lassen den Kauf durch (fail open) – ein ausgefallenes Add-on blockiert keinen Verkauf.
Kontext-Schlüssel siehe [HOOKS.md](HOOKS.md).

### Eigene API-Scopes und Prüfung von Entwickler-API-Keys

```php
add_filter( 'wp_pass_captain_api_scopes_v1', static function ( array $scopes ) {
	$scopes['orders.write'] = __( 'Bestellungen anlegen (orders.write)', 'pc-pro' );
	return $scopes;
} );

add_action( 'rest_api_init', static function () {
	register_rest_route( 'pc-pro/v1', '/events/(?P<event_id>\d+)/orders', array(
		'methods'             => 'POST',
		'callback'            => array( \PcPro\Api::class, 'create_order' ),
		// Pflicht: eigene permission_callback; prüft Key, Scope, Event, Ablauf/Widerruf und Ratenlimit wie die Kernrouten.
		'permission_callback' => static fn( WP_REST_Request $r ) => PassCaptain\Api\Auth::request_can( $r, 'orders.write' ),
	) );
} );
```

`request_can( $request, $scope, $event_id = null )` liefert `true` oder einen `WP_Error`: 400 ohne Event
(`$event_id` oder Parameter `event_id`), 401 fehlender/ungültiger/widerrufener/abgelaufener Key, 403 anderes Event,
fehlender oder unbekannter Scope bzw. kein Zugriff der Key-Inhaberin auf das Event, 429 Ratenlimit (je Key und
Minute gemeinsam mit den Kernrouten; `retry_after` und Header `Retry-After`). Danach liefert
`Auth::key_for( $request )` bzw. seit Vertrag 1.6.0 `wpcap_api_request_key( $request )` den Key (`api_key_id`, `user_id` der Inhaberin, `event_id`, `scopes`, `scope`) – z. B. für
eigene Rechteprüfungen. Neue Scopes erscheinen auf der Seite „Entwickler-API“; entfernt das Add-on einen Scope,
gelten Keys dafür nicht mehr.

Ein Key handelt als seine Inhaberin und gilt nur, solange sie das Recht noch hat: Administratoren immer; sonst muss
die Rolle die Capability tragen **und** die Person für genau diese Capability dem Event zugewiesen sein. Lese-Scopes
(`*.read`) akzeptieren `wpcap_manage_events` oder `wpcap_view_reports`, alle anderen Scopes (z. B. `orders.write`)
nur `wpcap_manage_events`. Wird die Person gelöscht oder von der Site entfernt, widerruft der Kern ihre Keys und
entfernt ihre Event-/Terminzuweisungen; bei einem Rollenwechsel werden die Keys widerrufen, die die neue Rolle
nicht mehr nutzen darf (Audit `developer_key_revoked` mit `reason`).

### Kartenterminals an der Kasse (Box Office)

Der Kern enthält **keinen** Terminal-Anbieter (Stripe Terminal, SumUp, …); ein Add-on registriert Geräte über einen
versionierten Vertrag (Version 1, Revision **1.1**; `DeviceGatewayInterface::VERSION` = 1, `::REVISION` = 1, die Nutzlast
von `start()` enthält `version` = 1 und `contract` = `"1.1"`). Ohne registriertes Gerät ist die Kasse unverändert.
Revision 1.1 ist rückwärtskompatibel: Add-ons nach 1.0 funktionieren unverändert.

```php
final class PcPro_Terminal implements PassCaptain\BoxOffice\DeviceGatewayInterface {
	public function label(): string { return 'Terminal Eingang'; }
	// Startet die Zahlung; idempotent je $sale['sale_key'] (64 hex). Fehler nur, wenn nichts gestartet wurde.
	public function start( array $sale ) { return array( 'reference' => 'pi_123', 'status' => 'pending' ); }
	// pending|succeeded|failed|cancelled, optional provider_reference und message;
	// seit 1.1 optional amount_minor (int, Kleinsteinheiten) und currency (ISO 4217) = tatsächlich belastet.
	public function poll( string $reference ) { return array( 'status' => 'succeeded', 'provider_reference' => 'ch_456', 'amount_minor' => 2500, 'currency' => 'EUR' ); }
	// true oder WP_Error (z. B. Karte schon vorgelegt – der Verkauf bleibt dann offen).
	public function cancel( string $reference ) { return true; }
}
add_filter( 'wp_pass_captain_pos_payment_devices_v1', static function ( array $devices, array $context ) {
	$devices['pcpro_entrance'] = new PcPro_Terminal(); // oder array( 'label', 'start', 'poll', 'cancel', 'registers' => array( '23|BOX-01' ) )
	return $devices;
}, 10, 2 );

// Webhook des Anbieters (Signatur vorher selbst prüfen):
$result = PassCaptain\BoxOffice\Service::confirm_device_payment( $sale_key_or_order_id, 'ch_456', array( 'amount_minor' => 2500, 'currency' => 'EUR' ) );
// gleichwertig: wpcap_confirm_pos_payment( $order_id, 'ch_456', array( 'amount_minor' => 2500, 'currency' => 'EUR' ) ); → true|WP_Error
// Der dritte Parameter ist optional (1.0: ohne Betrag, keine Prüfung).
```

| Schritt | Verhalten |
|---|---|
| Angebot | Zahlart `card_device` („Karte am Terminal (automatisch)“) mit Geräteauswahl nur, wenn für die Sitzung ein Gerät registriert ist; nur für vom Kassenregister erlaubte Register, optional je Gerät auf `registers` beschränkt. |
| Start | Der Verkauf wird wie jeder Kassenverkauf als `pending` mit Bestellung und 15-Minuten-Reservierung angelegt (idempotent je Formularschlüssel), dann genau einmal `start()` aufgerufen; erneutes Absenden startet keine zweite Zahlung. Action `…_started_v1`. Antwortet `start()` sofort `succeeded`, wird direkt gebucht. |
| Warten | Die Kasse zeigt „Am Terminal bezahlen …“ (Live-Region, Abbrechen-Knopf) und fragt alle 2 s `admin-ajax.php?action=wpcap_pos_device_status` ab (Nonce je Verkauf, Recht `wpcap_manage_orders`, nur Kassierer des Verkaufs oder Administrator). Ohne JavaScript: „Status aktualisieren“ und Abbrechen per admin-post. „Nachbuchen“ und Kassenabschluss sind gesperrt. |
| Erfolg | `poll()` liefert `succeeded` oder das Add-on ruft `confirm_device_payment()`: genau ein Aufruf gewinnt den Übergang, die Bestellung wird mit `pos:card_device:<Referenz>` bestätigt (Referenz an der Bestellung) und über denselben Weg wie Bar/Karte gebucht. Action `…_completed_v1`. |
| Betragsabgleich (1.1) | Liefert `start()`/`poll()` bei `succeeded` bzw. das Add-on beim Aufruf von `confirm_device_payment()` `amount_minor` und/oder `currency`, vergleicht der Kern sie vor der Bestätigung mit der Bestellung (`total_minor`, `currency`). Bei Abweichung (auch bei ungültigen Werten, z. B. negativ oder Dezimalzahl) wird **nicht** bestätigt: Verkauf `failed` mit Terminalstatus `amount_mismatch`, Bestellung storniert, Kontingent frei, E-Mail an die Admin-Adresse, Audit `pos_device_amount_mismatch`, Action `…_failed_v1` mit `$status` `amount_mismatch`, `confirm_device_payment()` liefert 409 `wpcap_pos_device_amount_mismatch`. Der belastete Betrag muss am Terminal erstattet werden. Ohne die Felder wird nichts verglichen. |
| Fiskalisierung | Fiskalbelege entstehen erst nach der Zahlung (Zahlart `card`); Tickets und Bonnummer erst nach bestätigtem Fiskalbeleg („Verkauf stoppen“). Bis dahin meldet die Kasse „bezahlt, noch nicht gebucht“ und jede Abfrage bzw. „Nachbuchen“ versucht die Buchung erneut; die Sitzung lässt sich nicht abschließen. |
| Fehler, Abbruch, Zeitüberschreitung | `failed`/`cancelled` vom Gerät, Abbrechen durch den Kassierer (`cancel()`) oder keine Antwort nach `wp_pass_captain_pos_device_timeout_v1` (Standard 180 s, 30–840 s; das Gerät wird dann abgebrochen): Verkauf `failed`, Bestellung storniert, Kontingent frei, der Kassierer erfasst den Verkauf neu (gleiche oder andere Zahlart). Action `…_failed_v1`. Fehler/Exceptions von `poll()` gelten als „noch offen“. |
| Doppelte und späte Bestätigungen | Wiederholte Bestätigung mit bekannter Referenz (Start- oder Anbieterreferenz): `true`, keine zweite Buchung. Andere Referenz nach bestätigter Zahlung: `WP_Error` 409 `wpcap_pos_device_conflict` (zweite Zahlung am Terminal erstatten). Bestätigung nach Fehler/Abbruch/Zeitüberschreitung: 409 `wpcap_pos_device_not_pending`, nie gebucht (Zahlung am Terminal erstatten). Unbekannter Verkauf 404, leere Referenz 400. |
| Storno | Wie bei Karte über den Zahlungsadapter `pos_card_device` (bleibt registriert, auch ohne Add-on); das Geld wird am Terminal gutgeschrieben. |

Audit-Log: `pos_device_payment_started`, `…_confirmed` (mit Quelle `poll`, `webhook`, `start`), `…_failed`,
`…_conflict`, `…_late`, `pos_device_amount_mismatch`. `confirm_device_payment()` prüft keine Benutzerrechte (Webhook-Kontext) – das Add-on muss
die Herkunft (Signatur) prüfen, bevor es bestätigt.

### Gestaffelte Stornogebühren (Storno durch Käufer, SET-PC-16)

Entscheidung der Inhaberin vom 30.11.2026 (E5, „Frist + ein Wert frei, Staffeln Pro“): Der Kern bietet die
Selbststornierung im Bestellportal mit **einer** Frist und **einem** Gebührenwert (fester Betrag je Ticket in
der Standardwährung oder Prozent vom Ticketpreis), je Event übersteuerbar. Gebühren, die sich nach dem Zeitpunkt
der Stornierung staffeln, setzt ein Add-on über den Filter `wpcap_cancellation_fee` um
([HOOKS.md](HOOKS.md), `src/BuyerCancellation.php`):

```php
// Beispiel: bis 7 Tage vorher 10 %, bis 24 Stunden vorher 25 %, danach 50 % des Ticketpreises.
add_filter( 'wpcap_cancellation_fee', static function ( int $fee, array $context, float $hours ) {
	$share = $hours >= 168 ? 1000 : ( $hours >= 24 ? 2500 : 5000 ); // Basispunkte.
	return intdiv( $context['value_minor'] * $share + 5000, 10000 );
}, 10, 3 );
```

- Aufruf je Event der gewählten Tickets, für die Vorschau im Portal und erneut bei der Ausführung; der Wert muss
  für dieselben Eingaben gleich bleiben (der Käufer bestätigt den angezeigten Erstattungsbetrag, eine Abweichung
  lehnt die Stornierung mit 409 `wpcap_cancel_amount_changed` und neuer Vorschau ab).
- Beträge in Kleinsteinheiten der **Bestellwährung**; das Ergebnis wird auf 0 … `value_minor` (bezahlter
  Ticketpreis ohne Servicegebühr) begrenzt. Die Frist (`config['hours']`) prüft der Kern vorher; nach der Frist
  bietet er keine Selbststornierung an.
- Der Filter ist noch nicht Teil der versionierten öffentlichen Add-on-API (`PublicApi::HOOKS`); er wird mit der
  nächsten Anhebung des Vertrags aufgenommen.

## Connectoren BoatingSchool und LearnBoating (eigene Projektprodukte)

Die Connectoren zu BoatingSchool und LearnBoating sind eigene Projektprodukte (Entscheidung 17, endgültig 16.11.2026): je Connector ein Plugin mit eigenem Produktschlüssel und Präfix, getrennt installiert, nur mit gültiger Lizenz, nicht Teil von Pass Captain Pro. Sie docken ausschließlich über den Connector-Vertrag an (Registrierung über `wp_pass_captain_connectors_v1`, Ausführung nur nach Freigabe in `wpcap_enabled_connectors`), lesen keine Kerntabellen direkt und bringen Lizenzclient und Updater selbst mit. Regeln wie „Kauf oder Gutscheineinlösung löst Kurszugang, Ticket oder beides aus“ liegen im Connector. Fehlt die Lizenz, stoppt nur dessen Synchronisierung; Verkauf, Tickets und Einlass im Kern laufen weiter. Details: [FREE-PREMIUM.md](FREE-PREMIUM.md#connectoren-boatingschool-und-learnboating-entscheidung-17-endgültig-16112026), TODO.md Abschnitt C.

**Bestehender Ticket-Connector (Stand 23.11.2026).** Für LearnBoating gibt es bereits einen Ticket-Connector als
eigenes Plugin (`learnboating-ticket-connector` 1.0.0 im Projekt-Repository, nicht Teil dieses Plugins). Er ist gegen
Pass Captain 1.4 gebaut und hält sich in drei Punkten nicht an die Regel oben, weil es damals keinen Lese-Vertrag gab:
Er liest sechs Tabellen des Kerns direkt, ruft die interne Klasse `PassCaptain\Audit` auf und schreibt die Option
`wpcap_enabled_connectors` selbst. Seit `WPCAP_CONTRACT_VERSION` 1.4.0 (Plugin 1.6.0, PASS-E17-01) gibt es dafür öffentliche
Funktionen; der Connector soll auf sie umstellen (Aufgabe dort: LB-15):

| Bisher (intern, ohne Versionszusage) | Ersatz ab `WPCAP_CONTRACT_VERSION` 1.4.0 |
|---|---|
| eigene SQL-Abfragen auf Tickets, Bestellungen, Ticketarten, Termine, Events, Check-ins | `wpcap_get_ticket_details()`, `wpcap_get_order_ticket_details()` ([Lesedienst für Connectoren](#lesedienst-für-connectoren)); E-Mail des Inhabers nur mit `wpcap_read_holder_email` |
| `PassCaptain\Audit::record()` | `wpcap_connector_audit()` ([Protokolleintrag eines Connectors](#protokolleintrag-eines-connectors)) |
| `update_option( 'wpcap_enabled_connectors', … )` | `wpcap_set_connector_enabled()`, `wpcap_is_connector_enabled()` ([Freigabe eines Connectors](#freigabe-eines-connectors-opt-in)) |
| Umwege für Veranstaltungsort, Ticketlisten je Termin/Event/Ticketart, Events und Ticketarten ohne künftige Termine, Inhaberwechsel (ab Vertrag 1.5.0, C9) | `include_location`, `include_holder_changes`, `wpcap_get_ticket_ids()`, `wpcap_get_event_catalog()` ([Erweiterungen in Vertrag 1.5.0](#erweiterungen-in-vertrag-150)) |

Der Connector prüft dazu neben `WPCAP_VERSION` auch `WPCAP_CONTRACT_VERSION` (mindestens 1.4.0, kleiner als 2.0.0) und
bleibt auf älteren Ständen bei seinem bisherigen Weg. Tabellenstruktur, interne Klassen und die Option können sich mit
jeder Schemaversion ändern; die Funktionen oben nicht innerhalb von Version 1.

## Affiliate Captain

`src/Integrations/AffiliateCaptain/Adapter.php` verbindet Pass Captain mit Affiliate Captain über dessen öffentlichen Vertrag v1 (`wpac_record_sale()`, `wpac_record_refund()`, `wpac_resolve_partner_code()`, `wpac_current_touch()`). Kein Zugriff auf Tabellen von Affiliate Captain; ohne Affiliate Captain oder bei anderer Vertrags-Hauptversion (bzw. wenn `wpac_contract_version()` scheitert) ist der Adapter inaktiv, jede Minor-Version von 1.x wird akzeptiert. Ausnahmen und Timeouts von Affiliate Captain brechen den Pass-Captain-Ablauf nie ab: Sie werden als `affiliate_sale_failed` auditiert, die Bestellung gilt dann als nicht gemeldet und wird beim nächsten `wpcap_order_paid` genau einmal gemeldet. Versionsregel und Vertrags-Fixtures: [CONTRACTS.md](CONTRACTS.md).

| Pass Captain | Affiliate Captain |
|---|---|
| `wpcap_order_creating` | Partnercode prüfen, Referral (Code, Link/Cookie, Kanal) im `price_snapshot` speichern |
| `wpcap_order_paid` | Verkauf `source = pass-captain`, eine Position je Bestellzeile, SKU `PASS-E{Event}-T{Ticketart}` (Regeln z. B. `PASS-E12-*`), Basis = bezahlter Anteil ohne USt, `hold_until` = Terminende |
| `wpcap_refund_completed` | anteilige Umkehr für die erstatteten Tickets (Nettobetrag der Erstattung) |
| `wpcap_order_refunded` / `wpcap_order_cancelled` | Umkehr des Rests (nur wenn ein Verkauf gemeldet wurde) |
| Bestellungen über WooCommerce | werden nicht gemeldet – Affiliate Captain erfasst die Woo-Bestellung selbst |
| Einlass, Teilnahmebestätigung, Review-Ereignisse (`experience_*`) | werden nie gemeldet: Review-Klicks und -Bewertungen erzeugen keine Partnerprovision; die Provision hängt nur am Verkauf. Affiliate Captain ist für Review Captain höchstens für spätere, aggregierte Qualitätsberichte vorgesehen (Wächtertest `zz_p1_review_no_commission`). |

Ergebnisse stehen im Audit-Log (`affiliate_sale`, `affiliate_refund`, `…_queued`, `…_failed`). Schlägt das Melden eines Verkaufs fehl (Fehler oder Exception von Affiliate Captain), plant der Adapter genau einen Job `affiliate_sale_retry` je Bestellung (Idempotenzschlüssel = Bestell-ID); Zahlung und Tickets bleiben unberührt. Der Job meldet den Verkauf erneut (doppelte Meldungen verhindern der gespeicherte `affiliate_lines`-Schnappschuss und die Idempotenz von Affiliate Captain) und ist erledigt, sobald gemeldet, bereits gemeldet oder nicht mehr meldbar; solange Affiliate Captain inaktiv ist oder weiter scheitert, wiederholt die Job-Queue mit Backoff und legt ihn nach 8 Versuchen als Dead-Letter auf die Systemstatus-Seite. Filter siehe `docs/HOOKS.md`.
Ergebnisse stehen im Audit-Log (`affiliate_sale`, `affiliate_refund`, `…_queued`, `…_failed`). Filter siehe `docs/HOOKS.md`.


## Form Captain

`src/Integrations/FormCaptain/` (registriert über das Modul `src/Modules/FormCaptain.php`) bettet ein Form-Captain-Formular für Anfragen, Bewerbungen oder freiwillige Zusatzangaben in die Eventseite ein. Grundlage ist der öffentliche Form-Captain-Vertrag v1 ab 1.1.0 (`form_captain_get_form_v1()`, `form_captain_get_render_v1()`, `form_captain_register_context_purpose_v1()`, `form_captain_sign_context_v1()`, Filter `form_captain_accepted_context_purposes_v1`). Kein Zugriff auf Form-Captain-Tabellen; ohne Form Captain ist der Adapter inaktiv, bei anderer Vertrags-Hauptversion registriert er nichts.

| Schritt | Umsetzung |
|---|---|
| Kontextzweck | `pass.event_registration` nach `form_captain_loaded_v1` (spätestens auf `init`): Eigentümer `pass`, `ref_types` `['event']`, Ausgabeweg `public_endpoint`, TTL 12 h / max. 24 h, nicht einweg, `marks_verified`. `issue_check` und `submit_check`: Event veröffentlicht, mindestens ein Termin nicht abgesagt, Formular ist das dem Event zugeordnete. |
| Zuordnung | Event-Adminseite, Abschnitt „Formular (Form Captain)“ (Action `wpcap_admin_event_sections`, Argumente `$event`, `$editable`): Formular-ID oder öffentliche ID, geprüft mit `form_captain_get_form_v1()`, nur veröffentlichte Formulare. Gespeichert in der Pass-Captain-Tabelle `wpcap_event_forms`; Recht `wpcap_manage_events` mit Event-Scope; Audit `event_form_assigned`/`event_form_removed`. Für zugeordnete Formulare nimmt der Adapter den Zweck über `form_captain_accepted_context_purposes_v1` an, die Formular-Einstellungen bleiben unverändert. |
| Ausgabe | Filter `wpcap_event_card_html`: Formular in der Event-Karte nach dem Checkout-Formular, je Event einmal pro Seite. `form_captain_get_render_v1()` bekommt `context_ref` (`event:<id>`, frischer Kontext über die no-store-Token-Route von Form Captain) und als Rückfall einen beim Rendern signierten Kontext mit 24 h Laufzeit. Dieser ist nicht personenbezogen und mehrfach verwendbar; gecachte Seiten bleiben damit nutzbar, nach Ablauf bittet Form Captain um erneutes Absenden. Ohne Zuordnung, bei Entwurf oder abgesagtem Event wird nichts ausgegeben. |
| Abgrenzung | Eine Einsendung ist keine Buchung: Der Adapter registriert keine Formularaktion und hört nicht auf Entry-Ereignisse; es entstehen keine Reservierung, Zahlung oder Ticket. Ticket-Teilnehmerfelder und Buchungsbestätigung bleiben in Pass Captain. Eine explizite Übergabe von Formulardaten (Formularaktion mit Feld-Allowlist) ist erst nach Freigabe vorgesehen (TODO PASS-FC-05). |
| Zuordnung | Event-Adminseite, Abschnitt „Formular (Form Captain)“ (Action `wpcap_admin_event_sections`, Argumente `$event`, `$editable`): Formular-ID oder öffentliche ID, geprüft mit `form_captain_get_form_v1()`, nur veröffentlichte Formulare. Gespeichert in der Pass-Captain-Tabelle `wpcap_event_forms`; Recht `wpcap_manage_events` mit Event-Scope; Audit `event_form_assigned`/`event_form_removed`. Für zugeordnete Formulare nimmt der Adapter den Zweck über `form_captain_accepted_context_purposes_v1` an, die Formular-Einstellungen bleiben unverändert. |
| Ausgabe | Filter `wpcap_event_card_html`: Formular in der Event-Karte nach dem Checkout-Formular, je Event einmal pro Seite. `form_captain_get_render_v1()` bekommt `context_ref` (`event:<id>`); das Frontend von Form Captain holt damit über die no-store-Token-Route einen frischen Kontext, gecachte Seiten bleiben gültig. Zusätzlich übergibt der Adapter einen beim Rendern signierten Kontext mit 24 h Laufzeit (nicht personenbezogen, mehrfach verwendbar). Nötig ist dieser Rückfall nur mit einem Form-Captain-Kern, der `context_ref` noch nicht durchreicht (vor wp-formmaster `3c73326`), und für Besucher ohne JavaScript. Ohne Zuordnung, bei Entwurf oder abgesagtem Event wird nichts ausgegeben. |
| Abgrenzung | Eine Einsendung ist keine Buchung: Der Adapter hört nicht auf Entry-Ereignisse; ohne Handlung des Personals entstehen keine Reservierung, Zahlung oder Ticket. Ticket-Teilnehmerfelder und Buchungsbestätigung bleiben in Pass Captain. |
| Übergabe (Opt-in) | Connector `pass_captain` über `form_captain_connectors_v1` (`src/Integrations/FormCaptain/Connector.php`, nur geladen, wenn `FormCaptain\Integrations\ConnectorInterface` existiert) mit der Formularaktion `pass_captain.event_registration`. Doppeltes Opt-in: Connector in *Form Captain → Integrationen* aktivieren und die Aktion im Formular hinzufügen. Mapping: `name` (Pflicht, Text), `email`, `phone`, `message`; kein Feld mit `allow_sensitive`. Der Callback (`EventRequests::handle_job()`) legt in der Pass-Captain-Tabelle `wpcap_event_requests` eine Anfrage im Status „zu prüfen“ an. Das Event stammt nur aus dem verifizierten Kontext `pass.event_registration` des Entries, nie aus Formularfeldern. Gespeichert werden nur die gemappten Felder plus Formular- und Entry-ID. |
| Ergebnisse | `success`/`created` mit `remote_id` `pass-request-<id>`; Wiederholung mit demselben Idempotenzschlüssel (`form-captain:{site}:{entry}:{aktion}:{instanz}`, UNIQUE) → `success`/`already_created` mit derselben `remote_id`. `fail`: `context_missing` (kein verifizierter Eventkontext), `event_not_found`, `event_cancelled`, `event_not_open`, `invalid_entry`, `missing_idempotency_key`. `retry`: `storage_failed`. Testmodus: `success`/`test_ok` ohne Nebenwirkung. |
| Prüfen | Liste „Anfragen aus dem Formular“ im Form-Captain-Abschnitt der Event-Seite. „Buchung anlegen“ (Recht `wpcap_manage_orders` mit Event-Scope; Ticketart dieses Events, Anzahl) ruft `Orders::create()` mit Kanal `form_captain` und Zahlungsart `manual` auf. Bezahlte Tickets sind für die manuelle Zahlungsfrist (`manual_hold_hours`) reserviert und werden nach bestätigter Zahlung ausgestellt, kostenlose sofort. „Ablehnen“ (Recht `wpcap_manage_events`) setzt nur den Status. Audit: `event_request_received`, `…_booked`, `…_rejected`, `…_removed`, `…_anonymized`, jeweils ohne Personendaten. |
| Löschung, Widerruf | `form_captain_entry_deleted_v1` und `form_captain_consent_withdrawn_v1`: Offene Anfragen des Entries werden gelöscht. Bearbeitete Anfragen behalten Status und Bestellbezug, verlieren aber Name, E-Mail, Telefon und Nachricht. Eine daraus angelegte Bestellung ist ein eigener Pass-Captain-Datensatz mit eigener Aufbewahrung. |

Tests: `tests/integration/modules/form_captain.php` (mit nachgebildeten Vertragsfunktionen) und der Zwei-Plugin-Test gegen das echte Form Captain in `tests/form-captain/` (siehe `docs/TESTING.md`).
