'use strict';

// This file lives in js/, so the site's root is one folder up.
var SITE_ROOT = new URL('../', self.location.href).href;

self.addEventListener('push', function (event) {
  var data = {};
  try {
    data = event.data ? event.data.json() : {};
  } catch (error) {
    data = { body: event.data ? event.data.text() : '' };
  }
  if (!data || typeof data !== 'object') data = {};
  var title = typeof data.title === 'string' ? data.title : 'Euphoria Exchange';
  var body = typeof data.body === 'string' ? data.body : 'You have a new notification.';
  var target = typeof data.url === 'string' ? data.url : './';
  var url;
  try {
    url = new URL(target, SITE_ROOT);
    if (url.origin !== self.location.origin) url = new URL('./', SITE_ROOT);
  } catch (error) {
    url = new URL('./', SITE_ROOT);
  }
  event.waitUntil(self.registration.showNotification(title, {
    body: body,
    icon: SITE_ROOT + 'icons/icon-192.png',
    badge: SITE_ROOT + 'icons/icon-192.png',
    tag: typeof data.tag === 'string' ? data.tag : 'euphoria-notification',
    data: { url: url.href }
  }));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var target;
  try {
    target = new URL(event.notification.data.url, SITE_ROOT);
    if (target.origin !== self.location.origin) target = new URL('./', SITE_ROOT);
  } catch (error) {
    target = new URL('./', SITE_ROOT);
  }
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clients) {
    for (var i = 0; i < clients.length; i++) {
      if (clients[i].url.indexOf(self.location.origin) === 0) {
        if (typeof clients[i].navigate === 'function') {
          return clients[i].navigate(target.href).then(function (client) {
            return (client || clients[i]).focus();
          }).catch(function () {
            return clients[i].focus();
          });
        }
        return clients[i].focus();
      }
    }
    return self.clients.openWindow(target.href);
  }));
});

/*
 * Offline: when there's no connection, pages show a friendly "You're offline" page instead of
 * the browser's error, and recently opened conversations can still be read (useful at a meet-up
 * with poor signal). Only conversation pages and the inbox are saved, at most PAGE_LIMIT of them,
 * and only on this device; app.js removes them on logging out, on Quick exit, when someone else
 * signs in here and when the session has ended. The stylesheet and scripts are kept so saved
 * pages look right. Everything else always comes from the network.
 */
var OFFLINE_VERSION = 'v2'; // v2: the offline page's cat
var SHELL_CACHE = 'ee-shell-' + OFFLINE_VERSION;
var ASSET_CACHE = 'ee-assets';
var PAGE_CACHE = 'ee-pages';
var PAGE_LIMIT = 12;
var OFFLINE_URL = SITE_ROOT + 'offline.html';

// app.js asks for saved conversations to be removed (logging out, Quick exit, another account).
self.addEventListener('message', function (event) {
  if (event.data === 'ee-clear-pages') event.waitUntil(caches.delete(PAGE_CACHE));
});

self.addEventListener('install', function (event) {
  // Each file on its own, and never failing the install: push notifications use this worker
  // too, so a missing file must not stop it working.
  event.waitUntil(caches.open(SHELL_CACHE).then(function (cache) {
    return Promise.all([OFFLINE_URL, SITE_ROOT + 'css/style.css', SITE_ROOT + 'js/offline.js', SITE_ROOT + 'icons/icon-192.png']
      .map(function (file) { return cache.add(file).catch(function () {}); }));
  }).catch(function () {}).then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (event) {
  event.waitUntil(caches.keys().then(function (keys) {
    return Promise.all(keys.filter(function (key) {
      return key.indexOf('ee-shell-') === 0 && key !== SHELL_CACHE;
    }).map(function (key) { return caches.delete(key); }));
  }).then(function () { return self.clients.claim(); }));
});

// Conversations (messages?listing=…&with=…) and the inbox are worth keeping for offline reading.
function isSavedPage(url) {
  if (url.origin !== self.location.origin || url.href.indexOf(SITE_ROOT) !== 0) return false;
  var page = url.pathname.slice(new URL(SITE_ROOT).pathname.length).replace(/\.php$/, '');
  return page === 'messages' && !url.searchParams.has('view');
}

function savePage(request, response) {
  return response.clone().text().then(function (html) {
    // Only what's needed: the original's encoding and length headers don't fit the decoded text.
    var headers = { 'Content-Type': 'text/html; charset=utf-8', 'X-EE-Saved': String(Date.now()) };
    return caches.open(PAGE_CACHE).then(function (cache) {
      return cache.put(request.url, new Response(html, { status: 200, headers: headers })).then(function () {
        return cache.keys();
      }).then(function (keys) {
        // Keep only the most recent ones (keys come back oldest first).
        return Promise.all(keys.slice(0, Math.max(0, keys.length - PAGE_LIMIT)).map(function (k) { return cache.delete(k); }));
      });
    });
  });
}

// A saved copy, with a note at the top saying it's not live.
function savedCopy(response) {
  var saved = parseInt(response.headers.get('X-EE-Saved') || '0', 10);
  return response.text().then(function (html) {
    var when = saved ? new Date(saved).toLocaleString([], { weekday: 'short', hour: '2-digit', minute: '2-digit' }) : '';
    var note = '<p class="offline-banner" role="status">You’re offline. This is a copy saved on this device'
      + (when ? ' (' + when + ')' : '') + ', so new messages won’t show and you can’t reply until you’re back online.</p>';
    html = html.replace(/(<body[^>]*>)/i, '$1' + note);
    return new Response(html, { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
  });
}

self.addEventListener('fetch', function (event) {
  var request = event.request;
  if (request.method !== 'GET') return;
  var url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).then(function (response) {
      // Only pages the server marks as fine to keep (admins can switch offline copies off).
      if (response.ok && !response.redirected && isSavedPage(url) && response.headers.get('X-EE-Offline-Save') === '1') {
        event.waitUntil(savePage(request, response).catch(function () {}));
      }
      return response;
    }).catch(function () {
      return caches.open(PAGE_CACHE).then(function (cache) {
        return cache.match(request.url);
      }).then(function (saved) {
        if (saved) return savedCopy(saved);
        return caches.match(OFFLINE_URL).then(function (page) {
          return page || new Response('You’re offline.', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
        });
      });
    }));
    return;
  }

  // The stylesheet and scripts: from the network, keeping a copy for offline pages.
  if (/\/(css|js)\/[^/]+\.(css|js)$/.test(url.pathname) && url.pathname.indexOf('service-worker') === -1) {
    event.respondWith(fetch(request).then(function (response) {
      if (response.ok) {
        var copy = response.clone();
        event.waitUntil(caches.open(ASSET_CACHE).then(function (cache) {
          // One copy per file: drop older ?v= versions first.
          return cache.keys().then(function (keys) {
            return Promise.all(keys.filter(function (k) { return new URL(k.url).pathname === url.pathname; })
              .map(function (k) { return cache.delete(k); }));
          }).then(function () { return cache.put(request, copy); });
        }));
      }
      return response;
    }).catch(function () {
      return caches.match(request, { ignoreSearch: false }).then(function (hit) {
        return hit || caches.match(request, { ignoreSearch: true });
      }).then(function (hit) {
        return hit || Response.error();
      });
    }));
  }
});
