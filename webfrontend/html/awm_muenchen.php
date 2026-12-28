<?php
/** Muenchen: Kalenderlink des AWM fuers Folgejahr holen, Termine der Gelben Tonne (Ost und West) lesen. */

if (!defined('AWM_MUE_SEITE')) {
define('AWM_MUE_WIRT', 'https://www.awm-muenchen.de');
define('AWM_MUE_SEITE', AWM_MUE_WIRT . '/abfall-entsorgen/muelltonnen/abfuhrkalender');
define('AWM_MUE_FELD', 'tx_awmabfuhrkalender_abfuhrkalender');
define('AWM_GELB_OST', 'https://www.gelbe-tonne-muenchen-ost.de');
define('AWM_GELB_OST_SEITE', AWM_GELB_OST . '/abfuhrkalender');
define('AWM_GELB_OST_JS', AWM_GELB_OST . '/fileadmin/abfuhrkalender-gelbetonne/abfuhrkalender.js');
define('AWM_GELB_WEST', 'https://www.rmg-gmbh.de');
define('AWM_GELB_WEST_SEITE', AWM_GELB_WEST . '/gelber-sack/stadt-muenchen-west');
define('AWM_GELB_FEHLER_ABSTAND', 21600);
define('AWM_GELB_WEST_BEZIRKE', '06,07,08,09,10,19,20,21,22,23,24,25');
}

/* ---------------- AWM: Formular der Abfuhrkalender-Seite ---------------- */

/** Die Angaben eines AWM-Links: array(Feldpfad => Wert), z. B. 'leerungszyklus.R' => '1/2;U'. */
function awm_mue_angaben($url)
{
    $aus = array();
    $frage = (string) parse_url((string) $url, PHP_URL_QUERY);
    foreach (explode('&', html_entity_decode($frage, ENT_QUOTES, 'UTF-8')) as $teil) {
        $x = explode('=', $teil, 2);
        $pfad = awm_mue_pfad(rawurldecode(str_replace('+', ' ', $x[0])));
        if ($pfad !== '') { $aus[$pfad] = rawurldecode(str_replace('+', ' ', isset($x[1]) ? $x[1] : '')); }
    }
    return $aus;
}

function awm_mue_pfad($name)
{
    if (strpos($name, AWM_MUE_FELD . '[') !== 0 || !preg_match_all('/\[([^\]]*)\]/', $name, $m)) { return ''; }
    return implode('.', $m[1]);
}

function awm_mue_attribute($tag)
{
    $aus = array();
    preg_match_all('/([\w:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $tag, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        $aus[strtolower($x[1])] = html_entity_decode($x[2] !== '' ? $x[2] : (isset($x[3]) ? $x[3] : ''), ENT_QUOTES, 'UTF-8');
    }
    return $aus;
}

/** Das Kalenderformular der Seite: array(ziel, felder = Name => array(art, wert, wahl)) oder null. */
function awm_mue_formular($html)
{
    if (!preg_match('#(<form\b[^>]*\bid="abfuhrkalender"[^>]*>)(.*?)</form>#s', (string) $html, $m)) { return null; }
    $kopf = awm_mue_attribute($m[1]);
    $felder = array();
    preg_match_all('#<input\b[^>]*>|<select\b[^>]*>.*?</select>#s', $m[2], $tags);
    foreach ($tags[0] as $tag) {
        $a = awm_mue_attribute(substr($tag, 0, strpos($tag, '>') + 1));
        $name = isset($a['name']) ? $a['name'] : '';
        if ($name === '') { continue; }
        $wert = isset($a['value']) ? $a['value'] : '';
        if (stripos($tag, '<select') === 0) {
            $wahl = array();
            preg_match_all('#<option\b[^>]*>#', $tag, $o);
            foreach ($o[0] as $x) {
                $x = awm_mue_attribute($x);
                if (isset($x['value']) && $x['value'] !== '') { $wahl[] = $x['value']; }
            }
            $felder[$name] = array('art' => 'wahl', 'wert' => '', 'wahl' => $wahl);
            continue;
        }
        $art = strtolower(isset($a['type']) ? $a['type'] : 'text');
        if (in_array($art, array('submit', 'button', 'image', 'reset', 'checkbox'), true)) { continue; }
        if ($art === 'radio') {
            $bisher = isset($felder[$name]) && $felder[$name]['art'] === 'wahl' ? $felder[$name]['wahl'] : array();
            $felder[$name] = array('art' => 'wahl', 'wert' => '', 'wahl' => array_merge($bisher, array($wert)));
        } else {
            $felder[$name] = array('art' => $art === 'hidden' ? 'fest' : 'text', 'wert' => $wert, 'wahl' => array());
        }
    }
    return $felder && isset($kopf['action']) ? array('ziel' => $kopf['action'], 'felder' => $felder) : null;
}

/** Formular mit den Angaben des bisherigen Links ausfuellen; false und $grund, wenn etwas zu entscheiden waere. */
function awm_mue_ausfuellen(array $formular, array $alt, &$grund)
{
    $aus = array();
    foreach ($formular['felder'] as $name => $f) {
        $pfad = awm_mue_pfad($name);
        $war = isset($alt[$pfad]) ? $alt[$pfad] : '';
        if ($f['art'] === 'fest') {
            $aus[$name] = $f['wert'];
        } elseif ($f['art'] === 'wahl' && !in_array($war, $f['wahl'], true)) {
            if (count($f['wahl']) !== 1) { $grund = 'WAHL'; return false; }
            $aus[$name] = $f['wahl'][0];
        } elseif ($war === '') {
            $grund = 'SEITE';
            return false;
        } else {
            $aus[$name] = $war;
        }
    }
    return $aus;
}

/** Alle iCal-Links der Ergebnisseite: Liste von array(url, angaben). */
function awm_mue_links($html)
{
    $aus = array();
    preg_match_all('#\bhref=(?:"([^"]*)"|\'([^\']*)\')#', (string) $html, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        $u = html_entity_decode($x[1] !== '' ? $x[1] : (isset($x[2]) ? $x[2] : ''), ENT_QUOTES, 'UTF-8');
        if (strpos($u, AWM_MUE_FELD) === false) { continue; }
        if (substr($u, 0, 1) === '/' && substr($u, 1, 1) !== '/') { $u = AWM_MUE_WIRT . $u; }
        $a = awm_mue_angaben($u);
        if (strpos($u, AWM_MUE_WIRT . '/') === 0 && isset($a['section'], $a['year']) && $a['section'] === 'ics') {
            $aus[$u] = array('url' => $u, 'angaben' => $a);
        }
    }
    return array_values($aus);
}

/** Den Link des Jahres heraussuchen; bei mehreren den, der sonst dem bisherigen gleicht. */
function awm_mue_link_waehlen(array $links, array $alt, $jahr, &$grund)
{
    $rest = function (array $a) { unset($a['year']); ksort($a); return $a; };
    $treffer = array();
    foreach ($links as $l) {
        if ($l['angaben']['year'] !== (string) $jahr) { continue; }
        if ($rest($l['angaben']) === $rest($alt)) { return $l['url']; }
        $treffer[] = $l['url'];
    }
    if (count($treffer) === 1) { return $treffer[0]; }
    $grund = $treffer ? 'WAHL' : 'JAHR';
    return '';
}

/** Die Seite mit den iCal-Links holen: Startseite, Adresse, je nach Haus noch Leerungstakt oder Standplatz. */
function awm_mue_ergebnis(array $alt, $seite, $holen, &$grund)
{
    $html = $holen($seite, null, $grund);
    for ($i = 0; $html !== false && $i < 6; $i++) {
        $links = awm_mue_links($html);
        if ($links) { return $links; }
        $f = awm_mue_formular($html);
        if ($f === null) { $grund = 'SEITE'; return false; }
        if ($i > 0 && isset($f['felder'][AWM_MUE_FELD . '[strasse]']) && $f['felder'][AWM_MUE_FELD . '[strasse]']['art'] === 'text') {
            $grund = 'ADRESSE';
            return false;
        }
        $daten = awm_mue_ausfuellen($f, $alt, $grund);
        if ($daten === false) { return false; }
        $ziel = substr($f['ziel'], 0, 1) === '/' ? AWM_MUE_WIRT . $f['ziel'] : $f['ziel'];
        if (strpos($ziel, AWM_MUE_WIRT . '/') !== 0) { $grund = 'SEITE'; return false; }
        $html = $holen($ziel, $daten, $grund);
    }
    if ($html !== false) { $grund = 'SEITE'; }
    return false;
}

/** Jahr, fuer das ein Nachfolger des AWM-Links gesucht wird. */
function awm_mue_zieljahr(array $alt)
{
    return max((int) date('Y'), (isset($alt['year']) ? (int) $alt['year'] : (int) date('Y')) + 1);
}

/** Rueckfallebene der Jahres-Erneuerung (awm_renew_strategien()): array(Link, ICS, Grund). */
function awm_renew_formular_awm($url, $cal = 1)
{
    $alt = awm_mue_angaben($url);
    if (empty($alt['strasse']) || empty($alt['hausnummer'])) { return array('', '', 'LINK'); }
    $grund = '';
    $holen = function ($u, $daten, &$g) {
        $text = awm_http_get($u, 15, $netz, $status, $daten);
        if ($text === false) { $g = 'NETZ'; awm_log('AWM-Seite: ' . $netz); }
        return $text;
    };
    $teile = parse_url($url);
    $seite = AWM_MUE_WIRT . (isset($teile['path']) ? $teile['path'] : '');
    $links = awm_mue_ergebnis($alt, $seite, $holen, $grund);
    if ($links === false && in_array($grund, array('NETZ', 'SEITE'), true) && $seite !== AWM_MUE_SEITE) {
        $links = awm_mue_ergebnis($alt, AWM_MUE_SEITE, $holen, $grund);
    }
    if ($links === false) { return array('', '', $grund); }
    $neu = awm_mue_link_waehlen($links, $alt, awm_mue_zieljahr($alt), $grund);
    if ($neu === '') { return array('', '', $grund); }
    $ics = awm_renew_test($neu, $grund);
    return $ics === '' ? array('', '', $grund) : array($neu, $ics, '');
}

/* ---------------- Gelbe Tonne: Anschrift und Strassenverzeichnis ---------------- */

/** 'Strasse 12a' oder 'Strasse 25-27' zerlegen: array(Strasse, Nummer, Zusatz, bis Nummer, bis Zusatz), 0 = keine. */
function awm_gelb_anschrift($text)
{
    $text = trim(preg_replace(array('/\s+/u', '/,?\s+\d{5}\b\D*$/u'), array(' ', ''), (string) $text));
    if (preg_match('/^(.*?\p{L}[^\d\/]*?)\s*(\d{1,4})\s*([a-z]?)(?:\s*(?:-|–|\/|\+|&|und|bis)\s*(?:(\d{1,4})\s*([a-z]?)|[a-z]))?(?:\s+1\/[234])?(?:,?\s+\p{L}[\p{L}. ]*)?$/iu', $text, $m)) {
        return array(trim($m[1], ' ,'), (int) $m[2], strtolower($m[3]),
            isset($m[4]) ? (int) $m[4] : 0, isset($m[5]) ? strtolower($m[5]) : '');
    }
    return array($text, 0, '', 0, '');
}

/** Schreibweise vereinheitlichen: Strasse/Str., Platz/Pl., Umlaute, Bindestriche. */
function awm_gelb_norm($text)
{
    $text = strtr((string) $text, array('ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue',
                                        '–' => '-', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'ó' => 'o', 'ç' => 'c'));
    $text = preg_replace(array('/strasse\b/', '/str\./', '/platz\b/', '/pl\./'), array('str', 'str', 'pl', 'pl'), strtolower($text));
    return preg_replace('/[^a-z0-9]/', '', $text);
}

/**
 * Trifft eine Bereichsangabe die Hausnummer? 3 = genau, 2 = bis "Ende" oder Zusatzbuchstabe an der oberen Grenze,
 * 1 = ganze Strasse, 0 = nein, -1 = nicht lesbar. Gleiche gerade/ungerade Grenzen gelten nur fuer diese Strassenseite;
 * $weit (Verzeichnis West): ein einzelner Bereich gilt mit Stufe 2 auch fuer die Gegenseite.
 */
function awm_gelb_bereich($angabe, $nr, $zusatz, $weit = false)
{
    $angabe = trim(strtr((string) $angabe, array('–' => '-', '—' => '-')), " \t()");
    if ($angabe === '' || strcasecmp($angabe, 'Komplett') === 0) { return 1; }
    if ($nr <= 0) { return 0; }
    $stelle = function ($n, $b) { return (int) $n * 30 + ($b === '' ? 0 : ord(strtolower($b)) - 96); };
    $hier = $stelle($nr, $zusatz);
    $gelesen = false;
    $stufe = 0;
    $weit = $weit && preg_match_all('/\d\s*[a-z]?\s*(?:-|bis\b)\s*\d/i', $angabe) === 1;
    foreach (explode(',', $angabe) as $teil) {
        $teil = trim(preg_replace('/\bNr\.?\s*/i', '', $teil));
        if (preg_match('/^bis\s+(\d+)\s*([a-z]?)\b/i', $teil, $m)) {
            list($a, $e, $offen) = array(0, $stelle($m[1], $m[2]), $m[2] === '');
        } elseif (preg_match('/^(\d+)\s*([a-z]?)\s*(?:-|bis\b)\s*(?:(\d+)\s*([a-z]?)\b|E\w*)/i', $teil, $m)) {
            $ende = isset($m[3]) && $m[3] !== '';
            $a = $stelle($m[1], $m[2]);
            $e = $ende ? $stelle($m[3], $m[4]) : PHP_INT_MAX;
            $seite = !$ende || (int) $m[1] % 2 === (int) $m[3] % 2;
            $offen = $ende && $m[4] === '';
            if ($seite && $nr % 2 !== (int) $m[1] % 2) {
                $gelesen = true;
                if ($weit && $ende && $hier >= $a && $hier <= $e) { $stufe = max($stufe, 2); }
                continue;
            }
        } elseif (preg_match('/^(\d+)\s*([a-z]?)\b/i', $teil, $m)) {
            $a = $e = $stelle($m[1], $m[2]);
            $offen = $m[2] === '';
        } else {
            continue;
        }
        $gelesen = true;
        if ($hier >= $a && $hier <= $e) { $stufe = max($stufe, $a === 0 || $e === PHP_INT_MAX ? 2 : 3); }
        if ($offen && $hier > $e && $hier < $e + 30) { $stufe = max($stufe, 2); }
    }
    return $gelesen ? $stufe : -1;
}

/**
 * Die Anschrift in einem Verzeichnis suchen. $zeilen: Liste von array(strasse, angabe, gebiet). Rueckgabe array(Stufe,
 * Gebiete, alle Gebiete der Strasse => Abschnitte). Nur ein geschlossener Bereich (Stufe 3) schliesst die anderen
 * Gebiete aus: die Abschnitte gelten je Stadtbezirk, "bis Nr. 165" sagt nichts ueber den Nachbarbezirk.
 */
function awm_gelb_suchen(array $zeilen, $text)
{
    list($strasse, $nr, $zusatz, $nr2, $zusatz2) = awm_gelb_anschrift($text);
    $kurz = awm_gelb_norm($strasse);
    $stufen = array();
    $auswahl = array();
    foreach ($zeilen as $z) {
        if ($kurz === '' || awm_gelb_norm($z[0]) !== $kurz) { continue; }
        $west = strncmp($z[2], 'west/', 5) === 0;
        $stufe = awm_gelb_bereich($z[1], $nr, $zusatz, $west);
        $stufe2 = $nr2 > 0 ? awm_gelb_bereich($z[1], $nr2, $zusatz2, $west) : $stufe;
        $s = isset($stufen[$z[2]]) ? $stufen[$z[2]] : array(0, 0);
        $stufen[$z[2]] = array(max($s[0], $stufe), max($s[1], $stufe2));
        $namen = array(isset($auswahl[$z[2]]) ? $auswahl[$z[2]] : '', strcasecmp($z[1], 'Komplett') === 0 ? '' : $z[1]);
        $auswahl[$z[2]] = implode('; ', array_filter($namen, 'strlen'));
    }
    $stufen = array_filter(array_map('min', $stufen));
    $beste = $stufen ? max($stufen) : 0;
    $gebiete = $beste < 3 ? $stufen : array_filter($stufen, function ($s) { return $s === 3; });
    return array($beste, array_map('strval', array_keys($gebiete)), $auswahl);
}

/** Sind das die Termine eines Jahres im 14-Tage-Takt (Feiertage verschieben um einzelne Tage)? */
function awm_gelb_tage_ok(array $tage)
{
    $vor = null;
    foreach ($tage as $t) {
        $n = awm_tagnummer($t);
        if ($n < 0 || ($vor !== null && ($n - $vor < 11 || $n - $vor > 17))) { return false; }
        $vor = $n;
    }
    return count($tage) >= 24 && count($tage) <= 28;
}

/* ---------------- Gelbe Tonne Ost: eine Skriptdatei mit Verzeichnis und Terminen ---------------- */

/** Den Zeichenkettenwert lesen, der an der Stelle $von mit einem Anfuehrungszeichen beginnt. */
function awm_gelb_js_text($js, $von)
{
    $i = $von + 1;
    while (($e = strpos($js, '"', $i)) !== false) {
        $z = 0;
        while ($js[$e - 1 - $z] === '\\') { $z++; }
        if ($z % 2 === 0) { return json_decode(substr($js, $von, $e - $von + 1)); }
        $i = $e + 1;
    }
    return null;
}

/** array(zeilen, tage = Bezirk => Liste Ymd) oder null. */
function awm_gelb_ost_lesen($js)
{
    $v = strpos((string) $js, '"Bezirk;');
    $k = strpos((string) $js, '"BEGIN:VCALENDAR\\n');
    $liste = $v === false ? null : awm_gelb_js_text($js, $v);
    $ics = $k === false ? null : awm_gelb_js_text($js, $k);
    if (!is_string($liste) || !is_string($ics)) { return null; }
    $zeilen = array();
    foreach (array_slice(explode("\n", $liste), 1) as $z) {
        $z = array_map('trim', explode(';', $z));
        if (count($z) >= 3 && ctype_digit($z[0]) && $z[1] !== '') { $zeilen[] = array($z[1], $z[2], $z[0]); }
    }
    $tage = array();
    foreach (array_slice(explode('BEGIN:VEVENT', $ics), 1) as $ev) {
        if (preg_match('/^SUMMARY:(\d+)\s*$/m', $ev, $s) && preg_match('/^DTSTART[^:\r\n]*:(\d{8})/m', $ev, $d)) {
            $tage[$s[1]][$d[1]] = 1;
        }
    }
    foreach ($tage as $b => $t) {
        ksort($t);
        $tage[$b] = array_map('strval', array_keys($t));
        $jahre = array();
        foreach ($tage[$b] as $x) { $jahre[substr($x, 0, 4)][] = $x; }
        foreach ($jahre as $x) { if (!awm_gelb_tage_ok($x)) { return null; } }
    }
    foreach ($zeilen as $z) { if (!isset($tage[$z[2]])) { return null; } }
    return $zeilen ? array('zeilen' => $zeilen, 'tage' => $tage) : null;
}

/* ---------------- Gelbe Tonne West: je Stadtbezirk ein PDF ---------------- */

/** Objekt $n eines PDF mit einfacher Querverweistabelle; $strom = entpackter Datenstrom. */
function awm_pdf_objekt($pdf, array $lage, $n, &$strom = null)
{
    $strom = null;
    if (!isset($lage[$n]) || !preg_match('/\G' . (int) $n . ' 0 obj\s*/A', $pdf, $m, 0, $lage[$n])) { return ''; }
    $a = $lage[$n] + strlen($m[0]);
    $e = strpos($pdf, 'endobj', $a);
    $s = strpos($pdf, 'stream', $a);
    if ($e === false) { return ''; }
    if ($s === false || $s > $e) { return substr($pdf, $a, $e - $a); }
    $kopf = substr($pdf, $a, $s - $a);
    if (!preg_match('/\/Length (\d+)(?! \d+ R)/', $kopf, $l) || (int) $l[1] > 4194304) { return ''; }
    $s += substr($pdf, $s + 6, 2) === "\r\n" ? 8 : 7;
    $roh = substr($pdf, $s, (int) $l[1]);
    $strom = strpos($kopf, '/FlateDecode') === false ? $roh : @gzuncompress($roh, 1048576);
    return $kopf;
}

/** Zeichentabelle (ToUnicode): array(Bytes je Zeichen, Code => Text). */
function awm_pdf_zeichen($cmap)
{
    $aus = array();
    $text = function ($hex) { return (string) @iconv('UTF-16BE', 'UTF-8', (string) pack('H*', $hex)); };
    $breite = preg_match('/begincodespacerange\s*<([0-9A-F]+)>/i', $cmap, $m) ? (int) (strlen($m[1]) / 2) : 1;
    preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $b);
    foreach ($b[1] as $x) {
        preg_match_all('/<([0-9A-F]+)>\s*<([0-9A-F]+)>/i', $x, $z, PREG_SET_ORDER);
        foreach ($z as $y) { $aus[hexdec($y[1])] = $text($y[2]); }
    }
    preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $b);
    foreach ($b[1] as $x) {
        preg_match_all('/<([0-9A-F]+)>\s*<([0-9A-F]+)>\s*<([0-9A-F]+)>/i', $x, $z, PREG_SET_ORDER);
        foreach ($z as $y) {
            $von = hexdec($y[1]);
            for ($i = $von; $i <= hexdec($y[2]) && $i - $von < 256; $i++) {
                $aus[$i] = $text(substr($y[3], 0, -4) . sprintf('%04X', hexdec(substr($y[3], -4)) + $i - $von));
            }
        }
    }
    return array(max(1, $breite), $aus);
}

/** Texte je Seite in Lesefolge: Liste von Seiten mit array(Text, Schrift). Nur Chrome-Ausdrucke; sonst null. */
function awm_pdf_texte($pdf)
{
    if (!preg_match('/startxref\s+(\d+)\s+%%EOF\s*\z/', substr($pdf, -64), $m)
        || !preg_match('/\Gxref\s+0 (\d+)\s+/A', $pdf, $k, 0, min((int) $m[1], strlen($pdf)))) { return null; }
    $lage = array();
    $a = (int) $m[1] + strlen($k[0]);
    if ((int) $k[1] * 20 > strlen($pdf) - $a) { return null; }
    for ($i = 0; $i < (int) $k[1]; $i++) {
        $z = substr($pdf, $a + 20 * $i, 20);
        if (substr($z, 17, 1) === 'n') { $lage[$i] = (int) substr($z, 0, 10); }
    }
    $schrift = array();
    $seiten = array();
    foreach (array_keys($lage) as $n) {
        $seite = awm_pdf_objekt($pdf, $lage, $n);
        if (!preg_match('/\/Type\s*\/Page\b/', $seite) || !preg_match('/\/Contents (\d+) 0 R/', $seite, $c)) { continue; }
        if (count($seiten) >= 2) { return null; }
        preg_match_all('/\/(F\d+) (\d+) 0 R/', $seite, $fs, PREG_SET_ORDER);
        foreach ($fs as $f) {
            if (isset($schrift[$f[1]])) { continue; }
            $o = awm_pdf_objekt($pdf, $lage, (int) $f[2]);
            if (preg_match('/\/ToUnicode (\d+) 0 R/', $o, $u)) {
                awm_pdf_objekt($pdf, $lage, (int) $u[1], $cmap);
                $schrift[$f[1]] = awm_pdf_zeichen((string) $cmap);
            }
        }
        awm_pdf_objekt($pdf, $lage, (int) $c[1], $inhalt);
        if (!is_string($inhalt)) { return null; }
        $texte = array();
        $art = '';
        $satz = null;
        $zeile = null;
        $ligatur = false;
        preg_match_all('/\/(F\d+) [\d.]+ Tf|1 0 0 -1 [\d.-]+ ([\d.-]+) Tm|<([0-9A-Fa-f]+)> Tj|\/MCID (\d+) ?>>\s*BDC|\/ActualText \(([A-Za-z]+)\) ?>>\s*BDC|\b(?:EMC|BDC|BMC)\b/', $inhalt, $t, PREG_SET_ORDER);
        foreach ($t as $x) {
            if (!empty($x[1])) {
                $art = $x[1];
            } elseif (isset($x[2]) && $x[2] !== '') {
                if ($satz !== null && $zeile !== null && $zeile !== $x[2] && !preg_match('/[\s–-]$/u', $satz)) { $satz .= ' '; }
                $zeile = $x[2];
            } elseif (isset($x[3]) && $x[3] !== '') {
                if ($ligatur) { continue; }
                if (!isset($schrift[$art])) { return null; }
                list($breite, $zeichen) = $schrift[$art];
                foreach (str_split($x[3], 2 * $breite) as $h) {
                    if (!isset($zeichen[hexdec($h)])) { return null; }
                    $satz .= $zeichen[hexdec($h)];
                }
            } elseif (isset($x[5])) {
                $satz .= $x[5];
                $ligatur = true;
            } elseif ($ligatur) {
                $ligatur = false;
            } elseif ($x[0] === 'BDC' || $x[0] === 'BMC') {
                return null;
            } else {
                if ($satz !== null && trim($satz) !== '') { $texte[] = array(trim($satz), $art); }
                $satz = isset($x[4]) && $x[4] !== '' ? '' : null;
                $zeile = null;
            }
        }
        $seiten[] = $texte;
    }
    return $seiten;
}

/** Touren eines Stadtbezirks: Liste von array(nr, tag, tage, strassen = Liste array(Strasse, Angabe)) oder null und $grund. */
function awm_gelb_west_lesen($pdf, $jahr, &$grund = '')
{
    $grund = '';
    $seiten = awm_pdf_texte((string) $pdf);
    if (!$seiten || count($seiten) !== 2) { $grund = 'Aufbau der PDF-Datei'; return null; }
    $tage = 'Montag|Dienstag|Mittwoch|Donnerstag|Freitag|Samstag';
    $monate = array_flip(array('Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'));
    $touren = array();

    $nr = 0;
    $kopf = '';
    $art = '';
    $soll = -1;
    $strasse = function ($s) { return preg_match('/^(.*?)\s*\((.*)\)$/u', $s, $m) ? array($m[1], $m[2]) : array($s, ''); };
    foreach (array_merge($seiten[1], array(array('0', ''))) as $x) {
        list($text, $schrift) = $x;
        if ($soll >= 0 && ($art === '' || $schrift === $art)) {
            $art = $schrift;
            if ($text === '·') { continue; }
            $letzte = count($touren[$nr]['strassen']) - 1;
            if (preg_match('/^\((.*)\)$/u', $text, $m) && $letzte >= 0) {
                $touren[$nr]['strassen'][$letzte][1] = $m[1];
                continue;
            }
            $touren[$nr]['strassen'][] = $strasse($text);
            continue;
        }
        if ($soll >= 0 && count($touren[$nr]['strassen']) !== $soll) { $grund = 'Zahl der Strassen in Tour ' . $nr; return null; }
        $soll = -1;
        $art = '';
        $kopf .= ' ' . $text;
        if (preg_match('/(\d+) (' . $tage . ') (?:un)?gerade Woche (.*? )?(\d+) Straßen?$/', $kopf, $m)) {
            $nr = (int) $m[1];
            $soll = (int) $m[4];
            $touren[$nr] = array('nr' => $nr, 'tag' => $m[2], 'tage' => array(), 'strassen' => array());
            if ($m[3] !== '') {                    // Tour mit nur einer Strasse: der Name steht vor der Anzahl
                $touren[$nr]['strassen'][] = $strasse(trim($m[3]));
                $art = '-';
            }
            $kopf = '';
        }
    }

    $nr = 0;
    $kopf = '';
    $monat = -1;
    foreach ($seiten[0] as $x) {
        $kopf = substr($kopf . ' ' . $x[0], -160);
        if (preg_match('/ (\d+) (' . $tage . ') (?:un)?gerade Woche$/', $kopf, $m)) {
            $nr = (int) $m[1];
            $monat = -1;
            if (!isset($touren[$nr]) || $touren[$nr]['tag'] !== $m[2] || $touren[$nr]['tage']) { $grund = 'Kopf der Tour ' . $nr; return null; }
        } elseif (isset($monate[$x[0]])) {
            $monat = $monate[$x[0]];
        } elseif ($nr > 0 && $monat >= 0 && preg_match('/^(?:(Mo|Di|Mi|Do|Fr|Sa) )?(\d{1,2})\.$/', $x[0], $m)) {
            $tag = sprintf('%04d%02d%02d', $jahr, $monat + 1, (int) $m[2]);
            $soll = $m[1] !== '' ? $m[1] : substr($touren[$nr]['tag'], 0, 2);
            if (awm_tagnummer($tag) < 0 || $soll !== substr('MoDiMiDoFrSaSo', 2 * ((int) date('N', strtotime($tag)) - 1), 2)) {
                $grund = 'Wochentag am ' . $tag;
                return null;
            }
            $touren[$nr]['tage'][] = $tag;
        }
    }
    foreach ($touren as $t) {
        if (!awm_gelb_tage_ok($t['tage'])) { $grund = 'Termine der Tour ' . $t['nr']; return null; }
    }
    if (!$touren) { $grund = 'keine Tour gefunden'; }
    return $touren ? array_values($touren) : null;
}

/* ---------------- Gelbe Tonne: abrufen, zuordnen, speichern ---------------- */

/** Die geltende Anschrift: das Feld, sonst Strasse und Hausnummer aus dem AWM-Link. */
function awm_gelb_wirksam($feld, $url)
{
    if (trim((string) $feld) !== '' || strpos((string) $url, AWM_MUE_WIRT . '/') !== 0) { return trim((string) $feld); }
    $a = awm_mue_angaben($url);
    return trim((isset($a['strasse']) ? $a['strasse'] : '') . ' ' . (isset($a['hausnummer']) ? $a['hausnummer'] : ''));
}

/** Angabe eines Kalenders: array(text, gebiet, kennung) oder null, wenn die Gelbe Tonne dort aus ist. */
function awm_gelb_angabe($cal)
{
    $c = awm_cal($cal);
    if ($c === null || empty($c['gelb'])) { return null; }
    $text = awm_gelb_wirksam($c['gelb_adresse'], $c['url']);
    return array('text' => $text, 'anschrift' => awm_adresse_kennung($text), 'gebiet' => $c['gelb_gebiet'],
        'kennung' => awm_adresse_kennung($text . '|' . $c['gelb_gebiet']));
}

function awm_ist_gelb_gebiet($wert)
{
    return is_string($wert) && preg_match('#^(ost/\d{1,2}|west/\d{2}/\d{1,2})?\z#', $wert) === 1;
}

function awm_gelb_datei($cal = 1)
{
    return awm_datadir() . '/kalender_' . max(1, (int) $cal) . '_gelb.ics';
}

/** Stand der letzten Zuordnung; ohne 0600 waere die Auswahl der Strassenabschnitte fuer jeden lesbar. */
function awm_gelb_stand($cal = 1)
{
    $d = json_decode((string) @file_get_contents(awm_gelb_stand_datei($cal)), true);
    return (is_array($d) ? $d : array()) + awm_gelb_stand_leer();
}

function awm_gelb_stand_datei($cal = 1)
{
    return awm_datadir() . '/gelb_' . max(1, (int) $cal) . '.json';
}

function awm_gelb_stand_leer()
{
    return array('kennung' => '', 'gebiet' => '', 'text' => '', 'tag' => '', 'auswahl' => array(),
        'anschrift' => '', 'vorher' => '', 'vorkennung' => '', 'jahre' => array(), 'geraten' => 0, 'unklar' => 0, 'jahr' => '', 'jahr_offen' => '', 'jahr_grund' => '', 'bis' => '', 'gemeldet' => '',
        'ok' => 0, 'zeit' => 0, 'versuch' => 0, 'naechster' => 0, 'fehler' => 0, 'grund' => '', 'hinweis' => '');
}

/** Bezeichnung eines Gebiets in der Sprache der Oberflaeche; $bezirk = Name des Stadtbezirks (West). */
function awm_gelb_name($gebiet, $bezirk = '')
{
    $t = explode('/', $gebiet);
    if ($t[0] === 'ost') { return sprintf(awm_t('GELB.N_OST'), $t[1]); }
    return isset($t[2]) ? sprintf(awm_t('GELB.N_WEST'), trim((int) $t[1] . ' ' . $bezirk), $t[2]) : '';
}

/** Die Termine der Gelben Tonne als Serien mit fester Tonne; nur zur eingestellten Anschrift. */
function awm_gelb_termine($cal = 1)
{
    $a = awm_gelb_angabe($cal);
    $f = awm_gelb_datei($cal);
    if ($a === null || awm_datei_quelle($f) !== $a['kennung']) { return array(); }
    $aus = awm_series_datei($f, $cal);
    foreach ($aus as $i => $s) {
        $aus[$i]['eigen'] = 'wert';
        $aus[$i]['summary'] = awm_t_oder('GELB.TERMIN', 'Gelbe Tonne');
    }
    return $aus;
}

/** Gelesenes 20 Stunden merken: mehrere Kalender und Wiederholungen laden dieselben Dateien nicht erneut. */
function awm_gelb_gemerkt($name, $lesen)
{
    $f = awm_tmpdir() . '/gelb_' . $name . '.json';
    clearstatcache(true, $f);
    if (is_file($f) && time() - filemtime($f) < 72000) {
        $d = json_decode((string) @file_get_contents($f), true);
        if (is_array($d)) { return $d; }
    }
    $d = $lesen();
    if (is_array($d)) { awm_json_schreiben($f, $d); }
    return $d;
}

/** Quelle Ost: array(zeilen, tage, text) oder null; $grund NETZ oder DATEN. */
function awm_gelb_ost_holen(&$grund)
{
    return awm_gelb_gemerkt('ost', function () use (&$grund) {
        $seite = awm_http_get(AWM_GELB_OST_SEITE, 15, $netz);
        $js = AWM_GELB_OST_JS;
        if ($seite !== false && preg_match('#["\'](?:' . preg_quote(AWM_GELB_OST, '#') . ')?(/[^"\'\s]*abfuhrkalender\.js[^"\'\s]*)["\']#', $seite, $m)) {
            $js = AWM_GELB_OST . html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        $text = awm_http_get($js, 20, $netz);
        if ($text === false) { $grund = 'NETZ'; awm_log('Gelbe Tonne Ost: ' . $netz); return null; }
        $d = awm_gelb_ost_lesen($text);
        if ($d === null) { $grund = 'DATEN'; awm_log('Gelbe Tonne Ost: Verzeichnis oder Termine nicht lesbar'); return null; }
        $aus = array('zeilen' => array(), 'tage' => array(), 'text' => array());
        foreach ($d['zeilen'] as $z) { $aus['zeilen'][] = array($z[0], $z[1], 'ost/' . $z[2]); }
        foreach ($d['tage'] as $b => $t) {
            $aus['tage']['ost/' . $b] = $t;
            $aus['text']['ost/' . $b] = '';
        }
        return $aus;
    });
}

/** Quelle West: array(Jahr => array(zeilen, tage, text, bezirke)); $nur = Stadtbezirk, '' = alle. */
function awm_gelb_west_holen($nur, &$grund)
{
    $seite = awm_http_get(AWM_GELB_WEST_SEITE, 15, $netz);
    if ($seite === false) { $grund = 'NETZ'; awm_log('Gelbe Tonne West: ' . $netz); return null; }
    preg_match_all('#href="(?:' . preg_quote(AWM_GELB_WEST, '#') . ')?(/[^"]*Abfuhrkalender_(\d{4})_Gelbe_Tonne_(\d{2})_([^"/]+)\.pdf)"#', $seite, $m, PREG_SET_ORDER);
    $aus = array();
    $links = array();
    $jahr = $m ? max(array_column($m, 2)) : '';
    if ($jahr < date('Y')) {
        $grund = $m ? 'ENDE' : 'DATEN';
        awm_log('Gelbe Tonne West: ' . ($m ? 'die Seite nennt nur Abfuhrkalender bis ' . $jahr : 'keine Abfuhrkalender auf der Seite gefunden'));
        return null;
    }
    foreach ($m as $x) {
        if ($x[2] < date('Y')) { continue; }
        $aus += array($x[2] => array('zeilen' => array(), 'tage' => array(), 'text' => array(), 'bezirke' => array()));
        if ($nur === '' || $nur === $x[3]) { $links[$x[2] . '_' . $x[3]] = $x; }
    }
    foreach ($links as $kennung => $x) {
        $touren = awm_gelb_gemerkt('west_' . $kennung, function () use ($x, &$grund) {
            $pdf = awm_http_get(AWM_GELB_WEST . html_entity_decode($x[1], ENT_QUOTES, 'UTF-8'), 20, $netz);
            $t = $pdf === false ? null : awm_gelb_west_lesen($pdf, (int) $x[2], $netz);
            if ($t === null) { $grund = $pdf === false ? 'NETZ' : 'DATEN'; awm_log('Gelbe Tonne West, Stadtbezirk ' . $x[3] . ': ' . $netz); }
            return $t;
        });
        if (!is_array($touren)) { continue; }
        $aus[$x[2]]['bezirke'][] = $x[3];
        $name = str_replace('-', ' ', trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', awm_utf8(rawurldecode($x[4])))));
        foreach ($touren as $t) {
            $g = 'west/' . $x[3] . '/' . $t['nr'];
            $aus[$x[2]]['tage'][$g] = $t['tage'];
            $aus[$x[2]]['text'][$g] = $name;
            foreach ($t['strassen'] as $s) { $aus[$x[2]]['zeilen'][] = array($s[0], $s[1], $g); }
        }
    }
    return array_filter(array_column($aus, 'bezirke')) ? $aus : null;
}

/** Haeufigster Wochentag im laufenden (sonst im ersten) Jahr einer sortierten Terminliste, 1 = Montag. */
function awm_gelb_wochentag(array $tage)
{
    $jahr = $tage ? max(date('Y'), substr((string) reset($tage), 0, 4)) : '';
    $im = array_filter($tage, function ($t) use ($jahr) { return strncmp((string) $t, $jahr, 4) === 0; });
    $z = array_fill(1, 7, 0);
    foreach ($im ? $im : $tage as $t) { $z[(int) date('N', strtotime((string) $t))]++; }
    return (int) array_search(max($z), $z, true);
}

/**
 * Eine Anschrift einem Gebiet zuordnen. Dieselbe Strasse kann bei beiden Firmen stehen: dann zaehlt nur eine genaue
 * Hausnummernangabe, sonst entscheidet der Anwender ($gewaehlt); seine Wahl wird nie durch ein anderes Gebiet ersetzt.
 * Rueckgabe array(Gebiet, Grund, Auswahl, gewaehlt oder genau getroffen).
 */
function awm_gelb_zuordnen(array $quellen, $text, $gewaehlt)
{
    $treffer = array();
    $auswahl = array();
    foreach ($quellen as $q) {
        list($stufe, $gebiete, $alle) = awm_gelb_suchen($q['zeilen'], $text);
        $auswahl += $alle;
        if ($gebiete) { $treffer[] = array($stufe, $gebiete); }
    }
    if ($gewaehlt !== '' && $auswahl) {
        return isset($auswahl[$gewaehlt]) ? array($gewaehlt, '', $auswahl, true) : array('', 'GEWAEHLT', $auswahl, false);
    }
    if (!$treffer) { return array('', $auswahl ? 'HAUSNUMMER' : 'ADRESSE', $auswahl, false); }
    $genau = array_values(array_filter($treffer, function ($t) { return $t[0] >= 3; }));
    if (count($genau) === 1) { $treffer = $genau; }
    if (count($treffer) === 1 && count($treffer[0][1]) === 1) { return array($treffer[0][1][0], '', $auswahl, $treffer[0][0] >= 3); }
    return array('', 'WAHL', $auswahl, false);
}

/** Den naechsten Minutenlauf ermitteln lassen ("Jetzt abrufen"). Rueckgabe: wird er es tun? */
function awm_gelb_anstossen($cal = 1)
{
    $a = awm_gelb_angabe($cal);
    if ($a === null) { return false; }
    $s = awm_gelb_stand($cal);
    if ($s['kennung'] !== $a['kennung'] || $s['naechster'] <= time()) { return true; }
    if (time() - $s['versuch'] < AWM_SOFORT_ABSTAND) { return false; }
    $s['naechster'] = 0;
    return awm_json_schreiben(awm_gelb_stand_datei($cal), $s, 0600);
}

function awm_gelb_melden($cal, array $s, $schluessel)
{
    $c = awm_cal($cal);
    awm_notify($schluessel === 'gelbende' ? 6 : 4, sprintf(awm_t_oder('GELB.MELDUNG', 'Gelbe Tonne im Kalender „%s“: %s'), $c['name'], awm_gelb_text($s)), $schluessel . '_' . $cal);
}

/** Abrufen, wenn faellig (Minutenlauf). Rueckgabe: Stand oder null (aus). */
function awm_gelb_abrufen($cal = 1)
{
    $a = awm_gelb_angabe($cal);
    if ($a === null) { return null; }
    $alt = awm_gelb_stand($cal);
    $neu = $alt['kennung'] !== $a['kennung'];
    if (!$neu && time() < $alt['naechster']) { return $alt; }
    $s = $neu ? array('kennung' => $a['kennung'], 'anschrift' => $a['anschrift'],
        'vorher' => $alt['anschrift'] === $a['anschrift'] ? $alt['gebiet'] : '',
        'vorkennung' => $alt['anschrift'] === $a['anschrift'] && !$alt['geraten'] ? $alt['kennung'] : '') + awm_gelb_stand_leer() : $alt;
    $s = array_merge($s, array('versuch' => time(), 'naechster' => time() + AWM_GELB_FEHLER_ABSTAND));
    if (!awm_json_schreiben(awm_gelb_stand_datei($cal), $s, 0600)) {
        $s = array_merge($s, array('ok' => 0, 'grund' => 'SCHREIBEN'));
        awm_log_if_changed('gelb_stand_' . (int) $cal, awm_gelb_text($s));
        awm_gelb_melden($cal, $s, 'gelb');
        return $s;
    }
    $geraten = !empty($s['geraten']);
    $jahre = array_filter((array) $s['jahre'], function ($j) { return (string) $j >= date('Y'); }, ARRAY_FILTER_USE_KEY);
    if ($jahre && reset($jahre) !== $s['gebiet']) { $s = array_merge($s, array('gebiet' => reset($jahre), 'text' => '')); }
    $nur = $geraten || $s['jahr_grund'] === 'WAHL' || count(array_unique($jahre)) > 1
        || ($a['gebiet'] !== '' && $a['gebiet'] !== $s['gebiet']) ? '' : $s['gebiet'];
    $ausfall = array('NETZ', 'DATEN', 'ENDE', 'GEBIET');
    $s = array_merge($s, array('grund' => '', 'hinweis' => ''));
    $tage = array();
    $halb = false;
    if ($a['text'] === '') {
        $s['grund'] = 'ANGABE';
    } else {
        $tage = awm_gelb_ermitteln($a, $nur, $s, $ab);
        if ($s['grund'] === 'GEBIET' && $a['gebiet'] === '' && $s['bis'] < date('Ymd')) {
            $s['gebiet'] = '';
            $tage = awm_gelb_ermitteln($a, '', $s, $ab);
        } elseif ($nur !== '' && (!$tage || $s['jahr_grund'] === 'WAHL' || substr(end($tage), 0, 4) > $s['jahr']) && !in_array($s['grund'], $ausfall, true)) {
            $schmal = array($s, $tage);
            $tage = awm_gelb_ermitteln($a, '', $s, $ab);
            $halb = !$tage && $schmal[1] && in_array($s['grund'], $ausfall, true);
            if ($halb) { list($s, $tage) = $schmal; }
        }
    }
    $f = awm_gelb_datei($cal);
    if ($tage) {
        if (!$halb) { $s['jahr'] = substr(end($tage), 0, 4); }
        $s['bis'] = end($tage);
        $quelle = awm_datei_quelle($f);
        if ($quelle === $a['kennung'] || ($quelle !== '' && $quelle === $s['vorkennung'])) {
            $erster = $tage[0];
            foreach (awm_series_datei($f, $cal) as $x) {
                if (strncmp($x['start'], $erster, 4) < 0 || ($quelle === $a['kennung'] && $x['start'] < min($erster, date('Ymd')))) { $tage[] = $x['start']; }
            }
            sort($tage);
        }
        if (!awm_datei_schreiben($f, awm_gelb_ics($tage, $a['kennung']))) {
            $s['grund'] = 'SCHREIBEN';
        } elseif ($s['bis'] < date('Ymd')) {
            $s['grund'] = 'ENDE';
        } else {
            $s = array_merge($s, array('ok' => 1, 'zeit' => time(), 'fehler' => 0));
        }
        @unlink(awm_tmpdir() . '/state_' . (int) $cal . '.json');
    } elseif ($geraten && in_array($s['grund'], array('WAHL', 'HAUSNUMMER', 'ADRESSE', 'GEWAEHLT'), true)) {
        $rest = array_filter(array_column(awm_series_datei($f, $cal), 'start'), function ($t) use ($ab) { return strncmp($t, $ab, 4) < 0; });
        if (!$rest || !awm_datei_schreiben($f, awm_gelb_ics($rest, $a['kennung']))) { @unlink($f); }
        @unlink(awm_tmpdir() . '/state_' . (int) $cal . '.json');
    }
    $cfg = awm_config();
    if ($s['grund'] === '') {
        $s['unklar'] = $halb || $s['hinweis'] !== '' || $s['jahr_offen'] !== '' ? (int) $s['unklar'] + 1 : 0;
        $knapp = ($s['unklar'] > 0 && $s['unklar'] <= 7) || $s['jahr_grund'] === 'BEZIRK' || awm_gelb_endet($s, 30);
        $s['naechster'] = $knapp ? time() + 86400
            : min(time() + max(1, (int) $cfg['fetch_days']) * 86400, max(time() + 86400, strtotime($s['bis'] . ' -30 days')));
    } else {
        $s = array_merge($s, array('ok' => 0, 'fehler' => (int) $s['fehler'] + 1, 'naechster' => time() + AWM_GELB_FEHLER_ABSTAND));
    }
    $endet = $s['grund'] === '' && awm_gelb_endet($s, 14) && $s['gemeldet'] !== $s['bis'];
    if ($endet) { $s['gemeldet'] = $s['bis']; }
    awm_json_schreiben(awm_gelb_stand_datei($cal), $s, 0600);
    awm_log('Gelbe Tonne, Kalender ' . (int) $cal . ': ' . ($s['grund'] === '' ? $s['gebiet'] . ', ' . count($tage) . ' Termine. ' : '') . awm_gelb_text($s));
    if ($endet) {
        awm_gelb_melden($cal, $s, 'gelbende');
    } elseif (awm_gelb_meldenswert($s) && !($s['grund'] === 'NETZ' && meld_anlauf())) {
        awm_gelb_melden($cal, $s, 'gelb');
    }
    return $s;
}

/** Ein einzelner Fehlschlag am Netz oder beim Schreiben ist noch keine Meldung (auch Healthcheck). */
function awm_gelb_meldenswert(array $s)
{
    return $s['grund'] !== '' && ($s['fehler'] >= 3 || !in_array($s['grund'], array('NETZ', 'SCHREIBEN'), true));
}

function awm_gelb_endet(array $s, $tage)
{
    return $s['bis'] !== '' && $s['bis'] < date('Ymd', strtotime('+' . (int) $tage . ' days'));
}

/**
 * Quellen laden, Anschrift zuordnen; $nur = bekanntes Gebiet (nur dessen Quelle laden). Rueckgabe: Termine.
 * Ein lueckenhafter Jahrgang (Rest des alten, Anfang des neuen Jahres) zaehlt nur mit genauem Treffer oder im bekannten
 * Stadtbezirk; ein spaeterer ohne Zuordnung bleibt offen (jahr_offen). Steht das gewaehlte Gebiet erst in einem
 * spaeteren Jahrgang, gilt davor das bisherige (vorher). $ab = Jahrgang, ab dem ein Fehlschlag gilt.
 */
function awm_gelb_ermitteln(array $a, $nur, array &$s, &$ab = '')
{
    $grund = $ab = '';
    $teil = explode('/', $nur);
    $ost = $teil[0] !== 'west' ? awm_gelb_ost_holen($grund) : null;
    $west = $teil[0] !== 'ost' ? awm_gelb_west_holen($teil[0] === 'west' ? $teil[1] : '', $grund) : null;
    $jahre = $west !== null ? $west : array('' => array('bezirke' => array()));
    ksort($jahre);
    $bezirke = array_values(array_column($jahre, 'bezirke'));
    $mass = max(array_map('count', $bezirke));
    $s = array_merge($s, array('grund' => '', 'hinweis' => '', 'jahr_offen' => '', 'jahr_grund' => ''));
    if ($nur === '') {
        $fehlt = array_diff(explode(',', AWM_GELB_WEST_BEZIRKE), $bezirke[array_search($mass, array_map('count', $bezirke), true)]);
        $s['hinweis'] = $ost === null ? 'OST' : ($west === null ? 'WEST' : ($fehlt ? 'BEZIRKE ' . implode(', ', $fehlt) : ''));
    }
    $fest = $a['gebiet'] !== '' ? $a['gebiet'] : $s['gebiet'];
    $fehlt = function ($gebiet, array $da) use ($ost) {
        return $gebiet !== '' && ($gebiet[0] === 'o' ? $ost === null : !in_array(substr($gebiet, 5, 2), $da, true));
    };
    if ($fehlt($fest, call_user_func_array('array_merge', $bezirke))) {
        $s['grund'] = $grund !== '' ? $grund : 'GEBIET';
        return array();
    }
    $funde = array();
    foreach ($jahre as $jahr => $w) {
        $quellen = array_values(array_filter(array($ost, isset($w['zeilen']) ? $w : null)));
        if (!$quellen) { continue; }
        list($gebiet, $g, $auswahl, $genau) = awm_gelb_zuordnen($quellen, $a['text'], $a['gebiet']);
        $funde[$jahr] = array('quellen' => $quellen, 'gebiet' => $gebiet, 'grund' => $g, 'auswahl' => $auswahl, 'genau' => $genau,
            'voll' => count($w['bezirke']) === $mass, 'luecke' => $fehlt($fest, $w['bezirke']));
        if ($ab === '' && $funde[$jahr]['voll']) { $ab = (string) $jahr; }
    }
    $wahl = $a['gebiet'] !== '' ? array_keys(array_filter($funde, function ($x) { return $x['gebiet'] !== ''; })) : array();
    foreach ($funde as $jahr => $x) {
        if ($wahl && $x['grund'] === 'GEWAEHLT' && $jahr < max($wahl)) {
            $z = awm_gelb_zuordnen($x['quellen'], $a['text'], isset($x['auswahl'][$s['vorher']]) ? $s['vorher'] : '');
            $funde[$jahr] = array('gebiet' => $z[0], 'grund' => $z[1], 'genau' => $z[3]) + $x;
        }
    }
    $bezirk = function ($gebiet) { return $gebiet === '' ? '' : substr($gebiet, 0, $gebiet[0] === 'o' ? 3 : 7); };
    $nah = array_filter(array($bezirk($fest), $ab !== '' && !$funde[$ab]['luecke'] ? $bezirk($funde[$ab]['gebiet']) : ''));
    if ($nur === '') { $s['auswahl'] = array(); }
    $tage = $karte = array();
    $genau = true;
    foreach ($funde as $jahr => $x) {
        foreach ($x['quellen'] as $q) {
            foreach ($x['auswahl'] as $k => $namen) {
                if ($nur !== '' || !isset($q['tage'][$k])) { continue; }
                $s['auswahl'] += array($k => array($q['text'][$k], awm_gelb_wochentag($q['tage'][$k]), $namen, array()));
                $s['auswahl'][$k][3][] = (string) $jahr;
            }
        }
        $sicher = $x['voll'] && !$x['luecke'];
        if ($x['gebiet'] === '' || !($x['genau'] || $sicher || in_array($bezirk($x['gebiet']), $nah, true))) {
            if ($s['jahr_offen'] === '' && ($karte || $sicher)) {
                $s['jahr_offen'] = (string) $jahr;
                $s['jahr_grund'] = $x['luecke'] || (!$x['voll'] && !in_array($x['grund'], array('WAHL', 'GEWAEHLT'), true)) ? 'BEZIRK' : 'WAHL';
            }
            continue;
        }
        $genau = $genau && $x['genau'];
        foreach ($x['quellen'] as $q) {
            if (!isset($q['tage'][$x['gebiet']])) { continue; }
            $tage = array_merge($tage, $q['tage'][$x['gebiet']]);
            if (!$karte) { $s = array_merge($s, array('gebiet' => $x['gebiet'], 'text' => $q['text'][$x['gebiet']])); }
        }
        $karte[$jahr] = $x['gebiet'];
    }
    $tage = array_values(array_unique(array_map('strval', $tage)));
    sort($tage);
    if ($tage) {
        $s = array_merge($s, array('tag' => awm_gelb_wochentag($tage), 'jahre' => $karte), $genau ? array('hinweis' => '') : array());
        $s['geraten'] = $s['hinweis'] !== '' ? 1 : 0;
        return $tage;
    }
    $g = $ab !== '' || isset($funde['']) ? $funde[$ab]['grund'] : '';
    $s = array_merge($s, array('jahr_offen' => '', 'jahr_grund' => '',
        'grund' => $grund === '' || $g === 'WAHL' || $g === 'GEWAEHLT' ? ($g !== '' ? $g : 'GEBIET') : $grund));
    if (!in_array($s['grund'], array('NETZ', 'DATEN', 'ENDE', 'GEBIET'), true)) { $s['gebiet'] = $s['text'] = ''; }
    return $tage;
}

function awm_gelb_ics(array $tage, $kennung)
{
    $z = array('BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//LoxBerry//Abfuhrkalender//DE', AWM_QUELLZEILE . $kennung);
    foreach ($tage as $t) {
        array_push($z, 'BEGIN:VEVENT', 'UID:gelb-' . $t . '@abfuhrkalender', 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART;VALUE=DATE:' . $t, 'SUMMARY:Gelbe Tonne', 'END:VEVENT');
    }
    $z[] = 'END:VCALENDAR';
    return implode("\r\n", $z) . "\r\n";
}

/** Stand in einem Satz, ohne Anschrift. */
function awm_gelb_text(array $s)
{
    $saetze = array();
    $jahr = $s['jahr_offen'] !== '' && $s['jahr_grund'] === 'WAHL';
    if ($s['grund'] !== '') {
        $jahr = $jahr && $s['grund'] === 'ENDE';
        if (!$jahr) { $saetze[] = awm_t('GELB.G_' . $s['grund']); }
    } elseif ($s['ok']) {
        $saetze[] = sprintf(awm_t('GELB.GEFUNDEN'), awm_gelb_name($s['gebiet'], $s['text']), awm_t('GELB.TAG_' . (int) $s['tag']));
        if (!$jahr && awm_gelb_endet($s, 30)) {
            $saetze[] = sprintf(awm_t('GELB.X_ENDE'), substr($s['bis'], 6, 2) . '.' . substr($s['bis'], 4, 2) . '.' . substr($s['bis'], 0, 4));
        }
        if ($s['jahr_grund'] === 'BEZIRK') { $saetze[] = sprintf(awm_t('GELB.X_JAHR_BEZIRK'), $s['jahr_offen']); }
    } elseif ($s['naechster'] > time() && $s['versuch'] < time() - 600) {
        $saetze[] = sprintf(awm_t('GELB.ABGEBROCHEN'), date('d.m.Y H:i', $s['naechster']));
    } else {
        $saetze[] = awm_t('GELB.OFFEN');
    }
    if ($jahr) { $saetze[] = sprintf(awm_t('GELB.X_JAHR'), $s['jahr_offen']); }
    $h = explode(' ', $s['hinweis'], 2);
    if ($h[0] !== '') { $saetze[] = isset($h[1]) ? sprintf(awm_t('GELB.X_' . $h[0]), $h[1]) : awm_t('GELB.X_' . $h[0]); }
    return implode(' ', $saetze);
}

/* ---------------- Selbstpruefung (Reiter Test) ---------------- */

function awm_selbstpruefung_muenchen()
{
    $e = array();
    $p = function ($ok, $text) use (&$e) { $e[] = array($ok ? 1 : 0, awm_t($text)); };
    $p(awm_gelb_bereich('1-25b, 2-30', 25, 'b') === 3 && awm_gelb_bereich('1-25b, 2-30', 25, 'c') === 0
       && awm_gelb_bereich('25c-Ende, 32-Ende', 27, '') === 2 && awm_gelb_bereich('25c-Ende, 32-Ende', 30, '') === 0
       && awm_gelb_bereich('Nr. 1 bis 56', 20, '') === 3 && awm_gelb_bereich('Nr. 1–63, 1–10', 12, '') === 0
       && awm_gelb_bereich('Komplett', 5, '') === 1, 'SELBST.E27');
    $p(awm_gelb_norm('Große Musterstraße') === awm_gelb_norm('Grosse Musterstr.') && awm_gelb_norm('Am Muster-Platz') === awm_gelb_norm('Am Muster Pl.')
       && awm_gelb_anschrift('Musterstr. 12 A') === array('Musterstr.', 12, 'a', 0, ''), 'SELBST.E28');
    $n = array();
    foreach (array('25-27', ' 25/27 ', ' 25 1/2', ' 25a-c', ' 25 Rgb.', ' 8, 80331 München', ' 25b', ' 25 bis 27', ' 25a-27', ' 25, München') as $t) {
        $n[] = implode('|', array_slice(awm_gelb_anschrift('Musterstraße' . $t), 0, 4));
    }
    $p(implode(' ', $n) === 'Musterstraße|25||27 Musterstraße|25||27 Musterstraße|25||0 Musterstraße|25|a|0 Musterstraße|25||0 Musterstraße|8||0 Musterstraße|25|b|0 Musterstraße|25||27 Musterstraße|25|a|27 Musterstraße|25||0', 'SELBST.E33');
    $p(awm_gelb_bereich('2-40', 5, '', true) === 2 && awm_gelb_bereich('2-40', 5, '') === 0 && awm_gelb_bereich('2-40', 41, '', true) === 0
       && awm_gelb_bereich('1-23, 2-18a', 21, '', true) === 3 && awm_gelb_bereich('1-23, 2-18a', 22, '', true) === 0, 'SELBST.E34');
    $ost = array('zeilen' => array(array('Musterstr.', 'Komplett', 'ost/3'), array('Beispielstr.', '1-9, 2-10', 'ost/1')));
    $west = array('zeilen' => array(array('Musterstr.', '', 'west/09/2'), array('Beispielstr.', '', 'west/10/1')));
    $a = awm_gelb_zuordnen(array($ost, $west), 'Musterstraße 1', '');
    $b = awm_gelb_zuordnen(array($ost, $west), 'Musterstraße 1', 'west/09/2');
    $c = awm_gelb_zuordnen(array($ost, $west), 'Beispielstr. 4', '');
    $p($a[0] === '' && $a[1] === 'WAHL' && count($a[2]) === 2 && $b[0] === 'west/09/2' && $c[0] === 'ost/1', 'SELBST.E29');
    $a = awm_gelb_zuordnen(array($ost, $west), 'Beispielstr. 4', 'ost/3');
    $p($a[0] === '' && $a[1] === 'GEWAEHLT' && count($a[2]) === 2, 'SELBST.E35');
    $s = array('ok' => 1, 'gebiet' => 'ost/3', 'tag' => 1, 'bis' => date('Ymd', strtotime('+10 days'))) + awm_gelb_stand_leer();
    $p(awm_gelb_endet($s, 14) && strpos(awm_gelb_text($s), date('d.m.Y', strtotime('+10 days'))) !== false
       && !awm_gelb_endet(array('bis' => date('Ymd', strtotime('+40 days'))) + $s, 30), 'SELBST.E36');
    $c = array('name' => 'x', 'url' => 'https://example.invalid/k.ics');
    list($b, $l) = awm_sicherung_spaet_behalten(array('cals' => array($c)), json_encode(array('cals' => array($c))),
        array('cals' => array($c + array('gelb' => 1, 'gelb_adresse' => 'Musterstr. 5', 'gelb_gebiet' => 'ost/3'))));
    $p($b['cals'][0]['gelb'] === 1 && $b['cals'][0]['gelb_gebiet'] === 'ost/3' && in_array('cals.gelb', $l, true), 'SELBST.E37');
    $ics = "BEGIN:VCALENDAR\nPRODID:x\n";
    for ($i = 0; $i < 26; $i++) {
        $ics .= "BEGIN:VEVENT\nSUMMARY:1\nDTSTART;VALUE=DATE:" . date('Ymd', strtotime('2027-01-04 +' . (14 * $i) . ' days')) . "\nEND:VEVENT\n";
    }
    $js = 'var a=' . json_encode("Bezirk;Straße;Bemerkung\n1;Musterstr.;Komplett") . ',b=' . json_encode($ics . 'END:VCALENDAR', JSON_UNESCAPED_SLASHES) . ';';
    $o = awm_gelb_ost_lesen($js);
    $p($o !== null && count($o['tage']['1']) === 26 && $o['tage']['1'][25] === '20271220', 'SELBST.E30');
    $p(awm_gelb_ost_lesen(str_replace('20270215', '20270222', $js)) === null && awm_pdf_texte('%PDF-1.4') === null, 'SELBST.E31');
    $z = awm_pdf_zeichen("1 begincodespacerange\n<00> <FF>\nendcodespacerange\n1 beginbfchar\n<D9> <00DF>\nendbfchar\n1 beginbfrange\n<35> <3D> <0061>\nendbfrange");
    $p($z[0] === 1 && $z[1][0xD9] === 'ß' && $z[1][0x37] === 'c', 'SELBST.E32');
    return $e;
}
