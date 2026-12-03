<?php
// Comandi del looking glass: tipi, convalida dell'input e presentazione.
// I comandi per il router e la lettura delle sue risposte stanno nel driver (app/driver.php).
//
// Regole (valgono anche nel runner, che rifà la stessa convalida):
// - il router riceve solo comandi costruiti qui; nessun testo dell'utente arriva al router se
//   non dopo una convalida stretta (indirizzo canonico, ASN numerico, regex con un alfabeto
//   chiuso senza virgolette, barre rovesciate né punti e virgola);
// - i nomi host si risolvono solo nella pagina: al runner arriva sempre un indirizzo pubblico;
// - bgp summary mostra solo sessioni eBGP con AS pubblici, senza indirizzi dei peer;
// - le ricerche per regex/ASN scorrono tutta la tabella (circa 3,5 s per tabella sui nostri router):
//   output limitato, limite per visitatore più stretto.
declare(strict_types=1);

const LG_TYPES = [
    'summary' => 'bgp summary',
    'detail'  => 'bgp detail route IP_ADDRESS',
    'aspath'  => 'bgp route as-path-regex AS_PATH_REGEX',
    'asn'     => 'bgp route as-path-number ASN',
    'ping'    => 'ping IP_ADDRESS|HOSTNAME',
    'trace'   => 'udp traceroute IP_ADDRESS|HOSTNAME',
    'mtr'     => 'icmp traceroute (mtr) IP_ADDRESS|HOSTNAME',
    'rpki'    => 'rpki check PREFIX AS',
];

/** Per ogni comando: descrizione dell'argomento ed esempi nel campo (cambiano con il menu, via lg.js). */
const LG_ARG_HELP = [
    'summary' => ['none', 'no argument needed'],
    'detail'  => ['IPv4 or IPv6 address, or a prefix', 'e.g. 192.0.2.1, 2001:db8::1 or 2001:db8::/32'],
    'aspath'  => ['AS path regular expression', 'e.g. ^64496 64499$ or .* 64499$'],   // testo del driver: lg_arg_help()
    'asn'     => ['AS number', 'e.g. AS64496'],
    'ping'    => ['IP address or host name', 'e.g. 192.0.2.1, 2001:db8::1 or example.net'],
    'trace'   => ['IP address or host name', 'e.g. 198.51.100.1, 2001:db8::1 or example.net'],
    'mtr'     => ['IP address or host name', 'e.g. 198.51.100.1, 2001:db8::1 or example.net'],
    'rpki'    => ['prefix and origin AS', 'e.g. 192.0.2.0/24 AS64496'],
];

/** Comandi che accettano un nome host (e quindi la scelta IPv4/IPv6). */
const LG_HOST_TYPES = ['ping', 'trace', 'mtr'];

/** Vecchi tipi tolti dal menu (2026-12-01): i link esistenti portano alla vista detail. */
const LG_TYPE_ALIASES = ['route' => 'detail', 'terse' => 'detail'];

/** Tipo di interrogazione al router (route/terse/detail condividono comando e cache). rpki non usa il router. */
const LG_ROUTER_TYPE = [
    'summary' => 'summary', 'route' => 'route', 'terse' => 'route', 'detail' => 'route',
    'aspath' => 'aspath', 'asn' => 'asn', 'ping' => 'ping', 'trace' => 'trace', 'mtr' => 'mtr',
];

const LG_AS_PATH_MAX_ROWS = 300;

// ---------------------------------------------------------------- input

function lg_parse_aspath_regex(string $raw): array|string
{
    $re = trim((string)preg_replace('/\s+/', ' ', $raw));
    if ($re === '') {
        return 'Please enter an AS path regular expression, e.g. ^64496 64499$';
    }
    if (strlen($re) > 64) {
        return 'Regular expression too long (64 characters at most).';
    }
    if (!preg_match('/^[0-9 ^$.*+?()\[\]|\-]+$/D', $re)) {
        return 'Only digits, spaces and ^ $ . * + ? ( ) [ ] | - are allowed in the regular expression.';
    }
    if (!preg_match('/[0-9]/', $re)) {
        return 'The regular expression must contain at least one AS number.';
    }
    return ['kind' => 'regex', 're' => $re];
}

function lg_parse_asn_input(string $raw): array|string
{
    if (!preg_match('/^\s*(?:AS)?([0-9]{1,10})\s*$/iD', $raw, $m) || (int)$m[1] < 1 || (int)$m[1] > 4294967295) {
        return 'Please enter an AS number, e.g. 64496 or AS64496.';
    }
    $asn = (int)$m[1];
    if (lg_asn_reserved($asn)) {
        // 64496-64511 e 65536-65551 sono i numeri di documentazione (RFC 5398), quelli degli esempi nel campo.
        if (($asn >= 64496 && $asn <= 64511) || ($asn >= 65536 && $asn <= 65551)) {
            return "AS$asn is reserved for documentation: it only shows the format. Enter a public AS number.";
        }
        return 'Private and reserved AS numbers are not allowed.';
    }
    return ['kind' => 'asn', 'asn' => $asn];
}

function lg_valid_hostname(string $name): bool
{
    return strlen($name) <= 253
        && (bool)preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/D', $name);
}

/**
 * Indirizzo, oppure (solo se $resolve) nome host risolto con il resolver di sistema nella
 * versione IP scelta ($ver 4 o 6): si usa il primo indirizzo pubblico di quella versione.
 */
function lg_parse_host_or_ip(string $raw, bool $resolve, int $ver = 4): array|string
{
    $t = lg_parse_target($raw, false);
    $name = strtolower(rtrim(trim($raw), '.'));
    if ($name === '') {
        return 'Please enter an IP address or a host name.';
    }
    $ipish = preg_match('~^[0-9./]+$~D', $name) || str_contains($name, ':');
    if (is_array($t) || $ipish) {
        return $t;
    }
    if (!$resolve || !lg_valid_hostname($name)) {
        return 'Invalid IP address or host name.';
    }
    [$type, $field] = $ver === 6 ? [DNS_AAAA, 'ipv6'] : [DNS_A, 'ip'];
    $ips = [];
    foreach (@dns_get_record($name, $type) ?: [] as $rec) {
        if (is_string($rec[$field] ?? null)) {
            $ips[] = $rec[$field];
        }
    }
    foreach ($ips as $ip) {
        $p = lg_parse_target($ip, false);
        if (is_array($p)) {
            return $p + ['host' => $name];
        }
    }
    return $ips ? "The host name has no IPv$ver address routable on the Internet."
        : "The host name has no IPv$ver address" . ($ver === 4 ? ' (try IPv6).' : ' (try IPv4).');
}

/** "PREFIX AS" in un ordine qualsiasi, es. "8.8.8.0/24 AS15169". */
function lg_parse_rpki_input(string $raw): array|string
{
    $parts = preg_split('/[\s,]+/', trim($raw)) ?: [];
    if (count($parts) !== 2) {
        return 'Please enter a prefix and an origin AS, e.g. 192.0.2.0/24 AS64496.';
    }
    [$p, $a] = $parts;
    if (preg_match('/^(AS)?[0-9]+$/iD', $p) && str_contains($a, '/')) {
        [$p, $a] = [$a, $p];
    }
    if (!str_contains($p, '/')) {
        return 'Please enter the prefix with its length, e.g. 192.0.2.0/24.';
    }
    $t = lg_parse_target($p, true);
    if (is_string($t)) {
        return $t;
    }
    $as = lg_parse_asn_input($a);
    if (is_string($as)) {
        return $as;
    }
    $len = $t['len'] ?? ($t['af'] === 4 ? 32 : 128);
    return ['kind' => 'rpki', 'prefix' => $t['ip'] . '/' . $len, 'asn' => $as['asn'], 'af' => $t['af']];
}

/** Convalida per tipo. Nel runner $resolve è false: niente DNS, solo indirizzi. */
function lg_parse_for(string $type, string $q, bool $resolve, int $ver = 4): array|string
{
    return match ($type) {
        'summary' => ['kind' => 'none'],
        'route', 'terse', 'detail' => lg_parse_target($q, true),
        'aspath' => lg_parse_aspath_regex($q),
        'asn' => lg_parse_asn_input($q),
        'ping', 'trace', 'mtr' => lg_parse_host_or_ip($q, $resolve, $ver),
        'rpki' => lg_parse_rpki_input($q),
        default => 'Unknown command.',
    };
}

/** Argomento passato al runner (sempre ricontrollato là). */
function lg_runner_arg(string $type, array $t): string
{
    return match (LG_ROUTER_TYPE[$type]) {
        'summary' => '-',
        'aspath' => $t['re'],
        'asn' => (string)$t['asn'],
        default => $t['len'] === null ? $t['ip'] : $t['ip'] . '/' . $t['len'],
    };
}

// ---------------------------------------------------------------- presentazione

/** bgp summary: solo eBGP con AS pubblici, niente indirizzi dei peer né sessioni interne. */
function lg_render_summary(array $r): string
{
    $router = $r['router'] ?? null;
    $peers = (lg_driver($router)['parse_summary'])($r['res']['out']);
    if ($peers === null) {
        return lg_router_refused($r['res']['out'], $router) ?? '<p class="err">Unreadable answer from the router.</p>';
    }
    $c = lg_cfg();
    $rows = [];
    foreach ($peers as $p) {
        $as = $p['as'];
        $ibgp = $as === lg_asn() ? ($c['summary_ibgp_peers'][$p['addr']] ?? null) : null;
        $label = $c['summary_labels'][$as] ?? null;
        if ($as <= 0 || ($as === lg_asn() && $ibgp === null)
            || (lg_asn_reserved($as) && $label === null)
            || ($as === 112 && !in_array(112, $c['summary_show_asn'], true))) {
            continue; // altri iBGP (server blackhole), AS privati e di documentazione senza etichetta
        }
        $rows[] = ['as' => $as, 'af' => $p['af'] === 6 ? 'IPv6' : 'IPv4', 'state' => $p['state'], 'up' => $p['up'],
                   'pfx' => [$p['active'], $p['received'], $p['accepted']], 'ibgp' => $ibgp, 'label' => $label];
    }
    usort($rows, fn($a, $b) => [$a['as'], $a['af']] <=> [$b['as'], $b['af']]);
    if (!$rows) {
        return '<p class="verdict none">No external BGP sessions to show.</p>';
    }
    $n = fn($v) => $v === null || !ctype_digit((string)$v) ? '—' : number_format((int)$v, 0, '.', ',');
    $html = '<div class="tw"><table><thead><tr><th>Neighbor AS</th><th>Family</th><th>State</th><th>Up/Down</th>'
        . '<th class="num">Received</th><th class="num">Accepted</th><th class="num">Active</th></tr></thead><tbody>';
    foreach ($rows as $x) {
        $est = $x['state'] === 'Established';
        $who = lg_render_asn($x['as'])
            . ($x['ibgp'] !== null ? ' <span class="muted">iBGP with ' . h($x['ibgp']) . '</span>' : '')
            . ($x['label'] !== null ? ' <span class="muted">' . h($x['label']) . '</span>' : '');
        $html .= '<tr><td>' . $who . '</td><td>' . $x['af'] . '</td>'
            . '<td>' . ($est ? '<span class="ok">Established</span>' : '<span class="muted">' . h($x['state']) . '</span>') . '</td>'
            . '<td>' . h($x['up']) . '</td>'
            . '<td class="num">' . $n($x['pfx'][1] ?? null) . '</td><td class="num">' . $n($x['pfx'][2] ?? null) . '</td>'
            . '<td class="num">' . $n($x['pfx'][0] ?? null) . '</td></tr>';
    }
    return $html . '</tbody></table></div>'
        // quali sessioni si vedono dipende dalla rete: la frase la scrive l'operatore ('texts' in config.php)
        . '<p class="small muted">' . h(lg_text('summary_note', 'External BGP sessions with public AS numbers. Internal sessions and neighbor addresses are not shown.')) . '</p>';
}

function lg_terse_validation(string $v): string
{
    return match ($v) {
        'V' => 'valid', 'I' => 'invalid', 'N' => 'unknown', default => 'unverified',
    };
}

/** Risultato di as-path-regex / as-path-number: al massimo LG_AS_PATH_MAX_ROWS righe. */
function lg_render_aspath_result(array $r): string
{
    if (($ref = lg_router_refused($r['res']['out'], $r['router'] ?? null)) !== null) {
        return $ref;
    }
    // Tempo scaduto senza taglio per dimensione: il router non ha finito la ricerca e il risultato è parziale
    // (successo il 2026-12-01 su edge-01-ap, occupato dopo un commit: 3 percorsi mostrati su 6 senza avviso).
    $partial = !empty($r['res']['timedout']) && empty($r['res']['truncated']);
    $out = $r['res']['out'];
    if ($partial && $out !== '' && !str_ends_with($out, "\n")) {
        $out = substr($out, 0, (int)strrpos($out, "\n") + 1); // l'ultima riga può essere arrivata a metà
    }
    $rows = lg_parse_terse($out, $r['router'] ?? null);
    $what = $r['type'] === 'asn' ? 'AS' . $r['target']['asn'] : '“' . $r['target']['re'] . '”';
    if (!$rows) {
        return $partial
            ? '<p class="verdict none" role="status"><strong>No result</strong>: the router did not finish the search in time. '
                . 'Try again in a few minutes.</p>'
            : '<p class="verdict none">No routes match ' . h($what) . '.</p>';
    }
    $prefixes = count(array_unique(array_map(fn($x) => $x['prefix'], $rows)));
    $shown = array_slice($rows, 0, LG_AS_PATH_MAX_ROWS);
    $cut = count($rows) > LG_AS_PATH_MAX_ROWS || !empty($r['res']['truncated']);
    $fmt = fn(int $n) => number_format($n, 0, '.', ',');
    $more = !empty($r['res']['truncated']) || $partial ? 'at least ' : '';
    $html = $partial
        ? '<p class="verdict none" role="status"><strong>Partial result</strong>: the router did not finish the search in time, '
            . 'so matching routes may be missing. Try again in a few minutes or refine the expression.</p>'
        : '';
    $html .= $cut
        ? '<p class="small">Showing the first ' . $fmt(count($shown)) . ' of ' . $more . $fmt(count($rows)) . ' matching paths ('
            . $more . $fmt($prefixes) . ' prefixes). <strong>Output limited</strong>: refine the expression to see all matching routes.</p>'
        : '<p class="small">' . ucfirst($more . $fmt(count($rows))) . ' matching paths for ' . $more . $fmt($prefixes) . ' prefixes.</p>';
    // RPKI prima dell'AS path: sul telefono la tabella scorre e l'ultima colonna resta fuori schermo
    $html .= '<div class="tw"><table><thead><tr><th>Prefix</th><th>State</th><th>RPKI</th><th>AS path</th></tr></thead><tbody>';
    foreach ($shown as $x) {
        $html .= '<tr><td><code>' . h($x['prefix']) . '</code></td>'
            . '<td>' . ($x['active'] ? '<span class="ok">active</span>' : '<span class="muted">inactive</span>') . '</td>'
            . '<td>' . lg_terse_validation($x['v']) . '</td><td>' . lg_render_aspath($x['aspath']) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/** rpki check PREFIX AS: validità dal Routinator di AS59715, con i ROA che decidono. */
function lg_render_rpki(array $r): string
{
    $t = $r['target'];
    $v = $r['rpki'] ?? null;
    $head = '<p><code>' . h($t['prefix']) . '</code> originated by ' . lg_render_asn($t['asn']) . '</p>';
    if ($v === null) {
        return $head . '<p class="verdict none"><span class="pill nc">not checked</span> ' . h(lg_rpki_unanswered()) . '</p>';
    }
    $list = function (string $title, array $vrps): string {
        if (!$vrps) {
            return '';
        }
        $s = '<h3>' . h($title) . '</h3><ul class="vrps">';
        foreach ($vrps as $x) {
            $s .= '<li>' . lg_render_asn($x['asn']) . ' <code>' . h($x['prefix']) . '</code> max length /' . (int)$x['max'] . '</li>';
        }
        return $s . '</ul>';
    };
    $state = match ($v['state']) {
        'valid' => '<span class="pill ok">valid</span> A ROA covers this prefix and authorizes AS' . $t['asn'] . '.',
        'invalid' => '<span class="pill bad">invalid</span> ROAs cover this prefix, but none authorizes AS' . $t['asn'] . ' for this prefix length.',
        default => '<span class="pill nr">not found</span> No ROA covers this prefix.',
    };
    return $head . '<p class="verdict none">' . $state . '</p>'
        . $list('Matching ROAs', $v['matched'])
        . $list('ROAs for another origin AS', $v['unmatched_as'])
        . $list('ROAs for this AS with a shorter maximum length', $v['unmatched_length']);
}

/** Vista detail: per ogni percorso più campi, sempre senza next hop interni. */
function lg_render_detail_entry(string $prefix, array $e): string
{
    $origin = LG_ORIGIN_CODES[substr(trim($e['aspath']), -1)] ?? '—';
    $peer = $e['peer_as'];
    $nh = '—';
    if ($e['discard']) {
        $nh = 'discard';
    } elseif ($peer !== null && $peer !== lg_asn() && $e['nexthop'] !== null
        && filter_var($e['nexthop'], FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false) {
        $nh = '<code>' . h($e['nexthop']) . '</code>';
    } elseif ($peer === lg_asn()) {
        $nh = lg_as() . ' internal router';
    }
    $rows = [
        'State'          => $e['active'] ? '<span class="ok">active</span>' : '<span class="muted">inactive</span>' . ($e['inactive'] ? ' <span class="small muted">(' . h($e['inactive']) . ')</span>' : ''),
        'Protocol'       => h($e['proto']) . ($e['pref'] !== null ? ' <span class="muted">preference ' . h($e['pref']) . '</span>' : ''),
        'AS path'        => lg_render_aspath($e['aspath']),
        'Origin'         => $origin,
        'Neighbor AS'    => $peer === null ? '—' : ($peer === lg_asn() ? lg_render_asn(lg_asn()) . ' <span class="muted">(internal)</span>' : lg_render_asn($peer)),
        'BGP next hop'   => $nh,
        'Local pref'     => h($e['lp'] ?? '—'),
        'MED'            => h($e['med'] ?? '—'),
        'Communities'    => lg_render_comms($e),
        'RPKI (router)'  => h($e['rpki'] ?? '—'),
        'ROA'            => lg_render_roa($prefix, $e),
        'Age'            => h($e['age'] ?? '—'),
        'Flags'          => $e['flags'] ? h(implode(', ', $e['flags'])) : '—',
    ];
    $s = '<dl class="detail">';
    foreach ($rows as $k => $v) {
        $s .= '<dt>' . h($k) . '</dt><dd>' . $v . '</dd>';
    }
    return $s . '</dl>';
}

// ---------------------------------------------------------------- mtr con AS

/** Separatore tra il report mtr e le ricerche degli AS nello stesso output del runner. */
const LG_MTR_SEP = "\n=== lg: as lookup ===\n";

function lg_prefix_contains(string $prefix, string $ip): bool
{
    [$net, $len] = array_pad(explode('/', $prefix, 2), 2, '');
    $bn = @inet_pton($net);
    $bi = @inet_pton($ip);
    if ($bn === false || $bi === false || strlen($bn) !== strlen($bi) || !ctype_digit($len)) {
        return false;
    }
    return lg_mask($bi, (int)$len) === lg_mask($bn, (int)$len);
}

/** Report mtr come tabella, con l'AS d'origine di ogni salto dalla tabella del router. */
function lg_render_mtr(array $r): string
{
    [$main, $lookup] = array_pad(explode(LG_MTR_SEP, $r['res']['out'], 2), 2, '');
    $routes = lg_parse_terse($lookup, $r['router'] ?? null);
    $hops = (lg_driver($r['router'] ?? null)['parse_mtr'])($main);
    if (!$hops) {
        return lg_render_text($r);
    }
    $html = '';
    if (isset($r['target']['host'])) {
        $html .= '<p class="small muted">' . h($r['target']['host']) . ' resolved to ' . h($r['target']['ip']) . '.</p>';
    }
    $html .= '<div class="tw"><table><thead><tr><th class="num">#</th><th>Host</th><th>AS</th><th class="num">Loss</th>'
        . '<th class="num">Sent</th><th class="num">Last</th><th class="num">Avg</th><th class="num">Best</th>'
        . '<th class="num">Worst</th><th class="num">StDev</th></tr></thead><tbody>';
    foreach ($hops as $x) {
        $host = $x['host'];
        $as = '<span class="muted">—</span>';
        $p = $host !== null ? lg_parse_target($host, false) : 'no';
        if (is_array($p)) {
            $best = null;
            foreach ($routes as $rt) {
                if (lg_prefix_contains($rt['prefix'], $p['ip'])
                    && ($best === null || (int)explode('/', $rt['prefix'])[1] > (int)explode('/', $best['prefix'])[1])) {
                    $best = $rt;
                }
            }
            $origin = $best !== null ? lg_origin_as($best['aspath']) : null;
            if ($origin !== null) {
                $as = lg_render_asn($origin);
            } elseif ($best !== null) {
                $as = lg_tip('<span class="muted">—</span>', ['Reached through an internal route of ' . lg_as() . ' (' . $best['prefix'] . ').'], 'roa');
            }
        }
        $loss = $x['loss'];
        $html .= '<tr><td class="num">' . $x['n'] . '</td>'
            . '<td>' . ($host === null ? '<span class="muted">no reply</span>' : '<code>' . h($host) . '</code>') . '</td>'
            . '<td>' . $as . '</td>'
            . '<td class="num">' . ($loss > 0 ? '<strong>' . h(rtrim(rtrim(number_format($loss, 1, '.', ''), '0'), '.')) . '%</strong>' : '0%') . '</td>'
            . '<td class="num">' . $x['sent'] . '</td>';
        foreach (['last', 'avg', 'best', 'worst', 'stdev'] as $k) {
            $html .= '<td class="num">' . ($host === null ? '—' : h($x[$k])) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody></table></div><p class="small muted">Round-trip times in ms. AS: origin of the covering route in the router\'s table. '
        . 'Loss at an intermediate hop is often ICMP rate limiting, not real loss, when later hops show none.</p>';
    if (!empty($r['res']['timedout'])) {
        $html .= '<p class="small muted">Stopped on timeout: partial output.</p>';
    }
    return $html;
}

// ---------------------------------------------------------------- guida

/**
 * Sezioni «Accessibility» e «Privacy» della guida, a cui portano le voci della riga a piè di pagina.
 * Il testo è dell'operatore: sta nel file indicato da 'about_file' in config.php (app/about.php), che
 * restituisce una funzione fn(array $config): ['accessibility' => HTML, 'privacy' => HTML].
 * Una sezione che manca o è vuota non compare, e nemmeno la sua voce a piè di pagina.
 */
function lg_about_sections(): array
{
    static $cache = [];
    $file = lg_cfg()['about_file'] ?? '';
    if (!is_string($file) || $file === '' || !is_file($file)) {
        return [];
    }
    if (!isset($cache[$file])) {
        $fn = require $file;
        $all = is_callable($fn) ? $fn(lg_cfg()) : [];
        $cache[$file] = [];
        foreach (['accessibility', 'privacy'] as $sec) {   // nell'ordine in cui compaiono nella guida
            if (is_array($all) && is_string($all[$sec] ?? null) && trim($all[$sec]) !== '') {
                $cache[$file][$sec] = $all[$sec];
            }
        }
    }
    return $cache[$file];
}

function lg_render_about(): string
{
    $html = '';
    foreach (lg_about_sections() as $sec => $body) {
        $html .= '<h3 id="' . $sec . '">' . ucfirst($sec) . '</h3>' . $body;
    }
    return $html;
}

/** Guida nella pagina pubblica: comandi con esempi eseguibili, lettura dei risultati, limiti. */
function lg_render_guide(bool $open): string
{
    $c = lg_cfg();
    $d = lg_driver(); // la guida descrive la sintassi del driver generale
    // gli esempi girano sui router configurati: sul primo, e uno sul secondo (se c'è) per mostrare che si può scegliere
    $rids = array_map('strval', array_keys($c['routers']));
    $first = $rids[0] ?? '';
    $second = $rids[1] ?? $first;
    $ex = function (string $t, string $q, ?string $rid = null, string $v = '4') use ($first): string {
        $rid ??= $first;
        $url = '/?' . http_build_query(['r' => $rid, 't' => $t, 'q' => $q] + ($v === '6' ? ['v' => '6'] : []));
        return '<a href="' . h($url) . '" rel="nofollow"><code>' . h($q === '' ? 'run' : $q) . ($v === '6' ? ' (IPv6)' : '') . '</code></a>';
    };
    $cmds = [
        ['bgp summary', '—',
         h(lg_text('guide_summary', 'BGP sessions with external neighbors (public AS numbers): neighbor AS, address family, state, uptime, prefixes received, accepted and active. Internal sessions and neighbor addresses are not shown.')),
         $ex('summary', '')],
        ['bgp detail route', 'IPv4 or IPv6 address, or a prefix',
         'Every path of the best-matching route: state, AS path, origin, neighbor AS, BGP next hop (external neighbors only), local preference, MED, communities, RPKI state, ROA, age. An address returns the most specific route covering it; a prefix is matched exactly.',
         $ex('detail', '8.8.8.8') . ' ' . $ex('detail', '2a00:1450::/32')],
        ['bgp route as-path-regex', $d['aspath_help'][0],
         'Routes whose AS path matches, from the IPv4 and IPv6 tables. ' . $d['aspath_syntax'] . ' Allowed: digits, spaces and <code>^ $ . * + ? ( ) [ ] | -</code>, up to 64 characters, with at least one AS number.',
         $ex('aspath', '^6762 15169$') . ' ' . $ex('aspath', '.* 15169$')],
        ['bgp route as-path-number', 'AS number',
         'Routes whose AS path contains that AS anywhere (a shortcut for the regular expression <code>.* AS .*</code>).',
         $ex('asn', 'AS15169')],
        ['ping', 'address or host name',
         'Five ICMP echo requests from the router.',
         $ex('ping', '8.8.8.8') . ' ' . $ex('ping', '2001:4860:4860::8888') . ' ' . $ex('ping', 'dns.google') . ' ' . $ex('ping', 'dns.google', $first, '6')],
        ['udp traceroute', 'address or host name',
         'Classic traceroute with UDP probes, up to 20 hops, three probes per hop, with the AS of each hop.',
         $ex('trace', 'one.one.one.one') . ' ' . $ex('trace', '2606:4700:4700::1111')],
        ['icmp traceroute (mtr)', 'address or host name',
         'Ten rounds of ICMP echo requests to every hop: loss, last, average, best and worst round-trip time, with the AS of each hop. Reaches hosts that ignore UDP probes.',
         $ex('mtr', 'one.one.one.one') . ' ' . $ex('mtr', 'one.one.one.one', $second, '6')],
        ['rpki check', 'prefix and origin AS',
         'RPKI route origin validation of any prefix and origin, including announcements not in the routing table, with the ROAs that decide the result.',
         $ex('rpki', '8.8.8.0/24 AS15169') . ' ' . $ex('rpki', '2001:4860::/32 AS15169')],
    ];
    $rows = '';
    foreach ($cmds as [$name, $arg, $what, $example]) {
        $rows .= '<tr><td><strong>' . h($name) . '</strong></td><td>' . h($arg) . '</td><td>' . $what . '</td><td class="ex">' . $example . '</td></tr>';
    }
    [$cpm, $cph] = [$c['client_limits'][60] ?? 0, $c['client_limits'][3600] ?? 0];
    // in che cosa differiscono i router lo sa l'operatore ('texts' in config.php): senza, nessuna frase
    $routersNote = lg_text('guide_routers', '');
    [$hpm, $hph] = [$c['heavy_limits'][60] ?? 0, $c['heavy_limits'][3600] ?? 0];
    $contact = $c['contact'] !== '' ? ' Questions and removal requests for entries added by the ' . lg_as() . ' NOC: <a href="mailto:' . h($c['contact']) . '">' . h($c['contact']) . '</a>.' : '';

    return '<details class="guide"' . ($open ? ' open' : '') . '><summary><h2>How to use this looking glass</h2></summary>'
        . '<p>Choose a router, a command and, if the command needs one, an argument. Every answer reflects what the chosen router sees: '
        . ($routersNote !== '' ? h($routersNote) . ' ' : '')
        . 'All commands work with both IPv4 and IPv6. For ping, traceroute and mtr with a host name, choose the IP version to use. '
        . 'The examples below run the command directly.</p>'
        . '<div class="tw"><table class="cmds"><thead><tr><th>Command</th><th>Argument</th><th>What it shows</th><th>Examples</th></tr></thead><tbody>'
        . $rows . '</tbody></table></div>'
        . '<h3>Reading the results</h3><ul>'
        . '<li><strong>AS numbers</strong>: hover or tap for the AS name and the country where it is registered (shown by the flag; it is not necessarily where the network operates).</li>'
        . '<li><strong>ASPA</strong>: <span class="pill ok">ASPA</span> the AS has published an ASPA object (its authorized upstream providers are listed in the tooltip), '
        . '<span class="pill no">ASPA</span> it has not, <span class="pill nc">ASPA?</span> the RPKI data could not be checked.</li>'
        . '<li><strong>ROA</strong>: <span class="pill ok">valid</span> a ROA covers the prefix and authorizes its origin AS, '
        . '<span class="pill bad">invalid</span> ROAs cover it but authorize another origin or a shorter prefix, <span class="pill nr">no ROA</span> no ROA covers it. '
        . match (lg_rpki_source()['kind']) {
            'own'    => 'RPKI data come from the ' . lg_as() . ' validator',
            'public' => 'RPKI data come from the public Cloudflare RPKI validator',
            default  => 'This looking glass has no RPKI validator of its own',
        } . '; “RPKI (router)”, and the RPKI column of AS path searches, is the state the router itself computed from the ' . lg_as() . ' validators.</li>'
        . '<li><strong>Origin code</strong>: the letter at the end of an AS path is the BGP origin attribute (I = IGP, E = EGP, ? = incomplete), not an RPKI state.</li>'
        . '<li><strong>Communities</strong>: hover or tap for their meaning (' . lg_as() . ' communities, IETF well-known communities and the NLNOG community dictionary).</li>'
        . (($c['blackhole_community'] ?? '') !== ''
            ? '<li><strong>Blackhole</strong>: a red box means that ' . lg_as() . ' drops all traffic to that address, and shows the list the entry comes from. '
              . 'To have it removed, contact the operator of that list: once the entry leaves the list, it normally leaves the ' . lg_as() . ' blackhole at the next update.</li>'
            : '')
        . '<li><strong>Loss in mtr</strong> at an intermediate hop is often ICMP rate limiting on that router, not real loss, when the following hops show none.</li>'
        . '<li><strong>Permanent link</strong>: every result has a link you can share. It shows the result exactly as it was measured, with a button to run the query again; saved results are kept for ' . (int)$c['snapshot_days'] . ' days.</li></ul>'
        . '<h3>Limits</h3><ul>'
        . '<li>Only addresses routable on the Internet and public AS numbers are accepted. Host names are resolved by the looking glass to the first routable address of the chosen IP version.</li>'
        . '<li>Up to ' . (int)$cpm . ' queries per minute and ' . (int)$cph . ' per hour from each address; AS path searches, which scan the whole routing table, up to '
        . (int)$hpm . ' per minute and ' . (int)$hph . ' per hour, showing at most ' . LG_AS_PATH_MAX_ROWS . ' paths.</li>'
        . '<li>Each router answers one query at a time, so you may have to wait a few seconds; the same query to the same router within '
        . (int)$c['cache_ttl'] . ' seconds is answered from the cache. Traceroute and mtr stop after ' . (int)$c['timeout_trace'] . ' seconds.</li>'
        . '<li>IPv4 ping, traceroute and mtr are sent from a fixed address of the router; options such as count, size or source cannot be changed.</li>'
        . '<li>Queries are for people. Automated clients (robots, crawlers and scripts, recognised by their User-Agent) '
        . 'can read this page and saved results but cannot run queries. AI crawlers, assistants and agents are refused altogether. '
        . 'See <code>/robots.txt</code>.</li>'
        . '</ul><p class="small">' . ltrim($contact) . '</p>'
        . lg_render_about() . '</details>';
}

