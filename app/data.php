<?php
// Dati di contorno del looking glass: nomi e paesi degli AS (RIPE asn.txt), ASPA e ROA
// (Routinator di AS59715), significato delle community (AS59715, ben note, NLNOG).
//
// - Le fonti esterne (RIPE, Routinator) si interrogano solo dal timer lg-refresh
//   (app/refresh.php), mai per una visita: la pagina legge il database SQLite.
//   Unica eccezione: la validità ROA si chiede al Routinator di AS59715 al momento,
//   con tempo massimo e cache.
// - Ogni ricerca ha tre esiti: trovato, assente, non verificato (null). Un errore o un
//   timeout non diventa mai "nessun ROA" o "nessun ASPA".
// - I testi che arrivano da fuori (nomi degli AS, descrizioni NLNOG) sono di terzi:
//   si tagliano e si escapano sempre.
declare(strict_types=1);

const LG_TXT_MAX = 200;

/** Ripulisce un testo di terzi: niente caratteri di controllo, lunghezza massima. */
function lg_clean_text(string $s, int $max = LG_TXT_MAX): string
{
    $s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
    $s = trim((string)preg_replace('/\s+/u', ' ', $s));
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
}

/** AS privati, riservati o di documentazione: niente bandiera né ricerche. */
function lg_asn_reserved(int $asn): bool
{
    return $asn === 0 || $asn === 23456 || ($asn >= 64496 && $asn <= 65551)
        || ($asn >= 4200000000 && $asn <= 4294967295);
}

// ---------------------------------------------------------------- lettura (pagina)

function lg_db(): ?PDO
{
    static $db = false;
    if ($db !== false) {
        return $db;
    }
    $db = null;
    $path = lg_cfg()['data_db'];
    if (!is_file($path)) {
        return null;
    }
    try {
        $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA query_only = ON');
        $db->exec('PRAGMA busy_timeout = 2000');
    } catch (Throwable $e) {
        error_log('lg: database dati non apribile: ' . $e->getMessage());
        $db = null;
    }
    return $db;
}

function lg_db_meta(string $k): ?string
{
    $db = lg_db();
    if ($db === null) {
        return null;
    }
    try {
        $st = $db->prepare('SELECT v FROM meta WHERE k = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Le ricerche usate dalla pagina, in un solo posto: i test le sostituiscono.
 *  asinfo(int)            -> ['name' => ..., 'cc' => ...] | null (sconosciuto o non verificato)
 *  aspa(int)              -> list<int> fornitori | false (nessun ASPA) | null (non verificato)
 *  comm(string)           -> descrizione NLNOG | null
 *  roa(string, int)       -> ['state' => valid|invalid|not-found, 'matched' => [...], ...] | null
 *  sources()              -> date delle fonti, per il piè di pagina
 */
function lg_enrich_default(): array
{
    $c = lg_cfg();
    return [
        'asinfo' => function (int $asn): ?array {
            $db = lg_db();
            if ($db === null || lg_asn_reserved($asn)) {
                return null;
            }
            try {
                $st = $db->prepare('SELECT name, cc FROM asn WHERE asn = ?');
                $st->execute([$asn]);
                $r = $st->fetch(PDO::FETCH_ASSOC);
                return $r ? ['name' => (string)$r['name'], 'cc' => (string)$r['cc']] : null;
            } catch (Throwable) {
                return null;
            }
        },
        'aspa' => function (int $asn) use ($c): array|false|null {
            $db = lg_db();
            $t = (int)(lg_db_meta('aspa_fetched') ?? 0);
            if ($db === null || $t < time() - $c['aspa_max_age']) {
                return null; // dati assenti o vecchi: non verificato
            }
            try {
                $st = $db->prepare('SELECT providers FROM aspa WHERE customer = ?');
                $st->execute([$asn]);
                $p = $st->fetchColumn();
                if ($p === false) {
                    return false;
                }
                return array_values(array_filter(array_map('intval', explode(',', (string)$p))));
            } catch (Throwable) {
                return null;
            }
        },
        'comm' => function (string $comm): ?string {
            return lg_comm_lookup_db($comm);
        },
        'roa' => function (string $prefix, int $origin): ?array {
            return lg_roa_lookup($prefix, $origin);
        },
        'sources' => function (): array {
            return [
                'asn'   => lg_db_meta('asn_fetched'),
                'aspa'  => lg_db_meta('aspa_generated'),
                'aspa_fetched' => lg_db_meta('aspa_fetched'),
                'nlnog' => lg_db_meta('comm_source'),
            ];
        },
    ];
}

/** Community nel dizionario NLNOG: prima esatta, poi i modelli dello stesso AS. */
function lg_comm_lookup_db(string $comm): ?string
{
    if (!preg_match('/^[0-9]+(:[0-9]+){1,2}$/D', $comm)) {
        return null;
    }
    $db = lg_db();
    if ($db === null) {
        return null;
    }
    try {
        $st = $db->prepare('SELECT descr FROM comm_exact WHERE comm = ?');
        $st->execute([$comm]);
        $d = $st->fetchColumn();
        if ($d !== false) {
            return (string)$d;
        }
        $parts = explode(':', $comm);
        $st = $db->prepare('SELECT parts, descr FROM comm_pat WHERE asn = ? AND nparts = ?');
        $st->execute([(int)$parts[0], count($parts)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pp = json_decode((string)$row['parts'], true);
            if (is_array($pp) && lg_comm_pattern_match($pp, $parts)) {
                return (string)$row['descr'];
            }
        }
    } catch (Throwable) {
        return null;
    }
    return null;
}

/**
 * Confronta le parti di una community con un modello NLNOG già scomposto:
 * cifre esatte, "nnn" = un numero qualsiasi, "x" = una cifra, "a-b" = intervallo.
 * Ogni parte è ancorata: 6762:30 non corrisponde a 6762:300.
 */
function lg_comm_pattern_match(array $pattern, array $parts): bool
{
    if (count($pattern) !== count($parts)) {
        return false;
    }
    foreach ($pattern as $i => $p) {
        $v = $parts[$i];
        if (!is_string($p)) {
            return false;
        }
        if (ctype_digit($p)) {
            if ($p !== $v) {
                return false;
            }
        } elseif ($p === 'nnn') {
            if (!ctype_digit($v)) {
                return false;
            }
        } elseif (preg_match('/^([0-9]+)-([0-9]+)$/D', $p, $m)) {
            if (!ctype_digit($v) || (int)$v < (int)$m[1] || (int)$v > (int)$m[2]) {
                return false;
            }
        } elseif (preg_match('/^[0-9x]+$/D', $p)) {
            if (!preg_match('/^' . str_replace('x', '[0-9]', $p) . '$/D', $v)) {
                return false;
            }
        } else {
            return false;
        }
    }
    return true;
}

/**
 * Da dove vengono le validità ROA e l'elenco ASPA:
 *   own     'rpki_api' in config.php: il validatore della rete (Routinator, o altro con la stessa interfaccia)
 *   public  'rpki_api' vuoto e 'rpki_public' con un indirizzo: il servizio pubblico di Cloudflare, a cui il
 *           server (non il visitatore) manda prefisso e AS di origine di ogni validità chiesta
 *   none    nessuno dei due: ROA e ASPA restano «not checked»
 * Senza la chiave 'rpki_public' vale none: un'installazione che aggiorna il codice non comincia a chiamare un
 * servizio esterno senza che qualcuno lo abbia scritto nella sua configurazione.
 */
function lg_rpki_source(): array
{
    $c = lg_cfg();
    $api = is_string($c['rpki_api'] ?? null) ? trim($c['rpki_api']) : '';
    if ($api !== '') {
        return ['kind' => 'own', 'url' => rtrim($api, '/'), 'timeout' => (float)$c['rpki_timeout'], 'budget' => (float)$c['enrich_budget']];
    }
    $p = $c['rpki_public'] ?? null;
    $url = is_array($p) && is_string($p['url'] ?? null) ? trim($p['url']) : '';
    if ($url === '') {
        return ['kind' => 'none', 'url' => '', 'timeout' => 0.0, 'budget' => 0.0];
    }
    $num = fn(string $k, float $min, float $default): float => is_int($p[$k] ?? null) || is_float($p[$k] ?? null) ? max($min, (float)$p[$k]) : $default;
    return ['kind' => 'public', 'url' => $url, 'timeout' => $num('timeout', 0.5, 3.0), 'budget' => $num('budget', 1.0, 6.0)];
}

/** Come la pagina chiama chi risponde sulle validità: il validatore della rete o quello pubblico. */
function lg_rpki_name(): string
{
    return match (lg_rpki_source()['kind']) {
        'own'    => lg_as() . ' RPKI validator',
        'public' => 'Cloudflare RPKI validator',
        default  => 'no RPKI validator',
    };
}

/** Frase per una validità che non si è potuta chiedere o non è arrivata. */
function lg_rpki_unanswered(): string
{
    return lg_rpki_source()['kind'] === 'none'
        ? 'This looking glass has no RPKI validator.'
        : 'The ' . lg_rpki_name() . ' did not answer in time.';
}

/**
 * Risposta del servizio pubblico (GraphQL del portale RPKI di Cloudflare) a una domanda di validità, nella
 * forma di lg_roa_lookup. null = non verificato: ogni risposta che non sia esattamente uno dei tre stati, con
 * i ROA che lo spiegano, vale come nessuna risposta (il servizio risponde 200 anche quando sbaglia).
 */
function lg_parse_public_validity(string $body, string $prefix, int $origin): ?array
{
    $j = json_decode($body, true);
    if (!is_array($j) || isset($j['errors']) || !is_array($j['data']['validation'] ?? null)) {
        return null;
    }
    $v = $j['data']['validation'];
    $state = ['Valid' => 'valid', 'Invalid' => 'invalid', 'NotFound' => 'not-found'][is_string($v['state'] ?? null) ? $v['state'] : ''] ?? null;
    if ($state === null || !is_array($v['covering'] ?? null) || !preg_match('~/([0-9]{1,3})$~D', $prefix, $m)) {
        return null;
    }
    $len = (int)$m[1];
    $res = ['state' => $state, 'matched' => [], 'unmatched_as' => [], 'unmatched_length' => []];
    $count = ['matched' => 0, 'unmatched_as' => 0, 'unmatched_length' => 0];
    foreach ($v['covering'] as $x) {
        $asn = $x['asn'] ?? null;
        $p = $x['prefix']['prefix'] ?? null;
        $max = $x['prefix']['maxLength'] ?? null;
        if (!is_array($x) || !(is_int($asn) || is_float($asn)) || $asn < 0 || $asn > 4294967295 || (float)(int)$asn !== (float)$asn
            || !is_string($p) || !preg_match('~^[0-9a-f.:]+/[0-9]{1,3}$~D', $p) || !is_int($max) || $max < 0 || $max > 128) {
            return null; // un ROA illeggibile: meglio nessuna risposta che una mezza
        }
        $k = (int)$asn !== $origin ? 'unmatched_as' : ($max < $len ? 'unmatched_length' : 'matched');
        $count[$k]++;
        if (count($res[$k]) < 20) {
            $res[$k][] = ['asn' => (int)$asn, 'prefix' => $p, 'max' => $max];
        }
    }
    $expected = $count['matched'] > 0 ? 'valid' : ($count['unmatched_as'] + $count['unmatched_length'] > 0 ? 'invalid' : 'not-found');
    return $state === $expected ? $res : null;
}

/** Validità ROA di (prefisso, origine) dal validatore della rete o da quello pubblico, con cache e tempo massimo. */
function lg_roa_lookup(string $prefix, int $origin): ?array
{
    $c = lg_cfg();
    $src = lg_rpki_source();
    if ($src['kind'] === 'none') {
        return null;
    }
    if ($origin <= 0 || $origin > 4294967295 || lg_asn_reserved($origin)) {
        return null;
    }
    if (!preg_match('~^([0-9a-f.:]+)/([0-9]{1,3})$~D', $prefix, $m)
        || filter_var($m[1], FILTER_VALIDATE_IP) === false
        || (int)$m[2] > (str_contains($m[1], ':') ? 128 : 32)) {
        return null;
    }
    $key = 'roa|' . $origin . '|' . $prefix;
    $cached = lg_cache_get($key, $c['enrich_ttl']);
    if ($cached !== null && is_array($cached['out'] ?? null)) {
        return $cached['out'];
    }
    static $deadline = null;
    $deadline ??= microtime(true) + $src['budget'];
    $left = $deadline - microtime(true);
    if ($left <= 0.2) {
        return null; // tempo finito: non verificato
    }
    if ($src['kind'] === 'public') {
        // prefisso e origine sono già stati controllati qui sopra: nella domanda entrano solo cifre, lettere esadecimali, '.', ':' e '/'
        $q = '{ validation(prefix: "' . $prefix . '", asn: ' . $origin . ') { state covering { asn prefix { prefix maxLength } } } }';
        $body = lg_http_get($src['url'], min($src['timeout'], $left), 1 << 20, (string)json_encode(['query' => $q]));
        $res = $body === null ? null : lg_parse_public_validity($body, $prefix, $origin);
        if ($res !== null) {
            lg_cache_put($key, ['t' => time(), 'out' => $res]);
        }
        return $res;
    }
    $url = $src['url'] . '/api/v1/validity/AS' . $origin . '/' . $prefix;
    $body = lg_http_get($url, min($src['timeout'], $left), 1 << 20);
    $j = $body === null ? null : json_decode($body, true);
    $v = $j['validated_route']['validity'] ?? null;
    if (!is_array($v) || !in_array($v['state'] ?? null, ['valid', 'invalid', 'not-found'], true)) {
        return null;
    }
    $vrps = function ($list): array {
        $out = [];
        foreach (is_array($list) ? $list : [] as $x) {
            if (is_array($x) && preg_match('/^AS([0-9]+)$/D', (string)($x['asn'] ?? ''), $a)
                && preg_match('~^[0-9a-f.:]+/[0-9]{1,3}$~D', (string)($x['prefix'] ?? ''))) {
                $out[] = ['asn' => (int)$a[1], 'prefix' => (string)$x['prefix'], 'max' => (int)($x['max_length'] ?? 0)];
            }
        }
        return array_slice($out, 0, 20);
    };
    $res = [
        'state'            => $v['state'],
        'matched'          => $vrps($v['VRPs']['matched'] ?? []),
        'unmatched_as'     => $vrps($v['VRPs']['unmatched_as'] ?? []),
        'unmatched_length' => $vrps($v['VRPs']['unmatched_length'] ?? []),
    ];
    lg_cache_put($key, ['t' => time(), 'out' => $res]);
    return $res;
}

/** Come il looking glass si presenta ai servizi a cui chiede dati: 'http_ua' in config.php, o il numero di AS e l'indirizzo pubblico. */
function lg_http_ua(): string
{
    $c = lg_cfg();
    $ua = is_string($c['http_ua'] ?? null) ? trim($c['http_ua']) : '';
    if ($ua === '') {
        $url = is_string($c['public_url'] ?? null) ? trim($c['public_url']) : '';
        $ua = lg_as() . '-looking-glass' . ($url !== '' ? ' (+' . $url . ')' : '');
    }
    return substr((string)preg_replace('/[^\x20-\x7e]/', '', $ua), 0, 200);
}

/** GET via curl (POST con un corpo JSON se $json non è null), solo HTTPS, tempo e dimensione massimi. null = errore. */
function lg_http_get(string $url, float $timeout, int $maxBytes, ?string $json = null): ?string
{
    if (!str_starts_with($url, 'https://') || !function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    $buf = '';
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'https');
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS_STR, 'https');
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT_MS => (int)max(200, min(5000, $timeout * 1000)),
        CURLOPT_TIMEOUT_MS     => (int)max(300, $timeout * 1000),
        CURLOPT_USERAGENT      => lg_http_ua(),
        CURLOPT_WRITEFUNCTION  => function ($ch, string $data) use (&$buf, $maxBytes): int {
            if (strlen($buf) + strlen($data) > $maxBytes) {
                return 0; // troppo grande: interrompe
            }
            $buf .= $data;
            return strlen($data);
        },
    ]);
    if ($json !== null) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json']]);
    }
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($ok === false || $code !== 200) {
        error_log('lg: ' . ($json === null ? 'GET ' : 'POST ') . preg_replace('~^(https://[^/]+).*~', '$1', $url) . " fallita (http $code): " . curl_error($ch));
        return null;
    }
    return $buf;
}

// ---------------------------------------------------------------- aggiornamento (timer)

/** Righe di asn.txt: "15169 GOOGLE - Google LLC, US". */
function lg_parse_asn_txt(string $txt): array
{
    $out = [];
    foreach (explode("\n", $txt) as $line) {
        if (!preg_match('/^([0-9]{1,10}) (.*)$/D', rtrim($line, "\r"), $m)) {
            continue;
        }
        $asn = (int)$m[1];
        $rest = $m[2];
        $cc = '';
        if (preg_match('/^(.*), ([A-Z]{2})$/D', $rest, $mm)) {
            [$rest, $cc] = [$mm[1], $mm[2]];
        }
        $out[$asn] = [lg_clean_text(rtrim($rest, ', '), 120), $cc];
    }
    return $out;
}

/** Elenco ASPA dal JSON di Routinator (?exclude=routeOrigins,routerKeys). */
function lg_parse_aspa_json(string $json): ?array
{
    $j = json_decode($json, true);
    if (!is_array($j) || !isset($j['aspas']) || !is_array($j['aspas'])) {
        return null;
    }
    $out = [];
    foreach ($j['aspas'] as $a) {
        if (!is_array($a) || !preg_match('/^AS([0-9]+)$/D', (string)($a['customer'] ?? ''), $m)) {
            continue;
        }
        $prov = [];
        foreach (is_array($a['providers'] ?? null) ? $a['providers'] : [] as $p) {
            if (preg_match('/^AS([0-9]+)$/D', (string)$p, $pm)) {
                $prov[] = (int)$pm[1];
            }
        }
        $out[(int)$m[1]] = $prov;
    }
    return ['aspas' => $out, 'generated' => (string)($j['metadata']['generatedTime'] ?? '')];
}

/**
 * Elenco ASPA dal servizio pubblico (GraphQL del portale RPKI di Cloudflare): un oggetto per ASPA pubblicato,
 * anche più d'uno per lo stesso cliente (i fornitori si sommano). null = risposta da non usare: un errore,
 * un oggetto illeggibile, o tanti oggetti quanti il limite chiesto (l'elenco potrebbe essere tagliato).
 */
function lg_parse_public_aspa(string $body, int $limit, int $now): ?array
{
    $j = json_decode($body, true);
    if (!is_array($j) || isset($j['errors']) || !is_array($j['data']['resource'] ?? null) || count($j['data']['resource']) >= $limit) {
        return null;
    }
    $ok = fn(mixed $n): bool => (is_int($n) || is_float($n)) && $n >= 0 && $n <= 4294967295 && (float)(int)$n === (float)$n;
    $out = [];
    foreach ($j['data']['resource'] as $a) {
        if (!is_array($a) || !$ok($a['asn'] ?? null) || !is_array($a['providers'] ?? null)) {
            return null;
        }
        // solo gli oggetti in vigore: non ritirati, già validi e non scaduti
        if (($a['state'] ?? '') !== 'ADDED' || (float)($a['validFrom'] ?? 0) > $now || (float)($a['validTo'] ?? 0) < $now) {
            continue;
        }
        $cust = (int)$a['asn'];
        $out[$cust] ??= [];
        foreach ($a['providers'] as $p) {
            if (!$ok($p)) {
                return null;
            }
            $out[$cust][(int)$p] = true;
        }
    }
    foreach ($out as $cust => $prov) {
        ksort($prov);
        $out[$cust] = array_keys($prov);
    }
    return ['aspas' => $out, 'generated' => ''];
}

/**
 * Un file NLNOG asN.txt: "comunità,descrizione". Tiene solo le voci la cui prima
 * parte è N (come fa NLNOG nella ricerca); le altre non sarebbero mai raggiunte.
 * Restituisce ['exact' => [comm => descr], 'pat' => [[nparts, parts[], descr], ...]].
 */
function lg_parse_nlnog_file(int $asn, string $txt): array
{
    $exact = [];
    $pat = [];
    foreach (explode("\n", $txt) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, ',')) {
            continue;
        }
        [$comm, $descr] = explode(',', $line, 2);
        $comm = strtolower(trim($comm));
        $descr = lg_clean_text($descr);
        if ($descr === '' || !preg_match('/^[0-9a-z-]+(:[0-9a-z-]+){1,2}$/D', $comm)) {
            continue; // estese e formati strani: saltate
        }
        $parts = explode(':', $comm);
        if ($parts[0] !== (string)$asn) {
            continue;
        }
        if (preg_match('/^[0-9]+(:[0-9]+){1,2}$/D', $comm)) {
            $exact[$comm] = $descr;
            continue;
        }
        foreach ($parts as $p) {
            if (!(ctype_digit($p) || $p === 'nnn' || preg_match('/^[0-9]+-[0-9]+$/D', $p) || preg_match('/^[0-9x]+$/D', $p))) {
                continue 2;
            }
        }
        $pat[] = [count($parts), $parts, $descr];
    }
    return ['exact' => $exact, 'pat' => $pat];
}

function lg_refresh_db(): PDO
{
    $path = lg_cfg()['data_db'];
    $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA busy_timeout = 10000');
    $db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS asn (asn INTEGER PRIMARY KEY, name TEXT, cc TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS aspa (customer INTEGER PRIMARY KEY, providers TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS comm_exact (comm TEXT PRIMARY KEY, descr TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS comm_pat (asn INTEGER, nparts INTEGER, parts TEXT, descr TEXT)');
    $db->exec('CREATE INDEX IF NOT EXISTS comm_pat_asn ON comm_pat (asn, nparts)');
    return $db;
}

function lg_meta_set(PDO $db, string $k, string $v): void
{
    $db->prepare('INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
}

/** Timer lg-refresh: ASPA ogni giro, asn.txt una volta al giorno, NLNOG quando cambia. */
function lg_refresh_main(array $argv): int
{
    $c = lg_cfg();
    $force = in_array('--force', $argv, true);
    $db = lg_refresh_db();
    $rc = 0;
    $get = function (string $k) use ($db): ?string {
        $st = $db->prepare('SELECT v FROM meta WHERE k = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    };

    // ASPA dal validatore della rete (Routinator) o da quello pubblico; senza nessuno dei due, niente da aggiornare
    $src = lg_rpki_source();
    $aspa = null;
    if ($src['kind'] === 'own') {
        $body = lg_http_get($src['url'] . '/json?exclude=routeOrigins,routerKeys', 30, 32 << 20);
        $aspa = $body === null ? null : lg_parse_aspa_json($body);
    } elseif ($src['kind'] === 'public') {
        $limit = 200000;
        $q = '{ resource(type: ASPA, limit: ' . $limit . ') { ... on ASPA { asn providers state validFrom validTo } } }';
        $body = lg_http_get($src['url'], 30, 32 << 20, (string)json_encode(['query' => $q]));
        $aspa = $body === null ? null : lg_parse_public_aspa($body, $limit, time());
    }
    if ($src['kind'] === 'none') {
        echo "ASPA: nessun validatore RPKI configurato, niente da aggiornare\n";
    } elseif ($aspa !== null && count($aspa['aspas']) >= $c['aspa_min_count']) {
        $db->beginTransaction();
        $db->exec('DELETE FROM aspa');
        $st = $db->prepare('INSERT INTO aspa (customer, providers) VALUES (?, ?)');
        foreach ($aspa['aspas'] as $cust => $prov) {
            $st->execute([$cust, implode(',', $prov)]);
        }
        lg_meta_set($db, 'aspa_fetched', (string)time());
        lg_meta_set($db, 'aspa_generated', $aspa['generated']);
        $db->commit();
        echo 'ASPA: ', count($aspa['aspas']), ' oggetti (', $src['kind'] === 'own' ? "Routinator {$aspa['generated']}" : 'servizio pubblico', ")\n";
    } else {
        echo "ASPA: aggiornamento non riuscito, restano i dati precedenti\n";
        $rc = 1;
    }

    // Nomi e paesi degli AS (RIPE asn.txt), una volta al giorno
    if ($force || (int)($get('asn_fetched') ?? 0) < time() - $c['asn_refresh']) {
        $body = lg_http_get($c['asn_source'], 120, 64 << 20);
        $rows = $body === null ? [] : lg_parse_asn_txt($body);
        if (count($rows) >= $c['asn_min_count']) {
            $db->beginTransaction();
            $db->exec('DELETE FROM asn');
            $st = $db->prepare('INSERT INTO asn (asn, name, cc) VALUES (?, ?, ?)');
            foreach ($rows as $asn => [$name, $cc]) {
                $st->execute([$asn, $name, $cc]);
            }
            lg_meta_set($db, 'asn_fetched', (string)time());
            $db->commit();
            echo 'AS: ', count($rows), " nomi\n";
        } else {
            echo "AS: aggiornamento non riuscito, restano i dati precedenti\n";
            $rc = 1;
        }
    }

    // Dizionario NLNOG copiato nel progetto (vendor/nlnog): si ricarica quando cambia
    $msg = lg_refresh_comms($db, $force);
    if ($msg !== null) {
        echo $msg, "\n";
    }
    return $rc;
}

/** Carica il dizionario NLNOG nel database se è cambiato (o con $force). Restituisce un riepilogo o null. */
function lg_refresh_comms(PDO $db, bool $force): ?string
{
    $c = lg_cfg();
    $files = glob($c['nlnog_dir'] . '/as*.txt') ?: [];
    $commit = trim((string)@file_get_contents(dirname($c['nlnog_dir']) . '/COMMIT'));
    $sig = hash('sha256', implode('|', array_map(fn($f) => basename($f) . ':' . filesize($f) . ':' . filemtime($f), $files)) . '|' . $commit);
    $st = $db->prepare('SELECT v FROM meta WHERE k = ?');
    $st->execute(['comm_sig']);
    if (!$force && $st->fetchColumn() === $sig) {
        return null;
    }
    $db->beginTransaction();
    $db->exec('DELETE FROM comm_exact');
    $db->exec('DELETE FROM comm_pat');
    $se = $db->prepare('INSERT OR REPLACE INTO comm_exact (comm, descr) VALUES (?, ?)');
    $sp = $db->prepare('INSERT INTO comm_pat (asn, nparts, parts, descr) VALUES (?, ?, ?, ?)');
    $ne = $np = 0;
    foreach ($files as $f) {
        if (!preg_match('/^as([0-9]+)\.txt$/D', basename($f), $m)) {
            continue;
        }
        $r = lg_parse_nlnog_file((int)$m[1], (string)file_get_contents($f));
        foreach ($r['exact'] as $comm => $d) {
            $se->execute([$comm, $d]);
            $ne++;
        }
        foreach ($r['pat'] as [$n, $parts, $d]) {
            $sp->execute([(int)$m[1], $n, json_encode($parts), $d]);
            $np++;
        }
    }
    lg_meta_set($db, 'comm_sig', $sig);
    lg_meta_set($db, 'comm_source', $commit);
    $db->commit();
    return "Community NLNOG: $ne esatte, $np modelli da " . count($files) . ' file';
}
