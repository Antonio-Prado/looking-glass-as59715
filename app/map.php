<?php
// Mappa del percorso attivo nella vista detail (2026-12-02).
// Regola: solo luoghi dichiarati. Si disegnano il router interrogato e il luogo in cui il transito
// dice di aver imparato l'instradamento (una community di luogo del vicino eBGP). Niente geolocalizzazione
// di indirizzi, niente paese di registrazione degli AS. Se il luogo non è dichiarato, nessuna mappa.
declare(strict_types=1);

/**
 * Spazio di coordinate dello sfondo public_html/world-v1.svg: 0,1 grado per unità, x = (lon + 180) * 10,
 * y = (90 - lat) * 10. I risultati salvati incorporano queste coordinate e il nome del file: se lo
 * sfondo cambia proiezione o misure serve un file nuovo (world-v2.svg), lasciando il vecchio al suo posto.
 */
const LG_MAP_W = 3600;
const LG_MAP_H = 1800;
const LG_MAP_BG = '/world-v1.svg';

/**
 * community => [nome nel dizionario NLNOG, longitudine, latitudine, nome mostrato se diverso].
 * La chiave è il codice, non il testo della descrizione. Solo AS6762 (Sparkle): è l'unico transito
 * di AS59715 che dichiara il luogo; AS12874 (Fastweb) non lo fa. Esclusi di proposito: i continenti
 * (6762:30-34) e 6762:10190, che nel dizionario compare due volte (Chicago e McAllen).
 * I test controllano che ogni voce corrisponda ancora a una sola riga di vendor/nlnog.
 */
const LG_MAP_PLACES = [
    '6762:10100' => ['Newark/NYC', -74.17, 40.74],
    '6762:10120' => ['Dallas', -96.80, 32.78],
    '6762:10130' => ['Ashburn', -77.49, 39.04],
    '6762:10140' => ['Los Angeles', -118.24, 34.05],
    '6762:10150' => ['Miami', -80.19, 25.76],
    '6762:10160' => ['El Paso', -106.49, 31.76],
    '6762:10180' => ['Palo Alto', -122.14, 37.44],
    '6762:12341' => ['Lagos', 3.38, 6.52],
    '6762:12500' => ['Djibouti', 43.15, 11.59],
    '6762:12550' => ['Dar Es Salaam', 39.28, -6.79],
    '6762:13000' => ['Athens', 23.73, 37.98],
    '6762:13100' => ['Amsterdam', 4.90, 52.37],
    '6762:13300' => ['Paris', 2.35, 48.86],
    '6762:13370' => ['Marseille', 5.37, 43.30],
    '6762:13400' => ['Madrid', -3.70, 40.42],
    '6762:13510' => ['Lisbona', -9.14, 38.72],
    '6762:13590' => ['Sofia', 23.32, 42.70],
    '6762:13741' => ['Yerevan', 44.51, 40.18],
    '6762:13900' => ['Milano', 9.19, 45.46],
    '6762:13930' => ['Catania', 15.09, 37.50],
    '6762:13950' => ['Palermo', 13.36, 38.12],
    '6762:13980' => ['Roma', 12.50, 41.90],
    '6762:14000' => ['Bucarest', 26.10, 44.43],
    '6762:14100' => ['Zurich', 8.54, 47.37],
    '6762:14200' => ['Prague', 14.44, 50.08],
    '6762:14300' => ['Wien', 16.37, 48.21],
    '6762:14400' => ['London', -0.13, 51.51],
    '6762:14600' => ['Stockolm', 18.07, 59.33, 'Stockholm'],
    '6762:14900' => ['Frankfurt', 8.68, 50.11],
    '6762:15070' => ['Panama', -79.52, 8.98],
    '6762:15100' => ['Lima', -77.04, -12.05],
    '6762:15400' => ['Buenos Aires', -58.38, -34.60],
    '6762:15500' => ['Sao Paulo', -46.63, -23.55],
    '6762:15550' => ['Rio De Janeiro', -43.17, -22.91],
    '6762:15580' => ['Fortaleza', -38.53, -3.73],
    '6762:15600' => ['Santiago', -70.67, -33.45],
    '6762:15701' => ['Bogota', -74.07, 4.71],
    '6762:15759' => ['Cartagena', -75.48, 10.39],
    '6762:16000' => ['Kuala Lumpur', 101.69, 3.14],
    '6762:16500' => ['Singapore', 103.82, 1.35],
    '6762:18400' => ['Ho Chi Minh City', 106.63, 10.82],
    '6762:18500' => ['Hong Kong', 114.17, 22.32],
    '6762:19000' => ['Istanbul', 28.98, 41.01],
    '6762:19623' => ['Aqaba', 35.01, 29.53],
    '6762:19821' => ['Teheran', 51.39, 35.69],
];

/** Punto dello sfondo per una coppia longitudine/latitudine. */
function lg_map_xy(float $lon, float $lat): array
{
    return [($lon + 180) * 10, (90 - $lat) * 10];
}

/**
 * Luogo dichiarato dal vicino eBGP per questo percorso, o null.
 * Vale solo per il percorso attivo, imparato direttamente da un AS esterno, con una e una sola
 * community di luogo di quell'AS: un percorso arrivato dall'altro router porta le community del
 * transito dell'altro router, e disegnarlo come «esce da qui» sarebbe falso.
 */
function lg_map_place(array $e): ?array
{
    $peer = $e['peer_as'] ?? null;
    if (empty($e['active']) || !empty($e['discard']) || !is_int($peer) || $peer === lg_asn()) {
        return null;
    }
    $found = [];
    foreach ($e['comms'] ?? [] as $cm) {
        if (is_string($cm) && isset(LG_MAP_PLACES[$cm]) && str_starts_with($cm, $peer . ':')) {
            $found[$cm] = true;
        }
    }
    if (count($found) !== 1) {
        return null;
    }
    $cm = (string)array_key_first($found);
    $p = LG_MAP_PLACES[$cm];
    return ['comm' => $cm, 'asn' => $peer, 'name' => $p[3] ?? $p[0], 'lon' => (float)$p[1], 'lat' => (float)$p[2]];
}

/** Figura con la mappa del percorso attivo, o stringa vuota se non c'è un luogo dichiarato. */
function lg_render_pathmap(array $e, array $router): string
{
    $pl = lg_map_place($e);
    if ($pl === null || !isset($router['lon'], $router['lat'], $router['host'], $router['place'])) {
        return '';
    }
    $a = lg_map_xy((float)$router['lon'], (float)$router['lat']);
    $b = lg_map_xy($pl['lon'], $pl['lat']);

    // Vista 3:2 attorno ai due punti, almeno 42 gradi di longitudine, dentro lo sfondo.
    $w = max(abs($a[0] - $b[0]), 1) * 1.35;
    $h = max(abs($a[1] - $b[1]), 1) * 1.6;
    $w = min(max($w, 1.5 * $h, 420), LG_MAP_W);
    $h = $w / 1.5;
    $x0 = min(max(($a[0] + $b[0]) / 2 - $w / 2, 0), LG_MAP_W - $w);
    $y0 = min(max(($a[1] + $b[1]) / 2 - $h / 2, 0), LG_MAP_H - $h);
    $r = $w / 46;

    // Segnaposto troppo vicini: si allontanano, con un punto e un filo sul luogo vero.
    $pa = $a;
    $pb = $b;
    $dx = $b[0] - $a[0];
    $dy = $b[1] - $a[1];
    $dist = sqrt($dx * $dx + $dy * $dy);
    if ($dist < 2.3 * $r) {
        if ($dist < 1e-6) {
            [$dx, $dy, $dist] = [1.0, 0.0, 1.0];
        }
        $k = (2.3 * $r - $dist) / 2 / $dist;
        $pa = [$a[0] - $dx * $k, $a[1] - $dy * $k];
        $pb = [$b[0] + $dx * $k, $b[1] + $dy * $k];
    }
    $f = static fn(float $v): string => sprintf('%.0f', $v);
    $mx = ($a[0] + $b[0]) / 2 + ($b[1] - $a[1]) * 0.14;
    $my = ($a[1] + $b[1]) / 2 - abs($b[0] - $a[0]) * 0.14;

    $asn = 'AS' . $pl['asn'];
    $s = '<figure class="pathmap"><svg viewBox="' . $f($x0) . ' ' . $f($y0) . ' ' . $f($w) . ' ' . $f($h)
        . '" role="img" aria-label="' . h('Map with two places: ' . $router['host'] . ' in ' . $router['place']
        . ', and ' . $pl['name'] . ', where ' . $asn . ' learnt this route. The list below says the same.') . '">'
        . '<image href="' . LG_MAP_BG . '" x="0" y="0" width="' . LG_MAP_W . '" height="' . LG_MAP_H . '"/>'
        . '<path class="pm-line" d="M' . $f($a[0]) . ' ' . $f($a[1]) . 'Q' . $f($mx) . ' ' . $f($my) . ' '
        . $f($b[0]) . ' ' . $f($b[1]) . '"/>';
    foreach ([[$a, $pa], [$b, $pb]] as [$true, $shown]) {
        if ($true !== $shown) {
            $s .= '<path class="pm-lead" d="M' . $f($true[0]) . ' ' . $f($true[1]) . 'L' . $f($shown[0]) . ' ' . $f($shown[1]) . '"/>'
                . '<path class="pm-dot" d="M' . $f($true[0]) . ' ' . $f($true[1]) . 'h0"/>';
        }
    }
    foreach ([$pa, $pb] as $i => $p) {
        $s .= '<circle class="pm-pt" cx="' . $f($p[0]) . '" cy="' . $f($p[1]) . '" r="' . $f($r) . '"/>'
            . '<text class="pm-n" x="' . $f($p[0]) . '" y="' . $f($p[1]) . '" font-size="' . $f($r * 1.25) . '">' . ($i + 1) . '</text>';
    }
    return $s . '</svg><ol>'
        . '<li><strong>' . h($router['host']) . '</strong>, ' . h($router['place']) . ': the router you queried. '
        . 'This route leaves ' . lg_as() . ' here, towards ' . $asn . '.</li>'
        . '<li>' . $asn . ' reports that it learnt this route in <strong>' . h($pl['name']) . '</strong> '
        . '<span class="muted">(community ' . h($pl['comm']) . ')</span>.</li>'
        . '</ol></figure>';
}
