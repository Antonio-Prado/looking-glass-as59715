<?php
// Driver Junos: tutto ciò che il looking glass sa di Junos sta in questo file.
//
// Un driver traduce le domande del looking glass nei comandi di un sistema operativo di rete e
// riporta le risposte a righe neutre, che il resto del codice mostra senza sapere da quale
// sistema arrivano. Il contratto (chiavi dell'array restituito in fondo, formato delle righe)
// è descritto in app/driver.php; questo file è l'esempio da cui partire per un altro sistema.
//
// Regole che ogni driver deve rispettare:
// - riceve solo valori già convalidati (indirizzo canonico e pubblico, ASN numerico, regex con
//   alfabeto chiuso), ma ricontrolla comunque ogni testo che mette in un comando: l'ultimo
//   controllo prima del router è qui, perché le virgolette e i caratteri speciali cambiano da
//   un sistema all'altro;
// - riduce le risposte ai soli campi pubblicabili: niente interfacce, niente indirizzi interni
//   oltre a quelli previsti dal contratto;
// - non produce HTML, con la sola eccezione di 'trace_enrich', che lavora su testo già reso
//   innocuo e vi inserisce solo ciò che restituisce la funzione ricevuta.
// Sul router serve un utente limitato agli stessi comandi: per Junos è deploy/junos-lg.set.
declare(strict_types=1);

// ---------------------------------------------------------------- comandi

/** Nome della tabella di instradamento per la versione IP. */
function lg_junos_table(int $af): string
{
    return $af === 4 ? 'inet.0' : 'inet6.0';
}

/** Testo del comando Junos (senza la pipe per il JSON). */
function lg_junos_command(string $rtype, array $t): string
{
    $addr = $t['len'] === null ? $t['ip'] : $t['ip'] . '/' . $t['len'];
    if (!preg_match('~^[0-9a-f.:]+(/[0-9]{1,3})?$~D', $addr)) {
        throw new RuntimeException('indirizzo non canonico');
    }
    $table = lg_junos_table($t['af']);
    return match ($rtype) {
        'route' => $t['len'] === null
            ? "show route $addr table $table detail"
            : "show route $addr exact table $table detail",
        'ping'  => "ping $addr count 5 wait 1",
        'trace' => "traceroute $addr no-resolve wait 2 ttl 20 as-number-lookup",
        // mtr di Junos: sonde ICMP echo, report finale dopo 10 cicli
        'mtr'   => "traceroute monitor $addr summary count 10 no-resolve",
    };
}

function lg_junos_aspath_regex(string $rtype, array $t): string
{
    $re = $rtype === 'asn' ? '.* ' . $t['asn'] . ' .*' : $t['re'];
    if (!preg_match('/^[0-9 ^$.*+?()\[\]|\-]{1,64}$/D', $re)) {
        throw new RuntimeException('regex non ammessa');
    }
    return $re;
}

/** Origine IPv4 pubblica del router per ping e traceroute (vedi config.php, 'source4'). */
function lg_junos_source_opt(string $rtype, array $t, array $router): string
{
    $src = $router['source4'] ?? null;
    if (!in_array($rtype, ['ping', 'trace', 'mtr'], true) || ($t['af'] ?? 0) !== 4 || !is_string($src)
        || filter_var($src, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return '';
    }
    return ' source ' . $src;
}

/** Comandi Junos senza pipe, nell'ordine in cui il runner li esegue. */
function lg_junos_commands(string $rtype, array $t, array $router): array
{
    return match ($rtype) {
        'summary' => ['show bgp summary'],
        'route' => [lg_junos_command($rtype, $t)],
        'ping', 'trace', 'mtr' => [lg_junos_command($rtype, $t) . lg_junos_source_opt($rtype, $t, $router)],
        'aspath', 'asn' => [
            'show route aspath-regex "' . lg_junos_aspath_regex($rtype, $t) . '" table inet.0 terse',
            'show route aspath-regex "' . lg_junos_aspath_regex($rtype, $t) . '" table inet6.0 terse',
        ],
    };
}

/** Forma inviata al router: le risposte lette come dati si chiedono in JSON. */
function lg_junos_wire(string $rtype, string $cmd): string
{
    return in_array($rtype, ['route', 'summary'], true) ? $cmd . ' | display json' : $cmd;
}

/** Riga di comando mostrata sopra il risultato. */
function lg_junos_display(string $rtype, array $t, array $router): string
{
    return match ($rtype) {
        'summary' => 'show bgp summary',
        'route' => lg_junos_command($rtype, $t),
        'ping', 'trace', 'mtr' => lg_junos_command($rtype, $t) . lg_junos_source_opt($rtype, $t, $router),
        'aspath', 'asn' => 'show route aspath-regex "' . lg_junos_aspath_regex($rtype, $t) . '" terse (inet.0 and inet6.0)',
    };
}

/** Il router ha rifiutato il comando (utente limitato, sintassi). */
function lg_junos_refused(string $out): bool
{
    $first = ltrim($out);
    return str_starts_with($first, 'error:') || str_contains($first, 'syntax error');
}

// ---------------------------------------------------------------- show route (JSON)

function lg_junos_d(array $x, string $k): ?string
{
    $v = $x[$k][0]['data'] ?? null;
    return is_string($v) ? html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
}

/**
 * Next hop scelto (per la vista detail, che lo mostra solo per i vicini eBGP con indirizzo pubblico).
 * Vale solo quello che Junos marca come scelto: con `protect core` il JSON del percorso attivo riporta
 * soltanto il next hop di riserva (l'altro router, indirizzo interno) senza marcatore, e non va mostrato.
 */
function lg_junos_nexthop(array $e): ?string
{
    foreach ($e['nh'] ?? [] as $nh) {
        $to = is_array($nh) ? ($nh['to'][0]['data'] ?? null) : null;
        if (is_string($to) && filter_var($to, FILTER_VALIDATE_IP) !== false && isset($nh['selected-next-hop'])) {
            return $to;
        }
    }
    return null;
}

/** Riduce il JSON di Junos ai soli campi pubblicabili. null = risposta non valida. */
function lg_junos_parse_route(string $json): ?array
{
    $j = json_decode($json, true, 128);
    if (!is_array($j) || !isset($j['route-information'][0]) || !is_array($j['route-information'][0])) {
        return null;
    }
    $out = [];
    foreach ($j['route-information'][0]['route-table'] ?? [] as $tbl) {
        foreach ((is_array($tbl) ? $tbl['rt'] ?? [] : []) as $rt) {
            if (!is_array($rt)) {
                continue;
            }
            $entries = [];
            foreach ($rt['rt-entry'] ?? [] as $e) {
                if (!is_array($e)) {
                    continue;
                }
                $comms = [];
                foreach ($e['communities'][0]['community'] ?? [] as $cm) {
                    if (is_array($cm) && is_string($cm['data'] ?? null)) {
                        $comms[] = $cm['data'];
                    }
                }
                // Solo la prima riga: alcuni instradamenti aggiungono "AS path: Recorded" su una riga a sé.
                $asp = explode("\n", (string)lg_junos_d($e, 'as-path'))[0];
                $asp = trim((string)preg_replace('/^\s*AS path:\s*/', '', preg_replace('/\s+/', ' ', $asp)));
                $entries[] = [
                    'active'   => lg_junos_d($e, 'active-tag') === '*',
                    'proto'    => lg_junos_d($e, 'protocol-name') ?? '',
                    'aspath'   => $asp,
                    'lp'       => lg_junos_d($e, 'local-preference'),
                    'discard'  => lg_junos_d($e, 'nh-type') === 'Discard',
                    'inactive' => lg_junos_d($e, 'inactive-reason'),
                    'rpki'     => lg_junos_d($e, 'validation-state'),
                    'age'      => lg_junos_d($e, 'age'),
                    'comms'    => $comms,
                    // solo per decidere se attribuire i feed: mai mostrato
                    'peer'     => lg_junos_d($e, 'peer-id') ?? lg_junos_d($e, 'gateway'),
                    'pref'     => lg_junos_d($e, 'preference'),
                    'med'      => lg_junos_d($e, 'metric'),
                    'peer_as'  => ctype_digit((string)lg_junos_d($e, 'peer-as')) ? (int)lg_junos_d($e, 'peer-as') : null,
                    'nexthop'  => lg_junos_nexthop($e),
                    'flags'    => array_values(array_filter(array_map(
                        fn($f) => is_array($f) && is_string($f['data'] ?? null) ? $f['data'] : null, $e['bgp-rt-flag'] ?? []))),
                ];
            }
            $out[] = [
                'prefix'  => (lg_junos_d($rt, 'rt-destination') ?? '?') . '/' . (lg_junos_d($rt, 'rt-prefix-length') ?? '?'),
                'entries' => $entries,
            ];
        }
    }
    return $out;
}

// ---------------------------------------------------------------- show bgp summary (JSON)

/** Una riga per sessione BGP, senza filtri: quali sessioni mostrare lo decide il codice comune. null = risposta non valida. */
function lg_junos_parse_summary(string $json): ?array
{
    $j = json_decode($json, true, 128);
    $peers = is_array($j) ? ($j['bgp-information'][0]['bgp-peer'] ?? null) : null;
    if (!is_array($peers)) {
        return null;
    }
    $rows = [];
    foreach ($peers as $p) {
        if (!is_array($p)) {
            continue;
        }
        $addr = (string)lg_junos_d($p, 'peer-address');
        $bin = @inet_pton(preg_replace('/\+[0-9]+$/', '', $addr)); // Junos può aggiungere +porta
        $af = str_contains($addr, ':') ? 6 : 4;
        $pfx = [null, null, null];
        foreach ($p['bgp-rib'] ?? [] as $rib) {
            if (is_array($rib) && lg_junos_d($rib, 'name') === lg_junos_table($af)) {
                $pfx = [lg_junos_d($rib, 'active-prefix-count'), lg_junos_d($rib, 'received-prefix-count'), lg_junos_d($rib, 'accepted-prefix-count')];
            }
        }
        $rows[] = [
            'as'       => (int)(lg_junos_d($p, 'peer-as') ?? 0),
            'addr'     => $bin !== false ? (string)inet_ntop($bin) : '',
            'af'       => $af,
            'state'    => lg_junos_d($p, 'peer-state') ?? '?',
            'up'       => lg_junos_d($p, 'elapsed-time') ?? '',
            'active'   => $pfx[0],
            'received' => $pfx[1],
            'accepted' => $pfx[2],
        ];
    }
    return $rows;
}

// ---------------------------------------------------------------- show route ... terse (testo)

/** Righe dell'output terse di show route: prefisso, attivo, stato RPKI, protocollo, AS path. */
function lg_junos_parse_paths(string $txt): array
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

// ---------------------------------------------------------------- traceroute e mtr (testo)

/** Indirizzi dei salti di un report mtr, come sono scritti: li ricontrolla il codice comune. */
function lg_junos_mtr_addresses(string $out): array
{
    $addrs = [];
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^\s*[0-9]{1,2}\.\s+([0-9a-fA-F.:]{2,45})\s/', $line, $m)) {
            $addrs[] = $m[1];
        }
    }
    return $addrs;
}

/** Una sola sessione per l'AS d'origine di tutti i salti: show route <ip> ... active-path terse. */
function lg_junos_mtr_lookup(array $hops): ?string
{
    $cmds = [];
    foreach ($hops as $t) {
        if (preg_match('/^[0-9a-f.:]+$/D', $t['ip'])) {
            $cmds[] = 'show route ' . $t['ip'] . ' table ' . lg_junos_table($t['af']) . ' active-path terse';
        }
    }
    return $cmds ? implode('; ', $cmds) : null;
}

/** Righe del report di traceroute monitor: un salto per riga, host null se nessuno ha risposto. */
function lg_junos_parse_mtr(string $report): array
{
    $hops = [];
    foreach (explode("\n", $report) as $line) {
        if (preg_match('/^\s*([0-9]{1,2})\.\s+(\S+)\s+([0-9.]+)%?\s+([0-9]+)\s+([0-9.]+)\s+([0-9.]+)\s+([0-9.]+)\s+([0-9.]+)\s+([0-9.]+)\s*$/D', $line, $m)) {
            $hops[] = ['n' => (int)$m[1], 'host' => $m[2] === '???' ? null : $m[2], 'loss' => (float)$m[3], 'sent' => (int)$m[4],
                       'last' => $m[5], 'avg' => $m[6], 'best' => $m[7], 'worst' => $m[8], 'stdev' => $m[9]];
        }
    }
    return $hops;
}

/** Traceroute: dopo l'escape, ogni "[AS n]" diventa ciò che $asn restituisce per quel numero. */
function lg_junos_trace_enrich(string $escaped, callable $asn): string
{
    return (string)preg_replace_callback('/\[AS\s+([0-9]{1,10})\]/',
        fn($m) => '[' . $asn((int)$m[1]) . ']', $escaped);
}

return [
    'name'          => 'Junos',
    'types'         => ['summary', 'route', 'aspath', 'asn', 'ping', 'trace', 'mtr'],
    'aspath_help'   => ['Junos AS path regular expression', 'e.g. ^64496 64499$ or .* 64499$'],
    'aspath_syntax' => 'AS numbers are separated by spaces; <code>^</code> and <code>$</code> anchor the start (the neighbor) and the end (the origin), '
        . '<code>.</code> is any AS and <code>*</code> repeats the previous term.',
    'table'         => lg_junos_table(...),
    'commands'      => lg_junos_commands(...),
    'wire'          => lg_junos_wire(...),
    'display'       => lg_junos_display(...),
    'refused'       => lg_junos_refused(...),
    'parse_route'   => lg_junos_parse_route(...),
    'parse_summary' => lg_junos_parse_summary(...),
    'parse_paths'   => lg_junos_parse_paths(...),
    'mtr_addresses' => lg_junos_mtr_addresses(...),
    'mtr_lookup'    => lg_junos_mtr_lookup(...),
    'parse_mtr'     => lg_junos_parse_mtr(...),
    'trace_enrich'  => lg_junos_trace_enrich(...),
];
