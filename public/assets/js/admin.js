/* Petits comportements de l'espace admin. */
(function () {
  'use strict';
  // Confirmation des actions sensibles : <form data-confirm="Texte ?">
  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) { e.preventDefault(); }
  });

  // Afficher / masquer une zone selon une case : <input data-toggle="#id">
  function syncToggles() {
    document.querySelectorAll('[data-toggle]').forEach(function (cb) {
      var target = document.querySelector(cb.getAttribute('data-toggle'));
      if (target) {
        var invert = cb.hasAttribute('data-toggle-invert');
        target.hidden = invert ? cb.checked : !cb.checked;
      }
    });
  }
  document.addEventListener('change', function (e) { if (e.target.matches('[data-toggle]')) { syncToggles(); } });
  syncToggles();

  // Rafraîchissement du tableau de bord toutes les 30 s : <div data-live="/admin/live">
  var live = document.querySelector('[data-live]');
  if (live) {
    setInterval(function () {
      fetch(live.getAttribute('data-live'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
          if (!d) { return; }
          Object.keys(d).forEach(function (k) {
            var el = document.querySelector('[data-live-value="' + k + '"]');
            if (el) { el.textContent = d[k]; }
          });
        })
        .catch(function () {});
    }, 30000);
  }
})();
