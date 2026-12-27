#!/bin/bash
# Abfuhrkalender AWM - preupgrade: Konfiguration, Protokoll und Kalender sichern
#
# Aufgerufen wird (plugininstall.pl):
#   cd "$tempfolder" && "$script" "$tempfile" "$pname" "$pfolder" "$pversion" "$lbhomedir" "$tempfolder"
#
# $1 IST KEIN PFAD. Es ist eine zehnstellige Zufallskennung aus &generate(10).
# Der absolute Arbeitsordner steht im SECHSTEN Argument. Bis 1.3.8 stand hier
# TMPF="$1" - das ging nur gut, weil der Installer vorher in den Arbeitsordner
# wechselt und der relative Name dort zufaellig landet. Wer den Aufruf einmal
# ohne dieses cd nachstellt, sichert ins Nichts, und der cp scheitert lautlos.
#
# ACHTUNG, hier steckte bis 1.2.0 ein zweiter Fehler mit stillen Folgen:
#
#   cp -p "$BASE/data/plugins/$PFOLDER/kalender.ics" ...
#
# Diese Datei gibt es seit 1.1.0 nicht mehr. Seit der Mehrkalender-Faehigkeit
# heissen sie kalender_1.ics bis kalender_4.ics. Der Befehl lief ins Leere -
# mit 2>/dev/null auch noch lautlos - und beim Update verschwanden alle
# Kalender. Normalerweise faellt das nicht auf, weil das Plugin innerhalb einer
# Minute neu abruft. Ausser der Link ist inzwischen abgelaufen, oder der
# Kalender wurde hochgeladen: dann sind die Termine weg und kein Abruf holt
# sie wieder.
# [upgrade_daten] Argumente des Installers festhalten - unten sichert der gemeinsame Baustein
# [upgrade_daten] upgrade_daten.sh (neben diesem Skript) den ganzen Datenordner.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] || { echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - das Paket ist unvollstaendig, nichts angefasst."; exit 2; }
# [upgrade_daten] Einstellungen und Dienstmerker festhalten; nach einem abgebrochenen Update zuerst dessen Stand herstellen.
. "$(dirname "$0")/upgrade_daten.sh" && upgrade_daten_anfang "$UPGD_ORDNER" "$UPGD_WURZEL" "$(dirname "$0")"

ARGV1=$1
ARGV3=$3
ARGV5=$5
ARGV6=$6
PFOLDER="${ARGV3:-awmabfuhr}"
# Gruppe 18 (1.4.26; A2): der Ordnername darf keinen Pfadtrenner tragen, sonst griffen cp/rm daneben - dieselbe
# Schranke wie preinstall.sh.
case "$PFOLDER" in
    ''|*/*|*..*) echo "<WARNING> Unzulaessiger Ordnername '$PFOLDER' - nichts angefasst."; exit 2 ;;
esac
BASE="${ARGV5:-$LBHOMEDIR}"
# Die Wurzel: $5 (vom Installer) oder $LBHOMEDIR, wenn dort config/plugins
# und data/plugins liegen - sonst vom eigenen Ablageort AUFWAERTS SUCHEN, bis
# ein Verzeichnis config/plugins, data/plugins UND config/system/general.json
# traegt. Keine feste Ebenenzahl und kein fest verdrahteter Systempfad danach.
#
# Bis 1.4.12 stand hier nur BASE="${5:-$LBHOMEDIR}", ohne jede Pruefung. Ohne
# beides wurden die Pfade ab der Laufwerkswurzel gebildet (/config/plugins/...,
# /data/plugins/...), und das Skript meldete trotzdem <OK> bzw. <INFO> (in WSL
# gemessen, Pruefung-AWM-Abfuhr-1.4.13, Faelle H3 bis H12 und C11 bis C14).
# general.json ist die Bedingung aus dem Raumklima-Vorfall (Regeln/06): ein
# LoxBerry hat die Datei immer, ein Pruefstandsrest nie. Findet sich nichts,
# wird GEWARNT statt vollzogen. Bauart Spotpreis-Octopus 1.1.12.
awm_wurzel_suchen() {
    awm_v=$(cd "$1" 2>/dev/null && pwd -P) || return 1
    awm_i=0
    while [ -n "$awm_v" ] && [ "$awm_v" != "/" ] && [ "$awm_i" -lt 8 ]; do
        if [ -d "$awm_v/config/plugins" ] && [ -d "$awm_v/data/plugins" ] \
           && [ -f "$awm_v/config/system/general.json" ]; then
            echo "$awm_v"
            return 0
        fi
        awm_v=$(dirname "$awm_v")
        awm_i=$((awm_i + 1))
    done
    return 1
}
if [ -z "$BASE" ] || [ ! -d "$BASE/config/plugins" ] || [ ! -d "$BASE/data/plugins" ]; then
    BASE=$(awm_wurzel_suchen "$(dirname "$(readlink -f "$0")")") || BASE=""
fi
if [ -z "$BASE" ]; then
    echo "<WARNING> Es wurde kein LoxBerry-Wurzelverzeichnis gefunden: weder als"
    echo "<WARNING> fuenftes Argument noch in \$LBHOMEDIR, und oberhalb von"
    echo "<WARNING> $(dirname "$(readlink -f "$0")") traegt kein Verzeichnis"
    echo "<WARNING> config/plugins, data/plugins und config/system/general.json."
    echo "<WARNING> Es wurde nichts gesichert."
    exit 2
fi

# ---------- I1: Marke "Aktualisierung laeuft" - als Erstes ----------
# Entscheidung 1 (29.09.2026): postinstall.sh spielt Zweitschrift und
# Kalenderbestand NUR zurueck, wenn diese Marke liegt - ohne Altersvergleich.
# Bis 1.4.14 gab es sie nicht, und eine Neuinstallation holte Aktionstoken und
# Kalenderadresse einer frueheren Installation zurueck (Installer-Pruefer,
# Fall D). cron.php laesst den Takt aus, solange sie liegt (M10); postupgrade.sh
# raeumt sie ab. Sie liegt NEBEN dem Datenordner, weil purge_installation den
# Ordner selbst loescht. Laesst sie sich nicht anlegen, hielte postinstall.sh
# das Update fuer eine Neuinstallation und legte die Einstellungen beiseite -
# deshalb Abbruch mit rc 2, vor purge_installation (Bauform KODI-NG 1.2.12,
# APC-UPS 1.2.14). Vorher festhalten, ob schon eine Marke lag: dann hat ein
# frueherer Versuch DIESES Updates abgebrochen (I3).
MARKE="$BASE/data/plugins/$PFOLDER.upgrade_laeuft"
AWM_MARKE_VORHER=0
[ -f "$MARKE" ] && AWM_MARKE_VORHER=1
mkdir -p "$BASE/data/plugins" 2>/dev/null
# In geschweiften Klammern: sonst schreibt die Schale ihre eigene Meldung
# ("cannot create ...") am 2>/dev/null vorbei ins Protokoll.
{ date +%s > "$MARKE"; } 2>/dev/null
if ! grep -qx '[0-9][0-9]*' "$MARKE" 2>/dev/null; then
    echo "<FAIL> Die Marke $MARKE liess sich nicht anlegen."
    echo "<FAIL> Ohne sie hielte postinstall.sh dieses Update fuer eine Neuinstallation"
    echo "<FAIL> und legte die Einstellungen beiseite. Die Aktualisierung wird"
    echo "<FAIL> abgebrochen; die bisherige Fassung bleibt unveraendert installiert."
    exit 2
fi
# ---------- Update-Schutz (05.11.2026, Bauart Govee 0.9.34) ----------
# plugininstall.pl bricht nur bei Rueckgabewert >1 vor purge_installation ab. Die Kopie entsteht als <Ziel>.neu.<pid>, traegt 0600,
# BEVOR Inhalt hineinkommt, wird mit cmp verglichen und erst dann per mv an ihren Platz gestellt: eine heile Sicherung bleibt heil.
ZS_FEHL=""
zs_hinlegen() {   # $1 Quelle, $2 Ziel
    [ -d "$2" ] && return 1
    zs_neu="$2.neu.$$"
    rm -f "$zs_neu" 2>/dev/null
    if { : > "$zs_neu"; } 2>/dev/null && chmod 600 "$zs_neu" 2>/dev/null \
       && cp "$1" "$zs_neu" 2>/dev/null && cmp -s "$1" "$zs_neu" \
       && mv -f "$zs_neu" "$2" 2>/dev/null; then
        return 0
    fi
    rm -f "$zs_neu" 2>/dev/null
    return 1
}
zs_sichere() {   # $1 Quelle, $2 Ziel: fehlt die Datei oder ist sie leer, ist ein Fehlschlag keiner
    [ -f "$1" ] || return 0
    zs_hinlegen "$1" "$2" && return 0
    [ -s "$1" ] || return 1
    echo "<WARNING> $(basename "$1") liess sich nicht sichern ($2)."
    ZS_FEHL="$ZS_FEHL $(basename "$1")"
    return 1
}
zs_schluss() {   # Fehlschlag gesammelt: Marke weg, Abbruch vor purge_installation
    [ -n "$ZS_FEHL" ] || return 0
    echo "<FAIL> Nicht gesichert:$ZS_FEHL - die Aktualisierung wird abgebrochen, damit der Purge die Originale nicht loescht."
    echo "<FAIL> Die bisherige Fassung bleibt installiert. Bitte Platz und Rechte unter config/plugins und data/plugins pruefen."
    [ "$AWM_MARKE_VORHER" = 1 ] || rm -f "$MARKE" 2>/dev/null
    exit 2
}

# ---------- Gruppe 1 / MQTT (1.4.25): die Befehlsbruecke anhalten ----------
# Erst jetzt, da die Upgrade-Marke liegt: der Waechter im Minutenlauf startet sie dann nicht neu, und
# befehlsbruecke.sh start lehnt waehrend der Marke ab (Bruecken-Bericht Abschnitt 6). stop beendet Dienst
# und mosquitto_sub und zaehlt argumentweise nach. Bis 1.4.24 hatte die Linie keinen Dauerdienst - beim
# Update von dort fehlt die Datei, und es geschieht nichts.
BBSH="$BASE/bin/plugins/$PFOLDER/befehlsbruecke.sh"
if [ -f "$BBSH" ]; then
    timeout 40 bash "$BBSH" stop 2>&1 | sed 's/^/<INFO> /'
fi

# Sechstes Argument, wenn es da ist; sonst der alte Weg ueber das
# Arbeitsverzeichnis, in dem der Installer uns startet.
if [ -n "$ARGV6" ] && [ -d "$ARGV6" ]; then
    TMPF="$ARGV6"
else
    TMPF="$PWD/$ARGV1"
fi

mkdir -p "$TMPF" 2>/dev/null

zs_sichere "$BASE/config/plugins/$PFOLDER/awm.json" "$TMPF/awm.json"
cp -p "$BASE/log/plugins/$PFOLDER/awm.log" "$TMPF/awm.log" 2>/dev/null

# Alle Kalender, egal wie viele
for f in "$BASE/data/plugins/$PFOLDER"/kalender_*.ics; do
    [ -f "$f" ] || continue
    zs_sichere "$f" "$TMPF/$(basename "$f")"
done

# Dauerhafte Sicherung ausserhalb des Plugin-Ordners. Sie ueberlebt auch ein
# Update, bei dem das Zwischenverzeichnis verlorengeht. NICHT unter
# data/plugins/<ordner> - genau das loescht der Installer im Schritt
# "Removing old installation", eine Sekunde nachdem preupgrade es hinschreibt.
BKDIR="$BASE/config/plugins/$PFOLDER.backup.ics"
# I3 (Entscheidung 1): einen alten Bestand wegraeumen, BEVOR der neue angelegt
# wird. Bis 1.4.14 blieb eine kalender_3.ics aus einem frueheren Vorgang in
# $BKDIR liegen und kam mit dem Update zurueck - awm.php?cal=3 meldete danach
# OK=1 mit einem Termin von 2024 (Installer-Pruefer, Fall E). Ausnahme: die
# Marke lag schon vor diesem Lauf (abgebrochener Versuch dieses Updates) -
# dann ist der Bestand dessen Abschrift und bleibt.
if [ "$AWM_MARKE_VORHER" != "1" ] && [ -d "$BKDIR" ]; then
    for f in "$BKDIR"/kalender_*.ics; do
        { [ -e "$f" ] || [ -L "$f" ]; } || continue
        rm -f "$f" 2>/dev/null
    done
fi
mkdir -p "$BKDIR" 2>/dev/null
for f in "$BASE/data/plugins/$PFOLDER"/kalender_*.ics; do
    [ -f "$f" ] && [ -s "$f" ] || continue
    zs_sichere "$f" "$BKDIR/$(basename "$f")"
done

zs_schluss
# befehle/ ueberlebt das Update bewusst nicht: die Befehlsbruecke legt den Ordner samt Optionsdatei beim
# Start neu an (Regeln/06, Entscheidung des Hausherrn 15.11.2026). Alles andere im Datenordner traegt der
# Baustein unten ueber das Update.
UPGD_OHNE="befehle"
# [upgrade_daten] Gemeinsamer Baustein (Werkzeuge/gemeinsam/upgrade_daten.sh): den ganzen Datenordner
# [upgrade_daten] neben den Ordner sichern; misslingt das, bricht die Aktualisierung mit Rueckgabe 2 ab.
if [ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"; then
    upgrade_daten_sichern "$UPGD_ORDNER" "$UPGD_WURZEL" || exit 2
else
    echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt installiert."
    exit 2
fi
exit 0
