<?php
// Prova di iniezione HTML (XSS) sul looking glass, senza router.
//   php tests/xss.php                 dati ostili in ogni campo che arriva da fuori (router, DNS, RIPE, NLNOG,
//                                     Routinator, visitatore); la pagina prodotta è letta con un parser HTML5
//   php tests/xss.php --scan <file>   controlla i risultati salvati di un archivio snapshots.sqlite (sola lettura);
//                                     non carica l'applicazione: si può dare a php anche da standard input
// Origine: https://mxsasha.eu/posts/gcore-looking-glass-xss-legal-threat/ (traceroute di un looking glass
// che mostrava il nome PTR senza codifica; il risultato salvato rendeva l'iniezione permanente).
declare(strict_types=1);

// ---------------------------------------------------------------- rivelatore

/** Elementi che la pagina del looking glass produce davvero: ogni altro elemento è un'iniezione. */
const XSS_TAGS = ['html', 'head', 'meta', 'title', 'link', 'script', 'body', 'main', 'header', 'a', 'img', 'div',
    'h1', 'h2', 'h3', 'p', 'span', 'form', 'fieldset', 'legend', 'label', 'input', 'select', 'option', 'button',
    'section', 'code', 'pre', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'strong', 'br', 'dl', 'dt', 'dd',
    'ul', 'ol', 'li', 'details', 'summary', 'footer', 'figure', 'svg', 'image', 'path', 'circle', 'text'];
/** Indirizzi ammessi in href, src e action: percorsi del sito, il sito di AS59715, la casella del NOC. */
// gli indirizzi del progetto su GitHub (riga a piè di pagina) sono ammessi solo in tre forme: progetto, release, commit
// lo stesso per l'indirizzo del visitatore (RIPEstat) e per il DOI con cui citare il progetto
const XSS_URL_OK = '~^(?:/(?![/\\\\])\S*|https://as59715\.net/|https://example\.(?:net|org)/[a-z]*|https://lg\.as59715\.net/\S*|mailto:noc@as59715\.net'
    . '|https://stat\.ripe\.net/resource/(?:[0-9a-f.]|%3A){2,60}|https://doi\.org/10\.[0-9]{4,9}/[A-Za-z0-9._-]{1,100}'
    . '|https://github\.com/Antonio-Prado/ultimate-looking-glass(?:/releases/tag/v[0-9]+\.[0-9]+\.[0-9]+|/commit/[0-9a-f]{40})?)$~D';

/** Difetti trovati leggendo l'HTML come lo legge un browser. Lista vuota = nessuna iniezione. */
function xss_findings(string $html, bool $fragment = true): array
{
    if ($fragment) {
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>t</title></head><body>' . $html . '</body></html>';
    }
    $doc = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
    $bad = [];
    $h1 = 0;
    foreach ($doc->querySelectorAll('*') as $el) {
        $name = strtolower($el->localName);
        $h1 += $name === 'h1' ? 1 : 0;
        if (!in_array($name, XSS_TAGS, true)) {
            $bad[] = "elemento <$name>";
        }
        if ($name === 'script' && !preg_match('~^/lg\.js\?v=[0-9]+$~D', (string)$el->getAttribute('src'))) {
            $bad[] = 'script estraneo';
        }
        if ($name === 'script' && trim((string)$el->textContent) !== '') {
            $bad[] = 'script con codice nella pagina';
        }
        if ($name === 'link' && !preg_match('~^/lg\.css\?v=[0-9]+$~D', (string)$el->getAttribute('href'))) {
            $bad[] = 'link estraneo';
        }
        if ($name === 'meta' && $el->hasAttribute('http-equiv')) {
            $bad[] = 'meta http-equiv';
        }
        if ($name === 'img' && !preg_match('~^/(flags/[a-z]{2}\.svg|logo-test\.png)$~D', (string)$el->getAttribute('src'))) {
            $bad[] = 'immagine estranea: ' . $el->getAttribute('src');
        }
        if ($name === 'image' && $el->getAttribute('href') !== '/world-v1.svg') {
            $bad[] = 'sfondo estraneo: ' . $el->getAttribute('href');
        }
        foreach ($el->attributes as $a) {
            $an = strtolower($a->name);
            if (str_starts_with($an, 'on') || in_array($an, ['style', 'srcdoc', 'formaction', 'crossorigin', 'srcset',
                'ping', 'background', 'poster', 'data', 'xlink:href'], true)) {
                $bad[] = "attributo $an su <$name>";
            }
            if (in_array($an, ['href', 'src', 'action'], true) && !preg_match(XSS_URL_OK, $a->value)) {
                $bad[] = "indirizzo non ammesso in $an su <$name>: " . $a->value;
            }
        }
    }
    if ($h1 > 1) {
        $bad[] = 'più di un h1';
    }
    return array_values(array_unique($bad));
}

// ---------------------------------------------------------------- risultati salvati

if (($argv[1] ?? '') === '--scan') {
    $db = new PDO('sqlite:' . ($argv[2] ?? ''), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $tot = $badRows = $oddQuery = 0;
    $byCmd = [];
    $sample = [];
    foreach ($db->query('SELECT id, t, router, command, query, html FROM snap ORDER BY t') as $row) {
        $tot++;
        $cmd = (string)$row['command'];
        $byCmd[$cmd] = ($byCmd[$cmd] ?? 0) + 1;
        $html = @gzuncompress((string)$row['html']);
        if ($html === false) {
            $badRows++;
            echo "DIFETTO {$row['id']}: HTML non leggibile\n";
            continue;
        }
        $f = xss_findings($html);
        if ($f) {
            $badRows++;
            echo "DIFETTO {$row['id']} ($cmd, " . date('Y-m-d H:i', (int)$row['t']) . '): ' . implode('; ', $f) . "\n";
        }
        if (preg_match('/[<>"\'`\x00-\x1f]/', (string)$row['query'])) {
            $oddQuery++;
            echo "ARGOMENTO INSOLITO {$row['id']} ($cmd): " . json_encode((string)$row['query']) . "\n";
        }
        // un esempio per tipo (l'ultimo), più l'ultimo con la mappa: servono alla prova della CSP
        $sample[$cmd] = $row['id'];
        if (str_contains($html, 'class="pathmap"')) {
            $sample['detail con mappa'] = $row['id'];
        }
    }
    ksort($byCmd);
    echo "Risultati salvati letti: $tot; con difetti: $badRows; con argomento insolito: $oddQuery\n";
    echo 'Per comando: ' . json_encode($byCmd) . "\n";
    echo 'Esempi: ' . json_encode($sample) . "\n";
    exit($badRows > 0 ? 1 : 0);
}

// ---------------------------------------------------------------- prova sul codice

$tmp = sys_get_temp_dir() . '/lgxss-' . bin2hex(random_bytes(4));
mkdir($tmp . '/var', 0700, true);
putenv('LG_BASE=' . $tmp);
require __DIR__ . '/../app/lg.php';
lg_cfg(require __DIR__ . '/config.php');   // la rete dei fixture, non app/config.php
date_default_timezone_set('Europe/Rome');
@mkdir($tmp . '/public_html/flags', 0755, true);
foreach (['it', 'us'] as $cc) {
    copy(__DIR__ . "/../public_html/flags/$cc.svg", "$tmp/public_html/flags/$cc.svg");
}
$fix = __DIR__ . '/../fixtures';

/** Il carico dell'articolo (nome PTR, senza spazi) e altre forme. */
$RAW = [
    'articolo: PTR di Gcore' => "f.<marquee><h1/onmouseover=fetch`//s42.re/d.png`>marquee<img/src='//s42.re/d.png'/crossorigin='anonymous'>.d.s42.re",
    'script'                 => '"><script>alert(1)</script>',
    'svg onload'             => "'><svg/onload=alert(1)>",
    'img con spazi'          => '<img src=x onerror=alert(1)>',
    'uscita da pre e title'  => '</pre></code></title></textarea><script>alert(1)</script>',
    'attributo, virgolette'  => '" onmouseover="alert(1)" x="',
    'attributo, apici'       => "' onmouseover='alert(1)' x='",
    'tag semplice'           => '<u>pwn</u>',
    'segnaposto del tooltip' => '__TTID__"><img/src=x/onerror=alert(1)>',
    'UTF-8 non valido'       => "\xff\xfe<script>alert(1)</script>",
];
/** Forme con entità: lg_d() decodifica le entità del JSON di Junos, quindi ogni uso deve ricodificare. */
$ENC = [
    'entità con nome'  => '&lt;img/src=x/onerror=alert(1)&gt;',
    'entità numeriche' => '&#60;script&#62;alert(1)&#60;/script&#62;',
    'entità doppie'    => '&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;',
    'entità virgolette' => '&quot; onmouseover=&quot;alert(1)&quot; x=&quot;',
];
$ALL = $RAW + $ENC;
$NAMES = array_keys($ALL);

$CUR = '';        // carico in uso, letto dalle ricerche finte
$ROA_STATE = 'invalid';
lg_enrich([
    // AS 200000+i porta il carico i nel nome e nel paese (lg_render_asn memorizza per AS)
    'asinfo'  => function (int $a) use ($ALL, $NAMES): ?array {
        if ($a >= 200000 && isset($NAMES[$a - 200000])) {
            $p = $ALL[$NAMES[$a - 200000]];
            return ['name' => $p, 'cc' => $p];
        }
        return ['name' => 'TEST-AS Test', 'cc' => $a === 15169 ? 'US' : 'IT'];
    },
    'aspa'    => fn(int $a) => $a % 3 === 0 ? [6762, 12874] : ($a % 3 === 1 ? false : null),
    // le community degli AS di prova restano senza descrizione: così si passa dal ramo «Community of AS n (nome)»
    'comm'    => function (string $c) use (&$CUR): ?string {
        return preg_match('/^2000[0-9]{2}:/', $c) ? null : $CUR;
    },
    'roa'     => function (string $p, int $o) use (&$CUR, &$ROA_STATE): array {
        $v = [['asn' => $o, 'prefix' => $CUR, 'max' => 24]];
        return ['state' => $ROA_STATE, 'matched' => $ROA_STATE === 'valid' ? $v : [], 'unmatched_as' => $v, 'unmatched_length' => $v];
    },
    'sources' => function () use (&$CUR): array {
        return ['asn' => $CUR, 'aspa' => $CUR, 'nlnog' => $CUR];
    },
]);

$fail = 0;
$n = 0;
$stats = [];
function check(bool $ok, string $what): void
{
    global $fail, $n;
    $n++;
    if (!$ok) {
        $fail++;
        echo "FAIL: $what\n";
    }
}

/** Controlla una resa: nessun difetto per il parser e, se il carico ha caratteri da codificare, mai in chiaro. */
function probe(string $sink, string $pname, string $p, string $html, bool $fragment): void
{
    global $stats;
    $f = xss_findings($html, $fragment);
    check($f === [], "$sink / $pname: " . implode('; ', $f));
    if (preg_match('/[<"\']/', $p)) {
        check(!str_contains($html, $p), "$sink / $pname: carico presente in chiaro");
    }
    $stats[$sink] ??= ['rese' => 0, 'visibile' => 0];
    $stats[$sink]['rese']++;
    // il campo è arrivato davvero sulla pagina (codificato)? Serve a sapere che la prova non gira a vuoto
    $clean = (string)preg_replace('/[\x80-\xff]/', '', $p);
    $seen = false;
    foreach ([$clean, html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8')] as $form) {
        $seen = $seen || str_contains($html, h(substr($form, 0, 10)));
    }
    $stats[$sink]['visibile'] += $seen ? 1 : 0;
}

$router = lg_cfg()['routers']['sbt'];
$res = fn(string $out, array $extra = []) => ['t' => time(), 'out' => $out, 'cached' => false, 'timedout' => false] + $extra;
$t4 = ['ip' => '1.2.3.4', 'len' => null, 'af' => 4];
$d = fn(string $v) => [['data' => $v]];
$jenc = fn($v) => (string)json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE);

// --- 0. il rivelatore riconosce ogni carico quando NON è codificato (altrimenti la prova non proverebbe nulla)
foreach ($RAW as $name => $p) {
    $seen = xss_findings('<pre>' . $p . '</pre>') || xss_findings('<input value="' . $p . '">') || xss_findings("<input value='" . $p . "'>");
    check((bool)$seen, "rivelatore: riconosce «{$name}» in chiaro");
}
foreach ($ENC as $name => $p) {
    $dec = html_entity_decode($p, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $dec2 = html_entity_decode($dec, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $seen = xss_findings('<pre>' . $dec . '</pre>') || xss_findings('<input value="' . $dec . '">') || xss_findings('<pre>' . $dec2 . '</pre>');
    check((bool)$seen, "rivelatore: riconosce «{$name}» una volta decodificato");
}

// --- 1. pagine vere (fixture dei router): nessun falso allarme
$real = [
    ['detail', '8.8.8.8', 'r4-google.json'], ['detail', '8.8.8.8', 'r4-google-protect.json'], ['detail', '1.0.164.165', 'r4-blackhole.json'],
    ['detail', '2001:4860:4860::8888', 'r6-google.json'], ['summary', '', 'bgp-summary.json'], ['trace', '8.8.8.8', 't4-asn.txt'],
    ['trace', '2001:4860:4860::8888', 't6-google.txt'], ['ping', '8.8.8.8', 'p4-google.txt'], ['aspath', '^6762 15169$', 'aspath4.txt'],
];
$ROA_STATE = 'valid';
$CUR = 'Route learnt in Milano';
foreach ($real as [$type, $q, $file]) {
    $target = lg_parse_for($type, $q, false);
    $r = ['type' => $type, 'cmd' => lg_display_command($type, $target, 'sbt'), 'router' => $router, 'target' => $target,
          'res' => $res((string)file_get_contents("$fix/$file"))];
    $page = lg_page(['r' => 'sbt', 't' => $type, 'q' => $q, 'v' => '4'], $r);
    $f = xss_findings($page, false);
    check($f === [], "pagina vera $type ($file): " . implode('; ', $f));
}
$mtr = (string)file_get_contents("$fix/mtr4.txt") . LG_MTR_SEP . (string)file_get_contents("$fix/mtr4-lookup.txt");
$r = ['type' => 'mtr', 'cmd' => 'traceroute monitor 8.8.8.8', 'router' => $router, 'target' => ['ip' => '8.8.8.8', 'len' => null, 'af' => 4], 'res' => $res($mtr)];
check(xss_findings(lg_page(['r' => 'sbt', 't' => 'mtr', 'q' => '8.8.8.8', 'v' => '4'], $r), false) === [], 'pagina vera mtr');
// la figura della mappa (percorso attivo con il luogo dichiarato da Sparkle)
$fig = lg_render_pathmap(['active' => true, 'discard' => false, 'peer_as' => 6762, 'comms' => ['6762:13900']], $router);
check($fig !== '' && xss_findings($fig) === [], 'figura della mappa: nessun falso allarme');

// --- 2. dati ostili, un carico alla volta, in ogni punto d'ingresso
$i = -1;
foreach ($ALL as $pname => $p) {
    $i++;
    $CUR = $p;
    $evilAs = 200000 + $i;
    $req = ['r' => 'sbt', 't' => 'trace', 'q' => '1.2.3.4', 'v' => '4'];

    // traceroute: il nome PTR al posto dell'indirizzo, come nell'articolo (i nostri comandi hanno no-resolve:
    // qui si prova che cosa succederebbe se il router rispondesse lo stesso con un nome)
    $out = "traceroute to $p (1.2.3.4), 20 hops max, 52 byte packets\n"
        . " 1  $p (89.221.32.156) [AS  6762]  10.096 ms  9.676 ms  9.703 ms\n"
        . " 2  * $p [AS  $evilAs]  17.4 ms *\n 3  1.2.3.4 [AS $p]  1 ms\n";
    $r = ['type' => 'trace', 'cmd' => 'traceroute 1.2.3.4', 'router' => $router, 'target' => $t4 + ['host' => $p], 'res' => $res($out)];
    probe('traceroute (testo)', $pname, $p, lg_page($req, $r), false);

    // ping: Junos non ha no-resolve nel nostro comando, la difesa è la sola codifica
    $out = "PING $p (1.2.3.4): 56 data bytes\n64 bytes from $p (1.2.3.4): icmp_seq=0 ttl=120 time=17.7 ms\n"
        . "36 bytes from $p: Time to live exceeded\n--- $p ping statistics ---\n";
    $r = ['type' => 'ping', 'cmd' => 'ping 1.2.3.4', 'router' => $router, 'target' => $t4 + ['host' => $p], 'res' => $res($out, ['timedout' => true])];
    probe('ping (testo)', $pname, $p, lg_page(['t' => 'ping'] + $req, $r), false);

    // mtr: nome nella colonna Host; ricerca degli AS con prefisso e AS path ostili
    $look = "inet.0: 5 destinations, 5 routes\n* V 8.8.8.0/24         B 170        100       >1.2.3.4   6762 $p $evilAs I\n"
        . "* V $p B 170 100 >1.2.3.4 6762 I\n* ? 1.2.3.0/24 I 170 100 >1.2.3.4 $p\n";
    $main = "HOST: edge-01-sbt   Loss%   Snt   Last   Avg  Best  Wrst StDev\n"
        . "  1. $p   0.0%    10    1.0   1.0   1.0   1.0   0.0\n  2. 8.8.8.8   10.0%    10    1.0   1.0   1.0   1.0   0.0\n"
        . "  3. 1.2.3.9   0.0%    10    1.0   1.0   1.0   1.0   0.0\n";
    $r = ['type' => 'mtr', 'cmd' => 'traceroute monitor 1.2.3.4', 'router' => $router, 'target' => $t4 + ['host' => $p], 'res' => $res($main . LG_MTR_SEP . $look)];
    probe('mtr (tabella)', $pname, $p, lg_page(['t' => 'mtr'] + $req, $r), false);
    // mtr che non si riesce a leggere: ripiego sul testo
    $r['res'] = $res("  1. $p\n" . $p . "\n" . LG_MTR_SEP . $look);
    probe('mtr (ripiego testo)', $pname, $p, lg_page(['t' => 'mtr'] + $req, $r), false);

    // show route in JSON: ogni campo ostile. Due forme: tutto ostile, e un instradamento ben formato
    // (attivo, di blackhole, dal nostro server) con i campi mostrati ostili.
    $entryAll = [
        'active-tag' => $d($p), 'protocol-name' => $d($p), 'as-path' => $d("AS path: $p\nAS path: Recorded $p"),
        'local-preference' => $d($p), 'nh-type' => $d($p), 'inactive-reason' => $d($p), 'validation-state' => $d($p),
        'age' => $d($p), 'communities' => [['community' => [$d($p)[0], ['data' => '59715:666']]]], 'peer-id' => $d($p),
        'gateway' => $d($p), 'preference' => $d($p), 'metric' => $d($p), 'peer-as' => $d($p),
        'nh' => [['to' => $d($p), 'selected-next-hop' => [['data' => [null]]]]], 'bgp-rt-flag' => [$d($p)[0], $d('Multipath')[0]],
    ];
    $entryOk = [
        'active-tag' => $d('*'), 'protocol-name' => $d('BGP'), 'as-path' => $d("AS path: 6762 $p $evilAs I"),
        'local-preference' => $d($p), 'inactive-reason' => $d($p), 'validation-state' => $d($p), 'age' => $d($p),
        'communities' => [['community' => [['data' => '59715:666'], ['data' => '59715:61'], ['data' => '6762:13900'], ['data' => "$evilAs:1"], $d($p)[0]]]],
        'gateway' => $d('198.51.100.243'), 'preference' => $d($p), 'metric' => $d($p), 'peer-as' => $d('6762'),
        'nh' => [['to' => $d('8.8.4.4'), 'selected-next-hop' => [['data' => [null]]]]], 'bgp-rt-flag' => [$d($p)[0]],
    ];
    $entryInactive = ['active-tag' => $d(' '), 'peer-as' => $d((string)$evilAs), 'as-path' => $d("AS path: $evilAs {" . $p . '} ?')] + $entryOk;
    foreach (['tutto ostile' => [[$p, $p, [$entryAll]]], 'ben formato' => [['1.2.3.4', '32', [$entryOk, $entryInactive]], [$p, '24', [$entryOk]]]] as $shape => $rts) {
        $json = $jenc(['route-information' => [['route-table' => [['rt' => array_map(
            fn($x) => ['rt-destination' => $d($x[0]), 'rt-prefix-length' => $d($x[1]), 'rt-entry' => $x[2]], $rts)]]]]]);
        check(lg_route_parse($json) !== null, "show route / $pname / $shape: il JSON di prova è leggibile");
        foreach (['detail', 'route', 'terse'] as $mode) {
            foreach (['valid', 'invalid', 'not-found'] as $ROA_STATE) {
                $r = ['type' => $mode, 'cmd' => 'show route 1.2.3.4', 'router' => $router, 'target' => $t4, 'res' => $res($json)];
                probe("show route ($mode)", $pname, $p, lg_page(['t' => 'detail'] + $req, $r), false);
            }
        }
    }

    // bgp summary in JSON
    $peer = fn(string $as, string $addr) => ['peer-as' => $d($as), 'peer-address' => $d($addr), 'peer-state' => $d($p), 'elapsed-time' => $d($p),
        'description' => $d($p), 'bgp-rib' => [['name' => $d('inet.0'), 'active-prefix-count' => $d($p), 'received-prefix-count' => $d($p), 'accepted-prefix-count' => $d($p)],
                      ['name' => $d($p)]]];
    $json = $jenc(['bgp-information' => [['bgp-peer' => [$peer('15169', '8.8.8.8+179'), $peer((string)$evilAs, '8.8.4.4'), $peer('64496', $p),
        $peer('59715', '169.254.63.100'), $peer($p, $p)]]]]);
    $r = ['type' => 'summary', 'cmd' => 'show bgp summary', 'router' => $router, 'target' => ['kind' => 'none'], 'res' => $res($json)];
    probe('bgp summary', $pname, $p, lg_page(['t' => 'summary', 'q' => ''] + $req, $r), false);

    // ricerca per AS path (testo terse); l'espressione non può essere ostile (convalidata), qui lo è lo stesso
    foreach (['aspath' => ['kind' => 'regex', 're' => $p], 'asn' => ['kind' => 'asn', 'asn' => $evilAs]] as $type => $target) {
        $r = ['type' => $type, 'cmd' => 'show route aspath-regex', 'router' => $router, 'target' => $target, 'res' => $res($look)];
        probe('ricerca AS path', $pname, $p, lg_page(['t' => $type] + $req, $r), false);
        $r['res'] = $res("* V 1.2.3.0/24 B 170 100 >1.2.3.4 $p", ['timedout' => true]);
        probe('ricerca AS path', $pname, $p, lg_page(['t' => $type] + $req, $r), false);
    }

    // rpki check: ROA con prefisso ostile dal validatore
    foreach (['valid', 'invalid', 'not-found'] as $ROA_STATE) {
        $v = [['asn' => $evilAs, 'prefix' => $p, 'max' => 24]];
        $r = ['type' => 'rpki', 'cmd' => 'rpki check', 'router' => $router, 'target' => ['kind' => 'rpki', 'prefix' => '8.8.8.0/24', 'asn' => $evilAs, 'af' => 4],
              'rpki' => ['state' => $ROA_STATE, 'matched' => $v, 'unmatched_as' => $v, 'unmatched_length' => $v], 'res' => $res('')];
        probe('rpki check', $pname, $p, lg_page(['t' => 'rpki'] + $req, $r), false);
    }

    // il visitatore: ogni parametro ostile, con e senza esecuzione; nessun testo ostile deve arrivare al router
    $_GET = ['r' => $p, 't' => $p, 'v' => $p, 'q' => $p];
    $rq = lg_request();
    probe('parametri della richiesta', $pname, $p, lg_page($rq, null), false);
    foreach (array_keys(LG_TYPES) as $type) {
        if ($type === 'summary') {
            continue; // non ha argomento
        }
        $rq = ['r' => 'sbt', 't' => $type, 'q' => substr($p, 0, 200), 'v' => '4'];
        try {
            $result = lg_handle($rq, function () use ($type, $pname): array {
                throw new RuntimeException("argomento ostile arrivato al router ($type, $pname)");
            });
            check(isset($result['error']) && ($result['status'] ?? 0) === 400, "argomento ostile rifiutato ($type, $pname)");
            probe('argomento rifiutato', $pname, $p, lg_page($rq, $result), false);
        } catch (RuntimeException $e) {
            check(false, $e->getMessage());
        }
    }
    check(!lg_valid_hostname(strtolower($p)), "nome host ostile non valido ($pname)");
    // errore qualunque restituito dal runner
    probe('messaggio di errore', $pname, $p, lg_page($req, ['error' => $p, 'status' => 502, 'type' => 'trace', 'cmd' => $p, 'router' => ['host' => $p]]), false);

    // risultato salvato: l'argomento torna nel titolo, nel campo e nel collegamento «Run it again now»
    $sid = lg_snap_save(['r' => 'sbt', 't' => 'detail', 'q' => $p, 'v' => '4'], time(), '<p class="verdict none">ok</p>');
    $s = $sid !== null ? lg_snap_load($sid) : null;
    check(is_array($s) && $s['query'] === $p, "risultato salvato riletto ($pname)");
    if (is_array($s)) {
        $rq = ['r' => 'sbt', 't' => 'detail', 'q' => (string)$s['query'], 'v' => '4'];
        probe('risultato salvato', $pname, $p, lg_page($rq, null, ['saved' => $s, 'html' => $s['html'], 'snap' => $s['id']]), false);
    }
    probe('risultato salvato', $pname, $p, lg_render_saved_note(['router' => $p, 'command' => $p, 'query' => $p, 'ver' => $p, 't' => time(), 'id' => $p]), true);

    // riga del progetto a piè di pagina: release, commit e data dichiarati da chi installa (file build.json)
    foreach ([['release' => $p, 'commit' => $p, 'date' => $p], ['release' => '1.1.0' . $p, 'commit' => str_repeat('a', 40) . $p, 'date' => '2026-12-03T08:57:00Z' . $p],
              ['release' => [$p], 'commit' => [$p => $p], $p => $p]] as $build) {
        file_put_contents($tmp . '/build.json', $jenc($build));
        $line = lg_render_build();
        probe('riga del progetto', $pname, $p, $line, true);
        check(substr_count($line, '<a href="https://github.com/') === 1 && !str_contains($line, 'Release') && !str_contains($line, 'Source'), "riga del progetto: valori ostili scartati ($pname)");
    }
    file_put_contents($tmp . '/build.json', $p);
    probe('riga del progetto', $pname, $p, lg_page($req, null), false);
    @unlink($tmp . '/build.json');
    // le altre voci della riga: DOI di config.php e indirizzo del visitatore (REMOTE_ADDR), da soli e in coda a valori validi
    foreach ([[$p, $p], ['10.5281/zenodo.1' . $p, '192.0.2.7' . $p], ['10.5281/' . $p, '2001:db8::1' . $p], [$p . '10.5281/zenodo.1', $p . '192.0.2.7']] as [$doi, $addr]) {
        $line = implode(' ', lg_build_extra($doi, $addr));
        probe('riga a piè di pagina', $pname, $p, $line, true);
        check(substr_count($line, '<a ') === 2 && !str_contains($line, 'Cite') && !str_contains($line, 'Your IP'), "riga a piè di pagina: DOI e indirizzo ostili scartati ($pname)");
    }
    $_SERVER['REMOTE_ADDR'] = $p;
    probe('riga a piè di pagina', $pname, $p, lg_page($req, null, ['about' => 'privacy']), false);
    $_SERVER['REMOTE_ADDR'] = '2001:db8:aaaa:bbbb:cccc:dddd:eeee:ffff';
    probe('riga a piè di pagina', $pname, $p, lg_page($req, null, ['about' => 'accessibility']), false);
    unset($_SERVER['REMOTE_ADDR']);

    // nome e paese dell'AS (RIPE), descrizione della community (NLNOG), fonti a piè di pagina
    probe('nome AS, community, fonti', $pname, $p, lg_render_asn($evilAs) . lg_render_aspath("$evilAs $p I")
        . lg_render_comms(['comms' => ["$evilAs:1", $p, '6762:30'], 'peer' => null]) . lg_render_sources(), true);
}

exec('rm -rf ' . escapeshellarg($tmp));
echo str_pad('Punto d\'ingresso', 30) . str_pad('rese', 7, ' ', STR_PAD_LEFT) . str_pad('con il carico visibile (codificato)', 38, ' ', STR_PAD_LEFT) . "\n";
foreach ($stats as $sink => $s) {
    echo str_pad($sink, 30) . str_pad((string)$s['rese'], 7, ' ', STR_PAD_LEFT) . str_pad((string)$s['visibile'], 38, ' ', STR_PAD_LEFT) . "\n";
}
echo $fail === 0 ? "OK: $n controlli, nessuna iniezione\n" : "FALLITI $fail controlli su $n\n";
exit($fail === 0 ? 0 : 1);
