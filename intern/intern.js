/*
 * Interner Bereich — kleine Annehmlichkeiten. Ohne dieses Skript
 * funktioniert jede Seite unverändert: Filter mit dem Knopf, Zeilen über
 * den Namen, Löschen über das Häkchen.
 *
 * Eigene Datei statt Inline-Block: die CSP erlaubt nur script-src 'self'.
 */
(() => {
  'use strict';

  // Filter: eine geänderte Auswahl schickt das Formular sofort ab.
  document.querySelectorAll('select[data-sofort]').forEach((auswahl) => {
    auswahl.addEventListener('change', () => {
      const form = auswahl.form;
      if (!form) return;
      const nr = form.querySelector('input[name="nr"]');
      if (nr) nr.remove();
      form.requestSubmit ? form.requestSubmit() : form.submit();
    });
  });

  // Ganze Zeile anklickbar, ausser auf Links, Knöpfen und Feldern.
  document.querySelectorAll('tr[data-href]').forEach((zeile) => {
    zeile.addEventListener('click', (ereignis) => {
      if (ereignis.target.closest('a, button, input, select, label, textarea')) return;
      if (String(window.getSelection ? window.getSelection() : '') !== '') return;
      const ziel = zeile.getAttribute('data-href');
      if (!ziel) return;
      if (ereignis.metaKey || ereignis.ctrlKey) {
        window.open(ziel, '_blank', 'noopener');
      } else {
        window.location.href = ziel;
      }
    });
  });

  // Alle auf dieser Seite markieren.
  const alle = document.querySelector('[data-alle]');
  if (alle) {
    const kaestchen = () => document.querySelectorAll('input[name="ids[]"]');
    alle.addEventListener('change', () => {
      kaestchen().forEach((k) => {
        k.checked = alle.checked;
      });
    });
    kaestchen().forEach((k) =>
      k.addEventListener('change', () => {
        const liste = Array.from(kaestchen());
        const an = liste.filter((x) => x.checked).length;
        alle.checked = an === liste.length;
        alle.indeterminate = an > 0 && an < liste.length;
      }),
    );
  }

  // Rückfrage vor endgültigen Schritten.
  document.querySelectorAll('form[data-bestaetigen]').forEach((form) => {
    form.addEventListener('submit', (ereignis) => {
      if (!window.confirm(form.getAttribute('data-bestaetigen') || 'Wirklich?')) {
        ereignis.preventDefault();
      }
    });
  });

  // Adressen in die Zwischenablage.
  document.querySelectorAll('[data-kopieren]').forEach((knopf) => {
    const feld = document.getElementById(knopf.getAttribute('data-kopieren') || '');
    if (!feld) return;
    knopf.hidden = false;
    knopf.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(feld.value);
        knopf.textContent = 'Kopiert';
      } catch {
        feld.focus();
        feld.select();
      }
    });
  });
})();
