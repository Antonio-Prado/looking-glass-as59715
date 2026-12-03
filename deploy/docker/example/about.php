<?php
// The "Accessibility" and "Privacy" sections of the guide: the text of the operator of THIS installation.
// This example says what is true for the container image as it is published. Read it, and change what is
// different in your installation: your reverse proxy and its logs, how long you keep the logs of the
// container, anything you checked or did not check yourself.
//
// The file returns a function that receives the configuration and gives the HTML of the two sections, without
// the title. An empty or missing section is not shown, and neither is its item at the bottom of the page.
// The HTML reaches the page as it is: every variable value must go through h().
declare(strict_types=1);

return static function (array $c): array {
    $mail = $c['contact'] !== '' ? '<a href="mailto:' . h($c['contact']) . '">' . h($c['contact']) . '</a>' : '';
    $logged = ($c['query_log'] ?? '') !== '';
    $cloudflare = ($c['rpki_api'] ?? '') === '' && ($c['rpki_public']['url'] ?? '') !== '';
    return [
        'accessibility' => '<p>This looking glass runs the software of the project linked at the bottom of the page (“Contribute”). '
        . 'The project checks its pages at every change with the axe-core automated testing tool, in the light theme, in the dark theme '
        . 'and at a width of 420 pixels, against the Web Content Accessibility Guidelines (WCAG) 2.2 at level AA. '
        . 'This installation has not been audited separately.</p><ul>'
        . '<li><strong>Keyboard</strong>: the form, the links and the tooltips can be reached with the Tab key, and the focused element has a visible outline.</li>'
        . '<li><strong>Screen readers</strong>: every form field has a label, errors are announced, and the title of the page names the query.</li>'
        . '<li><strong>Colour</strong>: the light and the dark theme follow your system setting. ROA and ASPA states are words as well as colours.</li>'
        . '<li><strong>Without JavaScript</strong>: everything works.</li></ul>'
        . '<p>If you meet a barrier, ' . ($mail !== '' ? 'write to ' . $mail . ' or ' : '') . 'open an issue in the project repository.</p>',
        'privacy' => '<ul>'
        . ($logged ? '<li><strong>Queries</strong>: every query is logged with the address it comes from, the time, the router, the command, the argument '
        . 'and the browser identification (User-Agent), for security and abuse prevention. The log is kept for 12 months.</li>' : '')
        . '<li><strong>Web server</strong>: like any web server, ours records every request (address, time, page requested, browser identification) in its access log.</li>'
        . '<li><strong>Limits</strong>: the address is also used to count the queries of the last hour (an IPv6 address counts as its /64).</li>'
        . '<li><strong>Saved results</strong>: a permanent link keeps the query and its answer for ' . (int)$c['snapshot_days'] . ' days, not the address of who asked. '
        . 'Anyone who has the link can open it.</li>'
        . ($cloudflare ? '<li><strong>RPKI</strong>: ROA validity is asked to the public RPKI validator of Cloudflare. Our server sends it the prefix and the origin AS '
        . 'of the routes shown, never your address.</li>' : '')
        . '<li><strong>Your address at the bottom of the page</strong> is the one your request came from, as the server sees it. '
        . 'It links to RIPEstat; nothing is sent to RIPEstat, or to GitHub, unless you follow a link.</li>'
        . '<li><strong>Nothing else</strong>: the page sets no cookies, stores nothing in your browser and loads nothing from other sites. '
        . 'Ping and traceroute leave from the routers: the destination sees the address of the router, not yours.</li></ul>'
        . ($mail !== '' ? '<p class="small">Questions about these data: ' . $mail . '.</p>' : ''),
    ];
};
