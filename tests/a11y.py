#!/usr/bin/env python3
# Verifica di accessibilità con axe-core sulle pagine che tests/run.php produce dai fixture.
#
#   php tests/run.php fixtures <cartella pagine>
#   python3 tests/a11y.py <cartella pagine> <axe.min.js>
#
# Serve le pagine su 127.0.0.1 insieme ai file di public_html/ (foglio di stile, bandiere, logo, mappa),
# le apre in Chrome senza interfaccia in tre modi (tema chiaro, tema scuro, 420 punti di larghezza) e in
# ogni pagina fa girare axe-core con le sue regole predefinite. Una violazione è un errore.
# Chrome non accetta finestre più strette di 500 punti: il modo stretto apre la pagina dentro un riquadro
# (iframe) largo 420, e axe gira lì dentro, dove le media query vedono 420.
#
# Perché un «tutto bene» non sia vuoto, è un errore anche: un file non trovato (una pagina senza foglio di
# stile non ha contrasti sbagliati), un tema o una larghezza diversi da quelli chiesti, axe che non
# risponde o che non ha controllato nulla.
#
# Che cosa NON copre: i casi che axe segnala come «da rivedere» (li elenca, non fa fallire), cioè i
# contrasti che non sa calcolare, come i numeri sopra la mappa; e le pagine dei risultati salvati.
#
# Chrome: variabile CHROME, oppure il primo che trova. A11Y_NO_SANDBOX=1 aggiunge --no-sandbox (serve in
# certi ambienti di prova; le pagine aperte sono solo quelle locali).
# Niente dipendenze oltre a Python 3, Chrome e il file axe.min.js (axe-core, MPL-2.0, non incluso).
import http.server, json, os, re, shutil, subprocess, sys, tempfile, threading, urllib.parse
from concurrent.futures import ThreadPoolExecutor

if len(sys.argv) != 3:
    sys.exit("uso: a11y.py <cartella pagine> <axe.min.js>")
PAGES = os.path.realpath(sys.argv[1])
AXE = open(sys.argv[2], "rb").read()
PUBLIC = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "public_html"))

# nome, larghezza, tema scuro. preferredColorScheme: 0 scuro, 1 chiaro (riscrivere la media query nel
# foglio di stile, invece, dà un falso errore sui link)
MODES = [("chiaro", 1100, False), ("scuro", 1100, True), ("stretto", 420, False)]
TIMEOUT = 90          # secondi per pagina, lancio di Chrome compreso
MIN_RULES = 50        # regole CSS: sotto questa soglia il foglio di stile non è stato caricato

RUNNER = rb"""
(function () {
  var p = new URLSearchParams(location.search);
  function send(o) { o.key = p.get('k'); fetch('/a11y-result', {method: 'POST', body: JSON.stringify(o)}); }
  function cut(list) {
    return list.map(function (v) {
      return {id: v.id, impact: v.impact, help: v.help, count: v.nodes.length, nodes: v.nodes.slice(0, 4).map(function (n) {
        return {target: n.target.join(' '), html: n.html.slice(0, 140), why: (n.failureSummary || '').replace(/\s+/g, ' ').slice(0, 260)};
      })};
    });
  }
  window.addEventListener('load', function () {
    var rules = 0;
    Array.prototype.forEach.call(document.styleSheets, function (s) { try { rules += s.cssRules.length; } catch (e) {} });
    axe.run(document).then(function (r) {
      send({width: window.innerWidth, dark: matchMedia('(prefers-color-scheme: dark)').matches, rules: rules, axe: axe.version,
            passes: r.passes.length, open: document.querySelectorAll('details[open]').length,
            violations: cut(r.violations), incomplete: cut(r.incomplete)});
    }).catch(function (e) { send({error: String(e)}); });
  });
})();
"""
INJECT = b'<script src="/axe.min.js"></script><script src="/a11y-run.js"></script>'

results, events, missing = {}, {}, set()
lock = threading.Lock()


class Handler(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def reply(self, code, body, ctype):
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        try:
            self.wfile.write(body)
        except (BrokenPipeError, ConnectionResetError):
            pass        # Chrome è già stato chiuso: il risultato è arrivato

    def do_GET(self):
        u = urllib.parse.urlsplit(self.path)
        q = urllib.parse.parse_qs(u.query)
        rel = urllib.parse.unquote(u.path).lstrip("/")
        if rel == "axe.min.js":
            return self.reply(200, AXE, "text/javascript")
        if rel == "a11y-run.js":
            return self.reply(200, RUNNER, "text/javascript")
        if rel == "a11y-frame":         # riquadro stretto: la pagina vera è dentro, con la sua query
            src = q.get("src", [""])[0]
            if not re.fullmatch(r"[A-Za-z0-9_.+-]+\.html\?[A-Za-z0-9_.+%&=-]*", src) or not q.get("w", [""])[0].isdigit():
                return self.reply(400, b"bad\n", "text/plain")
            return self.reply(200, ('<!DOCTYPE html><html lang="en"><title>a11y</title><body style="margin:0">'
                                    '<iframe title="page" src="/%s" width="%s" height="860" style="border:0"></iframe></body></html>'
                                    % (src, q["w"][0])).encode(), "text/html; charset=utf-8")
        for root in (PAGES, PUBLIC):
            p = os.path.realpath(os.path.join(root, rel))
            if not p.startswith(root + os.sep) or not os.path.isfile(p):
                continue
            body = open(p, "rb").read()
            if root == PAGES and p.endswith(".html"):
                if q.get("guide") == ["open"]:
                    assert body.count(b"<details ") == 1, rel
                    body = body.replace(b"<details ", b"<details open ")
                assert body.count(b"</body>") == 1, rel
                body = body.replace(b"</body>", INJECT + b"</body>")
                return self.reply(200, body, "text/html; charset=utf-8")
            ctype = {".css": "text/css", ".js": "text/javascript", ".svg": "image/svg+xml", ".png": "image/png",
                     ".ico": "image/x-icon"}.get(os.path.splitext(p)[1], "application/octet-stream")
            return self.reply(200, body, ctype)
        with lock:
            missing.add(u.path)
        self.reply(404, b"not found\n", "text/plain")

    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
        try:
            o = json.loads(body)
            key = o.pop("key")
        except Exception:
            return self.reply(400, b"bad\n", "text/plain")
        with lock:
            results[key] = o
            ev = events.get(key)
        if ev:
            ev.set()
        self.reply(200, b"ok\n", "text/plain")


def find_chrome():
    cands = ["google-chrome", "google-chrome-stable", "chromium", "chromium-browser",
             "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"]
    if os.environ.get("CHROME"):            # se è indicato, vale solo quello
        cands = [os.environ["CHROME"]]
    for c in cands:
        if os.path.isfile(c) or shutil.which(c):
            return c if os.path.isfile(c) else shutil.which(c)
    sys.exit("Chrome non trovato: indicarlo con la variabile CHROME")


def run_one(job):
    key, url, width, dark = job
    last = ""
    for attempt in (1, 2):      # un secondo tentativo solo se Chrome non ha risposto affatto
        ev = threading.Event()
        with lock:
            events[key] = ev
            results.pop(key, None)
        prof = tempfile.mkdtemp(prefix="a11y-chrome-")
        args = [CHROME, "--headless=new", "--user-data-dir=" + prof, "--no-first-run", "--no-default-browser-check",
                "--disable-gpu", "--disable-extensions", "--disable-background-networking", "--hide-scrollbars",
                "--force-device-scale-factor=1", "--blink-settings=preferredColorScheme=%d" % (0 if dark else 1),
                "--window-size=%d,900" % max(width, 1100)]
        if os.environ.get("A11Y_NO_SANDBOX") == "1":
            args.append("--no-sandbox")
        with open(os.path.join(prof, "stderr.txt"), "wb") as err:
            proc = subprocess.Popen(args + [url], stdout=subprocess.DEVNULL, stderr=err)
            got = ev.wait(TIMEOUT)
            proc.terminate()
            try:
                proc.wait(15)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait()
        last = open(os.path.join(prof, "stderr.txt"), "rb").read().decode("utf-8", "replace")[-600:]
        shutil.rmtree(prof, ignore_errors=True)
        if got:
            with lock:
                return key, results[key], ""
    return key, None, last


CHROME = find_chrome()
pages = sorted(f for f in os.listdir(PAGES) if f.endswith(".html"))
if "home.html" not in pages or len(pages) < 2:
    sys.exit("nella cartella delle pagine manca home.html: prima «php tests/run.php fixtures <cartella>»")

server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
threading.Thread(target=server.serve_forever, daemon=True).start()
base = "http://127.0.0.1:%d/" % server.server_address[1]

# ogni pagina nei tre modi; in più la pagina iniziale con la guida aperta, che di solito è chiusa
variants = [(f[:-5], f, "") for f in pages] + [("home+guida", "home.html", "&guide=open")]
jobs, expect = [], {}
for name, f, extra in variants:
    for mode, width, dark in MODES:
        key = name + " [" + mode + "]"
        page = f + "?k=" + urllib.parse.quote(key) + extra
        url = base + page if width >= 500 else base + "a11y-frame?w=%d&src=%s" % (width, urllib.parse.quote(page, safe=""))
        jobs.append((key, url, width, dark))
        expect[key] = (width, dark, 1 if extra else 0)

ver = subprocess.run([CHROME, "--version"], capture_output=True, text=True).stdout.strip()
print("Chrome: %s (%s)" % (ver or "versione non letta", CHROME))
with ThreadPoolExecutor(max_workers=int(os.environ.get("A11Y_JOBS", "3"))) as pool:
    done = list(pool.map(run_one, jobs))
server.shutdown()

fail, n_viol, review, axe_ver = 0, 0, {}, set()
for key, r, err in done:
    width, dark, opened = expect[key]
    problems = []
    if r is None:
        problems.append("nessuna risposta da Chrome entro %d s. stderr: %s" % (TIMEOUT, err.strip() or "(vuoto)"))
    elif "error" in r:
        problems.append("axe non ha finito: " + r["error"])
    else:
        axe_ver.add(r["axe"])
        if r["width"] != width:
            problems.append("larghezza %s invece di %d" % (r["width"], width))
        if r["dark"] != dark:
            problems.append("tema %s invece di %s" % ("scuro" if r["dark"] else "chiaro", "scuro" if dark else "chiaro"))
        if r["rules"] < MIN_RULES:
            problems.append("foglio di stile non caricato (%d regole)" % r["rules"])
        if r["passes"] < 10:
            problems.append("axe ha controllato troppo poco (%d regole superate)" % r["passes"])
        if opened and r["open"] < 1:
            problems.append("la guida non è aperta")
        for v in r["violations"]:
            n_viol += 1
            problems.append("VIOLAZIONE %s (%s), %d elementi: %s" % (v["id"], v["impact"], v["count"], v["help"]))
            for nd in v["nodes"]:
                problems.append("    %s | %s | %s" % (nd["target"], nd["html"], nd["why"]))
        for v in r["incomplete"]:
            e = review.setdefault(v["id"], {"help": v["help"], "pages": set(), "targets": set()})
            e["pages"].add(key)
            e["targets"].update(nd["target"] for nd in v["nodes"])
    if problems:
        fail += 1
        print("FAIL: " + key)
        for p in problems:
            print("  " + p)
for m in sorted(missing):
    if m == "/favicon.ico":   # il browser la chiede da solo: senza, la pagina è la stessa
        print("nota: public_html/favicon.ico non c'è")
        continue
    fail += 1
    print("FAIL: file non trovato: " + m)

for rid, e in sorted(review.items()):
    print("da rivedere a mano (axe non sa giudicare): %s, %s. In %d verifiche (%s); elementi: %s"
          % (rid, e["help"], len(e["pages"]), ", ".join(sorted(e["pages"])[:6]), ", ".join(sorted(e["targets"])[:6])))
print("axe-core %s: %d pagine in %d modi = %d verifiche, %d violazioni, %d fallite"
      % ("/".join(sorted(axe_ver)) or "?", len(variants), len(MODES), len(jobs), n_viol, fail))
sys.exit(1 if fail else 0)
