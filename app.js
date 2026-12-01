/* CopyShare — JS vanilla. Tout est optionnel : sans JS, les formulaires fonctionnent. */
'use strict';
document.documentElement.classList.add('js');

const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

function fmtSize(n) {
  const u = ['o', 'Ko', 'Mo', 'Go'];
  let i = 0;
  while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
  return (i === 0 || n >= 100 ? Math.round(n) : Math.round(n * 10) / 10).toString().replace('.', ',') + ' ' + u[i];
}

function flash(btn, label) {
  const old = btn.dataset.label || btn.textContent;
  btn.dataset.label = old;
  btn.textContent = label;
  setTimeout(() => { btn.textContent = old; }, 1600);
}

/* navigator.clipboard n'existe qu'en HTTPS : en HTTP (souvent sur téléphone), on passe par execCommand. */
function legacyCopy(text) {
  const ta = document.createElement('textarea');
  ta.value = text;
  ta.setAttribute('readonly', '');
  ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0;font-size:16px';
  document.body.appendChild(ta);
  ta.select();
  ta.setSelectionRange(0, text.length); // iOS ignore select() seul
  const ok = document.execCommand('copy');
  ta.remove();
  return ok;
}

async function copyText(text, btn) {
  try {
    await navigator.clipboard.writeText(text);
    flash(btn, 'Copié ✓');
  } catch {
    flash(btn, legacyCopy(text) ? 'Copié ✓' : 'Copie impossible');
  }
}

/* ---------- QR codes (lib locale qrcode-generator, rendu canvas) ---------- */
function drawQr(el) {
  if (typeof qrcode !== 'function') return;
  const qr = qrcode(0, 'M');
  qr.addData(el.dataset.qr);
  qr.make();
  const n = qr.getModuleCount(), scale = 6, canvas = document.createElement('canvas');
  canvas.width = canvas.height = n * scale;
  const ctx = canvas.getContext('2d');
  ctx.fillStyle = '#FFFFFF';
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.fillStyle = '#0F0D13';
  for (let r = 0; r < n; r++) for (let c = 0; c < n; c++) if (qr.isDark(r, c)) ctx.fillRect(c * scale, r * scale, scale, scale);
  el.replaceChildren(canvas);
}

/* Clipboard API n'accepte de façon fiable que le PNG : on repasse par un canvas. */
async function copyImage(img, btn) {
  try {
    // Promesse passée telle quelle à ClipboardItem : Safari iOS exige l'appel à write() pendant le clic.
    const blob = new Promise((resolve, reject) => {
      const c = document.createElement('canvas');
      c.width = img.naturalWidth; c.height = img.naturalHeight;
      c.getContext('2d').drawImage(img, 0, 0);
      c.toBlob((b) => (b ? resolve(b) : reject()), 'image/png');
    });
    await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
    flash(btn, 'Copiée ✓');
  } catch {
    flash(btn, 'Copie impossible');
  }
}

document.addEventListener('DOMContentLoaded', () => {
  $$('[data-qr]').forEach(drawQr);

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-copy], [data-copy-from], [data-copy-image], [data-qr-open]');
    if (!btn) return;
    if (btn.dataset.qrOpen) {
      const dlg = $('#qr-dialog'), code = $('#qr-dialog-code');
      code.dataset.qr = btn.dataset.qrOpen;
      drawQr(code);
      $('#qr-dialog-url').textContent = btn.dataset.qrOpen;
      dlg.showModal();
    } else if (btn.dataset.copy) copyText(btn.dataset.copy, btn);
    else if (btn.dataset.copyFrom) copyText($('#' + btn.dataset.copyFrom).textContent, btn);
    else if (btn.dataset.copyImage) copyImage($('#' + btn.dataset.copyImage), btn);
  });

  const form = $('#new-form');
  if (form) initForm(form);
});

/* ---------- Formulaire de création ---------- */
function initForm(form) {
  const body = $('#cs-body'), infoText = $('#info-text');
  const countText = () => {
    const n = [...body.value].length;
    infoText.textContent = n + ' caractère' + (n > 1 ? 's' : '');
  };
  body.addEventListener('input', countText);
  if (body.value) countText();

  const max = { image: +form.dataset.maxImage, upload: +form.dataset.maxUpload, files: +form.dataset.maxFiles };
  const errorBox = $('#form-error');
  const showError = (msg) => { errorBox.textContent = msg; errorBox.hidden = !msg; };
  const selectKind = (k) => { $('#kind-' + k).checked = true; };
  const toFileList = (files) => { const dt = new DataTransfer(); files.forEach((f) => dt.items.add(f)); return dt.files; };

  /* --- Image --- */
  const imageInput = $('#cs-image'), imageItem = $('#image-item'), thumb = $('#image-thumb');
  const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
  function setImage(file) {
    if (thumb.src) URL.revokeObjectURL(thumb.src);
    if (!file) {
      imageInput.value = '';
      imageItem.hidden = true;
      thumb.removeAttribute('src');
      $('#info-image').textContent = 'Aucune image';
      return;
    }
    if (!IMAGE_TYPES.includes(file.type)) return showError('Format d’image non pris en charge (PNG, JPG, GIF, WebP).');
    if (file.size > max.image) return showError('Image trop lourde (' + fmtSize(max.image) + ' max).');
    showError('');
    if (imageInput.files[0] !== file) imageInput.files = toFileList([file]);
    thumb.src = URL.createObjectURL(file);
    $('#image-name').textContent = file.name || 'image collée';
    $('#image-meta').textContent = fmtSize(file.size);
    thumb.onload = () => { $('#image-meta').textContent = thumb.naturalWidth + ' × ' + thumb.naturalHeight + ' · ' + fmtSize(file.size); };
    $('#info-image').textContent = '1 image · ' + fmtSize(file.size);
    imageItem.hidden = false;
    selectKind('image');
  }
  imageInput.addEventListener('change', () => setImage(imageInput.files[0]));
  $('#image-remove').addEventListener('click', () => setImage(null));

  // Collage d'image depuis le presse-papiers, n'importe où sur la page.
  document.addEventListener('paste', (e) => {
    const items = Array.from(e.clipboardData ? e.clipboardData.items : []);
    const img = items.find((it) => it.kind === 'file' && IMAGE_TYPES.includes(it.type));
    if (!img) return;
    // Dans le textarea, un collage qui contient aussi du texte reste du texte.
    if (e.target === body && items.some((it) => it.type === 'text/plain')) return;
    e.preventDefault();
    const blob = img.getAsFile();
    const ext = { 'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif', 'image/webp': 'webp' }[blob.type];
    setImage(new File([blob], blob.name && blob.name !== 'image.png' ? blob.name : 'image-collee.' + ext, { type: blob.type }));
  });

  /* --- Fichiers --- */
  const filesInput = $('#cs-files'), list = $('#file-list');
  let selected = [];
  function renderFiles() {
    filesInput.files = toFileList(selected);
    list.replaceChildren(...selected.map((f, i) => {
      const row = document.createElement('div');
      row.className = 'item';
      const ext = (f.name.includes('.') ? f.name.split('.').pop() : '').toUpperCase();
      const badge = Object.assign(document.createElement('span'), { className: 'badge', textContent: ext && ext.length <= 4 ? ext : 'FIC' });
      badge.setAttribute('aria-hidden', 'true');
      const text = Object.assign(document.createElement('div'), { className: 'item-text' });
      text.append(Object.assign(document.createElement('span'), { className: 'item-name', textContent: f.name }),
        Object.assign(document.createElement('span'), { className: 'item-meta', textContent: fmtSize(f.size) }));
      const rm = Object.assign(document.createElement('button'), { type: 'button', className: 'icon-btn danger' });
      rm.setAttribute('aria-label', 'Retirer ' + f.name);
      rm.innerHTML = '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg>';
      rm.addEventListener('click', () => { selected.splice(i, 1); renderFiles(); });
      row.append(badge, text, rm);
      return row;
    }));
    const total = selected.reduce((s, f) => s + f.size, 0);
    $('#info-file').textContent = selected.length
      ? selected.length + ' fichier' + (selected.length > 1 ? 's' : '') + ' · ' + fmtSize(total) : 'Aucun fichier';
    showError(total > max.upload ? 'Envoi trop lourd (' + fmtSize(max.upload) + ' max).'
      : selected.length > max.files ? 'Trop de fichiers (' + max.files + ' max).' : '');
  }
  function addFiles(files) {
    const key = (f) => f.name + '|' + f.size + '|' + f.lastModified;
    const known = new Set(selected.map(key));
    selected = selected.concat(Array.from(files).filter((f) => !known.has(key(f))));
    renderFiles();
    if (selected.length) selectKind('file');
  }
  filesInput.addEventListener('change', () => {
    const picked = Array.from(filesInput.files);
    addFiles(picked);
  });

  /* --- Glisser-déposer --- */
  $$('.dropzone', form).forEach((zone) => {
    zone.addEventListener('dragover', (e) => { e.preventDefault(); zone.classList.add('over'); });
    zone.addEventListener('dragleave', () => zone.classList.remove('over'));
    zone.addEventListener('drop', (e) => {
      e.preventDefault();
      zone.classList.remove('over');
      const files = Array.from(e.dataTransfer.files);
      if (zone.dataset.drop === 'image') setImage(files[0]);
      else addFiles(files);
    });
  });

  /* --- Envoi avec barre de progression --- */
  const btn = $('#submit-btn'), prog = $('#upload-progress'), bar = $('#upload-bar'), label = $('#upload-label');
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    const fd = new FormData(form);
    const kind = fd.get('kind');
    if (kind !== 'image') fd.delete('image');
    if (kind !== 'file') fd.delete('files[]');
    if (kind !== 'text') fd.delete('text');
    const xhr = new XMLHttpRequest();
    xhr.open('POST', form.action);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.upload.addEventListener('progress', (ev) => {
      if (!ev.lengthComputable) return;
      const pct = Math.round((ev.loaded / ev.total) * 100);
      bar.value = pct;
      label.textContent = pct < 100 ? 'Envoi… ' + pct + ' % (' + fmtSize(ev.loaded) + ' / ' + fmtSize(ev.total) + ')' : 'Chiffrement sur le serveur…';
    });
    const done = (msg) => { btn.disabled = false; prog.hidden = true; showError(msg); };
    xhr.addEventListener('load', () => {
      let res = {};
      try { res = JSON.parse(xhr.responseText); } catch { /* réponse non JSON */ }
      if (res.redirect) { window.location.href = res.redirect; return; }
      done(res.error || (xhr.status === 413 ? 'Envoi trop volumineux pour le serveur.' : 'Erreur du serveur (' + xhr.status + ').'));
    });
    xhr.addEventListener('error', () => done('Connexion interrompue pendant l’envoi.'));
    btn.disabled = true;
    bar.value = 0;
    label.textContent = 'Envoi…';
    prog.hidden = kind === 'text';
    showError('');
    xhr.send(fd);
  });
}
