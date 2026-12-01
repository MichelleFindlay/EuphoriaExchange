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
