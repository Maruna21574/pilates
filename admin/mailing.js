(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const csrf = $('script[data-csrf]')?.dataset.csrf || '';

  const post = async data => {
    const body = data instanceof FormData ? data : new URLSearchParams(data);
    body.append('_t', csrf);
    const r = await fetch('index.php?p=mailing', { method: 'POST', body, credentials: 'same-origin' });
    try { return await r.json(); } catch { return { error: 'Server neodpovedal správne. Obnovte stránku a skúste to znova.' }; }
  };

  /* ---------- priebeh odosielania ---------- */
  const box = $('[data-send]');
  if (box) {
    const start = $('[data-start]', box), stop = $('[data-stop]', box), text = $('[data-progress]', box), bar = $('progress', box);
    let run = false, timer = null;
    const halt = () => { run = false; clearTimeout(timer); if (start) start.hidden = false; if (stop) stop.hidden = true; };
    const step = async () => {
      const j = await post({ action: 'batch', id: box.dataset.send });
      if (j.error) { text.textContent = j.error; return halt(); }
      bar.value = j.total - j.left;
      text.textContent = `Odoslané: ${j.sent} z ${j.total}` + (j.failed ? `, nepodarilo sa: ${j.failed}` : '') + (j.left ? `, čaká: ${j.left}` : ' – hotovo.');
      if (j.stop) { text.textContent += ' ' + j.stop; return halt(); }
      if (!j.left) { run = false; stop.hidden = true; return; }
      if (run) timer = setTimeout(step, 15000);
    };
    const go = () => { run = true; start.hidden = true; stop.hidden = false; step(); };
    start?.addEventListener('click', go);
    stop?.addEventListener('click', halt);
    addEventListener('beforeunload', e => { if (run) { e.preventDefault(); e.returnValue = ''; } });
    if (box.dataset.go === '1') { history.replaceState(null, '', `index.php?p=mailing&id=${box.dataset.send}`); go(); }
    return;
  }

  /* ---------- písanie správy ---------- */
  const form = $('[data-ml]');
  if (!form) return;
  const editor = $('[data-editor]'), subject = $('#ml-subject'), msg = $('[data-msg]');
  const say = (t, bad) => { msg.textContent = t; msg.classList.toggle('bad', !!bad); };

  // rozpísaná správa ostane v prehliadači, kým sa neodošle
  try {
    const d = JSON.parse(localStorage.getItem('op-mail-draft') || 'null');
    if (d) { subject.value = d.s || ''; if (d.h) editor.innerHTML = d.h; }
  } catch {}
  const save = () => { try { localStorage.setItem('op-mail-draft', JSON.stringify({ s: subject.value, h: editor.innerHTML })); } catch {} };
  editor.addEventListener('input', save); subject.addEventListener('input', save);

  // kurzor v editore si pamätáme, aby tlačidlá a fotka vložili na správne miesto
  let range = null;
  document.addEventListener('selectionchange', () => {
    const s = getSelection();
    if (s.rangeCount && editor.contains(s.anchorNode)) range = s.getRangeAt(0).cloneRange();
  });
  const cmd = (name, value = null) => {
    editor.focus();
    if (range) { const s = getSelection(); s.removeAllRanges(); s.addRange(range); }
    document.execCommand('styleWithCSS', false, false);
    document.execCommand(name, false, value);
    save();
  };
  const escapeHtml = t => t.replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const askUrl = () => {
    let u = (prompt('Adresa odkazu:', 'https://organicpilates.sk/rezervacia') || '').trim();
    if (u && !/^(https?:|mailto:|tel:)/i.test(u)) u = 'https://' + u;
    return u;
  };
  $$('.ml-tools button').forEach(b => b.addEventListener('mousedown', e => e.preventDefault()));
  $$('[data-cmd]').forEach(b => b.addEventListener('click', () => cmd(b.dataset.cmd)));
  $$('[data-block]').forEach(b => b.addEventListener('click', () => cmd('formatBlock', b.dataset.block)));
  $('[data-link]').addEventListener('click', () => {
    const picked = range && !range.collapsed, u = askUrl();
    if (!u) return;
    if (picked) cmd('createLink', u); else cmd('insertHTML', `<a href="${escapeHtml(u)}">${escapeHtml(u)}</a>`);
  });
  $('[data-button]').addEventListener('click', () => {
    const label = (prompt('Text na tlačidle:', 'Rezervovať miesto') || '').trim();
    const u = label ? askUrl() : '';
    if (u) cmd('insertHTML', `<p><a href="${escapeHtml(u)}" data-btn="1">${escapeHtml(label)}</a></p><p><br></p>`);
  });
  $('[data-photo]').addEventListener('change', async e => {
    const file = e.target.files[0]; if (!file) return;
    say('Nahrávam fotku…');
    const data = new FormData(); data.append('action', 'upload'); data.append('photo', file);
    const j = await post(data);
    e.target.value = '';
    if (j.error) return say(j.error, true);
    cmd('insertHTML', `<p><img src="${escapeHtml(j.url)}" alt=""></p><p><br></p>`);
    say('Fotka je vložená.');
  });
  // text vložený z Wordu či webu vkladáme bez cudzieho formátovania
  editor.addEventListener('paste', e => {
    e.preventDefault();
    document.execCommand('insertText', false, e.clipboardData.getData('text/plain'));
  });

  const dialog = $('[data-dialog]');
  $('[data-preview]').addEventListener('click', async () => {
    const j = await post({ action: 'preview', html: editor.innerHTML });
    if (j.error) return say(j.error, true);
    const doc = new DOMParser().parseFromString(j.html, 'text/html');
    const view = $('[data-preview-box]');
    view.replaceChildren(...doc.body.childNodes);
    $$('a', view).forEach(a => a.addEventListener('click', ev => ev.preventDefault()));
    dialog.showModal();
  });
  $('[data-close]').addEventListener('click', () => dialog.close());
  $('[data-test]').addEventListener('click', async () => {
    say('Posielam skúšku…');
    const j = await post({ action: 'test', subject: subject.value, html: editor.innerHTML, to: $('[data-test-to]').value });
    say(j.error || j.ok, !!j.error);
  });

  /* príjemcovia */
  const rows = $$('.ml-list label'), search = $('[data-search]'), activeOnly = $('[data-active-only]'), count = $('[data-count]');
  const plain = t => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const texts = rows.map(r => plain(r.textContent));
  const picked = () => rows.map(r => $('input', r)).filter(i => i.checked && !i.disabled);
  const recount = () => { count.textContent = picked().length; };
  const filter = () => {
    const q = plain(search.value.trim());
    rows.forEach((r, i) => { r.hidden = (q && !texts[i].includes(q)) || (activeOnly.checked && r.dataset.active !== '1'); });
  };
  search.addEventListener('input', filter); activeOnly.addEventListener('change', filter);
  search.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
  $('.ml-list').addEventListener('change', recount);
  $('[data-all]').addEventListener('click', () => { rows.forEach(r => { const i = $('input', r); if (!r.hidden && !i.disabled) i.checked = true; }); recount(); });
  $('[data-none]').addEventListener('click', () => { rows.forEach(r => { $('input', r).checked = false; }); recount(); });
  recount();

  form.addEventListener('submit', e => {
    const ids = picked().map(i => i.value);
    const text = editor.textContent.trim() || $('img', editor);
    if (!ids.length || !text) { e.preventDefault(); alert(ids.length ? 'Napíšte text správy.' : 'Vyberte aspoň jedného príjemcu.'); return; }
    if (!confirm(`Odoslať správu „${subject.value}“? Počet príjemcov: ${ids.length}. Odoslané e-maily sa nedajú vziať späť.`)) { e.preventDefault(); return; }
    $('[data-html]').value = editor.innerHTML;
    $('[data-ids]').value = ids.join(',');
    try { localStorage.removeItem('op-mail-draft'); } catch {}
  });
})();
