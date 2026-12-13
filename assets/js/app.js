/* HIRAD Printing And Technology — UI helpers (no external libraries needed) */
(function () {
  'use strict';
  const qs = (s, r = document) => r.querySelector(s);
  const qsa = (s, r = document) => Array.from(r.querySelectorAll(s));

  /* ---------- Sidebar (mobile) ---------- */
  const body = document.body;
  qsa('[data-sidebar-open]').forEach(b => b.addEventListener('click', () => body.classList.add('sidebar-open')));
  qsa('[data-sidebar-close]').forEach(b => b.addEventListener('click', () => body.classList.remove('sidebar-open')));

  /* ---------- Dropdowns ---------- */
  document.addEventListener('click', e => {
    const btn = e.target.closest('[data-dropdown]');
    if (!btn && e.target.closest('.dropdown-menu form')) return; // typing in a form inside a menu keeps it open
    qsa('.dropdown.open').forEach(d => { if (!btn || d !== btn.parentElement) d.classList.remove('open'); });
    if (btn) btn.parentElement.classList.toggle('open');
  });

  /* ---------- Toasts ---------- */
  function showToast(message, type = 'info') {
    const wrap = qs('#toasts') || (() => { const d = document.createElement('div'); d.id = 'toasts'; d.className = 'toasts'; body.appendChild(d); return d; })();
    const el = document.createElement('div');
    el.className = 'toast toast-' + type;
    const text = document.createElement('div');
    text.textContent = message;
    el.appendChild(text);
    wrap.appendChild(el);
    hideLater(el);
  }
  function hideLater(el, ms = 4500) {
    setTimeout(() => { el.classList.add('out'); setTimeout(() => el.remove(), 300); }, ms);
  }
  qsa('.toast[data-autohide]').forEach(t => hideLater(t, 5000));
  document.addEventListener('click', e => { const x = e.target.closest('[data-toast-close]'); if (x) x.closest('.toast').remove(); });
  window.showToast = showToast;

  /* ---------- Modals ---------- */
  function openModal(id) {
    const m = qs(`[data-modal="${id}"]`);
    if (!m) return null;
    m.hidden = false;
    requestAnimationFrame(() => m.classList.add('show'));
    body.classList.add('modal-open');
    const f = m.querySelector('input:not([type=hidden]):not([readonly]), select, textarea');
    if (f) setTimeout(() => f.focus(), 60);
    return m;
  }
  function closeModal(idOrEl) {
    const m = typeof idOrEl === 'string' ? qs(`[data-modal="${idOrEl}"]`) : idOrEl;
    if (!m) return;
    m.classList.remove('show');
    setTimeout(() => { m.hidden = true; }, 150);
    if (!qsa('.modal.show').filter(x => x !== m).length) body.classList.remove('modal-open');
  }
  window.openModal = openModal;
  window.closeModal = closeModal;

  function fillForm(form, data) {
    Object.keys(data).forEach(k => {
      const input = form.querySelector(`[name="${k}"]`);
      if (!input) return;
      const v = data[k] === null || data[k] === undefined ? '' : data[k];
      if (input.type === 'checkbox') input.checked = !!Number(v);
      else input.value = v;
    });
  }

  document.addEventListener('click', e => {
    const opener = e.target.closest('[data-modal-open]');
    if (opener) {
      e.preventDefault();
      const m = openModal(opener.dataset.modalOpen);
      if (m && opener.dataset.fill) {
        const form = m.querySelector('form');
        if (form) { try { fillForm(form, JSON.parse(opener.dataset.fill)); } catch (err) { /* ignore */ } }
      }
      return;
    }
    if (e.target.closest('[data-modal-close]')) { closeModal(e.target.closest('.modal')); return; }
    if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target);
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') { qsa('.modal.show').forEach(m => closeModal(m)); body.classList.remove('sidebar-open'); }
  });

  /* ---------- Confirm before dangerous actions ---------- */
  let pendingForm = null;
  document.addEventListener('submit', e => {
    const form = e.target;
    if (form.dataset.confirm && !form.dataset.confirmed) {
      e.preventDefault();
      pendingForm = form;
      const m = openModal('confirm');
      if (m) qs('[data-confirm-text]', m).textContent = form.dataset.confirm;
      else if (window.confirm(form.dataset.confirm)) { form.dataset.confirmed = '1'; form.submit(); }
      return;
    }
    // Prevent double-submit
    const btn = form.querySelector('button[type=submit], button:not([type])');
    if (btn && (form.getAttribute('method') || '').toLowerCase() === 'post') setTimeout(() => { if (!e.defaultPrevented) btn.disabled = true; }, 0);
  });
  const okBtn = qs('[data-confirm-ok]');
  if (okBtn) okBtn.addEventListener('click', () => {
    if (pendingForm) { pendingForm.dataset.confirmed = '1'; pendingForm.submit(); }
  });

  /* ---------- Searchable selects ---------- */
  qsa('select[data-searchable]').forEach(sel => {
    if (sel.options.length < 8) return;
    const input = document.createElement('input');
    input.type = 'search';
    input.className = 'select-filter';
    input.placeholder = 'Type to search…';
    sel.parentNode.insertBefore(input, sel);
    input.addEventListener('input', () => {
      const t = input.value.trim().toLowerCase();
      let first = null;
      Array.from(sel.options).forEach(o => {
        const show = !t || o.value === '' || o.text.toLowerCase().includes(t);
        o.hidden = !show;
        if (show && o.value !== '' && !first) first = o;
      });
      if (first && t) { sel.value = first.value; sel.dispatchEvent(new Event('change', {bubbles: true})); }
    });
  });

  /* ---------- Segmented choice (show one panel, disable the others) ---------- */
  qsa('[data-seg]').forEach(seg => {
    const card = seg.closest('.card-body') || seg.parentElement;
    const sync = () => {
      const v = (qs('input:checked', seg) || {}).value;
      qsa('[data-seg-panel]', card).forEach(p => {
        const on = p.dataset.segPanel === v;
        p.classList.toggle('hidden', !on);
        qsa('input,select,textarea', p).forEach(i => { i.disabled = !on; });
      });
    };
    seg.addEventListener('change', sync);
    sync();
  });

  /* ---------- Quick-add chips that append text to a textarea ---------- */
  qsa('[data-append]').forEach(chip => chip.addEventListener('click', () => {
    const wrap = chip.closest('[data-append-to]');
    const ta = wrap && document.getElementById(wrap.dataset.appendTo);
    if (!ta) return;
    ta.value = ta.value.trim() ? ta.value.trim() + ', ' + chip.dataset.append : chip.dataset.append;
    chip.classList.add('active');
    ta.focus();
  }));

  /* ---------- Show / hide password ---------- */
  qsa('[data-toggle-password]').forEach(b => b.addEventListener('click', () => {
    const i = document.getElementById(b.dataset.togglePassword);
    if (i) i.type = i.type === 'password' ? 'text' : 'password';
  }));

  /* ---------- Click-to-sort tables ---------- */
  qsa('table[data-sortable]').forEach(table => {
    qsa('thead th', table).forEach((th, idx) => {
      if (!th.textContent.trim()) return;
      th.classList.add('sortable');
      th.addEventListener('click', () => {
        const tbody = table.tBodies[0];
        const dir = th.dataset.dir === 'asc' ? 'desc' : 'asc';
        qsa('thead th', table).forEach(t => delete t.dataset.dir);
        th.dataset.dir = dir;
        const val = tr => {
          const txt = (tr.children[idx] ? tr.children[idx].innerText : '').trim();
          const num = parseFloat(txt.replace(/[^0-9.\-]/g, ''));
          return /\d/.test(txt) && !isNaN(num) && /^[^A-Za-z]*\d/.test(txt) ? num : txt.toLowerCase();
        };
        Array.from(tbody.rows).sort((a, b) => {
          const x = val(a), y = val(b);
          return (x > y ? 1 : x < y ? -1 : 0) * (dir === 'asc' ? 1 : -1);
        }).forEach(r => tbody.appendChild(r));
      });
    });
  });
})();
