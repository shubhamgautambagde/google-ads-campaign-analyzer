// Progressive enhancement only: confirm destructive submits; show chosen CSV file name.
document.addEventListener('submit', function (ev) {
  var msg = ev.target.getAttribute && ev.target.getAttribute('data-confirm');
  if (msg && !window.confirm(msg)) ev.preventDefault();
});
document.addEventListener('change', function (ev) {
  if (ev.target.type === 'file' && ev.target.files.length) {
    var out = document.getElementById('csv-file-name');
    if (out) out.textContent = 'Selected: ' + ev.target.files[0].name;
  }
});
