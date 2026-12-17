# Google-Bewertungen automatisch holen (#86)

Die Website kann neue Google-Bewertungen selbst holen. Sie nutzt dafür die
kostenlose Google-Business-Profile-Schnittstelle für dein eigenes Profil. Ohne
die vier Werte unten tut sie nichts: kein Abruf, nichts im Admin, nichts auf
der Website. Sobald die Werte da sind, holt sie alle sechs Stunden die
neuesten Bewertungen. Jede neue Bewertung landet versteckt unter
**Bewertungen** mit „Wartet auf deine Freigabe“. Erst mit **Freigeben**
erscheint sie auf der Website. Bewertungen nur mit Sternen und ohne Text holt
sie nicht. Löschst du eine geholte Bewertung, kommt sie nicht wieder.

Stand der Google-Seiten: 17.12.2026 (Reviews API `v1alpha`).

## Voraussetzungen

- Dein Google-Unternehmensprofil ist **bestätigt und seit mindestens 60 Tagen aktiv**.
- Im Profil steht die Website **it.tabelander.co.at**.
- Den Antrag stellst du mit einer E-Mail-Adresse, die im Profil **Inhaber oder Verwalter** ist.

## In 5 Schritten

1. **Google-Cloud-Projekt anlegen.** In der [Google Cloud Console](https://console.cloud.google.com/)
   ein neues Projekt anlegen, z. B. „IT-Tabelander Bewertungen“. Auf dem Dashboard
   unter „Projektinformationen“ die **Projektnummer** notieren.
2. **Zugang beantragen.** Im [Kontaktformular für die GBP-Schnittstelle](https://support.google.com/business/contact/api_default)
   **„Application for Basic API Access“** wählen. Dort die Projektnummer und die
   Website angeben. Google meldet sich per Mail; das dauert bis etwa 14 Tage.
   Freigegeben ist das Projekt, wenn die Quote in der Cloud Console nicht mehr
   0, sondern 300 Abfragen pro Minute zeigt.
3. **Schnittstellen einschalten und Zugang anlegen.** Im Projekt unter
   „APIs & Dienste → Bibliothek“ die **Business Profile Reviews API** einschalten
   (`businessprofilereviews.googleapis.com`). Dazu die **My Business Business
   Information API**, sie liefert in Schritt 4 die Standort-ID. Dann unter
   „Anmeldedaten“ eine **OAuth-Client-ID** vom Typ „Webanwendung“ anlegen und als
   Weiterleitungs-URI `https://developers.google.com/oauthplayground` eintragen.
   Client-ID und Clientschlüssel notieren. Den OAuth-Zustimmungsbildschirm auf
   „Extern“ stellen, veröffentlichen und dein Google-Konto als Nutzer eintragen.
   Im Test-Status läuft die Anmeldung sonst nach 7 Tagen ab.
4. **Einmal mit deinem Google-Konto anmelden.** Im [OAuth Playground](https://developers.google.com/oauthplayground)
   oben rechts auf das Zahnrad klicken, „Use your own OAuth credentials“ anhaken
   und Client-ID und Clientschlüssel eintragen. Als Bereich
   `https://www.googleapis.com/auth/business.manage` eingeben, mit dem Google-Konto
   des Profils anmelden, dann **Exchange authorization code for tokens**. Den
   **Refresh token** notieren. Die Standort-ID steht in der Antwort von
   `https://mybusinessbusinessinformation.googleapis.com/v1/accounts/-/locations?readMask=name`.
   Das Feld `name` sieht aus wie `locations/1234567890`.
5. **Werte auf den Server.** In `backend/.env` auf dem Server eintragen (nie ins Repo):

   ```
   GOOGLE_BUSINESS_CLIENT_ID=…
   GOOGLE_BUSINESS_CLIENT_SECRET=…
   GOOGLE_BUSINESS_REFRESH_TOKEN=…
   GOOGLE_BUSINESS_LOCATION_ID=locations/1234567890
   ```

   Danach die Website neu starten (`./update.sh` oder `systemctl restart`). Kurz
   nach dem Start holt sie die Bewertungen zum ersten Mal. Sie erscheinen unter
   **Bewertungen** mit „Wartet auf deine Freigabe“.

## Wenn nichts kommt

- Im Server-Log steht dann „Google reviews could not be fetched“ mit dem
  HTTP-Status. **400** oder **401**: Refresh token abgelaufen oder falsch, also
  Schritt 4 wiederholen. **403**: Zugang noch nicht freigegeben (Schritt 2) oder
  Schnittstelle nicht eingeschaltet (Schritt 3). **404**: Standort-ID falsch.
- Ein nicht bestätigtes Profil liefert eine leere Liste, ohne Fehler.
- Ausschalten: die vier Zeilen aus `backend/.env` löschen und neu starten.
  Schon geholte Bewertungen bleiben im Admin.
