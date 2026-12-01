/* Order photos: shrink big phone photos in the browser before upload (max 2000 px, JPEG),
   and show a preview of what was picked. Works on any form with <input type=file data-photos>. */
document.querySelectorAll('input[type=file][data-photos]').forEach(input => {
  const prev = input.closest('label, div').parentElement.querySelector('[data-photo-preview]');
  const shrink = file => new Promise(done => {
    if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size < 600 * 1024) return done(file);
    const img = new Image(), url = URL.createObjectURL(file);
    img.onload = () => {
      const k = Math.min(1, 2000 / Math.max(img.width, img.height)), c = document.createElement('canvas');
      c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
      c.getContext('2d').drawImage(img, 0, 0, c.width, c.height); URL.revokeObjectURL(url);
      c.toBlob(b => done(b && b.size < file.size ? new File([b], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file), 'image/jpeg', 0.85);
    };
    img.onerror = () => { URL.revokeObjectURL(url); done(file); };
    img.src = url;
  });
  input.addEventListener('change', async () => {
    const files = [...input.files];
    if (!files.length) { if (prev) prev.innerHTML = ''; return; }
    input.disabled = true;
    const out = await Promise.all(files.map(shrink));
    try { const dt = new DataTransfer(); out.forEach(f => dt.items.add(f)); input.files = dt.files; } catch (e) { /* old browser: upload as picked */ }
    input.disabled = false;
    if (prev) prev.innerHTML = out.map(f => `<img src="${URL.createObjectURL(f)}" alt="">`).join('');
  });
});
