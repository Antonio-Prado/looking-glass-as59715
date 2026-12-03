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
$kind = fn(mixed $v): string => is_int($v) || is_float($v) ? 'number' : gettype($v);
$optional = ['operator_logo', 'credits', 'rpki_public'];   // keys an installation may leave out
foreach ($fixture as $k => $v) {
    if (in_array($k, $optional, true) && !array_key_exists($k, $c)) {
        continue;
    }
    check(array_key_exists($k, $c), "config.php: the key '$k' is missing");
    if (array_key_exists($k, $c)) {
        check($kind($c[$k]) === $kind($v), "config.php: '$k' must be of type " . $kind($v) . ', it is ' . $kind($c[$k]));
    }
}

// --- identità
$asnOk = true;
try {
    lg_asn();
} catch (Throwable) {
    $asnOk = false;
}
check($asnOk, "config.php: 'asn' must be the AS number, an integer");
if (!$asnOk) {
    echo "$n checks, $fail failed.\n";
    exit(1);
}
$https = fn(mixed $u): bool => is_string($u) && (bool)preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#D', $u);
check(is_string($c['operator'] ?? null), "config.php: 'operator' must be a string (it may be empty)");
check(($c['home_url'] ?? '') === '' || $https($c['home_url']), "config.php: 'home_url' must be an https address, or empty");
check($https($c['public_url'] ?? null), "config.php: 'public_url' must be the https address of the looking glass");
check(($c['project_url'] ?? '') === '' || $https($c['project_url']), "config.php: 'project_url' must be an https address, or empty");
// RPKI: your own validator, the public one, or none
check(($c['rpki_api'] ?? null) === '' || $https($c['rpki_api'] ?? null), "config.php: 'rpki_api' must be the https address of your RPKI validator, or empty");
if (array_key_exists('rpki_public', $c)) {
    $p = $c['rpki_public'];
    check(is_array($p) && is_string($p['url'] ?? null) && ($p['url'] === '' || $https($p['url'])), "config.php: 'rpki_public' must have 'url', an https address or empty");
    foreach (['timeout', 'budget'] as $k) {
        check(!is_array($p) || !isset($p[$k]) || is_int($p[$k]) || is_float($p[$k]), "config.php: '$k' in 'rpki_public' must be a number of seconds");
    }
}
check(($c['contact'] ?? '') === '' || filter_var($c['contact'], FILTER_VALIDATE_EMAIL) !== false, "config.php: 'contact' must be an e-mail address, or empty");
check(in_array($c['timezone'] ?? '', DateTimeZone::listIdentifiers(), true), "config.php: 'timezone' is not a known time zone (without one, dates are in UTC)");
foreach (($c['texts'] ?? []) as $k => $t) {
    check(is_string($k) && is_string($t), "config.php: 'texts' must contain strings only");
}

// --- router
$routers = $c['routers'] ?? [];
check(is_array($routers) && $routers !== [], "config.php: 'routers' must have at least one router");
foreach ((is_array($routers) ? $routers : []) as $rid => $r) {
    check((bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/D', (string)$rid), "router '$rid': the key (the value of r in the address) must be made of letters, digits, dots, dashes and underscores");
    $rid = (string)$rid;   // PHP rende intera una chiave di sole cifre
    check(is_array($r) && is_string($r['host'] ?? null) && $r['host'] !== '' && is_string($r['place'] ?? null) && $r['place'] !== '', "router '$rid': 'host' and 'place' are required");
    check(!is_array($r) || !is_string($r['host'] ?? null) || (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/D', $r['host']),
        "router '$rid': 'host' is the alias in ssh/config, made of letters, digits, dots and dashes");
    check(!isset($r['source4']) || filter_var($r['source4'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, "router '$rid': 'source4' must be an IPv4 address");
    $drvOk = true;
    try {
        lg_driver(is_array($r) ? $r : []);
    } catch (Throwable) {
        $drvOk = false;
    }
    check($drvOk, "router '$rid': its driver cannot be loaded (see app/drivers/)");
    foreach (['lon' => 180, 'lat' => 90] as $k => $max) {
        check(!isset($r[$k]) || ((is_int($r[$k]) || is_float($r[$k])) && abs($r[$k]) <= $max), "router '$rid': '$k' must be a number of degrees");
    }
}

// --- logo e robots.txt
$rb = (string)@file_get_contents($public . '/robots.txt');
$src = $c['logo']['src'] ?? '';
if ($src !== '') {
    $logo = lg_logo();
    check($logo !== null, "config.php: 'logo' is not valid ('src' is a file in public_html/, for example '/logo.png')");
    if ($logo !== null) {
        $size = @getimagesize($public . $logo['src']);
        check(is_array($size), 'logo: the file public_html' . $logo['src'] . ' does not exist or is not an image');
        check(!is_array($size) || ($size[0] === $logo['fw'] && $size[1] === $logo['fh']),
            'logo: the size of the file (' . (is_array($size) ? $size[0] . 'x' . $size[1] : '?') . ") is not the one declared in 'file_width' and 'file_height'");
        check(str_contains($rb, "\nAllow: " . $logo['src'] . "\n"), 'robots.txt: the line "Allow: ' . $logo['src'] . '" is missing; it lets link previews read the logo');
    }
}
// the logo of the operator, in the footer (optional)
if (($c['operator_logo']['src'] ?? '') !== '') {
    $op = lg_logo('operator_logo');
    check($op !== null, "config.php: 'operator_logo' is not valid ('src' is a file in public_html/, for example '/operator.png')");
    if ($op !== null) {
        $size = @getimagesize($public . $op['src']);
        check(is_array($size), 'operator_logo: the file public_html' . $op['src'] . ' does not exist or is not an image');
        check(!is_array($size) || ($size[0] === $op['fw'] && $size[1] === $op['fh']),
            'operator_logo: the size of the file (' . (is_array($size) ? $size[0] . 'x' . $size[1] : '?') . ") is not the one declared in 'file_width' and 'file_height'");
    }
} elseif (array_key_exists('operator_logo', $c)) {
    check(is_array($c['operator_logo']), "config.php: 'operator_logo' must be a list like 'logo' (an empty 'src' means no logo of the operator)");
}
// the credits in the footer (optional): every logo written in config.php must be one the page shows
if (array_key_exists('credits', $c)) {
    check(is_array($c['credits']), "config.php: 'credits' must be a list of groups (an empty list means no credits)");
    $shown = lg_credits();
    foreach (is_array($c['credits']) ? array_values($c['credits']) : [] as $gi => $g) {
        $want = is_array($g) && is_array($g['logos'] ?? null) ? array_values($g['logos']) : [];
        $where = "credits, group " . ($gi + 1) . (is_array($g) && is_string($g['label'] ?? null) ? ' ("' . $g['label'] . '")' : '');
        check($want !== [], "$where: it needs a list 'logos' with at least one logo");
        $got = 0;
        foreach ($want as $li => $l) {
            $img = lg_image($l, 28);
            $ok = $img !== null && is_string($l['name'] ?? null) && trim($l['name']) !== '' && strlen(trim($l['name'])) <= 60
                && is_string($l['url'] ?? null) && (bool)preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#D', $l['url']);
            check($ok, "$where, logo " . ($li + 1) . ": it needs 'src' (a file in public_html/), 'name' and 'url' (an https address)");
            if ($ok) {
                $got++;
                $size = @getimagesize($public . $img['src']);
                check(is_array($size), "$where: the file public_html" . $img['src'] . ' does not exist or is not an image');
                check(!is_array($size) || ($size[0] === $img['fw'] && $size[1] === $img['fh']),
                    "$where: the size of public_html" . $img['src'] . ' (' . (is_array($size) ? $size[0] . 'x' . $size[1] : '?') . ") is not the one declared in 'file_width' and 'file_height'");
            }
        }
        check(!is_array($g) || !isset($g['label']) || (is_string($g['label']) && strlen(trim($g['label'])) <= 60), "$where: 'label' must be a text of at most 60 characters");
    }
    check(array_sum(array_map(fn(array $g): int => count($g['logos']), $shown)) === array_sum(array_map(fn($g): int => is_array($g) && is_array($g['logos'] ?? null) ? count($g['logos']) : 0, is_array($c['credits']) ? $c['credits'] : [])),
        "config.php: the page does not show every logo written in 'credits'");
}

// --- sezioni dell'operatore
$sections = lg_about_sections();
foreach (LG_ABOUT as $sec) {
    if (!isset($sections[$sec])) {
        echo 'note: there is no section "' . ucfirst($sec) . "\", and no item for it at the bottom of the page.\n";
        continue;
    }
    foreach (LG_ABOUT as $other) {
        check(!str_contains($sections[$sec], 'id="' . $other . '"'), "section $sec: it must not contain id=\"$other\" (the looking glass adds the heading)");
    }
    check(!preg_match('/<\s*(script|style|iframe|form)\b/i', $sections[$sec]), "section $sec: text and links only");
    $pg = lg_page(['r' => (string)array_key_first($routers), 't' => 'route', 'q' => ''], null, ['about' => $sec]);
    check(substr_count($pg, '<h3 id="' . $sec . '">') === 1 && str_contains($pg, '<details class="guide" open>'), "section $sec: shown in the guide");
}

// --- la pagina iniziale con questa configurazione
$rids = array_map('strval', array_keys($routers));
$home = lg_page(['r' => $rids[0], 't' => 'route', 'q' => ''], null);
check(str_contains($home, '<title>Looking glass ' . lg_as() . '</title>') && str_contains($home, '<span class="brand">' . lg_as() . '</span>'), 'home page: title with the AS number');
preg_match_all('~href="/\?r=([^&"]*)&amp;~', $home, $m);
check($m[1] !== [] && array_diff(array_unique($m[1]), $rids) === [], 'guide: the examples use the configured routers only');
foreach ($rids as $rid) {
    check(str_contains($home, 'value="' . h($rid) . '"'), "home page: the router '$rid' can be chosen");
}

// --- se questa è la rete dei fixture, la configurazione dei test deve restarle uguale (altrimenti i test
//     provano una rete che non è più quella in produzione). Per ogni altra rete questo controllo non c'è.
if (lg_asn() === $fixture['asn']) {
    foreach ($fixture as $k => $v) {
        if (!in_array($k, ['logo', 'operator_logo', 'credits', 'about_file'], true)) {
            check(($c[$k] ?? null) === $v, "fixture network: '$k' differs between app/config.php and tests/config.php");
        }
    }
    $real = is_file((string)($c['about_file'] ?? '')) ? (require $c['about_file'])($c) : null;
    check($real === (require $fixture['about_file'])($c), 'fixture network: app/about.php and tests/about.php differ');
}

echo lg_as() . ', ' . count($rids) . ' router' . (count($rids) === 1 ? '' : 's') . ': ' . implode(', ', $rids) . "\n";
echo 'RPKI: ' . match (lg_rpki_source()['kind']) {
    'own'    => 'your validator at ' . lg_rpki_source()['url'],
    'public' => 'the public Cloudflare validator (prefixes and origin AS numbers of the answers are sent to it)',
    default  => 'no validator: ROA and ASPA will be shown as not checked',
} . "\n";
exec('rm -rf ' . escapeshellarg($tmp));
echo "$n checks, $fail failed.\n";
exit($fail === 0 ? 0 : 1);
