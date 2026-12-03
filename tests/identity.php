<?php
// Il looking glass con un'altra rete: nessun nome della rete dei fixture deve restare nel codice.
//
//   php tests/identity.php
//
// Prende la configurazione dei test e ne cambia l'identità (numero di AS, operatore, router, indirizzi, logo,
// sezioni dell'operatore), poi produce le pagine che non contengono dati dei router (pagina iniziale, guida,
// errori, rifiuti, metadati) e vi cerca i nomi della rete dei fixture. Le pagine dei risultati non si
// guardano: lì i numeri di AS vengono dalle risposte dei router. Senza router e senza rete.
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/lgid-' . bin2hex(random_bytes(4));
mkdir($tmp . '/var', 0700, true);
putenv('LG_BASE=' . $tmp);
require __DIR__ . '/../app/lg.php';
date_default_timezone_set('UTC');
ini_set('error_log', '/dev/null');
$fixture = require __DIR__ . '/config.php';
lg_cfg($fixture);
@mkdir($tmp . '/public_html/flags', 0755, true);
copy(__DIR__ . '/../public_html/flags/it.svg', $tmp . '/public_html/flags/it.svg');
lg_enrich([
    'asinfo'  => fn(int $a) => [59715 => ['name' => 'FIXTURE-AS', 'cc' => 'IT']][$a] ?? null,
    'aspa'    => fn(int $a) => false,
    'comm'    => fn(string $c) => null,
    'roa'     => fn(string $p, int $o) => ['state' => 'not-found', 'matched' => [], 'unmatched_as' => [], 'unmatched_length' => []],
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

$fix = __DIR__ . '/../fixtures';
$run = fn(string $file) => fn() => ['exit' => 0, 'out' => file_get_contents("$fix/$file"), 'err' => '', 'timedout' => false, 'truncated' => false];
$never = fn() => throw new RuntimeException('il runner non va chiamato');

// --- prima, con la rete dei fixture: ciò che dopo deve cambiare c'è davvero
$sum = lg_render_summary(lg_handle(['r' => 'sbt', 't' => 'summary', 'q' => ''], $run('bgp-summary.json')));
check(str_contains($sum, 'iBGP with ') && str_contains($sum, 'Team Cymru'), 'rete dei fixture: summary con iBGP ed etichette');
check(str_contains(lg_render_aspath('I'), '<span class="n">59715</span>'), 'rete dei fixture: un percorso vuoto è della rete');
check(lg_comm_describe('59715:100', ['comms' => []]) === 'AS59715 internal community.', 'rete dei fixture: community propria');
check(lg_feed_label('59715:60') === 'added by the AS59715 NOC', 'rete dei fixture: voce inserita a mano');

// --- un'altra rete
$about = $tmp . '/about.php';
file_put_contents($about, "<?php\nreturn static fn(array \$c): array => ['accessibility' => '<p>Accessibility of the example network.</p>',\n"
    . "    'privacy' => '<p>Privacy of the example network: ' . h(\$c['contact']) . '.</p>'];\n");
$other = [
    'asn' => 64500, 'operator' => 'Example Net', 'home_url' => 'https://example.net/', 'timezone' => 'UTC', 'texts' => [],
    'logo' => ['src' => '/logo.png', 'width' => 40, 'height' => 30, 'file_width' => 80, 'file_height' => 60],
    'operator_logo' => ['src' => ''],   // qui il logo dell'intestazione è quello dell'operatore; più sotto le varianti
    'credits' => [],                    // nessun riconoscimento; più sotto le varianti
    'about_file' => $about,
    'routers' => [
        'north' => ['host' => 'rt-north', 'place' => 'Northtown', 'lon' => 1.0, 'lat' => 2.0],
        'south' => ['host' => 'rt-south', 'place' => 'Southport', 'lon' => 3.0, 'lat' => 4.0],
    ],
    'public_url' => 'https://lg.example.net/', 'project_url' => 'https://git.example.net/lg', 'contact' => 'noc@example.net',
    'author' => 'Example Author', 'http_ua' => 'example-lg/1.0', 'rpki_api' => 'https://rpki.example.net',
    'feeds' => [60 => 'MANUAL'], 'manual_feed' => 60, 'feeds_disabled' => [], 'feed_sources' => [], 'blackhole_community' => '',
    'summary_ibgp_peers' => [], 'summary_show_asn' => [], 'summary_labels' => [],
] + $fixture;
lg_cfg($other);
$_SERVER['REMOTE_ADDR'] = '192.0.2.7';

$home = ['r' => 'north', 't' => 'route', 'q' => ''];
$pages = [
    'pagina iniziale' => lg_page($home, null),
    'guida aperta su privacy' => lg_page($home, null, ['about' => 'privacy']),
    'guida aperta su accessibility' => lg_page($home, null, ['about' => 'accessibility']),
    'risultato salvato mancante' => lg_page($home, null, ['missing' => true]),
    'rifiuto ai robot' => lg_page($home, ['error' => LG_ROBOT_MSG, 'status' => 403, 'type' => 'route']),
    'rifiuto alle AI' => lg_ai_message(),
    'descrizione' => lg_description(),
];
foreach (['detail', 'aspath', 'asn', 'ping', 'trace', 'mtr', 'rpki'] as $t) {
    foreach (['north', 'south'] as $rid) {
        $req = ['r' => $rid, 't' => $t, 'q' => '10.0.0.1 x', 'v' => '4'];
        $r = lg_handle($req, $never);
        check(isset($r['error']), "errore atteso per $t su $rid");
        $pages["errore $t su $rid"] = lg_page($req, $r);
    }
}
// nomi della rete dei fixture e di chi la gestisce: nessuno deve comparire
$names = ['59715', 'sbtap', 'san benedetto', 'ascoli', 'edge-01', 'cymru', 'as112', 'prado', 'europe/rome', 'logo-test', 'tronto'];
foreach ($pages as $what => $html) {
    $found = array_values(array_filter($names, fn(string $w) => stripos($html, $w) !== false));
    check($found === [], "$what: restano nomi della rete dei fixture (" . implode(', ', $found) . ')');
}

// l'identità nuova è al suo posto
$p = $pages['pagina iniziale'];
check(str_contains($p, '<title>Looking glass AS64500</title>') && str_contains($p, 'Looking glass <span class="brand">AS64500</span>')
    && str_contains($p, '<p>BGP routes, ping and traceroute from the AS64500 border routers.</p>'), 'altra rete: titolo e intestazione');
check(str_contains($p, '<a class="logo" href="https://example.net/" title="Example Net – AS64500"><img src="/logo.png" alt="Example Net – AS64500" width="40" height="30"></a>'),
    'altra rete: logo, con le sue misure e il collegamento al sito dell\'operatore');
check(str_contains($p, '<meta property="og:image" content="https://lg.example.net/logo.png">') && str_contains($p, '<meta property="og:image:width" content="80">')
    && str_contains($p, '<meta property="og:image:height" content="60">') && str_contains($p, '<meta property="og:site_name" content="Looking glass AS64500">')
    && str_contains($p, '<meta name="description" content="Public looking glass of AS64500 (Example Net): BGP routes, RPKI validation, ping, traceroute and mtr from the AS64500 border routers.">')
    && str_contains($p, '<meta name="author" content="Example Author">'), 'altra rete: metadati');
preg_match_all('~<td class="ex">.*?</td>~s', $p, $m);
$ex = implode('', $m[0]);
check(substr_count($ex, 'href="/?r=north&amp;') === 15 && substr_count($ex, 'href="/?r=south&amp;') === 1 && !preg_match('~href="/\?r=(?!north&|south&)~', $p),
    'altra rete: gli esempi della guida usano i suoi router, il primo e una volta il secondo');
check(str_contains($p, 'Northtown') && str_contains($p, 'Southport') && str_contains($p, 'rt-north'), 'altra rete: i router nel modulo');
check(str_contains($p, 'href="mailto:noc@example.net"') && str_contains($p, '<a href="https://git.example.net/lg" target="_blank" rel="noopener">Contribute<'), 'altra rete: contatto e progetto');
check(!str_contains($p, 'reach the Internet through different upstreams') && !str_contains($p, '<strong>Blackhole</strong>'), 'altra rete: senza frase sui router e senza blackhole, la guida non ne parla');
check(str_contains($p, 'BGP sessions with external neighbors (public AS numbers): neighbor AS,'), 'altra rete: senza frase dell\'operatore, la guida descrive bgp summary in generale');
check(str_contains($p, '<h3 id="accessibility">Accessibility</h3><p>Accessibility of the example network.</p><h3 id="privacy">Privacy</h3><p>Privacy of the example network: noc@example.net.</p>'),
    'altra rete: le sezioni dell\'operatore vengono dal suo file');
check(str_contains($pages['rifiuto alle AI'], 'please write to noc@example.net'), 'altra rete: contatto nel rifiuto alle AI');

// la logica segue il numero di AS, non un numero scritto nel codice
check(str_contains(lg_render_aspath('I'), '<span class="n">64500</span>'), 'altra rete: un percorso vuoto è della rete');
check(lg_comm_describe('64500:100', ['comms' => []]) === 'AS64500 internal community.' && lg_comm_describe('59715:100', ['comms' => []]) !== 'AS64500 internal community.'
    && !str_contains(lg_comm_describe('59715:100', ['comms' => []]), 'internal'), 'altra rete: solo le sue community sono interne');
check(lg_feed_label('64500:60') === 'added by the AS64500 NOC' && lg_feed_label('59715:60') === null, 'altra rete: voce inserita a mano');
$sum = lg_render_summary(lg_handle(['r' => 'north', 't' => 'summary', 'q' => ''], $run('bgp-summary.json')));
check(!str_contains($sum, 'iBGP with ') && !str_contains($sum, 'Team Cymru') && str_contains($sum, '<span class="n">59715</span>')
    && str_contains($sum, 'External BGP sessions with public AS numbers. Internal sessions and neighbor addresses are not shown.'),
    'altra rete: nella stessa risposta AS59715 è un vicino come gli altri, e la nota è quella generica');
// gli indirizzi dei vicini interni valgono solo per le sessioni con il proprio AS: qui quelle sessioni sono di un altro
lg_cfg(['summary_ibgp_peers' => $fixture['summary_ibgp_peers']] + $other);
$sum = lg_render_summary(lg_handle(['r' => 'south', 't' => 'summary', 'q' => ''], $run('bgp-summary.json')));
check(!str_contains($sum, 'iBGP with ') && str_contains($sum, '<span class="n">59715</span>'), 'altra rete: una sessione con un altro AS non diventa iBGP per il suo indirizzo');
lg_cfg($other);
check(lg_display_command('rpki', ['prefix' => '192.0.2.0/24', 'asn' => 64501]) === 'rpki check 192.0.2.0/24 AS64501 (AS64500 RPKI validator)', 'altra rete: riga di comando di rpki check');

// --- varianti della configurazione
$with = function (array $more) use ($other, $home): string {
    lg_cfg($more + $other);
    return lg_page($home, null);
};
$p = $with(['operator' => '']);
check(str_contains($p, 'alt="AS64500"') && str_contains($p, 'content="Public looking glass of AS64500: BGP routes,') && !str_contains($p, ' – AS64500'), 'senza nome dell\'operatore: resta il numero di AS');
$p = $with(['home_url' => '']);
check(str_contains($p, '<header><span class="logo"><img src="/logo.png"') && !str_contains($p, 'href="https://example.net/"'), 'senza sito dell\'operatore: logo senza collegamento');
foreach (['senza logo' => ['src' => ''], 'logo fuori dal sito' => ['src' => 'https://example.org/x.png'], 'logo con altro' => ['src' => '/logo.png" onload="x'], 'logo non elenco' => '/logo.png'] as $what => $logo) {
    $p = $with(['logo' => $logo]);
    check(str_contains($p, '<header><div><h1>') && !str_contains($p, 'og:image') && !str_contains($p, 'onload'), "$what: nessun logo nell'intestazione né nelle anteprime");
}
// logo dell'operatore a piè di pagina: l'intestazione mostra allora il logo del looking glass
$opl = ['src' => '/op.png', 'width' => 28, 'height' => 20, 'file_width' => 56, 'file_height' => 40];
$p = $with(['operator_logo' => $opl]);
check(str_contains($p, '<header><a class="logo" href="/" tabindex="-1" aria-hidden="true"><img src="/logo.png" alt="" width="40" height="30"></a><div><h1>'),
    'con il logo dell\'operatore a piè di pagina: quello dell\'intestazione porta alla pagina vuota e non ha testo');
check(str_contains($p, '<footer><p class="oplogo small"><a href="https://example.net/"><img src="/op.png" alt="" width="28" height="20"><span>Example Net – AS64500</span></a></p>')
    && substr_count($p, 'href="https://example.net/"') === 1, 'logo dell\'operatore a piè di pagina: misure, nome e collegamento al sito');
check(str_contains($p, '<meta property="og:image" content="https://lg.example.net/logo.png">') && str_contains($p, '<meta property="og:image:alt" content="Looking glass AS64500">'),
    'con il logo dell\'operatore a piè di pagina: l\'immagine delle anteprime resta quella dell\'intestazione, con il nome del looking glass');
$p = $with(['operator_logo' => ['src' => '/op.png']]);
check(str_contains($p, '<img src="/op.png" alt="" width="32" height="32">'), 'logo dell\'operatore senza misure: 32 per 32');
$p = $with(['operator_logo' => $opl, 'home_url' => '']);
check(str_contains($p, '<footer><p class="oplogo small"><span class="op"><img src="/op.png" alt="" width="28" height="20"><span>Example Net – AS64500</span></span></p>')
    && !str_contains($p, 'href="https://example.net/"'), 'logo dell\'operatore senza sito: immagine e nome senza collegamento');
$p = $with(['operator_logo' => $opl, 'operator' => '']);
check(str_contains($p, '<img src="/op.png" alt="" width="28" height="20"><span>AS64500</span>'), 'logo dell\'operatore senza nome: resta il numero di AS');
$p = $with(['operator_logo' => $opl, 'logo' => ['src' => '']]);
check(str_contains($p, '<header><div><h1>') && str_contains($p, '<p class="oplogo small"><a href="https://example.net/">') && !str_contains($p, 'og:image'),
    'solo il logo dell\'operatore: a piè di pagina c\'è, nell\'intestazione e nelle anteprime niente');
$none = $with([]);
foreach (['senza' => ['src' => ''], 'fuori dal sito' => ['src' => 'https://example.org/x.png'], 'con altro' => ['src' => '/op.png" onload="x'], 'non elenco' => '/op.png', 'in una cartella' => ['src' => '/a/op.png']] as $what => $bad) {
    check($with(['operator_logo' => $bad]) === $none, "logo dell'operatore $what: la pagina è quella senza, con il logo dell'intestazione che vale per l'operatore");
}
$unset = $other;
unset($unset['operator_logo']);
lg_cfg($unset);
check(lg_page($home, null) === $none, 'configurazione senza la chiave operator_logo (com\'era fino alla 1.3.1): la pagina è la stessa di prima');
// --- riconoscimenti a piè di pagina
$cl = fn(array $more = []): array => $more + ['src' => '/c.png', 'width' => 50, 'height' => 28, 'name' => 'Example Registry', 'url' => 'https://registry.example.org/about'];
$p = $with(['credits' => [['label' => 'Member of', 'logos' => [$cl()]], ['label' => 'Built with', 'logos' => [$cl(['name' => 'One', 'text' => true]), $cl(['name' => 'Two']), $cl(['name' => 'Three'])]]]]);
check(str_contains($p, '<ul class="credits small muted" aria-label="Credits"><li>Member of <a href="https://registry.example.org/about" target="_blank" rel="noopener">'
    . '<img class="chip" src="/c.png" alt="Example Registry" width="50" height="28"><span class="sr"> (opens in a new tab)</span></a></li><li>Built with <a '),
    'riconoscimenti: un gruppo con un logo, con nome, misure e collegamento');
check(substr_count($p, '<img src="/c.png" alt="" width="50" height="28"><span class="nm">One</span>') === 1 && substr_count($p, '</a>, <a href=') === 1
    && substr_count($p, '</a> and <a href=') === 1 && str_contains($p, 'alt="Three"'), 'riconoscimenti: tre loghi in un gruppo, il primo con il nome scritto accanto');
$p = $with(['credits' => [['logos' => [$cl()]], ['label' => '', 'logos' => [$cl(['src' => '/d.png'])]]]]);
check(str_contains($p, '<li><a href="https://registry.example.org/about"') && substr_count($p, '<li><a href=') === 2, 'riconoscimenti: un gruppo senza etichetta');
$p = $with(['credits' => [['label' => 'By', 'logos' => [$cl(['src' => '/c.png', 'width' => null, 'height' => null])]]]]);
check(str_contains($p, '<img class="chip" src="/c.png" alt="Example Registry" width="28" height="28">'), 'riconoscimenti: logo senza misure, 28 per 28');
$p = $with(['credits' => [['label' => 'A <b>&', 'logos' => [$cl(['name' => 'N "x" <script>alert(1)</script>'])]]]]);
check(str_contains($p, '<li>A &lt;b&gt;&amp; <a href=') && str_contains($p, 'alt="N &quot;x&quot; &lt;script&gt;alert(1)&lt;/script&gt;"') && !str_contains($p, '<script>alert'),
    'riconoscimenti: etichetta e nome passano da h()');
$badLogos = ['senza nome' => $cl(['name' => '']), 'nome non testo' => $cl(['name' => ['x']]), 'nome troppo lungo' => $cl(['name' => str_repeat('n', 61)]),
    'immagine fuori dal sito' => $cl(['src' => 'https://example.org/x.png']), 'immagine in una cartella' => $cl(['src' => '/a/c.png']),
    'immagine con altro' => $cl(['src' => '/c.png" onload="x']), 'indirizzo http' => $cl(['url' => 'http://registry.example.org/']),
    'indirizzo javascript' => $cl(['url' => 'javascript:alert(1)']), 'indirizzo con altro' => $cl(['url' => 'https://registry.example.org/" onclick="x']),
    'senza indirizzo' => $cl(['url' => '']), 'non elenco' => '/c.png'];
foreach ($badLogos as $what => $bad) {
    check($with(['credits' => [['label' => 'Member of', 'logos' => [$bad]]]]) === $none, "riconoscimenti, logo $what: saltato, e il gruppo rimasto vuoto con lui");
    $p = $with(['credits' => [['label' => 'Member of', 'logos' => [$bad, $cl(['name' => 'Good'])]]]]);
    check(substr_count($p, '<li>') - substr_count($none, '<li>') === 1 && str_contains($p, '<li>Member of <a href="https://registry.example.org/about" target="_blank" rel="noopener"><img class="chip" src="/c.png" alt="Good"'),
        "riconoscimenti, logo $what: saltato, quello valido accanto resta");
}
foreach (['elenco vuoto' => [], 'non elenco' => 'x', 'gruppo non elenco' => ['x'], 'gruppo senza loghi' => [['label' => 'Member of']], 'loghi non elenco' => [['label' => 'Member of', 'logos' => 'x']],
          'etichetta troppo lunga' => [['label' => str_repeat('e', 61), 'logos' => [$cl()]]]] as $what => $bad) {
    check($with(['credits' => $bad]) === $none, "riconoscimenti, $what: la riga non c'è");
}
$unset = $other;
unset($unset['credits']);
lg_cfg($unset);
check(lg_page($home, null) === $none, 'configurazione senza la chiave credits (com\'era fino alla 1.4.0): la pagina è la stessa di prima');
// --- router: quanti se ne vogliono, con le chiavi che si vogliono
$p = $with(['routers' => ['only' => ['host' => 'rt-only', 'place' => 'Onlytown']]] );
check(substr_count($p, 'href="/?r=only&amp;') === 16 && !str_contains($p, 'r=north'), 'un solo router: tutti gli esempi sono suoi');
check(substr_count($p, 'name="r"') === 1 && str_contains($p, 'from the AS64500 border router.</p>') && str_contains($p, 'mtr from the AS64500 border router.">')
    && !str_contains($p, 'border routers'), 'un solo router: una scelta sola e frasi al singolare');
// senza source4 il router sceglie l'origine; senza coordinate non c'è la mappa
$t4 = lg_parse_for('ping', '8.8.8.8', false);
$cmds = implode(' | ', array_merge(lg_router_commands('ping', $t4, 'only'), lg_router_commands('trace', $t4, 'only'), lg_router_commands('mtr', $t4, 'only')));
check(!str_contains($cmds, 'source') && str_contains($cmds, 'ping 8.8.8.8'), 'router senza source4: ping e traceroute senza origine fissa');
$req = ['r' => 'only', 't' => 'detail', 'q' => '8.8.8.8', 'v' => '4'];
$r = lg_handle($req, $run('r4-google.json'));
$pg = lg_page($req, $r);
check(!isset($r['error']) && str_contains($pg, '<span class="n">15169</span>') && !str_contains($pg, 'world-v1.svg'), 'router senza coordinate: bgp detail risponde, senza mappa');
lg_cfg(['blackhole_community' => '64500:666', 'routers' => ['only' => ['host' => 'rt-only', 'place' => 'Onlytown']]] + $other);
check(lg_comm_describe('64500:666', ['comms' => []]) === 'AS64500 blackhole: traffic to this prefix is dropped by the AS64500 router.', 'un solo router: blackhole al singolare');
lg_cfg($other);
check(lg_comm_describe('64500:666', ['comms' => []]) !== 'AS64500 blackhole: traffic to this prefix is dropped by the AS64500 router.', 'senza blackhole configurata la community non è descritta così');
foreach ([3, 8, 20] as $count) {
    $many = [];
    for ($i = 1; $i <= $count; $i++) {
        $many["pop-$i"] = ['host' => "rt-$i", 'place' => "Place $i"] + ($i % 2 ? ['lon' => 10.0 + $i, 'lat' => 45.0] : []);
    }
    lg_cfg(['routers' => $many] + $other);
    $_GET = [];
    $p = lg_page(lg_request(), null);
    preg_match_all('~<input type="radio" id="r-([^"]+)" name="r" value="([^"]+)"( checked)?>~', $p, $m);
    check($m[2] === array_keys($many) && $m[1] === $m[2] && array_filter($m[3]) === [0 => ' checked'], "$count router: tutti nel modulo, nell'ordine della configurazione, scelto il primo");
    check(substr_count($p, 'href="/?r=pop-1&amp;') === 15 && substr_count($p, 'href="/?r=pop-2&amp;') === 1 && str_contains($p, 'border routers.</p>'), "$count router: esempi dal primo e dal secondo");
    $r = lg_handle(['r' => "pop-$count", 't' => 'summary', 'q' => ''], $run('bgp-summary.json'));
    check(!isset($r['error']) && str_contains(lg_render_summary($r), '<table'), "$count router: l'ultimo risponde");
    $_GET = ['r' => "pop-$count"];
    check(lg_request()['r'] === "pop-$count", "$count router: l'ultimo si sceglie dall'indirizzo");
}
$_GET = ['r' => 'pop-99'];
check(lg_request()['r'] === 'pop-1', 'router che non esiste nell\'indirizzo: si usa il primo');
// chiavi di sole cifre: PHP le rende intere, il looking glass le tratta come testo
lg_cfg(['routers' => ['1' => ['host' => 'rt-a', 'place' => 'Alpha'], '2' => ['host' => 'rt-b', 'place' => 'Beta', 'source4' => '198.51.100.9']]] + $other);
$_GET = [];
check(lg_request()['r'] === '1', 'chiavi di sole cifre: senza r si usa il primo');
$_GET = ['r' => '2', 't' => 'ping'];
check(lg_request()['r'] === '2', 'chiavi di sole cifre: r=2');
$p = lg_page(lg_request(), null);
check(str_contains($p, '<input type="radio" id="r-2" name="r" value="2" checked>') && substr_count($p, 'href="/?r=1&amp;') === 15 && substr_count($p, 'href="/?r=2&amp;') === 1, 'chiavi di sole cifre: modulo ed esempi');
check(lg_router_commands('ping', $t4, '2') === ['ping 8.8.8.8 count 5 wait 1 source 198.51.100.9'], 'chiavi di sole cifre: il comando usa l\'origine del suo router');
$r = lg_handle(['r' => '2', 't' => 'summary', 'q' => ''], $run('bgp-summary.json'));
check(!isset($r['error']), 'chiavi di sole cifre: la domanda risponde');
ob_start();
lg_main();
$p = (string)ob_get_clean();
check(str_contains($p, 'value="2" checked') && str_contains($p, '<option value="ping" selected'), 'chiavi di sole cifre: la pagina vera');
// un router tolto dalla configurazione: i suoi risultati salvati si aprono ancora
lg_cfg(['routers' => ['a' => ['host' => 'rt-a', 'place' => 'Alpha'], 'b' => ['host' => 'rt-b', 'place' => 'Beta']]] + $other);
$sid = lg_snap_save(['r' => 'b', 't' => 'summary', 'q' => '', 'v' => '4'], time(), '<p>answer of router b</p>');
$_GET = ['id' => (string)$sid];
ob_start();
lg_main();
$p = (string)ob_get_clean();
check(str_contains($p, 'answer of router b') && str_contains($p, 'from rt-b (Beta)'), 'risultato salvato: dice da quale router');
lg_cfg(['routers' => ['a' => ['host' => 'rt-a', 'place' => 'Alpha']]] + $other);
ob_start();
lg_main();
$p = (string)ob_get_clean();
check(http_response_code() !== 404 && str_contains($p, 'answer of router b') && str_contains($p, 'from AS64500') && str_contains($p, 'value="a" checked'), 'router tolto: il suo risultato salvato si apre ancora');
$_GET = [];
lg_cfg($other);
$p = $with(['texts' => ['summary_note' => 'Sessions of <b>ours</b>.', 'guide_summary' => 'Sessions & more.', 'guide_routers' => 'North "and" south differ.']]);
check(str_contains($p, 'Sessions &amp; more.') && str_contains($p, 'North &quot;and&quot; south differ. All commands work') && !str_contains($p, '<b>ours</b>'), 'frasi dell\'operatore: testo semplice, reso innocuo');
lg_cfg(['texts' => ['summary_note' => 'Sessions of <b>ours</b>.']] + $other);
$sum = lg_render_summary(lg_handle(['r' => 'south', 't' => 'summary', 'q' => ''], $run('bgp-summary.json')));
check(str_contains($sum, '<p class="small muted">Sessions of &lt;b&gt;ours&lt;/b&gt;.</p>'), 'frase dell\'operatore sotto bgp summary: resa innocua');
$p = $with(['blackhole_community' => '64500:666']);
check(str_contains($p, '<strong>Blackhole</strong>: a red box means that AS64500 drops all traffic'), 'con una blackhole: la guida ne parla, con il suo numero di AS');
foreach (['fuso sconosciuto' => 'Mars/Olympus', 'fuso non testo' => 7, 'fuso assente' => null] as $what => $tz) {
    lg_cfg(['timezone' => $tz] + $other);
    check(lg_timezone() === 'UTC', "$what: date in UTC");
}
lg_cfg(['timezone' => 'Asia/Tokyo'] + $other);
check(lg_timezone() === 'Asia/Tokyo', 'fuso orario della configurazione');
// la pagina vera (lg_main) usa quel fuso per ogni data
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';
$_GET = [];
ob_start();
lg_main();
$p = (string)ob_get_clean();
check(date_default_timezone_get() === 'Asia/Tokyo' && str_contains($p, '<title>Looking glass AS64500</title>'), 'fuso orario della configurazione nella pagina vera');
date_default_timezone_set('UTC');
// sezioni dell'operatore: una sola, nessuna, file che non c'è
$one = $tmp . '/about-one.php';
file_put_contents($one, "<?php\nreturn static fn(array \$c): array => ['privacy' => '<p>Only privacy.</p>', 'accessibility' => '  '];\n");
$p = $with(['about_file' => $one]);
check(str_contains($p, '<h3 id="privacy">') && !str_contains($p, 'id="accessibility"') && str_contains($p, 'href="/?about=privacy#privacy"') && !str_contains($p, 'about=accessibility')
    && lg_about(['about' => 'privacy']) === 'privacy' && lg_about(['about' => 'accessibility']) === null, 'una sola sezione: l\'altra non ha né titolo né voce a piè di pagina');
foreach (['file assente' => $tmp . '/manca.php', 'nessun file' => '', 'non testo' => null] as $what => $file) {
    $p = $with(['about_file' => $file]);
    check(!str_contains($p, 'id="privacy"') && !str_contains($p, 'about=') && lg_about(['about' => 'privacy']) === null && str_contains($p, '>Contribute<'), "sezioni dell'operatore, $what: nessuna sezione e nessuna voce");
}
// senza numero di AS il looking glass non parte: nessun valore di ripiego
foreach (['assente' => null, 'testo' => '64500', 'zero' => 0, 'negativo' => -1, 'troppo grande' => 4294967296] as $what => $asn) {
    lg_cfg(['asn' => $asn] + $other);
    $thrown = false;
    try {
        lg_page($home, null);
    } catch (RuntimeException) {
        $thrown = true;
    }
    check($thrown, "numero di AS $what: errore, non un valore di ripiego");
}

exec('rm -rf ' . escapeshellarg($tmp));
echo "$n controlli, $fail falliti.\n";
exit($fail === 0 ? 0 : 1);
