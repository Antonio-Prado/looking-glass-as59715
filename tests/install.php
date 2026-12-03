<?php
// Controlli sull'installazione: app/config.php, il file delle sezioni dell'operatore, il logo, robots.txt.
//
//   php tests/install.php
//
// È l'unico test che legge app/config.php: gli altri usano tests/config.php, la rete dei fixture. Serve a chi
// adatta il looking glass alla propria rete: dice se alla configurazione manca una chiave, se un valore non è
// del tipo atteso, se il logo dichiarato non c'è. Non usa router né rete, e non scrive fuori da una cartella
// temporanea.
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/lginst-' . bin2hex(random_bytes(4));
mkdir($tmp . '/var', 0700, true);
putenv('LG_BASE=' . $tmp);
require __DIR__ . '/../app/lg.php';
date_default_timezone_set('UTC');
ini_set('error_log', '/dev/null');
// nessuna ricerca vera: la pagina iniziale non ne ha bisogno
lg_enrich([
    'asinfo' => fn(int $a) => null, 'aspa' => fn(int $a) => false, 'comm' => fn(string $c) => null,
    'roa' => fn(string $p, int $o) => null, 'sources' => fn() => ['asn' => (string)time(), 'aspa' => '', 'nlnog' => ''],
]);

$fail = 0;
$n = 0;
function check(bool $ok, string $what): void
{
    global $fail, $n;
    $n++;
    if (!$ok) {
        $fail++;
        echo "FAIL: $what\n";
    }
}

$fixture = require __DIR__ . '/config.php';
$c = lg_cfg();   // app/config.php
$public = dirname(__DIR__) . '/public_html';

// --- ogni chiave attesa c'è, con un valore dello stesso genere
$kind = fn(mixed $v): string => is_int($v) || is_float($v) ? 'numero' : gettype($v);
foreach ($fixture as $k => $v) {
    check(array_key_exists($k, $c), "config.php: manca la chiave '$k'");
    if (array_key_exists($k, $c)) {
        check($kind($c[$k]) === $kind($v), "config.php: '$k' deve essere di tipo " . $kind($v) . ', è ' . $kind($c[$k]));
    }
}

// --- identità
$asnOk = true;
try {
    lg_asn();
} catch (Throwable) {
    $asnOk = false;
}
check($asnOk, "config.php: 'asn' deve essere il numero di AS, intero");
if (!$asnOk) {
    echo "$n controlli, $fail falliti.\n";
    exit(1);
}
$https = fn(mixed $u): bool => is_string($u) && (bool)preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#D', $u);
check(is_string($c['operator'] ?? null), "config.php: 'operator' deve essere un testo (anche vuoto)");
check(($c['home_url'] ?? '') === '' || $https($c['home_url']), "config.php: 'home_url' deve essere un indirizzo https, o vuoto");
check($https($c['public_url'] ?? null), "config.php: 'public_url' deve essere l'indirizzo https del looking glass");
check(($c['project_url'] ?? '') === '' || $https($c['project_url']), "config.php: 'project_url' deve essere un indirizzo https, o vuoto");
check(($c['contact'] ?? '') === '' || filter_var($c['contact'], FILTER_VALIDATE_EMAIL) !== false, "config.php: 'contact' deve essere un indirizzo di posta, o vuoto");
check(in_array($c['timezone'] ?? '', DateTimeZone::listIdentifiers(), true), "config.php: 'timezone' non è un fuso orario conosciuto (senza, le date sono in UTC)");
foreach (($c['texts'] ?? []) as $k => $t) {
    check(is_string($k) && is_string($t), "config.php: 'texts' deve contenere solo testi");
}

// --- router
$routers = $c['routers'] ?? [];
check(is_array($routers) && $routers !== [], "config.php: 'routers' deve avere almeno un router");
foreach ((is_array($routers) ? $routers : []) as $rid => $r) {
    check(is_string($rid) && (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/D', $rid), "router '$rid': la chiave (il valore di r nell'indirizzo) deve essere fatta di lettere, cifre, punti e trattini");
    check(is_array($r) && is_string($r['host'] ?? null) && $r['host'] !== '' && is_string($r['place'] ?? null) && $r['place'] !== '', "router '$rid': servono 'host' e 'place'");
    $drvOk = true;
    try {
        lg_driver(is_array($r) ? $r : []);
    } catch (Throwable) {
        $drvOk = false;
    }
    check($drvOk, "router '$rid': il suo driver non si carica (vedi app/drivers/)");
    foreach (['lon' => 180, 'lat' => 90] as $k => $max) {
        check(!isset($r[$k]) || ((is_int($r[$k]) || is_float($r[$k])) && abs($r[$k]) <= $max), "router '$rid': '$k' deve essere un numero di gradi");
    }
}

// --- logo e robots.txt
$rb = (string)@file_get_contents($public . '/robots.txt');
$src = $c['logo']['src'] ?? '';
if ($src !== '') {
    $logo = lg_logo();
    check($logo !== null, "config.php: 'logo' non valido (src è un file in public_html/, ad esempio '/logo.png')");
    if ($logo !== null) {
        $size = @getimagesize($public . $logo['src']);
        check(is_array($size), 'logo: il file public_html' . $logo['src'] . ' non esiste o non è un\'immagine');
        check(!is_array($size) || ($size[0] === $logo['fw'] && $size[1] === $logo['fh']),
            'logo: le misure del file (' . (is_array($size) ? $size[0] . 'x' . $size[1] : '?') . ") non sono quelle dichiarate in 'file_width' e 'file_height'");
        check(str_contains($rb, "\nAllow: " . $logo['src'] . "\n"), 'robots.txt: manca «Allow: ' . $logo['src'] . '», che lascia leggere il logo alle anteprime dei link');
    }
}

// --- sezioni dell'operatore
$sections = lg_about_sections();
foreach (LG_ABOUT as $sec) {
    if (!isset($sections[$sec])) {
        echo "nota: la sezione «" . ucfirst($sec) . "» non c'è, e nemmeno la sua voce a piè di pagina.\n";
        continue;
    }
    foreach (LG_ABOUT as $other) {
        check(!str_contains($sections[$sec], 'id="' . $other . '"'), "sezione $sec: non deve contenere id=\"$other\" (il titolo lo mette il looking glass)");
    }
    check(!preg_match('/<\s*(script|style|iframe|form)\b/i', $sections[$sec]), "sezione $sec: solo testo e collegamenti");
    $pg = lg_page(['r' => (string)array_key_first($routers), 't' => 'route', 'q' => ''], null, ['about' => $sec]);
    check(substr_count($pg, '<h3 id="' . $sec . '">') === 1 && str_contains($pg, '<details class="guide" open>'), "sezione $sec: compare nella guida");
}

// --- la pagina iniziale con questa configurazione
$rids = array_map('strval', array_keys($routers));
$home = lg_page(['r' => $rids[0], 't' => 'route', 'q' => ''], null);
check(str_contains($home, '<title>Looking glass ' . lg_as() . '</title>') && str_contains($home, '<span class="brand">' . lg_as() . '</span>'), 'pagina iniziale: titolo con il numero di AS');
preg_match_all('~href="/\?r=([^&"]*)&amp;~', $home, $m);
check($m[1] !== [] && array_diff(array_unique($m[1]), $rids) === [], 'guida: gli esempi usano solo i router configurati');
foreach ($rids as $rid) {
    check(str_contains($home, 'value="' . h($rid) . '"'), "pagina iniziale: il router '$rid' si può scegliere");
}

// --- se questa è la rete dei fixture, la configurazione dei test deve restarle uguale (altrimenti i test
//     provano una rete che non è più quella in produzione). Per ogni altra rete questo controllo non c'è.
if (lg_asn() === $fixture['asn']) {
    foreach ($fixture as $k => $v) {
        if (!in_array($k, ['logo', 'about_file'], true)) {
            check(($c[$k] ?? null) === $v, "rete dei fixture: '$k' è diverso tra app/config.php e tests/config.php");
        }
    }
    $real = is_file((string)($c['about_file'] ?? '')) ? (require $c['about_file'])($c) : null;
    check($real === (require $fixture['about_file'])($c), 'rete dei fixture: app/about.php e tests/about.php dicono cose diverse');
}

exec('rm -rf ' . escapeshellarg($tmp));
echo "$n controlli, $fail falliti.\n";
exit($fail === 0 ? 0 : 1);
