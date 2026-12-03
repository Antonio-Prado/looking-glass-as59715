<?php
// Configurazione usata dai test: la rete da cui vengono le risposte in fixtures/ (AS59715, due router).
//
// I test NON leggono app/config.php. Chi adatta il looking glass alla propria rete cambia quel file, e i test
// continuano a provare il codice con i dati per cui i fixture sono stati raccolti; tests/install.php controlla
// invece app/config.php e i file dell'installazione, e tests/identity.php prova il codice con un'altra rete.
// Le chiavi sono quelle di app/config.php (lì sono spiegate). Di diverso ci sono il logo, che è un'immagine di
// prova in tests/assets/, e il file delle sezioni dell'operatore, che è tests/about.php.
declare(strict_types=1);

$base = getenv('LG_BASE') ?: sys_get_temp_dir() . '/lg-test';

return [
    'asn'      => 59715,
    'operator' => 'SBTAP',
    'home_url' => 'https://as59715.net/',
    'logo'     => ['src' => '/logo-test.png', 'width' => 52, 'height' => 52, 'file_width' => 60, 'file_height' => 60],
    'operator_logo' => ['src' => '/logo-test.png', 'width' => 32, 'height' => 32, 'file_width' => 60, 'file_height' => 60],
    'credits' => [   // nomi e siti di esempio: quelli veri sono in app/config.php
        ['label' => 'Validated by', 'logos' => [
            ['src' => '/logo-test.png', 'width' => 28, 'height' => 28, 'file_width' => 60, 'file_height' => 60, 'name' => 'Example Validator', 'url' => 'https://example.net/validator', 'text' => true],
            ['src' => '/logo-test.png', 'width' => 28, 'height' => 28, 'file_width' => 60, 'file_height' => 60, 'name' => 'Example Tool', 'url' => 'https://example.org/'],
        ]],
        ['label' => 'Member of', 'logos' => [
            ['src' => '/logo-test.png', 'width' => 28, 'height' => 28, 'file_width' => 60, 'file_height' => 60, 'name' => 'Example Registry', 'url' => 'https://example.org/registry'],
        ]],
    ],
    'timezone' => 'Europe/Rome',
    'texts' => [
        'summary_note'  => 'External BGP sessions with public AS numbers, the iBGP session between the two AS59715 border routers, '
            . 'the AS112 service and the Team Cymru sessions. Other internal sessions and neighbor addresses are not shown.',
        'guide_summary' => 'BGP sessions with external neighbors (public AS numbers), the iBGP session between the two AS59715 border routers, '
            . 'the AS112 service and the Team Cymru sessions: neighbor AS, address family, state, uptime, prefixes received, accepted and active. '
            . 'Other internal sessions and neighbor addresses are not shown.',
        'guide_routers' => 'San Benedetto del Tronto and Ascoli Piceno reach the Internet through different upstreams, so their paths can differ.',
    ],
    'about_file' => __DIR__ . '/about.php',   // tests/about.php

    'base'       => $base,
    'var'        => $base . '/var',
    'run'        => $base . '/run',
    'ssh_bin'    => '/usr/bin/ssh',
    'ssh_config' => $base . '/ssh/config',

    'sudo_bin'    => '/usr/bin/sudo',
    'runner'      => '/usr/local/sbin/lg-runner',
    'runner_user' => 'lgssh',

    'routers' => [
        'sbt' => ['host' => 'edge-01-sbt', 'place' => 'San Benedetto del Tronto', 'source4' => '185.5.200.1', 'lon' => 13.883, 'lat' => 42.944],
        'ap'  => ['host' => 'edge-01-ap',  'place' => 'Ascoli Piceno',            'source4' => '185.5.202.1', 'lon' => 13.575, 'lat' => 42.854],
    ],

    'ssh_persist'   => 600,
    'queue_wait'    => 25,
    'timeout'       => 20,
    'timeout_trace' => 30,
    'max_output'    => 1048576,

    'cache_ttl'     => 60,

    'client_limits' => [60 => 10, 3600 => 100],
    'router_limits' => [60 => 20],
    'heavy_limits'  => [60 => 3, 3600 => 30],
    'max_output_type' => ['aspath' => 65536, 'asn' => 65536, 'summary' => 524288],

    'data_db'        => $base . '/data/lg.sqlite',
    'rpki_api'       => 'https://rpki.as59715.net',
    // Senza un validatore proprio ('rpki_api' vuoto) si può usare quello pubblico di Cloudflare: l'indirizzo qui
    // sotto è l'interfaccia del suo portale rpki.cloudflare.com, che non ha documentazione né garanzie pubblicate.
    // Il server (non il visitatore) gli manda prefisso e AS di origine di ogni validità chiesta, e ogni quarto
    // d'ora ne legge l'elenco ASPA. È più lento di un validatore in casa: 'timeout' e 'budget' prendono qui il
    // posto di 'rpki_timeout' ed 'enrich_budget'. Finché 'rpki_api' ha un valore questa chiave non è usata;
    // 'url' vuoto, o la chiave assente, e senza 'rpki_api' ROA e ASPA restano «not checked».
    'rpki_public'    => ['url' => 'https://rpki.cloudflare.com/api/graphql', 'timeout' => 3.0, 'budget' => 6.0],
    'rpki_timeout'   => 1.5,
    'enrich_budget'  => 2.5,
    'enrich_ttl'     => 900,
    'aspa_max_age'   => 7200,
    'aspa_min_count' => 1000,
    'asn_source'     => 'https://ftp.ripe.net/ripe/asnames/asn.txt',
    'asn_refresh'    => 86400,
    'asn_min_count'  => 50000,
    'nlnog_dir'      => $base . '/vendor/nlnog/communities',
    'flags_dir'      => $base . '/public_html/flags',
    'http_ua'        => 'AS59715-looking-glass/1.0 (+https://lg.as59715.net/)',

    'query_log'      => $base . '/log/access_queries.log',

    'snapshot_days'  => 365,
    'public_url'     => 'https://lg.as59715.net/',

    'project_url' => 'https://github.com/Antonio-Prado/ultimate-looking-glass',
    'build_file'  => $base . '/build.json',
    'cite_doi'    => '',

    'contact' => 'noc@as59715.net',

    'author' => 'Antonio Prado',

    'feeds' => [
        50 => 'AGID', 60 => 'MANUAL', 61 => 'FEODO',
        62 => 'SPAMHAUS DROP', 63 => 'SPAMHAUS EDROP', 64 => 'SPAMHAUS DROPv6',
        65 => 'DSHIELD', 67 => 'MYIP v6', 69 => 'BLOCKLIST.DE',
        70 => 'TOR', 71 => 'CINSSCORE', 72 => 'HONEYPOT',
        73 => 'PALLEBONE', 74 => 'MITRA', 75 => 'ULTIMATE',
        76 => 'GNX', 77 => 'SHADOWHACKER', 78 => 'SHADOWHOSTING', 79 => 'PIRACY',
        80 => 'IPSUM', 81 => 'GREENSNOW', 82 => 'ET COMPROMISED',
        83 => 'TURRIS', 84 => 'C2INTEL', 85 => 'BINARY DEFENSE', 86 => 'INTERSERVER',
        87 => 'ABUSEIPDB', 88 => 'DATA-SHIELD', 89 => 'SBLAM', 90 => 'STOPFORUMSPAM',
    ],
    'summary_ibgp_peers' => [
        '169.254.63.74' => 'edge-01-sbt', '2a02:cdc5:9715:169:169:254:63:74' => 'edge-01-sbt',
        '169.254.63.100' => 'edge-01-ap', '2a02:cdc5:9715:169:169:254:63:100' => 'edge-01-ap',
    ],
    'summary_show_asn' => [112],
    'summary_labels' => [
        64496 => 'Team Cymru UTRS',
        65332 => 'Team Cymru BOGONS',
    ],
    'manual_feed'         => 60,
    'feeds_disabled'      => [63, 67, 73, 75, 76, 77, 78, 89],
    'feed_sources'        => ['198.51.100.243'],
    'blackhole_community' => '59715:666',
];
