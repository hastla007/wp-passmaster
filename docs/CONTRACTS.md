# Schnittstellenverträge und Versionierung

Pass Captain bietet mehrere Schnittstellen, auf die sich andere Programme verlassen: die öffentliche REST-API, die Partner-API, die Entwickler-API, die Mobile-App-API, den Offline-Scanner, die Brücke zu Voucher Captain, den Adapter für Affiliate Captain, den Review-Teilnahmevertrag und die öffentlichen Hooks für Add-ons. Für jede Schnittstelle gilt dieselbe Versionsregel. Die Prüfung steht in `src/Contracts.php`.

## Versionsregel

Jede Schnittstelle hat eine Vertragsversion `MAJOR.MINOR`:

- **Minor-Version** (z. B. 1.0 → 1.1): Es kommen nur Felder, Endpunkte oder optionale Parameter hinzu. Ein bestehendes Feld wird nicht entfernt, nicht umbenannt und ändert seinen Typ nicht (`int` bleibt `int`, ein Objekt wird keine Liste, ein Pflichtfeld wird nicht optional). Optionale Felder dürfen fehlen, wenn sie dokumentiert optional sind.
- **Major-Version** (z. B. 1.x → 2.0): Nur hier sind inkompatible Änderungen erlaubt. Eine neue Hauptversion bekommt einen neuen Filter- bzw. Namensraum (z. B. `wp_pass_captain_voucher_provider_v2`). Die alte Version läuft mindestens eine Minor-Version des Plugins parallel und wird in `CHANGELOG.md` angekündigt.
- **Gegenseite**: Clients und Anbieter müssen unbekannte zusätzliche Felder ignorieren. Pass Captain tut das ebenfalls: Unbekannte Felder in Requests, in Antworten von Voucher Captain oder von Affiliate Captain werden ignoriert (bei Voucher Captain unverändert gespeichert und zurückgegeben, aber nie ausgewertet).

| Schnittstelle | Vertrag | Version | Dokumentation |
|---|---|---|---|
| Öffentliche REST-API (`pass-captain/v1`: Events, Checkout, Bestellportal, …) | `public` | 1.6 (1.6 = `WPCAP_CONTRACT_VERSION` 1.19.0: optionaler Checkout-Parameter `checkout_consents` (`kennung => Textversion`; fehlt eine Pflicht-Einwilligung: 400 `wpcap_consent_required`), siehe [EXTENSIONS.md](EXTENSIONS.md#zusätzliche-einwilligungen-im-checkout), nur Ergänzung; 1.5 = `WPCAP_CONTRACT_VERSION` 1.18.0: `components[].seated` bei Paketen mit Saalplan-Bestandteil, nur Ergänzung; 1.1: `/events` mit Zeiten in ISO 8601 mit Offset, Phase, Revision und Verkaufsstatus je Ticketart; Checkout-Positionen mit optionalem `occurrence_revision`/`expected_price_minor`, siehe [OPERATIONS.md](OPERATIONS.md#checkout-an-den-angezeigten-stand-gebunden-a560); 1.2: `/events` je Ticketart `service_fee_minor`, `display_price_minor` und `order_fee_minor`, siehe [OPERATIONS.md](OPERATIONS.md#vorverkaufs-servicegebühr-a425); 1.3: neuer Endpunkt `POST /orders/link-request` (Bestelllinks per E-Mail anfordern, gleiche Antwort für jede Adresse) und optionaler Checkout-Parameter `form_guard` (`{hp, ms}`, nur vom eigenen Formular gesendet; Ablehnung mit 400 `wpcap_form_guard` bzw. `wpcap_form_too_fast`), siehe [SECURITY.md](SECURITY.md#bestelllinks-anfordern-und-bot-prüfung-im-checkout); 1.4: `/events` je Ticketart `kind` (`ticket`, `addon`, `package`), `addon_max_per_ticket` und `components` (Inhalt eines Pakets: Liste `{ticket_type_id, name, kind, quantity}`, sonst leer), siehe [OPERATIONS.md](OPERATIONS.md#pakete-und-kombi-tickets); außerdem neue Endpunkte `POST /orders/{id}/cancel-quote` und `POST /orders/{id}/cancel` (Storno durch Käufer, 409 `wpcap_cancel_amount_changed` bei geändertem Betrag), siehe [OPERATIONS.md](OPERATIONS.md#storno-durch-käufer-set-pc-16)) | [SECURITY.md](SECURITY.md) |
| Partner-API (`/partner/…`) | `partner` | 1.0 (Header `X-WPCAP-Partner-API: 1`; Ergänzungen D07a, Entscheidung der Inhaberin vom 07.12.2026: `/partner/reports` Block `noshow_fees`, `/partner/orders` Feld `order_type`, `/partner/settlements` Felder `service_period` und `noshow_fees` – nur neue Felder seit `WPCAP_CONTRACT_VERSION` 1.17.0; der Header bleibt `1`, weil er nur bei Bruch steigt) | [PARTNER-API.md](PARTNER-API.md) |
| Entwickler-API (`X-WPCAP-Key`) | `developer` | 1.0 | [SECURITY.md](SECURITY.md) |
| Mobile-App-API (`/app/…`) | `app` | 1.2 (`api_version` in `/app/info` und `/app/me`; 1.1: Check-out, Bereiche, erweiterte Statistik und Ergebnis-Codes; 1.2: `/app/info`, Sammelaktionen `/app/scan/batch`, Versions-Header, `permissions.check_out` in `/app/me`) | [MOBILE-API.md](MOBILE-API.md) |
| Offline-Scanner (`/app/offline/…`, Paketformat `v`) | `offline` | 1.2 (Hauptversion = Paketformat `v` 1, die zweite Stelle zählt `PassCaptain\OfflineScanner\Package::CONTRACT_MINOR`; 1.1: im Paket `ticket_types[].own_policy`, `max_entries`, `valid_days`, `day_cutoff_hour`, `permissions` (`undo`, `check_out`) und `checkout` (`staff_area_ids`, `reentry_after_checkout`, `max_reentries`), dazu der Upload offline erfasster Check-outs über `/app/scan/sync` mit `direction` `out`; 1.2: Zusatzfelder von Modulen (`wpcap_offline_package_extra`), für Pässe „N aus M“ `pass_used` und `ticket_types[].max_occurrences`/`occurrence_ids`; das Paketformat `v` bleibt 1 bzw. 2) | [OFFLINE-SCANNER.md](OFFLINE-SCANNER.md) |
| Gutschein-Anbieter (`wp_pass_captain_voucher_provider_v1`) | `voucher_provider` | 1.0 | [VOUCHERS.md](VOUCHERS.md) |
| Ticketdienst und Check-in-Dienst für Voucher Captain (`wp_pass_captain_ticket_service_v1`, `wp_pass_captain_checkin_service_v1`) | `ticket_service`, `checkin_service` | 1.0 | [VOUCHERS.md](VOUCHERS.md) |
| Affiliate Captain (`wpac_record_sale()`, `wpac_record_refund()`) | `affiliate` | 1.0.0 | [EXTENSIONS.md](EXTENSIONS.md) |
| Ausgehende Webhooks (signierte POSTs, [WEBHOOKS.md](WEBHOOKS.md)) | `webhooks` | `api_version` 2026-11-01, `schema_version` je Ereignistyp (1.0; `order.paid`, `order.cancelled`, `refund.reversed` 1.2, `order.refunded` 1.3 – E18-3: Feld `order_type`; pk2: `admission_ticket_count`, `refund.packages`; nur Ergänzungen) | [WEBHOOKS.md](WEBHOOKS.md) |
| Öffentliche Aktionsfunktionen (`wpcap_resend_ticket_mail()`, `wpcap_revoke_ticket()`, `wpcap_cancel_event()`, `wpcap_reschedule_occurrence()`, `wpcap_confirm_attendance()`; seit 1.1.0 `wpcap_reissue_ticket()`, `wpcap_undo_checkin()`, `wpcap_check_in_code()`, `wpcap_create_order()`, `wpcap_cancel_order()`) | `actions` | 1.5.0 (`PassCaptain\Api\Actions::VERSION`; 1.0.0 = `WPCAP_CONTRACT_VERSION` 1.4.0, 1.1.0 = 1.6.0: fünf neue Aktionen, nur Ergänzung, daher Minor; 1.2.0 = 1.7.0: `release_capacity`/`capacity_released` bei `wpcap_revoke_ticket()`, `retry_after` – neue optionale Argumente und Felder, daher Minor; 1.3.0 = 1.14.0: Ablehnungsgrund `package_component_conflict`, neuer Wert der geschlossenen Liste, daher Minor; Antwortfeld `admission_ticket_count` von `wpcap_create_order()` (Paket-Entscheidung 07.12.2026) – nur Ergänzung) | [unten](#öffentliche-aktionsfunktionen-pc-7) |
| Review-Provider (`wp_pass_captain_review_provider_v1`, Teilnahmevertrag `experience_completed`) | `review` | 1.0.0 (`PassCaptain\Review\Contract::VERSION`) | [unten](#review-teilnahmevertrag-v1) |
| Öffentliche Add-on-API (Hooks für `pass-captain-pro` und andere Plugins, `wpcap_loaded`) | `addon` | 1.1.0 (`PassCaptain\PublicApi::VERSION`; 1.1.0: Filter `wpcap_woocommerce_hold_fulfilment` öffentlich) | [HOOKS.md](HOOKS.md#öffentliche-add-on-api) |
| Lesefunktion Ticket → Bestellung, Event, Termin (`wpcap_get_ticket()`) | `ticket_read` | 1.0.0 (`PassCaptain\Api\Tickets::VERSION`) | [unten](#ticket-lesevertrag-v1) |
| Connectoren (`wp_pass_captain_connectors_v1`, `ConnectorInterface`, Ereignisse über die Job-Queue; Andockpunkt der Pro-Connectoren BoatingSchool/LearnBoating) | `connector` | 1.4.0 (1.4.0: `consent_granted`, `consent_withdrawn` (E-17, Einwilligungen in Teilnehmerfeldern, beide Feldarten) – nur neue Ereignisse, daher Minor; 1.3.0 = `WPCAP_CONTRACT_VERSION` 1.17.0: `order_type` in den Bestell-Payloads und `refund_completed`, nur Ergänzung; `PassCaptain\Integrations\ConnectorEvents::CONTRACT_VERSION`, Payload `contract_version`; 1.1.0: `voucher_redeemed`, `ticket_revoked`, Grund als Code; 1.2.0: `ticket_checked_out`, `event_cancelled`, `attendance_confirmed`, `ticket_transferred` – nur neue Ereignisse, daher Minor; Ergänzung D07a: Feld `order_type` in den Bestell-Payloads und `refund_completed`, nur neues Feld, ) | [EXTENSIONS.md](EXTENSIONS.md#connectoren) |
| Kundenübersicht für Helpdesk-Plugins (`wpcap_get_customer_tickets()`, `wpcap_get_member_passes()`, `wpcap_extend_member_pass()`, Action `wpcap_member_pass_extended`, Parameter `email` von `GET /member-passes`) | Erweiterungsvertrag | `WPCAP_CONTRACT_VERSION` 1.23.0 (Schlüssel der Einträge: `PassCaptain\Api\Customers::TICKET_KEYS` und `PASS_KEYS`; in 1.x kommen nur Felder hinzu) | [EXTENSIONS.md](EXTENSIONS.md#kundenübersicht-für-helpdesk-plugins-customer-360) |

## REST: Versionsangabe des Clients

Ein Client kann die Version, gegen die er gebaut ist, im Header `X-WPCAP-Contract` mitschicken (`1.0`, `1.4`, `1`):

- Gleiche Hauptversion (jede Minor-Version, auch eine neuere als die des Servers): Die Anfrage läuft normal.
- Andere Hauptversion oder kein gültiger Versionswert: Antwort `400` mit Code `wpcap_contract_version`, bevor Berechtigungsprüfung oder Handler laufen. `data` enthält `api`, `requested` und `supported`.
- Ohne Header gilt die aktuelle Version.

Jede Antwort im Namensraum `pass-captain/v1` trägt `X-WPCAP-Contract: <vertrag>/<version>`, z. B. `app/1.2`. Welche Schnittstelle gilt, ergibt sich aus der Route: `/partner/…` = `partner`, `/app/offline/…` = `offline`, `/app/…` = `app`, `/developer/events/…` sowie der Eventbericht mit `X-WPCAP-Key` = `developer`, alles andere = `public`.

## Voucher Captain: Gutschein-Anbieter

Pass Captain ruft den Anbieter nur über `PassCaptain\Integrations\Vouchers\Bridge` auf:

- **Version**: Ein Anbieter kann optional die Methode `contract_version()` haben, die z. B. `"1.3"` zurückgibt. Ohne diese Methode gilt `1.0`. Ein Anbieter mit anderer Hauptversion, oder dessen Versionsprüfung eine Ausnahme wirft, wird nie aufgerufen. Gutscheine sind dann ausgeschaltet, und die Statusanzeige unter „Einstellungen“ nennt die inkompatible Version.
- **Pflichtfelder der Antworten**: `quote()` und `reserve()` liefern ein Array; `quote()` braucht `amount_minor` (int, > 0, höchstens der offene Betrag). `currency` (Standard: Währung der Bestellung) und `treatment`/Zweckfelder (Standard: Einstellung „Gutscheinart“) sind optional. `commit()`, `release()` und `refund()` liefern ein Array oder `true`.
- **Fehler**: Eine Ausnahme des Anbieters wird zu `WP_Error` `wpcap_voucher_provider_error` (Status 503). Ein `WP_Error` `http_request_failed` bzw. ein Timeout wird zu `wpcap_voucher_timeout` (504). Eine Antwort außerhalb des Vertrags (z. B. ein String) wird zu `wpcap_voucher_provider_response` (502). 5xx-Fehler gelten als vorübergehend: Commit und Rückbuchung werden mit demselben Idempotenzschlüssel über die Job-Warteschlange wiederholt.
- **Kein halb gebuchter Zustand**: Scheitert `quote()` oder `reserve()`, bleiben Bestellung, Beträge, Steuer und Reservierungen unverändert. Im öffentlichen Checkout wird der Bestellversuch storniert und das Kontingent sofort freigegeben. Bei Timeout oder Ausnahme in `reserve()` ruft Pass Captain `release()` mit `['idempotency_key' => 'wpcap-order-<public_id>', 'order_reference' => 'wpcap:<public_id>']` auf, damit eine eventuell doch angelegte Reservierung frei wird. **Anbieter müssen eine Freigabe über den Idempotenzschlüssel der Reservierung akzeptieren** und eine unbekannte Reservierung als bereits freigegeben behandeln. Scheitert der Commit nach der Zahlung, bleibt die Bestellung bezahlt (Tickets gültig), der Gutschein bleibt `reserved`, und der Commit wird wiederholt. Nach dem letzten Versuch wird die Bestellung als `commit_failed` markiert und der Admin informiert.

## Kein Workflow-Vertrag im Kern (PC-7)

Entscheidung der Inhaberin vom 23.11.2026 nach den Suite-Entscheidungen D13 und D10 (F-12): Der Kern hat **keinen
eigenen Workflow-Vertrag, keine Ereignis-Outbox für Workflows und keine Übergabe von Mails** an ein anderes Plugin.
Workflow Captain (und jedes andere Automations-Plugin) nutzt nur

- die `wpcap_*`-Actions ([HOOKS.md](HOOKS.md), Zeitpunkte im [Suite-Katalog](HOOKS.md#suite-katalog-seit-welcher-version-zeitpunkt-grund)),
- die Lesefassade `wpcap_get_*_state()` ([EXTENSIONS.md](EXTENSIONS.md#lesefassade-für-zustände)), dazu der
  Einwilligungsstatus `wpcap_get_order_consent_state()` / `wpcap_get_ticket_consent_state()` (PC-4b, nur der Stand,
  keine Kontaktdaten; [EXTENSIONS.md](EXTENSIONS.md#einwilligungsstatus-pc-4b)) und
- die [öffentlichen Aktionsfunktionen](#öffentliche-aktionsfunktionen-pc-7) `wpcap_resend_ticket_mail()`,
  `wpcap_revoke_ticket()`, `wpcap_cancel_event()`, `wpcap_reschedule_occurrence()` und `wpcap_confirm_attendance()`.

Umschlag, Outbox, Wiederholung und Befehlswarteschlange liegen beim Abnehmer (Workflow Captain und der Adapter in
Workflow Captain Pro). Bis Plugin 1.6.0 enthielt der Kern einen Vertrag `workflow` 1.0.0
(`wp_pass_captain_workflow_provider_v1`, Klassen `PassCaptain\Workflow\*`, Mail-Übergabe
`wpcap_workflow_mail_handoff`); kein Suite-Plugin nutzt ihn (der `PassAdapter` von Workflow Captain Pro arbeitet nur
mit den Actions und der Lesefassade). Was davon bleibt:

- Die Tabelle `{prefix}wpcap_event_outbox` bedient nur noch den [Review-Teilnahmevertrag](#review-teilnahmevertrag-v1)
  (`PassCaptain\Suite\Outbox`). Zeilen mit `contract` = `workflow` aus älteren Versionen werden nie zugestellt und
  nach der Aufbewahrungsfrist (30 Tage) gelöscht. Die Spaltenvorgabe `contract` = `workflow` bleibt historisch
  stehen (kein Schemawechsel); jede neue Zeile nennt ihren Vertrag.
- Die Optionen `wpcap_workflow_status`, `wpcap_workflow_mail_handoff` und `wpcap_workflow_mail_handoff_stats` werden
  nicht mehr gelesen; die Deinstallation entfernt sie mit allen `wpcap_*`-Optionen.
- Die Ereignis-IDs der ausgehenden Webhooks (`evt_…` aus Typ und fachlicher Kennung) bleiben unverändert.

Wächtertest (wie bei Voucher und Affiliate Captain): `tests/integration/modules/zz_pc7_guard.php` schlägt fehl, sobald
`src/` wieder einen Workflow-Provider-Filter (`wp_pass_captain_workflow_provider_v*`), Klassen im Namensraum
`PassCaptain\Workflow`, eine Mail-Übergabe (`wpcap_workflow_mail_handoff`, `handle_mail`) oder `wpcap_workflow_*`-Hooks
enthält, und prüft, dass `Mailer::deliver()` eine Mail auch dann selbst versendet, wenn ein Plugin anbietet, sie zu
übernehmen.

## Öffentliche Aktionsfunktionen (PC-7)

Schlanke PHP-Funktionen (`src/functions.php`, Klasse `PassCaptain\Api\Actions`, Vertrag `actions`) lassen ein Plugin
auf derselben Website – z. B. Workflow Captain aus seinen eigenen Abläufen – ausgewählte Aktionen ausführen. Sie rufen
die regulären Dienste des Kerns direkt auf (mit deren Prüfungen, Benachrichtigungen, Hooks und Audit-Einträgen); es
gibt **keine Warteschlange und keinen Umschlag**. Zahlungsbestätigung, Erstattung und direkte Ticketausgabe haben keine
Aktion (eine Bestellung entsteht über den regulären Checkout-Dienst `Orders::create()`, eine kostenlose stellt dort ihre
Tickets aus); Ticketcodes gibt keine Aktion heraus (Neuausstellung und Einlass per Code nennen den Code nie). Die ersten fünf (Vertrag `actions`
1.0.0, `WPCAP_CONTRACT_VERSION` 1.4.0) ersetzen die Workflow-Commands (A676, bis 1.6.0); `wpcap_reissue_ticket()`,
`wpcap_undo_checkin()` und `wpcap_check_in_code()` kamen mit `actions` 1.1.0 (`WPCAP_CONTRACT_VERSION` 1.6.0, P6-06)
dazu, damit Pass Captain Pro nicht mehr `Admin\TicketsPage`, `Admission\Engine`, `Admission\Policies` und
`Checkin::lookup()` direkt aufruft; im selben Schritt (P6-06b, noch unveröffentlicht) `wpcap_create_order()` und
`wpcap_cancel_order()` statt `Orders::create()`, `Orders::request_fingerprint()` und `Orders::cancel_order()`.
Mit `actions` 1.2.0 (`WPCAP_CONTRACT_VERSION` 1.7.0, Rückmeldung von Pass Captain Pro vom 30.11.2026) kann
`wpcap_revoke_ticket()` den Platz wieder freigeben (`release_capacity`), und Scanergebnisse mit `retry_later` sowie
vorübergehende Fehler (503) nennen `retry_after` ([unten](#retry_after-wann-ein-neuer-versuch-lohnt)).

| Funktion | Capability | Dienst | Ergebnis (zusätzlich `action`, `replayed`) |
|---|---|---|---|
| `wpcap_resend_ticket_mail( int\|string $order, array $args = array() )` | `wpcap_manage_orders` (+ Zugriff auf die Bestellung) | `Orders::resend_tickets()`: Standard die gespeicherten Codes, `$args['new_codes'] = true` neue Codes; übertragene Tickets behalten ihren Code | `order_id` (öffentliche ID), `status` `sent`, `codes` `kept`\|`new` |
| `wpcap_revoke_ticket( int\|string $ticket, string $reason, array $args = array() )` | `wpcap_manage_orders` (+ Event-Recht) | „Ticket widerrufen“ im Admin (ohne Erstattung); Grund Pflicht. Standard: der Platz bleibt verkauft. Seit 1.2.0 gibt `$args['release_capacity'] = true` (bool) den Platz wie die Admin-Option „Kontingent freigeben“ wieder in den Verkauf (`CapacityRelease`: einmal je Ticket, auch eine spätere Erstattung oder ein Umtausch gibt ihn nicht noch einmal frei; Warteliste und Kontingent-Reservierungen werden benachrichtigt; Audit `ticket_revoked` mit `capacity_released`). Die Option gehört zum Idempotenz-Fingerabdruck (derselbe Key mit und ohne Freigabe ist ein Konflikt) | `ticket_id` (öffentliche ID), `status` `revoked`, `capacity_released` (seit 1.2.0, bool: jetzt wurde ein Platz frei; `false` ohne Option oder wenn das Ticket seinen Platz schon früher freigegeben hatte) |
| `wpcap_cancel_event( int $event_id, string $reason, array $args = array() )` | `wpcap_manage_events` (+ Event-Recht) | reguläre Eventabsage (inkl. der eingestellten automatischen Erstattung `auto_refund_cancelled`); ein schon abgesagtes Event setzt seinen Absagelauf fort | `event_id`, `status` `cancelled`, `run_status`, `complete` (Absagelauf fertig) |
| `wpcap_reschedule_occurrence( int $occurrence_id, string $starts_at, ?string $ends_at = null, array $args = array() )` | `wpcap_manage_events` (+ Event-Recht) | Terminformular (Revision, Benachrichtigung, Verkaufsfenster); ISO 8601 mit Zeitzone; ohne `$ends_at` verschieben sich Ende und Einlass mit | `occurrence_id`, `status` `rescheduled`, `starts_at` (UTC, ISO 8601) |
| `wpcap_confirm_attendance( int\|string $ticket, string $method = 'manual', array $args = array() )` | `wpcap_checkin` (+ Einlassrecht für das Event) | zulässige Teilnahmebestätigung ohne Scan (`method`: `manual`, `list`, `session`, `online`): nur bezahlte, nicht erstattete, gültige Tickets eines nicht abgesagten Termins ab Terminbeginn; Audit `attendance_confirmed`, Action `wpcap_attendance_confirmed` (`source` `api`), im Review-Vertrag `experience_completed` mit `method` `confirmed` (einmal je Ticket), Webhook `attendance.confirmed` und Connector-Ereignis `attendance_confirmed` (je einmal je Ticket) | `ticket_id`, `status` `confirmed`, `method` |
| `wpcap_reissue_ticket( int\|string $ticket, array $args = array() )` (seit 1.1.0) | `wpcap_manage_orders` (+ Event-Recht) | „Neu ausstellen“ im Admin (`Orders::reissue_ticket()`): nur gültige, nicht eingecheckte Tickets bezahlter Bestellungen; neuer Code, der alte Code und seine QR-Codes gelten nicht mehr. Wie im Admin geht die Mail mit dem neuen Ticket standardmäßig an den Inhaber (Teilnehmer-E-Mail, sonst Käufer); `$args['send_mail'] = false` verschickt nichts (das Personal übergibt das Ticket). `$args['reason']` optional (Audit `ticket_reissued`) | `ticket_id`, `status` `reissued`, `mailed` (bool) – nie Code oder Empfänger |
| `wpcap_undo_checkin( int\|string $ticket, array $args = array() )` (seit 1.1.0) | `wpcap_checkin` (+ Einlassrecht für den Termin; die Rücknahme-Regeln gelten zusätzlich: Capability `wpcap_undo_checkin`, Zeitfenster und Rollen `undo_window_minutes`/`undo_roles`, Bereichsbindung; fehlt die Capability oder greift die Regel: eigener Fehler `wpcap_action_undo_forbidden` (403, `data.reason` `capability`\|`undo_rules`), unterscheidbar vom fehlenden Einlassrecht `wpcap_action_forbidden`) | „Rückgängig“ der Scanner: die Einlassregel der Ticketart entscheidet – Einzeleinlass (keine Regel oder `single`) setzt das Ticket auf gültig zurück, eine wiederholbare Regel nimmt den letzten Einlass zurück (`Admission\Engine::undo_last()`). `$args['reason']` Pflicht; optional `occurrence_id` (erwarteter Termin, sonst `wpcap_action_wrong_event`) und `area_id` (Einlassbereich des Aufrufers). Erstattete Tickets und geschlossene Bestellungen: abgelehnt. Audit `checkin_undone`, Action `wpcap_checkin_undone` (`source` `api`) | `ticket_id`, `status` `undone`, `ticket_status` (gespeicherter Ticketstatus danach: `valid` oder `checked_in`; wiederholbare Regeln behalten immer `valid`), `remaining_entries` (verbleibende Einlässe), `admitted` (bool: gilt weiter als eingelassen – Einzeleinlass `checked_in` bzw. wiederholbar mit verbleibenden Einlässen) |
| `wpcap_check_in_code( string $code, array $args )` (seit 1.1.0) | `wpcap_checkin` (+ Einlassrecht für den Termin) | Einlass per gescanntem Code für Scanner anderer Anbieter: `Checkin::perform()` mit `source` `api` und allen Regeln eines Scans (Termin, Bereich, Einlassregel, Bereichskapazität, Ratenlimit der Hilfscodes – ein Aufruf zählt einmal; ein Hilfscode wird nach der Auflösung über das aufgelöste Ticket eingelassen, Audit `source` `api`, `via` `help_code`). `$args['event_id']` Pflicht; optional `occurrence_id`, `area_id`. Ein Code eines anderen Events oder Termins: `wpcap_action_wrong_event` (409); unbekannter Code: `wpcap_action_not_found` (404, ohne Details); fehlendes Einlassrecht: `wpcap_action_forbidden` (403); zu viele Hilfscode-Eingaben: `wpcap_action_rate_limited` (429, `retryable`, `retry_after` = Sekunden bis zum Ende des Zeitfensters des Hilfscode-Limits, `HelpCode::limits()['window']`); Sperre/Überlast der Datenbank: `wpcap_action_unavailable` (503, `retryable`, `retry_after`). Der Code steht nie im Ergebnis, im Audit oder im Idempotenz-Datensatz (dort nur sein Hash) | `ticket_id` (öffentliche ID), `ticket_type_id`, `event_id`, `occurrence_id`, `event` (Eventname), `ticket` (Name der Ticketart), `starts_at` (Terminbeginn, UTC, ISO 8601), `status` `checked_in`\|`already`\|`refused`, `result` (`checked_in` oder ein Code der [festen Liste](#ergebniscodes-von-wpcap_check_in_code)), `retry_later` (bool), `retry_after` (seit 1.2.0: Sekunden bis zum sinnvollen neuen Versuch, int, oder `null`; [unten](#retry_after-wann-ein-neuer-versuch-lohnt)), `reentry` (bool, Wiedereinlass nach Auslass), `message` (übersetzter Text für die Scanneranzeige, ohne Personendaten). Nie: Code, Name des Inhabers (auch wenn die Scanner-Einstellung ihn zeigt) |
| `wpcap_create_order( array $order, array $args )` (seit 1.1.0, P6-06b) | `wpcap_manage_orders` + Bestellrecht für jeden bestellten Termin (`Access::can_access_occurrence()`), **oder** ein geprüfter Entwickler-API-Key in `$args['api_request']` (siehe unten) | Bestellung im Auftrag einer Käuferin über den regulären Checkout-Dienst `Orders::create()` (Kanal `source` `api`) mit allen Prüfungen des Checkouts: Positionen, `max_lines`, `max_line_quantity`, `max_per_order`, Verkaufsfenster, Kapazität (Ticketart, Termin, Module), Käuferlimits, Pflichtfelder der Teilnehmer und Einwilligungen, AGB (`require_terms` → `accept_terms`, `terms_version`), Mindestalter-Bestätigung (`confirm_age`) und Rechnungsangaben ab der Rechnungsschwelle. `$order`: `email`, `items` (Liste `{ticket_type_id, quantity}`), `payment_provider` (`manual` = Überweisung, Vorgabe, oder `free`), optional `attendees`, `billing`, `accept_terms`, `terms_version`, `confirm_age`, `campaign_codes`, `locale`, `buyer_locale`, `buyer_name`; andere Schlüssel (z. B. Preise) werden abgelehnt. `manual`: nur aktiviert und eingerichtet (Konto oder Hinweistext), Reservierung wie die Überweisung im Checkout (`manual_hold_hours`, höchstens bis Beginn; innerhalb `manual_cutoff_hours`: `wpcap_action_manual_too_late`, 409), Zahlungsregeln (SET-PC-40) gelten. `free`: nur Ticketarten ohne Preis, Tickets sofort ausgestellt (eine durch Rabattcode kostenlose Bestellung läuft mit `manual`). Online-Zahlarten (Stripe, Mollie, PayPal …) gibt es nicht: ihre Zahlungsseite braucht den Browser der Käuferin (Rückkehr-URL, Haltezeit der Zahlungsseite). Die Käuferin erhält die Bestellmail wie nach dem Checkout. Keine Servicegebühr (nur eigener Online-Checkout), kein Warteraum. Ablehnungen: `wpcap_action_order_rejected` (409) und `wpcap_action_order_invalid` (400), jeweils mit `data.reason` aus der [festen Liste](#ablehnungsgründe-von-wpcap_create_order) und der übersetzten Meldung des Checkouts; `wpcap_action_provider_unavailable` (400, `reason` `not_free`/`payment_rule` oder ohne), `wpcap_action_unavailable` (503, `retryable`). Umstieg: `$args['legacy_idempotency']` (siehe unten) | `order_id` (öffentliche ID), `order_reference` (kurze Bestellnummer), `status`, `payment_status` (`pending` bzw. bei `free` `paid`), `currency`, `subtotal_minor`, `discount_minor`, `service_fee_minor`, `total_minor`, `ticket_count` (Summe der Mengen, Paketzeilen und Zusatzprodukte eingeschlossen), `admission_ticket_count` (nur Tickets mit Einlass, ohne Paketzeilen und Zusatzprodukte; neu, nur Ergänzung), `hold_expires_at` (immer vorhanden: Ende der Reservierung, UTC, ISO 8601, solange die Zahlung offen ist; sonst `null` – kostenlos, bezahlt, storniert), `payment_instructions` (Hinweistext der Überweisung bei offener Zahlung, sonst `null`). Nie: E-Mail, Name, Anschrift, Zugangslink |
| `wpcap_cancel_order( int\|string $order, array $args )` (seit 1.1.0, P6-06b) | `wpcap_manage_orders` + Bestellrecht (`Admin\Queries::can_access_order()`), **oder** ein geprüfter API-Key, dessen Event das einzige Event der Bestellung ist | reguläre Stornierung `Orders::cancel_order()` nur für unbezahlte Bestellungen (`payment_status` `pending` oder `expired`): Reservierungen frei, Kontingent wieder im Verkauf, Audit `order_cancelled`, Action `wpcap_order_cancelled`. `$args['reason']` Pflicht. Bezahlte (auch erstattete) Bestellungen: `wpcap_action_order_paid` (409, `data.payment_status`) – Geld geht über eine Erstattung zurück. Eine schon stornierte Bestellung ist ein Erfolg (`previous_payment_status` `cancelled`) | `order_id` (öffentliche ID), `status` `cancelled`, `payment_status`, `previous_payment_status` |

- **IDs:** Bestellung und Ticket als interne ID (int oder Ziffernfolge) oder öffentliche ID (32 Hex-Zeichen); Event und
  Termin als interne ID. Unbekannt: `wpcap_action_not_found` (404).
- **Optionen `$args`:** `user_id` (die Aktion läuft als dieser Benutzer: dessen Capability wird geprüft, der aktuelle
  Benutzer wird danach wiederhergestellt; ohne `user_id` gilt der aktuelle Benutzer), `idempotency_key`, bei
  `wpcap_resend_ticket_mail()` zusätzlich `new_codes`, bei `wpcap_revoke_ticket()` `release_capacity`, bei `wpcap_reissue_ticket()` `send_mail` und `reason`, bei
  `wpcap_undo_checkin()` `reason`, `occurrence_id`, `area_id`, bei `wpcap_check_in_code()` `event_id`, `occurrence_id`,
  `area_id`, bei `wpcap_cancel_order()` `reason` und bei `wpcap_create_order()`/`wpcap_cancel_order()` `api_request`.
  Unbekannte Optionen und ungültige Argumente werden abgelehnt,
  nie ignoriert (`wpcap_action_invalid`, 400, `arg`).
- **API-Key statt Benutzer (`api_request`, nur `wpcap_create_order()` und `wpcap_cancel_order()`):** die REST-Anfrage
  einer Add-on-Route, deren Entwickler-API-Key `wpcap_api_request_can()` (`Api\Auth::request_can()`) bereits geprüft
  hat – für einen schreibenden Scope (nicht `*.read`, z. B. `orders.write` von Pass Captain Pro). Die Aktion läuft dann
  als Inhaberin des Keys (deren Recht für das Event prüfte `request_can()`; die Capability des aktuellen Benutzers
  zählt nicht) und nur für das Event des Keys: Ticketarten oder Bestellungen anderer Events → `wpcap_action_forbidden`
  (403). Eine nicht geprüfte Anfrage oder ein Lese-Scope → 403; zusammen mit `user_id` → `wpcap_action_invalid`. Das
  Audit nennt die Key-ID (`developer_key_id`), nie den Key.
- **Capability:** fehlt sie, passiert nichts (`wpcap_action_forbidden`, 403); zusätzlich gelten die Event-Rechte des
  jeweiligen Dienstes (deren Fehlercodes werden mit HTTP-Status in `data.status` durchgereicht).
- **Idempotenz:** ohne `idempotency_key` läuft jede Aktion erneut (die Dienste selbst sind, wo es geht, idempotent:
  ein widerrufenes Ticket wird nicht noch einmal widerrufen, eine Teilnahme zählt im Review-Vertrag einmal). Mit Key
  (8–64 Zeichen `[A-Za-z0-9._:-]`, sonst `wpcap_action_idempotency_key`) liefert derselbe Key mit derselben Aktion
  und denselben Argumenten das gespeicherte Ergebnis (`replayed` = true) bzw. denselben Fehler, ohne erneut
  auszuführen; derselbe Key mit anderen Argumenten ist ein Konflikt (`wpcap_action_idempotency_conflict`, 409);
  läuft er noch: `wpcap_action_in_progress` (409). Vorübergehende Fehler (5xx, z. B. `wpcap_action_unavailable`)
  verbrauchen den Key nicht. Gespeichert in `{prefix}wpcap_workflow_commands` (Tabellenname historisch, Schema 3.10.27).
  **`wpcap_create_order()`** verlangt den Key und nutzt statt dieser Tabelle die Idempotenz der Bestellung selbst
  (`Orders::create()`, eigener Namensraum je Aufrufer – je API-Key bzw. für Benutzer –, getrennt vom öffentlichen
  Checkout; Fingerabdruck der ganzen Bestellung in `request_fingerprint`): Key und Bestellung entstehen in derselben
  Transaktion. Derselbe Key mit derselben Bestellung liefert diese Bestellung mit ihrem aktuellen Stand
  (`replayed` = true, auch wenn sie inzwischen bezahlt, abgelaufen oder storniert ist), derselbe Key mit anderen
  Angaben (Menge, Ticketart, E-Mail, Teilnehmer, Rechnung, Zahlart, Sprache …) ist
  `wpcap_action_idempotency_conflict` (409). Eine abgelehnte Bestellung (ausverkauft, Verkauf geschlossen …) legt
  nichts an und verbraucht den Key nicht.
- **Umstieg von eigenen `Orders::create()`-Aufrufen (`legacy_idempotency`, nur `wpcap_create_order()`):**
  `$args['legacy_idempotency'] = array( 'namespace' => 'pcpro_api', 'key' => 'k<api_key_id>:<Header>' )` nennt
  `key_namespace` und `idempotency_key`, unter denen das Add-on eine Bestellung früher selbst angelegt hat. Vor dem
  Anlegen sucht die Aktion (nur lesend, wie `Orders::create()`: verschlüsselter Hash des Keys je Namensraum) diese
  Bestellung und gibt sie als Wiederholung zurück (`replayed` = true) – nur im Rahmen des Aufrufers (API-Key: nur
  Bestellungen seines Events, und ein Key `k<id>:…` nur des eigenen Keys; Benutzer: Bestellrecht), sonst
  `wpcap_action_forbidden`. Passt der gespeicherte Fingerabdruck (der von `Orders::request_fingerprint()` mit der
  Zahlart bzw. `manual`, oder der dieser Aktion) nicht zur Bestellung: `wpcap_action_idempotency_conflict`. Ohne
  Treffer wird normal angelegt. Namensraum `[a-z0-9_]{1,32}` und kein Kanal des Kerns (`admin`, `api`, `comp`,
  `form_captain`, `guestlist`, `pos`, `partner…`, `service_supplement`, `service_waitlist`, `voucher`, `waitlist`,
  `woocommerce`), Key 1–191 sichtbare ASCII-Zeichen (seit Vertrag 1.8.0; vorher 64); sonst `wpcap_action_invalid` (`arg` `legacy_idempotency`).
- **Aktueller Benutzer:** `user_id` und `api_request` wechseln den Benutzer nur für die Dauer der Aktion; der vorherige
  wird immer wiederhergestellt (auch nach Fehler oder Ausnahme, `finally`).
- **Audit:** jeder Aufruf nach der Argumentprüfung als `api_action` (Aktion, Objekt-ID, Benutzer, Hash des Keys,
  Ergebnis) – ohne Personendaten. Ergebnisse enthalten nie Ticketcodes, Hilfscodes oder Personendaten.
- **Abgelehnter Scan ist eine Antwort:** `wpcap_check_in_code()` liefert einen abgelehnten Scan als Ergebnis mit
  `status` `already`/`refused`, einem Code der festen Liste unten in `result` und einer übersetzten `message`; ein
  `WP_Error` heißt: kein Scanergebnis (Argument, Capability, kein Einlassrecht für den Termin, fremdes Event oder
  fremder Termin, unbekannter Code, Ratenlimit, Sperre oder Überlast der Datenbank). Wie bei den Scannern prüft der
  Kern vor jeder Auskunft über das Ticket, ob es zum angegebenen Event gehört. Ticketcodes haben 256 Bit und sind nicht
  zu erraten; kurze Hilfscodes laufen durch das bestehende Ratenlimit (`wpcap_help_code_rate_limits`).

### Ergebniscodes von wpcap_check_in_code()

Feste Liste (`PassCaptain\Api\Actions::SCAN_RESULTS`); neue Codes kommen nur mit einer neuen Minor-Version von
`actions`. `retry_later` = true heißt: derselbe Scan kann später gelingen; false: dauerhaft abgewiesen. Die Ergebnisse
in `Actions::SCAN_RESULTS_MAY_BE_FINAL` (`outside_entry_window`, `not_valid_today`, `daily_limit_reached`) stehen in
`SCAN_RESULTS` als `later`, sind aber dauerhaft, wenn der Kern keine spätere Gelegenheit kennt – maßgeblich ist immer
`retry_later` der Antwort.

| `result` | `status` | `retry_later` | Bedeutung |
|---|---|---|---|
| `checked_in` | `checked_in` | false | eingelassen (`reentry` = true: Wiedereinlass nach Auslass) |
| `already_checked_in` | `already` | false | Ticket wurde bereits verwendet |
| `entry_limit_reached` | `refused` | false | höchste Zahl an Einlässen erreicht |
| `revoked` | `refused` | false | widerrufen, erstattet oder Bestellung storniert |
| `replaced` | `refused` | false | Code ersetzt (Neuausstellung, Übertragung …) bzw. QR-Code überholt; nur das neueste Ticket gilt |
| `cancelled_event` | `refused` | false | Termin oder Event abgesagt |
| `out_of_window` | `refused` | false | Ticket liegt außerhalb des Einlasszeitraums |
| `wrong_area` | `refused` | false | Ticket gilt nicht für diesen Einlassbereich |
| `not_valid` | `refused` | false | sonst nicht gültig (jede andere Ablehnung des Scan-Dienstes) |
| `outside_entry_window` | `refused` | true / false | Einlass zu dieser Uhrzeit nicht möglich (Einlassfenster). `retry_later` = true nur, solange das Fenster noch öffnet (vor dem Einlass, tägliche Einlasszeiten); ist es für diesen Termin geschlossen (`closes_after_minutes` bzw. `entry_closes_after_minutes` vorbei), ist die Ablehnung dauerhaft: `retry_later` = false, `retry_after` = `null` (Pro-Prüfung Runde 3) |
| `not_valid_today` | `refused` | true / false | heute nicht gültig (an einem anderen Tag). Folgt kein gültiger Tag mehr, ist die Ablehnung dauerhaft: `retry_later` = false, `retry_after` = `null` (seit Vertrag 1.13.0) |
| `daily_limit_reached` | `refused` | true / false | Tageskontingent erreicht. Gilt das Ticket an keinem weiteren Tag, ist die Ablehnung dauerhaft: `retry_later` = false, `retry_after` = `null` (seit Vertrag 1.13.0) |
| `already_inside` | `refused` | true | bereits drinnen; Wiedereinlass erst nach dem Auslass |
| `area_full` | `refused` | true | Einlassbereich voll |

### retry_after: wann ein neuer Versuch lohnt

Seit `actions` 1.2.0 trägt jedes Ergebnis von `wpcap_check_in_code()` das Feld `retry_after`: bei `retry_later` = true
die Sekunden (int, mindestens 1), nach denen derselbe Scan frühestens gelingen kann, sonst `null`. `null` heißt auch
„unbekannt“ – dann entscheidet der Aufrufer selbst. Der Wert gilt zum Zeitpunkt des Scans (eine Wiederholung mit
demselben Idempotency-Key liefert die gespeicherte Antwort mit dem damaligen Wert).

| `result` | `retry_after` |
|---|---|
| `outside_entry_window` | Sekunden bis der Einlass öffnet: der spätere Zeitpunkt aus Einlasszeit des Termins („Einlass ab“, `doors_open_at`) und Öffnung des Einlassfensters (Einlassregel der Ticketart `opens_before_minutes`, sonst das Standard-Einlassfenster `default_entry_window`/`entry_opens_before_minutes`), bei täglichen Einlasszeiten der Regel (`day_from`/`day_until`) der nächste Beginn; `null`, wenn das Fenster bis dahin geschlossen ist (`closes_after_minutes` bzw. `entry_closes_after_minutes`) |
| `not_valid_today` | Sekunden bis zum Beginn des nächsten gültigen Tags (Tage der Einlassregel `daily`/`multi_day` bzw. die Tagesregeln des Termins); `null`, wenn kein späterer Tag bekannt ist |
| `daily_limit_reached` | Sekunden bis zum Beginn des nächsten Einlasstags, an dem das Ticket gilt: Mitternacht in der Zeitzone des Termins, verschoben um die Tagesgrenze `admission_day_cutoff_hour` (wie die Prüfung selbst); `null`, wenn kein weiterer Tag gilt |
| `area_full` | 30 (`Actions::RETRY_AFTER_AREA_FULL`): der Kern weiß nicht, wann jemand den Bereich verlässt |
| `already_inside` | 60 (`Actions::RETRY_AFTER_INSIDE`): Wiedereinlass erst nach dem Auslass |
| alle anderen (`retry_later` = false, auch `outside_entry_window` nach geschlossenem Fenster und `not_valid_today`/`daily_limit_reached` ohne weiteren gültigen Tag) | `null` |

Fehler mit Status 503 (`wpcap_action_unavailable` und durchgereichte 503 der Dienste, z. B. `wpcap_db_busy` beim
Widerruf) tragen `data.retryable` = true und `data.retry_after` = 30 (`Actions::RETRY_AFTER_UNAVAILABLE`);
`wpcap_create_order()` nennt den Wert des Checkout-Dienstes (Standard 2). Der Key ist bei 5xx nicht verbraucht.

Wie man jedes dieser Ergebnisse, einen Hilfscode und den 503 in einem HTTP-Test erzeugt: [TESTING.md](TESTING.md#testrezept-retry_later-hilfscodes-und-503-über-http-pro-rückmeldung-30112026).

### Ablehnungsgründe von wpcap_create_order()

Feste Liste (`PassCaptain\Api\Actions::ORDER_REASONS`, im Fixture unter `create_order.reasons`); neue Werte kommen
nur mit einer neuen Minor-Version von `actions`. Ein Grund des Checkouts, der hier fehlt (Modul, Add-on-Regel über
`wpcap_checkout_validate` …), wird zu `not_allowed` (409) bzw. `invalid` (400) – die Liste bleibt geschlossen.

| `reason` | Fehlercode | Bedeutung |
|---|---|---|
| `ticket_type_unavailable` | `wpcap_action_order_rejected` (409) | Ticketart unbekannt oder nicht aktiv |
| `occurrence_unavailable` | rejected | Termin nicht (mehr) im Verkauf, abgesagt oder vorbei |
| `sales_closed` | rejected | Verkaufsfenster der Ticketart geschlossen |
| `sold_out` / `occurrence_sold_out` | rejected | nicht genug Tickets der Ticketart bzw. Plätze des Termins |
| `quantity_limit` | rejected | mehr als `max_per_order` der Ticketart |
| `buyer_limit` | rejected | Käuferlimit erreicht |
| `mixed_currency` | rejected | Ticketarten mit verschiedenen Währungen |
| `campaign_invalid` / `campaign_redeem_failed` | rejected | Rabattcode ungültig bzw. nicht sicher anwendbar. Ein reiner Zugangscode (schaltet versteckte/nur-mit-Code-Ticketarten frei) in `campaign_codes` ist kein Fehler: die API darf diese Ticketarten ohnehin bestellen (wie Kasse und Partner), der Code wird angenommen und ignoriert; Rabattcodes wirken wie bisher |
| `addon_requires_ticket` / `addon_limit` | rejected | Zusatzprodukt ohne Ticket bzw. zu viele je Ticket |
| `package_component_conflict` | rejected | eine Ticketart ist einzeln und in einem Paket (oder in zwei Paketen) gewählt; getrennt bestellen (seit `actions` 1.3.0, Vertrag 1.14.0; vorher `not_allowed`). **Seit Schema 3.18.7 (Paket-Folgeaufgabe 1) nicht mehr ausgelöst** – solche Bestellungen werden angenommen; der Wert bleibt in der geschlossenen Liste (ältere Kerne, Add-ons) |
| `seat_unavailable` / `seat_sold_out` | rejected | Saalplan: ein in `seats` gewählter Platz ist vergeben bzw. für eine Ticketart (oder einen Paket-Bestandteil) ohne gewählte Plätze sind nicht genug passende Plätze frei (Paket-Folgeaufgabe 4; seit `actions` 1.5.0, Vertrag 1.18.0; vorher `not_allowed`) |
| `small_business_vat` | rejected | Steuerangaben der Ticketart in Prüfung |
| `manual_hold_limit` / `manual_event_hold_limit` | rejected | keine weiteren Überweisungsreservierungen möglich |
| `not_allowed` | rejected | jede andere Ablehnung (Sammelwert) |
| `invalid_checkout` | `wpcap_action_order_invalid` (400) | E-Mail ungültig, keine oder zu viele Positionen (`max_lines`) |
| `invalid_item` | invalid | Position ungültig (Menge 0, über `max_line_quantity` …) |
| `email_too_long` | invalid | E-Mail-Adresse zu lang |
| `invalid_data` | invalid | eine Angabe passt nicht in die Datenbank (zu lang, ungültige Zeichen) |
| `terms_required` | invalid | `require_terms` aktiv, `accept_terms` fehlt (Checkout-Code `wpcap_terms_required`) |
| `terms_outdated` | invalid | `terms_version` ist nicht die aktuelle Fassung; `data.terms_version` nennt die aktuelle (Checkout-Code `wpcap_terms_changed`) |
| `age_required` | invalid | Mindestalter-Bestätigung (`confirm_age`) fehlt; `data.min_age` (Checkout-Code `wpcap_age_confirmation_required`). Ob sie nötig ist, sagt vorab `wpcap_get_checkout_options( [ 'ticket_type_ids' => … ] )['age_confirmation']` (true nur mit Einstellung `min_age_checkbox` und Mindestalter > 0; `min_age` dort ist immer das höchste Mindestalter der Ticketarten, informativ) |
| `billing_required` / `billing_invalid` | invalid | Rechnungsangaben fehlen ab der Schwelle bzw. sind ungültig |
| `attendees_invalid` / `attendee_field_required` / `attendee_field_invalid` | invalid | Teilnehmerangaben passen nicht, Pflichtfeld fehlt bzw. ungültig. Die Fehlerdaten nennen wie im Checkout `field_key` (Feldschlüssel; `__name`/`__email` für Name und E-Mail der Teilnehmer:in), `ticket_type_id`, `position` (n-tes Ticket dieser Art, ab 0) und `index` (Eintrag in der gesendeten `attendees`-Liste, nur wenn eine gesendet wurde). Ein Eintrag mit der ID eines Pakets als `ticket_type_id` und mit Angaben wird abgelehnt (`attendees_invalid`, `ticket_type_id` = Paket, `position` = n-ter Eintrag dieses Pakets); Teilnehmerdaten gehören an die Ticketart des Bestandteils. Leere Platzhalter mit Paket-ID werden weiter ignoriert (seit 07.12.2026, vorher still verworfen) |
| `provider_unavailable` | invalid | `free`, aber zum Zeitpunkt der Buchung ist etwas zu zahlen |
| `seat_selection_invalid` / `seat_quantity_mismatch` / `seat_zone_mismatch` / `seat_companion_only` / `seat_package_type` | invalid | Saalplan-Auswahl `seats` passt nicht: Form ungültig (mehr als 20 Plätze, doppelt), Anzahl je Ticketart ≠ bestellte Menge, Platz außerhalb der Bereiche der Ticketart, Begleitplatz ohne Rollstuhlplatz, Plätze unter der ID eines Pakets statt seines Bestandteils (Paket-Folgeaufgabe 4; seit `actions` 1.5.0, Vertrag 1.18.0; vorher `not_allowed`) |
| `invalid` | invalid | jede andere ungültige Eingabe (Sammelwert) |

Fixture: `tests/contracts/actions.json`; Tests `tests/integration/modules/zz_pc7_actions.php`,
`tests/integration/modules/zz_p606_actions.php` (die Aktionen von 1.1.0) und
`tests/integration/modules/zz_p606b_orders.php` (Bestellung anlegen und stornieren) und
`tests/integration/modules/zz_p606c_pro_followups.php` (1.2.0: `release_capacity`, `retry_after`).

## Review-Teilnahmevertrag v1

Vertrag `review` 1.0.0 (A667, `src/Review/Contract.php`, gemeinsame Mechanik in `src/Suite/Contract.php`) für Review
Captain oder jedes andere Plugin, das nach einer **tatsächlichen Teilnahme** um eine Bewertung bitten will. Pass
Captain ist Quelle für Event, Ticket, Absage, Erstattung und Einlass; Einladung, Frequenzlimit, Opt-out, Versand und
Bewertungsdaten gehören dem Provider. Der Kern bleibt ohne Provider unverändert und prüft keine Lizenzen.

- **Registrierung:** Filter `wp_pass_captain_review_provider_v1` (Argumente `null`, Hauptversion `1`) liefert ein Objekt
  mit `receive( array $envelope )` und optional `contract_version()`; eine andere Hauptversion wird nie aufgerufen
  (`wpcap_review_contract_version`). Letzter Zustand in der Option `wpcap_review_status`.
- **Outbox und Zustellung (A675):** Jedes Ereignis wird nach dem Commit genau einmal in `{prefix}wpcap_event_outbox`
  geschrieben (`PassCaptain\Suite\Outbox`, Spalte `contract` = `review`, Schema 3.10.27) – auch ohne Provider. Die
  Ereignis-ID (`evt_…`) entsteht aus Typ und einer stabilen fachlichen Kennung; ein doppelt feuernder Hook bleibt ein
  Ereignis. Zustellung über Cron `wpcap_process_jobs` (und `wpcap_outbox_dispatch` direkt nach einem neuen
  Ereignis), mindestens einmal, in `sequence`-Reihenfolge; ein fehlschlagendes Ereignis hält spätere nicht auf.
  `receive()` antwortet mit `true` oder einem Array (angenommen). `WP_Error` `wpcap_review_rejected` oder ein
  `WP_Error` mit `retryable => false` ist endgültig (`failed`); jeder andere `WP_Error` (`wpcap_review_temporary`)
  und jede Ausnahme (`wpcap_review_provider_error`) wird mit Backoff wie bei Webhooks wiederholt, höchstens 8 Versuche
  (`wpcap_outbox_max_attempts`). Ohne (kompatiblen) Provider wird nichts zugestellt und nichts markiert; Aufbewahrung
  30 Tage (`wpcap_outbox_retention_days`). Nachholen: `Outbox::since( $sequence, $limit, $types, 'review' )`
  (Envelopes mit `replay: true`), erneut zustellen: `Outbox::replay( $sequence, 'review' )` (Capability
  `manage_options` = `Contract::CAPABILITY`, Audit `review_replay`).
- **Envelope:** `id`, `type`, `contract` (`review`), `contract_version`, `schema_version` (je Ereignistyp),
  `occurred_at` (ISO 8601 UTC), `sequence` (aufsteigend), `attempt`, `replay`, `source` (`plugin`, `version`,
  `site_id` bei Multisite), `subject` (`type`, `id`) und `data` (nur die Felder aus `Contract::OBJECTS`/`EVENTS`;
  alles andere wird verworfen, auch was der Filter `wpcap_outbox_event_data` ergänzt).
- **Ereignisse** (Schema-Version je Typ 1.0):
  - `experience_completed` – einmal je Teilnahme beim **ersten gültigen Einlass** (`wpcap_ticket_checked_in`) oder bei
    einer ausdrücklich zugelassenen Teilnahmebestätigung (`wpcap_attendance_confirmed`, `wpcap_confirm_attendance()`),
    nie bei Kauf, Ticketversand oder bloßer Einlösung; nur für bezahlte, nicht erstattete Tickets nicht abgesagter
    Termine/Events. Daten: `participation_id` (öffentliche Ticket-ID), `experience_id` (`occurrence:<id>`), `event_id`,
    `occurrence_id`, `ticket_type_id`, `recipient_ref`, `locale` (Sprache der Bestellung), `outcome` `attended`,
    `completed_at`, `method` (`check_in`|`confirmed`), `source`. Erst nach einer Rücknahme des Einlasses kann eine
    Teilnahme erneut abgeschlossen werden (neuer Zyklus, neue Ereignis-ID).
  - `experience_excluded` (A669) – Korrektur je Teilnahme, `reason`: `check_in_undone` (kein gültiger Einlass mehr;
    Aktion `wpcap_checkin_undone`), `refunded`, `revoked` (auch Storno), `transferred` (mit
    `previous_recipient_ref` = Empfängerreferenz des letzten Abschlusses) und `no_show` (Cron: gültige Eventtickets
    ohne Einlass 6 h nach Terminende, Filter `wpcap_review_no_show_grace_hours`, für Termine der letzten 14 Tage).
  - `experience_cancelled` (A669) – abgesagter Termin bzw. abgesagtes Event **einmal auf Erlebnisebene**
    (`scope` `occurrence`|`event`, `experience_id` `occurrence:<id>` bzw. `event:<id>`, `occurrence_ids`) statt je Ticket.
- **Idempotenz:** Ereignis-IDs sind stabil (Typ + Teilnahme + Grund/Zyklus); wiederholte Hooks, Mehrfacheinlässe und
  wiederholte Erstattungs-Webhooks erzeugen nichts Neues. „Höchstens eine Anfrage je Erlebnis und Empfänger“ sichert
  der Provider mit `experience_id` + `recipient_ref`.
- **Keine Personendaten:** keine E-Mail, kein Name, kein Ticket- oder Hilfscode. `recipient_ref` (`rcp_…`) ist eine
  undurchsichtige Referenz der aktuellen Inhaberin bzw. des aktuellen Inhabers und ändert sich mit jedem
  Inhaberwechsel.

- **Kontakt-Resolver (A668):** `PassCaptain\Review\ContactResolver::resolve( $participation_id, $recipient_ref,
  array( 'source' => 'review-captain' ) )` liefert `email`, `name` und `locale` der aktuellen Inhaberin bzw. des
  aktuellen Inhabers – nur mit der eigenen Capability `wpcap_resolve_review_contacts` (`Contract::RESOLVER_CAPABILITY`;
  sie gehört zu keiner Plugin-Rolle und wird Administrator:innen nicht automatisch gegeben, die Betreiber:in vergibt sie
  bewusst, z. B. an das Dienstkonto des Review-Plugins), nur für abgeschlossene Erlebnisse im aktuellen Zyklus
  (bezahlt, nicht erstattet, nicht widerrufen, Termin/Event nicht abgesagt) und nur mit der aktuellen
  `recipient_ref`. Fehler: `wpcap_review_forbidden` (403), `wpcap_review_not_found` (404),
  `wpcap_review_not_eligible` (409, `reason`: `not_completed`, `refunded`, `revoked`, `cancelled`, `unpaid`,
  `no_contact`), `wpcap_review_recipient_changed` (409). Jeder Aufruf wird als `review_contact_resolved` mit
  Teilnahme, Zweck, Quelle und Ergebnis protokolliert – nie mit der Adresse. Adresse: zugewiesene
  Teilnehmer-E-Mail, sonst Ticket-E-Mail, sonst Käufer-E-Mail (Platzhalteradressen nie).

Fixture: `tests/contracts/review.json`; `tests/integration/modules/zz_a667_a669.php` prüft echte Abläufe dagegen.

**E2E-Matrix (A671):** `tests/integration/modules/zz_a671.php` spielt Ticketkauf → Einlass → Bewertungsanfrage mit
einem Stub-Review-Plugin durch (Plugin fehlt zunächst und holt nach, Kontakt über den Resolver, eigene Opt-out-Liste,
„eine Anfrage je Erlebnis und Empfänger“): eingelassen → genau eine Anfrage; doppelte Scans, wiederholte Hooks und
Replay → weiterhin eine; Erstattung vor oder nach dem Einlass, abgesagter Termin, No-show und Opt-out → keine;
Übertragung vor dem Einlass → Anfrage an die neue Inhaberin bzw. den neuen Inhaber. Kauf, Ticketversand und andere
Ereignisse erreichen das Review-Plugin nicht.

## Ticket-Lesevertrag v1

Vertrag `ticket_read` 1.0.0 (A709, `src/Api/Tickets.php`) für Suite-Plugins (z. B. Review Captain Pro), die zu einem
Ticket Bestellung, Event und Termin brauchen, ohne Datenbanktabellen zu lesen.

- **Aufruf:** `wpcap_get_ticket( $ticket )` bzw. `PassCaptain\Api\Tickets::get( $ticket )` mit interner Ticket-ID
  (int) oder öffentlicher Ticket-ID (string, z. B. die `participation_id` des Review-Vertrags). Unbekannt → `null`.
- **Antwort:** `contract_version`, `ticket` (`id`, `public_id`, `status`, `refunded`, `checked_in` – gültiger Einlass
  nach Abzug von Rücknahmen –, `issued_at`, `ticket_type_id`, `ticket_type_name`), `order` (`id`, `public_id`,
  `status`, `payment_status`, `currency`), `event` (`id`, `name`, `status`), `occurrence` (`id`, `starts_at`,
  `ends_at` in ISO 8601 UTC, `timezone`, `status`).
- **Keine Personendaten:** keine E-Mail, kein Name, keine Teilnehmerangaben, kein Ticket-/Hilfecode, kein Token.
- **Erweiterung:** Filter `wp_pass_captain_ticket_read_v1( array $data, object $row )` darf nur Schlüssel ergänzen
  (nie Personendaten). Test: `tests/integration/modules/zz_a709.php`.

## Fixtures und Tests

Die Verträge liegen als JSON unter `tests/contracts/` (eine Datei je Schnittstelle: `public`, `partner`, `developer`, `app`, `offline`, `voucher-bridge`, `affiliate`, `actions`, `review`). Jeder Eintrag beschreibt einen Endpunkt bzw. Aufruf:

- `direction: inbound` (andere rufen Pass Captain auf): `request` ist ein Beispiel mit Platzhaltern `{{name}}`, `response` ist die Shape der Antwort.
- `direction: outbound` (Pass Captain ruft Voucher Captain oder Affiliate Captain auf): `request` ist die Shape dessen, was Pass Captain sendet, `response` ist ein Beispiel der kleinsten gültigen Antwort der Gegenseite.

Eine Shape ist JSON. Ein String ist ein Typ (`int`, `float`, `number`, `string`, `bool`, `null`, `array`, `object`, `any`, Vereinigungen mit `|`, z. B. `string|null`). `[shape]` ist eine Liste, `{…}` ein Objekt. Ein Feld mit `?` vor dem Namen ist optional, `*` gilt für alle weiteren Schlüssel (Maps). Zusätzliche Felder sind immer erlaubt.

`tests/integration/modules/zz_a203.php` ruft die echten Handler mit den Beispiel-Requests auf und vergleicht die Antworten (bzw. die gesendeten Payloads) mit den Shapes. Der Test schlägt fehl, wenn ein Feld fehlt, umbenannt wurde oder seinen Typ ändert, oder wenn ein Request-Parameter aus dem Beispiel nicht mehr verstanden wird. Außerdem prüft er unbekannte Zusatzfelder, fehlende optionale Felder, die Versionsprüfung sowie Ausnahmen, Timeouts und fehlerhafte Antworten der Gegenseite.

Neue Felder fügt man der Fixture hinzu (optional mit `?`, wenn sie nicht immer vorkommen). Für einen neuen Endpunkt legt man den Eintrag mit `request` an und startet die Tests einmal mit `WPCAP_CONTRACTS_RECORD=1`. Die fehlende Shape wird dann aus der echten Antwort geschrieben und muss von Hand geprüft werden (nullable Felder, optionale Felder, leere Listen). Ein Feld aus der Fixture zu entfernen oder seinen Typ zu ändern ist ein Bruch des Vertrags und nur mit einer neuen Hauptversion zulässig.
