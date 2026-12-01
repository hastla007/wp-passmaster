# Wallet (Apple Wallet und Google Wallet)

Das Modul `PassCaptain\Modules\Wallet` erzeugt für neu ausgestellte Tickets einen Apple-Wallet-Pass (`.pkpass`, Stil *eventTicket*) und/oder einen „In Google Wallet speichern“-Link und hält beide aktuell, wenn ein Ticket widerrufen, ein Termin verschoben oder abgesagt oder ein Ticketcode erneuert wird.

Implementierung: `src/WalletPasses/` (Provider werden über `PassCaptain\Wallet\Bridge` / Filter `wp_pass_captain_wallet_provider_v1` registriert und können dort ersetzt werden). Admin: *Pass Captain → Wallet*.

## Einrichtung
### Apple Wallet

1. Im Apple Developer Account eine **Pass Type ID** (`pass.com.example.tickets`) anlegen und das Zertifikat erzeugen.
2. Zertifikat und privaten Schlüssel als PEM (oder als `.p12` mit Passwort) sowie das **Apple WWDR-Zwischenzertifikat** (G4) bereitstellen – bevorzugt in `wp-config.php`:

```php
define( 'WPCAP_APPLE_PASS_CERT', '/pfad/ausserhalb/webroot/pass.pem' ); // oder .p12, oder PEM-Inhalt
define( 'WPCAP_APPLE_PASS_KEY', '/pfad/ausserhalb/webroot/pass.key' );  // entfällt bei .p12
define( 'WPCAP_APPLE_PASS_KEY_PASSWORD', '…' );
define( 'WPCAP_APPLE_WWDR_CERT', '/pfad/AppleWWDRCAG4.pem' );
```

   Alternativ Umgebungsvariablen gleichen Namens oder die Felder auf der Wallet-Seite (dann verschlüsselt in der Option `wpcap_secrets` gespeichert, siehe docs/OPERATIONS.md „Zugangsdaten / Secrets“).
3. Auf der Wallet-Seite Pass Type ID, Team-ID (10 Zeichen) eintragen und „Apple Wallet aktiv“ setzen. Die Statusübersicht zeigt Gültigkeit von Pass- und WWDR-Zertifikat, ob Schlüssel und Zertifikat zusammenpassen und ob die Pass Type ID zum Zertifikat gehört. „Test-Pass herunterladen“ erzeugt einen signierten Beispielpass.
4. Versand: als `.pkpass`-Anhang (Standard) oder als signierter Download-Link. Ein Anhang gibt es nur bei Ticketmails mit **einem** Ticket. Bei mehreren Tickets enthält die Mail stattdessen **einen** Sammel-Link (`/wp-json/pass-captain/v1/wallet/order/{Bestell-ID}?exp=…&sig=…`, HMAC-signiert, 180 Tage gültig) auf eine Seite mit den Apple- und Google-Knöpfen aller Tickets, die die Käuferin noch hält (nicht übertragen, keine andere Teilnehmer-E-Mail). Die Pässe selbst entstehen dann nach dem Commit im Job `wallet_issue` (Apple-Passeintrag, Google-Objekt per REST), nicht im Zahlungs-Webhook.
4. Versand: als `.pkpass`-Anhang (Standard) oder als signierter Download-Link.
5. Ablauf der Zertifikate (A585): Das Pass-Type-ID-Zertifikat gilt ein Jahr. 30 Tage vor Ablauf von Pass- oder WWDR-Zertifikat meldet der Site-Health-Test „Pass Captain Wallet“ eine Empfehlung und Administrator:innen sehen auf jeder Admin-Seite einen Hinweis. Ein **abgelaufenes** Zertifikat gilt als „nicht konfiguriert“: Es werden keine Apple-Pässe mehr erstellt oder per Push aktualisiert (statt Pässe mit ungültiger Signatur zu verschicken), Site Health meldet den Befund als kritisch; Google Wallet ist davon nicht betroffen. Nach dem Hinterlegen eines neuen Zertifikats arbeitet Apple Wallet sofort wieder.

Das Icon wird mit GD erzeugt (ohne GD: einfarbiges PNG). Ein Logo kommt nur aus einer eigenen Datei (A628): Wallet zeigt neben dem Logo ohnehin den Organisationsnamen (`logoText`, UTF-8 mit Umlauten); ein erzeugtes Text-Logo zeigte den Namen doppelt und ohne Umlaute. Eigene PNGs können als Pfad hinterlegt werden (`…@2x.png` daneben wird automatisch verwendet) oder per Filter `wpcap_wallet_apple_images` ersetzt werden.

**Zwischenspeicher beim Pass-Bau (A620):** Icons und Logo werden je Einstellungs-Hash (Farben, Bildpfade samt Änderungszeit) einmal erzeugt und im Transient `wpcap_wallet_apple_images` gehalten; Zertifikate und Dienstkonto werden je Request einmal gelesen und geprüft (ein während eines langen Laufs ablaufendes Zertifikat wird erneut geprüft). Ein signiertes `.pkpass` wird für denselben Inhalt (pass.json, Bilder, Signaturzertifikat) wiederverwendet – innerhalb des Requests (z. B. mehrere Geräte, Sammelpaket) und mit persistentem Objekt-Cache (Redis/Memcached) eine Stunde lang auch über Requests hinweg, dort verschlüsselt wie die gespeicherten Codes. Ohne Objekt-Cache landen keine Pässe in der Datenbank. Jede Änderung von Ticketdaten, Code, Design oder Zertifikat ergibt einen neuen Inhalt und damit einen neu signierten Pass.

Google-Pässe zeigen ein Logo (Klasse `logo`, A628) aus der Einstellung „Logo (öffentliche HTTPS-Adresse)“ (`wallet_google_logo_url`, nur `https://`), sonst dem Logo des E-Mail-Layouts, sonst dem Website-Icon; ohne HTTPS-Quelle bleibt das Feld leer. Google lädt das Bild selbst von dieser Adresse.

### Google Wallet

1. In der Google Pay & Wallet Console einen Aussteller (Issuer) anlegen, die **Issuer-ID** notieren.
2. In Google Cloud ein Servicekonto mit Zugriff auf die Wallet API anlegen, einen JSON-Schlüssel erzeugen und das Servicekonto in der Wallet Console als Nutzer hinzufügen.
3. `define( 'WPCAP_GOOGLE_WALLET_SERVICE_ACCOUNT', '/pfad/service-account.json' );` (Pfad oder JSON-Inhalt), Issuer-ID eintragen, „Google Wallet aktiv“ setzen.

Neue Klassen stehen bei Google zunächst auf `UNDER_REVIEW`; für den Livebetrieb muss der Aussteller freigeschaltet sein.

**Stabile IDs bei Domainwechsel (A475):** Klassen- und Objekt-IDs haben die Form `{issuer}.wpcap_{site}_o{termin}`
bzw. `{issuer}.wpcap_{site}_t{ticket}_g{generation}`. Der Site-Teil wird beim ersten Gebrauch festgelegt und in der
Option `wpcap_wallet_google_site_key` gespeichert (bis dahin: Hash der Startseiten-URL; bestehende Installationen
übernehmen den Schlüssel ihres zuletzt ausgestellten Passes). Ein späterer Umzug auf eine andere Domain ändert die
IDs nicht mehr – gespeicherte Pässe erhalten weiter Datum, Ort, Absage und Widerruf. Aktualisierungen verwenden
zudem die beim Ausstellen gespeicherten IDs (`wpcap_wallet_passes.serial_number`/`provider_ref`). Antwortet die
Wallet-API mit 404 (Klasse/Objekt unbekannt – noch nicht gespeichert oder unter anderer ID), steht das als
`google_not_found` im Protokoll der Wallet-Seite statt still als Erfolg zu gelten. Nach einem Domainwechsel muss
nur `origins` im Speichern-Link passen; das nimmt das Plugin immer aus der aktuellen Startseite.

**Speichern-Link (A583):** Die Mail enthält keinen Google-JWT mehr, sondern einen kurzen, signierten Link des Plugins (`/wp-json/pass-captain/v1/wallet/google/save?t={ticket}&sig=…`, HMAC über Ticket und aktuelle Pass-Generation – nach einer Code-Erneuerung ungültig). Erst beim Klick legt das Plugin Klasse und Objekt über die Wallet-API an (`POST`, bei 409 `PATCH` auf den aktuellen Stand) und leitet mit `302` auf `https://pay.google.com/gp/v/save/{jwt}` weiter; der JWT enthält dann nur noch die Objekt-IDs (gemessen rund 720 Zeichen für ein Ticket und rund 1.470 für 8 Tickets, statt über 1.800 für ein einzelnes vollständiges Objekt). Daten gehen so erst auf Klick der Kundin an Google. Ist die API nicht erreichbar, bekommt ein einzelnes Ticket als Rückfall den vollständigen JWT; für mehrere Tickets erscheint ein Hinweis (503), es später erneut zu versuchen.

**Nur gespeicherte Objekte werden aktualisiert (A566):** Mit dem Klick auf den Speichern-Link merkt sich das Plugin, dass das Objekt bei Google existiert (`wpcap_wallet_passes.remote_at`, Schema 3.10.21). Vorher sendet keine Aktualisierung (Terminänderung, Namenskorrektur, Widerruf, Code-Erneuerung) Ticketdaten an Google, und auch die Klasse eines Termins wird erst aktualisiert, wenn dort jemand ein Ticket gespeichert hat. Antwortet Google auf eine Aktualisierung mit 404 (Objekt gelöscht), legt das Plugin es **nicht** neu an. Wird ein gespeichertes Ticket ungültig (Widerruf, Erstattung, Absage, Datenlöschung), ersetzt das Plugin das Objekt (`PUT`) durch eines mit `state` `INACTIVE` **ohne** Barcode, Inhabername und Platz; ältere Generationen nach einer Code-Erneuerung ebenso. Leert der Aufbewahrungslauf die Teilnehmernamen (`wpcap_privacy_attendees_cleared`) oder wird ein Name entfernt, wird `ticketHolderName` im gespeicherten Objekt geleert. Bei der Datenschutz-Löschung einer Bestellung (`wpcap_privacy_order_anonymized`) werden alle ihre Pässe abgeglichen. Google-Pässe aus der Zeit vor Schema 3.10.21 gelten beim Upgrade als möglicherweise gespeichert und werden weiter aktualisiert (aber nie neu angelegt).

## Was im Pass steht

| | Apple (`pass.json`) | Google |
|---|---|---|
| Kennung | `serialNumber` = öffentliche Ticket-ID | Objekt `{issuer}.wpcap_{site}_t{ticket}_g{generation}`, Klasse `{issuer}.wpcap_{site}_o{occurrence}` |
| Barcode | QR (`PKBarcodeFormatQR`), Inhalt = Ticketcode | `QR_CODE`, Inhalt = Ticketcode |
| Felder | Veranstaltung, Datum/Uhrzeit in der Zeitzone des Termins (`ignoresTimeZone`), Einlass (falls gesetzt), Ort, Ticketkategorie, Platz, Teilnehmername; Ablauf 12 Stunden nach dem Ende | Eventname, Termin mit Ende und Einlass (`dateTime.start/end/doorsOpen`, Klasse), Ort, Ticketart, Platz, Inhaber |
| Updates | `webServiceURL` + `authenticationToken`, APNs-Push | REST-API (`PATCH`/`POST`) |
| Sprache | Sprache der Bestellung (A474) | Objekt (Ticketart, Platz): Sprache der Bestellung; Klasse (gilt für alle Käufer:innen eines Termins): Eventname und Ort in der Website-Sprache, Absage-Hinweis als `localizedHeader`/`localizedBody` in der Website-Sprache mit `translatedValues` für jede mitgelieferte Sprache (Filter `wpcap_wallet_google_locales`); Sprachcodes nach BCP 47 (`en-US`), A518 |

### Filter

- `wpcap_ticket_seat_label` (`string $label = '', int $ticket_id, array $ticket`) – Platz-/Bereichsbezeichnung für ein Ticket, z. B. „Reihe 3, Platz 7“. Wird vom Wallet-Modul definiert; ein Sitzplan-Modul kann ihn implementieren. Leer = kein Platzfeld.
- `wpcap_wallet_apple_locations` (`array $locations, array $ticket`) – optionale Geo-Relevanz (`latitude`, `longitude`, `relevantText`; max. 10).
- `wpcap_wallet_apple_pass_json`, `wpcap_wallet_google_class`, `wpcap_wallet_google_object` – letzte Anpassung der Payloads.
- `wpcap_wallet_apple_images` – Bilder des Passes (`name => PNG-Bytes`).
- `wpcap_wallet_apns_client` – eigene `PassCaptain\WalletPasses\ApnsClient`-Instanz (z. B. für Tests oder Proxy).

## Speicherung des Ticketcodes (Abwägung)

Der Kern speichert vom Ticketcode nur den SHA-256-Hash; im Klartext existiert er nur beim Versand der Ticketmail (`wpcap_ticket_mail`). Ein Wallet-Pass muss aber später neu gebaut werden können (Apple fragt nach einem Push den aktuellen Pass ab; gespeicherte Google-Objekte werden per API aktualisiert).

Das Modul speichert deshalb pro Ticket in `wpcap_wallet_state` den **Ticketcode und das Apple-Authentifizierungstoken verschlüsselt** (`sodium_crypto_secretbox`, XSalsa20-Poly1305). Der Schlüssel wird per HMAC aus `WPCAP_WALLET_ENCRYPTION_KEY` (falls in `wp-config.php` definiert, empfohlen) oder sonst aus `wp_salt( 'auth' )` abgeleitet. Für die Prüfung von Geräteanfragen wird nur der Hash des Tokens verwendet.

Konsequenzen:

- Wer Datenbank **und** Schlüssel (wp-config.php) besitzt, kann die Codes von Tickets mit Wallet-Pass entschlüsseln. Mit nur einem Datenbank-Dump ist das nicht möglich. Ohne Wallet bleibt der Kern bei „nur Hash“.
- Werden die WordPress-Salts bzw. `WPCAP_WALLET_ENCRYPTION_KEY` geändert, lassen sich gespeicherte Codes nicht mehr öffnen (A584). „Nicht entschlüsselbar“ heißt dabei **nicht** „ungültig“: Geräte erhalten beim Abruf `304 Not Modified` und behalten ihren letzten gültigen Pass, Google-Objekte werden ohne `state`/`barcode` gepatcht (bleiben also aktiv mit Code) und fehlende Google-Objekte werden nicht ohne Code angelegt; der Download-Link antwortet mit 503 und Hinweis. Widerrufene, erstattete oder abgesagte Tickets werden weiterhin ungültig. Das Modul merkt sich einen Fingerabdruck des Schlüssels (Option `wpcap_wallet_key_check`); ändert er sich, meldet der Site-Health-Test „Pass Captain Wallet“ einen kritischen Befund und Administrator:innen sehen einen Hinweis mit der Abhilfe (bisherigen Schlüssel als `WPCAP_WALLET_ENCRYPTION_KEY` wiederherstellen oder Tickets erneut senden). Solange der Schlüssel nur aus den Salts abgeleitet wird, empfiehlt Site Health (und die Wallet-Seite) eine eigene, stabile Konstante `WPCAP_WALLET_ENCRYPTION_KEY`. Ein bereits versendeter Apple-Download-Link ist mit dem Schlüssel signiert und wird nach einer Schlüsseländerung ungültig.
- Der fertige Pass wird nicht gespeichert, sondern bei Bedarf aus aktuellen Daten neu gebaut und signiert.
- Der Google-Speichern-Link (JWT) und der Apple-Download-Link enthalten bzw. liefern den Code – sie stehen nur in der Mail, die den Code ohnehin enthält. Wurde das Google-Objekt vorher per REST angelegt (Job `wallet_issue` bzw. `wallet_sync`, Spalte `wpcap_wallet_passes.synced_at`), enthält der Speichern-Link nur noch die Objekt-ID (Skinny JWT, wenige hundert Zeichen statt ≈ 2,3 KB). Der Einzel-Link in Mails mit einem Ticket bleibt das vollständige JWT, weil das Objekt zu diesem Zeitpunkt noch nicht angelegt ist und der Versand keinen zusätzlichen REST-Aufruf abwarten soll. Der Download-Link ist mit einem HMAC über Seriennummer und aktuelle Token-Generation signiert und wird bei einer Code-Erneuerung ungültig.
- Der Google-Speichern-Link und der Apple-Download-Link liefern den Code – sie stehen nur in der Mail, die den Code ohnehin enthält. Der Download-Link ist mit einem HMAC über Seriennummer und aktuelle Token-Generation signiert und wird bei einer Code-Erneuerung ungültig. Signiert wird mit einem eigenen, aus derselben Basis abgeleiteten Link-Schlüssel (`Store::link_key()`), nicht mit dem Verschlüsselungsschlüssel (A648); vor A648 versendete Links (mit dem Verschlüsselungsschlüssel signiert) werden weiterhin angenommen.
- Geräteregistrierungen ändern das Push-Token nur für die Seriennummer, für die sich das Gerät authentifiziert hat, nicht für alle Pässe der Geräte-ID (A648). Binäre Antworten (`.pkpass`, `.pkpasses`, Google-Weiterleitung) sind eigene `RawResponse`-Objekte; nur sie werden über `rest_pre_serve_request` roh ausgegeben, Header ohne Zeilenumbrüche.

## Aktualisierungen

| Auslöser | Hook | Wirkung |
|---|---|---|
| Ticket widerrufen | `wpcap_ticket_revoked` | Apple: Pass `voided`, ohne Barcode; Google (nur gespeicherte Objekte): Objekt ersetzt, `INACTIVE`, ohne Barcode, Name und Platz |
| Termin verschoben | `wpcap_occurrence_rescheduled` | neues Datum im Pass; Google-Klasse `dateTime` aktualisiert |
| Ort, Ende, Einlass, Status eines Termins geändert (A559) | `wpcap_occurrence_changed` | Pass und Google-Klasse (Ort, `dateTime`) neu; Apple zeigt „Neuer Ort“/„Neuer Einlass“ als Änderungshinweis |
| Eventname geändert (A582) | `wpcap_event_updated` | alle Pässe des Events und die Google-Klassen seiner Termine |
| Ticketartname geändert (A582) | `wpcap_ticket_type_updated` | Pässe dieser Ticketart (Apple „Ticket“, Google `ticketType`) |
| Teilnehmername korrigiert, gleiche Person (A582) | `wpcap_record_corrected` (Ticket-Admin), `wpcap_ticket_attendee_updated` (Bestellportal) | neuer Name im Pass, Code und Pass-Generation bleiben |
| Termin abgesagt | `wpcap_occurrence_cancelled` | Pass `voided` mit Hinweis „abgesagt“ |
| Bestellung storniert / erstattet | `wpcap_order_cancelled`, `wpcap_refund_completed` | Abgleich aller Tickets der Bestellung |
| Ticketcode erneuert | siehe unten | neue Pass-Generation |
| Ticket umgetauscht (A490) | `wpcap_ticket_revoked` (altes Ticket), `wpcap_ticket_code_issued` (neues Ticket) | alter Pass ungültig; neues Ticket bekommt Pässe, die Umtauschmail die Wallet-Links |

Jede Änderung wird über einen Fingerabdruck der passrelevanten Daten erkannt (keine Pushes ohne Änderung). Hooks wie `wpcap_ticket_revoked` feuern pro Ticket (z. B. hundertfach bei einer Terminabsage); das Modul sammelt die betroffenen Tickets und Termine deshalb nur ein und verarbeitet sie **einmal am Ende des Requests** (`shutdown`). Dabei wird immer zuerst ein Job `wallet_sync` in `PassCaptain\Jobs` angelegt (Wiederholung mit Backoff), damit ein Timeout keine Aktualisierung verliert; bis zu 20 Tickets werden danach sofort verarbeitet (APNs-Push an alle registrierten Geräte, Google-`PATCH` bzw. `PUT` nur für Objekte, die die Kundin gespeichert hat; fehlt ein Objekt, wird es nicht angelegt – der Speichern-Link legt beim Klick ohnehin den aktuellen Stand an, A566) und der Job bei Erfolg abgeschlossen. Bei verschobenen oder abgesagten Terminen wird die Google-Klasse (Datum, Ort, Hinweis „Abgesagt“) immer aktualisiert, auch wenn die Tickets schon vorher über `wpcap_ticket_revoked` abgeglichen wurden. APNs-Antwort 410 entfernt die Geräte-Registrierung.

**Große Events (R3-03):** Ändert sich ein Event, ein Termin oder eine Ticketart mit mehr als 20 Wallet-Tickets (Filter `wpcap_wallet_scope_inline_limit`), werden die Pässe nicht mehr in der Admin-Anfrage neu berechnet. Die Anfrage merkt sich nur die Änderung und legt am Ende einen Job `wallet_scope_sync` an (eine Abfrage für die Ticketzahl, eine für den Job). Wartet für dasselbe Event bzw. denselben Termin oder dieselbe Ticketart schon ein solcher Job, kommt kein zweiter dazu; er liest beim Start ohnehin den neuesten Stand. Der Job gleicht die Tickets in Stapeln von höchstens 200 innerhalb des Zeitbudgets der Job-Queue ab, reiht die Pushes der geänderten Pässe als `wallet_sync`-Jobs ein und stellt den Rest als Folgejob ein. Weil nur ein neuer Fingerabdruck einen Push auslöst, bekommt jeder Pass je Änderungsschub genau einen Push, auch wenn ein Abgleich doppelt läuft.

**Teilerfolge und Ratenlimits (A422):** Das Ergebnis wird je Pass und je Google-Klasse festgehalten. Schlägt ein Teil fehl, wird der Lauf trotzdem abgeschlossen und nur der fehlgeschlagene Teil als neuer Job `wallet_sync` (Feld `retry`) eingereiht – fällig nach 1, 2, 4 … Minuten (höchstens 1 Stunde); bereits aktualisierte Pässe werden nicht noch einmal gesendet. Antwortet Google oder APNs mit 429, gehen in diesem Lauf keine weiteren Anfragen an diesen Anbieter; der Rest wartet mindestens die gemeldete `Retry-After`-Zeit (60 s bis 1 h, APNs 60 s). Nach 10 Folgejobs wird der Rest aufgegeben. Beides steht im Protokoll der Wallet-Seite (`rate_limited`, `sync_gave_up`).

Jede Änderung wird über einen Fingerabdruck der passrelevanten Daten erkannt (keine Pushes ohne Änderung); bei aktivem signiertem QR gehört die ID des aktiven Signaturschlüssels dazu. Wird der Schlüssel **widerrufen** (`SignedQr::rotate( true )`, Hook `wp_pass_captain_qr_key_rotated_v1`), landen alle aktiven Pässe kommender Termine in `wallet_sync`-Jobs (je 200 Tickets) und erhalten einen neuen, mit dem neuen Schlüssel signierten Barcode. Pass-Texte (Apple-Beschriftungen, Google-`language`) folgen der Sprache der Bestellung. Hooks wie `wpcap_ticket_revoked` feuern pro Ticket (z. B. hundertfach bei einer Terminabsage); das Modul sammelt die betroffenen Tickets und Termine deshalb nur ein und verarbeitet sie **einmal am Ende des Requests** (`shutdown`). Dabei wird immer zuerst ein Job `wallet_sync` in `PassCaptain\Jobs` angelegt (Wiederholung mit Backoff), damit ein Timeout keine Aktualisierung verliert; bis zu 20 Tickets werden danach sofort verarbeitet (APNs-Push an alle registrierten Geräte, Google-`PATCH`; fehlt das Google-Objekt noch, werden Klasse und Objekt per `POST` angelegt, damit ein später benutzter Speichern-Link nicht den alten Stand anlegt) und der Job bei Erfolg abgeschlossen. Bei verschobenen oder abgesagten Terminen wird die Google-Klasse (Datum, Ort, Hinweis „Abgesagt“) immer aktualisiert, auch wenn die Tickets schon vorher über `wpcap_ticket_revoked` abgeglichen wurden. APNs-Antwort 410 entfernt die Geräte-Registrierung. Alle Pushes eines Laufs nutzen eine HTTP/2-Verbindung (ein cURL-Handle je Lauf); ein Lauf endet nach dem Zeitbudget der Job-Queue und stellt die restlichen Tickets als neuen Job ein. APNs-Antwort 403 (Zertifikat/Pass Type ID abgelehnt) ist ein Konfigurationsfehler: kein Wiederholen, Eintrag im Systemstatus. Läuft das Pass- oder WWDR-Zertifikat in weniger als 30 Tagen ab, warnt der Systemstatus (abgelaufen: Fehler).

### Ticketcode-Erneuerung (erneuter Versand, Übertragung, Teilnehmerzuweisung, Neudruck)

Der Kern feuert `wpcap_ticket_code_rotated( $ticket_id, $code, $reason )` (`resend`, `transfer`, `assign`, `print`, `pos_print`) und ergänzt die zugehörigen Mails über den Filter `wpcap_ticket_code_mail_section( $text, $ticket_id )`. Das Modul legt dann eine neue **Pass-Generation** an und hängt „Zu Apple Wallet hinzufügen“ (Download-Link) / „In Google Wallet speichern“ an die Mail an. Bei `print`/`pos_print` (Stapeldruck, Kasse) wird nichts inline signiert: der Code wird gespeichert, Geräte erhalten den Push, und die neue Generation entsteht im Job `wallet_issue`. Mehrfacher Aufruf mit demselben Code ist wirkungslos.

Eine neue Generation bedeutet: neues Apple-Authentifizierungstoken (die Seriennummer bleibt), neues Google-Objekt. Geräte mit dem alten Token erhalten per Push einen ungültigen (`voided`) Pass ohne Code und ohne personenbezogene Felder des neuen Inhabers (Name, Platz); das alte Google-Objekt wird `INACTIVE`. Fehlt es bei Google (die Kundin hat einen älteren Speichern-Link – z. B. den Rückfall-JWT mit vollständigem Objekt – geöffnet, aber nie abgeschlossen), wird es beim Widerruf als leeres `INACTIVE`-Objekt ohne Barcode und Personendaten angelegt; ein später geöffneter alter Link zeigt dann den ungültigen Pass statt einen aktiven mit dem alten Code anzulegen (A619). Dasselbe gilt für ungültige Tickets (widerrufen, erstattet); gültige Objekte werden weiterhin nie neu angelegt (A566). So bekommt bei einer Übertragung der bisherige Inhaber nie den neuen Code oder die Daten des neuen Inhabers – auch bei einem erneuten Versand an dieselbe Person muss der Pass aus der neuen Mail neu hinzugefügt werden (bewusst konservativ).

Wird ein Code erneuert, ohne dass das Modul ihn sieht, passt der gespeicherte Code nicht mehr zum Ticket-Hash; der Pass wird dann als ungültig ausgeliefert, nie mit einem falschen Code.

## PassKit-Webservice

Basis: `https://example.com/wp-json/pass-captain/v1/wallet/apple` (= `webServiceURL`). Geräte authentifizieren sich mit `Authorization: ApplePass <authenticationToken>`; Tokens sind zufällig (40 Hex-Zeichen) pro Pass-Generation und werden als SHA-256 gespeichert.

| Methode | Pfad | Antwort |
|---|---|---|
| POST | `/v1/devices/{deviceLibraryIdentifier}/registrations/{passTypeIdentifier}/{serialNumber}` (Body `{"pushToken": "…"}`) | 201 neu, 200 vorhanden, 401, 429 |
| DELETE | gleicher Pfad | 200, 401, 429 |
| GET | `/v1/devices/{deviceLibraryIdentifier}/registrations/{passTypeIdentifier}?passesUpdatedSince=tag` | 200 `{serialNumbers, lastUpdated}`, 204, 404 (unbekanntes Gerät), 429 |
| GET | `/v1/passes/{passTypeIdentifier}/{serialNumber}` | 200 `.pkpass` mit `Last-Modified` und `ETag`, 304 bei passendem `If-None-Match` bzw. `If-Modified-Since`, 401, 429 |
| POST | `/v1/log` | 200; ohne Authentifizierung (Apple-Vorgabe), daher eigener kleiner Puffer (10 Einträge, max. 3 Zeilen je Aufruf, 5 Aufrufe/Stunde je Client, 30/Stunde gesamt), getrennt vom Server-Protokoll, Tokens entfernt |
| GET | `/download/{serialNumber}?sig=…` | Download-Link aus der Mail |
| GET | `/bundle?o={bestellung}&p={paket}&sig=…` | A580: „Alle zu Apple Wallet hinzufügen“ – bis zu 10 Pässe der Bestellung als `application/vnd.apple.pkpasses` (iOS 15+) |
| GET | `/wp-json/pass-captain/v1/wallet/google/save?t=…&sig=…` bzw. `?o=…&p=…&sig=…` | A583: kurzer Google-Speichern-Link (ein Ticket bzw. ein Paket von bis zu 8 Tickets der Bestellung), 302 zu Google |

**„Alle hinzufügen“ (A580):** Ab mehr als 10 Tickets (Filter `wpcap_wallet_mail_inline_limit`) hängt die Ticketmail keine `.pkpass` je Ticket mehr an und listet keine Links je Ticket, sondern je Paket einen Apple- und einen Google-Link („Tickets 1–10 zu Apple Wallet hinzufügen“). Codes und Pass-Zeilen werden trotzdem für jedes Ticket gespeichert; die Pässe werden beim Abruf gebaut. Ein Paket umfasst die gültigen Tickets, die noch bei der Käuferin liegen (nicht übertragen, Code nicht an eine andere Adresse gegangen – wie beim PDF im Bestellportal; eine Teilnehmer-E-Mail aus dem Checkout allein zählt nicht, A581). Die Signatur hängt am Zugangstoken der Bestellung: ein neuer Bestelllink macht auch diese Links ungültig.

**Ratenlimits (A461):** Ein Limit wird immer mit HTTP 429 und `Retry-After` (Sekunden bis zum Ende des Zeitfensters) beantwortet, nie mit 401 oder 404 – ein 401 hält das Gerät für einen ungültigen Pass, ein 404 die Käuferin für einen falschen Link. Gezählt wird je Seriennummer (authentifizierte Geräteanfragen, Standard 120/Minute), je Geräte-ID (Seriennummernliste, 120/Minute) und je Client-Adresse nur für Fehlversuche (falscher Token, unbekannte Seriennummer oder Geräte-ID; 60/Minute) – viele Telefone hinter einer Veranstaltungs- oder Mobilfunk-NAT teilen sich so kein Budget. Download- und Paket-Links zählen je Client (60/Minute), Google-Speichern-Links ebenso (30/Minute). Alle Werte über den Filter `wpcap_wallet_rate_limits`.

Google: Das OAuth-Zugriffstoken (JWT-Bearer-Grant mit dem Dienstkonto) wird bis kurz vor Ablauf zwischengespeichert, gebunden an das Dienstkonto (Transient `wpcap_wallet_google_token_{Hash aus client_email, token_uri und privatem Schlüssel}`, A423): Nach dem Hochladen eines anderen Dienstkontos wird nie das Token des vorigen verwendet. Antwortet die Wallet-API mit 401 oder 403, wird das Token verworfen und beim nächsten Aufruf neu angefordert.

APNs: HTTP/2-POST an `https://api.push.apple.com/3/device/{pushToken}` (Sandbox einstellbar) mit dem Pass-Type-ID-Zertifikat als Client-Zertifikat, `apns-topic` = Pass Type ID, Payload `{}`. Benötigt cURL mit HTTP/2.
APNs: HTTP/2-POST an `https://api.push.apple.com/3/device/{pushToken}` (Sandbox einstellbar) mit dem Pass-Type-ID-Zertifikat als Client-Zertifikat, `apns-topic` = Pass Type ID, Payload `{}`. Benötigt cURL mit HTTP/2. Die WordPress-HTTP-Einstellungen gelten auch hier: Mit `WP_HTTP_BLOCK_EXTERNAL` wird nur gepusht, wenn der APNs-Host in `WP_ACCESSIBLE_HOSTS` steht; ein mit `WP_PROXY_HOST`/`WP_PROXY_PORT` (optional `WP_PROXY_USERNAME`/`WP_PROXY_PASSWORD`, `WP_PROXY_BYPASS_HOSTS`) konfigurierter Proxy wird als CONNECT-Tunnel verwendet (das Client-Zertifikat bleibt Ende-zu-Ende).

Update-Tags (für `passesUpdatedSince`, `Last-Modified`, `ETag`) liegen bei jeder Änderung in einer späteren vollen Sekunde als der vorherige Tag; eine Änderung in derselben Sekunde wie der letzte Abruf wird daher nie per 304 verschluckt.

## Wallet-Buttons im Bestellportal

Ist das Modul aktiv und mindestens ein Anbieter eingerichtet, zeigt das Bestellportal einer bezahlten Bestellung
den Abschnitt „Wallet-Pässe deiner Tickets“ (Filter `wpcap_order_portal_sections`, `Service::portal_section()`):
je Ticket „Zu Apple Wallet hinzufügen“ und/oder „In Google Wallet speichern“ – dieselben signierten Links wie auf
der Ticketseite (`Service::ticket_links()`). Aufgeführt werden nur Tickets, die die Käufer:in noch hält (gültig, nie
übertragen, aktueller Code bei der Käufer:in – dieselbe Regel wie bei den „alle hinzufügen“-Links) und für die ein
Pass existiert; ohne Pässe erscheint der Abschnitt nicht. Übertragene, zugewiesene oder im Admin per „Inhaber
ändern“ weitergegebene Tickets bekommen ihre Pässe nur mit der Mail an die neue Person.

## Bestehende Tickets

Wird Wallet erst nach dem Verkauf eingeschaltet, erzeugt die Schaltfläche **„Pässe für bestehende Tickets erzeugen“** auf der Wallet-Seite (admin-post `wpcap_wallet_backfill`, Recht `manage_options`, Audit `wallet_backfill_started`) die Pässe gültiger Tickets kommender, nicht abgesagter Termine mit ihrem **bisherigen Code** (verschlüsselte Kopie aus `TicketCodes`, A586): Es entsteht kein neuer Code, gedruckte und versendete Tickets bleiben gültig, und es geht keine E-Mail an Käufer. Die Pässe erscheinen im Bestellportal (Wallet-Buttons je Ticket). Je Durchlauf 200 Tickets (`Service::BACKFILL_BATCH`), der Rest folgt als Job `wallet_backfill`; die Pass-Zeilen entstehen wie beim Stapeldruck über den Job `wallet_issue`. Tickets, deren gespeicherter Code nicht lesbar ist (anderer Schlüssel), werden übersprungen; Tickets ohne gespeicherten Code zählt die Seite und verweist auf „Tickets erneut senden“. Test: `tests/integration/modules/zz_p5_wallet_backfill.php`.

## Nicht enthalten / offen

- Tickets, die vor Aktivierung des Moduls ausgestellt wurden, ohne gespeicherten Code (vor Schema 3.10.17 oder mit `wpcap_store_ticket_codes` = false) erhalten erst nach einer Code-Erneuerung (z. B. „Tickets erneut senden“) einen Pass. Tickets mit gespeichertem Code: siehe „Bestehende Tickets“.
- Check-in ändert den Pass nicht.
- Google-Speichern-Links: siehe oben (A583) – der vollständige JWT („fat JWT“) wird nur noch als Rückfall für ein einzelnes Ticket erzeugt, wenn die Wallet-API beim Klick nicht erreichbar ist.
