/* Bezares Chat — panel → Robot: pestaña «Ajustes» del panel, con la lista, el editor y la vista previa (sin dependencias). Se guarda sin recargar. */
(function () {
  'use strict';
  var robot = document.getElementById('robot');
  if (!robot) return;

  var dirty = false, lang = {}, current = robot.elements.step.value;
  var list = robot.querySelector('.rb-list'), bar = robot.querySelector('.savebar'), box = robot.parentNode, said = robot.querySelector('.rb-said');

  function el(name) { return robot.elements[name]; }
  function setDirty(v) { dirty = v; if (v) say(''); robot.querySelector('.rb-dirty').hidden = !v; bar.hidden = !current && !v; }

  function show(key) { // '' = la lista
    if (!robot.querySelector('.rb-step[data-key="' + key + '"]')) key = '';
    current = key;
    say('');
    robot.querySelectorAll('.rb-step').forEach(function (s) { s.classList.toggle('rb-show', s.dataset.key === key); });
    list.hidden = !!key;
    el('step').value = key;
    box.scrollTop = 0;
    setDirty(dirty);
    refresh();
  }
  function refresh() {
    robot.querySelectorAll('button[data-on]').forEach(function (b) { b.classList.toggle('rb-off', !el(b.dataset.on).checked); });
    robot.querySelectorAll('small[data-tpl]').forEach(function (s) {
      s.textContent = s.dataset.tpl.replace(/\{(\w+)\}/g, function (m, k) { return el(k) ? el(k).value : m; });
    });
    robot.querySelectorAll('.rb-msg').forEach(function (box) {
      var areas = box.querySelectorAll('textarea.rb-t'), en = lang[areas[0].id] === 1, d = robot.dataset;
      var vars = { name: 'Marta', email: 'marta@empresa.es', company: d.company, hours: en ? d.hoursEn : d.hours };
      box.querySelector('.rb-prev div').textContent = areas[en ? 1 : 0].value.trim().replace(/\{(name|email|company|hours)\}/g, function (m, k) { return vars[k]; }).replace(/[ \t]+([,.!?])/g, '$1');
    });
  }

  robot.addEventListener('click', function (e) {
    var b = e.target.closest('button');
    if (!b) return;
    if (b.dataset.step) { show(b.dataset.step); robot.querySelector('.rb-show .rb-back').focus(); return; }
    if (b.classList.contains('rb-back')) { var was = current; show(''); robot.querySelector('button[data-step="' + was + '"]').focus(); return; }
    if (b.dataset.insert) {
      var areas = b.closest('.rb-msg').querySelectorAll('textarea.rb-t'), a = areas[lang[areas[0].id] === 1 ? 1 : 0];
      a.setRangeText(b.dataset.insert, a.selectionStart, a.selectionEnd, 'end');
      a.focus();
      a.dispatchEvent(new Event('input', { bubbles: true }));
    }
  });
  robot.addEventListener('focusin', function (e) {
    var t = e.target;
    if (!t.classList.contains('rb-t')) return;
    var areas = t.closest('.rb-msg').querySelectorAll('textarea.rb-t');
    lang[areas[0].id] = t === areas[1] ? 1 : 0;
    refresh();
  });
  robot.addEventListener('input', function () { setDirty(true); refresh(); });
  robot.addEventListener('reset', function () { setTimeout(function () { setDirty(false); show(current); }, 0); });
  robot.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = bar.querySelector('[type=submit]'), data = new FormData(robot);
    if (btn.disabled) return;
    var sent = [].map.call(robot.elements, function (x) { return [x, x.value, x.checked]; });
    data.append('ajax', '1');
    btn.disabled = true;
    setDirty(false); // si se sigue escribiendo mientras guarda, vuelve a marcarse
    fetch('/admin/robot', { method: 'POST', body: data, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
      if (!r.ok) throw new Error(r.error);
      sent.forEach(function (s) { // «Deshacer» vuelve a lo último guardado
        if (s[0].type === 'checkbox') s[0].defaultChecked = s[2]; else if (s[0].type !== 'hidden' && 'defaultValue' in s[0]) s[0].defaultValue = s[1];
      });
      robot.dataset.hours = r.hours;
      robot.dataset.hoursEn = r.hours_en;
      robot.querySelector('.rb-hours').textContent = r.hours || 'Sin días laborables';
      robot.querySelector('.rb-now').textContent = r.now;
      refresh();
      say('Cambios guardados');
    }).catch(function (err) {
      setDirty(true);
      say(err instanceof SyntaxError || err instanceof TypeError || !err.message ? 'No se ha podido guardar. Inténtalo de nuevo.' : err.message, true);
    }).then(function () { btn.disabled = false; });
  });
  function say(t, bad) { said.textContent = t; said.classList.toggle('bad', !!bad); }
  // Un valor no válido en un paso que no se está viendo: se abre ese paso para poder corregirlo.
  robot.addEventListener('invalid', function (e) { var s = e.target.closest('.rb-step'); if (s && !s.classList.contains('rb-show')) show(s.dataset.key); }, true);
  window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

  show(current);
})();
