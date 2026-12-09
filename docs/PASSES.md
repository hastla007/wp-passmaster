# Pässe (Festival-/Mehrtagespässe)

Modul `PassCaptain\Modules\Passes` (`src/Modules/Passes.php`, Dienste in `src/Passes/`).
Admin: **Pass Captain → Pässe** (Capability `wpcap_manage_events`, eventbezogen über `Access`;
für jedes Event der gewählten Termine nötig).

## Modell

Ein Pass ist eine **normale Ticketart** (`wpcap_ticket_types`), deren `occurrence_id` der
**Verkaufstermin** („Anker“) ist, plus:

| Tabelle | Inhalt |
|---|---|
| `wpcap_pass_types` | `type_id`, `entry_mode` (`once`/`reentry`), `max_occurrences` (N aus M, 0 = alle), `area_ids` (JSON), `refund_per_day_minor`, `on_cancel` (`keep`/`revoke`), `sale_end` (`last`/`first`, `''` = vor dem 30.11.2026 gespeichert → wie `first`), `prorate` (0/1) |
| `wpcap_pass_occurrences` | `(type_id, occurrence_id)` – die enthaltenen Termine (gleiches Event oder mehrere Events eines Festivals/einer Serie) |
| `wpcap_pass_gates` | eine Zeile je enthaltenem Termin: Sperrzeile für Bestellungen und optionales `pass_quota` |

Der Anker kann ein enthaltener Termin sein (z. B. erster Festivaltag) oder ein eigener
Verkaufstermin („Festivalpass“, Kapazität 0), der selbst nicht zum Einlass berechtigt. Wann der
Online-Verkauf endet, legt `sale_end` fest (siehe „Online-Verkauf“); die Abendkasse verkauft wie bei
jeder Ticketart bis zum Ende des Ankers.

## Online-Verkauf (Entscheidung der Inhaberin 30.11.2026)

„Sinnvolle Standards“, je Pass einstellbar (Admin: „Online-Verkauf endet“, `Passes\Sales`):

- **`last` (Standard für neue Pässe):** Online-Verkauf bis zum **Beginn des letzten enthaltenen
  Termins**, der nicht abgesagt ist. Weil der Kern den Online-Verkauf einer Ticketart mit dem Beginn
  ihres Ankers schließt, rückt der Anker mit: Der Cron `wpcap_process_jobs` (alle 5 Minuten,
  `Sales::advance()`) verschiebt den Anker eines `last`-Passes 10 Minuten vor dessen Beginn
  (`Sales::LEAD_SECONDS`) – oder sobald er begonnen hat – auf den nächsten enthaltenen, nicht abgesagten,
  noch nicht begonnenen Termin (Kern-API `CapacityCounters::move_type()`, wie bei der Absage des Ankers;
  Audit `pass_reanchored` mit `reason: sale_end_last`). Der Pass erscheint dann auf der Eventkarte dieses
  Termins und wird dort verkauft; Umsatz und „verkauft“ zählen ab dann beim neuen Anker. Nach dem
  Beginn des letzten Termins gibt es keinen nächsten Termin mehr, der Kern schließt den Verkauf.
  Fällt der Cron aus, ist der Pass nach Beginn des Ankers bis zum nächsten Lauf nicht online kaufbar
  (sicher geschlossen); der nächste Lauf holt die Verschiebung nach.
- **`first`:** Online-Verkauf bis zum **Beginn des ersten enthaltenen Termins** (nicht abgesagt) –
  auch wenn der Anker ein späterer Termin ist. Kein Mitrücken des Ankers.
- Durchgesetzt wird das Ende in beiden Modi im Checkout (`wpcap_reserve_capacity`, Priorität 1001,
  nur `phase = create`): ein Pass nach seinem Verkaufsende wird mit „Der Online-Verkauf dieses
  Passes ist mit Beginn des … enthaltenen Termins beendet.“ abgelehnt (HTTP 409). Kassenverkäufe
  (`allow_door_sales`, Quelle `pos`) und das Abschließen bestehender Bestellungen (verspätete Zahlung,
  `recover`) sind davon nicht betroffen.
- **Anteiliger Preis** (`prorate`, Standard **aus**): Sobald enthaltene Termine begonnen haben, gilt
  Preis × noch nicht begonnene Termine ÷ alle nicht abgesagten Termine (kaufmännisch gerundet), über
  `wpcap_ticket_unit_price` (Priorität 30, nach den Preisregeln) mit dem öffentlichen Preislabel
  „Anteilig: 2 von 3 Terminen“ (`wpcap_ticket_price_label`). Gilt für alle Kanäle, die den Kernpreis
  nutzen (Checkout, Kasse ohne Preisvorgabe, Warteliste); vertrauenswürdige `unit_prices` (WooCommerce)
  bleiben unberührt.
- **Bestand:** Pässe, die vor dieser Änderung gespeichert wurden (Spalte `sale_end` leer), behalten ihr
  bisheriges Verhalten (`first`: Verkaufsende mit dem ersten Termin bzw. dem Anker) und den vollen Preis;
  umstellen über die Pass-Einstellungen. Keine Datenmigration (Spalten mit Standardwert per `dbDelta`).

API: `Definitions::save( $type_id, array( 'sale_end' => 'last'|'first', 'prorate' => 0|1 ) )`,
`Sales::online_until( $type_id )` (UTC-Zeitpunkt oder `null`), `Sales::prorata( $type_id, $now )`.

API:

```php
use PassCaptain\Passes\Definitions;
$type_id = Definitions::create( array( 'occurrence_id' => $anchor, 'name' => 'Festivalpass', 'price_minor' => 9900,
	'occurrence_ids' => array( $tag1, $tag2, $tag3 ), 'entry_mode' => 'once', 'max_occurrences' => 0,
	'area_ids' => array(), 'refund_per_day_minor' => 2000, 'on_cancel' => 'keep' ) );
Definitions::save( $existing_type_id, array( 'occurrence_ids' => … ) ); // bestehende Ticketart zum Pass machen/ändern
Definitions::set_quota( $occurrence_id, 200 ); // höchstens 200 Pässe (aller Pass-Arten) an diesem Termin
Definitions::remove( $type_id );                // nur solange kein Pass verkauft/reserviert ist
```

Beim Ändern eines verkauften Passes werden neu hinzugefügte Termine geprüft (genug freie Plätze
für die bereits verkauften Pässe), sonst Fehler `wpcap_pass_capacity`.

## Kapazität

**Jeder verkaufte Pass belegt in JEDEM enthaltenen Termin einen Platz** – auch bei „N aus M“
(Entscheidung: Reservierung in allen M Terminen; die Gäste wählen die N Termine erst beim Einlass,
damit kann kein gewählter Tag überbucht sein. Nachteil: bei N < M bleiben Plätze ungenutzt; dafür
gibt es das Pass-Kontingent je Termin). Beim Kauf zählen nur enthaltene Termine, die weder abgesagt
noch vorbei sind (seit 30.11.2026: ein ausgebuchter, bereits beendeter Festivaltag sperrt den Verkauf
bis zum letzten Termin nicht mehr; ein laufender Tag zählt weiter).

```
belegt(Termin) = Kern-belegt(Termin)                             (Ticketarten mit occurrence_id = Termin, inkl. dort verankerter Pässe)
               + Pass-Einheiten verknüpfter Pässe mit anderem Anker (bezahlt − erstattet + aktive Reservierungen)
frei(Ticketart) = min( Kern-Wert, Kapazität(Termin) − belegt(Termin) für jeden betroffenen Termin,
                       Pass-Kontingent − alle Pass-Einheiten am Termin  (nur für Pässe) )
```

Die Nutzung wird – wie im Kern – immer abgeleitet (Positionen und Reservierungen), nie gezählt.
Ablauf, Storno, Erstattung, Widerruf geben Plätze damit automatisch in allen Terminen frei;
`wpcap_capacity_released` leert nur den Request-Cache. Abgesagte enthaltene Termine zählen nicht mehr.

Hooks:

- `wpcap_reserve_capacity` **Priorität 5** (`Capacity::reserve_lock`): nur sperrende Lesezugriffe;
  sperrt die Gate-Zeilen aller betroffenen Termine (Anker der Positionen + verknüpfte Termine, sofern
  ein Pass auf sie verweist) `FOR UPDATE` in **aufsteigender Termin-ID**.
- `wpcap_reserve_capacity` **Priorität 1000** (`Capacity::reserve_check`): liest die Nutzung und prüft
  Kapazität und Pass-Kontingent. Fehlercodes: `occurrence_sold_out` (Einzelticket, Kernmeldung),
  `pass_occurrence_sold_out` („Der Pass ist nicht mehr verfügbar: Der enthaltene Termin „X“ am
  TT.MM.JJJJ ist ausgebucht.“), `pass_quota_exhausted`, `db_busy`.
- `wpcap_ticket_availability` (Priorität 15): senkt die Verfügbarkeit von Pässen und von Ticketarten
  an Terminen, die in einem Pass enthalten sind.

### Sperrreihenfolge (deadlock-frei)

1. Kern: Ticketarten (aufsteigend), dann deren Termine (aufsteigend) – `FOR UPDATE`.
2. Pässe (Priorität 5): Gate-Zeilen `wpcap_pass_gates` (aufsteigend). Jede Bestellung, die einen
   enthaltenen Termin berührt – Pass oder Tagesticket –, serialisiert auf dessen Gate.
3. Andere Module (Serienkontingente 10, Kontingente 20) danach; Prüfung der Pässe zuletzt (1000),
   sodass der konsistente Snapshot erst nach allen Sperren entsteht.

Warum Gates statt der zusätzlichen Termin-Zeilen? Der Kern hält beim Pass bereits die Sperre des
Ankers. Liegt dessen ID über einem anderen enthaltenen Termin, würden zwei Pässe mit
unterschiedlichem Anker über dieselben Termine Termin-Zeilen in entgegengesetzter Reihenfolge
sperren (A: Anker 3 → 1, B: Anker 1 → 3) und sich gegenseitig blockieren. Gates werden in jeder
Transaktion erst nach allen Kernsperren und immer aufsteigend genommen; ein Zyklus ist damit
ausgeschlossen. Gates und Verknüpfungen werden vom Admin mit einzelnen Autocommit-Statements
geschrieben (Gate vor Verknüpfung), halten also nie Sperren, während sie auf Bestellungen warten.

## Einlass

Erweiterungspunkte im Kern (klein, mit `[Passes]` markiert):

| Filter | Ort | Zweck |
|---|---|---|
| `wpcap_ticket_valid_for_occurrence( $found, $context, $at )` | `Checkin::lookup()` | Ticket an den gescannten Termin binden (Termin, Event, Zeiten, Status) |
| `wpcap_admission_policy( $policy, $type_id )` | `Policies::for_type()` | eigene Einlassregel `pass` (wiederholbar; Ticketstatus bleibt `valid`) |
| `wpcap_admission_evaluate( null, $policy, $found, $state, $at )` | `Engine::evaluate_in()` | Entscheidung für eigene Regeln |
| `wpcap_ticket_allowed_areas( $ids, $found )` | `Areas::check()` | erlaubte Bereiche je gescanntem Event |

`Checkin::lookup()` hat dafür den optionalen Parameter `$context`. `Engine::record()` aktualisiert
`occurrence_id`/`event_id` des Einlasszustands, damit die Anwesenheit den Pass am zuletzt
gescannten Termin zählt.

Bindung eines Scans: Termin aus dem Scanner-Kontext (`occurrence_id`), sonst unter den enthaltenen
Terminen der Geräte-Events/des Bereichs derjenige, der am Betriebstag (inkl. Tagesgrenze
`admission_day_cutoff_hour`) gilt, sonst der zeitlich nächste. Passt kein enthaltener Termin,
wird der zeitlich nächste gewählt und der Scan mit `wrong_occurrence`/`wrong_event`/`not_valid_today`
abgewiesen. Danach gelten Eventzugriff, Gerätebindung, Bereiche und Einlassfenster (die Fenster-Felder
einer eigenen Einlassregel der Ticketart bleiben wirksam) wie bei normalen Tickets.

Regel `pass` (je Ticket **und** Termin, auf `wpcap_admission_entries`, die `occurrence_id` tragen –
keine eigene Zustandstabelle nötig):

- Betriebstag muss ein Tag des Termins sein (`wpcap_occurrence_days` oder Beginn–Ende), sonst `not_valid_today`;
- `once`: ein Einlass je Termin, danach `daily_limit_reached`;
- `reentry`: Wiedereinlass nach Auslass am selben Termin, solange drinnen `already_inside`;
- N aus M: Einlass an höchstens N verschiedenen Terminen, danach `entry_limit_reached`.

Bereiche: Pass-Bereiche des gescannten Events; ohne solche gelten die Bereiche der Ticketart nur
innerhalb dieses Events, sonst alle Eingänge. Check-out nutzt den ticketweiten Zustand (letzte Bewegung).

### Offline-Scanner

`Package::refresh()`/`build()` erhalten die Filter `wpcap_offline_live_tickets` und
`wpcap_offline_package_types`. Pass-Tickets stehen im Paket **jedes enthaltenen Termins** (nicht im
Paket eines Verkaufstermins, der nicht enthalten ist). Status im Paket: `checked_in` nach Einlass an
diesem Termin (Modus `once`) oder wenn N aus M ausgeschöpft ist, sonst `valid`. Ticketart-Eintrag:
`policy: "pass"`, `multi` = Wiedereinlass, `pass: true`.

**„N aus M“ offline (Entscheidung der Inhaberin 30.11.2026):** Das Gerät setzt die Grenze **streng
nach seinem eigenen Stand** durch; die Synchronisierung klärt Konflikte danach.

- Das Paket (Offline-Vertrag 1.2) enthält für „N aus M“-Pässe im Ticketart-Eintrag `max_occurrences`
  (N) und `occurrence_ids` (die M Termine) und im signierten Feld `pass_used` je Ticket (32-stelliger
  Hash-Präfix) die **anderen** enthaltenen Termine, an denen der Server einen Einlass kennt
  (`wpcap_offline_package_extra`). Ein neuer Einlass an einem anderen Tag ändert den Fingerabdruck des
  Snapshots (`offline_extra`), das nächste Delta bringt ihn mit.
- Die App zählt beim Scan: Termine aus `pass_used` **plus** die enthaltenen Termine, an denen dieses
  Gerät das Ticket eingelassen hat (laufende Sitzung und Scan-Protokoll, auch nach einem Neustart der
  App, solange das Protokoll den Scan hält: synchronisierte Einträge einen Tag, offene immer). Ein
  Termin zählt einmal, auch wenn Server und Gerät ihn kennen. Bei N lehnt die App ab:
  „Pass: alle wählbaren Termine genutzt“ (`pass_limit_reached`).
- Nicht erkennbar sind Einlässe auf **anderen Geräten**, die noch nicht synchronisiert und im Paket
  sind. Solche Überschreitungen lehnt der Server beim Upload ab (`entry_limit_reached`); der Einlass ist
  dann bereits geschehen und wird wie jeder Offline-Konflikt als **offener Einlass-Konflikt** gespeichert,
  mit dem Ergebnis `pass_limit_reached` („Pass „N aus M“ überschritten (offline eingelassen)“ unter
  **Einlass-Konflikte**; Filter `wpcap_offline_conflict_result`). Er ist keine Doppel-Einlassung und
  wird nie automatisch („Erste Synchronisierung gewinnt“) geklärt; Klärung von Hand wie die übrigen
  Konflikte.

### Listen und Berichte (A573)

Teilnehmerliste, No-Show-Liste, Check-in-Quote und Einlasskurve eines Termins enthalten die Pass-Inhaber
**jedes verknüpften Termins** wie im Offline-Paket – nicht den Ankertermin, wenn er nicht verknüpft ist.
Eingelassen ist ein Pass an einem Termin, wenn er dort einen nicht zurückgenommenen Einlass hat
(`wpcap_admission_entries.occurrence_id`); siehe `Reports\Attendance` und OPERATIONS.md („Einlass:
Check-in-Quote, Einlasskurve …“). Umsatz und „verkauft“ bleiben beim Ankertermin.

## Anzeige

- Ticket-Label (PDF im Ticketmail, Ticketseite, Bestellportal, Wallet, Druck) über
  `wpcap_ticket_seat_label`: „Gültig für: 01.08.2027, 02.08.2027 (3 aus 5 Terminen frei wählbar)“,
  bei mehreren Events mit Eventnamen, abgesagte Termine mit „(abgesagt)“. Labels anderer Module
  (Sitzplatz) bleiben vorne erhalten.
- Ticketmail (`wpcap_ticket_mail`) und Mails mit neuem Code (`wpcap_ticket_code_mail_section`).
- Eventkarte (`wpcap_event_card_html`): Termine neben dem Pass; auf Karten enthaltener
  Termine der Hinweis „Auch enthalten im Pass „X“ (erhältlich bei … am …)“.
- Shortcode `[wpcap_passes]`: Liste der Pässe im Verkauf mit Preis, Terminen und Verkaufstermin. Seit A397 mit dem Stylesheet der Eventkarten (`public.css`, Karten `.wpcap-pass`), einem Knopf „„Pass“ kaufen“ zur Ticketseite des Verkaufstermins (Kalender-Einstellung „Seite mit dem Ticket-Shortcode“ bzw. Filter `wpcap_passes_buy_url`; ohne Ticketseite kein Link, ausverkaufte Pässe ohne Knopf) und der Überschriftenebene der Eventkarten (Standard `h2`, `[wpcap_passes heading="3"]` oder Filter `wpcap_passes_heading_level`).

## Absage eines Termins

`wpcap_occurrence_cancelled`:

- Priorität 5: Wird der **Anker** abgesagt (`on_cancel = keep`), wandert der Pass auf den frühesten
  verbleibenden enthaltenen Termin. Der Kern (Priorität 10) widerruft/erstattet dann keine
  Pass-Tickets. Ohne verbleibenden Termin behandelt der Kern den Pass wie jedes Ticket.
- Priorität 20, `keep` (Standard): Pass bleibt für die übrigen Termine gültig. **Restanspruch
  (Entscheidung der Inhaberin 30.11.2026):** Abgesagte Termine zählen nicht mehr mit – M sinkt, N wird
  bei Bedarf auf die verbleibenden Termine gekappt (`Definitions::allowance()`; nichts wird umgespeichert,
  `max_occurrences` bleibt, Anzeige und Mails rechnen mit dem Restanspruch; Audit
  `pass_allowance_adjusted`). Beispiel 2 aus 4: nach einer Absage 2 aus 3, nach der zweiten alle 2, nach
  der dritten der eine verbleibende Termin. Ist eine **Teilerstattung pro Tag** gesetzt, erhält jede
  bezahlte Bestellung `refund_per_day_minor × verlorene nutzbare Termine × Pässe` – bei „alle Termine“
  ein Termin je Absage, bei „N aus M“ nur, wenn N gekappt werden musste (im Beispiel erst bei der dritten
  Absage) –
  als Betragserstattung (`Refunds::request_amount`, `system`, idempotent je Termin und Pass; Freigabe-
  Schwelle gilt). WooCommerce-Bestellungen: Audit `pass_day_refund_pending` und Aktion
  `wpcap_pass_day_refund_failed( $order_id, $type_id, $occurrence_id, $amount_minor )` – in WooCommerce
  erstatten. Käufer erhalten die Absage-Mail (bestehender Absage-Versand) mit Pass-Text:
  weitere Gültigkeit, bei „N aus M“ „Du kannst ihn jetzt an 2 von 3 Terminen nutzen; der abgesagte
  Termin zählt nicht mehr mit.“, sonst die Zahl der verbleibenden Termine, und ggf. der erstattete Betrag
  (`Cancellation::kept_note()`). Die Absage-Vorschau zeigt den Restanspruch („(danach 2 aus 3 Terminen)“).
- `revoke`: ganzer Pass wird widerrufen; mit `auto_refund_cancelled` werden bezahlte native
  Bestellungen für die Pass-Tickets erstattet (Systemerstattung, auch für bereits eingelassene
  Pässe; Ticket-IDs je Bestellung).
- Scheitert eine Pass-Erstattung (Teilerstattung oder `revoke`), wird sie als Job
  `cancellation_refund` wiederholt (siehe docs/OPERATIONS.md, „Automatische Erstattung bei Absagen“).

Vollständige Erstattung eines Passes (`Refunds::request`) gibt die Plätze in allen Terminen frei.

## Admin

**Pässe**: Übersicht (Verkaufstermin, Termine, Einlassmodus, verkauft, verfügbar), „Neuer Pass“
(Name, Verkaufstermin, Preis, USt., Anzahl, max. pro Bestellung, Termine, Einlass je Termin, N aus M,
Einlassbereiche, Absage-Verhalten, Teilerstattung pro Tag, Online-Verkaufsende, anteiliger Preis).
Detailseite: „Online-Verkauf bis …“, freie Plätze und
Pass-Kontingent je Termin, Einlässe je Tag (Pässe / Einlässe), Einstellungen, Umwandeln in eine
normale Ticketart (nur unverkauft). Admin-Post-Aktionen: `wpcap_pass_create`, `wpcap_pass_save`,
`wpcap_pass_remove`, `wpcap_pass_quota`. Auswertung: `Passes\Admission::usage( $type_id )`.

## Tests

`tests/integration/modules/p3_passes.php` (Kapazität in allen Terminen, ausgebuchter Tag blockiert
Pass, Pass-Kontingent, parallele Käufe Pass/Tagesticket/Pass mit anderem Anker um den letzten Platz
ohne Deadlock, Einlass je Tag und Event, Wiedereinlass, N aus M, Offline-Pakete, Anzeige, Absage
eines Tages inkl. Anker und Teilerstattung, Widerruf, Vollerstattung);
`tests/integration/modules/zz_pass_decisions_1130.php` (Entscheidungen 30.11.2026: Verkaufsende
`last`/`first` mit Mitrücken des Ankers, Kasse, anteiliger Preis, Restanspruch und Teilerstattung bei
Absagen, Offline-Paketfelder, Konflikt `pass_limit_reached`, Bestand/Upgrade);
`tests/js/offline-scanner-passes.test.js` (Offline-Prüfung „N aus M“ in der App).

## Mitgliedspässe (Kern, `src/Memberships.php`)

Ein Mitgliedspass ist kein Ticket, sondern ein Code mit Regeln (`wpcap_pass_rules`: Event bzw.
Ticketart, Nutzungen pro Tag und insgesamt), der beim Einlass über `POST /pass-captain/v1/passes/redeem`
(`token`, `ticket_type_id`, `idempotency_key`; Recht `wpcap_checkin` mit Event-Zuweisung) eingelöst wird.

**Ausstellen (A481).** Ein Mitgliedspass ist freier Eintritt und wird wie eine Freikarte behandelt:

- `POST /member-passes` (`email`, `valid_from`, `valid_until`, `rules`) mit `wpcap_manage_orders` und
  Event-Zuweisung für jede Regel (Regeln ohne Event nur Administration) legt bei Mitarbeitenden ohne
  `manage_options` nur einen **Antrag** an (Status `pending`, Antwort 202, noch kein Code, keine Mail).
- Freigeben/Ablehnen: `POST /member-passes/{id}/approve|reject` oder Admin-Seite **Pass Captain →
  Mitgliedspässe**, Recht `wpcap_approve_comps` mit Event-Zuweisung. **Vier-Augen-Prinzip**: die
  beantragende Person kann den eigenen Antrag nie freigeben. Erst die Freigabe erzeugt den Code und
  versendet die Mail `member_pass`; `approved_by`/`approved_at` werden gespeichert.
- Administratoren (`manage_options`) stellen direkt aus (Antwort 201).
- `GET /member-passes?status=` und die Admin-Seite listen Pässe im eigenen Event-Bereich mit Regeln,
  Einlösungen, beantragender und freigebender Person; dort wird auch widerrufen
  (`POST /member-passes/{id}/revoke`). Seit Vertrag 1.23.0 filtert `GET /member-passes?email=` auf dem Server
  nach der Mitglieds-E-Mail (Groß-/Kleinschreibung egal, ohne die Grenze der 200 neuesten Pässe); jeder Eintrag hat
  zusätzlich `pending_extension`. Lesefunktion: `wpcap_get_member_passes()`.

**Verlängern (Vertrag 1.23.0).** `wpcap_extend_member_pass( $pass_id, $valid_until, array( 'reason' => … ) )`
verschiebt das Ende eines aktiven Passes nach hinten, mit demselben **Vier-Augen-Prinzip** wie beim Ausstellen:
Administratoren verlängern direkt (`extended`); Mitarbeitende mit `wpcap_manage_orders` und jeder Regel im eigenen
Bereich stellen nur einen Antrag (`pending_approval`, Spalten `extension_*` von Schema 3.18.10). Der Pass gilt bis zur
Entscheidung bis zu seinem bisherigen Ende. `POST /member-passes/{id}/approve|reject` und die Liste „Beantragte
Verlängerungen“ der Admin-Seite entscheiden darüber (Recht `wpcap_approve_comps`, nie die beantragende Person).
Audit `member_pass_extended`, `member_pass_extension_requested`, `member_pass_extension_approved`,
`member_pass_extension_rejected`; die Action `wpcap_member_pass_extended` feuert, sobald das neue Ende gilt. Details,
Fehlercodes und Rückgaben: [EXTENSIONS.md](EXTENSIONS.md#kundenübersicht-für-helpdesk-plugins-customer-360).
Die Änderung der Gültigkeit auf der Admin-Seite („Gültigkeit speichern“) bleibt wie bisher ohne Freigabe.

**Einlösen (A480, A482).**

- Der Pass wird als erstes in der Transaktion gesperrt (`FOR UPDATE`); erst danach werden
  Idempotenzschlüssel und Nutzungen gezählt. Parallele Scans desselben Passes überschreiten
  `uses_total`/`uses_per_day` daher nicht mehr.
- Jede Einlösung gehört zum Termin der gescannten Ticketart (`wpcap_pass_uses.occurrence_id` und
  `ticket_type_id`, Schema 3.10.18). Abgelehnt wird mit `wpcap_pass_occurrence` (Termin abgesagt,
  Event abgesagt, Ticketart archiviert), `wpcap_pass_not_today` (nicht am Tag des Termins – Zeitzone
  des Termins, Tagesgrenze `admission_day_cutoff_hour` – oder außerhalb von Einlasszeit bzw.
  Standard-Einlassfenster) und `wpcap_pass_occurrence_full` (der Termin ist voll: freie Plätze der
  Ticketart abzüglich der Mitgliedseinlässe des Termins, oder das optionale Kontingent
  `wpcap_member_pass_occurrence_quota` ist erreicht). Mitgliedseinlässe eines Termins werden unter
  der Sperre der Terminzeile gezählt.
- Mitgliedseinlässe erscheinen in der Auswertung je Termin (`member_entries`, Berichte: „+ N
  Mitgliedspass“) und lösen `wpcap_member_pass_redeemed` aus.
- Offen (Entscheidung): Mitgliedseinlässe verringern nicht die online verkaufbare Menge; ein
  Termin, der online ausverkauft ist, lässt also keine Mitglieder mehr ein, Mitglieder belegen aber
  vorab keine Plätze.

Tests: `tests/integration/modules/zz_a480_a481_a482.php` (parallele Einlösung mit zwei Prozessen,
Terminbindung, Kapazität und Kontingent, Statistik, Antrag/Freigabe/Vier-Augen/Ablehnen/Widerruf).
Verlängerung, E-Mail-Filter und Lesefunktionen: `tests/integration/modules/zz_c360_customer_api.php`.
