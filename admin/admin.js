(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const csrf = document.currentScript?.dataset.csrf || '';

  /* mobilné menu */
  const side = $('#side'), mb = $('#menuBtn');
  mb?.addEventListener('click', () => { const o = side.classList.toggle('open'); mb.setAttribute('aria-expanded', o); });

  /* tabuľky na mobile: hlavičky sa skryjú, preto sa každej bunke doplní popisok z hlavičky stĺpca (CSS ho zobrazí len na úzkych displejoch) */
  $$(".tbl").forEach(t => {
    const heads = $$("thead th", t).map(th => th.textContent.trim());
    if (!heads.length) return;
    $$("tbody tr", t).forEach(tr => {
      if (tr.children.length < heads.length) return;           // riadky s colspan (nadpisy skupín) sa neoznačujú
      [...tr.children].forEach((td, i) => { if (heads[i] && !td.dataset.label) td.dataset.label = heads[i]; });
    });
  });
  /* pridanie permanentky: priebežne ukáže, koľko je z nej vyčerpané */
  const usedInfo = e => {
    const form = e.target.closest("form"), box = form?.querySelector("[data-used]"); if (!box) return;
    const opt = form.querySelector('select[name="type"]').selectedOptions[0];
    const custom = opt.value === "custom";
    const total = custom ? +form.querySelector('[name="c_entries"]').value : +opt.dataset.total;
    const credit = opt.dataset.kind === "credit";
    const raw = form.querySelector('[name="left"]').value.replace("€", "").replace(",", ".").trim();
    const num = n => (Math.round(n * 100) / 100).toLocaleString("sk-SK") + (credit ? " €" : "");
    const out = box.querySelector(".used-out"), left = Number(raw);
    out.classList.remove("bad");
    if (!total) out.textContent = "";
    else if (raw === "") out.textContent = "Celá permanentka: " + num(total) + (credit ? "" : " vstupov");
    else if (!(left >= 0 && left <= total)) { out.textContent = "Zostatok musí byť od 0 po " + num(total) + "."; out.classList.add("bad"); }
    else out.textContent = "Vyčerpané: " + num(total - left) + " · zostáva: " + num(left) + " z " + num(total);
  };
  document.addEventListener("input", usedInfo);
  document.addEventListener("change", usedInfo);

  /* počítadlo znakov a SMS pri textovom poli s data-count */
  document.addEventListener("input", e => {
    const t = e.target.closest("textarea[data-count]"); if (!t) return;
    const n = t.value.length, uni = /[^\x20-\x7E]/.test(t.value);
    const parts = n === 0 ? 0 : n <= (uni ? 70 : 160) ? 1 : Math.ceil(n / (uni ? 67 : 153));
    const out = t.closest(".fld")?.querySelector(".sms-count");
    if (out) out.textContent = n + " znakov · " + parts + (parts === 1 ? " SMS" : parts >= 2 && parts <= 4 ? " SMS" : " SMS");
  });

  /* okná (dialog) a automatické odoslanie výberu: inline onclick/onchange blokuje bezpečnostná hlavička (CSP), preto data-atribúty */
  document.addEventListener("click", e => {
    const o = e.target.closest("[data-dialog-open]");
    if (o) { document.getElementById(o.dataset.dialogOpen)?.showModal(); return; }
    if (e.target.closest("[data-dialog-close]")) e.target.closest("dialog")?.close();
    /* SMS: tlačidlo s data-sms (jedna klientka) alebo data-sms-session (celá lekcia) otvorí okno a predvyplní text */
    const s = e.target.closest("[data-sms], [data-sms-session]");
    if (s) {
      const d = document.getElementById(s.hasAttribute("data-sms-session") ? "smsSession" : "smsOne");
      if (!d) return;
      const set = (n, v) => { const el = d.querySelector('[name="' + n + '"]'); if (el) el.value = v; };
      d.querySelector(".sms-name").textContent = s.dataset.smsName || "";
      set("id", s.dataset.smsId || ""); set("slot", s.dataset.slot || "");
      d.querySelectorAll('select[name="who"] option').forEach(o => {
        const n = o.value === "booked" ? s.dataset.booked : o.value === "wait" ? s.dataset.wait : (+s.dataset.booked || 0) + (+s.dataset.wait || 0);
        o.textContent = o.dataset.label + " (" + (n || 0) + ")";
      });
      const t = d.querySelector("textarea"); t.value = s.dataset.smsText || "";
      t.dispatchEvent(new Event("input"));
      d.showModal(); t.focus(); t.setSelectionRange(t.value.length, t.value.length);
      return;
    }
  });
  document.addEventListener("change", e => { if (e.target.matches("[data-autosubmit]")) e.target.form?.submit(); });
  /* zobrazí skrytú časť formulára, keď má výber určitú hodnotu: <select data-reveal="id" data-reveal-value="custom"> */
  $$("select[data-reveal]").forEach(sel => {
    const box = document.getElementById(sel.dataset.reveal);
    const sync = () => { if (box) box.hidden = sel.value !== sel.dataset.revealValue; };
    sel.addEventListener("change", sync); sync();
  });
  /* potvrdenie nebezpečných akcií */
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-confirm]');
    if (b && !confirm(b.dataset.confirm)) e.preventDefault();
  });

  /* upozornenie pri odchode s neuloženými zmenami */
  let dirty = false;
  $$('form.track').forEach(f => {
    f.addEventListener('input', () => { dirty = true; });
    f.addEventListener('change', () => { dirty = true; });
    f.addEventListener('submit', () => { dirty = false; });
  });
  addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

  /* opakujúce sa riadky: [data-repeater] obsahuje .items, <template> a tlačidlo [data-add] */
  const renumber = list => $$(':scope > .item', list).forEach((it, i) => {
    const n = $('.num', it); if (n) n.textContent = i + 1;
  });
  $$('[data-repeater]').forEach(rep => {
    const list = $('.items', rep), tpl = $('template', rep);
    let counter = Date.now() % 100000;
    const add = () => {
      const html = tpl.innerHTML.replaceAll('__N__', String(counter++));
      const wrap = document.createElement('div'); wrap.innerHTML = html.trim();
      const node = wrap.firstElementChild; list.appendChild(node); renumber(list);
      initPickers(node); dirty = true;
      node.scrollIntoView({ behavior: 'smooth', block: 'center' });
      $('input:not([type=hidden]), textarea', node)?.focus({ preventScroll: true });
    };
    $('[data-add]', rep)?.addEventListener('click', add);
    rep.addEventListener('click', e => {
      const item = e.target.closest('.item'); if (!item || !list.contains(item)) return;
      if (e.target.closest('[data-del]')) {
        if (confirm(item.dataset.delMsg || 'Odstrániť túto položku?')) { item.remove(); renumber(list); dirty = true; }
      } else if (e.target.closest('[data-up]')) { item.previousElementSibling?.before(item); renumber(list); dirty = true; }
      else if (e.target.closest('[data-down]')) { item.nextElementSibling?.after(item); renumber(list); dirty = true; }
    });
    // živý názov v hlavičke riadku
    rep.addEventListener('input', e => {
      const item = e.target.closest('.item'); if (!item || !e.target.matches('[data-title]')) return;
      const h = $('.item-h strong', item); if (h) h.textContent = e.target.value.trim() || h.dataset.empty || 'Nová položka';
    });
    renumber(list);
  });

  /* okno s náhľadmi: z neho sa vyberie fotka alebo video namiesto rozbaľovacieho zoznamu */
  const BLANK = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
  let galDlg = null;
  function openGallery(sel, kind, title) {
    if (!galDlg) {
      galDlg = document.createElement('dialog'); galDlg.className = 'gal-dialog';
      galDlg.addEventListener('click', e => { if (e.target === galDlg) galDlg.close(); });
      document.body.appendChild(galDlg);
    }
    const thumb = o => kind === 'video' ? (o.dataset.poster || BLANK) : '../assets/media/' + o.value;
    galDlg.innerHTML = '';
    const head = document.createElement('div'); head.className = 'gal-head';
    head.innerHTML = '<strong></strong><button type="button" class="btn ghost">Zavrieť</button>';
    $('strong', head).textContent = title;
    $('button', head).addEventListener('click', () => galDlg.close());
    galDlg.appendChild(head);
    const body = document.createElement('div'); body.className = 'gal-body'; galDlg.appendChild(body);
    const add = (o, group) => {
      const b = document.createElement('button'); b.type = 'button'; b.className = 'gal-item' + (o.value === sel.value ? ' on' : '');
      if (o.value === '') { b.innerHTML = '<span class="gal-none">✕</span><small></small>'; $('small', b).textContent = o.textContent; }
      else { b.innerHTML = '<img loading="lazy" alt=""><small></small>'; $('img', b).src = thumb(o); $('small', b).textContent = o.textContent; }
      b.addEventListener('click', () => { sel.value = o.value; sel.dispatchEvent(new Event('change', { bubbles: true })); galDlg.close(); });
      group.appendChild(b);
    };
    const section = label => {
      if (label) { const h = document.createElement('h4'); h.textContent = label; body.appendChild(h); }
      const g = document.createElement('div'); g.className = 'gal-grid'; body.appendChild(g); return g;
    };
    let top = null;
    [...sel.children].forEach(c => {
      if (c.tagName === 'OPTGROUP') { const g = section(c.label); [...c.children].forEach(o => add(o, g)); }
      else { top = top || section(''); add(c, top); }
    });
    galDlg.showModal();
  }

  /* výber a nahrávanie obrázkov */
  function initPickers(root = document) {
    $$('[data-picker]', root).forEach(p => {
      if (p.dataset.ready) return; p.dataset.ready = '1';
      const sel = $('select', p), prev = $('.pk-prev', p), file = $('input[type=file]', p), msg = $('.pk-msg', p);
      const kind = p.dataset.kind === 'video' ? 'video' : 'image';
      const sync = () => {
        const o = sel.selectedOptions[0];
        prev.src = !sel.value ? BLANK : (kind === 'video' ? (o?.dataset.poster || BLANK) : '../assets/media/' + sel.value);
        const nm = $('.pk-name', p); if (nm) nm.textContent = sel.value ? (o?.textContent || sel.value) : 'nič nevybrané';
      };
      sel.addEventListener('change', sync);
      const pick = document.createElement('button'); pick.type = 'button'; pick.className = 'btn ghost pk-pick';
      pick.textContent = kind === 'video' ? 'Vybrať video…' : 'Vybrať z galérie…';
      const nm = document.createElement('small'); nm.className = 'pk-name';
      sel.hidden = true; sel.before(pick, nm); sync();
      const open = () => openGallery(sel, kind, kind === 'video' ? 'Vyberte video' : 'Vyberte fotku');
      pick.addEventListener('click', open); prev.addEventListener('click', open); prev.style.cursor = 'pointer';
      if (!file) return;
      file.addEventListener('change', async () => {
        const f = file.files[0]; if (!f) return;
        msg.className = 'pk-msg'; msg.textContent = 'Nahrávam…';
        const fd = new FormData(); fd.append('file', f);
        try {
          const r = await fetch('upload.php', { method: 'POST', body: fd, headers: { 'X-CSRF': csrf } });
          const j = await r.json();
          if (!j.ok) throw new Error(j.message);
          // nová možnosť vo všetkých výberoch na stránke, vybraná v tomto
          let og = $('optgroup[label="Nahrané"]', sel);
          $$('[data-picker] select').forEach(s => {
            let g = $('optgroup[label="Nahrané"]', s);
            if (!g) { g = document.createElement('optgroup'); g.label = 'Nahrané'; s.appendChild(g); }
            if (![...g.children].some(o => o.value === j.file)) { const o = document.createElement('option'); o.value = j.file; o.textContent = j.file; g.appendChild(o); }
          });
          sel.value = j.file; sync(); msg.textContent = 'Nahrané.';
          sel.dispatchEvent(new Event('change', { bubbles: true }));
        } catch (ex) { msg.className = 'pk-msg err'; msg.textContent = ex.message || 'Nahrávanie zlyhalo.'; }
        file.value = '';
      });
    });
  }
  initPickers();

  /* nahrávanie videí: úvodný obrázok vytvorí prehliadač z prvého záberu, video sa pošle spolu s ním */
  const makePoster = file => new Promise((res, rej) => {
    const url = URL.createObjectURL(file), v = document.createElement('video');
    let done = false;
    const end = (fn, val) => { if (done) return; done = true; URL.revokeObjectURL(url); fn(val); };
    v.muted = true; v.playsInline = true; v.preload = 'metadata'; v.src = url;
    v.onerror = () => end(rej, new Error('poster'));
    v.onloadedmetadata = () => { v.currentTime = Math.min(1, (v.duration || 2) / 3); };
    v.onseeked = () => {
      const w = v.videoWidth, h = v.videoHeight; if (!w || !h) return end(rej, new Error('poster'));
      const s = Math.min(1, 720 / w), c = document.createElement('canvas');
      c.width = Math.round(w * s); c.height = Math.round(h * s);
      c.getContext('2d').drawImage(v, 0, 0, c.width, c.height);
      c.toBlob(b => b ? end(res, b) : end(rej, new Error('poster')), 'image/jpeg', .85);
    };
    setTimeout(() => end(rej, new Error('poster')), 20000);
  });
  $$('[data-vbulk]').forEach(box => {
    const input = $('input[type=file]', box), tiles = $('.tiles', box), tpl = $('template', box), msg = $('.vbulk-msg', box);
    let counter = Date.now() % 100000;
    const send = (file, poster) => new Promise((res, rej) => {
      const fd = new FormData(); fd.append('video', file); fd.append('poster', poster, 'poster.jpg');
      const x = new XMLHttpRequest(); x.open('POST', 'upload-video.php'); x.setRequestHeader('X-CSRF', csrf);
      x.upload.onprogress = e => { if (e.lengthComputable) msg.textContent = 'Nahrávam ' + file.name + '… ' + Math.round(e.loaded / e.total * 100) + ' %'; };
      x.onload = () => { let j; try { j = JSON.parse(x.responseText); } catch { return rej(new Error('Server vrátil neplatnú odpoveď (video je pravdepodobne väčšie než limit servera).')); } j.ok ? res(j) : rej(new Error(j.message)); };
      x.onerror = () => rej(new Error('Spojenie so serverom zlyhalo.'));
      x.send(fd);
    });
    input.addEventListener('change', async () => {
      const max = +box.dataset.max || 0;                 // limit servera (čítaný pri každom výbere)
      for (const f of [...input.files]) {
        if (max && f.size > max) { msg.textContent = f.name + ': video má ' + (f.size / 1048576).toFixed(1) + ' MB, server prijme najviac ' + (max / 1048576).toFixed(1) + ' MB. Zmenšite ho.'; continue; }
        msg.textContent = 'Pripravujem úvodný obrázok…';
        let poster;
        try { poster = await makePoster(f); } catch { msg.textContent = f.name + ': prehliadač video nevie prečítať. Uložte ho ako MP4 (H.264) a skúste znova.'; continue; }
        try {
          const j = await send(f, poster);
          const html = tpl.innerHTML.replaceAll('__N__', String(counter++)).replaceAll('__FILE__', j.file).replaceAll('__POSTER__', j.poster);
          const w = document.createElement('div'); w.innerHTML = html.trim();
          const tile = w.firstElementChild; $('input[type=text]', tile).value = j.title || '';
          tiles.appendChild(tile); dirty = true;
          msg.textContent = 'Video nahrané. Nezabudnite uložiť zmeny.';
        } catch (ex) { msg.textContent = f.name + ': ' + (ex.message || 'nahrávanie zlyhalo'); }
      }
      input.value = '';
    });
    tiles.addEventListener('click', e => {
      const t = e.target.closest('.tile'); if (!t) return;
      if (e.target.closest('[data-del]')) { t.remove(); dirty = true; }
      else if (e.target.closest('[data-up]')) { t.previousElementSibling?.before(t); dirty = true; }
      else if (e.target.closest('[data-down]')) { t.nextElementSibling?.after(t); dirty = true; }
    });
  });

  /* pridanie obrázkov do zoznamov (galéria, slider): [data-bulk-upload] vloží nové dlaždice z <template> */
  $$('[data-bulk]').forEach(box => {
    const input = $('input[type=file]', box), tiles = $('.tiles', box), tpl = $('template', box), msg = $('.bulk-msg', box);
    let counter = Date.now() % 100000;
    input.addEventListener('change', async () => {
      for (const f of [...input.files]) {
        msg.textContent = 'Nahrávam ' + f.name + '…';
        const fd = new FormData(); fd.append('file', f);
        try {
          const r = await fetch('upload.php', { method: 'POST', body: fd, headers: { 'X-CSRF': csrf } });
          const j = await r.json(); if (!j.ok) throw new Error(j.message);
          const html = tpl.innerHTML.replaceAll('__N__', String(counter++)).replaceAll('__FILE__', j.file).replaceAll('__URL__', j.url);
          const w = document.createElement('div'); w.innerHTML = html.trim(); tiles.appendChild(w.firstElementChild); dirty = true;
        } catch (ex) { msg.textContent = f.name + ': ' + (ex.message || 'zlyhalo'); input.value = ''; return; }
      }
      msg.textContent = 'Hotovo. Nezabudnite uložiť zmeny.'; input.value = '';
    });
    tiles.addEventListener('click', e => {
      const t = e.target.closest('.tile'); if (!t) return;
      if (e.target.closest('[data-del]')) { t.remove(); dirty = true; }
      else if (e.target.closest('[data-up]')) { t.previousElementSibling?.before(t); dirty = true; }
      else if (e.target.closest('[data-down]')) { t.nextElementSibling?.after(t); dirty = true; }
    });
  });
})();
