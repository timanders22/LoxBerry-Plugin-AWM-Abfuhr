<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('awm_config')) {
    $awm_sb_dir = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $awm_sb_dir . '/awm_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('awm_schaubild')) {

/** Abfuhrtage eines Kalenders aus der gespeicherten Datei: je Tonne array(JJJJMMTT => verschoben), dazu Streichungen und Ende. */
function awm_schaubild_tage($n, $tage, array $arten)
{
    $datei = awm_series($n);
    $serien = array_merge($datei, awm_eigene_termine($n));
    $regeln = awm_regeln($n);
    $modus = awm_regeln_modus($n);
    $aus = array('tonnen' => array(), 'entfallen' => array(), 'ende' => '');
    $woerter = awm_hinweis_woerter();
    $liste = array();
    for ($i = 0; $i < $tage; $i++) { $liste[] = date('Ymd', strtotime('today +' . $i . ' days')); }
    foreach ($datei as $s) { $aus['ende'] = max($aus['ende'], (string) awm_serie_ende($s)); }
    foreach ($serien as $s) {
        $b = !empty($s['eigen']) ? array($s['eigen'] => 1) : awm_bins_regeln($s['summary'], $regeln, $modus);
        $einzel = empty($s['eigen']) && ($s['freq'] === null || $s['freq'] === '');
        $treffer = false;
        foreach ($einzel ? $woerter : array() as $w) { $treffer = $treffer || stripos($s['summary'] . ' ' . $s['desc'], $w) !== false; }
        $treffertage = array();
        foreach ($liste as $tag) { if (awm_pickup($s, $tag)) { $treffertage[] = $tag; } }
        foreach ($b as $k => $v) {
            if (!$v || !isset($arten[$k])) { continue; }
            $aus['tonnen'] += array($k => array());
            foreach ($treffertage as $tag) { $aus['tonnen'][$k][$tag] = $treffer || !empty($aus['tonnen'][$k][$tag]); }
        }
    }
    foreach (array_keys($aus['tonnen']) as $k) { ksort($aus['tonnen'][$k]); }
    foreach (awm_luecken($serien, $n, $liste[0], end($liste)) as $l) {
        foreach ($l['tonnen'] as $k) { $aus['entfallen'][$k][] = $l['datum']; }
    }
    return $aus;
}

function awm_schaubild_strecke($tag, $art, $text)
{
    return array('von' => strtotime($tag), 'bis' => strtotime($tag . ' +1 day') - 60, 'art' => $art, 'text' => $text);
}

function awm_schaubild()
{
    $L = awm_schaubild_linie();
    $c = awm_config();
    $cals = awm_cals();
    $arten = awm_tonnenarten();
    $farbe = array_flip(array_keys($arten));
    $weit = max(28, (int) $c['lookahead']);
    $heute = strtotime('today');
    $bis = strtotime('today +28 days');
    $draussen = awm_ack_active() === 1;
    $modus = awm_tts($c)['mode'];
    $stumm = in_array($modus, array('aus', 'audioserver'), true) ? ansage_kennung_text(strtoupper($modus), awm_ansage_k()) : '';
    $http = (int) $c['endpunkt_ein'] === 1 && awm_token_gueltig($c['aktionstoken']) ? 'http://' . awm_host() . '/plugins/' . awm_paths()['plugin'] . '/awm.php?%s=1&token=' . rawurlencode($c['aktionstoken']) : '';
    $knopf = function ($befehl, $n, $name, $aufruf, array $mehr = array()) use ($http, $cals) {
        return $mehr + array('id' => $befehl . ($n > 1 ? '_' . $n : ''), 'name' => $name . ($n > 0 && count($cals) > 1 ? ': ' . $cals[$n]['name'] : ''), 'befehl' => ($n > 1 ? '{kal}/' : '') . $befehl,
            'teile' => $n > 1 ? array('kal' => (string) $n) : array(), 'rueckmeldung' => false)
            + ($http !== '' ? array('http' => sprintf($http, $aufruf) . ($n > 1 ? '&cal=' . $n : '')) : array());
    };
    $regler = $cals ? array(
        $knopf('tonne_draussen', 0, awm_t('BILD.R_DRAUSSEN'), 'ack', array('knopf' => awm_t('BILD.K_DRAUSSEN'), 'hilfe' => awm_t('BILD.H_DRAUSSEN'))),
        $knopf('testpush', 0, awm_t('BILD.R_TESTPUSH'), 'ptest', array('hilfe' => awm_t('BILD.H_TESTPUSH')))) : array();
    $spuren = array();
    $karten = array();
    $stellen = array();
    $legende = array();
    $hinweise = array();
    $stand = null;
    foreach ($cals as $n => $cal) {
        $da = is_file(awm_icsfile($n));
        $t = awm_schaubild_tage($n, $weit, $arten);
        $abruf = awm_fetchstand($n);
        $zeit = $da ? (int) filemtime(awm_icsfile($n)) : 0;
        if ($cal['url'] !== '' && $da) { $zeit = max($zeit, (int) $abruf['zeit']); $stand = $stand === null ? $zeit : min($stand, $zeit); }
        foreach (array_keys($arten) as $k) {
            if (!isset($t['tonnen'][$k])) { continue; }
            $strecken = array();
            foreach ($t['tonnen'][$k] as $tag => $verschoben) {
                if (strtotime((string) $tag) >= $bis) { continue; }
                $strecken[] = awm_schaubild_strecke((string) $tag, $verschoben ? 'warn' : $farbe[$k], $arten[$k]['text'] . ($verschoben ? ', ' . awm_t('BILD.VERSCHOBEN') : ''));
                if ($verschoben) { $legende['warn'] = awm_t('BILD.VERSCHOBEN'); }
            }
            foreach (isset($t['entfallen'][$k]) ? $t['entfallen'][$k] : array() as $tag) {
                if (strtotime($tag) >= $bis) { continue; }
                $strecken[] = awm_schaubild_strecke($tag, 'grau', $arten[$k]['text'] . ', ' . awm_t('BILD.ENTFAELLT'));
                $legende['grau'] = awm_t('BILD.ENTFAELLT');
            }
            $wo = count($cals) > 1 ? $cal['name'] : '';
            $spuren[] = array('name' => $arten[$k]['text'], 'unter' => $wo, 'strecken' => $strecken);
            $tage = array_keys($t['tonnen'][$k]);
            $karte = array('name' => $arten[$k]['text'], 'werte' => array());
            if ($wo !== '') { $karte['werte'][] = array(awm_t('BILD.KALENDER'), $wo); }
            if (!$tage) {
                $karten[] = array($weit, array('lage' => 'weg', 'text' => sprintf(awm_t('BILD.KEINE'), $weit)) + $karte);
                continue;
            }
            $erst = strtotime((string) $tage[0]);
            $in = (int) round(($erst - $heute) / 86400);
            $karte['werte'][] = array(awm_t('BILD.AM'), schaubild_wochentag($erst, $L) . ' ' . date('d.m.', $erst));
            if (isset($tage[1])) { $karte['werte'][] = array(awm_t('BILD.DANACH'), schaubild_wochentag(strtotime((string) $tage[1]), $L) . ' ' . date('d.m.', strtotime((string) $tage[1]))); }
            if ($t['tonnen'][$k][$tage[0]]) { $karte['werte'][] = array(awm_t('BILD.HINWEIS'), awm_t('BILD.VERSCHOBEN')); }
            if ($in <= 1 && $draussen) { $karte['werte'][] = array(awm_t('BILD.QUITTIERT'), awm_t('BILD.DRAUSSEN')); }
            $karten[] = array($in, array('lage' => $in <= 1 && !$draussen ? 'warn' : 'an',
                'text' => $in === 0 ? awm_t('BILD.HEUTE') : ($in === 1 ? awm_t('BILD.MORGEN') : sprintf(awm_t('BILD.IN_TAGEN'), $in))) + $karte);
        }
        $endet = $da && $t['ende'] !== '' && $t['ende'] < date('Ymd', $bis);
        $ende = $t['ende'] === '99991231' ? awm_t('BILD.OFFEN') : ($t['ende'] !== '' ? date('d.m.Y', strtotime($t['ende'])) : '–');
        if ($endet) { $hinweise[] = sprintf(awm_t('BILD.REICHT_NUR'), $cal['name'], $ende); }
        $werte = array(array(awm_t('BILD.DATEI_VOM'), $da ? date('d.m.Y', $zeit) : '–'), array(awm_t('BILD.REICHT'), $ende));
        if ($cal['url'] !== '' && empty($abruf['ok']) && $abruf['grund'] !== '') { $werte[] = array(awm_t('BILD.LETZTER_ABRUF'), (string) $abruf['grund']); }
        $stellen[] = array('name' => $cal['name'], 'lage' => !$da ? 'fehler' : ($endet || ($cal['url'] !== '' && empty($abruf['ok'])) ? 'warn' : 'an'),
            'text' => awm_t(!$da ? 'BILD.OHNE_DATEI' : ($cal['url'] !== '' ? 'BILD.MIT_ADRESSE' : 'BILD.HOCHGELADEN')), 'werte' => $werte);
        $regler[] = $knopf('ansage', $n, awm_t('BILD.R_ANSAGE'), 'say', array('hilfe' => awm_t('BILD.H_ANSAGE'), 'sperre' => $stumm));
        if ($cal['url'] === '') { continue; }
        $warte = awm_sofortabruf_warte($n);
        $regler[] = $knopf('abrufen', $n, awm_t('BILD.R_ABRUFEN'), 'refresh', array('hilfe' => awm_t('BILD.H_ABRUFEN'), 'sperre' => $warte > 0 ? sprintf(awm_t('BILD.G_GEBREMST'), $warte) : ''));
        if (awm_awb_bir_adresse($cal['url']) === null && awm_renew_strategie($cal['url']) !== null) {
            $regler[] = $knopf('erneuern', $n, awm_t('BILD.R_ERNEUERN'), 'renew', array('gefahr' => true, 'frage' => awm_t('BILD.F_ERNEUERN'), 'hilfe' => awm_t('BILD.H_ERNEUERN')));
        }
    }
    usort($karten, function ($a, $b) { return $a[0] - $b[0]; });
    $leer = awm_t($cals ? 'BILD.LEER' : 'BILD.OHNE_KALENDER');
    return array('stand' => $stand, 'alt_ab' => 3 * 86400 * max(1, (int) $c['fetch_days']), 'hinweis' => implode(' ', $hinweise), 'regler' => $regler, 'teile' => array(
        array('art' => 'karten', 'id' => 'naechste', 'titel' => awm_t('BILD.T_NAECHSTE'), 'karten' => array_column($karten, 1), 'leer' => $leer),
        array('art' => 'zeitleiste', 'id' => 'tonnen', 'titel' => awm_t('BILD.T_TONNEN'), 'text' => awm_t('BILD.X_TONNEN'), 'von' => $heute, 'bis' => $bis, 'jetzt' => time(), 'spuren' => $spuren, 'legende' => $legende, 'leer' => $leer),
        array('art' => 'karten', 'id' => 'kalender', 'titel' => awm_t('BILD.T_KALENDER'), 'karten' => $stellen, 'leer' => $leer)));
}

function awm_schaubild_speichern($block)
{
    if (awm_upgrade_laeuft()) { return awm_t('BILD.G_UPDATE'); }
    $sperre = awm_sperre('config', 10);
    if ($sperre === false) { return awm_t('BILD.G_SPEICHERN'); }
    $c = awm_config(true);
    $c['schaubild'] = $block;
    $ok = awm_config_speichern($c);
    awm_sperre_frei($sperre);
    return $ok ? true : awm_t('BILD.G_SPEICHERN');
}

function awm_schaubild_tun($aktion, $n)
{
    if ($n < 1 || awm_cal($n) === null) { return array(false, awm_t('BILD.OHNE_KALENDER')); }
    $r = awm_aktion($aktion, $n, 'oberflaeche');
    if ($r['ok']) { return array(true, ''); }
    if (preg_match('/^GEBREMST \(noch ([0-9]+) s\)\z/', $r['grund'], $m) === 1) { return array(false, sprintf(awm_t('BILD.G_GEBREMST'), (int) $m[1])); }
    if ($r['grund'] === 'ABRUF_GESCHEITERT') {
        $g = (string) awm_fetchstand($n)['grund'];
        return array(false, $g !== '' ? $g : awm_t('BILD.G_ABRUF'));
    }
    $t = array('SCHREIBEN' => 'BILD.G_SCHREIBEN', 'WARTET' => 'BILD.G_WARTET', 'ERNEUERUNG_GESCHEITERT' => 'BILD.G_ERNEUERUNG', 'NICHT_GESPROCHEN' => 'BILD.G_ANSAGE');
    return array(false, isset($t[$r['grund']]) ? awm_t($t[$r['grund']]) : ansage_kennung_text($r['grund'], awm_ansage_k()));
}

function awm_schaubild_linie()
{
    static $L = null;
    if ($L !== null) { return $L; }
    $L = array(
        't' => 'awm_t',
        'titel' => 'Abfuhrkalender',
        'bild' => 'awm_schaubild',
        'cfg' => 'awm_config',
        'speichern' => 'awm_schaubild_speichern',
        'befehle' => function () {
            $p = awm_paths();
            $f = '';
            foreach (array($p['lbhome'] . '/bin/plugins/' . $p['plugin'], dirname(__DIR__, 2) . '/bin') as $o) { if ($f === '' && is_file($o . '/befehle_zuordnung.php')) { $f = $o . '/befehle_zuordnung.php'; } }
            if ($f === '') { return array(); }
            $z = require $f;
            foreach (array('ansage' => 'say', 'testpush' => 'ptest', 'tonne_draussen' => 'ack', 'erneuern' => 'renew', 'abrufen' => 'fetch') as $b => $a) {
                $z['befehle'][$b]['tun'] = function ($w, $t) use ($a) { return awm_schaubild_tun($a, 1); };
                if (isset($z['befehle']['{kal}/' . $b])) { $z['befehle']['{kal}/' . $b]['tun'] = function ($w, $t) use ($a) { return awm_schaubild_tun($a, isset($t['kal']) ? (int) $t['kal'] : 0); }; }
            }
            return $z;
        },
        'sperre' => function ($befehl, $wert) { return awm_upgrade_laeuft() ? awm_t('BILD.G_UPDATE') : ''; },
    );
    return $L;
}

}
return awm_schaubild_linie();
