# IT-Tabelander

Website (One-Pager, Design A) mit FastAPI-Backend, MongoDB und Online-Admin;
Kunden, Anfragen, Firmendaten und Rechtstexte liegen in Dolibarr. In
Produktion liefert FastAPI die Website, den Admin unter `/admin` und `/api`
über **einen einzigen internen Port** aus.

## Schnellstart – ein Befehl

Empfohlen ist Ubuntu 24.04 LTS. Nötig ist Python 3.11 bis 3.14 (Pillow 13
läuft nicht mehr auf 3.10; Ubuntu 22.04 bringt nur 3.10 mit). Im
Projektverzeichnis genügt:

```bash
cd /var/www/IT-Tabelander
./start.sh
```

`start.sh` erledigt automatisch:

1. fehlende Ubuntu-Grundpakete installieren;
2. Node.js 24 LTS und Yarn 1.22.22 installieren;
3. MongoDB 8.0 Community installieren, aktivieren und starten, wenn eine lokale
   MongoDB konfiguriert ist;
4. `backend/.env` mit sicheren Zufallswerten anlegen;
5. Python-venv erstellen/reparieren und Runtime-Pakete installieren;
6. Website samt Admin (`web/`) exakt aus `web/yarn.lock` installieren und
   bauen;
7. den bestehenden App-Prozess sauber neu starten;
8. MongoDB, API und Website per Healthcheck prüfen.

Für Systempakete sind `root`-Rechte oder `sudo` erforderlich. Bereits korrekt
installierte Komponenten werden nicht erneut installiert. Ein mit `Ctrl-C`
abgebrochener Lauf kann einfach mit `./start.sh` fortgesetzt werden.

Beim ersten Start werden einmalig sichere Admin-Zugangsdaten ausgegeben. Danach
unter `/admin` anmelden und E-Mail/Passwort unter **Technik → Dein Zugang**
ändern.

## Reverse Proxy

Wenn der Reverse Proxy auf einem anderen Gerät oder in einem Container läuft,
ist das einzige Proxy-Ziel die LAN-IP dieses Servers mit Port `8001`, zum
Beispiel:

```text
http://192.168.2.123:8001
```

`start.sh` erkennt die Server-IP und zeigt das konkrete Ziel am Ende an. Das
Backend bindet standardmäßig an `0.0.0.0`, damit diese LAN-Verbindung möglich
ist. `0.0.0.0` wird niemals in den Reverse Proxy eingetragen. Läuft Apache oder
Nginx direkt auf demselben Server, kann dort weiterhin `127.0.0.1:8001`
verwendet werden.

Website, Admin und API laufen gemeinsam dort:

```text
/                 Website
/admin            Online-Admin
/api/*            Backend-API
/api/health       Healthcheck
/robots.txt       dynamisch
/sitemap.xml      dynamisch
```

### Apache

Benötigte Module einmalig aktivieren:

```bash
sudo a2enmod proxy proxy_http headers ssl
```

Im HTTPS-VHost:

```apache
ProxyPreserveHost On
RequestHeader set X-Forwarded-Proto "https"

ProxyPass        / http://127.0.0.1:8001/
ProxyPassReverse / http://127.0.0.1:8001/
```

Danach:

```bash
sudo apachectl configtest
sudo systemctl reload apache2
```

### Nginx

```nginx
location / {
    # Fotos aus dem Kundenbereich: bis 15 MB je Datei
    client_max_body_size 16m;
    proxy_pass http://127.0.0.1:8001;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}
```

HTTPS ist für den Admin-Login erforderlich, weil die Auth-Cookies absichtlich
nur sicher über HTTPS übertragen werden.

## Start, Stop und Updates

```bash
./start.sh                 # installieren/bauen und aktuellen Stand starten
./stop.sh                  # nur IT-Tabelander stoppen; MongoDB bleibt aktiv
./stop.sh --disable        # stoppen und Autostart abschalten (Wartung)
./update.sh                # git pull, vorbereiten, sauber neu starten
./start.sh --refresh       # Dependencies und Build vollständig erneuern
./start.sh --reset-admin   # neues Admin-Passwort erzeugen
```

Auf einem Server mit systemd richtet `start.sh` beim ersten Start den Dienst
`it-tabelander` ein. Die Website startet dann nach einem Server-Neustart von
selbst und nach einem Absturz nach drei Sekunden neu. `./stop.sh` stoppt sie
bis zum nächsten `./start.sh` oder Neustart des Servers; `./stop.sh --disable`
schaltet zusätzlich den Autostart ab. Zustand und Meldungen:

```bash
sudo systemctl status it-tabelander
tail -f logs/backend.log
```

Wer keinen Dienst möchte, setzt `USE_SYSTEMD="0"` in `deploy.config.local`;
dann läuft die App wie früher als Hintergrundprozess ohne Autostart.

### Was der Server ausliefert

- `/` die Website: ein One-Pager, fertig vorgerendert. Rechtliches unter
  `/rechtliches/impressum`, `/datenschutz` und `/nutzungsbedingungen`.
- `/admin` die Verwaltung (Teil derselben App, nur bei Bedarf geladen).
- **Alte Adressen leiten weiter** (dauerhaft, 301): z. B. `/impressum` →
  `/rechtliches/impressum`, `/pc-reparatur` → `/leistungen/pc-reparatur`
  (öffnet den passenden Tab), `/kontakt` und `/anfrage` → Kontaktbereich.
  Alte Links und Google-Einträge führen so an die richtige Stelle.
- Unbekannte Adressen bekommen eine echte „Seite nicht gefunden“ (404).
- Für Google und Link-Vorschauen setzt der Server beim Ausliefern die
  öffentliche Adresse, das Vorschaubild und die Firmendaten samt
  Öffnungszeiten (aus Dolibarr) ein. Die Sitemap nennt nur die neuen Adressen.
- Die Website lädt nichts von fremden Servern; eine strenge Sicherheitsregel
  (Content-Security-Policy) erlaubt nur Dateien vom eigenen Server. Google
  Analytics gibt es auf der neuen Seite nicht mehr – ohne Tracking braucht sie
  auch kein Cookie-Banner.
- Der Mailversand prüft das Zertifikat des Mailservers streng; ein selbst
  signiertes Zertifikat gilt nur, wenn ein Super-Admin genau seinem
  Fingerabdruck vertraut hat (siehe „E-Mail-Versand der Website einrichten“).

`update.sh` lädt ausschließlich Fast-Forward-Updates und merkt sich vorher den
laufenden Stand. Dependencies und ein neuer Frontend-Build werden vor dem
Stoppen vorbereitet (Website und Admin gemeinsam); schlägt das fehl, bleibt die Website unangetastet und der
Code auf der Platte geht auf den laufenden Stand zurück. Scheitert der Start
des neuen Stands, gehen Code, Python-Pakete und Frontend-Build komplett zurück
und der vorherige Stand wird wieder gestartet. Am Ende steht immer, welcher
Stand läuft.

Wer Systempakete bewusst selbst verwaltet, kann verwenden:

```bash
./start.sh --no-system-install
```

## Was wird wo eingestellt?

### Online im Admin unter `/admin`

Jedes Thema steht an genau einer Stelle:

| Bereich | Was du dort pflegst |
|---|---|
| **Übersicht** | was wartet, was neu ist, was noch fehlt (z. B. E-Mail-Versand); bei jeder neuen Anfrage **Etikett** für das Gerät |
| **Texte** | „Über mich“: Text, Qualifikationen, Foto |
| **Leistungen** | die Tabs der Website: Name, Überschrift, Text, Stichpunkte, Bild, Reihenfolge, sichtbar; Vorschau je Leistung |
| **Website-Kosten** | Preisspannen des Kosten-Schätzers „Was kostet meine Website?“: Art, Seiten, Funktionen, Wartung; Häkchen „Preise geprüft“ und ein/aus |
| **Galerie** | Fotos deiner Arbeiten, auch direkt mit der Handy-Kamera: Titel, Bereich, Reihenfolge, sichtbar |
| **Bewertungen** | Bewertungen eintragen, wie Kunden sie geschrieben haben (Google mit Link, persönlich, E-Mail); Bewertungen über den Link nach dem Auftrag **freigeben**; Bewertungsbitten mit **Jetzt prüfen** |
| **Dolibarr** | Verbindung (mit Test, zeigt die Version), Inhalte aus der Wissensbasis, Rechtstexte mit Prüfliste und Entwürfen, Themengruppen je Anfrageart, Warteschlange, Altdaten-Umzug |
| **Technik** | öffentliche Adresse, Einzugsgebiet, Titel und Beschreibung der Startseite für Google, Google-Profil, E-Mail-Versand mit **Test-Mail senden**, **Kundenbereich** ein/aus mit Bankverbindung für den QR-Code, dein Zugang |

Die Anmeldung verlängert sich im Hintergrund von selbst (bis zu 7 Tage).
Läuft sie doch ab, sagt der Admin das und öffnet nach dem neuen Anmelden
wieder dieselbe Seite. Formulare lassen sich erst speichern, wenn ihre Daten
geladen sind – so überschreibt ein Ladefehler nie etwas.

### Kosten-Schätzer „Was kostet meine Website?“

Besucher wählen Art der Website, Anzahl der Seiten, Funktionen und Wartung und
sehen sofort eine **unverbindliche** Preisspanne (einmalig und im Monat). Mit
**Daraus eine Anfrage machen** wird daraus eine Anfrage der Art „Website“: ein
Ticket in Dolibarr mit der Auswahl und der Spanne. Die Spanne rechnet der
Server mit den aktuellen Preisen nach, nie der Browser.

Gerechnet wird: Grundpreis der Art + jede Seite über die enthaltenen hinaus +
jede gewählte Funktion; die Wartung steht getrennt im Monat. Ausgeliefert wird
der Schätzer mit **Platzhalterwerten** und ausgeschaltet. Unter **Website-Kosten**
die echten Preise eintragen, **Die Preise sind geprüft** anhaken, einschalten,
speichern. Ohne das Häkchen lässt er sich nicht einschalten, und die Website
zeigt keinen Abschnitt und keinen Menüpunkt.

### Bewertungsbitte nach dem Auftrag

Im Anfrageformular kann der Kunde freiwillig Ja sagen: „Nach Abschluss darf
ich dich einmal per Mail um eine kurze Bewertung bitten.“ Ohne dieses Ja kommt
keine Mail – so will es das Gesetz für solche Mails (§ 174 TKG 2021). Das Ja
steht auch im Ticket in Dolibarr.

Schließt du das Ticket in Dolibarr, schickt die Website innerhalb von 30
Minuten **eine einzige** Mail an die E-Mail-Adresse im Ticket, mit einem
persönlichen Link (60 Tage gültig, für eine Bewertung). Wird das Ticket
abgebrochen, kommt keine Mail. Was der Kunde schreibt, landet unter
**Bewertungen** oben mit „Wartet auf deine Freigabe“; erst mit **Freigeben**
erscheint es auf der Website. Die Mail geht über den E-Mail-Versand der Website
(**Technik**). Unter **Bewertungen → Bewertungsbitten** siehst du, wie viele
warten, verschickt und beantwortet sind; **Jetzt prüfen** schickt sofort statt
erst beim nächsten 30-Minuten-Takt.

### Google-Bewertungen automatisch holen

Die Website kann neue Google-Bewertungen selbst holen, über die kostenlose
Google-Business-Profile-Schnittstelle. Google muss den Zugang einmal auf Antrag
freigeben. Ohne die Zugangswerte in `backend/.env` passiert nichts. Mit ihnen
holt die Website alle sechs Stunden die neuesten Bewertungen. Sie landen unter
**Bewertungen** mit „Wartet auf deine Freigabe“, erst **Freigeben** zeigt sie
auf der Website. Antrag und Einrichtung in fünf Schritten:
[docs/google-bewertungen.md](docs/google-bewertungen.md).

### Etikett für das Gerät

Unter **Übersicht → Neueste Anfragen** gibt es bei jeder Anfrage **Etikett**
(oder `/admin/etikett` und die Anfrage- oder Ticket-Nummer eingeben). Das
Etikett zeigt Nummer, Gerät (so, wie das Ticket in Dolibarr heißt), Datum und
einen QR-Code – der Kunde scannt ihn, meldet sich im Kundenbereich an und sieht
seine Anfrage (der Code enthält den alten Status-Link, siehe unten). Ein
Name steht bewusst nicht drauf, weil das Etikett sichtbar am Gerät klebt.
Drucken geht auf Etikettendrucker mit 62 × 29 mm (z. B. Brother DK-11209) oder
auf ein normales A4-Blatt zum Ausschneiden.

Firmendaten, Öffnungszeiten, Social-Media-Links, Impressum, Datenschutz,
Nutzungsbedingungen und FAQ stehen **nicht** mehr hier, sondern in Dolibarr
(siehe „Firmendaten, Rechtstexte und FAQ aus Dolibarr“).

Gespeicherte API-Keys werden vom Backend niemals wieder an den Browser
ausgegeben. Der Admin zeigt nur an, ob ein Key vorhanden ist. Ein neuer Wert
ersetzt den bisherigen Key; vorhandene Keys können dort auch entfernt werden.
Dolibarr-Basis-URL und -API-Key dürfen aus Sicherheitsgründen nur vom
`super_admin` geändert werden, ebenso Mailserver, Benutzername und Passwort
des E-Mail-Versands. Das Mail-Passwort ist wie die API-Keys ein reines
Schreibfeld.

### E-Mail-Versand der Website einrichten

Die Website schickt selbst nur wenige Mails: die Warnung an dich, wenn eine
Anfrage nicht in Dolibarr ankommt, die eine Bewertungsbitte nach einem
geschlossenen Ticket (nur mit dem Ja des Kunden) und aus dem Kundenbereich den
Anmelde-Link und die Bestätigung eines angenommenen Angebots. Dazu bekommst du
an die Warn-Adresse einen Hinweis, wenn ein Kunde im Kundenbereich auf eine
Anfrage antwortet oder sie schließt. Bestätigungen zu Anfragen verschickt
Dolibarr.

Die Mails an Kunden kommen als HTML mit Text-Alternative im selben Aussehen wie
die Mails des Dolibarr-Moduls IT-Tabelander PDF: weißes Blatt, Logo (vom
Modul-Endpunkt `maillogo.php` auf erp.tabelander.co.at, hell und dunkel),
orange Linie, Knopf zum Link, „Liebe Grüße“ mit Name und Firma, Fußzeile mit
Adresse, E-Mail, Web und Telefon; im Dunkelmodus des Mailprogramms dunkel.
Fußzeile und Grußformel stehen in `backend/app/mail_layout.py`. Warnungen an
dich bleiben reiner Text.

1. `/admin/technik` öffnen, Block **E-Mail-Versand der Website**.
2. Mailserver, Port und Verschlüsselung deines Mail-Anbieters eintragen (meist
   Port 587 mit STARTTLS), dazu Benutzername und Passwort des Postfachs.
3. Absender-Adresse (z. B. `office@tabelander.co.at`) und bei **Warnungen gehen
   an** die Adresse, die du täglich liest. Leer = die E-Mail der Super-Admins.
4. **Speichern**, dann **Test-Mail senden**. Kommt sie an, passt alles; sonst
   steht dort in Worten, was nicht stimmt (z. B. Passwort abgelehnt).

**Eigener Mailserver mit selbst signiertem Zertifikat** (z. B. Mailcow im
Heimnetz): Die Website prüft das Zertifikat sonst streng wie ein Mailprogramm
und lehnt es ab. Dann zeigt **Test-Mail senden** den **SHA-256-Fingerabdruck**
des Zertifikats, für wen und von wem es ausgestellt ist und wie lange es gilt.

1. Fingerabdruck auf dem Mailserver nachsehen und vergleichen, z. B.
   `openssl s_client -connect 192.168.2.106:587 -starttls smtp </dev/null 2>/dev/null | openssl x509 -noout -fingerprint -sha256`
   (bei SSL/TLS auf Port 465 ohne `-starttls smtp`).
2. Stimmt er, als Super-Admin **Diesem Zertifikat vertrauen** → **Ja,
   vertrauen**. Gespeichert wird nur der Fingerabdruck, und nur, wenn der
   Mailserver genau dieses Zertifikat in dem Moment noch zeigt.
3. **Test-Mail senden** noch einmal – jetzt geht sie hinaus.

Ab dann prüft die Website statt Zertifizierungsstelle und Name genau diesen
Fingerabdruck, direkt nach dem Verbindungsaufbau und **vor** der Anmeldung.
Zeigt der Server ein anderes Zertifikat (erneuert oder ein fremder Server),
geht nichts hinaus und kein Passwort wird übertragen; unter **Technik** steht
dann eine Warnung mit dem neuen Fingerabdruck. Nach einer Erneuerung des
Zertifikats also neu vergleichen und neu vertrauen. **Vertrauen entfernen**
schaltet zurück auf die strenge Prüfung; ein anderer Mailserver, Port oder eine
andere Verschlüsselung entfernt das Vertrauen von selbst.

„Keine“ Verschlüsselung geht weiterhin, ist aber nicht empfohlen: Passwort und
Mails gehen dann lesbar durchs Netz.

## Anfrageformular und Dolibarr

Alle Kundenanliegen laufen zentral über `/anfrage`. Dort stehen Reparatur,
PC-Neubau, PC-/Notebook-Upgrade, Controller-Umbau, Beratung und Sonstiges zur
Auswahl. Je nach Anfrageart werden passende Geräte-, Wunsch-, Budget- und
Zeitraumfelder angezeigt; außerdem können bis zu fünf Fotos mit jeweils maximal
8 MB hochgeladen werden.
Auch die Kontaktseite führt für neue schriftliche Anliegen in dieses zentrale
Formular; direkte E-Mail- und Telefonlinks bleiben dort erhalten.
Die früheren Builder-Adressen leiten auf die passende vorausgewählte Anfrageart
weiter.

Eine abgesendete Anfrage wird immer zuerst lokal in MongoDB gespeichert und
erhält eine Referenz `ANF-XXXXXXXX`. Wenn Dolibarr aktiv ist, passiert danach
automatisch Folgendes:

1. Geschäftspartner anhand der E-Mail-Adresse suchen. Einen vorhandenen Kunden
   oder Interessenten ändert die Website **nie** – Name, Adresse, UID und
   Telefon in Dolibarr bleiben, wie sie sind. Weichen die Angaben im Formular
   ab, stehen sie nur in der internen Notiz am Ticket (siehe 3);
2. andernfalls einen neuen Interessenten mit den freiwillig angegebenen Firmen-,
   Adress-, Telefon-, UID-, Firmenbuch-, Gerichtsstand-, EORI- und Steuerdaten
   anlegen;
3. ein Ticket erstellen, klassifizieren und mit dem Geschäftspartner
   verknüpfen. Die Nachricht des Tickets ist nur, was der Kunde geschrieben
   hat (Art, Gerät, Beschreibung) – der Kunde sieht sie im Kundenbereich und in
   Dolibarrs Mails. Kontaktdaten, der Hinweis „schon vorhanden“, Rückruf,
   Fotoanzahl, Bewertungsbitte und Request-ID kommen als **private Nachricht**
   („Interne Angaben aus dem Website-Formular“) ans Ticket; die sieht nur die
   Werkstatt;
4. die Fotos als Dokumente an das Ticket hängen. Danach löscht die Website ihre
   eigene Kopie; Kundenfotos sind nie öffentlich abrufbar;
5. Dolibarr schickt dem Kunden die Eingangsbestätigung und der Werkstatt eine
   Benachrichtigung – beides aus Dolibarr, nicht von der Website.

Kunden sehen den Stand ihrer Anfrage im **Kundenbereich** (siehe dort), mit
dem ganzen Verlauf. Die frühere Status-Seite ohne Anmeldung gibt es nicht mehr.
Der Link `/status/view.php?track_id=…`, den Dolibarr in seine Mails schreibt
und der im QR-Code des Etiketts steckt, bleibt gültig: Er führt zur Anmeldung
und danach direkt zu dieser Anfrage – nur wenn sie dem angemeldeten Kunden
gehört, sonst zur Liste seiner Anfragen. Ohne Anmeldung zeigt er nichts. Die
Schritte kommen aus dem Ticket:

| Schritt | Woher in Dolibarr |
|---|---|
| eingegangen | Ticket neu, gelesen oder zugewiesen |
| Angebot bereit | ein **freigegebenes** Angebot ist mit dem Ticket verknüpft (Angebot aus dem Ticket heraus anlegen oder im Ticket unter „Verknüpfte Objekte“ verknüpfen); nach der Annahme zählt wieder das Ticket |
| in Arbeit | Ticket „In Bearbeitung“ |
| wartet auf dich | Ticket „Benötigt weitere Informationen“ |
| pausiert | Ticket „Wartend“ |
| abholbereit | Häkchen **Gerät abholbereit** im Ticket (Zusatzfeld, siehe unten) |
| abgeschlossen / abgebrochen | Ticket geschlossen / abgebrochen |

Ein Dolibarr-Fehler verliert deshalb keine Kundenanfrage. Klappt die Übergabe
nicht (Dolibarr aus, Netz weg, Recht fehlt), versucht es die Website
automatisch weiter: nach 5, 10, 20, 40 Minuten, dann stündlich, etwa drei Tage
lang. Wartet eine Anfrage länger als 30 Minuten, bekommst du **eine** Warn-Mail
mit Anfragenummer und Grund – pro Anfrage nur einmal. Unter `/admin/dolibarr`
siehst du im Block **Warteschlange**, was wartet und warum, und kannst mit
**Jetzt erneut senden** sofort nachschieben. Die vom Browser erzeugte
Anfrage-ID verhindert Doppelanlagen bei einem Netzwerk-Retry.

Sobald das Ticket in Dolibarr vollständig ist (mit Fotos und Rückruf-Termin),
löscht die Website Beschreibung, Fotos und Kontaktdaten. Übrig bleiben nur
Anfragenummer, Ticket-Bezug und Zeitpunkte – damit dieselbe Anfrage nicht
zweimal übergeben wird. Kundendaten stehen danach nur noch in Dolibarr.

**Kontaktformular** (`/api/contact`, die Seite dazu kommt mit der neuen
Website): Name, E-Mail, optional Telefon, optional „Worum geht es?“ und
Nachricht werden ein Ticket in Dolibarr. Ein neuer Absender wird dabei **kein** Interessent; schreibt ein
bekannter Kunde, hängt das Ticket an ihm (ohne ihn zu ändern). Für eine eigene
Themengruppe „Kontakt“ in Dolibarr deren Code (z. B. `KONTAKT`) unter
`/admin/dolibarr` unter **Themengruppen je Anfrageart** bei **Kontaktnachricht** eintragen.

**Ticket-Betreff:** Anfragen mit Gerät heißen wie bisher nach dem Gerät
(„Reparatur: Notebook Lenovo ThinkPad T14 (ANF-…)“). Ohne Gerät – Kontaktnachricht,
PC-Neubau, Beratung – steht dort, worum es geht: das Feld **„Worum geht es?“**
(optional, höchstens 80 Zeichen) oder, wenn es leer ist, die ersten Worte der
Nachricht in einer Zeile, nach etwa 60 Zeichen an einer Wortgrenze mit „…“
gekürzt, z. B. „Kontaktnachricht: Habt ihr am Samstag geöffnet? (ANF-…)“. Das
Etikett zeigt denselben Betreff ohne die Nummer.

**Rückruf-Wunsch**: Das Formular bietet ihn seit #122 nicht mehr an – Kontakt
läuft über den Kundenbereich oder eine Antwort auf die Mail. Die Schnittstelle
nimmt ihn weiter an: Wer eine Wunschzeit schickt (Telefonnummer
Pflicht, frühestens in 10 Minuten, höchstens 60 Tage voraus), bekommt in
Dolibarr einen Termin „Rückruf“ (Art: Telefonat, 15 Minuten) im Kalender,
verknüpft mit Ticket und Kunde. Du findest ihn in der Kalenderansicht; der
Termin gehört dem Website-Benutzer, als Administrator siehst du ihn trotzdem.

### Altdaten einmalig umziehen

Anfragen und Kontaktnachrichten von vor dieser Version liegen noch auf der
Website. So kommen sie nach Dolibarr:

1. `/admin/dolibarr` öffnen, Block **Altdaten umziehen (einmalig)**.
2. **Probelauf** klicken. Die Liste zeigt jede Anfrage und was mit ihr
   passieren würde. Der Probelauf ändert nichts.
3. Passt die Liste, **Jetzt übergeben** klicken (nur Super-Admin). Die Kunden
   bekommen dabei **keine** Mail. Pro Klick werden bis zu 25 Einträge
   übergeben; steht danach „noch übrig“, einfach nochmal klicken.
4. Zum Schluss nochmal **Probelauf**: „Keine Altdaten mehr“.

Schon früher übergebene Anfragen bekommen dabei ihre Fotos ans Ticket, danach
werden auch ihre Daten auf der Website gelöscht.
Nicht abgesendete Foto-Entwürfe laufen nach 24 Stunden ab und werden samt Datei
automatisch bereinigt. Kunden-Uploads liegen nur unter `backend/uploads/` und
werden ausdrücklich nicht in Git aufgenommen.

### Dolibarr einmalig vorbereiten

Die Bezeichnungen sind die der deutschen Oberfläche von Dolibarr 23 und 24 (sie sind gleich).

Ob alles eingeschaltet ist, zeigt das Dolibarr-Modul ab 2.4.0 unter
**Einstellungen → Module → IT-Tabelander PDF → Inbetriebnahme**: je Schritt
„eingeschaltet“ oder was fehlt, mit Link zum Beheben. Was Dolibarr nicht sehen
kann (Inhalte der Website, Tests), hakst du dort ab.

1. Unter **Einstellungen → Module/Anwendungen** aktivieren: **Geschäftspartner**,
   **Tickets**, **Agenda (Ereignisse/Termine)**, **Angebote**, **Rechnungen**,
   **Wissensmanagement-System**, **Kategorien**, **REST-API** und
   **Dokumente (ECM)** (Rechtstexte als PDF). Für alle
   Belege im Kundenbereich außerdem die Module, die du nutzt:
   **Kundenaufträge**, **Lieferungen** (Versand), **Serviceaufträge**
   (Arbeitsberichte) und **Verträge/Abonnements**. Ein ausgeschaltetes Modul
   bleibt im Kundenbereich einfach leer.
2. Einen eigenen Benutzer für die Website anlegen (kein Administrator) und ihm
   unter **Benutzer → Berechtigungen** genau diese Rechte geben:
   - Geschäftspartner: **einsehen** und **anlegen/bearbeiten**,
   - Geschäftspartner: **alle einsehen, nicht nur die verknüpften** – ohne
     dieses Recht findet die Website Stammkunden nicht und legt sie doppelt an,
   - Kontakte: **einsehen** (Anmeldung im Kundenbereich mit der Adresse eines
     Kontakts),
   - Tickets: **lesen** und **anlegen/ändern** – „ändern“ braucht der
     Kundenbereich für Antworten (`POST /tickets/newmessage`), für die interne
     Notiz an neuen Tickets, für „Hat sich erledigt“ (Status geschlossen) und
     für Dateien am Ticket (`POST /documents/upload`, `modulepart=ticket`);
     „lesen“ für die Dateiliste und den Download,
   - Agenda: **eigene Termine einsehen** und **eigene Termine anlegen**
     (Rückruf-Wünsche; „einsehen“ liest außerdem den Verlauf eines Tickets im
     Kundenbereich – Dolibarrs Ticket-Schnittstelle sagt nicht, welche
     Einträge Nachrichten und welche Protokoll sind),
   - Wissensmanagement: Artikel **lesen**, Kategorien: **lesen**
     (Rechtstexte, FAQ),
   - Angebote: **lesen** (Schritt „Angebot bereit“) und **anlegen/ändern**
     (Annehmen und Ablehnen im Kundenbereich),
   - Rechnungen: **lesen** (Kundenbereich),
   - Kundenaufträge, Lieferungen, Serviceaufträge und Verträge: jeweils nur
     **lesen** (Auftragsbestätigungen, Lieferscheine, Arbeitsberichte und
     Verträge im Kundenbereich). Fehlt eines dieser Rechte, bleibt die Belegart
     leer und im Log der Website steht eine Warnung,
   - Produkte: **lesen** (Abrechnungsintervall der laufenden Leistungen aus der
     Dauer der Leistung, z. B. „1 Monat“ = monatlich). Ohne dieses Recht fehlt
     nur das Intervall,
   - IT-Tabelander PDF: **Unterlagen und Rechtstexte lesen** (Rechtstexte
     und ihre PDFs aus dem Modul, ab Modul 1.5.0; ab Modul 2.0.0 auch die
     **Unterlagen** im Kundenbereich: ansehen, bestätigen, unterschreiben),
   - Dokumente (ECM): **lesen/herunterladen** (Rechtstexte als PDF aus
     `IT-Tabelander/Unterlagen/`, `GET /documents/download` mit
     `modulepart=ecm`). Hochladen oder Einrichten braucht die Website nicht.
     Ohne dieses Recht gibt es keinen PDF-Knopf, und im Admin steht, welches
     Recht fehlt.
   Im Benutzer einen API-Schlüssel erzeugen. **Keine** Admin-Rechte.
   Nur vorübergehend zusätzlich „Wissensmanagement: Artikel anlegen/ändern“ –
   für die Entwürfe der Rechtstexte und den einmaligen Umzug der alten FAQ –,
   danach wieder wegnehmen.
3. Unter **Einstellungen → Erweiterte Einstellungen** zwei Einträge anlegen,
   jeweils mit dem Login des Website-Benutzers als Wert:
   `API_LOGINS_ALLOWED_FOR_GET_COMPANY` (Firmendaten) und
   `API_LOGINS_ALLOWED_FOR_CONST_READ` (Öffnungszeiten). So braucht der
   Website-Benutzer keine Admin-Rechte.
4. Zwei **Ergänzende Attribute**, jeweils Typ **Boolean (ein Kontrollkästchen)**:
   - in der Einrichtung des Ticketmoduls: Bezeichnung „Gerät abholbereit“,
     Code `abholbereit`,
   - in der Einrichtung der Geschäftspartner: Bezeichnung „Kundenbereich
     gesperrt“, Code `kundenbereich_gesperrt`.
5. In der **Einrichtung des Ticketmoduls** bei der Benachrichtigung über neue
   Tickets die Werkstatt-Adresse eintragen und beim Absender die
   Absender-Adresse; das öffentliche Interface einschalten und als seine URL
   `https://it.tabelander.co.at/status/` eintragen. Dolibarr schreibt den
   Link nur mit eingeschaltetem öffentlichen Interface in die Bestätigung – er
   führt dann in den Kundenbereich der Website, nicht zu Dolibarr. Der E-Mail-Versand von Dolibarr selbst muss eingerichtet sein
   (**Einstellungen → E-Mails**).
6. Unter `/admin/dolibarr` (Block **Verbindung**) Dolibarr aktivieren, die
   Basis-URL der Installation (ohne `/api/index.php`) und den API-Key
   eintragen, dann **Verbindung prüfen**.

Die Anfrageart wird ohne weitere Einrichtung passend gesetzt: Reparaturen als
`ISSUE`, Neubau/Beratung als `COM`, Umbau/Upgrade als `REQUEST` und Sonstiges als
`OTHER`; die Dringlichkeit ist zunächst `NORMAL`. Eigene Themengruppen können in
Dolibarr angelegt und deren Codes unter `/admin/dolibarr` je Anfrageart
zugeordnet werden. Sinnvolle Codes sind `REPARATUR`, `PC_BAU`, `PC_UPGRADE`,
`CONTROLLER`, `BERATUNG` und `SONSTIGES`. Leere Zuordnungen werden nicht an
Dolibarr gesendet und können den Sync daher nicht stören.

Die genaue Bezeichnung einzelner Rechte kann je nach Sprache leicht abweichen.

### Firmendaten, Rechtstexte und FAQ aus Dolibarr

Alles, was die Website über die Firma sagt, pflegst du in Dolibarr:

- **Firmendaten** unter **Einstellungen → Unternehmen/Institution**:
  Firmenname, Firmenadresse, Postleitzahl, Stadt, Telefon, E-Mail, Internet,
  „Name(n) des/der Manager“, „Gegenstand des Unternehmens“, Umsatzsteuer-ID,
  Steuernummer, Gerichtsstand (Firmenbuchgericht), Firmenbuchnummer und die
  sozialen Netzwerke. Daraus baut die Website das Impressum. Instagram,
  Facebook und LinkedIn erscheinen als Symbole im Seitenfuß und im
  Kontaktbereich, zusammen mit dem Google-Profil aus Admin → Technik; nur
  volle Adressen mit `https://`, ein leeres Feld fehlt einfach.
- **Öffnungszeiten** im Reiter **Öffnungszeiten** derselben Seite.
- **Wissensbasis** mit drei Kategorien (unter **Kategorien**, Typ
  Wissensbasis). Die Kategorie entscheidet, was ein Artikel ist – nie sein
  Titel:
  - **FAQ**: Fragen und Antworten für die Website. Je eine Frage pro Artikel,
    Kategorie „FAQ“ geben und **freigeben**.
  - **Rechtstexte**: Ergänzung zum Impressum, Datenschutzerklärung,
    Nutzungsbedingungen, Widerrufsbelehrung, AGB für Unternehmer. Welcher
    Artikel welche Seite ist, wählst du im Block **Rechtstexte** (nächster
    Abschnitt).
  - **Unterlagen**: interne Unterlagen (Auftragsverarbeitung,
    Leistungsbeschreibung, Fernwartung, Preisliste …). Sie erscheinen nie auf
    der Website, auch wenn sie versehentlich zusätzlich „FAQ“ tragen.
  Artikel ohne diese Kategorien bleiben ebenfalls intern.
- Auf der Website unter `/admin/dolibarr` im Block **Inhalte aus Dolibarr**
  steht je Rolle „automatisch“: dann gilt die Kategorie mit genau diesem Namen.
  Heißt sie anders, die Kategorie dort auswählen und **Auswahl speichern**.
  Die Auswahl merkt sich die Nummer; Umbenennen in Dolibarr (z. B. „Website“
  in „FAQ“) ändert also nichts.

In den FAQ erscheinen nur freigegebene Artikel der FAQ-Kategorie, die kein
gewählter Rechtstext sind und weder in „Rechtstexte“ noch in „Unterlagen“
stehen.
Bis der erste FAQ-Artikel freigegeben ist, zeigt die Website ihre bisherigen
FAQ weiter. Die Website fragt Dolibarr höchstens alle 10 Minuten; **Neu laden**
im Admin holt sofort. Ist Dolibarr nicht erreichbar, zeigt sie den letzten
bekannten Stand. Was fehlt oder nicht erlaubt ist, steht im Block in Worten.

Bankdaten zeigt die Website bewusst nicht: Das Dolibarr-Recht dafür würde auch
Kontobewegungen lesbar machen. Die IBAN steht auf den Rechnungen aus Dolibarr,
die im Kundenportal (Meilenstein 5) abrufbar werden.

### Rechtstexte: Impressum, Datenschutz, Nutzungsbedingungen, Widerruf, AGB

**Ab dem Dolibarr-Modul ittabelanderpdf 1.5.0** sind die Rechtstexte eigene
**Unterlagen** des Moduls (Dolibarr: Geschäftspartner → Unterlagen, mit
Versionen und Stand). Die Website liest einen freigegebenen, öffentlichen
Rechtstext mit dem passenden Dateinamen (Tabelle unten) über die Schnittstelle
des Moduls (`GET /ittabelanderpdf/unterlagen/<datei>`, PDF über
`…/<datei>/pdf`); er geht vor dem gewählten Wissensartikel. Nötig ist das Recht
**IT-Tabelander PDF: Unterlagen und Rechtstexte lesen** für den
Website-Benutzer. Hat das Modul einen Text nicht oder ist es älter als 1.5.0,
gilt weiter der gewählte Wissensartikel wie unten beschrieben. Im Admin steht
bei jedem Text, woher er kommt.

Unter `/admin/dolibarr` im Block **Rechtstexte** steht alles an einer Stelle:

- **Impressum aus den Firmendaten** als Prüfliste: ✓ ausgefüllt, **!** fehlt
  (Pflicht), **–** leer, aber nur nötig, wenn es auf dich zutrifft (z. B. UID).
  Bei jedem fehlenden Punkt steht das Feld in Dolibarr dabei.
- Fünf Texte mit ihrem Stand (fehlt, Entwurf, freigegeben), den Stellen,
  die noch zu ergänzen sind, und ob es schon ein PDF gibt:
  - **Ergänzung zum Impressum**: Rechtsform, Gewerbe, Gewerbebehörde, Kammer,
    Berufsrecht und Offenlegung nach dem Mediengesetz. Dafür hat Dolibarr kein
    Feld, das die Website lesen kann (Unternehmensform und „Hinweis“ gibt die
    Schnittstelle nicht heraus).
  - **Datenschutzerklärung**
  - **Nutzungsbedingungen** für Reparaturen, mit dem Rücktrittsrecht und dem
    Muster-Widerrufsformular für online angenommene Angebote
  - **Widerrufsbelehrung** (optional) und **AGB für Unternehmer** (optional):
    als eigene Seiten `/rechtliches/widerruf` und
    `/rechtliches/agb-unternehmer`. Sie erscheinen in der Navigation erst,
    wenn ein Artikel gewählt ist. Ihre Entwürfe legt
    `scripts/import_unterlagen.py` an, nicht der Knopf.
- Ein gewählter Text, der nicht in der Kategorie „Rechtstexte“ steht, bleibt
  online; der Block und die Übersicht erinnern daran, ihn dort zuzuordnen.

So kommst du zu fertigen Texten:

1. Dem Website-Benutzer in Dolibarr vorübergehend das Recht
   **Wissensmanagement: Artikel anlegen/ändern** geben.
2. Beim Text **Entwurf in Dolibarr anlegen** klicken. Der Entwurf landet als
   Artikel in der Wissensbasis und ist sofort für die Website gewählt; dort
   steht er mit dem Hinweis „Entwurf“. Die Kategorie „Rechtstexte“ gibst du
   ihm in Dolibarr (die Schnittstelle von Dolibarr 23/24 kann Artikeln keine
   Kategorie geben).
3. In Dolibarr **Wissensbasis** → Artikel öffnen → **Ändern** → alle Stellen
   „[BITTE …]“ ergänzen oder entscheiden → **Speichern** → **Freigeben**.
4. Im Admin **Neu laden**. Solange etwas fehlt, ein Text Entwurf ist oder eine
   Stelle offen ist, sagt es auch die **Übersicht**.
5. Das Recht aus Schritt 1 wieder wegnehmen.

Die Entwürfe beschreiben, was diese Website wirklich tut: keine Cookies für
Besucher, nichts von fremden Servern, Anfragen gehen nach Dolibarr und die
Website vergisst sie danach, die Bewertungsbitte nur mit Ja. Sie sind in
einfacher Sprache geschrieben, ersetzen aber keine Rechtsberatung – vor der
Freigabe am besten vom Rechtsservice der WKO prüfen lassen. Den früher üblichen
Link zur EU-Plattform für Online-Streitbeilegung braucht es nicht mehr; die
Plattform wurde im Juli 2025 eingestellt.

**Rechtstexte als PDF:** Das Dolibarr-Modul „IT-Tabelander PDF“ legt die
freigegebenen Rechtstexte im Werkbank-Design unter **Dokumente** (ECM) im
Ordner `IT-Tabelander/Unterlagen` ab, mit diesen Dateinamen:

| Seite | Datei in Dolibarr |
| --- | --- |
| `/rechtliches/nutzungsbedingungen` | `IT-Tabelander/Unterlagen/nutzungsbedingungen.pdf` |
| `/rechtliches/widerruf` | `IT-Tabelander/Unterlagen/widerruf.pdf` |
| `/rechtliches/datenschutz` | `IT-Tabelander/Unterlagen/datenschutz.pdf` |
| `/rechtliches/agb-unternehmer` | `IT-Tabelander/Unterlagen/agb-unternehmer.pdf` |
| `/rechtliches/impressum` | `IT-Tabelander/Unterlagen/impressum-ergaenzung.pdf` |

Liegt die Datei dort und ist der Text freigegeben, zeigt die Seite den Knopf
**Als PDF herunterladen** (`/api/legal/<seite>/pdf`). Die Website fragt nur
genau diese fünf Dateien ab, nie einen Pfad aus der Anfrage, prüft, dass es
wirklich ein PDF ist (höchstens 10 MB), und merkt sich Datei oder Fehlen
10 Minuten (**Neu laden** im Admin holt sofort). Ein Entwurf bekommt nie ein
PDF. Fehlt die Datei, gibt es keinen Knopf; Drucken über den Browser geht
weiterhin.

**Nutzungsbedingungen an Angebote hängen:** die Seite
`/rechtliches/nutzungsbedingungen` im Browser drucken und „Als PDF speichern“
(gedruckt wird nur der Text). In Dolibarr unter **Einstellungen → PDF →
Spezifische Parameter** die Datei hochladen und **Ein PDF am Ende eines
Angebots-PDF hinzufügen** einschalten. Nach jeder Änderung der Bedingungen die
Datei neu hochladen.

**Protokolle:** Die Website selbst schreibt keine IP-Adressen von Besuchern in
`logs/backend.log`. Das Zugriffsprotokoll führt nur der Webserver davor
(Apache/Nginx). Wie lange er es behält, steht in `/etc/logrotate.d/apache2`
bzw. `/etc/logrotate.d/nginx`; diese Frist gehört in die
Datenschutzerklärung.

### Vertrag online widerrufen (§ 13a FAGG)

Seit 1. Oktober 2026 braucht jeder online geschlossene Verbrauchervertrag eine
Rücktrittsfunktion. Die Website hat sie auf `/rechtliches/widerruf` (Kurzlink
`/widerruf`, im Fuß jeder Seite „Vertrag widerrufen“), **ohne Anmeldung**:

1. Knopf **„Vertrag widerrufen“** öffnet das Formular: Name, E-Mail für die
   Bestätigung, Nummer des Vertrags (Angebot, Auftrag oder Rechnung), ganz oder
   nur ein Teil.
2. Knopf **„Widerruf bestätigen“** schickt es ab.
3. Der Kunde bekommt sofort die **Eingangsbestätigung per E-Mail** mit seiner
   Erklärung, Datum und Uhrzeit des Eingangs und einer Nummer `WR-…`.
4. Die Adresse unter **Warnungen an** bekommt einen Hinweis.
5. Gibt es in Dolibarr ein Angebot mit dieser Nummer, bekommt es eine
   **private Notiz** (der Status bleibt; ob der Widerruf gilt, entscheidest du).
   Dafür reicht das schon nötige Recht „Angebote: anlegen/ändern“.

Die Bestätigungsmail nach einer Online-Annahme und das angenommene Angebot im
Kundenbereich verlinken das Formular mit der Nummer schon eingetragen. Pro
Adresse gehen fünf Widerrufe in der Stunde. Die Website behält danach nur
Nummer, Zeitpunkte und was hinausging; Name, E-Mail und Vertrag löscht sie,
sobald der Hinweis an dich draußen ist. Geht die Bestätigung nicht hinaus,
steht das im Hinweis: dann bestätigst du selbst per E-Mail (Pflicht).

### Kundenbereich

Unter `/kundenbereich` sehen Kunden ihre Anfragen und Reparaturen, ihre
Angebote und unter **Belege** alles andere: Rechnungen und Gutschriften,
Auftragsbestätigungen, Lieferscheine, Arbeitsberichte (Serviceaufträge) und
Verträge, jeweils mit PDF. Alles kommt bei jedem Aufruf frisch aus Dolibarr,
immer nur für diesen einen Kunden; die Website speichert davon nichts.

**Anmelden ohne Passwort:** Der Kunde gibt seine E-Mail-Adresse ein. Gehört sie
in Dolibarr zu einem aktiven Kunden oder Interessenten oder zu einem aktiven
Kontakt eines solchen, bekommt genau diese Adresse einen Link, der 15 Minuten
gilt und einmal funktioniert. Die Seite sagt nie, ob eine Adresse bekannt ist.
Danach bleibt der Kunde 7 Tage angemeldet. Konten legt niemand an – jede
E-Mail-Adresse aus Dolibarr funktioniert. Ein Kontakt einer Firma sieht die
Anfragen, Angebote und Belege der Firma.

**Anfragen** (`/kundenbereich/anfragen`, eine einzelne unter
`/kundenbereich/anfragen/<id>` mit der Ticket-ID aus Dolibarr): Betreff,
Nummer, Stand mit Zeitstrahl und der ganze Verlauf – die erste Nachricht des
Tickets und jede **öffentliche** Nachricht: deine Antworten aus Dolibarr
(auch per Mail), Antworten des Kunden aus dem Kundenbereich und Mails, die der
E-Mail-Sammler von Dolibarr ans Ticket hängt (ohne Kopfzeilen und ohne die
zitierte alte Mail). **Private** Nachrichten und Dolibarrs eigene Einträge
(„Ticket erstellt“, „geändert“, Termine) erscheinen nie. Was „wartet auf dich“
ist (Ticket „Benötigt weitere Informationen“), steht in der Übersicht ganz
vorne und hat die Zahl am Reiter **Anfragen**.

- **Antworten:** Die Antwort wird eine öffentliche Ticket-Nachricht des
  Website-Benutzers mit der Zeile „– geschrieben im Kundenbereich von Name
  (E-Mail)“. Wartete das Ticket auf den Kunden, geht es zurück an dich
  (zugewiesen bzw. neu), wie bei einer Antwort per Mail. Du bekommst an die
  Warn-Adresse (**Technik**) einen Hinweis mit dem Text und dem Knopf
  **Ticket in Dolibarr öffnen** (`https://erp.tabelander.co.at/ticket/card.php?track_id=…`).
- **Hat sich erledigt:** Der Kunde schließt die Anfrage nach einer Rückfrage;
  in Dolibarr ist das Ticket dann geschlossen, mit einer privaten Notiz, wer
  es wann geschlossen hat, und du bekommst einen Hinweis. Eine Bewertungsbitte
  geht für so ein Ticket nicht hinaus. Geschlossene Anfragen bleiben lesbar,
  antworten geht nicht mehr – der Kunde startet dann eine neue.
- Der Anmelde-Link kann direkt zu einer Anfrage führen: Wer über einen Link
  aus Dolibarrs Mails kommt, landet nach der Anmeldung dort.
- **Dateien:** An eine Antwort oder eine neue Anfrage hängt der Kunde bis zu 5
  Fotos (JPG, PNG, WebP, je bis 15 MB) oder PDFs (je bis 5 MB), am Handy auch
  direkt mit der Kamera. Die Website prüft jede Datei nach ihrem Inhalt, nicht
  nach Name oder Endung: ein Foto wird neu als WebP gespeichert (aufrecht,
  höchstens 2000 px, ohne EXIF und Standort), ein PDF muss wie eines beginnen.
  Sie geht sofort per Dokument-Schnittstelle ans Ticket
  (`kunde-<Datum>-<Zeit>-<Zufall>-<Name>.webp|pdf`); die Website behält
  nichts. HEIC kann die Website nicht lesen – iPhones schicken über den
  Browser ohnehin JPG. Höchstens 40 Kundendateien je Ticket.
- **Welche Dateien der Kunde sieht:** seine eigenen (`kunde-…` und
  `anfrage-foto-…` aus dem Formular), Dateien, die an einer öffentlichen
  Nachricht von dir hängen, und Dateien, die du in Dolibarr am Ticket unter
  **Dokumente** über das Teilen-Symbol **freigibst**. Alles andere im
  Ticket-Ordner (Lieferantenrechnung, Notizen, Anhänge privater Nachrichten,
  Anhänge von Mails, die der E-Mail-Sammler ablegt) bleibt unsichtbar.
- **Neue Anfrage** (`/kundenbereich/anfragen/neu`): dieselben Arten wie das
  Formular der Website, ohne Kontaktdaten – das Ticket hängt direkt am
  Geschäftspartner des Kunden (bei mehreren wählt er „Für“), `origin_email`
  ist die angemeldete Adresse. Dolibarr schickt wie beim Formular Bestätigung
  und Werkstatt-Hinweis; eine private Notiz sagt, wer sie im Kundenbereich
  angelegt hat. Danach geht es direkt auf die neue Anfrage.

**Sperren** geht direkt in Dolibarr am Kunden, und die Website fragt spätestens
alle 5 Minuten neu:

- Zusatzfeld **Kundenbereich gesperrt** ankreuzen (einmal anlegen, siehe
  „Dolibarr einmalig vorbereiten“, Schritt 4),
- oder den Kunden auf **geschlossen** stellen,
- oder einen einzelnen Kontakt **deaktivieren**.

Die „Webzugriffskonten“ in Dolibarr taugen dafür nicht: Ihre Schnittstelle
gibt nicht heraus, ob ein Konto deaktiviert ist.

**Angebote annehmen:** Der Kunde sieht Positionen, Summe und PDF, liest den
Hinweis zum Rücktrittsrecht, kann „Bitte sofort beginnen“ ankreuzen und
bestätigt mit seinem Namen über den Knopf **Angebot kostenpflichtig annehmen**
(so will es das Gesetz für Verträge im Internet). In Dolibarr wird das Angebot
als unterschrieben geschlossen; in der internen Notiz stehen Zeitpunkt, Name,
E-Mail-Adresse, IP-Adresse und ob sofort begonnen werden soll. Steht dort
„Sofort beginnen verlangt: NEIN“, erst nach 14 Tagen anfangen oder vorher
nachfragen. Der Kunde bekommt die Bestätigung mit Rücktrittsrecht und
Muster-Formular per Mail, du eine kurze Nachricht an die Warn-Adresse aus
**Technik**. Ablehnen geht mit einem freiwilligen Grund, der ebenfalls in der
Notiz landet. Tipp: In der Dolibarr-Mailvorlage für Angebote einen Satz mit dem
Link `https://it.tabelander.co.at/kundenbereich` ergänzen.

**Rechnungen:** Offene Rechnungen zeigen Empfänger, IBAN, BIC, offenen Betrag
und Rechnungsnummer als Verwendungszweck – zum Kopieren und als QR-Code, den
österreichische Banking-Apps mit „Zahlen mit Code“ lesen. Die Bankverbindung
dafür trägst du unter **Technik → Kundenbereich** ein (dasselbe Konto wie auf
den Rechnungen aus Dolibarr): Sie aus Dolibarr zu lesen, bräuchte ein Recht,
das auch alle Kontobewegungen zeigt. Die IBAN wird beim Speichern geprüft.

**Laufende Leistungen:** Die Übersicht zeigt jede laufende (aktivierte)
Leistung aus freigegebenen Verträgen: Bezeichnung, seit wann, geplantes Ende,
Preis, Abrechnungsintervall (aus der Dauer der Leistung in Dolibarr) und – wenn
im Vertrag ausgefüllt – **Mindestlaufzeit** und **Kündigungsfrist** aus den
Zusatzfeldern des Moduls „IT-Tabelander PDF“ (`ittab_mindestlaufzeit`,
`ittab_kuendigungsfrist`). Leere Felder bleiben weg. Ein Klick führt zum
Vertrag mit PDF. Die nächste Abrechnung zeigt die Website nicht: Die
Schnittstelle von Dolibarr verbindet Rechnungsvorlagen nicht verlässlich mit
dem Vertrag, und raten soll die Seite nicht.

**Unterlagen** (`/kundenbereich/unterlagen`, ab Modul „IT-Tabelander PDF“ 2.0.0):
AGB, Nutzungsbedingungen, AVV, Leistungsbeschreibung, Einverständnis
Fernwartung – was der Kunde laut den Regeln im Modul braucht, mit Stand und
Zustand („wartet auf dich“, „Gegenzeichnung folgt“, „erledigt“, „zum
Nachlesen“). Was auf ihn wartet, steht vorne, in der Übersicht und als Zahl am
Reiter. Das PDF ist die unterschriebene Fassung, sonst die für ihn erzeugte,
sonst die allgemeine.

- **Bestätigen** (AGB, Nutzungsbedingungen): Haken „gelesen und
  einverstanden“ und Name. In Dolibarr ist die Unterlage sofort erledigt; im
  Verlauf und in der Agenda stehen Name, angemeldete E-Mail-Adresse, IP und
  Stand.
- **Online unterschreiben** (AVV, Fernwartung – die für den Kunden erzeugte
  Fassung): Unterschrift mit Finger, Stift oder Maus und Name in
  Druckbuchstaben. Die Unterschrift landet im PDF, die Unterlage steht auf
  „Unterschrift läuft“ (Widget „Offen“). Du unterschreibst im Reiter
  **Unterlagen** des Kunden mit **Weiter unterschreiben** gegen; danach
  bekommt der Kunde hier das unterschriebene PDF.
- Hat die Unterlage inzwischen einen neuen Stand, lehnt das Modul ab und der
  Kunde liest sie neu. Je Stunde und Adresse gehen 10 Bestätigungen und 10
  Unterschriften. Du bekommst jeweils einen Hinweis an die Warn-Adresse mit
  dem Knopf **Unterlagen in Dolibarr öffnen**.

**Belege:** Der Kunde sieht nur freigegebene Belege, nie Entwürfe. Das PDF
ist das, das Dolibarr zuletzt erzeugt hat (mit dem Modul „IT-Tabelander PDF“
die Vorlage Werkbank); ohne PDF steht das beim Beleg. Die Adressen:

| Belegart | Liste | Einzelner Beleg |
| --- | --- | --- |
| alle | `/kundenbereich/belege` | |
| Rechnungen und Gutschriften | `/kundenbereich/rechnungen` | `/kundenbereich/rechnungen/<id>` |
| Auftragsbestätigungen | `/kundenbereich/belege/auftraege` | `/kundenbereich/belege/auftraege/<id>` |
| Lieferscheine | `/kundenbereich/belege/lieferscheine` | `/kundenbereich/belege/lieferscheine/<id>` |
| Arbeitsberichte | `/kundenbereich/belege/arbeitsberichte` | `/kundenbereich/belege/arbeitsberichte/<id>` |
| Verträge | `/kundenbereich/belege/vertraege` | `/kundenbereich/belege/vertraege/<id>` |

`<id>` ist die interne Nummer des Belegs in Dolibarr (wie `id=12` in der Adresse
seiner Karte); Angebote bleiben unter `/kundenbereich/angebote/<id>`.

**Einschalten:** Rechte und Zusatzfeld in Dolibarr wie oben, E-Mail-Versand der
Website eingerichtet, dann **Technik → Kundenbereich** einschalten. Erst dann
zeigt die Website den Link „Kundenbereich“ im Kopf und im Fuß.

### Dolibarr von außen unsichtbar machen

Mit dem Kundenbereich braucht kein Kunde mehr die Dolibarr-Oberfläche. Die
Anmeldeseite von Dolibarr sollte deshalb von außen nicht mehr erreichbar sein
(Issue #67). Kostet nichts: Es reicht eine Zugriffsliste im Reverse Proxy.

**Was von außen erreichbar bleiben muss** (Stand Dezember 2026):

| Adresse auf erp.tabelander.co.at | Wer braucht sie | Von außen? |
| --- | --- | --- |
| `/custom/ittabelanderpdf/public/maillogo.php` | Logo in **jeder** Kunden-Mail (Dolibarr-Modul und Website), auch in schon verschickten | **ja**, ohne Anmeldung |
| `/api/` | nur der Website-Server | nein, wenn die Website Dolibarr intern anspricht (Schritt 1) |
| alles andere (Anmeldung, Oberfläche) | nur du | nein, nur Heimnetz oder VPN |

Sonst lädt nichts von außen etwas aus Dolibarr: Die Website zeigt keine Bilder
aus Dolibarr (Content-Security-Policy `img-src 'self'`), PDFs und Unterlagen
holt der Website-Server über die Schnittstelle. Die Knöpfe „Ticket in
Dolibarr öffnen“ und „Unterlagen in Dolibarr öffnen“ in den Hinweis-Mails an
dich gehen danach nur noch zu Hause oder über VPN.

**Mit dem Nginx Proxy Manager** (it.tabelander.co.at und erp.tabelander.co.at
laufen über denselben Proxy, der sich als „openresty“ meldet – das ist typisch
für den Nginx Proxy Manager):

1. **Website spricht Dolibarr intern an.** Im Nginx Proxy Manager bei
   erp.tabelander.co.at nachsehen, wohin er weiterleitet (**Forward
   Hostname / IP** und **Forward Port**, z. B. `192.168.1.20` und `8080`).
   Genau diese Adresse im Admin der Website unter **Dolibarr → Verbindung**
   eintragen, z. B. `http://192.168.1.20:8080` (nur Super-Admins dürfen das).
   **Verbindung prüfen** muss grün sein, **bevor** du weitermachst. Die
   bisherige Adresse vorher notieren, sie ist die Rücknahme.
2. **Access Lists → Add Access List**: Name „Nur intern“, im Reiter
   **Access** je eine Regel **allow** für dein Heimnetz (z. B.
   `192.168.1.0/24`) und – falls vorhanden – dein VPN-Netz, als letzte Regel
   **deny** `all`. Keine Benutzer im Reiter Authorization. Speichern.
3. **Hosts → Proxy Hosts →** erp.tabelander.co.at **→ Edit**: im Reiter
   **Details** bei **Access List** „Nur intern“ wählen; im Reiter **Advanced**
   diese Zeilen einfügen, damit das Mail-Logo öffentlich bleibt. Speichern.

   ```nginx
   # Mail-Logo bleibt öffentlich (Issue #67), alles andere nur intern
   location = /custom/ittabelanderpdf/public/maillogo.php {
       include conf.d/include/proxy.conf;
   }
   ```

4. Prüfen wie unten beschrieben.

Von unterwegs kommst du dann nur über ein VPN an Dolibarr, gratis z. B.
WireGuard im Router (FRITZ!Box: Internet → Freigaben → VPN (WireGuard)) oder
Tailscale (kostenlos für den Privatgebrauch). Dessen Netz (Tailscale:
`100.64.0.0/10`) in die Zugriffsliste aufnehmen.

**Rücknahme:** bei erp.tabelander.co.at **Access List** wieder auf „Publicly
Accessible“, die Zeilen im Reiter **Advanced** löschen, Speichern. Die
interne Adresse aus Schritt 1 darf bleiben; zurück geht es mit der notierten
alten Adresse.

**Andere Reverse Proxys** – drei Wege, vom einfachsten zum sichersten:

1. **Nur aus dem Heimnetz oder über VPN** (z. B. WireGuard oder Tailscale auf
   dem Server): Dolibarr erlaubt nur Adressen aus diesen Netzen, das Mail-Logo
   ausgenommen.
2. **Zugriffsliste im Reverse Proxy:** alles außer dem Mail-Logo nur für
   deine Netze; `/api/` zusätzlich für den Website-Server, falls er Dolibarr
   nicht intern erreicht.
3. **Website und Dolibarr auf demselben Server:** Unter `/admin/dolibarr` als
   Adresse die interne Adresse eintragen (z. B. `http://127.0.0.1:8080`) und
   den öffentlichen Zugang zu Dolibarr bis auf das Mail-Logo sperren.

Nginx, im `server`-Block von `erp.tabelander.co.at` (Adressen anpassen):

```nginx
location / {
    allow 10.8.0.0/24;      # dein VPN-Netz
    allow 192.168.1.0/24;   # dein Heimnetz, falls Dolibarr dort steht
    deny all;
    # ... die bisherigen Zeilen (proxy_pass bzw. fastcgi_pass)
}
location /api/ {
    allow 192.168.1.0/24;   # Heimnetz (Website-Server intern)
    allow 203.0.113.10;     # öffentliche Adresse des Website-Servers, nur falls nicht intern
    deny all;
    # ... die bisherigen Zeilen
}
location = /custom/ittabelanderpdf/public/maillogo.php {
    # öffentlich: Logo der Kunden-Mails
    # ... die bisherigen Zeilen
}
```

Apache, im `VirtualHost` von `erp.tabelander.co.at`:

```apache
<Location "/">
    Require ip 10.8.0.0/24 192.168.1.0/24
</Location>
<Location "/api/">
    Require ip 192.168.1.0/24 203.0.113.10
</Location>
<Location "/custom/ittabelanderpdf/public/maillogo.php">
    Require all granted
</Location>
```

Die Adresse `dolibarr_main_url_root` in Dolibarrs `conf.php` bleibt
`https://erp.tabelander.co.at`: Daraus baut das Modul die Logo-Adresse.
Wer das Logo lieber von der Website liefert: im Modul `ITTABPDF_MAIL_LOGO_URL`
setzen (siehe Modul-README); die Mails der Website und schon verschickte Mails
zeigen aber weiter auf `maillogo.php`.

Danach prüfen:

1. Mit dem Handy **ohne WLAN** `https://erp.tabelander.co.at` öffnen – es muss
   „403 Forbidden“ kommen.
2. Ebenso ohne WLAN
   `https://erp.tabelander.co.at/custom/ittabelanderpdf/public/maillogo.php`
   öffnen – das Logo muss erscheinen.
3. Im Admin unter **Dolibarr → Verbindung prüfen**: weiter grün; eine
   Test-Anfrage über das Kontaktformular muss als Ticket ankommen, und im
   Kundenbereich müssen Angebote und Rechnungen samt PDF laden.

### Automatisch in `backend/.env`

Diese Datei enthält nur Start-/Infrastrukturwerte und wird von `start.sh`
automatisch mit Dateimodus `600` erzeugt:

- `MONGO_URL` und `DB_NAME`
- MongoDB-Timeouts
- `JWT_SECRET`
- initiale Admin-Zugangsdaten
- CORS-/Canonical-Fallback für den ersten Datenbank-Seed

Normalerweise muss dort nichts geändert werden. Nur eine externe MongoDB muss
vor dem Start über `MONGO_URL` eingetragen werden. Die Datenbankverbindung kann
nicht sinnvoll im Online-Admin umgestellt werden, weil der Admin selbst diese
Verbindung benötigt.

### Selten nötig: `deploy.config.local`

Die versionierte `deploy.config` enthält die Projekt-Standardwerte. Für eine
serverlokale Abweichung wird `deploy.config.local` angelegt; diese Datei wird
danach geladen, von Git ignoriert und deshalb bei `./update.sh` nicht
überschrieben. Es müssen nur die abweichenden Werte enthalten sein, zum
Beispiel:

```bash
BACKEND_PORT="8010"
# Nur nötig, wenn der Reverse Proxy auf einem anderen LAN-Gerät läuft:
FORWARDED_ALLOW_IPS="127.0.0.1,192.168.2.20"
```

Host und Port sind Prozess-/Reverse-Proxy-Einstellungen und können deshalb
nicht im laufenden Online-Admin geändert werden. Bei einem getrennten Reverse
Proxy wird die von `start.sh` ausgegebene `192.168.2.xxx:8001`-Adresse
eingetragen. Der Port sollte in einer aktiven Firewall nur für die IP des
Reverse Proxys oder zumindest nur für das lokale Netz freigegeben werden; eine
Portweiterleitung am Internet-Router ist nicht erforderlich.
`FORWARDED_ALLOW_IPS` enthält ausschließlich vertrauenswürdige Proxy-IP-Adressen,
niemals pauschal `*`. So zählt der Schutz gegen zu viele Anfragen pro echte
Kunden-IP statt alle Besucher unter der Proxy-IP zusammenzufassen.

## Logs und Diagnose

```bash
sudo systemctl status it-tabelander
tail -f logs/backend.log
curl http://127.0.0.1:8001/api/health
systemctl status mongod
```

Ein gesunder Healthcheck liefert:

```json
{"status":"ok","db":true}
```

| Problem | Lösung |
|---|---|
| MongoDB startet nicht | `systemctl status mongod` und `/var/log/mongodb/mongod.log` prüfen |
| Dolibarr meldet HTTP 403 | API-Benutzerrechte für **Geschäftspartner** und **Tickets** prüfen; die genaue fehlgeschlagene Stufe steht unter `/admin/dolibarr` bei der Warteschlange |
| Stammkunde wird in Dolibarr doppelt angelegt | dem API-Benutzer das Recht **Geschäftspartner: alle einsehen, nicht nur die verknüpften** geben |
| Firmendaten oder Öffnungszeiten fehlen auf der Website | `/admin/dolibarr` → **Inhalte aus Dolibarr** zeigt den Grund; meist fehlt die Konstante `API_LOGINS_ALLOWED_FOR_GET_COMPANY` bzw. `API_LOGINS_ALLOWED_FOR_CONST_READ` |
| Ein FAQ-Artikel erscheint nicht | Kategorie „FAQ“ gesetzt? Freigegeben? Nicht als Rechtstext gewählt und nicht in „Rechtstexte“ oder „Unterlagen“? Dann **Neu laden** |
| Kein Knopf „Als PDF herunterladen“ | Text freigegeben? Datei unter Dokumente → `IT-Tabelander/Unterlagen/<seite>.pdf`? Recht **Dokumente (ECM): lesen/herunterladen**? Dann **Neu laden** |
| **Entwurf in Dolibarr anlegen** meldet fehlende Rechte | dem Website-Benutzer vorübergehend **Wissensmanagement: Artikel anlegen/ändern** geben |
| Kunde bekommt keine Eingangsbestätigung | Dolibarr unter **Einstellungen → E-Mails** eine Test-Mail senden lassen; die Website verschickt diese Mail nicht selbst |
| Keine Warn-Mail, obwohl Anfragen warten | unter `/admin/technik` **Test-Mail senden**; unter `/admin/dolibarr` steht bei der Warteschlange, warum die Warnung nicht rausging |
| Rückruf-Termin fehlt, Anfrage wartet mit „Anlegen des Rückruf-Termins“ | Modul **Agenda (Ereignisse/Termine)** aktivieren und dem API-Benutzer **eigene Termine anlegen** geben, dann unter `/admin/dolibarr` **Jetzt erneut senden** |
| Dolibarr meldet HTTP 404 | Als Basis-URL nur die Dolibarr-Installation eintragen, z. B. `https://erp.example.at/dolibarr`, nicht `/api/index.php` anhängen |
| Port 8001 ist belegt | fremden Dienst stoppen oder `BACKEND_PORT` in `deploy.config.local` und im Reverse Proxy gemeinsam ändern |
| Admin-Passwort vergessen | `./start.sh --reset-admin` ausführen |
| Installation wurde abgebrochen | `./start.sh` erneut ausführen |
| Frontend zeigt alten Stand | `./update.sh` oder `./start.sh --refresh` |
| Start schlägt fehl | letzte Zeilen aus `logs/backend.log` prüfen |

## Lokale Entwicklung

Backend:

```bash
cd backend
python3 -m venv venv
source venv/bin/activate
python -m pip install -r requirements-dev.txt
uvicorn server:app --reload --port 8001
```

Website und Admin (`web/`):

```bash
cd web
yarn install --frozen-lockfile
yarn dev          # http://127.0.0.1:3010 (Admin: /admin), /api geht an das Backend auf Port 8001
yarn lint && yarn test
yarn build        # dist/ mit fertig vorgerenderten Seiten
yarn test:e2e     # Playwright in 390, 768, 1280 und 1440 px, mit Barrierefreiheits-Check
```

Sie ist ein One-Pager nach Design A: Leistungen als Tabs, Ablauf, „Aus der
Werkstatt“ (nur mit Fotos sichtbar), Bewertungen (nur mit echten Bewertungen
sichtbar), Referenzen (eigene Projekte, Texte in
`web/src/content/references.js`), Über mich und der Kontaktbereich mit den Tabs Nachricht und
Anfrage. Eigene Seiten gibt es nur für Rechtliches. Schriften liegen im
Projekt; die Seite lädt nichts von fremden Servern. Hell und dunkel folgen der
Systemeinstellung. Den Stand einer Anfrage zeigt der Kundenbereich; der Link
aus Dolibarrs Bestätigungsmail (`/status/view.php?track_id=…`) führt dorthin.

Prüfungen:

```bash
cd backend && python -m pytest tests/test_unit_runtime.py tests/test_inquiry_dolibarr.py tests/test_handover.py tests/test_site_data.py -q
cd web && yarn lint && yarn test && yarn build
bash -n start.sh stop.sh update.sh
```

Der Ablauf gegen einen echten Dolibarr (mit MariaDB und Mailpit, alles in
Docker) läuft mit `python scripts/local_check.py --only dolibarr`. Geprüft wird
die Version, die auf erp.tabelander.co.at läuft (23.0.3); vor einem
Dolibarr-Update dieselben Szenarien gegen die neue Version:
`IT_TABELANDER_DOLIBARR=24.0.1 python scripts/local_check.py --only dolibarr`.

Die mutierenden API-Integrationstests sind absichtlich gesperrt. Sie laufen nur
mit `IT_TABELANDER_RUN_INTEGRATION=1`, einer lokalen URL und einer `DB_NAME`, die
`test` enthält. Dabei wird ein eigener temporärer Test-Admin verwendet; echte
Admin-Zugangsdaten und Produktionsdaten werden nicht benutzt.

## Dolibarr-Modul IT-Tabelander PDF

In [`dolibarr/ittabelanderpdf/`](dolibarr/ittabelanderpdf/) liegt das
Dolibarr-Modul `ittabelanderpdf` (seit 1.0.7 hier, mit seinem Git-Verlauf):
PDF-Vorlage „werkbank“ für Angebote, Rechnungen, Aufträge, Lieferscheine,
Arbeitsberichte, Verträge und Lieferantenbelege, E-Mail-Vorlagen im selben
Design, verzögerter automatischer Versand und eigene Ticket-Bestätigungen.
Beschreibung, Installation und Einstellungen:
[`dolibarr/ittabelanderpdf/README-DE.md`](dolibarr/ittabelanderpdf/README-DE.md),
Schritte für die Produktion: [`docs/ROLLOUT.md`](dolibarr/ittabelanderpdf/docs/ROLLOUT.md).

Installiert wird es in Dolibarr über **Einstellungen → Module → Externes Modul
bereitstellen** mit dem ZIP aus dem GitHub-Release `dolibarr-v<version>`
(daneben die `.sha256`). Lokal:

```bash
python scripts/local_check.py --only dolibarr-modul   # die Prüfung (aus dem Repo-Wurzelordner)

cd dolibarr/ittabelanderpdf
python scripts/build_release.py       # dist/module_ittabelanderpdf-x.y.z.zip + .sha256
python scripts/dev_dolibarr.py all    # Wegwerf-Dolibarr 23.0.3 mit Testdaten, PDFs und Mails
python scripts/dev_dolibarr.py down
```

Ins ZIP kommt nur, was Git kennt: neue Moduldateien vor dem Bauen mit `git add`
aufnehmen.

## Dateien und Laufzeitdaten

```text
backend/             FastAPI, MongoDB-Zugriff und Tests
web/                 Website und Admin (Vite, React 19, Tailwind) mit Tests
dolibarr/            Dolibarr-Modul ittabelanderpdf (eigene Lizenz GPL-3.0-or-later)
deploy.config        interner Host/Port und Startparameter
deploy.config.local  optionale serverlokale Overrides (ignoriert)
start.sh             Bootstrap, Build, Start und Healthchecks
stop.sh              sicherer Prozess-Stopp per PID/Prozessgruppe
update.sh            Fast-Forward-Update mit vorbereitetem Build
run/                 PID, Lock und temporäre Deployment-Artefakte (ignoriert)
logs/                Backend-Log (ignoriert)
```

Secrets, `backend/.env`, `deploy.config.local`, venv, `node_modules`, Builds,
Logs und PID-Dateien werden nicht committed.

## Lizenz

Alle Rechte vorbehalten. Das Repository ist öffentlich einsehbar, darf aber ohne schriftliche
Zustimmung von IT-Tabelander weder genutzt noch kopiert, betrieben oder für KI-Training verwendet
werden. Details in [`LICENSE`](LICENSE).

Ausgenommen ist der Ordner `dolibarr/`: Dolibarr-Module sind abgeleitete Werke von Dolibarr und
stehen deshalb unter der **GNU General Public License 3.0 oder später** (GPL-3.0-or-later), die
Schriften im Modul (`dolibarr/ittabelanderpdf/fonts/`) unter der **SIL Open Font License 1.1**.
Der Lizenztext liegt im Modul: [`dolibarr/ittabelanderpdf/LICENSE`](dolibarr/ittabelanderpdf/LICENSE).
