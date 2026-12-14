/* Portail client MUSS Wi-Fi — achat (Acheter → Paiement → Attente → Reçu / Échec) et connexion par code. */
(function () {
  'use strict';
  var C = window.MUSS || {};
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

  var state = { plan: null, operator: C.operators && C.operators[0] ? C.operators[0].id : null, payment: null, timer: null, poll: null, deadline: 0 };

  function show(name) {
    $$('[data-screen]').forEach(function (s) { s.hidden = s.getAttribute('data-screen') !== name; });
    window.scrollTo(0, 0);
  }
  function tab(name) {
    $$('[data-tab]').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-tab') === name); });
    $$('[data-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== name; });
    if (name === 'code') { setTimeout(function () { $('#code').focus(); }, 50); }
  }
  function text(sel, value) { var el = $(sel); if (el) { el.textContent = value; } }
  function err(sel, msg) { var el = $(sel); el.textContent = msg || ''; el.hidden = !msg; }

  // ---- Forfaits --------------------------------------------------------------
  function renderPlans() {
    var box = $('[data-plans]');
    if (!C.operators || !C.operators.length) {
      // Paiement en ligne pas encore branché (ou désactivé) : on oriente vers l'agence et l'onglet « J'ai un code ».
      $('[data-no-sale]').hidden = false;
      $('[data-go-pay]').hidden = true;
      return;
    }
    if (!C.plans || !C.plans.length) { $('[data-no-plans]').hidden = false; return; }
    C.plans.forEach(function (p) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'plan';
      b.innerHTML = '<strong></strong><span></span>';
      b.firstChild.textContent = p.name;
      b.lastChild.textContent = p.price_label;
      b.addEventListener('click', function () {
        state.plan = p;
        $$('.plan', box).forEach(function (x) { x.classList.toggle('selected', x === b); });
        var go = $('[data-go-pay]');
        go.disabled = false;
        go.textContent = 'Payer · ' + p.name;
        var warn = $('[data-late]');
        warn.hidden = !(C.lateWarning && p.mode === 'fixed');
        warn.textContent = C.lateWarning || '';
      });
      box.appendChild(b);
    });
  }

  function renderOperators() {
    var box = $('[data-operators]');
    (C.operators || []).forEach(function (o) {
      var l = document.createElement('label');
      l.className = 'operator';
      l.innerHTML = '<input type="radio" name="operator"><span></span>';
      l.querySelector('input').value = o.id;
      l.querySelector('input').checked = o.id === state.operator;
      l.querySelector('span').textContent = o.label + (o.simulated && C.simulated ? ' (test)' : '');
      l.addEventListener('change', function () { state.operator = o.id; syncOperator(); });
      box.appendChild(l);
    });
    syncOperator();
  }
  function syncOperator() {
    var o = (C.operators || []).filter(function (x) { return x.id === state.operator; })[0];
    text('[data-phone-label]', 'Numéro ' + (o ? o.label : ''));
    $$('.operator').forEach(function (l) { l.classList.toggle('selected', l.querySelector('input').checked); });
  }

  // ---- Paiement ----------------------------------------------------------------
  function api(method, url, body) {
    return fetch(C.base + url, {
      method: method,
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': C.csrf },
      credentials: 'same-origin',
      body: body ? JSON.stringify(body) : undefined
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) { j._status = r.status; return j; });
    });
  }

  function formatPhone(v) {
    var d = v.replace(/\D/g, '').slice(0, 9);
    return d.replace(/^(\d)(\d{0,2})(\d{0,2})(\d{0,2})(\d{0,2}).*/, function (m, a, b, c, e, f) {
      return [a + b, c, e, f].filter(Boolean).join(' ');
    });
  }

  function pay() {
    var phone = $('#phone').value.replace(/\D/g, '');
    if (!/^6\d{8}$/.test(phone)) { err('[data-pay-error]', 'Numéro invalide. Exemple : 6XX XX XX XX.'); return; }
    if (!state.operator) { err('[data-pay-error]', 'Choisissez Orange Money ou MTN Mobile Money.'); return; }
    err('[data-pay-error]', '');
    var btn = $('[data-pay]');
    btn.disabled = true;
    btn.textContent = 'Envoi de la demande…';
    api('POST', '/api/payments', { plan_id: state.plan.id, operator: state.operator, phone: phone })
      .then(function (r) {
        btn.disabled = false;
        btn.textContent = 'Payer ' + state.plan.price_label;
        if (r.error) { err('[data-pay-error]', r.error); return; }
        state.payment = r;
        text('[data-wait-amount]', state.plan.price_label);
        text('[data-wait-phone]', formatPhone(phone));
        startWaiting();
        handle(r);
      })
      .catch(function () {
        btn.disabled = false;
        btn.textContent = 'Payer ' + state.plan.price_label;
        err('[data-pay-error]', 'Connexion impossible. Vérifiez que vous êtes bien sur le Wi-Fi MUSS et réessayez.');
      });
  }

  function startWaiting() {
    show('wait');
    state.deadline = Date.now() + (C.waitSeconds || 300) * 1000;
    tick();
    state.timer = setInterval(tick, 1000);
    state.poll = setInterval(function () {
      api('GET', '/api/payments/' + encodeURIComponent(state.payment.reference)).then(handle).catch(function () {});
    }, C.pollMs || 3000);
  }
  function stopWaiting() { clearInterval(state.timer); clearInterval(state.poll); }
  function tick() {
    var left = Math.max(0, Math.round((state.deadline - Date.now()) / 1000));
    text('[data-timer]', Math.floor(left / 60) + ':' + ('0' + (left % 60)).slice(-2));
    if (left === 0) {
      // Le minuteur est dépassé : on continue d'écouter encore un peu (un callback tardif crée quand même le ticket).
      text('[data-wait-hint]', 'Toujours rien ? Si vous avez validé, le ticket arrivera par SMS. Sinon, annulez et réessayez.');
    }
  }

  function handle(r) {
    if (!r || !r.status || r.status === 'pending') { return; }
    stopWaiting();
    if (r.status === 'failed') {
      text('[data-fail-message]', r.message || 'Le paiement n’a pas abouti.');
      show('failed');
    } else if (r.status === 'processing') {
      text('[data-processing-message]', r.message);
      show('processing');
      state.poll = setInterval(function () {
        api('GET', '/api/payments/' + encodeURIComponent(state.payment.reference)).then(handle);
      }, 5000);
    } else if (r.status === 'paid') {
      text('[data-ticket-code]', r.ticket.code);
      text('[data-ticket-plan]', r.ticket.plan);
      text('[data-ticket-devices]', r.ticket.devices);
      text('[data-ticket-validity]', r.ticket.validity);
      try { localStorage.setItem('muss_last_code', r.ticket.code); } catch (e) {}
      show('success');
    }
  }

  function cancel() {
    if (!state.payment) { show('pay'); return; }
    api('POST', '/api/payments/' + encodeURIComponent(state.payment.reference) + '/cancel').then(handle);
  }

  // ---- Connexion par code (envoyée directement à pfSense) -----------------------------
  function normalize(code) { return code.toUpperCase().replace(/[^A-Z0-9]/g, ''); }

  function setupLogin() {
    var form = $('[data-login-form]');
    if (!C.portal) {
      $('[data-no-portal]').hidden = false;
    } else {
      form.action = C.portal;
    }
    form.zone.value = C.zone || '';
    form.redirurl.value = C.redirurl || '';
    if (C.prefill) { form.code_display.value = C.prefill; }
    if (C.error) { err('[data-login-error]', C.error); }
    form.addEventListener('submit', function (e) {
      var code = normalize(form.code_display.value);
      if (code.length < 8) { e.preventDefault(); err('[data-login-error]', 'Ce code n’existe pas. Vérifiez-le ou contactez l’agence.'); return; }
      if (!C.portal) { e.preventDefault(); return; }
      // Le code sert d'identifiant ET de mot de passe (cahier des charges).
      form.auth_user.value = code;
      form.auth_pass.value = code;
    });
  }

  // ---- Liaisons ---------------------------------------------------------------------
  document.addEventListener('DOMContentLoaded', function () {
    renderPlans();
    renderOperators();
    setupLogin();
    $$('[data-tab]').forEach(function (b) { b.addEventListener('click', function () { tab(b.getAttribute('data-tab')); }); });
    $('[data-go-pay]').addEventListener('click', function () {
      if (!state.plan) { return; }
      text('[data-plan-name]', state.plan.name);
      text('[data-plan-price]', state.plan.price_label);
      $('[data-pay]').textContent = 'Payer ' + state.plan.price_label;
      show('pay');
      $('#phone').focus();
    });
    $('#phone').addEventListener('input', function (e) { e.target.value = formatPhone(e.target.value); });
    $('[data-back]').addEventListener('click', function () { show('home'); });
    $('[data-pay]').addEventListener('click', pay);
    $('[data-cancel]').addEventListener('click', cancel);
    $('[data-retry]').addEventListener('click', function () { show('pay'); });
    $('[data-home]').addEventListener('click', function () { show('home'); tab('buy'); });
    $('[data-copy]').addEventListener('click', function (e) {
      var code = $('[data-ticket-code]').textContent;
      var done = function () { e.target.textContent = 'Code copié'; setTimeout(function () { e.target.textContent = 'Copier le code'; }, 2000); };
      if (navigator.clipboard) { navigator.clipboard.writeText(code).then(done, done); } else { done(); }
    });
    $('[data-enter-code]').addEventListener('click', function () {
      $('[data-login-form]').code_display.value = $('[data-ticket-code]').textContent;
      show('home');
      tab('code');
    });
    tab(C.tab === 'code' || !(C.operators && C.operators.length) ? 'code' : 'buy');
  });
})();
