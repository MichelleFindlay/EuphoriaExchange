// The offline page: a "Try again" button, and links to conversations saved on this device
// (see js/service-worker.js). Saved copies are removed on logging out and Quick exit.
(function () {
  'use strict';
  // The cat, unless it was turned off on this device's account (app.js remembers it).
  try {
    var cat = document.getElementById('offline-cat');
    if (cat && localStorage.getItem('ee-cat-off')) cat.hidden = true;
  } catch (e) { /* storage blocked: keep the cat */ }
  var retry = document.getElementById('offline-retry');
  if (retry) retry.addEventListener('click', function () { window.location.reload(); });
  window.addEventListener('online', function () { window.location.reload(); });
  if (!window.caches) return;
  caches.open('ee-pages').then(function (cache) {
    return cache.keys().then(function (requests) {
      return Promise.all(requests.map(function (request) {
        return cache.match(request).then(function (response) {
          return response.text().then(function (html) {
            var title = (html.match(/<title>([^<]*)<\/title>/i) || [])[1] || 'Saved page';
            var box = document.createElement('textarea'); // decode &amp; etc. without running anything
            box.innerHTML = title;
            return { url: request.url, title: box.value.replace(/^\(\d+\+?\)\s+/, ''), saved: parseInt(response.headers.get('X-EE-Saved') || '0', 10) };
          });
        });
      }));
    });
  }).then(function (pages) {
    if (!pages.length) return;
    pages.sort(function (a, b) { return b.saved - a.saved; });
    var list = document.getElementById('offline-list');
    pages.forEach(function (page) {
      var li = document.createElement('li');
      var a = document.createElement('a');
      a.href = page.url;
      a.textContent = page.title;
      li.appendChild(a);
      if (page.saved) {
        var when = document.createElement('span');
        when.className = 'meta';
        when.textContent = ' saved ' + new Date(page.saved).toLocaleString([], { weekday: 'short', hour: '2-digit', minute: '2-digit' });
        li.appendChild(when);
      }
      list.appendChild(li);
    });
    document.getElementById('offline-saved').hidden = false;
  }).catch(function () { /* nothing saved */ });
})();
