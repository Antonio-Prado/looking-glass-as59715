<?php
// Comandi del looking glass: tipi, convalida dell'input, comandi Junos e presentazione.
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
    'detail'  => ['IPv4 or IPv6 address, or a prefix', 'e.g. 8.8.8.8, 2001:4860:4860::8888 or 2a00:1450::/32'],
    'aspath'  => ['Junos AS path regular expression', 'e.g. ^6762 15169$ or .* 15169$'],
    'asn'     => ['AS number', 'e.g. AS15169'],
    'ping'    => ['IP address or host name', 'e.g. 8.8.8.8, 2001:4860:4860::8888 or dns.google'],
    'trace'   => ['IP address or host name', 'e.g. 1.1.1.1, 2606:4700:4700::1111 or one.one.one.one'],
    'mtr'     => ['IP address or host name', 'e.g. 1.1.1.1, 2606:4700:4700::1111 or one.one.one.one'],
    'rpki'    => ['prefix and origin AS', 'e.g. 8.8.8.0/24 AS15169'],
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
        return 'Please enter an AS path regular expression, e.g. ^6762 15169$';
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
        return 'Please enter an AS number, e.g. 15169 or AS15169.';
    }
    $asn = (int)$m[1];
    if (lg_asn_reserved($asn)) {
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
    return $ips ? "The host name has no public IPv$ver address."
        : "The host name has no IPv$ver address" . ($ver === 4 ? ' (try IPv6).' : ' (try IPv4).');
}

/** "PREFIX AS" in un ordine qualsiasi, es. "8.8.8.0/24 AS15169". */
function lg_parse_rpki_input(string $raw): array|string
{
    $parts = preg_split('/[\s,]+/', trim($raw)) ?: [];
    if (count($parts) !== 2) {
        return 'Please enter a prefix and an origin AS, e.g. 8.8.8.0/24 AS15169.';
    }
    [$p, $a] = $parts;
    if (preg_match('/^(AS)?[0-9]+$/iD', $p) && str_contains($a, '/')) {
        [$p, $a] = [$a, $p];
    }
    if (!str_contains($p, '/')) {
        return 'Please enter the prefix with its length, e.g. 8.8.8.0/24.';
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

// ---------------------------------------------------------------- comandi Junos

function lg_aspath_regex_for(string $rtype, array $t): string
{
    $re = $rtype === 'asn' ? '.* ' . $t['asn'] . ' .*' : $t['re'];
    if (!preg_match('/^[0-9 ^$.*+?()\[\]|\-]{1,64}$/D', $re)) {
        throw new RuntimeException('regex non ammessa');
    }
    return $re;
}

/** Origine IPv4 pubblica del router per ping e traceroute (vedi config.php, 'source4'). */
function lg_source_opt(string $rtype, array $t, string $rid): string
{
    $src = lg_cfg()['routers'][$rid]['source4'] ?? null;
    if (!in_array($rtype, ['ping', 'trace', 'mtr'], true) || ($t['af'] ?? 0) !== 4 || !is_string($src)
        || filter_var($src, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return '';
    }
    return ' source ' . $src;
}

/** Comandi Junos senza pipe, nell'ordine in cui il runner li esegue. */
function lg_router_commands(string $rtype, array $t, string $rid = ''): array
{
    return match ($rtype) {
        'summary' => ['show bgp summary'],
        'route' => [lg_command($rtype, $t)],
        'ping', 'trace', 'mtr' => [lg_command($rtype, $t) . lg_source_opt($rtype, $t, $rid)],
        'aspath', 'asn' => [
            'show route aspath-regex "' . lg_aspath_regex_for($rtype, $t) . '" table inet.0 terse',
            'show route aspath-regex "' . lg_aspath_regex_for($rtype, $t) . '" table inet6.0 terse',
        ],
    };
}

/** Riga di comando mostrata sopra il risultato. */
function lg_display_command(string $type, array $t, string $rid = ''): string
{
    return match ($type) {
        'summary' => 'show bgp summary',
        'route', 'terse', 'detail' => lg_command(LG_ROUTER_TYPE[$type], $t),
        'ping', 'trace', 'mtr' => lg_command($type, $t) . lg_source_opt($type, $t, $rid),
        'aspath', 'asn' => 'show route aspath-regex "' . lg_aspath_regex_for($type, $t) . '" terse (inet.0 and inet6.0)',
        'rpki' => 'rpki check ' . $t['prefix'] . ' AS' . $t['asn'] . ' (AS59715 RPKI validator)',
    };
}

// ---------------------------------------------------------------- presentazione

function lg_router_refused(string $out): ?string
{
    $first = ltrim($out);
    if (str_starts_with($first, 'error:') || str_contains($first, 'syntax error')) {
        error_log('lg: rifiutato dal router: ' . substr($first, 0, 200));
        return '<p class="err">The router refused the query.</p>';
    }
    return null;
}

/** bgp summary: solo eBGP con AS pubblici, niente indirizzi dei peer né sessioni interne. */
function lg_render_summary(array $r): string
{
    $j = json_decode($r['res']['out'], true, 128);
    $peers = is_array($j) ? ($j['bgp-information'][0]['bgp-peer'] ?? null) : null;
    if (!is_array($peers)) {
        return lg_router_refused($r['res']['out']) ?? '<p class="err">Unreadable answer from the router.</p>';
    }
    $c = lg_cfg();
    $rows = [];
    foreach ($peers as $p) {
        if (!is_array($p)) {
            continue;
        }
        $as = (int)(lg_d($p, 'peer-as') ?? 0);
        $addr = (string)lg_d($p, 'peer-address');
        $bin = @inet_pton(preg_replace('/\+[0-9]+$/', '', $addr)); // Junos può aggiungere +porta
        $canon = $bin !== false ? (string)inet_ntop($bin) : '';
        $ibgp = $as === 59715 ? ($c['summary_ibgp_peers'][$canon] ?? null) : null;
        $label = $c['summary_labels'][$as] ?? null;
        if ($as <= 0 || ($as === 59715 && $ibgp === null)
            || (lg_asn_reserved($as) && $label === null)
            || ($as === 112 && !in_array(112, $c['summary_show_asn'], true))) {
            continue; // altri iBGP (server blackhole), AS privati e di documentazione senza etichetta
        }
        $af = str_contains($addr, ':') ? 'IPv6' : 'IPv4';
        $want = $af === 'IPv6' ? 'inet6.0' : 'inet.0';
        $pfx = null;
        foreach ($p['bgp-rib'] ?? [] as $rib) {
            if (is_array($rib) && lg_d($rib, 'name') === $want) {
                $pfx = [lg_d($rib, 'active-prefix-count'), lg_d($rib, 'received-prefix-count'), lg_d($rib, 'accepted-prefix-count')];
            }
        }
        $rows[] = ['as' => $as, 'af' => $af, 'state' => lg_d($p, 'peer-state') ?? '?',
                   'up' => lg_d($p, 'elapsed-time') ?? '', 'pfx' => $pfx, 'ibgp' => $ibgp, 'label' => $label];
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
        . '<p class="small muted">External BGP sessions with public AS numbers, the iBGP session between the two AS59715 border routers, '
        . 'the AS112 service and the Team Cymru sessions. Other internal sessions and neighbor addresses are not shown.</p>';
}

/** Righe dell'output terse di show route: prefisso, attivo, stato RPKI, protocollo, AS path. */
function lg_parse_terse(string $txt): array
{
    $rows = [];
    $table = '';
    $prefix = '';
    foreach (explode("\n", $txt) as $line) {
        $line = rtrim($line, "\r");
        if (preg_match('/^(inet6?\.0): /', $line, $m)) {
            $table = $m[1];
            continue;
        }
        if (!preg_match('/^([*+\- ]) ([VIN? ]) (.*)$/D', $line, $m)) {
            continue;
        }
        $rest = $m[3];
        $toks = preg_split('/\s+/', trim($rest)) ?: [];
        if (!$toks || $toks === ['']) {
            continue;
        }
        $i = 0;
        if ($rest !== '' && $rest[0] !== ' ') {
            $prefix = $toks[$i++];
        }
        $proto = $toks[$i] ?? '';
        if (!preg_match('/^[A-Z]$/D', $proto)) {
            // riga di soli next hop (ECMP) o AS path andato a capo
            if ($rows && preg_match('/^[0-9 {}()]+[IE?]?$/D', implode(' ', $toks))) {
                $rows[count($rows) - 1]['aspath'] .= ' ' . implode(' ', $toks);
            }
            continue;
        }
        $i++;
        while (isset($toks[$i]) && ctype_digit($toks[$i])) {
            $i++; // preferenza e metriche
        }
        $i++; // next hop: non si mostra
        if (!preg_match('~^[0-9a-f.:]+/[0-9]{1,3}$~D', $prefix)) {
            continue;
        }
        $rows[] = ['table' => $table, 'prefix' => $prefix, 'active' => $m[1] === '*' || $m[1] === '+',
                   'v' => $m[2], 'proto' => $proto, 'aspath' => implode(' ', array_slice($toks, $i))];
    }
    return $rows;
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
    if (($ref = lg_router_refused($r['res']['out'])) !== null) {
        return $ref;
    }
    // Tempo scaduto senza taglio per dimensione: il router non ha finito la ricerca e il risultato è parziale
    // (successo il 2026-12-01 su edge-01-ap, occupato dopo un commit: 3 percorsi mostrati su 6 senza avviso).
    $partial = !empty($r['res']['timedout']) && empty($r['res']['truncated']);
    $out = $r['res']['out'];
    if ($partial && $out !== '' && !str_ends_with($out, "\n")) {
        $out = substr($out, 0, (int)strrpos($out, "\n") + 1); // l'ultima riga può essere arrivata a metà
    }
    $rows = lg_parse_terse($out);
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
        return $head . '<p class="verdict none"><span class="pill nc">not checked</span> The AS59715 RPKI validator did not answer in time.</p>';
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
    } elseif ($peer !== null && $peer !== 59715 && $e['nexthop'] !== null
        && filter_var($e['nexthop'], FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false) {
        $nh = '<code>' . h($e['nexthop']) . '</code>';
    } elseif ($peer === 59715) {
        $nh = 'AS59715 internal router';
    }
    $rows = [
        'State'          => $e['active'] ? '<span class="ok">active</span>' : '<span class="muted">inactive</span>' . ($e['inactive'] ? ' <span class="small muted">(' . h($e['inactive']) . ')</span>' : ''),
        'Protocol'       => h($e['proto']) . ($e['pref'] !== null ? ' <span class="muted">preference ' . h($e['pref']) . '</span>' : ''),
        'AS path'        => lg_render_aspath($e['aspath']),
        'Origin'         => $origin,
        'Neighbor AS'    => $peer === null ? '—' : ($peer === 59715 ? lg_render_asn(59715) . ' <span class="muted">(internal)</span>' : lg_render_asn($peer)),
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

/** Indirizzi pubblici dei salti di un report mtr, in ordine, senza doppioni, al massimo 30. */
function lg_mtr_hops(string $out): array
{
    $hops = [];
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^\s*[0-9]{1,2}\.\s+([0-9a-fA-F.:]{2,45})\s/', $line, $m)) {
            $p = lg_parse_target($m[1], false); // pubblico e in forma canonica, altrimenti scartato
            if (is_array($p) && !isset($hops[$p['ip']])) {
                $hops[$p['ip']] = $p;
            }
        }
    }
    return array_slice(array_values($hops), 0, 30);
}

/** Una sola sessione per l'AS d'origine di tutti i salti: show route <ip> ... active-path terse. */
function lg_mtr_lookup_command(array $hops): ?string
{
    $cmds = [];
    foreach ($hops as $t) {
        if (preg_match('/^[0-9a-f.:]+$/D', $t['ip'])) {
            $cmds[] = 'show route ' . $t['ip'] . ' table ' . ($t['af'] === 4 ? 'inet.0' : 'inet6.0') . ' active-path terse';
        }
    }
    return $cmds ? implode('; ', $cmds) : null;
}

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
    $routes = lg_parse_terse($lookup);
    $hops = [];
    foreach (explode("\n", $main) as $line) {
        if (preg_match('/^\s*([0-9]{1,2})\.\s+(\S+)\s+([0-9.]+)%?\s+([0-9]+)\s+([0-9.]+)\s+([0-9.]+)\s+([0-9.]+)\s+([0-9.]+)\s+([0-9.]+)\s*$/D', $line, $m)) {
            $hops[] = $m;
        }
    }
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
    foreach ($hops as $m) {
        $host = $m[2];
        $as = '<span class="muted">—</span>';
        $p = $host !== '???' ? lg_parse_target($host, false) : 'no';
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
                $as = lg_tip('<span class="muted">—</span>', ['Reached through an internal route of AS59715 (' . $best['prefix'] . ').'], 'roa');
            }
        }
        $loss = (float)$m[3];
        $html .= '<tr><td class="num">' . (int)$m[1] . '</td>'
            . '<td>' . ($host === '???' ? '<span class="muted">no reply</span>' : '<code>' . h($host) . '</code>') . '</td>'
            . '<td>' . $as . '</td>'
            . '<td class="num">' . ($loss > 0 ? '<strong>' . h(rtrim(rtrim(number_format($loss, 1, '.', ''), '0'), '.')) . '%</strong>' : '0%') . '</td>'
            . '<td class="num">' . (int)$m[4] . '</td>';
        foreach ([5, 6, 7, 8, 9] as $i) {
            $html .= '<td class="num">' . ($host === '???' ? '—' : h($m[$i])) . '</td>';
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

/** Guida nella pagina pubblica: comandi con esempi eseguibili, lettura dei risultati, limiti. */
function lg_render_guide(bool $open): string
{
    $c = lg_cfg();
    $ex = function (string $t, string $q, string $rid = 'sbt', string $v = '4'): string {
        $url = '/?' . http_build_query(['r' => $rid, 't' => $t, 'q' => $q] + ($v === '6' ? ['v' => '6'] : []));
        return '<a href="' . h($url) . '" rel="nofollow"><code>' . h($q === '' ? 'run' : $q) . ($v === '6' ? ' (IPv6)' : '') . '</code></a>';
    };
    $cmds = [
        ['bgp summary', '—',
         'BGP sessions with external neighbors (public AS numbers), the iBGP session between the two AS59715 border routers, the AS112 service and the Team Cymru sessions: neighbor AS, address family, state, uptime, prefixes received, accepted and active. Other internal sessions and neighbor addresses are not shown.',
         $ex('summary', '')],
        ['bgp detail route', 'IPv4 or IPv6 address, or a prefix',
         'Every path of the best-matching route: state, AS path, origin, neighbor AS, BGP next hop (external neighbors only), local preference, MED, communities, RPKI state, ROA, age. An address returns the most specific route covering it; a prefix is matched exactly.',
         $ex('detail', '8.8.8.8') . ' ' . $ex('detail', '2a00:1450::/32')],
        ['bgp route as-path-regex', 'Junos AS path regular expression',
         'Routes whose AS path matches, from the IPv4 and IPv6 tables. AS numbers are separated by spaces; <code>^</code> and <code>$</code> anchor the start (the neighbor) and the end (the origin), <code>.</code> is any AS and <code>*</code> repeats the previous term. Allowed: digits, spaces and <code>^ $ . * + ? ( ) [ ] | -</code>, up to 64 characters, with at least one AS number.',
         $ex('aspath', '^6762 15169$') . ' ' . $ex('aspath', '.* 15169$')],
        ['bgp route as-path-number', 'AS number',
         'Routes whose AS path contains that AS anywhere (a shortcut for the regular expression <code>.* AS .*</code>).',
         $ex('asn', 'AS15169')],
        ['ping', 'address or host name',
         'Five ICMP echo requests from the router.',
         $ex('ping', '8.8.8.8') . ' ' . $ex('ping', '2001:4860:4860::8888') . ' ' . $ex('ping', 'dns.google') . ' ' . $ex('ping', 'dns.google', 'sbt', '6')],
        ['udp traceroute', 'address or host name',
         'Classic traceroute with UDP probes, up to 20 hops, three probes per hop, with the AS of each hop.',
         $ex('trace', 'one.one.one.one') . ' ' . $ex('trace', '2606:4700:4700::1111')],
        ['icmp traceroute (mtr)', 'address or host name',
         'Ten rounds of ICMP echo requests to every hop: loss, last, average, best and worst round-trip time, with the AS of each hop. Reaches hosts that ignore UDP probes.',
         $ex('mtr', 'one.one.one.one') . ' ' . $ex('mtr', 'one.one.one.one', 'ap', '6')],
        ['rpki check', 'prefix and origin AS',
         'RPKI route origin validation of any prefix and origin, including announcements not in the routing table, with the ROAs that decide the result.',
         $ex('rpki', '8.8.8.0/24 AS15169') . ' ' . $ex('rpki', '2001:4860::/32 AS15169')],
    ];
    $rows = '';
    foreach ($cmds as [$name, $arg, $what, $example]) {
        $rows .= '<tr><td><strong>' . h($name) . '</strong></td><td>' . h($arg) . '</td><td>' . $what . '</td><td class="ex">' . $example . '</td></tr>';
    }
    [$cpm, $cph] = [$c['client_limits'][60] ?? 0, $c['client_limits'][3600] ?? 0];
    [$hpm, $hph] = [$c['heavy_limits'][60] ?? 0, $c['heavy_limits'][3600] ?? 0];
    $contact = $c['contact'] !== '' ? ' Questions and removal requests for entries added by the AS59715 NOC: <a href="mailto:' . h($c['contact']) . '">' . h($c['contact']) . '</a>.' : '';

    return '<details class="guide"' . ($open ? ' open' : '') . '><summary><h2>How to use this looking glass</h2></summary>'
        . '<p>Choose a router, a command and, if the command needs one, an argument. Every answer reflects what the chosen router sees: '
        . 'San Benedetto del Tronto and Ascoli Piceno reach the Internet through different upstreams, so their paths can differ. '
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
        . 'RPKI data come from the AS59715 validator; “RPKI (router)”, and the RPKI column of AS path searches, is the state the router itself computed from the AS59715 validators.</li>'
        . '<li><strong>Origin code</strong>: the letter at the end of an AS path is the BGP origin attribute (I = IGP, E = EGP, ? = incomplete), not an RPKI state.</li>'
        . '<li><strong>Communities</strong>: hover or tap for their meaning (AS59715 communities, IETF well-known communities and the NLNOG community dictionary).</li>'
        . '<li><strong>Blackhole</strong>: a red box means that AS59715 drops all traffic to that address, and shows the list the entry comes from. '
        . 'To have it removed, contact the operator of that list: once the entry leaves the list, it normally leaves the AS59715 blackhole at the next update.</li>'
        . '<li><strong>Loss in mtr</strong> at an intermediate hop is often ICMP rate limiting on that router, not real loss, when the following hops show none.</li>'
        . '<li><strong>Permanent link</strong>: every result has a link you can share. It shows the result exactly as it was measured, with a button to run the query again; saved results are kept for ' . (int)$c['snapshot_days'] . ' days.</li></ul>'
        . '<h3>Limits</h3><ul>'
        . '<li>Only public addresses and AS numbers are accepted. Host names are resolved by the looking glass to the first public address of the chosen IP version.</li>'
        . '<li>Up to ' . (int)$cpm . ' queries per minute and ' . (int)$cph . ' per hour from each address; AS path searches, which scan the whole routing table, up to '
        . (int)$hpm . ' per minute and ' . (int)$hph . ' per hour, showing at most ' . LG_AS_PATH_MAX_ROWS . ' paths.</li>'
        . '<li>Each router answers one query at a time, so you may have to wait a few seconds; the same query to the same router within '
        . (int)$c['cache_ttl'] . ' seconds is answered from the cache. Traceroute and mtr stop after ' . (int)$c['timeout_trace'] . ' seconds.</li>'
        . '<li>IPv4 ping, traceroute and mtr are sent from a fixed public address of the router; options such as count, size or source cannot be changed.</li>'
        . '<li>Queries are for people. Automated clients (robots, crawlers and scripts, recognised by their User-Agent) '
        . 'can read this page and saved results but cannot run queries. AI crawlers, assistants and agents are refused altogether. '
        . 'See <code>/robots.txt</code>.</li>'
        . '</ul><p class="small">' . ltrim($contact) . '</p></details>';
}

