<?php
// Configurazione del looking glass pubblico di AS59715.
// Nessun segreto qui: la chiave SSH sta in ssh/ (utente lg, 0600).
declare(strict_types=1);

// La cartella del sito è quella che contiene app/: non va scritta qui. LG_BASE la sostituisce (test e runner).
$base = getenv('LG_BASE') ?: dirname(__DIR__);

return [
    // ---- Identità: chi gestisce questo looking glass. Ciò che la pagina dice della rete viene da qui,
    // da 'routers' più sotto e dal file 'about_file'; nel resto del codice non c'è il nome di nessuna rete.
    'asn'      => 59715,                    // numero di AS (intero): riconosce i vicini interni e le community proprie
    'operator' => 'SBTAP',                  // nome breve dell'operatore ('' = solo il numero di AS)
    'home_url' => 'https://as59715.net/',   // sito dell'operatore: collegamento del suo logo ('' = logo senza collegamento)
    // Logo dell'intestazione, in public_html/ ('src' vuoto = nessun logo): misure con cui è mostrato e misure del
    // file, per le anteprime dei link. Il nome del file compare anche in public_html/robots.txt.
    // logo-lg.png è il logo del progetto.
    'logo'     => ['src' => '/logo-lg.png', 'width' => 52, 'height' => 52, 'file_width' => 120, 'file_height' => 120],
    // Logo dell'operatore, in public_html/: a piè di pagina con il suo nome e il collegamento a 'home_url'.
    // Facoltativo ('src' vuoto = niente): senza, il logo dell'intestazione vale come logo dell'operatore e ne
    // porta nome e collegamento, come prima che questa chiave esistesse.
    'operator_logo' => ['src' => '/logo-sbtap.png', 'width' => 32, 'height' => 32, 'file_width' => 60, 'file_height' => 60],
    // Riconoscimenti, ultima riga del piè di pagina (facoltativo: senza la chiave, o con un elenco vuoto, la riga
    // non c'è). Ogni gruppo ha un'etichetta e uno o più loghi in public_html/, con le misure come per 'logo':
    // 'name' è il testo dell'immagine, 'url' il sito (https) a cui porta; 'text' => true scrive il nome accanto,
    // per i loghi che sono solo un disegno. Sono dichiarazioni di questa rete e marchi di altri: un'altra
    // installazione mette i propri o toglie la chiave.
    'credits' => [
        ['label' => 'Member of', 'logos' => [
            ['src' => '/credit-ripe-ncc-member.png', 'width' => 117, 'height' => 28, 'file_width' => 233, 'file_height' => 56, 'name' => 'RIPE NCC member', 'url' => 'https://www.ripe.net/'],
        ]],
        ['label' => 'RPKI validation by', 'logos' => [
            ['src' => '/credit-routinator.png', 'width' => 28, 'height' => 28, 'file_width' => 56, 'file_height' => 56, 'name' => 'Routinator', 'url' => 'https://nlnetlabs.nl/projects/routinator/', 'text' => true],
            ['src' => '/credit-fort.png', 'width' => 62, 'height' => 28, 'file_width' => 124, 'file_height' => 56, 'name' => 'Fort', 'url' => 'https://nicmx.github.io/FORT-validator/'],
        ]],
        ['label' => 'Blackholing by', 'logos' => [
            ['src' => '/credit-openbgpd.png', 'width' => 80, 'height' => 28, 'file_width' => 160, 'file_height' => 56, 'name' => 'OpenBGPD', 'url' => 'https://www.openbgpd.org/'],
            ['src' => '/credit-bird.png', 'width' => 60, 'height' => 28, 'file_width' => 121, 'file_height' => 56, 'name' => 'BIRD', 'url' => 'https://bird.nic.cz/'],
        ]],
        ['label' => 'Bogon and UTRS sessions by', 'logos' => [
            ['src' => '/credit-team-cymru.png', 'width' => 114, 'height' => 28, 'file_width' => 227, 'file_height' => 56, 'name' => 'Team Cymru', 'url' => 'https://www.team-cymru.com/'],
        ]],
        ['label' => 'See also', 'logos' => [
            ['src' => '/credit-aspa-explorer.png', 'width' => 28, 'height' => 28, 'file_width' => 56, 'file_height' => 56, 'name' => 'ASPA Explorer', 'url' => 'https://aspa.ping6.it/', 'text' => true],
        ]],
    ],
    'timezone' => 'Europe/Rome',            // fuso orario delle date mostrate
    // Frasi su ciò che il codice non può sapere della rete (testo semplice; '' = frase generica o nessuna):
    //   summary_note   sotto la tabella di bgp summary: quali sessioni si vedono
    //   guide_summary  la stessa cosa nella guida, nella riga di bgp summary
    //   guide_routers  nella guida: in che cosa differiscono i router
    'texts' => [
        'summary_note'  => 'External BGP sessions with public AS numbers, the iBGP session between the two AS59715 border routers, '
            . 'the AS112 service and the Team Cymru sessions. Other internal sessions and neighbor addresses are not shown.',
        'guide_summary' => 'BGP sessions with external neighbors (public AS numbers), the iBGP session between the two AS59715 border routers, '
            . 'the AS112 service and the Team Cymru sessions: neighbor AS, address family, state, uptime, prefixes received, accepted and active. '
            . 'Other internal sessions and neighbor addresses are not shown.',
        'guide_routers' => 'San Benedetto del Tronto and Ascoli Piceno reach the Internet through different upstreams, so their paths can differ.',
    ],
    // Sezioni «Accessibility» e «Privacy» della guida: il testo dell'operatore ('' = nessuna delle due)
    'about_file' => __DIR__ . '/about.php',

    'base'       => $base,
    'var'        => $base . '/var',   // utente lg: cache e limiti per visitatore
    'run'        => $base . '/run',   // utente lgssh: socket ControlMaster, lock e limiti per router
    'ssh_bin'    => '/usr/bin/ssh',
    'ssh_config' => $base . '/ssh/config',

    // Il sito (lg) non legge la chiave: chiede al runner, che gira come lgssh via sudo
    // (/etc/sudoers.d/lg_as59715_net) e ricontrolla tutto prima di costruire il comando.
    'sudo_bin'    => '/usr/bin/sudo',
    'runner'      => '/usr/local/sbin/lg-runner',
    'runner_user' => 'lgssh',

    // Router: quanti se ne vogliono, almeno uno. L'ordine è quello della pagina: il primo è quello scelto quando
    // l'indirizzo non ne nomina uno, e la guida prende gli esempi dal primo e, una volta, dal secondo.
    // La chiave è il valore del parametro r (lettere, cifre, punto, trattino, trattino basso). Per ogni router:
    //   host      l'alias in ssh/config: lì serve un blocco Host con lo stesso nome (obbligatorio)
    //   place     il luogo, mostrato accanto al nome (obbligatorio)
    //   driver    il file in app/drivers/ per il suo sistema operativo (senza: junos)
    //   source4   origine pubblica di ping e traceroute IPv4 (senza: la sceglie il router)
    //   lon, lat  coordinate per la mappa della vista detail (senza: per quel router niente mappa)
    'routers' => [
        // lon/lat: centro della città, per la mappa della vista detail (app/map.php).
        // source4: origine pubblica di ping e traceroute IPv4. Senza, il router usa l'indirizzo
        // dell'interfaccia d'uscita, e verso le destinazioni raggiunte attraverso l'altro router
        // è il link-local 169.254.63.x: le risposte non tornano (trace fermo al primo salto).
        'sbt' => ['host' => 'edge-01-sbt', 'place' => 'San Benedetto del Tronto', 'source4' => '185.5.200.1', 'lon' => 13.883, 'lat' => 42.944],
        'ap'  => ['host' => 'edge-01-ap',  'place' => 'Ascoli Piceno',            'source4' => '185.5.202.1', 'lon' => 13.575, 'lat' => 42.854],
    ],

    // I router limitano numero e frequenza delle connessioni SSH, per
    // tutti: il LG tiene UNA connessione persistente per router (ControlMaster)
    // e fa passare una domanda alla volta.
    'ssh_persist'   => 600,  // secondi di vita della connessione inattiva
    'queue_wait'    => 25,   // attesa massima in coda per il router (s)
    'timeout'       => 20,   // show route, ping (s)
    'timeout_trace' => 30,   // traceroute (s): oltre si mostra il parziale
    'max_output'    => 1048576,

    'cache_ttl'     => 60,   // stessa domanda allo stesso router entro 60 s = risposta in cache

    // [finestra in secondi => massimo di richieste non in cache]
    'client_limits' => [60 => 10, 3600 => 100],
    'router_limits' => [60 => 20],
    // ricerche per regex/ASN (scorrono tutta la tabella): limite più stretto per visitatore
    'heavy_limits'  => [60 => 3, 3600 => 30],
    // output massimo per comando, per tipo (oltre si taglia e si chiude la sessione)
    'max_output_type' => ['aspath' => 65536, 'asn' => 65536, 'summary' => 524288],

    // Dati di contorno (app/data.php): database scritto dal timer lg-refresh come utente lg.
    'data_db'        => $base . '/data/lg.sqlite',
    'rpki_api'       => 'https://rpki.as59715.net',   // Routinator di AS59715
    // Senza un validatore proprio ('rpki_api' vuoto) si può usare quello pubblico di Cloudflare: l'indirizzo qui
    // sotto è l'interfaccia del suo portale rpki.cloudflare.com, che non ha documentazione né garanzie pubblicate.
    // Il server (non il visitatore) gli manda prefisso e AS di origine di ogni validità chiesta, e ogni quarto
    // d'ora ne legge l'elenco ASPA. È più lento di un validatore in casa: 'timeout' e 'budget' prendono qui il
    // posto di 'rpki_timeout' ed 'enrich_budget'. Finché 'rpki_api' ha un valore questa chiave non è usata;
    // 'url' vuoto, o la chiave assente, e senza 'rpki_api' ROA e ASPA restano «not checked».
    'rpki_public'    => ['url' => 'https://rpki.cloudflare.com/api/graphql', 'timeout' => 3.0, 'budget' => 6.0],
    'rpki_timeout'   => 1.5,    // s per richiesta di validità ROA
    'enrich_budget'  => 2.5,    // s in tutto per le richieste ROA di una pagina
    'enrich_ttl'     => 900,    // cache delle validità ROA (un giro di Routinator)
    'aspa_max_age'   => 7200,   // ASPA più vecchi di così = "non verificato"
    'aspa_min_count' => 1000,   // sotto questa soglia il download si considera rotto
    'asn_source'     => 'https://ftp.ripe.net/ripe/asnames/asn.txt',
    'asn_refresh'    => 86400,
    'asn_min_count'  => 50000,
    'nlnog_dir'      => $base . '/vendor/nlnog/communities',
    'flags_dir'      => $base . '/public_html/flags',
    // come il looking glass si presenta ai servizi a cui chiede dati ('' = numero di AS e 'public_url')
    'http_ua'        => 'AS59715-looking-glass/1.0 (+https://lg.as59715.net/)',

    // Log delle domande: una riga JSON per domanda eseguita (IP del visitatore, router, comando,
    // argomento, esito, durata). Va ruotato ogni giorno e tenuto 365 giorni da logrotate
    // (vedi deploy/README.md). '' = disattivato.
    'query_log'      => $base . '/log/access_queries.log',

    // Risultati salvati con indirizzo permanente (/?id=...): giorni di conservazione e indirizzo pubblico.
    'snapshot_days'  => 365,
    'public_url'     => 'https://lg.as59715.net/',

    // Progetto su GitHub, mostrato a piè di pagina ('' = nessuna riga). Release e commit in uso non stanno
    // nel codice: li scrive chi installa in 'build_file', dopo aver pubblicato il commit, come
    // {"release":"1.1.0","commit":"<40 cifre esadecimali>","date":"2026-12-03T09:57:00+01:00"}.
    // Senza il file, o con valori non validi, la riga mostra solo il collegamento al progetto.
    'project_url' => 'https://github.com/Antonio-Prado/ultimate-looking-glass',
    'build_file'  => $base . '/build.json',
    // Altre voci della stessa riga. «Privacy» e «Accessibility» portano alle sezioni della guida con quel nome
    // ('about_file' qui sopra): descrivono QUESTA installazione, chi ne fa un'altra le riscrive.
    // «Your IP» mostra l'indirizzo da cui arriva la richiesta. «Cite» compare solo con un DOI del progetto qui sotto.
    'cite_doi'    => '',

    // Indirizzo per le segnalazioni mostrato a piè di pagina ('' = nessuno).
    'contact' => 'noc@as59715.net',

    // Autore dichiarato nei metadati della pagina (<meta name="author">; '' = nessuno).
    'author' => 'Antonio Prado',

    // Numerazione dei feed della blackhole (59715:<n>), uguale a quella
    // del server blackhole.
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
    // bgp summary: oltre all'eBGP con AS pubblici si mostrano l'iBGP tra i due router (riconosciuto
    // dall'indirizzo del vicino, che non viene mostrato) e AS112. Gli altri iBGP (server blackhole) no.
    'summary_ibgp_peers' => [
        '169.254.63.74' => 'edge-01-sbt', '2a02:cdc5:9715:169:169:254:63:74' => 'edge-01-sbt',
        '169.254.63.100' => 'edge-01-ap', '2a02:cdc5:9715:169:169:254:63:100' => 'edge-01-ap',
    ],
    'summary_show_asn' => [112],
    // sessioni con AS riservati mostrate comunque, con un'etichetta (sui nostri router li usa solo Team Cymru)
    'summary_labels' => [
        64496 => 'Team Cymru UTRS',
        65332 => 'Team Cymru BOGONS',
    ],
    'manual_feed'         => 60,
    // Feed spenti sul server blackhole: restano in 'feeds' ma non compaiono
    // nella legenda pubblica né come etichetta. Aggiornare quando si spegne o riaccende un feed.
    'feeds_disabled'      => [63, 67, 73, 75, 76, 77, 78, 89],
    // Server blackhole di cui conosciamo la numerazione dei feed: solo sulle
    // instradamenti ricevuti da questi si mostra il nome del feed. Per gli altri
    // (il secondo server, 198.51.100.131) si mostra la community grezza finché
    // il proprietario non conferma che la numerazione è la stessa.
    'feed_sources'        => ['198.51.100.243'],
    'blackhole_community' => '59715:666',
];
