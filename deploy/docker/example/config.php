<?php
// Example configuration of the container image: an invented network (AS64500, example.net).
// Put your own values in place of the examples. deploy/README.md, step A1, explains every key, and the file
// app/config.php of the repository shows the configuration of a real network (AS59715) with all its comments.
// No secret goes here: the SSH key is made by the container and stays in its data volume.
declare(strict_types=1);

// The folder of the site inside the container: do not change it.
$base = getenv('LG_BASE') ?: dirname(__DIR__);

return [
    // ---- Your network
    'asn'      => 64500,                     // your AS number, an integer
    'operator' => 'Example Net',             // short name of the operator ('' = the AS number only)
    'home_url' => 'https://example.net/',    // web site of the operator ('' = no link)
    // Logo of the header, a file in /config/public/ ('src' => '' = no logo): the size it is shown at and the
    // size of the file. /logo-lg.png is the logo of the project, which you may keep. If you change the file,
    // name it in /config/public/robots.txt too (a copy of public_html/robots.txt with your "Allow:" line).
    'logo'     => ['src' => '/logo-lg.png', 'width' => 52, 'height' => 52, 'file_width' => 120, 'file_height' => 120],
    // Logo of the operator in the footer, with its name and the link to 'home_url' (optional).
    'operator_logo' => ['src' => ''],
    // Credits, the last row of the footer (optional): see app/config.php of the repository for the format.
    'credits'  => [],
    'timezone' => 'UTC',                     // time zone of the dates shown
    // Sentences about what the code cannot know of your network (plain text; '' = a generic sentence or none)
    'texts' => [
        'summary_note'  => '',
        'guide_summary' => '',
        'guide_routers' => '',
    ],
    // The "Accessibility" and "Privacy" sections of the guide: /config/about.php
    'about_file' => __DIR__ . '/about.php',

    // ---- Your routers: as many as you want, at least one. The key is the value of r in the address of the
    // page; 'host' is the name of a Host block in /config/ssh_config; 'place' is shown as the name of the choice.
    // Optional: 'driver' (default junos), 'source4' (source of ping and traceroute), 'lon' and 'lat' (path map).
    'routers' => [
        'r1' => ['host' => 'router-1', 'place' => 'First City',  'lon' => 12.5, 'lat' => 41.9],
        'r2' => ['host' => 'router-2', 'place' => 'Second City', 'lon' => 9.2,  'lat' => 45.5],
    ],

    // ---- Addresses and names shown in the page
    'public_url'  => 'https://lg.example.net/',   // the address people reach the looking glass at
    'contact'     => 'noc@example.net',           // shown in the footer ('' = none)
    'author'      => '',                          // <meta name="author"> ('' = none)
    'http_ua'     => '',                          // how the looking glass presents itself to the services it asks ('' = AS number and public_url)
    'project_url' => 'https://github.com/Antonio-Prado/ultimate-looking-glass',   // your repository, if you run a modified copy
    'cite_doi'    => '',

    // ---- RPKI: ROA validity and ASPA objects
    // 'rpki_api' is your own validator: the https address of a Routinator, or of anything with the same
    // interface. Left empty, 'rpki_public' is used: the public validator of Cloudflare (the interface of its
    // portal rpki.cloudflare.com, which has no published documentation or guarantee). The server, not the
    // visitor, sends it the prefix and the origin AS of every validity it asks, and reads its list of ASPA
    // objects every 15 minutes: say so in your Privacy section. It is slower than a validator of your own:
    // 'timeout' and 'budget' take the place of 'rpki_timeout' and 'enrich_budget'. With 'rpki_api' empty and
    // 'url' empty too, ROA and ASPA are shown as "not checked".
    'rpki_api'       => '',
    'rpki_public'    => ['url' => 'https://rpki.cloudflare.com/api/graphql', 'timeout' => 3.0, 'budget' => 6.0],
    'rpki_timeout'   => 1.5,
    'enrich_budget'  => 2.5,
    'enrich_ttl'     => 900,
    'aspa_max_age'   => 7200,
    'aspa_min_count' => 1000,
    'asn_source'     => 'https://ftp.ripe.net/ripe/asnames/asn.txt',
    'asn_refresh'    => 86400,
    'asn_min_count'  => 50000,

    // ---- The blackhole service of the network and the internal sessions of bgp summary: none here.
    // See deploy/README.md, step A1, if your network has them.
    'feeds'               => [],
    'manual_feed'         => 0,
    'feeds_disabled'      => [],
    'feed_sources'        => [],
    'blackhole_community' => '',
    'summary_ibgp_peers'  => [],
    'summary_show_asn'    => [],
    'summary_labels'      => [],

    // ---- Limits and timeouts: they can stay as they are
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
    'snapshot_days' => 365,

    // ---- Paths inside the container: do not change them
    'base'        => $base,
    'var'         => $base . '/var',
    'run'         => $base . '/run',
    'ssh_bin'     => '/usr/bin/ssh',
    'ssh_config'  => $base . '/ssh/config',
    'sudo_bin'    => '/usr/bin/sudo',
    'runner'      => '/usr/local/sbin/lg-runner',
    'runner_user' => 'lgssh',
    'data_db'     => $base . '/data/lg.sqlite',
    'nlnog_dir'   => $base . '/vendor/nlnog/communities',
    'flags_dir'   => $base . '/public_html/flags',
    'query_log'   => $base . '/log/access_queries.log',   // one JSON line per query, rotated daily and kept 365 days by the container
    'build_file'  => $base . '/build.json',
];
