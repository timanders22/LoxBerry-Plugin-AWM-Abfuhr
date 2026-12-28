<?php
/**
 * Abfuhrkalender AWM Muenchen - gemeinsame Bibliothek
 *
 * Laedt iCal-/ICS-Exporte von Abfuhrkalendern - AWM Muenchen ebenso wie jeder
 * andere Entsorger in Deutschland - rollt Serientermine selbst aus (ab 1.1.0
 * FREQ=DAILY/WEEKLY/MONTHLY/YEARLY mit INTERVAL, BYDAY, BYMONTHDAY, COUNT,
 * UNTIL und EXDATE, ab 1.4.0 zusaetzlich BYMONTH, BYSETPOS, WKST, RDATE und
 * RECURRENCE-ID, siehe awm_regeln.php) und liefert:
 *   - Loxone-Textzeile (kompatibel zum klassischen muell.php-Format)
 *   - bis zu 4 Kalender (z. B. Zuhause + Ferienhaus), Auswahl per &cal=2
 *   - JSON-Zustand, MQTT ueber das LoxBerry MQTT Gateway
 *   - Vorabend-Ansage (TTS) und Push-Freigabe wie beim Abfahrtsassistenten
 *   - automatische Jahres-Erneuerung des AWM-Links (Jahr-Tausch + Scraping)
 *
 * Keine persoenlichen Daten im Code - Adressen/Kalender stecken ausschliesslich
 * in den lokal konfigurierten iCal-URLs.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 *
 * ------------------------------------------------------------------------
 * DIE WICHTIGSTE REGEL DIESER DATEI (ab 1.4.0)
 *
 * Alle ausgelieferten Werte entstehen an EINER Stelle: awm_feldliste() sagt,
 * welche Felder es gibt, awm_werte() rechnet sie aus. HTTP-Zeile, MQTT-
 * Themen und die Loxone-Vorlage lesen daraus - sie rechnen nichts selbst.
 *
 * Warum: bis 1.3.5 fehlten dem MQTT-Weg vier Werte, die es ueber HTTP gab.
 * 1.3.6 hat das fuer diese vier behoben, indem beide Wege awm_meldeflags()
 * benutzen. Gemessen am 20.08.2026 lief es danach in die andere Richtung
 * auseinander: MQTT lieferte 23 Werte, HTTP nur 19 - es fehlten hinweis und
 * die vier datum_*. Zwei Rechnungen fuer dieselbe Sache laufen immer
 * auseinander, es ist nur eine Frage der Richtung. Jetzt gibt es eine.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
date_default_timezone_set('Europe/Berlin');

/** Wartezeit bis zum naechsten Versuch, wenn der Entsorger nicht antwortet. */
define('AWM_WIEDERHOLUNG', 3600);

/** C5: Mindestabstand eines erzwungenen Abrufs je Kalender (Sekunden). Der
 *  taktmaessige Abruf zaehlt mit (Regeln/03, Vorgabe 60 s). */
define('AWM_SOFORT_ABSTAND', 60);

/** C5: Mindestabstand der Jahres-Erneuerung von Hand (?renew=1) je Kalender. */
define('AWM_RENEW_ABSTAND', 3600);
define('AWM_ABRUF_ENDE_ABSTAND', 86400);

/** Ohne gespeicherten Stand folgt der naechste Versuch nach einer Minute: Meldung ab dem zehnten Fehlschlag. */
define('AWM_ABRUF_NIE_AB', 10);

/** Naechster selbsttaetiger Versuch nach einer gescheiterten Jahres-Erneuerung. */
define('AWM_RENEW_WIEDER', 21600);

/** Kopfzeile der Kalenderdateien, die das Plugin selbst anlegt; dahinter die Kennung ihrer Quelle. */
define('AWM_QUELLZEILE', 'X-ABFUHR-QUELLE:');

/** Loxone rechnet in Sekunden seit dem 01.01.2009. */
define('AWM_LOXEPOCHE', 1230768000);

/** M5: Pause nach jedem Datagramm an den UDP-Eingang des Gateways (Mikro-
 *  sekunden). Regeln/07: der Eingang verwirft unter Stoessen 17-70 %, "mit
 *  5 ms 0 von 90". */
define('AWM_MQTT_PAUSE_US', 5000);

/** So viele Kalender bietet die Oberflaeche an (awm.php nimmt 1..9). */
define('AWM_MAX_KALENDER', 4);

/** Wie weit die Vorausschau fuer "letzter Termin" hoechstens laeuft (Tage). */
define('AWM_HORIZONT', 400);

/** So viele gestrichene Termine sieht sich die Luecken-Suche hoechstens an. */
define('AWM_LUECKEN_MAX', 200);

/**
 * Stichwoerter, an denen eine Feiertagsverschiebung zu erkennen ist.
 *
 * "achtung" steht zuerst und bleibt: so schreibt es der AWM Muenchen, und
 * daran darf sich nichts aendern. Gemessen am echten Export vom 20.08.2026:
 * "SUMMARY: Achtung: Restmuelltonne, Musterstraße 1". Die uebrigen decken die
 * Formulierungen anderer Entsorger ab. Der Anwender kann die Liste in den
 * Einstellungen ueberschreiben.
 */
define('AWM_HINWEIS_STANDARD', 'achtung, verschiebung, verschoben, feiertag, ersatztermin, ausnahme');

// Tonnenzuordnung und Wiederholungsregeln (ab 1.1.0). Liegt in einer eigenen
// Datei, damit die Aenderung gegenueber 1.0.2 an einer Stelle nachlesbar ist.
require_once __DIR__ . '/awm_regeln.php';
require_once __DIR__ . '/awm_muenchen.php';
/* Gemeinsame Sprachausgabe (Abschrift von Werkzeuge/gemeinsam/sprachausgabe.php, Nr. 36 b).
 * Seit 1.4.21 Stufe 2: Sprechen, Formular, Wertpruefung, Zeile im Reiter Test und
 * Testansage kommen aus dem Modul (Fassung 1.1.1; seit 1.4.27 Stamm 1.2.1 mit weiteren Ausgabezielen,
 * awm_mit_zielen(), Welle Mehrfach-Ziele). Liegt neben dieser Datei. Bindet diese
 * Bibliothek spaeter ferien_lib.php des Plugins Ferien und Feiertage ein und traegt jenes
 * eine eigene Abschrift, gilt die hier zuerst geladene; die Datei schuetzt sich selbst
 * gegen doppeltes Laden. */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 1.4.44)
/* 1.4.37: Gemeinsames Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, Auftrag des
 * Hausherrn 12.11.2026) - Kennzeichen, Unbekanntes verwerfen und melden, leere Werte, halb gueltige
 * Dateien und die Meldungen kommen von dort; die Beschreibung dieser Linie steht in
 * awm_sicherung_beschreibung(). Liegt neben dieser Datei und schuetzt sich gegen doppeltes Laden. */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 1.4.44, Regeln/07)
require_once __DIR__ . '/gesund.php';


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, data/plugins UND config/system/general.json traegt. Das
 * trifft die uebliche Installation genauso wie eine an einem anderen Ort -
 * und es trifft auch den Fall, dass das Plugin noch als entpacktes Archiv
 * daliegt (dann findet es nichts und gibt einen Leerstring zurueck, was der
 * Aufrufer ohnehin abfangen muss).
 *
 * general.json ist die entscheidende Bedingung. Bis 1.4.12 genuegten
 * config/plugins und webfrontend - genau diese Ordner hinterlaesst ein
 * Pruefstand auf einem Arbeitsrechner (Regeln/06, Raumklima-Vorfall). In WSL
 * gemessen (Pruefung-AWM-Abfuhr-1.4.13, Faelle H1 und H2): in einem fremden
 * Baum ohne general.json nahm diese Bibliothek den Baum als Wurzel, und
 * cron.php schrieb dort hinein.
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel in der Reihenfolge der Hausregel: erst die Umgebung, dann die
 * Suche - und danach nichts mehr.
 *
 * Ein gesetztes LBHOMEDIR gilt mit config/plugins UND data/plugins darunter -
 * general.json wird hier nicht verlangt, damit die Attrappen der
 * Pruefwerkzeuge (Werkzeuge/lb) weiter tragen. Rueckgabe '' heisst "keine
 * Wurzel"; jeder Aufrufer muss das abfangen. Bauart oc_lbhome() aus
 * Spotpreis-Octopus 1.1.12. */
function awm_lbhome()
{
    $h = getenv('LBHOMEDIR');
    if ($h && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins')) {
        return rtrim($h, '/');
    }
    return lb_wurzel_ermitteln();
}

/* Fuer cron.php: ohne Wurzel (oder aus einem ausgepackten Archiv) nichts tun,
 * eine Meldung auf stderr, Rueckgabewert 1. Steht dort VOR der Sperre, denn
 * schon die legt eine Datei an. Bauart oc_keine_wurzel_abbruch() aus
 * Spotpreis-Octopus 1.1.12. */
function awm_keine_wurzel_abbruch($programm)
{
    $p = awm_paths();
    if ($p['lbhome'] !== '') { return; }
    if ($p['archiv'] !== '') {
        fwrite(STDERR, $programm . ': Diese Datei liegt nicht in der Installation unter '
            . $p['archiv'] . "\n"
            . '(ausgepacktes Archiv oder Pruefordner). Damit nichts in die Anlage kommt,' . "\n"
            . 'wurde nichts abgerufen, nichts gesendet und nichts geschrieben.' . "\n"
            . 'Abhilfe: das Programm aus ' . $p['archiv'] . '/webfrontend/html/plugins/<ordner>' . "\n"
            . 'aufrufen oder LBHOMEDIR und LBPPLUGINDIR ausdruecklich setzen.' . "\n");
        exit(1);
    }
    fwrite(STDERR, $programm . ': Es wurde kein LoxBerry-Wurzelverzeichnis gefunden.' . "\n"
        . '$LBHOMEDIR ist nicht gesetzt, und oberhalb von ' . __DIR__ . ' traegt kein' . "\n"
        . 'Verzeichnis config/plugins, data/plugins und config/system/general.json.' . "\n"
        . 'Es wurde nichts abgerufen, nichts gesendet und nichts geschrieben.' . "\n");
    exit(1);
}

/**
 * Die Pfade - der Anlage, oder im Archivmodus die Ersatzpfade.
 *
 * Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek dort installiert
 * liegt (<Wurzel>/webfrontend/html/plugins/<ordner>, physisch verglichen)
 * oder der Aufrufer Wurzel UND Ordner ausdruecklich nennt ($LBHOMEDIR und
 * $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge mit ihrer Attrappe, und so
 * ruft die Deinstallation cron.php). Sonst ist das ein ausgepacktes Archiv
 * oder ein Pruefordner, und es gelten die Ersatzpfade im Temp-Ordner.
 *
 * Bis 1.4.12 nahm ein Archiv unterhalb einer echten Wurzel diese Wurzel und
 * den festen Namen 'awmabfuhr' - Konfiguration, Daten, Protokoll der Anlage;
 * mit $LBHOMEDIR allein, wie es am Geraet in /etc/environment steht, ebenso
 * (in WSL gemessen, Pruefung-AWM-Abfuhr-1.4.13, Faelle B1, B2, B6, B7). Und
 * ohne Wurzel lagen die Ersatzpfade im Archiv selbst - aus /webfrontend/html
 * also ab der Laufwerkswurzel, //config/awm.json (Fall C10) - mit dem
 * Zwischenspeicher /tmp/awmabfuhr DER ANLAGE (Fall B11). Bauart
 * oc_paths() aus Spotpreis-Octopus 1.1.12.
 *
 * Einmal je Prozess bestimmt: awm_daytype() setzt LBPPLUGINDIR fuer die
 * Bibliothek des Ferien-Plugins voruebergehend um - danach darf diese
 * Funktion nicht auf fremde Pfade zeigen.
 */
function awm_paths() {
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $home = awm_lbhome();
    $ordner = basename(__DIR__);        // installiert: .../html/plugins/<ordner>
    /* LBPPLUGINDIR ist die Auskunft von LoxBerry SELBST und hat Vorrang. Von
     * ihr zaehlt nur der letzte Pfadteil, und die Namen, die nachweislich
     * kein Pluginordner sind, gelten auch dort nicht. Der feste Name greift
     * nur, wo der abgeleitete kein Pluginordner sein KANN - aus dem
     * ausgepackten Archiv heisst er 'html'. */
    $nie = array('', '.', '/', 'html', 'htmlauth', 'bin', 'plugins', 'webfrontend');
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = !in_array($lbp, $nie, true);
    if ($lbp_gilt) {
        $ordner = $lbp;
    } elseif (in_array($ordner, $nie, true)) {
        $ordner = 'awmabfuhr';           // Archiv: .../webfrontend/html
    }
    $gefunden = $home;
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) { $home = ''; }
    }
    if ($home !== '') {
        $p = array(
            'config' => $home . '/config/plugins/' . $ordner . '/awm.json',
            'backup' => $home . '/config/plugins/' . $ordner . '.backup.json',
            'icsbackup' => $home . '/config/plugins/' . $ordner . '.backup.ics',
            'log' => $home . '/log/plugins/' . $ordner . '/awm.log',
            'datadir' => $home . '/data/plugins/' . $ordner,
            /* Gruppe 18 (1.4.26; A11, Entwurf 3.6): der Zwischenordner traegt den Ordnernamen - bis 1.4.25 fest
             * /tmp/awmabfuhr, und eine Zweitinstallation awmabfuhr_01 teilte Sperre, state_*.json, fetch_*.json und
             * MQTT-Merker mit der ersten (Regeln/03). Am Geraet heisst der Ordner awmabfuhr - der Pfad bleibt dort. */
            'tmp' => '/tmp/' . $ordner,
            'lbhome' => $home,
            'plugin' => $ordner,
            'general' => $home . '/config/system/general.json',
            'archiv' => '',
        );
        return $p;
    }
    /* Keine Wurzel (Entwicklung, Pruefstand, fremder Baum) oder Archivmodus:
     * die Ersatzpfade unter dem Temp-Ordner, unter einem EIGENEN Namen -
     * nie ein Pfad der Anlage, nie einer ab der Laufwerkswurzel und nie der
     * Zwischenspeicher /tmp/awmabfuhr der Anlage. cron.php steigt in beiden
     * Faellen vorher aus (awm_keine_wurzel_abbruch()); MQTT und Meldungen
     * verlangen eine Wurzel. */
    $tmp = sys_get_temp_dir() . '/awmabfuhr-archiv';
    $p = array(
        'config' => $tmp . '/awm.json',
        'backup' => $tmp . '/awm.backup.json',
        'icsbackup' => $tmp . '/awm.backup.ics',
        'log' => $tmp . '/awm.log',
        'datadir' => $tmp . '/data',
        'tmp' => $tmp,
        'lbhome' => '',
        'plugin' => $ordner,
        'general' => '',
        // Die gefundene Wurzel, wenn diese Datei NICHT darin installiert
        // liegt (Archivmodus) - fuer die Meldung; sonst leer.
        'archiv' => $gefunden,
    );
    return $p;
}

/**
 * Die Vorgabewerte - an EINER Stelle.
 *
 * Bis 1.3.8 standen sie zweimal: in awm_config() und noch einmal in
 * index.php. Zwei Listen von Vorgaben sind zwei Gelegenheiten, eine neue
 * Einstellung an einer Stelle zu vergessen - und genau dann fehlt sie im
 * Aktualisierungsfall, also auf jeder bestehenden Anlage.
 */
function awm_config_vorgaben()
{
    return array(
        'cals' => array(),
        'fetch_days' => 14,        // Abruf-Intervall in TAGEN (Kalender aendern sich selten)
        'lookahead' => 35,         // Vorschau-Fenster in Tagen
        'autorenew' => 1,          // AWM-Link zum Jahreswechsel automatisch erneuern (Best-Effort)
        'hinweis_woerter' => AWM_HINWEIS_STANDARD,
        /* Gruppe 1 / MQTT (1.4.25; Entwurf ab, E1; Hausherr 18.10.2026: "MQTT ab Werk ein, nur fuer neue
         * Installationen"): MQTT ist der Weg des Musterprojekts. Eine BESTEHENDE Konfiguration ohne diesen
         * Schluessel (der Reiter MQTT wurde nie gespeichert) behaelt "aus" - siehe awm_config(). */
        'mqtt_enabled' => 1,
        'mqtt_topic' => 'awm',
        'notify' => array(),
        'tts' => array(),
        'ruhe' => array(),
        'ansage' => array(),
        'melden' => 1,             // Warnungen in den LoxBerry-Meldebereich legen
        'aktionstoken' => '',      // schuetzt ?ptest= ?say= ?renew= ?ack= (unangemeldeter Endpunkt)
        /* Gruppe 1 / MQTT (1.4.25): Haken "Befehle ueber MQTT annehmen" der Befehlsbruecke, ab Werk aus
         * (Entwurf gemeinsam 2.3/2.11, E13). Ohne ihn startet bin/befehlsbruecke.php nicht. */
        'befehle_mqtt_ein' => 0,
        /* Gruppe 18 (1.4.26; Entscheidung Abfuhrkalender 2-4, Entwurf 2.9): alle drei ab Werk aus.
         * endpunkt_ein: awm.php antwortet nur bei 1 (Bestand beim Update 1 ueber die Lese-Regel in awm_config() und
         * postupgrade.sh, Neuinstallation 0). haus_abfuhr_ein: Anbieter haus/abfuhr/* (Regeln/07 Nr. 15, Reiter
         * MQTT). anwesenheit_ein: die Vorabend-Ansage wartet auf haus/anwesenheit/jemand (Reiter Einstellungen). */
        'endpunkt_ein' => 0,
        'haus_abfuhr_ein' => 0,
        'anwesenheit_ein' => 0,
        /* Die Tafel des Plugins Dashboard: 1 = auch dort ansagen (nie gesetzt = an), leer = alle offenen Tafeln. */
        'ansage_tafel_ein' => 1,
        'ansage_tafel_namen' => '',
        'meldung' => meld_vorgaben(awm_meld_anlaesse(), awm_meld_haken_vorgabe()),     // 1.4.44: Meldungen an SignalBot, ab Werk aus
        'schaubild' => schaubild_vorgaben(),
    );
}

function awm_config_teilvorgaben()
{
    return array(
        'notify' => array('audio' => 1, 'push' => 1, 'time' => '18:00',
                          'audio2' => 0, 'time2' => '06:30'),
        /* Nr. 36 b, Stufe 2: die Vorgaben des Blocks tts kommen aus der gemeinsamen
         * Sprachausgabe - dieselben Schluessel wie bis 1.4.20 (dazu sonos_zone/sonos_laut
         * seit Modul 1.1.0, hier ohne Wirkung). Ab Werk weiterhin "musicserver" ohne
         * Adresse. Die Sprechtoken sind Geheimnisse: nicht in der Sicherung, nie im
         * Formular. */
        'tts' => ansage_vorgaben('musicserver'),
        'ruhe' => array('urlaub' => 0, 'nachts' => 0, 'von' => '22:00', 'bis' => '07:00',
                        'bis_datum' => '', 'frei' => 0),
        'ansage' => array('vorlage' => '', 'vorlage2' => ''),
    );
}

/* ==================================================================
 * Werte pruefen - EINE Positivliste fuer Formular und Sicherungsdatei
 *
 * Bis 1.4.6 pruefte das Zurueckspielen einer Sicherung nur die
 * SCHLUESSELNAMEN. Gemessen am 05.09.2026: eine Datei mit lauter bekannten
 * Namen brachte mqtt_topic='#', fetch_days=-5, lookahead=100000 und ein
 * LEERES Aktionstoken durch - Werte, die ueber die Oberflaeche niemand
 * eintragen kann. Ein leeres Aktionstoken macht jede in Loxone eingetragene
 * Adresse still ungueltig.
 *
 * Regeln/05: "Jeder Wert der Sicherungsdatei wird geprueft, nicht nur der
 * Schluessel", und die Pruefung ist DIESELBE wie im Formular - sonst sind es
 * zwei Listen, und sie laufen auseinander.
 *
 * Die Muster enden auf \z, nicht auf $: in PCRE passt $ auch vor einem
 * Zeilenumbruch am Ende. Bis 1.4.10 nahm eine Sicherungsdatei mit
 * "aktionstoken": "abc123\n" deshalb ohne Beanstandung an, und jede in
 * Loxone eingetragene Adresse war danach stumm ungueltig (gemessen
 * 24.09.2026 unter PHP 7.4 und 8.4). Dieselbe Bauart stand im Formular
 * bei den vier Uhrzeiten (index.php) - dort ebenso berichtigt.
 *
 * Die Uhrzeiten hatten dazu einen zweiten Weg: awm_zeit_normal() trimmt,
 * geprueft wurde also die getrimmte Kopie, gespeichert aber der Rohwert
 * "18:00\n". awm_ist_zeit() verlangt deshalb, dass der Wert selbst schon
 * ohne Rand steht. awm_tagnummer() bleibt: das Urlaubsende wird vor der
 * Benutzung auf Ziffern reduziert.
 * ================================================================== */

/** Uhrzeit auf HH:MM bringen; '' wenn es keine ist. */
function awm_zeit_normal($t)
{
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim((string) $t), $m)) { return ''; }
    $h = (int) $m[1];
    $i = (int) $m[2];
    if ($h > 23 || $i > 59) { return ''; }
    return sprintf('%02d:%02d', $h, $i);
}

/** Eine Uhrzeit, so wie sie gespeichert wird - ohne Weissraum am Rand? */
function awm_ist_zeit($v)
{
    if (!is_string($v)) { return false; }
    return $v === trim($v) && awm_zeit_normal($v) !== '';
}

/**
 * Das Muster eines Aktionstokens (U2): 16 bis 64 Kleinbuchstaben und Ziffern,
 * mit \z. Der Erzeuger (awm_token_erzeugen) bildet 24 Zeichen aus a-z ohne
 * i, l, o und 2-9. Das Muster laesst das ganze kleine Alphabet und alle
 * Ziffern zu, damit ein Token einer frueheren Fassung nicht ausgesperrt wird
 * (den Erzeuger vor 1.4.4 gibt es im Arbeitsordner nicht zum Nachmessen).
 * Bis 1.4.14 wurde ein Token, das als LISTE in einer Sicherung stand, zu
 * "Array" und passte auf das alte Muster: awm.php?selftest=1&token=Array
 * antwortete SELFTEST;OK=1 (Oberflaechen-Pruefer, Befund 2).
 */
function awm_token_gueltig($t)
{
    return is_string($t) && preg_match('/^[a-z0-9]{16,64}\z/', $t) === 1;
}

/* awm_ist_host() und awm_ist_sprache() (U4/U5) sind seit 1.4.21 entfallen: Adresse und
 * Sprache der Ansage prueft die gemeinsame Sprachausgabe (ansage_wert_pruefen(): Adresse im
 * Heimnetz ohne Schraegstrich und Benutzerangabe, Sprache genau zwei Kleinbuchstaben). */

/** Eine Liste von Eintraegen, deren genannte Felder - wenn vorhanden -
 *  Zeichenketten sind (U6: Zuordnungsregeln, eigene Termine). */
function awm_ist_objektliste($v, $felder)
{
    if (!is_array($v)) { return false; }
    foreach ($v as $e) {
        if (!is_array($e)) { return false; }
        foreach ($felder as $f) {
            if (isset($e[$f]) && !is_string($e[$f])) { return false; }
        }
    }
    return true;
}

/** Taugt der Wert ueberhaupt fuer eine Konfigurationsdatei? (Form) */
function awm_wert_taugt($v)
{
    if (is_array($v)) { return true; }          // Unterbaeume prueft der Aufrufer
    if (is_object($v) || is_null($v)) { return false; }
    if (is_bool($v) || is_int($v) || is_float($v)) { return true; }
    $s = (string) $v;
    if (strlen($s) > 4096) { return false; }
    return preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $s) !== 1;
}

/** Ganze Zahl in Grenzen? */
function awm_ist_zahl($v, $min, $max)
{
    if (is_bool($v) || is_array($v) || is_null($v)) { return false; }
    if (!preg_match('/^-?\d+$/', trim((string) $v))) { return false; }
    $n = (int) $v;
    return $n >= $min && $n <= $max;
}

/** 0 oder 1? */
function awm_ist_schalter($v)
{
    return awm_ist_zahl($v, 0, 1);
}

/**
 * Ist der Wert fuer DIESEN Schluessel zulaessig?
 * Rueckgabe: '' bei Ordnung, sonst der Grund im Klartext.
 */
function awm_wert_pruefen($schluessel, $wert)
{
    /* U2 (Bauart E): eine LISTE nur fuer die Schluessel, die Unterbaeume
     * sind. Bis 1.4.14 liess awm_wert_taugt() jede Liste durch, und die
     * Einzelpruefungen machten mit (string) "Array" daraus. */
    if ($schluessel === 'meldung') {     // 1.4.44: Block der Meldungen an SignalBot (gemeinsames Modul meldung.php)
        $f = meld_block_pruefen($wert, awm_meld_anlaesse());
        return $f ? meld_beanstandung_text($f[0], awm_meld_k()) : '';
    }
    if ($schluessel === 'schaubild') {
        return implode(' ', array_map(function ($x) { return schaubild_t($x, array('t' => 'awm_t')); }, schaubild_block_pruefen($wert)));
    }
    if (is_array($wert) && !in_array($schluessel, array('cals', 'notify', 'tts', 'ruhe', 'ansage'), true)) {
        return awm_t_oder('PRUEF.G_LISTE', 'muss ein einzelner Wert sein, keine Liste');
    }
    if (!awm_wert_taugt($wert)) {
        return awm_t_oder('PRUEF.G_TAUGT', 'unzulaessiger Wert (Steuerzeichen, zu lang oder falscher Typ)');
    }
    switch ($schluessel) {
        case 'cals':
            if (!is_array($wert)) { return awm_t_oder('PRUEF.G_KEINE_LISTE', 'muss eine Liste sein'); }
            if (count($wert) > AWM_MAX_KALENDER) {
                return sprintf(awm_t_oder('PRUEF.G_ZU_VIELE', 'mehr als %d Kalender'), AWM_MAX_KALENDER);
            }
            foreach ($wert as $c) {
                if (!is_array($c)) { return awm_t_oder('PRUEF.G_EINTRAG', 'Kalendereintrag ist keine Liste'); }
                /* U6: die Unterschluessel nach Typ - bis 1.4.14 wurden
                 * name als Liste, termine[].datum als Liste und
                 * regeln[].muster als Liste angenommen, und unter 8.x stand
                 * danach bei jedem Seitenaufruf eine Warnung im
                 * php_fehler.log. */
                foreach (array('name', 'url', 'regeln_modus') as $tk) {
                    if (isset($c[$tk]) && !is_string($c[$tk])) {
                        return sprintf(awm_t_oder('PRUEF.G_CAL_TEXT', '%s eines Kalenders muss Text sein'), $tk);
                    }
                }
                $u = trim((string) (isset($c['url']) ? $c['url'] : ''));
                if ($u !== '' && !awm_kalenderadresse_ok($u)) {
                    return awm_t_oder('PRUEF.G_URL', 'Kalenderadresse ist keine http(s)-Adresse');
                }
                if (isset($c['zonen']) && !awm_ist_zonen($c['zonen'])) {
                    return awm_t_oder('PRUEF.G_CAL_ZONEN', 'Zonenangabe eines Kalenders ist unzulaessig');
                }
                foreach (array('ansage', 'hochgeladen', 'gelb') as $sk) {
                    if (isset($c[$sk]) && !is_bool($c[$sk]) && !awm_ist_schalter($c[$sk])) {
                        return sprintf(awm_t_oder('PRUEF.G_SCHALTER_K', '%s muss 0 oder 1 sein'), 'cals.' . $sk);
                    }
                }
                if ((isset($c['gelb_adresse']) && (!is_string($c['gelb_adresse']) || !awm_text_zeichen_ok($c['gelb_adresse'])))
                        || (isset($c['gelb_gebiet']) && !awm_ist_gelb_gebiet($c['gelb_gebiet']))) {
                    return awm_t_oder('PRUEF.G_CAL_GELB', 'die Angaben zur Gelben Tonne eines Kalenders sind unzulaessig');
                }
                if (isset($c['regeln']) && !awm_ist_objektliste($c['regeln'], array('muster', 'tonne', 'art'))) {
                    return awm_t_oder('PRUEF.G_CAL_REGELN', 'die Zuordnungsregeln eines Kalenders sind unzulaessig');
                }
                if (isset($c['termine']) && !awm_ist_objektliste($c['termine'], array('datum', 'tonne', 'text'))) {
                    return awm_t_oder('PRUEF.G_CAL_TERMINE', 'die eigenen Termine eines Kalenders sind unzulaessig');
                }
                /* AWM-n19b: dieselben Zeichen, die das Formular beanstandet. Bis
                 * 1.4.17 nahm das Zurueckspielen sie an, waehrend das Formular sie
                 * still entfernte. Die Form der Listen ist oben schon geprueft. */
                foreach (isset($c['regeln']) ? $c['regeln'] : array() as $r) {
                    if (isset($r['muster']) && !awm_text_zeichen_ok($r['muster'], false, false)) {   // Nr. 24
                        return awm_t_oder('PRUEF.G_CAL_REGEL_ZEICHEN',
                            'der Titel einer Zuordnungsregel enthaelt ein Steuerzeichen');
                    }
                }
                foreach (isset($c['termine']) ? $c['termine'] : array() as $t) {
                    if (isset($t['text']) && !awm_text_zeichen_ok($t['text'], true)) {
                        return awm_t_oder('PRUEF.G_CAL_TERMIN_ZEICHEN',
                            'der Text eines eigenen Termins enthaelt ein gerades Anfuehrungszeichen, ein Semikolon oder ein Steuerzeichen');
                    }
                }
            }
            return '';
        case 'fetch_days':
            return awm_ist_zahl($wert, 1, 60) ? '' : awm_t_oder('PRUEF.G_ABRUF', 'Abrufabstand ausserhalb 1..60 Tage');
        case 'lookahead':
            return awm_ist_zahl($wert, 7, 90) ? '' : awm_t_oder('PRUEF.G_VORSCHAU', 'Vorschau ausserhalb 7..90 Tage');
        case 'autorenew':
        case 'mqtt_enabled':
        case 'befehle_mqtt_ein':                       // Gruppe 1 / MQTT (1.4.25)
        case 'endpunkt_ein':                           // Gruppe 18 (1.4.26): ohne diese Zeilen fiele ein
        case 'haus_abfuhr_ein':                        // unbekannter Schluessel in "return ''" und wuerde
        case 'anwesenheit_ein':                        // ungeprueft angenommen, auch "x"
        case 'ansage_tafel_ein':
        case 'melden':
            return awm_ist_schalter($wert) ? '' : awm_t_oder('PRUEF.G_SCHALTER', 'muss 0 oder 1 sein');
        case 'ansage_tafel_namen':
            return ansage_tafel_namen_ok($wert) ? '' : awm_t_oder('PRUEF.G_TAUGT', 'unzulaessiger Wert (Steuerzeichen, zu lang oder falscher Typ)');
        case 'hinweis_woerter':
            /* Nr. 19: leer ist keine Liste. Bis 1.4.16 wurde eine leere Liste im
             * Formular still zur Standardliste; jetzt beanstanden Formular,
             * Zurueckspielen und X-3 sie gleich. */
            if (!is_string($wert)) { return awm_t_oder('PRUEF.G_TEXT', 'muss Text sein'); }
            if (!awm_text_zeichen_ok($wert)) {                  // AWM-n19b
                return awm_t_oder('PRUEF.G_ZEICHEN', 'enthaelt ein gerades Anfuehrungszeichen oder ein Steuerzeichen');
            }
            return trim($wert) !== '' ? '' : awm_t_oder('PRUEF.G_STICHWORTE', 'die Stichwortliste ist leer');
        case 'mqtt_topic':
            // Dasselbe Muster wie das MQTT-Formular. '#' und '+' sind
            // Platzhalter des Brokers und haben in einem Thema nichts zu
            // suchen, das ein Plugin selbst belegt. U2: erst der Typ.
            return is_string($wert) && preg_match('#^[A-Za-z0-9_\-/]+\z#', $wert)
                ? '' : awm_t_oder('PRUEF.G_THEMA', 'MQTT-Thema enthaelt unzulaessige Zeichen');
        case 'notify':
            if (!is_array($wert)) { return awm_t_oder('PRUEF.G_KEINE_LISTE', 'muss eine Liste sein'); }
            foreach (array('audio', 'push', 'audio2') as $k) {
                if (isset($wert[$k]) && !awm_ist_schalter($wert[$k])) {
                    return sprintf(awm_t_oder('PRUEF.G_SCHALTER_K', '%s muss 0 oder 1 sein'), $k);
                }
            }
            foreach (array('time', 'time2') as $k) {
                if (isset($wert[$k]) && !awm_ist_zeit($wert[$k])) {
                    return sprintf(awm_t_oder('PRUEF.G_ZEIT_K', '%s ist keine Uhrzeit'), $k);
                }
            }
            return '';
        case 'tts':
            if (!is_array($wert)) { return awm_t_oder('PRUEF.G_KEINE_LISTE', 'muss eine Liste sein'); }
            /* Nr. 36 b, Stufe 2: eine Sicherung dieses Plugins traegt nie ein Sprechtoken
             * (awm_sicherung_daten()). Eine Datei MIT einem wird abgewiesen - bis 1.4.20
             * wurde ein formgueltiges Alexa-NG-Token angenommen und dann ersetzt. Benannt
             * wird nur der Name, nie der Wert; "" ist keines. */
            $tm = ansage_sicherung_mangel($wert);
            if ($tm) {
                return sprintf(awm_t('TTS.SICH_TOKEN'), implode(', ', $tm));
            }
            /* Die Werte prueft das Modul wie beim Speichern und vor dem Senden (Ausgabeart,
             * Adresse und Vorlage im Heimnetz, Zonen, Lautstaerke 1-100, Sprache zwei
             * Buchstaben). Altschluessel frueherer Fassungen im Block (enabled, time,
             * system) bleiben wie bisher ungeprueft. */
            $tg = '';
            $teil = ansage_sicherung_bereinigen(array_intersect_key($wert, array_flip(awm_ansage_schluessel())));     // + ziele (1.4.27)
            if (ansage_wert_pruefen($teil, $tg, awm_ansage_modi()) === null) {
                return ansage_kennung_text($tg, awm_ansage_k());
            }
            return '';
        case 'ruhe':
            if (!is_array($wert)) { return awm_t_oder('PRUEF.G_KEINE_LISTE', 'muss eine Liste sein'); }
            foreach (array('urlaub', 'nachts', 'frei') as $k) {
                if (isset($wert[$k]) && !awm_ist_schalter($wert[$k])) {
                    return sprintf(awm_t_oder('PRUEF.G_SCHALTER_K', '%s muss 0 oder 1 sein'), $k);
                }
            }
            foreach (array('von', 'bis') as $k) {
                if (isset($wert[$k]) && !awm_ist_zeit($wert[$k])) {
                    return sprintf(awm_t_oder('PRUEF.G_RUHEZEIT_K', 'Ruhezeit %s ist keine Uhrzeit'), $k);
                }
            }
            if (isset($wert['bis_datum']) && !is_string($wert['bis_datum'])) {                  // U6
                return awm_t_oder('PRUEF.G_URLAUB', 'Urlaubsende ist kein Datum');
            }
            if (isset($wert['bis_datum']) && $wert['bis_datum'] !== ''
                    && awm_tagnummer($wert['bis_datum']) < 0) {
                return awm_t_oder('PRUEF.G_URLAUB', 'Urlaubsende ist kein Datum');
            }
            return '';
        case 'ansage':
            if (!is_array($wert)) { return awm_t_oder('PRUEF.G_KEINE_LISTE', 'muss eine Liste sein'); }
            foreach (array('vorlage', 'vorlage2') as $k) {
                if (isset($wert[$k]) && !is_string($wert[$k])) {
                    return sprintf(awm_t_oder('PRUEF.G_TEXT_K', '%s muss Text sein'), $k);
                }
                if (isset($wert[$k]) && !awm_text_zeichen_ok($wert[$k])) {        // AWM-n19b
                    return sprintf(awm_t_oder('PRUEF.G_ZEICHEN_K',
                        '%s enthaelt ein gerades Anfuehrungszeichen oder ein Steuerzeichen'), $k);
                }
            }
            return '';
        case 'aktionstoken':
            /* Ein LEERES Token in einer Sicherungsdatei heisst "kein Token
             * gesichert" und ist zulaessig - das Zurueckspielen behaelt dann
             * das geltende (U3, Regeln/05). Sonst U2: eine Zeichenkette nach
             * dem Muster des Erzeugers, mit \z (awm_token_gueltig). */
            return (is_string($wert) && ($wert === '' || awm_token_gueltig($wert)))
                ? '' : awm_t_oder('PRUEF.G_TOKEN', 'Aktionstoken passt nicht zum Muster (16 bis 64 Kleinbuchstaben und Ziffern)');
    }
    return '';
}

/** Zonenangabe des Music Servers: Nummern, Komma, Tilde, Leerzeichen. */
function awm_ist_zonen($v)
{
    return is_string($v) && preg_match('/^[0-9,~ ]*\z/', $v) === 1;
}

/**
 * Nr. 19 (AWM-n19b): Traegt der Text keines der Zeichen, die das Formular bis
 * 1.4.17 still entfernte? Gerade Anfuehrungszeichen und Steuerzeichen (auch
 * Tabulator und Zeilenumbruch); mit $semikolon zusaetzlich ';' (Texte eigener
 * Termine). Typografische Anfuehrungszeichen sind erlaubt.
 * Entscheidung 24: in REGELTITELN ist das gerade Anfuehrungszeichen erlaubt
 * ($anfuehrung = false) - der Titel kommt aus der Kalenderdatei, und die Regel
 * muss ihn mit dem Zeichen treffen; dort zaehlen nur Steuerzeichen.
 * EINE Pruefung fuer Formular, Zurueckspielen und X-3 (awm_wert_pruefen).
 */
function awm_text_zeichen_ok($s, $semikolon = false, $anfuehrung = true)
{
    if (!is_string($s)) { return false; }
    $muster = '\x00-\x1F\x7F' . ($anfuehrung ? '"' : '') . ($semikolon ? ';' : '');
    return preg_match('/[' . $muster . ']/', $s) !== 1;
}

/**
 * Konfiguration lesen.
 *
 * $anlegen darf NUR aus dem angemeldeten Bereich true sein. Bis 1.3.8 legte
 * diese Funktion bei fehlender Konfiguration das Verzeichnis an und kopierte
 * die Sicherung zurueck - und sie wird aus awm.php aufgerufen, also aus dem
 * unangemeldeten Teil. Die Hausregel verlangt zwei Zugriffswege: einen, der
 * nur liest, und einen, der bei Bedarf anlegt.
 */
/**
 * Traegt diese Datei eine Konfiguration, die sich zurueckzuspielen lohnt?
 *
 * "Inhalt" heisst nach der Hausregel zur Selbstheilung: ein lesbares
 * JSON-Objekt UND ein Geheimnis bzw. eine Einrichtung - hier das
 * Aktionstoken oder mindestens ein Kalender mit Adresse oder hochgeladener
 * Datei (dieselbe Frage wie awm_eingerichtet() in postinstall.sh, dazu das
 * Token). Gleichlautend als awm_hat_inhalt() in postinstall.sh und
 * postupgrade.sh.
 *
 * Bis 1.4.12 wurde die Zweitschrift ungeprueft ueber eine leere awm.json
 * kopiert; eine beschaedigte Zweitschrift ersetzte damit das "{}" (in WSL
 * gemessen, Pruefung-AWM-Abfuhr-1.4.13, Fall N4).
 */
function awm_zweitschrift_hat_inhalt($datei)
{
    $d = json_decode(trim((string) @file_get_contents($datei)), true);
    if (!is_array($d)) { return false; }
    if (isset($d['aktionstoken']) && is_string($d['aktionstoken'])
            && trim($d['aktionstoken']) !== '') { return true; }
    if (isset($d['ical_url']) && is_string($d['ical_url'])
            && trim($d['ical_url']) !== '') { return true; }
    foreach ((isset($d['cals']) && is_array($d['cals'])) ? $d['cals'] : array() as $c) {
        if (!is_array($c)) { continue; }
        if (isset($c['url']) && is_string($c['url']) && trim($c['url']) !== '') { return true; }
        if (!empty($c['hochgeladen'])) { return true; }
    }
    return false;
}

function awm_config($anlegen = false) {
    /* I1: die Selbstheilung liest nur $p['backup'] (<ordner>.backup.json),
     * nie die bei einer Neuinstallation beiseitegelegte <ordner>.backup.json.alt. */
    $p = awm_paths();
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    $leer = ($roh === '' || $roh === '{}' || strpos($roh, '"') === false);
    if ($leer && is_file($p['backup']) && awm_zweitschrift_hat_inhalt($p['backup'])) {
        if ($anlegen) {
            /* Wie jede andere mkdir-Stelle dieser Datei geklammert. Ohne das
             * is_dir() meldete ein Fehlerbehandler bei jedem Aufruf mit
             * vorhandenem Verzeichnis "mkdir(): File exists" - zur Laufzeit
             * folgenlos (das @ unterdrueckt es), aber eine Warnung, die
             * einmal kommt und dann nicht mehr, kostet jemanden eine Suche.
             * Reproduzierbar mit einer vorhandenen, leeren awm.json. */
            if (!is_dir(dirname($p['config']))) {
                @mkdir(dirname($p['config']), 0775, true);
            }
            /* C7: copy() uebernimmt die Rechte der Quelle nicht - bis 1.4.14
             * stand die wiederhergestellte awm.json danach auf 644 (in WSL
             * gemessen, umask 022), mit Aktionstoken und Kalenderadresse.
             * Gruppe 18 (1.4.26; A13): unteilbar ueber awm_datei_kopieren() (Rechte vor dem Inhalt, Nebendatei und
             * Umbenennen) - bis 1.4.25 @copy an Ort und Stelle: ein Abbruch hinterliess eine halbe HAUPTdatei.
             * Scheitert es, wird wie im Lesefall die Zweitschrift unmittelbar verwendet. */
            $roh = awm_datei_kopieren($p['backup'], $p['config'], 0600)
                ? trim((string) @file_get_contents($p['config']))
                : trim((string) @file_get_contents($p['backup']));
        } else {
            // Nur lesen: die Sicherung unmittelbar verwenden, ohne zu schreiben.
            $roh = trim((string) @file_get_contents($p['backup']));
        }
    }
    /* Eine vorhandene, aber UNLESBARE Datei ist ein Fehler, kein leerer
     * Zustand (Regeln/05).
     *
     * Bis 1.4.6 stand hier "json_decode($roh, true) ?: array()": ein
     * Zerlegefehler wurde lautlos zur leeren Konfiguration, und weil die
     * Leer-Erkennung oben nur auf '', '{}' und "kein Anfuehrungszeichen"
     * sieht, greift bei einer halb geschriebenen Datei auch die Zweitschrift
     * nicht. Das Plugin verhielt sich dann wie frisch installiert - ohne
     * Kalender, ohne Token -, und der naechste Klick auf "Speichern" schrieb
     * diesen Zustand fest und ueberschrieb die Zweitschrift damit. */
    $cfg = array();
    if ($roh !== '') {
        $cfg = json_decode($roh, true);
        if (!is_array($cfg)) {
            /* C13: hoechstens eine Zeile je Stunde. Bis 1.4.14 stand sie bei
             * JEDEM Aufruf von awm_config() im Protokoll - nach einem
             * gescheiterten Update 287 Zeilen in fuenf Minutenlaeufen und drei
             * Abrufen (in WSL gemessen, Installer-Pruefer 29.09.2026), und die
             * Kappung auf 200 Zeilen verdraengte jede andere Meldung. */
            awm_log_if_changed('config_unlesbar', 'Die Konfigurationsdatei ist unlesbar ('
                  . json_last_error_msg() . '). Es wird die Zweitschrift verwendet, falls es '
                  . 'eine gibt (' . date('Y-m-d H') . ' Uhr).');
            $cfg = array();
            if (is_file($p['backup'])) {
                $zweit = json_decode(trim((string) @file_get_contents($p['backup'])), true);
                if (is_array($zweit)) {
                    $cfg = $zweit;
                    if ($anlegen && awm_zweitschrift_hat_inhalt($p['backup'])
                            && awm_datei_kopieren($p['config'], $p['config'] . '.kaputt', 0600)
                            && awm_datei_kopieren($p['backup'], $p['config'], 0600)) {
                        awm_log('Die unlesbare Konfigurationsdatei liegt als ' . basename($p['config'])
                            . '.kaputt daneben, die Einstellungen kamen aus der Zweitschrift.');
                    }
                } else {
                    awm_log_if_changed('zweitschrift_unlesbar', 'Auch die Zweitschrift ist '
                        . 'unlesbar - es gelten die Vorgaben (' . date('Y-m-d H') . ' Uhr).');
                }
            }
        }
    }
    /* Gruppe 1 / MQTT (1.4.25; Entwurf ab, E1): die Vorgabe mqtt_enabled ist jetzt 1 - aber nur fuer NEUE
     * Installationen (Hausherr 18.10.2026). Eine bestehende Konfiguration, in der der Schluessel fehlt, weil der
     * Reiter MQTT nie gespeichert wurde, lief bis 1.4.24 ohne MQTT und behaelt das; "neu" ist nur eine leere
     * Konfiguration (keine Datei, "{}", ohne Zweitschrift). Gespeichert wird der Wert beim naechsten Speichern. */
    if ($cfg && !array_key_exists('mqtt_enabled', $cfg)) {
        $cfg['mqtt_enabled'] = 0;
    }
    /* Gruppe 18 (1.4.26; Entscheidung Abfuhrkalender 2, Entwurf 3.3): dieselbe Bauart fuer endpunkt_ein - eine
     * bestehende Konfiguration ohne den Schluessel (Update von 1.4.25) behaelt den HTTP-Weg (1), eine leere (keine
     * Datei, "{}") bekommt die Vorgabe 0. Jedes Speichern schreibt den Wert in die Datei; postupgrade.sh traegt ihn
     * beim Update ausdruecklich nach. */
    if ($cfg && !array_key_exists('endpunkt_ein', $cfg)) {
        $cfg['endpunkt_ein'] = 1;
    }
    $cfg += awm_config_vorgaben();
    if (!is_array($cfg['cals'])) { $cfg['cals'] = array(); }
    // Migration alter Konfigurationen (Einzel-URL / tts.enabled / fetch_hours)
    if (empty($cfg['cals']) && !empty($cfg['ical_url'])) {
        $cfg['cals'] = array(array('name' => 'Zuhause', 'url' => (string) $cfg['ical_url']));
    }
    /* 1.4.28: nie gesetzt = ab Werk EIN. Ein gespeicherter Block bekommt die Werk-Ziele nicht (die Teilvorgaben unten ergaenzen nur seine Einzelwerte). */
    if (!isset($cfg['tts']) || !is_array($cfg['tts']) || !$cfg['tts']) { $cfg['tts'] = ansage_werk_block(); }
    foreach (awm_config_teilvorgaben() as $ab => $werte) {
        if (!is_array($cfg[$ab])) { $cfg[$ab] = array(); }
    }
    if (isset($cfg['tts']['enabled']) && !isset($cfg['notify']['audio'])) {
        $cfg['notify']['audio'] = (int) $cfg['tts']['enabled'];
    }
    if (isset($cfg['tts']['time']) && !isset($cfg['notify']['time'])) {
        $cfg['notify']['time'] = (string) $cfg['tts']['time'];
    }
    if (isset($cfg['tts']['system']) && !isset($cfg['tts']['mode'])) {
        $cfg['tts']['mode'] = $cfg['tts']['system'] === 'custom' ? 'custom' : 'musicserver';
    }
    foreach (awm_config_teilvorgaben() as $ab => $werte) {
        $cfg[$ab] += $werte;
    }
    return $cfg;
}

/** Die in diesem Prozess gehaltenen Sperren (fuer awm_sperre()). */
function &awm_sperren_liste()
{
    static $l = array();
    return $l;
}

/** Sperre gegen parallele Laeufe - nach fer_sperre (FerienFeiertage): flock
 *  auf eine Sperrdatei; false = ein anderer haelt sie.
 *
 *  $warte > 0 (C9): so viele Sekunden auf die Sperre warten, statt sofort
 *  aufzugeben. Bis 1.4.14 war auch die Konfigurationssperre nicht
 *  blockierend, und awm_renew() und das Speichern der Oberflaeche schrieben
 *  AUCH OHNE sie - der Schutz, den awm_renew() verspricht, fehlte.
 *
 *  Innerhalb EINES Prozesses ist die Sperre wiedereintrittsfaehig: die
 *  Oberflaeche haelt sie fuer den ganzen Weg Lesen-Aendern-Schreiben, und
 *  aw_speichern() bzw. awm_config_speichern() nehmen sie darin noch einmal.
 *  Ein zweites flock() auf eine neue Kennung derselben Datei schluege im
 *  selben Prozess fehl. Freigeben mit awm_sperre_frei(). */
function awm_sperre($name = 'cron', $warte = 0) {
    $name = preg_replace('/[^a-z0-9_]/', '', $name);
    $l =& awm_sperren_liste();
    if (isset($l[$name])) {
        $l[$name]['n']++;
        return $l[$name]['fh'];
    }
    $f = awm_tmpdir() . '/' . $name . '.lock';
    $fh = @fopen($f, 'c');
    if ($fh === false) {
        // Nicht stillschweigend weiterlaufen: ohne Sperre ist der Schaden
        // groesser als ohne Lauf, und ohne Meldung sucht niemand danach.
        awm_log('WARNUNG: Sperrdatei ' . $f . ' laesst sich nicht oeffnen - '
              . 'Platz im Verzeichnis und Eigentuemer pruefen.');
        return false;
    }
    $bis = microtime(true) + max(0, (float) $warte);
    while (!flock($fh, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $bis) {
            fclose($fh);
            return false;
        }
        usleep(100000);
    }
    $l[$name] = array('fh' => $fh, 'n' => 1);
    return $fh;
}

/** Eine mit awm_sperre() genommene Sperre abgeben (C9). */
function awm_sperre_frei($fh)
{
    if (!$fh) { return; }
    $l =& awm_sperren_liste();
    foreach ($l as $name => $e) {
        if ($e['fh'] !== $fh) { continue; }
        $l[$name]['n']--;
        if ($l[$name]['n'] > 0) { return; }
        unset($l[$name]);
        break;
    }
    @flock($fh, LOCK_UN);
    @fclose($fh);
}

/** Stichwoerter fuer Feiertagsverschiebungen, bereinigt. Nie leer. */
function awm_hinweis_woerter() {
    $cfg = awm_config();
    $roh = trim((string) (isset($cfg['hinweis_woerter']) ? $cfg['hinweis_woerter'] : ''));
    if ($roh === '') {
        $roh = AWM_HINWEIS_STANDARD;
    }
    $out = array();
    foreach (explode(',', $roh) as $w) {
        $w = trim($w);
        if ($w !== '') { $out[] = $w; }
    }
    return $out ? $out : array('achtung');
}

/** Ist dieser Eintrag aus 'cals' ein eingerichteter Kalender (Adresse oder
 *  hochgeladene Datei)? Dieselbe Frage wie in awm_cals(). */
function awm_cal_eingerichtet($c)
{
    $c = (array) $c;
    return trim((string) (isset($c['url']) ? $c['url'] : '')) !== '' || !empty($c['hochgeladen']);
}

/**
 * Kalendernummer (1-basiert, gezaehlt wie in awm_cals()) -> Platz in 'cals'
 * (0-basiert, Reihenfolge von array_values). -1 = diese Nummer gibt es nicht.
 *
 * EINE Stelle fuer diese Rechnung (C2). Bis 1.4.14 lasen Zuordnungsregeln,
 * Regelmodus und eigene Termine den PLATZ mit der Nummer: stand auf Platz 1
 * nichts, wirkten die gespeicherten Regeln und Termine von Kalender 1 nicht
 * (gemessen: morgen=[] statt ["sperr","gruen"]). awm_renew() zaehlte nur
 * Eintraege mit Adresse und traf nach einem hochgeladenen Kalender den
 * falschen Eintrag.
 */
function awm_cal_platz($cals, $nr)
{
    $nr = (int) $nr;
    $n = 0;
    foreach (array_values(is_array($cals) ? $cals : array()) as $i => $c) {
        if (!awm_cal_eingerichtet($c)) { continue; }
        $n++;
        if ($n === $nr) { return $i; }
    }
    return -1;
}

/** Kalenderliste (nur Eintraege mit URL oder hochgeladener Datei), 1-basiert. */
function awm_cals() {
    return awm_cals_aus(awm_config());
}

/** Dieselbe Liste aus einer gegebenen Konfiguration - fuer den Vergleich
 *  vorher/nachher beim Speichern (M4). */
function awm_cals_aus($cfg) {
    $out = array();
    $n = 0;
    foreach ((isset($cfg['cals']) ? (array) $cfg['cals'] : array()) as $idx => $c) {
        $c = (array) $c;
        $url = trim((string) (isset($c['url']) ? $c['url'] : ''));
        $hoch = !empty($c['hochgeladen']);
        if ($url === '' && !$hoch) {
            continue;
        }
        $n++;
        $out[$n] = array(
            'name' => trim((string) (isset($c['name']) ? $c['name'] : '')) !== '' ? trim((string) $c['name'])
                      : sprintf(awm_t_oder('EINST.KALENDER_N', 'Kalender %d'), $n),       // U10
            'url' => $url,
            'hochgeladen' => $hoch ? 1 : 0,
            'ansage' => !empty($c['ansage']) || $n === 1 ? 1 : 0,
            'zonen' => trim((string) (isset($c['zonen']) ? $c['zonen'] : '')),
            'gelb' => !empty($c['gelb']) ? 1 : 0,
            'gelb_adresse' => trim((string) (isset($c['gelb_adresse']) ? $c['gelb_adresse'] : '')),
            'gelb_gebiet' => (string) (isset($c['gelb_gebiet']) ? $c['gelb_gebiet'] : ''),
        );
        // Kalender 1 behaelt die Ansage, sofern nichts anderes eingestellt ist.
        if ($n === 1 && isset($c['ansage'])) {
            $out[$n]['ansage'] = !empty($c['ansage']) ? 1 : 0;
        }
    }
    return $out;
}

function awm_cal($n) {
    $cals = awm_cals();
    $n = max(1, (int) $n);
    return isset($cals[$n]) ? $cals[$n] : null;
}

/** Healthcheck: nichts anlegen und nichts protokollieren. */
function awm_nur_lesen($an = null)
{
    static $ro = false;
    if ($an !== null) { $ro = (bool) $an; }
    return $ro;
}

function awm_tmpdir() {
    $p = awm_paths();
    if (!is_dir($p['tmp']) && !awm_nur_lesen()) {
        @mkdir($p['tmp'], 0775, true);
    }
    return $p['tmp'];
}

function awm_datadir() {
    $p = awm_paths();
    if (!is_dir($p['datadir']) && !awm_nur_lesen()) {
        @mkdir($p['datadir'], 0775, true);
    }
    return $p['datadir'];
}

/* ==================================================================
 * Unteilbares Schreiben
 *
 * Zwei Dinge gehen beim geradeaus geschriebenen file_put_contents schief:
 *
 * 1. Wer die Datei liest, waehrend sie geschrieben wird, sieht die Haelfte.
 *    Das betrifft hier den Zwischenspeicher state_N.json: cron.php schreibt
 *    ihn jede Minute, awm.php liest ihn im 300-s-Takt des Miniservers, und
 *    die Oberflaeche liest ihn auch. Ein halb geschriebenes JSON faellt
 *    beim Einlesen durch - der Miniserver bekommt dann eine Zeile aus
 *    frisch gerechneten, aber nicht gespeicherten Werten, oder im
 *    schlimmsten Fall Nullen.
 * 2. Ein Stromausfall mitten im Schreiben hinterlaesst eine Ruine.
 *
 * Nebendatei schreiben und umbenennen loest beides: rename() ist auf
 * demselben Dateisystem unteilbar. Wer liest, sieht entweder den alten
 * oder den neuen Stand, nie etwas dazwischen.
 * ================================================================== */

function awm_datei_schreiben($pfad, $inhalt, $rechte = 0664)
{
    $dir = dirname($pfad);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $neben = $pfad . '.neu' . getmypid();
    $inhalt = (string) $inhalt;
    $laenge = strlen($inhalt);
    /* C7: Rechte VOR dem Inhalt (Regeln/03, atomar schreiben). Bis 1.4.14
     * schrieb file_put_contents den Inhalt mit den Rechten der umask
     * (gemessen 644), chmod kam erst danach - Aktionstoken und Kalender-
     * adresse lagen einen Augenblick fuer jeden lesbar. Jetzt: leer
     * anlegen, Rechte setzen, fuellen, Laenge pruefen, auf die Platte
     * bringen, dann umbenennen. Laesst sich eine schuetzende Rechtemaske
     * (ohne Lesen fuer andere) nicht setzen, wird nicht geschrieben. */
    $fh = @fopen($neben, 'cb');
    if ($fh === false) {
        return false;
    }
    $ok = @chmod($neben, $rechte) || ($rechte & 0044) !== 0;
    $ok = $ok && @ftruncate($fh, 0);
    if ($ok) {
        $n = $laenge > 0 ? @fwrite($fh, $inhalt) : 0;
        $ok = ($n === $laenge) && @fflush($fh);
    }
    $zu = @fclose($fh);
    if (!$ok || !$zu || !@rename($neben, $pfad)) {
        @unlink($neben);
        return false;
    }
    return true;
}

/**
 * Gruppe 18 (1.4.26; A4 + A13, Entwurf 3.6): eine Datei unteilbar kopieren - ueber awm_datei_schreiben()
 * (Nebendatei mit den Rechten VOR dem Inhalt, dann Umbenennen). Ersetzt die vier Paare @copy/@chmod (Zweitschrift
 * beim Speichern, Heilen der Hauptdatei, Jahres-Erneuerung, awm_config_speichern()): copy() schrieb an Ort und Stelle
 * (gleiche Inode), und eine neu entstehende Datei stand bis zum chmod auf den Rechten der umask (gemessen 0644).
 * Rueckgabe true nur, wenn gelesen UND geschrieben wurde.
 */
function awm_datei_kopieren($von, $nach, $rechte = 0600)
{
    $roh = @file_get_contents($von);
    return ($roh === false) ? false : awm_datei_schreiben($nach, $roh, $rechte);
}

/**
 * JSON unteilbar schreiben.
 *
 * json_encode liefert bei ungueltigem UTF-8 false, und file_put_contents
 * macht daraus eine LEERE Datei - und meldet das mit der Rueckgabe 0 auch
 * noch als Erfolg. Deshalb wird das Ergebnis hier geprueft, bevor
 * ueberhaupt etwas geschrieben wird.
 */
function awm_json_schreiben($pfad, $daten, $rechte = 0664, $huebsch = false, $protokoll = true)
{
    $flaggen = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if ($huebsch) { $flaggen |= JSON_PRETTY_PRINT; }
    $js = json_encode($daten, $flaggen);
    if ($js === false || $js === '' || $js === 'null') {
        /* $protokoll = false nur fuer die Selbstpruefung, die ABSICHTLICH
         * ungueltiges UTF-8 probt (C12): bis 1.4.14 stand bei jedem Oeffnen
         * der Oberflaeche ein scheinbarer Schreibfehler im Protokoll. */
        if ($protokoll) {
            awm_log('Schreibfehler ' . basename($pfad) . ': ' . json_last_error_msg()
                    . ' - Datei bleibt unveraendert');
        }
        return false;
    }
    return awm_datei_schreiben($pfad, $js, $rechte);
}

/* ---------------- Protokoll ---------------- */

function awm_log($msg) {
    if (awm_nur_lesen()) { return; }
    $p = awm_paths();
    $f = $p['log'];
    $dir = dirname($f);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    clearstatcache(true, $f);
    /* Gruppe 18 (1.4.26; A14, E14): Kuerzen und Anhaengen mit LOCK_EX - zwei Laeufe, die zugleich schreiben,
     * verlieren beim Kuerzen keine Zeile mehr. Im Normalfall kein Unterschied. */
    if (is_file($f) && filesize($f) > 512000) { // Rotation: letzte 200 Zeilen behalten
        $tail = array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: array(), -200);
        @file_put_contents($f, implode("\n", $tail) . "\n", LOCK_EX);
    }
    @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function awm_log_if_changed($key, $line) {
    if (awm_nur_lesen()) { return; }
    $f = awm_tmpdir() . '/last_' . $key . '.txt';
    $prev = is_file($f) ? (string) file_get_contents($f) : '';
    if ($line !== $prev) {
        awm_log($key . ': ' . $line);
        @file_put_contents($f, $line);
    }
}

/* ==================================================================
 * Meldungen in den LoxBerry-Benachrichtigungsbereich
 *
 * Bis 1.3.8 wusste nur das Protokoll, wenn der Abruf scheiterte oder der
 * Kalender auslief - und in das Protokoll sieht niemand, solange die Tonnen
 * geleert werden. Fuenfzehn Schwesterplugins legen ihre Warnungen ueber
 * notify_ext() ab; hier fehlte es.
 *
 * Anders als bei den Python-Plugins braucht es kein Zwischenstueck: dieses
 * Plugin ist selbst PHP. Die Bibliothek wird nur bei Bedarf eingebunden.
 *
 * Dieselbe Meldung wird hoechstens einmal am Tag abgelegt, mit $kennung
 * dieselbe Lage nur einmal. Der Merker im Datenordner traegt Zeit und
 * Kennung; ohne Zeit (Vorfassung) gilt die der Datei.
 * ================================================================== */

function awm_notify_merker($schluessel)
{
    return awm_datadir() . '/gemeldet_' . preg_replace('/[^a-z0-9_]/i', '', $schluessel);
}

/** Die Lage ist behoben: die naechste Meldung mit diesem Schluessel gilt als neu. */
function awm_notify_frei($schluessel)
{
    if (!awm_nur_lesen()) { meld_merker_schreiben(awm_notify_merker($schluessel), ''); }
}

function awm_notify($schwere, $text, $schluessel = '', $kennung = '')
{
    $cfg = awm_config();
    $schluessel = $schluessel !== '' ? $schluessel : substr(md5($text), 0, 12);
    if (empty($cfg['melden'])) {
        awm_notify_frei($schluessel);
        return false;
    }
    $merker = awm_notify_merker($schluessel);
    $alt = meld_merker_lesen($merker);
    list(, $zeit, $lage) = preg_match('/^(\d{10})(.*)\z/s', $alt, $m) ? $m : array('', (int) @filemtime($merker), $alt);
    if ($alt !== '' && (abs(time() - (int) $zeit) < 86400 || ($kennung !== '' && trim($lage) === trim($kennung)))) {
        return false;
    }
    $p = awm_paths();
    if ($p['lbhome'] === '') {
        return false;
    }
    $sdk = $p['lbhome'] . '/libs/phplib/loxberry_log.php';
    if (!is_file($sdk)) {
        return false;
    }
    require_once $p['lbhome'] . '/libs/phplib/loxberry_system.php';
    require_once $sdk;
    if (!function_exists('notify_ext')) {
        awm_log('Meldung nicht moeglich: notify_ext() gibt es in dieser LoxBerry-Fassung nicht');
        return false;
    }
    /* bis 1.4.27: das erste Laden des SDK laeuft hier im Bereich dieser Funktion, loxberry_system.php setzt dabei $p (Zeile 18). Danach war $p['plugin'] leer,
     * notify_ext() verwarf die Meldung ("Notification: Missing parameters" auf stderr), und im Cron war es immer das erste Laden. */
    $p = awm_paths();
    meld_glocke(array(
        'PACKAGE'  => $p['plugin'],
        'NAME'     => 'Abfuhrkalender',
        'MESSAGE'  => $text,
        'SEVERITY' => (int) $schwere,
    ), awm_paths()['datadir']);
    meld_merker_schreiben($merker, time() . ' ' . $kennung);
    awm_log('Meldung abgelegt (Schwere ' . (int) $schwere . '): ' . $text);
    return true;
}

/* ==================================================================
 * HTTP
 *
 * Vor mancher Schnittstelle sitzt ein Waechter, der eine Anfrage ohne
 * Accept-Kopfzeilen abweist. Und der nackte Fehlertext hilft niemandem:
 * "erreichbar, aber der Dienst laeuft nicht" fuehrt zu einer voellig
 * anderen Suche als "es antwortet nichts". Beides ist Hausregel, beides
 * fehlte hier bis 1.3.8 - das Protokoll sagte nur "Abruf fehlgeschlagen".
 *
 * Uebernommen aus dem Abfahrts-Assistenten, wo es geprueft laeuft.
 * ================================================================== */

function awm_http_kopf() {
    return array(
        'User-Agent: LoxBerry Abfuhrkalender',
        'Accept: text/calendar, text/html, */*',
        'Accept-Language: de,en;q=0.8',
        'Accept-Encoding: identity',
    );
}

function awm_http_grund($errno, $fehler, $status) {
    if ($errno === 7)  { return 'Verbindung abgewiesen - die Gegenstelle ist erreichbar, der Dienst laeuft aber nicht'; }
    if ($errno === 6)  { return 'Name laesst sich nicht aufloesen - stimmt die Adresse?'; }
    if ($errno === 28) { return 'Zeitueberschreitung - es antwortet nichts'; }
    if ($errno === 35 || $errno === 60) { return 'Verschluesselung scheiterte (Zertifikat oder Protokoll)'; }
    if ($errno !== 0)  { return 'Netzfehler ' . (int) $errno . ': ' . (string) $fehler; }
    if ($status === 401 || $status === 403) { return 'HTTP ' . $status . ' - der Zugang wurde abgewiesen'; }
    if ($status === 404) { return 'HTTP 404 - die Adresse gibt es nicht (Link veraltet?)'; }
    if ($status === 429) { return 'HTTP 429 - der Entsorger drosselt die Abfragen'; }
    if ($status >= 500)  { return 'HTTP ' . $status . ' - Fehler beim Entsorger'; }
    if ($status >= 400)  { return 'HTTP ' . $status; }
    return '';
}

/**
 * Eine Adresse abrufen. Rueckgabe: Rumpf oder false.
 *
 * Beide Abrufwege verhalten sich gleich: file_get_contents folgt von sich
 * aus bis zu zwanzig Weiterleitungen, curl ohne Zutun keiner. Damit koennte
 * eine Adresse - in der bei manchen Entsorgern ein Schluessel steht - je
 * nach vorhandenem php-curl unterschiedlich weit wandern. Beide folgen
 * jetzt hoechstens einer. Ein Formular folgt keiner: sein Inhalt ginge sonst an einen fremden Rechner.
 */
function awm_http_get($url, $tmo = 20, &$grund = '', &$status = 0, $formular = null) {
    $grund = '';
    $status = 0;
    $rumpf_hin = $formular === null ? '' : http_build_query($formular, '', '&');
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $formular === null,
            CURLOPT_MAXREDIRS => 1,
            CURLOPT_TIMEOUT => $tmo,
            CURLOPT_CONNECTTIMEOUT => min(8, $tmo),
            CURLOPT_HTTPHEADER => awm_http_kopf(),
        ) + ($formular === null ? array() : array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $rumpf_hin)));
        $rumpf = curl_exec($ch);
        $errno = curl_errno($ch);
        $fehler = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // C10: seit PHP 8.0 wirkungslos, seit 8.5 veraltet.
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
        $grund = awm_http_grund($errno, $fehler, $status);
        if ($rumpf === false || $errno !== 0 || $status >= 400) {
            return false;
        }
        return $rumpf;
    }
    $ctx = stream_context_create(array('http' => array(
        'timeout' => $tmo,
        'header' => implode("\r\n", array_merge(awm_http_kopf(),
            $formular === null ? array() : array('Content-Type: application/x-www-form-urlencoded'))),
        'method' => $formular === null ? 'GET' : 'POST',
        'content' => $rumpf_hin,
        'follow_location' => $formular === null ? 1 : 0,
        'max_redirects' => 2,          // 1 Weiterleitung, wie oben
        'ignore_errors' => true,
    ), 'ssl' => array('verify_peer' => true)));
    list($rumpf, $status) = awm_http_abruf($url, $ctx);
    if ($rumpf === false) {
        $grund = 'Abruf nicht moeglich - es antwortet nichts (Zeitueberschreitung oder kein Weg dorthin)';
        return false;
    }
    if ($status >= 400) {
        $grund = awm_http_grund(0, '', $status);
        return false;
    }
    return $rumpf;
}

/**
 * Ein Abruf ueber den Datenstrom-Weg: array(Rumpf oder false, HTTP-Code).
 *
 * C10, Bauform eb_http_abruf() (Einspeisebremse 0.9.28): die Kopfzeilen kommen
 * aus stream_get_meta_data()['wrapper_data']. Die alte, von PHP selbst
 * angelegte Kopfzeilen-Variable ist seit 8.5 veraltet und erzeugte schon beim
 * Uebersetzen dieser Datei zwei Deprecated-Zeilen - vor error_reporting(),
 * also unter display_errors=On vor der Antwort des Endpunkts. Bei mehreren
 * Weiterleitungen gilt, wie bisher, der letzte Statuscode.
 */
function awm_http_abruf($url, $ctx)
{
    $fp = @fopen($url, 'r', false, $ctx);
    if ($fp === false) { return array(false, 0); }
    $meta = @stream_get_meta_data($fp);
    $t = @stream_get_contents($fp);
    @fclose($fp);
    $code = 0;
    $kopf = (is_array($meta) && isset($meta['wrapper_data']) && is_array($meta['wrapper_data']))
        ? $meta['wrapper_data'] : array();
    foreach ($kopf as $z) {
        if (is_string($z) && preg_match('#^HTTP/\S+\s+([0-9]{3})#', $z, $m)) { $code = (int) $m[1]; }
    }
    return array($t, $code);
}

/* ==================================================================
 * AWB Birkenfeld (1.4.33, Issue 2)
 *
 * Der Abfallwirtschaftsbetrieb Landkreis Birkenfeld bietet keine
 * iCal-Datei an. Seine Abfuhrkalender-Seite traegt alle Daten als vier
 * JavaScript-Tabellen (tblStrassen, tblStrassenGruppen, tblTermine,
 * tblMuellarten). Statt einer Adresse steht im Kalenderfeld dann
 *
 *     awb-bir:<Strasse>|<Ortsgemeinde>
 *
 * die Ortsgemeinde nur, wenn es die Strasse in mehreren Gemeinden gibt.
 * awm_fetch() holt die Seite ueber denselben HTTP-Weg, baut daraus einen
 * ICS-Text und schickt ihn durch dieselbe Pruefung wie einen abgerufenen
 * Kalender. Auswertung nach dem Home-Assistant-Modul awb_bir_de.py
 * (waste_collection_schedule, MIT-Lizenz).
 *
 * Gemessen am 10.11.2026: die Seite ist gueltiges UTF-8 (meta charset
 * UTF-8), und die Umlaute in den Tabellen stehen als JSON-Escapes; nach
 * json_decode() ist alles UTF-8, eine Umwandlung ist nicht noetig.
 * Was nicht ins Muster passt, wird gemeldet, nicht zurechtgebogen.
 * ================================================================== */

function awm_awb_bir_seite()
{
    return 'https://www.awb-bir.de/Service/(0)Abfuhrkalender/';
}

/**
 * Zerlegt eine Kalenderangabe der Form awb-bir:Strasse|Ortsgemeinde.
 * Rueckgabe: null = keine solche Angabe (gewoehnliche Adresse),
 * false = diese Form, aber unbrauchbar (Strasse leer, Gemeinde nach dem
 * Strich leer, mehr als ein Strich, Steuerzeichen, kein UTF-8),
 * sonst array('strasse' => ..., 'gemeinde' => ...).
 */
function awm_awb_bir_adresse($url)
{
    $u = trim((string) $url);
    if (strtolower(substr($u, 0, 8)) !== 'awb-bir:') {
        return null;
    }
    $teile = explode('|', (string) substr($u, 8));
    if (count($teile) > 2) {
        return false;
    }
    $strasse = trim($teile[0]);
    $gemeinde = isset($teile[1]) ? trim($teile[1]) : '';
    if ($strasse === '' || (count($teile) === 2 && $gemeinde === '')) {
        return false;
    }
    if (!preg_match('//u', $strasse . $gemeinde) || preg_match('/[\x00-\x1F\x7F]/', $strasse . $gemeinde)) {
        return false;
    }
    return array('strasse' => $strasse, 'gemeinde' => $gemeinde);
}

/** Taugt der Eintrag als Kalenderadresse? http(s)-Adresse oder awb-bir-Angabe. */
function awm_kalenderadresse_ok($url)
{
    $u = trim((string) $url);
    if (preg_match('~^https?://~i', $u)) {
        return true;
    }
    return is_array(awm_awb_bir_adresse($u));
}

/**
 * 1.4.36 (Nachtpruefung 12.11.2026, Punkt A10): welcher Satz gehoert zur Warnung "Kalender endet in weniger als
 * 30 Tagen"? Dieselbe Weiche wie in awm_renew(): ohne Adresse (hochgeladene Datei) gibt es nichts zu erneuern,
 * eine awb-bir-Angabe wird bei jedem Abruf neu gelesen und nie erneuert; nur ein Link wird erneuert. Bis 1.4.35
 * versprach die Warnung in allen drei Faellen die automatische Jahres-Erneuerung und riet zu einem frischen
 * iCal-Link. Der Schluessel KALENDER_ENDET behaelt seine Bedeutung (Link); die beiden anderen stehen daneben.
 */
function awm_kalender_endet_schluessel($c)
{
    if (!is_array($c)) {
        return 'KALENDER_ENDET';
    }
    $url = isset($c['url']) ? trim((string) $c['url']) : '';
    if ($url === '') {
        return 'KALENDER_ENDET_DATEI';
    }
    if (awm_awb_bir_adresse($url) !== null) {
        return 'KALENDER_ENDET_SEITE';
    }
    return 'KALENDER_ENDET';
}

/**
 * Kleinschreibung fuer den Vergleich, unabhaengig von Gebietsschema und
 * mbstring: ASCII ueber eine feste Tabelle, dazu die deutschen Umlaute in
 * UTF-8. strtolower() haengt unter PHP 7.4 vom Gebietsschema ab.
 */
function awm_awb_bir_klein($s)
{
    $s = strtr(trim((string) $s), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    return strtr($s, array("\xC3\x84" => "\xC3\xA4", "\xC3\x96" => "\xC3\xB6",
                           "\xC3\x9C" => "\xC3\xBC", "\xE1\xBA\x9E" => "\xC3\x9F"));
}

/**
 * Eine Tabelle var NAME = [...]; aus der Seite. Rueckgabe: Liste oder null.
 * Ohne regulaeren Ausdruck ueber die ganze Seite (1,8 MB; ein nicht
 * gieriges .*? stoesst dort an pcre.backtrack_limit).
 */
function awm_awb_bir_tabelle($html, $name)
{
    $kopf = 'var ' . $name . ' = ';
    $a = strpos($html, $kopf);
    if ($a === false) {
        return null;
    }
    $a += strlen($kopf);
    if (substr($html, $a, 1) !== '[') {
        return null;
    }
    $e = strpos($html, '];', $a);
    if ($e === false) {
        return null;
    }
    $d = json_decode(substr($html, $a, $e - $a + 1), true);
    if (!is_array($d) || ($d !== array() && array_keys($d) !== range(0, count($d) - 1))) {
        return null;
    }
    return $d;
}

/** Text fuer eine ICS-Eigenschaft (RFC 5545, 3.3.11). */
function awm_awb_bir_text($s)
{
    return str_replace(array('\\', ';', ',', "\r\n", "\n", "\r"),
                       array('\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'), (string) $s);
}

/**
 * Aus der Seite einen ICS-Text fuer eine Strasse bauen.
 * Rueckgabe: ICS-Text oder false; der Grund steht dann in $grund.
 */
function awm_awb_bir_ics($html, $strasse, $gemeinde, &$grund)
{
    $grund = '';
    $html = (string) $html;
    $tab = array();
    $fehlt = array();
    $pflicht = array(
        'tblStrassen' => array('Strasse', 'StrassenId'),
        'tblStrassenGruppen' => array('GruppenId', 'StrassenId'),
        'tblTermine' => array('Datum', 'GruppenId', 'Muellart'),
        'tblMuellarten' => array('MuellId', 'Art'),
    );
    foreach ($pflicht as $n => $felder) {
        $tab[$n] = awm_awb_bir_tabelle($html, $n);
        if ($tab[$n] === null) {
            $fehlt[] = $n;
            continue;
        }
        if ($tab[$n] === array()) {
            $fehlt[] = $n . ' (leer)';
            continue;
        }
        foreach ($tab[$n] as $z) {
            if (!is_array($z)) {
                $fehlt[] = $n . ' (Eintrag ohne Felder)';
                break;
            }
            $ohne = array_diff($felder, array_keys($z));
            if ($ohne) {
                $fehlt[] = $n . '.' . implode('/', $ohne);
                break;
            }
        }
    }
    if ($fehlt) {
        $grund = sprintf(awm_t_oder('PRUEF.AWB_SEITE',
            'Die Seite des AWB Birkenfeld hat sich geaendert - nicht lesbar: %s.'), implode(', ', $fehlt));
        return false;
    }

    $s_klein = awm_awb_bir_klein($strasse);
    $g_klein = awm_awb_bir_klein($gemeinde);
    $treffer = array();
    $ueberall = array();
    foreach ($tab['tblStrassen'] as $z) {
        if (awm_awb_bir_klein($z['Strasse']) !== $s_klein) {
            continue;
        }
        $gem = trim((string) (isset($z['Gemeinde']) ? $z['Gemeinde'] : ''));
        $ueberall[$gem] = true;
        if ($g_klein !== '' && awm_awb_bir_klein($gem) !== $g_klein) {
            continue;
        }
        $treffer[] = $z;
    }
    if (!$treffer && $ueberall) {
        $liste = array_keys($ueberall);
        sort($liste, SORT_STRING);
        $grund = sprintf(awm_t_oder('PRUEF.AWB_GEMEINDE',
            'Die Strasse "%s" gibt es im Abfuhrkalender des AWB Birkenfeld nicht in der Gemeinde "%s", wohl aber in: %s.'),
            $strasse, $gemeinde, implode(', ', $liste));
        return false;
    }
    if (!$treffer) {
        $namen = array();
        foreach ($tab['tblStrassen'] as $z) {
            $n = trim((string) $z['Strasse']);
            if ($n !== '') {
                $namen[$n] = true;
            }
        }
        $abstand = array();
        foreach (array_keys($namen) as $n) {
            $k = awm_awb_bir_klein($n);
            $d = levenshtein(substr($k, 0, 255), substr($s_klein, 0, 255));
            if ($s_klein !== '' && (strpos($k, $s_klein) !== false || strpos($s_klein, $k) !== false)) {
                $d = min($d, 1);
            }
            $abstand[] = array($d, (string) $n);
        }
        usort($abstand, function ($x, $y) {
            return $x[0] !== $y[0] ? ($x[0] < $y[0] ? -1 : 1) : strcmp($x[1], $y[1]);
        });
        $vorschlag = array();
        foreach (array_slice($abstand, 0, 5) as $x) {
            $vorschlag[] = $x[1];
        }
        $grund = sprintf(awm_t_oder('PRUEF.AWB_STRASSE',
            'Die Strasse "%s" steht nicht im Abfuhrkalender des AWB Birkenfeld. Aehnliche Namen: %s.'),
            $strasse, implode(', ', $vorschlag));
        return false;
    }
    $gemeinden = array();
    foreach ($treffer as $z) {
        $gemeinden[trim((string) (isset($z['Gemeinde']) ? $z['Gemeinde'] : ''))] = true;
    }
    if (count($gemeinden) > 1) {
        $liste = array_keys($gemeinden);
        sort($liste, SORT_STRING);
        $grund = sprintf(awm_t_oder('PRUEF.AWB_MEHRDEUTIG',
            'Die Strasse "%s" gibt es in mehreren Gemeinden: %s. Bitte die Gemeinde mit angeben, etwa awb-bir:%s|%s.'),
            $strasse, implode(', ', $liste), trim((string) $treffer[0]['Strasse']), $liste[0]);
        return false;
    }
    $name_strasse = trim((string) $treffer[0]['Strasse']);
    $name_gemeinde = (string) key($gemeinden);

    $ids = array();
    foreach ($treffer as $z) {
        $ids[(string) $z['StrassenId']] = true;
    }
    $gruppen = array();
    foreach ($tab['tblStrassenGruppen'] as $z) {
        if (isset($ids[(string) $z['StrassenId']])) {
            $gruppen[(string) $z['GruppenId']] = true;
        }
    }
    $arten = array();
    foreach ($tab['tblMuellarten'] as $z) {
        $arten[(string) $z['MuellId']] = trim((string) $z['Art']);
    }

    $termine = array();
    $kaputt = 0;
    $unbekannt = array();
    foreach ($tab['tblTermine'] as $t) {
        if (!isset($gruppen[(string) $t['GruppenId']])) {
            continue;
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $t['Datum'], $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $kaputt++;
            continue;
        }
        $mid = (string) $t['Muellart'];
        if (!isset($arten[$mid]) || $arten[$mid] === '') {
            $unbekannt[$mid] = true;
            continue;
        }
        $ymd = $m[1] . $m[2] . $m[3];
        $schl = $ymd . '|' . $mid;
        if (isset($termine[$schl])) {
            continue;
        }
        $termine[$schl] = array(
            'ymd' => $ymd,
            'bis' => gmdate('Ymd', gmmktime(0, 0, 0, (int) $m[2], (int) $m[3] + 1, (int) $m[1])),
            'art' => $arten[$mid],
            'ort' => trim((string) (isset($t['Standort']) ? $t['Standort'] : '')),
            'von_uhr' => trim((string) (isset($t['Uhrzeit']) ? $t['Uhrzeit'] : '')),
            'bis_uhr' => trim((string) (isset($t['UhrzeitBis']) ? $t['UhrzeitBis'] : '')),
        );
    }
    if ($kaputt > 0 || $unbekannt) {
        $grund = sprintf(awm_t_oder('PRUEF.AWB_TERMINE',
            'Die Seite des AWB Birkenfeld hat sich geaendert: %d Termine ohne gueltiges Datum, unbekannte Muellarten: %s.'),
            $kaputt, $unbekannt ? implode(', ', array_keys($unbekannt)) : '-');
        return false;
    }
    if (!$termine) {
        $grund = sprintf(awm_t_oder('PRUEF.AWB_KEINE',
            'Fuer "%s" liefert die Seite des AWB Birkenfeld keine Termine.'),
            $name_strasse . ($name_gemeinde !== '' ? ', ' . $name_gemeinde : ''));
        return false;
    }
    ksort($termine, SORT_STRING);

    $jetzt = gmdate('Ymd\THis\Z');
    $z = array(
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//LoxBerry Abfuhrkalender//AWB Birkenfeld//DE',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'X-WR-CALNAME:' . awm_awb_bir_text('AWB Birkenfeld ' . $name_strasse
            . ($name_gemeinde !== '' ? ' ' . $name_gemeinde : '')),
    );
    foreach ($termine as $t) {
        $z[] = 'BEGIN:VEVENT';
        $z[] = 'UID:' . substr(hash('sha256', $t['ymd'] . '|' . $t['art'] . '|' . $name_strasse . '|' . $name_gemeinde), 0, 24)
             . '@awb-bir.awmabfuhr';
        $z[] = 'DTSTAMP:' . $jetzt;
        $z[] = 'DTSTART;VALUE=DATE:' . $t['ymd'];
        $z[] = 'DTEND;VALUE=DATE:' . $t['bis'];
        $z[] = 'SUMMARY:' . awm_awb_bir_text($t['art']);
        if ($t['ort'] !== '') {
            $z[] = 'LOCATION:' . awm_awb_bir_text($t['ort']);
        }
        if ($t['von_uhr'] !== '') {
            $z[] = 'DESCRIPTION:' . awm_awb_bir_text($t['von_uhr']
                . ($t['bis_uhr'] !== '' ? ' - ' . $t['bis_uhr'] : '') . ' Uhr');
        }
        $z[] = 'TRANSP:TRANSPARENT';
        $z[] = 'END:VEVENT';
    }
    $z[] = 'END:VCALENDAR';
    return implode("\r\n", $z) . "\r\n";
}

/**
 * Abruf fuer eine awb-bir-Angabe: dieselbe Seite, derselbe HTTP-Weg
 * (Zeitgrenze, Kopfzeilen, Weiterleitungen) wie jeder Kalender.
 * Rueckgabe wie awm_http_get(): ICS-Text oder false, Grund in $grund.
 */
function awm_awb_bir_abruf($adresse, &$grund = '', &$status = 0)
{
    $html = awm_http_get(awm_awb_bir_seite(), 20, $grund, $status);
    if ($html === false) {
        return false;
    }
    $g = '';
    $ics = awm_awb_bir_ics((string) $html, $adresse['strasse'], $adresse['gemeinde'], $g);
    if ($ics === false) {
        $grund = $g;
        return false;
    }
    return $ics;
}

/* ---------------- ICS holen ---------------- */

function awm_icsfile($cal = 1) {
    return awm_datadir() . '/kalender_' . max(1, (int) $cal) . '.ics'; // persistent
}

/** Zweite Datei eines Kalenders: das Folgejahr, das neben dem laufenden Jahr gilt - hochgeladen oder von der
 *  Jahres-Erneuerung gefunden (dann mit der Kennung der Adresse, fuer die sie gilt). */
function awm_folgedatei($cal = 1) {
    return awm_datadir() . '/kalender_' . max(1, (int) $cal) . '_folge.ics';
}

/** Kennung in der Quellzeile einer vom Plugin angelegten Kalenderdatei, '' = keine. */
function awm_datei_quelle($f)
{
    $kopf = is_file($f) ? (string) @file_get_contents($f, false, null, 0, 400) : '';
    return preg_match('/^' . AWM_QUELLZEILE . '([0-9a-f]{16})\s*$/m', $kopf, $m) ? $m[1] : '';
}

/** Gilt die Folgedatei fuer den Kalender, wie er eingetragen ist? */
function awm_folge_gilt($cal = 1)
{
    $c = awm_cal($cal);
    $f = awm_folgedatei($cal);
    if ($c === null || !is_file($f)) { return false; }
    $quelle = awm_datei_quelle($f);
    return $quelle === '' ? $c['url'] === '' || $c['hochgeladen'] === 1 : $c['url'] !== '' && $quelle === awm_adresse_kennung($c['url']);
}

/** Letzter Termin einer Kalenderdatei (Ymd), '99991231' = endlos, '' = keiner. */
function awm_datei_ende($f, $cal = 1)
{
    $ende = '';
    foreach (awm_series_datei($f, $cal) as $s) {
        $e = awm_serie_ende($s);
        if ($e > $ende) { $ende = $e; }
    }
    return $ende;
}

/** Ist der laufende Kalender zu Ende, tritt die Folgedatei an seine Stelle. Rueckgabe: true, wenn getauscht. */
function awm_folge_nachruecken($cal)
{
    $f = awm_icsfile($cal);
    $g = awm_folgedatei($cal);
    if (!awm_folge_gilt($cal) || (is_file($f) && awm_datei_ende($f, $cal) >= date('Ymd'))) {
        return false;
    }
    return @rename($g, $f);
}

/**
 * Alte -> neue Kalendernummer nach einer Aenderung der Liste, 0 = entfallen. Platz fuer Platz verglichen; $weg = der
 * entfernte Platz (die folgenden ruecken auf), -1 = keiner.
 */
function awm_kalender_karte($alt, $neu, $weg = -1)
{
    $alt = array_values((array) $alt);
    $neu = array_values((array) $neu);
    $nummer = function ($liste, $platz) {
        if (!isset($liste[$platz]) || !awm_cal_eingerichtet($liste[$platz])) { return 0; }
        $n = 0;
        for ($i = 0; $i <= $platz; $i++) { $n += awm_cal_eingerichtet($liste[$i]) ? 1 : 0; }
        return $n;
    };
    $karte = array();
    foreach (array_keys($alt) as $i) {
        $a = $nummer($alt, $i);
        if ($a > 0) {
            $karte[$a] = $i === $weg ? 0 : $nummer($neu, $weg >= 0 && $i > $weg ? $i - 1 : $i);
        }
    }
    return $karte;
}

/** Kalenderdateien, Abrufstand und Tagesmerker den Nummern nachziehen (awm_kalender_karte()). Rueckgabe: gelungen? */
function awm_kalenderdateien_umziehen(array $karte)
{
    $bleibt = true;
    foreach ($karte as $a => $n) { $bleibt = $bleibt && $a === $n; }
    if ($bleibt) { return true; }
    $ok = true;
    $zug = array();
    foreach (array(awm_datadir() => '/^(kalender|gelb|gemeldet_[a-z]+|meldet2?|announced2?)_(\d+)(\.ics|_folge\.ics|_gelb\.ics|\.json|_\d+|)\z/',
                   awm_tmpdir() => '/^(fetch|ankunft|wartet|renew|renew_hand|renew_stand)_(\d+)((?:_\d+)?(?:\.json)?)\z/')
             as $ordner => $muster) {
        foreach (@scandir($ordner) ?: array() as $f) {
            if (!preg_match($muster, $f, $m) || !isset($karte[(int) $m[2]]) || $karte[(int) $m[2]] === (int) $m[2]) {
                continue;
            }
            $n = $karte[(int) $m[2]];
            if ($n === 0) {
                $ok = @unlink($ordner . '/' . $f) && $ok;
            } elseif (@rename($ordner . '/' . $f, $ordner . '/' . $f . '.umzug')) {
                $zug[$ordner . '/' . $f . '.umzug'] = $ordner . '/' . $m[1] . '_' . $n . $m[3];
            } else {
                $ok = false;
            }
        }
    }
    foreach ($zug as $von => $nach) { $ok = @rename($von, $nach) && $ok; }
    foreach (glob(awm_tmpdir() . '/state_*.json') ?: array() as $f) { @unlink($f); }
    return $ok;
}

/** Merkdatei fuer den Zustand des letzten Abrufs (fuer AGE/FETCH). */
function awm_fetchstand_datei($cal = 1) {
    return awm_tmpdir() . '/fetch_' . max(1, (int) $cal) . '.json';
}

function awm_fetchstand($cal = 1) {
    $f = awm_fetchstand_datei($cal);
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($d)) { $d = array(); }
    return $d + array('ok' => 1, 'zeit' => 0, 'grund' => '', 'fehler' => 0,
                      'naechster' => 0);
}

/** Scheitert der Abruf seit einem Tag? Dieselbe Schwelle fuer Healthcheck und Meldung; gezaehlt werden Versuche. */
function awm_abruf_gestoert(array $s)
{
    return empty($s['ok']) && (int) $s['fehler'] * AWM_WIEDERHOLUNG >= 86400;
}

/** Kennung einer Kalenderadresse fuer den Abrufstand (C3) - eine Pruefsumme,
 *  nicht die Adresse selbst: fetch_N.json liegt im Zwischenspeicher unter
 *  /tmp, und die AWM-Adresse traegt Strasse und Hausnummer. */
/** Liefert der Kalender in weniger als 30 Tagen keine Termine mehr (Warnung im letzten Zustand)? Dann wird die
 *  Adresse taeglich abgerufen statt alle fetch_days Tage: viele Entsorger stellen das Folgejahr unter derselben
 *  Adresse ein (AWM-Abfuhr #3, 13.12.2026). */
function awm_kalender_endet_bald($cal = 1)
{
    $f = awm_tmpdir() . '/state_' . (int) $cal . '.json';
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return is_array($d) && !empty($d['warnung']);
}

function awm_adresse_kennung($url)
{
    return substr(hash('sha256', trim((string) $url)), 0, 16);
}

/** Sekunden bis zum naechsten erlaubten Sofortabruf dieses Kalenders, 0 =
 *  jetzt erlaubt (C5). Gezaehlt ab dem letzten VERSUCH, auch dem des
 *  Minutenlaufs; ein Stand bis 1.4.14 kennt nur den letzten Erfolg. */
function awm_sofortabruf_warte($cal = 1)
{
    $s = awm_fetchstand($cal);
    $letzt = isset($s['versuch']) ? (int) $s['versuch'] : (int) $s['zeit'];
    $rest = $letzt + AWM_SOFORT_ABSTAND - time();
    return $rest > 0 ? min(AWM_SOFORT_ABSTAND, $rest) : 0;
}

/**
 * Kalender laden, wenn aelter als Intervall (oder $force).
 * Rueckgabe: [ok, quelle].
 */
function awm_fetch($force = false, $cal = 1) {
    $cfg = awm_config();
    $c = awm_cal($cal);
    $f = awm_icsfile($cal);
    if ($c === null) {
        /* C14: ein nicht eingerichteter Platz meldet nie Erfolg - auch wenn
         * eine alte kalender_N.ics daliegt. Bis 1.4.14 stand hier
         * is_file($f) ? 1 : 0, und awm.php?cal=3 meldete OK=1 mit den
         * Terminen einer frueheren Einrichtung (Installer-Pruefer, Fall E). */
        return array(0, 'keine URL konfiguriert');
    }
    // Hochgeladene Kalender werden nicht abgerufen - es gibt keine Adresse.
    if ($c['url'] === '' && !empty($c['hochgeladen'])) {
        return array(is_file($f) ? 1 : 0, 'hochgeladen');
    }
    /* C5: Bremse fuer erzwungene Abrufe (?refresh, ?json&refresh, "Jetzt
     * abrufen"): hoechstens einer je AWM_SOFORT_ABSTAND Sekunden und
     * Kalender, der Minutenlauf zaehlt mit. Bis 1.4.14 ergaben fuenf Aufrufe
     * fuenf Abrufe beim Entsorger; ein flatternder Baustein in Loxone haette
     * im Sekundentakt abgerufen (Regeln/03). Der Aufrufer erfaehrt es an der
     * Quelle 'gebremst'. */
    if ($force && awm_sofortabruf_warte($cal) > 0) {
        awm_log_if_changed('sofort_gebremst_' . (int) $cal, 'Kalender ' . $cal
            . ': Sofortabruf gebremst - der letzte Abrufversuch liegt weniger als '
            . AWM_SOFORT_ABSTAND . ' s zurueck (' . date('Y-m-d H:i') . ').');
        return array(is_file($f) ? 1 : 0, 'gebremst');
    }
    /* WANN der naechste Versuch faellig ist, steht in der Merkdatei - nicht
     * in der Aenderungszeit der Kalenderdatei.
     *
     * Bis 1.4.6 wurde nach einem Fehlversuch die ICS-Datei zurueckdatiert,
     * damit der naechste Versuch frueher faellig wird. Nebenwirkung,
     * gerechnet am 05.09.2026: AGE sprang damit auf 335 Stunden (14 Tage)
     * und blieb dort stehen, weil jeder weitere Fehlversuch erneut auf
     * denselben Abstand zurueckdatierte. Das Feld ist als Ausfallerkennung
     * ausgewiesen und meldete danach weder das wahre Alter noch einen
     * andauernden Ausfall. */
    $maxage = max(1, (int) $cfg['fetch_days']) * 86400;
    $stand0 = awm_fetchstand($cal);
    $faellig = (int) (isset($stand0['naechster']) ? $stand0['naechster'] : 0);
    /* C3: Der Abrufstand merkt sich, fuer WELCHE Adresse er gilt. Bis 1.4.14
     * hingen Kalenderdatei und Merkdatei nur an der Nummer: nach einer neuen
     * Adresse - oder wenn Kalender 2 auf Platz 1 nachrueckte - blieb bis zu
     * fetch_days lang der alte Kalender stehen (gemessen: quelle=cache, REST
     * und FETCH der alten Adresse). Weicht die Adresse ab, ist der Abruf
     * sofort faellig - einmal: danach steht die neue Adresse im Stand, und
     * nach einem Fehlversuch gilt wieder die Wartezeit. Ein Stand ohne
     * Adresse (bis 1.4.14) gilt als passend. */
    if (awm_kalender_endet_bald($cal)) {
        $letzt = isset($stand0['versuch']) ? (int) $stand0['versuch'] : (int) $stand0['zeit'];
        $maxage = min($maxage, AWM_ABRUF_ENDE_ABSTAND);
        if ($faellig > $letzt + AWM_ABRUF_ENDE_ABSTAND) {
            $faellig = $letzt + AWM_ABRUF_ENDE_ABSTAND;
        }
    }
    $kennung = awm_adresse_kennung($c['url']);
    $adresse_neu = isset($stand0['adresse']) && (string) $stand0['adresse'] !== $kennung;
    if (!$force && !$adresse_neu && is_file($f)) {
        if ($faellig > 0 && time() < $faellig) {
            return array(1, 'cache');
        }
        if ($faellig <= 0 && time() - filemtime($f) < $maxage) {
            return array(1, 'cache');
        }
    }
    $grund = '';
    $status = 0;
    /* 1.4.33: eine Angabe awb-bir:Strasse|Ortsgemeinde liest die Seite des
     * AWB Birkenfeld und baut den Kalender selbst; danach derselbe Weg. */
    $awb = awm_awb_bir_adresse($c['url']);
    if ($awb === false) {
        $neu = false;
        $grund = awm_t_oder('PRUEF.G_URL', 'Kalenderadresse ist keine http(s)-Adresse');
    } elseif (is_array($awb)) {
        $neu = awm_awb_bir_abruf($awb, $grund, $status);
    } else {
        $neu = awm_http_get($c['url'], 20, $grund, $status);
    }
    /* Dieselbe Pruefung wie beim Datei-Upload. Bis 1.4.6 genuegte hier ein
     * BEGIN:VCALENDAR; ein syntaktisch gueltiger, aber LEERER Kalender - so
     * antwortet ein abgelaufener Link - ueberschrieb damit den guten
     * gespeicherten Stand. Danach war ok=0, und die Jahreswechsel-Warnung
     * steht hinter "if ($st['ok'] && ...)", kam also nicht. */
    // C1: erst entfalten, dann awm_utf8() - auch hier, bevor gespeichert wird.
    if ($neu !== false) { $neu = awm_utf8(awm_ics_entfalten((string) $neu)); }
    $ics_grund = $neu === false ? '' : awm_ics_pruefen($neu);
    if ($neu !== false && $ics_grund === '') {
        /* Den Rueckgabewert AUSWERTEN. Bis 1.4.6 wurde er verworfen: bei
         * vollem Dateisystem oder falschem Eigentuemer meldete das Plugin
         * FETCH=1 und "abgerufen: N Bytes", ohne etwas geschrieben zu
         * haben - und loeschte dabei den Zwischenspeicher. */
        if (!awm_datei_schreiben($f, $neu)) {
            awm_log('Kalender ' . $cal . ': der Abruf gelang, aber die Datei liess sich '
                  . 'NICHT schreiben (' . $f . ').');
            awm_notify(3, sprintf(awm_t_oder('MELDUNG.SCHREIBFEHLER',
                        'Der Abfuhrkalender „%s“ wurde abgerufen, liess sich aber nicht '
                        . 'speichern. Bitte Platz und Rechte im Datenordner pruefen.'),
                        $c['name']), 'schreib_' . $cal);
            awm_json_schreiben(awm_fetchstand_datei($cal),
                array('ok' => 0, 'zeit' => (int) $stand0['zeit'], 'grund' => 'Schreibfehler',
                      'fehler' => (int) $stand0['fehler'] + 1,
                      'naechster' => time() + AWM_WIEDERHOLUNG,
                      'adresse' => $kennung, 'versuch' => time())
                + (isset($stand0['daten_adresse']) ? array('daten_adresse' => (string) $stand0['daten_adresse']) : array()));
            return array(is_file($f) ? 1 : 0, 'SCHREIBFEHLER');
        }
        @unlink(awm_tmpdir() . '/state_' . (int) $cal . '.json');
        /* AWM-a1: 'daten_adresse' = die Adresse, von der die gespeicherte
         * Kalenderdatei stammt. 'adresse' ist die zuletzt VERSUCHTE. */
        awm_json_schreiben(awm_fetchstand_datei($cal),
            array('ok' => 1, 'zeit' => time(), 'grund' => '', 'fehler' => 0,
                  'naechster' => time() + $maxage,
                  'adresse' => $kennung, 'daten_adresse' => $kennung, 'versuch' => time()));
        awm_log('Kalender ' . $cal . ' (' . $c['name'] . ') abgerufen: ' . strlen($neu) . ' Bytes, ' . substr_count($neu, 'BEGIN:VEVENT') . ' Ereignisse');
        return array(1, 'frisch');
    }
    if ($neu !== false && $grund === '') {
        $grund = $ics_grund !== '' ? $ics_grund
               : 'Die Antwort ist kein Kalender - hat eine Anmeldeseite geantwortet '
               . 'statt der Schnittstelle?';
    }
    $stand = awm_fetchstand($cal);
    $fehlerzahl = (int) $stand['fehler'] + 1;
    /* Nicht jede Minute erneut versuchen - aber auch nicht erst in 14 Tagen
     * wieder. Der naechste Versuch steht jetzt HIER, in der Merkdatei; bis
     * 1.4.6 wurde dafuer die Aenderungszeit der Kalenderdatei verbogen und
     * damit AGE unbrauchbar gemacht. Die Kalenderdatei bleibt unberuehrt und
     * traegt weiter ihr echtes Alter. */
    awm_json_schreiben(awm_fetchstand_datei($cal),
        array('ok' => 0, 'zeit' => (int) $stand['zeit'], 'grund' => $grund,
              'fehler' => $fehlerzahl, 'naechster' => time() + AWM_WIEDERHOLUNG,
              'adresse' => $kennung, 'versuch' => time())
        + (isset($stand['daten_adresse']) ? array('daten_adresse' => (string) $stand['daten_adresse']) : array()));
    if (is_file($f)) {
        awm_log('Kalender ' . $cal . ': Abruf fehlgeschlagen (' . $grund . ') - nutze letzten gespeicherten Stand, naechster Versuch in '
                . (int) (AWM_WIEDERHOLUNG / 60) . ' Minuten');
        $fremd = awm_daten_fremde_adresse($cal);
        $zu_alt = awm_daten_zu_alt($cal, (int) ((time() - filemtime($f)) / 3600), $cfg);
        if (awm_abruf_gestoert(awm_fetchstand($cal)) || ($fehlerzahl >= 3 && ($fremd || $zu_alt))) {
            awm_notify(awm_melde_stufe($cal, $zu_alt && !$fremd ? 3 : 4), sprintf(awm_t_oder('MELDUNG.ABRUF_WIEDERHOLT',
                        'Der Abfuhrkalender "%s" laesst sich seit %d Versuchen nicht '
                        . 'abrufen: %s Die Termine stammen aus dem gespeicherten Stand.'),
                        $c['name'], $fehlerzahl, $grund), 'fetch_' . $cal);
        }
        return array(1, 'cache-fallback');
    }
    awm_log('Kalender ' . $cal . ': Abruf FEHLGESCHLAGEN und kein Stand gespeichert - ' . $grund);
    if ($fehlerzahl >= AWM_ABRUF_NIE_AB) {
        awm_notify(4, sprintf(awm_t_oder('MELDUNG.ABRUF_NIE',
                'Der Abfuhrkalender "%s" konnte noch nie abgerufen werden: %s'),
                $c['name'], $grund), 'fetch_' . $cal);
    }
    return array(0, 'FEHLGESCHLAGEN');
}

/* ==================================================================
 * Zeichensatz
 *
 * Der Standard schreibt UTF-8 vor, aber nicht jeder Entsorger haelt sich
 * daran - ISO-8859-1 und Windows-1252 kommen vor, teils mit
 * "CHARSET=ISO-8859-1" im Kopf, teils ohne jede Angabe.
 *
 * Das ist kein Schoenheitsfehler. Ein einzelnes Latin-1-Byte in einem
 * Termin-Titel wandert durch awm_series() in den Zustand, und dort scheitert
 * json_encode() daran: der Zwischenspeicher liesse sich nicht mehr
 * schreiben, ?json=1 lieferte einen leeren Rumpf.
 *
 * AB 1.4.0 WIRD ZUERST GEPRUEFT, OB ES UEBERHAUPT NOETIG IST.
 *
 * Bis 1.3.8 stand die Suche nach "CHARSET=" vor der Pruefung, und sie
 * durchsuchte die GANZE Datei. CHARSET ist aber ein Parameter EINER
 * Property. Gemessen am 20.08.2026: eine gueltige UTF-8-Datei mit der Zeile
 *
 *     X-WR-CALNAME;CHARSET=ISO-8859-1:Abfuhr
 *
 * wurde vollstaendig von Latin-1 nach UTF-8 gerechnet - aus
 * "Restmuelltonne" wurde "RestmÃ¼lltonne". Und weil awm_fetch() das
 * Ergebnis speichert und der Kopf auf CHARSET=UTF-8 umgeschrieben wird, war
 * der Schaden dauerhaft.
 * ================================================================== */

/**
 * Zeilenfaltung aufloesen (RFC 5545, Abschnitt 3.1): ein Zeilenende, gefolgt
 * von Leerzeichen oder Tabulator, gehoert zur vorigen Zeile.
 *
 * Auf den ROHEN Bytes, ohne /u - auch eine Datei mit ungueltigem UTF-8 geht
 * durch. Muss VOR awm_utf8() laufen (C1): manche Erzeuger falten nach 75
 * Byte, auch mitten in einem Mehrbytezeichen. Bis 1.4.14 pruefte awm_utf8()
 * die gefaltete Datei, hielt sie fuer ungueltiges UTF-8 und rechnete sie
 * GANZ als Windows-1252 um: aus jedem Umlaut wurden zwei falsche Zeichen,
 * eine Zuordnungsregel griff nicht mehr, und beim Abruf wurde das Ergebnis
 * dauerhaft gespeichert (gemessen unter 7.4, 8.4 und 8.5).
 */
function awm_ics_entfalten($text)
{
    return preg_replace("/\r?\n[ \t]/", '', (string) $text);
}

function awm_utf8($text)
{
    $text = (string) $text;
    // Gueltiges UTF-8 wird NICHT angefasst - egal, was im Kopf steht.
    if (preg_match('//u', $text)) {
        return $text;
    }
    $von = '';
    if (preg_match('/CHARSET=["\']?([A-Za-z0-9_-]+)/i', $text, $m)) {
        $von = strtoupper($m[1]);
    }
    if ($von === '' || $von === 'UTF-8' || $von === 'UTF8') {
        $von = 'WINDOWS-1252';         // deckt ISO-8859-1 mit ab
    }
    $neu = false;
    if (function_exists('iconv')) {
        $neu = @iconv($von, 'UTF-8//TRANSLIT', $text);
    }
    if ($neu === false && function_exists('mb_convert_encoding')) {
        $neu = @mb_convert_encoding($text, 'UTF-8', $von);
    }
    if ($neu === false || $neu === '') {
        // Letzte Rueckfallebene: alles Ungueltige entfernen. Lieber ein
        // fehlendes Zeichen als eine Datei, die kein JSON mehr wird.
        $neu = preg_replace('/[\x80-\xFF]/', '?', $text);
    }
    // Die Angabe im Kopf stimmt jetzt nicht mehr - sonst wandelt der
    // naechste Aufruf ein zweites Mal um.
    return preg_replace('/CHARSET=["\']?[A-Za-z0-9_-]+/i', 'CHARSET=UTF-8', (string) $neu);
}

/**
 * Sieht das nach einem brauchbaren Kalender aus?
 *
 * Fuer den Datei-Upload: was nicht ins Muster passt, wird ABGEWIESEN und
 * gemeldet, nicht zurechtgebogen. Rueckgabe: '' = in Ordnung, sonst der
 * Grund.
 */
function awm_ics_pruefen($text)
{
    $text = (string) $text;
    // U10: die Gruende ueber Sprachschluessel (die englische Seite war deutsch).
    if (trim($text) === '') {
        return awm_t_oder('PRUEF.ICS_LEER', 'Die Datei ist leer.');
    }
    if (strpos($text, 'BEGIN:VCALENDAR') === false) {
        return awm_t_oder('PRUEF.ICS_KEIN', 'Das ist keine iCal-Datei - BEGIN:VCALENDAR fehlt.');
    }
    if (substr_count($text, 'BEGIN:VEVENT') < 1) {
        return awm_t_oder('PRUEF.ICS_OHNE', 'Die Datei enthaelt keinen einzigen Termin (BEGIN:VEVENT).');
    }
    return '';
}

/* ---------------- ICS auswerten ---------------- */

/**
 * Ein Datum aus einer iCal-Eigenschaft.
 *
 * Bis 1.3.8 wurden stur die ersten acht Ziffern genommen. Fuer
 * "DTSTART;TZID=Europe/Berlin;VALUE=DATE:20260112" - so schreibt es der AWM -
 * ist das richtig. Fuer die UTC-Form nicht: "20260104T230000Z" ist in
 * Europe/Berlin bereits der 05.01., und die Ansage kam einen Tag zu frueh.
 * Gemessen am 20.08.2026.
 */
function awm_ics_datum($wert, $tzid = '')
{
    $wert = trim((string) $wert);
    if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/', $wert, $m)) {
        $ts = gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
        return date('Ymd', $ts);       // date() rechnet in Europe/Berlin
    }
    /* C11: eine Ortszeit mit TZID in die eigene Zeitzone umrechnen. Bis
     * 1.4.14 wurde der Parameter nicht gelesen: DTSTART;TZID=UTC:20260111T230000
     * ergab den 11.01., dieselbe Zeit als ...Z den 12.01. Eine unbekannte
     * Zone (etwa ein Windows-Name) faellt auf die ersten acht Ziffern zurueck,
     * wie bisher. */
    $tzid = trim((string) $tzid);
    if ($tzid !== '' && preg_match('/^(\d{8})T(\d{6})$/', $wert, $m)) {
        try {
            $d = DateTime::createFromFormat('YmdHis', $m[1] . $m[2], new DateTimeZone($tzid));
            if ($d !== false) {
                $d->setTimezone(new DateTimeZone(date_default_timezone_get()));
                return $d->format('Ymd');
            }
        } catch (Exception $e) {
            // unbekannte Zone - weiter unten die ersten acht Ziffern
        }
    }
    if (preg_match('/^(\d{8})/', $wert, $m)) {
        return $m[1];
    }
    return '';
}

/** Die TZID aus den Parametern einer Eigenschaft (";TZID=Europe/Berlin"), sonst ''. */
function awm_ics_tzid($param)
{
    return preg_match('/;TZID=("?)([^";:]+)\1/i', (string) $param, $m) ? trim($m[2]) : '';
}

/**
 * Gruppe 18 (1.4.26; A12, Entwurf 3.6, Probe probe_a12 24/24): UNTIL nach RFC 5545 3.3.10 je DTSTART-Form.
 * Bis 1.4.25 wurde ein UNTIL ...Z auf das ORTSdatum umgerechnet und gegen das Datum verglichen - die Uhrzeit von
 * DTSTART ging verloren. Vier von sechs Faellen falsch (Pruefbericht A12 F1, F2, F3, F5): ein Termin am 01.01. galt
 * noch, obwohl die Serie am 31.12. endete.
 *   (a) DTSTART als DATE: der UTC-Datumsteil von UNTIL (UNTIL ...T235959Z am 31.12. heisst "bis 31.12.").
 *   (b) DTSTART mit Zeit (...Z oder TZID, sonst die eigene Zone): UNTIL in die DTSTART-Zone, Tag D, Uhrzeit t; letzter
 *       Tag D, wenn t >= DTSTART-Uhrzeit, sonst D - 1; dieser Termin in die eigene Zone umgerechnet (wie C11).
 *   (c) UNTIL als DATE oder ohne Z: unveraendert ($bisher).
 */
function awm_until_nach_dtstart($until_roh, $dt_param, $dt_wert, $bisher)
{
    if (!preg_match('/^(\d{8})T(\d{6})Z$/i', trim((string) $until_roh), $u)) { return $bisher; }
    $dt = trim((string) $dt_wert);
    if (preg_match('/^\d{8}$/', $dt)) { return $u[1]; }
    if (preg_match('/^\d{8}T(\d{6})Z$/i', $dt, $m)) {
        $zone = 'UTC';
    } elseif (preg_match('/^\d{8}T(\d{6})$/', $dt, $m)) {
        $zone = awm_ics_tzid($dt_param);
        if ($zone === '') { $zone = date_default_timezone_get(); }
    } else {
        return $bisher;
    }
    $zeit = $m[1];
    try {
        $tz = new DateTimeZone($zone);
    } catch (Exception $e) {
        $tz = new DateTimeZone(date_default_timezone_get());
    }
    $ui = new DateTime($u[1] . 'T' . $u[2], new DateTimeZone('UTC'));
    $ui->setTimezone($tz);
    $tag = clone $ui;
    if ($ui->format('His') < $zeit) { $tag->modify('-1 day'); }
    $o = DateTime::createFromFormat('YmdHis', $tag->format('Ymd') . $zeit, $tz);
    if ($o === false) { return $bisher; }
    $o->setTimezone(new DateTimeZone(date_default_timezone_get()));
    return $o->format('Ymd');
}

/** Alle Datumsangaben einer Eigenschaft (EXDATE/RDATE koennen Listen sein). */
function awm_ics_datumsliste($ev, $name)
{
    $out = array();
    // Die Kommaliste ist der Fall, den 1.3.8 verlor: der Ausdruck verlangte
    // das Praefix "EXDATE...:" vor JEDEM Treffer, also blieb nach dem ersten
    // Datum der Rest der Zeile liegen. Gemessen am 20.08.2026:
    // "EXDATE;VALUE=DATE:20260112,20260119,20260126" ergab nur den 12.01.,
    // und an den beiden anderen Tagen meldete das Plugin eine Abholung, die
    // der Entsorger abgesagt hatte. (Der Muenchner Export schreibt je Zeile
    // ein Datum - der Fehler traf also andere Entsorger.)
    if (!preg_match_all('/^' . $name . '([^:\r\n]*):([^\r\n]+)/mi', $ev, $mm)) {
        return $out;
    }
    foreach ($mm[2] as $nr => $zeile) {
        $tzid = awm_ics_tzid($mm[1][$nr]);          // C11
        foreach (explode(',', $zeile) as $stueck) {
            $d = awm_ics_datum($stueck, $tzid);
            if ($d !== '') { $out[] = $d; }
        }
    }
    return array_values(array_unique($out));
}

/** Text einer Eigenschaft, mit aufgeloesten Maskierungen. */
function awm_ics_text($ev, $name)
{
    if (!preg_match('/^' . $name . '[^:\r\n]*:([^\r\n]*)/mi', $ev, $m)) {
        return '';
    }
    // \N ist nach RFC 5545 gleichwertig zu \n - bis 1.3.8 blieb es woertlich
    // stehen und wanderte so in den Hinweis, ins MQTT-Thema und in die
    // Oberflaeche.
    /* Zeichen fuer Zeichen aufloesen, nicht mit str_replace der Reihe nach.
     *
     * str_replace arbeitet die Liste nacheinander ab. Bei "C:\\neu"
     * (maskierter Rueckstrich, dann ein n) griff die \n-Regel auf das zweite
     * Zeichenpaar und frass das n: gemessen am 05.09.2026 kam "Pfad C:\ eu"
     * heraus. Der Rueckstrich muss zuerst gelesen werden - und genau das
     * macht ein Durchlauf mit Rueckruf. */
    return trim(preg_replace_callback('/\\\\(.)/s', function ($t) {
        switch ($t[1]) {
            case 'n': case 'N': return ' ';
            case ',': return ',';
            case ';': return ';';
            case '\\': return '\\';
        }
        return $t[1];       // unbekannte Maskierung: das Zeichen selbst
    }, $m[1]));
}

/** Termine eines Kalenders samt geltender Folgedatei, gleiche Termine nur einmal. */
function awm_series($cal = 1) {
    $serien = awm_series_datei(awm_icsfile($cal), $cal);
    if (!awm_folge_gilt($cal)) {
        return $serien;
    }
    $da = array();
    foreach ($serien as $s) { $da[$s['start'] . '|' . $s['summary'] . '|' . $s['rrule']] = 1; }
    foreach (awm_series_datei(awm_folgedatei($cal), $cal) as $s) {
        if (!isset($da[$s['start'] . '|' . $s['summary'] . '|' . $s['rrule']])) { $serien[] = $s; }
    }
    return $serien;
}

/** Serien einer Datei einlesen (inkl. Einzeltermine, z. B. "Achtung: ..."-Verschiebungen). */
function awm_series_datei($f, $cal = 1) {
    if (!is_file($f)) {
        return array();
    }
    // Zeichensatz auch beim Einlesen pruefen: Kalender, die vor 1.3.0
    // abgerufen wurden, liegen noch so auf der Platte, wie sie kamen.
    // C1: ZUERST entfalten, dann awm_utf8() - bis 1.4.14 umgekehrt.
    $ics = awm_utf8(awm_ics_entfalten((string) file_get_contents($f)));

    // METHOD:CANCEL sagt: diese Nachricht sagt Termine AB. Sie als
    // Terminliste zu lesen waere die Umkehrung ihrer Bedeutung.
    if (preg_match('/^METHOD:CANCEL/mi', $ics)) {
        awm_log('Kalender ' . $cal . ': METHOD:CANCEL - die Datei sagt Termine ab, sie enthaelt keine.');
        return array();
    }

    $serien = array();
    $ausnahmen = array();          // UID => Liste der ersetzten Datumsangaben
    $parts = explode('BEGIN:VEVENT', $ics);
    foreach ($parts as $i => $ev) {
        if ($i === 0) {
            continue;
        }
        // Grenze des Termins beachten. Ohne das reichte der letzte Abschnitt
        // bis zum Dateiende - stand dort ein VTIMEZONE (nach RFC zulaessig),
        // uebernahm der Einzeltermin dessen RRULE. Gemessen am 20.08.2026:
        // aus einem Einzeltermin wurde freq='YEARLY'.
        $ende = strpos($ev, 'END:VEVENT');
        if ($ende !== false) {
            $ev = substr($ev, 0, $ende);
        }
        // Der Wecker gehoert nicht zum Termin - er bringt eine eigene
        // DESCRIPTION mit. Der AWM-Export legt in jeden Termin einen.
        $ev = preg_replace('/BEGIN:VALARM.*?END:VALARM/s', '', $ev);

        // Abgesagte Termine sind keine Termine.
        /* 1.4.31 (AW-2): eine abgesagte INSTANZ nimmt ihren Tag aus der Serie. Bis 1.4.30 stand das
         * continue vor der Auswertung von RECURRENCE-ID, und die Serie traf den abgesagten Tag weiter
         * (Ansage und Push fuer eine Abholung, die nicht kommt). */
        if (preg_match('/^STATUS:CANCELLED/mi', $ev)) {
            if (preg_match('/^RECURRENCE-ID([^:\r\n]*):([^\r\n]+)/mi', $ev, $mrec)) {
                $ersetzt = awm_ics_datum($mrec[2], awm_ics_tzid($mrec[1]));
                $uid_ab = awm_ics_text($ev, 'UID');
                if ($ersetzt !== '' && $uid_ab !== '') {
                    if (!isset($ausnahmen[$uid_ab])) { $ausnahmen[$uid_ab] = array(); }
                    $ausnahmen[$uid_ab][] = $ersetzt;
                }
            }
            continue;
        }
        if (!preg_match('/^DTSTART([^:\r\n]*):([^\r\n]+)/mi', $ev, $md)) {
            continue;
        }
        $start = awm_ics_datum($md[2], awm_ics_tzid($md[1]));     // C11
        if ($start === '') {
            continue;
        }
        $s = array('start' => $start, 'summary' => '', 'freq' => null, 'interval' => 1,
                   'until' => '99991231', 'count' => 0, 'byday' => array(),
                   'bymonthday' => array(), 'bymonth' => array(), 'bysetpos' => array(),
                   'wkst' => 1, 'exdates' => array(), 'rdates' => array(),
                   'desc' => '', 'uid' => '', 'rrule' => '');
        $s['summary'] = awm_ics_text($ev, 'SUMMARY');
        $s['desc'] = awm_ics_text($ev, 'DESCRIPTION');
        $s['uid'] = awm_ics_text($ev, 'UID');
        if (preg_match('/^RRULE:([^\r\n]+)/mi', $ev, $mr)) {
            // Ab 1.1.0 wird die RRULE vollstaendig zerlegt (awm_regeln.php).
            // Bis 1.0.2 wurden BYDAY, BYMONTHDAY und COUNT ignoriert - bei
            // monatlichen Kalendern fiel dadurch fast das ganze Jahr weg.
            $s['rrule'] = trim($mr[1]);
            $s = array_merge($s, awm_rrule_lesen($mr[1]));
            /* Gruppe 18 (1.4.26; A12): UNTIL nach der Form von DTSTART (awm_until_nach_dtstart()). */
            if (preg_match('/(?:^|;)UNTIL=([^;]+)/i', $mr[1], $mu)) {
                $s['until'] = awm_until_nach_dtstart(trim($mu[1]), $md[1], $md[2], $s['until']);
            }
        }
        $s['exdates'] = awm_ics_datumsliste($ev, 'EXDATE');
        $s['rdates'] = awm_ics_datumsliste($ev, 'RDATE');

        // RECURRENCE-ID: dieser Termin ERSETZT eine Instanz der Serie mit
        // derselben UID. Bis 1.3.8 kam er als zusaetzlicher Einzeltermin
        // dazu, waehrend der Originaltermin stehenblieb - zwei Ansagen, eine
        // davon falsch.
        if (preg_match('/^RECURRENCE-ID([^:\r\n]*):([^\r\n]+)/mi', $ev, $mrec)) {
            $ersetzt = awm_ics_datum($mrec[2], awm_ics_tzid($mrec[1]));     // C11
            if ($ersetzt !== '' && $s['uid'] !== '') {
                if (!isset($ausnahmen[$s['uid']])) { $ausnahmen[$s['uid']] = array(); }
                $ausnahmen[$s['uid']][] = $ersetzt;
            }
            $s['freq'] = null;          // die Ausnahme selbst ist ein Einzeltermin
        }
        $serien[] = $s;
    }
    // Die ersetzten Termine aus der jeweiligen Serie herausnehmen.
    if ($ausnahmen) {
        foreach ($serien as $k => $s) {
            if ($s['freq'] === null || $s['uid'] === '' || !isset($ausnahmen[$s['uid']])) {
                continue;
            }
            $serien[$k]['exdates'] = array_values(array_unique(
                array_merge($s['exdates'], $ausnahmen[$s['uid']])));
        }
    }
    return $serien;
}

/** Holt eine Serie am Datum (Ymd) ab? */
function awm_pickup($s, $ymd) {
    // Ab 1.1.0 macht das awm_trifft() in awm_regeln.php - mit allen
    // Frequenzen. Fuer FREQ=WEEKLY ohne BYDAY ist das Ergebnis Zeile fuer
    // Zeile dasselbe wie in 1.0.2; die Selbstpruefung weist das nach.
    return awm_trifft($s, $ymd);
}

/**
 * Eigene Sondertermine des Anwenders.
 *
 * Weihnachtsbaum, Sperrmuell auf Abruf, der Gruenschnitt-Container am
 * Ortsrand - das steht in keinem ICS und muss trotzdem erinnert werden. Sie
 * werden wie Einzeltermine aus der Datei behandelt und laufen damit durch
 * dieselbe Rechnung: Zaehler, MQTT, Ansage, Loxone-Zeile.
 */
function awm_eigene_termine($cal = 1) {
    $cfg = awm_config();
    $cals = isset($cfg['cals']) && is_array($cfg['cals']) ? array_values($cfg['cals']) : array();
    $i = awm_cal_platz($cals, max(1, (int) $cal));        // C2: Nummer -> Platz
    $liste = isset($cals[$i]['termine']) && is_array($cals[$i]['termine']) ? $cals[$i]['termine'] : array();
    $arten = awm_tonnenarten();
    $out = array();
    foreach ($liste as $t) {
        $t = (array) $t;
        $d = preg_replace('/[^0-9]/', '', (string) (isset($t['datum']) ? $t['datum'] : ''));
        $tonne = (string) (isset($t['tonne']) ? $t['tonne'] : '');
        if (strlen($d) !== 8 || awm_tagnummer($d) < 0 || !isset($arten[$tonne])) {
            continue;
        }
        $out[] = array(
            'start' => $d, 'freq' => null, 'interval' => 1, 'until' => '99991231',
            'count' => 0, 'byday' => array(), 'bymonthday' => array(), 'bymonth' => array(),
            'bysetpos' => array(), 'wkst' => 1, 'exdates' => array(), 'rdates' => array(),
            'summary' => trim((string) (isset($t['text']) ? $t['text'] : '')) !== ''
                         ? trim((string) $t['text']) : $arten[$tonne]['text'],
            'desc' => '', 'uid' => 'eigen', 'rrule' => '', 'eigen' => $tonne,
        );
    }
    return $out;
}

/** Termine, die nicht aus der Kalenderdatei kommen: eigene Sondertermine und die Gelbe Tonne Muenchen. */
function awm_zusatz_termine($cal = 1) {
    return array_merge(awm_eigene_termine($cal), awm_gelb_termine($cal));
}

/** Welche Tonnen werden am Datum (Ymd) abgeholt? */
function awm_bins($serien, $ymd, $cal = 1) {
    // Die vier alten Schluessel bleiben an erster Stelle - daran haengen
    // Konfiguration, MQTT-Themen und Loxone-Bausteine.
    $t = awm_tonnen_leer();
    $t['texte'] = array();
    $regeln = awm_regeln($cal);
    $modus = awm_regeln_modus($cal);
    foreach ($serien as $s) {
        if (!awm_pickup($s, $ymd)) {
            continue;
        }
        // Eigene Termine tragen ihre Tonne mit sich - da wird nicht geraten.
        if (!empty($s['eigen'])) {
            $t[$s['eigen']] = 1;
        } else {
            $b = awm_bins_regeln($s['summary'], $regeln, $modus);
            foreach ($b as $k => $v) {
                if ($v) { $t[$k] = 1; }
            }
        }
        $t['texte'][] = $s['summary'];
    }
    $t['texte'] = array_values(array_unique($t['texte']));
    return $t;
}

/**
 * Ausgefallene Termine ohne Ersatz.
 *
 * Gemessen am echten AWM-Kalender (20.08.2026): die Papiertonne hat drei
 * EXDATE-Termine - 02.04., 30.04. und 14.05.2026 - und KEINEN Ersatztermin
 * dazu. Aus dem 14-Tage-Takt werden dadurch einmal 28 und einmal 42 Tage
 * Pause. Das Plugin sagte dazu bisher nichts; man merkt es, wenn die Tonne
 * voll ist.
 *
 * Gemeldet wird ein EXDATE nur dann, wenn im Umkreis von sieben Tagen
 * keine Abholung derselben Tonne stattfindet - sonst waere jeder normale
 * Feiertagsersatz eine Meldung.
 */
function awm_luecken($serien, $cal = 1, $von = null, $bis = null)
{
    $von = $von === null ? date('Ymd') : $von;
    $bis = $bis === null ? date('Ymd', strtotime('+180 days')) : $bis;
    $regeln = awm_regeln($cal);
    $modus = awm_regeln_modus($cal);
    $out = array();
    $geprueft = 0;
    $gekappt = 0;
    foreach ($serien as $s) {
        if (empty($s['exdates']) || $s['freq'] === null) {
            continue;
        }
        $bins = awm_bins_regeln($s['summary'], $regeln, $modus);
        $tonnen = array();
        foreach ($bins as $k => $v) { if ($v) { $tonnen[] = $k; } }
        if (!$tonnen) { continue; }
        foreach ($s['exdates'] as $ex) {
            if ($ex < $von || $ex > $bis) { continue; }
            $n = awm_tagnummer($ex);
            if ($n < 0) { continue; }
            // Harte Obergrenze. Die Suche ist verschachtelt; was darueber
            // hinausgeht, wird NICHT stillschweigend weggelassen, sondern
            // gezaehlt und gemeldet.
            if ($geprueft >= AWM_LUECKEN_MAX) { $gekappt++; continue; }
            $geprueft++;
            $ersatz = '';
            // Der Tag selbst gehoert MIT geprueft: der AWM legt fuer den
            // Ersatz einen eigenen "Achtung"-Einzeltermin an, und der liegt
            // auf genau dem Datum, das die Serie ausschliesst. Ohne d=0
            // meldete die Luecken-Erkennung die drei Weihnachtstermine als
            // Ausfall, obwohl abgeholt wird (gemessen 20.08.2026).
            for ($d = 0; $d <= 7; $d++) {
                foreach (($d === 0 ? array(0) : array(-$d, $d)) as $vz) {
                $tag = awm_datum_aus_tagnummer($n + $vz);
                $b = awm_bins($serien, $tag, $cal);
                foreach ($tonnen as $tk) {
                    if (!empty($b[$tk])) { $ersatz = $tag; break 3; }
                }
                }
            }
            if ($ersatz === '') {
                $out[] = array('datum' => $ex, 'tonnen' => $tonnen, 'titel' => $s['summary']);
            }
        }
    }
    usort($out, function ($a, $b) { return strcmp($a['datum'], $b['datum']); });
    if ($gekappt > 0) {
        awm_log('Luecken-Suche: ' . AWM_LUECKEN_MAX . ' gestrichene Termine geprueft, '
              . $gekappt . ' weitere NICHT - die Liste ist unvollstaendig.');
    }
    return $out;
}

/**
 * Entscheidung 4 (29.09.2026), C8: sind die Kalenderdaten zu alt fuer OK=1?
 *
 * Grenze: das Dreifache des Abrufabstands (3 x fetch_days x 24 Stunden). Nur
 * fuer Kalender MIT Adresse - ein hochgeladener Kalender hat keinen Takt,
 * eine blinde Altersgrenze setzte ihn sonst nach 3 x fetch_days auf 0,
 * obwohl nichts gestoert ist.
 */
function awm_daten_zu_alt($cal, $alter_h, $cfg = null)
{
    if ((int) $alter_h < 0) { return false; }
    $c = awm_cal($cal);
    if ($c === null || $c['url'] === '') { return false; }
    if ($cfg === null) { $cfg = awm_config(); }
    return (int) $alter_h > 3 * max(1, (int) $cfg['fetch_days']) * 24;
}

/**
 * AWM-a1 (Entscheidung 16, 30.09.2026): stammen die gespeicherten Daten von
 * einer ANDEREN Adresse als der eingestellten, und ist der Abruf der
 * eingestellten gescheitert? Bis 1.4.16 galten die alten Daten dann bis zur
 * Altersgrenze (C8) weiter - Termine einer anderen Strasse mit OK=1.
 * Ein Stand ohne Merker 'daten_adresse' (bis 1.4.16) gilt als gleiche
 * Adresse; ein hochgeladener Kalender (ohne Adresse) nie.
 */
function awm_daten_fremde_adresse($cal, $fstand = null)
{
    $c = awm_cal($cal);
    if ($c === null || $c['url'] === '') { return false; }
    if ($fstand === null) { $fstand = awm_fetchstand($cal); }
    if (!isset($fstand['daten_adresse']) || !empty($fstand['ok'])) { return false; }
    $jetzt = awm_adresse_kennung($c['url']);
    return (string) $fstand['daten_adresse'] !== $jetzt
        && isset($fstand['adresse']) && (string) $fstand['adresse'] === $jetzt;
}

/** Loxone rechnet in Sekunden seit dem 01.01.2009. 0 = kein Datum. */
function awm_loxzeit($ymd)
{
    $n = awm_tagnummer((string) $ymd);
    if ($n < 0) { return 0; }
    // Ortszeit 00:00 des Tages, damit Loxone denselben Tag anzeigt.
    $ts = mktime(0, 0, 0, (int) substr($ymd, 4, 2), (int) substr($ymd, 6, 2), (int) substr($ymd, 0, 4));
    return max(0, $ts - AWM_LOXEPOCHE);
}

/** Stufe des Kalenderendes fuer Healthcheck und Meldung: 6 bis eine Woche davor, dann 4, danach 3. */
function awm_ende_stufe($letzter)
{
    if ((string) $letzter === '') { return 4; }
    $rest = awm_tagnummer((string) $letzter) - awm_tagnummer(date('Ymd'));
    return $rest < 0 ? 3 : ($rest < 7 ? 4 : 6);
}

/** Stufe fuer die Meldung wie in awm_gesund_lage(): Solange ein anderer Kalender gilt, hoechstens eine Warnung. */
function awm_melde_stufe($cal, $stufe)
{
    if ($stufe !== 3) { return $stufe; }
    foreach (awm_cals() as $n => $c) {
        if ($n === (int) $cal) { continue; }
        $st = gesund_json(awm_tmpdir() . '/state_' . $n . '.json');
        $b = awm_gesund_kalender($n, $c, is_array($st) ? $st : array(), awm_config());
        if ($b === null || $b[0] !== 3) { return 4; }
    }
    return 3;
}

/** Kompletter Zustand eines Kalenders (mit Cache 10 min). */
function awm_state($force = false, $cal = 1) {
    $cfg = awm_config();
    $p = awm_paths();
    $cal = max(1, (int) $cal);
    $cache = awm_tmpdir() . '/state_' . $cal . '.json';
    $icst = is_file(awm_icsfile($cal)) ? filemtime(awm_icsfile($cal)) : 0;
    foreach (array(awm_folgedatei($cal), awm_gelb_datei($cal)) as $f) {
        if (is_file($f)) { $icst = max($icst, filemtime($f)); }
    }
    // Die Konfiguration gehoert in die Gueltigkeit des Zwischenspeichers.
    // Bis 1.3.8 blieb nach einer Aenderung von lookahead, den Stichwoertern
    // oder der Kalender-URL bis zu 600 Sekunden der alte Stand stehen - in
    // der Oberflaeche, in awm.php und ueber MQTT.
    $cfgt = is_file($p['config']) ? filemtime($p['config']) : 0;
    if (!$force && is_file($cache) && time() - filemtime($cache) < 600
        && filemtime($cache) >= $icst && filemtime($cache) >= $cfgt) {
        $c = json_decode((string) file_get_contents($cache), true);
        if (is_array($c) && isset($c['datum']) && $c['datum'] === date('Ymd')) {
            return $c;
        }
    }
    /* C14: ein NICHT eingerichteter Kalenderplatz hat keine Daten - auch
     * wenn noch eine alte kalender_N.ics daliegt. Bis 1.4.14 meldete
     * awm.php?cal=3 dann OK=1 und die Termine einer frueheren Einrichtung. */
    $eingerichtet = awm_cal($cal) !== null;
    $haupt = $eingerichtet ? awm_series($cal) : array();
    $serien = $eingerichtet ? array_merge($haupt, awm_eigene_termine($cal)) : array();
    $ereignisse = count($serien);
    if ($eingerichtet) { $serien = array_merge($serien, awm_gelb_termine($cal)); }
    $arten = array_keys(awm_tonnenarten());
    $leer_i = array();
    $leer_s = array();
    foreach ($arten as $k) { $leer_i[$k] = -1; $leer_s[$k] = ''; }

    $fstand = awm_fetchstand($cal);
    $st = array(
        'ok' => $ereignisse ? 1 : 0,
        'cal' => $cal,
        'datum' => date('Ymd'),
        'heute' => awm_bins($serien, date('Ymd'), $cal),
        'morgen' => awm_bins($serien, date('Ymd', strtotime('+1 day')), $cal),
        'tage' => $leer_i,
        'naechste' => $leer_s,
        'termine' => array(),
        'hinweis' => '',
        'warnung' => 0,
        'letzter' => '',
        'ereignisse' => $ereignisse,
        'next' => array('tage' => -1, 'datum' => '', 'tonnen' => array()),
        'alter' => -1,
        'abruf_ok' => $eingerichtet ? (int) $fstand['ok'] : 0,
        'abruf_grund' => (string) $fstand['grund'],
        'ts' => time(),
    );
    $icsdatei = awm_icsfile($cal);
    if (is_file($icsdatei)) {
        $st['alter'] = (int) floor((time() - filemtime($icsdatei)) / 3600);
    }
    $look = max(7, min(90, (int) $cfg['lookahead']));
    for ($d = 0; $d <= $look; $d++) {
        $ymd = date('Ymd', strtotime("+$d day"));
        $x = awm_bins($serien, $ymd, $cal);
        foreach ($arten as $k) {
            if ($x[$k] && $st['tage'][$k] < 0) {
                $st['tage'][$k] = $d;
                $st['naechste'][$k] = $ymd;
            }
        }
        if ($x['texte']) {
            $st['termine'][] = array($ymd, implode(' | ', $x['texte']));
            // Die naechste Abholung ueberhaupt - damit der Miniserver nicht
            // das Minimum ueber acht Zaehler selbst bilden muss (und dabei
            // die -1 ausschliessen).
            if ($st['next']['tage'] < 0) {
                $treffer = array();
                foreach ($arten as $k) { if ($x[$k]) { $treffer[] = $k; } }
                if ($treffer) {
                    $st['next'] = array('tage' => $d, 'datum' => $ymd, 'tonnen' => $treffer);
                }
            }
        }
    }
    // Feiertags-/Verschiebungs-Hinweis der naechsten 14 Tage.
    $woerter = awm_hinweis_woerter();
    $heute_nr = awm_tagnummer(date('Ymd'));
    foreach ($serien as $s) {
        if ($s['freq'] !== null && $s['freq'] !== '') {
            continue;                 // nur Einzeltermine sind Verschiebungen
        }
        $text = $s['summary'] . ' ' . $s['desc'];
        $treffer = false;
        foreach ($woerter as $wort) {
            if (stripos($text, $wort) !== false) { $treffer = true; break; }
        }
        if (!$treffer) {
            continue;
        }
        $diff = awm_tagnummer($s['start']) - $heute_nr;
        if (awm_tagnummer($s['start']) >= 0 && $diff >= 0 && $diff <= 14) {
            $st['hinweis'] = trim($s['summary']) . ($s['desc'] !== '' ? ' - ' . $s['desc'] : '');
            break;
        }
    }
    /* Jahreswechsel-Warnung: Kalender liefert bald keine Termine mehr.
     *
     * Der letzte Termin wird jetzt aus awm_serie_ende() genommen, nicht mehr
     * aus UNTIL. Eine Serie mit COUNT und ohne UNTIL galt damit als
     * unendlich, auch wenn ihr letzter Termin gestern war - siehe die
     * Erklaerung bei awm_serie_ende(). Es zaehlt nur der Kalender selbst: eigene Termine und die Gelbe Tonne
     * verdeckten sonst sein Ende. */
    $ende = '';
    foreach ($haupt ? $haupt : $serien as $s) {
        $e = awm_serie_ende($s);
        if ($e === '99991231') { $ende = '99991231'; break; }
        if ($e > $ende) { $ende = $e; }
    }
    $st['letzter'] = $ende === '99991231' ? '' : $ende;
    $grenze = date('Ymd', strtotime('+30 days'));
    if ($st['ok'] && $ende !== '99991231' && $ende < $grenze) {
        $st['warnung'] = 1; // in <30 Tagen keine Termine mehr -> Link erneuern
    }
    /* C8 (Entscheidung 4 vom 29.09.2026): Daten eines Kalenders mit Adresse,
     * die aelter sind als 3 x fetch_days x 24 h, gelten nicht mehr als in
     * Ordnung - OK=0, AGE bleibt daneben unveraendert. Bis 1.4.14 blieb OK=1
     * bei einer 60 Tage alten Datei (gemessen: OK=1 FETCH=0 AGE=1440). Erst
     * NACH der Jahreswechsel-Warnung: die haengt an "Daten vorhanden", und
     * die Jahres-Erneuerung soll gerade bei einem alten Stand anlaufen. */
    if ($st['ok'] && awm_daten_zu_alt($cal, $st['alter'], $cfg)) {
        $st['ok'] = 0;
        $st['ok_grund'] = 'alt';
    }
    /* AWM-a1 (Entscheidung 16): scheiterte der Abruf der NEUEN Adresse, sind
     * die gespeicherten Termine die der alten - sie gelten sofort als
     * ungueltig, gekennzeichnet wie zu alte Daten. */
    if ($st['ok'] && awm_daten_fremde_adresse($cal, $fstand)) {
        $st['ok'] = 0;
        $st['ok_grund'] = 'adresse';
        awm_log_if_changed('fremde_adresse_' . $cal, 'Kalender ' . $cal . ': der Abruf der neuen '
            . 'Adresse ist gescheitert - die gespeicherten Termine stammen von der alten Adresse '
            . 'und gelten nicht mehr (OK=0).');
    }
    /* Ersatzlos gestrichene Termine.
     *
     * Gemessen am echten AWM-Kalender: die Papiertonne hat drei EXDATE-
     * Termine ohne Ersatz, aus dem 14-Tage-Takt werden einmal 28 und einmal
     * 42 Tage. Bis 1.3.8 sagte das Plugin dazu nichts. */
    $st['luecken'] = awm_luecken($serien, $cal);
    $st['luecke_tage'] = 0;
    if ($st['luecken']) {
        $tn = awm_tagnummer($st['luecken'][0]['datum']) - $heute_nr;
        $st['luecke_tage'] = max(0, $tn);
    }
    // Unteilbar, damit awm.php nie eine halb geschriebene Datei liest.
    awm_json_schreiben($cache, $st);
    $kurz = array();
    foreach ($arten as $k) { $kurz[] = strtoupper(substr($k, 0, 1)) . '=' . $st['morgen'][$k]; }
    awm_log_if_changed('zustand_' . $cal, 'morgen ' . implode(' ', $kurz)
        . ' | Warnung=' . $st['warnung'] . ' | Abruf=' . $st['abruf_ok']);
    if ($st['warnung']) {
        // 1.4.36 (A10): der Satz nach der Art der Quelle (awm_kalender_endet_schluessel()).
        $ke = awm_kalender_endet_schluessel(awm_cal($cal));
        if ($ke === 'KALENDER_ENDET_SEITE') {
            $ke_text = awm_t_oder('MELDUNG.KALENDER_ENDET_SEITE',
                    'Der Abfuhrkalender liefert in weniger als 30 Tagen keine Termine mehr. Diese Quelle hat '
                    . 'keinen Link, der erneuert wird: das Plugin liest bei jedem Abruf die Seite des Entsorgers '
                    . 'neu. Die Termine fuers Folgejahr erscheinen, sobald der Entsorger sie dort veroeffentlicht.');
        } elseif ($ke === 'KALENDER_ENDET_DATEI') {
            $ke_text = awm_t_oder('MELDUNG.KALENDER_ENDET_DATEI',
                    'Der Abfuhrkalender liefert in weniger als 30 Tagen keine Termine mehr. Eine hochgeladene '
                    . 'Datei wird nicht erneuert: bitte die Datei fuers Folgejahr beim Entsorger holen und im '
                    . 'Reiter Einstellungen hochladen.');
        } else {
            $ke_text = awm_t_oder('MELDUNG.KALENDER_ENDET',
                    'Der Abfuhrkalender liefert in weniger als 30 Tagen keine Termine mehr. '
                    . 'Das Plugin ruft die Adresse bis dahin taeglich ab; erscheinen bis zum Ende keine neuen '
                    . 'Termine, muss ein frischer iCal-Link beim Entsorger geholt werden.');
            $ke_c = awm_cal($cal);
            $ke_text = trim($ke_text . ' ' . ($ke_c !== null ? awm_renew_hinweis($cal, $ke_c['url']) : ''));
        }
        $stufe = awm_melde_stufe($cal, awm_ende_stufe($ende));
        awm_notify($stufe, $ke_text, 'jahr_' . $cal, $stufe === 6 ? 'bald' : '');
    } elseif ($st['ok']) {
        awm_notify_frei('jahr_' . $cal);
    }
    return $st;
}

/* ==================================================================
 * Sondertage, Ruhezeiten und Urlaub
 *
 * Bis 1.3.8 sprach das Haus auch dann, wenn niemand da war. Die Quelle der
 * Sondertage ist das (optionale) LoxBerry-Plugin "Ferien und Feiertage" -
 * ist es nicht installiert, sind alle Werte 0 und es bleibt bei der
 * Uhrzeitregel. Uebernommen aus dem Abfahrts-Assistenten, wo es geprueft
 * laeuft; nur das Kuerzel ist getauscht.
 * ================================================================== */

function awm_webport() {
    /* Nr. 36 b: aus der gemeinsamen Sprachausgabe (Webserver.Port oder WEBSERVER.Port, sonst 80). */
    $p = awm_paths();
    return ansage_webport($p['lbhome'] !== '' ? $p['lbhome'] . '/config/system/general.json' : '');
}

/** Die Ausgabearten, die dieses Plugin anbietet: wie bis 1.4.20, dazu "aus" - und seit 1.4.26 (Gruppe 18,
 *  Pflegewelle 22, Entscheidung Abfuhrkalender 2) mit Sonos4Lox und, ab Modul 1.1.4, SonoX (ungemessen, kein Sonos im
 *  Haus; das Modul prueft Installation und Zone). Die Fassungspruefung schuetzt vor einer zuerst geladenen aelteren
 *  Abschrift (awm_daytype() bindet ferien_lib.php mit eigener Abschrift ein); in dieser Linie gilt die eigene. */
function awm_ansage_modi() {
    $m = array('aus', 'musicserver', 'ms4h', 'audioserver', 'custom', 'alexang', 'cc4lox', 'sonos4lox');
    if (version_compare(ANSAGE_FASSUNG, '1.1.4', '>=')) { $m[] = 'sonox'; }
    return $m;
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): bietet diese Linie die Tabelle der weiteren Ausgabeziele an? Nur, wenn die
 *  geladene Abschrift sie kann - laden zwei Abschriften im selben Prozess, gilt die zuerst geladene. */
function awm_mit_zielen() {
    return version_compare(ANSAGE_FASSUNG, '1.2.0', '>=') && function_exists('ansage_ziele_html')
        && function_exists('ansage_ziele_pruefen') && function_exists('ansage_testknoepfe_html');
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): die Schluessel des Ansageblocks, die diese Linie prueft und aus einer
 *  Sicherung annimmt - die des Moduls und, wenn die geladene Abschrift sie kann, die Liste der weiteren Ziele. */
function awm_ansage_schluessel() {
    $s = array_keys(ansage_vorgaben());
    if (awm_mit_zielen()) { $s[] = 'ziele'; }
    return $s;
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1), X-2 mit flachen Schluesseln (name.N): die Felder der Tabelle heissen im
 *  Formular name[N] (N = 2..6, ansage_ziel_feldnamen()). awm_ziele_x2_name() macht daraus name.N (Beanstandung und
 *  Markierung), awm_ziele_x2_post() aus den gesammelten Eingaben wieder das POST der Tabelle (ziele_post). */
function awm_ziele_x2_name($n) {
    return is_string($n) ? (string) preg_replace('/^(tts_ziel_[a-z]+)\[([2-9])\]\z/', '$1.$2', $n) : $n;
}
function awm_ziele_x2_post(array $werte) {
    $p = array();
    foreach ($werte as $k => $v) {
        if (is_string($v) && preg_match('/^(tts_ziel_[a-z]+)\.([2-9])\z/', (string) $k, $m)) { $p[$m[1]][(int) $m[2]] = $v; }
    }
    return isset($p['tts_ziel_art']) ? $p : null;
}

/** Die POST-Namen der Sprachausgabe, die vom Modul abweichen: Alexa-NG und Google ohne tts_ (wie bis 1.4.20). */
function awm_ansage_namen() {
    $n = array();
    foreach (array('alexa', 'google') as $art) {
        foreach (array('geraet', 'laut', 'token', 'token_loeschen') as $f) { $n[$art . '_' . $f] = $art . '_' . $f; }
    }
    return $n;
}

/**
 * Kontext fuer die gemeinsame Sprachausgabe: Webport, Kennung dieses Plugins, Ordner der
 * letzten Ansage (Zwischenordner) und die Texte ([ANSAGE] der Sprachdateien). Ab Werk ist
 * der Music Server ohne Adresse eingestellt: 'werk' => 'musicserver' (Modul 1.1.2) - die
 * Auswahl nennt "aus" schlicht und den Music Server "(ab Werk)". Den Hinweis unter der
 * Auswahl behaelt die Linie (TTS.ART_HINWEIS, mit dem Satz zu den Zonen eines Kalenders);
 * die Umlenkung O_AUS ist seit 1.4.23 gestrichen (X-10).
 */
function awm_ansage_k() {
    /* Gruppe 18 (1.4.26; N4, E12): dazu der https-Port des LoxBerry (ansage_sslport(); ohne Wurzel 0 wie bisher). */
    return array('port' => awm_webport(), 'kopf' => array('User-Agent: LoxBerry Abfuhrkalender'),
                 'sslport' => ansage_sslport(awm_paths()['general']),
                 'ordner' => awm_tmpdir(),
                 't' => function ($s) { return awm_t($s); },
                 'werk' => 'musicserver',
                 'schluessel' => array('ART_HINWEIS' => 'TTS.ART_HINWEIS'));
}

/** Sondertage von heute bzw. eines beliebigen Tages (Ymd). */
function awm_daytype($tag = null)
{
    static $mem = array();
    $tag = $tag === null ? date('Ymd') : (string) $tag;
    if (isset($mem[$tag])) {
        return $mem[$tag];
    }
    $leer = array('feiertag' => 0, 'ferien' => 0, 'urlaub' => 0, 'quelle' => 'keine', 'name' => '');
    $cachef = awm_tmpdir() . '/daytype_' . $tag . '.json';
    if (is_file($cachef) && time() - filemtime($cachef) < 900) {
        $c = json_decode((string) @file_get_contents($cachef), true);
        if (is_array($c)) { return $mem[$tag] = ($c + $leer); }
    }
    $res = $leer;
    // 1) Die Bibliothek des Ferien-Plugins unmittelbar einbinden.
    //    WICHTIG: LBPPLUGINDIR zeigt hier auf DIESES Plugin - ohne
    //    Umschalten suchte das Ferien-Plugin im falschen Konfigurations-
    //    und Datenverzeichnis.
    $p = awm_paths();
    $kandidaten = array();
    if ($p['lbhome'] !== '') {
        $kandidaten[] = $p['lbhome'] . '/webfrontend/html/plugins/ferien/ferien_lib.php';
    }
    /* Bis 1.4.12 stand hier ein zweiter Kandidat relativ zum eigenen
     * Ablageort, zwei Ebenen hoch und dann html/plugins/ferien. Installiert
     * ist das <Wurzel>/webfrontend/html/html/plugins/... und existiert nie;
     * aus einem ausgepackten Archiv band er fremden Code aus der Umgebung
     * des Archivs ein, aus /webfrontend/html sogar ab der Laufwerkswurzel
     * (in WSL gemessen, Pruefung-AWM-Abfuhr-1.4.13, Fall C9). Ohne Wurzel
     * gibt es kein Ferien-Plugin, das gefragt werden koennte. */
    foreach ($kandidaten as $cand) {
        if (!is_file($cand)) { continue; }
        $merker = getenv('LBPPLUGINDIR');
        putenv('LBPPLUGINDIR=ferien');
        include_once $cand;
        if (function_exists('fer_data') && function_exists('fer_day')) {
            $d = fer_data();
            /* Ferien-c1: fer_day() rechnet mit JJJJ-MM-TT. Bis 1.2.15 des
             * Ferien-Plugins traf ein JJJJMMTT dort nie (Zeichenkettenvergleich
             * gegen "2026-10-03"); ab 1.2.16 nimmt es beides. Hier geht es in
             * der Form hinaus, die jede Fassung versteht. */
            $tag_iso = preg_match('/^(\d{4})(\d{2})(\d{2})\z/', $tag, $fm)
                ? $fm[1] . '-' . $fm[2] . '-' . $fm[3] : $tag;
            $info = @fer_day($d, $tag_iso);
            if (is_array($info)) {
                $res['feiertag'] = !empty($info['feiertag']) ? 1 : 0;
                $res['ferien'] = !empty($info['ferien']) ? 1 : 0;
                $res['urlaub'] = !empty($info['urlaub']) ? 1 : 0;
                $res['name'] = (string) (isset($info['feiertag_name']) && $info['feiertag_name'] !== ''
                                ? $info['feiertag_name']
                                : (isset($info['ferien_name']) ? $info['ferien_name'] : ''));
                $res['quelle'] = 'Ferien-Plugin';
            }
        }
        putenv($merker === false ? 'LBPPLUGINDIR' : 'LBPPLUGINDIR=' . $merker);
        break;
    }
    // 2) Ersatzweise die JSON-Schnittstelle - aber nur fuer HEUTE, mehr
    //    bietet sie nicht.
    if ($res['quelle'] === 'keine' && $tag === date('Ymd') && $p['lbhome'] !== '') {
        $js = awm_http_get('http://127.0.0.1:' . awm_webport() . '/plugins/ferien/ferien.php?json=1', 4);
        $d = @json_decode((string) $js, true);
        if (is_array($d) && isset($d['heute'])) {
            $res['feiertag'] = !empty($d['heute']['feiertag']) ? 1 : 0;
            $res['ferien'] = !empty($d['heute']['ferien']) ? 1 : 0;
            $res['urlaub'] = !empty($d['heute']['urlaub']) ? 1 : 0;
            $res['quelle'] = 'Ferien-Plugin (JSON)';
        }
    }
    awm_json_schreiben($cachef, $res);
    return $mem[$tag] = $res;
}

/**
 * Darf jetzt gesprochen werden? Rueckgabe: true/false, Grund ueber &$grund.
 * $k (1.4.45, Pruefstand): 'jetzt' (Rueckruf, gibt den Zeitpunkt) und die Rueckrufe von awm_ruhe_frei_ende().
 */
function awm_ruhe_aktiv(&$grund = '', array $k = array())
{
    $zeit = (isset($k['jetzt']) && is_callable($k['jetzt'])) ? (int) call_user_func($k['jetzt']) : time();
    $cfg = awm_config();
    $r = $cfg['ruhe'];
    $grund = '';
    $bis = preg_replace('/[^0-9]/', '', (string) $r['bis_datum']);
    if (strlen($bis) === 8 && date('Ymd', $zeit) <= $bis) {
        $grund = 'Ansage ist bis zum ' . substr($bis, 6, 2) . '.' . substr($bis, 4, 2) . '.' . substr($bis, 0, 4) . ' ausgesetzt';
        return true;
    }
    if (!empty($r['urlaub'])) {
        $t = awm_daytype();
        if (!empty($t['urlaub'])) {
            $grund = 'Urlaub (Quelle: ' . $t['quelle'] . ')';
            return true;
        }
    }
    if (!empty($r['nachts'])) {
        $von = preg_match('/^\d{1,2}:\d{2}$/', (string) $r['von']) ? $r['von'] : '22:00';
        $bis2 = preg_match('/^\d{1,2}:\d{2}$/', (string) $r['bis']) ? $r['bis'] : '07:00';
        $jetzt = date('H:i', $zeit);
        $drin = ($von <= $bis2) ? ($jetzt >= $von && $jetzt < $bis2)
                                : ($jetzt >= $von || $jetzt < $bis2);
        if ($drin) {
            $grund = 'Sperrzeit ' . $von . ' bis ' . $bis2;
            return true;
        }
        if (!empty($r['frei'])) {       // 1.4.45: an Nicht-Schultagen laenger ruhen (ab Werk aus)
            $ende = awm_ruhe_frei_ende($von, $bis2, $zeit, $k);
            if ($ende !== '') {
                $grund = 'Sperrzeit ' . $von . ' bis ' . $ende . ' (Nicht-Schultag, Ende aus Ferien und Feiertage)';
                return true;
            }
        }
    }
    return false;
}

/**
 * 1.4.45 (Entscheidung des Hausherrn 25.11.2026): das spaetere Ende der eigenen Ruhezeit an einem Nicht-Schultag, oder ''.
 * Nur fuer eine Ruhezeit ueber Mitternacht (von nach bis). Nicht-Schultag und Ende kommen wie bei allen Linien aus dem
 * Sprachmodul (ansage_regeln_heute_lesen(): haus/kalender/datum und haus/kalender/heute/frei von Ferien und Feiertage,
 * ohne sie Samstag und Sonntag nach der Uhr; Ende haus/ansage/nachtruhe_frei_bis). Ein Ende, das die eigene Ruhezeit nicht
 * verlaengert, gilt nicht. Der Broker wird nur zwischen dem eigenen Ende und 12:00 gefragt, mit einer kurzen Sitzung.
 * $k: Rueckrufe wie im Sprachmodul ('haus' ersetzt den Broker; Pruefstand).
 */
function awm_ruhe_frei_ende($von, $bis, $zeit = null, array $k = array())
{
    $hm = function ($s) {
        return preg_match('/^(\d{1,2}):(\d{2})$/', (string) $s, $m) && (int) $m[1] < 24 && (int) $m[2] < 60
            ? sprintf('%02d:%02d', (int) $m[1], (int) $m[2]) : '';
    };
    $von = $hm($von);
    $bis = $hm($bis);
    $zeit = ($zeit === null) ? time() : (int) $zeit;
    $jetzt = date('H:i', $zeit);
    if ($von === '' || $bis === '' || $von <= $bis || $jetzt < $bis || $jetzt >= '12:00') { return ''; }
    $k['jetzt'] = function () use ($zeit) { return $zeit; };
    list($rg, $lage) = ansage_regeln_heute_lesen(array('nachtruhe' => 1, 'von' => $von, 'bis' => $bis, 'bis_frei' => ''), $k);
    if ($lage['quelle'] !== 'HAUS' || $rg['bis'] === $bis) { return ''; }
    return ansage_nachtruhe($rg, $zeit) ? $rg['bis'] : '';
}

/* ---------------- Ansage-/Push-Fenster (fuer Loxone) ---------------- */

/** 1 innerhalb von 10 Minuten ab der Erinnerungs-Uhrzeit, wenn morgen etwas faellig ist. */
function awm_ann_active($st = null) {
    $cfg = awm_config();
    if ($st === null) {
        $st = awm_state();
    }
    $m = $st['morgen'];
    $etwas = false;
    foreach (array_keys(awm_tonnenarten()) as $k) {
        if (!empty($m[$k])) { $etwas = true; break; }
    }
    if (!$etwas) {
        return 0;
    }
    $when = preg_match('/^\d{1,2}:\d{2}$/', (string) $cfg['notify']['time']) ? $cfg['notify']['time'] : '18:00';
    list($hh, $mm) = explode(':', $when);
    $start = mktime((int) $hh, (int) $mm, 0);
    return (time() >= $start && time() < $start + 600) ? 1 : 0;
}

/** Ein Aktionstoken erzeugen.
 *
 * Der Zeichenvorrat laesst i, l, o und 0/1 weg: das Token steht in der
 * Oberflaeche zum Abschreiben, und diese Zeichen verwechselt man dabei.
 * Uebernommen aus dem Saugroboter-Plugin, damit alle Linien dasselbe tun.
 */
function awm_token_erzeugen($laenge = 24) {
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}

/** Test-Push-Merker (5 Minuten nach Klick auf "Test-Pushnachricht"). */
function awm_ptest_active() {
    $f = awm_tmpdir() . '/ptest';
    return (is_file($f) && time() - filemtime($f) < 300) ? 1 : 0;
}

/**
 * Quittierung "Tonne steht draussen".
 *
 * Sie gilt bis Mitternacht des Tages, an dem quittiert wurde (Merker ack_<HEUTE>) - und seit 1.4.24 (Welle Bild 18,
 * Entwurf Welle 18 ab, Entscheidung 10, Hausherr 17.10.2026) am VORABEND einer Abholung zusaetzlich bis zum
 * Abholmorgen: Merker ack_vorabend_<ABHOLTAG>, gueltig am Abholtag bis zum Ende des Fensters der zweiten Ansage
 * (Uhrzeit "Zweite Ansage am Abholmorgen", ab Werk 06:30, plus 10 Minuten).
 *
 * Bis 1.4.23 las awm_ack_active() nur ack_<HEUTE>. Wer am Vorabend nach dem Rausstellen quittierte - der natuerliche
 * Zeitpunkt -, hatte am Abholmorgen keine Quittierung, und die zweite Ansage kam trotzdem; die Texte (Reiter, Vorlage)
 * versprachen das Gegenteil. Danach faellt ACK wieder auf 0, damit "Tonne noch nicht draussen" am Abend vor einer
 * Abholung am Folgetag nicht von der Quittierung des Vortags verdeckt wird.
 *
 * Beide Merkernamen enden auf JJJJMMTT und beginnen mit ack_ - das Aufraeumen in cron.php nimmt sie mit.
 */
function awm_ack_datei() {
    return awm_datadir() . '/ack_' . date('Ymd');
}

/** Merker der Vorabend-Quittierung fuer den Abholtag $ymd (JJJJMMTT). */
function awm_ack_vorabend_datei($ymd) {
    return awm_datadir() . '/ack_vorabend_' . preg_replace('/[^0-9]/', '', (string) $ymd);
}

/** Ende des Abholmorgens heute: Fenster der zweiten Ansage (time2, ab Werk 06:30) plus 10 Minuten. */
function awm_ack_morgen_ende() {
    $cfg = awm_config();
    $when2 = preg_match('/^\d{1,2}:\d{2}$/', (string) $cfg['notify']['time2']) ? $cfg['notify']['time2'] : '06:30';
    list($hh, $mm) = explode(':', $when2);
    return mktime((int) $hh, (int) $mm, 0) + 600;
}

function awm_ack_active() {
    if (is_file(awm_ack_datei())) {
        return 1;
    }
    return (is_file(awm_ack_vorabend_datei(date('Ymd'))) && time() < awm_ack_morgen_ende()) ? 1 : 0;
}

/** Ist morgen in irgendeinem Kalender etwas faellig? (Die Quittierung gilt fuer alle Kalender.) */
function awm_ack_morgen_faellig() {
    foreach (array_keys(awm_cals()) as $n) {
        $st = awm_state(false, $n);
        foreach (array_keys(awm_tonnenarten()) as $k) {
            if (!empty($st['morgen'][$k])) {
                return true;
            }
        }
    }
    return false;
}

/** Quittierung setzen. Rueckgabe 'mitternacht' oder 'abholmorgen' (bis wann sie gilt), false nur, wenn ein Merker
 *  NICHT geschrieben ist (C6) - bis 1.4.14 antwortete awm.php "ACK;OK=1" auch bei schreibgeschuetztem
 *  Zwischenspeicher, und ACK blieb 0. */
function awm_ack_setzen() {
    if (@file_put_contents(awm_ack_datei(), '1') !== 1) {
        awm_log('Quittierung NICHT gespeichert: der Merker ' . awm_ack_datei()
              . ' liess sich nicht schreiben.');
        return false;
    }
    if (!awm_ack_morgen_faellig()) {
        awm_log('Quittierung erhalten - die zweite Ansage entfaellt heute.');
        return 'mitternacht';
    }
    $morgen = date('Ymd', strtotime('+1 day'));
    if (@file_put_contents(awm_ack_vorabend_datei($morgen), '1') !== 1) {
        awm_log('Quittierung fuer den Abholmorgen NICHT gespeichert: der Merker ' . awm_ack_vorabend_datei($morgen)
              . ' liess sich nicht schreiben.');
        return false;
    }
    awm_log('Quittierung erhalten - sie gilt bis zum Abholmorgen (' . substr($morgen, 6, 2) . '.'
          . substr($morgen, 4, 2) . '.), die zweite Ansage entfaellt dann.');
    return 'abholmorgen';
}

/**
 * Den Tagesmerker einer Ansage setzen - erst der Merker, dann die Ansage (C6).
 * Liegt er schon, ist sie gesprochen; laesst er sich nirgends anlegen,
 * schweigt das Haus und meldet das hoechstens einmal je Stunde.
 */
function awm_ansage_merker($flag)
{
    if (meld_merker_lesen($flag) !== '') { return false; }
    if (meld_merker_schreiben($flag, '1') !== '') { return true; }
    awm_log_if_changed('ansage_merker', 'Ansage ausgelassen: der Tagesmerker ' . $flag
        . ' liess sich nicht schreiben (' . date('Y-m-d H') . ' Uhr).');
    return false;
}

/**
 * Die Meldeflags an EINER Stelle: ann, audio, push, ptest, ack, ruhe.
 *
 * Sie standen bis 1.3.5 nur in der HTTP-Antwort. Wer auf MQTT umstellte,
 * verlor sie ersatzlos: kein Meldefenster, keine Freigaben und vor allem
 * kein PTEST, also keine Moeglichkeit mehr, den Push-Weg zu pruefen, ohne
 * auf einen echten Abholtermin zu warten.
 *
 * Seit 1.3.6 liefert diese Funktion die Werte fuer beide Wege. Sie koennen
 * damit nicht mehr auseinanderlaufen.
 *
 * ann gilt fuer die Kalender, die eine Ansage haben - bis 1.3.8 war das
 * fest der erste. Fuer ein Ferienhaus mit eigenem Music Server war das die
 * falsche Antwort; jetzt entscheidet die Einstellung des Kalenders.
 */
function awm_meldeflags($st = null, $cal = 1)
{
    $cfg = awm_config();
    $c = awm_cal($cal);
    $ansage = $c === null ? ((int) $cal === 1) : !empty($c['ansage']);
    $g = '';
    return array(
        'ann'   => $ansage ? awm_ann_active($st) : 0,
        'audio' => empty($cfg['notify']['audio']) ? 0 : 1,
        'push'  => empty($cfg['notify']['push']) ? 0 : 1,
        'ptest' => awm_ptest_active(),
        'ack'   => awm_ack_active(),
        'ruhe'  => awm_ruhe_aktiv($g) ? 1 : 0,
    );
}

/* ==================================================================
 * Die Felder - EINE Quelle fuer Loxone-Zeile, MQTT und Vorlage
 *
 * DIE REIHENFOLGE DER ERSTEN NEUNZEHN FELDER DARF SICH NICHT AENDERN.
 *
 * Nicht nur wegen der 1:1-Kompatibilitaet zum alten muell.php, sondern aus
 * einem zweiten, weniger offensichtlichen Grund: Loxone sucht bei einem
 * "Virtuellen HTTP-Eingang Befehl" den Suchtext WOERTLICH und nimmt den
 * ERSTEN Treffer in der Zeile. Ein Suchtext, der nur den Feldnamen REST
 * mit Gleichheitszeichen nennt, steckt damit auch in HREST= und TREST=.
 *
 * Neue Felder deshalb immer HINTEN anhaengen. Und seit 1.4.0 traegt jeder
 * erzeugte Suchtext das Semikolon mit (awm_check) - damit ist die Falle
 * fuer neue Vorlagen zu. Alte Vorlagen ohne Semikolon funktionieren
 * weiter, weil REST, BIO, PAPIER und WERT vorn stehen.
 * ================================================================== */

/**
 * Der Suchtext fuer einen Virtuellen HTTP-Eingang - an EINER Stelle.
 *
 * REGELN_3 A11: das Trennzeichen gehoert in den Suchtext. Am 20.08.2026 in
 * drei Plugins gemessen: der Suchtext fuer das Feld KM traf zuerst
 * INSPKM= und las damit die
 * Inspektionsvorgabe statt des Kilometerstands - beide Zahlen sahen aus wie
 * ein Kilometerstand, es fiel monatelang nicht auf.
 *
 * Diese Funktion ist die einzige Stelle, an der das Muster entsteht. In den
 * betroffenen Plugins stand es fuenfmal woertlich im Quelltext - einmal in
 * der Vorlage und viermal in der Oberflaeche -, und genau diese Verdopplung
 * liess die Regel auseinanderlaufen.
 */
function awm_check($feld)
{
    return '\i;' . $feld . '=\i\v';
}

/**
 * Alle Felder in ihrer verbindlichen Reihenfolge.
 *
 * Je Feld: analog, min, max, einheit, text, lox (in die Vorlage?),
 * mqtt (Themenname; '' = nicht ueber MQTT), gruppe (fuer die Vorlage).
 */
function awm_feldliste()
{
    $k = awm_tonnen_kuerzel();
    $arten = awm_tonnenarten();
    /* AWM-b1 (30.09.2026): die Beschreibungen kommen aus der Sprachdatei,
     * Abschnitt [FELD]. Bis 1.4.16 standen sie hier fest deutsch - und damit
     * auch in der englischen Oberflaeche (Reiter Einbindung, Themenliste) und
     * in den Kommentaren der Loxone-Vorlage. Feldnamen, Themen, Grenzen und
     * Reihenfolge bleiben, wie sie sind; nur der Text wird uebersetzt. Die
     * vier Tonnen des historischen Kopfes nehmen jetzt dieselbe Form wie die
     * uebrigen ("<Tonne>: morgen faellig"). */
    $tage = awm_t('FELD.E_TAGE');
    $f = array();
    // --- 1. Der historische Kopf, Feld fuer Feld wie in 1.0.2 ---
    $f['REST']   = array(0, 0, 1, '', sprintf(awm_t('FELD.MORGEN'), $arten['rest']['text']), 1, 'rest_morgen', 'rest');
    $f['BIO']    = array(0, 0, 1, '', sprintf(awm_t('FELD.MORGEN'), $arten['bio']['text']), 1, 'bio_morgen', 'bio');
    $f['PAPIER'] = array(0, 0, 1, '', sprintf(awm_t('FELD.MORGEN'), $arten['papier']['text']), 1, 'papier_morgen', 'papier');
    $f['DATUM']  = array(0, 0, 99991231, '', awm_t('FELD.DATUM'), 0, 'datum_morgen', '');
    $f['WERT']   = array(0, 0, 1, '', sprintf(awm_t('FELD.MORGEN'), $arten['wert']['text']), 1, 'wert_morgen', 'wert');
    $f['OK']     = array(0, 0, 1, '', awm_t('FELD.OK'), 1, 'ok', '');
    $f['WARN']   = array(0, 0, 1, '', awm_t('FELD.WARN'), 1, 'warnung', '');
    foreach (array('rest', 'bio', 'papier', 'wert') as $a) {
        $f['H' . $k[$a]] = array(0, 0, 1, '', sprintf(awm_t('FELD.HEUTE'), $arten[$a]['text']), 1, $a . '_heute', $a);
    }
    foreach (array('rest', 'bio', 'papier', 'wert') as $a) {
        $f['T' . $k[$a]] = array(1, -1, 400, $tage, sprintf(awm_t('FELD.TAGE'), $arten[$a]['text']), 1, 'tage_' . $a, $a);
    }
    $f['ANN']   = array(0, 0, 1, '', awm_t('FELD.ANN'), 1, 'ann', '');
    $f['AUDIO'] = array(0, 0, 1, '', awm_t('FELD.AUDIO'), 1, 'audio', '');
    $f['PUSH']  = array(0, 0, 1, '', awm_t('FELD.PUSH'), 1, 'push', '');
    $f['PTEST'] = array(0, 0, 1, '', awm_t('FELD.PTEST'), 1, 'ptest', '');

    // --- 2. Ab hier NUR anhaengen (1.4.0) ---
    // Die vier weiteren Tonnenarten. Bis 1.3.8 waren sie in der
    // Zuordnungstabelle waehlbar, kamen aber nirgends an.
    foreach (array('glas', 'sperr', 'gruen', 'schad') as $a) {
        $f[$k[$a]] = array(0, 0, 1, '', sprintf(awm_t('FELD.MORGEN'), $arten[$a]['text']), 1, $a . '_morgen', $a);
    }
    foreach (array('glas', 'sperr', 'gruen', 'schad') as $a) {
        $f['H' . $k[$a]] = array(0, 0, 1, '', sprintf(awm_t('FELD.HEUTE'), $arten[$a]['text']), 1, $a . '_heute', $a);
    }
    foreach (array('glas', 'sperr', 'gruen', 'schad') as $a) {
        $f['T' . $k[$a]] = array(1, -1, 400, $tage, sprintf(awm_t('FELD.TAGE'), $arten[$a]['text']), 1, 'tage_' . $a, $a);
    }
    // Datum der naechsten Leerung, einmal als JJJJMMTT (wie das MQTT-Thema
    // es seit jeher liefert) und einmal als Loxone-Zeit zum Rechnen.
    foreach (array_keys($arten) as $a) {
        $f['D' . $k[$a]] = array(1, 0, 99991231, '', sprintf(awm_t('FELD.DATUM_TONNE'), $arten[$a]['text']), 0, 'datum_' . $a, $a);
    }
    foreach (array_keys($arten) as $a) {
        $f['S' . $k[$a]] = array(1, 0, 2147483647, 's', sprintf(awm_t('FELD.ZEIT_TONNE'), $arten[$a]['text']), 1, 'zeit_' . $a, $a);
    }
    // Die naechste Abholung ueberhaupt
    $f['TNEXT'] = array(1, -1, 400, $tage, awm_t('FELD.TNEXT'), 1, 'tage_next', '');
    $f['DNEXT'] = array(1, 0, 99991231, '', awm_t('FELD.DNEXT'), 0, 'datum_next', '');
    $f['SNEXT'] = array(1, 0, 2147483647, 's', awm_t('FELD.SNEXT'), 1, 'zeit_next', '');
    // Ausfallerkennung
    $f['AGE']     = array(1, -1, 100000, 'h', awm_t('FELD.AGE'), 1, 'alter', '');
    $f['FETCH']   = array(0, 0, 1, '', awm_t('FELD.FETCH'), 1, 'abruf', '');
    /* Gruppe 1 / MQTT (1.4.25; Entwurf ab, E2): Min -1 - ohne Kalenderdaten -1 (HTTP und MQTT), 0 heisst
     * "unbegrenzt". Vorlage damit Signed="true" MinVal="-1". */
    $f['LETZTER'] = array(1, -1, 2147483647, 's', awm_t('FELD.LETZTER'), 1, 'letzter', '');
    $f['HINW']    = array(0, 0, 1, '', awm_t('FELD.HINW'), 1, 'hinweis_da', '');
    $f['LUECKE']  = array(1, 0, 400, $tage, awm_t('FELD.LUECKE'), 1, 'luecke', '');
    // Quittierung und Ruhe
    $f['ACK']  = array(0, 0, 1, '', awm_t('FELD.ACK'), 1, 'ack', '');
    $f['RUHE'] = array(0, 0, 1, '', awm_t('FELD.RUHE'), 1, 'ruhe', '');
    /* Der Herzschlag - neu in 1.4.7, deshalb HINTEN (die Reihenfolge der
     * bestehenden Felder darf sich nicht aendern, daran haengen die
     * Bausteine in Loxone).
     *
     * Ein virtueller Eingang behaelt seinen letzten Wert. Stirbt der
     * Minutenlauf, bleibt in Loxone alles stehen, wie es war - und es sieht
     * normal aus. AGE beantwortet das nicht: es misst das Alter der
     * Kalenderdatei, und die ist auch dann Wochen alt, wenn alles laeuft.
     * ZAEHLER laeuft 0..999 um und bleibt stehen, sobald der Cron steht;
     * -1 heisst "es hat noch kein Lauf stattgefunden". Auf eine
     * Aenderungsueberwachung verdrahten (Regeln/07).
     *
     * Ueber MQTT geht er NICHT aus dieser Liste hinaus, sondern aus
     * awm_mqtt_lebenszeichen(): ein Wert, der sich jede Minute aendert,
     * macht die Signatur des Cron-Laufs wertlos - dann ginge jede Minute
     * der ganze Satz an den Broker (Regeln/07: "ALTER und Laufzaehler nur
     * in die HTTP-Antwortzeile"). Deshalb steht hier '' als Thema. */
    $f['ZAEHLER'] = array(1, -1, 999, '', awm_t('FELD.ZAEHLER'), 1, '', '');
    return $f;
}

/**
 * Der Herzschlag-Zaehler. $weiter=true zaehlt ihn hoch (nur der Cron tut das).
 *
 * Liegt unter /tmp, nicht im Datenordner: er wird jede Minute geschrieben,
 * und das gehoert auf die Ramdisk, nicht auf die SD-Karte.
 */
function awm_zaehler($weiter = false)
{
    $f = awm_tmpdir() . '/zaehler.txt';
    $n = is_file($f) ? (int) @file_get_contents($f) : -1;
    if (!$weiter) {
        return ($n >= 0 && $n <= 999) ? $n : -1;
    }
    $n = ($n < 0 || $n >= 999) ? 0 : $n + 1;
    if (!awm_datei_schreiben($f, (string) $n)) {
        awm_log('Herzschlag: der Zaehler liess sich nicht schreiben (' . $f . ').');
    }
    return $n;
}

/**
 * Alle Werte eines Kalenders - die EINZIGE Rechnung.
 *
 * Rueckgabe: Feldname => Wert, in der Reihenfolge von awm_feldliste().
 */
function awm_werte($st = null, $cal = 1)
{
    if ($st === null) {
        $st = awm_state(false, $cal);
    }
    $k = awm_tonnen_kuerzel();
    $flags = awm_meldeflags($st, $cal);
    $w = array();
    foreach (array('rest', 'bio', 'papier') as $a) { $w[$k[$a]] = (int) $st['morgen'][$a]; }
    $w['DATUM'] = date('Ymd', strtotime('+1 day'));
    $w['WERT'] = (int) $st['morgen']['wert'];
    $w['OK'] = (int) $st['ok'];
    $w['WARN'] = (int) $st['warnung'];
    foreach (array('rest', 'bio', 'papier', 'wert') as $a) { $w['H' . $k[$a]] = (int) $st['heute'][$a]; }
    foreach (array('rest', 'bio', 'papier', 'wert') as $a) { $w['T' . $k[$a]] = (int) $st['tage'][$a]; }
    $w['ANN'] = (int) $flags['ann'];
    $w['AUDIO'] = (int) $flags['audio'];
    $w['PUSH'] = (int) $flags['push'];
    $w['PTEST'] = (int) $flags['ptest'];
    foreach (array('glas', 'sperr', 'gruen', 'schad') as $a) { $w[$k[$a]] = (int) $st['morgen'][$a]; }
    foreach (array('glas', 'sperr', 'gruen', 'schad') as $a) { $w['H' . $k[$a]] = (int) $st['heute'][$a]; }
    foreach (array('glas', 'sperr', 'gruen', 'schad') as $a) { $w['T' . $k[$a]] = (int) $st['tage'][$a]; }
    foreach (array_keys(awm_tonnenarten()) as $a) {
        $w['D' . $k[$a]] = $st['naechste'][$a] !== '' ? (int) $st['naechste'][$a] : 0;
    }
    foreach (array_keys(awm_tonnenarten()) as $a) {
        $w['S' . $k[$a]] = awm_loxzeit($st['naechste'][$a]);
    }
    $w['TNEXT'] = (int) $st['next']['tage'];
    $w['DNEXT'] = $st['next']['datum'] !== '' ? (int) $st['next']['datum'] : 0;
    $w['SNEXT'] = awm_loxzeit($st['next']['datum']);
    $w['AGE'] = (int) $st['alter'];
    $w['FETCH'] = (int) $st['abruf_ok'];
    /* Gruppe 1 / MQTT (1.4.25; Entwurf ab, E2; Hausherr 18.10.2026 "-1 auch in der HTTP-Zeile"): ohne
     * Kalenderdaten -1. Bis 1.4.24 stand hier 0, das zugleich "unbegrenzt" heisst (ein Wert, zwei Bedeutungen),
     * und MQTT sendete "-". */
    $w['LETZTER'] = empty($st['ereignisse']) ? -1 : awm_loxzeit($st['letzter']);
    $w['HINW'] = $st['hinweis'] !== '' ? 1 : 0;
    // Die naechste ersatzlose Luecke - berechnet aus dem Zustand, damit die
    // teure Suche nicht in jede Abfrage faellt.
    $w['LUECKE'] = 0;
    if (!empty($st['luecke_tage'])) { $w['LUECKE'] = (int) $st['luecke_tage']; }
    $w['ACK'] = (int) $flags['ack'];
    $w['RUHE'] = (int) $flags['ruhe'];
    // Nur LESEN - hochgezaehlt wird ausschliesslich im Minutenlauf.
    $w['ZAEHLER'] = awm_zaehler(false);
    return $w;
}

/** Die Loxone-Textzeile aus den Werten. */
function awm_zeile($werte)
{
    $teile = array();
    foreach ($werte as $name => $wert) {
        $teile[] = $name . '=' . awm_mqtt_wert_saeubern($wert);
    }
    return 'MUELL;' . implode(';', $teile);
}

/* ---------------- MQTT (LoxBerry MQTT Gateway, UDP-Relay) ---------------- */

/**
 * Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.
 *
 * Das Gateway liest ZEILENWEISE. Ein Zeilenumbruch im Wert - aus einer
 * Fehlermeldung des Betriebssystems, einem Geraetenamen oder der Ausgabe
 * eines Systembefehls - zerlegt die Uebertragung, und aus den Bruchstuecken
 * bildet das Gateway erfundene Themen. Ein Tabulator schadet ebenso, weil
 * Leerzeichen Thema und Wert trennt. Ein Semikolon zerlegt die Loxone-Zeile.
 */
function awm_mqtt_wert_saeubern($v)
{
    $wert = str_replace(array("\r\n", "\r", "\n", "\t", ';'), array(' ', ' ', ' ', ' ', ','), (string) $v);
    return trim(preg_replace('/ {2,}/', ' ', $wert));
}

/** Alle MQTT-Themen mit Bedeutung - fuer die Tabelle im Reiter MQTT. */
function awm_mqtt_themen()
{
    $out = array();
    foreach (awm_feldliste() as $name => $f) {
        if ($f[6] === '') { continue; }
        $out[$f[6]] = $f[4];
    }
    // AWM-b1: die Beschreibungen aus der Sprachdatei, Abschnitt [FELD].
    // Gruppe 1 (1.4.25, E2): der Zusatz zu letzter ("-" = keine Kalenderdaten) entfaellt - -1 steht im Feldtext.
    $out['hinweis'] = awm_t('FELD.T_HINWEIS');
    $out['text_morgen'] = awm_t('FELD.T_MORGEN');
    $out['text_heute'] = awm_t('FELD.T_HEUTE');
    $out['text_naechste'] = awm_t('FELD.T_NAECHSTE');
    // Das Lebenszeichen - geht bei JEDEM Minutenlauf hinaus, auch wenn sich
    // sonst nichts geaendert hat (Hausstandard, Regeln/07).
    $out['status/ok'] = awm_t('FELD.S_OK');
    $out['status/ts'] = awm_t('FELD.S_TS');
    $out['status/zaehler'] = awm_t('FELD.S_ZAEHLER');
    return $out;
}

/**
 * Welche Themen gehen ZURUECKBEHALTEN (retained) hinaus? Eine POSITIVLISTE.
 *
 * EINE Stelle fuer die Entscheidung - Sender, Thementabelle im Reiter MQTT
 * und Selbstpruefung fragen dieselbe Funktion, sonst behauptet die
 * Anleitung etwas anderes, als der Code tut.
 *
 * Bis 1.4.12 stand hier eine Ausnahmeliste mit der Vorgabe "retained": 59
 * von 64 Themen gingen zurueckbehalten hinaus (gemessen an den Archiven
 * 1.4.8 bis 1.4.12), und jedes neue Thema waere still dazugekommen. Jetzt
 * geht nur zurueckbehalten hinaus, was hier steht.
 *
 * Die Frage je Thema (Regeln/07, Entscheidungen vom 18. und 19.09.2026):
 * Wer sagt das - ein Geraet bzw. eine Einstellung, oder der Dienst ueber
 * sich selbst? Und wird der Wert allein durch den Lauf der Uhr falsch?
 *   ok      "Kalenderdaten vorhanden" - der Dienst ueber seinen eigenen
 *           Speicher. Stirbt der Minutenlauf, stuende die 1 nach jedem
 *           Neustart von Broker oder Gateway wieder da. Nie retained.
 *   abruf   "der letzte Abrufversuch war erfolgreich" - Ergebnis des
 *           eigenen Abrufs, ebenso eine Aussage des Dienstes ueber sich.
 *   *_morgen, *_heute, datum_morgen, tage_*, tage_next, luecke, warnung,
 *   hinweis, hinweis_da, ann, ack, ruhe, text_*
 *           rechnen von HEUTE aus: um Mitternacht bzw. mit dem Ende ihres
 *           Fensters werden sie falsch, ohne dass jemand sendet.
 *   datum_*, zeit_*, datum_next, zeit_next
 *           die NAECHSTE Abholung - nach dem Termin allein durch die Uhr
 *           falsch.
 *   alter, ptest, status/*  wie bisher nicht (Alter, Testmerker,
 *           Lebenszeichen).
 * Zurueckbehalten bleibt, was wahr bleibt, bis jemand es aendert.
 *
 * Preis: nach einem Neustart von Broker oder Gateway fehlen die
 * fluechtigen Themen, bis der naechste volle Satz hinausgeht (spaetestens
 * nach 30 Minuten, cron.php). Die Altwerte der Vorfassungen raeumt
 * awm_mqtt_altlast() ab. In WSL gemessen: Pruefung-AWM-Abfuhr-1.4.13,
 * Faelle R1 bis R15.
 */
function awm_mqtt_retain_liste()
{
    return array(
        // Die Freigaben aus der Konfiguration.
        'audio'   => 1,
        'push'    => 1,
        // Der letzte Termin im Kalender - eine Eigenschaft der Datei, kein
        // Bezug auf heute.
        'letzter' => 1,
    );
}

/**
 * Geht dieses Thema zurueckbehalten hinaus?
 *
 * $wert wird mitgegeben, wo er schon feststeht: eine LEERE Nutzlast LOESCHT
 * ein zurueckbehaltenes Thema im Broker (mqttgateway.pl; am Geraet am
 * 19.09.2026 belegt, Regeln/07). Sie geht deshalb immer als publish hinaus.
 * Bis 1.4.12 ging sie mit retain hinaus (Bestandsliste Klasse E vom
 * 19.09.2026, Nebenbefund; Fall R12).
 */
function awm_mqtt_retain($thema, $wert = null)
{
    if ($wert !== null && (string) $wert === '') { return false; }
    $l = awm_mqtt_retain_liste();
    return isset($l[(string) $thema]);
}

/** Das Praefix eines Kalenders - Kalender 1 behaelt die kurzen Themen. */
function awm_mqtt_praefix($cal = 1)
{
    $cfg = awm_config();
    $prefix = trim((string) $cfg['mqtt_topic']) !== '' ? trim((string) $cfg['mqtt_topic']) : 'awm';
    if ((int) $cal > 1) {
        $prefix .= '/' . (int) $cal;
    }
    return $prefix;
}

/**
 * Die Themen, die frueher zurueckbehalten hinausgingen und es heute nicht
 * mehr tun. Die Liste ist die der Archive 1.4.8 bis 1.4.12, gemessen am
 * 25.09.2026 (bis 1.4.7 ging nichts zurueckbehalten hinaus); abgezogen wird,
 * was heute noch in awm_mqtt_retain_liste() steht. Ihre Altwerte stehen auf
 * bestehenden Anlagen im Broker, bis jemand sie loescht - ein spaeteres
 * publish ersetzt einen zurueckbehaltenen Wert nicht.
 */
function awm_mqtt_frueher_behalten()
{
    $frueher = array(
        'rest_morgen', 'bio_morgen', 'papier_morgen', 'datum_morgen', 'wert_morgen',
        'ok', 'warnung', 'rest_heute', 'bio_heute', 'papier_heute', 'wert_heute',
        'tage_rest', 'tage_bio', 'tage_papier', 'tage_wert', 'ann', 'audio', 'push',
        'glas_morgen', 'sperr_morgen', 'gruen_morgen', 'schad_morgen',
        'glas_heute', 'sperr_heute', 'gruen_heute', 'schad_heute',
        'tage_glas', 'tage_sperr', 'tage_gruen', 'tage_schad',
        'datum_rest', 'datum_bio', 'datum_papier', 'datum_wert',
        'datum_glas', 'datum_sperr', 'datum_gruen', 'datum_schad',
        'zeit_rest', 'zeit_bio', 'zeit_papier', 'zeit_wert',
        'zeit_glas', 'zeit_sperr', 'zeit_gruen', 'zeit_schad',
        'tage_next', 'datum_next', 'zeit_next', 'abruf', 'letzter', 'hinweis_da',
        'luecke', 'ack', 'ruhe', 'hinweis', 'text_morgen', 'text_heute', 'text_naechste',
    );
    return array_values(array_diff($frueher, array_keys(awm_mqtt_retain_liste())));
}

/**
 * Alle Themen, die diese Linie je zurueckbehalten gesendet hat - fuer die
 * Deinstallation: die heutige Retain-Liste und die frueheren Eintraege.
 */
function awm_mqtt_leer_themen()
{
    $t = array();
    foreach (awm_mqtt_frueher_behalten() as $k) { $t[$k] = true; }
    foreach (array_keys(awm_mqtt_retain_liste()) as $k) { $t[$k] = true; }
    ksort($t);
    return array_keys($t);
}

/**
 * Den Broker fragen, welche der Themen $themen er zurueckbehaelt - in EINER
 * Verbindung.
 *
 * Rueckgabe array('lage' => 'ok'|'unbekannt', 'belegt' => array(thema => true)).
 * 'ok' heisst: der Broker hat JEDES Abonnement bestaetigt; was dann nicht
 * unter 'belegt' steht, ist leer. 'unbekannt': er war nicht zu fragen
 * (keine Wurzel, keine Verbindung, Anmeldung abgewiesen, keine Antwort).
 *
 * Warum ueberhaupt fragen: gesendet wird ueber den UDP-Eingang des Gateways,
 * und dort meldet sendto() auch fuer ein verworfenes Datagramm Erfolg. Am
 * Geraet gemessen (Regeln/07, "Ein Absender merkt nichts davon", Nachtraege
 * vom 19.09.2026): Beschattungswaechter 0.9.19 und KODI-NG 1.2.7 setzten
 * ihren Merker nach dem Senden, der Eingang verwarf, und der Altwert stand
 * weiter im Broker. Belegt ist das Abraeumen erst, wenn der Broker selbst
 * sagt, dass nichts mehr dasteht.
 *
 * MQTT 3.1.1 von Hand, nur CONNECT, SUBSCRIBE (QoS 0) und DISCONNECT - ohne
 * fremde Bibliothek; Bauart oc_mqtt_behalten_liste() aus Spotpreis-Octopus
 * 1.1.12 (dort aus Spotpreis-Tibber 0.9.19). Anders als dort gehen die
 * Filter in Paketen zu hoechstens 50 hinaus (die Deinstallation fragt bis zu
 * 236 Themen), und 'ok' verlangt eine Bestaetigung fuer JEDES Paket. Die
 * Anmeldung nimmt Brokeruser/Brokerpass aus der general.json (Regeln/07,
 * Abschnitt 2); das Kennwort steht nur im CONNECT-Paket, nie in einem
 * Protokoll und nie auf einer Kommandozeile.
 */
function awm_mqtt_behalten_liste(array $themen)
{
    $aus = array('lage' => 'unbekannt', 'belegt' => array());
    $soll = array();
    foreach ($themen as $t) {
        if ((string) $t !== '') { $soll[(string) $t] = true; }
    }
    if (!$soll) {
        $aus['lage'] = 'ok';
        return $aus;
    }
    $p = awm_paths();
    if ($p['lbhome'] === '' || !is_file($p['general'])) { return $aus; }
    $gen = json_decode((string) @file_get_contents($p['general']), true);
    if (!is_array($gen)) { return $aus; }
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $aus; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) { return (string) $m[$gross]; }
        return isset($m[$klein]) ? (string) $m[$klein] : '';
    };
    $host = trim($hol('Brokerhost', 'brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport', 'brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser', 'brokeruser');
    $kennwort = $hol('Brokerpass', 'brokerpass');

    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 1);

    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* Genau $n Bytes lesen oder null - bei Zeitablauf und Verbindungsende. */
    $lies = function ($n) use ($s) {
        $d = '';
        /* bis 1.4.27 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser fest. Schweigt er ganz, greift schon stream_set_timeout(). */
        $lies_bis = microtime(true) + 5.0;
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    /* Ein Paket: array(kopfbyte, rumpf) oder null. */
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0; $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };

    $flags = 0x02;                                  // saubere Sitzung
    $nutz = $zk('awmrueck' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        // Ein Kennwort ohne Benutzer laesst MQTT 3.1.1 nicht zu (Abschnitt
        // CONNECT, Kennwort-Merkmal).
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 10);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    if (@fwrite($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz) !== false) {
        $ack = $paket();
        if ($ack !== null && ($ack[0] >> 4) === 2 && strlen($ack[1]) >= 2 && ord($ack[1][1]) === 0) {
            $pakete = array_chunk(array_keys($soll), 50);
            $kennung = 0;
            foreach ($pakete as $teil) {
                $kennung++;
                $sub = pack('n', $kennung);
                foreach ($teil as $t) { $sub .= $zk($t) . chr(0); }
                @fwrite($s, chr(0x82) . $laenge(strlen($sub)) . $sub);
            }
            $bestaetigt = 0;
            $ende = microtime(true) + 3.0;
            while (microtime(true) < $ende) {
                $pk = $paket();
                if ($pk === null) { break; }           // Zeitablauf: nichts mehr gekommen
                $art = $pk[0] >> 4;
                if ($art === 9) {
                    /* Hinter der Paketkennung je Filter ein Rueckgabebyte, in der
                       Reihenfolge des SUBSCRIBE mit dieser Kennung; ab 0x80 heisst
                       abgelehnt (etwa durch eine ACL). Danach schickt der Broker
                       nichts - bis 1.4.13 wurde das SUBACK nur gezaehlt, und das hiess
                       "nichts belegt": der Merker laege auf einer Antwort, die keine
                       war (in WSL gemessen, Pruefung-AWM-Abfuhr-1.4.14, Faelle S3, S4,
                       S7, S9, S11). Bauart bw_mqtt_behalten_liste(),
                       Beschattungswaechter 0.9.21. Ein abgelehntes oder unpassendes
                       SUBACK zaehlt nicht, die Rueckfrage endet "nicht zu fragen". */
                    $rc = (string) substr($pk[1], 2);
                    $nr = (strlen($pk[1]) >= 2) ? (int) unpack('n', substr($pk[1], 0, 2))[1] : 0;
                    if (!isset($pakete[$nr - 1]) || strlen($rc) !== count($pakete[$nr - 1])) { break; }
                    $abgelehnt = false;
                    for ($i = 0; $i < strlen($rc); $i++) {
                        if (ord($rc[$i]) >= 0x80) { $abgelehnt = true; }
                    }
                    if ($abgelehnt) { break; }
                    $bestaetigt++;
                    // Zurueckbehaltenes kommt unmittelbar nach dem SUBACK.
                    if ($bestaetigt >= count($pakete)) {
                        $ende = min($ende, microtime(true) + 1.0);
                    }
                } elseif ($art === 3 && strlen($pk[1]) >= 2) {
                    $tl = unpack('n', substr($pk[1], 0, 2));
                    $t = substr($pk[1], 2, $tl[1]);
                    $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
                    $wert = (string) substr($pk[1], $versatz);
                    if (isset($soll[$t]) && ($pk[0] & 1) && $wert !== '') {
                        $aus['belegt'][$t] = true;
                    }
                }
            }
            if ($bestaetigt >= count($pakete)) { $aus['lage'] = 'ok'; }
        }
        @fwrite($s, chr(0xE0) . chr(0));
    }
    fclose($s);
    return $aus;
}

/**
 * Welche Altwerte muessen in diesem Lauf noch abgeraeumt werden?
 *
 * Rueckgabe array('lage' => 'erledigt'|'belegt'|'unbekannt',
 *                 'themen' => array(<thema ohne praefix>, ...)).
 *
 * Je Lauf, bis der Merker liegt:
 *   1. den Broker nach allen Themen aus awm_mqtt_frueher_behalten() fragen;
 *   2. keines belegt -> Merker schreiben, nichts abraeumen ('erledigt');
 *      einige belegt -> genau diese abraeumen, kein Merker ('belegt'); der
 *      Aufrufer sendet dann VOLL, damit die leere retain-Nutzlast
 *      unmittelbar vor dem gueltigen Wert steht;
 *      nicht zu fragen -> alle, aber nur unmittelbar vor einem Wert, der
 *      ohnehin hinausgeht ('unbekannt'), KEIN Merker.
 * Ueber den UDP-Eingang gibt es keinen Merker auf den Sendeerfolg (Regeln/07,
 * Nachtrag 19.09.2026). Der Merker traegt die Kennung
 * "leer-bestaetigt <praefix>: <Themenliste>" - ein anderer Inhalt, ein
 * anderes Praefix, eine andere Liste gilt nicht, ebenso wenig ein Merker,
 * den eine Vorfassung angelegt haette. Er liegt je Kalender im Datenordner;
 * purge_installation raeumt ihn bei jedem Upgrade mit ab, dann wird genau
 * einmal nachgefragt. Bauart oc_mqtt_altlast() aus Spotpreis-Octopus 1.1.12.
 */
function awm_mqtt_altlast($praefix, $cal = 1)
{
    static $cache = array();
    $praefix = (string) $praefix;
    if (isset($cache[$praefix])) { return $cache[$praefix]; }
    $liste = awm_mqtt_frueher_behalten();
    $merker = awm_datadir() . '/.mqtt_altlast_geraeumt_' . max(1, (int) $cal);
    $kennung = 'leer-bestaetigt ' . $praefix . ': ' . implode(' ', $liste);
    if (is_file($merker) && trim((string) @file_get_contents($merker)) === $kennung) {
        return $cache[$praefix] = array('lage' => 'erledigt', 'themen' => array());
    }
    $voll = array();
    foreach ($liste as $t) { $voll[] = $praefix . '/' . $t; }
    $f = awm_mqtt_behalten_liste($voll);
    if ($f['lage'] === 'ok' && !$f['belegt']) {
        if (@file_put_contents($merker, $kennung . "\n") === false) {
            awm_log_if_changed('mqtt_merker', 'Der Merker ' . $merker . ' liess sich nicht schreiben - '
                . 'der Broker wird im naechsten Lauf wieder gefragt.');
        } else {
            awm_log('MQTT: unter ' . $praefix . '/ steht keines der ' . count($liste)
                . ' frueher zurueckbehaltenen Themen mehr im Broker (vom Broker bestaetigt).');
        }
        return $cache[$praefix] = array('lage' => 'erledigt', 'themen' => array());
    }
    if ($f['lage'] === 'ok') {
        $l = strlen($praefix) + 1;
        $t = array();
        foreach (array_keys($f['belegt']) as $v) { $t[] = substr($v, $l); }
        return $cache[$praefix] = array('lage' => 'belegt', 'themen' => $t);
    }
    awm_log_if_changed('mqtt_rueckfrage_' . max(1, (int) $cal), 'Der Broker liess sich nicht befragen, ob unter '
        . $praefix . '/ noch frueher zurueckbehaltene Werte stehen. Sie werden deshalb '
        . 'hoechstens einmal je Stunde vor einem vollen Satz geloescht, bis der Broker antwortet.');
    /* M6: ohne Rueckfrage hoechstens EINMAL je Stunde und Praefix raeumen -
     * dann aber vor dem VOLLEN Satz (der Aufrufer erzwingt ihn), damit die
     * Loeschung unmittelbar vor jedem gueltigen Wert steht. Bis 1.4.14 ging
     * vor jedem Wert jedes Laufs eine leere retain-Nachricht hinaus - je
     * Vollsatz 120 Datagramme, davon 56 leer (MQTT-Pruefer, Fall C); das
     * Gateway reicht sie als leeren Wert an den Miniserver weiter. Der
     * Merker wird erst nach einem gelungenen Senden geschrieben. */
    $mu = awm_tmpdir() . '/mqtt_altlast_ungefragt_' . max(1, (int) $cal);
    clearstatcache(true, $mu);
    $faellig = !is_file($mu) || time() - filemtime($mu) >= 3600
        || trim((string) @file_get_contents($mu)) !== $praefix;
    return $cache[$praefix] = array('lage' => 'unbekannt', 'themen' => $faellig ? $liste : array(),
                                    'merker' => $faellig ? $mu : '');
}

/**
 * Aus der Deinstallation (cron.php --mqtt-leeren): die zurueckbehaltenen
 * Themen der Linie leeren - unter dem eingestellten Praefix, Kalender 1 bis
 * AWM_MAX_KALENDER.
 *
 * Der Weg ist derselbe wie beim Senden - der UDP-Eingang des Gateways,
 * "retain <thema> " mit leerer Nutzlast (am Geraet belegt: die leere
 * Nachricht geht als Loeschung an den Broker, Regeln/07, Nachtraege vom
 * 19.09.2026). VOR der ersten Runde und nach jeder wird der Broker gefragt
 * (awm_mqtt_behalten_liste()); hinaus geht nur, was dort noch steht,
 * hoechstens $runden Runden. Ist der Broker nicht zu fragen, gehen die
 * Themen der EINGERICHTETEN Kalender in jeder Runde hinaus, und die Ausgabe
 * sagt, dass nicht nachgelesen wurde - der Eingang verwirft unter Last
 * Datagramme (Regeln/07), ein blosses Senden ist kein Beleg.
 *
 * Bis 1.4.12 raeumte die Deinstallation nichts ab: die zurueckbehaltenen
 * Themen blieben im Broker, und nach jedem Neustart von Broker oder Gateway
 * bekam der Miniserver sie wieder - von einem Plugin, das es nicht mehr gibt
 * (in WSL gemessen, Pruefung-AWM-Abfuhr-1.4.13, Faelle U1 bis U8). Bauart
 * oc_mqtt_leeren() aus Spotpreis-Octopus 1.1.12.
 *
 * Liest die Konfiguration ohne Selbstheilung und schreibt weder Protokoll
 * noch Datei. Ausgabe im Format der Hakenskripte (<OK>/<INFO>/<WARNING>).
 * Rueckgabe 0 geleert oder nicht nachpruefbar, 1 es steht noch etwas bzw.
 * der Eingang war nicht erreichbar, 2 nicht moeglich.
 */
function awm_mqtt_leeren($runden = 3, $pause = 1.0)
{
    $cfg = awm_config();
    $basis = awm_mqtt_basis($cfg);
    $rc = awm_mqtt_leeren_praefix($basis, $runden, $pause);
    /* M2: auch die frueher eingestellten Praefixe, deren Raeumen beim
     * Wechsel nicht vom Broker bestaetigt war (awm_mqtt_folgen()). Bis
     * 1.4.14 blieben die Themen unter einem alten Praefix fuer immer
     * stehen - auch ueber die Deinstallation hinaus. */
    foreach (awm_mqtt_frueher_praefixe($cfg) as $alt) {
        if ($alt === $basis) { continue; }
        echo "<INFO> MQTT: frueher eingestelltes Praefix " . $alt . "/:\n";
        $rc = max($rc, awm_mqtt_leeren_praefix($alt, $runden, $pause));
    }
    /* Gruppe 18 (1.4.26; Entwurf 2.4, E16): die sechs retained Themen haus/abfuhr/* - nur, wenn DIESE Installation
     * Anbieter ist oder war (haus_abfuhr_ein = 1 oder Merker _haus_frueher). So raeumt eine zweite Installation, die nie
     * Anbieter war, die Themen der ersten nicht ab (Regeln/07 Nr. 15: fremde nie). */
    if (!empty($cfg['haus_abfuhr_ein']) || !empty($cfg['_haus_frueher'])) {
        $rc = max($rc, awm_haus_leeren_ausgabe($runden, $pause));
    }
    return $rc;
}

/** Das eingestellte Grundpraefix einer Konfiguration (ohne Kalendernummer). */
function awm_mqtt_basis($cfg)
{
    $t = isset($cfg['mqtt_topic']) && is_string($cfg['mqtt_topic']) ? trim($cfg['mqtt_topic']) : '';
    return $t !== '' ? $t : 'awm';
}

/** Die gemerkten frueheren Praefixe (M2) - nur gueltige Themennamen. */
function awm_mqtt_frueher_praefixe($cfg)
{
    $out = array();
    $l = isset($cfg['_mqtt_frueher']) && is_array($cfg['_mqtt_frueher']) ? $cfg['_mqtt_frueher'] : array();
    foreach ($l as $t) {
        if (is_string($t) && $t !== '' && awm_wert_pruefen('mqtt_topic', $t) === '') { $out[$t] = true; }
    }
    return array_keys($out);
}

/** UDP-Eingangsport des MQTT-Gateways aus der general.json, 0 = keiner. */
function awm_mqtt_udpport()
{
    $p = awm_paths();
    $gen = ($p['general'] !== '') ? @json_decode((string) @file_get_contents($p['general']), true) : null;
    $udpport = 0;
    if (isset($gen['Mqtt']['Udpinport'])) { $udpport = (int) $gen['Mqtt']['Udpinport']; }
    if (!$udpport && isset($gen['mqtt']['udpinport'])) { $udpport = (int) $gen['mqtt']['udpinport']; }
    return $udpport;
}

/**
 * Zurueckbehaltene Themen leeren, mit Rueckfrage beim Broker - der Kern der
 * Deinstallation, seit 1.4.15 auch fuer Praefixwechsel, MQTT aus und
 * entfernte Kalender (M2-M4). Schreibt nichts aus, gibt das Ergebnis zurueck.
 *
 * $alle werden beim Broker erfragt; ist er nicht zu fragen, gehen die Themen
 * aus $ohne_broker hinaus. Rueckgabe array('lage' => kein_port | nichts |
 * kein_eingang | geleert | rest | ungeprueft, 'n', 'zu_leeren',
 * 'datagramme', 'offen', 'udpport').
 */
function awm_mqtt_themen_leeren($alle, $ohne_broker, $runden = 3, $pause = 1.0)
{
    $aus = array('lage' => 'kein_port', 'n' => count($alle), 'zu_leeren' => 0,
                 'datagramme' => 0, 'offen' => array(), 'udpport' => awm_mqtt_udpport());
    if (!$aus['udpport']) { return $aus; }
    $f = awm_mqtt_behalten_liste($alle);
    $nachgelesen = ($f['lage'] === 'ok');
    $offen = $nachgelesen ? array_keys($f['belegt']) : array_values($ohne_broker);
    if ($nachgelesen && !$offen) {
        $aus['lage'] = 'nichts';
        return $aus;
    }
    $strom = @stream_socket_client('udp://127.0.0.1:' . (int) $aus['udpport'], $errno, $errstr, 2);
    if (!$strom) {
        $aus['lage'] = 'kein_eingang';
        return $aus;
    }
    $aus['zu_leeren'] = count($offen);
    for ($r = 1; $r <= max(1, (int) $runden) && $offen; $r++) {
        if ($r > 1) { usleep((int) ($pause * 1000000)); }
        foreach ($offen as $t) {
            // Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: die
            // Form, die das Gateway als Loeschung liest.
            @fwrite($strom, 'retain ' . $t . ' ');
            $aus['datagramme']++;
            usleep(AWM_MQTT_PAUSE_US);          // M5: auch hier kein Stoss
        }
        usleep(300000);     // dem Gateway Zeit bis zum Broker lassen
        $f = awm_mqtt_behalten_liste($offen);
        if ($f['lage'] === 'ok') {
            $nachgelesen = true;
            $offen = array_keys($f['belegt']);
        } else {
            $nachgelesen = false;
        }
    }
    fclose($strom);
    $aus['offen'] = $offen;
    $aus['lage'] = $nachgelesen ? ($offen ? 'rest' : 'geleert') : 'ungeprueft';
    return $aus;
}

/** Die Themen der Kalender $nummern unter dem Grundpraefix $basis. */
function awm_mqtt_themen_unter($basis, $nummern)
{
    $out = array();
    foreach ($nummern as $k) {
        $pr = (int) $k > 1 ? $basis . '/' . (int) $k : $basis;
        foreach (awm_mqtt_leer_themen() as $t) { $out[] = $pr . '/' . $t; }
    }
    return $out;
}

/** Deinstallation: ein Grundpraefix leeren, Ausgabe im Format der Haken -
 *  Wort fuer Wort wie bis 1.4.14. */
function awm_mqtt_leeren_praefix($basis, $runden = 3, $pause = 1.0)
{
    $n_kal = max(1, count(awm_cals()));
    $e = awm_mqtt_themen_leeren(awm_mqtt_themen_unter($basis, range(1, AWM_MAX_KALENDER)),
                                awm_mqtt_themen_unter($basis, range(1, $n_kal)), $runden, $pause);
    $n = $e['n'];
    if ($e['lage'] === 'kein_port') {
        echo "<INFO> MQTT: in der general.json steht kein UDP-Eingangsport des Gateways - "
           . "zurueckbehaltene Themen unter " . $basis . "/ wurden nicht geleert.\n";
        return 2;
    }
    if ($e['lage'] === 'nichts') {
        echo "<OK> MQTT: der Broker bestaetigt: keines der " . $n . " Themen unter " . $basis
           . "/ (Kalender 1 bis " . AWM_MAX_KALENDER . ") steht zurueckbehalten - nichts zu leeren.\n";
        return 0;
    }
    if ($e['lage'] === 'kein_eingang') {
        echo "<WARNING> MQTT: der UDP-Eingang des Gateways war nicht erreichbar - "
           . "zurueckbehaltene Themen unter " . $basis . "/ wurden nicht geleert.\n";
        return 1;
    }
    echo "<INFO> MQTT: " . $e['zu_leeren'] . " von " . $n . " Themen unter " . $basis . "/ mit leerer "
       . "Nutzlast an den UDP-Eingang " . (int) $e['udpport'] . " des Gateways gesendet ("
       . $e['datagramme'] . " Datagramme).\n";
    if ($e['lage'] === 'geleert') {
        echo "<OK> MQTT: der Broker bestaetigt: keines der " . $n . " Themen steht mehr "
           . "zurueckbehalten.\n";
        return 0;
    }
    if ($e['lage'] === 'rest') {
        $offen = $e['offen'];
        echo "<WARNING> MQTT: " . count($offen) . " Themen stehen noch zurueckbehalten im Broker ("
           . implode(', ', array_slice($offen, 0, 5)) . (count($offen) > 5 ? ', ...' : '')
           . "). Von Hand: mosquitto_pub -r -n -t <thema>\n";
        return 1;
    }
    echo "<INFO> MQTT: der Broker liess sich nicht befragen - nicht nachgelesen. Der UDP-Eingang "
       . "verwirft unter Last Datagramme; was stehen bleibt, laesst sich mit "
       . "mosquitto_pub -r -n -t <thema> von Hand loeschen. Geleert wurden nur die Themen "
       . "der eingerichteten Kalender (" . $n_kal . " von " . AWM_MAX_KALENDER . ").\n";
    return 0;
}

/**
 * Die Folgen einer gespeicherten Aenderung fuer MQTT (M2, M3, M4).
 *
 * Bis 1.4.14 hatte keine davon Folgen im Broker:
 *   M2 Praefixwechsel: die retained Themen unter dem alten Praefix blieben
 *      fuer immer stehen, und unter dem neuen kamen bis zu 30 min lang nur
 *      die drei Lebenszeichen (MQTT-Pruefer, Fall D).
 *   M3 MQTT aus: audio, push, letzter blieben retained und veralteten; nach
 *      dem Wiedereinschalten fehlten bis zu 30 min alle fluechtigen Werte
 *      (Fall E).
 *   M4 Kalender entfernt: seine retained Themen blieben (Fall G).
 * Geraeumt wird mit Rueckfrage beim Broker (awm_mqtt_themen_leeren()), die
 * beiden Merker (Wertemerker und Taktmerker) werden geloescht, damit der
 * naechste Lauf den vollen Satz schickt.
 *
 * Rueckgabe array('meldungen' => [...], 'merken' => [Praefixe, deren Raeumen
 * nicht bestaetigt ist - die Deinstallation leert sie noch einmal]).
 */
function awm_mqtt_folgen($alt, $neu, $runden = 3, $pause = 1.0)
{
    $aus = array('meldungen' => array(), 'merken' => array());
    $pa = awm_mqtt_basis($alt);
    $pn = awm_mqtt_basis($neu);
    $ein_a = !empty($alt['mqtt_enabled']);
    $ein_n = !empty($neu['mqtt_enabled']);
    $ka = count(awm_cals_aus($alt));
    $kn = count(awm_cals_aus($neu));
    $auftrag = array();
    if ($ein_a && $pa !== $pn) {
        $auftrag[] = array('MQTT.M_ANLASS_PRAEFIX', $pa, range(1, AWM_MAX_KALENDER), true);
    } elseif ($ein_a && !$ein_n) {
        $auftrag[] = array('MQTT.M_ANLASS_AUS', $pa, range(1, AWM_MAX_KALENDER), false);
    } elseif ($ein_a && $kn < $ka) {
        $auftrag[] = array('MQTT.M_ANLASS_KALENDER', $pa, range($kn + 1, $ka), false);
    }
    if ($auftrag || $ein_a !== $ein_n || $pa !== $pn || $ka !== $kn) {
        foreach (array_merge(glob(awm_tmpdir() . '/mqtt_letzte_*.json') ?: array(),
                             glob(awm_tmpdir() . '/mqtt_beat_*') ?: array()) as $m) {
            @unlink($m);
        }
    }
    foreach ($auftrag as $a) {
        list($anlass, $basis_voll, $nummern, $merken) = $a;
        $themen = awm_mqtt_themen_unter($basis_voll, $nummern);
        $e = awm_mqtt_themen_leeren($themen, $themen, $runden, $pause);
        $vor = awm_t_oder($anlass, $anlass) . ' ';
        /* In der Meldung die Praefixe der betroffenen Kalender (awm/2 ...),
         * beim Praefixwechsel und bei "MQTT aus" das Grundpraefix. */
        $basis = $basis_voll;
        if ($anlass === 'MQTT.M_ANLASS_KALENDER') {
            $zeige = array();
            foreach ($nummern as $k) { $zeige[] = (int) $k > 1 ? $basis_voll . '/' . (int) $k : $basis_voll; }
            $basis = implode('/, ', $zeige);
        }
        switch ($e['lage']) {
            case 'nichts':
                $t = sprintf(awm_t_oder('MQTT.M_NICHTS', 'Unter %s/ stand kein zurueckbehaltenes Thema mehr (vom Broker bestaetigt).'), $basis);
                break;
            case 'geleert':
                $t = sprintf(awm_t_oder('MQTT.M_GELEERT', 'Zurueckbehaltene Themen unter %s/ geleert: %d Themen (vom Broker bestaetigt).'), $basis, $e['zu_leeren']);
                break;
            case 'rest':
                $t = sprintf(awm_t_oder('MQTT.M_REST', 'Unter %s/ stehen noch %d zurueckbehaltene Themen (%s).'), $basis, count($e['offen']),
                             implode(', ', array_slice($e['offen'], 0, 5)));
                break;
            case 'ungeprueft':
                $t = sprintf(awm_t_oder('MQTT.M_UNGEPRUEFT', '%d zurueckbehaltene Themen unter %s/ mit leerer Nachricht geloescht; der Broker liess sich nicht befragen.'), $e['zu_leeren'], $basis);
                break;
            case 'kein_eingang':
                $t = sprintf(awm_t_oder('MQTT.M_KEIN_EINGANG', 'Der UDP-Eingang des Gateways war nicht erreichbar - unter %s/ wurde nichts geleert.'), $basis);
                break;
            default:
                $t = sprintf(awm_t_oder('MQTT.M_KEIN_PORT', 'In der general.json steht kein UDP-Eingang des Gateways - unter %s/ wurde nichts geleert.'), $basis);
        }
        awm_log('MQTT: ' . $vor . $t);
        if ($merken && !in_array($e['lage'], array('nichts', 'geleert'), true)) {
            $aus['merken'][] = $basis_voll;
            $t .= ' ' . awm_t_oder('MQTT.M_GEMERKT', 'Das Praefix ist gemerkt; die Deinstallation leert es noch einmal.');
        }
        $aus['meldungen'][] = $vor . $t;
    }
    return $aus;
}

/**
 * Die Abo-Datei des MQTT-Gateways: config/plugins/<ordner>/mqtt_subscriptions.cfg
 * (M8, Bauform eb_abo_datei(), Einspeisebremse 0.9.28).
 *
 * Das Gateway V1 liest sie selbst und abonniert jede Zeile (Regeln/07, am
 * Geraet belegt am 13.09.2026). Bis 1.4.14 gab es sie nicht: ohne Handeintrag
 * kam unter V1 nichts am Miniserver an, und nach einem Praefixwechsel auch
 * mit Handeintrag nicht mehr. Das Paket bringt sie mit dem Vorgabepraefix
 * mit; geschrieben wird nur, wenn sie abweicht. Rueckgabe array(Pfad, traegt
 * das Abo).
 */
function awm_abo_datei($praefix, $schreiben = false)
{
    $p = awm_paths();
    $dir = dirname($p['config']);
    $pfad = $dir . '/mqtt_subscriptions.cfg';
    $soll = trim((string) $praefix, '/') . '/#';
    $roh = is_readable($pfad) ? (string) @file_get_contents($pfad) : '';
    $da = in_array($soll, array_map('trim', preg_split('/\r?\n/', $roh)), true);
    if ($schreiben && $p['lbhome'] !== '' && $roh !== $soll . "\n" && is_dir($dir)) {
        if (awm_datei_schreiben($pfad, $soll . "\n", 0644)) {
            awm_log('Gateway-Abo nachgefuehrt: ' . $soll . ' (mqtt_subscriptions.cfg)');
            $da = true;
        }
    }
    return array($pfad, $da);
}

/**
 * Themen ans Gateway geben - EINE Stelle fuer alle Sender.
 *
 * $msgs ist Thema (ohne Praefix) => Wert. $raeumen (Thema => beliebig):
 * vor diesen Themen geht zuerst eine leere retain-Nutzlast hinaus, die den
 * Altwert einer Vorfassung loescht (awm_mqtt_altlast()). Rueckgabe: Zahl
 * der abgesetzten Themen, -1 wenn gar nicht gesendet werden konnte.
 */
function awm_mqtt_senden($msgs, $cal = 1, $raeumen = array())
{
    $cfg = awm_config();
    if (empty($cfg['mqtt_enabled'])) {
        return -1;
    }
    $p = awm_paths();
    if ($p['lbhome'] === '') {
        return -1;
    }
    $gen = @json_decode((string) @file_get_contents($p['lbhome'] . '/config/system/general.json'), true);
    $udpport = 0;
    if (isset($gen['Mqtt']['Udpinport'])) { $udpport = (int) $gen['Mqtt']['Udpinport']; }
    if (!$udpport && isset($gen['mqtt']['udpinport'])) { $udpport = (int) $gen['mqtt']['udpinport']; }
    if (!$udpport) {
        return -1; // MQTT-Gateway nicht eingerichtet
    }
    // socket_create gibt es nur mit der Erweiterung ext-sockets. Das @ davor
    // unterdrueckt KEIN "Call to undefined function" - der Cron-Lauf waere
    // mit einem Fatal abgebrochen, und zwar jede Minute.
    if (!function_exists('socket_create')) {
        awm_log('MQTT: die PHP-Erweiterung "sockets" fehlt - ohne sie laesst sich das '
              . 'Gateway nicht ueber UDP erreichen. MQTT bleibt aus.');
        awm_notify(3, awm_t_oder('MELDUNG.SOCKETS',
              'MQTT ist eingeschaltet, aber die PHP-Erweiterung „sockets“ fehlt. '
              . 'Ohne sie erreicht das Plugin das MQTT-Gateway nicht.'), 'sockets');
        return -1;
    }
    $prefix = awm_mqtt_praefix($cal);   // Kalender 1 behaelt die kurzen Topics
    awm_praefix_haus_melden(awm_config());   // 1.4.44: Praefix im gemeinsamen Bereich? melden, nicht anhalten
    $s = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if (!$s) {
        awm_log('MQTT: UDP-Buchse liess sich nicht oeffnen - keine Veroeffentlichung.');
        return -1;
    }
    $n = 0;
    foreach ($msgs as $k => $v) {
        $wert = awm_mqtt_wert_saeubern($v);
        /* Den Altwert einer Vorfassung abraeumen: die leere retain-Nutzlast
         * geht UNMITTELBAR vor dem gueltigen Wert hinaus (mqttgateway.pl liest
         * sie als Loeschung; am Geraet am 19.09.2026 belegt, Regeln/07). Wer
         * das Thema abonniert hat, bekommt die Loeschung als leere Nachricht
         * und den Wert gleich dahinter. */
        if (isset($raeumen[$k])) {
            $leer = 'retain ' . $prefix . '/' . $k . ' ';
            @socket_sendto($s, $leer, strlen($leer), 0, '127.0.0.1', $udpport);
            usleep(AWM_MQTT_PAUSE_US);          // M5
        }
        /* 'retain <thema> <wert>' statt 'publish <thema> <wert>' - siehe
         * awm_mqtt_retain_liste(). Das erste Wort entscheidet; ein
         * unbekanntes erstes Wort liest das Gateway als Thema und faellt auf
         * 'publish' zurueck (mqttgateway.pl), ein Tippfehler waere also
         * still. Deshalb kommt das Wort aus einer Funktion, nicht aus einer
         * Zeichenkette an der Sendestelle. */
        $befehl = awm_mqtt_retain($k, $wert) ? 'retain ' : 'publish ';
        $msg = $befehl . $prefix . '/' . $k . ' ' . $wert;
        @socket_sendto($s, $msg, strlen($msg), 0, '127.0.0.1', $udpport);
        /* M5: 5 ms Pause je Datagramm. Bis 1.4.14 gingen die Vollsaetze in
         * einem Stoss hinaus - vier Kalender = 256 Datagramme in 6-13 ms, und
         * an einem Leser mit dem Puffer des Geraets kamen nur 221-252 an
         * (MQTT-Pruefer, lauf_b.txt). */
        usleep(AWM_MQTT_PAUSE_US);
        $n++;
    }
    socket_close($s);
    return $n;
}

/**
 * Das Lebenszeichen - drei Themen, bei JEDEM Cron-Durchgang.
 *
 * Hausstandard seit 26.08.2026 (Regeln/07): es geht auch dann hinaus, wenn
 * sich sonst nichts geaendert hat, und es traegt einen Zeitstempel. Ohne den
 * behaelt ein virtueller Eingang seine letzte 1 - ein toter Minutenlauf ist
 * von einem gesunden nicht zu unterscheiden. Bis 1.4.6 gab es dieses Plugin
 * ganz ohne Lebenszeichen, und bei unveraenderter Signatur schwieg es bis zu
 * einer halben Stunde.
 *
 * Nicht retained - ein zurueckbehaltenes Lebenszeichen zeigt immer "lebt";
 * die drei Themen stehen nicht in awm_mqtt_retain_liste().
 */
function awm_mqtt_lebenszeichen($cal = 1, $ok = 1, $zaehler = null, $zusatz = array())
{
    /* Gruppe 1 / MQTT (1.4.25; Entwurf ab, E9): $zusatz geht im selben Lauf am Filter vorbei mit hinaus -
     * cron.php gibt 'ok' mit. Nach einem Neustart des Miniservers stuende awm_ok sonst bis zum naechsten vollen
     * Satz (bis 30 Minuten) auf 0, und "Meldung Plugin gestoert" kaeme nach 10 Minuten faelschlich. 'ok' ist
     * eine Aussage des Dienstes ueber sich und geht nie retained hinaus (awm_mqtt_retain_liste()). */
    return awm_mqtt_senden(array_merge(awm_mqtt_lebenszeichen_werte($ok, $zaehler), (array) $zusatz), $cal);
}

/** Die drei Themen des Lebenszeichens - eigene Funktion, damit die
 *  Selbstpruefung sie gegen die Themenliste halten kann (M7). */
function awm_mqtt_lebenszeichen_werte($ok = 1, $zaehler = null)
{
    if ($zaehler === null) { $zaehler = awm_zaehler(false); }
    return array(
        'status/ok' => (int) $ok ? 1 : 0,
        'status/ts' => time(),
        'status/zaehler' => (int) $zaehler,
    );
}

/** Wo der Merker der zuletzt gesendeten Werte liegt - je Kalender einer. */
function awm_mqtt_merker($cal = 1)
{
    return awm_tmpdir() . '/mqtt_letzte_' . max(1, (int) $cal) . '.json';
}

/**
 * Welche Themen haben sich gegenueber dem letzten Versand geaendert?
 *
 * Eigene Funktion, damit die Selbstpruefung sie messen kann, ohne etwas zu
 * senden oder zu schreiben. Verglichen wird als Zeichenkette: aus dem
 * Merker kommen die Werte durch json_decode() zurueck, und dort ist aus der
 * ganzen Zahl 0 schon einmal die Zeichenkette "0" geworden - ein Vergleich
 * mit !== haette dann jedes Mal alles gesendet.
 */
function awm_mqtt_diff($jetzt, $vorher)
{
    $neu = array();
    foreach ((array) $jetzt as $k => $v) {
        if (!array_key_exists($k, (array) $vorher)
                || (string) $vorher[$k] !== (string) $v) {
            $neu[$k] = $v;
        }
    }
    return $neu;
}

/**
 * Zustand veroeffentlichen - nur die Themen, deren Wert sich geaendert hat.
 *
 * WARUM NICHT MEHR ALLES AUF EINMAL (neu in 1.4.9):
 *
 * Bis 1.4.8 ging bei JEDER Aenderung irgendeines Wertes der GANZE Satz
 * hinaus - 61 Datagramme in einem Stoss. Der UDP-Eingang des Gateways
 * vertraegt das nicht. Am Geraet gemessen (16.09.2026): der Empfangspuffer
 * auf Port 11884 steht dauerhaft bei rund 46 kB, und der Kernel hat
 * 1 146 176 von 6 933 061 Datagrammen verworfen - 16,5 %. In einer
 * Mitschrift ueber zwei Minutenlaeufe kamen 62 der 64 Themen an; zwei
 * fehlten. Der Absender merkt davon nichts: sendto() meldet auch fuer ein
 * verworfenes Datagramm Erfolg (Regeln/07).
 *
 * Seit 1.4.8 gehen die Zustaende zurueckbehalten hinaus - und damit wird aus
 * einem verlorenen Datagramm ein Schaden, den man nicht sieht: im Broker
 * bleibt der ALTE Wert stehen und sieht aus wie der aktuelle, bis der
 * naechste Vollversand kommt. Das kann eine halbe Stunde dauern.
 *
 * Die Hausregel dazu ist aelter als der Befund (Regeln/07, Abschnitt 2):
 * "Wer regelmaessig viele Werte veroeffentlicht, sendet nur Aenderungen und
 * den vollen Satz in grobem Takt." Genau das tut diese Funktion jetzt.
 * Bauart wortgleich von ACTiKamera 1.9.19 (cam_mqtt_zustand) uebernommen -
 * samt der dortigen Lehre: der Merker wird NUR fortgeschrieben, wenn wirklich
 * etwas hinausging. Sonst gilt ein Lauf ohne Broker, ohne UDP-Port oder ohne
 * Netz als erledigt, und die Werte kommen erst bei der naechsten Aenderung
 * wieder - Felder, die tagelang gleich stehen, fehlten dann dauerhaft.
 *
 * $erzwingen = true schickt alles (Vollversand, 30-Minuten-Takt und nach
 * einem Update). Rueckgabe: Zahl der abgesetzten Themen.
 */
function awm_mqtt_publish($st = null, $cal = 1, $erzwingen = false) {
    $cfg = awm_config();
    if (empty($cfg['mqtt_enabled'])) {
        return 0;
    }
    $p = awm_paths();
    if ($p['lbhome'] === '') {
        return 0;
    }
    if ($st === null) {
        $st = awm_state(false, $cal);
    }
    /* Dieselbe Quelle wie die HTTP-Zeile. Bis 1.3.8 rechnete jeder Weg
     * selbst, und sie liefen auseinander: MQTT hatte 23 Werte, HTTP 19. */
    $msgs = awm_mqtt_nutzlast($st, $cal);

    /* Die Altwerte frueher zurueckbehaltener Themen abraeumen, solange der
     * Broker sie noch haelt - awm_mqtt_altlast() fragt ihn VORHER. Meldet er
     * welche, geht dieser Lauf VOLL hinaus: sonst stuende die Loeschung nur
     * vor den Themen, die sich gerade geaendert haben, und ein Altwert mit
     * unveraendertem Wert bliebe bis zum halbstuendlichen Vollsatz stehen
     * (in WSL gemessen, Pruefung-AWM-Abfuhr-1.4.13, Fall R10). */
    $alt = awm_mqtt_altlast(awm_mqtt_praefix($cal), $cal);
    if ($alt['lage'] === 'belegt' || ($alt['lage'] === 'unbekannt' && $alt['themen'])) {
        $erzwingen = true;          // M6: das stuendliche Raeumen ohne Broker geht mit dem vollen Satz
    }

    $merker = awm_mqtt_merker($cal);
    $vorher = array();
    if (!$erzwingen && is_file($merker)) {
        $d = json_decode((string) @file_get_contents($merker), true);
        if (is_array($d)) { $vorher = $d; }
    }
    $neu = awm_mqtt_diff($msgs, $vorher);
    if (!$neu) {
        return 0;
    }
    if (awm_mqtt_senden($neu, $cal, array_flip($alt['themen'])) < 1) {
        return 0;       // nichts hinausgegangen - Merker NICHT fortschreiben
    }
    if (!empty($alt['merker'])) {       // M6: das Raeumen ohne Broker ist fuer eine Stunde erledigt
        @file_put_contents($alt['merker'], awm_mqtt_praefix($cal));
    }
    $js = json_encode($msgs);
    if ($js !== false) { awm_datei_schreiben($merker, $js); }
    return count($neu);
}

/**
 * Was ueber MQTT hinausgeht - ohne das Lebenszeichen.
 *
 * Eigene Funktion, damit der Cron-Lauf DIESELBE Menge in seine Signatur
 * nehmen kann, die er auch verschickt. Bis 1.4.6 bildete die Signatur nur
 * awm_werte() - die vier Zusatzthemen (Hinweistext und die drei fertigen
 * Saetze) standen nicht darin, und ein geaenderter Hinweistext blieb bis zum
 * halbstuendlichen Lauf liegen, obwohl der Kommentar in cron.php das
 * Gegenteil zusicherte.
 */
function awm_mqtt_nutzlast($st = null, $cal = 1)
{
    if ($st === null) { $st = awm_state(false, $cal); }
    $msgs = array();
    $werte = awm_werte($st, $cal);
    foreach (awm_feldliste() as $name => $f) {
        if ($f[6] === '' || !isset($werte[$name])) { continue; }
        $msgs[$f[6]] = $werte[$name];
    }
    /* M1 (Entscheidung 5, 29.09.2026): ohne Kalenderdaten hat 'letzter' keine Aussage - nie 0, denn 0 heisst
     * laut Feldbeschreibung "unbegrenzt". Bis 1.4.24 ging dafuer "-" hinaus (retained). Seit 1.4.25 (Gruppe 1,
     * Entwurf ab E2; Hausherr 18.10.2026 "-1 auch in der HTTP-Zeile") liefert awm_werte() -1, und dieser Wert
     * geht hinaus wie jeder andere - retained, nicht leer (Selbstpruefung B44). */
    $msgs['hinweis'] = $st['hinweis'] !== '' ? $st['hinweis'] : '-';
    $msgs['text_morgen'] = awm_text_morgen($st);
    $msgs['text_heute'] = awm_text_heute($st);
    $msgs['text_naechste'] = awm_text_naechste($st);
    return $msgs;
}

/* ==================================================================
 * Fertige Saetze
 *
 * Bis 1.3.8 musste der Anwender aus vier Flags den Satz "Morgen: Restmuell
 * und Biotonne" im Miniserver selbst zusammensetzen - mit Textbausteinen,
 * und in jeder Anlage neu. Diese drei Funktionen liefern ihn fertig, fuer
 * die Ansage, fuer den Textbaustein und fuer ?text=1.
 * ================================================================== */

/** Namen der Tonnen einer Bin-Liste, in der Reihenfolge der Tonnenarten. */
function awm_tonnennamen($bins)
{
    $out = array();
    foreach (awm_tonnenarten() as $k => $v) {
        if (!empty($bins[$k])) { $out[] = $v['text']; }
    }
    return $out;
}

/** "A, B und C" - mit dem Bindewort aus der Sprachdatei. */
function awm_aufzaehlung($namen)
{
    if (!$namen) { return ''; }
    if (count($namen) === 1) { return $namen[0]; }
    $letzte = array_pop($namen);
    $und = awm_t('TEXT.UND_WORT');
    if ($und === '' || strpos($und, 'TEXT.') === 0) { $und = 'und'; }
    return implode(', ', $namen) . ' ' . $und . ' ' . $letzte;
}

function awm_text_morgen($st = null)
{
    if ($st === null) { $st = awm_state(); }
    $n = awm_tonnennamen($st['morgen']);
    if (!$n) { return awm_t_oder('TEXT.S_MORGEN_NICHTS', 'Morgen wird nichts abgeholt.'); }
    return sprintf(awm_t_oder('TEXT.S_MORGEN', 'Morgen: %s.'), awm_aufzaehlung($n));
}

function awm_text_heute($st = null)
{
    if ($st === null) { $st = awm_state(); }
    $n = awm_tonnennamen($st['heute']);
    if (!$n) { return awm_t_oder('TEXT.S_HEUTE_NICHTS', 'Heute wird nichts abgeholt.'); }
    return sprintf(awm_t_oder('TEXT.S_HEUTE', 'Heute: %s.'), awm_aufzaehlung($n));
}

function awm_text_naechste($st = null)
{
    if ($st === null) { $st = awm_state(); }
    if ((int) $st['next']['tage'] < 0) {
        return awm_t_oder('TEXT.S_NAECHSTE_KEINE', 'Kein Termin bekannt.');
    }
    $bins = array();
    foreach ((array) $st['next']['tonnen'] as $k) { $bins[$k] = 1; }
    $d = $st['next']['datum'];
    $datum = substr($d, 6, 2) . '.' . substr($d, 4, 2) . '.' . substr($d, 0, 4);
    return sprintf(awm_t_oder('TEXT.S_NAECHSTE', '%s am %s (in %d Tagen).'),
                   awm_aufzaehlung(awm_tonnennamen($bins)), $datum, (int) $st['next']['tage']);
}

/** Sprachtext mit Rueckfall auf einen festen Text. */
function awm_t_oder($schluessel, $ersatz)
{
    $t = awm_t($schluessel);
    return ($t === '' || $t === $schluessel) ? $ersatz : $t;
}

/* ---------------- Ansage (TTS) - gemeinsame Sprachausgabe, Stufe 2 ----------------
 *
 * Bis 1.4.20 hatte jede Ausgabeart ihren eigenen Zweig (Music Server, Alexa-NG 15 s,
 * Google-Lautsprecher) mit eigenem Protokoll und eigener Zeile im Reiter Test. Seit
 * 1.4.21 spricht ansage_sprechen(): eine Bewertung fuer alle Arten (Alexa-NG/Chromecast
 * nur HTTP 200 und SPRECHEN;OK=1, Music Server und Vorlagen HTTP 2xx), Adresse und
 * Vorlage vor jedem Senden erneut auf das Heimnetz geprueft, keine Weiterleitung, kein
 * Proxy, 10 s. Faellt ein anderes Plugin aus, entfaellt die Ansage - kein stiller Wechsel
 * auf einen anderen Lautsprecher, keine Wiederholung. Ins Protokoll kommt nur
 * ansage_kurz(): Art, Stand, Zeichenzahl, HTTP-Code, Antwortzeile bzw. Kennung - nie
 * Text, nie Token, nie die Adresse des Music Servers.
 */

/**
 * Eine Ansage. Die Zonen eines Kalenders haben wie bisher Vorrang vor den Zonen der
 * Einstellungen (sie gelten nur fuer Music Server und Adressvorlagen). Rueckgabe: das
 * Ergebnis des Moduls (stand 1 = gesendet, 0 = gescheitert, -1 = nichts gesendet ohne
 * Fehler: aus, Original-Audioserver).
 */
/* ---------------- Sprachansagen: Regeln aus dem Stamm (1.4.28, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('AWM_ANSAGE_HOECHSTALTER')) { define('AWM_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function awm_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    $g = '';
    if (isset($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    /* Die eigene Ruhe (nachts, Urlaub, bis Datum: awm_ruhe_aktiv()) bleibt die geltende; die Nachtruhe des Stamms gilt hier nicht. */
    $r['nachtruhe'] = 0;
    if (isset($cfg['ansage_tafel_ein']) && empty($cfg['ansage_tafel_ein'])) { $r['tafel'] = 0; }
    if (isset($cfg['ansage_tafel_namen']) && ansage_tafel_namen_ok($cfg['ansage_tafel_namen'])) { $r['tafel_namen'] = $cfg['ansage_tafel_namen']; }
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function awm_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    list($neu, $her2, $g) = ansage_token_abgleich(awm_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), awm_ansage_k());
    if (!$g) { return false; }
    $cfg = awm_config();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!awm_config_speichern($cfg)) { return false; }
    awm_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function awm_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(awm_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), awm_ansage_k()), awm_ansage_regeln($cfg), awm_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function awm_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    $t = awm_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(awm_ansage_vor_ort($cfg), awm_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function awm_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    $k = awm_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(awm_tts($cfg), awm_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/**
 * Die Tafel im Formular der Linie: Haken und Tafelnamen, dieselben Felder wie ansage_regeln_html() im Stamm. Dessen uebrige Regeln bleiben hier draussen,
 * die Linie hat ihre eigene Ruhezeit. Nach einer Beanstandung traegt es das Eingetippte wie der Stamm seit 1.4.1 ($wert, $haken: Rueckrufe der Einmalmeldung).
 */
function awm_ansage_tafel_html(array $cfg, $mark = null, $wert = null, $haken = null)
{
    $k = awm_ansage_k();
    $e = ansage_e_fn($k);
    $r = awm_ansage_regeln($cfg);
    $mk = is_callable($mark) ? $mark : function ($n) { return ''; };
    $wt = is_callable($wert) ? $wert : function ($n, $g) { return $g; };
    $hk = is_callable($haken) ? $haken : function ($n, $g) { return (bool) $g; };
    $o = array();
    $o[] = '<div class="sm-feld" id="ansage_tafel_regel">';
    $o[] = '    <input data-role="none" type="hidden" name="ansage_tafel_da" value="1">';
    $o[] = '    <label style="display:inline-flex;align-items:center;gap:6px;font-weight:400;"><input data-role="none" type="checkbox" name="ansage_tafel_ein" value="1"'
         . (call_user_func($hk, 'ansage_tafel_ein', !empty($r['tafel'])) ? ' checked' : '') . call_user_func($mk, 'ansage_tafel_ein') . '> ' . $e(ansage_t('L_R_TAFEL', $k)) . '</label>';
    $o[] = '    <div class="sm-hilfe">' . $e(ansage_t('R_TAFEL_HINWEIS', $k)) . '</div>';
    $o[] = '</div>';
    $o[] = '<div class="sm-feld">';
    $o[] = '    <label for="ansage_tafel_namen">' . $e(ansage_t('L_R_TAFEL_NAMEN', $k)) . '</label>';
    $o[] = '    <input data-role="none" type="text" maxlength="200" id="ansage_tafel_namen" name="ansage_tafel_namen" value="' . $e((string) call_user_func($wt, 'ansage_tafel_namen', $r['tafel_namen'])) . '"'
         . call_user_func($mk, 'ansage_tafel_namen') . '>';
    $o[] = '    <div class="sm-hilfe">' . $e(ansage_t('R_TAFEL_NAMEN_HINWEIS', $k)) . '</div>';
    $o[] = '</div>';
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function awm_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function awm_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = awm_config();
    $k = awm_ansage_k();
    $t = $tts === null ? awm_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, awm_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/** Der Block tts (1.4.28: fuer die Bausteine aus dem Stamm). */
function awm_tts($c = null)
{
    if ($c === null) { $c = awm_config(); }
    list($t) = ansage_unbekannte_verwerfen(is_array($c['tts']) ? $c['tts'] : array());
    return ansage_block_oder_aus($t + array('mode' => 'musicserver'), awm_ansage_modi());
}

function awm_say($text, $zonen = '') {
    $cfg = awm_config();
    awm_ansage_token_pflegen($cfg);
    $tts = awm_tts($cfg);
    if (trim((string) $zonen) !== '') {
        $tts['zones'] = trim((string) $zonen);
    }
    $r = awm_ansage_direkt($text, array('schluessel' => 'abfuhr'), $tts);     // 1.4.28: Schalter und Ziele aus dem Stamm
    awm_log('Ansage: ' . ansage_kurz($r));
    return $r;
}

/**
 * Zeile im Reiter Test (ansage_pruefzeile()): null, wenn es nichts zu zeigen gibt - wie
 * bis 1.4.20 bei einer Ausgabe ueber eine Adresse ohne eingetragene Adresse und beim
 * Original-Audioserver. Alexa-NG und Chromecast werden nur bei offenem Reiter Test mit
 * selftest=1 gefragt (spricht nicht, hoechstens 5 s), der Music Server nie - eine Probe
 * dort spraeche. Dazu die letzte Ansage.
 */
function awm_pruef_ansage(array $cfg, $offen)
{
    $tts = (isset($cfg['tts']) && is_array($cfg['tts'])) ? $cfg['tts'] : array();
    $lage = ansage_block_pruefen($tts, awm_ansage_modi());
    if ($lage['block'] === null) { return array('fehl', sprintf(awm_t('TTS.P_ANSAGE'), ansage_block_zeile($lage, awm_ansage_k()))); }
    $tts = $lage['block'];
    $mode = (isset($tts['mode']) && is_string($tts['mode'])) ? $tts['mode'] : '';
    $unbekannt = !in_array($mode, awm_ansage_modi(), true);
    $adresse = in_array($mode, array('musicserver', 'ms4h', 'custom'), true) && (string) ansage_tts_url('-', $tts) !== '';
    if (!ansage_ist_ng($mode) && !$unbekannt && !$adresse) {
        return null;
    }
    $k = awm_ansage_k();
    $k['e'] = function ($s) { return (string) $s; };     // die Tabelle maskiert selbst (aw_e)
    list($stand, $txt) = ansage_pruefzeile($tts, (bool) $offen, $k);
    return array($stand === 1 ? 'ok' : ($stand >= -1 ? 'fehl' : 'hinweis'), sprintf(awm_t('TTS.P_ANSAGE'), $txt));
}

/**
 * Ansagetext fuer die Tonnen von morgen.
 *
 * Bis 1.3.8 stand er fest im Code, auf Deutsch, mit "die Restmuelltonne",
 * "die Biotonne" - in der englischen Oberflaeche sprach das Haus trotzdem
 * deutsch. Jetzt kommt die Vorlage aus der Konfiguration, ersatzweise aus
 * der Sprachdatei. Platzhalter: {tonnen}, {anzahl}, {datum}, {wochentag}.
 */
function awm_ansage_bauen($vorlage, $bins, $ymd)
{
    $namen = awm_tonnennamen($bins);
    if (!$namen) {
        return '';
    }
    $vorlage = trim((string) $vorlage);
    if ($vorlage === '') {
        $vorlage = count($namen) === 1
            ? awm_t_oder('TEXT.ANSAGE_EINE', 'Hallo! Morgen wird {tonnen} abgeholt. Bitte rausstellen.')
            : awm_t_oder('TEXT.ANSAGE_MEHRERE', 'Hallo! Morgen werden {tonnen} abgeholt. Bitte rausstellen.');
    }
    $wochentage = explode(',', awm_t_oder('TEXT.WOCHENTAGE',
        'Montag,Dienstag,Mittwoch,Donnerstag,Freitag,Samstag,Sonntag'));
    $wnr = awm_wochentag_aus_tagnummer(awm_tagnummer($ymd));
    return str_replace(
        array('{tonnen}', '{anzahl}', '{datum}', '{wochentag}'),
        array(awm_aufzaehlung($namen), count($namen),
              substr($ymd, 6, 2) . '.' . substr($ymd, 4, 2) . '.',
              isset($wochentage[$wnr - 1]) ? trim($wochentage[$wnr - 1]) : ''),
        $vorlage);
}

/** Ansagetext fuer die Tonnen von morgen (Vorabend). */
function awm_announce_text($st = null, $cal = 1) {
    if ($st === null) {
        $st = awm_state(false, $cal);
    }
    $cfg = awm_config();
    return awm_ansage_bauen($cfg['ansage']['vorlage'], $st['morgen'],
                            date('Ymd', strtotime('+1 day')));
}

/** Ansagetext am Abholmorgen ("die Tonne steht noch drin"). */
function awm_announce_text2($st = null, $cal = 1) {
    if ($st === null) {
        $st = awm_state(false, $cal);
    }
    $cfg = awm_config();
    $v = trim((string) $cfg['ansage']['vorlage2']);
    if ($v === '') {
        $v = awm_t_oder('TEXT.ANSAGE_MORGENS',
                        'Guten Morgen! Heute wird {tonnen} abgeholt. Steht die Tonne schon draussen?');
    }
    return awm_ansage_bauen($v, $st['heute'], date('Ymd'));
}

/**
 * 1.4.44 (Signal-Welle, Entscheidung des Hausherrn 24.11.2026, F5 "Kalender ja, Ruhe nein"): die Meldungen an SignalBot
 * zum Vorabend und zum Abholmorgen - je Kalender mit Haken "Ansage", zur selben Uhrzeit wie die Ansage (Fenster 10 min),
 * auch ohne "Ansage aktiv" und auch in der Ruhe (Urlaub, nachts, bis Datum gelten nur fuer die Ansage). Eine Quittierung
 * laesst den Abholmorgen entfallen wie bei der Ansage; das Warten auf Anwesenheit gilt nur fuer das Sprechen.
 * Je Kalender und Tag einmal (Merker meldet_<n>_<Ymd>, meldet2_<n>_<Ymd>). Rueckgabe: Zahl der gemeldeten Eintraege.
 */
function awm_meld_pruefen($jetzt = null)
{
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $cfg = awm_config();
    if (!awm_meld_aktiv($cfg)) { return 0; }
    $b = awm_meld_block($cfg);
    $imFenster = function ($zeit) use ($jetzt) {
        if (!preg_match('/^\d{1,2}:\d{2}$/', (string) $zeit)) { return false; }
        list($hh, $mm) = explode(':', $zeit);
        $start = mktime((int) $hh, (int) $mm, 0, (int) date('n', $jetzt), (int) date('j', $jetzt), (int) date('Y', $jetzt));
        return $jetzt >= $start && $jetzt < $start + 600;
    };
    $tag = date('Ymd', $jetzt);
    $l = array();
    foreach (awm_cals() as $n => $c) {
        if (empty($c['ansage'])) { continue; }     // F5: ein abgewaehlter Kalender wird nicht gemeldet
        if (meld_anlass_an($b, 'vorabend')) {
            $when = preg_match('/^\d{1,2}:\d{2}$/', (string) $cfg['notify']['time']) ? $cfg['notify']['time'] : '18:00';
            $flag = awm_datadir() . '/meldet_' . $n . '_' . $tag;
            if ($imFenster($when) && awm_ansage_merker($flag)) {
                $text = awm_announce_text(null, $n);
                if ($text !== '') { $l[] = array('schluessel' => 'vorabend|' . $n, 'anlass' => 'vorabend', 'text' => $text); }
            }
        }
        if (meld_anlass_an($b, 'morgen')) {
            $when2 = preg_match('/^\d{1,2}:\d{2}$/', (string) $cfg['notify']['time2']) ? $cfg['notify']['time2'] : '06:30';
            $flag2 = awm_datadir() . '/meldet2_' . $n . '_' . $tag;
            if ($imFenster($when2) && awm_ansage_merker($flag2) && !awm_ack_active()) {
                $text = awm_announce_text2(null, $n);
                if ($text !== '') { $l[] = array('schluessel' => 'morgen|' . $n, 'anlass' => 'morgen', 'text' => $text); }
            }
        }
    }
    if ($l) { awm_meld_senden($l, $cfg); }
    return count($l);
}

/**
 * Cron-Pruefung: Ansage am Vorabend und am Abholmorgen.
 *
 * ZEITFENSTER STATT MINUTENGLEICHHEIT. Bis 1.3.8 stand hier
 *
 *     if (date('H:i') !== $target) { return; }
 *
 * waehrend der Merker ANN ein Zehn-Minuten-Fenster benutzt. Zieht ein
 * Cron-Lauf ueber die Zielminute - der Abruf wartet je Kalender bis 20 s,
 * die Jahres-Erneuerung je Kandidat bis 25 s -, entfiel die Ansage still
 * bis zum naechsten Tag. Der Tagesmerker verhindert Doppelansagen ohnehin,
 * ein Fenster ist also gefahrlos.
 */
function awm_announce_check() {
    awm_meld_pruefen();     // 1.4.44: Meldungen an SignalBot - vor dem Schalter "Ansage aktiv" und vor der Ruhe (F5)
    $cfg = awm_config();
    if (empty($cfg['notify']['audio'])) {
        return;
    }
    $grund = '';
    if (awm_ruhe_aktiv($grund)) {
        awm_log_if_changed('ruhe', 'Ansage ausgesetzt: ' . $grund);
        /* Gruppe 18 (1.4.26; E15): die Ruhezeit beendet das Warten einer Vorabend-Ansage (V2) - sie entfaellt. */
        awm_v2_beenden('Ruhezeit (' . $grund . ')');
        return;
    }
    $imFenster = function ($zeit) {
        if (!preg_match('/^\d{1,2}:\d{2}$/', (string) $zeit)) { return false; }
        list($hh, $mm) = explode(':', $zeit);
        $start = mktime((int) $hh, (int) $mm, 0);
        return time() >= $start && time() < $start + 600;
    };

    foreach (awm_cals() as $n => $c) {
        if (empty($c['ansage'])) {
            continue;
        }
        $st = awm_state(false, $n);

        // 1. Vorabend
        $when = preg_match('/^\d{1,2}:\d{2}$/', (string) $cfg['notify']['time']) ? $cfg['notify']['time'] : '18:00';
        $flag = awm_datadir() . '/announced_' . $n . '_' . date('Ymd');
        /* Gruppe 18 (1.4.26; Entscheidung Abfuhrkalender 4, Entwurf 2.7, E15): mit "Vorabend-Ansage erst, wenn jemand
         * zu Hause ist" (anwesenheit_ein, ab Werk aus) entscheidet awm_v2_vorabend() vor dem Tagesmerker: sprechen,
         * warten (Merker wartet_<n>_<Datum>, auch nach dem 10-Minuten-Fenster, laengstens bis 21:30) oder entfallen.
         * Nur die VORABEND-Ansage wartet - nie die Push-Nachricht (Loxone, unveraendert), nie die zweite Ansage am
         * Abholmorgen, nie "Ansage jetzt". Ohne Haken ist der Ablauf wortgleich wie bis 1.4.25 (ein liegender
         * wartet-Merker spricht dann sofort). Morgen nichts faellig: wie bisher, ohne Broker-Sitzung. */
        $wart = awm_v2_datei('wartet', $n);
        if (($imFenster($when) || is_file($wart)) && meld_merker_lesen($flag) === '') {
            $text = awm_announce_text($st, $n);
            $los = true;
            if ($text !== '' && !empty($cfg['anwesenheit_ein'])) {
                $los = awm_v2_vorabend($n, $c, $when);
            }
            if ($los && awm_ansage_merker($flag)) {
                @unlink($wart);
                @unlink(awm_v2_datei('ankunft', $n));
                if ($text === '') {
                    awm_log('Ansage-Zeitpunkt ' . $when . ' (' . $c['name'] . '): morgen keine Abholung - keine Ansage');
                } else {
                    awm_say($text, $c['zonen']);
                }
            }
        }

        // 2. Abholmorgen - nur wenn nicht quittiert (seit 1.4.24 zaehlt auch die Quittierung am Vorabend, E10)
        if (empty($cfg['notify']['audio2'])) {
            continue;
        }
        $when2 = preg_match('/^\d{1,2}:\d{2}$/', (string) $cfg['notify']['time2']) ? $cfg['notify']['time2'] : '06:30';
        $flag2 = awm_datadir() . '/announced2_' . $n . '_' . date('Ymd');
        if ($imFenster($when2) && awm_ansage_merker($flag2)) {
            if (awm_ack_active()) {
                awm_log('Morgen-Ansage entfaellt: bereits quittiert (heute oder am Vorabend).');
                continue;
            }
            $text = awm_announce_text2($st, $n);
            if ($text !== '') {
                awm_say($text, $c['zonen']);
            }
        }
    }
}

/* ==================================================================
 * Automatische Link-Erneuerung zum Jahreswechsel
 *
 * Viele Abfuhrkalender-Links tragen das Kalenderjahr in sich. Zum
 * Jahreswechsel liefert der alte Link dann keine Termine mehr - und das
 * faellt erst auf, wenn die Tonne stehen bleibt. awm_state() setzt
 * deshalb 'warnung', und hier wird versucht, den Link selbst zu erneuern.
 *
 * Ab 1.2.0 ist das nach Entsorger aufgeteilt:
 *
 *   awm_renew_strategien()   die Tabelle - HIER kommen neue Provider dazu
 *   awm_renew_kand_*()       rechnen aus einer URL Kandidaten fuers
 *                            Folgejahr aus. Reine Textarbeit, kein Netz,
 *                            deshalb von awm_selbstpruefung_erneuerung()
 *                            nachpruefbar.
 *   awm_renew_formular_awm() der Weg fuer AWM (awm_muenchen.php): Formular
 *                            der Abfuhrkalender-Seite ausfuellen. Der Link
 *                            traegt eine Pruefsumme (cHash); mit einem nur
 *                            hochgezaehlten Jahr antwortet AWM mit 404
 *                            (gemessen 25.12.2026).
 *   awm_renew()              waehlt die Strategie und schreibt das
 *                            Ergebnis in die Konfiguration.
 *
 * ================================================================== */

function awm_renew_strategien() {
    return array(
        array('muster' => 'awm-muenchen.de',
              'name' => 'AWM Muenchen',
              'kand' => '',
              'fallback' => 'awm_renew_formular_awm'),
        array('muster' => 'abfall.io',
              'name' => 'Abfallplus / abfall.io',
              'kand' => 'awm_renew_kand_jahresfenster',
              'fallback' => ''),
        // Die beiden folgenden nennt die Oberflaeche seit 1.1.0 als Quelle -
        // eine Strategie hatten sie bis 1.3.8 nicht und fielen in die
        // allgemeine Rueckfallebene, die nur bei genau einer Jahreszahl in
        // der Adresse ueberhaupt etwas tut.
        array('muster' => 'jumomind',
              'name' => 'Jumomind / MyMuell',
              'kand' => 'awm_renew_kand_jumomind',
              'fallback' => ''),
        array('muster' => 'mymuell',
              'name' => 'Jumomind / MyMuell',
              'kand' => 'awm_renew_kand_jumomind',
              'fallback' => ''),
        array('muster' => 'abfallkalender',
              'name' => 'ATURIS AbfallKalenderSystem',
              'kand' => 'awm_renew_kand_aturis',
              'fallback' => ''),
        array('muster' => '*',
              'name' => 'allgemein (Jahreszahl im Link)',
              'kand' => 'awm_renew_kand_jahreszahl',
              'fallback' => ''),
    );
}

function awm_renew_strategie($url) {
    foreach (awm_renew_strategien() as $s) {
        if ($s['muster'] === '*' || stripos($url, $s['muster']) !== false) {
            return $s;
        }
    }
    return null;
}

/**
 * Kandidat abrufen und pruefen.
 *
 * Uebernommen wird nur ein Kalender MIT Terminen - und ab 1.4.0 nur einer
 * mit Terminen IN DER ZUKUNFT. Ohne die zweite Bedingung genuegte ein
 * beliebiger nicht-leerer Kalender: die allgemeine Rueckfallebene zaehlt
 * auch eine Kundennummer hoch, wenn sie zufaellig wie eine Jahreszahl
 * aussieht, und der fremde Kalender haette den eigenen Link ueberschrieben.
 * Rueckgabe: ICS-Text oder ''.
 */
function awm_renew_test($url, &$warum = '') {
    $warum = 'KALENDER';
    $ics = awm_http_get($url, 25, $grund, $status);
    if ($ics === false && ($status === 0 || $status === 429 || $status >= 500)) { $warum = 'NETZ'; }
    if ($ics === false || strpos($ics, 'BEGIN:VCALENDAR') === false
        || substr_count($ics, 'BEGIN:VEVENT') < 1) {
        return '';
    }
    $f = awm_tmpdir() . '/renew_probe_' . getmypid() . '.ics';
    if (!awm_datei_schreiben($f, $ics, 0600)) { $warum = 'SCHREIBEN'; return ''; }
    $ende = awm_datei_ende($f);
    @unlink($f);
    return $ende >= date('Ymd') ? $ics : '';
}

/* ---------------- Kandidaten je Entsorger ---------------- */

/**
 * Abfallplus / abfall.io: das Jahr steckt als Zeitfenster im Link
 *   ...&timeperiod=20260101-20261231&...
 */
function awm_renew_kand_jahresfenster($url) {
    if (!preg_match('/timeperiod=(\d{4})0101-(\d{4})1231/i', $url, $m)) {
        return array();
    }
    $von = (int) $m[1];
    $neu = str_replace($m[0], 'timeperiod=' . ($von + 1) . '0101-' . ($von + 1) . '1231', $url);
    return $neu === $url ? array() : array($neu);
}

/**
 * Jumomind / MyMuell: das Jahr steht als eigener Parameter
 *   ...&year=2026...  oder  .../ical/2026
 * Beide Formen kommen vor; die Kennungen (city_id, area_id) bleiben.
 */
function awm_renew_kand_jumomind($url) {
    $out = array();
    if (preg_match('/([?&]year=)(\d{4})/i', $url, $m)) {
        $neu = str_replace($m[0], $m[1] . ((int) $m[2] + 1), $url);
        if ($neu !== $url) { $out[] = $neu; }
    }
    if (preg_match('#(/)(\d{4})(/?)$#', $url, $m)) {
        $neu = substr($url, 0, -strlen($m[0])) . '/' . ((int) $m[2] + 1) . $m[3];
        if ($neu !== $url) { $out[] = $neu; }
    }
    return array_values(array_unique($out));
}

/**
 * ATURIS AbfallKalenderSystem: das Jahr steht als Parameter "jahr" oder
 * "year", je nach Gemeinde.
 */
function awm_renew_kand_aturis($url) {
    $out = array();
    if (preg_match('/([?&](?:jahr|year|kalenderjahr)=)(\d{4})/i', $url, $m)) {
        $neu = str_replace($m[0], $m[1] . ((int) $m[2] + 1), $url);
        if ($neu !== $url) { $out[] = $neu; }
    }
    if (!$out) {
        // Kein benannter Parameter: auf die allgemeine Regel zurueckfallen,
        // die nur bei genau einer Jahreszahl etwas tut.
        return awm_renew_kand_jahreszahl($url);
    }
    return $out;
}

/**
 * Rueckfallebene fuer Entsorger, deren Link-Aufbau (noch) nicht bekannt ist.
 *
 * Kommt das laufende oder das vergangene Jahr GENAU EINMAL in der URL vor,
 * wird es hochgezaehlt. "Genau einmal" ist Absicht: taucht die Zahl
 * mehrfach auf, ist nicht zu entscheiden, welche das Kalenderjahr ist, und
 * Raten waere schlimmer als Nichtstun. Uebernommen wird ohnehin nur, was
 * awm_renew_test() als Kalender mit KUENFTIGEN Terminen bestaetigt.
 */
function awm_renew_kand_jahreszahl($url) {
    $out = array();
    foreach (array((int) date('Y'), (int) date('Y') - 1) as $year) {
        if (substr_count($url, (string) $year) !== 1) {
            continue;
        }
        $neu = str_replace((string) $year, (string) ($year + 1), $url);
        if ($neu !== $url) {
            $out[] = $neu;
        }
    }
    return $out;
}

/* ---------------- Ablauf ---------------- */

/**
 * Link eines Kalenders aufs Folgejahr erneuern.
 *
 * Die Konfiguration wird unter derselben Sperre geschrieben, unter der auch
 * die Oberflaeche speichert. Ohne sie konnte ein Klick auf "Speichern" den
 * frisch erneuerten Link zurueckschreiben - mit der alten Adresse aus dem
 * Formular, und der Tagesmerker verhinderte dann bis zum naechsten Tag
 * einen zweiten Versuch.
 */
/**
 * 1.4.31 (AW-1): Der frueheste Termin eines noch nicht uebernommenen Kalenders. Abgesagte zaehlen nicht.
 * Rueckgabe Ymd oder ''.
 */
function awm_ics_erster_termin($ics)
{
    $erster = '';
    foreach (explode('BEGIN:VEVENT', (string) $ics) as $i => $ev) {
        if ($i === 0) {
            continue;
        }
        $e = strpos($ev, 'END:VEVENT');
        if ($e !== false) {
            $ev = substr($ev, 0, $e);
        }
        if (preg_match('/^STATUS:CANCELLED/mi', $ev)
            || !preg_match('/^DTSTART([^:\r\n]*):([^\r\n]+)/mi', $ev, $md)) {
            continue;
        }
        $d = awm_ics_datum($md[2], awm_ics_tzid($md[1]));
        if ($d !== '' && ($erster === '' || $d < $erster)) {
            $erster = $d;
        }
    }
    return $erster;
}

/**
 * 1.4.31 (AW-1): Darf der neue Kalender die Datei schon ersetzen?
 *
 * Die Erneuerung laeuft 30 Tage vor dem letzten Termin an. Der Folgejahr-Kalender beginnt aber
 * meist erst im Januar - bis 1.4.30 ueberschrieb er die Datei sofort, und der Dezember war fort:
 * keine Ansage, Tage -1, und die Meldung sagte "wieder aktuell". Jetzt bleibt die alte Datei, bis
 * ihr letzter offener Termin vorbei ist. Sofort getauscht wird, wenn sie nichts mehr offen hat, wenn
 * der neue Kalender den naechsten offenen Termin mit abdeckt (Entsorger liefert das Altjahr mit),
 * oder wenn die alte Datei endlos laeuft - dort gaebe es kein "danach".
 *
 * Rueckgabe: Ymd des letzten offenen Termins (warten) oder '' (tauschen). Ohne Netz, ohne Datei.
 */
function awm_renew_wartet_bis($serien, $ics, $heute)
{
    foreach ($serien as $s) {
        if (awm_serie_ende($s) === '99991231') {
            return '';
        }
    }
    $naechster = '';
    $letzter = '';
    $n0 = awm_tagnummer($heute);
    for ($i = 0; $n0 >= 0 && $i <= 400; $i++) {
        $ymd = awm_datum_aus_tagnummer($n0 + $i);
        foreach ($serien as $s) {
            if (awm_pickup($s, $ymd)) {
                if ($naechster === '') { $naechster = $ymd; }
                $letzter = $ymd;
                break;
            }
        }
    }
    if ($naechster === '') {
        return '';
    }
    $erster = awm_ics_erster_termin($ics);
    if ($erster !== '' && $erster <= $naechster) {
        return '';
    }
    return $letzter;
}

/** Letzter Versuch der Jahres-Erneuerung: ok, zeit, grund (Schluessel RENEW_G_...), adresse (Kennung), netz (Netzfehler in Folge). */
function awm_renew_stand($cal = 1)
{
    $d = json_decode((string) @file_get_contents(awm_tmpdir() . '/renew_stand_' . (int) $cal . '.json'), true);
    return (is_array($d) ? $d : array()) + array('ok' => 0, 'zeit' => 0, 'grund' => '', 'adresse' => '', 'netz' => 0);
}

function awm_renew_merken($cal, $url, $ok, $grund = '', $netz = 0)
{
    awm_json_schreiben(awm_tmpdir() . '/renew_stand_' . (int) $cal . '.json',
        array('ok' => $ok, 'zeit' => time(), 'grund' => $grund, 'adresse' => awm_adresse_kennung($url), 'netz' => (int) $netz));
}

/** Satz zur Jahres-Erneuerung fuer die Warnung zum Kalenderende, mit dem Grund des letzten Fehlschlags. */
function awm_renew_hinweis($cal, $url)
{
    $cfg = awm_config();
    if (empty($cfg['autorenew'])) { return awm_t('MELD.RENEW_AUS'); }
    $s = awm_renew_stand($cal);
    if ($s['grund'] === '' || $s['adresse'] !== awm_adresse_kennung($url)) { return awm_t('MELD.RENEW_AN'); }
    return awm_t('MELD.RENEW_AN') . ' ' . sprintf(awm_t('MELD.RENEW_LETZTER'), date('d.m.Y H:i', $s['zeit']), awm_t('MELD.RENEW_G_' . $s['grund']));
}

/** Kalendertext mit der Kennung seiner Quelle. */
function awm_ics_mit_quelle($ics, $url)
{
    return preg_replace('/BEGIN:VCALENDAR\r?\n/', "BEGIN:VCALENDAR\r\n" . AWM_QUELLZEILE . awm_adresse_kennung($url) . "\r\n",
        awm_utf8(awm_ics_entfalten($ics)), 1);
}

function awm_renew($cal = 1, &$wartet = null) {
    $p = awm_paths();
    $c = awm_cal($cal);
    if ($c === null) {
        return false;
    }
    /* C4: ein hochgeladener Kalender hat keine Adresse, also nichts zu
     * erneuern. Bis 1.4.14 lief er in die allgemeine Rueckfallebene und
     * meldete danach "FEHLGESCHLAGEN" in den Meldebereich. */
    if ($c['url'] === '') {
        awm_log('Jahres-Erneuerung Kalender ' . $cal . ': hochgeladener Kalender ohne Adresse - nichts zu erneuern');
        return false;
    }
    /* 1.4.33: eine awb-bir-Angabe hat keinen Link mit Jahr; jeder Abruf
     * liest die Seite des AWB Birkenfeld neu. Ohne diese Weiche lief sie in
     * die allgemeine Rueckfallebene und meldete "bitte frischen iCal-Link holen". */
    if (awm_awb_bir_adresse($c['url']) !== null) {
        awm_log('Jahres-Erneuerung Kalender ' . $cal . ': AWB Birkenfeld - kein Link zu erneuern, '
              . 'jeder Abruf liest die Seite des AWB neu');
        return false;
    }
    $s = awm_renew_strategie($c['url']);
    if ($s === null) {
        awm_log('Jahres-Erneuerung Kalender ' . $cal . ': keine Strategie fuer diesen Link');
        return false;
    }
    awm_log('Jahres-Erneuerung Kalender ' . $cal . ': Strategie "' . $s['name'] . '"');

    $stand = awm_renew_stand($cal);
    $netz = $stand['adresse'] === awm_adresse_kennung($c['url']) ? (int) $stand['netz'] : 0;
    awm_renew_merken($cal, $c['url'], 0, '', $netz);
    $neu = '';
    $ics = '';
    $kandidaten = $s['kand'] !== '' ? call_user_func($s['kand'], $c['url']) : array();
    $grund = $kandidaten ? 'KALENDER' : 'LINK';
    foreach ($kandidaten as $kandidat) {
        $t = awm_renew_test($kandidat, $warum);
        if ($grund !== 'NETZ') { $grund = $warum; }
        if ($t !== '') {
            $neu = $kandidat;
            $ics = $t;
            awm_log('Jahres-Erneuerung: Link-Umschreibung erfolgreich');
            break;
        }
    }
    if ($neu === '' && $s['fallback'] !== '') {
        list($neu, $ics, $grund) = call_user_func($s['fallback'], $c['url'], $cal);
    }
    $alt_serien = awm_series_datei(awm_icsfile($cal), $cal);
    if ($neu === '' || $ics === '') {
        $netz = $grund === 'NETZ' ? $netz + 1 : 0;
        awm_renew_merken($cal, $c['url'], 0, $grund, $netz);
        $satz = awm_t('MELD.RENEW_G_' . $grund);
        awm_log('Jahres-Erneuerung Kalender ' . $cal . ': FEHLGESCHLAGEN - ' . $satz);
        /* Gemeldet wird erst, wenn es draengt: das neue Jahr steht oft erst kurz vor dem Jahreswechsel bereit.
         * Ab der letzten Woche nennt die taegliche Warnung zum Kalenderende den Grund (awm_renew_hinweis()). */
        $ende = awm_datei_ende(awm_icsfile($cal), $cal);
        $ruhig = (awm_folge_gilt($cal) && awm_datei_ende(awm_folgedatei($cal), $cal) > $ende && $ende >= date('Ymd', strtotime('-7 days')))
            || (in_array($grund, array('JAHR', 'KALENDER', 'NETZ'), true) && $ende > date('Ymd', strtotime('+10 days')))
            || ($grund === 'NETZ' && $netz < 3);
        $stufe = awm_ende_stufe($ende);
        if (!$ruhig && ($stufe === 6 || (string) $ende === '')) {
            awm_notify($stufe, sprintf(awm_t_oder('MELDUNG.RENEW_FEHL',
                    'Die automatische Jahres-Erneuerung des Abfuhrkalenders "%s" ist fehlgeschlagen: %s'),
                    $c['name'], $satz) . (empty(awm_config()['autorenew']) ? '' : ' ' . awm_t('MELDUNG.RENEW_WEITER')), 'renew_' . $cal, $stufe === 6 ? $grund . ' ' . $ende : '');
        }
        return false;
    }

    /* Termine des laufenden Jahres bleiben, siehe awm_renew_wartet_bis(). Das Folgejahr liegt so lange als
     * Folgedatei daneben und zaehlt schon mit; den Link stellt awm_renew_check() nach dem letzten Termin um. */
    $bis = awm_renew_wartet_bis($alt_serien, $ics, date('Ymd'));
    if ($bis !== '') {
        $eigene = awm_folge_gilt($cal) && awm_datei_quelle(awm_folgedatei($cal)) === ''      // vom Anwender hochgeladen
            && awm_datei_ende(awm_folgedatei($cal), $cal) > $bis;
        if (!$eigene && !awm_datei_schreiben(awm_folgedatei($cal), awm_ics_mit_quelle($ics, $c['url']))) {
            awm_renew_merken($cal, $c['url'], 0, 'SCHREIBEN');
            awm_log('Jahres-Erneuerung Kalender ' . $cal . ': neuer Kalender gefunden, liess sich aber NICHT speichern.');
            return false;
        }
        @unlink(awm_tmpdir() . '/state_' . (int) $cal . '.json');
        awm_renew_merken($cal, $c['url'], 1);
        $wartet = $bis;
        awm_log('Jahres-Erneuerung Kalender ' . $cal . ': Folgejahr gefunden und eingetragen; der Link wird nach dem '
              . 'letzten Termin ' . $bis . ' umgestellt.');
        awm_notify(6, sprintf(awm_t_oder('MELDUNG.RENEW_WARTET',
                    'Der Folgejahr-Kalender fuer "%s" ist gefunden, seine Termine gelten schon. Der Link wird nach '
                    . 'dem letzten Termin des laufenden Jahres am %s umgestellt.'),
                    $c['name'], substr($bis, 6, 2) . '.' . substr($bis, 4, 2) . '.' . substr($bis, 0, 4)),
                    'renewwarte_' . $cal, $bis);
        return false;
    }

    /* C9: die Sperre BLOCKIEREND nehmen (bis 10 s) und ohne sie nichts
     * schreiben; gelesen wird unter der Sperre. Bis 1.4.14 war sie nicht
     * blockierend, und bei false wurde trotzdem geschrieben. */
    $sperre = awm_sperre('config', 10);
    if ($sperre === false) {
        awm_log('Jahres-Erneuerung Kalender ' . $cal . ': neuer Link gefunden, aber die '
              . 'Konfiguration ist gesperrt (ein anderer Vorgang schreibt) - NICHT '
              . 'gespeichert, der alte Link bleibt gueltig.');
        return false;
    }
    // Konfiguration aktualisieren
    $raw = json_decode((string) @file_get_contents($p['config']), true);
    if (!is_array($raw)) {
        awm_sperre_frei($sperre);
        return false;
    }
    /* isset(): $raw ist die ROHE Datei, nicht das mit Vorgaben aufgefuellte
     * Array aus awm_config(). Auf einer Anlage, deren Konfiguration noch kein
     * 'cals' kennt (Altbestand, von Hand bearbeitet), war das auf PHP 8 eine
     * Warnung - bis 1.4.6 landete sie mit display_errors=1 in der Seite. */
    $raw_cals = isset($raw['cals']) && is_array($raw['cals']) ? $raw['cals'] : array();
    /* C4: derselbe Platz wie in awm_cals() - EINE Zaehlung (awm_cal_platz).
     * Bis 1.4.14 zaehlte diese Schleife nur Eintraege MIT Adresse: stand ein
     * hochgeladener Kalender davor, traf sie keinen oder den falschen Eintrag
     * und meldete trotzdem "Neuer Link gespeichert" (in WSL gemessen,
     * Code-Pruefer 29.09.2026). Geschrieben wird nur, wenn an diesem Platz
     * genau die Adresse steht, aus der die Kandidaten gerechnet wurden. */
    $platz = awm_cal_platz($raw_cals, $cal);
    $schluessel = array_keys($raw_cals);
    $idx = $platz >= 0 ? $schluessel[$platz] : null;
    if ($idx === null || !is_array($raw_cals[$idx])
            || trim((string) (isset($raw_cals[$idx]['url']) ? $raw_cals[$idx]['url'] : '')) !== $c['url']) {
        awm_log('Jahres-Erneuerung Kalender ' . $cal . ': der Eintrag in der Konfiguration passt '
              . 'nicht (mehr) zu dieser Adresse - NICHT gespeichert.');
        awm_sperre_frei($sperre);
        return false;
    }
    $raw['cals'][$idx]['url'] = $neu;
    if (!awm_datei_schreiben(awm_icsfile($cal), awm_utf8(awm_ics_entfalten($ics)))) {
        awm_renew_merken($cal, $c['url'], 0, 'SCHREIBEN');
        awm_log('Jahres-Erneuerung Kalender ' . $cal . ': neuer Kalender gefunden, liess sich aber NICHT speichern - alter Link bleibt gueltig');
        awm_sperre_frei($sperre);
        return false;
    }
    // Erst die Konfiguration, dann die Sicherung - und nur, wenn das
    // Schreiben wirklich geklappt hat.
    /* 0600 wie jede andere Schreibstelle der Konfiguration (aw_speichern()
     * in index.php, awm_config_speichern(), postinstall.sh): in der Datei
     * stehen das Aktionstoken und die iCal-Adresse mit Hausnummer. Bis
     * 1.4.12 stand hier 0664, und nach jeder gelungenen Jahres-Erneuerung
     * war die Datei fuer jeden Benutzer lesbar (in WSL gemessen,
     * Pruefung-AWM-Abfuhr-1.4.13, Fall N6). */
    if (!awm_json_schreiben($p['config'], $raw, 0600, true)) {
        awm_renew_merken($cal, $c['url'], 0, 'SCHREIBEN');
        awm_log('Jahres-Erneuerung: neuer Link gefunden, liess sich aber NICHT speichern - alter Link bleibt gueltig');
        awm_sperre_frei($sperre);
        return false;
    }
    /* C7: die Zweitschrift mit 0600 - copy() uebernimmt die Rechte nicht,
     * eine neu entstehende Zweitschrift bekaeme sonst die umask. */
    awm_datei_kopieren($p['config'], $p['backup'], 0600);       // Gruppe 18 (1.4.26; A13)
    if (awm_datei_quelle(awm_folgedatei($cal)) !== '') { @unlink(awm_folgedatei($cal)); }
    awm_renew_merken($cal, $neu, 1);
    @unlink(awm_tmpdir() . '/state_' . (int) $cal . '.json');
    /* C3: der Abrufstand gilt jetzt fuer die neue Adresse - sonst hielte der
     * naechste Minutenlauf sie fuer fremd und riefe gleich noch einmal ab. */
    $cfg_neu = awm_config();
    awm_json_schreiben(awm_fetchstand_datei($cal),
        array('ok' => 1, 'zeit' => time(), 'grund' => '', 'fehler' => 0,
              'naechster' => time() + max(1, (int) $cfg_neu['fetch_days']) * 86400,
              /* Gruppe 18 (1.4.26; A10, Probe probe_a10): mit daten_adresse - ohne den Merker hielt
               * awm_daten_fremde_adresse() nach einer Erneuerung jede Adresse fuer die eigene, und scheiterte danach
               * der Abruf einer neu eingetragenen Adresse, galten die Termine der alten Strasse weiter mit OK=1. */
              'adresse' => awm_adresse_kennung($neu), 'daten_adresse' => awm_adresse_kennung($neu),
              'versuch' => time()));
    awm_sperre_frei($sperre);
    awm_log('Jahres-Erneuerung: neuer Link fuer Kalender ' . $cal . ' gespeichert');
    awm_notify(6, sprintf(awm_t_oder('MELDUNG.RENEW_OK',
                'Der Abfuhrkalender "%s" wurde automatisch auf das Folgejahr umgestellt. '
                . 'Die Termine sind wieder aktuell.'), $c['name']), 'renewok_' . $cal);
    return true;
}

/** Nennt der Link ein Jahr, das schon vorbei ist? */
function awm_renew_veraltet($url) {
    if (preg_match('/year(?:%5D|\])=(\d{4})/i', $url, $m)) {
        return (int) $m[1] < (int) date('Y');
    }
    if (preg_match('/timeperiod=(\d{4})0101/i', $url, $m)) {
        return (int) $m[1] < (int) date('Y');
    }
    if (preg_match('/[?&](?:jahr|year|kalenderjahr)=(\d{4})/i', $url, $m)) {
        return (int) $m[1] < (int) date('Y');
    }
    return false;
}

/**
 * Cron: Erneuerung versuchen, wenn noetig - einmal am Tag, nach einem Fehlschlag alle sechs Stunden. Liegt das
 * Folgejahr schon als Folgedatei da, wird der Link auch bei ausgeschaltetem Haken noch umgestellt.
 */
function awm_renew_check() {
    $cfg = awm_config();
    foreach (awm_cals() as $n => $c) {
        $f = awm_folgedatei($n);
        $folge = awm_datei_quelle($f) !== '';
        if ($folge && !awm_folge_gilt($n)) {
            @unlink($f);
            $folge = false;
        }
        if ($c['url'] === '' || awm_awb_bir_adresse($c['url']) !== null || (empty($cfg['autorenew']) && !$folge)) { continue; }
        $s = awm_renew_stand($n);
        if ($s['adresse'] === awm_adresse_kennung($c['url'])
                && time() - $s['zeit'] < ($s['ok'] ? 86400 : AWM_RENEW_WIEDER)) {
            continue;
        }
        if ($folge && (empty($cfg['autorenew']) || time() - filemtime($f) < 604800)
                && awm_renew_wartet_bis(awm_series_datei(awm_icsfile($n), $n), (string) @file_get_contents($f), date('Ymd')) !== '') {
            awm_renew_merken($n, $c['url'], 1);
            continue;
        }
        $st = awm_state(false, $n);
        if ($folge || $st['warnung'] === 1 || awm_renew_veraltet($c['url'])) {
            awm_renew($n);
        }
    }
}

/* ==================================================================
 * Kalenderdiagnose
 *
 * Die Selbstpruefungen pruefen Rechenwege, nie die eigene Datei. Genau
 * daran waeren die drei Befunde vom 20.08.2026 (BYSETPOS, BYMONTH, YEARLY)
 * an der betroffenen Anlage aufgefallen - eine Regel, die das Plugin nur
 * halb versteht, sieht man nur, wenn man in die Datei sieht.
 * ================================================================== */

function awm_kalender_diagnose($cal = 1)
{
    $f = awm_icsfile($cal);
    $d = array('datei' => $f, 'da' => is_file($f) ? 1 : 0, 'bytes' => 0, 'stand' => '',
               'ereignisse' => 0, 'serien' => 0, 'einzel' => 0, 'rrules' => array(),
               'unbekannt' => array(), 'regelfehler' => array(), 'exdates' => 0, 'rdates' => 0,
               'luecken' => array(), 'erste' => '', 'letzte' => '');
    if (!is_file($f)) {
        return $d;
    }
    $d['bytes'] = filesize($f);
    $d['stand'] = date('d.m.Y H:i', filemtime($f));
    $serien = awm_series($cal);
    $d['ereignisse'] = count($serien);
    foreach ($serien as $s) {
        if ($s['freq'] === null || $s['freq'] === '') { $d['einzel']++; } else { $d['serien']++; }
        if ($s['rrule'] !== '') {
            if (!isset($d['rrules'][$s['rrule']])) { $d['rrules'][$s['rrule']] = 0; }
            $d['rrules'][$s['rrule']]++;
            foreach (awm_rrule_unbekannt($s['rrule']) as $u) {
                if (!in_array($u, $d['unbekannt'], true)) { $d['unbekannt'][] = $u; }
            }
            /* Zwei verschiedene Fragen, deshalb zwei Listen: "unbekannt"
             * sind Regelteile, deren NAMEN das Plugin nicht kennt;
             * "regelfehler" sind Teile, deren WERT sich nicht lesen liess.
             * Bis 1.4.6 fiel die zweite Sorte unter den Tisch - ein
             * BYMONTH=abc wurde still zu "kein BYMONTH", und aus zwei
             * Terminen im Jahr wurden zwoelf (gemessen 05.09.2026). */
            foreach (awm_rrule_fehler($s['rrule']) as $fe) {
                $z = $s['summary'] . ': ' . $fe;
                if (!in_array($z, $d['regelfehler'], true)) { $d['regelfehler'][] = $z; }
            }
        }
        $d['exdates'] += count($s['exdates']);
        $d['rdates'] += count($s['rdates']);
    }
    arsort($d['rrules']);
    $d['luecken'] = awm_luecken($serien, $cal);
    // Erster und letzter Termin im Vorausblick
    $n = awm_tagnummer(date('Ymd'));
    for ($i = 0; $i <= AWM_HORIZONT; $i++) {
        $ymd = awm_datum_aus_tagnummer($n + $i);
        $b = awm_bins($serien, $ymd, $cal);
        if ($b['texte']) {
            if ($d['erste'] === '') { $d['erste'] = $ymd; }
            $d['letzte'] = $ymd;
        }
    }
    return $d;
}

/* ==================================================================
 * Selbstpruefung der Erneuerung
 * ================================================================== */

function awm_selbstpruefung_erneuerung()
{
    $e = array();
    $p = function ($ok, $text) use (&$e) { $e[] = array($ok ? 1 : 0, $text); };

    /* --- 1. AWM: Formular der Abfuhrkalender-Seite --- */
    $awm = 'https://www.awm-muenchen.de/entsorgen/abfuhrkalender'
         . '?tx_awmabfuhrkalender_abfuhrkalender%5Bhausnummer%5D=1'
         . '&tx_awmabfuhrkalender_abfuhrkalender%5Bstrasse%5D=Musterstr.'
         . '&tx_awmabfuhrkalender_abfuhrkalender%5Byear%5D=2026'
         . '&tx_awmabfuhrkalender_abfuhrkalender%5Bsection%5D=ics'
         . '&cHash=abc123';
    $feld = function ($n, $art, $wert) {
        return '<input type="' . $art . '" name="' . AWM_MUE_FELD . '[' . $n . ']" value="' . $wert . '" />';
    };
    $formular = function ($innen) {
        return '<form id="abfuhrkalender" action="/entsorgen/abfuhrkalender?cHash=1">' . $innen . '</form>';
    };
    $start = $formular($feld('section', 'hidden', 'address') . $feld('strasse', 'text', '') . $feld('hausnummer', 'text', ''));
    $seite = '';
    foreach (array('2026' => 'abc123', '2027' => 'def456') as $jahr => $summe) {
        $seite .= '<a href="' . str_replace(array(AWM_MUE_WIRT, '&', '2026', 'abc123'), array('', '&amp;', $jahr, $summe), $awm) . '">iCal</a>';
    }
    $gang = function ($antworten, &$grund, &$gesendet) use ($awm) {
        $grund = '';
        $gesendet = array();
        $holen = function ($u, $daten) use (&$antworten, &$gesendet) { $gesendet[] = $daten; return array_shift($antworten); };
        return awm_mue_ergebnis(awm_mue_angaben($awm), AWM_MUE_SEITE, $holen, $grund);
    };
    $links = $gang(array($start, $seite), $g, $weg);
    $wahl = $links ? awm_mue_link_waehlen($links, awm_mue_angaben($awm), 2027, $g) : '';
    $p($wahl === str_replace(array('2026', 'abc123'), array('2027', 'def456'), $awm), awm_t('SELBST.E01'));
    $p(count($weg) === 2 && $weg[1] === array(AWM_MUE_FELD . '[section]' => 'address', AWM_MUE_FELD . '[strasse]' => 'Musterstr.',
        AWM_MUE_FELD . '[hausnummer]' => '1'), awm_t('SELBST.E02'));
    $p(awm_renew_strategie($awm) !== null
       && awm_renew_strategie($awm)['fallback'] === 'awm_renew_formular_awm',
       awm_t('SELBST.E03'));
    $r = awm_renew_formular_awm('https://www.awm-muenchen.de/ohne-jahr.ics');
    $p($r[0] === '' && $r[2] === 'LINK', awm_t('SELBST.E04'));
    $takt = $formular('<select name="' . AWM_MUE_FELD . '[leerungszyklus][R]"><option value="1/2;G">a</option><option value="1/2;U">b</option></select>');
    $p($gang(array($start, $takt), $g, $weg) === false && $g === 'WAHL', awm_t('SELBST.E24'));
    $p($gang(array($start, $start), $g, $weg) === false && $g === 'ADRESSE', awm_t('SELBST.E25'));
    $p($links && awm_mue_link_waehlen($links, awm_mue_angaben($awm), 2028, $g) === '' && $g === 'JAHR', awm_t('SELBST.E26'));

    /* --- 2. Abfallplus / abfall.io --- */
    $aio = 'https://api.abfall.io/?key=f35bd08b&mode=export&idhousenumber=2859'
         . '&wastetypes=20,17&timeperiod=20260101-20261231&type=ics';
    $k = awm_renew_kand_jahresfenster($aio);
    $p(count($k) === 1 && strpos($k[0], 'timeperiod=20270101-20271231') !== false,
       awm_t('SELBST.E05'));
    $p(count($k) === 1 && strpos($k[0], 'key=f35bd08b') !== false,
       awm_t('SELBST.E06'));
    $s = awm_renew_strategie($aio);
    $p($s !== null && $s['kand'] === 'awm_renew_kand_jahresfenster',
       awm_t('SELBST.E07'));

    /* --- 2b. Jumomind und ATURIS (ab 1.4.0) --- */
    $jm = 'https://mymuell.jumomind.com/mmapp/api/ical?city_id=42&area_id=7&year=2026';
    $k = awm_renew_kand_jumomind($jm);
    $p(in_array('https://mymuell.jumomind.com/mmapp/api/ical?city_id=42&area_id=7&year=2027', $k, true),
       awm_t('SELBST.E08'));
    $p(count($k) === 1 && strpos($k[0], 'city_id=42') !== false && strpos($k[0], 'area_id=7') !== false,
       awm_t('SELBST.E09'));
    $k2 = awm_renew_kand_jumomind('https://mymuell.jumomind.com/webmodul/beispiel/ical/2026');
    $p($k2 === array('https://mymuell.jumomind.com/webmodul/beispiel/ical/2027'),
       awm_t('SELBST.E10'));
    $s = awm_renew_strategie($jm);
    $p($s !== null && $s['kand'] === 'awm_renew_kand_jumomind',
       awm_t('SELBST.E11'));

    $at = 'https://www.abfallkalender-beispiel.de/export.php?ort=12&strasse=345&jahr=2026';
    $k = awm_renew_kand_aturis($at);
    $p(count($k) === 1 && strpos($k[0], 'jahr=2027') !== false
       && strpos($k[0], 'strasse=345') !== false,
       awm_t('SELBST.E12'));
    $s = awm_renew_strategie($at);
    $p($s !== null && $s['kand'] === 'awm_renew_kand_aturis',
       awm_t('SELBST.E13'));

    /* --- 3. Allgemeine Rueckfallebene --- */
    $j = (int) date('Y');
    $p(awm_renew_kand_jahreszahl('https://beispiel.de/kalender_' . $j . '.ics')
       === array('https://beispiel.de/kalender_' . ($j + 1) . '.ics'),
       awm_t('SELBST.E14'));
    $p(awm_renew_kand_jahreszahl('https://beispiel.de/' . $j . '/kalender_' . $j . '.ics') === array(),
       awm_t('SELBST.E15'));
    $p(awm_renew_kand_jahreszahl('https://beispiel.de/kalender.ics') === array(),
       awm_t('SELBST.E16'));
    $s = awm_renew_strategie('https://entsorger-xy.de/ical.php?id=abc');
    $p($s !== null && $s['kand'] === 'awm_renew_kand_jahreszahl',
       awm_t('SELBST.E17'));

    /* --- 4. Veraltet-Erkennung --- */
    $p(awm_renew_veraltet(str_replace('2026', (string) ($j - 1), $awm)),
       awm_t('SELBST.E18'));
    $p(!awm_renew_veraltet(str_replace('2026', (string) $j, $awm)),
       awm_t('SELBST.E19'));
    $p(awm_renew_veraltet(str_replace('2026', (string) ($j - 1), $aio)),
       awm_t('SELBST.E20'));
    $p(awm_renew_veraltet('https://x.de/ical?jahr=' . ($j - 1)),
       awm_t('SELBST.E21'));

    /* --- 5. 1.4.31 (AW-1): Resttermine bleiben bis zum letzten --- */
    $t_heute = '20261205';
    $t_alt = array(array('start' => '20261207', 'exdates' => array())
             + awm_rrule_lesen('FREQ=WEEKLY;UNTIL=20261221'));
    $t_neu = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20270104\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    $t_mit = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20261207\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    $p(awm_renew_wartet_bis($t_alt, $t_neu, $t_heute) === '20261221', awm_t('SELBST.E22'));
    $p(awm_renew_wartet_bis($t_alt, $t_mit, $t_heute) === ''
       && awm_renew_wartet_bis($t_alt, $t_neu, '20261222') === '', awm_t('SELBST.E23'));

    return $e;
}

/* ==================================================================
 * Selbstpruefung der Robustheit (ab 1.3.0)
 * ================================================================== */

function awm_selbstpruefung_robust()
{
    $e = array();
    $p = function ($ok, $text) use (&$e) { $e[] = array($ok ? 1 : 0, $text); };

    /* --- 1. Zeichensatz --- */
    $latin = "BEGIN:VCALENDAR\r\nSUMMARY:Restm\xFClltonne gr\xFCn\r\nEND:VCALENDAR";
    $u = awm_utf8($latin);
    $p(preg_match('//u', $u) === 1, awm_t('SELBST.B01'));
    $p(json_encode(array('s' => $u)) !== false,
       awm_t('SELBST.B02'));
    $p(strpos($u, "Restm\u{00fc}lltonne") !== false, awm_t('SELBST.B03'));
    $schon = "BEGIN:VCALENDAR\r\nSUMMARY:Restm\u{00fc}lltonne\r\nEND:VCALENDAR";
    $p(awm_utf8($schon) === $schon, awm_t('SELBST.B04'));
    $mit = "BEGIN:VCALENDAR\r\nX-WR-CALNAME;CHARSET=ISO-8859-1:M\xFCll\r\nEND:VCALENDAR";
    $p(preg_match('//u', awm_utf8($mit)) === 1, awm_t('SELBST.B05'));
    $p(preg_match('//u', awm_utf8(awm_utf8($mit))) === 1
       && strpos(awm_utf8(awm_utf8($mit)), 'M') !== false,
       awm_t('SELBST.B06'));
    // Der Befund vom 20.08.2026: ein CHARSET an EINER Property darf nicht
    // die ganze Datei umrechnen.
    $gemischt = "BEGIN:VCALENDAR\r\nX-WR-CALNAME;CHARSET=ISO-8859-1:Abfuhr\r\n"
              . "SUMMARY:Restm\u{00fc}lltonne\r\nEND:VCALENDAR";
    $p(strpos(awm_utf8($gemischt), "Restm\u{00fc}lltonne") !== false,
       awm_t('SELBST.B07'));

    /* --- 2. Sprachausgabe: eigene Vorlage ohne IP --- */
    $p(function_exists('ansage_sprechen') && function_exists('ansage_tts_url'), awm_t('SELBST.B08'));
    $p(strpos((string) awm_tts_url_test('custom', '', 'http://sprich.local/say?text={text}', 'Hallo'),
              'sprich.local') !== false,
       awm_t('SELBST.B09'));
    $p(awm_tts_url_test('musicserver', '', '', 'Hallo') === '',
       awm_t('SELBST.B10'));
    $p(strpos((string) awm_tts_url_test('musicserver', '192.168.1.50', '', 'Hallo'),
              '192.168.1.50:') !== false,
       awm_t('SELBST.B11'));
    $p(awm_tts_url_test('audioserver', '', '', 'Hallo') === null,
       awm_t('SELBST.B12'));

    /* --- 3. Stichwoerter fuer Verschiebungen --- */
    $w = awm_hinweis_woerter();
    $p(in_array('achtung', array_map('strtolower', $w), true),
       awm_t('SELBST.B13'));
    $p(count($w) > 1, awm_t('SELBST.B14'));

    /* --- 4. Unteilbares Schreiben --- */
    $probe = awm_tmpdir() . '/selbsttest.json';
    $ok = awm_json_schreiben($probe, array('a' => 1, 'b' => "\u{00fc}"));
    $gelesen = $ok ? json_decode((string) @file_get_contents($probe), true) : null;
    $p($ok && is_array($gelesen) && $gelesen['a'] === 1, awm_t('SELBST.B15'));
    $p(!awm_json_schreiben($probe, array('a' => "\xFF\xFE ungueltig"), 0664, false, false),
       awm_t('SELBST.B16'));
    $nachher = json_decode((string) @file_get_contents($probe), true);
    $p(is_array($nachher) && isset($nachher['a']) && $nachher['a'] === 1,
       awm_t('SELBST.B17'));
    @unlink($probe);

    /* --- 5. Die Suchtexte treffen eindeutig (ab 1.4.0, REGELN_3 A11) --- */
    // Nicht "fehlt das Semikolon" wird geprueft, sondern die WIRKUNG: trifft
    // der Suchtext eines Feldes in der echten Antwortzeile zuerst ein
    // anderes Feld? Genau das ist am 20.08.2026 in drei Plugins passiert.
    $felder = awm_feldliste();
    $probe_werte = array();
    $i = 0;
    foreach ($felder as $name => $f) { $probe_werte[$name] = $i++; }
    $zeile = awm_zeile($probe_werte);
    $falsch = array();
    foreach (array_keys($felder) as $name) {
        // So sucht Loxone: der Text zwischen \i und \i, woertlich, erster Treffer.
        $such = ';' . $name . '=';
        $pos = strpos($zeile, $such);
        $soll = strpos($zeile, ';' . $name . '=' . $probe_werte[$name]);
        if ($pos === false || $pos !== $soll) { $falsch[] = $name; }
    }
    $p(!$falsch, awm_t('SELBST.B18')
                 . ($falsch ? awm_t('SELBST.B18_FALSCH') . implode(', ', $falsch) : ''));
    /* Und die Gegenprobe - richtig gestellt.
     *
     * Der erste Anlauf pruefte, ob HEUTE ein Suchtext ohne Trennzeichen
     * danebentrifft. Er meldete null Faelle, und das stimmt auch: REST
     * steht vor HREST, TREST, DREST und SREST, also findet Loxone zuerst
     * das richtige Feld. Genau das beschreibt awm.php seit jeher - und
     * genau das ist die Zeitbombe, denn es haengt allein an der
     * Reihenfolge.
     *
     * Gemessen wird deshalb das RISIKO: wie viele Namenspaare gibt es, bei
     * denen der eine Name das Endstueck des anderen ist? Jedes davon
     * traefe falsch, sobald jemand die Reihenfolge aendert oder ein Feld
     * dazwischenschiebt. Mit dem Trennzeichen ist keines mehr mehrdeutig. */
    $namen = array_keys($felder);
    $paare = 0;
    foreach ($namen as $a) {
        foreach ($namen as $b) {
            if ($a !== $b && substr($b, -strlen($a)) === $a) { $paare++; }
        }
    }
    $p($paare > 0,
       sprintf(awm_t('SELBST.B20'), $paare));
    $mehrdeutig = 0;
    foreach ($namen as $a) {
        foreach ($namen as $b) {
            if ($a !== $b && strpos(';' . $b . '=', ';' . $a . '=') !== false) { $mehrdeutig++; }
        }
    }
    $p($mehrdeutig === 0,
       awm_t('SELBST.B21'));
    $p(strpos(awm_check('REST'), ';REST=') !== false,
       awm_t('SELBST.B22'));

    /* --- 6. Loxone-Vorlage und Ausgabe beschreiben dasselbe (ab 1.4.0) --- */
    // Der schwerste Befund vom 20.08.2026: die Vorlage nannte REST analog
    // 0-365 "Tage" (es kommt 0/1) und TREST digital 0-1 (es kommt der
    // Tageszaehler). Hier wird gemessen, dass jeder Wert in seinen
    // deklarierten Bereich passt.
    $st_probe = array(
        'ok' => 1, 'warnung' => 0, 'hinweis' => '', 'letzter' => '20261231',
        'alter' => 5, 'abruf_ok' => 1, 'abruf_grund' => '',
        'heute' => awm_tonnen_leer(), 'morgen' => awm_tonnen_leer(),
        'tage' => array(), 'naechste' => array(),
        'next' => array('tage' => 3, 'datum' => '20260824', 'tonnen' => array('rest')),
        'termine' => array(), 'cal' => 1, 'datum' => date('Ymd'), 'ereignisse' => 3,
    );
    foreach (array_keys(awm_tonnenarten()) as $kk) {
        $st_probe['tage'][$kk] = -1;
        $st_probe['naechste'][$kk] = '';
    }
    $st_probe['morgen']['rest'] = 1;
    $st_probe['tage']['rest'] = 3;
    $st_probe['naechste']['rest'] = '20260824';
    $werte = awm_werte($st_probe, 1);
    $ausserhalb = array();
    foreach ($felder as $name => $f) {
        if (!isset($werte[$name])) { $ausserhalb[] = $name . awm_t('SELBST.B23_FEHLT'); continue; }
        $v = $werte[$name];
        if (!is_numeric($v)) { continue; }
        if ($v < $f[1] || $v > $f[2]) { $ausserhalb[] = $name . '=' . $v; }
    }
    $p(!$ausserhalb, awm_t('SELBST.B23')
                     . ($ausserhalb ? awm_t('SELBST.B23_AUSSERHALB') . implode(', ', $ausserhalb) : ''));
    $p($felder['REST'][0] === 0 && $felder['TREST'][0] === 1,
       awm_t('SELBST.B26'));
    $p($felder['TREST'][1] === -1,
       awm_t('SELBST.B27'));
    $p(strpos($felder['WARN'][4], '30') !== false,
       awm_t('SELBST.B28'));

    /* --- 7. Beide Wege liefern dasselbe (ab 1.4.0) ---
     *
     * Seit 1.4.7 in BEIDE Richtungen. Bis dahin wurde nur "HTTP ist in MQTT
     * enthalten" geprueft; eine kuenftige Ergaenzung, die es nur ueber MQTT
     * gibt, waere durch keine Zeile gefallen - und genau dieser Fall
     * (MQTT 23 Werte, HTTP 19) hat 1.3.6 kaputtgemacht.
     *
     * Zwei benannte Ausnahmen, beide mit Grund:
     *   ZAEHLER  geht ueber MQTT als Lebenszeichen hinaus, nicht aus der
     *            Feldliste - ein Wert, der sich jede Minute aendert, macht
     *            die Signatur des Cron-Laufs wertlos.
     *   die vier Textthemen und die drei status/-Themen haben umgekehrt kein
     *            Feld in der Loxone-Zeile (Text gehoert nicht hinein). */
    $ohne_thema_erlaubt = array('ZAEHLER');
    $nur_mqtt_erlaubt = array('hinweis', 'text_morgen', 'text_heute', 'text_naechste',
                              'status/ok', 'status/ts', 'status/zaehler');
    $nurhttp = array();
    foreach ($felder as $name => $f) {
        if ($f[6] === '' && !in_array($name, $ohne_thema_erlaubt, true)) { $nurhttp[] = $name; }
    }
    $p(!$nurhttp, awm_t('SELBST.B29')
                  . ($nurhttp ? awm_t('SELBST.B29_OHNE') . implode(', ', $nurhttp) : ''));

    $feldthemen = array();
    foreach ($felder as $f) { if ($f[6] !== '') { $feldthemen[] = $f[6]; } }
    $nurmqtt = array();
    foreach (array_keys(awm_mqtt_themen()) as $thema) {
        if (!in_array($thema, $feldthemen, true) && !in_array($thema, $nur_mqtt_erlaubt, true)) {
            $nurmqtt[] = $thema;
        }
    }
    $p(!$nurmqtt, awm_t('SELBST.B31')
                  . ($nurmqtt ? awm_t('SELBST.B29_OHNE') . implode(', ', $nurmqtt) : ''));

    $fehlt = array();
    foreach ($nur_mqtt_erlaubt as $thema) {
        if (!in_array($thema, array_keys(awm_mqtt_themen()), true)) { $fehlt[] = $thema; }
    }
    $p(!$fehlt, awm_t('SELBST.B32')
                . ($fehlt ? awm_t('SELBST.B32_FEHLT') . implode(', ', $fehlt) : ''));

    /* M7: die Themenliste gegen das, was WIRKLICH gesendet wird - die
     * Nutzlast aus awm_mqtt_nutzlast() plus das Lebenszeichen, in beide
     * Richtungen. Bis 1.4.14 hielt diese Pruefung die Liste nur gegen die
     * Feldliste: ein Thema nur im Sender, oder eines, das nie hinausgeht,
     * liess sie gruen (MQTT-Pruefer, Faelle H2 und H3). Erst die Mengen
     * zaehlen - eine leere Menge ist kein "stimmt ueberein". */
    $gesendet = array_merge(array_keys(awm_mqtt_nutzlast($st_probe, 1)),
                            array_keys(awm_mqtt_lebenszeichen_werte(1, 0)));
    $gelistet = array_keys(awm_mqtt_themen());
    $nur_gesendet = array_values(array_diff($gesendet, $gelistet));
    $nur_gelistet = array_values(array_diff($gelistet, $gesendet));
    $p($gesendet && $gelistet && !$nur_gesendet && !$nur_gelistet,
       sprintf(awm_t('SELBST.B34'),
               count($gesendet), count($gelistet))
       . ($nur_gesendet ? awm_t('SELBST.B34_GESENDET') . implode(', ', $nur_gesendet) : '')
       . ($nur_gelistet ? awm_t('SELBST.B34_GELISTET') . implode(', ', $nur_gelistet) : ''));

    /* Gruppe 1 / MQTT (1.4.25): die Namenstabelle gegen das, was WIRKLICH gesendet wird. Jeder Name muss einer
     * sein, unter dem das Gateway sendet - ein Thema der Nutzlast (awm_mqtt_nutzlast()) oder des Lebenszeichens,
     * umbenannt wie vom Gateway. Zwei Wege: die Tabelle liest awm_felder() (Spalte "lox") samt Ersatz fuer
     * ZAEHLER und die vier Textthemen, der Sender die Spalte "mqtt". Eine leere Tabelle ist kein "stimmt". */
    $vm_namen = array();
    foreach (array_merge(array_keys(awm_mqtt_nutzlast($st_probe, 1)),
                         array_keys(awm_mqtt_lebenszeichen_werte(1, 0))) as $t3) {
        $vm_namen[awm_mqtt_gateway_name(1, $t3)] = true;
    }
    $vm = awm_mqtt_namen(1);
    $vm_ohne = array();
    foreach ($vm as $t4) {
        if (!isset($vm_namen[$t4[1]])) { $vm_ohne[] = $t4[1]; }
    }
    $p($vm && !$vm_ohne, sprintf(awm_t('SELBST.B58'), count($vm))
                      . ($vm_ohne ? awm_t('SELBST.B58_FALSCH') . implode(', ', $vm_ohne) : ''));

    /* Gruppe 18 (1.4.26; Entwurf 2.2): Noncached genau fuer ok. */
    $nc = array();
    foreach (awm_mqtt_hakenliste(1) as $hz) {
        if (isset($hz[4]) && $hz[4] === 'N') { $nc[] = $hz[1]; }
    }
    $p($nc === array(awm_mqtt_gateway_name(1, 'ok')), sprintf(awm_t('SELBST.B59'), implode(', ', $nc)));
    /* Gruppe 18 (1.4.26; Entwurf 2.4, Regeln/07 :907): die Themenliste haus/abfuhr gegen die Sendeliste von
     * awm_haus_werte_aus() in beide Richtungen - fuer "ohne Aussage" und fuer einen Fall mit Werten - und kein Wert ''. */
    $hw_leer = awm_haus_werte_aus(array(), 0);
    $hw_voll = awm_haus_werte_aus(array(1 => array('ok' => 1, 'heute' => array('rest' => 1), 'morgen' => array(),
                                                   'next' => array('tage' => 0))), 1);
    $hw_ok = true;
    $hw_leerwert = false;
    foreach (array($hw_leer, $hw_voll) as $hw) {
        if (array_diff(array_keys($hw), awm_haus_themen()) || array_diff(awm_haus_themen(), array_keys($hw))) { $hw_ok = false; }
        foreach ($hw as $hv) { if ((string) $hv === '') { $hw_leerwert = true; } }
    }
    $p($hw_ok, sprintf(awm_t('SELBST.B60'), count(awm_haus_themen())));
    $p(!$hw_leerwert && $hw_leer['haus/abfuhr/heute'] === '-' && $hw_voll['haus/abfuhr/heute'] === 'rest',
       awm_t('SELBST.B61'));

    $p(count($werte) === count($felder),
       awm_t('SELBST.B37'));
    $p(awm_zaehler(false) >= -1 && awm_zaehler(false) <= 999,
       awm_t('SELBST.B38'));

    /* --- 7b. Retain (ab 1.4.8; Positivliste ab 1.4.13) ---
     *
     * Bis 1.4.12 VERLANGTE diese Pruefung, dass ok, warnung und rest_morgen
     * zurueckbehalten hinausgehen - sie haette jede Behebung rot gemeldet
     * (Bestandsliste Klasse E vom 19.09.2026). Nach den Entscheidungen vom
     * 18./19.09.2026 (Regeln/07) und der Nachlese vom 24.09.2026 ist es
     * umgekehrt: Dienstaussagen und Werte, die allein durch die Uhr falsch
     * werden, gehen fluechtig hinaus. Geprueft wird deshalb:
     * Kennt die Liste nur Themen, die es gibt? Ist das Lebenszeichen
     * ausgenommen? Gehen ok, abruf und alles mit Zeitbezug fluechtig hinaus?
     * Geht ein unbekanntes Thema fluechtig hinaus (Positivliste)? Und nie
     * ein leerer Wert zurueckbehalten? */
    $themen = array_keys(awm_mqtt_themen());
    $positiv = array_keys(awm_mqtt_retain_liste());
    $geister = array();
    foreach ($positiv as $a) {
        if (!in_array($a, $themen, true)) { $geister[] = $a; }
    }
    $p(!$geister, awm_t('SELBST.B39')
                  . ($geister ? awm_t('SELBST.B39_OHNE') . implode(', ', $geister) : ''));

    $lz_falsch = array();
    foreach (array('status/ok', 'status/ts', 'status/zaehler') as $lz) {
        if (awm_mqtt_retain($lz, '1')) { $lz_falsch[] = $lz; }
    }
    $p(!$lz_falsch, awm_t('SELBST.B41')
                    . ($lz_falsch ? awm_t('SELBST.B18_FALSCH') . implode(', ', $lz_falsch) : ''));

    $p(!awm_mqtt_retain('alter', '1'),
       awm_t('SELBST.B42'));

    $zeit_falsch = array();
    foreach (array('ok', 'abruf', 'rest_morgen', 'rest_heute', 'datum_morgen', 'tage_rest',
                   'datum_rest', 'zeit_rest', 'tage_next', 'datum_next', 'zeit_next', 'warnung',
                   'hinweis', 'hinweis_da', 'luecke', 'ann', 'ack', 'ruhe', 'ptest',
                   'text_morgen', 'text_heute', 'text_naechste') as $t0) {
        if (awm_mqtt_retain($t0, '1')) { $zeit_falsch[] = $t0; }
    }
    $p(!$zeit_falsch, awm_t('SELBST.B43')
                      . ($zeit_falsch ? awm_t('SELBST.B18_FALSCH') . implode(', ', $zeit_falsch) : ''));

    $p(awm_mqtt_retain('audio', '1') && awm_mqtt_retain('push', '1')
       && awm_mqtt_retain('letzter', '1'),
       awm_t('SELBST.B44'));
    $p(!awm_mqtt_retain('neu_unbekannt', '1'),
       awm_t('SELBST.B45'));
    $p(!awm_mqtt_retain('audio', ''),
       awm_t('SELBST.B46'));

    $ret = 0;
    foreach ($themen as $t2) { if (awm_mqtt_retain($t2, '1')) { $ret++; } }
    $p($ret === count($positiv),
       sprintf(awm_t('SELBST.B47'),
               $ret, count($themen)));

    $frueher = awm_mqtt_frueher_behalten();
    $p(!array_intersect($frueher, $positiv),
       awm_t('SELBST.B48'));
    $fr_geister = array_values(array_diff($frueher, $themen));
    $p(!$fr_geister, sprintf(awm_t('SELBST.B49'),
                             count($frueher))
                     . ($fr_geister ? awm_t('SELBST.B39_OHNE') . implode(', ', $fr_geister) : ''));

    /* --- 7c. Nur Aenderungen senden (ab 1.4.9) ---
     *
     * Gemessen wird die Vergleichsfunktion, nicht das Senden - sie
     * entscheidet, wie viele Datagramme in den UDP-Eingang gehen. */
    $a = array('ok' => 1, 'alter' => 5, 'text_heute' => 'Heute: nichts.');
    $p(count(awm_mqtt_diff($a, $a)) === 0,
       awm_t('SELBST.B50'));
    $b = $a;
    $b['alter'] = 6;
    $d1 = awm_mqtt_diff($b, $a);
    $p(count($d1) === 1 && array_key_exists('alter', $d1),
       awm_t('SELBST.B51'));
    $d2 = awm_mqtt_diff($a, array());
    $p(count($d2) === count($a),
       awm_t('SELBST.B52'));
    $c2 = $a;
    $c2['neu_dazu'] = 1;
    $d3 = awm_mqtt_diff($c2, $a);
    $p(count($d3) === 1 && array_key_exists('neu_dazu', $d3),
       awm_t('SELBST.B53'));
    /* Die Falle, wegen der als Zeichenkette verglichen wird: json_decode()
     * macht aus 0 unter Umstaenden "0". Ein Vergleich mit !== haette dann
     * bei jedem Lauf alles gesendet - und genau das soll die Aenderung
     * verhindern. */
    $p(count(awm_mqtt_diff(array('ok' => 0), array('ok' => '0'))) === 0,
       awm_t('SELBST.B54'));

    /* --- 8. Loxone-Zeit --- */
    $p(awm_loxzeit('20090101') === 0, awm_t('SELBST.B55'));
    $p(awm_loxzeit('') === 0 && awm_loxzeit('nonsens') === 0,
       awm_t('SELBST.B56'));
    $p(awm_loxzeit('20260821') > awm_loxzeit('20260820'),
       awm_t('SELBST.B57'));

    /* --- 9. Warnung "Kalender endet" nach der Art der Quelle (1.4.36, A10) --- */
    $p(awm_kalender_endet_schluessel(array('url' => 'awb-bir:Probe|1')) === 'KALENDER_ENDET_SEITE'
       && awm_kalender_endet_schluessel(array('url' => '', 'hochgeladen' => 1)) === 'KALENDER_ENDET_DATEI'
       && awm_kalender_endet_schluessel(array('url' => 'https://example.invalid/k_2026.ics')) === 'KALENDER_ENDET'
       && awm_t('MELD.KALENDER_ENDET_SEITE') !== 'MELD.KALENDER_ENDET_SEITE'
       && awm_t('MELDUNG.KALENDER_ENDET_DATEI') !== 'MELDUNG.KALENDER_ENDET_DATEI',
       awm_t('SELBST.B62'));

    return $e;
}

/**
 * Sprachausgabe-Adresse mit vorgegebenen Werten bauen - nur fuer die
 * Selbstpruefung. Die Konfiguration wird dabei NICHT angefasst. Seit 1.4.21 baut
 * sie dieselbe Funktion wie die Ansage (ansage_tts_url() des Moduls); bis 1.4.20
 * pruefte die Selbstpruefung eine Nachbildung.
 */
function awm_tts_url_test($mode, $ip, $template, $text)
{
    return ansage_tts_url($text, array('mode' => $mode, 'ip' => $ip, 'template' => $template)
                                 + ansage_vorgaben('musicserver'));
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch. Deshalb muss language_en.ini
 * immer vollstaendig sein.
 * ================================================================== */

function awm_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

/**
 * Text zu einem Schluessel "ABSCHNITT.SCHLUESSEL".
 *
 * Ist der Schluessel unbekannt, wird er selbst zurueckgegeben - so faellt
 * beim Durchsehen sofort auf, was noch fehlt, statt dass die Seite leer
 * bleibt.
 */
function awm_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        // Installiert liegen die Dateien unter
        // <Wurzel>/templates/plugins/<ordner>/lang/ - Wurzel und Ordner
        // kommen aus awm_paths(), EINER Stelle fuer die Wurzelregel.
        //
        // Bis 1.4.12 stand hier eine eigene Suche mit dem fest verdrahteten
        // Heimatverzeichnis des Benutzers loxberry als Rueckfall, und ohne
        // Wurzel wurde der Pfad ab der Laufwerkswurzel gebildet - VOR den
        // eigenen Sprachdateien. Was dort lag, lieferte die Texte (in WSL
        // gemessen, Pruefung-AWM-Abfuhr-1.4.13, Faelle C1 und C4).
        $wo = awm_paths();
        $pfad = '';
        if ($wo['lbhome'] !== '') {
            $pfad = $wo['lbhome'] . '/templates/plugins/' . $wo['plugin'] . '/lang';
        }
        if ($pfad === '' || !is_dir($pfad)) {
            // Nicht installiert (Entwicklung): neben dem Plugin nachsehen.
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . awm_sprache() . '.ini',
                                 true, INI_SCANNER_RAW);
        if (!is_array($texte)) { $texte = array(); }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) { $texte = array_replace_recursive($rueck, $texte); }
        // parse_ini_file mit INI_SCANNER_RAW liefert die Werte samt der
        // Anfuehrungszeichen zurueck, in die sie in der Datei stehen muessen.
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) { continue; }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    list($a, $s) = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$a][$s]) ? $texte[$a][$s] : $schluessel;
}

/* ---------------- Loxone-Vorlage (Hausstandard "Alles auf einmal anlegen") ---------------- */

/**
 * Welche Tonnen kommen im Kalender dieses Anwenders wirklich vor?
 *
 * Die Vorlage soll die Bausteine des ANWENDERS anlegen, nicht acht
 * Tonnenarten, von denen er drei hat (Hausregel: "Die Titel je erkanntem
 * Geraet ausgeben, nicht als Platzhalter"). Ohne Kalender bleibt es bei den
 * vier klassischen.
 */
function awm_aktive_tonnen($cal = 1)
{
    $serien = array_merge(awm_series($cal), awm_zusatz_termine($cal));
    if (!$serien) {
        return array('rest', 'bio', 'papier', 'wert');
    }
    $regeln = awm_regeln($cal);
    $modus = awm_regeln_modus($cal);
    $gefunden = array();
    foreach ($serien as $s) {
        if (!empty($s['eigen'])) { $gefunden[$s['eigen']] = true; continue; }
        foreach (awm_bins_regeln($s['summary'], $regeln, $modus) as $k => $v) {
            if ($v) { $gefunden[$k] = true; }
        }
    }
    // Die vier klassischen bleiben IMMER dabei: an ihnen haengt die
    // 1:1-Kompatibilitaet zum alten muell.php, und wer sie in einer
    // bestehenden Anlage verdrahtet hat, soll sie beim Neuimport
    // wiederfinden. Die vier neuen kommen nur dazu, wenn sie im Kalender
    // wirklich vorkommen.
    foreach (array('rest', 'bio', 'papier', 'wert') as $k) { $gefunden[$k] = true; }
    $out = array();
    foreach (array_keys(awm_tonnenarten()) as $k) {
        if (isset($gefunden[$k])) { $out[] = $k; }
    }
    return $out;
}

/** name => array(analog, min, max, einheit, kommentar) - fuer die Vorlage. */
function awm_felder($cal = 1) {
    $aktiv = awm_aktive_tonnen($cal);
    $out = array();
    foreach (awm_feldliste() as $name => $f) {
        if (!$f[5]) { continue; }                      // nicht fuer Loxone
        if ($f[7] !== '' && !in_array($f[7], $aktiv, true)) { continue; }
        $out[$name] = array($f[0], $f[1], $f[2], $f[3], $f[4]);
    }
    return $out;
}

/** Gepruefter PHP-Nachbau des LoxoneTemplateBuilder - Attributreihenfolge,
 *  CRLF und der Tabulator vor den Kindelementen entsprechen dem Original.
 *  Uebernommen aus LoxBerry-Plugin-APC-UPS, nur das Kuerzel getauscht. */
function awm_xml_virtual_in_http($kopf, $cmds) {
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp HintText="" ';
    $o .= 'Title="' . awm_vx($kopf['title']) . '" ';
    $o .= 'Comment="' . awm_vx(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . awm_vx(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . awm_vx(isset($kopf['polling']) ? $kopf['polling'] : '300') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf; // wie Original-Export aus Loxone Config 17.1
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . awm_vx($c['title']) . '" ';
        $o .= 'Comment="' . awm_vx($c['comment']) . '" ';
        $o .= 'Check="' . awm_vx($c['check']) . '" ';
        $o .= 'Signed="' . ($c['min'] < 0 ? 'true' : 'false') . '" ';
        $o .= 'Analog="' . ($c['analog'] ? 'true' : 'false') . '" ';
        /* Welle Bild 18 (1.4.24; Entwurf Welle 18 ab, E9 c): Startwert je Befehl - die Tage-Befehle starten mit -1
         * (unbekannt) statt 0, das dort "heute" heisst. */
        $o .= 'SourceValLow="0" DestValLow="0" SourceValHigh="1" DestValHigh="1" DefVal="'
            . (int) (isset($c['defval']) ? $c['defval'] : 0) . '" ';
        $o .= 'MinVal="' . (int) $c['min'] . '" ';
        $o .= 'MaxVal="' . (int) $c['max'] . '" ';
        $o .= 'Unit="' . awm_vx(isset($c['unit']) ? $c['unit'] : '<v>') . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/** Virtueller Ausgang - fuer die drei Aufrufe, die etwas ausloesen. */
function awm_xml_virtual_out($kopf, $cmds) {
    /* Bauform der Ausfuhr aus Loxone Config (Regeln/07): HintText vorn,
     * templateType 3 = Ausgang, CmdSep, je Befehl die Reihenfolge von
     * VO_Rasenmaeher...xml. Bis 1.4.16 stand hier templateType 1 (das ist
     * der UDP-Eingang), ohne HintText und mit "CmdSeparator". */
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualOut HintText="" ';
    $o .= 'Title="' . awm_vx($kopf['title']) . '" ';
    $o .= 'Comment="' . awm_vx(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . awm_vx($kopf['address']) . '" ';
    $o .= 'CmdInit="" CloseAfterSend="true" CmdSep="">' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualOutCmd ';
        $o .= 'Title="' . awm_vx($c['title']) . '" ';
        $o .= 'Comment="' . awm_vx($c['comment']) . '" ';
        $o .= 'CmdOnMethod="' . awm_vx(isset($c['method']) ? $c['method'] : 'GET') . '" CmdOffMethod="GET" ';
        $o .= 'CmdOn="' . awm_vx($c['on']) . '" ';
        $o .= 'CmdOnHTTP="" CmdOnPost="" ';
        $o .= 'CmdOff="" CmdOffHTTP="" CmdOffPost="" CmdAnswer="" ';
        $o .= 'Analog="false" Repeat="0" RepeatRate="0" HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return $o;
}

function awm_vx($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Hausstandard: Gateway-Autostart aus general.json (PLUGIN_HAUSREGELN Abschnitt 3). */
function awm_mqtt_gateway_autostart() {
    /* Denselben Weg wie awm_paths() nehmen, statt den Ablageort zu raten:
     * auf einem LoxBerry, der nicht am ueblichen Ort liegt, las diese Zeile
     * die falsche general.json - oder gar keine. Der feste Systempfad, der
     * hier bis 1.4.6 stand, war die einzige Fundstelle seiner Art im
     * Plugin. (Er wird hier bewusst nicht wiederholt: harte_pfade.py sucht
     * die Zeichenfolge, und ein Kommentar, der sie nennt, ist ein
     * Fehlalarm bei jedem Lauf.) */
    /* Gruppe 18 (1.4.26; A16): die Wurzel aus awm_paths() (EINE Stelle fuer die Wurzelregel), der Rueckfall bleibt. */
    $home = awm_paths()['lbhome'] ?: lb_wurzel_ermitteln();
    if ($home === '') { return null; }
    $gj = $home . '/config/system/general.json';
    if (!is_file($gj)) { return null; }
    $d = json_decode((string) @file_get_contents($gj), true);
    if (!is_array($d) || !isset($d['Mqtt'])) { return null; }
    return gesund_autostart(isset($d['Mqtt']['Gatewayautostart']) ? $d['Mqtt']['Gatewayautostart'] : null);
}

function awm_host() {
    return isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
        : (gethostname() ?: 'loxberry');
}

/** Titel des Behaelters der Eingangsvorlage eines Kalenders - an EINER Stelle fuer die Vorlage und die
 *  Baustein-Listen im Reiter (Welle Bild 18, 1.4.24). */
function awm_vorlage_titel($cal = 1) {
    $c = awm_cal($cal);
    return 'Abfuhrkalender (AWM & iCal)' . ($c ? ' ' . $c['name'] : '');
}

/**
 * Die Baustein-Listen fuer Schritt 6 des Reiters "Einbindung in Loxone" (Welle Bild 18, 1.4.24; Hausherr 11.10.2026:
 * Vollausstattung, ein absoluter Laie soll das Maximum leicht uebernehmen koennen; Entwurf Welle 18 ab, Entscheidungen
 * 1, 4 und 12). Drei Seiten aus dem LoxBerry-Plugins Musterprojekt, dort in Loxone Config gebaut und verbunden
 * (Musterprojekt/baustein_listen.txt, Abschnitte "Abfuhrkalender" 19, "Abfuhrkalender Tonnen" 32 und "Abfuhrkalender
 * Erinnerung und Ansage" 34 Zeilen, wortgleich). Je Tabellenzeile EIN Sprachschluessel LOX.Z<seite>_<nn> = "Typ | Name |
 * Parameter | Eingaenge" ohne Auszeichnung, Ausgabe ueber sprintf() (ein Prozentzeichen stuende als %% darin);
 * index.php gibt jede Zelle und jeden Satz maskiert aus.
 *
 * Tonnen: Glas, Sperrmuell, Gruenschnitt und Schadstoffe stehen nur in der eigenen Vorlage, wenn Kalender 1 sie kennt
 * (awm_aktive_tonnen). Fehlt eine, fallen ihre Zeilen weg (Seite 2: Befehle und Status, Seite 3: der morgen-Befehl),
 * die Nummern ruecken nach, und jeder Verweis ("#n" in der Eingangsspalte, "Nr. n"/"no. n" in Parameter, Kasten und
 * Hinweisen) wird umgerechnet; ein Formeleingang, dessen Befehl fehlt, bleibt offen (zaehlt als 0). Mit allen acht
 * Tonnen ist jede Zeile wortgleich mit der Liste. Der Behaeltername "Abfuhrkalender (AWM & iCal) Kalender 1" folgt
 * dem Titel der eigenen Vorlage, sobald Kalender 1 eingerichtet ist.
 *
 * Bis 1.4.23 stand im Reiter eine Tabelle mit 14 Bausteinen und den Eingaengen aus Schritt 3: sechs
 * Schwellwertschalter hinter digitalen, abgefragten Befehlen gaben bei jeder Abfrage einen Impuls (Regeln/09) -
 * "Push Tonne rausstellen", "Test-Push" und "Kalender pruefen" meldeten alle 300 s -, und ein stehender LoxBerry
 * fiel nicht auf (Entwurf Welle 18 ab, Abschnitt 1, Befunde).
 *
 * Rueckgabe: je Seite 'kopf', 'seite' (Name der Musterseite), 'bild', 'schritte' und 'hinweise' (Saetze), 'zeilen'
 * (je array(Nummer, Typ, Name, Parameter, Eingaenge)) - alles reiner Text.
 */
function awm_bausteinseiten()
{
    $aktiv = awm_aktive_tonnen(1);
    $vi_muster = 'Abfuhrkalender (AWM & iCal) Kalender 1';
    $vi_titel = awm_cal(1) !== null ? awm_vorlage_titel(1) : $vi_muster;
    /* Gruppe 1 / MQTT (1.4.25): die Seiten nennen die Namen des MQTT-Gateways (awm_ok, awm_tage_next, ...)
     * und die Befehlsthemen (awm/befehl/...) mit dem Praefix des Musterprojekts "awm". Ist ein anderes
     * eingestellt, folgen Namen und Themen ihm - aus derselben Funktion wie Vorlage und Hakenliste. */
    $basis = awm_mqtt_basis(awm_config());
    $gw = substr(awm_mqtt_gateway_name(1, 'x'), 0, -1);
    $namen = function ($text) use ($basis, $gw) {
        if ($basis === 'awm') { return (string) $text; }
        $text = preg_replace('/(?<![A-Za-z0-9_\/])awm_(?=[a-z0-9])/', str_replace('\\', '\\\\', $gw), (string) $text);
        return preg_replace('#(?<![A-Za-z0-9_/])awm/#', str_replace('\\', '\\\\', $basis) . '/', $text);
    };
    $seiten = array(
        array('z' => 1, 'seite' => 'Abfuhrkalender', 'bild' => 'einbindung_loxone.png', 'n' => 21, 's' => 6, 'h' => 7,
              'tonnen' => array()),
        array('z' => 2, 'seite' => 'Abfuhrkalender Tonnen', 'bild' => 'einbindung_loxone_tonnen.png', 'n' => 32, 's' => 3, 'h' => 3,
              'tonnen' => array('glas' => array(17, 18, 19, 20), 'sperr' => array(21, 22, 23, 24), 'gruen' => array(25, 26, 27, 28), 'schad' => array(29, 30, 31, 32))),
        array('z' => 3, 'seite' => 'Abfuhrkalender Erinnerung und Ansage', 'bild' => 'einbindung_loxone_erinnerung_ansage.png', 'n' => 44, 's' => 5, 'h' => 7,
              'tonnen' => array('glas' => array(5), 'sperr' => array(6), 'gruen' => array(7), 'schad' => array(8))),
    );
    $aus = array();
    foreach ($seiten as $s) {
        $weg = array();
        foreach ($s['tonnen'] as $t => $nrn) {
            if (in_array($t, $aktiv, true)) { continue; }
            foreach ($nrn as $i) { $weg[$i] = true; }
        }
        $neu = array();
        $j = 0;
        for ($i = 1; $i <= $s['n']; $i++) {
            if (!isset($weg[$i])) { $neu[$i] = ++$j; }
        }
        $nummer = function ($text) use ($neu) {
            return preg_replace_callback('/(#|Nr\. |no\. )(\d+)/', function ($m) use ($neu) {
                $k = (int) $m[2];
                return isset($neu[$k]) ? $m[1] . $neu[$k] : $m[0];
            }, (string) $text);
        };
        $zeilen = array();
        for ($i = 1; $i <= $s['n']; $i++) {
            if (isset($weg[$i])) { continue; }
            $c = array_pad(explode(' | ', sprintf(awm_t(sprintf('LOX.Z%d_%02d', $s['z'], $i)))), 4, '');
            $ein = array();
            foreach (explode(', ', $c[3]) as $e) {
                if (preg_match('/#(\d+)/', $e, $m) && isset($weg[(int) $m[1]])) { continue; }
                $ein[] = $nummer($e);
            }
            $zeilen[] = array($neu[$i], str_replace($vi_muster, $vi_titel, $c[0]), $namen($c[1]), $nummer($namen($c[2])),
                              $ein ? implode(', ', $ein) : '—');
        }
        $schritte = array();
        for ($k = 1; $k <= $s['s']; $k++) { $schritte[] = $nummer($namen(awm_t(sprintf('LOX.BS%d_S%d', $s['z'], $k)))); }
        $hinweise = array();
        for ($k = 1; $k <= $s['h']; $k++) { $hinweise[] = $nummer($namen(awm_t(sprintf('LOX.BS%d_H%d', $s['z'], $k)))); }
        $aus[] = array('kopf' => awm_t(sprintf('LOX.BS%d_KOPF', $s['z'])), 'seite' => $s['seite'],
                       'bild' => $s['bild'], 'schritte' => $schritte, 'hinweise' => $hinweise, 'zeilen' => $zeilen);
    }
    return $aus;
}

/** Vorlage fuer den Import in Loxone Config. Rueckgabe: array(name, inhalt) */
function awm_vorlage($cal = 1) {
    $host = awm_host();
    /* Gruppe 18 (1.4.26; A16): der Ordnername aus awm_paths() - bis 1.4.25 getenv('LBPPLUGINDIR') ?: 'awmabfuhr': ein
     * voller Pfad landete woertlich in der Adresse, und eine Zweitinstallation bekam unter Apache den falschen Namen. */
    $ordner = awm_paths()['plugin'];
    $cal = max(1, (int) $cal);
    $cmds = array();
    foreach (awm_felder($cal) as $name => $f) {
        list($analog, $min, $max, $einheit, $text) = $f;
        $cmds[] = array(
            'title' => 'MUELL_' . $name . ($cal > 1 ? '_' . $cal : ''),
            'comment' => $text . ($einheit !== '' ? ' [' . $einheit . ']' : ''),
            // EINE Stelle fuer das Suchmuster - siehe awm_check().
            'check' => awm_check($name),
            /* Welle Bild 18 (1.4.24; Entwurf Welle 18 ab, E9 b/c): alle Werte sind ganzzahlig (0/1, Tage, h,
             * Zaehler, Loxone-Zeit) - <v.0> statt <v.1>; T<Tonne> und TNEXT starten mit -1 (unbekannt), nicht mit 0
             * (heute). Suchtexte unveraendert - eingelesene Vorlagen funktionieren weiter. */
            'unit' => ($einheit !== '' ? '<v.0> ' . $einheit : '<v.0>'),
            'analog' => $analog, 'min' => $min, 'max' => $max,
            'defval' => ($name[0] === 'T' && $min < 0) ? -1 : 0,
        );
    }
    return array('VI_awm' . ($cal > 1 ? '_' . $cal : '') . '.xml', awm_xml_virtual_in_http(array(
        'title' => awm_vorlage_titel($cal),
        'address' => 'http://' . $host . '/plugins/' . $ordner . '/awm.php' . ($cal > 1 ? '?cal=' . $cal : ''),
        'polling' => '300',
        // AWM-b1: Kommentar aus der Sprachdatei, Abschnitt [VORLAGE].
        'comment' => sprintf(awm_t('VORLAGE.VI_KOMMENTAR'), date('d.m.Y')),
    ), $cmds));
}

/**
 * Vorlage fuer den virtuellen AUSGANG.
 *
 * Bis 1.3.8 gab es nur die Eingangs-Vorlage. Die drei ausloesenden Adressen
 * - Ansage, Test-Push, Jahres-Erneuerung - musste man samt Token von Hand
 * abtippen, und nach jedem neuen Token noch einmal.
 */
function awm_vorlage_vo($cal = 1) {
    $host = awm_host();
    $ordner = awm_paths()['plugin'];                // Gruppe 18 (1.4.26; A16)
    $cfg = awm_config();
    $tok = (string) $cfg['aktionstoken'];
    $basis = '/plugins/' . $ordner . '/awm.php';
    $cal = max(1, (int) $cal);
    $suffix = '&token=' . $tok . ($cal > 1 ? '&cal=' . $cal : '');
    /* Welle Bild 18 (1.4.24; Entwurf Welle 18 ab, E9 a; Sprachregel des Hausherrn 13.10.2026): Titel des Behaelters
     * und der Befehle fest deutsch - sie sind Namen von Bausteinen in Loxone und stehen so in den Baustein-Listen
     * des Musterprojekts. Die Kommentare bleiben uebersetzt (Abschnitt [VORLAGE]). Bis 1.4.23 kamen auch die Titel
     * aus der Sprachdatei (englisch "Announce now", "Control Abfuhrkalender ..."). */
    $cmds = array(
        array('title' => 'Ansage jetzt', 'comment' => awm_t('VORLAGE.VO_SAY_K'),
              'on' => $basis . '?say=1' . $suffix),
        array('title' => 'Test-Pushnachricht', 'comment' => awm_t('VORLAGE.VO_PTEST_K'),
              'on' => $basis . '?ptest=1' . $suffix),
        array('title' => 'Quittierung Tonne draußen', 'comment' => awm_t('VORLAGE.VO_ACK_K'),
              'on' => $basis . '?ack=1' . $suffix),
        array('title' => 'Jahres-Erneuerung', 'comment' => awm_t('VORLAGE.VO_RENEW_K'),
              'on' => $basis . '?renew=1' . $suffix),
    );
    return array('VO_awm' . ($cal > 1 ? '_' . $cal : '') . '.xml', awm_xml_virtual_out(array(
        'title' => 'Abfuhrkalender (AWM & iCal) steuern',
        'address' => 'http://' . $host,
        'comment' => sprintf(awm_t('VORLAGE.VO_KOMMENTAR'), date('d.m.Y')),
    ), $cmds));
}


/* ==================================================================
 * Gruppe 1 / MQTT (1.4.25; Hausherr 18.10.2026: "Werte UND Befehle zwischen Plugin und Loxone gehen ueber MQTT";
 * Entwurf Musterprojekt/entwurf_gruppe1_ab.txt, alle Empfehlungen E1-E14)
 * ================================================================== */

/**
 * Der Name, unter dem das MQTT-Gateway ein Thema an den Miniserver gibt - EINE Funktion fuer die MQTT-Vorlage, die
 * Hakenliste (Gateway V2), die Namen in Reiter und Baustein-Seiten und die Selbstpruefung (Regeln/07 "Themennamen aus
 * EINER Funktion"). Beide Gateway-Fassungen machen "/" und "%" zu "_" (Regeln/07 Umbenennungsregel; V2
 * build_vi_name, am Geraet gelesen 18.10.2026), Punkte bleiben. Das Praefix ist einstellbar und darf "/" tragen.
 */
function awm_mqtt_gateway_name($cal, $thema)
{
    return str_replace(array('/', '%'), '_', awm_mqtt_praefix($cal) . '/' . $thema);
}

/**
 * Die Namen, unter denen das MQTT-Gateway die Werte eines Kalenders an den Miniserver gibt - EINE Liste fuer die
 * Namenstabelle (Reiter "Einbindung in Loxone", Schritt 3), die Hakenliste (Gateway V2) und die Selbstpruefung.
 *
 * Hausherr 19.10.2026 (Regeln/07 R2_078; LoxBerry-Anleitung widget_mqtt): fuer Werte ueber das Gateway gibt es KEINE
 * Importvorlage (kein VirtualHttpIn mit http://localhost) - man legt je Wert einen einfachen "Virtuellen Eingang" an
 * (Texte: "Virtuellen Texteingang"), Name exakt. Die Liste folgt den Feldern der HTTP-Vorlage (awm_felder(): Tonnen nur,
 * wenn der Kalender sie kennt), in derselben Reihenfolge, mit Bedeutung, Grenzen und Einheit wie dort; dazu die vier
 * Textthemen. ZAEHLER hat kein MQTT-Thema (awm_feldliste: er wuerde die Signatur des Minutenlaufs wertlos machen); an
 * seiner Stelle steht status/zaehler aus dem Lebenszeichen, 0 bis 999 (ueber MQTT nie -1).
 * Rueckgabe: je Wert array(thema, name, bedeutung, 'zahl'|'text', min, max, einheit).
 */
function awm_mqtt_namen($cal = 1)
{
    $liste = awm_feldliste();
    $aus = array();
    foreach (awm_felder($cal) as $name => $f) {
        list($analog, $min, $max, $einheit, $text) = $f;
        $thema = $liste[$name][6];
        if ($name === 'ZAEHLER') {
            $thema = 'status/zaehler';
            $text = awm_t('FELD.S_ZAEHLER');
            $min = 0;
        }
        if ($thema === '') { continue; }
        $aus[] = array($thema, awm_mqtt_gateway_name($cal, $thema), $text, 'zahl', $min, $max, $einheit);
    }
    foreach (array('text_heute' => 'FELD.T_HEUTE', 'text_morgen' => 'FELD.T_MORGEN',
                   'text_naechste' => 'FELD.T_NAECHSTE', 'hinweis' => 'FELD.T_HINWEIS') as $t => $k) {
        $aus[] = array($t, awm_mqtt_gateway_name($cal, $t), awm_t($k), 'text', null, null, '');
    }
    return $aus;
}

/**
 * Die Hakenliste fuer Gateway V2 (Entwurf ab 2.6, E7): alle Namen der Namenstabelle - Vollausstattung 48 Zahlen + 4
 * Texte = 52, mit den vier klassischen Tonnen 32 + 4 = 36. Rueckgabe: je Zeile array(thema voll, Name in Loxone,
 * Bedeutung, 'zahl'|'text', Kennzeichen).
 * Gruppe 18 (1.4.26; Entscheidung Abfuhrkalender 2, Entwurf 2.2): das fuenfte Feld ist 'N' fuer Noncached - nur ok
 * (Hausform G15-G17: ok-Themen). ok traegt fast immer 1; ohne Noncached kaeme unter Gateway V2 nach einem Neustart des
 * Miniservers keine neue 1 an (Dedup). status/zaehler aendert sich ohnehin. Kein Resetaftersend.
 */
function awm_mqtt_hakenliste($cal = 1)
{
    $praefix = awm_mqtt_praefix($cal);
    $aus = array();
    foreach (awm_mqtt_namen($cal) as $b) {
        $aus[] = array($praefix . '/' . $b[0], $b[1], $b[2], $b[3], $b[0] === 'ok' ? 'N' : '');
    }
    return $aus;
}

/** Die angehakten Themen des MQTT-Gateways V2 (gesund.php): Thema => Noncached, null = nicht lesbar. */
function awm_mqtt_v2_abos($daten)
{
    return gesund_abos($daten);
}

/** Nachtwelle N5 (1.4.27): eine Themenliste fuer die Pruefzeile kuerzen - hoechstens $n Eintraege, dann "... (+k)";
 *  leer "-". */
function awm_mqtt_v2_kurz(array $l, $n = 8)
{
    if (!$l) { return '-'; }
    return implode(', ', array_slice($l, 0, $n)) . (count($l) > $n ? ' … (+' . (count($l) - $n) . ')' : '');
}

/** Die Hakenliste (awm_mqtt_hakenliste(1), EINE Quelle mit dem Reiter Einbindung) als Soll-Liste fuer
 *  gesund_haken_abgleich(). */
function awm_mqtt_v2_soll()
{
    $aus = array();
    foreach (awm_mqtt_hakenliste(1) as $h) {
        $aus[] = array('thema' => $h[0], 'name' => $h[0], 'noncached' => $h[4] === 'N');
    }
    return $aus;
}

/**
 * Nachtwelle N5 (1.4.27): Pflichtzeile "MQTT-Gateway V2: Datenpunkte angehakt" im Reiter Test. Liest nur
 * config/system/general.json (awm_gateway_fassung()) und config/system/subscriptions.json. Rueckgabe
 * array('ok'|'fehl'|'hinweis', Text) wie awm_pruef_bruecke(): 'hinweis' = trifft nicht zu (Gateway V1, MQTT im Plugin
 * aus) oder nicht feststellbar (Fassung oder Datei nicht lesbar).
 */
function awm_pruef_v2_haken($cfg = null)
{
    if (!is_array($cfg)) { $cfg = awm_config(); }
    $f = awm_gateway_fassung();
    $home = awm_paths()['lbhome'];
    if ($f === 0 || $home === '') { return array('hinweis', awm_t('TEST.V2_UNKLAR')); }
    if ($f < 2) { return array('hinweis', awm_t('TEST.V2_V1')); }
    if (empty($cfg['mqtt_enabled'])) { return array('hinweis', awm_t('TEST.V2_MQTT_AUS')); }
    $roh = @file_get_contents($home . '/config/system/subscriptions.json');
    $abo = is_string($roh) ? awm_mqtt_v2_abos(json_decode($roh, true)) : null;
    if ($abo === null) {
        return array('hinweis', sprintf(awm_t('TEST.V2_UNKLAR_DATEI'), 'config/system/subscriptions.json'));
    }
    $liste = awm_mqtt_v2_soll();
    if (!$liste) { return array('hinweis', awm_t('TEST.V2_LEER')); }   // leere Hakenliste: kein Urteil
    list($ok, $fehlt, $ohne, $zuviel, $da, $soll) = gesund_haken_abgleich($liste, $abo);
    if ($ok === 1) { return array('ok', sprintf(awm_t('TEST.V2_OK'), $soll, count(array_filter(array_column($liste, 'noncached'))))); }
    return array('fehl', sprintf(awm_t('TEST.V2_FEHLT'), $da, $soll, awm_mqtt_v2_kurz($fehlt), awm_mqtt_v2_kurz($ohne))
        . ($zuviel ? ' ' . sprintf(awm_t('TEST.V2_NC_ZUVIEL'), awm_mqtt_v2_kurz($zuviel)) : ''));
}

/* ==================================================================
 * Gruppe 18 (1.4.26; Entscheidungen Abfuhrkalender 3 und 4, Entwurf gruppe18 2.3, 2.4, 2.7, E3, E5, E6, E15, E16):
 * Haus-Themen nach Regeln/07 Nr. 15 - ohne Dauerdienst.
 *
 * Je Minutenlauf hoechstens eine kurze TCP-Sitzung zum Broker (awm_haus_sitzung(), Abschrift von
 * awm_mqtt_behalten_liste() mit Sende- und Fensterteil; der gemessene Leser bleibt unveraendert, E6). Anbieter
 * haus/abfuhr/* (ab Werk aus, Haken haus_abfuhr_ein im Reiter MQTT), Abnehmer haus/anwesenheit/jemand nur fuer die
 * Vorabend-Ansage (ab Werk aus, Haken anwesenheit_ein). Eigene haus-Themen gehen per TCP direkt an den Broker, nicht
 * ueber den UDP-Eingang des Gateways (E5): ein verlorenes Datagramm liesse einen retained Tageswert einen ganzen Tag
 * falsch stehen; ueber TCP ist ein PUBLISH angekommen oder die Sitzung gescheitert (dann bleibt der Merker alt, der
 * naechste Lauf sendet erneut). Kein mosquitto_sub (kein Kennwort auf einer Befehlszeile), die gemeinsame Befehlsbruecke
 * bleibt unveraendert. Fremde haus-Themen fasst diese Linie nie an.
 * ================================================================== */
define('AWM_HAUS_FRIST', 120);           // Regeln/07 Nr. 15: Werte nur, solange der Zaehler sich binnen 120 s aendert

/** Die sechs retained Anbieter-Themen (ohne den Zaehler) - EINE Liste fuer Senden, Abraeumen und Selbstpruefung. */
function awm_haus_themen()
{
    return array('haus/abfuhr/heute', 'haus/abfuhr/morgen', 'haus/abfuhr/heute_satz', 'haus/abfuhr/morgen_satz',
                 'haus/abfuhr/quittiert', 'haus/abfuhr/tage');
}

/**
 * Die Werte der sechs Themen - rein, ohne Datei (Probe probe_haus Teil A). $staende: Kalendernummer => awm_state(),
 * $ack: Quittierung (awm_ack_active()). Vereinigung ueber alle Kalender mit OK=1, jede Kennung einmal, in der festen
 * Reihenfolge von awm_tonnenarten(); die Saetze aus awm_text_heute()/awm_text_morgen() der vereinigten Liste (keine
 * neue Satzbildung). Ohne Kalender mit OK=1 "ohne Aussage": Texte "-", Zahlen -1. "Nichts faellig" ist eine Aussage
 * ("keine"). Nie '' (eine leere Nutzlast ginge nie retained hinaus).
 */
function awm_haus_werte_aus(array $staende, $ack)
{
    $gut = array();
    foreach ($staende as $n => $st) {
        if (is_array($st) && !empty($st['ok'])) { $gut[$n] = $st; }
    }
    if (!$gut) {
        return array('haus/abfuhr/heute' => '-', 'haus/abfuhr/morgen' => '-', 'haus/abfuhr/heute_satz' => '-',
                     'haus/abfuhr/morgen_satz' => '-', 'haus/abfuhr/quittiert' => -1, 'haus/abfuhr/tage' => -1);
    }
    $aus = array();
    foreach (array('heute', 'morgen') as $tag) {
        $bins = array();
        $ken = array();
        foreach (array_keys(awm_tonnenarten()) as $k) {
            foreach ($gut as $st) {
                if (!empty($st[$tag][$k])) { $bins[$k] = 1; $ken[] = $k; break; }
            }
        }
        $aus['haus/abfuhr/' . $tag] = $ken ? implode(',', $ken) : 'keine';
        $satz = ($tag === 'heute') ? awm_text_heute(array('heute' => $bins)) : awm_text_morgen(array('morgen' => $bins));
        $aus['haus/abfuhr/' . $tag . '_satz'] = ($satz !== '') ? $satz : '-';
    }
    $t = -1;
    foreach ($gut as $st) {
        $x = isset($st['next']['tage']) ? (int) $st['next']['tage'] : -1;
        if ($x >= 0 && ($t < 0 || $x < $t)) { $t = $x; }
    }
    return array('haus/abfuhr/heute' => $aus['haus/abfuhr/heute'], 'haus/abfuhr/morgen' => $aus['haus/abfuhr/morgen'],
                 'haus/abfuhr/heute_satz' => $aus['haus/abfuhr/heute_satz'],
                 'haus/abfuhr/morgen_satz' => $aus['haus/abfuhr/morgen_satz'],
                 'haus/abfuhr/quittiert' => $ack ? 1 : 0, 'haus/abfuhr/tage' => $t);
}

/** Die Werte der sechs Themen aus den eingerichteten Kalendern - EINE Stelle fuer Senden, Reiter Test und Probe. */
function awm_haus_werte()
{
    $st = array();
    foreach (array_keys(awm_cals()) as $n) { $st[$n] = awm_state(false, $n); }
    return awm_haus_werte_aus($st, awm_ack_active());
}

/**
 * Eine kurze Sitzung am Broker: CONNECT, PUBLISH der eigenen Haus-Themen, SUBSCRIBE der gelesenen, Lesefenster, bis die
 * Themen aus $warten LIVE gesehen sind (laengstens $fenster Sekunden; ohne $warten 1 s nach dem SUBACK fuer die
 * zurueckbehaltenen Werte), DISCONNECT.
 *   $senden  Thema => array(Wert, retain) - eine leere Nutzlast geht nie hinaus, ein Thema mit # oder + nie
 *   $lesen   genaue Themen (kein # und kein +)
 *   $warten  Themen aus $lesen, die live (ohne Retain-Bit) gesehen werden muessen
 * Rueckgabe array('lage' => ok | kein_broker | abgelehnt | zeit, 'werte' => Thema => Wert, 'live' => Thema => true,
 * 'gesendet' => n). Live = PUBLISH ohne Retain-Bit (Kopfbyte & 1 = 0); der Broker setzt es nur bei der Zustellung
 * zurueckbehaltener Werte. MQTT 3.1.1 von Hand, QoS 0, Client-Kennung 'awmhaus<pid>', Keepalive 60 s (laenger als das
 * Fenster), Verbindungsaufbau 2 s, CONNACK und SUBACK je 3 s. Zugang aus general.json wie awm_mqtt_behalten_liste();
 * das Kennwort steht nur im CONNECT-Paket, nie in einem Protokoll und nie auf einer Kommandozeile.
 */
function awm_haus_sitzung(array $senden, array $lesen, array $warten, $fenster = 0)
{
    $aus = array('lage' => 'kein_broker', 'werte' => array(), 'live' => array(), 'gesendet' => 0);
    $p = awm_paths();
    if ($p['lbhome'] === '' || !is_file($p['general'])) { return $aus; }
    $gen = json_decode((string) @file_get_contents($p['general']), true);
    if (!is_array($gen)) { return $aus; }
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $aus; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) { return (string) $m[$gross]; }
        return isset($m[$klein]) ? (string) $m[$klein] : '';
    };
    $host = trim($hol('Brokerhost', 'brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport', 'brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser', 'brokeruser');
    $kennwort = $hol('Brokerpass', 'brokerpass');

    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 2);
    $aus['lage'] = 'zeit';

    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    $lies = function ($n) use ($s) {
        $d = '';
        /* bis 1.4.27 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser fest. Schweigt er ganz, greift schon stream_set_timeout(). */
        $lies_bis = microtime(true) + 5.0;
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0; $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };
    /* Wartet, bis etwas zu lesen da ist - hoechstens bis $bis (microtime). Erst dann wird ein Paket gelesen: ein
     * Zeitablauf mitten in einem Paket brachte den Leser sonst aus dem Tritt. */
    $bereit = function ($bis) use ($s) {
        $rest = $bis - microtime(true);
        if ($rest <= 0) { return false; }
        $r = array($s); $w = null; $x = null;
        $n = @stream_select($r, $w, $x, (int) floor($rest), (int) (($rest - floor($rest)) * 1000000));
        return $n !== false && $n > 0;
    };
    $ende_sitzung = function ($lage) use ($s, &$aus) {
        $aus['lage'] = $lage;
        @fwrite($s, chr(0xE0) . chr(0));
        fclose($s);
        return $aus;
    };

    $flags = 0x02;                                  // saubere Sitzung
    $nutz = $zk('awmhaus' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 60);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    if (@fwrite($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz) === false) {
        fclose($s);
        return $aus;
    }
    $ack = $bereit(microtime(true) + 3.0) ? $paket() : null;
    if ($ack === null || ($ack[0] >> 4) !== 2 || strlen($ack[1]) < 2) { return $ende_sitzung('zeit'); }
    if (ord($ack[1][1]) !== 0) { return $ende_sitzung('abgelehnt'); }

    foreach ($senden as $t => $e) {
        $e = array_values((array) $e);
        $t = (string) $t;
        $w = isset($e[0]) ? (string) $e[0] : '';
        $r = !empty($e[1]);
        if ($t === '' || $w === '' || strpbrk($t, '#+') !== false) { continue; }
        $rumpf = $zk($t) . $w;
        if (@fwrite($s, chr(0x30 | ($r ? 1 : 0)) . $laenge(strlen($rumpf)) . $rumpf) === false) {
            return $ende_sitzung('zeit');
        }
        $aus['gesendet']++;
    }

    $soll = array();
    foreach ($lesen as $t) {
        $t = (string) $t;
        if ($t !== '' && strpbrk($t, '#+') === false) { $soll[$t] = true; }
    }
    if ($soll) {
        $verarbeiten = function ($pk) use (&$aus, $soll) {
            if (strlen($pk[1]) < 2) { return; }
            $tl = unpack('n', substr($pk[1], 0, 2));
            $t = substr($pk[1], 2, $tl[1]);
            if (!isset($soll[$t])) { return; }
            $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
            $aus['werte'][$t] = (string) substr($pk[1], $versatz);
            if (!($pk[0] & 1)) { $aus['live'][$t] = true; }
        };
        $sub = pack('n', 1);
        foreach (array_keys($soll) as $t) { $sub .= $zk($t) . chr(0); }
        if (@fwrite($s, chr(0x82) . $laenge(strlen($sub)) . $sub) === false) { return $ende_sitzung('zeit'); }
        $bestaetigt = false;
        $bis = microtime(true) + 3.0;
        while (!$bestaetigt && $bereit($bis)) {
            $pk = $paket();
            if ($pk === null) { break; }
            $art = $pk[0] >> 4;
            if ($art === 9) {
                /* Je Filter ein Rueckgabebyte; ab 0x80 abgelehnt (etwa durch eine ACL). */
                $rc = (string) substr($pk[1], 2);
                $nr = (strlen($pk[1]) >= 2) ? (int) unpack('n', substr($pk[1], 0, 2))[1] : 0;
                if ($nr !== 1 || strlen($rc) !== count($soll)) { return $ende_sitzung('abgelehnt'); }
                for ($i = 0; $i < strlen($rc); $i++) {
                    if (ord($rc[$i]) >= 0x80) { return $ende_sitzung('abgelehnt'); }
                }
                $bestaetigt = true;
            } elseif ($art === 3) {
                $verarbeiten($pk);
            }
        }
        if (!$bestaetigt) { return $ende_sitzung('zeit'); }
        $wart = array();
        foreach ($warten as $t) {
            if (isset($soll[(string) $t])) { $wart[(string) $t] = true; }
        }
        $bis = microtime(true) + ($wart ? max(1.0, min(50.0, (float) $fenster)) : 1.0);
        while ($bereit($bis)) {
            $pk = $paket();
            if ($pk === null) { break; }
            if (($pk[0] >> 4) === 3) { $verarbeiten($pk); }
            if ($wart && !array_diff_key($wart, $aus['live'])) { break; }
        }
    }
    return $ende_sitzung('ok');
}

/** Merker des Anbieters (Thema => zuletzt gesendeter Wert, Zeitpunkt des letzten Vollversands) und der letzten Sitzung. */
function awm_haus_merker_datei()
{
    return awm_tmpdir() . '/haus_letzte.json';
}

function awm_haus_sitzung_datei()
{
    return awm_tmpdir() . '/haus_sitzung.json';
}

/**
 * Anbieter haus/abfuhr/* im Minutenlauf (cron.php, nach der Kalenderschleife, vor dem Waechter der Bruecke). Nur mit
 * haus_abfuhr_ein = 1 UND mqtt_enabled = 1; sonst wird nur der Merker verworfen (das Einschalten schickt dann den vollen
 * Satz). Gesendet werden die geaenderten der sechs retained Themen, der volle Satz ohne Merker (erster Lauf, Neustart,
 * Update - postupgrade.sh raeumt haus_letzte.json mit -, nach dem Einschalten) und alle 30 Minuten (heilt einen Broker
 * ohne Persistenz nach dessen Neustart, E16), dazu in JEDER Sitzung haus/abfuhr/zaehler (nicht retained, derselbe Zaehler
 * wie status/zaehler). Der Merker wird NUR nach einer Sitzung mit lage 'ok' fortgeschrieben. Rueckgabe: Ergebnis der
 * Sitzung oder null (aus).
 */
function awm_haus_anbieter($zaehler)
{
    $cfg = awm_config();
    $m = awm_haus_merker_datei();
    if (empty($cfg['haus_abfuhr_ein']) || empty($cfg['mqtt_enabled'])) {
        if (is_file($m)) { @unlink($m); }
        return null;
    }
    $werte = awm_haus_werte();
    $vorher = array();
    $voll_zeit = 0;
    if (is_file($m)) {
        $d = json_decode((string) @file_get_contents($m), true);
        if (is_array($d) && isset($d['werte']) && is_array($d['werte']) && isset($d['voll'])) {
            $vorher = $d['werte'];
            $voll_zeit = (int) $d['voll'];
        }
    }
    $voll = ($voll_zeit <= 0 || $voll_zeit > time() || time() - $voll_zeit > 1800);
    $neu = $voll ? $werte : awm_mqtt_diff($werte, $vorher);
    $senden = array();
    foreach ($neu as $t => $w) { $senden[$t] = array((string) $w, true); }
    $senden['haus/abfuhr/zaehler'] = array((string) (int) $zaehler, false);
    $r = awm_haus_sitzung($senden, array(), array(), 0);
    if ($r['lage'] === 'ok') {
        awm_json_schreiben($m, array('werte' => $werte, 'voll' => $voll ? time() : $voll_zeit, 'zeit' => time()));
    }
    awm_json_schreiben(awm_haus_sitzung_datei(), array('zeit' => time(), 'lage' => $r['lage'],
                                                       'gesendet' => (int) $r['gesendet'], 'voll' => $voll ? 1 : 0));
    awm_log_if_changed('haus_anbieter', 'Haus-Themen haus/abfuhr: letzte Sitzung ' . $r['lage']
        . ($r['lage'] === 'ok' ? '' : ' - der Merker bleibt, der naechste Lauf sendet erneut'));
    return $r;
}

/**
 * Abraeumen der sechs retained Themen (E16) - beim Ausschalten des Hakens, beim Ausschalten von MQTT und beim
 * Zurueckspielen einer Sicherung mit Haken aus. Ueber die vorhandene Maschine awm_mqtt_themen_leeren() (Broker fragen,
 * nur belegte leeren, bis drei Runden, nachlesen) - nur die eigenen sechs Namen, nie haus/#. Bedingung: diese
 * Installation war Anbieter (Haken und MQTT an) oder traegt den Merker _haus_frueher. Rueckgabe array('meldung' =>
 * Satz oder '', 'frueher' => neuer Wert des Merkers _haus_frueher (1 = Raeumen nicht bestaetigt, die Deinstallation
 * raeumt noch einmal)).
 */
function awm_haus_folgen($alt, $neu, $runden = 3, $pause = 1.0)
{
    $war = !empty($alt['haus_abfuhr_ein']) && !empty($alt['mqtt_enabled']);
    $frueher = !empty($alt['_haus_frueher']);
    $ist = !empty($neu['haus_abfuhr_ein']) && !empty($neu['mqtt_enabled']);
    $aus = array('meldung' => '', 'frueher' => $frueher ? 1 : 0);
    if ($ist) {
        if (!$war) { @unlink(awm_haus_merker_datei()); }      // der naechste Minutenlauf schickt den vollen Satz
        $aus['frueher'] = 0;
        return $aus;
    }
    if (!$war && !$frueher) { return $aus; }
    @unlink(awm_haus_merker_datei());
    $th = awm_haus_themen();
    $e = awm_mqtt_themen_leeren($th, $th, $runden, $pause);
    if ($e['lage'] === 'geleert') {
        $aus['meldung'] = sprintf(awm_t('HAUS.M_GELEERT'), (int) $e['zu_leeren']);
    } elseif ($e['lage'] === 'nichts') {
        $aus['meldung'] = awm_t('HAUS.M_NICHTS');
    } else {
        $aus['meldung'] = sprintf(awm_t('HAUS.M_OFFEN'), $e['lage']);
    }
    $aus['frueher'] = in_array($e['lage'], array('nichts', 'geleert'), true) ? 0 : 1;
    awm_log('Haus-Themen haus/abfuhr: Abraeumen ' . $e['lage'] . ' (' . (int) $e['zu_leeren'] . ' von 6).');
    return $aus;
}

/** Deinstallation (cron.php --mqtt-leeren): die sechs Themen leeren, Ausgabe im Format von awm_mqtt_leeren_praefix(). */
function awm_haus_leeren_ausgabe($runden = 3, $pause = 1.0)
{
    $th = awm_haus_themen();
    $e = awm_mqtt_themen_leeren($th, $th, $runden, $pause);
    $n = count($th);
    if ($e['lage'] === 'kein_port') {
        echo "<INFO> MQTT: in der general.json steht kein UDP-Eingangsport des Gateways - "
           . "die zurueckbehaltenen Themen haus/abfuhr/... wurden nicht geleert.\n";
        return 2;
    }
    if ($e['lage'] === 'nichts') {
        echo "<OK> MQTT: der Broker bestaetigt: keines der " . $n . " Themen haus/abfuhr/... steht zurueckbehalten - "
           . "nichts zu leeren.\n";
        return 0;
    }
    if ($e['lage'] === 'kein_eingang') {
        echo "<WARNING> MQTT: der UDP-Eingang des Gateways war nicht erreichbar - "
           . "die zurueckbehaltenen Themen haus/abfuhr/... wurden nicht geleert.\n";
        return 1;
    }
    echo "<INFO> MQTT: " . $e['zu_leeren'] . " von " . $n . " Themen haus/abfuhr/... mit leerer Nutzlast an den "
       . "UDP-Eingang " . (int) $e['udpport'] . " des Gateways gesendet (" . $e['datagramme'] . " Datagramme).\n";
    if ($e['lage'] === 'geleert') {
        echo "<OK> MQTT: der Broker bestaetigt: keines der " . $n . " Themen haus/abfuhr/... steht mehr zurueckbehalten.\n";
        return 0;
    }
    if ($e['lage'] === 'rest') {
        echo "<WARNING> MQTT: " . count($e['offen']) . " Themen haus/abfuhr/... stehen noch zurueckbehalten im Broker ("
           . implode(', ', $e['offen']) . "). Von Hand: mosquitto_pub -r -n -t <thema>\n";
        return 1;
    }
    echo "<INFO> MQTT: der Broker liess sich nicht befragen - die Themen haus/abfuhr/... sind nicht nachgelesen.\n";
    return 0;
}

/* ---------- Abnehmer haus/anwesenheit (V2) ---------- */

/** Was zuletzt gesehen wurde (0600, Zwischenordner): je Quelle Werte, Zaehlerstand, Zeitpunkt der letzten Aenderung. */
function awm_haus_quellen_datei()
{
    return awm_tmpdir() . '/haus_quellen.json';
}

function awm_haus_quellen_lesen()
{
    $f = awm_haus_quellen_datei();
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return is_array($d) ? $d : array();
}

/**
 * Ein Lesefenster in den Merker uebernehmen (rein). $gelesen = Thema => Wert (retained und live), $live = Themen, die
 * ohne Retain-Bit kamen. Nur ein LIVE gesehener, GEAENDERTER Zaehler setzt "seit" - ein unveraenderter verlaengert nichts
 * (Anbieter klemmt), ein zurueckbehaltener zaehlt nicht.
 */
function awm_haus_merken(array $alt, array $gelesen, array $live, $jetzt)
{
    $neu = $alt;
    foreach (array('anwesenheit' => 'haus/anwesenheit/') as $q => $vor) {
        $e = (isset($alt[$q]) && is_array($alt[$q])) ? $alt[$q] : array();
        $e += array('werte' => array(), 'zaehler' => null, 'seit' => 0);
        foreach ($gelesen as $t => $w) {
            if (strpos((string) $t, $vor) !== 0) { continue; }
            $k = substr((string) $t, strlen($vor));
            if ($k === 'zaehler') {
                if (isset($live[$t]) && (string) $w !== (string) $e['zaehler']) {
                    $e['zaehler'] = (string) $w;
                    $e['seit'] = (int) $jetzt;
                }
            } else {
                $e['werte'][$k] = (string) $w;
            }
        }
        $neu[$q] = $e;
    }
    return $neu;
}

/** Frisch: 0 <= jetzt - seit <= 120 und seit <= jetzt (Uhr zurueck = nicht frisch). */
function awm_haus_frisch(array $c, $q, $jetzt)
{
    $seit = isset($c[$q]['seit']) ? (int) $c[$q]['seit'] : 0;
    return $seit > 0 && $seit <= $jetzt && $jetzt - $seit <= AWM_HAUS_FRIST;
}

/** Lage der Anwesenheit: 'da', 'weg' oder 'schweigt' (Zaehler nicht frisch, nie gesehen, Uhr zurueck, jemand "-" oder kein 0/1). */
function awm_haus_anwesenheit_lage(array $c, $jetzt)
{
    if (!awm_haus_frisch($c, 'anwesenheit', $jetzt)) { return 'schweigt'; }
    $w = isset($c['anwesenheit']['werte']['jemand']) ? (string) $c['anwesenheit']['werte']['jemand'] : '';
    return $w === '1' ? 'da' : ($w === '0' ? 'weg' : 'schweigt');
}

/**
 * Die Anwesenheit am Broker lesen (Haus-Sitzung mit Fenster, laengstens 32 s - deckt den 30-s-Takt des BLE-Scanners).
 * Gewartet wird auf den Zaehler nur, wenn die Quelle nicht mehr mindestens 45 s frisch ist; sonst endet das Fenster
 * 1 s nach dem SUBACK. Nur aus dem Minutenlauf (V2), nie im Webserver. Rueckgabe: 'da' | 'weg' | 'schweigt'.
 */
function awm_haus_anwesenheit_lesen()
{
    $c = awm_haus_quellen_lesen();
    $jetzt = time();
    $seit = isset($c['anwesenheit']['seit']) ? (int) $c['anwesenheit']['seit'] : 0;
    $warten = ($seit > 0 && $seit <= $jetzt && $jetzt - $seit <= AWM_HAUS_FRIST - 45)
        ? array() : array('haus/anwesenheit/zaehler');
    $r = awm_haus_sitzung(array(), array('haus/anwesenheit/jemand', 'haus/anwesenheit/zaehler'), $warten, 32);
    if ($r['lage'] === 'ok') {
        $c = awm_haus_merken($c, $r['werte'], $r['live'], time());
    }
    $c['sitzung'] = array('zeit' => time(), 'lage' => $r['lage']);
    awm_json_schreiben(awm_haus_quellen_datei(), $c, 0600);
    $lage = awm_haus_anwesenheit_lage($c, time());
    awm_log_if_changed('haus_anwesenheit', 'Anwesenheit (haus/anwesenheit) fuer die Vorabend-Ansage: ' . $lage
        . ($r['lage'] === 'ok' ? '' : ' (Sitzung am Broker: ' . $r['lage'] . ')'));
    return $lage;
}

/** Merker der V2 je Kalender und Tag: wartet_<n>_<JJJJMMTT> (Inhalt Startzeit), ankunft_<n>_<JJJJMMTT> (erstes "da"). */
function awm_v2_datei($art, $n)
{
    return awm_tmpdir() . '/' . ($art === 'ankunft' ? 'ankunft_' : 'wartet_') . (int) $n . '_' . date('Ymd');
}

/** Wann endet das Warten heute? 21:30, oder das Ende des eigenen 10-Minuten-Fensters, wenn es spaeter liegt. */
function awm_v2_grenze($when)
{
    $grenze = mktime(21, 30, 0);
    if (preg_match('/^(\d{1,2}):(\d{2})$/', (string) $when, $m)) {
        $grenze = max($grenze, mktime((int) $m[1], (int) $m[2], 0) + 600);
    }
    return $grenze;
}

/**
 * V2 (Entscheidung Abfuhrkalender 4, Entwurf 2.7, E15): darf die Vorabend-Ansage von Kalender $n JETZT sprechen?
 * true = sprechen (wie bisher: Merker setzen, sprechen). false = warten oder entfallen (dann setzt diese Funktion den
 * Tagesmerker selbst). Ablauf: Lage "da" ohne Warten -> sprechen; "schweigt" -> sprechen (Rueckfall auf das bisherige
 * Verhalten, die Quelle schweigt); "weg" -> Merker wartet_ (Startzeit), kein Tagesmerker. Solange er liegt (auch nach
 * dem Fenster): quittiert -> entfaellt ("Tonne steht schon draussen"); Grenze 21:30 erreicht -> entfaellt; "da" -> beim
 * ersten "da" Merker ankunft_, gesprochen wird, sobald jetzt >= Ankunft + 180 s und die Lage noch "da" ist; wieder
 * "weg" -> die Ankunft verfaellt. Die Ruhezeit beendet das Warten in awm_announce_check() (awm_v2_beenden()).
 */
function awm_v2_vorabend($n, $c, $when)
{
    $wart = awm_v2_datei('wartet', $n);
    $ank = awm_v2_datei('ankunft', $n);
    $flag = awm_datadir() . '/announced_' . (int) $n . '_' . date('Ymd');
    $name = is_array($c) && isset($c['name']) ? (string) $c['name'] : (string) $n;
    $wartet = is_file($wart);
    if ($wartet) {
        if (awm_ack_active()) {
            awm_v2_entfaellt($n, $flag, 'Vorabend-Ansage entfallen (' . $name . '): die Tonne steht schon draussen (quittiert).');
            return false;
        }
        if (time() >= awm_v2_grenze($when)) {
            awm_v2_entfaellt($n, $flag, 'Vorabend-Ansage entfallen (' . $name . '): bis ' . date('H:i', awm_v2_grenze($when))
                . ' niemand zu Hause (haus/anwesenheit).');
            return false;
        }
    }
    $lage = awm_haus_anwesenheit_lesen();
    if ($lage === 'schweigt') {
        if ($wartet) {
            awm_log('Vorabend-Ansage (' . $name . '): die Quelle haus/anwesenheit schweigt - es gilt das bisherige Verhalten, '
                  . 'die Ansage kommt jetzt.');
        }
        return true;
    }
    if ($lage === 'da') {
        if (!$wartet) { return true; }
        $an = is_file($ank) ? (int) @file_get_contents($ank) : 0;
        if ($an <= 0 || $an > time()) {
            @file_put_contents($ank, (string) time());
            awm_log('Vorabend-Ansage (' . $name . '): jemand ist angekommen - die Ansage kommt in drei Minuten.');
            return false;
        }
        return time() >= $an + 180;
    }
    // weg
    if (is_file($ank)) { @unlink($ank); }
    if (!$wartet) {
        if (@file_put_contents($wart, (string) time()) === false) {
            /* fail open: laesst sich der Merker nicht schreiben, spricht die Ansage wie bisher - sonst entfiele sie still. */
            awm_log_if_changed('v2_merker', 'Vorabend-Ansage: der Merker ' . $wart . ' liess sich nicht schreiben - '
                . 'die Ansage kommt wie ohne Anwesenheit (' . date('Y-m-d H') . ' Uhr).');
            return true;
        }
        awm_log('Vorabend-Ansage wartet (' . $name . '): niemand zu Hause (haus/anwesenheit) - laengstens bis '
              . date('H:i', awm_v2_grenze($when)) . '.');
    }
    return false;
}

/** Eine wartende Vorabend-Ansage entfaellt: Merker weg, Tagesmerker gesetzt (keine Ansage mehr an diesem Abend). */
function awm_v2_entfaellt($n, $flag, $zeile)
{
    @unlink(awm_v2_datei('wartet', $n));
    @unlink(awm_v2_datei('ankunft', $n));
    meld_merker_schreiben($flag, '1');
    awm_log($zeile);
}

/** Alle wartenden Vorabend-Ansagen von heute beenden (Ruhezeit). */
function awm_v2_beenden($grund)
{
    foreach (glob(awm_tmpdir() . '/wartet_*_' . date('Ymd')) ?: array() as $f) {
        if (!preg_match('/wartet_(\d+)_\d{8}$/', $f, $m)) { continue; }
        awm_v2_entfaellt((int) $m[1], awm_datadir() . '/announced_' . (int) $m[1] . '_' . date('Ymd'),
            'Vorabend-Ansage entfallen (Kalender ' . (int) $m[1] . '): ' . $grund . '.');
    }
}

/**
 * Zeilen "Haus-Themen" im Reiter Test (Entwurf 2.4/2.7): Anbieter und Anwesenheit, je array(lage, Text) mit lage 'ok'
 * (gruen), 'fehl' (rot) oder 'hinweis' (grau: aus, oder die Quelle schweigt). Liest nur die Merker - keine Sitzung im
 * Webserver, keine Wartezeit in einer HTTP-Antwort.
 */
function awm_haus_testzeilen(array $cfg)
{
    $z = array();
    $uhr = function ($t) { return $t > 0 ? date('d.m.Y H:i', (int) $t) : '-'; };
    if (empty($cfg['haus_abfuhr_ein'])) {
        $z[] = array('hinweis', awm_t('HAUS.T_ANB_AUS'));
    } elseif (empty($cfg['mqtt_enabled'])) {
        $z[] = array('hinweis', awm_t('HAUS.T_ANB_MQTT_AUS'));
    } else {
        $si = is_file(awm_haus_sitzung_datei()) ? json_decode((string) @file_get_contents(awm_haus_sitzung_datei()), true) : null;
        $me = is_file(awm_haus_merker_datei()) ? json_decode((string) @file_get_contents(awm_haus_merker_datei()), true) : null;
        $w = (is_array($me) && isset($me['werte']) && is_array($me['werte'])) ? $me['werte'] : array();
        $werte = sprintf(awm_t('HAUS.T_WERTE'),
            isset($w['haus/abfuhr/heute']) ? $w['haus/abfuhr/heute'] : '-',
            isset($w['haus/abfuhr/morgen']) ? $w['haus/abfuhr/morgen'] : '-',
            isset($w['haus/abfuhr/quittiert']) ? $w['haus/abfuhr/quittiert'] : '-',
            isset($w['haus/abfuhr/tage']) ? $w['haus/abfuhr/tage'] : '-');
        if (!is_array($si)) {
            $z[] = array('hinweis', awm_t('HAUS.T_ANB_NOCH_NICHT'));
        } elseif ((string) $si['lage'] === 'ok') {
            $z[] = array('ok', sprintf(awm_t('HAUS.T_ANB_OK'), $uhr(isset($me['zeit']) ? $me['zeit'] : 0), $werte));
        } else {
            $z[] = array('fehl', sprintf(awm_t('HAUS.T_ANB_FEHL'), (string) $si['lage'], $uhr(isset($si['zeit']) ? $si['zeit'] : 0)));
        }
    }
    if (empty($cfg['anwesenheit_ein'])) {
        $z[] = array('hinweis', awm_t('HAUS.T_ANW_AUS'));
    } else {
        $c = awm_haus_quellen_lesen();
        $lage = awm_haus_anwesenheit_lage($c, time());
        $seit = isset($c['anwesenheit']['seit']) ? (int) $c['anwesenheit']['seit'] : 0;
        if ($lage === 'da') {
            $z[] = array('ok', awm_t('HAUS.T_ANW_DA'));
        } elseif ($lage === 'weg') {
            $z[] = array('ok', awm_t('HAUS.T_ANW_WEG'));
        } elseif ($seit > 0) {
            $z[] = array('hinweis', sprintf(awm_t('HAUS.T_ANW_SCHWEIGT'), max(0, time() - $seit)));
        } else {
            $z[] = array('hinweis', awm_t('HAUS.T_ANW_NIE'));
        }
    }
    foreach (glob(awm_tmpdir() . '/wartet_*_' . date('Ymd')) ?: array() as $f) {
        if (!preg_match('/wartet_(\d+)_\d{8}$/', $f, $m)) { continue; }
        $z[] = array('hinweis', sprintf(awm_t('HAUS.T_WARTET'), (int) $m[1], date('H:i', (int) @file_get_contents($f))));
    }
    return $z;
}

/**
 * Gruppe 18 (1.4.26; N7, E11): die LESENDEN Ansichten des Endpunkts an EINER Stelle - awm.php ruft sie nach der Sperre
 * (endpunkt_ein) und dem Tokenteil, die Oberflaeche (index.php ?ansicht=, hinter der LoxBerry-Anmeldung, unabhaengig vom
 * Schalter) ebenso. Ausgabe byte-gleich wie bis 1.4.25 in awm.php. $art: zeile | debug | json | text | ics.
 * $refresh: der erzwungene Abruf (nur awm.php mit Token), $refresh_gewuenscht: ?refresh stand in der Anfrage.
 */
function awm_ansicht($art, $cal, $refresh = false, $refresh_gewuenscht = false)
{
    $cal = max(1, min(AWM_MAX_KALENDER, (int) $cal));
    if ($art === 'ics') {
        $f = awm_icsfile($cal);
        if (!is_file($f)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Kein Kalender gespeichert.\n";
            return;
        }
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="abfuhrkalender_' . (int) $cal . '.ics"');
        readfile($f);
        return;
    }
    if ($art === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        list($fok, $fq) = awm_fetch($refresh, $cal);
        $st = awm_state($refresh, $cal);
        $st = array_merge($st, awm_meldeflags($st, $cal));
        if ($fq === 'gebremst') {
            $st['refresh'] = 'GEBREMST';
            $st['refresh_warte'] = awm_sofortabruf_warte($cal);
        }
        $st['werte'] = awm_werte($st, $cal);
        $st['text'] = array(
            'morgen' => awm_text_morgen($st),
            'heute' => awm_text_heute($st),
            'naechste' => awm_text_naechste($st),
        );
        $js = json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($js === false) {
            http_response_code(500);
            echo json_encode(array('ok' => 0, 'fehler' => json_last_error_msg()));
            awm_log('JSON-Ausgabe fehlgeschlagen: ' . json_last_error_msg());
            return;
        }
        echo $js;
        return;
    }
    header('Content-Type: text/plain; charset=utf-8');
    if ($art === 'text') {
        awm_fetch(false, $cal);
        $st = awm_state(false, $cal);
        echo awm_text_morgen($st) . "\n";
        echo awm_text_heute($st) . "\n";
        echo awm_text_naechste($st) . "\n";
        echo ($st['hinweis'] !== '' ? $st['hinweis'] : '-') . "\n";
        return;
    }
    list($ok, $quelle) = awm_fetch($refresh, $cal);
    $st = awm_state($refresh, $cal);
    $bremse = ($quelle === 'gebremst')
        ? 'HINWEIS: ?refresh=1 gebremst - hoechstens ein Sofortabruf je ' . AWM_SOFORT_ABSTAND
          . ' s und Kalender, naechster in ' . awm_sofortabruf_warte($cal) . ' s. Es gilt der gespeicherte Stand.'
        : '';
    if ($art === 'debug') {
        $c = awm_cal($cal);
        $icst = is_file(awm_icsfile($cal)) ? date('Y-m-d H:i', filemtime(awm_icsfile($cal))) . ', ' . filesize(awm_icsfile($cal)) . ' B' : 'keiner';
        echo 'DEBUG  Kalender ' . $cal . ' (' . ($c ? $c['name'] : '-') . ')  Quelle: ' . $quelle . '  Ereignisse: ' . $st['ereignisse'] . '  Datei: ' . $icst . "\n";
        if ($refresh_gewuenscht && !$refresh) {
            echo "HINWEIS: ?refresh=1 verlangt das Aktionstoken - es wurde der gespeicherte Stand benutzt.\n";
        }
        if ($bremse !== '') { echo $bremse . "\n"; $bremse = ''; }
        if (!$st['abruf_ok'] && $st['abruf_grund'] !== '') {
            echo 'ABRUF-FEHLER: ' . $st['abruf_grund'] . "\n";
        }
        if ($st['hinweis'] !== '') {
            echo 'HINWEIS: ' . $st['hinweis'] . "\n";
        }
        if ($st['warnung']) {
            echo "WARNUNG: Kalender liefert in weniger als 30 Tagen keine Termine mehr - Jahres-Erneuerung laeuft automatisch, sonst neuen iCal-Link eintragen!\n";
        }
        if (!empty($st['luecken'])) {
            echo "ERSATZLOS GESTRICHENE TERMINE (der Entsorger nennt keinen Ersatz):\n";
            foreach ($st['luecken'] as $l) {
                echo '  ' . substr($l['datum'], 6, 2) . '.' . substr($l['datum'], 4, 2) . '.' . substr($l['datum'], 0, 4)
                   . '  ' . implode('+', $l['tonnen']) . '  (' . $l['titel'] . ")\n";
            }
        }
        echo "Abholtermine im Vorschau-Fenster:\n";
        foreach ($st['termine'] as $t) {
            echo $t[0] . '  ' . $t[1] . "\n";
        }
        echo "\n";
    }
    echo awm_zeile(awm_werte($st, $cal)) . "\n";
    if ($bremse !== '') { echo $bremse . "\n"; }
}

/** Ergebnis einer Aktion: ok, Grund (ASCII, fuer die Quittung der Befehlsbruecke), HTTP-Status und Antwort. */
function awm_aktion_ergebnis($ok, $grund, $http, $antwort)
{
    return array('ok' => (bool) $ok, 'grund' => (string) $grund, 'http' => (int) $http, 'antwort' => (string) $antwort);
}

/**
 * Die vier ausloesenden Aktionen - EINE Stelle fuer den HTTP-Endpunkt (awm.php, Quelle 'http') und die
 * Befehlsbruecke (bin/befehle_zuordnung.php, Quelle 'mqtt'). Bauvorschrift Gruppe 1, Nachtrag 19.10.2026; Entwurf ab
 * Abschnitt 3: "damit HTTP und Bruecke dieselbe Pruefung nehmen - keine zweite Logik".
 *
 *   say    Ansage sofort (Zonen des Kalenders), ohne Termin der Testsatz
 *   ptest  Test-Pushnachricht: Merker PTEST fuer 5 Minuten, sofort ueber MQTT gemeldet (alle Kalender)
 *   ack    Quittierung "Tonne steht draussen" (bis Mitternacht; am Vorabend bis zum Abholmorgen) - alle Kalender
 *   renew  Jahres-Erneuerung des Kalender-Links; hoechstens einmal je Stunde und Kalender (Merker VOR dem Versuch,
 *          damit auch ein Fehlschlag zaehlt; laesst er sich nicht schreiben, wird nicht erneuert)
 *
 * Bis 1.4.24 standen die vier Zweige in awm.php. Code, Statuscode und Antwortzeilen des HTTP-Wegs sind unveraendert
 * (Wirkungstest Quelle gegen Bau); die Token-Pruefung bleibt im Endpunkt - auf dem MQTT-Weg ersetzt sie der Haken
 * "Befehle ueber MQTT annehmen" (Entwurf gemeinsam E13). Nur der Protokollsatz der Test-Pushnachricht nennt bei
 * Quelle 'mqtt' den sofortigen Versand statt des 300-s-Takts. Rueckgabe: awm_aktion_ergebnis().
 */
function awm_aktion($aktion, $cal = 1, $quelle = 'http')
{
    $cal = max(1, min(AWM_MAX_KALENDER, (int) $cal));
    if ($aktion === 'say') {
        awm_fetch(false, $cal);
        $c = awm_cal($cal);
        $text = awm_announce_text(null, $cal);
        if ($text === '') {
            $text = awm_t_oder('TEXT.ANSAGE_TEST',
                'Hallo! Dies ist eine Testansage des Abfuhrkalenders. Morgen wird keine Tonne abgeholt.');
        }
        /* Nr. 36 b, Stufe 2: gesprochen ueber die gemeinsame Sprachausgabe; die Antwort bleibt in der Form bis
         * 1.4.20. Vom Ansagetext nur seine Laenge; beim Original-Audioserver ist der Text die Antwort (Loxone Config
         * spricht ihn ueber den Textgenerator). */
        $r = awm_say($text, $c ? $c['zonen'] : '');
        $ok = $r['stand'] === 1;
        $antwort = ($r['art'] === 'audioserver')
            ? 'SAY;OK=' . ($ok ? 1 : 0) . ";TEXT=$text\n"
            : 'SAY;OK=' . ($ok ? 1 : 0) . ';TEXTLAENGE=' . ansage_zeichen($text) . "\n";
        return awm_aktion_ergebnis($ok, $ok ? '' : ($r['kennung'] !== '' ? $r['kennung'] : 'NICHT_GESPROCHEN'),
                                   200, $antwort);
    }
    if ($aktion === 'ptest') {
        /* C6: das Schreiben auswerten. Bis 1.4.14 antwortete dieser Zweig "PTEST;OK=1" auch bei
         * schreibgeschuetztem Zwischenspeicher, und die Zeile fuer Loxone zeigte danach PTEST=0 (gemessen, WSL). */
        if (@file_put_contents(awm_tmpdir() . '/ptest', '1') !== 1) {
            awm_log('Test-Pushnachricht NICHT gesetzt: der Merker ' . awm_tmpdir()
                  . '/ptest liess sich nicht schreiben.');
            return awm_aktion_ergebnis(false, 'SCHREIBEN', 500, "PTEST;OK=0;ERR=SCHREIBEN\n");
        }
        awm_log($quelle === 'mqtt'
            ? 'Test-Pushnachricht ueber MQTT angefordert (PTEST=1 fuer 5 Minuten, sofort gesendet)'
            : 'Test-Pushnachricht angefordert (PTEST=1 fuer 5 Minuten; Loxone fragt im 300-s-Takt ab)');
        /* Sofort melden, statt bis zu einer Minute auf den Cron zu warten. Ueber HTTP holt sich der Miniserver den
         * Merker beim naechsten Abruf; ueber MQTT muss ihn das Plugin schicken - und ein Test, der erst eine Minute
         * spaeter wirkt, sieht aus wie ein Test, der nicht wirkt. Ueber alle Kalender, weil der Merker fuer alle
         * gilt. */
        foreach (array_keys(awm_cals()) as $n) {
            awm_mqtt_publish(null, $n);
        }
        return awm_aktion_ergebnis(true, '', 200, "PTEST;OK=1;DAUER=300\nHinweis: Loxone pollt alle 300 s - die "
            . "Push-Nachricht kommt innerhalb von 5 Minuten,\nsofern der Test-Benachrichtigungsbaustein laut "
            . "Anleitung (Schritt 6) verdrahtet ist.\n");
    }
    if ($aktion === 'ack') {
        /* Welle Bild 18 (1.4.24; Entwurf Welle 18 ab, E10): awm_ack_setzen() sagt, bis wann die Quittierung gilt. */
        $bis = awm_ack_setzen();
        if ($bis === false) {                 // C6: fail closed
            return awm_aktion_ergebnis(false, 'SCHREIBEN', 500, "ACK;OK=0;ERR=SCHREIBEN\n");
        }
        foreach (array_keys(awm_cals()) as $n) {
            awm_mqtt_publish(null, $n);
        }
        return awm_aktion_ergebnis(true, '', 200,
            'ACK;OK=1;BIS=' . ($bis === 'abholmorgen' ? 'Abholmorgen' : 'Mitternacht') . "\n");
    }
    if ($aktion === 'fetch') {
        list($fok, $fquelle) = awm_fetch(true, $cal);
        if ($fquelle === 'gebremst') {
            $w = awm_sofortabruf_warte($cal);
            return awm_aktion_ergebnis(false, 'GEBREMST (noch ' . $w . ' s)', 429,
                'FETCH;OK=0;ERR=GEBREMST;WARTE=' . $w . "\n");
        }
        awm_gelb_anstossen($cal);
        $st = awm_state(true, $cal);
        foreach (array_keys(awm_cals()) as $n) {
            awm_mqtt_publish(null, $n);
        }
        $ok = $fok && !empty($st['abruf_ok']);
        return awm_aktion_ergebnis($ok, $ok ? '' : 'ABRUF_GESCHEITERT', 200,
            'FETCH;OK=' . ($ok ? 1 : 0) . ';QUELLE=' . $fquelle . "\n");
    }
    if ($aktion === 'renew') {
        /* C5: hoechstens einmal je Stunde und Kalender. Bis 1.4.14 hatte ?renew=1 weder Tagesmerker noch
         * Mindestabstand - jeder Aufruf ging mit bis zu 25 s je Kandidat ins Netz. */
        $merk = awm_tmpdir() . '/renew_hand_' . (int) $cal;
        clearstatcache(true, $merk);
        $warte = is_file($merk) ? filemtime($merk) + AWM_RENEW_ABSTAND - time() : 0;
        if ($warte > 0) {
            awm_log_if_changed('renew_gebremst_' . (int) $cal, 'Jahres-Erneuerung von Hand fuer Kalender '
                . (int) $cal . ' gebremst - hoechstens einmal je Stunde (' . date('Y-m-d H') . ' Uhr).');
            return awm_aktion_ergebnis(false, 'GEBREMST (noch ' . min(AWM_RENEW_ABSTAND, $warte) . ' s)', 429,
                'RENEW;OK=0;ERR=GEBREMST;WARTE=' . min(AWM_RENEW_ABSTAND, $warte) . "\n"
                . "Die Jahres-Erneuerung von Hand ist hoechstens einmal je Stunde erlaubt.\n");
        }
        if (@file_put_contents($merk, (string) time()) === false) {
            return awm_aktion_ergebnis(false, 'SCHREIBEN', 500, "RENEW;OK=0;ERR=SCHREIBEN\n");
        }
        $wartet = '';
        $ok = awm_renew($cal, $wartet);
        /* 1.4.31 (AW-1): "fehlgeschlagen" waere hier falsch - der Kalender ist da, er wartet nur. */
        if (!$ok && $wartet !== '') {
            return awm_aktion_ergebnis(false, 'WARTET', 200, 'RENEW;OK=0;ERR=WARTET;BIS=' . $wartet . "\n"
                . 'Neuer Kalender gefunden, seine Termine gelten schon; der Link wird nach dem letzten Termin ' . $wartet . " umgestellt.\n");
        }
        $rs = awm_renew_stand($cal);
        $rc = awm_cal($cal);
        if ($rc === null || $rs['adresse'] !== awm_adresse_kennung($rc['url'])) { $rs['grund'] = ''; }
        $rn = $rc !== null && ($rc['url'] === '' || awm_awb_bir_adresse($rc['url']) !== null);
        return awm_aktion_ergebnis($ok, $ok ? '' : 'ERNEUERUNG_GESCHEITERT', 200, 'RENEW;OK=' . ($ok ? 1 : 0) . "\n"
            . ($ok ? 'Neuer Link gespeichert.' : ($rn ? awm_t('MELD.RENEW_NICHTS') : 'Erneuerung fehlgeschlagen'
                . ($rs['grund'] !== '' ? ': ' . awm_t('MELD.RENEW_G_' . $rs['grund']) : ' - Details im Protokoll.'))) . "\n");
    }
    return awm_aktion_ergebnis(false, 'UNBEKANNT', 400, '');
}

/**
 * Eine Aktion fuer Kalender 2 bis 4 ueber die Befehlsbruecke (Themen <praefix>/befehl/<n>/ansage und .../erneuern,
 * Bauvorschrift Nachtrag 19.10.2026: die Bruecke abonniert nur das Grundpraefix; ansage und erneuern gelten je
 * Kalender). Ein Kalender, den es nicht gibt, wird abgelehnt - der HTTP-Weg klemmt ?cal= stattdessen, das bleibt.
 */
function awm_aktion_kalender($aktion, $kal)
{
    $n = (int) $kal;
    if ($n < 2 || $n > AWM_MAX_KALENDER || awm_cal($n) === null) {
        return awm_aktion_ergebnis(false, 'KALENDER_FEHLT', 404, '');
    }
    return awm_aktion($aktion, $n, 'mqtt');
}

/**
 * Die Einstellungen fuer die Befehlsbruecke (Zuordnung 'einstellungen', Entwurf gemeinsam 2.5): Praefix aus der
 * EINEN Themenfunktion (Grundpraefix, Kalender 1), annehmen = Haken "Befehle ueber MQTT annehmen" UND MQTT an,
 * kein eingreifender Befehl (die Linie hat keinen zweiten Haken).
 */
function awm_befehle_einstellungen()
{
    $cfg = awm_config();
    $mqtt = !empty($cfg['mqtt_enabled']);
    return array('praefix' => awm_mqtt_basis($cfg), 'annehmen' => !empty($cfg['befehle_mqtt_ein']) && $mqtt,
                 'eingreifend' => false, 'mqtt_ein' => $mqtt);
}

/** Wo liegt bin/befehlsbruecke.php? Installiert unter bin/plugins/<ordner>, sonst neben dem Arbeitsordner. */
function awm_bruecke_datei()
{
    $p = awm_paths();
    $kand = array();
    if ($p['lbhome'] !== '') { $kand[] = $p['lbhome'] . '/bin/plugins/' . $p['plugin'] . '/befehlsbruecke.php'; }
    $kand[] = dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    foreach ($kand as $k) {
        if (is_file($k)) { return $k; }
    }
    return '';
}

/** Die Befehlsbruecke als Bibliothek laden (BB_NUR_LADEN: kein Hauptteil). Rueckgabe true, wenn sie da ist. */
function awm_bruecke_laden()
{
    if (function_exists('bb_waechter')) { return true; }
    $f = awm_bruecke_datei();
    if ($f === '') { return false; }
    if (!defined('BB_NUR_LADEN')) { define('BB_NUR_LADEN', true); }
    require_once $f;
    return function_exists('bb_waechter');
}

/**
 * Waechter der Befehlsbruecke im Minutentakt (cron.php; Bauvorschrift Nachtrag 19.10.2026: "Linien mit
 * PHP-Minutentakt rufen bb_waechter()"). Startet, haelt an, misst zustand.json (nicht die PID), sendet
 * <praefix>/status/befehle. Ohne Bruecke (Archiv, Arbeitsordner) geschieht nichts. Rueckgabe array(status, text).
 */
function awm_bruecke_waechter()
{
    if (!awm_bruecke_laden()) { return array(null, 'keine Befehlsbruecke'); }
    return bb_waechter();
}

/**
 * Die Bruecke sofort starten (Reiter MQTT, nach dem Einschalten von "Befehle ueber MQTT annehmen"):
 * befehlsbruecke.sh start - startet nur, wenn sie laufen soll (--soll), nie als root, nie waehrend eines Updates, nie
 * zweimal (Sperre und argumentweise Probe im Startskript). Warum hier und nicht nur im Waechter: der Waechter startet
 * nach einem Start hoechstens alle 600 s neu (Stammfassung, Neustart-Bremse) - wer den Haken aus- und gleich wieder
 * einschaltet, haette bis zu 10 Minuten keine Bruecke (Pruefstand A6). Rueckgabe array(rc, Ausgabe).
 */
function awm_bruecke_starten()
{
    if (!awm_bruecke_laden()) { return array(1, awm_t('BEFEHL.P_FEHLT')); }
    $p = bb_pfade();
    if (!$p) { return array(1, 'keine LoxBerry-Installation erkannt'); }
    return bb_sh($p, 'start');
}

/** Die Befehlsliste der Bruecke (bb_liste(): EINE Quelle fuer Reiter und Vorlage) oder null. */
function awm_befehle_liste()
{
    if (!awm_bruecke_laden()) { return null; }
    list($z) = bb_zuordnung_laden();
    if ($z === null) { return null; }
    list($f) = bb_zuordnung_pruefen($z);
    if ($f) { return null; }
    return bb_liste($z, bb_einstellungen($z));
}

/** Vorlage "<Plugin> MQTT-Befehle" (bb_vorlage(), Entwurf gemeinsam E3): eigener Ausgang an den UDP-Eingang des
 *  Gateways. Rueckgabe array(name, inhalt) oder null. */
function awm_befehle_vorlage()
{
    $l = awm_befehle_liste();
    if ($l === null) { return null; }
    $port = awm_mqtt_udpport();
    return array('VQ_awm_mqtt.xml', bb_vorlage($l, preg_replace('/:\d+\z/', '', awm_host()), $port > 0 ? $port : 11884));
}

/**
 * Zeile "Befehlsbruecke" im Reiter Test (Entwurf gemeinsam 2.11): Rueckgabe array('ok'|'fehl'|'hinweis', Text).
 * Gemessen wird das Erzeugnis (zustand.json: ts, abo, Zaehler) und ob ein Dienst argumentweise laeuft - wie der
 * Waechter, nicht die PID.
 */
function awm_pruef_bruecke()
{
    if (!awm_bruecke_laden()) { return array('fehl', awm_t('BEFEHL.P_FEHLT')); }
    list($z, $fehler) = bb_zuordnung_laden();
    if ($z === null) { return array('fehl', sprintf(awm_t('BEFEHL.P_DEFEKT'), $fehler)); }
    list($f) = bb_zuordnung_pruefen($z);
    if ($f) { return array('fehl', sprintf(awm_t('BEFEHL.P_DEFEKT'), $f[0])); }
    $cfg = awm_config();
    if (empty($cfg['befehle_mqtt_ein'])) { return array('hinweis', awm_t('BEFEHL.P_AUS')); }
    if (empty($cfg['mqtt_enabled'])) { return array('hinweis', awm_t('BEFEHL.P_MQTT_AUS')); }
    $zu = bb_zustand_lesen();
    $laeuft = (bool) bb_dienste();
    $alter = ($zu && isset($zu['ts'])) ? time() - (int) $zu['ts'] : null;
    if (!$laeuft) { return array('fehl', awm_t('BEFEHL.P_STEHT')); }
    if ($alter === null || $alter > BB_WACHE_GRENZE) {
        return array('fehl', sprintf(awm_t('BEFEHL.P_HAENGT'), (int) $alter));
    }
    if (empty($zu['abo'])) {
        return array('fehl', sprintf(awm_t('BEFEHL.P_OHNE_ABO'), isset($zu['fehler']) ? (string) $zu['fehler'] : ''));
    }
    $zl = isset($zu['zaehler']) && is_array($zu['zaehler']) ? $zu['zaehler'] : array();
    $t = sprintf(awm_t('BEFEHL.P_LAEUFT'), date('d.m.Y H:i', isset($zu['start']) ? (int) $zu['start'] : time()),
                 isset($zl['angenommen']) ? (int) $zl['angenommen'] : 0,
                 isset($zl['abgelehnt']) ? (int) $zl['abgelehnt'] : 0,
                 isset($zl['verworfen']) ? (int) $zl['verworfen'] : 0);
    if (!empty($zu['letzter']) && is_array($zu['letzter'])) {
        $t .= ' ' . sprintf(awm_t('BEFEHL.P_LETZTER'), (string) $zu['letzter']['name'],
                            (string) $zu['letzter']['ergebnis'], max(0, time() - (int) $zu['letzter']['zeit']));
    }
    if (!empty($zl['verworfen'])) { $t .= ' ' . awm_t('BEFEHL.P_VERWORFEN'); }
    return array('ok', $t);
}

/** Die Zeilen von "befehlsbruecke.php --pruefen" (bb_pruefen()) fuer den Reiter Test; leer ohne Bruecke. */
function awm_bruecke_pruefzeilen()
{
    if (!awm_bruecke_laden()) { return array(); }
    ob_start();
    bb_pruefen();
    $aus = (string) ob_get_clean();
    return array_values(array_filter(explode("\n", $aus), 'strlen'));
}

/**
 * Die Fassung des LoxBerry-MQTT-Gateways - 0 heisst "nicht feststellbar".
 *
 * Sie steht als Mqtt.Gatewayversion in config/system/general.json (ab Werk
 * 1) und entscheidet, was der Anwender eintragen muss: unter V1 jedes Thema
 * von Hand auf der Abo-Seite, ab V2 erscheint die Themengruppe von selbst in
 * den Subscriptions.
 *
 * Die Datei wird hier eigens gelesen, obwohl andere Stellen sie auch lesen.
 * Das ist Absicht: dieser Baustein passt damit in jedes Plugin, unabhaengig
 * davon, wie es seinen MQTT-Zustand ermittelt - und er geht nicht kaputt,
 * wenn jemand jene Funktion umbaut.
 */
function awm_gateway_fassung()
{
    $home = awm_paths()['lbhome'];                 // Gruppe 18 (1.4.26; A16): leer = keine Wurzel
    if (!$home && defined('LBHOMEDIR')) {
        $home = LBHOMEDIR;
    }
    if (!$home || !is_dir($home)) {
        return 0;
    }
    $d = @json_decode((string) @file_get_contents(
        $home . '/config/system/general.json'), true);
    if (!is_array($d)) {
        return 0;
    }
    foreach (array('Mqtt', 'mqtt') as $ab) {
        if (!isset($d[$ab]) || !is_array($d[$ab])) {
            continue;
        }
        foreach (array('Gatewayversion', 'gatewayversion') as $sl) {
            if (isset($d[$ab][$sl]) && (string) $d[$ab][$sl] !== '') {
                return (int) $d[$ab][$sl];
            }
        }
    }
    return 0;
}

/**
 * Der Hinweis zum MQTT-Abo - in der Fassung, die zum GATEWAY passt.
 *
 * Bis hierher stand an der Ausgabestelle unbedingt "Ohne diesen Eintrag
 * kommt am Miniserver nichts an". Das gilt fuer Gateway V1; ab V2 schickte
 * der Satz jeden Anwender zu einem Eingabeplatz, den es nicht mehr gibt.
 *
 * Drei Ausgaenge: ist die Fassung nicht feststellbar, werden BEIDE Faelle
 * genannt statt einer behauptet.
 */
function awm_abo_text()
{
    $f = awm_gateway_fassung();
    if ($f <= 0) {
        return awm_t('MQTT.ABO_UNBEKANNT');
    }
    $gemessen = ' <span class="sm-mono">'
              . sprintf(awm_t('MQTT.ABO_GEMESSEN'), $f) . '</span>';
    if ($f >= 2) {
        return awm_t('MQTT.ABO_V2') . $gemessen;
    }
    /* M8: unter V1 traegt das Plugin sein Abo selbst (mqtt_subscriptions.cfg).
     * Nur wenn die Datei das eingestellte Praefix NICHT traegt, bleibt es
     * beim Rat, das Abo von Hand einzutragen. */
    $cfg = awm_config();
    list(, $da) = awm_abo_datei(awm_mqtt_basis($cfg));
    return awm_t($da ? 'MQTT.ABO_MITGELIEFERT' : 'MQTT.T_ABO_WARN') . $gemessen;
}


/**
 * Den ganzen Konfigurationsstand ablegen - und sagen, ob es geklappt hat.
 *
 * Bisher schrieb diese Linie mitten in index.php. Das Zurueckspielen einer
 * Sicherung braucht aber EINE Stelle, sonst steht die Pruefung "hat es
 * geklappt?" an vier Orten verschieden da.
 *
 * Der Schreibweg ist der, den die Linie ohnehin benutzt - hier wird kein
 * Verhalten geaendert, nur ein vorhandenes zusammengefasst.
 */
function awm_config_speichern($cfg)
{
    $p = awm_paths();
    if (json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                          | JSON_UNESCAPED_SLASHES) === false) {
        return false;   /* ungueltiges UTF-8 - lieber gar nicht schreiben
                           als eine halbe Datei hinterlassen */
    }
    if (!is_dir(dirname($p['config']))) {
        @mkdir(dirname($p['config']), 0775, true);
    }
    /* DERSELBE Schreibweg wie in der Oberflaeche: unteilbar (Nebendatei und
     * rename), unter der Sperre, mit Zweitschrift.
     *
     * Bis 1.4.6 stand hier ein geradeaus geschriebenes file_put_contents -
     * ohne Sperre, ohne Nebendatei, ohne Sicherungskopie -, und der
     * Kommentar darueber behauptete, es sei "der Weg, den die Linie ohnehin
     * benutzt". Genau diesen Weg nimmt das Zurueckspielen einer Sicherung.
     * Ein Abbruch mitten im Schreiben hinterliess eine zerrissene awm.json,
     * und awm_config() erkennt die nicht als kaputt (sie enthaelt ja
     * Anfuehrungszeichen) - das Plugin verhielt sich danach wie
     * unkonfiguriert. */
    $sperre = awm_sperre('config', 10);            // C9: blockierend, bis 10 s
    if ($sperre === false) {
        awm_log('Konfiguration nicht geschrieben: ein anderer Vorgang haelt die Sperre.');
        return false;
    }
    $ok = awm_json_schreiben($p['config'], $cfg, 0600, true);
    if ($ok) {
        awm_datei_kopieren($p['config'], $p['backup'], 0600);       // Gruppe 18 (1.4.26; A13)
    }
    awm_sperre_frei($sperre);
    return $ok;
}


/**
 * Laeuft gerade eine Aktualisierung? Dieselbe Regel wie im Minutenlauf
 * (cron.php, M10): die Marke data/plugins/<ordner>.upgrade_laeuft gilt eine
 * Stunde ab ihrem Zeitstempel. Ohne Wurzel: nein (dann schreibt ohnehin
 * niemand in die Anlage).
 */
function awm_upgrade_laeuft()
{
    $p = awm_paths();
    if ($p['lbhome'] === '') {
        return false;
    }
    $m = $p['lbhome'] . '/data/plugins/' . $p['plugin'] . '.upgrade_laeuft';
    clearstatcache(true, $m);
    return is_file($m) && time() - (int) @filemtime($m) < 3600;
}

/** Leere Objekte des Rohtextes ($o, json_decode ohne true) im Feld $a wieder als Objekt fuehren (11.11.2026),
 *  damit json_encode() sie als {} und nicht als [] schreibt - oben wie verschachtelt, auch unter fremden
 *  Schluesseln. Nur fuer awm_config_vervollstaendigen(); das Speichern im Formular bleibt, wie es ist.
 *  Bauart Bewaesserung 0.9.56 (bw_json_leere_objekte()). */
function awm_json_leere_objekte($a, $o)
{
    if (!is_array($a)) { return $a; }
    if (is_object($o)) {
        if (!get_object_vars($o) && $a === array()) { return new stdClass(); }
        foreach ($a as $k => $v) {
            $ks = (string) $k;
            if (is_array($v) && property_exists($o, $ks)) { $a[$k] = awm_json_leere_objekte($v, $o->$ks); }
        }
    } elseif (is_array($o)) {
        foreach ($a as $k => $v) {
            if (is_array($v) && array_key_exists($k, $o)) { $a[$k] = awm_json_leere_objekte($v, $o[$k]); }
        }
    }
    return $a;
}

/**
 * Konfiguration vervollstaendigen (seit 1.4.35, Regeln/05 "Die Konfiguration
 * wird vervollstaendigt, nicht nur ergaenzt"; Bauform Docker NG 1.3.7).
 *
 * Bis 1.4.34 ergaenzte awm_config() fehlende Schluessel bei jedem Lesen nur
 * im Speicher; in awm.json kamen sie erst mit dem naechsten Speichern in der
 * Oberflaeche. Aufgerufen vom Minutenlauf (cron.php) vor dem ersten Lesen
 * der Konfiguration; weil nur bei FEHLENDEN Schluesseln geschrieben wird,
 * bleibt es bei einem Schreibvorgang.
 *
 * - Nur mit Wurzel (nicht im Archivmodus), nicht waehrend einer
 *   Aktualisierung, und nur wenn awm.json ein Objekt ist und ein gueltiges
 *   Aktionstoken traegt (awm_token_gueltig()). Eine fehlende, leere, kaputte
 *   oder nur aus der Zweitschrift lesbare Datei ist Sache der Selbstheilung
 *   bzw. der Oberflaeche.
 * - Gelesen und geschrieben wird unter der Sperre 'config' - sonst koennte
 *   ein Speichern der Oberflaeche zwischen Lesen und Schreiben verloren gehen.
 * - Geschrieben werden die WERTE AUS DER DATEI, nicht die von awm_config()
 *   aufbereiteten (keine Migration, keine Teilvorgaben, kein Werk-Block der
 *   Sprachausgabe); fremde Schluessel bleiben stehen. Nachgetragen werden nur
 *   Schluessel aus awm_config_vorgaben() - die schreibt jedes Speichern.
 * - Fehlende Schluessel bekommen den Wert, den awm_config() fuer eine
 *   bestehende Datei liest: endpunkt_ein 1 und mqtt_enabled 0 (Lese-Regeln
 *   fuer den Bestand), sonst die Vorgabe. Mit den Vorgaben einer
 *   Neuinstallation schaltete das Nachtragen den HTTP-Endpunkt einer
 *   Bestandsanlage still ab und MQTT still ein.
 * - Geschrieben ueber awm_config_speichern() (unteilbar, 0600, Zweitschrift).
 * - Genau eine Protokollzeile mit den Namen, nie mit Werten.
 *
 * Rueckgabe: array('stand' => ruht|gesperrt|ohne_datei|ohne_merkwort
 *                  |vollstaendig|ergaenzt|fehler, 'schluessel' => array(...))
 */
function awm_config_vervollstaendigen()
{
    $p = awm_paths();
    if ($p['lbhome'] === '' || awm_upgrade_laeuft()) {
        return array('stand' => 'ruht', 'schluessel' => array());
    }
    clearstatcache(true, $p['config']);
    if (!is_file($p['config'])) {
        return array('stand' => 'ohne_datei', 'schluessel' => array());
    }
    $sperre = awm_sperre('config', 10);
    if ($sperre === false) {
        return array('stand' => 'gesperrt', 'schluessel' => array());
    }
    $roh = @file_get_contents($p['config']);
    $datei = is_string($roh) ? json_decode($roh, true) : null;
    if (!is_array($datei) || !awm_token_gueltig(isset($datei['aktionstoken']) ? $datei['aktionstoken'] : null)) {
        awm_sperre_frei($sperre);
        return array('stand' => 'ohne_merkwort', 'schluessel' => array());
    }
    // Ein leeres Objekt der Datei ({}) bliebe nach json_decode(..., true) ein leeres Feld und kaeme beim
    // Schreiben als [] zurueck - der Rohwert wird erhalten, bevor ergaenzt wird (11.11.2026).
    $datei = awm_json_leere_objekte($datei, json_decode($roh));
    $lese_regel = array('endpunkt_ein' => 1, 'mqtt_enabled' => 0);
    $fehlend = array();
    foreach (awm_config_vorgaben() as $k => $w) {
        if (!array_key_exists($k, $datei)) {
            $datei[$k] = array_key_exists($k, $lese_regel) ? $lese_regel[$k] : $w;
            $fehlend[] = $k;
        }
    }
    if (!$fehlend) {
        awm_sperre_frei($sperre);
        return array('stand' => 'vollstaendig', 'schluessel' => array());
    }
    $ok = awm_config_speichern($datei);
    awm_sperre_frei($sperre);
    if (!$ok) {
        awm_log('Konfiguration NICHT vervollstaendigt: awm.json liess sich nicht schreiben ('
              . count($fehlend) . ' fehlende Schluessel).');
        return array('stand' => 'fehler', 'schluessel' => $fehlend);
    }
    awm_log('Konfiguration vervollstaendigt - ' . count($fehlend)
          . ' fehlende Vorgaben in awm.json geschrieben: ' . implode(', ', $fehlend));
    return array('stand' => 'ergaenzt', 'schluessel' => $fehlend);
}


/**
 * Eine Sicherungsdatei einlesen - und dabei NICHTS durchgehen lassen.
 *
 * Der wichtigste Punkt: eine halb gueltige Datei ueberschreibt GAR NICHTS.
 * Wer eine Sicherung zurueckspielt, will entweder den ganzen Stand oder
 * gar keinen - eine zur Haelfte uebernommene Konfiguration ist schlimmer
 * als die alte, und man sieht es ihr nicht an.
 *
 * Unbekannte Schluessel sind eine Beanstandung, kein stiller Verlust: sie
 * stammen aus einer anderen Fassung oder einem anderen Plugin.
 *
 * Rueckgabe: array(Konfiguration|null, Beanstandungen[], uebernommene Werte).
 *
 * X-3: $namen (optional, per Verweis) bekommt je beanstandetem Wert den
 * Schluessel und den Grund - fuer die Warnung am Knopf "Einstellungen
 * sichern". Die Gruende nennen nur Schluessel, nie Werte.
 *
 * 1.4.37: Lesen und Pruefen macht das gemeinsame Sicherungsmodul
 * (sicherung_lesen(), Beschreibung awm_sicherung_beschreibung()). Bis 1.4.36
 * stand hier eine eigene Schleife: ein unbekannter Schluessel OBEN wies die
 * ganze Datei ab, einer IN EINEM BLOCK (notify, tts, ruhe, ansage, ein
 * Kalender) ging still mit in awm.json und die Zweitschrift (gemessen
 * 12.11.2026, Werkzeuge/sicherung_pruefstand.py, Klasse Z). Seither: verworfen
 * und mit Namen gemeldet, oben wie im Block; eine Datei ohne das Kennzeichen
 * _plugin, die keine aeltere Sicherung dieser Linie ist, wird abgewiesen.
 * Weiter wie bisher: Altschluessel (ical_url, fetch_hours) still uebergangen,
 * Spaetschluessel duerfen fehlen und behalten den geltenden Wert, jeder Wert
 * geht durch awm_wert_pruefen(), eine halb gueltige Datei aendert nichts.
 * Rueckgabe wie bisher array(Konfiguration|null, Beanstandungen[], Anzahl);
 * das volle Ergebnis des Moduls steht in $r.
 */
function awm_sicherung_lesen($roh, &$namen = null, &$r = null, $jetzt = null)
{
    if (!is_array($namen)) { $namen = array(); }
    $gruende = array();
    $b = awm_sicherung_beschreibung($gruende);
    $r = sicherung_lesen($b, (string) $roh, is_array($jetzt) ? $jetzt : awm_config());
    foreach ($gruende as $k => $g) { $namen[$k] = $g; }     // X-3: Schluessel => Grund, nie Werte
    $mangel = array();
    foreach ($r['beanstandet'] as $x) {
        $mangel[] = $x['text'] !== '' ? $x['text'] : sprintf(awm_t('EINST.SICH_WERT'), $x['name'], '-');
    }
    return array($r['ok'] ? $r['neu'] : null, $mangel, (int) $r['anzahl']);
}

/**
 * 1.4.37: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul -
 * welche Schluessel und Bloecke sie kennt, was fehlen darf, wie ein Wert
 * geprueft wird und woran eine aeltere Sicherung ohne Kennzeichen zu erkennen
 * ist. $gruende sammelt je beanstandetem Schluessel den Grund (X-3).
 *
 * Die Unterschluessel der Bloecke sind die, die diese Fassung liest und
 * schreibt (gemessen 12.11.2026 an awm_config_teilvorgaben(), awm_wert_pruefen(),
 * den Kalender-Handlern in htmlauth/index.php und awm_regeln.php): notify
 * audio/push/time/audio2/time2, ruhe urlaub/nachts/von/bis/bis_datum/frei (1.4.45), ansage
 * vorlage/vorlage2, tts awm_ansage_schluessel() und die Sprechtoken (ein
 * gesichertes Sprechtoken weist awm_wert_pruefen() ab), je Kalender
 * name/url/hochgeladen/ansage/zonen/gelb/gelb_adresse/gelb_gebiet/regeln/regeln_modus/termine, je Regel
 * muster/tonne/art, je eigenem Termin datum/tonne/text.
 */
function awm_sicherung_beschreibung(&$gruende = null)
{
    if (!is_array($gruende)) { $gruende = array(); }
    $p = awm_paths();
    $tts = array_merge(awm_ansage_schluessel(), ansage_geheim());
    $tts_knoten = in_array('ziele', $tts, true)
        ? array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))) : array();
    $schluessel = array(
        'cals'   => sicherung_liste(array('name', 'url', 'hochgeladen', 'ansage', 'zonen', 'gelb', 'gelb_adresse', 'gelb_gebiet', 'regeln', 'regeln_modus', 'termine'), '',
                        array('regeln' => sicherung_liste(array('muster', 'tonne', 'art')),
                              'termine' => sicherung_liste(array('datum', 'tonne', 'text')))),
        'notify' => sicherung_block(array('audio', 'push', 'time', 'audio2', 'time2')),
        'tts'    => sicherung_block($tts, $tts_knoten) + array('sichern' => 'ansage_sicherung_bereinigen'),
        'ruhe'   => sicherung_block(array('urlaub', 'nachts', 'von', 'bis', 'bis_datum', 'frei')),
        'ansage' => sicherung_block(array('vorlage', 'vorlage2')),
        'meldung' => meld_sicherung_knoten(awm_meld_anlaesse(), awm_meld_k()),     // 1.4.44
        'schaubild' => schaubild_sicherung_knoten(array('t' => 'awm_t')),
    );
    /* Gruppe 1/18 (1.4.25/1.4.26): ein Spaetschluessel, den eine Sicherung einer frueheren Fassung nicht kennt,
     * behaelt beim Zurueckspielen den geltenden Wert - bis 1.4.36 in awm_sicherung_spaet_behalten(). */
    foreach (awm_spaet_schluessel() as $s) { $schluessel[$s] = array('fehlt' => 'behalten'); }
    return array(
        'kennzeichen' => 'LoxBerry-Plugin-AWM-Abfuhr',
        'hinweis' => 'Sicherung des LoxBerry-Plugins Abfuhrkalender (AWM & iCal). '
                   . 'Enthaelt das Aktionstoken und die Kalenderadresse - '
                   . 'wie ein Passwort behandeln. Die Sprechtoken fuer Alexa-NG '
                   . 'und Chromecast 4 Lox NG sind absichtlich NICHT enthalten.',
        /* Die Fassung im Kopf kommt aus der Plugin-Datenbank bzw. plugin.cfg - keine fuenfte Stelle neben den
         * vier, die Werkzeuge/fassung_setzen.py pflegt. */
        'home' => isset($p['lbhome']) ? (string) $p['lbhome'] : '', 'ordner' => (string) $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
        'vorgaben' => awm_config_vorgaben(),
        'schluessel' => $schluessel,
        'alt' => awm_altschluessel(),
        'nie_aus_datei' => array('ansage_token_herkunft'),     // 1.4.28: nie aus einer Datei
        'pruefen' => function ($k, $w) use (&$gruende) {
            $g = awm_wert_pruefen($k, $w);
            /* 1.4.44: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
            if ($g === '' && $k === 'mqtt_topic' && hb_bereich($w) !== '') {
                $g = sprintf(awm_t('HAUSBEREICH.SICH_W'), hb_bereich($w));
            }
            if ($g === '') { return ''; }
            $gruende[$k] = $g;
            return sprintf(awm_t('EINST.SICH_WERT'), $k, $g);
        },
        'uebersetzer' => 'awm_sicherung_alt_erkennen',
        't' => 'awm_t',
        'e' => 'aw_e',
    );
}

/**
 * 1.4.37: Eine Sicherung dieser Linie aus der Zeit vor dem Kennzeichen _plugin
 * (1.4.7 bis 1.4.36) traegt den lesbaren Kopf _hinweis, den nur der Sichern-Knopf
 * dieser Linie schreibt: "Sicherung des LoxBerry-Plugins Abfuhrkalender AWM."
 * (1.4.7 bis mindestens 1.4.15) bzw. "... Abfuhrkalender (AWM & iCal)." (danach),
 * gemessen 12.11.2026 an den Ordnern 1.4.5 bis 1.4.36. Daran wird sie erkannt.
 * Eine Datei ohne diesen Kopf (bis 1.4.6 hatte die Sicherung keinen) ist nicht
 * sicher von einer fremden zu unterscheiden und wird abgewiesen.
 */
function awm_sicherung_alt_erkennen($d)
{
    return (is_array($d) && isset($d['_hinweis']) && is_string($d['_hinweis'])
            && strpos($d['_hinweis'], 'Sicherung des LoxBerry-Plugins Abfuhrkalender') === 0) ? $d : null;
}

/* ==================================================================
 * Einmalmeldung nach einem POST (U1, Regeln/04: jeder POST-Handler endet
 * mit einer Umleitung). Bauform eb_einmal_schreiben()/eb_einmal_lesen()
 * aus Einspeisebremse 0.9.28: eine Datei im Datenordner, 0600, beim
 * folgenden GET gelesen UND geloescht, aelter als 120 s verworfen. Sie
 * traegt nur Meldungstexte - kein Token, kein Kennwort.
 * ================================================================== */
function awm_einmal_datei()
{
    return awm_datadir() . '/einmalmeldung.json';
}

function awm_einmal_schreiben($gespeichert, $hinweise, $fehler, $eingaben = null)
{
    $d = array(
        'zeit' => time(), 'gespeichert' => $gespeichert ? 1 : 0,
        'hinweise' => array_values(array_map('strval', (array) $hinweise)),
        'fehler' => array_values(array_map('strval', (array) $fehler)));
    // X-2: die abgewiesenen Eingaben EINES Formulars (awm_eingaben_sammeln()).
    if (is_array($eingaben)) { $d['eingaben'] = $eingaben; }
    return awm_json_schreiben(awm_einmal_datei(), $d, 0600);
}

function awm_einmal_lesen()
{
    $f = awm_einmal_datei();
    if (!is_file($f)) { return null; }
    $d = json_decode((string) @file_get_contents($f), true);
    @unlink($f);
    if (!is_array($d) || !isset($d['zeit']) || abs(time() - (int) $d['zeit']) > 120) {
        return null;
    }
    $txt = function ($l) {
        $o = array();
        foreach ((array) $l as $t) { if (is_string($t)) { $o[] = $t; } }
        return $o;
    };
    return array('gespeichert' => !empty($d['gespeichert']),
                 'hinweise' => $txt(isset($d['hinweise']) ? $d['hinweise'] : array()),
                 'fehler' => $txt(isset($d['fehler']) ? $d['fehler'] : array()),
                 'eingaben' => awm_eingaben_pruefen(isset($d['eingaben']) ? $d['eingaben'] : null));
}

/* ==================================================================
 * X-2 (Regeln/04, Hausregel seit 30.09.2026): Nach einer Beanstandung
 * stehen die eingetippten Werte wieder im Formular.
 *
 * Seit der Umleitung nach jedem POST (U1) zeigte der GET danach die
 * GESPEICHERTEN Werte: wer drei Felder richtig und eines falsch eintippte,
 * tippte alle vier neu (AWM 1.4.15, gemessen). Jetzt reisen die Eingaben
 * des EINEN beanstandeten Formulars mit der Einmalmeldung (0600, Datenordner,
 * 120 s, beim GET gelesen und geloescht) und fuellen die Felder genau einmal;
 * die beanstandeten Felder sind markiert.
 *
 * Positivliste je Formular: Name => array(Art, Zeilen). Art 'text' oder
 * 'haken'; Zeilen 0 = ein Feld, sonst ein Listenfeld name[0..Zeilen-1].
 * Keines dieser Formulare traegt ein Geheimnis - das Aktionstoken steht in
 * keinem, das Formularmerkmal gehoert nicht dazu. Ausnahme seit Ansage-2: das
 * Alexa-NG-Sprechtoken im Formular 'save' hat die Art 'geheim' - es kann als
 * beanstandet markiert werden, sein Wert reist nie mit.
 * ================================================================== */
function awm_eingabe_felder($formular)
{
    $k = AWM_MAX_KALENDER;
    $z = 200;                       // Zeilen der Tonnen- und Termintabellen
    $t = array('text', 0);
    $h = array('haken', 0);
    $f = array(
        'save' => array(
            'cal_name' => array('text', $k), 'cal_url' => array('text', $k),
            'cal_ansage' => array('haken', $k), 'cal_zonen' => array('text', $k),
            'cal_gelb' => array('haken', $k), 'cal_gelb_adresse' => array('text', $k), 'cal_gelb_gebiet' => array('text', $k),
            'fetch_days' => $t, 'lookahead' => $t, 'hinweis_woerter' => $t,
            'autorenew' => $h, 'melden' => $h,
            'notify_audio' => $h, 'notify_push' => $h, 'notify_time' => $t,
            'notify_audio2' => $h, 'notify_time2' => $t,
            'ruhe_urlaub' => $h, 'ruhe_nachts' => $h, 'ruhe_frei' => $h, 'ruhe_von' => $t,
            'ruhe_bis_zeit' => $t, 'ruhe_bis' => $t,
            'tts_mode' => $t, 'tts_ip' => $t, 'tts_port' => $t, 'tts_zones' => $t,
            'tts_volume' => $t, 'tts_lang' => $t, 'tts_template' => $t,
            // Ansage-2: Geraet, Lautstaerke, Loesch-Haken reisen mit. Das
            // Sprechtoken ist 'geheim': es darf als beanstandet MARKIERT werden,
            // sein Wert reist nie mit (awm_eingaben_sammeln/-pruefen).
            'alexa_geraet' => $t, 'alexa_laut' => $t, 'alexa_token_loeschen' => $h,
            'alexa_token' => array('geheim', 0),
            // Ansage-3: dieselbe Behandlung fuer das Google-Sprechtoken.
            'google_geraet' => $t, 'google_laut' => $t, 'google_token_loeschen' => $h,
            'google_token' => array('geheim', 0),
            // Nr. 36 b, Stufe 2: die Sonos-Felder des Formularblocks (seit 1.4.26 mit Wirkung: sonos4lox).
            'tts_sonos_zone' => $t, 'tts_sonos_laut' => $t,
            // Gruppe 18 (1.4.26; Pflegewelle 22): die SonoX-Felder des Moduls 1.1.4 und der Haken der V2.
            'tts_sonox_raum' => $t, 'tts_sonox_laut' => $t, 'tts_sonox_sprache' => $t,
            // Welle Mehrfach-Ziele (1.4.27): die Tabelle der weiteren Ziele - im Formular name[2..6], hier name.N
            // (awm_ziele_x2_name()/awm_ziele_x2_post()); 7 Zeilen, damit die Nummern 2..6 der Tabelle gelten.
            'tts_ziel_art' => array('text', 7), 'tts_ziel_wo' => array('text', 7), 'tts_ziel_laut' => array('text', 7),
            'tts_ziel_sprache' => array('text', 7), 'tts_ziel_ein' => array('haken', 7), 'tts_ziel_loeschen' => array('haken', 7),
            'anwesenheit_ein' => $h,
            'ansage_tafel_ein' => $h, 'ansage_tafel_namen' => $t,     // 1.4.31: auch der Haken reist mit (Stamm 1.4.1)
            'ansage_vorlage' => $t, 'ansage_vorlage2' => $t),
        'mqtt' => array('mqtt_enabled' => $h, 'mqtt_topic' => $t,
                        'haus_abfuhr_ein' => $h),                 // Gruppe 18 (1.4.26): Anbieter haus/abfuhr
        'endpunkt' => array('endpunkt_ein' => $h),               // Gruppe 18 (1.4.26): HTTP-Weg
        'befehle' => array('befehle_mqtt_ein' => $h),            // Gruppe 1 / MQTT (1.4.25)
        'bins' => array('bins_cal' => $t, 'bins_modus' => $t, 'bin_titel' => array('text', $z),
                        'bin_tonne' => array('text', $z), 'bin_art' => array('text', $z)),
        'termine' => array('term_cal' => $t, 'term_datum' => array('text', $z),
                           'term_tonne' => array('text', $z), 'term_text' => array('text', $z)),
    );
    return isset($f[$formular]) ? $f[$formular] : array();
}

/** Alle zulaessigen Schluessel eines Formulars ('name' bzw. 'name.N'). */
function awm_eingabe_schluessel($formular)
{
    $s = array();
    foreach (awm_eingabe_felder($formular) as $name => $art) {
        if ($art[1] === 0) { $s[$name] = true; continue; }
        for ($i = 0; $i < $art[1]; $i++) { $s[$name . '.' . $i] = true; }
    }
    return $s;
}

/** Die Eingaben eines beanstandeten Formulars aus dem POST sammeln - nur,
 *  was die Positivliste nennt. $falsch: die beanstandeten Schluessel. */
function awm_eingaben_sammeln($formular, array $post, array $falsch)
{
    $werte = array();
    foreach (awm_eingabe_felder($formular) as $name => $art) {
        list($typ, $zeilen) = $art;
        if ($typ === 'geheim') {
            continue;           // Ansage-2: nur markierbar, der Wert reist nie mit
        }
        if ($zeilen === 0) {
            $v = isset($post[$name]) ? $post[$name] : null;
            if ($typ === 'haken') {
                $werte[$name] = ($v !== null) ? '1' : '0';          // wie isset() im Handler
            } elseif (is_scalar($v)) {
                $werte[$name] = substr((string) $v, 0, 4096);
            }
            continue;
        }
        $l = (isset($post[$name]) && is_array($post[$name])) ? $post[$name] : array();
        for ($i = 0; $i < $zeilen; $i++) {
            $v = isset($l[$i]) ? $l[$i] : null;
            if ($typ === 'haken') {
                $werte[$name . '.' . $i] = !empty($v) ? '1' : '0';  // wie !empty() im Handler
            } elseif (is_scalar($v)) {
                $werte[$name . '.' . $i] = substr((string) $v, 0, 4096);
            }
        }
    }
    $s = awm_eingabe_schluessel($formular);
    $f = array();
    foreach ($falsch as $n) {
        if (is_string($n) && isset($s[$n])) { $f[$n] = true; }
    }
    return array('formular' => (string) $formular, 'werte' => $werte, 'falsch' => array_keys($f));
}

/** Die Eingaben aus der Einmalmeldung pruefen: nur ein bekanntes Formular,
 *  nur dessen Schluessel, nur Zeichenketten. Sonst null. */
function awm_eingaben_pruefen($e)
{
    if (!is_array($e) || !isset($e['formular']) || !is_string($e['formular'])) { return null; }
    $s = awm_eingabe_schluessel($e['formular']);
    if (!$s) { return null; }
    $geheim = array();
    foreach (awm_eingabe_felder($e['formular']) as $gn => $ga) {
        if ($ga[0] === 'geheim') { $geheim[$gn] = true; }
    }
    $werte = array();
    foreach ((isset($e['werte']) && is_array($e['werte'])) ? $e['werte'] : array() as $k => $v) {
        // Ansage-2: der Wert eines Geheimnisfeldes wird nie angenommen.
        if (isset($s[(string) $k]) && is_string($v) && !isset($geheim[(string) $k])) { $werte[(string) $k] = $v; }
    }
    $falsch = array();
    foreach ((isset($e['falsch']) && is_array($e['falsch'])) ? $e['falsch'] : array() as $n) {
        if (is_string($n) && isset($s[$n])) { $falsch[] = $n; }
    }
    return array('formular' => $e['formular'], 'werte' => $werte, 'falsch' => $falsch);
}

/* ==================================================================
 * Pflichtzeilen des Reiters Test (U8, Regeln/04 "Pflichtzeilen jedes
 * Plugins" und "Sechs Pruefzeilen"). Bis 1.4.14 zaehlte der Reiter nur, ob
 * die Liste der Reiter 5 Eintraege hat - die Zahl stand im Quelltext -, und
 * blieb gruen, als eine Mutante den Reiter Logdateien aus der Leiste nahm,
 * den Bereich tab-test umbenannte, sm-active entfernte oder einem Formular
 * das Merkmal nahm (Oberflaechen-Pruefer, Befund 8).
 *
 * Jede Funktion liefert array(lage, text) mit lage 'ok', 'fehl' oder
 * 'hinweis' ("nicht feststellbar" - nie als bestanden gezaehlt).
 * ================================================================== */

/** Reiterleiste, Bereiche und Positivliste aus der eigenen Datei zaehlen. */
function awm_pruef_reiter($quelle, $reiter)
{
    preg_match_all('/<a class="sm-tab(.*?)"\s+data-ziel="(tab-[a-z]+)"/', (string) $quelle, $ml);
    preg_match_all('/<div class="sm-seite(.*?)"\s+id="(tab-[a-z]+)"/', (string) $quelle, $mb);
    $leiste = $ml[2];
    $bereiche = $mb[2];
    $liste = array_values((array) $reiter);
    $fehl = array();
    if (!$leiste || !$bereiche || !$liste) {
        $fehl[] = 'leere Menge';
    }
    $alle = array_unique(array_merge($leiste, $bereiche, $liste));
    foreach ($alle as $r) {
        if (!in_array($r, $leiste, true)) { $fehl[] = $r . ' fehlt in der Leiste'; }
        if (!in_array($r, $bereiche, true)) { $fehl[] = $r . ' hat keinen Bereich'; }
        if (!in_array($r, $liste, true)) { $fehl[] = $r . ' fehlt in der Positivliste'; }
    }
    foreach (array(array($ml, 'Leiste'), array($mb, 'Bereich')) as $x) {
        foreach ($x[0][2] as $i => $r) {
            $ausdruck = $x[0][1][$i];
            if (strpos($ausdruck, "'" . $r . "'") === false || strpos($ausdruck, 'sm-active') === false) {
                $fehl[] = $x[1] . ' ' . $r . ': sm-active setzt der Server nicht';
            }
        }
    }
    if ($fehl) {
        return array('fehl', sprintf(awm_t_oder('TEST.P_REITER_FEHL',
            'Reiterleiste (%d), Bereiche (%d) und Positivliste (%d) passen nicht zusammen: %s'),
            count($leiste), count($bereiche), count($liste), implode('; ', array_unique($fehl))));
    }
    return array('ok', sprintf(awm_t_oder('TEST.P_REITER_OK',
        'Reiterleiste, Bereiche und Positivliste passen zusammen: %d Reiter, sm-active setzt der Server'),
        count($liste)));
}

/** Tragen alle POST-Formulare der eigenen Datei das Formularmerkmal? */
function awm_pruef_formulare($quelle)
{
    $n = 0;
    $ohne = 0;
    foreach (preg_split('/<form\b/i', (string) $quelle) as $i => $teil) {
        if ($i === 0) { continue; }
        $ende = stripos($teil, '</form>');
        $block = $ende === false ? $teil : substr($teil, 0, $ende);
        if (!preg_match('/^[^>]*method="post"/i', $block)) { continue; }
        $n++;
        if (strpos($block, 'name="formtoken"') === false) { $ohne++; }
    }
    if ($n === 0) {
        return array('fehl', awm_t_oder('TEST.P_FORM_LEER', 'Keine POST-Formulare gefunden - die Zeile misst nichts'));
    }
    if ($ohne > 0) {
        return array('fehl', sprintf(awm_t_oder('TEST.P_FORM_FEHL',
            '%d von %d POST-Formularen tragen das Formularmerkmal nicht'), $ohne, $n));
    }
    return array('ok', sprintf(awm_t_oder('TEST.P_FORM_OK',
        'Alle %d POST-Formulare tragen das Formularmerkmal'), $n));
}

/** HTTP-Code und Rumpf eines Aufrufs, ohne Weiterleitung und ohne Proxy. */
function awm_http_roh($url, $tmo = 3)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $tmo, CURLOPT_CONNECTTIMEOUT => $tmo, CURLOPT_PROXY => ''));
        $r = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
        return array($r === false ? 0 : $code, $r === false ? '' : (string) $r);
    }
    if (!ini_get('allow_url_fopen')) { return array(-1, ''); }
    $ctx = stream_context_create(array('http' => array('timeout' => $tmo, 'ignore_errors' => true,
                                                       'follow_location' => 0)));
    list($r, $code) = awm_http_abruf($url, $ctx);
    return array($r === false ? 0 : $code, $r === false ? '' : (string) $r);
}

/** Antwortet der eigene Endpunkt? Ein echter Aufruf ueber 127.0.0.1 mit drei
 *  Ausgaengen (Regeln/04); ?selftest=1 loest nichts aus. */
function awm_pruef_endpunkt($token)
{
    $p = awm_paths();
    /* Gruppe 18 (1.4.26; Entwurf 3.3): bei ausgeschaltetem HTTP-Weg kein Aufruf - eine graue Zeile. */
    $ep_cfg = awm_config();
    if ((int) $ep_cfg['endpunkt_ein'] !== 1) {
        return array('hinweis', awm_t_oder('TEST.P_EP_AUS', 'HTTP-Weg aus (gewollt) - awm.php antwortet 403'));
    }
    if ($p['lbhome'] === '') {
        return array('hinweis', awm_t_oder('TEST.P_EP_OHNE', 'Kein installierter Aufbau - der eigene Endpunkt ist nicht feststellbar'));
    }
    $url = 'http://127.0.0.1:' . awm_webport() . '/plugins/' . rawurlencode($p['plugin'])
         . '/awm.php?selftest=1&token=' . rawurlencode((string) $token);
    list($code, $rumpf) = awm_http_roh($url, 3);
    if ($code <= 0) {
        return array('hinweis', awm_t_oder('TEST.P_EP_KEINE', 'Der eigene Endpunkt antwortet nicht (Grenze 3 s) - nicht feststellbar'));
    }
    if ($code === 200 && strpos($rumpf, 'SELFTEST;OK=1;TOKEN=OK') === 0) {
        return array('ok', awm_t_oder('TEST.P_EP_OK', 'Der eigene Endpunkt antwortet ueber 127.0.0.1 (HTTP 200, SELFTEST;OK=1)'));
    }
    $anfang = trim(preg_replace('/\s+/', ' ', substr($rumpf, 0, 80)));
    return array('fehl', sprintf(awm_t_oder('TEST.P_EP_FEHL', 'Der eigene Endpunkt antwortet falsch: HTTP %d, "%s"'),
                                 $code, $anfang));
}

/** In welchem Zustand ist die Konfigurationsdatei? ok | leer | zweitschrift | kaputt.
 *  Dieselbe Leer-Erkennung wie awm_config(). */
function awm_config_lage()
{
    $p = awm_paths();
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    if ($roh === '' || $roh === '{}' || strpos($roh, '"') === false) {
        return (is_file($p['backup']) && awm_zweitschrift_hat_inhalt($p['backup'])) ? 'zweitschrift' : 'leer';
    }
    return is_array(json_decode($roh, true)) ? 'ok' : 'kaputt';
}

/** Ist die Konfiguration heil? Aus der vorher gemessenen Lage. */
function awm_pruef_konfiguration($lage)
{
    if ($lage === 'ok') {
        return array('ok', awm_t_oder('TEST.P_KONF_OK', 'Die Konfiguration ist heil (lesbares JSON)'));
    }
    if ($lage === 'leer') {
        return array('hinweis', awm_t_oder('TEST.P_KONF_LEER', 'Die Konfiguration ist leer - das Plugin ist noch nicht eingerichtet'));
    }
    if ($lage === 'zweitschrift') {
        return array('hinweis', awm_t_oder('TEST.P_KONF_ZWEIT', 'Die Konfiguration war leer und wurde aus der Zweitschrift wiederhergestellt'));
    }
    return array('fehl', awm_t_oder('TEST.P_KONF_KAPUTT', 'Die Konfiguration ist kaputt (kein lesbares JSON) - es gilt die Zweitschrift, falls es eine gibt'));
}

/** Sind die Loxone-Vorlagen wohlgeformt? Jede erzeugbare Datei durch den
 *  Parser, dazu CRLF (wie der Export aus Loxone Config). */
function awm_pruef_vorlagen($kalender)
{
    if (!function_exists('simplexml_load_string')) {
        return array('hinweis', awm_t_oder('TEST.P_VORL_OHNE', 'simplexml fehlt - die Vorlagen sind nicht pruefbar'));
    }
    $n = 0;
    $schlecht = array();
    $alt = libxml_use_internal_errors(true);
    for ($k = 1; $k <= max(1, (int) $kalender); $k++) {
        foreach (array(awm_vorlage($k), awm_vorlage_vo($k)) as $v) {
            $n++;
            $x = simplexml_load_string((string) $v[1]);
            libxml_clear_errors();
            if ($x === false || strpos((string) $v[1], "\r\n") === false) { $schlecht[] = $v[0]; }
        }
    }
    libxml_use_internal_errors($alt);
    if ($schlecht) {
        return array('fehl', sprintf(awm_t_oder('TEST.P_VORL_FEHL', '%d von %d Loxone-Vorlagen sind nicht wohlgeformt: %s'),
                                     count($schlecht), $n, implode(', ', $schlecht)));
    }
    return array('ok', sprintf(awm_t_oder('TEST.P_VORL_OK', 'Alle %d Loxone-Vorlagen sind wohlgeformt'), $n));
}

/** Gibt es den Cron-Eintrag, und zaehlt der Minutenlauf? Zwei Zeilen. */
function awm_pruef_cron()
{
    $p = awm_paths();
    if ($p['lbhome'] === '') {
        return array(array('hinweis', awm_t_oder('TEST.P_CRON_OHNE', 'Kein installierter Aufbau - Cron-Eintrag nicht feststellbar')));
    }
    $eintraege = glob($p['lbhome'] . '/system/cron/cron.*/' . $p['plugin']) ?: array();
    $aus = array();
    if (!$eintraege) {
        $aus[] = array('fehl', awm_t_oder('TEST.P_CRON_FEHL', 'Kein Cron-Eintrag des Plugins unter system/cron gefunden'));
        $aus[] = array('hinweis', awm_t_oder('TEST.P_LAUF_OHNE', 'Ohne Cron-Eintrag wird der Minutenlauf nicht beurteilt'));
        return $aus;
    }
    $aus[] = array('ok', sprintf(awm_t_oder('TEST.P_CRON_OK', 'Cron-Eintrag vorhanden (%s)'),
                                 basename(dirname($eintraege[0]))));
    $z = awm_tmpdir() . '/zaehler.txt';
    clearstatcache(true, $z);
    if (!is_file($z)) {
        $aus[] = array('fehl', awm_t_oder('TEST.P_LAUF_NIE', 'Der Minutenlauf hat noch nie gezaehlt'));
    } else {
        $alter = max(0, time() - filemtime($z));
        $aus[] = $alter <= 180
            ? array('ok', sprintf(awm_t_oder('TEST.P_LAUF_OK', 'Der Minutenlauf arbeitet: letzter Lauf vor %d s'), $alter))
            : array('fehl', sprintf(awm_t_oder('TEST.P_LAUF_ALT', 'Der Minutenlauf hat seit %d s nicht gezaehlt'), $alter));
    }
    return $aus;
}

/** Gruppe 1 / MQTT (1.4.25): Schluessel, die erst eine spaetere Fassung kennt - eine Sicherung davor traegt
 *  sie nicht (awm_sicherung_lesen()). */
function awm_spaet_schluessel()
{
    /* Gruppe 18 (1.4.26; N2, Pflicht): ohne die drei neuen Namen liesse sich keine 1.4.25-Sicherung mehr
     * zurueckspielen. Was eine Sicherung davon NICHT traegt, behaelt beim Zurueckspielen den aktuellen Wert (N3,
     * index.php) - eine 1.4.25-Sicherung schaltete sonst endpunkt_ein einer Bestandsanlage still auf 0. */
    return array('befehle_mqtt_ein', 'endpunkt_ein', 'haus_abfuhr_ein', 'anwesenheit_ein', 'ansage_tafel_ein', 'ansage_tafel_namen');
}

/**
 * Gruppe 18 (1.4.26; N3, Pflicht; Bauart G17 N2): beim Zurueckspielen behaelt jeder Spaetschluessel, den die Datei $roh
 * NICHT traegt, den aktuellen Wert aus $vorher - awm_sicherung_lesen() beginnt bei den Vorgaben, und eine
 * 1.4.25-Sicherung schaltete sonst endpunkt_ein einer Bestandsanlage still auf 0. Rueckgabe array($neu, behaltene
 * Schluessel, Kalender ohne ihre bisherige Gelbe Tonne) fuer die Hinweise. EINE Stelle fuer index.php und die Probe.
 */
function awm_sicherung_spaet_behalten(array $neu, $roh, array $vorher)
{
    $d = json_decode((string) $roh, true);
    $liste = $weg = array();
    foreach (awm_spaet_schluessel() as $k) {
        if (is_array($d) && !array_key_exists($k, $d) && array_key_exists($k, $vorher)) {
            $neu[$k] = $vorher[$k];
            $liste[] = $k;
        }
    }
    if (is_array($d) && isset($d['cals'], $neu['cals']) && is_array($d['cals']) && is_array($neu['cals'])) {
        $wer = function ($c, $i) {
            $url = isset($c['url']) ? (string) $c['url'] : '';
            $anschrift = awm_gelb_wirksam('', $url);
            return $url === '' ? 'datei|' . $i . '|' . (isset($c['name']) ? $c['name'] : '') : ($anschrift !== '' ? 'awm|' . $anschrift : $url);
        };
        $kennt = false;
        foreach ($d['cals'] as $c) { $kennt = $kennt || (is_array($c) && array_key_exists('gelb', $c)); }
        foreach (!$kennt && isset($vorher['cals']) ? array_values((array) $vorher['cals']) : array() as $j => $v) {
            if (!is_array($v) || empty($v['gelb'])) { continue; }
            $da = false;
            foreach (array_keys($neu['cals']) as $platz => $i) {
                $c = $neu['cals'][$i];
                if (!is_array($c) || !empty($c['gelb']) || $wer($c, $platz) !== $wer($v, $j)) { continue; }
                foreach (array('gelb', 'gelb_adresse', 'gelb_gebiet') as $k) {
                    if (isset($v[$k])) { $neu['cals'][$i][$k] = $v[$k]; }
                }
                $liste[] = 'cals.gelb';
                $da = true;
                break;
            }
            if (!$da) { $weg[] = isset($v['name']) ? (string) $v['name'] : ''; }
        }
        $liste = array_values(array_unique($liste));
    }
    /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1, Spaetliste): fehlt die Liste der weiteren Ziele in der Sicherung (Datei einer
     * aelteren Fassung), gelten die jetzigen weiteren Ziele weiter - genannt im Hinweis. Eine Sicherung MIT leerer Liste
     * heisst "keine weiteren Ziele" und wird so uebernommen. */
    $aw_spaete = array();
    if (is_array($d) && array_key_exists('tts', $d) && isset($neu['tts']) && is_array($neu['tts']) && function_exists('ansage_sicherung_spaet')) {
        list($neu['tts'], $aw_spaete) = ansage_sicherung_spaet($neu['tts'],
            (isset($vorher['tts']) && is_array($vorher['tts'])) ? $vorher['tts'] : null);
    }
    foreach ($aw_spaete as $aw_sn) { $liste[] = $aw_sn; }     // Welle Mehrfach-Ziele: tts.ziele (Spaetliste)
    return array($neu, $liste, $weg);
}

/** Schluessel frueherer Fassungen, die es nicht mehr gibt. */
function awm_altschluessel()
{
    return array('ical_url', 'fetch_hours');
}

/** Die Sicherungsdatei bauen - an EINER Stelle (Inhalt: awm_sicherung_daten()). */
function awm_sicherung_bauen()
{
    /* 1.4.37: Kopf und Inhalt baut das gemeinsame Sicherungsmodul (sicherung_bauen()) aus
     * awm_sicherung_daten(). X-3 wie bisher: wuerde das Zurueckspielen diese Datei abweisen,
     * sagt es der Kopf "_warnung" - nur mit den NAMEN der Einstellungen, nie mit ihren
     * Werten; geliefert wird trotzdem vollstaendig (Entscheidung 13, Bauform EVCC 0.9.36). */
    $js = sicherung_json(awm_sicherung_daten(awm_config()));
    return $js === '' ? false : $js;
}

/**
 * Der Inhalt der Sicherungsdatei als Liste - an EINER Stelle.
 *
 * Ausgegeben werden nur die bekannten Schluessel (Altschluessel bleiben
 * draussen) plus ein lesbarer Kopf. Der Aktionstoken IST dabei: ohne ihn
 * stuenden nach dem Zurueckspielen alle Felder richtig, und das Plugin kaeme
 * trotzdem nicht an die Anlage. Der Formulartoken gehoert NICHT hinein - er
 * ist ein Sitzungsmerkmal. Die Sprechtoken (Ansage-2/3) und der Vermerk
 * ansage_token_herkunft gehen nie mit (Beschreibung: 'sichern', 'nie_aus_datei').
 *
 * 1.4.37: Der Kopf traegt jetzt das Kennzeichen _plugin und die Fassung
 * _fassung (Entscheidung des Hausherrn 12.11.2026). Die Fassung kommt aus der
 * Plugin-Datenbank des LoxBerry bzw. der plugin.cfg - keine fuenfte Stelle im
 * Code neben den vier, die Werkzeuge/fassung_setzen.py pflegt.
 */
function awm_sicherung_daten(array $voll)
{
    return sicherung_bauen(awm_sicherung_beschreibung(), $voll);
}

/**
 * X-3: Welche gespeicherten Werte wuerde das eigene Zurueckspielen abweisen?
 *
 * Gefragt wird DIESELBE Funktion wie beim Zurueckspielen, mit der Datei, die
 * "Einstellungen sichern" liefern wuerde (awm_sicherung_daten(awm_config())) - keine zweite Liste. Rueckgabe:
 * Schluessel => Grund (leer: die Sicherung liesse sich zurueckspielen).
 * Bis 1.4.16 lieferte der Knopf eine solche Datei kommentarlos; bemerkt
 * wurde es erst beim Zurueckspielen, also beim Umzug (AWM 1.4.15, U4).
 */
function awm_sicherung_altwerte($daten = null)
{
    if ($daten === null) { $daten = awm_sicherung_daten(awm_config()); }
    $js = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $namen = array();
    if ($js === false) {
        return array('_' => awm_t('EINST.SICH_KEIN_JSON'));
    }
    list($neu, $mangel) = awm_sicherung_lesen($js, $namen);
    if ($neu === null && !$namen) {
        // Abgewiesen, aber ohne Einzelwert (sollte nicht vorkommen): den
        // ersten Grund nennen statt still "geht" zu sagen.
        $namen['_'] = (string) reset($mangel);
    }
    return $namen;
}

/* Der Escape-Helfer gehoert in die Bibliothek, nicht in
 * index.php: sonst steht er dem Endpunkt und jedem weiteren
 * Aufrufer nicht zur Verfuegung (Hausform, REGELN_2). */
function aw_e($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/**
 * 1.4.44 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function awm_pruef_praefix_haus($cfg)
{
    $p = awm_mqtt_basis($cfg);
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_enabled']))) {
            return array(-1, sprintf(awm_t('HAUSBEREICH.A_AUS'), strval($p), strval($b)));
        }
        return array(0, sprintf(awm_t('HAUSBEREICH.A_NEIN'), strval($p), strval($b)));
    }
    return array(1, sprintf(awm_t('HAUSBEREICH.A_JA'), strval($p)));
}

/**
 * 1.4.44: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function awm_praefix_haus_melden($cfg, $merk = null)
{
    $p = awm_mqtt_basis($cfg);
    if ($merk === null) {
        $merk = awm_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        awm_log(hb_logtext($p, $b));
    }
    return $b;
}

if (!function_exists('awm_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (1.4.44, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (awm_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will;
 * der Sender trennt die Wege wieder.
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function awm_meld_anlaesse()
{
    return array('vorabend' => awm_t('EINST.L_ANSAGETEXT'), 'morgen' => awm_t('EINST.L_ANSAGETEXT2'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function awm_meld_haken_vorgabe()
{
    return array('vorabend' => 1, 'morgen' => 0);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function awm_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    $n = (is_array($cfg) && isset($cfg['notify']) && is_array($cfg['notify'])) ? $cfg['notify'] : array();
    if ($a === 'vorabend') { return !empty($n['audio']); }
    if ($a === 'morgen') { return !empty($n['audio']) && !empty($n['audio2']); }
    return false;
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function awm_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    list($b) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, awm_meld_anlaesse(), awm_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function awm_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    list(, $f) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, awm_meld_anlaesse(), awm_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function awm_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(awm_meld_block($cfg));
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function awm_meld_k()
{
    return (function () { $p = awm_paths(); return array('plugin' => (string) $p['plugin'], 'ordner' => @is_dir($p['datadir']) ? $p['datadir'] : awm_tmpdir()) + awm_ansage_k(); })();
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function awm_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    $b = awm_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, awm_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        awm_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function awm_meld_test()
{
    $r = meld_testmeldung(awm_meld_k());
    awm_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function awm_meld_form_html($cfg = null)
{
    if ($cfg === null) { $cfg = awm_config(); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = awm_meld_k();
    $o = array();
    /* 1.4.44: unsichtbarer Doppel des Speicherknopfs VOR dem Knopf Testmeldung - die Eingabetaste in einem Textfeld
     * loest den ersten Absendeknopf des Formulars aus; sie soll speichern wie bisher, nicht die Testmeldung senden. */
    $o[] = '<button data-role="none" type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden"></button>';
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(awm_meld_block($cfg), awm_meld_anlaesse(), array(), $k);
    list(, $lage) = meld_pruefzeile(awm_meld_block($cfg), awm_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}

/* ---------- Healthcheck (gesund.php) ---------- */

/** Ein Kalender: Befund oder null. Frist des Abrufs: awm_daten_zu_alt(). $st: Zustand des letzten Minutenlaufs. */
function awm_gesund_kalender($n, array $c, array $st, array $cfg)
{
    $alter = gesund_dateialter(awm_icsfile($n));
    if ($alter < 0 || (isset($st['ereignisse']) && !$st['ereignisse'])) {
        return array(4, sprintf(awm_t('GESUND.KEINE_TERMINE'), $c['name']));
    }
    if (awm_daten_fremde_adresse($n)) { return array(4, sprintf(awm_t('GESUND.ADRESSE'), $c['name'])); }
    if (awm_daten_zu_alt($n, (int) ($alter / 3600), $cfg)) {
        $satz = sprintf(awm_t('GESUND.ALT'), $c['name'], gesund_dauer($alter));
        $lief = gesund_laufzeit();
        return $lief >= 0 && $lief <= 3600 ? array(6, gesund_t('HOCHFAHREN', gesund_dauer($lief), $satz)) : array(3, $satz);
    }
    if (!empty($st['warnung']) && $st['letzter'] !== '') {
        $stufe = awm_ende_stufe($st['letzter']);
        return array($stufe, sprintf(awm_t($stufe === 3 ? 'GESUND.ZU_ENDE' : 'GESUND.ENDET'), $c['name'],
            date('d.m.Y', (int) strtotime($st['letzter']))));
    }
    $s = awm_fetchstand($n);
    if ($c['url'] !== '' && awm_abruf_gestoert($s)) {
        return array(4, sprintf(awm_t('GESUND.ABRUF'), $c['name'], (int) $s['fehler']));
    }
    return null;
}

/** Die Fakten fuer den Healthcheck. Solange ein Kalender gilt, ist ein anderer hoechstens eine Warnung. */
function awm_gesund_lage()
{
    $p = awm_paths();
    $cfg = awm_config(false);
    $cals = awm_cals_aus($cfg);
    $aus = array('bereit' => (bool) $cals, 'befunde' => array());
    if (!$cals) {
        $aus['befunde'][] = gesund_b_einrichten();
        return $aus;
    }
    $je = array();
    $alter = -1;
    $naechste = array();
    foreach ($cals as $n => $c) {
        $st = gesund_json(awm_tmpdir() . '/state_' . $n . '.json');
        $st = is_array($st) ? $st : array();
        $je[$n] = awm_gesund_kalender($n, $c, $st, $cfg);
        if ($c['url'] !== '') { $alter = max($alter, gesund_dateialter(awm_icsfile($n))); }
        if (!empty($st['next']['datum'])) { $naechste[] = (string) $st['next']['datum']; }
        $g = awm_gelb_stand($n);
        if (awm_gelb_angabe($n) !== null && awm_gelb_meldenswert($g)) {
            $aus['befunde'][] = array(4, sprintf(awm_t('GELB.MELDUNG'), $c['name'], awm_gelb_text($g)));
        }
    }
    $drei = array_filter($je, function ($b) { return $b !== null && $b[0] === 3; });
    foreach ($je as $b) {
        if ($b !== null) { $aus['befunde'][] = array($b[0] === 3 && count($drei) < count($je) ? 4 : $b[0], $b[1]); }
    }
    $haus = array_filter(awm_haus_testzeilen($cfg), function ($z) { return $z[0] === 'fehl'; });
    array_unshift($aus['befunde'], gesund_b_alter('LAUF', gesund_dateialter(awm_tmpdir() . '/zaehler.txt'), 900));
    $aus['befunde'][] = gesund_b_rechte($p['config']);
    if ($haus) { $aus['befunde'][] = array(gesund_hochfahren('') === null ? 4 : 6, awm_t('GESUND.HAUS')); }
    $hb = awm_pruef_praefix_haus($cfg);
    if ($hb[0] === 0) { $aus['befunde'][] = array(4, awm_t('HAUSBEREICH.F_TEST') . ' ' . $hb[1]); }
    $spricht = !empty($cfg['notify']['audio']) || !empty($cfg['notify']['audio2']);
    $an = $spricht ? ansage_pruefzeile(awm_ansage_pruefblock($cfg), false, awm_ansage_k()) : array(-1, '');
    if ($an[0] === 0) { $aus['befunde'][] = array(4, sprintf(awm_t('TTS.P_ANSAGE'), $an[1])); }
    $aus['gut'] = gesund_gut('ABRUF', $alter, $naechste ? sprintf(awm_t('GESUND.NAECHSTE'), date('d.m.Y', (int) strtotime(min($naechste)))) : '');
    $aus['mqtt'] = empty($cfg['mqtt_enabled']) ? '' : 'udp';
    $aus['haken'] = empty($cfg['mqtt_enabled']) ? null : awm_mqtt_v2_soll();
    return $aus;
}
}
