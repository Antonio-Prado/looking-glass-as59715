<?php
// Driver dei router: il punto in cui il looking glass smette di sapere con quale sistema parla.
//
// Ogni router usa un driver, scelto in config.php: chiave 'driver' del router, altrimenti chiave
// 'driver' generale, altrimenti 'junos'. Un driver è il file app/drivers/<nome>.php, che
// restituisce un array con queste chiavi (app/drivers/junos.php è l'esempio completo):
//
//   name           nome del sistema, per i messaggi
//   types          tipi di domanda che il sistema sa eseguire, tra:
//                  summary, route, aspath, asn, ping, trace, mtr
//   aspath_help    [descrizione, esempio] dell'argomento di as-path-regex (testo semplice)
//   aspath_syntax  frase della guida sulla sintassi della regex (HTML scritto nel driver)
//   table          fn(int $af): string            nome della tabella, per «No route … in table …»
//   commands       fn(string $tipo, array $t, array $router): string[]
//                                                 comandi da eseguire, nell'ordine, come li
//                                                 scriverebbe un operatore
//   wire           fn(string $tipo, string $cmd): string
//                                                 forma inviata al router (es. con l'uscita in JSON)
//   display        fn(string $tipo, array $t, array $router): string
//                                                 riga di comando mostrata sopra il risultato
//   refused        fn(string $out): bool          il router ha rifiutato il comando
//   parse_route    fn(string $out): ?array        tipo route   -> prefissi con i loro percorsi
//   parse_summary  fn(string $out): ?array        tipo summary -> una riga per sessione BGP
//   parse_paths    fn(string $out): array         tipi aspath/asn e ricerca AS dei salti -> percorsi
//   mtr_addresses  fn(string $out): string[]      indirizzi dei salti di un report mtr, come scritti
//   mtr_lookup     fn(array $salti): ?string      comando per l'AS d'origine dei salti (null = nessuno)
//   parse_mtr      fn(string $report): array      tipo mtr -> una riga per salto
//   trace_enrich   fn(string $escaped, callable $asn): string
//                                                 traceroute già reso innocuo: sostituisce i numeri
//                                                 di AS con $asn(int), e non inserisce altro
//
// $t è l'argomento già convalidato (lg_parse_for): per route/ping/trace/mtr ['ip', 'len', 'af'],
// per aspath ['re'], per asn ['asn']. $router è la voce di config.php del router.
//
// Righe neutre:
//   parse_route    [['prefix' => '8.8.8.0/24', 'entries' => [[
//                    'active' bool, 'proto' string, 'aspath' string, 'lp' ?string, 'discard' bool,
//                    'inactive' ?string, 'rpki' ?string, 'age' ?string, 'comms' string[],
//                    'peer' ?string (mai mostrato), 'pref' ?string, 'med' ?string, 'peer_as' ?int,
//                    'nexthop' ?string, 'flags' string[]]]]]
//   parse_summary  [['as' int, 'addr' string (canonico, mai mostrato), 'af' 4|6, 'state' string
//                    ('Established' se attiva), 'up' string, 'active' ?string, 'received' ?string,
//                    'accepted' ?string]]
//   parse_paths    [['table' string, 'prefix' string, 'active' bool, 'v' 'V'|'I'|'N'|altro
//                    (RPKI secondo il router: valido, non valido, sconosciuto, non verificato),
//                    'proto' string, 'aspath' string]]
//   parse_mtr      [['n' int, 'host' ?string (null = nessuna risposta), 'loss' float (percento),
//                    'sent' int, 'last', 'avg', 'best', 'worst', 'stdev' string (ms)]]
// 'aspath' è sempre l'elenco degli AS separati da spazi, dal vicino all'origine, seguito dal
// codice d'origine BGP (I, E oppure ?): es. "6762 15169 I".
//
// Sicurezza: la convalida comune garantisce l'alfabeto dei valori, non il modo in cui un sistema
// li interpreta. Il driver ricontrolla ogni testo che mette in un comando e lo racchiude come
// richiede il suo sistema; il runner rifiuta comunque comandi che non siano una riga di caratteri
// ASCII stampabili, lunga al massimo LG_WIRE_MAX.
declare(strict_types=1);

const LG_DRIVER_KEYS = ['name', 'types', 'aspath_help', 'aspath_syntax', 'table', 'commands', 'wire', 'display', 'refused',
                        'parse_route', 'parse_summary', 'parse_paths', 'mtr_addresses', 'mtr_lookup', 'parse_mtr', 'trace_enrich'];

/** Nome del driver di un router (senza router: quello generale). */
function lg_driver_name(?array $router = null): string
{
    $name = $router['driver'] ?? lg_cfg()['driver'] ?? 'junos';
    if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name)) {
        throw new RuntimeException('nome di driver non valido');
    }
    return $name;
}

/** Controlla che un driver abbia tutte le chiavi del contratto. */
function lg_driver_check(string $name, mixed $d): array
{
    foreach (LG_DRIVER_KEYS as $k) {
        if (!is_array($d) || !isset($d[$k])) {
            throw new RuntimeException("driver $name: manca $k");
        }
    }
    return $d;
}

/**
 * Driver per nome: caricato una volta da app/drivers/<nome>.php, rifiutato se manca una chiave.
 * Con $set (nei test) si registra un driver senza file, come le ricerche finte di lg_enrich().
 */
function lg_driver_load(string $name, ?array $set = null): array
{
    static $loaded = [];
    if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name)) {
        throw new RuntimeException('nome di driver non valido');
    }
    if ($set !== null) {
        return $loaded[$name] = lg_driver_check($name, $set);
    }
    if (!isset($loaded[$name])) {
        $file = __DIR__ . '/drivers/' . $name . '.php';
        if (!is_file($file)) {
            throw new RuntimeException("driver $name: file mancante");
        }
        $loaded[$name] = lg_driver_check($name, require $file);
    }
    return $loaded[$name];
}

/** Driver di un router (senza router: quello generale). */
function lg_driver(?array $router = null): array
{
    return lg_driver_load(lg_driver_name($router));
}

/** Il sistema del router sa eseguire questo tipo di domanda? */
function lg_driver_supports(string $rtype, ?array $router = null): bool
{
    return in_array($rtype, lg_driver($router)['types'], true);
}

/**
 * Ultimo controllo comune prima del router: una riga di soli caratteri ASCII stampabili.
 * Il limite di lunghezza sta ben sopra il comando più lungo che il looking glass produce: la ricerca
 * degli AS di 30 salti IPv6 scritti per esteso, circa 2.500 caratteri con Junos.
 */
const LG_WIRE_MAX = 8192;

function lg_wire_ok(mixed $cmd): bool
{
    return is_string($cmd) && (bool)preg_match('/^[\x20-\x7e]{1,' . LG_WIRE_MAX . '}$/D', $cmd);
}

// ---------------------------------------------------------------- comandi

/** Comando di un tipo con indirizzo (route, ping, trace, mtr), senza le opzioni del singolo router. */
function lg_command(string $type, array $t): string
{
    return (lg_driver()['commands'])($type, $t, [])[0];
}

function lg_remote_command(string $type, string $cmd, ?array $router = null): string
{
    return (lg_driver($router)['wire'])($type, $cmd);
}

/** Comandi senza la forma per il router, nell'ordine in cui il runner li esegue. */
function lg_router_commands(string $rtype, array $t, string $rid = ''): array
{
    $router = lg_cfg()['routers'][$rid] ?? [];
    return (lg_driver($router)['commands'])($rtype, $t, $router);
}

/** Riga di comando mostrata sopra il risultato. */
function lg_display_command(string $type, array $t, string $rid = ''): string
{
    if ($type === 'rpki') {
        return 'rpki check ' . $t['prefix'] . ' AS' . $t['asn'] . ' (' . lg_as() . ' RPKI validator)';
    }
    $router = lg_cfg()['routers'][$rid] ?? [];
    return (lg_driver($router)['display'])(LG_ROUTER_TYPE[$type], $t, $router);
}

/** Descrizione ed esempio dell'argomento di ogni comando: quelli della regex li dà il driver generale. */
function lg_arg_help(): array
{
    return ['aspath' => lg_driver()['aspath_help']] + LG_ARG_HELP;
}

// ---------------------------------------------------------------- risposte

function lg_router_refused(string $out, ?array $router = null): ?string
{
    if ((lg_driver($router)['refused'])($out)) {
        error_log('lg: rifiutato dal router: ' . substr(ltrim($out), 0, 200));
        return '<p class="err">The router refused the query.</p>';
    }
    return null;
}

function lg_route_parse(string $out, ?array $router = null): ?array
{
    return (lg_driver($router)['parse_route'])($out);
}

function lg_parse_terse(string $txt, ?array $router = null): array
{
    return (lg_driver($router)['parse_paths'])($txt);
}

/** Indirizzi pubblici dei salti di un report mtr, in ordine, senza doppioni, al massimo 30. */
function lg_mtr_hops(string $out, ?array $router = null): array
{
    $hops = [];
    foreach ((lg_driver($router)['mtr_addresses'])($out) as $addr) {
        $p = is_string($addr) ? lg_parse_target($addr, false) : 'no'; // pubblico e in forma canonica, altrimenti scartato
        if (is_array($p) && !isset($hops[$p['ip']])) {
            $hops[$p['ip']] = $p;
        }
    }
    return array_slice(array_values($hops), 0, 30);
}

/** Comando per l'AS d'origine di tutti i salti, in una sola sessione. */
function lg_mtr_lookup_command(array $hops, ?array $router = null): ?string
{
    return (lg_driver($router)['mtr_lookup'])($hops);
}

/** Traceroute: dopo l'escape, ogni numero di AS diventa un AS con bandiera e tooltip. */
function lg_enrich_trace(string $escaped, ?array $router = null): string
{
    return (lg_driver($router)['trace_enrich'])($escaped, lg_render_asn(...));
}
