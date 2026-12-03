<?php
// Prove del contratto dei driver, senza router: php tests/driver.php
// - il driver Junos rispetta il contratto e ogni comando che produce passa l'ultimo controllo comune;
// - un secondo driver, scritto qui sotto per un sistema inventato con risposte in un altro formato,
//   passa per le stesse viste: il codice comune non dipende dal formato di Junos;
// - nomi non validi, file mancanti, chiavi mancanti, comandi con caratteri non ammessi e tipi di
//   domanda che il sistema non conosce vengono rifiutati prima di arrivare al router.
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/lgdrv-' . bin2hex(random_bytes(4));
mkdir($tmp . '/var', 0700, true);
mkdir($tmp . '/run', 0700, true);
putenv('LG_BASE=' . $tmp);
require __DIR__ . '/../app/lg.php';
lg_cfg(require __DIR__ . '/config.php');   // la rete dei fixture, non app/config.php
date_default_timezone_set('Europe/Rome');
ini_set('error_log', '/dev/null');
lg_enrich([
    'asinfo'  => fn(int $a) => [15169 => ['name' => 'GOOGLE', 'cc' => 'US']][$a] ?? null,
    'aspa'    => fn(int $a) => false,
    'comm'    => fn(string $c) => null,
    'roa'     => fn(string $p, int $o) => ['state' => 'not-found', 'matched' => [], 'unmatched_as' => [], 'unmatched_length' => []],
    'sources' => fn() => ['asn' => '1', 'aspa' => 'x', 'nlnog' => 'test'],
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
function throws(callable $f): bool
{
    try {
        $f();
    } catch (Throwable) {
        return true;
    }
    return false;
}

// --- 1. il driver Junos e il contratto
$junos = lg_driver();
check(lg_driver_name() === 'junos' && $junos['name'] === 'Junos', 'driver generale: junos');
foreach (LG_DRIVER_KEYS as $k) {
    check(isset($junos[$k]), "junos: chiave $k");
}
foreach (['table', 'commands', 'wire', 'display', 'refused', 'parse_route', 'parse_summary', 'parse_paths',
          'mtr_addresses', 'mtr_lookup', 'parse_mtr', 'trace_enrich'] as $k) {
    check(is_callable($junos[$k]), "junos: $k è una funzione");
}
foreach (lg_cfg()['routers'] as $rid => $router) {
    check(lg_driver($router) === $junos, "router $rid: driver junos");
    foreach ($junos['types'] as $rtype) {
        check(lg_driver_supports($rtype, $router), "router $rid: $rtype disponibile");
    }
}
check(!lg_driver_supports('configure', null) && !lg_driver_supports('rpki', null), 'tipi fuori elenco: non disponibili');

// ogni comando prodotto per argomenti validi passa l'ultimo controllo; quelli ostili non producono comandi
$targets = [
    lg_parse_target('8.8.8.8', true), lg_parse_target('8.8.8.0/24', true),
    lg_parse_target('2001:4860:4860::8888', true), lg_parse_target('2a00:1450::/32', true),
];
foreach (array_keys(lg_cfg()['routers']) as $rid) {
    $router = lg_cfg()['routers'][$rid];
    foreach (['route', 'ping', 'trace', 'mtr'] as $rtype) {
        foreach ($targets as $t) {
            foreach (lg_router_commands($rtype, $t, $rid) as $cmd) {
                check(lg_wire_ok(lg_remote_command($rtype, $cmd, $router)), "comando ammesso: $cmd");
            }
        }
    }
    foreach ([['aspath', lg_parse_aspath_regex('^6762 (15169|36040)+ [0-9]?$')], ['asn', lg_parse_asn_input('AS15169')], ['summary', ['kind' => 'none']]] as [$rtype, $t]) {
        foreach (lg_router_commands($rtype, $t, $rid) as $cmd) {
            check(lg_wire_ok(lg_remote_command($rtype, $cmd, $router)), "comando ammesso: $cmd");
        }
    }
}
foreach ([['route', ['ip' => '8.8.8.8; request system reboot', 'len' => null, 'af' => 4]],
          ['ping', ['ip' => "8.8.8.8\nshow configuration", 'len' => null, 'af' => 4]],
          ['trace', ['ip' => '8.8.8.8 | save x', 'len' => null, 'af' => 4]],
          ['mtr', ['ip' => '8.8.8.8', 'len' => '24 exact', 'af' => 4]],
          ['aspath', ['kind' => 'regex', 're' => '15169" | save x "']],
          ['aspath', ['kind' => 'regex', 're' => "15169\n"]],
          ['aspath', ['kind' => 'regex', 're' => '15169; show configuration']]] as [$rtype, $t]) {
    check(throws(fn() => lg_router_commands($rtype, $t, 'sbt')), "junos: argomento ostile rifiutato ($rtype " . json_encode($t['ip'] ?? $t['re']) . ')');
    check(throws(fn() => lg_display_command($rtype, $t, 'sbt')), "junos: argomento ostile non mostrato ($rtype)");
}
check(lg_mtr_lookup_command([['ip' => '8.8.8.8; x', 'af' => 4]]) === null, 'junos: salto ostile fuori dalla ricerca degli AS');
// il comando più lungo: la ricerca degli AS di 30 salti IPv6 scritti per esteso deve passare l'ultimo controllo
$long = '';
for ($i = 1; $i <= 40; $i++) {
    $long .= sprintf(" %2d. 2001:4860:1111:2222:3333:4444:5555:66%02x   0.0%%    10    1.0   1.1   0.9   1.5   0.2\n", $i, $i);
}
$hops = lg_mtr_hops($long);
$cmd = lg_mtr_lookup_command($hops);
check(count($hops) === 30 && strlen($hops[0]['ip']) === 39, 'mtr: 30 salti IPv6 di lunghezza piena');
check(is_string($cmd) && substr_count($cmd, 'active-path terse') === 30 && strlen($cmd) > 2048 && strlen($cmd) * 2 < LG_WIRE_MAX && lg_wire_ok($cmd),
    'mtr: la ricerca degli AS più lunga (' . strlen((string)$cmd) . ' caratteri) è ammessa, con margine');

// --- 2. l'ultimo controllo comune
foreach (['show route 8.8.8.8 table inet.0 detail | display json', 'show route aspath-regex "^6762 (15169|36040)+ [0-9]?$" table inet6.0 terse', 'x'] as $ok) {
    check(lg_wire_ok($ok), 'ammesso: ' . $ok);
}
check(lg_wire_ok(str_repeat('a', LG_WIRE_MAX)), 'ammesso: lunghezza massima');
foreach (["show route\nrequest system reboot", "show route\r", "ping 8.8.8.8\x00", "ping 8.8.8.8\x1b[0m", 'ping è', '', str_repeat('a', LG_WIRE_MAX + 1), null, 5, ['x']] as $bad) {
    check(!lg_wire_ok($bad), 'non ammesso: ' . json_encode($bad, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

// --- 3. nomi e file
foreach (['', 'Junos', '../junos', 'junos.php', 'a/b', '9x', 'x-y', "junos\n", str_repeat('a', 33), 5, null, ['junos']] as $name) {
    check(throws(fn() => lg_driver(['driver' => $name]) ) === ($name !== null), 'nome di driver ' . json_encode($name) . ($name === null ? ': assente, vale quello generale' : ': rifiutato'));
}
check(throws(fn() => lg_driver(['driver' => 'inesistente'])), 'driver senza file: rifiutato');
check(throws(fn() => lg_driver_load('monco', ['name' => 'Monco'])), 'driver senza tutte le chiavi: rifiutato');
check(throws(fn() => lg_driver_load('monco')), 'il driver rifiutato non resta registrato');

// --- 4. un secondo driver: sistema inventato, risposte a campi separati da «;»
$fields = fn(string $out): array => array_values(array_filter(array_map(
    fn($l) => explode(';', trim($l)), explode("\n", $out)), fn($f) => count($f) > 1));
$addr = function (array $t): string {
    $a = $t['len'] === null ? $t['ip'] : $t['ip'] . '/' . $t['len'];
    if (!preg_match('~^[0-9a-f.:]+(/[0-9]{1,3})?$~D', $a)) {
        throw new RuntimeException('indirizzo non canonico');
    }
    return $a;
};
$prova = [
    'name'          => 'Prova OS',
    'types'         => ['summary', 'route', 'asn', 'ping', 'trace', 'mtr'],   // niente ricerca per regex
    'aspath_help'   => ['Prova OS path expression', 'e.g. _15169$'],
    'aspath_syntax' => 'AS numbers are separated by <code>_</code>.',
    'table'         => fn(int $af): string => $af === 4 ? 'ipv4 unicast' : 'ipv6 unicast',
    'commands'      => fn(string $rtype, array $t, array $router): array => match ($rtype) {
        'summary' => ['display bgp peers'],
        'route'   => ['display bgp route ' . $addr($t)],
        'asn'     => ['display bgp paths origin ' . (int)$t['asn']],
        'ping'    => ['probe ' . $addr($t)],
        'trace'   => ['trace ' . $addr($t)],
        'mtr'     => ['trace ' . $addr($t) . ' statistics'],
    },
    'wire'          => fn(string $rtype, string $cmd): string => $cmd . ' format csv',
    'display'       => fn(string $rtype, array $t, array $router): string => match ($rtype) {
        'summary' => 'display bgp peers',
        'asn'     => 'display bgp paths origin ' . (int)$t['asn'],
        default   => ['route' => 'display bgp route ', 'ping' => 'probe ', 'trace' => 'trace ', 'mtr' => 'trace '][$rtype] . $addr($t),
    },
    'refused'       => fn(string $out): bool => str_starts_with(ltrim($out), '% Denied'),
    // prefix;active;proto;aspath;lp;med;nexthop;peer_as;communities
    'parse_route'   => function (string $out) use ($fields): ?array {
        if (!str_starts_with($out, 'ROUTES')) {
            return null;
        }
        $by = [];
        foreach ($fields($out) as $f) {
            if (count($f) !== 9) {
                continue;
            }
            $by[$f[0]][] = ['active' => $f[1] === 'best', 'proto' => $f[2], 'aspath' => $f[3], 'lp' => $f[4], 'discard' => false,
                            'inactive' => null, 'rpki' => null, 'age' => null, 'comms' => $f[8] === '' ? [] : explode(' ', $f[8]),
                            'peer' => null, 'pref' => null, 'med' => $f[5], 'peer_as' => ctype_digit($f[7]) ? (int)$f[7] : null,
                            'nexthop' => filter_var($f[6], FILTER_VALIDATE_IP) !== false ? $f[6] : null, 'flags' => []];
        }
        return array_map(fn($p, $e) => ['prefix' => (string)$p, 'entries' => $e], array_keys($by), $by);
    },
    // as;address;state;uptime;received;accepted;active
    'parse_summary' => function (string $out) use ($fields): ?array {
        if (!str_starts_with($out, 'PEERS')) {
            return null;
        }
        $rows = [];
        foreach ($fields($out) as $f) {
            if (count($f) !== 7 || @inet_pton($f[1]) === false) {
                continue;
            }
            $rows[] = ['as' => (int)$f[0], 'addr' => (string)inet_ntop(inet_pton($f[1])), 'af' => str_contains($f[1], ':') ? 6 : 4,
                       'state' => $f[2] === 'up' ? 'Established' : 'Idle', 'up' => $f[3], 'received' => $f[4], 'accepted' => $f[5], 'active' => $f[6]];
        }
        return $rows;
    },
    // prefix;best|alt;valid|invalid|unknown;aspath
    'parse_paths'   => function (string $out) use ($fields): array {
        $rows = [];
        foreach ($fields($out) as $f) {
            if (count($f) === 4 && preg_match('~^[0-9a-f.:]+/[0-9]{1,3}$~D', $f[0])) {
                $rows[] = ['table' => '', 'prefix' => $f[0], 'active' => $f[1] === 'best',
                           'v' => ['valid' => 'V', 'invalid' => 'I', 'unknown' => 'N'][$f[2]] ?? '?', 'proto' => 'B', 'aspath' => $f[3]];
            }
        }
        return $rows;
    },
    // hop;address|*;loss;sent;last;avg;best;worst;stdev
    'mtr_addresses' => fn(string $out): array => array_map(fn($f) => $f[1], array_filter($fields($out), fn($f) => count($f) === 9)),
    'mtr_lookup'    => fn(array $hops): ?string => null,
    'parse_mtr'     => function (string $report) use ($fields): array {
        $hops = [];
        foreach ($fields($report) as $f) {
            if (count($f) === 9 && ctype_digit($f[0])) {
                $hops[] = ['n' => (int)$f[0], 'host' => $f[1] === '*' ? null : $f[1], 'loss' => (float)$f[2], 'sent' => (int)$f[3],
                           'last' => $f[4], 'avg' => $f[5], 'best' => $f[6], 'worst' => $f[7], 'stdev' => $f[8]];
            }
        }
        return $hops;
    },
    'trace_enrich'  => fn(string $escaped, callable $asn): string => (string)preg_replace_callback(
        '/\(as([0-9]{1,10})\)/', fn($m) => '(' . $asn((int)$m[1]) . ')', $escaped),
];
check(lg_driver_load('prova', $prova) === $prova, 'driver di prova registrato');
$router = ['host' => 'core-1', 'place' => 'Somewhere', 'driver' => 'prova'];
check(lg_driver($router)['name'] === 'Prova OS' && lg_driver()['name'] === 'Junos', 'ogni router ha il suo driver');
check(lg_driver_supports('mtr', $router) && !lg_driver_supports('aspath', $router), 'driver di prova: mtr sì, regex no');
check(lg_remote_command('route', 'display bgp route 8.8.8.8', $router) === 'display bgp route 8.8.8.8 format csv', 'driver di prova: forma per il router');

$res = fn(string $out, array $more = []) => ['t' => 1700000000, 'out' => $out, 'cached' => false] + $more;
$v4 = lg_parse_target('8.8.8.8', true);

$b = lg_render_summary(['type' => 'summary', 'router' => $router, 'res' => $res(
    "PEERS\n15169;8.8.8.8;up;3d 02:00;1200;1100;900\n15169;2001:4860::1;down;00:05;0;0;0\n64512;10.0.0.1;up;1d;5;5;5\n59715;192.0.2.9;up;1d;1;1;1\n")]);
check(substr_count($b, '<tr><td>') === 2, 'summary di prova: due sessioni esterne, AS privato e iBGP sconosciuto esclusi');
check(str_contains($b, '<span class="ok">Established</span>') && str_contains($b, '<span class="muted">Idle</span>'), 'summary di prova: stati');
check(str_contains($b, '>1,200<') && str_contains($b, '>1,100<') && str_contains($b, '>900<'), 'summary di prova: prefissi');
check(!str_contains($b, '8.8.8.8') && !str_contains($b, '2001:4860::1') && !str_contains($b, '10.0.0.1'), 'summary di prova: nessun indirizzo dei vicini');
$b = lg_render_summary(['type' => 'summary', 'router' => $router, 'res' => $res('% Denied: display bgp peers')]);
check(str_contains($b, 'The router refused the query.'), 'summary di prova: rifiuto riconosciuto dal driver');
$b = lg_render_summary(['type' => 'summary', 'router' => $router, 'res' => $res('error: syntax error')]);
check(str_contains($b, 'Unreadable answer from the router.'), 'summary di prova: il rifiuto di Junos qui è solo una risposta illeggibile');

$routes = "ROUTES\n8.8.8.0/24;best;BGP;6762 15169 I;100;10;89.221.32.156;6762;6762:30 6762:13900\n8.8.8.0/24;alt;BGP;12874 15169 I;90;;81.208.50.93;12874;\n";
$b = lg_render_route(['type' => 'detail', 'router' => $router, 'target' => $v4, 'res' => $res($routes)], 'detail');
check(str_contains($b, '<code>8.8.8.0/24</code> <span class="muted">2 paths</span>'), 'route di prova: un prefisso, due percorsi');
check(str_contains($b, '<code>89.221.32.156</code>') && str_contains($b, '<code>6762:13900</code>'), 'route di prova: next hop esterno e community');
check(substr_count($b, '<span class="ok">active</span>') === 1 && substr_count($b, '<span class="muted">inactive</span>') === 1, 'route di prova: attivo e non attivo');
$b = lg_render_route(['type' => 'detail', 'router' => $router, 'target' => $v4, 'res' => $res("ROUTES\n")], 'detail');
check(str_contains($b, 'No route to <strong>8.8.8.8</strong> in table ipv4 unicast.'), 'route di prova: nome della tabella dal driver');
$b = lg_render_route(['type' => 'detail', 'router' => $router, 'target' => $v4, 'res' => $res('{"route-information":[{}]}')], 'detail');
check(str_contains($b, 'Unreadable answer from the router.'), 'route di prova: il JSON di Junos qui non è una risposta valida');

$b = lg_render_aspath_result(['type' => 'asn', 'router' => $router, 'target' => ['kind' => 'asn', 'asn' => 15169],
    'res' => $res("8.8.8.0/24;best;valid;6762 15169 I\n8.8.4.0/24;alt;invalid;12874 15169 I\n2001:4860::/32;best;unknown;6762 15169 I\n")]);
check(str_contains($b, '3 matching paths for 3 prefixes'), 'percorsi di prova: conteggio');
check(str_contains($b, '<td>valid</td>') && str_contains($b, '<td>invalid</td>') && str_contains($b, '<td>unknown</td>'), 'percorsi di prova: stato RPKI del router');

$mtr = "1;192.0.2.1;0.0;10;1.0;1.1;0.9;1.5;0.2\n2;*;100.0;10;0;0;0;0;0\n3;8.8.8.8;10.0;10;9.0;9.1;8.9;9.5;0.2\n";
check(array_column(lg_mtr_hops($mtr, $router), 'ip') === ['8.8.8.8'], 'mtr di prova: solo i salti pubblici, ricontrollati dal codice comune');
check(lg_mtr_lookup_command(lg_mtr_hops($mtr, $router), $router) === null, 'mtr di prova: nessuna ricerca degli AS');
$b = lg_render_mtr(['type' => 'mtr', 'router' => $router, 'target' => $v4, 'res' => $res($mtr)]);
check(substr_count($b, '<tr><td class="num">') === 3 && str_contains($b, '<span class="muted">no reply</span>') && str_contains($b, '<strong>10%</strong>'), 'mtr di prova: tre salti, uno muto, perdita');
$b = lg_render_mtr(['type' => 'mtr', 'router' => $router, 'target' => $v4, 'res' => $res(file_get_contents(__DIR__ . '/../fixtures/mtr4.txt'))]);
check(str_contains($b, '<pre') && !str_contains($b, '<table'), 'mtr di prova: il report di Junos resta testo');

$b = lg_render_text(['type' => 'trace', 'router' => $router, 'target' => $v4, 'res' => $res("1 8.8.8.8 (as15169) 1 ms\n2 <b>x</b> [AS 15169]\n")]);
check(str_contains($b, 'AS15169') && str_contains($b, '&lt;b&gt;x&lt;/b&gt; [AS 15169]'), 'traceroute di prova: AS dal formato del driver, il resto resta testo');

// --- 5. tipi che il sistema non conosce e comandi non ammessi: fermati prima del router
$called = 0;
$fake = function (string $rid, string $rtype, string $arg) use (&$called) {
    $called++;
    return ['exit' => 0, 'out' => '', 'err' => '', 'timedout' => false, 'truncated' => false];
};
$run = function (array $argv): array {
    ob_start();
    $rc = lg_runner_main($argv);
    return [$rc, json_decode((string)ob_get_clean(), true)];
};
$real = lg_driver_load('junos');
lg_driver_load('junos', ['types' => ['summary', 'route']] + $real);
$r = lg_handle(['r' => 'sbt', 't' => 'mtr', 'q' => '8.8.8.8', 'v' => '4'], $fake);
check(($r['error'] ?? '') === LG_UNSUPPORTED_MSG && ($r['status'] ?? 0) === 400 && $called === 0, 'tipo non disponibile: errore senza chiamare il router');
$page = lg_page(['r' => 'sbt', 't' => 'mtr', 'q' => '8.8.8.8', 'v' => '4'], $r);
check(str_contains($page, h(LG_UNSUPPORTED_MSG)), 'tipo non disponibile: messaggio nella pagina');
$r = lg_handle(['r' => 'sbt', 't' => 'detail', 'q' => '8.8.8.8', 'v' => '4'], $fake);
check(!isset($r['error']) && $called === 1, 'tipo disponibile: eseguito');
$r = lg_handle(['r' => 'sbt', 't' => 'rpki', 'q' => '8.8.8.0/24 AS15169', 'v' => '4'], $fake);
check(!isset($r['error']) && $called === 1, 'rpki non dipende dal driver');
[$rc, $j] = $run(['x', 'sbt', 'mtr', '8.8.8.8']);
check($rc === 2 && ($j['error'] ?? '') === LG_UNSUPPORTED_MSG && ($j['status'] ?? 0) === 400, 'runner: tipo non disponibile rifiutato');

foreach (["x\nrequest system reboot", "x\x00", ''] as $evil) {
    lg_driver_load('junos', ['wire' => fn(string $rtype, string $cmd): string => $evil] + $real);
    [$rc, $j] = $run(['x', 'sbt', 'route', '8.8.8.8']);
    check($rc === 2 && ($j['error'] ?? '') === 'Internal error.' && ($j['status'] ?? 0) === 500, 'runner: comando non ammesso fermato (' . json_encode($evil) . ')');
}
lg_driver_load('junos', $real);
check(lg_driver() === $real && lg_command('ping', $v4) === 'ping 8.8.8.8 count 5 wait 1', 'driver Junos al suo posto');

echo "$n controlli, $fail falliti.\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
