<?php
// Timer lg-refresh (utente lg): aggiorna il database dei dati di contorno.
//   ASPA dal Routinator di AS59715 a ogni giro, nomi degli AS da RIPE una volta al giorno,
//   dizionario NLNOG (vendor/nlnog) quando cambia. --force rifà tutto.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/lg.php';
require_once __DIR__ . '/data.php';
exit(lg_refresh_main($argv));
