<?php
// Looking glass pubblico di AS59715: show route, ping e traceroute dai due router di confine.
//
// Regole di sicurezza (vedi README.md):
// - il comando per il router è costruito qui da un indirizzo già convalidato e
//   ricanonicalizzato con inet_ntop: il testo dell'utente non arriva mai al router;
// - ssh è eseguito con proc_open e argv in array: nessuna shell locale;
// - la chiave SSH è dell'utente lgssh: il sito (lg) passa dal runner via sudo, che
//   ricontrolla l'input. Chi esegue codice come lg ottiene solo i sei comandi fissi;
// - solo indirizzi pubblici (FILTER_FLAG_GLOBAL_RANGE), solo tabelle inet.0/inet6.0,
//   prefissi solo con `exact` (senza, un /8 restituisce decine di migliaia di righe);
// - dell'output di show route si mostrano solo campi scelti: niente next hop,
//   interfacce, peer o gateway interni;
// - una connessione SSH persistente per router, una domanda alla volta, limiti per
//   client e per router, cache di 60 s.
declare(strict_types=1);

require_once __DIR__ . '/commands.php';
require_once __DIR__ . '/driver.php';
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/enrich.php';
require_once __DIR__ . '/snapshots.php';
require_once __DIR__ . '/map.php';

/** Configurazione (app/config.php). Con $set, nei test, se ne usa un'altra senza toccare il file. */
function lg_cfg(?array $set = null): array
{
    static $c = null;
    if ($set !== null) {
        $c = $set;
    }
    return $c ??= require __DIR__ . '/config.php';
}

/**
 * Numero di AS della rete ('asn' in config.php): riconosce i vicini interni e le community proprie,
 * e compare nei testi della pagina. Non ha un valore di ripiego: senza, il looking glass non parte.
 */
function lg_asn(): int
{
    $n = lg_cfg()['asn'] ?? null;
    if (!is_int($n) || $n < 1 || $n > 4294967295) {
        throw new RuntimeException('config.php: asn mancante o non valido');
    }
    return $n;
}

/** «AS<numero>», come la rete è chiamata nei testi. */
function lg_as(): string
{
    return 'AS' . lg_asn();
}

/** Nome breve dell'operatore ('operator' in config.php; può mancare). Testo semplice: chi lo usa passa da h(). */
function lg_operator(): string
{
    $o = lg_cfg()['operator'] ?? '';
    return is_string($o) ? $o : '';
}

/** Nome con cui il sito si presenta: operatore e AS, o il solo AS. */
function lg_network_name(): string
{
    return (lg_operator() !== '' ? lg_operator() . ' – ' : '') . lg_as();
}

/**
 * Frase scritta dall'operatore in config.php ('texts'), per ciò che il codice non può sapere della rete.
 * Senza, vale la frase generica passata qui. Testo semplice: chi lo usa passa da h().
 */
function lg_text(string $key, string $default): string
{
    $t = lg_cfg()['texts'][$key] ?? null;
    return is_string($t) && $t !== '' ? $t : $default;
}

/** Fuso orario delle date mostrate ('timezone' in config.php), UTC se manca o non è valido. */
function lg_timezone(): string
{
    $tz = lg_cfg()['timezone'] ?? '';
    return is_string($tz) && in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

// ---------------------------------------------------------------- input

/** Azzera i bit di host di un indirizzo binario (4 o 16 byte). */
function lg_mask(string $bin, int $len): string
{
    $out = '';
    for ($i = 0, $n = strlen($bin); $i < $n; $i++) {
        $bits = max(0, min(8, $len - 8 * $i));
        $mask = $bits === 0 ? 0 : (0xFF << (8 - $bits)) & 0xFF;
        $out .= chr(ord($bin[$i]) & $mask);
    }
    return $out;
}

/**
 * Convalida l'indirizzo o il prefisso. Restituisce
 * ['ip' => forma canonica, 'len' => ?int, 'af' => 4|6] oppure un messaggio d'errore.
 */
function lg_parse_target(string $raw, bool $allowPrefix): array|string
{
    $raw = trim($raw);
    if ($raw === '') {
        return 'Please enter an IP address.';
    }
    if (strlen($raw) > 64) {
        return 'Address too long.';
    }
    $len = null;
    $ipPart = $raw;
    if (str_contains($raw, '/')) {
        if (!$allowPrefix) {
            return 'Ping and traceroute take an address, not a prefix.';
        }
        [$ipPart, $lenPart] = explode('/', $raw, 2);
        if (!preg_match('/^[0-9]{1,3}$/D', $lenPart)) {
            return 'Invalid prefix length.';
        }
        $len = (int)$lenPart;
    }
    if (filter_var($ipPart, FILTER_VALIDATE_IP) === false) {
        return 'Invalid IP address.';
    }
    $bin = inet_pton($ipPart);
    if ($bin === false) {
        return 'Invalid IP address.';
    }
    $af = strlen($bin) === 4 ? 4 : 6;
    $max = $af === 4 ? 32 : 128;
    if ($len !== null) {
        if ($len > $max) {
            return 'Invalid prefix length.';
        }
        $bin = lg_mask($bin, $len);
        if ($len === $max) {
            $len = null; // /32 o /128 = indirizzo singolo
        }
    }
    $ip = inet_ntop($bin);
    $flags = FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    // GLOBAL_RANGE lascia passare il multicast (224.0.0.0/4, ff00::/8).
    $multicast = $af === 4 ? (ord($bin[0]) & 0xF0) === 0xE0 : ord($bin[0]) === 0xFF;
    if ($ip === false || $multicast || filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
        // Gli esempi suggeriti nel campo sono indirizzi di documentazione: chi li prova deve capire
        // perché non vanno. Nel messaggio entra la forma canonica, mai il testo ricevuto.
        if ($ip !== false && lg_doc_range($bin, $len)) {
            return $ip . ($len === null ? '' : "/$len") . ' is reserved for documentation: it only shows the format. Enter a routable '
                . ($len === null ? 'address.' : 'prefix.');
        }
        return 'Only routable addresses are allowed.';
    }
    return ['ip' => $ip, 'len' => $len, 'af' => $af];
}

/**
 * Indirizzo, o prefisso tutto contenuto, in un blocco riservato alla documentazione (RFC 5737 e 3849).
 * Un prefisso più corto del blocco non è «di documentazione»: resta al messaggio generico.
 */
function lg_doc_range(string $bin, ?int $len): bool
{
    foreach (['192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24', '2001:db8::/32'] as $r) {
        [$net, $l] = explode('/', $r);
        $nb = inet_pton($net);
        if (strlen($nb) === strlen($bin) && ($len ?? strlen($bin) * 8) >= (int)$l && lg_mask($bin, (int)$l) === $nb) {
            return true;
        }
    }
    return false;
}

function lg_client_key(string $addr): string
{
    $bin = filter_var($addr, FILTER_VALIDATE_IP) !== false ? inet_pton($addr) : false;
    if ($bin === false) {
        return 'unknown';
    }
    if (strlen($bin) === 16) {
        $bin = lg_mask($bin, 64);
    }
    return bin2hex($bin);
}

// ---------------------------------------------------------------- robot

/**
 * Programmi dichiarati, riconosciuti dallo User-Agent: robot e crawler, strumenti da riga di comando e librerie,
 * browser senza interfaccia. Possono leggere la pagina e i risultati salvati, non eseguire domande (vedi lg_main).
 * Le AI (LG_AI_NAMES, più sotto) sono invece escluse da ogni pagina. Chi si presenta come un browser passa:
 * per quelli restano i limiti.
 * Regole di scrittura, per non fermare persone:
 * - "bot" solo come [Bb]ot non seguito da una lettera minuscola e non in "Cubot"/"CUBOT" (marca di telefoni);
 * - niente parole generiche prese come pezzi di testo (un elenco così ferma i telefoni Pixel con "pix");
 * - dei nomi AI di https://github.com/ai-robots-txt/ai.robots.txt (letto il 2026-12-02) qui stanno solo quelli
 *   inconfondibili; gli altri (Code, Codex, Cursor, Devin, Dot, Instinct, LCC, Muse, newsai, OpenAI, opencode,
 *   Operator, Trae, UseAI, YaK) sono parole comuni o nomi di editor usati da persone. L'elenco completo è in
 *   public_html/robots.txt. I test (tests/run.php) provano la regola su robot e browser veri.
 */
const LG_ROBOT_RE = '~^$|(?<!Cu)[Bb]ot(?![a-z])'
    . '|(?i:crawl|spider|slurp|scrapy|GoogleOther|Google-InspectionTool|APIs-Google|Mediapartners-Google|FeedFetcher'
    . '|facebookexternalhit|^curl/|^Wget/|python|aiohttp|httpx|Go-http-client|^Java/|okhttp|libwww-perl'
    . '|Apache-HttpClient|node-fetch|axios|undici|HeadlessChrome|PhantomJS|Lighthouse'
    // assistenti e agenti AI che non si chiamano "bot"
    . '|ChatGPT-User|ChatGPT Agent|Claude-(?:Agent|Code|User|Web)|anthropic-ai|Perplexity-User|cohere-ai|MistralAI-'
    . '|GoogleAgent-|Google-Agent|Google-Gemini|Google-Firebase|Gemini-Deep-Research|NotebookLM'
    . '|meta-(?:externalagent|externalfetcher|webindexer)|amazon-kendra|amazon-QBusiness|AmazonBuyForMe|Amzn-User'
    . '|Kimi-(?:Agent|User)|Liner-User|Manus-User|Shap-User|ExaUser|Diffbot-User|xAI-Grok|GrokAppAndroid'
    . '|AgentTimes|AGI Agent|AIWebIndex|Anomura|Awario|bigsur\.ai|CartAI|Cloudflare-AutoRAG|Cotoyogi|GeistHaus'
    . '|HatchFeed|Hunyuan|img2dataset|kagi-fetcher|laion|Lightpanda|MiniMaxAgent|Mozilla-Tabstack|NovaAct|omgili'
    . '|Panscient|Payhawk|Poggio|qodercli|Terra ?Cotta|TwinAgent|Webzio|YandexAdditional)~';

const LG_ROBOT_MSG = 'Automated clients (robots, crawlers and scripts) cannot run queries on this looking glass; '
    . 'this page and saved results stay readable. If you are a person and see this message, please write to the contact below.';

function lg_is_robot(string $ua): bool
{
    return preg_match(LG_ROBOT_RE, trim($ua)) === 1 || lg_is_ai($ua);
}

/**
 * Crawler, assistenti e agenti AI: esclusi da ogni pagina, anche dai risultati salvati (decisione del
 * proprietario, 2026-12-02: «AI escluse del tutto»). Sono i nomi del gruppo AI di public_html/robots.txt
 * (da https://github.com/ai-robots-txt/ai.robots.txt, letto il 2026-12-02) meno LG_AI_NOT_MATCHED. Il nome vale
 * solo all'inizio di una parola dello User-Agent (non preceduto da lettera o cifra): "nbot" non è "Amazonbot",
 * "Bravebot" non è il browser Brave. facebookexternalhit non è qui né in quel gruppo: è chi prepara le
 * anteprime dei link su Facebook, Messenger e Instagram, e resta un robot comune. I test legano i due elenchi.
 */
const LG_AI_NAMES = [
    'AddSearchBot', 'AgentDataBot', 'AgentTimes', 'AGI Agent', 'AI2Bot', 'AI2Bot-DeepResearchEval', 'Ai2Bot-Dolma',
    'aiHitBot', 'AIWebIndex', 'amazon-kendra', 'amazon-QBusiness', 'Amazonbot', 'AmazonBuyForMe', 'Amzn-SearchBot',
    'Amzn-User', 'Andibot', 'Anomura', 'anthropic-ai', 'ApifyBot', 'ApifyWebsiteContentCrawler', 'Applebot',
    'Applebot-Extended', 'Aranet-SearchBot', 'atlassian-bot', 'Awario', 'AzureAI-SearchBot', 'bedrockbot',
    'bigsur.ai', 'BixelBot', 'Bravebot', 'Brightbot', 'Brightbot 1.0', 'BuddyBot', 'Bytespider',
    'CartAI Agentic Commerce', 'CCBot', 'Channel3Bot', 'ChatGLM-Spider', 'ChatGPT Agent', 'ChatGPT-User',
    'Claude-Agent', 'Claude-Code', 'Claude-SearchBot', 'Claude-User', 'Claude-Web', 'ClaudeBot', 'CledaraBot',
    'Cloudflare-AutoRAG', 'CloudflareBrowserRenderingCrawler', 'CloudVertexBot', 'cohere-ai',
    'cohere-training-data-crawler', 'Cotoyogi', 'CragCrawler', 'Crawl4AI', 'Crawlspace', 'Datenbank Crawler',
    'DeepSeekBot', 'Diffbot', 'Diffbot-User', 'DoubaoBot', 'DuckAssistBot', 'Echobot Bot', 'EchoboxBot',
    'ElevenlabsBot', 'ElevenlabsCrawler', 'ERNIEBot', 'ExaBot', 'ExaSearchBot', 'ExaUser', 'FacebookBot',
    'Factset_spyderbot', 'FirecrawlAgent', 'FriendlyCrawler', 'GeistHaus-PageFetcher', 'Gemini-Deep-Research',
    'GeneralRetrievalBot', 'Google-Agent', 'Google-CloudVertexBot', 'Google-Firebase', 'Google-Gemini-CLI',
    'Google-GeminiNotebook', 'Google-NotebookLM', 'GoogleAgent-Mariner', 'GoogleAgent-URLContext', 'GoogleOther',
    'GoogleOther-Image', 'GoogleOther-Video', 'GPTBot', 'Grok Bot', 'GrokAppAndroid', 'GrokBot', 'Haiku-SearchBot',
    'HarkBot', 'HatchFeed', 'HenkBot', 'Hunyuan', 'iAskBot', 'iaskspider', 'iaskspider/2.0', 'ICC-Crawler',
    'ImagesiftBot', 'imageSpider', 'img2dataset', 'ISSCyberRiskCrawler', 'kagi-fetcher', 'Kangaroo Bot',
    'KeenableBot', 'Kimi-Agent', 'Kimi-SearchBot', 'Kimi-User', 'KimiBot', 'KlaviyoAIBot', 'KunatoCrawler',
    'laion-huggingface-processor', 'LAIONDownloader', 'Lightpanda', 'Liner-User', 'LinerBot', 'Linguee Bot',
    'LinkupBot', 'Manus-User', 'meta-externalagent', 'meta-externalfetcher', 'meta-webindexer', 'MiniMaxAgent',
    'MistralAI-Index', 'MistralAI-Training', 'MistralAI-User', 'MistralAI-User/1.0', 'MoonshotBot',
    'Mozilla-Tabstack', 'MyCentralAIScraperBot', 'NagetBot', 'nbot', 'netEstate Imprint Crawler', 'NotebookLM',
    'NovaAct', 'OAI-AdsBot', 'OAI-SearchBot', 'omgili', 'omgilibot', 'PanguBot', 'Panscient', 'panscient.com',
    'Payhawk Invoice Fetching Agent', 'Perplexity-User', 'PerplexityBot', 'PetalBot', 'PhindBot', 'Poggio-Citations',
    'Poseidon Research Crawler', 'qodercli', 'QualifiedBot', 'Querit-SearchBot', 'QueritBot', 'QuillBot',
    'quillbot.com', 'QwenBot', 'Reflectionbot', 'SBIntuitionsBot', 'Scrapy', 'ScryBot', 'SemrushBot-OCOB',
    'SemrushBot-SWA', 'Shap-User', 'ShapBot', 'Sidetrade indexer bot', 'Spider', 'TavilyBot', 'Terra Cotta',
    'TerraCotta', 'Thinkbot', 'TikTokSpider', 'Timpibot', 'TongyiBot', 'TwinAgent', 'VelenPublicWebCrawler',
    'WARDBot', 'Webzio-Extended', 'wpbot', 'WRTNBot', 'xAI-Grok', 'YandexAdditional', 'YandexAdditionalBot', 'YiBot',
    'YiyanBot', 'YouBot', 'ZanistaBot',
];

/** Nomi del gruppo AI di robots.txt che l'applicazione non cerca: parole comuni, editor usati da persone, voci valide solo in robots.txt. */
const LG_AI_NOT_MATCHED = ['Code', 'Codex', 'Cursor', 'Devin', 'Dot', 'Instinct', 'LCC', 'Muse', 'newsai', 'OpenAI', 'opencode',
    'Operator', 'Trae', 'UseAI', 'YaK', '__usage_ai-training', 'Google-Extended'];

function lg_is_ai(string $ua): bool
{
    static $re = null;
    $re ??= '~(?<![A-Za-z0-9])(?:' . implode('|', array_map(fn($n) => preg_quote($n, '~'), LG_AI_NAMES)) . ')~i';
    return preg_match($re, $ua) === 1;
}

function lg_ai_message(): string
{
    $c = lg_cfg()['contact'];
    return "AI crawlers, assistants and agents are not allowed on this looking glass (see /robots.txt).\n"
        . 'If you are a person and see this message, please write to ' . ($c !== '' ? $c : 'the ' . lg_as() . ' NOC') . ".\n";
}

// ---------------------------------------------------------------- stato su file

function lg_var(string $sub = ''): string
{
    $d = lg_cfg()['var'] . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

/**
 * Finestre mobili: $limits = [secondi => massimo]. Registra la richiesta solo se
 * tutte le finestre hanno spazio.
 */
function lg_rate_ok(string $name, array $limits, ?string $dir = null): bool
{
    $f = fopen(($dir ?? lg_var('rl')) . '/' . hash('sha256', $name), 'c+');
    if ($f === false) {
        return false;
    }
    try {
        flock($f, LOCK_EX);
        $now = time();
        $keep = max(array_keys($limits));
        $list = json_decode((string)stream_get_contents($f), true);
        $list = array_values(array_filter(is_array($list) ? $list : [],
            fn($t) => is_int($t) && $t > $now - $keep));
        foreach ($limits as $win => $max) {
            $n = count(array_filter($list, fn($t) => $t > $now - $win));
            if ($n >= $max) {
                return false;
            }
        }
        $list[] = $now;
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode($list));
        return true;
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}

function lg_cache_get(string $key, int $ttl): ?array
{
    $p = lg_var('cache') . '/' . hash('sha256', $key) . '.json';
    $raw = @file_get_contents($p);
    if ($raw === false) {
        return null;
    }
    $v = json_decode($raw, true);
    if (!is_array($v) || !isset($v['t'], $v['out']) || $v['t'] < time() - $ttl) {
        return null;
    }
    $v['cached'] = true;
    return $v;
}

function lg_cache_put(string $key, array $v): void
{
    $p = lg_var('cache') . '/' . hash('sha256', $key) . '.json';
    $tmp = $p . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, json_encode($v)) !== false) {
        @rename($tmp, $p);
    }
}

/** Pulizia occasionale di limiti e cache vecchi. */
function lg_gc(): void
{
    if (random_int(1, 100) !== 1) {
        return;
    }
    lg_snap_gc();
    $old = time() - 7200;
    foreach (['rl', 'cache'] as $sub) {
        foreach (glob(lg_var($sub) . '/*') ?: [] as $p) {
            if (@filemtime($p) < $old) {
                @unlink($p);
            }
        }
    }
}

// ---------------------------------------------------------------- ssh

/**
 * Esegue un processo senza shell. Con $capture legge stdout/stderr fino a EOF o
 * al timeout (poi termina il processo e tiene l'output parziale).
 */
function lg_proc(array $argv, int $timeout, bool $capture, ?int $maxOut = null): array
{
    $null = ['file', '/dev/null', 'w'];
    $desc = [0 => ['file', '/dev/null', 'r'],
             1 => $capture ? ['pipe', 'w'] : $null,
             2 => $capture ? ['pipe', 'w'] : $null];
    $env = ['PATH' => '/usr/bin:/bin', 'LC_ALL' => 'C'];
    $p = proc_open($argv, $desc, $pipes, null, $env);
    if (!is_resource($p)) {
        return ['exit' => -1, 'out' => '', 'err' => 'proc_open fallita', 'timedout' => false, 'truncated' => false];
    }
    $out = $err = '';
    $timedOut = $truncated = false;
    $max = $maxOut ?? lg_cfg()['max_output'];
    $deadline = microtime(true) + $timeout;
    if ($capture) {
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        while (true) {
            $r = array_values(array_filter([$pipes[1], $pipes[2]], fn($s) => !feof($s)));
            if (!$r) {
                break;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                $timedOut = true;
                break;
            }
            $w = $e = null;
            $n = @stream_select($r, $w, $e, (int)$left, (int)(($left - floor($left)) * 1e6));
            if ($n === false) {
                break;
            }
            foreach ($r as $s) {
                $chunk = (string)fread($s, 65536);
                if ($s === $pipes[1]) {
                    $out .= $chunk;
                } else {
                    $err .= $chunk;
                }
            }
            if (strlen($out) > $max) {
                $out = substr($out, 0, $max);
                $timedOut = $truncated = true;
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
    }
    $exit = null;
    $killAt = null;
    while (true) {
        $st = proc_get_status($p);
        if (!$st['running']) {
            $exit = $st['exitcode'];
            break;
        }
        $now = microtime(true);
        if ($killAt === null && ($timedOut || $now > $deadline)) {
            // ssh client multiplexato: alla sua morte il master chiude il canale
            // e Junos interrompe il comando.
            proc_terminate($p, 15);
            $timedOut = true;
            $killAt = $now;
        }
        if ($killAt !== null && $now > $killAt + 3) {
            proc_terminate($p, 9);
        }
        if ($killAt !== null && $now > $killAt + 6) {
            break;
        }
        usleep(50000);
    }
    proc_close($p);
    return ['exit' => $exit ?? -1, 'out' => $out, 'err' => $err, 'timedout' => $timedOut, 'truncated' => $truncated];
}

function lg_ssh_base(): array
{
    $c = lg_cfg();
    return [$c['ssh_bin'], '-F', $c['ssh_config']];
}

/** Garantisce la connessione persistente verso il router. */
function lg_ssh_master(string $host): bool
{
    $c = lg_cfg();
    if (lg_proc([...lg_ssh_base(), '-O', 'check', $host], 5, false)['exit'] === 0) {
        return true;
    }
    // Socket rimasto da un master morto: senza toglierlo il nuovo master non
    // parte e ogni domanda aprirebbe una connessione nuova al router.
    $sock = $c['run'] . '/cm-' . $host;
    if (file_exists($sock)) {
        @unlink($sock);
    }
    $r = lg_proc([...lg_ssh_base(), '-M', '-N', '-f',
        '-o', 'ControlPersist=' . (int)$c['ssh_persist'], $host], 20, false);
    return $r['exit'] === 0;
}

/** Una domanda alla volta per router, entro i limiti globali. Gira solo nel runner (lgssh). */
function lg_run_locked(string $rid, string $host, array $remotes, int $timeout, ?int $maxOut = null): array
{
    $c = lg_cfg();
    $lock = fopen($c['run'] . "/router-$rid.lock", 'c');
    if ($lock === false) {
        return ['error' => 'Internal error.', 'status' => 500];
    }
    $deadline = microtime(true) + $c['queue_wait'];
    while (!flock($lock, LOCK_EX | LOCK_NB)) {
        if (microtime(true) > $deadline) {
            fclose($lock);
            return ['error' => 'The router is busy with other queries, please try again shortly.', 'status' => 503];
        }
        usleep(250000);
    }
    try {
        if (!lg_rate_ok("router-$rid", $c['router_limits'], $c['run'])) {
            return ['error' => 'The looking glass has reached its per-minute query limit, please try again shortly.', 'status' => 503];
        }
        if (!lg_ssh_master($host)) {
            error_log("lg: connessione a $host non riuscita");
            return ['error' => 'The router is unreachable right now.', 'status' => 502];
        }
        $res = ['exit' => 0, 'out' => '', 'err' => '', 'timedout' => false, 'truncated' => false];
        foreach ($remotes as $remote) {
            $r = lg_proc([...lg_ssh_base(), '-o', 'ControlMaster=no', $host, $remote], $timeout, true, $maxOut);
            $res['out'] .= $r['out'];
            $res['err'] .= $r['err'];
            $res['exit'] = $r['exit'] !== 0 ? $r['exit'] : $res['exit'];
            $res['truncated'] = $res['truncated'] || $r['truncated'];
            $res['timedout'] = $res['timedout'] || $r['timedout'];
            if ($r['timedout'] && !$r['truncated']) {
                break;
            }
        }
        return $res;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// ---------------------------------------------------------------- runner

/** Lato sito (utente lg): chiede al runner via sudo. Restituisce il risultato o un errore. */
function lg_call_runner(string $rid, string $rtype, string $arg): array
{
    $c = lg_cfg();
    $n = in_array($rtype, ['aspath', 'asn', 'mtr'], true) ? 2 : 1;
    $limit = $c['queue_wait'] + 25 + $n * (in_array($rtype, ['trace', 'mtr'], true) ? $c['timeout_trace'] : $c['timeout']);
    $r = lg_proc([$c['sudo_bin'], '-n', '-u', $c['runner_user'], $c['runner'], $rid, $rtype, $arg], $limit, true, 8 << 20);
    $j = json_decode($r['out'], true);
    if (!is_array($j)) {
        error_log('lg: runner exit ' . $r['exit'] . ': ' . substr(trim($r['err']), 0, 300));
        return ['error' => 'Internal error.', 'status' => 500];
    }
    if (isset($j['error'])) {
        return ['error' => (string)$j['error'], 'status' => (int)($j['status'] ?? 500)];
    }
    return ['exit' => (int)($j['exit'] ?? -1), 'out' => (string)($j['out'] ?? ''),
            'err' => (string)($j['err'] ?? ''), 'timedout' => (bool)($j['timedout'] ?? false),
            'truncated' => (bool)($j['truncated'] ?? false)];
}

/**
 * Lato runner (utente lgssh, /usr/local/sbin/lg-runner): unico punto che usa la chiave.
 * Non si fida di niente di quello che arriva dal sito: ricontrolla router, tipo e
 * indirizzo e costruisce da sé il comando. Risponde con una riga JSON.
 */
function lg_runner_main(array $argv): int
{
    $say = function (array $r): void {
        echo json_encode($r, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES), "\n";
    };
    $c = lg_cfg();
    if (count($argv) !== 4 || !is_string($argv[1]) || !is_string($argv[2]) || !is_string($argv[3])) {
        $say(['error' => 'Invalid request.', 'status' => 400]);
        return 2;
    }
    [, $rid, $rtype, $q] = $argv;
    if (!isset($c['routers'][$rid]) || !in_array($rtype, ['summary', 'route', 'aspath', 'asn', 'ping', 'trace', 'mtr'], true)) {
        $say(['error' => 'Invalid request.', 'status' => 400]);
        return 2;
    }
    $t = $rtype === 'summary' ? ($q === '-' ? ['kind' => 'none'] : 'Invalid request.') : lg_parse_for($rtype, $q, false);
    if (is_string($t)) {
        $say(['error' => $t, 'status' => 400]);
        return 2;
    }
    $router = $c['routers'][$rid];
    if (!lg_driver_supports($rtype, $router)) {
        $say(['error' => LG_UNSUPPORTED_MSG, 'status' => 400]);
        return 2;
    }
    $remotes = array_map(fn($cmd) => lg_remote_command($rtype, $cmd, $router), lg_router_commands($rtype, $t, $rid));
    if (array_filter($remotes, fn($cmd) => !lg_wire_ok($cmd))) {
        error_log('lg: comando non ammesso dal driver ' . lg_driver_name($router));
        $say(['error' => 'Internal error.', 'status' => 500]);
        return 2;
    }
    $timeout = in_array($rtype, ['trace', 'mtr'], true) ? $c['timeout_trace'] : $c['timeout'];
    $host = $router['host'];
    $res = lg_run_locked($rid, $host, $remotes, $timeout, $c['max_output_type'][$rtype] ?? null);
    if ($rtype === 'mtr' && !isset($res['error']) && trim($res['out']) !== '') {
        // AS dei salti: indirizzi letti dal report, ricontrollati e canonici, una sola sessione in più
        $cmd = lg_mtr_lookup_command(lg_mtr_hops($res['out'], $router), $router);
        if ($cmd !== null && !lg_wire_ok($cmd)) {
            error_log('lg: ricerca degli AS non ammessa dal driver ' . lg_driver_name($router));
            $cmd = null;
        }
        if ($cmd !== null) {
            $look = lg_run_locked($rid, $host, [$cmd], $c['timeout'], 262144);
            if (!isset($look['error'])) {
                $res['out'] .= LG_MTR_SEP . $look['out'];
            }
        }
    }
    $say($res);
    return 0;
}

// ---------------------------------------------------------------- richiesta

function lg_request(): array
{
    $g = fn(string $k, string $d) => isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : $d;
    $c = lg_cfg();
    // (string): PHP trasforma in intero una chiave fatta di sole cifre ('1' => [...])
    $first = (string)array_key_first($c['routers']);
    $r = $g('r', $first);
    $t = $g('t', 'detail');
    $t = LG_TYPE_ALIASES[$t] ?? $t;
    return [
        'r' => isset($c['routers'][$r]) ? $r : $first,
        't' => isset(LG_TYPES[$t]) ? $t : 'detail',
        'v' => $g('v', '4') === '6' ? '6' : '4',
        'q' => substr($g('q', ''), 0, 200),
    ];
}

const LG_UNSUPPORTED_MSG = 'This command is not available on this router.';

/** Elabora la domanda: errore, oppure output del router (vivo o in cache), oppure il controllo RPKI. */
function lg_handle(array $req, ?callable $runner = null): array
{
    $c = lg_cfg();
    $type = $req['t'];
    $target = lg_parse_for($type, $req['q'], $runner === null, ($req['v'] ?? '4') === '6' ? 6 : 4);
    if (is_string($target)) {
        return ['error' => $target, 'status' => 400, 'type' => $type];
    }
    $router = $c['routers'][$req['r']];
    if ($type !== 'rpki' && !lg_driver_supports(LG_ROUTER_TYPE[$type], $router)) {
        return ['error' => LG_UNSUPPORTED_MSG, 'status' => 400, 'type' => $type];
    }
    $base = ['cmd' => lg_display_command($type, $target, $req['r']), 'type' => $type, 'target' => $target, 'router' => $router];
    $client = lg_client_key((string)($_SERVER['REMOTE_ADDR'] ?? ''));

    if ($type === 'rpki') {
        if ($runner === null && !lg_rate_ok('client-' . $client, $c['client_limits'])) {
            return $base + ['error' => 'Too many queries from your address, please try again in a minute.', 'status' => 429];
        }
        return $base + ['rpki' => (lg_enrich()['roa'])($target['prefix'], $target['asn']),
                        'res' => ['t' => time(), 'out' => '', 'cached' => false]];
    }

    $rtype = LG_ROUTER_TYPE[$type];
    $arg = lg_runner_arg($type, $target);
    $key = $req['r'] . '|' . $rtype . '|' . $arg;
    $res = lg_cache_get($key, $c['cache_ttl']);
    if ($res === null) {
        if ($runner === null) {
            if (!lg_rate_ok('client-' . $client, $c['client_limits'])) {
                return $base + ['error' => 'Too many queries from your address, please try again in a minute.', 'status' => 429];
            }
            if (in_array($rtype, ['aspath', 'asn'], true) && !lg_rate_ok('heavy-' . $client, $c['heavy_limits'])) {
                return $base + ['error' => 'Too many AS path searches from your address, please try again in a few minutes.', 'status' => 429];
            }
            $run = lg_call_runner($req['r'], $rtype, $arg);
        } else {
            $run = $runner($req['r'], $rtype, $arg);
        }
        if (isset($run['error'])) {
            return $base + $run;
        }
        if ($run['exit'] !== 0 && trim($run['out']) === '') {
            error_log('lg: ' . $router['host'] . ' exit ' . $run['exit'] . ': ' . substr(trim($run['err']), 0, 300));
            return $base + ['error' => 'The router did not answer.', 'status' => 502];
        }
        $res = ['t' => time(), 'out' => $run['out'], 'timedout' => $run['timedout'],
                'truncated' => $run['truncated'] ?? false, 'cached' => false];
        if (($run['exit'] === 0 && !$run['timedout']) || !empty($run['truncated'])) {
            lg_cache_put($key, $res);
        }
    }
    return $base + ['res' => $res, 'cache_key' => $key];
}

// ---------------------------------------------------------------- show route

/**
 * Significato di una community 59715:<n> su un instradamento di blackhole, solo se
 * l'instradamento viene da un server di cui conosciamo la numerazione.
 */
function lg_entry_feed_label(array $e, string $comm): ?string
{
    if (!lg_is_blackhole($e) || !in_array($e['peer'] ?? null, lg_cfg()['feed_sources'], true)) {
        return null;
    }
    return lg_feed_label($comm);
}

function lg_feed_label(string $comm): ?string
{
    $c = lg_cfg();
    if (!preg_match('/^' . lg_asn() . ':([0-9]+)$/D', $comm, $m)) {
        return null;
    }
    $n = (int)$m[1];
    if (in_array($n, $c['feeds_disabled'], true)) {
        return null;
    }
    if ($n === $c['manual_feed']) {
        return 'added by the ' . lg_as() . ' NOC';
    }
    return isset($c['feeds'][$n]) ? 'feed ' . $c['feeds'][$n] : null;
}

function lg_is_blackhole(array $e): bool
{
    return in_array(lg_cfg()['blackhole_community'], $e['comms'], true);
}

function lg_render_comms(array $e): string
{
    $parts = [];
    foreach ($e['comms'] as $cm) {
        $label = $cm === lg_cfg()['blackhole_community'] ? 'blackhole' : lg_entry_feed_label($e, $cm);
        $inner = '<code>' . h($cm) . '</code>' . ($label !== null ? ' <span class="cl">' . h($label) . '</span>' : '');
        $parts[] = lg_tip($inner, [lg_comm_describe($cm, $e)], 'comm');
    }
    return $parts ? implode('<br>', $parts) : '<span class="muted">—</span>';
}

function lg_render_route(array $r, string $mode = 'route'): string
{
    $router = $r['router'] ?? null;
    $routes = lg_route_parse($r['res']['out'], $router);
    if ($routes === null) {
        if (($ref = lg_router_refused($r['res']['out'], $router)) !== null) {
            return $ref;
        }
        error_log('lg: risposta non leggibile: ' . substr(ltrim($r['res']['out']), 0, 200));
        return '<p class="err">Unreadable answer from the router.</p>';
    }
    $t = $r['target'];
    $what = $t['len'] === null ? $t['ip'] : $t['ip'] . '/' . $t['len'];
    $table = (lg_driver($router)['table'])($t['af']);
    if (!$routes) {
        return '<p class="verdict none">No route to <strong>' . h($what) . '</strong> in table '
            . h($table) . ($t['len'] !== null ? ' (exact prefix match)' : '') . '.</p>';
    }
    $html = '';
    foreach ($routes as $rt) {
        $active = null;
        foreach ($rt['entries'] as $e) {
            if ($e['active']) {
                $active = $e;
                break;
            }
        }
        if ($active !== null && lg_is_blackhole($active)) {
            $sources = [];
            foreach ($rt['entries'] as $e) {
                if (!lg_is_blackhole($e)) {
                    continue;
                }
                foreach ($e['comms'] as $cm) {
                    $l = lg_entry_feed_label($e, $cm);
                    if ($l !== null) {
                        $sources[$cm] = $l . ' (' . $cm . ')';
                    }
                }
            }
            $isHost = str_ends_with($rt['prefix'], '/32') || str_ends_with($rt['prefix'], '/128');
            $html .= '<div class="verdict bh"><p><strong>' . h($rt['prefix']) . ' is blackholed.</strong> '
                . lg_as() . lg_one_or_many(' router drops', ' routers drop') . ' all traffic to '
                . ($isHost ? 'this address' : 'this network') . '.</p>';
            if ($sources) {
                $html .= '<p>Source: ' . implode(', ', array_map('h', array_values($sources))) . '.</p>';
            }
            $html .= '<p class="small">To have it removed, contact the operator of the list shown above: '
                . 'once the entry leaves that list, it normally leaves the ' . lg_as() . ' blackhole '
                . 'at the next update.</p></div>';
        } elseif ($active !== null && $active['discard']) {
            $html .= '<p class="verdict none">The router discards traffic to ' . h($rt['prefix']) . '.</p>';
        }
        $html .= '<h3><code>' . h($rt['prefix']) . '</code> <span class="muted">' . count($rt['entries'])
            . (count($rt['entries']) === 1 ? ' path' : ' paths') . '</span></h3>';
        if ($mode === 'detail') {
            foreach ($rt['entries'] as $e) {
                $html .= lg_render_detail_entry($rt['prefix'], $e) . lg_render_pathmap($e, $r['router'] ?? []);
            }
            continue;
        }
        if ($mode === 'terse') {
            $html .= '<div class="tw"><table><thead><tr><th>State</th><th>AS path</th><th>Local pref</th>'
                . '<th>RPKI (router)</th><th>ROA</th></tr></thead><tbody>';
            foreach ($rt['entries'] as $e) {
                $html .= '<tr><td>' . ($e['active'] ? '<span class="ok">active</span>' : '<span class="muted">inactive</span>') . '</td>'
                    . '<td>' . lg_render_aspath($e['aspath']) . '</td><td>' . h($e['lp'] ?? '—') . '</td>'
                    . '<td>' . h($e['rpki'] ?? '—') . '</td><td>' . lg_render_roa($rt['prefix'], $e) . '</td></tr>';
            }
            $html .= '</tbody></table></div>';
            continue;
        }
        $html .= '<div class="tw"><table><thead><tr><th>State</th><th>Protocol</th><th>AS path</th>'
            . '<th>Local pref</th><th>Communities</th><th>RPKI (router)</th><th>ROA</th><th>Age</th></tr></thead><tbody>';
        foreach ($rt['entries'] as $e) {
            $state = $e['active']
                ? '<span class="ok">active</span>'
                : '<span class="muted">inactive</span>' . ($e['inactive'] ? '<br><span class="small muted">' . h($e['inactive']) . '</span>' : '');
            $proto = $e['proto'] . ($e['discard'] ? ' · discard' : '');
            $html .= '<tr><td>' . $state . '</td><td>' . h($proto) . '</td><td>' . lg_render_aspath($e['aspath']) . '</td>'
                . '<td>' . h($e['lp'] ?? '—') . '</td><td>' . lg_render_comms($e) . '</td>'
                . '<td>' . h($e['rpki'] ?? '—') . '</td><td>' . lg_render_roa($rt['prefix'], $e) . '</td>'
                . '<td>' . h($e['age'] ?? '—') . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }
    return $html;
}

// ---------------------------------------------------------------- pagina

function lg_render_text(array $r): string
{
    $out = rtrim($r['res']['out']);
    $body = h($out === '' ? '(no output)' : $out);
    if (($r['type'] ?? '') === 'trace') {
        $body = lg_enrich_trace($body, $r['router'] ?? null);
    }
    $html = '';
    if (isset($r['target']['host'])) {
        $html .= '<p class="small muted">' . h($r['target']['host']) . ' resolved to ' . h($r['target']['ip']) . '.</p>';
    }
    // tabindex: sugli schermi stretti il blocco scorre in orizzontale e deve potersi scorrere da tastiera (WCAG 2.1.1)
    $html .= '<pre tabindex="0" role="region" aria-label="Router output">' . $body . '</pre>';
    if (!empty($r['res']['timedout'])) {
        $html .= '<p class="small muted">Stopped on timeout: partial output.</p>';
    }
    return $html;
}

function lg_render_result(array $r): string
{
    $html = '<section class="result" aria-labelledby="result-h"><h2 id="result-h" class="sr">Result</h2>';
    if (isset($r['cmd'])) {
        $html .= '<p class="cmd"><span class="muted">' . h($r['router']['host']) . '&gt;</span> <code>'
            . h($r['cmd']) . '</code></p>';
    }
    if (isset($r['error'])) {
        $html .= '<p class="err" id="lg-err" role="alert">' . h($r['error']) . '</p>';
    } else {
        $html .= match ($r['type']) {
            'summary' => lg_render_summary($r),
            'route', 'terse', 'detail' => lg_render_route($r, $r['type']),
            'aspath', 'asn' => lg_render_aspath_result($r),
            'mtr' => lg_render_mtr($r),
            'rpki' => lg_render_rpki($r),
            default => lg_render_text($r),
        };
        $when = date('Y-m-d H:i:s T', (int)$r['res']['t']);
        $html .= '<p class="small muted">Answered at ' . h($when)
            . (!empty($r['res']['cached']) ? ' (cached)' : '') . '.</p>';
    }
    return $html . '</section>';
}

/** Release e commit in uso, scritti da chi installa in 'build_file' (vedi config.php). Solo valori ben formati. */
function lg_build_info(): array
{
    $file = lg_cfg()['build_file'] ?? '';
    $raw = is_string($file) && $file !== '' && is_file($file) ? @file_get_contents($file, false, null, 0, 4096) : false;
    $j = is_string($raw) ? json_decode($raw, true, 4) : null;
    $j = is_array($j) ? $j : [];
    $release = is_string($j['release'] ?? null) && preg_match('/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$/D', $j['release']) ? $j['release'] : null;
    $commit = is_string($j['commit'] ?? null) && preg_match('/^[0-9a-f]{40}$/D', $j['commit']) ? $j['commit'] : null;
    $when = null;
    if ($commit !== null && is_string($j['date'] ?? null) && preg_match('/^[0-9T:+Z.\-]{10,35}$/D', $j['date'])) {
        try {
            $when = (new DateTimeImmutable($j['date']))->setTimezone(new DateTimeZone(lg_timezone()))->format('YmdHis');
        } catch (Exception) {
            $when = null;
        }
    }
    return ['release' => $release, 'commit' => $commit, 'when' => $when];
}

/** Sezioni della guida aperte dalle voci «Privacy» e «Accessibility» della riga a piè di pagina. */
const LG_ABOUT = ['privacy', 'accessibility'];

/** /?about=<sezione>: pagina con la guida aperta su quella sezione. Non esegue domande e non conta nei limiti. */
function lg_about(array $get): ?string
{
    $a = $get['about'] ?? null;
    return is_string($a) && in_array($a, LG_ABOUT, true) && isset(lg_about_sections()[$a]) ? $a : null;
}

/** Collegamento della riga: si apre in una nuova scheda, e chi usa un lettore di schermo lo sa (WCAG G201). */
function lg_build_link(string $href, string $inner, string $title = ''): string
{
    return '<a href="' . h($href) . '" target="_blank" rel="noopener"' . ($title !== '' ? ' title="' . h($title) . '"' : '') . '>'
        . $inner . '<span class="sr"> (opens in a new tab)</span></a>';
}

/**
 * Voci della riga che non riguardano release e commit: sezioni della guida, DOI per citare il progetto,
 * indirizzo del visitatore. $doi viene da config.php ('cite_doi'), $addr è REMOTE_ADDR: sono convalidati qui,
 * e una voce senza un valore valido non compare.
 */
function lg_build_extra(string $doi, string $addr): array
{
    $items = [];
    foreach (LG_ABOUT as $sec) {
        if (!isset(lg_about_sections()[$sec])) {
            continue;   // l'operatore non ha scritto questa sezione
        }
        $items[] = '<span class="item">' . lg_build_link('/?about=' . $sec . '#' . $sec, ucfirst($sec)) . '</span>';
    }
    if (preg_match('#^10\.[0-9]{4,9}/[A-Za-z0-9._-]{1,100}$#D', $doi)) {
        $items[] = '<span class="item">Cite: ' . lg_build_link('https://doi.org/' . $doi, 'doi:' . h($doi)) . '</span>';
    }
    // L'indirizzo è quello che vede il server (lo stesso scritto nel registro delle domande), in forma canonica.
    // Porta a RIPEstat, che vale per ogni registro: nulla gli viene inviato finché il visitatore non segue il collegamento.
    $bin = filter_var($addr, FILTER_VALIDATE_IP) !== false ? @inet_pton($addr) : false;
    $ip = is_string($bin) ? inet_ntop($bin) : false;
    if (is_string($ip)) {
        $items[] = '<span class="item ipitem">Your IP: ' . lg_build_link('https://stat.ripe.net/resource/' . rawurlencode($ip),
            '<span class="ip">' . h($ip) . '</span>', 'Look up this address in RIPEstat') . '</span>';
    }
    return $items;
}

/**
 * Riga a piè di pagina, come negli altri siti della famiglia: release, commit in uso, collegamento per
 * contribuire, privacy, accessibilità, come citare, indirizzo del visitatore.
 * Release e commit compaiono solo se 'build_file' li dichiara; senza 'project_url' mancano le tre voci del progetto.
 */
function lg_render_build(): string
{
    $c = lg_cfg();
    $project = rtrim((string)($c['project_url'] ?? ''), '/');
    $items = [];
    if (preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#D', $project)) {
        $b = lg_build_info();
        if ($b['release'] !== null) {
            $items[] = '<span class="item">' . lg_build_link($project . '/releases/tag/v' . $b['release'],
                'Release <strong class="relver">v' . h($b['release']) . '</strong>') . '</span>';
        }
        if ($b['commit'] !== null) {
            $items[] = '<span class="item">' . lg_build_link($project . '/commit/' . $b['commit'],
                'Source ' . h(substr($b['commit'], 0, 7)) . ($b['when'] !== null ? '@' . h($b['when']) : '')) . '</span>';
        }
        $items[] = '<span class="item">' . lg_build_link($project, 'Contribute') . '</span>';
    }
    $doi = $c['cite_doi'] ?? '';
    $items = array_merge($items, lg_build_extra(is_string($doi) ? $doi : '', (string)($_SERVER['REMOTE_ADDR'] ?? '')));
    // uno spazio tra le voci dà al browser un punto in cui andare a capo sugli schermi stretti
    return '<p class="build small muted">' . implode(' ', $items) . '</p>';
}

/**
 * $opt: html = risultato già reso; snap = id del risultato salvato (riquadro del link);
 * saved = risultato salvato aperto con ?id= (riquadro «Saved result»); missing = id inesistente o scaduto.
 */
/** Nome del comando senza i segnaposto finali (IP_ADDRESS, PREFIX AS…). */
function lg_cmd_name(string $t): string
{
    return trim((string)preg_replace('/(\s+[A-Z][A-Z_|]*)+$/', '', LG_TYPES[$t] ?? ''));
}

/** Descrizione del sito nei metadati della pagina. Testo semplice: chi lo usa passa da h(). */
function lg_description(): string
{
    return 'Public looking glass of ' . lg_as() . (lg_operator() !== '' ? ' (' . lg_operator() . ')' : '')
        . ': BGP routes, RPKI validation, ping, traceroute and mtr from the ' . lg_as() . ' border ' . lg_one_or_many('router', 'routers') . '.';
}

/** Il testo giusto per un solo router o per più di uno ('routers' in config.php può averne quanti si vuole). */
function lg_one_or_many(string $one, string $many): string
{
    return count(lg_cfg()['routers']) === 1 ? $one : $many;
}

/** Logo dell'operatore ('logo' in config.php): [indirizzo, larghezza e altezza mostrate, larghezza e altezza del file], o null. */
function lg_logo(string $key = 'logo'): ?array
{
    return lg_image(lg_cfg()[$key] ?? null, $key === 'logo' ? 52 : 32);
}

/** Un'immagine dichiarata in config.php ('src' in public_html/, misure): null se non è valida. $d = misura se manca. */
function lg_image(mixed $l, int $d): ?array
{
    if (!is_array($l) || !is_string($l['src'] ?? null) || !preg_match('#^/[A-Za-z0-9._-]+\.(?:png|svg|jpg|webp)$#D', $l['src'])) {
        return null;
    }
    $n = static fn(mixed $v, int $d): int => is_int($v) && $v > 0 && $v <= 4096 ? $v : $d;
    $w = $n($l['width'] ?? null, $d);
    $h = $n($l['height'] ?? null, $d);
    return ['src' => $l['src'], 'w' => $w, 'h' => $h, 'fw' => $n($l['file_width'] ?? null, $w), 'fh' => $n($l['file_height'] ?? null, $h)];
}

/**
 * Riconoscimenti a piè di pagina ('credits' in config.php, facoltativo): gruppi con un'etichetta («Member of»,
 * «RPKI validation by») e uno o più loghi, ciascuno con il nome e il collegamento al sito di chi è nominato.
 * Restituisce solo ciò che è valido: un logo senza nome, con un'immagine fuori da public_html/ o con un indirizzo
 * che non è https viene saltato, un gruppo rimasto senza loghi anche. Ogni voce:
 * ['label' => testo, 'logos' => [['src','w','h','fw','fh','name','url','text' => bool], ...]].
 */
function lg_credits(): array
{
    $out = [];
    $groups = lg_cfg()['credits'] ?? null;
    foreach (is_array($groups) ? $groups : [] as $g) {
        $logos = [];
        foreach (is_array($g) && is_array($g['logos'] ?? null) ? $g['logos'] : [] as $l) {
            $img = lg_image($l, 28);
            $name = is_array($l) && is_string($l['name'] ?? null) ? trim($l['name']) : '';
            $url = is_array($l) && is_string($l['url'] ?? null) ? $l['url'] : '';
            if ($img === null || $name === '' || strlen($name) > 60 || !preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#D', $url)) {
                continue;
            }
            $logos[] = $img + ['name' => $name, 'url' => $url, 'text' => ($l['text'] ?? false) === true];
        }
        $label = is_array($g) && is_string($g['label'] ?? null) ? trim($g['label']) : '';
        if ($logos !== [] && strlen($label) <= 60) {
            $out[] = ['label' => $label, 'logos' => $logos];
        }
    }
    return $out;
}

/**
 * La riga dei riconoscimenti. Ogni logo è un collegamento che si apre in una nuova scheda, come le voci della riga
 * del progetto. Il nome è il testo alternativo dell'immagine; con 'text' il nome è scritto accanto (per i loghi
 * che sono solo un disegno) e l'immagine non ha testo. Le immagini con il nome dentro stanno su un fondo bianco,
 * perché sono disegnate per quello e nel tema scuro non si leggerebbero.
 */
function lg_render_credits(): string
{
    $li = '';
    foreach (lg_credits() as $g) {
        $links = [];
        foreach ($g['logos'] as $l) {
            $size = ' width="' . $l['w'] . '" height="' . $l['h'] . '">';
            $links[] = '<a href="' . h($l['url']) . '" target="_blank" rel="noopener">'
                . ($l['text'] ? '<img src="' . h($l['src']) . '" alt=""' . $size . '<span class="nm">' . h($l['name']) . '</span>'
                    : '<img class="chip" src="' . h($l['src']) . '" alt="' . h($l['name']) . '"' . $size)
                . '<span class="sr"> (opens in a new tab)</span></a>';
        }
        $last = array_pop($links);
        $li .= '<li>' . ($g['label'] !== '' ? h($g['label']) . ' ' : '') . ($links !== [] ? implode(', ', $links) . ' and ' : '') . $last . '</li>';
    }
    return $li === '' ? '' : '<ul class="credits small muted" aria-label="Credits">' . $li . '</ul>';
}

/**
 * Metadati del <head> (2026-12-02): autore, descrizione e dati per le anteprime dei link (Open Graph e
 * Twitter card). Un risultato salvato descrive sé stesso e dichiara il proprio indirizzo permanente; ogni
 * altra pagina descrive il sito. L'immagine è il logo (60x60: alcune applicazioni vogliono immagini più
 * grandi e non la mostrano). Ogni valore passa da h(): l'argomento della domanda lo scrive il visitatore.
 */
function lg_head_meta(string $title, array $req, ?array $saved = null): string
{
    $c = lg_cfg();
    $home = rtrim((string)$c['public_url'], '/') . '/';
    $desc = lg_description();
    $logo = lg_logo();
    $url = $home;
    if ($saved !== null) {
        $desc = 'Saved result: ' . lg_cmd_name($req['t']) . ($req['q'] !== '' ? ' ' . $req['q'] : '')
            . ', measured on ' . lg_snap_when_where($saved) . '.';
        $url = lg_snap_url((string)$saved['id']);
    }
    $m = '';
    if (($c['author'] ?? '') !== '') {
        $m .= '<meta name="author" content="' . h($c['author']) . '">';
    }
    $m .= '<meta name="description" content="' . h($desc) . '">';
    foreach (['og:type' => 'website', 'og:site_name' => 'Looking glass ' . lg_as(), 'og:title' => $title,
              'og:description' => $desc, 'og:url' => $url] + ($logo === null ? [] : ['og:image' => $home . ltrim($logo['src'], '/'),
              'og:image:width' => (string)$logo['fw'], 'og:image:height' => (string)$logo['fh'], 'og:image:alt' => lg_logo('operator_logo') === null ? lg_network_name() : 'Looking glass ' . lg_as()]) as $k => $v) {
        $m .= '<meta property="' . $k . '" content="' . h($v) . '">';
    }
    return $m . '<meta name="twitter:card" content="summary">';
}

function lg_page(array $req, ?array $result, array $opt = []): string
{
    $shown = $result !== null || isset($opt['html']) || !empty($opt['missing']);
    $c = lg_cfg();
    $radios = function (string $name, array $opts, string $sel): string {
        $s = '';
        foreach ($opts as $v => $label) {
            $id = $name . '-' . $v;
            $s .= '<label for="' . h($id) . '"><input type="radio" id="' . h($id) . '" name="' . h($name)
                . '" value="' . h((string)$v) . '"' . ((string)$v === $sel ? ' checked' : '') . '> ' . $label . '</label>';
        }
        return $s;
    };
    $routers = [];
    foreach ($c['routers'] as $k => $r) {
        $routers[$k] = h($r['place']) . ' <span class="muted">' . h($r['host']) . '</span>';
    }
    $opts = '';
    $help = lg_arg_help();
    foreach (LG_TYPES as $v => $label) {
        [$hint, $ph] = $help[$v] ?? ['', ''];
        $opts .= '<option value="' . h($v) . '"' . ($v === $req['t'] ? ' selected' : '')
            . ' data-hint="' . h($hint) . '" data-ph="' . h($ph) . '"'
            . (in_array($v, LG_HOST_TYPES, true) ? ' data-host="1"' : '') . '>' . h($label) . '</option>';
    }
    $robots = $shown || isset($opt['about']) ? '<meta name="robots" content="noindex">' : '';
    // titolo della scheda con la domanda (WCAG 2.4.2) e campo segnato se l'errore riguarda l'argomento (3.3.1)
    $title = 'Looking glass ' . lg_as();
    if ($shown && empty($opt['missing'])) {
        $cmdName = lg_cmd_name($req['t']);
        $title = ($req['q'] !== '' ? $req['q'] . ' · ' : '') . $cmdName . (isset($opt['saved']) ? ' · saved result' : '') . ' · ' . $title;
    }
    $invalid = isset($result['error']) && ($result['status'] ?? 0) === 400 ? ' aria-invalid="true" aria-describedby="lg-err"' : '';
    // «New query»: stesso router, comando e versione IP, campo e risultato vuoti (senza q non si esegue nulla)
    $newq = !$shown ? '' : '<a class="newq" href="' . h('/?' . http_build_query(
        ['r' => $req['r'], 't' => $req['t']] + (($req['v'] ?? '4') === '6' ? ['v' => '6'] : []))) . '">New query</a>';
    $contact = $c['contact'] !== ''
        ? ' Contact: <a href="mailto:' . h($c['contact']) . '">' . h($c['contact']) . '</a>.'
        : '';

    // Logo dell'intestazione ('logo') e logo dell'operatore a piè di pagina ('operator_logo', facoltativo).
    // Senza 'operator_logo' quello dell'intestazione È il logo dell'operatore: ne porta il nome e, se config.php
    // indica il suo sito ('home_url'), il collegamento. Con 'operator_logo' nome e collegamento passano a piè di
    // pagina, e l'immagine dell'intestazione è il logo del looking glass: porta alla pagina vuota come il titolo
    // che ha accanto, e per questo è fuori dall'ordine di tabulazione e nascosta ai lettori di schermo (lo stesso
    // collegamento due volte di seguito, una delle quali senza testo, è solo rumore).
    $logo = lg_logo();
    $opLogo = lg_logo('operator_logo');
    $site = (string)($c['home_url'] ?? '');
    $site = preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#D', $site) ? $site : '';
    $logoHtml = '';
    if ($logo !== null && $opLogo !== null) {
        $logoHtml = '<a class="logo" href="/" tabindex="-1" aria-hidden="true"><img src="' . h($logo['src']) . '" alt="" width="'
            . $logo['w'] . '" height="' . $logo['h'] . '"></a>';
    } elseif ($logo !== null) {
        $img = '<img src="' . h($logo['src']) . '" alt="' . h(lg_network_name()) . '" width="' . $logo['w'] . '" height="' . $logo['h'] . '">';
        $logoHtml = $site !== ''
            ? '<a class="logo" href="' . h($site) . '" title="' . h(lg_network_name()) . '">' . $img . '</a>'
            : '<span class="logo">' . $img . '</span>';
    }
    // a piè di pagina: immagine e nome dell'operatore in un solo collegamento (il nome è il testo: l'immagine non ne ha)
    $opHtml = '';
    if ($opLogo !== null) {
        $in = '<img src="' . h($opLogo['src']) . '" alt="" width="' . $opLogo['w'] . '" height="' . $opLogo['h'] . '">'
            . '<span>' . h(lg_network_name()) . '</span>';
        $opHtml = '<p class="oplogo small">' . ($site !== '' ? '<a href="' . h($site) . '">' . $in . '</a>' : '<span class="op">' . $in . '</span>') . '</p>';
    }

    return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . h($title) . '</title>' . $robots . lg_head_meta($title, $req, $opt['saved'] ?? null)
        . '<link rel="stylesheet" href="/lg.css?v=17"><script src="/lg.js?v=3" defer></script></head><body><main>'
        . '<header>' . $logoHtml
        . '<div><h1><a class="home" href="/" title="New query">Looking glass <span class="brand">' . lg_as() . '</span></a></h1>'
        . '<p>BGP routes, ping and traceroute from the ' . lg_as() . ' border ' . lg_one_or_many('router', 'routers') . '.</p></div></header>'
        . '<form class="lgform" method="get" action="/">'
        . '<fieldset><legend>Router</legend>' . $radios('r', $routers, $req['r']) . '</fieldset>'
        . '<fieldset><legend><label for="t">Command</label></legend><select id="t" name="t">' . $opts . '</select></fieldset>'
        . '<div class="q"><label for="q">Argument <span class="muted" id="qhint">(' . h($help[$req['t']][0] ?? '') . ')</span></label>'
        . '<div class="qrow"><input id="q" name="q" type="text" inputmode="text" maxlength="128"'
        . ' autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="' . h($help[$req['t']][1] ?? '') . '"'
        . ' value="' . h($req['q']) . '"' . $invalid . '><button type="submit">Run</button>' . $newq . '</div></div>'
        . '<div class="ver"><span class="muted">Host names with ping, traceroute and mtr:</span> '
        . $radios('v', ['4' => 'IPv4', '6' => 'IPv6'], $req['v'] ?? '4') . '</div>'
        . '</form>'
        // mostrato da lg.js mentre il router risponde (senza JavaScript resta nascosto)
        . '<div id="wait" class="wait" hidden role="status" aria-live="polite"><span class="spin" aria-hidden="true"></span>'
        . '<span><strong>Waiting for the router…</strong> <span class="muted">Most answers take a few seconds; '
        . 'traceroute and mtr up to ' . (int)$c['timeout_trace'] . ' seconds.</span></span></div>'
        . (isset($opt['saved']) ? lg_render_saved_note($opt['saved']) : '')
        . (!empty($opt['missing']) ? '<section class="result"><p class="err" role="alert">This saved result does not exist or has expired '
            . '(results are kept for ' . (int)$c['snapshot_days'] . ' days).</p></section>' : '')
        . ($opt['html'] ?? ($result !== null ? lg_render_result($result) : ''))
        . (isset($opt['snap']) ? lg_render_share($opt['snap']) : '')
        . lg_render_guide(isset($opt['about']))   // chiusa (decisione del proprietario, 2026-12-01); aperta solo da /?about=…
        . '<footer>' . $opHtml . ($contact !== '' ? '<p class="small muted">' . ltrim($contact) . '</p>' : '')
        // avviso sul log delle domande (decisione del proprietario, 2026-12-01; conservazione da logrotate)
        . (($c['query_log'] ?? '') !== '' ? '<p class="small muted">Queries and the requesting IP address are logged '
            . 'for security and abuse prevention and kept for 12 months.</p>' : '')
        . lg_render_sources() . lg_render_build() . lg_render_credits() . '</footer>'
        . '</main></body></html>';
}

/**
 * Si esegue solo quando arriva il campo q (modulo inviato o esempio della guida): con un argomento,
 * o con bgp summary che non ne vuole. «New query» e il titolo non portano q, quindi non eseguono nulla.
 */
function lg_wants_run(array $get, array $req): bool
{
    return isset($get['q']) && is_string($get['q']) && ($req['q'] !== '' || $req['t'] === 'summary');
}

/** Una riga JSON per ogni domanda eseguita. Un errore di scrittura non blocca la pagina. */
function lg_log_query(array $req, array $result, float $seconds, ?string $snap = null): void
{
    $path = lg_cfg()['query_log'] ?? '';
    if ($path === '') {
        return;
    }
    $target = $result['target'] ?? null;
    $rec = [
        'time'     => date('c'),
        'client'   => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        'router'   => $req['r'],
        'command'  => $req['t'],
        'query'    => $req['q'],
        'resolved' => is_array($target) && isset($target['host']) ? $target['ip'] : null,
        'status'   => (int)($result['status'] ?? 200),
        'cached'   => !empty($result['res']['cached']),
        'ms'       => (int)round($seconds * 1000),
        'error'    => $result['error'] ?? null,
        'snapshot' => $snap,
        'ua'       => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
    ];
    $line = json_encode($rec, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($line === false || @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
        error_log('lg: log delle domande non scrivibile: ' . $path);
    }
}

function lg_main(): void
{
    date_default_timezone_set(lg_timezone());
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET' && $method !== 'HEAD') {
        http_response_code(405);
        header('Allow: GET, HEAD');
        echo 'Method not allowed';
        return;
    }
    if (lg_is_ai((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
        // AI escluse del tutto: nessuna pagina, nemmeno i risultati salvati; robots.txt (file statico) resta leggibile
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo lg_ai_message();
        return;
    }
    $req = lg_request();
    $result = null;
    $opt = [];
    $id = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : null;
    if ($id !== null) {
        // risultato salvato: nessuna domanda ai router
        $s = lg_snap_load($id);
        if ($s === null) {
            http_response_code(404);
            $opt['missing'] = true;
        } else {
            $c = lg_cfg();
            $req = ['r' => isset($c['routers'][$s['router']]) ? $s['router'] : $req['r'],
                    't' => isset(LG_TYPES[$s['command']]) ? $s['command'] : $req['t'],
                    'q' => (string)$s['query'], 'v' => (string)$s['ver'] === '6' ? '6' : '4'];
            $opt = ['saved' => $s, 'html' => $s['html'], 'snap' => $s['id']];
        }
        echo lg_page($req, null, $opt);
        return;
    }
    // voci «Privacy» e «Accessibility» della riga a piè di pagina: la stessa pagina, con la guida aperta
    if (($about = lg_about($_GET)) !== null) {
        $opt['about'] = $about;
    }
    if ($method === 'GET' && lg_wants_run($_GET, $req)) {
        lg_gc();
        $t0 = microtime(true);
        // Robot dichiarati: nessuna domanda ai router, e nemmeno limiti, cache o risultato salvato.
        // Il rifiuto resta nel registro delle domande (status 403).
        $result = lg_is_robot((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))
            ? ['error' => LG_ROBOT_MSG, 'status' => 403, 'type' => $req['t']]
            : lg_handle($req);
        $opt['html'] = lg_render_result($result);
        if (!isset($result['error']) && isset($result['res'])) {
            // la stessa risposta (anche dalla cache) tiene lo stesso indirizzo permanente
            $sid = $result['res']['snap'] ?? null;
            if (!is_string($sid) || lg_snap_load($sid) === null) {
                $sid = lg_snap_save($req, (int)$result['res']['t'], $opt['html']);
                if ($sid !== null && isset($result['cache_key'])) {
                    $res = $result['res'];
                    unset($res['cached']);
                    lg_cache_put($result['cache_key'], ['snap' => $sid] + $res);
                }
            }
            if ($sid !== null) {
                $opt['snap'] = $sid;
            }
        }
        lg_log_query($req, $result, microtime(true) - $t0, $opt['snap'] ?? null);
        if (isset($result['status'])) {
            http_response_code($result['status']);
        }
    }
    echo lg_page($req, $result, $opt);
}
