// Looking glass AS59715: mostra che la domanda è in corso mentre il router risponde.
// Nessuna richiesta di rete, nessun dato inviato altrove: solo stato visivo della pagina.
// Senza JavaScript la pagina funziona lo stesso.
(function () {
  'use strict';
  // bottone Copy del link permanente (senza JavaScript il campo si seleziona a mano)
  Array.prototype.forEach.call(document.querySelectorAll('button.copy[data-copy]'), function (b) {
    var input = document.getElementById(b.getAttribute('data-copy'));
    if (!input) {
      return;
    }
    b.hidden = false;
    b.addEventListener('click', function () {
      var done = function () {
        b.textContent = 'Copied';
        setTimeout(function () { b.textContent = 'Copy'; }, 2000);
      };
      input.select();
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(input.value).then(done, function () {});
      } else if (document.execCommand && document.execCommand('copy')) {
        done();
      }
    });
  });

  var form = document.querySelector('form.lgform');
  var wait = document.getElementById('wait');
  if (!form || !wait) {
    return;
  }
  var button = form.querySelector('button[type="submit"]');
  var label = button ? button.textContent : '';

  function start() {
    wait.hidden = false;
    var result = document.querySelector('.result');
    if (result) {
      result.classList.add('stale');
    }
    if (button) {
      button.disabled = true;
      button.textContent = 'Running…';
    }
  }

  function reset() {
    wait.hidden = true;
    var result = document.querySelector('.result');
    if (result) {
      result.classList.remove('stale');
    }
    if (button) {
      button.disabled = false;
      button.textContent = label;
    }
  }

  // Esc chiude il tooltip aperto, anche se il mouse resta sopra (WCAG 1.4.13); torna al movimento successivo
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      document.documentElement.classList.add('notips');
      var a = document.activeElement;
      if (a && a.classList && a.classList.contains('tip')) {
        a.blur();
      }
    }
  });
  document.addEventListener('pointermove', function () {
    document.documentElement.classList.remove('notips');
  });
  document.addEventListener('focusin', function () {
    document.documentElement.classList.remove('notips');
  });

  // argomento: descrizione ed esempi del comando scelto; scelta IPv4/IPv6 solo dove serve
  var sel = form.querySelector('select[name="t"]');
  var q = document.getElementById('q');
  var hint = document.getElementById('qhint');
  var ver = form.querySelector('.ver');
  function syncArg() {
    var o = sel.options[sel.selectedIndex];
    if (!o) {
      return;
    }
    q.placeholder = o.getAttribute('data-ph') || '';
    if (hint) {
      hint.textContent = '(' + (o.getAttribute('data-hint') || '') + ')';
    }
    if (ver) {
      ver.hidden = o.getAttribute('data-host') !== '1';
    }
  }
  if (sel && q) {
    sel.addEventListener('change', syncArg);
    syncArg();
  }

  form.addEventListener('submit', start);
  // gli esempi della guida eseguono il comando (hanno il parametro q)
  Array.prototype.forEach.call(document.querySelectorAll('.guide td.ex a'), function (a) {
    a.addEventListener('click', function (e) {
      if (!e.metaKey && !e.ctrlKey && !e.shiftKey && e.button === 0) {
        start();
      }
    });
  });
  // tornando indietro con il browser la pagina può essere ripresa dalla cache (bfcache):
  // in quel caso niente attesa finta. pageshow arriva anche al primo caricamento, quindi solo se persisted.
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) {
      reset();
    }
  });
})();
