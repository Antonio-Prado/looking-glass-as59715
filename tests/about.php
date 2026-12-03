<?php
// Sezioni «Accessibility» e «Privacy» usate dai test (vedi tests/config.php): il testo della rete dei fixture.
// Quello dell'installazione sta in app/about.php, e lo controlla tests/install.php.
declare(strict_types=1);

return static function (array $c): array {
    $mail = $c['contact'] !== '' ? '<a href="mailto:' . h($c['contact']) . '">' . h($c['contact']) . '</a>' : '';
    $logged = ($c['query_log'] ?? '') !== '';
    return [
        'accessibility' => '<p>This looking glass is meant to be usable by everyone, including people who use a keyboard, a screen reader, magnification or a small screen. '
        . 'The target is conformance with the Web Content Accessibility Guidelines (WCAG) 2.2 at level AA. '
        . 'At every change the pages are checked with the axe-core automated testing tool, in the light theme, in the dark theme and at a width of 420 pixels, '
        . 'and it reports no violations. They have not been audited by an independent body or tested with screen-reader users, '
        . 'so there may be gaps that an automated tool cannot find.</p><ul>'
        . '<li><strong>Keyboard</strong>: the form, the links, the tooltips of AS numbers, communities and ROAs, and the text output of the routers '
        . 'when it scrolls sideways can be reached with the Tab key. The focused element has a visible outline.</li>'
        . '<li><strong>Screen readers</strong>: every form field has a label; a tooltip is read together with the element it describes; errors are announced, '
        . 'and so is the notice that the router is answering; the title of the page names the query. Flags are decorative: the country is written in the tooltip. '
        . 'The path map has a text description, and the list under it says the same.</li>'
        . '<li><strong>Colour</strong>: the light and the dark theme follow your system setting. ROA and ASPA states are words as well as colours.</li>'
        . '<li><strong>Small screens and zoom</strong>: the layout adapts to narrow screens; wide tables and the text output of the routers scroll sideways inside their own box.</li>'
        . '<li><strong>Without JavaScript</strong>: everything works. The script only shows that a query is in progress and adds the button that copies the permanent link.</li>'
        . '<li><strong>Motion</strong>: the only animation is the indicator shown while the router answers; it slows down if your system asks for reduced motion.</li></ul>'
        . '<p>Known limitations: an AS path search can return a long table, tiring to read with a screen reader; the numbers on the path map are small '
        . '(their contrast was checked by hand); the pages that the links at the bottom lead to (GitHub, RIPEstat) are not under our control. '
        . 'If you meet a barrier, ' . ($mail !== '' ? 'write to ' . $mail . ' or ' : '') . 'open an issue in the project repository '
        . '(“Contribute” at the bottom of the page), saying what you were trying to do and which browser and assistive technology you use.</p>',
        'privacy' => '<ul>'
        . ($logged ? '<li><strong>Queries</strong>: every query is logged with the address it comes from, the time, the router, the command, the argument '
        . 'and the browser identification (User-Agent), for security and abuse prevention. The log is kept for 12 months.</li>' : '')
        . '<li><strong>Web servers</strong>: like any web server, ours record every request (address, time, page requested, browser identification) in their access logs.</li>'
        . '<li><strong>Limits</strong>: the address is also used to count the queries of the last hour (an IPv6 address counts as its /64).</li>'
        . '<li><strong>Saved results</strong>: a permanent link keeps the query and its answer for ' . (int)$c['snapshot_days'] . ' days, not the address of who asked. '
        . 'Anyone who has the link can open it.</li>'
        . '<li><strong>Your address at the bottom of the page</strong> is the one your request came from, as the server sees it. '
        . 'It links to RIPEstat; nothing is sent to RIPEstat, or to GitHub, unless you follow a link.</li>'
        . '<li><strong>Nothing else</strong>: the page sets no cookies, stores nothing in your browser and loads nothing from other sites. '
        . 'Ping and traceroute leave from the routers: the destination sees the address of the router, not yours.</li></ul>'
        . ($mail !== '' ? '<p class="small">Questions about these data: ' . $mail . '.</p>' : ''),
    ];
};
