# LoxBerry-Plugin: Abfuhrkalender (AWM & iCal)

**Für jeden iCal-Entsorger – nicht nur AWM München.**

Bringt **jeden Abfuhrkalender im iCal-/ICS-Format** in Loxone – nicht nur den
des AWM München (Abfallwirtschaftsbetrieb), für den das Plugin entstanden ist.
Der Kalender kommt als Adresse (der iCal-Link des eigenen Entsorgers) oder als
hochgeladene `.ics`-Datei. Die Tonnen erkennt das Plugin an den Namen in den
Termin-Titeln; was es nicht selbst erkennt, ordnet man in der Oberfläche zu
(siehe [Einrichtung (andere Entsorger)](#einrichtung-andere-entsorger)).
In Loxone kommt an: Welche Tonne ist **morgen** fällig, welche **heute**, und in wie
vielen Tagen kommt die nächste Leerung. Dazu **Vorabend-Ansage**
(TTS über Music Server/Audioserver, Echo-Geräte über das Plugin
[Alexa-NG](https://github.com/timanders22/LoxBerry-Plugin-Alexa-NG) oder
Google-/Nest-Lautsprecher über das Plugin
[Chromecast 4 Lox NG](https://github.com/timanders22/LoxBerry-Plugin-Chromecast4lox)),
**MQTT**-Veröffentlichung und **JSON**.

Kompatibel mit LoxBerry 3.x und **LoxBerry 4** (reines PHP, läuft mit PHP 7.4 und 8.x).

Der Name „AWM“ steht noch im Plugin-Ordner und in den Adressen
(`/plugins/awmabfuhr/awm.php`), im MQTT-Präfix ab Werk (`awm`) und in den
Dateinamen. Sie gelten für jeden Entsorger gleich und bleiben, damit eingerichtete
Anlagen weiterlaufen.

## Neu in 1.4.52

- **Behoben – Kalenderende zu früh als Fehler gemeldet:** Endet ein Kalender in weniger als 30 Tagen, kam im LoxBerry-Meldebereich täglich eine Fehlermeldung, obwohl das im Dezember der Normalfall ist. Jetzt stuft die Meldung wie der Healthcheck ein: bis eine Woche vor dem letzten Termin ein einmaliger Hinweis, danach täglich eine Warnung und nach dem letzten Termin ein Fehler. Gilt noch ein anderer Kalender, bleibt es wie im Healthcheck bei einer Warnung.
- **Behoben – kurze Störung beim Entsorger als Fehler gemeldet:** Schon nach drei gescheiterten Abrufen kam eine Fehlermeldung, obwohl die gespeicherten Termine weiter galten. Jetzt kommt eine Warnung, wenn der Abruf einen Tag lang gescheitert ist, wie im Healthcheck. Sind die gespeicherten Termine schon zu alt und gelten nicht mehr, kommt schon nach drei gescheiterten Abrufen ein Fehler (eine Warnung, solange ein anderer Kalender gilt), auch wenn der LoxBerry täglich neu startet. Ein neuer Kalender ohne gespeicherte Termine wird erst nach zehn Fehlversuchen gemeldet.
- **Behoben – Meldungen nach einem Neustart doppelt:** Das Plugin merkt sich jetzt über einen Neustart des LoxBerry und über ein Update hinweg, was schon gemeldet, angesagt oder quittiert ist. Bisher kam dieselbe Meldung nach jedem Neustart noch einmal, und eine quittierte Tonne wurde am Abholmorgen trotzdem angesagt. Was die vorige Fassung schon gemeldet, angesagt oder quittiert hat, gilt auch nach diesem Update weiter.
- **Behoben – Jahres-Erneuerung nach einem einzigen Netzfehler als gescheitert gemeldet:** Antwortet die Seite des Entsorgers nicht oder liefert der Link fürs neue Jahr noch keinen Kalender, bleibt das Plugin wie beim noch nicht angebotenen Jahr bis zehn Tage vor dem letzten Termin still. Danach kommt ein einmaliger Hinweis, bei einem Netzfehler erst nach drei Versuchen in Folge. In der letzten Woche und nach dem letzten Termin steht der Grund in der täglichen Meldung zum Kalenderende; bisher kamen dazu jeden Tag zwei Meldungen.
- **Behoben – Speicherkarte voll:** Ist auf der Speicherkarte kein Platz mehr, kommen die Ansage und die Meldung an SignalBot am Vorabend und am Abholmorgen jetzt trotzdem, und zwar einmal. Bisher blieben sie dann ganz aus.
- Fehlende Termine der Gelben Tonne sind eine Warnung und ihr nahendes Ende ein Hinweis; bisher kam beides als Fehler.
- **Benachrichtigungen:** Wird eine Meldung eingeschaltet, während die Störung schon besteht, kommt sie nach der üblichen Wartezeit einmal; bisher blieb sie aus.
- **Healthcheck bei voller oder gesperrter Speicherkarte:** Lassen sich Daten- oder Konfigurationsordner des Plugins nicht beschreiben, nennt der Healthcheck das jetzt als Warnung.
- **LoxBerry-Benachrichtigung geht nicht mehr verloren:** Nimmt der Webserver des LoxBerry sie gerade nicht an, etwa kurz nach einem Stromausfall, versucht es das Plugin später erneut. Sie zählt im LoxBerry jetzt als Meldung dieses Plugins; bisher zählte sie als Meldung des Systems. Danach richtet sich, ob der LoxBerry dazu eine E-Mail schickt.

## Neu in 1.4.51

- **Neu – Zustand im Healthcheck des LoxBerry:** Das Plugin meldet dem LoxBerry selbst, ob es arbeitet. Geprüft wird: minütlicher Lauf, je Kalender Abruf und künftige Termine, Gelbe Tonne München, Sprachausgabe, MQTT-Gateway und Befehlsbrücke. Zu sehen ist das in LoxBerry unter *Healthcheck*.
- Fehlt in der `general.json` die Angabe, ob das MQTT-Gateway von selbst startet (LoxBerry 3.0), gilt es jetzt wie bei LoxBerry selbst als eingeschaltet. Bisher meldete das Plugin dort zu Unrecht, das Gateway sei aus.
- Eine beschädigte Einstellungsdatei wird beim Öffnen der Seite aus der Zweitschrift zurückgeholt; der beschädigte Stand bleibt als `awm.json.kaputt` liegen.
- Wird eine abgebrochene Aktualisierung wiederholt, etwa nach einem Stromausfall, kommen Einstellungen und Daten auf den Stand davor zurück.
- Springt die Uhr des LoxBerry während einer Aktualisierung zurück, ruht der Hintergrundlauf trotzdem bis zu ihrem Ende. Bisher konnte er mitten in der Aktualisierung anlaufen.

## Neu in 1.4.50

- **Gelbe Tonne München (ab 01.01.2027):** Die Gelbe Tonne am Haus leert nicht der AWM, sondern je nach Stadtteil KNETTENBRECH + GURDULIC (München-Ost) oder RMG (München-West). Im Reiter *Einstellungen* gibt es dafür den Abschnitt „Gelbe Tonne München“, ab Werk aus. Das Plugin sucht Straße und Hausnummer – aus dem AWM-Link oder aus dem Feld daneben – in den Verzeichnissen beider Firmen und trägt die Termine als Tonne „Wertstoff/Gelb“ in den gewählten Kalender ein. Ansage, MQTT, Loxone und Schaubild behandeln sie wie jede andere Tonne. Steht eine Straße in mehreren Gebieten, zeigt das Plugin sie zur Auswahl an, statt zu raten. Die Anschrift verlässt den LoxBerry dabei nicht: Die Verzeichnisse werden ganz geladen und hier durchsucht.
- **Behoben – Jahreswechsel beim AWM:** Die Warnung „Der Kalender liefert in weniger als 30 Tagen keine Termine mehr“ blieb stehen, obwohl der AWM das neue Jahr schon anbot. Der Link des AWM trägt eine Prüfsumme; mit einer nur hochgezählten Jahreszahl antwortet die Seite mit „404“. Das Plugin füllt jetzt das Formular der Abfuhrkalender-Seite mit Straße und Hausnummer aus dem bisherigen Link aus und übernimmt den Link fürs Folgejahr.
- **Das neue Jahr gilt sofort:** Ein gefundener Folgejahr-Kalender wird neben dem laufenden abgelegt, die Warnung entfällt. Der Link wird nach dem letzten Termin des alten Jahres umgestellt.
- **Grund statt Schweigen:** Misslingt die Erneuerung, steht bei der Warnung, wann der letzte Versuch war und woran er scheiterte (Seite antwortet nicht, Adresse unbekannt, Auswahl nötig, neues Jahr noch nicht angeboten). Der nächste Versuch folgt nach sechs Stunden statt am nächsten Tag.
- Eigene Sondertermine verdecken das Ende eines Kalenders nicht mehr: Für die Warnung zählt nur der Kalender selbst.

## Neu in 1.4.49

- **Neuer Reiter „Schaubild“:** Er zeigt die nächste Abfuhr je Tonne, die nächsten vier Wochen als Zeitleiste mit verschobenen und gestrichenen Tagen und je Kalender, wie weit die Daten reichen. Quittieren, Ansage, Test-Pushnachricht und Abruf lassen sich dort bedienen; das ist ab Werk gesperrt. Der Probelauf zeigt, was gesendet würde, und darunter stehen die letzten 20 Befehle.
- **Berichtigt – ungültige Angaben zur Sprachausgabe:** Steht in der Konfigurationsdatei ein ungültiger Wert (etwa der Port 0 nach einer Bearbeitung von Hand), gilt die Ansage als ausgeschaltet. Bisher arbeitete das Plugin mit dem ungültigen Wert weiter. Der Reiter *Test* nennt den Grund.
- Das Entfernungsskript erkennt das LoxBerry-Verzeichnis nur noch an, wenn darin `config/system/general.json` liegt.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.

## Neu in 1.4.48

- **Kalender löschen:** Im Reiter *Einstellungen* gibt es den Abschnitt „Kalender löschen“. Er entfernt einen Kalender mit Adresse oder Datei, Zuordnungsregeln und eigenen Terminen. Bisher ließ sich nur die Adresse leeren; ein hochgeladener Kalender blieb für immer stehen. Kalender dahinter rücken auf und bekommen eine neue Nummer; das Plugin nennt sie, damit Adressen und MQTT-Themen in Loxone angepasst werden können.
- **Datei fürs Folgejahr auf Vorrat:** Beim Hochladen lässt sich wählen, ob die Datei die bisherige ersetzt oder zusätzlich abgelegt wird. Beide Dateien gelten dann nebeneinander, gleiche Termine zählen einmal, und die Warnung vor dem Kalenderende entfällt, sobald die Folgedatei weit genug reicht. Ist das laufende Jahr vorbei und kommt wieder eine Folgedatei, rückt die bisherige an ihre Stelle.
- **Behoben – falsche Datei nach dem Verschieben:** Kalenderdateien hängen an der Nummer des Kalenders. Wurde die Adresse eines Kalenders davor geleert oder auf einem freien Platz davor eine Datei hochgeladen, zeigte ein hochgeladener Kalender die Termine eines anderen. Die Dateien ziehen jetzt mit um.

## Neu in 1.4.47

- **Täglicher Abruf vor dem Kalenderende.** Liefert ein Kalender in weniger als 30 Tagen keine Termine mehr, ruft das Plugin seine Adresse täglich ab statt nur alle „Abruf-Intervall“ Tage. Viele Entsorger stellen das Folgejahr unter derselben Adresse ein; bis 1.4.46 kam es dort erst bis zu 14 Tage später an, und bis dahin stand die Meldung „neuer Kalender nötig“ (Issue #3).
- **Neuer Befehl „Kalender jetzt abrufen“** über MQTT (`<praefix>/befehl/abrufen`, für Kalender 2 bis 4 `<praefix>/befehl/<n>/abrufen`), wie der Knopf „Jetzt abrufen“. Höchstens ein Abruf je Minute und Kalender. Der Befehl `erneuern` bleibt, was er war: die Suche nach einem neuen Link fürs Folgejahr.
- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.

## Neu in 1.4.45

- **An Nicht-Schultagen länger ruhen (Entscheidung des Hausherrn 25.11.2026):** Unter *Ruhezeiten* im Reiter *Einstellungen* steht neben „Nachts nicht sprechen“ der neue Haken „An Nicht-Schultagen länger ruhen“, ab Werk aus. Eingeschaltet endet die eigene Ruhezeit an Wochenenden, Feiertagen und in den Ferien erst zu der Uhrzeit, die im Plugin *Ferien und Feiertage* unter „Nachtruhe an Nicht-Schultagen bis“ steht (Thema `haus/ansage/nachtruhe_frei_bis`), sofern sie später liegt als „Ruhe bis“. Ob heute ein Nicht-Schultag ist, sagt dasselbe Plugin (`haus/kalender/heute/frei`); ohne es zählen Samstag und Sonntag. Das betrifft vor allem die zweite Ansage am Abholmorgen; die Erinnerung am Vorabend bleibt, wie sie ist. Der Broker wird dafür nur morgens zwischen „Ruhe bis“ und 12:00 gefragt, mit einer kurzen Sitzung. Der Schlüssel `ruhe.frei` reist mit „Einstellungen sichern“; eine ältere Sicherung ohne ihn lässt den Haken aus.

## Neu in 1.4.44

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php`.
- **Statusmeldungen an SignalBot (Auftrag des Hausherrn 23.11.2026):** Im Reiter *Einstellungen* steht unter den Sprachansagen der neue Block „Meldungen an SignalBot“, ab Werk aus. Eingeschaltet schickt das Plugin dieselben Anlässe, die es ansagen kann – je Anlass eigener Haken, auch ohne eingerichtete Ansage – als Nachricht über MQTT an das Plugin SignalBot (Thema `haus/meldung/<ordner>`, nie retained; SignalBot ab 0.9.44 mit „Meldungen unter haus/meldung annehmen“ und diesem Ordner unter „Meldungen anderer Plugins annehmen von“). Dieselbe Meldung frühestens wieder nach der eingestellten Sperre (Vorgabe 60 Minuten), „wieder da“ nur nach einer gemeldeten Störung, höchstens 10 Nachrichten je Stunde, darüber eine Sammelzeile; die Nachtruhe stellt SignalBot. Ein Text, der wie ein Zugangsdatum aussieht, geht nicht hinaus. Der Knopf „Testmeldung senden“ prüft den Weg mit Quittung, die Zeile darunter nennt die letzte. Gemeinsames Modul `meldung.php`, Texte im Abschnitt `[SIGNALMELDUNG]`.
- Gemeinsames Sicherungsmodul auf 1.3.0 nachgezogen (Einheitlichkeit, wie in der Welle Lade-Beanstandungen); am Verhalten von „Einstellungen sichern“ und „Einstellungen zurückspielen“ ändert sich nichts.

## Neu in 1.4.43

- Gemeinsames Sprachmodul auf 1.5.0 nachgezogen (Einheitlichkeit aller Linien, Entscheidung des Hausherrn 22.11.2026: Nachtruhe an Nicht-Schultagen). Die Linie rechnet mit ihrer eigenen Ruhezeit (Abschnitt „Ruhezeiten“, „Nachts nicht sprechen“); die Nachtruhe des Moduls gilt hier nicht. An ihrem Verhalten ändert sich deshalb nichts.

## Neu in 1.4.42

- Die Kopfzeile zeigt jetzt die installierte Fassung, einheitlich in allen Plugins.

## Neu in 1.4.41

- **Geändert – Takt ruht während des Updates schon in der Schale:** Der Minutentakt endet bei laufender Aktualisierung jetzt, bevor ein Programm startet. Bis 1.4.40 hielt erst das aufgerufene Skript an; Daten gingen dabei nicht verloren. Ist die Marke eine Stunde oder älter, liegt sie in der Zukunft oder enthält sie keine Unixzeit, gilt sie nicht, damit eine abgebrochene Aktualisierung den Takt nicht dauerhaft stilllegt. Alle Plugins dieser Reihe fragen die Marke mit demselben Block ab. Es wirkt schon beim Update auf diese Fassung, denn der Installer legt die Takte der neuen Fassung vor der Lücke an, und das `preupgrade.sh` der neuen Fassung legt die Marke an. Gemessen in einer Nachstellung des Update-Ablaufs auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Geändert – Befehlsbrücke 1.0.3:** Während einer Aktualisierung legen Wächter und Start der Befehlsbrücke nichts mehr an. Bis 1.0.2 entstanden in der Lücke `befehle/`, die Optionsdateien und die Sperrdatei, bevor die Marke den Start abwies. Gemessen in einer Nachstellung auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Gemeinsames Sprachmodul 1.4.4:** Das Modul bringt einen gemeinsamen Weg mit, die Einstellungen der Sprachausgabe in der Konfiguration zu prüfen: unbekannte Einträge verwerfen, jeden ungültigen Eintrag einzeln nennen und alles mit denselben Sätzen melden. Dieses Plugin ruft diesen Weg nicht auf; an seinem Verhalten ändert sich dadurch nichts. Gemessen auf dem Arbeitsrechner: Abschrift byte-gleich mit der Stammfassung 1.4.4, Abschnitt [ANSAGE] der Sprachdateien um die drei Sätze dieses Wegs ergänzt und gleich der Textdatei 1.4.4 (317 Schlüssel), Syntax unter PHP 7.4 und 8.4; am Gerät nicht gemessen.

## Neu in 1.4.40

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 1.4.39

- **Verhalten geändert – Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.2:**
  - Eine Sicherungsdatei, die ein Editor mit einer unsichtbaren Markierung am Anfang (UTF-8-BOM) gespeichert hat, wird jetzt gelesen wie ohne sie. Bis 1.4.38 wurde sie als nicht lesbare Sicherung abgewiesen.
  - Einträge der geltenden Einstellungen, die diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), fallen beim Zurückspielen weiter weg, werden jetzt aber mit ihrem Namen genannt, nie mit ihrem Wert. Bis 1.4.38 fielen sie still weg.
  - Jede unbekannte Einstellung wird in der Meldung genau einmal genannt.
  - Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- **Knopf „Dokumentation“:** `plugin.cfg` nennt jetzt `WEBSITE=` mit diesem Repository; LoxBerry übernimmt die Adresse bei der Installation und zeigt sie in der Plugin-Verwaltung als Knopf.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 1.4.38

- **Verhalten geändert – Zurückspielen nur mit Haken:** Zwischen dem Feld für die Sicherungsdatei und dem Knopf „Einstellungen zurückspielen“ steht ein Haken „Ja, die geltenden Einstellungen durch die Sicherung ersetzen“, ab Werk aus. Ohne ihn wird die Datei nicht gelesen und nichts geändert, und die Meldung sagt es. Haken, Text und die Prüfung der hochgeladenen Datei (über das Formular gekommen, höchstens 256 KB) kommen aus dem gemeinsamen Sicherungsmodul 1.1.0 und sind in allen Plugins dieser Reihe gleich.
- **Gemeinsames Sicherungsmodul 1.2.0:** Das Modul kann jetzt, was einzelne Plugins dieser Reihe bisher selbst darum herum gebaut haben (Entscheidung „Einheitlichkeit“). An diesem Plugin ändert sich dadurch nichts.
- **Gemeinsames Sicherungsmodul 1.2.1:** Ein Vermerk, der nie aus einer Sicherungsdatei kommt (etwa, dass ein Sprechtoken aus einem Nachbar-Plugin übernommen wurde), behält beim Zurückspielen seinen geltenden Wert. Bis Modul 1.2.0 ging der Vermerk `ansage_token_herkunft` dabei verloren: danach hielt das Plugin übernommene Sprechtoken für von Hand eingetragen und zog sie nicht mehr nach, wenn sie sich bei Alexa-NG oder Chromecast4lox änderten (am LoxBerry gemessen am 12.11.2026).
- **Gemeinsames Sicherungsmodul 1.2.2:** Fehlt eine Einstellung in der Sicherung und setzt das Plugin ihren Wert nach einer eigenen Übergangsregel (etwa aus einer verwandten Einstellung derselben Sicherung), bleibt dieser Wert beim Zurückspielen, und die Meldung nennt ihn als nach einer Übergangsregel abgeleitet – nicht als Werkseinstellung und nicht als bisherigen Wert. An diesem Plugin ändert sich dadurch nichts.
- **Testansage mit übernommenem Sprechtoken:** Ist das Sprechtoken für Alexa-NG oder Chromecast 4 Lox NG hier leer, holt die echte Ansage es aus dem Nachbar-Plugin, die Testansage im Reiter *Test* tat das nicht. Echo- und Google-Lautsprecher blieben dort stumm mit „kein Token“, obwohl die Ansage sie erreicht hätte. Jetzt spricht die Testansage mit demselben Block wie die echte Ansage; gespeichert wird dabei nichts. Am LoxBerry gemessen am 13.11.2026 an AWM-Abfuhr 1.4.38: Mit geleerten Token meldete die Testansage bei Echo und Google „kein Token“, die echte Ansage gleich danach holte die Token und erreichte Google.
- Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt; am Gerät nicht gemessen.

## Neu in 1.4.37

- **Verhalten geändert – Einstellungen sichern und zurückspielen nach der gemeinsamen Vorlage:** Die Knöpfe im Reiter *Einstellungen* arbeiten jetzt mit demselben Sicherungsmodul wie die übrigen Plugins dieser Reihe. Für den Anwender ändert sich:
  - Die Sicherungsdatei trägt im Kopf das Kennzeichen des Plugins (`_plugin`) und die Fassung (`_fassung`). Eine Datei eines anderen Plugins und eine Datei ohne Kennzeichen werden als Ganzes abgewiesen; es ändert sich dann nichts. Sicherungen dieses Plugins von 1.4.7 bis 1.4.36 tragen noch kein Kennzeichen; sie werden an ihrem Kopf `_hinweis` erkannt und weiter angenommen, und die Meldung sagt das. Sicherungen von 1.4.4 bis 1.4.6 hatten gar keinen Kopf; sie lassen sich von einer fremden Datei nicht sicher unterscheiden und werden seit dieser Fassung abgewiesen (bis 1.4.36 wurden sie angenommen).
  - Eine Einstellung, die diese Fassung nicht kennt, wird nicht übernommen und mit ihrem Namen gemeldet, nie mit ihrem Wert – oben in der Datei und in den Blöcken (Benachrichtigung, Sprachausgabe, Ruhezeiten, Ansagetexte, je Kalender). Die übrigen Einstellungen werden zurückgespielt. Bis 1.4.36 wies ein unbekannter Name oben die ganze Datei ab, während einer in einem Block still in die Konfiguration und die Zweitschrift ging.
  - Ein leerer Wert in der Sicherung überschreibt keinen bestehenden; der bisherige Wert bleibt, und die Meldung nennt den Namen. Bisher galt das nur für das Aktionstoken.
- Unverändert: Eine Datei mit einem unzulässigen Wert ändert gar nichts, und alle Beanstandungen werden genannt. Aktionstoken und Kalenderadressen gehören in die Datei, die Sprechtoken nicht. Nach dem Zurückspielen zieht die Zweitschrift mit, die Kalender werden neu ausgewertet, und die Meldung sagt es.
- Gemessen mit einem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt, mit den Sicherungen aller 33 Vorfassungen von 1.4.4 bis 1.4.36; am Gerät nicht gemessen.

## Neu in 1.4.36

- **Warnung „Kalender endet“ passt zur Quelle:** Liefert ein Kalender in weniger als 30 Tagen keine Termine mehr, versprach die Warnung bisher immer die automatische Jahres-Erneuerung und riet, sonst einen frischen iCal-Link zu holen. Das stimmt nur für einen Kalender mit Link. Bei einer Angabe `awb-bir:` gibt es keinen Link zu erneuern – das Plugin liest bei jedem Abruf die Seite des Entsorgers neu; die Warnung sagt jetzt, dass die Termine fürs Folgejahr dort erscheinen, sobald der Entsorger sie veröffentlicht. Bei einer hochgeladenen `.ics`-Datei sagt sie, dass die Datei fürs Folgejahr hochzuladen ist. Das gilt für den Kasten im Reiter *Einstellungen* und für die LoxBerry-Benachrichtigung. Für Kalender mit Link bleibt der Text, wie er war. Am Verhalten ändert sich nichts; die Selbstprüfung im Reiter *Test* hat dazu eine Zeile mehr. Gemessen im Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, am Gerät noch nicht.

## Neu in 1.4.35

- **Konfiguration wird nach einem Update vervollständigt:** Fehlen in `awm.json` Einstellungen, die eine neuere Fassung mitbringt, trägt der Minutentakt (`cron.php`) sie jetzt einmal in die Datei ein, vor dem ersten Lesen der Konfiguration; das Protokoll `awm.log` nennt die ergänzten Namen, keine Werte. Bisher ergänzte das Plugin fehlende Einstellungen nur beim Lesen; in die Datei kamen sie erst beim nächsten Speichern in der Oberfläche. Für `endpunkt_ein` und `mqtt_enabled` gilt dabei wie bisher die Regel für bestehende Konfigurationen (1 bzw. 0), nicht die Vorgabe einer Neuinstallation: der Endpunkt für Loxone bleibt offen, MQTT bleibt aus, wo es aus war.
- Geschrieben werden die Werte aus der Datei, wie sie dort stehen, plus die fehlenden Vorgaben, unter derselben Sperre wie das Speichern in der Oberfläche; Schlüssel, die das Plugin nicht kennt, bleiben stehen, die Zweitschrift zieht mit. Leere Objekte (`{}`) bleiben dabei leere Objekte, oben wie verschachtelt, und werden nicht zu einer leeren Liste (`[]`). Nicht angefasst werden eine fehlende oder unlesbare `awm.json`, eine ohne gültiges Aktionstoken (auch eine leere neben einer heilen Zweitschrift – das Heilen bleibt Sache der Oberfläche) und jede Datei, solange eine Aktualisierung läuft. Gemessen im Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, dazu ein echter Lauf von `cron.php` ohne Kalender; am Gerät ist es noch nicht gemessen.

## Neu in 1.4.34

- Gemeinsames Sprachmodul 1.4.3: Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 1.4.33

- **AWB Birkenfeld ohne iCal-Datei:** Der Abfallwirtschaftsbetrieb Landkreis Birkenfeld bietet keinen Kalender zum Abonnieren an (Issue #2). Statt einer Adresse trägt man jetzt `awb-bir:Straße|Ortsgemeinde` in das Feld „iCal-Adresse“ ein, zum Beispiel `awb-bir:Falkenweg|Hahnweiler`. Das Plugin liest bei jedem Abruf die Abfuhrkalender-Seite des AWB (`https://www.awb-bir.de/Service/(0)Abfuhrkalender/`), sucht dort die Straße und baut daraus einen Kalender mit ganztägigen Terminen; danach geht er durch dieselbe Prüfung wie jeder abgerufene Kalender. Eine Jahres-Erneuerung ist dafür nicht nötig, die Seite trägt die Termine der kommenden Jahre selbst.
- Die Ortsgemeinde ist nur nötig, wenn es die Straße in mehreren Gemeinden gibt. Fehlt sie dann, nennt die Meldung die Gemeinden; steht die Straße nicht im Kalender, nennt sie bis zu fünf ähnliche Namen; hat sich die Seite des AWB geändert, sagt sie das. In allen Fällen bleibt der zuletzt gespeicherte Kalender stehen.
- Die Auswertung folgt dem Home-Assistant-Modul `awb_bir_de.py` aus [waste_collection_schedule](https://github.com/mampfes/hacs_waste_collection_schedule) (MIT-Lizenz).
- Wer keine solche Angabe einträgt, merkt keinen Unterschied.

## Neu in 1.4.32

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 1.4.31

- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Sprechtoken:** Ein von Hand eingetragenes Alexa- oder Google-Token wird nicht mehr vom Token des Nachbar-Plugins überschrieben.
- **Jahreswechsel:** Die Erneuerung des Kalender-Links löscht die restlichen Termine des laufenden Jahres nicht mehr; der neue Kalender wird erst nach dem letzten offenen Termin übernommen, das Plugin meldet das einmal.
- **Abgesagte Termine:** Eine einzeln abgesagte Abholung (`STATUS:CANCELLED` mit `RECURRENCE-ID`) wird nicht mehr angesagt.
- **Serien mit Anzahl:** `COUNT` zählt jetzt auch bei Regeln mit `BYDAY` oder `BYMONTH` nur die echten Termine; solche Serien liefen vorher endlos weiter.
- **Formular:** Ein beanstandeter Tafelname bleibt zur Korrektur im Feld stehen.

## Neu in 1.4.30

- Vor einem Download wird jeder offene Ausgabepuffer geleert: PHP-Warnungen oder Reste landen nicht mehr in der heruntergeladenen Datei.

## Neu in 1.4.29

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. **Eigener Haken im Abschnitt Sprachausgabe:** „Auch auf offenen Dashboard-Tafeln ansagen“, dazu „Nur diese Tafeln“ (leer: alle offenen). Nie gesetzt heißt an, ein bewusstes Aus bleibt auch nach jedem Update. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 1.4.28

**Ab dieser Fassung sind die Sprachansagen ab Werk an, auch nach einem Update, wenn Sie die Ausgabeart nie gespeichert haben.** Eine gespeicherte Einstellung bleibt, wie sie ist, auch „aus“. **Ausschalten:** Reiter *Einstellungen*, Abschnitt Sprachausgabe, Ausgabeart **„aus“** wählen und speichern; das bleibt auch nach jedem weiteren Update aus.

* **Was angesagt wird:** Vorabend-Ansage und zweite Ansage am Abholmorgen. Ihre eigene Ruhe (nachts, Urlaub, bis Datum) bleibt, wie sie ist; dazu gilt der Schalter „Ansagen aus“.
* **Wohin:** ab Werk zugleich Loxone Music Server (braucht seine Adresse), Google-Lautsprecher über Chromecast4lox (braucht dort ein Standardgerät oder hier den Namen) und Amazon Echo über Alexa-NG. Ein Ziel, das nicht bereitsteht, wird ohne Fehler übergangen; der Reiter *Test* sagt, was ihm fehlt. Das Sprechtoken der beiden Plugins müssen Sie nicht abschreiben: Es wird übernommen, in der Konfiguration gespeichert und nachgezogen; ein von Hand eingetragenes bleibt.
* **Wann nicht:** zu Ihrer Ruhe im Reiter *Einstellungen* und solange Loxone das retained MQTT-Thema `haus/ansage/ruhe` auf 1 setzt (das gilt immer). Die Testansage im Reiter *Test* spricht immer.
* **Berichtigt:** Der Leser der Haus-Themen hat jetzt auch beim Lesen eines Pakets eine feste Frist. Meldungen im LoxBerry-Benachrichtigungszentrum gingen aus dem regelmäßigen Lauf verloren, das ist behoben.


## Neu in 1.4.27

Pflegefassung der Nachtwelle (29.10.2026) mit der Welle Mehrfach-Ziele, ohne Änderung an Abholtagen und MQTT-Werten:

* **Befehlsbrücke 1.0.2** (gemeinsame Stammfassung): Die Vorlage der MQTT-Befehle (`VQ_awm_mqtt.xml`, Reiter
  Einbindung in Loxone) kommt jetzt mit Windows-Zeilenenden (CRLF) wie die Ausfuhren der Loxone Config. Titel, Adresse
  und Befehle sind unverändert, ein Neuimport ist nicht nötig.
* **Sprachausgabe 1.2.1** (gemeinsames Modul): Sichtbar neu sind der Hinweis unter dem Feld „Sprache“, die Bezeichnung
  „Amazon Echo (Alexa-NG)“ in der Auswahl und die Tabelle der weiteren Ausgabeziele (nächster Punkt). Abfahrts-Assistent
  1.6.34, Abfuhrkalender 1.4.27 und Ferien und Feiertage 1.2.29 laden einander in denselben Prozess (Ferien-Bibliothek)
  und gehen deshalb zusammen auf 1.2.1 – bitte alle drei einspielen.
* **Mehrere Lautsprecher gleichzeitig (Sprachmodul 1.2.1):** Unter der Ausgabeart (jetzt „Ziel 1“) nimmt die Tabelle
  *Weitere Ausgabeziele (gleichzeitig)* bis zu fünf weitere Ziele auf – etwa Google-Lautsprecher (Chromecast 4 Lox NG)
  in einem Raum und Amazon Echo (Alexa-NG) in einem anderen neben dem Loxone Music Server. Die Ansage geht an alle
  eingeschalteten Ziele zugleich (eine Ansage dauert so lange wie das langsamste Ziel, höchstens 10 s, mit Sonos 30 s);
  scheitert eines, sprechen die anderen. Protokoll und Reiter Test nennen jedes Ziel, im Reiter Test gibt es je Ziel
  eine Testansage. Die bestehende Einstellung ist unverändert Ziel 1; ohne weitere Ziele verhält sich alles wie in
  1.4.26. Antwort an Loxone, MQTT-Themen und Brückenbefehl `ansage` bleiben, wie sie sind.
* **Vor einem Zurückgehen** auf 1.4.26 oder älter die weiteren Ziele entfernen: ältere Fassungen kennen die Liste nicht
  und fielen beim Laden auf die Werkseinstellung der Sprachausgabe zurück.
* **Selbstprüfung „MQTT-Gateway V2“** (Reiter Test, Pflichtzeilen): Läuft das Gateway in Fassung 2, sieht das Plugin in
  `config/system/subscriptions.json` nach, ob alle Datenpunkte der Hakenliste (Reiter Einbindung in Loxone, Schritt 2,
  auch die vier Texte) angehakt sind und `ok` „Noncached“ trägt; was fehlt, steht mit Namen da. Unter Fassung 1 trifft die Zeile nicht zu.

## Neu in 1.4.26

Haus-Themen für andere Plugins, Anwesenheit für die Vorabend-Ansage, Sonos, HTTP-Weg nur noch mit Haken – und
Korrekturen. Alles Neue ist ab Werk aus; im Haus ändert das Update nichts, bis jemand einen Haken setzt.

* **Abholtage an andere Plugins** (Reiter MQTT, ab Werk aus): `haus/abfuhr/heute`, `…/morgen` (Kennungen wie
  `rest,papier`, `keine`, ohne Aussage `-`), `…/heute_satz`, `…/morgen_satz`, `…/quittiert`, `…/tage`, zurückbehalten,
  dazu das Lebenszeichen `haus/abfuhr/zaehler` – direkt am Broker, nicht über das Gateway. Abnehmer: der
  Abfahrts-Assistent ab 1.6.31 (Satz am Abholtag). Ausschalten und Deinstallation räumen mit Rückfrage beim Broker ab.
* **Vorabend-Ansage erst, wenn jemand zu Hause ist** (Reiter Einstellungen, ab Werk aus; Quelle
  `haus/anwesenheit/jemand` des BLE-Scanners NG): ist niemand da, wartet nur die Vorabend-Ansage bis zur Ankunft plus
  drei Minuten, längstens bis 21:30 – nie die Pushnachricht. Schweigt die Quelle, gilt das bisherige Verhalten.
* **Verhalten geändert: `awm.php` nur noch mit dem Haken „HTTP-Weg für Loxone annehmen“** (Reiter Einbindung,
  „Bestehende Anlagen“). Bestehende Anlagen behalten ihn beim Update, neue Anlagen nehmen MQTT (sonst HTTP 403
  `ERR=ENDPUNKT_AUS`). Die Ansichten im Reiter Test gehen auch ohne ihn; Test-Push, Quittieren, Abrufen und Erneuern
  sind dort jetzt Knöpfe der Oberfläche statt Adressen mit Token.
* **Sonos4Lox und SonoX** als Ausgabeart (gemeinsames Sprachmodul 1.1.4, ungemessen); Befehlsbrücke 1.0.1.
* **Gateway V2:** in der Hakenliste ist `awm_ok` als „Noncached“ markiert.
* **Korrekturen:** UNTIL einer Terminserie nach RFC 5545 je Form des Beginns (ein Termin nach dem Serienende galt
  noch), Schutz vor Terminen einer alten Adresse auch nach der Jahres-Erneuerung, Zwischenordner und Protokollpfad je
  Installation (Zweitinstallation), Zweitschrift und Heilen der Konfiguration unteilbar, der Reiter Test öffnet mit
  allen Prüfungen, eigene Wiki-Seite als Hilfelink, gekapptes `cron_fehler.log`, klarere Meldungen bei eigenen Terminen
  und beim Zurückspielen nach einem Update.

## Neu in 1.4.25

Werte und Befehle über MQTT – der Weg des Musterprojekts. Der Weg über HTTP bleibt für bestehende Anlagen.

* **MQTT ab Werk eingeschaltet – nur für neue Installationen.** Eine bestehende Anlage behält ihre Einstellung
  (wer den Reiter MQTT nie gespeichert hat, bleibt bei „aus“).
* **Namenstabelle statt Importvorlage für die Werte:** Reiter „Einbindung in Loxone“, Schritt 3 nennt jeden
  Namen, unter dem das MQTT-Gateway sendet (`awm_ok`, `awm_rest_morgen`, … `awm_status_zaehler`, dazu die
  Texte `awm_text_naechste`, `awm_hinweis`, `awm_text_morgen`, `awm_text_heute`), mit Kopierknopf. In Loxone
  Config je Wert einen Virtuellen Eingang (Texte: Virtuellen Texteingang) mit genau diesem Namen anlegen,
  „Als Digitaleingang verwenden“ nicht aktivieren; der LoxBerry-Benutzer im Miniserver braucht Rechte darauf.
  Wer die Seiten aus dem Musterprojekt kopiert, bekommt die Eingänge mit. Die HTTP-Vorlagen bleiben für
  bestehende Anlagen.
* **Befehle über MQTT** (Befehlsbrücke, ab Werk aus): Haken „Befehle über MQTT annehmen“ im Reiter MQTT. Dann
  nimmt das Plugin `awm/befehl/ansage`, `…/testpush`, `…/tonne_draussen` und `…/erneuern` (Wert 1) an – für
  die Kalender 2 bis 4 `awm/befehl/<n>/ansage` und `…/<n>/erneuern`. Dieselbe Funktion wie die Adressen mit
  Aktionstoken; jeder Befehl höchstens einmal je Minute mit demselben Wert, die Quittung steht auf
  `…/quittung` und im Reiter Test, das Lebenszeichen der Brücke auf `awm/status/befehle`. Neue Vorlage
  „MQTT-Befehle“ (`VQ_awm_mqtt.xml`, Ausgang an den UDP-Eingang des Gateways).
* **Verhalten geändert: `LETZTER` ohne Kalenderdaten ist -1** – in der Loxone-Zeile (bisher 0, das zugleich
  „unbegrenzt“ heißt) und über MQTT (bisher „-“). Ohne eingerichteten Kalender gehen über MQTT jetzt auch die
  Werte des leeren Zustands hinaus (OK 0, Tage -1), wie in der Loxone-Zeile; `awm/ok` geht bei jedem
  Minutenlauf mit.
* **Reiter „Einbindung in Loxone“:** MQTT als Weg (Schritt 1 einschalten, Schritt 2 Gateway mit Hakenliste für
  Gateway V2, Schritt 3 Namenstabelle, Schritt 4 Befehle); der Weg über HTTP steht zugeklappt unter „Bestehende
  Anlagen“. Die drei Seiten aus dem Musterprojekt sind auf MQTT umgestellt: „Abfuhrkalender“ (21 Zeilen, mit
  den fertigen Sätzen im Status), „Abfuhrkalender Tonnen“ (32) und „Abfuhrkalender Erinnerung und Ansage“
  (44: dazu Nachfass um 21 Uhr und Erinnerung „Tonne reinholen“ um 19:45, beide nur mit Push-Freigabe). Wer
  die Seiten nach 1.4.24 gebaut hat, legt die Eingänge nach der Namenstabelle an und hängt sie um.
* Gerendert unter PHP 7.4, 8.4 und 8.5; die Befehlsbrücke am LoxBerry in einem Wegwerfordner mit eigener
  Broker-Attrappe geprüft, nicht an der Anlage.

## Neu in 1.4.24

Einbindung in Loxone in Vollausstattung: drei Seiten aus dem gemeinsamen Musterprojekt mit drei Bildern und
Schritt-für-Schritt-Anleitung. Die Quittierung am Vorabend gilt jetzt bis zum Abholmorgen.

* **Reiter „Einbindung in Loxone“, Schritt 6:** Statt der bisherigen Liste (14 Bausteine und die Eingänge der
  Vorlage) stehen dort die drei Seiten des
  [LoxBerry-Plugins Musterprojekts](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt), je mit
  Kasten „So übernehmen Sie diese Seite“, Tabelle, Hinweisen und Bild: „Abfuhrkalender“ (19 Zeilen: läuft das
  Plugin – Laufzähler `ZAEHLER` an einer Analogwertvalidierung und `OK` –, Kalender läuft aus, nächste Abholung,
  Jahres-Erneuerung), „Abfuhrkalender Tonnen“ (32: alle acht Tonnenarten mit morgen, heute, Tage und einem
  Status in Klartext) und „Abfuhrkalender Erinnerung und Ansage“ (34: fertige Schaltsignale „Morgen Abfuhr“ und
  „Heute Abfuhr“, Vorabend-Push, „Tonne noch nicht draußen“ mit Quittierung, Test-Push, Ansage-Taste nur bei
  Anwesenheit). Die Tabellen zeigen nur die Tonnen, die der eigene Kalender kennt; die Nummern rücken dann nach.
* **Die alte Liste meldete im Takt der Abfrage:** sechs Schwellwertschalter hinter digitalen, abgefragten
  Befehlen geben bei jeder Abfrage einen kurzen Impuls – „Push ‚Tonne rausstellen‘“, „Test-Push“ und
  „Kalender prüfen“ kamen so alle 5 Minuten. Einen stehenden LoxBerry erkannte sie nicht. Wer sie gebaut hat,
  nimmt die Seiten neu.
* **Verhalten geändert: Die Quittierung am Vorabend gilt bis zum Abholmorgen.** Bis 1.4.23 galt `?ack=1` nur
  bis Mitternacht des Tages, an dem quittiert wurde – wer am Vorabend nach dem Rausstellen quittierte, bekam die
  zweite Ansage am Abholmorgen trotzdem. Ist morgen etwas fällig, merkt sich das Plugin die Quittierung jetzt
  für den Abholtag mit: `ACK` bleibt dort bis zum Ende des Fensters der zweiten Ansage auf 1 (deren Uhrzeit plus
  10 Minuten, ab Werk 06:40), danach 0 bis zur nächsten Quittierung. Die Antwort lautet dann
  `ACK;OK=1;BIS=Abholmorgen`, sonst wie bisher `ACK;OK=1;BIS=Mitternacht`.
* **Vorlagen:** Titel des virtuellen Ausgangs und seiner vier Befehle fest deutsch („Abfuhrkalender (AWM & iCal)
  steuern“, „Ansage jetzt“, „Test-Pushnachricht“, „Quittierung Tonne draußen“, „Jahres-Erneuerung“) – auch in
  der englischen Oberfläche; die Kommentare bleiben übersetzt. Die Eingangsvorlage trägt `<v.0>` statt `<v.1>`
  (alle Werte sind ganzzahlig) und den Startwert -1 an den Tage-Befehlen `MUELL_T…` und `MUELL_TNEXT` (bisher 0,
  das dort „heute“ heißt). Suchtexte unverändert – eingelesene Vorlagen funktionieren weiter.
* Schritt 1 nennt HTTP als Weg des Musterprojekts (MQTT als Alternative mit denselben Werten), Schritt 5 den
  Laufzähler und `OK` zuerst.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 1.4.23

Gemeinsame Sprachausgabe 1.1.2.

* **Sprachausgabe 1.1.2:** gemeinsames Modul und Abschnitt [ANSAGE] mit 157 Sätzen. Die Auswahl der
  Ausgabeart nennt den Loxone Music Server jetzt „(ab Werk)“ und „aus“ schlicht „aus“ – das Modul
  weiß, dass hier ab Werk der Music Server eingestellt ist. Der eigene Hinweis unter der Auswahl
  (Zonen eines Kalenders) bleibt. Dazu aus dem Modul: eigene Sätze zu einem unbekannten Eintrag im
  Block der Sprachausgabe, Zeichenzahl bei kaputtem UTF-8 in Zeichen, die Meldung „Port abgewiesen“
  nennt das Feld nicht mehr doppelt.
* Abfuhrkalender, Abfahrts-Assistent und Ferien und Feiertage teilen sich das Modul in einem Aufruf
  (Sondertage über das Ferien-Plugin); alle drei kommen mit 1.1.2.
* Baustein-Liste unverändert – sie war schon in der Schreibweise des Leitungswerkzeugs.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 1.4.22

Kopf wie alle Hausplugins: Statusübersicht über den Reitern, Zusammenfassung oben im ersten Reiter.

* **Zusammenfassung** des Plugins in einem grünen Kasten oben im Reiter Einstellungen.
* Die Statuskacheln je Kalender über den Reitern (morgen fällig, Tage bis zur nächsten Leerung,
  Kalender bis, Alter, Abruf) bleiben, wie sie sind.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 1.4.21

Sprachausgabe in Hausform über die gemeinsame Sprachausgabe 1.1.1 (Entscheidung 40, Stufe 2).
Gemessen unter PHP 7.4 und 8.5 gegen Attrappen (Music Server, Alexa-NG, Chromecast); nicht am Gerät, nicht an
einem echten Lautsprecher.

* **Einstellungen, Abschnitt „Sprachausgabe“:** das Formular der gemeinsamen Sprachausgabe (wie Intercom und
  Raumklima). Neu in der Auswahl ist „aus“. Ab Werk bleibt es beim Loxone Music Server ohne Adresse; gespeicherte
  Einstellungen bleiben, wie sie sind. Die Zonen eines Kalenders haben wie bisher Vorrang.
* Adresse des Music Servers und Adressvorlage müssen im Heimnetz liegen. Eine andere Adresse wird beim Speichern
  und beim Zurückspielen abgewiesen und vor jedem Senden erneut geprüft (sie trüge den Ansagetext hinaus).
* Strenger als bisher: Sprache genau zwei Buchstaben, Lautstärke für Alexa-NG und Google 1 bis 100 (0 war stumm
  und galt trotzdem als gesendet), Zonen nur Zahlen, je wahlweise mit `~Lautstärke` 1 bis 100. Ein gespeicherter
  Wert, der das verletzt, wird beim nächsten Speichern beanstandet (dann wird nichts gespeichert); „Einstellungen
  sichern“ nennt ihn vorher. Eine Sicherungsdatei mit einem Sprechtoken wird jetzt abgewiesen (bisher wurde ein
  Alexa-NG-Token darin angenommen und ersetzt).
* **Testansage als Knopf im Reiter Test** (ein fester Satz mit den gespeicherten Einstellungen, für jede
  Ausgabeart; Neuladen spricht nicht erneut). Der bisherige Verweis auf `?say=1` mit dem Token entfällt dort;
  `?say=1` selbst bleibt für Loxone, mit unveränderter Antwort.
* Reiter Test: eine Zeile zur Sprachausgabe (Alexa-NG und Google wie bisher, dazu Music Server und Vorlagen mit
  eingetragener Adresse), mit der letzten Ansage. Alexa-NG antwortet jetzt binnen 10 s statt 15 s, sonst entfällt
  die Ansage.
* Protokoll: eine Zeile je Ansage, „Ansage: art=… stand=… zeichen=… http=…“ – nie Text oder Token.
* Einbindung in Loxone: Die Baustein-Liste steht in der Form, aus der das Leitungswerkzeug die Leitungen ableitet
  („I1 = #1, I2 = #2“, beim Status „V1 = …“, „ODER → Benachrichtigungs-Baustein“ für #14); die Eingänge der
  Importdatei stehen dafür als Zeilen ab #15 in der Liste.

**In Loxone:** nichts zu tun.

## Neu in 1.4.20

Gemeinsame Sprachausgabe, Ansagetext nicht mehr im Protokoll (Entscheidung 40, Stufe 1).
Gemessen am Windows-Prüfstand gegen Attrappen (Alexa-NG, Chromecast 4 Lox NG, Music Server), PHP 7.4 und
8.5; nicht am Gerät, nicht an einem echten Lautsprecher.

* **Der Ansagetext steht nicht mehr im Protokoll und nicht mehr in der Antwort von `awm.php?say=1`**, sondern nur seine
  Länge: Protokoll „Ansage gesendet: 15 Zeichen -> OK“ bzw. „Ansage gesendet (Alexa-NG): 15 Zeichen -> …“, Antwort
  `SAY;OK=1;TEXTLAENGE=86` statt `…;TEXT=<Text>`. Ausnahme: Ausgabeart Original-Audioserver – dort ist der Text die
  Antwort für Loxone Config und steht weiter als `TEXT=…` da.
* Die Sprachausgabe läuft jetzt über die gemeinsame Sprachausgabe der Plugins dieses Hauses (Datei `sprachausgabe.php`,
  dieselbe in allen Plugins mit Ansage). Einstellungen, Felder (auch die Zonen je Kalender), Testansage, Sicherungen
  und Verhalten bleiben gleich.
* Der Webport für Alexa-NG und Chromecast 4 Lox NG wird jetzt auch unter `WEBSERVER` in `general.json` gefunden.
* Der Abruf beim Music Server und bei einer eigenen Adressvorlage folgt keiner Weiterleitung mehr und gilt nur bei
  HTTP 2xx als gesendet.

**In Loxone:** Wer aus der Antwort den Ansagetext gelesen hat, bekommt jetzt `TEXTLAENGE=` (außer beim Original-Audioserver).

## Neu in 1.4.19

Ansage-3: Ausgabe über Google-Lautsprecher. Gemessen an Attrappen unter PHP 7.4 und 8.5 sowie gegen den echten Sprech-Endpunkt von Chromecast 4 Lox NG 1.3.15 (Dienst-Attrappe); die Ausgabe über Alexa NG und Music Server misst vorher = nachher gleich. Nicht am Gerät, nicht an echten Lautsprechern.

* **Neue Ausgabeart „Google-Lautsprecher (Chromecast 4 Lox NG)“** für die Ansagen, ab Werk nicht gewählt.
  Sie spricht über das eigene Plugin
  [Chromecast 4 Lox NG](https://github.com/timanders22/LoxBerry-Plugin-Chromecast4lox) ab Fassung 1.3.15
  auf Google-/Nest-Lautsprechern und Chromecasts – dieselbe Schnittstelle wie Alexa-NG.
* Eigene Felder: Gerät (leer = Standardgerät von Chromecast 4 Lox NG, auch Kommaliste, `gruppe:<Name>`,
  `alle`), Lautstärke nur für die Ansage und ein **eigenes Sprechtoken** (getrennt vom Alexa-NG-Token).
  Das Token wird wie ein Kennwort behandelt: nie angezeigt, nie in einer Adresse, im Protokoll oder in
  „Einstellungen sichern“. Ohne Sprechtoken wird die Ausgabe beanstandet und nichts gespeichert.
* Einrichtung in Chromecast 4 Lox NG: Reiter *Einstellungen*, Abschnitt *Sprachausgabe für andere Plugins*
  – einschalten (ab Werk aus) und das Sprechtoken festlegen.
* Reiter *Test*: eine Zeile prüft, ob Chromecast 4 Lox NG antwortet und das Token passt (ohne Ansage;
  sagt auch „Sprachausgabe dort aus“ und „Dienst läuft nicht“); neuer Knopf **Testansage
  (Google-Lautsprecher)** zeigt die Antwortzeile, Neuladen löst nichts ein zweites Mal aus.
* Fällt Chromecast 4 Lox NG aus, ist es nicht installiert oder älter als 1.3.15, ist die Sprachausgabe dort
  aus oder der Lautsprecher unbekannt bzw. nicht verbunden, entfällt die Ansage mit einer Protokollzeile
  (HTTP-Code und GRUND; vom Ansagetext nur die Länge) – kein stiller Wechsel auf einen anderen
  Lautsprecher, keine Wiederholung.
* Eine Sicherungsdatei mit Google-Sprechtoken wird beim Zurückspielen abgewiesen; beim Zurückspielen
  bleibt das geltende Token.

## Neu in 1.4.18

Wunsch des Hausherrn und Verbesserungsliste (`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`, Entscheidungen 19, 23 und 24).
Gemessen an Attrappen unter PHP 7.4 und 8.5; nicht am Gerät.

* **Für jeden iCal-Entsorger, nicht nur AWM München:** Neuer Anzeigename
  „Abfuhrkalender (AWM & iCal)“. README, Hilfe und Oberfläche sagen deutlich, dass
  jeder Abfuhrkalender im iCal-/ICS-Format geht (Adresse oder hochgeladene
  `.ics`-Datei). Neuer Abschnitt „Einrichtung (andere Entsorger)“ mit den
  Strategien der Jahres-Erneuerung. Ordner, Adressen (`/plugins/awmabfuhr/…`),
  MQTT-Präfix und Dateinamen bleiben unverändert.
* **Regeltitel mit Anführungszeichen:** Ein Termin-Titel wie `Tonne "Blau"` lässt
  sich jetzt zuordnen. Bisher wurde er still zu `Tonne Blau` gekürzt, und die
  Regel traf nie.
* **Nach einer Beanstandung wird nichts gespeichert:** Steuerzeichen in
  Regeltiteln sowie Anführungs- und Steuerzeichen in Stichwörtern, Ansage- und
  Termintexten (dort auch `;`) werden beanstandet statt still entfernt. Gleiches
  gilt beim Zurückspielen; „Einstellungen sichern“ warnt gelb.
* Alexa-NG als Ausgabe ohne Sprechtoken wird beanstandet statt gespeichert.

## Neu in 1.4.17

Verbesserungen aus dem Durchgang (Verbesserungsliste
`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`, Entscheidungen 16 und 19).
Gemessen an Attrappen unter PHP 7.4, 8.3 und 8.5; nicht am Gerät.

* **Neue Ausgabeart „Alexa-NG“** für Ansagen über Amazon-Echo-Geräte, ab Werk
  nicht gewählt. Voraussetzung ist das Plugin
  [Alexa-NG](https://github.com/timanders22/LoxBerry-Plugin-Alexa-NG). Das
  Sprechtoken wird wie ein Kennwort behandelt; der Reiter Test prüft Alexa-NG.
* **Neuinstallation:** Alte Einstellungen und der alte Kalender werden schon vor
  dem ersten Minutenlauf beiseitegelegt (`preinstall.sh`). Bisher galt das alte
  Token kurz weiter.
* **Nach einer Beanstandung wird nichts gespeichert:** leeres MQTT-Thema, leere
  Stichwortliste, unbekannte Regelart sowie halbe Tonnen- und Terminzeilen werden
  beanstandet statt still ersetzt oder verworfen.
* Die Befehlsvorlage für Loxone hat die Form eines virtuellen Ausgangs
  (`templateType 3`, `HintText`); die Adressen bleiben gleich.

## Neu in 1.4.16

Verbesserungen aus dem Durchgang vom 30.09.2026 (Verbesserungsliste
`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`). Gemessen an Attrappen
für Kalender und Ferien-Plugin unter PHP 7.4 und 8.5; nicht am Gerät.

* **Feiertage und Urlaub werden wieder erkannt.** Das Ferien-Plugin wird jetzt
  mit JJJJ-MM-TT gefragt. Mit FerienFeiertage bis 1.2.15 hat die Ruhezeit
  Feiertag und Urlaub bisher nie erkannt.
* **Adresswechsel:** Scheitert nach einem Wechsel der Kalenderadresse der erste
  Abruf, gelten die Daten der alten Adresse sofort als ungültig (`OK=0`, Grund
  `adresse`) – es sind die Termine einer anderen Adresse. Bei gleicher Adresse
  und vorübergehendem Fehler bleibt es beim bisherigen Verhalten.
* Die englische Oberfläche ist jetzt auch in Selbstprüfung, Feldbeschreibungen,
  Themenliste und Vorlagen englisch; Feldnamen, Suchtexte und MQTT-Themen
  bleiben unverändert. Die Kurztexte der vier alten Felder lauten jetzt z. B.
  „Papier: morgen fällig“.
* **Nach einer Beanstandung wird nichts gespeichert** – auch die übrigen Felder
  nicht (bis 1.4.15 wurden sie übernommen). Die eingetippten Werte stehen wieder
  im Formular (Einstellungen, MQTT, Tonnenzuordnung, eigene Termine), die
  beanstandeten Felder sind rot umrandet.
* „Einstellungen sichern“ warnt gelb, wenn ein Wert das Zurückspielen nicht
  bestünde; die Datei kommt trotzdem, `_warnung` nennt nur die Namen.

## Neu in 1.4.15

Die Durchsicht vom 29.09.2026 hatte vier Prüfer (Code, Oberfläche, Installer, MQTT). Jeder Punkt ist gemessen. Zu
jedem gibt es eine Gegenprobe, die an 1.4.14 rot und an 1.4.15 grün ist. Gemessen wurde mit einer Kalender-Attrappe
und einem Prüfbroker, ohne Netz.

**Sicherheit.**
- Eine Sicherung mit dem Token als Liste wurde angenommen. Danach öffnete `?token=Array` den Endpunkt für jeden im
  Heimnetz. Jetzt wird jeder Wert nach Typ geprüft. Ein gespeichertes Token, das nicht vom Plugin stammt, ergibt 403.
- Eine Sicherung ohne Token behält das geltende Token und sagt es; bisher wurde still ein neues gewürfelt.

**Kalender.**
- Eine Zeilenfaltung mitten in einem Umlaut verstümmelte die ganze Datei („GrÃ¼nschnitt“), und die Zuordnung zur Tonne
  griff nicht mehr. Jetzt wird zuerst entfaltet.
- Eine neue Kalenderadresse wird sofort abgerufen. Bisher kam bis zu 14 Tage der alte Kalender.
- Bleibt Kalenderplatz 1 leer, wirken Regeln und eigene Termine trotzdem.
- Die Jahres-Erneuerung meldet nur noch Erfolg, wenn sie wirklich etwas ersetzt hat.
- `TZID` wird ausgewertet.
- Ein Kalender mit Adresse meldet `OK=0`, wenn seine Daten älter sind als das Dreifache des Abrufabstands.
  Hochgeladene Kalender sind davon ausgenommen.
- Sofortabrufe haben eine Bremse: höchstens einer je Minute und Kalender, die Erneuerung höchstens einmal je Stunde.
- Kann das Plugin seine Merker nicht schreiben, antworten Test und Quittung mit `OK=0`, und die Ansage spricht nicht
  jede Minute.

**MQTT.**
- `letzter` ohne Daten geht als `-` hinaus, nicht als `0`, das „unbegrenzt“ hieße.
- Nach einem Wechsel des Themenpräfixes, beim Ausschalten von MQTT und beim Entfernen eines Kalenders werden die
  zurückbehaltenen Themen abgeräumt. Danach geht der volle Satz hinaus.
- Zwischen den Datagrammen liegen 5 ms. Mit vier Kalendern gingen am Prüfbroker bisher bis zu 35 von 256 verloren.
- `mqtt_subscriptions.cfg` kommt mit, und das MQTT-Gateway liest sie.

**Oberfläche.**
- Nach jedem Absenden wird umgeleitet. F5 leert das Protokoll nicht noch einmal.
- Formular und Sicherung prüfen mit denselben Regeln. Eine Uhrzeit wie `25:99` wird beanstandet; bisher kam die
  Ansage damit nie.
- Eingaben werden beanstandet, statt still zurechtgebogen zu werden.
- Der Reiter Test hat die Pflichtzeilen nach Hausstandard, jede in beide Richtungen geeicht.
- Die Selbstprüfung schreibt nicht mehr bei jedem Seitenaufruf einen Schreibfehler ins Protokoll.

**Installation.**
- Eine Neuinstallation spielt kein Token und keinen Kalender einer früheren Installation mehr ein. Sie werden als
  `.alt` beiseitegelegt und einmal genannt.
- Ein Update macht seine eigene Reparatur einer kaputten Konfiguration nicht mehr rückgängig. Bisher standen danach
  hunderte Zeilen „unlesbar“ im Protokoll.
- Alte Kalenderdateien aus einem früheren Vorgang kommen nicht mehr zurück.
- Während eines Updates lässt der Minutentakt aus.
- Die wiederhergestellte Konfiguration steht auf 0600.

## Neu in 1.4.14

Die Rückfrage beim Broker, ob früher zurückbehaltene Werte noch dastehen, liest
jetzt die Antwort auf jedes Abonnement (SUBACK) Thema für Thema. Bis 1.4.13 wurden
die Antworten nur gezählt: lehnte der Broker das Lesen ab (Rückgabe 0x80, etwa durch
eine Zugriffsregel), galt das als „nichts belegt“. Jetzt gilt ein abgelehntes oder
unvollständig beantwortetes Abonnement als „nicht zu fragen“: kein Merker „vom
Broker bestätigt“, die Altwerte werden weiter unmittelbar vor dem gültigen Wert
gelöscht, das Protokoll sagt es, und die Deinstallation leert, statt „nichts zu
leeren“ zu melden (gemessen in WSL, `Pruefung-AWM-Abfuhr-1.4.14`, Fälle S3, S4, S7,
S9, S11).

## Neu in 1.4.13

- **Nur noch drei Themen gehen zurückbehalten (retained) an den Broker:
  `audio`, `push` und `letzter`.** Alles, was allein durch die Uhr falsch
  wird — morgen, heute, „in N Tagen", die nächste Abholung, Hinweis,
  Fenster, fertige Sätze —, und jede Aussage des Plugins über sich selbst
  (`ok` „Kalenderdaten vorhanden", `abruf`) gehen flüchtig hinaus. Bis 1.4.12
  gingen 59 von 64 Themen zurückbehalten hinaus; nach einem Neustart von
  Broker oder Gateway stand dann zum Beispiel „Restmüll morgen" oder `ok=1`
  aus einem Lauf, der Tage zurücklag, als aktueller Wert im Miniserver.
  Entschieden wird jetzt über eine Positivliste — ein neues Thema geht nie
  still zurückbehalten hinaus, ein leerer Wert nie. Preis: nach einem solchen
  Neustart fehlen die flüchtigen Werte, bis der nächste volle Satz kommt
  (spätestens nach 30 Minuten).
- **Die Altwerte räumt das Plugin selbst ab.** Solange der Broker noch einen
  zurückbehaltenen Wert einer Vorfassung hält, geht unmittelbar vor dem
  gültigen Wert eine leere zurückbehaltene Nachricht hinaus. Ob das gewirkt
  hat, fragt das Plugin beim Broker nach (eigenes MQTT-Abonnement mit den
  Zugangsdaten aus der `general.json`); erst wenn er bestätigt, dass nichts
  mehr steht, wird ein Merker gesetzt. Ist der Broker nicht zu fragen, wird
  ohne Merker in jedem Lauf vor dem Wert abgeräumt — der UDP-Eingang des
  Gateways verwirft unter Last Datagramme, und das Senden meldet trotzdem
  Erfolg.
- **Die Deinstallation leert die zurückbehaltenen Themen** unter dem
  eingestellten Präfix (Kalender 1 bis 4) und liest beim Broker nach. Ist er
  nicht zu fragen, leert sie nur die eingerichteten Kalender und sagt, dass
  nicht nachgelesen wurde. Themen unter einem früher eingestellten Präfix
  bleiben stehen.
- **Ein ausgepacktes Archiv wirkt nicht mehr auf die Anlage.** Der
  Minutenlauf (`cron.php`) arbeitet nur noch aus der Installation oder mit
  ausdrücklich gesetztem `LBHOMEDIR` und `LBPPLUGINDIR`, sonst bricht er mit
  einer Meldung ab. Die Wurzelsuche verlangt `config/system/general.json`;
  die Hakenskripte und die Deinstallation warnen ohne brauchbare Wurzel,
  statt Pfade ab `/` zu bilden. Sprachdateien, die Bibliothek der Oberfläche
  und das Ferien-Plugin werden nicht mehr über Pfade ab `/` gesucht.
- **Eine Sicherung ohne Inhalt wird nicht mehr zurückgespielt,** und die
  Installation meldet nicht mehr „wiederhergestellt", wenn die Sicherung
  kaputt oder leer war. Die Jahres-Erneuerung schreibt die Konfiguration mit
  den Rechten 0600 statt 0664.

Alles in WSL nachgestellt (`Pruefung-AWM-Abfuhr-1.4.13/`, 71 Fälle), nicht
am Gerät.

## Neu in 1.4.12

**Nach einem Update fordert die Installation nicht mehr dazu auf, die iCal-URL
einzutragen, wenn die Einstellungen übernommen sind.** Bis 1.4.11 stand dieser
Rat am Ende jeder Installation. Jetzt meldet sie „Einstellungen übernommen",
sobald nach dem Zurückholen mindestens ein Kalender mit Adresse oder
hochgeladener Datei eingetragen ist. Fehlt die Zweitschrift, holt erst
`postupgrade.sh` die Einstellungen zurück und meldet dort, ob es gelang;
scheitert es, erscheint der Rat als Warnung. In WSL nachgestellt
(`Pruefung-AWM-Abfuhr-1.4.12/`), nicht am Gerät.

## Neu in 1.4.10

- **Tabellen mit Eingabefeldern rollen seitlich, statt abgeschnitten zu werden.**
  Die Oberfläche von LoxBerry schneidet breite Inhalte ab, ohne dass die Seite
  seitlich rollt; an BatterieBMS waren so zwei Einstellungen je Speicher nicht
  erreichbar. Diese Tabellen stehen jetzt im Rollbehälter der Hausform.

## Neu in 1.4.9

- **Es gehen nur noch die Themen hinaus, deren Wert sich geändert hat.** Bis
  1.4.8 schickte jede Änderung irgendeines Wertes den **ganzen** Satz — 61
  Datagramme in einem Stoß. Am Gerät gemessen (16.09.2026): der
  Empfangspuffer des MQTT-Gateways auf Port 11884 steht dauerhaft bei rund
  46 kB, und der Kernel hat **1 146 176 von 6 933 061 Datagrammen verworfen —
  16,5 %**. In einer Mitschrift über zwei Minutenläufe kamen 62 der 64 Themen
  an; zwei fehlten. Der Absender merkt davon nichts: `sendto()` meldet auch
  für ein verworfenes Datagramm Erfolg.

  Seit 1.4.8 gehen die Zustände zurückbehalten hinaus — und damit wird aus
  einem verlorenen Datagramm ein Schaden, den man nicht sieht: im Broker
  bleibt der **alte** Wert stehen und sieht aus wie der aktuelle, bis der
  nächste Vollversand kommt.

  Gemessen an einem eigenen UDP-Fänger, beide PHP-Fassungen:

  | Lauf | bis 1.4.8 | ab 1.4.9 |
  |---|---|---|
  | nichts geändert | 3 (nur Lebenszeichen) | 3 |
  | ein Wert geändert | **64** | **4** — Lebenszeichen und das eine Thema |
  | alle 30 Minuten | 64 | 64 |
  | erster Lauf nach dem Update | 64 | 64 |

  Der volle Satz alle 30 Minuten bleibt: ein neu aufgesetzter Broker hat die
  zurückbehaltenen Werte sonst nicht. Der Merker wird nur fortgeschrieben,
  wenn wirklich etwas hinausging — sonst gälte ein Lauf ohne Broker als
  erledigt, und Felder, die tagelang gleich stehen, fehlten dauerhaft.
  Bauart von ACTiKamera 1.9.19.

- **Die drei `.cfg` tragen jetzt LF** statt CRLF. Hausbrauch in Plugin-Ordnern
  seit dem 13.09.2026; das Freigabetor meldete sie. Am Inhalt ändert sich
  nichts.

## Neu in 1.4.8

- **Das Auswahlfeld zeichnet seinen Pfeil selbst.** Bis 1.4.7 kam er von der
  Oberfläche des LoxBerry. Am 05.09.2026 am Gerät gemessen (LoxBerry 4.0.0.15,
  `system/css/components.css`): deren Regel `.lb-content select`
  gibt es erst seit der neuen Oberfläche, und jede eigene Feldregel mit der
  Kurzform `background:` löscht sie wieder. Darauf soll sich eine
  Plugin-Oberfläche nicht verlassen (`Regeln/04`).

- **Zustände gehen jetzt zurückbehalten (retained) an den Broker.** Bis 1.4.7
  schickte das Plugin ausnahmslos `publish`; am 06.09.2026 am Broker der
  Anlage gemessen: **0 zurückbehaltene Themen unter `awm/`**, während der
  Broker insgesamt 2 158 hielt. Nach einem Neustart des Miniservers oder des
  MQTT-Gateways standen die virtuellen Eingänge damit leer, bis der nächste
  Vollversand kam — längstens eine halbe Stunde.

  Dass der UDP-Weg des Gateways das kann, ist am Gerät im Quelltext gemessen
  (`sbin/mqttgateway.pl`: die vier Befehle `publish`, `retain`, `reconnect`,
  `save_relayed_states`). Von 64 Themen gehen **59 zurückbehalten** hinaus und
  **5 nicht**:

  | Thema | warum nicht zurückbehalten |
  |---|---|
  | `alter` | Das Alter *ist* der Zeitbezug — zurückbehalten stünde dort die Stundenzahl von damals, und genau dieses Feld soll den Ausfall anzeigen. |
  | `ptest` | Ein Testmerker mit fünf Minuten Lebensdauer. Zurückbehalten löste er nach jedem Neustart eine Test-Pushnachricht aus, deren Anlass längst vorbei ist. |
  | `status/ok`, `status/ts`, `status/zaehler` | Das Lebenszeichen zeigte zurückbehalten immer „lebt“ und beantwortete die Frage nicht mehr, für die es da ist. |

  Die Tabelle im Reiter *MQTT* nennt je Thema, ob es zurückbehalten wird, und
  fragt dafür dieselbe Funktion wie der Sender. Hausstandard: `Regeln/07`;
  Bauart übernommen von GardenaSmartSystem 1.2.5.

  **Beim Umstieg:** die zurückbehaltenen Werte entstehen mit dem ersten
  Minutenlauf nach dem Einspielen. Wer das Plugin wieder entfernt, lässt sie
  auf dem Broker zurück — sie verschwinden erst, wenn jemand auf dasselbe
  Thema eine leere zurückbehaltene Nachricht schickt.

## Funktionen

- iCal-/ICS-Import per Adresse **oder als hochgeladene Datei**, Abruf-Intervall
  einstellbar; der Kalender wird dauerhaft gespeichert und übersteht Neustarts,
  Updates und Ausfälle des Entsorger-Servers
- Rollt **Serientermine** selbst aus: `FREQ=DAILY/WEEKLY/MONTHLY/YEARLY` mit
  `INTERVAL`, `BYDAY`, `BYMONTHDAY`, `BYMONTH`, `BYSETPOS`, `WKST`, `COUNT`,
  `UNTIL`, `EXDATE`, `RDATE` und `RECURRENCE-ID`. Was das Plugin **nicht**
  auswerten kann, sagt es im Reiter *Test* — es rät nicht
- **Acht Tonnenarten**: Restmüll/Hausmüll, Bio, Papier, Wertstoff/Gelbe Tonne,
  Glas, Sperrmüll, Grünschnitt, Schadstoffe. Alle acht kommen über die
  Loxone-Zeile, MQTT, die Vorlage und die Ansage an
- **Zuordnungstabelle je Kalender**: die Oberfläche zeigt, welche Bezeichnungen
  wirklich in der Datei stehen, und was das Plugin daraus macht — samt der
  Angabe, was eine eigene Regel dabei verdrängt
- **Eigene Termine** von Hand (Weihnachtsbaum, Sperrmüll auf Abruf)
- **Loxone-Textzeile**, 1:1 kompatibel zum verbreiteten muell.php-Format
  (`MUELL;REST=..;BIO=..;PAPIER=..;DATUM=..`), erweitert um Heute-Flags,
  Tage-Zähler, Datum je Tonne, **Loxone-Zeit** zum Rechnen, die nächste
  Abholung überhaupt, Ausfallerkennung und die Melde-Merker
- **Vorabend-Ansage** und optional eine **zweite Ansage am Abholmorgen**
  („Steht die Tonne schon draußen?“), Text frei wählbar mit Platzhaltern
- **Ausgabe der Ansage**: Loxone Music Server, AudioServer4Home/MusicServer4Home,
  eine eigene URL-Vorlage, der originale Audioserver (über Loxone Config) oder —
  ab Werk nicht gewählt — **Alexa-NG**: das eigene LoxBerry-Plugin
  [LoxBerry-Plugin-Alexa-NG](https://github.com/timanders22/LoxBerry-Plugin-Alexa-NG)
  lässt Echo-Geräte sprechen. Das Plugin ruft dessen Endpunkt auf demselben
  LoxBerry per POST (`aktion=sprechen`) mit dem **Sprechtoken** aus Alexa-NG,
  einem Gerät (leer = Standardgerät) und optional einer Lautstärke. Das
  Sprechtoken wird wie ein Kennwort behandelt: nie angezeigt, nie in einer
  Adresse oder im Protokoll, nicht in „Einstellungen sichern“ (das
  Zurückspielen behält das geltende); leer lassen behält es. Antwortet
  Alexa-NG nicht, entfällt die Ansage mit Protokollzeile, und der Reiter
  *Test* sagt es
- **Ausgabe über Google-Lautsprecher** — ab Werk nicht gewählt: die Ausgabeart
  **Google-Lautsprecher (Chromecast 4 Lox NG)** spricht über das eigene Plugin
  [Chromecast 4 Lox NG](https://github.com/timanders22/LoxBerry-Plugin-Chromecast4lox) (ab Fassung 1.3.15)
  auf Google-/Nest-Lautsprechern und Chromecasts. Die Schnittstelle ist die von
  Alexa-NG: POST an `http://127.0.0.1/plugins/chromecast-4lox-ng/index.php`
  (`aktion=sprechen`) mit einem **eigenen Sprechtoken** (nicht dem von
  Alexa-NG), einem Gerät aus dessen Geräteliste (leer = Standardgerät, auch
  `gruppe:<Name>` oder `alle`) und optional einer Lautstärke nur für die Ansage.
  Einrichtung dort: Reiter *Einstellungen*, Abschnitt *Sprachausgabe für andere
  Plugins* – einschalten (ab Werk aus) und das Sprechtoken festlegen; hier die
  Ausgabe wählen und das Token eintragen. Der Reiter *Test* prüft das Token
  (ohne Ansage) und hat den Knopf **Testansage (Google-Lautsprecher)** mit der
  Antwortzeile. Fällt Chromecast 4 Lox NG aus, ist die Sprachausgabe dort aus
  oder der Name unbekannt, entfällt die Ansage mit Protokollzeile (HTTP-Code
  und GRUND, vom Text nur die Länge) – kein stiller Wechsel auf einen anderen
  Lautsprecher, keine Wiederholung. Das Token steht nie in „Einstellungen
  sichern“; eine Sicherung mit Google-Sprechtoken wird abgewiesen
- **Ruhezeiten**: nachts nicht sprechen, im Urlaub nicht sprechen (Quelle ist
  das Plugin *Ferien und Feiertage*, falls installiert), oder bis zu einem
  Datum ganz aussetzen
- **Quittierung** aus Loxone zurück ans Plugin (`?ack=1`) — danach entfällt die
  Morgen-Ansage; eine Quittierung am Vorabend gilt bis zum Abholmorgen
- **MQTT** über das LoxBerry MQTT Gateway: bei jeder Änderung, der volle Satz
  alle 30 Minuten, das Lebenszeichen (`status/ok`, `status/ts`,
  `status/zaehler`) bei jedem Minutenlauf. **Alle** Werte der Loxone-Zeile,
  dazu Hinweistext und drei fertige Sätze. Das Abo bringt das Plugin selbst
  mit: die Datei `mqtt_subscriptions.cfg` im Konfigurationsordner trägt
  `<präfix>/#`, das MQTT-Gateway (Fassung 1) liest sie selbst; beim Speichern
  und nach einem Präfixwechsel wird sie nachgeführt
- **Zwei Loxone-Vorlagen** zum Einlesen: virtuelle Eingänge (nur die Tonnen, die
  im eigenen Kalender vorkommen) und ein virtueller Ausgang für die
  auslösenden Aufrufe samt Token
- **Drei Seiten aus dem LoxBerry-Plugins Musterprojekt** im Reiter *Einbindung in
  Loxone*: läuft es und nächste Abholung, alle acht Tonnen, Erinnerung und Ansage –
  je mit Anleitung, Baustein-Liste und Bild
- **Ausfallerkennung**: Alter der Kalenderdatei, Erfolg des letzten Abrufs,
  letzter Termin im Kalender — als eigene Werte für Loxone. `OK` steht auf 0,
  sobald die Daten eines Kalenders mit Adresse älter sind als das Dreifache
  des Abruf-Intervalls (3 × Tage × 24 Stunden); `AGE` bleibt daneben
  unverändert. Hochgeladene Kalender haben keinen Abruftakt und sind davon
  ausgenommen
- **Lücken-Erkennung**: streicht der Entsorger einen Termin, ohne einen Ersatz
  zu nennen, wird das angezeigt statt verschwiegen
- **Warnungen im LoxBerry-Meldebereich** vor dem Kalenderende, bei einem Tag lang
  gescheitertem Abruf, misslungener Jahres-Erneuerung und wenn die Termine der
  Gelben Tonne fehlen oder auslaufen
- **Jahres-Erneuerung**: Endet der Kalender in weniger als 30 Tagen, versucht
  das Plugin selbst einen frischen Link — beim AWM München über das Formular
  der Abfuhrkalender-Seite, mit eigenen Strategien für Abfallplus/abfall.io,
  Jumomind/MyMüll und ATURIS; bei allen anderen Links zählt es eine Jahreszahl hoch, die genau einmal im Link steht
  (Einzelheiten unter „Einrichtung (andere Entsorger)“)
- **Gelbe Tonne München** (ab 2027, KNETTENBRECH + GURDULIC und RMG): Termine
  nach Straße und Hausnummer aus den Verzeichnissen beider Firmen, ab Werk aus
- Konfiguration, Protokoll und Kalender überleben Plugin-Updates. Bei einer
  **Neuinstallation** werden gesicherte Einstellungen und Kalender einer
  früheren Installation nicht eingespielt, sondern nach `….alt` beiseitegelegt
  (schon vor dem ersten Minutenlauf, durch `preinstall.sh`); die
  Deinstallation räumt sie ab

## Neu in 1.4.0

Diese Fassung geht auf eine zeilenweise Durchsicht mit zwei Prüfagenten
zurück. Gemessen wurde gegen den echten Parser des Plugins und gegen einen
echten AWM-Export (73 Abholtage im Jahr 2026); die Münchner Erkennung ist
danach Zeile für Zeile dieselbe geblieben.

### Was still falsch war

- **Die Loxone-Vorlage vertauschte acht Eingänge.** `MUELL_REST` war als analog
  0–365 mit der Einheit „Tage“ deklariert und führt in Wahrheit 0/1;
  `MUELL_TREST` war digital 0–1 und führt den Tage-Zähler. Loxone Config nimmt
  so eine Datei klaglos an — der Fehler fällt erst in der App auf. `WARN` trug
  außerdem den Kommentar eines anderen Feldes.
- **`EXDATE:a,b,c` in einer Zeile** ließ nur die erste Ausnahme wirken. Der
  Münchner Export schreibt ein Datum je Zeile und war davon nicht betroffen;
  wer den Kalender eines anderen Entsorgers eintrug, bekam Abholtermine
  gemeldet, die abgesagt waren.
- **`BYSETPOS`, `BYMONTH` und `FREQ=YEARLY;BYDAY`** wurden nicht ausgewertet.
  „Letzter Werktag des Monats“ traf jeden Werktag — 20 Termine im Februar statt
  einem. Genau diese Formen benutzen Entsorger für Sperrmüll, Grünschnitt und
  das Schadstoffmobil.
- **Ein Kalender mit `COUNT` lief leer, ohne dass es jemand erfuhr.** Die
  Jahreswechsel-Warnung sah nur auf `UNTIL`.
- **`RDATE`, `RECURRENCE-ID` und `STATUS:CANCELLED`** wurden nicht beachtet.
- **Ein `CHARSET=` an einer einzelnen Zeile** rechnete die ganze Datei um — aus
  „Restmülltonne“ wurde „RestmÃ¼lltonne“, und zwar dauerhaft.
- **Die Vorabend-Ansage verlangte Minutengleichheit.** Zog ein Cron-Lauf über
  die Zielminute, entfiel sie still bis zum nächsten Tag.
- **Vier der acht Tonnenarten kamen nirgends an.** Glas, Sperrmüll, Grünschnitt
  und Schadstoffe waren in der Zuordnungstabelle wählbar und blieben folgenlos.
- **HTTP und MQTT lieferten verschieden viel** — 19 gegen 23 Werte. Beide Wege
  rechnen jetzt aus derselben Funktion; sie können nicht mehr auseinanderlaufen.
- **In vier Reitern stand PHP-Quelltext wörtlich in der Seite.**
- **Die englische Sprachdatei übersetzte MQTT-Themennamen** — der
  englischsprachige Anwender abonnierte Themen, die es nicht gibt.

### Was dazugekommen ist

Die Suchtexte der Loxone-Vorlage tragen jetzt das Trennzeichen
(`\i;REST=\i\v`) und entstehen an einer einzigen Stelle. Bestehende Eingänge
ohne Semikolon funktionieren unverändert weiter.

Dazu: bis zu vier Kalender, Datei-Upload, eigene Termine, Ruhezeiten und
Urlaub, zweite Ansage, Quittierung, freie Ansagetexte, Loxone-Zeit,
Ausfallerkennung, Lücken-Erkennung, Kalenderdiagnose im Reiter *Test*,
LoxBerry-Meldungen, virtuelle Ausgangs-Vorlage, Formulartoken, und ein
`?refresh=1`, das nicht mehr ohne Token ins Netz geht.

Die Oberfläche folgt jetzt dem Hausstandard mit fünf Reitern; die
Tonnenzuordnung ist eine Einstellung und steht deshalb bei den Einstellungen.

## Endpunkte

| Aufruf | Zweck |
|---|---|
| `/plugins/awmabfuhr/awm.php` | Loxone-Zeile mit allen Werten |
| `/plugins/awmabfuhr/awm.php?debug=1` | zusätzlich alle Termine, Lücken und Abruffehler |
| `/plugins/awmabfuhr/awm.php?json=1` | kompletter Zustand als JSON |
| `/plugins/awmabfuhr/awm.php?text=1` | drei fertige Sätze und der Hinweistext |
| `/plugins/awmabfuhr/awm.php?ics=1` | der gespeicherte Kalender zum Abonnieren |
| `/plugins/awmabfuhr/awm.php?say=1&token=…` | Ansage sofort abspielen **(Token nötig)**; Antwort `SAY;OK=…;TEXTLAENGE=…` (die Länge, nicht der Text), nur beim Original-Audioserver `SAY;OK=0;TEXT=…` |
| `/plugins/awmabfuhr/awm.php?ptest=1&token=…` | Test-Pushnachricht auslösen **(Token nötig)** |
| `/plugins/awmabfuhr/awm.php?ack=1&token=…` | Quittierung „Tonne steht draußen“ **(Token nötig)**; gilt bis Mitternacht, ist morgen etwas fällig bis zum Abholmorgen (`BIS=Abholmorgen`) |
| `/plugins/awmabfuhr/awm.php?renew=1&token=…` | Jahres-Erneuerung jetzt versuchen **(Token nötig)** |
| `/plugins/awmabfuhr/awm.php?refresh=1&token=…` | Kalender sofort neu abrufen **(Token nötig)** |
| `/plugins/awmabfuhr/awm.php?selftest=1&token=…` | nur prüfen, ob das Token stimmt — löst nichts aus |

`&cal=2` wählt den zweiten Kalender, `&cal=3` den dritten — bis `&cal=4`.
Mehr Kalender kennt das Plugin nicht; eine höhere Nummer beantwortet der
Endpunkt mit der Zeile des vierten.

## Einbindung in Loxone

Der Reiter *Einbindung in Loxone* führt in sieben Schritten durch die
Einrichtung. Schritt 6 enthält die **drei Seiten des
[LoxBerry-Plugins Musterprojekts](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt)**
zum Nachbauen, je mit Anleitung, Baustein-Liste (eine Zeile je Baustein) und
Bild: läuft es und nächste Abholung, alle acht Tonnen, Erinnerung und Ansage.
Die Vorlagen für die virtuellen Eingänge und den virtuellen Ausgang stehen
darunter unter „Alles auf einmal anlegen“.

## Einrichtung (AWM München)

1. [AWM-Abfuhrkalender öffnen](https://www.awm-muenchen.de/abfall-entsorgen/muelltonnen/abfuhrkalender),
   Straße und Hausnummer eingeben, „Weiter“.
2. Auf der Ergebnisseite den iCal-Export-Link („Termine als iCal/ICS“) mit der
   rechten Maustaste kopieren.
3. Link in der Plugin-Oberfläche als „iCal-Adresse“ eintragen, speichern.
4. „Jetzt abrufen“ klicken — fertig; ab dann hält das Plugin die Termine
   automatisch aktuell.
5. Für die Gelbe Tonne (ab 2027) im Abschnitt „Gelbe Tonne München“ den Haken
   setzen und speichern. Die Anschrift nimmt das Plugin aus dem AWM-Link.

Bietet der eigene Entsorger keine dauerhafte Adresse, sondern nur eine Datei
zum Herunterladen: die Datei unter „Kalenderdatei hochladen“ übergeben.

## Einrichtung (andere Entsorger)

Das Plugin liest jeden Abfuhrkalender im iCal-/ICS-Format. Der Weg führt immer
über die Seite des eigenen Entsorgers (Stadt, Landkreis, Zweckverband); die
Anbieter der Kalendersysteme haben keine eigene Adresseingabe.

1. **iCal-Link suchen:** Auf der Abfuhrkalender-Seite des Entsorgers Ort, Straße
   und Hausnummer wählen und den Export suchen – er heißt meist „iCal“, „ICS“,
   „Kalender abonnieren“ oder „Kalender exportieren“. Den Link kopieren. Das
   Plugin nimmt nur Adressen mit `http://` oder `https://`; beginnt der Link mit
   `webcal://`, diesen Teil durch `https://` ersetzen.
2. **Eintragen:** Unter *Einstellungen → Datenquellen* als „iCal-Adresse“
   eintragen, speichern und „Jetzt abrufen“ klicken. Bis zu vier Kalender sind
   möglich (`&cal=2` bis `&cal=4`).
3. **Oder die Datei hochladen:** Gibt der Entsorger nur eine Datei zum
   Herunterladen, die `.ics`-Datei unter *Kalenderdatei hochladen* übergeben
   (höchstens 4 MB). Eine hochgeladene Datei wird weder abgerufen noch erneuert;
   zum Jahreswechsel die neue Datei hochladen.
4. **Tonnen zuordnen:** Das Plugin erkennt die Tonne am Termin-Titel. Von selbst
   erkennt es Restmüll/Hausmüll (Titel enthält „rest“ oder „hausm“), Bio,
   Papier und Wertstoff/Gelbe Tonne („wertstoff“ oder „gelbe“). Alles andere –
   etwa Glas, Sperrmüll, Grünschnitt, Schadstoffe oder eigene Namen des
   Entsorgers – wird unter *Tonnenzuordnung* zugeordnet. Die Tabelle zeigt die
   Titel, die wirklich in der Datei stehen, mit ihrer Anzahl; daneben wählt man
   die Tonne und den Vergleich („genau dieser Text“, „enthält“, „beginnt mit“).
5. Im Reiter *Test* nachsehen, was ankommt: Termine, nicht auswertbare
   Wiederholungsregeln, Abruffehler.

**Jahres-Erneuerung des Links** (Haken „Kalender-Adresse zum Jahreswechsel
automatisch erneuern“, ab Werk an): Liefert der Kalender in weniger als 30 Tagen
keine Termine mehr oder nennt ein Jahres-Parameter im Link (`year`, `jahr`,
`kalenderjahr`, `timeperiod`) ein vergangenes Jahr, sucht das Plugin selbst den
Link fürs Folgejahr: einmal am Tag, nach einem Fehlschlag wieder nach sechs
Stunden (von Hand: `?renew=1&token=…`). Die Strategie wählt es am Link:

| Link enthält | Strategie |
|---|---|
| `awm-muenchen.de` | AWM München: das Formular der Abfuhrkalender-Seite mit Straße, Hausnummer und Leerungstakt aus dem bisherigen Link ausfüllen und den Link fürs Folgejahr übernehmen |
| `abfall.io` | Abfallplus/abfall.io: das Zeitfenster `timeperiod=JJJJ0101-JJJJ1231` um ein Jahr weiterschieben |
| `jumomind` oder `mymuell` | Jumomind/MyMüll: den Parameter `year=` oder eine Jahreszahl am Ende des Pfads hochzählen |
| `abfallkalender` | ATURIS AbfallKalenderSystem: den Parameter `jahr=`, `year=` oder `kalenderjahr=` hochzählen; ohne ihn wie „allgemein“ |
| alles andere | allgemein: steht das laufende oder das vergangene Jahr **genau einmal** im Link, wird es hochgezählt; sonst geschieht nichts |

Übernommen wird ein neuer Link nur, wenn er einen Kalender mit mindestens einem
künftigen Termin liefert. Seine Termine gelten sofort neben denen des laufenden
Jahres, umgestellt wird der Link nach dem letzten Termin des alten Jahres. Steht kein Jahr im Link, bleibt er in der Regel gültig,
und es ist nichts zu erneuern. Misslingt die Erneuerung, steht der Grund bei der Warnung im Reiter
*Einstellungen*, im Protokoll und – mit dem Haken „Warnungen in den LoxBerry-Meldebereich legen“ – im
LoxBerry-Meldebereich (ein noch nicht angebotenes Jahr und ein Netzfehler erst in den letzten zehn Tagen,
ab der letzten Woche in der Meldung zum Kalenderende);
das Plugin versucht es alle sechs Stunden weiter. Wer den Link fürs neue Jahr
selbst einträgt, wartet damit bis nach dem letzten Termin des laufenden Jahres, sonst fallen dessen
restliche Termine weg.

## Datenschutz

Es sind **keine persönlichen Daten** im Plugin enthalten. Die Adresse steckt
in der lokal gespeicherten iCal-Adresse
(`config/plugins/awmabfuhr/awm.json`), beim AWM mit Straße und
Hausnummer, und – falls ausgefüllt – im Feld der Gelben Tonne in derselben Datei. Externe Verbindungen gibt es nur zum konfigurierten
Kalender-Server. Ist die Gelbe Tonne München eingeschaltet, kommen
`gelbe-tonne-muenchen-ost.de` und `rmg-gmbh.de` dazu; von dort werden die
vollständigen Verzeichnisse geladen, die Anschrift geht nicht hinaus. Beim Deinstallieren werden auch die Sicherungskopien neben
dem Plugin-Ordner entfernt — sie enthalten dieselbe Adresse und das
Aktionstoken.

## Fassung 1.4.7 — die Wiederholungsregeln, und wer etwas auslösen darf

**Sicherheit.** `?json=1&refresh=1` löste bis 1.4.6 einen Abruf beim Entsorger
aus, **ohne Aktionstoken** — und wegen `isset()` tat das sogar
`?json=1&refresh=0`. Die Prüfung stand nur im Klartext-Zweig. Sie entsteht
jetzt einmal, oben in `awm.php`, und beide Zweige benutzen sie. Ebenfalls neu:
`cron.php` liegt zwar weiterhin im unangemeldeten Baum, nimmt aber nur noch
Aufrufe von der Kommandozeile an — über HTTP war es bis 1.4.6 möglich, damit
Abruf, MQTT-Meldung, Ansage und die Jahres-Erneuerung auszulösen.

**Wiederholungsregeln nach RFC 5545.** Der Kandidatensatz entsteht jetzt je
Zeitraum — bei `FREQ=YEARLY` also je **Jahr**, nicht je Monat. Vier Formen
gingen bis 1.4.6 still daneben:

| Regel | bis 1.4.6 | jetzt |
|---|---|---|
| `FREQ=DAILY;BYDAY=MO,WE,FR` | jeden Tag | montags, mittwochs, freitags |
| `FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1` | jeden Werktag | freitags |
| `FREQ=YEARLY;BYMONTH=1,4,7,10;BYDAY=MO;BYSETPOS=1` | vier Termine im Jahr | einer |
| `FREQ=MONTHLY;BYDAY=2TH;BYSETPOS=1` | erster Donnerstag | zweiter Donnerstag |

`COUNT` wird nicht mehr nach elf Jahren abgeschnitten: eine Serie mit
`COUNT=20` und `FREQ=YEARLY` endete bis 1.4.6 beim elften Termin, und alle
späteren wurden gestrichen. Was sich an einer Regel **nicht lesen** lässt
(`BYMONTH=abc`, eine Ordnungszahl bei `FREQ=WEEKLY`), steht jetzt im Reiter
*Test* statt still zu wirken.

**Herzschlag.** Neu am Ende der Loxone-Zeile: `ZAEHLER` läuft 0…999 um und
bleibt stehen, sobald der Minutenlauf steht — auf eine Änderungsüberwachung
verdrahten. Über MQTT kommen dazu `status/ok`, `status/ts` und
`status/zaehler`; sie gehen bei **jedem** Durchgang hinaus, auch wenn sich
sonst nichts geändert hat.

**Einstellungen sichern und zurückspielen.** Die Sicherung enthält nur noch
die bekannten Schlüssel und einen lesbaren Kopf — auf einer aus einer alten
Fassung fortgeschriebenen Anlage lehnte das Zurückspielen die **eigene**
Sicherung bis 1.4.6 vollständig ab (wegen `ical_url`). Beim Zurückspielen wird
jetzt jeder **Wert** geprüft, nicht nur der Schlüsselname; danach wird der
Zustand neu berechnet und neu veröffentlicht, und die Seite sagt es.

**Kleineres.** Die Konfiguration steht auf `0600` (sie trägt Aktionstoken und
Anschrift). Die Ruhezeit vergleicht Uhrzeiten nicht mehr als Zeichenketten —
`9:00` bis `17:00` sperrte bis 1.4.6 von 0:00 bis 16:59. `AGE` zeigt wieder das
echte Alter der Kalenderdatei. Ein leerer Kalender vom Entsorger überschreibt
den guten gespeicherten Stand nicht mehr. Eine geleerte Kalender-Adresse löscht
nicht mehr die Zuordnungsregeln und die eigenen Termine dieses Kalenders. Zahlen
außerhalb ihrer Grenzen werden abgewiesen und gemeldet statt stillschweigend
gekappt. Fehlerausgabe geht ins Protokoll statt in die Seite.

## Fassung 1.4.6 — Wortlaut für das MQTT-Gateway V2

Nur Text: der Reiter *MQTT* und der Reiter *Einbindung in Loxone* nennen jetzt
den Ort im LoxBerry (*System → MQTT Gateway → Subscriptions*) und unterscheiden
Gateway-Fassung 1 von 2 und neuer. Kein PHP berührt.

## Fassung 1.4.5 — der Stat-Zwischenspeicher
Die Protokollkappung (512 000 Byte) stand in
`webfrontend/html/awm_lib.php:372`. PHP merkt sich aber die Antworten von
`stat()`: innerhalb **eines** Prozesses sieht `filesize()` die erste Größe
und danach nie wieder eine neue — `file_put_contents(…, FILE_APPEND)` macht
den Eintrag nicht ungültig. Die Kappung fällt dann still aus.

Gemessen am 29.08.2026, 20 000 Zeilen im selben Prozess:

| | ohne `clearstatcache` | mit |
|---|---|---|
| PHP 7.4.33 | 1 220 000 Byte, **nicht gekappt** | 220 332 Byte, gekappt |
| PHP 8.4.24 | 220 332 Byte, gekappt | 220 332 Byte, gekappt |

Die beiden PHP-Fassungen verhalten sich also verschieden — und LoxBerry 3.x
fährt 7.4. Wer nur unter 8.4 misst, sieht den Fehler nie. Folgen hatte das
hier nicht: die Aufrufer sind kurzlebig, und ein **frischer** Prozess kappt
richtig. Eine Funktion darf aber nicht davon abhängen, wer sie wie oft ruft.

Abhilfe: `clearstatcache(true, …)` **vor** dem Tor; der zweite Parameter
beschränkt das Leeren auf diese eine Datei. Dasselbe Muster tragen Robonect,
Saugroboter, SignalBot, Octopus, Sprachsteuerung und WärmepumpeCloud schon
länger — es ist am 29.08.2026 im ganzen Bestand nachgezogen worden.

## Lizenz

MIT — siehe [LICENSE](LICENSE).
