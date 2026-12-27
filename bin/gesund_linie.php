<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Abfuhrkalender (AWM & iCal)',
    'bibliothek' => 'html/awm_lib.php',
    'lage' => 'awm_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('awm.json' => '.backup.json'),
    'vorher' => function () { awm_nur_lesen(true); },
);
