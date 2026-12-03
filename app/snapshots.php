<?php
// Risultati salvati: ogni domanda riuscita viene salvata così com'è stata mostrata (HTML del
// risultato, con AS, ASPA e ROA di quel momento) e ottiene un indirizzo permanente
// /?id=<12 caratteri casuali>. Aprire un risultato salvato non interroga i router.
// Nessun dato personale: l'IP di chi ha chiesto resta solo nel log delle domande.
declare(strict_types=1);

const LG_SNAP_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
const LG_SNAP_ID_RE = '/^[A-HJ-NP-Za-km-z2-9]{12}$/D';

function lg_snap_db(): ?PDO
{
    static $db = false;
    if ($db !== false) {
        return $db;
    }
    $db = null;
    try {
        $db = new PDO('sqlite:' . lg_var() . '/snapshots.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = 3000');
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE IF NOT EXISTS snap (id TEXT PRIMARY KEY, t INTEGER NOT NULL, router TEXT, command TEXT,
                   query TEXT, ver TEXT, html BLOB NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS snap_t ON snap (t)');
    } catch (Throwable $e) {
        error_log('lg: archivio dei risultati non apribile: ' . $e->getMessage());
        $db = null;
    }
    return $db;
}

function lg_snap_new_id(): string
{
    $a = LG_SNAP_ALPHABET;
    $id = '';
    for ($i = 0; $i < 12; $i++) {
        $id .= $a[random_int(0, strlen($a) - 1)];
    }
    return $id;
}

/** Salva l'HTML di un risultato e restituisce l'id, o null se l'archivio non è disponibile. */
function lg_snap_save(array $req, int $t, string $html): ?string
{
    $db = lg_snap_db();
    $z = gzcompress($html, 6);
    if ($db === null || $z === false) {
        return null;
    }
    for ($try = 0; $try < 3; $try++) {
        $id = lg_snap_new_id();
        try {
            $db->prepare('INSERT INTO snap (id, t, router, command, query, ver, html) VALUES (?, ?, ?, ?, ?, ?, ?)')
               ->execute([$id, $t, $req['r'], $req['t'], $req['q'], $req['v'] ?? '4', $z]);
            return $id;
        } catch (Throwable) {
            // id già usato (quasi impossibile): se ne genera un altro
        }
    }
    return null;
}

/** Risultato salvato e non scaduto, o null. */
function lg_snap_load(string $id): ?array
{
    if (!preg_match(LG_SNAP_ID_RE, $id) || ($db = lg_snap_db()) === null) {
        return null;
    }
    try {
        $st = $db->prepare('SELECT id, t, router, command, query, ver, html FROM snap WHERE id = ? AND t >= ?');
        $st->execute([$id, time() - 86400 * (int)lg_cfg()['snapshot_days']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return null;
    }
    if (!$row) {
        return null;
    }
    $html = @gzuncompress((string)$row['html']);
    if ($html === false) {
        return null;
    }
    $row['html'] = $html;
    return $row;
}

/** Cancella i risultati più vecchi della conservazione. */
function lg_snap_gc(): void
{
    $db = lg_snap_db();
    if ($db !== null) {
        try {
            $db->prepare('DELETE FROM snap WHERE t < ?')->execute([time() - 86400 * (int)lg_cfg()['snapshot_days']]);
        } catch (Throwable) {
        }
    }
}

function lg_snap_url(string $id): string
{
    return rtrim(lg_cfg()['public_url'], '/') . '/?id=' . $id;
}

/** Quando e da dove è stata fatta la misura di un risultato salvato (testo semplice: chi lo usa passa da h()). */
function lg_snap_when_where(array $s): string
{
    $router = lg_cfg()['routers'][$s['router']] ?? null;
    return date('Y-m-d H:i:s T', (int)$s['t']) . ' ' . ($s['command'] === 'rpki' ? 'with the ' . lg_as() . ' RPKI validator'
        : 'from ' . ($router ? $router['host'] . ' (' . $router['place'] . ')' : lg_as()));
}

/** Riquadro con l'indirizzo permanente (il bottone Copy lo attiva lg.js). */
function lg_render_share(string $id): string
{
    $url = lg_snap_url($id);
    return '<div class="share"><label for="permalink">Permanent link to this result</label>'
        . '<div class="sharerow"><input id="permalink" type="text" readonly value="' . h($url) . '">'
        . '<button type="button" class="copy" data-copy="permalink" hidden>Copy</button></div></div>';
}

/** Riquadro sopra un risultato salvato: quando e da dove, e come rifare la domanda dal vivo. */
function lg_render_saved_note(array $s): string
{
    $live = '/?' . http_build_query(['r' => $s['router'], 't' => $s['command'], 'q' => (string)$s['query']]
        + ((string)$s['ver'] === '6' ? ['v' => '6'] : []));
    return '<div class="verdict none saved"><p><strong>Saved result</strong>, measured on '
        . h(lg_snap_when_where($s)) . '. It shows the answer as it was then, '
        . 'including AS names, ASPA and ROA data. <a href="' . h($live) . '" rel="nofollow">Run it again now</a></p></div>';
}
