/* Booking picker: follow the picker's own links without a page reload.
   Each link already works on its own; this only fetches ?partial=1 and
   swaps the picker in place, then puts focus back on the same control
   (matched by data-key) or, after choosing a time, on the confirm step. */
(function () {
  var picker = document.getElementById('picker');
  if (!picker || !window.fetch) return;
  var busy = false;

  picker.addEventListener('click', function (e) {
    var a = e.target.closest('a[data-pick]');
    if (!a || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0 || busy) return;
    e.preventDefault();
    go(a.href, a.getAttribute('data-key') || '');
  });

  function go(href, key) {
    busy = true;
    picker.setAttribute('aria-busy', 'true');
    fetch(href + (href.indexOf('?') < 0 ? '?' : '&') + 'partial=1', { credentials: 'same-origin' })
      .then(function (r) {
        if (r.redirected || !r.ok) throw new Error('reload');
        return r.text();
      })
      .then(function (html) {
        picker.innerHTML = html;
        history.replaceState(null, '', href);
        var confirm = picker.querySelector('.confirm');
        if (key.indexOf('t-') === 0 && confirm) {
          if (confirm.getBoundingClientRect().top > window.innerHeight * 0.8) {
            confirm.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }
          var box = confirm.querySelector('input:not([type=hidden])');
          if (box) box.focus({ preventScroll: true });
          return;
        }
        var same = key && picker.querySelector('[data-key="' + key + '"]');
        if (same) same.focus({ preventScroll: true });
      })
      .catch(function () { location.href = href; })
      .then(function () { busy = false; picker.removeAttribute('aria-busy'); });
  }
})();
