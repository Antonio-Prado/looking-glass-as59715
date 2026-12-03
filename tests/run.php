<?php
// Prove del looking glass senza router: php tests/run.php <cartella-fixtures> <cartella-output>
// Usa una LG_BASE temporanea per cache e limiti.
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/lgtest-' . bin2hex(random_bytes(4));
mkdir($tmp . '/var', 0700, true);
putenv('LG_BASE=' . $tmp);
require __DIR__ . '/../app/lg.php';
lg_cfg(require __DIR__ . '/config.php');   // la rete dei fixture, non app/config.php
date_default_timezone_set('Europe/Rome');

// Release e commit dichiarati da chi installa: così tutte le pagine prodotte qui (e lette dalla verifica di
// accessibilità) hanno la riga del progetto completa. La data è in UTC: la pagina la mostra in ora italiana.
$BUILD = ['release' => '1.1.0', 'commit' => '3a853b5105f2aeb0f084c964408d86d7a034c1df', 'date' => '2026-12-03T08:57:00Z'];
file_put_contents($tmp . '/build.json', json_encode($BUILD));
// Indirizzo del visitatore nelle pagine prodotte qui: un IPv6 di documentazione scritto per esteso, il caso più
// lungo che la riga a piè di pagina deve reggere su uno schermo stretto.
const TEST_ADDR = '2001:db8:aaaa:bbbb:cccc:dddd:eeee:ffff';
$_SERVER['REMOTE_ADDR'] = TEST_ADDR;

$fix = $argv[1] ?? __DIR__ . '/../fixtures';
$outDir = $argv[2] ?? $tmp . '/html';
@mkdir($outDir, 0755, true);
copy(__DIR__ . '/assets/logo-test.png', $outDir . '/logo-test.png');   // il logo delle pagine prodotte qui

// Bandiere disponibili nella base temporanea (solo quelle usate dai test)
@mkdir($tmp . '/public_html/flags', 0755, true);
foreach (['it', 'us', 'gb'] as $cc) {
    copy(__DIR__ . "/../public_html/flags/$cc.svg", "$tmp/public_html/flags/$cc.svg");
}
// Ricerche finte: nessuna prova va in rete né legge il database vero
$FAKE_AS = [
    6762  => ['name' => 'SEABONE-NET TELECOM ITALIA SPARKLE S.p.A.', 'cc' => 'IT'],
    12874 => ['name' => 'FASTWEB Fastweb SpA', 'cc' => 'IT'],
    15169 => ['name' => 'GOOGLE - Google LLC', 'cc' => 'US'],
    59715 => ['name' => 'SBTAP-AS Comune di San Benedetto del Tronto', 'cc' => 'IT'],
    9002  => ['name' => 'RETN-AS RETN Limited', 'cc' => 'GB'],
    666   => ['name' => '"><script>alert(1)</script>', 'cc' => '"/'],
];
lg_enrich([
    'asinfo'  => fn(int $a) => $FAKE_AS[$a] ?? null,
    'aspa'    => fn(int $a) => match ($a) { 59715 => [6762, 12874], 6762 => [0], 13335 => null, default => false },
    'comm'    => fn(string $c) => ['6762:30' => 'Route learnt in Europe', '6762:13900' => 'Route learnt in <b>Milano</b>'][$c] ?? null,
    'roa'     => fn(string $p, int $o) => match ($p) {
        '8.8.8.0/24'     => ['state' => 'valid', 'matched' => [['asn' => 15169, 'prefix' => '8.8.8.0/24', 'max' => 24]], 'unmatched_as' => [], 'unmatched_length' => []],
        '2001:4860::/32' => null,
        '1.0.164.0/24'   => ['state' => 'invalid', 'matched' => [], 'unmatched_as' => [['asn' => 38040, 'prefix' => '1.0.164.0/22', 'max' => 24]], 'unmatched_length' => []],
        default          => ['state' => 'not-found', 'matched' => [], 'unmatched_as' => [], 'unmatched_length' => []],
    },
    'sources' => fn() => ['asn' => (string)time(), 'aspa' => '2026-12-01T15:50:31Z', 'nlnog' => 'test'],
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

// --- convalida dell'input
$good = [
    ['8.8.8.8', true, ['8.8.8.8', null, 4]],
    [' 8.8.8.8 ', true, ['8.8.8.8', null, 4]],
    ['2001:4860:4860:0000:0000:0000:0000:8888', true, ['2001:4860:4860::8888', null, 6]],
    ['2A00:1450::1', true, ['2a00:1450::1', null, 6]],
    ['8.8.8.1/24', true, ['8.8.8.0', 24, 4]],
    ['8.8.8.8/32', true, ['8.8.8.8', null, 4]],
    ['2a00:1450:4001::1/48', true, ['2a00:1450:4001::', 48, 6]],
    ['1.0.164.165', false, ['1.0.164.165', null, 4]],
];
foreach ($good as [$in, $pfx, $exp]) {
    $r = lg_parse_target($in, $pfx);
    check(is_array($r) && [$r['ip'], $r['len'], $r['af']] === $exp, "valido: $in → " . json_encode($r));
}
$bad = [
    ['', true], ['x', true], ['8.8.8.8; show configuration', true], ['8.8.8.8 | save x', true],
    ['8.8.8.8/33', true], ['8.8.8.8/ 24', true], ['8.8.8.0/24', false], ['8.8.8.8/24 exact', true],
    ['10.1.2.3', true], ['192.168.0.0/16', true], ['127.0.0.1', true], ['100.64.1.1', true],
    ['172.31.255.254', true], ['192.0.2.1', true], ['0.0.0.0/0', true], ['224.0.0.1', true],
    ['::1', true], ['fe80::1', true], ['fe80::1%eth0', true], ['2001:db8::1', true],
    ['::ffff:8.8.8.8', true], ['::/0', true], [str_repeat('1', 70), true], ["8.8.\x008.8", true], ["ff02::1", true], ["239.1.1.1", true],
    ['8.8.8.8/-1', true], ['8.8.8.8/1e1', true],
];
foreach ($bad as [$in, $pfx]) {
    check(is_string(lg_parse_target($in, $pfx)), 'rifiutato: ' . json_encode($in));
}

// Gli esempi suggeriti nel campo sono indirizzi e numeri di documentazione: il rifiuto lo dice, con la
// forma canonica (mai il testo ricevuto). Tutto il resto tiene il messaggio generico.
$docMsg = fn(string $v, string $what) => "$v is reserved for documentation: it only shows the format. Enter a routable $what.";
foreach ([['192.0.2.1', false, '192.0.2.1', 'address'], [' 198.51.100.1 ', false, '198.51.100.1', 'address'], ['2001:DB8::0001', true, '2001:db8::1', 'address'],
          ['203.0.113.9/32', true, '203.0.113.9', 'address'], ['192.0.2.77/24', true, '192.0.2.0/24', 'prefix'], ['198.51.100.128/25', true, '198.51.100.128/25', 'prefix'],
          ['2001:db8::/32', true, '2001:db8::/32', 'prefix'], ['2001:db8:1::/48', true, '2001:db8:1::/48', 'prefix']] as [$in, $pfx, $canon, $what]) {
    check(lg_parse_target($in, $pfx) === $docMsg($canon, $what), 'documentazione: ' . json_encode($in));
}
foreach (['10.0.0.1', '192.0.2.0/23', '192.0.0.0/22', '2001:db8::/31', '224.0.0.1', '127.0.0.1', '100.64.1.1', 'fe80::1', '192.0.3.1'] as $in) {
    check(lg_parse_target($in, true) === ($in === '192.0.3.1' ? ['ip' => '192.0.3.1', 'len' => null, 'af' => 4] : 'Only routable addresses are allowed.'), 'non di documentazione: ' . $in);
}
foreach (['AS64496' => 64496, '64511' => 64511, 'as65536' => 65536, '65551' => 65551] as $in => $docAs) {
    check(lg_parse_asn_input((string)$in) === "AS$docAs is reserved for documentation: it only shows the format. Enter a public AS number.", 'AS di documentazione: ' . $in);
}
foreach (['23456', '64512', '65535', '65552', '4200000000'] as $in) {
    check(lg_parse_asn_input($in) === ($in === '65552' ? ['kind' => 'asn', 'asn' => 65552] : 'Private and reserved AS numbers are not allowed.'), 'AS non di documentazione: ' . $in);
}
check(str_contains((string)file_get_contents(__DIR__ . '/../app/commands.php'), 'Only addresses routable on the Internet and public AS numbers are accepted. Host names are resolved by the looking glass to the first routable address of the chosen IP version.')
    && !preg_match('~public (IPv[46] )?address~', (string)file_get_contents(__DIR__ . '/../app/commands.php') . (string)file_get_contents(__DIR__ . '/../app/lg.php')), 'testi: gli indirizzi sono instradabili, pubblici sono solo gli AS');
check(lg_parse_rpki_input('192.0.2.0/24 AS64496') === $docMsg('192.0.2.0/24', 'prefix') && str_starts_with((string)lg_parse_rpki_input('AS64496 8.8.8.0/24'), 'AS64496 is reserved for documentation')
    && lg_parse_host_or_ip('2001:db8::1', true, 6) === $docMsg('2001:db8::1', 'address'), 'documentazione: rpki e ping');

// --- comandi
$t = lg_parse_target('8.8.8.8', true);
check(lg_command('route', $t) === 'show route 8.8.8.8 table inet.0 detail', 'cmd route v4');
check(lg_command('ping', $t) === 'ping 8.8.8.8 count 5 wait 1', 'cmd ping');
check(lg_command('trace', $t) === 'traceroute 8.8.8.8 no-resolve wait 2 ttl 20 as-number-lookup', 'cmd trace');
$t = lg_parse_target('2a00:1450::/32', true);
check(lg_command('route', $t) === 'show route 2a00:1450::/32 exact table inet6.0 detail', 'cmd route v6 exact');
check(lg_remote_command('route', 'x') === 'x | display json', 'pipe json');

// --- show route dalle fixture, con runner finto
$secret = ['198.51.100.243', '198.51.100.131', '192.0.2.1', '89.221.32.156', 'ae2.0', 'BGP_59715', '172.31.', 'Indirect', 'peer-id'];
$cases = [
    'r4-blackhole.json'      => ['1.0.164.165', 'route', ['is blackholed', 'feed DATA-SHIELD (59715:88)', '59715:69', 'this address']],
    'r6-blackhole.json'      => ['2001:14ba:ab05:a578::1', 'route', ['is blackholed', 'feed TOR (59715:70)']],
    'r4-google.json'         => ['8.8.8.8', 'route', ['<span class="n">6762</span>', '<span class="n">15169</span>', 'active', 'inactive', 'valid']],
    'r4-google-ap.json'      => ['8.8.8.8', 'route', ['<span class="n">12874</span>', 'active']],
    'r4-blackhole-ap.json'   => ['1.0.164.165', 'route', ['is blackholed', 'feed DATA-SHIELD (59715:88)']],
    'r6-google.json'         => ['2001:4860:4860::8888', 'route', ['2001:4860::/32']],
    'r4-exact-google.json'   => ['8.8.8.0/24', 'route', ['8.8.8.0/24']],
    'r4-notfound.json'       => ['45.0.0.1', 'route', ['No route to']],
    'r4-own.json'            => ['185.5.200.10', 'route', ['185.5.200.0/23', 'Direct']],
    'p4-google.txt'          => ['8.8.8.8', 'ping', ['5 packets received']],
    't4-asn.txt'             => ['8.8.8.8', 'trace', ['[<span class="tip asn"', '<span class="n">15169</span>']],
    't6-google.txt'          => ['2001:4860:4860::8888', 'trace', ['traceroute6']],
];
foreach ($cases as $file => [$q, $type, $want]) {
    $out = file_get_contents("$fix/$file");
    $runner = fn() => ['exit' => 0, 'out' => $out, 'err' => '', 'timedout' => false];
    $req = ['r' => 'sbt', 't' => $type, 'q' => $q];
    $r = lg_handle($req, $runner);
    check(!isset($r['error']), "$file: nessun errore (" . ($r['error'] ?? '') . ')');
    if (isset($r['error'])) {
        continue;
    }
    $body = $type === 'route' ? lg_render_route($r) : lg_render_text($r);
    foreach ($want as $w) {
        check(str_contains($body, h($w)) || str_contains($body, $w), "$file contiene «{$w}»");
    }
    if ($type === 'route') {
        check(!str_contains($body, 'Recorded'), "$file: AS path su una riga");
        foreach ($secret as $s) {
            if ($file === 'r4-own.json' && $s === '185.5.200.10') {
                continue; // è l'indirizzo cercato, non un dato interno
            }
            check(!str_contains($body, $s), "$file non mostra «{$s}»");
        }
        check(!str_contains($body, 'is blackholed') || str_contains($file, 'blackhole'), "$file: blackhole solo dove c'è");
    }
    $page = lg_page($req, $r);
    file_put_contents($outDir . '/' . pathinfo($file, PATHINFO_FILENAME) . '.html',
        str_replace(['/lg.css', '/flags/'], ['lg.css', 'flags/'], $page));
}
// l'instradamento dell'altro server (198.51.100.131) non riceve il nome del feed
$r = lg_handle(['r' => 'ap', 't' => 'route', 'q' => '1.0.164.165'], fn() => ['exit' => 0, 'out' => file_get_contents("$fix/r4-blackhole.json"), 'err' => '', 'timedout' => false]);
$body = lg_render_route($r);
check(str_contains($body, 'DATA-SHIELD') && !str_contains($body, 'BLOCKLIST.DE'), 'feed solo per gli instradamenti del nostro server');

// pagina: menu dei comandi, niente legenda
$home = lg_page(['r' => 'sbt', 't' => 'route', 'q' => ''], null);
check(substr_count($home, '<option ') === 8 && !str_contains($home, 'terse') && str_contains($home, 'bgp detail route IP_ADDRESS') && str_contains($home, 'bgp route as-path-regex AS_PATH_REGEX') && !str_contains($home, 'Legend'), 'menu con 9 comandi, niente legenda');
check(lg_feed_label('59715:89') === null && lg_feed_label('59715:88') === 'feed DATA-SHIELD', 'etichetta solo per i feed attivi');

// pagina iniziale e pagina d'errore
file_put_contents($outDir . '/home.html', str_replace('/lg.css', 'lg.css', lg_page(['r' => 'sbt', 't' => 'route', 'q' => ''], null)));
$r = lg_handle(['r' => 'ap', 't' => 'ping', 'q' => '10.0.0.1'], fn() => throw new Exception('non deve girare'));
check(($r['status'] ?? 0) === 400, 'privato rifiutato prima del router');
file_put_contents($outDir . '/errore.html', str_replace('/lg.css', 'lg.css', lg_page(['r' => 'ap', 't' => 'ping', 'q' => '10.0.0.1'], $r)));
$rd = lg_handle(['r' => 'ap', 't' => 'ping', 'q' => '192.0.2.1'], fn() => throw new Exception('non deve girare'));
check(($rd['status'] ?? 0) === 400 && str_contains(lg_page(['r' => 'ap', 't' => 'ping', 'q' => '192.0.2.1'], $rd), '<p class="err" id="lg-err" role="alert">' . $docMsg('192.0.2.1', 'address') . '</p>'), 'documentazione: rifiuto nella pagina, prima del router');

// la seconda volta la stessa domanda arriva dalla cache, senza runner
$r = lg_handle(['r' => 'sbt', 't' => 'route', 'q' => '8.8.8.8'], fn() => throw new Exception('doveva usare la cache'));
check(!empty($r['res']['cached']), 'cache usata');

// --- escape: dati ostili nel JSON e nel testo
$evil = json_encode(['route-information' => [['route-table' => [['rt' => [[
    'rt-destination' => [['data' => '1.2.3.4"><script>alert(1)</script>']],
    'rt-prefix-length' => [['data' => '32']],
    'rt-entry' => [[
        'active-tag' => [['data' => '*']],
        'protocol-name' => [['data' => '<b>BGP</b>']],
        'as-path' => [['data' => 'AS path: 1 <img src=x onerror=alert(1)> I']],
        'communities' => [['community' => [['data' => '59715:666'], ['data' => '<svg/onload=alert(1)>']]]],
        'inactive-reason' => [['data' => '&lt;script&gt;']],
    ]],
]]]]]]]);
$r = lg_handle(['r' => 'sbt', 't' => 'route', 'q' => '1.2.3.4'], fn() => ['exit' => 0, 'out' => $evil, 'err' => '', 'timedout' => false]);
$body = lg_render_route($r);
check(!preg_match('/<(script|img|svg|b)\b/i', $body), 'route: niente tag dal router');
$r = lg_handle(['r' => 'sbt', 't' => 'ping', 'q' => '1.2.3.5'], fn() => ['exit' => 0, 'out' => "<script>x</script>", 'err' => '', 'timedout' => false]);
check(!str_contains(lg_render_text($r), '<script>'), 'ping: output escapato');
$page = lg_page(['r' => 'sbt', 't' => 'route', 'q' => '"><script>alert(1)</script>'], null);
check(!str_contains($page, '<script>'), 'pagina: q escapato');

// --- risposte anomale del router
$r = lg_handle(['r' => 'sbt', 't' => 'route', 'q' => '9.9.9.9'], fn() => ['exit' => 0, 'out' => "error: permission denied\n", 'err' => '', 'timedout' => false]);
check(str_contains(lg_render_route($r), 'refused'), 'comando negato riconosciuto');
$r = lg_handle(['r' => 'sbt', 't' => 'route', 'q' => '9.9.9.10'], fn() => ['exit' => 255, 'out' => '', 'err' => 'Connection refused', 'timedout' => false]);
check(($r['status'] ?? 0) === 502, 'router muto = 502');

// --- runner: rifiuta tutto ciò che non è una domanda valida, prima di toccare ssh
foreach ([['x', 'sbt', 'route', '8.8.8.8 | save x'], ['x', 'zzz', 'route', '8.8.8.8'], ['x', 'sbt', 'ping', '8.8.8.0/24'],
          ['x', 'sbt', 'route', '10.0.0.1'], ['x', 'sbt', 'shell', '8.8.8.8'], ['x', 'sbt'],
          ['x', 'sbt', 'route', '1.0.0.0/8 table inet.0'], ['x', 'ap', 'trace', 'dns.google'],
          ['x', 'sbt', 'summary', 'x'], ['x', 'sbt', 'aspath', '6762" | save x'], ['x', 'sbt', 'asn', 'AS64512'], ['x', 'sbt', 'rpki', '8.8.8.0/24 15169'], ['x', 'sbt', 'detail', '8.8.8.8']] as $a) {
    ob_start();
    $rc = lg_runner_main($a);
    $j = json_decode((string)ob_get_clean(), true);
    check($rc === 2 && is_array($j) && isset($j['error']), 'runner rifiuta ' . json_encode($a));
}

// --- arricchimento: bandiere, ASPA, ROA, community
$page = function (string $file, string $q, string $type = 'route', string $rid = 'sbt') use ($fix): string {
    $out = file_get_contents("$fix/$file");
    $r = lg_handle(['r' => $rid, 't' => $type, 'q' => $q], fn() => ['exit' => 0, 'out' => $out, 'err' => '', 'timedout' => false]);
    return $type === 'route' ? lg_render_route($r) : lg_render_text($r);
};
$g = $page('r4-google.json', '8.8.8.8');
check(str_contains($g, '/flags/it.svg') && str_contains($g, '/flags/us.svg'), 'bandiere IT e US nell\'AS path');
check(str_contains($g, 'Registered in Italy (IT)') && str_contains($g, 'Registered in United States (US)'), 'paese di registrazione nel tooltip');
check(str_contains($g, 'Route learnt in Europe (NLNOG community dictionary)'), 'tooltip NLNOG');
check(str_contains($g, 'Route learnt in &lt;b&gt;Milano&lt;/b&gt;') && !str_contains($g, '<b>Milano'), 'descrizione NLNOG escapata');
check(str_contains($g, 'ASPA published. Authorized providers: none (AS0') , 'ASPA con AS0');
check(str_contains($g, 'ASPA: none published.') && str_contains($g, 'pill no'), 'AS senza ASPA');
check(str_contains($g, 'pill ok">valid') && str_contains($g, 'AS15169 8.8.8.0/24 max /24'), 'ROA valido con il VRP');
check(str_contains($g, 'RPKI (router)') && str_contains($g, '<th>ROA</th>'), 'intestazioni RPKI e ROA');
$v6 = $page('r6-google.json', '2001:4860:4860::8888');
check(str_contains($v6, 'pill nc">not checked') && !str_contains($v6, 'No ROA covers'), 'ROA non verificato non diventa "nessun ROA"');
$bh = $page('r4-blackhole.json', '1.0.164.165');
check(str_contains($bh, 'Internal route, not announced') && !str_contains($bh, 'pill nr'), 'niente ROA per le rotte di blackhole');
check(str_contains($bh, 'AS59715 blackhole source: feed DATA-SHIELD.'), 'tooltip del feed del nostro server');
check(str_contains($bh, 'AS59715 internal community.') && !str_contains($bh, 'BLOCKLIST'), 'nessun nome di feed per l\'altro server');
check(str_contains($bh, 'Well-known NO_EXPORT (RFC 1997)') && str_contains($bh, 'Well-known NO_ADVERTISE (RFC 1997)'), 'community ben note');
check(str_contains($bh, 'ASPA published. Authorized providers: AS6762, AS12874.'), 'ASPA di AS59715');
$ex = $page('r4-exact-notfound.json', '1.0.164.0/24');
check(str_contains($ex, 'pill bad">invalid') && str_contains($ex, 'none authorizes AS23969'), 'ROA invalido per origine');
check(str_contains($ex, 'Community of AS6762 (SEABONE-NET'), 'community senza descrizione: nome dell\'AS');
$own = $page('r4-own.json', '185.5.200.10');
check(!str_contains($own, 'pill bad') && str_contains($own, 'Internal route'), 'instradamenti interni senza controllo ROA');
$tr = $page('t4-asn.txt', '8.8.8.8', 'trace');
check(substr_count($tr, 'class="tip asn"') >= 5 && str_contains($tr, '/flags/it.svg'), 'traceroute con AS e bandiere');
$tr6 = $page('t6-google.txt', '2001:4860:4860::8888', 'trace', 'ap');
check(str_contains($tr6, 'class="tip asn"'), 'traceroute IPv6 con AS');
check(!str_contains(lg_render_asn(666), '<script>') && !str_contains(lg_render_asn(666), '/flags/"'), 'nome e paese ostili escapati');
check(str_contains(lg_render_asn(65332), 'Private or reserved') && !str_contains(lg_render_asn(65332), '<img'), 'AS privato senza bandiera');
check(str_contains(lg_render_asn(13335), 'pill nc">ASPA?'), 'ASPA non verificato');
check(lg_origin_as('6762 15169 I') === 15169 && lg_origin_as('I') === null && lg_origin_as('6762 {1 2} I') === null, 'AS d\'origine');
check(str_contains(lg_comm_describe('origin-validation:valid', ['comms' => [], 'peer' => null]), 'RFC 8097'), 'community estesa di validazione');

// --- dizionario NLNOG e parser
check(lg_comm_pattern_match(['6762', '30'], ['6762', '300']) === false, 'modello ancorato: 6762:30 non è 6762:300');
check(lg_comm_pattern_match(['6762', 'nnn'], ['6762', '300']), 'nnn');
check(lg_comm_pattern_match(['1299', '20xxx'], ['1299', '20123']) && !lg_comm_pattern_match(['1299', '20xxx'], ['1299', '2012']), 'x = una cifra');
check(lg_comm_pattern_match(['6939', '1000-1999'], ['6939', '1500']) && !lg_comm_pattern_match(['6939', '1000-1999'], ['6939', '2000']), 'intervallo');
$nl = lg_parse_nlnog_file(6762, "# c\n6762:30,Route learnt in Europe\n6762:1nnn,bad\n6762:2xx,Two hundreds\n65001-65004:6762,unreachable\nrt 6762:1,extended\n6762:9:nnn,Large \x01 pattern\n");
check(isset($nl['exact']['6762:30']) && count($nl['pat']) === 2, 'parser NLNOG: esatte e modelli, scartate le altre');
check(!str_contains(json_encode($nl), '\u0001'), 'parser NLNOG: caratteri di controllo tolti');
$as = lg_parse_asn_txt("15169 GOOGLE - Google LLC, US\n9 CMU-ROUTER - Carnegie Mellon University,\n7 DSTL - The Defence, Science, EU\nbad line\n");
check(($as[15169] ?? null) === ['GOOGLE - Google LLC', 'US'] && ($as[9][1] ?? 'x') === '' && ($as[7] ?? null) === ['DSTL - The Defence, Science', 'EU'] && count($as) === 3, 'parser asn.txt');
$ap = lg_parse_aspa_json('{"metadata":{"generatedTime":"T"},"aspas":[{"customer":"AS59715","providers":["AS6762","AS12874"]},{"customer":"x"}]}');
check(($ap['aspas'][59715] ?? null) === [6762, 12874] && count($ap['aspas']) === 1 && $ap['generated'] === 'T', 'parser ASPA');
check(lg_parse_aspa_json('non json') === null, 'parser ASPA: risposta rotta = null');

// --- validatore pubblico (Cloudflare): risposte vere in fixtures/rpki-public, lette senza andare in rete
$pub = fn(string $f): string => (string)file_get_contents("$fix/rpki-public/$f");
$none = ['matched' => [], 'unmatched_as' => [], 'unmatched_length' => []];
check(lg_parse_public_validity($pub('validity-valid.json'), '1.1.1.0/24', 13335)
    === ['state' => 'valid', 'matched' => [['asn' => 13335, 'prefix' => '1.1.1.0/24', 'max' => 24]], 'unmatched_as' => [], 'unmatched_length' => []], 'validatore pubblico: valid, con il ROA che lo dice');
check(lg_parse_public_validity($pub('validity-valid-v6.json'), '2001:4860::/32', 15169)
    === ['state' => 'valid', 'matched' => [['asn' => 15169, 'prefix' => '2001:4860::/32', 'max' => 32]], 'unmatched_as' => [], 'unmatched_length' => []], 'validatore pubblico: valid IPv6');
check(lg_parse_public_validity($pub('validity-invalid-as.json'), '8.8.8.0/24', 64511)
    === ['state' => 'invalid', 'matched' => [], 'unmatched_as' => [['asn' => 15169, 'prefix' => '8.8.8.0/24', 'max' => 24]], 'unmatched_length' => []], 'validatore pubblico: invalid per origine diversa');
check(lg_parse_public_validity($pub('validity-invalid-length.json'), '8.8.8.8/32', 15169)
    === ['state' => 'invalid', 'matched' => [], 'unmatched_as' => [], 'unmatched_length' => [['asn' => 15169, 'prefix' => '8.8.8.0/24', 'max' => 24]]], 'validatore pubblico: invalid per lunghezza');
check(lg_parse_public_validity($pub('validity-not-found.json'), '192.0.2.0/24', 64496) === ['state' => 'not-found'] + $none, 'validatore pubblico: not-found');
// tutto ciò che non è una risposta piena vale «non verificato», mai «nessun ROA»
check(lg_parse_public_validity($pub('validity-error.json'), '192.0.2.0/24', 64496) === null, 'validatore pubblico: errore con stato HTTP 200 = non verificato');
foreach ([
    'non json' => 'non json',
    'stato sconosciuto' => '{"data":{"validation":{"state":"Maybe","covering":[]}}}',
    'stato mancante' => '{"data":{"validation":{"covering":[]}}}',
    'senza elenco dei ROA' => '{"data":{"validation":{"state":"NotFound"}}}',
    'valid senza un ROA che lo dica' => '{"data":{"validation":{"state":"Valid","covering":[]}}}',
    'not-found con un ROA che copre' => '{"data":{"validation":{"state":"NotFound","covering":[{"asn":64496,"prefix":{"prefix":"192.0.2.0/24","maxLength":24}}]}}}',
    'ROA illeggibile' => '{"data":{"validation":{"state":"Invalid","covering":[{"asn":"x","prefix":{"prefix":"192.0.2.0/24","maxLength":24}}]}}}',
    'prefisso del ROA con HTML' => '{"data":{"validation":{"state":"Invalid","covering":[{"asn":64511,"prefix":{"prefix":"<b>192.0.2.0/24","maxLength":24}}]}}}',
    'errori accanto ai dati' => '{"errors":[{"message":"x"}],"data":{"validation":{"state":"NotFound","covering":[]}}}',
] as $what => $body) {
    check(lg_parse_public_validity($body, '192.0.2.0/24', 64496) === null, "validatore pubblico: $what = non verificato");
}
check(lg_parse_public_validity($pub('validity-valid.json'), '1.1.1.0/24', 64496) === null, 'validatore pubblico: uno stato che i ROA elencati non spiegano = non verificato');
$pa = lg_parse_public_aspa($pub('aspa.json'), 1000, 1796300000);
check($pa !== null && count($pa['aspas']) === 6 && $pa['generated'] === '', 'ASPA pubblici: sei clienti da dieci oggetti');
check(($pa['aspas'][148100] ?? null) === [9885, 55824] && ($pa['aspas'][59182] ?? null) === [0, 9885, 55824] && ($pa['aspas'][34452] ?? null) === [41051, 214205],
    'ASPA pubblici: i fornitori di più oggetti dello stesso cliente si sommano, in ordine');
check(lg_parse_public_aspa($pub('aspa.json'), 10, 1796300000) === null, 'ASPA pubblici: tanti oggetti quanti il limite = elenco forse tagliato, non usato');
check((lg_parse_public_aspa($pub('aspa.json'), 1000, 1830000000)['aspas'] ?? null) === [], 'ASPA pubblici: gli oggetti scaduti non contano');
check(isset(lg_parse_public_aspa($pub('aspa.json'), 1000, 1810000000)['aspas'][136854]), 'ASPA pubblici: un oggetto scaduto non toglie il cliente che ne ha un altro in vigore');
check(lg_parse_public_aspa('{"errors":[{"message":"x"}],"data":{"resource":[]}}', 1000, 1796300000) === null
    && lg_parse_public_aspa('{"data":{"resource":[{"asn":"x","providers":[1],"state":"ADDED","validFrom":1,"validTo":9999999999}]}}', 1000, 1796300000) === null
    && lg_parse_public_aspa('{"data":{"resource":[{"asn":64496,"providers":["<b>"],"state":"ADDED","validFrom":1,"validTo":9999999999}]}}', 1000, 1796300000) === null
    && lg_parse_public_aspa('non json', 1000, 1796300000) === null, 'ASPA pubblici: errore o oggetto illeggibile = elenco non usato');
// quale fonte: il validatore della rete, quello pubblico solo se scritto in configurazione, o nessuno
$cfg0 = lg_cfg();
$foot0 = lg_render_sources();
check(lg_rpki_source()['kind'] === 'own' && lg_rpki_source()['url'] === 'https://rpki.as59715.net' && lg_rpki_source()['timeout'] === 1.5 && lg_rpki_name() === 'AS59715 RPKI validator',
    'fonte RPKI: con rpki_api vale il validatore della rete, anche se rpki_public è scritto');
check(str_contains($foot0, 'ROA and ASPA: AS59715 RPKI validator (ASPA data of 2026-12-01T15:50:31Z). '), 'fonte RPKI: piè di pagina con il validatore della rete');
lg_cfg(['rpki_api' => ''] + $cfg0);
check(lg_rpki_source() === ['kind' => 'public', 'url' => 'https://rpki.cloudflare.com/api/graphql', 'timeout' => 3.0, 'budget' => 6.0] && lg_rpki_name() === 'Cloudflare RPKI validator',
    'fonte RPKI: senza rpki_api vale quello pubblico, con i suoi tempi');
check(str_contains(lg_render_sources(), 'ROA and ASPA: Cloudflare RPKI validator (ASPA list read on ') && !str_contains(lg_render_sources(), 'AS59715 RPKI validator'),
    'fonte RPKI: il piè di pagina nomina il validatore pubblico');
check(lg_display_command('rpki', ['prefix' => '192.0.2.0/24', 'asn' => 64501]) === 'rpki check 192.0.2.0/24 AS64501 (Cloudflare RPKI validator)'
    && lg_rpki_unanswered() === 'The Cloudflare RPKI validator did not answer in time.', 'fonte RPKI: riga di comando e mancata risposta nominano il validatore pubblico');
$guide = lg_page(['r' => 'sbt', 't' => 'route', 'q' => ''], null);
check(str_contains($guide, 'RPKI data come from the public Cloudflare RPKI validator; “RPKI (router)”') && !str_contains($guide, 'come from the AS59715 validator'), 'fonte RPKI: la guida nomina il validatore pubblico');
lg_cfg(['rpki_api' => '', 'rpki_public' => ['url' => '', 'timeout' => 9, 'budget' => 9]] + $cfg0);
check(lg_rpki_source()['kind'] === 'none' && lg_roa_lookup('192.0.2.0/24', 64496) === null && lg_rpki_unanswered() === 'This looking glass has no RPKI validator.'
    && str_contains(lg_render_sources(), 'ROA and ASPA: not checked, this looking glass has no RPKI validator. '), 'fonte RPKI: indirizzo vuoto = nessuna, ROA non verificati e detto in chiaro');
$noKey = ['rpki_api' => ''] + $cfg0;
unset($noKey['rpki_public']);
lg_cfg($noKey);
check(lg_rpki_source()['kind'] === 'none', 'fonte RPKI: senza la chiave rpki_public nessun servizio esterno viene chiamato');
lg_cfg(['rpki_api' => '', 'rpki_public' => ['url' => 'https://rpki.example.net/q', 'timeout' => 0.01, 'budget' => 'x']] + $cfg0);
check(lg_rpki_source() === ['kind' => 'public', 'url' => 'https://rpki.example.net/q', 'timeout' => 0.5, 'budget' => 6.0], 'fonte RPKI: tempi troppo brevi o non numerici corretti');
check(lg_http_ua() === 'AS59715-looking-glass/1.0 (+https://lg.as59715.net/)', 'User-Agent: quello della configurazione');
lg_cfg(['http_ua' => " \r\n"] + $cfg0);
check(lg_http_ua() === 'AS59715-looking-glass (+https://lg.as59715.net/)', 'User-Agent: senza valore, numero di AS e indirizzo pubblico');
lg_cfg(['http_ua' => "lg\r\nX-Injected: 1"] + $cfg0);
check(lg_http_ua() === 'lgX-Injected: 1', 'User-Agent: niente ritorni a capo');
lg_cfg($cfg0);
check(lg_render_sources() === $foot0, 'fonte RPKI: configurazione dei test ripristinata');
// database vero in temporaneo: import NLNOG e ricerca
@mkdir("$tmp/vendor/nlnog/communities", 0755, true);
file_put_contents("$tmp/vendor/nlnog/communities/as6762.txt", "6762:30,Route learnt in Europe\n6762:2xx,Two hundreds\n");
file_put_contents("$tmp/vendor/nlnog/COMMIT", "test\n");
@mkdir("$tmp/data", 0700, true);
$db = lg_refresh_db();
check(str_contains((string)lg_refresh_comms($db, false), '1 esatte, 1 modelli'), 'import NLNOG nel database');
check(lg_refresh_comms($db, false) === null, 'import NLNOG saltato se nulla è cambiato');
check(lg_comm_lookup_db('6762:30') === 'Route learnt in Europe' && lg_comm_lookup_db('6762:250') === 'Two hundreds' && lg_comm_lookup_db('6762:2500') === null, 'ricerca community nel database');

// --- comandi nuovi
$run = fn(string $file) => fn() => ['exit' => 0, 'out' => file_get_contents("$fix/$file"), 'err' => '', 'timedout' => false, 'truncated' => false];
// bgp summary: solo eBGP con AS pubblici, niente indirizzi né descrizioni
$r = lg_handle(['r' => 'sbt', 't' => 'summary', 'q' => ''], $run('bgp-summary.json'));
$b = lg_render_summary($r);
foreach ([6762, 397601, 197068, 199036, 112, 59715] as $a) {
    check(str_contains($b, '<span class="n">' . $a . '</span>'), "summary mostra AS$a");
}
check(substr_count($b, 'iBGP with edge-01-ap') === 2 && substr_count($b, '<span class="n">59715</span>') === 2, 'summary: solo l\'iBGP verso l\'altro router (IPv4 e IPv6), non i server blackhole');
check(substr_count($b, '<span class="n">112</span>') === 2, 'summary: AS112 in IPv4 e IPv6');
check(substr_count($b, 'Team Cymru UTRS</span>') === 5 && substr_count($b, 'Team Cymru BOGONS</span>') === 4, 'summary: sessioni Team Cymru con etichetta (anche quelle giù)');
foreach (['89.221.32.156', '198.51.100.243', '198.51.100.131', '198.51.100.241', '203.0.113.16', '203.0.113.13', '203.0.113.10', '2001:db8:c:', '2001:41a8:60:2::79', 'Unwanted Traffic Removal Service 2.0', 'peering to receive bogons', '169.254', '2a02:cdc5'] as $no) {
    check(!str_contains($b, $no), "summary non mostra «{$no}»");
}
check(str_contains($b, '1,073,256') && str_contains($b, 'IPv6'), 'summary: prefissi e famiglia');
// bgp summary dopo il 2026-12-02 (UTRS Cymru su entrambi i router): fixture reali
foreach (['sbt', 'ap'] as $rid) {
    // resa diretta, senza lg_handle: la cache terrebbe la fixture precedente dello stesso router
    $b = lg_render_summary(['res' => ['out' => file_get_contents("$fix/bgp-summary-utrs-$rid.json")]]);
    check(substr_count($b, '<span class="ok">Established</span>') >= 8, "summary $rid dopo UTRS: sessioni Team Cymru tutte stabilite");
    check(substr_count($b, 'Team Cymru UTRS</span>') === 4 && substr_count($b, 'Team Cymru BOGONS</span>') === 4, "summary $rid dopo UTRS: 4 sessioni UTRS e 4 BOGONS");
    foreach (['203.0.113.15', '203.0.113.16', '203.0.113.13', '2001:db8:c:', '203.0.113.', 'Unwanted Traffic Removal Service 2.0', '169.254', '2a02:cdc5'] as $no) {
        check(!str_contains($b, $no), "summary $rid dopo UTRS non mostra «{$no}»");
    }
}
// regex e ASN: convalida
check(is_array(lg_parse_aspath_regex(' ^6762  15169$ ')) && lg_parse_aspath_regex(' ^6762  15169$ ')['re'] === '^6762 15169$', 'regex valida, spazi normalizzati');
foreach (['', '.*', 'abc', '6762"', '6762\\', '6762;show', '6762" | save x', str_repeat('1', 65), "6762\n15169"] as $bad) {
    check(is_string(lg_parse_aspath_regex($bad)) || $bad === "6762\n15169", 'regex rifiutata: ' . json_encode($bad));
}
check(is_array(lg_parse_asn_input('AS15169')) && is_array(lg_parse_asn_input(' 15169 ')), 'ASN valido');
foreach (['AS64512', '0', 'abc', 'AS4294967296', '15169 6762'] as $bad) {
    check(is_string(lg_parse_asn_input($bad)), 'ASN rifiutato: ' . $bad);
}
check(lg_router_commands('aspath', ['re' => '^6762 15169$']) === ['show route aspath-regex "^6762 15169$" table inet.0 terse', 'show route aspath-regex "^6762 15169$" table inet6.0 terse'], 'comandi regex');
check(lg_router_commands('asn', ['asn' => 15169])[1] === 'show route aspath-regex ".* 15169 .*" table inet6.0 terse', 'comandi ASN');
// output terse
$t4 = lg_parse_terse(file_get_contents("$fix/aspath4.txt"));
check(($t4[0]['prefix'] ?? '') === '8.8.4.0/24' && $t4[0]['aspath'] === '6762 15169 I' && $t4[0]['active'] && $t4[0]['v'] === 'V' && $t4[0]['table'] === 'inet.0', 'terse IPv4');
$t6 = lg_parse_terse(file_get_contents("$fix/aspath6.txt"));
$long = array_values(array_filter($t6, fn($x) => $x['prefix'] === '2001:4860:4820::/48'));
check(count($t6) > 100 && ($long[0]['aspath'] ?? '') === '6762 15169 I', 'terse IPv6 con prefissi lunghi');
$ta = lg_parse_terse(file_get_contents("$fix/asn23969.txt"));
check(($ta[1]['prefix'] ?? '') === '1.0.128.0/17' && $ta[1]['active'] === false && $ta[1]['aspath'] === '12874 9002 38040 23969 I', 'terse: righe di continuazione');
$r = lg_handle(['r' => 'sbt', 't' => 'asn', 'q' => 'AS23969'], $run('asn23969.txt'));
$b = lg_render_aspath_result($r);
check(str_contains($b, 'Output limited') && str_contains($b, 'Showing the first 300 of') && substr_count($b, '<tr><td>') === LG_AS_PATH_MAX_ROWS && !str_contains($b, '89.221.32.156') && !str_contains($b, '169.254'), 'risultato ASN limitato e senza next hop');
// RPKI prima dell'AS path (sul telefono l'ultima colonna resta fuori schermo)
check(str_contains($b, '<th>Prefix</th><th>State</th><th>RPKI</th><th>AS path</th>') && !str_contains($b, 'RPKI (router)'), 'ricerca AS path: colonna RPKI prima dell\'AS path');
check((bool)preg_match('~</span></td><td>(valid|invalid|unknown|unverified)</td><td><span class="aspath">~', $b), 'ricerca AS path: stato RPKI nella terza cella');
// codice d'origine con il suo significato, solo in fondo all'AS path
$ap = lg_render_aspath('6762 15169 I');
check(str_contains($ap, 'class="tip orig"') && str_contains($ap, 'BGP origin attribute: IGP.') && str_contains($ap, 'It is not an RPKI state.'), 'codice d\'origine IGP con tooltip');
check(str_contains(lg_render_aspath('6762 15169 ?'), 'BGP origin attribute: incomplete.') && str_contains(lg_render_aspath('6762 15169 E'), 'BGP origin attribute: EGP.'), 'codici d\'origine EGP e incomplete');
$set = lg_render_aspath('6762 {1 2} I');
check(substr_count($set, 'class="tip orig"') === 1 && str_contains($set, '<span class="muted">{1</span>') && str_contains($set, '<span class="muted">2}</span>'), 'AS set restano testo, il codice solo in fondo');
check(!str_contains(lg_render_aspath('6762 I 15169'), 'class="tip orig"'), 'nessun tooltip d\'origine in mezzo al percorso');
$r = lg_handle(['r' => 'sbt', 't' => 'aspath', 'q' => '^6762 15169$'], fn() => ['exit' => 0, 'out' => "error: syntax error\n", 'err' => '', 'timedout' => false]);
check(str_contains(lg_render_aspath_result($r), 'refused'), 'regex rifiutata dal router');
// tempo scaduto: il risultato parziale va segnalato (2026-12-01: su edge-01-ap 3 percorsi su 6 senza avviso)
$part = implode("\n", array_slice(explode("\n", file_get_contents("$fix/asn23969.txt")), 0, 40));
$r = lg_handle(['r' => 'sbt', 't' => 'asn', 'q' => 'AS3333'], fn() => ['exit' => 143, 'out' => $part . "\n* V 9.9.9.0/24  B 170  1", 'err' => '', 'timedout' => true, 'truncated' => false]);
$pb = lg_render_aspath_result($r);
check(str_contains($pb, '<strong>Partial result</strong>') && str_contains($pb, 'At least ') && str_contains($pb, 'for at least '), 'ricerca AS path: risultato parziale segnalato');
check(!str_contains($pb, '9.9.9.0/24') && substr_count($pb, '<tr><td>') > 3, 'ricerca AS path: riga finale incompleta scartata');
$r = lg_handle(['r' => 'sbt', 't' => 'asn', 'q' => 'AS3334'], fn() => ['exit' => 143, 'out' => "\ninet.0: 1 destinations\n", 'err' => '', 'timedout' => true, 'truncated' => false]);
$pe = lg_render_aspath_result($r);
check(str_contains($pe, '<strong>No result</strong>') && !str_contains($pe, 'No routes match'), 'ricerca AS path: tempo scaduto senza righe non diventa "nessun instradamento"');
$r = lg_handle(['r' => 'sbt', 't' => 'asn', 'q' => 'AS3335'], $run('asn23969.txt'));
check(!str_contains(lg_render_aspath_result($r), 'Partial result') && !str_contains(lg_render_aspath_result($r), 'No result'), 'ricerca AS path completa: nessun avviso');
// detail e terse
$r = lg_handle(['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8'], $run('r4-google.json'));
$d = lg_render_route($r, 'detail');
check(str_contains($d, 'BGP next hop') && str_contains($d, '<code>89.221.32.156</code>') && str_contains($d, 'AS59715 internal router') && str_contains($d, '<dt>MED</dt>'), 'detail: next hop eBGP pubblico, interni nascosti');
// protect core (2026-12-01): il JSON del percorso attivo riporta solo il next hop di riserva, interno, senza
// marcatore «selected»: non va mai mostrato, né in IPv4 (169.254) né in IPv6 (indirizzo pubblico del collegamento)
foreach ([['r4-google-protect.json', '8.8.8.1'], ['r6-google-protect.json', '2001:4860:4860::8844']] as [$pf, $pq]) {
    $r = lg_handle(['r' => 'sbt', 't' => 'detail', 'q' => $pq], $run($pf));
    $dp = lg_render_route($r, 'detail');
    check(!isset($r['error']) && substr_count($dp, '<dl class="detail">') >= 2, "protect core ($pf): percorsi letti");
    check(!str_contains($dp, '169.254.') && !str_contains($dp, '2a02:cdc5:9715:169'), "protect core ($pf): nessun indirizzo interno");
    check(str_contains($dp, '<dt>BGP next hop</dt><dd>—</dd>') && str_contains($dp, 'AS59715 internal router'), "protect core ($pf): next hop del percorso protetto non mostrato");
}
check(!str_contains($d, '185.5.202') && !str_contains($d, '185.5.200') && !str_contains($d, 'ae2.0'), 'detail senza indirizzi interni');
// mappa del percorso attivo (2026-12-02): solo luoghi dichiarati dal vicino eBGP
preg_match_all('~<figure class="pathmap">.*?</figure>~s', $d, $fm);
$fig = $fm[0][0] ?? '';
check(count($fm[0]) === 1 && str_contains($fig, 'learnt this route in <strong>Milano</strong>') && str_contains($fig, '(community 6762:13900)')
    && str_contains($fig, '<strong>edge-01-sbt</strong>, San Benedetto del Tronto') && str_contains($fig, '<image href="/world-v1.svg" x="0" y="0" width="3600" height="1800"/>'),
    'mappa: SBT via Sparkle, una sola figura con router e Milano');
check($fig !== '' && !str_contains($fig, ' style=') && !str_contains($fig, '<style') && !str_contains($fig, '<script') && !str_contains($fig, '<b>')
    && !str_contains($fig, 'Europe') && !str_contains($fig, '15169') && !preg_match('~\d+\.\d+\.\d+\.\d+~', $fig),
    'mappa: niente style o script, niente testo del dizionario, niente continente, origine o indirizzi');
check(preg_match('~<svg viewBox="(\d+) (\d+) (\d+) (\d+)" role="img" aria-label="[^"<>]+">~', $fig, $vb) === 1
    && $vb[1] + $vb[3] <= LG_MAP_W && $vb[2] + $vb[4] <= LG_MAP_H && abs($vb[3] / $vb[4] - 1.5) < 0.01,
    'mappa: vista dentro lo sfondo, proporzione 3:2, testo alternativo');
check(substr_count($fig, '<li>') === 2 && substr_count($fig, '<circle class="pm-pt"') === 2, 'mappa: due punti e due voci di elenco');
$r = lg_handle(['r' => 'ap', 't' => 'detail', 'q' => '8.8.8.8'], $run('r4-google-ap.json'));
$dap = lg_render_route($r, 'detail');
check(str_contains($dap, '6762:13900') && !str_contains($dap, 'pathmap'), 'mappa: nessuna da AP (attivo via Fastweb; la community Sparkle sta su un percorso interno)');
$mk = fn(array $o) => lg_map_place($o + ['active' => true, 'discard' => false, 'peer_as' => 6762, 'comms' => ['6762:30', '6762:13900']]);
check($mk([])['name'] === 'Milano' && $mk(['comms' => ['6762:14600']])['name'] === 'Stockholm', 'mappa: luogo dalla community del vicino');
check($mk(['peer_as' => 59715]) === null && $mk(['peer_as' => 12874]) === null && $mk(['peer_as' => null]) === null,
    'mappa: niente se il percorso arriva dall\'altro router o la community non è del vicino');
check($mk(['active' => false]) === null && $mk(['discard' => true]) === null, 'mappa: niente per percorsi non attivi o scartati');
check($mk(['comms' => ['6762:30']]) === null && $mk(['comms' => ['6762:13900', '6762:14900']]) === null && $mk(['comms' => ['6762:10190']]) === null
    && $mk(['comms' => []]) === null, 'mappa: niente con solo continente, due città o codice ambiguo');
check(lg_render_pathmap(['active' => true, 'discard' => false, 'peer_as' => 6762, 'comms' => ['6762:13900']], ['host' => 'x', 'place' => 'y']) === '',
    'mappa: niente senza coordinate del router');
$near = lg_render_pathmap(['active' => true, 'discard' => false, 'peer_as' => 6762, 'comms' => ['6762:13980']], lg_cfg()['routers']['ap']);
check(str_contains($near, 'Roma') && substr_count($near, 'class="pm-dot"') === 2 && substr_count($near, 'class="pm-lead"') === 2,
    'mappa: segnaposto vicini allontanati, con punto e filo sul luogo vero');
$far = lg_render_pathmap(['active' => true, 'discard' => false, 'peer_as' => 6762, 'comms' => ['6762:18500']], lg_cfg()['routers']['sbt']);
check(str_contains($far, 'Hong Kong') && !str_contains($far, 'pm-dot'), 'mappa: luogo lontano senza spostamenti');
// la tabella dei luoghi deve corrispondere, codice per codice, a una sola riga del dizionario NLNOG
$dict = [];
foreach (file(__DIR__ . '/../vendor/nlnog/communities/as6762.txt', FILE_IGNORE_NEW_LINES) as $line) {
    if (preg_match('~^(6762:\d+),(.*)$~', $line, $m)) {
        $dict[$m[1]][] = $m[2];
    }
}
$bad = [];
foreach (LG_MAP_PLACES as $cm => $p) {
    if (($dict[$cm] ?? []) !== ['Route learnt in ' . $p[0]] || $p[1] < -180 || $p[1] > 180 || $p[2] < -60 || $p[2] > 85) {
        $bad[] = $cm;
    }
}
check($bad === [] && count(LG_MAP_PLACES) === 45, 'mappa: ogni luogo corrisponde a una sola riga del dizionario' . ($bad ? ' (' . implode(' ', $bad) . ')' : ''));
check(count($dict['6762:10190'] ?? []) === 2 && !isset(LG_MAP_PLACES['6762:10190']) && !isset(LG_MAP_PLACES['6762:30']),
    'mappa: il codice doppio del dizionario e i continenti restano fuori');
$wsvg = (string)file_get_contents(__DIR__ . '/../public_html/world-v1.svg');
check(str_starts_with($wsvg, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 3600 1800"') && !str_contains($wsvg, 'style') && !str_contains($wsvg, '<script')
    && !str_contains($wsvg, 'href'), 'sfondo world-v1.svg: misure fisse, nessuno stile, script o riferimento esterno');
$r = lg_handle(['r' => 'sbt', 't' => 'detail', 'q' => '1.0.164.165'], $run('r4-blackhole.json'));
$d = lg_render_route($r, 'detail');
check(str_contains($d, '<dd>discard</dd>') && !str_contains($d, '198.51.100.243') && !str_contains($d, '192.0.2.1'), 'detail blackhole');
$r = lg_handle(['r' => 'sbt', 't' => 'terse', 'q' => '8.8.8.8'], $run('r4-google.json'));
$d = lg_render_route($r, 'terse');
check(str_contains($d, '<th>ROA</th>') && !str_contains($d, '<th>Communities</th>'), 'terse compatto');
// rpki check
check(lg_parse_rpki_input('8.8.8.0/24 AS15169') === ['kind' => 'rpki', 'prefix' => '8.8.8.0/24', 'asn' => 15169, 'af' => 4], 'rpki: prefisso e AS');
check(is_array(lg_parse_rpki_input('AS15169, 8.8.8.0/24')), 'rpki: ordine inverso');
foreach (['8.8.8.8 15169', '10.0.0.0/8 AS1', '8.8.8.0/24', '8.8.8.0/24 AS65000'] as $bad) {
    check(is_string(lg_parse_rpki_input($bad)), 'rpki rifiutato: ' . $bad);
}
$r = lg_handle(['r' => 'sbt', 't' => 'rpki', 'q' => '8.8.8.0/24 15169'], fn() => throw new Exception('rpki non usa il router'));
check(str_contains(lg_render_rpki($r), 'pill ok">valid') && str_contains(lg_render_rpki($r), 'Matching ROAs'), 'rpki check valido');
$r = lg_handle(['r' => 'sbt', 't' => 'rpki', 'q' => '2001:4860::/32 AS15169'], fn() => null);
check(str_contains(lg_render_rpki($r), 'not checked'), 'rpki non verificato');
// nomi host: nel runner mai DNS
check(lg_parse_host_or_ip('dns.google', false) === 'Invalid IP address or host name.', 'runner: niente nomi host');
check(lg_parse_host_or_ip('face.cafe', false) === 'Invalid IP address or host name.', 'nome esadecimale non scambiato per IP');
check(is_string(lg_parse_host_or_ip('', true)) && is_string(lg_parse_host_or_ip('10.1.1.1', true)), 'vuoto e privato rifiutati');
check(is_string(lg_parse_host_or_ip('bad_name!.com', true)), 'nome host non valido');
// pagine di esempio delle viste nuove (per controllo visivo)
$mtrOut = file_get_contents("$fix/mtr4.txt") . LG_MTR_SEP . file_get_contents("$fix/mtr4-lookup.txt");
foreach ([['summary', '', 'bgp-summary.json', 'sbt'], ['mtr', '82.143.0.3', 'MTR', 'sbt'], ['asn', 'AS23969', 'asn23969.txt', 'sbt'], ['aspath', '^6762 15169$', 'aspath6.txt', 'sbt'],
          ['detail', '8.8.8.8', 'r4-google.json', 'sbt'], ['terse', '8.8.8.8', 'r4-google-ap.json', 'ap'], ['rpki', '1.0.164.0/24 AS23969', '', 'sbt']] as [$t, $q, $f, $rid]) {
    $req = ['r' => $rid, 't' => $t, 'q' => $q];
    $r = lg_handle($req, $f === '' ? fn() => null : ($f === 'MTR' ? fn() => ['exit' => 0, 'out' => $mtrOut, 'err' => '', 'timedout' => false] : $run($f)));
    file_put_contents("$outDir/cmd-$t.html", str_replace(['/lg.css', '/flags/'], ['lg.css', 'flags/'], lg_page($req, $r)));
}

// --- origine pubblica per ping e traceroute IPv4
$t4 = lg_parse_target('82.143.0.3', false);
$t6 = lg_parse_target('2001:4860:4860::8888', false);
check(lg_router_commands('ping', $t4, 'sbt') === ['ping 82.143.0.3 count 5 wait 1 source 185.5.200.1'], 'ping IPv4 da SBT con origine pubblica');
check(lg_router_commands('trace', $t4, 'ap') === ['traceroute 82.143.0.3 no-resolve wait 2 ttl 20 as-number-lookup source 185.5.202.1'], 'trace IPv4 da AP con origine pubblica');
check(lg_router_commands('trace', $t6, 'sbt') === ['traceroute 2001:4860:4860::8888 no-resolve wait 2 ttl 20 as-number-lookup'], 'IPv6 senza origine');
check(!str_contains(lg_router_commands('route', $t4, 'sbt')[0], 'source'), 'show route senza origine');
check(str_contains(lg_display_command('trace', $t4, 'sbt'), 'source 185.5.200.1'), 'comando mostrato con origine');
// l'utente non può scegliere l'origine: ogni tentativo è rifiutato prima del router (pagina e runner)
foreach (['8.8.8.8 source 1.2.3.4', '8.8.8.8 source', 'source 185.5.200.1', '8.8.8.8;source 1.2.3.4'] as $bad) {
    check(is_string(lg_parse_host_or_ip($bad, true)) && is_string(lg_parse_host_or_ip($bad, false)), 'origine non sceglibile (ping/trace): ' . $bad);
    ob_start();
    $rc = lg_runner_main(['x', 'sbt', 'trace', $bad]);
    ob_end_clean();
    check($rc === 2, 'runner rifiuta: ' . $bad);
}
check(is_string(lg_parse_aspath_regex('6762 source 1.2.3.4')) && is_string(lg_parse_rpki_input('8.8.8.0/24 source')), 'origine non sceglibile (regex, rpki)');
foreach (['ping', 'trace'] as $tt) {
    $cmd = lg_router_commands($tt, lg_parse_target('9.9.9.9', false), 'sbt')[0];
    check(substr_count($cmd, ' source ') === 1 && str_ends_with($cmd, ' source 185.5.200.1'), "una sola origine, quella fissa ($tt)");
}

// --- mtr (traceroute ICMP di Junos)
$t4 = lg_parse_target('82.143.0.3', false);
check(lg_router_commands('mtr', $t4, 'sbt') === ['traceroute monitor 82.143.0.3 summary count 10 no-resolve source 185.5.200.1'], 'mtr IPv4 con origine fissa');
check(lg_router_commands('mtr', lg_parse_target('2001:4860:4860::8888', false), 'ap') === ['traceroute monitor 2001:4860:4860::8888 summary count 10 no-resolve'], 'mtr IPv6');
foreach (['82.143.0.3 count 1000', '82.143.0.3 size 9000', '82.143.0.3 interval 0', 'dns.google'] as $bad) {
    ob_start();
    $rc = lg_runner_main(['x', 'sbt', 'mtr', $bad]);
    ob_end_clean();
    check($rc === 2, 'runner mtr rifiuta: ' . $bad);
}
$mtrOut = file_get_contents("$fix/mtr4.txt") . LG_MTR_SEP . file_get_contents("$fix/mtr4-lookup.txt");
$r = lg_handle(['r' => 'sbt', 't' => 'mtr', 'q' => '82.143.0.3'], fn() => ['exit' => 0, 'out' => $mtrOut, 'err' => '', 'timedout' => false]);
$mt = lg_render_result($r);
check(str_contains($mt, '<th>AS</th>') && str_contains($mt, '<code>82.143.0.3</code>') && str_contains($mt, 'source 185.5.200.1'), 'mtr: tabella e comando');
check(substr_count($mt, '<span class="n">12874</span>') >= 3 && substr_count($mt, '<span class="n">29449</span>') >= 3, 'mtr: AS dei salti dalla tabella del router');
check(str_contains($mt, 'internal route of AS59715 (37.186.197.176/30)') && str_contains($mt, 'no reply') && str_contains($mt, '<strong>100%</strong>'), 'mtr: salto interno, salti muti, perdita');
check(!str_contains($mt, '169.254.63.100</code></td><td><span class="tip asn"'), 'mtr: nessun AS per il link-local');
$hops = lg_mtr_hops(file_get_contents("$fix/mtr4.txt"));
check(count($hops) === 7 && $hops[0]['ip'] === '37.186.197.177' && !in_array('169.254.63.100', array_column($hops, 'ip'), true), 'mtr: salti pubblici, senza link-local né ???');
check(lg_mtr_lookup_command([$hops[0], lg_parse_target('2001:4860::1', false)]) === 'show route 37.186.197.177 table inet.0 active-path terse; show route 2001:4860::1 table inet6.0 active-path terse', 'mtr: comando di ricerca AS');
check(lg_mtr_hops("  1. 8.8.8.8; request system reboot   0.0%  10 1 1 1 1 0\n  2. 1.2.3.4|save 0.0% 10 1 1 1 1 0\n") === [], 'mtr: righe ostili ignorate');
check(lg_prefix_contains('93.60.0.0/15', '93.61.55.1') && !lg_prefix_contains('93.60.0.0/15', '93.62.0.1') && !lg_prefix_contains('2001:4860::/32', '8.8.8.8'), 'contenimento dei prefissi');
check(lg_display_command('mtr', $t4, 'ap') === 'traceroute monitor 82.143.0.3 summary count 10 no-resolve source 185.5.202.1', 'mtr: comando mostrato');

// --- solo la vista detail nel menu; i vecchi link portano lì
$_GET = ['t' => 'route', 'q' => '8.8.8.8'];
check(lg_request()['t'] === 'detail', 'link vecchio t=route → detail');
$_GET = ['t' => 'terse', 'q' => '8.8.8.8'];
check(lg_request()['t'] === 'detail', 'link vecchio t=terse → detail');
$_GET = [];
check(lg_request()['t'] === 'detail', 'comando predefinito: detail');

// --- guida
$home = lg_page(['r' => 'sbt', 't' => 'detail', 'q' => ''], null);
check(str_contains($home, '<details class="guide"><summary>') && !str_contains($home, 'class="guide" open') && substr_count($home, '<tr><td><strong>') === 8, 'guida chiusa anche sulla pagina iniziale, 8 comandi');
check(str_contains($home, 'href="/?r=sbt&amp;t=aspath&amp;q=%5E6762+15169%24"') && str_contains($home, 'Up to 10 queries per minute'), 'guida: esempi eseguibili e limiti dalla configurazione');
check(str_contains($home, 'the RPKI column of AS path searches') && str_contains($home, 'I = IGP, E = EGP, ? = incomplete'), 'guida: colonna RPKI e codice d\'origine');
$r = lg_handle(['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8'], $run('r4-google.json'));
check(str_contains(lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8'], $r), '<details class="guide"><summary>'), 'guida chiusa quando c\'è un risultato');
foreach (array_keys(LG_TYPES) as $tt) {
    check(str_contains($home, 't=' . $tt . '&amp;'), "guida: esempio per $tt");
}

// --- IPv6: esempi nella guida e scelta della versione per i nomi host
$home = lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '', 'v' => '4'], null);
check(str_contains($home, 'q=2001%3A4860%3A4860%3A%3A8888') && str_contains($home, 'dns.google (IPv6)') && str_contains($home, 'q=2606%3A4700%3A4700%3A%3A1111') && str_contains($home, '2001:4860::/32 AS15169'), 'guida: esempi IPv6');
check(str_contains($home, 'name="v" value="4" checked') && str_contains($home, 'name="v" value="6"'), 'scelta IPv4/IPv6, IPv4 predefinito');
$_GET = ['t' => 'ping', 'q' => 'dns.google', 'v' => '6'];
check(lg_request()['v'] === '6', 'v=6 letto');
$_GET = ['t' => 'ping', 'q' => 'dns.google', 'v' => 'x'];
check(lg_request()['v'] === '4', 'v non valido = IPv4');
$_GET = [];
check(lg_parse_host_or_ip('2001:4860:4860::8888', true, 4)['af'] === 6, 'un indirizzo IPv6 vale anche con la scelta IPv4');
check(lg_parse_host_or_ip('dns.google', false, 6) === 'Invalid IP address or host name.', 'runner: niente nomi host anche in IPv6');

// --- logo del looking glass nell'intestazione, logo dell'operatore a piè di pagina
$pgLogo = lg_page(['r' => 'sbt', 't' => 'detail', 'q' => ''], null);
check(str_contains($pgLogo, '<header><a class="logo" href="/" tabindex="-1" aria-hidden="true"><img src="/logo-test.png" alt="" width="52" height="52"></a><div><h1><a class="home" href="/"'),
    'logo nell\'intestazione: porta alla pagina vuota come il titolo, senza ripeterne il collegamento a chi usa tastiera o lettore di schermo');
check(str_contains($pgLogo, '<footer><p class="oplogo small"><a href="https://as59715.net/"><img src="/logo-test.png" alt="" width="32" height="32"><span>SBTAP – AS59715</span></a></p>')
    && substr_count($pgLogo, 'href="https://as59715.net/"') === 1, 'logo dell\'operatore a piè di pagina, con il nome e il collegamento al suo sito');
// --- riconoscimenti: ultima riga del piè di pagina
$nt = '<span class="sr"> (opens in a new tab)</span></a>';
check(str_contains($pgLogo, '</p><ul class="credits small muted" aria-label="Credits">'
    . '<li>Validated by <a href="https://example.net/validator" target="_blank" rel="noopener"><img src="/logo-test.png" alt="" width="28" height="28"><span class="nm">Example Validator</span>' . $nt
    . ' and <a href="https://example.org/" target="_blank" rel="noopener"><img class="chip" src="/logo-test.png" alt="Example Tool" width="28" height="28">' . $nt . '</li>'
    . '<li>Member of <a href="https://example.org/registry" target="_blank" rel="noopener"><img class="chip" src="/logo-test.png" alt="Example Registry" width="28" height="28">' . $nt . '</li>'
    . '</ul></footer>'), 'riconoscimenti: etichetta, loghi con il nome come testo o scritto accanto, collegamenti in una nuova scheda');
check(lg_render_credits() !== '' && str_ends_with(lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '10.0.0.1 x'], ['error' => 'x', 'status' => 400, 'type' => 'detail']), lg_render_credits() . '</footer></main></body></html>'),
    'riconoscimenti: anche nelle pagine di errore');

// --- pagina vuota: titolo e «New query»
$home = lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '', 'v' => '4'], null);
check(str_contains($home, '<a class="home" href="/"') && !str_contains($home, 'class="newq"'), 'titolo verso /, niente New query senza risultato');
$r = lg_handle(['r' => 'ap', 't' => 'summary', 'q' => ''], $run('bgp-summary.json'));
$pg = lg_page(['r' => 'ap', 't' => 'summary', 'q' => '', 'v' => '6'], $r);
check(str_contains($pg, '<a class="newq" href="/?r=ap&amp;t=summary&amp;v=6">New query</a>'), 'New query: stesso router, comando e versione, senza q');
check(!lg_wants_run(['r' => 'ap', 't' => 'summary', 'v' => '6'], ['t' => 'summary', 'q' => '']), 'New query su summary non esegue');
check(lg_wants_run(['r' => 'ap', 't' => 'summary', 'q' => ''], ['t' => 'summary', 'q' => '']), 'modulo summary inviato esegue');
check(!lg_wants_run(['t' => 'detail', 'q' => ''], ['t' => 'detail', 'q' => '']) && lg_wants_run(['t' => 'detail', 'q' => '8.8.8.8'], ['t' => 'detail', 'q' => '8.8.8.8']), 'detail esegue solo con un argomento');
check(!lg_wants_run([], ['t' => 'detail', 'q' => '']), 'pagina vuota non esegue');

// --- attesa e telefono
$home = lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '', 'v' => '4'], null);
check(str_contains($home, '<script src="/lg.js?v=3" defer></script>') && str_contains($home, '<form class="lgform"') && str_contains($home, '<div id="wait" class="wait" hidden'), 'indicatore di attesa e script');
check(!preg_match('/<script(?![^>]*src="\/lg\.js)/', $home) && !str_contains($home, ' onclick=') && !str_contains($home, ' onsubmit='), 'nessuno script inline');
$js = file_get_contents(__DIR__ . '/../public_html/lg.js');
check(!preg_match('/fetch\(|XMLHttpRequest|innerHTML|eval\(|document\.write/', $js), 'lg.js senza rete, innerHTML o eval');

// --- accessibilità
$r = lg_handle(['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8'], $run('r4-google.json'));
$pg = lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8', 'v' => '4'], $r);
preg_match_all('/ id="(tt[0-9]+)"/', $pg, $ids);
preg_match_all('/aria-describedby="(tt[0-9]+)"/', $pg, $refs);
check(count($ids[1]) > 5 && count($ids[1]) === count(array_unique($ids[1])), 'id dei tooltip unici');
check($ids[1] === $refs[1], 'ogni tooltip collegato con aria-describedby');
check(!str_contains($pg, '__TTID__'), 'nessun segnaposto rimasto');
check(str_contains($pg, 'ASPA<span class="sr"> published</span>') && str_contains($pg, 'ASPA<span class="sr"> none</span>'), 'etichette ASPA leggibili dai lettori di schermo');
check(str_contains($pg, '<title>8.8.8.8 · bgp detail route · Looking glass AS59715</title>'), 'titolo della scheda con la domanda');
check(str_contains($pg, '<h2 id="result-h" class="sr">Result</h2>') && preg_match('/<h1.*<h2.*<h3/s', $pg) === 1, 'titoli h1 → h2 → h3');
$r = lg_handle(['r' => 'sbt', 't' => 'ping', 'q' => '8.8.8.8'], $run('p4-google.txt'));
check(str_contains(lg_page(['r' => 'sbt', 't' => 'ping', 'q' => '8.8.8.8', 'v' => '4'], $r), '<pre tabindex="0" role="region" aria-label="Router output">PING '), 'testo del router raggiungibile da tastiera');
$r = lg_handle(['r' => 'sbt', 't' => 'ping', 'q' => '10.0.0.1'], fn() => null);
$pg = lg_page(['r' => 'sbt', 't' => 'ping', 'q' => '10.0.0.1', 'v' => '4'], $r);
check(str_contains($pg, 'aria-invalid="true" aria-describedby="lg-err"') && str_contains($pg, 'id="lg-err" role="alert"'), 'errore legato al campo');
check(str_contains($pg, '<title>10.0.0.1 · ping · Looking glass AS59715</title>'), 'titolo per ping');
$r = lg_handle(['r' => 'sbt', 't' => 'summary', 'q' => ''], $run('bgp-summary.json'));
check(str_contains(lg_page(['r' => 'sbt', 't' => 'summary', 'q' => '', 'v' => '4'], $r), '<title>bgp summary · Looking glass AS59715</title>'), 'titolo per summary');
check(str_contains(lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '', 'v' => '4'], null), '<summary><h2>How to use this looking glass</h2></summary>'), 'guida con h2');

// --- log delle domande
@mkdir("$tmp/log", 0700, true);
$_SERVER['REMOTE_ADDR'] = '2001:db8::77';
$_SERVER['HTTP_USER_AGENT'] = 'Test/1.0';
$r = lg_handle(['r' => 'ap', 't' => 'ping', 'q' => '10.0.0.1'], fn() => null);
lg_log_query(['r' => 'ap', 't' => 'ping', 'q' => "10.0.0.1\"<x>\n"], $r, 0.0123);
$r = lg_handle(['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8'], $run('r4-google.json'));
lg_log_query(['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8'], $r, 1.5);
$lines = file("$tmp/log/access_queries.log", FILE_IGNORE_NEW_LINES);
$a = json_decode($lines[0] ?? '', true);
$b = json_decode($lines[1] ?? '', true);
check(count($lines) === 2 && is_array($a) && is_array($b), 'log: una riga JSON per domanda');
check($a['client'] === '2001:db8::77' && $a['router'] === 'ap' && $a['command'] === 'ping' && $a['status'] === 400 && $a['ms'] === 12 && str_contains($a['error'], 'routable'), 'log: client, router, comando, esito, durata, errore');
check($a['query'] === "10.0.0.1\"<x>\n" && !str_contains($lines[0], "\n"), 'log: argomento ostile codificato su una riga');
check($b['status'] === 200 && $b['error'] === null && $b['ua'] === 'Test/1.0', 'log: domanda riuscita');
unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT']);

check(str_contains(lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '', 'v' => '4'], null), 'Queries and the requesting IP address are logged for security and abuse prevention and kept for 12 months.'), 'avviso del log nel piè di pagina');

// --- riga del progetto a piè di pagina (release, commit in uso, contributi)
$proj = 'https://github.com/Antonio-Prado/ultimate-looking-glass';
$_SERVER['REMOTE_ADDR'] = TEST_ADDR;
$pg = lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '', 'v' => '4'], null);
$line = lg_render_build();
$gh = fn(string $l): int => substr_count($l, '<a href="https://github.com/');   // voci del progetto
check(str_contains($pg, $line) && strpos($pg, $line) > strpos($pg, '<footer>') && str_contains($pg, '/lg.css?v=17'), 'riga del progetto nel piè di pagina, foglio di stile nuovo');
check(str_contains($line, '<a href="' . $proj . '/releases/tag/v1.1.0" target="_blank" rel="noopener">Release <strong class="relver">v1.1.0</strong>'), 'riga del progetto: release con il suo collegamento');
check(str_contains($line, '<a href="' . $proj . '/commit/3a853b5105f2aeb0f084c964408d86d7a034c1df" target="_blank" rel="noopener">Source 3a853b5@20261203095700<'), 'riga del progetto: commit con data in ora italiana');
check(str_contains($line, '<a href="' . $proj . '" target="_blank" rel="noopener">Contribute<'), 'riga del progetto: collegamento per contribuire');
check($gh($line) === 3 && substr_count($line, '<span class="item') === 6 && substr_count($line, '<span class="sr"> (opens in a new tab)</span></a>') === 6
    && substr_count($line, ' target="_blank" rel="noopener"') === 6, 'riga a piè di pagina: sei voci, ognuna avvisa della nuova scheda');
check(preg_match('~Release .*Source .*Contribute.*Privacy.*Accessibility.*Your IP: ~', $line) === 1, 'riga a piè di pagina: ordine delle voci');
$only = function (array|string|null $build) use ($tmp): string {
    if ($build === null) {
        @unlink($tmp . '/build.json');
    } else {
        file_put_contents($tmp . '/build.json', is_string($build) ? $build : json_encode($build));
    }
    return lg_render_build();
};
foreach ([
    'file assente' => null, 'file vuoto' => '', 'non è JSON' => '{release: 1.1.0}', 'JSON di altro tipo' => '"1.1.0"', 'elenco' => '["1.1.0"]',
    'release incompleta' => ['release' => '1.1'], 'release con v' => ['release' => 'v1.1.0'], 'release numero' => ['release' => 1.1],
    'release con a capo' => ['release' => "1.1.0\n"], 'commit corto' => ['commit' => '3a853b5'], 'commit maiuscolo' => ['commit' => strtoupper($BUILD['commit'])],
    'commit con altro' => ['commit' => $BUILD['commit'] . '"'], 'solo la data' => ['date' => $BUILD['date']], 'file enorme' => str_repeat(' ', 5000) . json_encode($BUILD),
] as $what => $build) {
    $l = $only($build);
    check($gh($l) === 1 && str_contains($l, '>Contribute<') && !str_contains($l, 'Release') && !str_contains($l, 'Source'), "riga del progetto, $what: resta solo il collegamento al progetto");
}
$l = $only(['release' => '10.20.30']);
check(str_contains($l, '/releases/tag/v10.20.30"') && !str_contains($l, 'Source') && $gh($l) === 2, 'riga del progetto: solo la release');
foreach (['senza data' => [], 'data non valida' => ['date' => 'ieri'], 'data impossibile' => ['date' => '2026-13-45T99:99:99Z'], 'data non testo' => ['date' => 20261203]] as $what => $more) {
    $l = $only(['commit' => $BUILD['commit']] + $more);
    check(str_contains($l, '>Source 3a853b5<') && !str_contains($l, '3a853b5@') && !str_contains($l, 'Release'), "riga del progetto, $what: commit senza data");
}
check(str_contains($only(['commit' => $BUILD['commit'], 'date' => '2026-07-01T12:00:00+00:00']), 'Source 3a853b5@20260701140000<'), 'riga del progetto: ora legale');
$only($BUILD);

// --- le altre voci della riga: Privacy, Accessibility, Cite, Your IP
$x = implode(' ', lg_build_extra('', ''));
check($x === '<span class="item"><a href="/?about=privacy#privacy" target="_blank" rel="noopener">Privacy<span class="sr"> (opens in a new tab)</span></a></span>'
    . ' <span class="item"><a href="/?about=accessibility#accessibility" target="_blank" rel="noopener">Accessibility<span class="sr"> (opens in a new tab)</span></a></span>',
    'riga a piè di pagina: senza DOI e senza indirizzo restano Privacy e Accessibility');
foreach (['IPv6 per esteso' => [TEST_ADDR, TEST_ADDR, '2001%3Adb8%3Aaaaa%3Abbbb%3Acccc%3Adddd%3Aeeee%3Affff'], 'IPv4' => ['192.0.2.7', '192.0.2.7', '192.0.2.7'],
          'IPv6 non canonico' => ['2001:0DB8:0000:0000:0000:0000:0000:0001', '2001:db8::1', '2001%3Adb8%3A%3A1']] as $what => [$addr, $shown, $enc]) {
    $x = implode(' ', lg_build_extra('', $addr));
    check(str_contains($x, '<span class="item ipitem">Your IP: <a href="https://stat.ripe.net/resource/' . $enc . '" target="_blank" rel="noopener" title="Look up this address in RIPEstat">'
        . '<span class="ip">' . $shown . '</span><span class="sr"> (opens in a new tab)</span></a></span>'), "riga a piè di pagina, indirizzo del visitatore: $what");
}
foreach (['vuoto' => '', 'sconosciuto' => 'unknown', 'nome' => 'example.net', 'con altro' => '192.0.2.7 ', 'con a capo' => "192.0.2.7\n", 'con porta' => '192.0.2.7:80',
          'con zona' => 'fe80::1%eth0', 'con prefisso' => '2001:db8::/32', 'elenco' => '192.0.2.7, 192.0.2.8', 'markup' => '<b>192.0.2.7</b>'] as $what => $addr) {
    $x = implode(' ', lg_build_extra('', $addr));
    check(!str_contains($x, 'Your IP') && !str_contains($x, 'ripe.net') && substr_count($x, '<a ') === 2, "riga a piè di pagina, indirizzo non valido ($what): nessuna voce");
}
$x = implode(' ', lg_build_extra('10.5281/zenodo.1234567', ''));
check(str_contains($x, '<span class="item">Cite: <a href="https://doi.org/10.5281/zenodo.1234567" target="_blank" rel="noopener">doi:10.5281/zenodo.1234567<span class="sr"> (opens in a new tab)</span></a></span>')
    && preg_match('~Accessibility.*Cite: ~', $x) === 1, 'riga a piè di pagina: Cite con il DOI, dopo Accessibility');
foreach (['senza prefisso' => 'zenodo.1234567', 'indirizzo intero' => 'https://doi.org/10.5281/zenodo.1234567', 'con spazio' => '10.5281/zenodo 1', 'con a capo' => "10.5281/zenodo.1\n",
          'con markup' => '10.5281/<b>', 'con altro percorso' => '10.5281/a/../b', 'con domanda' => '10.5281/a?b=c'] as $what => $doi) {
    $x = implode(' ', lg_build_extra($doi, ''));
    check(!str_contains($x, 'Cite') && !str_contains($x, 'doi') && substr_count($x, '<a ') === 2, "riga a piè di pagina, DOI non valido ($what): nessuna voce");
}
check((lg_cfg()['cite_doi'] ?? null) === '' && !str_contains($line, 'Cite'), 'riga a piè di pagina: senza DOI in config.php la voce Cite non c\'è');
// /?about=<sezione>: la stessa pagina con la guida aperta, da non indicizzare; ogni altro valore è ignorato
check(lg_about(['about' => 'privacy']) === 'privacy' && lg_about(['about' => 'accessibility']) === 'accessibility', 'about: le due sezioni');
foreach ([[], ['about' => ''], ['about' => 'Privacy'], ['about' => 'guide'], ['about' => ['privacy']], ['about' => "privacy\n"], ['about' => 'privacy#x']] as $get) {
    check(lg_about($get) === null, 'about: valore ignorato ' . json_encode($get));
}
$home = lg_page(['r' => 'sbt', 't' => 'route', 'q' => ''], null);
$open = lg_page(['r' => 'sbt', 't' => 'route', 'q' => ''], null, ['about' => 'privacy']);
check(str_contains($home, '<details class="guide"><summary>') && !str_contains($home, 'content="noindex"'), 'pagina iniziale: guida chiusa, indicizzabile');
check(str_contains($open, '<details class="guide" open><summary>') && str_contains($open, '<meta name="robots" content="noindex">')
    && !str_contains($open, '<section class="result"'), 'about: guida aperta, pagina da non indicizzare, nessun risultato');
check(str_replace(['<details class="guide" open>', '<meta name="robots" content="noindex">'], ['<details class="guide">', ''], $open) === $home, 'about: per il resto è la pagina iniziale');
foreach (LG_ABOUT as $sec) {
    check(substr_count($home, ' id="' . $sec . '"') === 1 && str_contains($home, '<h3 id="' . $sec . '">' . ucfirst($sec) . '</h3>')
        && str_contains($home, 'href="/?about=' . $sec . '#' . $sec . '"'), "guida: sezione $sec, a cui porta la voce a piè di pagina");
}
check(str_contains($home, 'The log is kept for 12 months.') && str_contains($home, 'for ' . (int)lg_cfg()['snapshot_days'] . ' days, not the address of who asked'), 'guida, privacy: conservazione del registro e dei risultati');
unset($_SERVER['REMOTE_ADDR']);

// --- risultati salvati (indirizzo permanente)
$req = ['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8', 'v' => '4'];
$r = lg_handle($req, $run('r4-google.json'));
$html = lg_render_result($r);
$sid = lg_snap_save($req, time(), $html);
check(is_string($sid) && preg_match(LG_SNAP_ID_RE, $sid) === 1, 'id del risultato salvato: 12 caratteri casuali');
$s = lg_snap_load((string)$sid);
check(is_array($s) && $s['html'] === $html && $s['router'] === 'sbt' && $s['query'] === '8.8.8.8', 'salvataggio e lettura identici');
check(lg_snap_load('AAAAAAAAAAAA') === null && lg_snap_load("x' OR 1=1 --") === null && lg_snap_load('../../etc/pa') === null, 'id inesistenti o ostili: null');
$pg = lg_page($req, $r, ['html' => $html, 'snap' => $sid]);
check(str_contains($pg, 'value="https://lg.as59715.net/?id=' . $sid . '"') && str_contains($pg, 'Permanent link to this result'), 'link permanente sotto il risultato');
$_GET = ['id' => (string)$sid];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
lg_main();
$saved = (string)ob_get_clean();
check(str_contains($saved, 'Saved result</strong>, measured on') && str_contains($saved, 'href="/?r=sbt&amp;t=detail&amp;q=8.8.8.8" rel="nofollow">Run it again now</a>'), 'pagina del risultato salvato con «Run it again»');
check(str_contains($saved, $html) && str_contains($saved, '· saved result · Looking glass AS59715</title>') && str_contains($saved, 'value="8.8.8.8"'), 'risultato salvato identico, titolo e modulo precompilato');
$_GET = ['id' => 'ZZZZZZZZZZZZ'];
ob_start();
lg_main();
check(str_contains((string)ob_get_clean(), 'does not exist or has expired'), 'id scaduto o inesistente');
// --- robot dichiarati: leggono la pagina e i risultati salvati, non eseguono domande
$robots = [
    'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.8103.78 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
    'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.8103.78 Mobile Safari/537.36 (compatible; GoogleOther)',
    'VLN-crawler/1.20', 'Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)', 'Mozilla/5.0 (compatible; MojeekBot/0.11; +https://www.mojeek.com/bot.html)',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm) Chrome/116.0.1938.76 Safari/537.36',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.4; +https://openai.com/gptbot)',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 'Claude-User/1.0', 'Claude-Web/1.0', 'anthropic-ai',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)', 'PerplexityBot/1.0',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; MistralAI-User/1.0; +https://docs.mistral.ai/robots)', 'cohere-ai', 'CCBot/2.0 (https://commoncrawl.org/faq/)',
    'Mozilla/5.0 (Linux; Android 5.0) AppleWebKit/537.36 (KHTML, like Gecko) Mobile Safari/537.36 (compatible; Bytespider; spider-feedback@bytedance.com)',
    'meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)', 'meta-externalfetcher/1.1', 'facebookexternalhit/1.1',
    'Mozilla/5.0 (compatible; Google-NotebookLM)', 'GoogleAgent-Mariner', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Amazonbot/0.1)', 'Amzn-User/0.1',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Reflectionbot/1.0; +https://reflection.ai/bot) Chrome/151.0.0.0 Safari/537.36', 'TelegramBot (like TwitterBot)',
    'Mozilla/5.0 (compatible; Bravebot/1.0; +https://search.brave.com/help/brave-search-crawler)', 'Mozilla/5.0 (compatible; DuckAssistBot/1.2)',
    'curl/8.7.1', 'Wget/1.21.4', 'python-requests/2.32.3', 'Python-urllib/3.12', 'Go-http-client/2.0', 'Java/21.0.2', 'okhttp/4.12.0', 'libwww-perl/6.72', 'Scrapy/2.11.2 (+https://scrapy.org)',
    'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/156.0.8078.4 Safari/537.36', '', '   ',
];
$people = [
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 27_2_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/158.0.8127.35 Mobile/15E148 Safari/604.1',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/27.3 Mobile/15E148 Safari/604.1 Brave',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36 OPR/129.0.0.0',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:161.0) Gecko/20100101 Firefox/161.0', 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:161.0) Gecko/20100101 Firefox/161.0',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36 Edg/158.0.0.0',
    'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Mobile Safari/537.36',
    'Mozilla/5.0 (Linux; Android 14; Pixel 8 Pro) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0.0.0 Mobile Safari/537.36',
    'Mozilla/5.0 (Linux; Android 10; CUBOT NOTE 20) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36',
    'Mozilla/5.0 (Linux; Android 9; Cubot_X19) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/110.0.0.0 Mobile Safari/537.36',
    'Mozilla/5.0 (Linux; Android 13; SM-A536B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36 DuckDuckGo/5',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 YaBrowser/24.7.0.0 Safari/537.36',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22A3354 [FBAN/FBIOS;FBAV/480.0.0;FBDV/iPhone16,2]',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22A3354 Instagram 350.0.0 (iPhone16,2; iOS 18_0)',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Code/1.95.0 Chrome/128.0.6613.186 Electron/32.2.1 Safari/537.36',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Cursor/0.45.0 Chrome/128.0.6613.186 Electron/32.2.1 Safari/537.36',
    'Lynx/2.9.0 libwww-FM/2.14 SSL-MM/1.4.1 OpenSSL/3.0.13', 'w3m/0.5.3+git20230121', 'Telegram/37946 CFNetwork/3896.200.61 Darwin/27.2.0',
];
foreach ($robots as $u) {
    check(lg_is_robot($u), 'robot riconosciuto: ' . ($u === '' ? '(vuoto)' : $u));
}
foreach ($people as $u) {
    check(!lg_is_robot($u), 'persona non fermata: ' . $u);
}
// un robot che segue un link della guida: 403, nessuna domanda, nessun limite consumato, nessun risultato salvato, riga nel registro
$logBefore = count(file("$tmp/log/access_queries.log"));
$snapBefore = (int)lg_snap_db()->query('SELECT COUNT(*) FROM snap')->fetchColumn();
$rlBefore = count(glob("$tmp/var/rl/*") ?: []);
$_GET = ['r' => 'sbt', 't' => 'ping', 'q' => '8.8.8.8'];
$_SERVER['HTTP_USER_AGENT'] = $robots[0];
$_SERVER['REMOTE_ADDR'] = '2001:db8::99';
ob_start();
lg_main();
$pg = (string)ob_get_clean();
$lines = file("$tmp/log/access_queries.log", FILE_IGNORE_NEW_LINES);
$last = json_decode((string)end($lines), true);
check(str_contains($pg, h(LG_ROBOT_MSG)) && str_contains($pg, 'role="alert"') && !str_contains($pg, 'Permanent link to this result'), 'robot: la domanda è rifiutata con una frase chiara');
check(count($lines) === $logBefore + 1 && ($last['status'] ?? 0) === 403 && ($last['command'] ?? '') === 'ping' && is_array($last) && array_key_exists('snapshot', $last) && $last['snapshot'] === null, 'robot: il rifiuto è nel registro con status 403');
check((int)lg_snap_db()->query('SELECT COUNT(*) FROM snap')->fetchColumn() === $snapBefore && count(glob("$tmp/var/rl/*") ?: []) === $rlBefore, 'robot: niente risultato salvato e nessun limite consumato');
// lo stesso robot legge la pagina iniziale e un risultato salvato
$_GET = [];
ob_start();
lg_main();
check(str_contains((string)ob_get_clean(), '<form class="lgform"'), 'robot: la pagina iniziale si legge');
$_GET = ['id' => (string)$sid];
ob_start();
lg_main();
check(str_contains((string)ob_get_clean(), 'Saved result</strong>, measured on'), 'robot: il risultato salvato si legge');
unset($_SERVER['HTTP_USER_AGENT'], $_SERVER['REMOTE_ADDR']);
// link che eseguono un comando: nofollow; guida e robots.txt
$home = lg_page(['r' => 'sbt', 't' => 'detail', 'q' => '', 'v' => '4'], null);
check(preg_match_all('~<td class="ex">.*?</td>~s', $home, $mm) === 8 && !preg_match('~<a href="[^"]*"><code>~', implode('', $mm[0])) && substr_count($home, 'rel="nofollow"') === 16, 'esempi della guida con rel="nofollow"');
check(str_contains($home, 'Automated clients (robots, crawlers and scripts, recognised by their User-Agent)') && str_contains($home, 'AI crawlers, assistants and agents are refused altogether.'), 'guida: limite per i client automatici e per le AI');
$rb = (string)file_get_contents(__DIR__ . '/../public_html/robots.txt');
check((bool)preg_match('~\nUser-agent: \*\nAllow: /\$\nAllow: /\?id=\n(?:Allow: /[A-Za-z0-9._-]+\n)?Disallow: /\n$~D', $rb), 'robots.txt: per tutti la pagina iniziale, i risultati salvati e il logo delle anteprime');
// --- metadati del <head>: autore, descrizione, Open Graph
$metaOf = function (string $page): array {
    $doc = Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
    $out = [];
    foreach ($doc->head->querySelectorAll('meta[name], meta[property]') as $el) {
        $out[$el->getAttribute('name') ?? $el->getAttribute('property')] = $el->getAttribute('content');
    }
    return $out;
};
$mh = $metaOf($home);
$auth = (string)(lg_cfg()['author'] ?? '');   // '' = la pagina non dichiara un autore
check(($mh['author'] ?? null) === ($auth === '' ? null : $auth), 'metadati: autore');
check(($mh['description'] ?? null) === lg_description() && ($mh['og:description'] ?? null) === lg_description(), 'metadati: descrizione della pagina iniziale');
check(($mh['og:title'] ?? null) === 'Looking glass AS59715' && ($mh['og:url'] ?? null) === 'https://lg.as59715.net/' && ($mh['og:type'] ?? null) === 'website'
    && ($mh['og:image'] ?? null) === 'https://lg.as59715.net/logo-test.png' && ($mh['og:image:width'] ?? null) === '60' && ($mh['twitter:card'] ?? null) === 'summary'
    && !isset($mh['robots']), 'metadati: Open Graph della pagina iniziale, senza noindex');
check(($mh['og:image:height'] ?? null) === '60' && ($mh['og:image:alt'] ?? null) === 'Looking glass AS59715' && getimagesize(__DIR__ . '/assets/logo-test.png')[0] === 60, 'metadati: misure e testo del logo');
$ms = $metaOf($saved);
check(($ms['og:url'] ?? null) === lg_snap_url((string)$sid) && ($ms['robots'] ?? null) === 'noindex' && ($ms['author'] ?? null) === ($auth === '' ? null : $auth), 'metadati: il risultato salvato dichiara il suo indirizzo permanente');
check((bool)preg_match('~^Saved result: bgp detail route 8\.8\.8\.8, measured on \d{4}-\d\d-\d\d \d\d:\d\d:\d\d \S+ from \S+ \(.+\)\.$~', (string)($ms['description'] ?? '')) && ($ms['og:description'] ?? null) === ($ms['description'] ?? ''),
    'metadati: descrizione del risultato salvato: ' . ($ms['description'] ?? '(manca)'));
check(str_contains((string)($ms['og:title'] ?? ''), '8.8.8.8') && str_contains((string)$ms['og:title'], 'saved result'), 'metadati: titolo del risultato salvato');
// l'argomento lo scrive il visitatore: nei metadati resta testo
$evil = '"><script>alert(1)</script><meta http-equiv="refresh" content="0;url=//evil.example">';
$pe = lg_page(['r' => 'sbt', 't' => 'ping', 'q' => $evil, 'v' => '4'], null, ['saved' => ['id' => 'AAAAAAAAAAAA', 'router' => 'sbt', 'command' => 'ping', 'query' => $evil, 'ver' => '4', 't' => time(), 'html' => ''], 'html' => '', 'snap' => 'AAAAAAAAAAAA']);
$de = Dom\HTMLDocument::createFromString($pe, LIBXML_NOERROR);
$me = $metaOf($pe);
check(str_contains((string)($me['description'] ?? ''), $evil) && str_contains((string)($me['og:title'] ?? ''), $evil) && $de->querySelectorAll('meta[http-equiv]')->length === 0
    && $de->querySelectorAll('script:not([src="/lg.js?v=3"])')->length === 0 && $de->head->querySelectorAll('meta')->length === count($me) + 1, 'metadati: un argomento ostile resta testo nei metadati');
$live = lg_page(['r' => 'sbt', 't' => 'ping', 'q' => '8.8.8.8', 'v' => '4'], ['error' => 'x', 'status' => 400, 'type' => 'ping']);
$ml = $metaOf($live);
check(($ml['og:url'] ?? null) === 'https://lg.as59715.net/' && ($ml['description'] ?? null) === lg_description() && ($ml['robots'] ?? null) === 'noindex', 'metadati: una pagina senza indirizzo permanente descrive il sito');
check(substr_count($rb, "\nUser-agent: ") === 210 && str_contains($rb, "\nUser-agent: GPTBot\n") && str_contains($rb, "\nUser-agent: ClaudeBot\n") && str_contains($rb, "\nUser-agent: ChatGPT-User\n")
    && (bool)preg_match('~\nUser-agent: ZanistaBot\nDisallow: /\n~', $rb) && substr_count($rb, "\nDisallow: /\n") === 2 && !str_contains($rb, "\r"), 'robots.txt: 209 nomi AI con Disallow: / e il gruppo generale');
// --- AI escluse del tutto: l'elenco dell'applicazione e il gruppo AI di robots.txt dicono la stessa cosa
[$aiGroup] = explode("\nDisallow: /\n", $rb, 2);
preg_match_all('~^User-agent: (.+)$~m', $aiGroup, $mm);
check(count($mm[1]) === 209 && !in_array('facebookexternalhit', $mm[1], true) && !in_array('*', $mm[1], true), 'robots.txt: gruppo AI senza facebookexternalhit');
foreach ($mm[1] as $name) {
    $skip = in_array($name, LG_AI_NOT_MATCHED, true);
    check($skip !== lg_is_ai("Mozilla/5.0 (compatible; $name/1.0; +https://example.org/bot)"), "nome AI di robots.txt " . ($skip ? 'lasciato fuori apposta' : 'riconosciuto') . ": $name");
    check($skip !== lg_is_ai($name), "nome AI da solo: $name");
}
check(count(LG_AI_NAMES) + count(LG_AI_NOT_MATCHED) >= 206 && array_diff(LG_AI_NOT_MATCHED, $mm[1]) === [], 'elenco AI dell\'applicazione completo');
$ai = [
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.4; +https://openai.com/gptbot)',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot', 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 'Claude-User/1.0', 'Claude-Web/1.0', 'anthropic-ai',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)', 'PerplexityBot/1.0',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; MistralAI-User/1.0; +https://docs.mistral.ai/robots)', 'cohere-ai', 'CCBot/2.0 (https://commoncrawl.org/faq/)',
    'Mozilla/5.0 (Linux; Android 5.0) AppleWebKit/537.36 (KHTML, like Gecko) Mobile Safari/537.36 (compatible; Bytespider; spider-feedback@bytedance.com)',
    'meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)', 'meta-externalfetcher/1.1', 'Mozilla/5.0 (compatible; Google-NotebookLM)', 'GoogleAgent-Mariner',
    'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.8103.78 Mobile Safari/537.36 (compatible; GoogleOther)',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Amazonbot/0.1)', 'Amzn-User/0.1', 'Mozilla/5.0 (compatible; DuckAssistBot/1.2)',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Reflectionbot/1.0; +https://reflection.ai/bot) Chrome/151.0.0.0 Safari/537.36',
    'Mozilla/5.0 (compatible; Bravebot/1.0; +https://search.brave.com/help/brave-search-crawler)', 'Scrapy/2.11.2 (+https://scrapy.org)',
];
$robotNotAi = [$robots[0], 'VLN-crawler/1.20', 'Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)', 'Mozilla/5.0 (compatible; MojeekBot/0.11; +https://www.mojeek.com/bot.html)',
    'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm) Chrome/116.0.1938.76 Safari/537.36', 'Googlebot-Image/1.0',
    'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'TelegramBot (like TwitterBot)', 'WhatsApp/2.23.20.0', 'Twitterbot/1.0', 'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)',
    'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)', 'curl/8.7.1', 'Wget/1.21.4', 'python-requests/2.32.3', 'Go-http-client/2.0', ''];
foreach ($ai as $u) {
    check(lg_is_ai($u) && lg_is_robot($u), 'AI riconosciuta: ' . $u);
}
foreach ($robotNotAi as $u) {
    check(!lg_is_ai($u), 'robot comune, non AI: ' . ($u === '' ? '(vuoto)' : $u));
}
foreach ($people as $u) {
    check(!lg_is_ai($u), 'persona non scambiata per AI: ' . $u);
}
// una AI non riceve nessuna pagina: né iniziale, né risultato salvato, né domanda; niente nel registro, niente salvato
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_USER_AGENT'] = $ai[0];
$logBefore = count(file("$tmp/log/access_queries.log"));
$snapBefore = (int)lg_snap_db()->query('SELECT COUNT(*) FROM snap')->fetchColumn();
foreach ([[], ['id' => (string)$sid], ['r' => 'sbt', 't' => 'ping', 'q' => '8.8.8.8'], ['r' => 'sbt', 't' => 'summary', 'q' => '']] as $g) {
    $_GET = $g;
    ob_start();
    lg_main();
    $out = (string)ob_get_clean();
    check($out === lg_ai_message() && !str_contains($out, '<'), 'AI: nessuna pagina per ' . json_encode($g));
}
check(str_contains(lg_ai_message(), 'noc@as59715.net') && str_contains(lg_ai_message(), '/robots.txt'), 'AI: la frase indica robots.txt e il contatto');
check(count(file("$tmp/log/access_queries.log")) === $logBefore && (int)lg_snap_db()->query('SELECT COUNT(*) FROM snap')->fetchColumn() === $snapBefore, 'AI: niente nel registro delle domande, niente salvato');
// chi prepara le anteprime dei link (non AI) legge ancora il risultato salvato
$_SERVER['HTTP_USER_AGENT'] = 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)';
$_GET = ['id' => (string)$sid];
ob_start();
lg_main();
check(str_contains((string)ob_get_clean(), 'Saved result</strong>, measured on'), 'anteprime: facebookexternalhit legge il risultato salvato');
unset($_SERVER['HTTP_USER_AGENT']);
$_GET = [];
unset($_SERVER['REQUEST_METHOD']);
lg_snap_db()->prepare('UPDATE snap SET t = ? WHERE id = ?')->execute([time() - 86400 * 400, $sid]);
check(lg_snap_load((string)$sid) === null, 'risultato oltre la conservazione: non si apre');
lg_snap_gc();
check((int)lg_snap_db()->query('SELECT COUNT(*) FROM snap')->fetchColumn() === 0, 'pulizia dei risultati scaduti');
$js = file_get_contents(__DIR__ . '/../public_html/lg.js');
check(str_contains($js, 'navigator.clipboard') && !preg_match('/fetch\(|XMLHttpRequest|innerHTML|eval\(/', $js), 'Copy senza rete né innerHTML');

// --- esempi dell'argomento per comando
$pg = lg_page(['r' => 'sbt', 't' => 'aspath', 'q' => '', 'v' => '4'], null);
check(str_contains($pg, 'placeholder="e.g. ^64496 64499$ or .* 64499$"') && str_contains($pg, '<span class="muted" id="qhint">(Junos AS path regular expression)</span>'), 'esempi e descrizione del comando scelto');
check(substr_count($pg, ' data-ph="') === count(LG_TYPES) && substr_count($pg, ' data-host="1"') === 3, 'esempi per ogni voce del menu, nomi host solo per ping/trace/mtr');
check(str_contains(lg_page(['r' => 'sbt', 't' => 'summary', 'q' => '', 'v' => '4'], null), 'placeholder="no argument needed"'), 'summary: nessun argomento');
// gli esempi nel campo usano solo indirizzi, numeri di AS e nomi riservati alla documentazione (RFC 5737, 3849, 5398, 2606)
foreach (lg_arg_help() as $t => [, $ph]) {
    preg_match_all('~\b\d{1,3}(?:\.\d{1,3}){3}\b~', $ph, $m4);
    preg_match_all('~\b[0-9a-f]{1,4}:[0-9a-f:]+~i', $ph, $m6);
    preg_match_all('~\b(?:AS)?(\d{4,10})\b~', (string)preg_replace('~[0-9a-f:.]*[:.][0-9a-f:.]+(?:/\d+)?~i', ' ', $ph), $mas);
    preg_match_all('~\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}\b~', (string)preg_replace('~^e\.g\. ~', '', $ph), $mh);
    $bad = array_merge(
        array_filter($m4[0], fn(string $a) => !preg_match('~^(192\.0\.2|198\.51\.100|203\.0\.113)\.\d+$~D', $a)),
        array_filter($m6[0], fn(string $a) => !str_starts_with(strtolower($a), '2001:db8:')),
        array_filter($mas[1], fn(string $a) => !((int)$a >= 64496 && (int)$a <= 64511) && !((int)$a >= 65536 && (int)$a <= 65551)),
        array_filter($mh[0], fn(string $a) => !preg_match('~^example\.(net|org|com)$~D', $a)),
    );
    check($bad === [], "esempi nel campo di $t: solo valori di documentazione (" . implode(', ', $bad) . ')');
    check($t === 'summary' || $m4[0] !== [] || $m6[0] !== [] || $mas[1] !== [], "esempi nel campo di $t: almeno un indirizzo o un numero di AS");
}
foreach (array_keys(LG_TYPES) as $tt) {
    check(isset(LG_ARG_HELP[$tt]), "aiuto per $tt");
}

// --- limiti
$ok = 0;
for ($i = 0; $i < 10; $i++) {
    $ok += lg_rate_ok('client-test', [60 => 6, 3600 => 60]) ? 1 : 0;
}
check($ok === 6, "limite per client: 6 su 10 (avuti $ok)");
check(lg_client_key('2a02:cdc5:9715:1:2:3:4:5') === lg_client_key('2a02:cdc5:9715:1:ffff::1'), 'IPv6 raggruppati per /64');
check(lg_client_key('nonsense') === 'unknown', 'client sconosciuto');

// --- processi
$r = lg_proc(['/bin/echo', 'ciao'], 5, true);
check($r['exit'] === 0 && trim($r['out']) === 'ciao', 'proc_open echo');
$t0 = microtime(true);
$r = lg_proc(['/bin/sleep', '10'], 1, true);
check($r['timedout'] && microtime(true) - $t0 < 5, 'timeout rispettato (' . round(microtime(true) - $t0, 1) . ' s)');
$r = lg_proc(['/bin/sh', '-c', 'echo parziale; sleep 10'], 1, true);
check($r['timedout'] && trim($r['out']) === 'parziale', 'output parziale tenuto');

echo "$n controlli, $fail falliti. HTML in $outDir\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
