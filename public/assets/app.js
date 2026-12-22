// Progressive enhancement only — app works without JS.
document.querySelectorAll('textarea[name="html_body"]').forEach(function (t) {
  t.addEventListener('input', function () { t.dataset.dirty = '1'; });
});
