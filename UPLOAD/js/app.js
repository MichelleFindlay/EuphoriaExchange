// Progressive enhancement only: every rule is also enforced on the server.
(function () {
  'use strict';

  // Quick exit: blank the page and replace it in the history with a neutral site,
  // so pressing Back doesn't come back here. Esc twice in a row does the same.
  var exitLink = document.getElementById('quick-exit');
  if (exitLink) {
    var quickExit = function () {
      var url = exitLink.href;
      try { window.localStorage.removeItem('ee-recently-viewed'); } catch (e) { /* storage unavailable */ }
      if (window.eeClearSavedPages) window.eeClearSavedPages(); // conversations kept for offline reading
      document.title = 'Weather';
      document.body.style.display = 'none';
      window.location.replace(url);
    };
    exitLink.addEventListener('click', function (ev) {
      ev.preventDefault();
      quickExit();
    });
    var lastEsc = 0;
    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Escape') return;
      var panel = document.getElementById('a11y-panel');
      if (panel && !panel.hidden) return; // Esc closes the accessibility panel first
      var notifications = document.getElementById('notify-panel');
      if (notifications && !notifications.hidden) return; // ...and the notifications dropdown
      var searchMenu = document.getElementById('search-panel');
      if (searchMenu && !searchMenu.hidden) return; // ...and the search dropdown
      var accountMenu = document.getElementById('account-panel');
      if (accountMenu && !accountMenu.hidden) return; // ...and the account menu
      var openTip = document.querySelector('.help-tip.is-open, .help-tip:focus-within');
      if (openTip && !openTip.classList.contains('is-dismissed')) return; // ...and an open help note
      if (document.querySelector('dialog.lightbox[open]')) return; // ...and the photo viewer
      if (document.querySelector('.tb-menu[open]')) return; // ...and a conversation toolbar menu
      if (document.querySelector('.emoji-popover, .composer-panel:not([hidden])')) return; // ...and the emoji, GIF and photo panels
      var now = Date.now();
      if (now - lastEsc < 1000) {
        quickExit();
      }
      lastEsc = now;
    });
  }

  // Accessibility options: classes on <html>, remembered in a cookie.
  var a11yToggle = document.getElementById('a11y-toggle');
  var a11yPanel = document.getElementById('a11y-panel');
  var sideWidget = document.querySelector('.side-widget');
  // The button sits under the quick exit on the right edge, on phones too (as a small tab).
  // In the HTML it's in the footer, so without JavaScript nothing is left floating.
  if (a11yToggle && sideWidget) sideWidget.appendChild(a11yToggle);
  if (a11yToggle && a11yPanel) {
    var html = document.documentElement;
    // Every option the server accepts (A11Y_OPTIONS in lib/core/layout.php).
    var options = (a11yPanel.getAttribute('data-options') || '').split(',').filter(Boolean);
    var save = function () {
      var on = [];
      var size = a11yPanel.querySelector('input[name="a11y-size"]:checked');
      if (size && size.value) on.push(size.value);
      a11yPanel.querySelectorAll('input[type="checkbox"]').forEach(function (box) {
        if (box.checked) on.push(box.value);
      });
      options.forEach(function (o) { html.classList.toggle('a11y-' + o, on.indexOf(o) !== -1); });
      document.cookie = 'a11y=' + on.join(',') + '; path=/; max-age=31536000; SameSite=Lax';
      document.dispatchEvent(new CustomEvent('a11y-change')); // so read aloud, photos and help text update straight away
    };
    var openPanel = function () {
      a11yPanel.hidden = false;
      a11yToggle.setAttribute('aria-expanded', 'true');
      var first = a11yPanel.querySelector('input:checked') || a11yPanel.querySelector('input');
      if (first) first.focus();
    };
    var closePanel = function () {
      a11yPanel.hidden = true;
      a11yToggle.setAttribute('aria-expanded', 'false');
      a11yToggle.focus();
    };
    a11yToggle.addEventListener('click', function () {
      if (a11yPanel.hidden) openPanel(); else closePanel();
    });
    document.getElementById('a11y-close').addEventListener('click', closePanel);
    a11yPanel.addEventListener('change', save);
    document.getElementById('a11y-reset').addEventListener('click', function () {
      a11yPanel.querySelectorAll('input[type="checkbox"]').forEach(function (box) { box.checked = false; });
      var def = a11yPanel.querySelector('input[name="a11y-size"][value=""]');
      if (def) def.checked = true;
      save();
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !a11yPanel.hidden) closePanel();
    });
    // Keep keyboard focus inside the panel while it's open (Tab and Shift+Tab wrap round).
    a11yPanel.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Tab') return;
      var focusables = Array.prototype.filter.call(
        a11yPanel.querySelectorAll('button, input, [href], select, textarea, [tabindex]:not([tabindex="-1"])'),
        function (el) { return !el.disabled && el.offsetParent !== null; }
      );
      // Radio buttons in a group are one Tab stop: keep only the checked (or first) one.
      var seenGroups = {};
      focusables = focusables.filter(function (el) {
        if (el.type !== 'radio') return true;
        var group = a11yPanel.querySelector('input[type="radio"][name="' + el.name + '"]:checked');
        if (seenGroups[el.name]) return false;
        if (group && group !== el) return false;
        seenGroups[el.name] = true;
        return true;
      });
      if (!focusables.length) return;
      var first = focusables[0];
      var last = focusables[focusables.length - 1];
      if (ev.shiftKey && (document.activeElement === first || !a11yPanel.contains(document.activeElement))) {
        ev.preventDefault();
        last.focus();
      } else if (!ev.shiftKey && document.activeElement === last) {
        ev.preventDefault();
        first.focus();
      }
    });
    document.addEventListener('click', function (ev) {
      if (!a11yPanel.hidden && !a11yPanel.contains(ev.target) && !a11yToggle.contains(ev.target)) closePanel();
    });
    a11yToggle.hidden = false;
  }

  // Appearance toggle cycles through light, dark, and high-contrast modes.
  var themeToggle = document.getElementById('theme-toggle');
  if (themeToggle) {
    var root = document.documentElement;
    var systemDark = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    var current = function () {
      return root.getAttribute('data-theme') || (systemDark && systemDark.matches ? 'dark' : 'light');
    };
    var label = function () {
      var contrast = root.classList.contains('a11y-contrast');
      var mode = contrast ? 'contrast' : current();
      var labels = {
        light: ['\u2600 Light Mode', 'Switch to Dark Mode'],
        dark: ['\u263E Dark Mode', 'Switch to High Contrast Mode'],
        contrast: ['\u25D0 High Contrast Mode', 'Switch to Light Mode']
      };
      themeToggle.textContent = labels[mode][0];
      themeToggle.setAttribute('aria-label', labels[mode][1]);
    };
    themeToggle.addEventListener('click', function () {
      var contrastOption = a11yPanel && a11yPanel.querySelector('input[name="a11y-contrast"]');
      if (root.classList.contains('a11y-contrast')) {
        root.setAttribute('data-theme', 'light');
        document.cookie = 'theme=light; path=/; max-age=31536000; SameSite=Lax';
        if (contrastOption) {
          contrastOption.checked = false;
          contrastOption.dispatchEvent(new Event('change', { bubbles: true }));
        }
      } else if (current() === 'dark') {
        if (contrastOption) {
          contrastOption.checked = true;
          contrastOption.dispatchEvent(new Event('change', { bubbles: true }));
        }
      } else {
        root.setAttribute('data-theme', 'dark');
        document.cookie = 'theme=dark; path=/; max-age=31536000; SameSite=Lax';
      }
      label();
    });
    if (a11yPanel) a11yPanel.addEventListener('change', label);
    if (systemDark && systemDark.addEventListener) systemDark.addEventListener('change', label);
    themeToggle.hidden = false;
    label();
  }

  // Keep the open inbox or conversation current without reloading the page.
  var messageThread = document.getElementById('message-thread');
  var messageInbox = document.getElementById('message-inbox');
  if (messageThread || messageInbox) {
    var pollStatus = document.getElementById('message-poll-status');
    var csrf = messageThread ? messageThread.dataset.csrf : messageInbox.dataset.csrf;
    var updateUnreadBadge = function (count) {
      var link = document.querySelector('.main-nav a[href="messages"]');
      if (!link) return;
      var badge = link.querySelector('.badge');
      if (count > 0) {
        if (!badge) {
          badge = document.createElement('span');
          badge.className = 'badge';
          link.appendChild(badge);
        }
        badge.textContent = String(count);
      } else if (badge) {
        badge.remove();
      }
      document.dispatchEvent(new CustomEvent('ee-unread', { detail: { messages: count } }));
    };
    var updateItemStatus = function (item) {
      var notice = document.getElementById('thread-item-status');
      var tag = document.getElementById('thread-item-status-tag');
      if (!notice || !tag || !item) return;
      var labels = {
        removed: ['removed', 'This item was removed. Your conversation and messages are still available.'],
        done: ['sold', 'This item is no longer available because it was marked as sold. Your conversation remains available.'],
        stale: ['needs confirmation', 'This item is hidden until its availability is confirmed. Your conversation remains available.'],
        pending: ['under review', 'This item is waiting for review and is not currently available. Your conversation remains available.'],
        rejected: ['unavailable', 'This item is no longer available. Your conversation remains available.']
      };
      var state = labels[item.status];
      if (!state && item.reserved) state = ['reserved', 'This item is reserved right now. Your conversation remains available.'];
      tag.hidden = !state;
      tag.textContent = state ? state[0] : '';
      notice.hidden = !state;
      notice.textContent = state ? state[1] : '';
    };
    var makeHidden = function (form, name, value) {
      var field = document.createElement('input');
      field.type = 'hidden';
      field.name = name;
      field.value = String(value);
      form.appendChild(field);
    };
    var makeButton = function (form, value, text, secondary) {
      var button = document.createElement('button');
      button.type = 'submit';
      button.className = 'button small' + (secondary ? ' ghost' : '');
      button.name = 'action';
      button.value = value;
      button.textContent = text;
      form.appendChild(button);
    };
    var renderProposals = function (proposals) {
      var panel = document.getElementById('meetup-proposals');
      var list = document.getElementById('meetup-proposal-list');
      if (!panel || !list) return;
      var snapshot = proposals.map(function (item) {
        return [item.id, item.status, item.proposer_completed ? 1 : 0, item.recipient_completed ? 1 : 0,
          item.feedback_given ? 1 : 0, item.can_give_feedback ? 1 : 0].join(':');
      }).join('|');
      if (panel.dataset.proposalSnapshot === snapshot) return;
      while (list.firstChild) list.removeChild(list.firstChild);
      if (!proposals.length) {
        var empty = document.createElement('p');
        empty.className = 'empty';
        empty.textContent = 'No meet-up proposals yet.';
        list.appendChild(empty);
      }
      proposals.forEach(function (item) {
        var card = document.createElement('article');
        card.className = 'meetup-proposal';
        var summary = document.createElement('p');
        var proposer = document.createElement('strong');
        proposer.textContent = item.proposer_name;
        var status = document.createElement('span');
        status.className = 'tag';
        status.textContent = item.status.charAt(0).toUpperCase() + item.status.slice(1);
        summary.appendChild(proposer);
        summary.appendChild(document.createTextNode(' proposed ' + item.starts_at + ' at '));
        var location = document.createElement('strong');
        location.textContent = item.location;
        summary.appendChild(location);
        summary.appendChild(document.createTextNode(' '));
        summary.appendChild(status);
        card.appendChild(summary);
        if (item.meetup_name) {
          var official = document.createElement('p');
          official.className = 'meta';
          official.textContent = 'Official site event: ' + item.meetup_name;
          card.appendChild(official);
        }
        if (item.note) {
          var note = document.createElement('p');
          note.textContent = item.note;
          card.appendChild(note);
        }
        if (item.status === 'accepted') { // same link as messages.php
          var calendarLink = document.createElement('a');
          calendarLink.className = 'button small ghost';
          calendarLink.href = 'meetup-plan-calendar?id=' + item.id;
          calendarLink.textContent = 'Add to calendar';
          card.appendChild(calendarLink);
        }
        if (item.status === 'pending' || item.status === 'accepted') {
          var userId = Number(panel.dataset.userId);
          var ownCompletion = item.proposer_id === userId ? item.proposer_completed : item.recipient_completed;
          var actions = [];
          if (panel.dataset.blocked !== '1') {
            if (item.status === 'pending' && item.recipient_id === userId) {
              actions.push(['accept', 'Accept', false], ['decline', 'Decline', true]);
            } else if (item.status === 'accepted' && !ownCompletion) {
              actions.push(['complete', 'Confirm exchange complete', false]);
            }
          }
          if (item.status === 'pending' || (item.status === 'accepted' && !(item.proposer_completed && item.recipient_completed))) {
            actions.push(['cancel', 'Cancel plan', true]);
          }
          actions.forEach(function (action) {
            var form = document.createElement('form');
            form.method = 'post';
            form.action = 'meetup-proposal';
            form.className = 'inline';
            makeHidden(form, 'csrf', panel.dataset.csrf);
            makeHidden(form, 'listing_id', panel.dataset.listingId);
            makeHidden(form, 'with_id', panel.dataset.withId);
            makeHidden(form, 'proposal_id', item.id);
            makeButton(form, action[0], action[1], action[2]);
            card.appendChild(form);
          });
          if (item.status === 'accepted' && ownCompletion) {
            var confirmed = document.createElement('p');
            confirmed.className = 'meta';
            confirmed.textContent = 'You confirmed this exchange complete.';
            card.appendChild(confirmed);
          }
          if (panel.dataset.blocked !== '1' && item.status === 'accepted' && !(item.proposer_completed && item.recipient_completed) && !ownCompletion) {
            var waiting = document.createElement('p');
            waiting.className = 'meta';
            waiting.textContent = 'Both members must confirm before the exchange is marked complete.';
            card.appendChild(waiting);
          }
        }
        // "This swap went well" (positive-only, no ratings).
        if (panel.dataset.blocked !== '1' && item.can_give_feedback) {
          var feedbackForm = document.createElement('form');
          feedbackForm.method = 'post';
          feedbackForm.action = 'meetup-proposal';
          feedbackForm.className = 'inline went-well';
          makeHidden(feedbackForm, 'csrf', panel.dataset.csrf);
          makeHidden(feedbackForm, 'listing_id', panel.dataset.listingId);
          makeHidden(feedbackForm, 'with_id', panel.dataset.withId);
          makeHidden(feedbackForm, 'proposal_id', item.id);
          makeButton(feedbackForm, 'went_well', '\u2713 This swap went well', true);
          card.appendChild(feedbackForm);
          var feedbackHint = document.createElement('p');
          feedbackHint.className = 'meta';
          feedbackHint.textContent = 'Optional. Their profile only shows a count of good swaps. There are no ratings or reviews.';
          card.appendChild(feedbackHint);
        } else if (item.feedback_given) {
          var given = document.createElement('p');
          given.className = 'meta';
          given.textContent = '\u2713 You said this swap went well.';
          card.appendChild(given);
        }
        list.appendChild(card);
      });
      panel.dataset.proposalSnapshot = snapshot;
    };
    var listingStatusSuffix = function (item) {
      if (item.status === 'removed') return ' (removed)';
      if (item.status === 'done') return ' (sold)';
      if (item.status === 'stale') return ' (needs confirmation)';
      if (item.status === 'pending' || item.status === 'rejected') return ' (unavailable)';
      return item.reserved ? ' (reserved)' : '';
    };
    var renderInbox = function (data) {
      var snapshot = data.threads.map(function (item) {
        return [item.listing_id, item.other_id, item.last_id, item.unread, item.status, item.reserved ? 1 : 0, item.pinned ? 1 : 0].join(':');
      }).join('|');
      if (messageInbox.dataset.snapshot === snapshot) return;
      while (messageInbox.firstChild) messageInbox.removeChild(messageInbox.firstChild);
      data.threads.forEach(function (item) {
        var row = document.createElement('li');
        var active = item.listing_id === Number(messageInbox.dataset.activeListingId)
          && item.other_id === Number(messageInbox.dataset.activeOtherId);
        row.className = (item.unread ? 'unread ' : '') + (active ? 'active ' : '') + (item.pinned ? 'pinned' : '');
        var link = document.createElement('a');
        link.href = 'messages?listing=' + item.listing_id + '&with=' + item.other_id;
        if (active) link.setAttribute('aria-current', 'page');
        var avatar = document.createElement('span');
        avatar.className = 'message-avatar' + (item.photo ? ' message-thumb' : '');
        avatar.setAttribute('aria-hidden', 'true');
        if (item.photo) { // the item it's about, as in messages.php
          var thumb = document.createElement('img');
          thumb.src = item.photo;
          thumb.alt = '';
          thumb.loading = 'lazy';
          avatar.appendChild(thumb);
        } else {
          avatar.textContent = item.display_name.trim().charAt(0).toLocaleUpperCase();
        }
        var details = document.createElement('span');
        details.className = 'message-details';
        var who = document.createElement('span');
        who.className = 'who';
        if (item.pinned) { // same as pin_svg() in lib/core/layout.php
          var pin = document.createElement('span');
          pin.className = 'pin-mark';
          pin.title = 'Pinned';
          pin.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="14" height="14"><path d="M9 3h6l-1 6 4 4H6l4-4-1-6zM12 13v8"/></svg><span class="sr-only">Pinned: </span>';
          who.appendChild(pin);
        }
        who.appendChild(document.createTextNode(item.display_name));
        if (item.unread) {
          var badge = document.createElement('span');
          badge.className = 'badge';
          badge.textContent = String(item.unread);
          who.appendChild(document.createTextNode(' '));
          who.appendChild(badge);
        }
        var about = document.createElement('span');
        about.className = 'about';
        about.textContent = item.title + listingStatusSuffix(item);
        var preview = document.createElement('span');
        preview.className = 'preview';
        preview.textContent = item.preview;
        var when = document.createElement('span');
        when.className = 'when';
        when.textContent = item.created_at;
        details.appendChild(who);
        details.appendChild(about);
        details.appendChild(preview);
        link.appendChild(avatar);
        link.appendChild(details);
        link.appendChild(when);
        row.appendChild(link);
        messageInbox.appendChild(row);
      });
      messageInbox.hidden = data.threads.length === 0;
      messageInbox.dataset.snapshot = snapshot;
      var empty = document.getElementById('messages-empty');
      if (empty) empty.hidden = data.threads.length !== 0;
    };
    // "About the bundle" / "Also asking about" under a message (same markup as render_message_refs()).
    var refLink = function (item) {
      if (!item.url) return document.createTextNode(item.title);
      var a = document.createElement('a');
      a.href = item.url;
      a.textContent = item.title;
      return a;
    };
    var renderMessageRefs = function (refs) {
      if (!refs || (!refs.bundle && !(refs.listings && refs.listings.length))) return null;
      var box = document.createElement('div');
      box.className = 'message-refs';
      if (refs.bundle) {
        var p = document.createElement('p');
        var label = document.createElement('span');
        label.className = 'meta';
        label.textContent = 'About the bundle: ';
        p.appendChild(label);
        p.appendChild(refLink(refs.bundle));
        box.appendChild(p);
      }
      if (refs.listings && refs.listings.length) {
        var intro = document.createElement('p');
        intro.className = 'meta';
        intro.textContent = 'Also asking about:';
        box.appendChild(intro);
        var list = document.createElement('ul');
        refs.listings.forEach(function (item) {
          var li = document.createElement('li');
          li.appendChild(refLink(item));
          list.appendChild(li);
        });
        box.appendChild(list);
      }
      return box;
    };
    // Photos sent with a message (same markup as render_message_photos()).
    var renderMessagePhotos = function (photos, senderName) {
      if (!photos || !photos.length) return null;
      var box = document.createElement('div');
      box.className = 'message-photos';
      var group = 'message-' + photos[0].thumb.replace(/[^A-Za-z0-9]/g, '').slice(-16); // one set per message
      photos.forEach(function (photo, i) {
        var a = document.createElement('a');
        a.href = photo.full;
        a.setAttribute('data-lightbox', group); // the site's photo viewer, not a new window
        a.className = 'zoomable';
        var img = document.createElement('img');
        img.src = photo.thumb;
        img.loading = 'lazy';
        img.alt = photo.alt || ('Photo ' + (photos.length > 1 ? (i + 1) + ' of ' + photos.length + ' ' : '') + 'from ' + senderName);
        a.appendChild(img);
        box.appendChild(a);
      });
      return box;
    };
    // ---- Message tools: reactions, replying, deleting, "Seen" (see message_tools_lib.php) ----
    // The quick reactions, as MESSAGE_REACTIONS in PHP; any emoji can be picked with "+".
    var REACTIONS = ['👍', '❤️', '😂', '😮', '🙏', '✅'];
    var threadUrl = messageThread ? 'messages?listing=' + messageThread.dataset.listingId + '&with=' + messageThread.dataset.withId : '';
    var renderReactionChips = function (box, data) { // data: {emoji: [count, reacted by me]}
      if (!box) return;
      box.textContent = '';
      Object.keys(data || {}).forEach(function (emoji) {
        var entry = data[emoji];
        if (!entry || !entry[0]) return;
        var chip = document.createElement('span');
        chip.className = 'reaction-chip' + (entry[1] ? ' is-mine' : '');
        var label = document.createElement('span');
        label.className = 'sr-only';
        label.textContent = 'Reaction: ';
        chip.appendChild(label);
        chip.appendChild(document.createTextNode(emoji + (entry[0] > 1 ? ' ' + entry[0] : '')));
        if (entry[1]) {
          var mine = document.createElement('span');
          mine.className = 'sr-only';
          mine.textContent = ' (including you)';
          chip.appendChild(mine);
        }
        box.appendChild(chip);
      });
      var row = box.closest('.bubble');
      if (row) {
        row.querySelectorAll('.react-option').forEach(function (b) {
          var entry = data && data[b.value];
          b.setAttribute('aria-pressed', entry && entry[1] ? 'true' : 'false');
        });
      }
    };
    var markDeleted = function (row, byTeam) {
      if (!row || row.classList.contains('is-deleted')) return;
      row.classList.add('is-deleted');
      var mine = row.classList.contains('mine');
      row.querySelectorAll('.bubble-body, .message-photos, .message-refs, .bubble-quote, .message-warning, .bubble-reactions, .react-menu, [data-reply-to], [data-delete-message]')
        .forEach(function (el) { el.remove(); });
      var note = document.createElement('div');
      note.className = 'bubble-body bubble-deleted';
      note.textContent = byTeam ? 'Hidden by a moderator' : (mine ? 'You deleted this message' : 'Message deleted');
      var anchor = row.querySelector('.message-anchor');
      row.insertBefore(note, anchor ? anchor.nextSibling : row.firstChild);
    };
    var showSeen = function (id) {
      messageThread.querySelectorAll('[data-seen]').forEach(function (el) { if (Number(el.closest('.bubble').dataset.messageId) !== id) el.remove(); });
      if (!id) return;
      var row = messageThread.querySelector('.bubble[data-message-id="' + id + '"]');
      if (!row || row.querySelector('[data-seen]')) return;
      var seen = document.createElement('div');
      seen.className = 'bubble-seen';
      seen.setAttribute('data-seen', '');
      seen.textContent = 'Seen';
      row.appendChild(seen);
    };
    var applyChanges = function (changes) {
      if (!changes) return;
      var byTeam = changes.hidden || [];
      (changes.deleted || []).forEach(function (id) {
        markDeleted(messageThread.querySelector('.bubble[data-message-id="' + id + '"]'), byTeam.indexOf(id) !== -1);
      });
      messageThread.querySelectorAll('[data-reactions-for]').forEach(function (box) {
        renderReactionChips(box, (changes.reactions || {})[box.getAttribute('data-reactions-for')] || null);
      });
      showSeen(Number(changes.seen_id) || 0);
    };
    // Tools beside a message that arrived while the page was open (the same icons messages.php draws).
    var TOOL_ICONS = { // MESSAGE_TOOL_ICONS in message_tools_lib.php
      reply: 'M9 14 4 9l5-5M4 9h10a6 6 0 0 1 6 6v4',
      react: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM8.5 14.5a4.5 4.5 0 0 0 7 0M9 9.5h.01M15 9.5h.01',
      'delete': 'M4 7h16M10 11v6M14 11v6M5 7l1 13h12l1-13M9 7V4h6v3',
      report: 'M5 21V4h11l-1 4h5l-2 6H5'
    };
    var toolContent = function (el, icon, name) { // the icon, plus its name for screen readers
      el.title = name;
      el.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="16" height="16"><path d="' + TOOL_ICONS[icon] + '"/></svg>';
      var label = document.createElement('span');
      label.className = 'sr-only';
      label.textContent = name;
      el.appendChild(label);
    };
    var hiddenFields = function (form, fields) {
      fields.forEach(function (f) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = f[0];
        input.value = f[1];
        form.appendChild(input);
      });
    };
    var buildMessageTools = function (row, message, mine, foot) {
      var reactionsOn = messageThread.dataset.reactions !== '0'; // admins can switch reactions off
      if (reactionsOn) {
        var reactions = document.createElement('div');
        reactions.className = 'bubble-reactions';
        reactions.setAttribute('data-reactions-for', String(message.id));
        row.insertBefore(reactions, foot); // reactions sit just under the message, above the name line
      }
      var tools = document.createElement('div');
      tools.className = 'bubble-tools';
      if (!mine) { // you reply and react to their messages, not your own (as messages.php)
      var reply = document.createElement('a');
      reply.className = 'bubble-tool';
      reply.href = threadUrl + '&reply=' + message.id + '#reply-box';
      reply.setAttribute('data-reply-to', String(message.id));
      reply.setAttribute('data-reply-who', mine ? 'You' : messageThread.dataset.otherName);
      reply.setAttribute('data-reply-text', message.body ? (message.body.length > 80 ? message.body.slice(0, 79) + '…' : message.body) : '📷 Photo');
      toolContent(reply, 'reply', 'Reply');
      tools.appendChild(reply);
      var menu = document.createElement('details');
      menu.className = 'react-menu';
      var summary = document.createElement('summary');
      summary.className = 'bubble-tool';
      toolContent(summary, 'react', 'React');
      menu.appendChild(summary);
      var form = document.createElement('form');
      form.method = 'post';
      form.action = 'message-action';
      form.className = 'react-options';
      hiddenFields(form, [['csrf', csrf], ['action', 'react'], ['message_id', String(message.id)], ['return', threadUrl + '#message-' + message.id]]);
      REACTIONS.forEach(function (emoji) {
        var b = document.createElement('button');
        b.type = 'submit';
        b.className = 'react-option';
        b.name = 'reaction';
        b.value = emoji;
        b.setAttribute('aria-pressed', 'false');
        b.textContent = emoji;
        form.appendChild(b);
      });
      var more = document.createElement('button'); // the full picker (see "Emoji picker" below)
      more.type = 'button';
      more.className = 'react-option react-more';
      more.setAttribute('data-react-more', '');
      more.setAttribute('aria-label', 'More emoji');
      more.title = 'More emoji';
      more.textContent = '＋';
      form.appendChild(more);
      menu.appendChild(form);
      if (reactionsOn) tools.appendChild(menu);
      }
      if (message.can_delete) {
        var del = document.createElement('form');
        del.method = 'post';
        del.action = 'message-action';
        del.className = 'inline';
        del.setAttribute('data-delete-message', '');
        hiddenFields(del, [['csrf', csrf], ['action', 'delete'], ['message_id', String(message.id)]]);
        var delButton = document.createElement('button');
        delButton.type = 'submit';
        delButton.className = 'bubble-tool';
        toolContent(delButton, 'delete', 'Delete this message');
        del.appendChild(delButton);
        tools.appendChild(del);
      }
      if (!mine) {
        var report = document.createElement('a');
        report.className = 'bubble-tool message-report-link';
        report.href = 'report?type=message&id=' + message.id;
        toolContent(report, 'report', 'Report this message');
        tools.appendChild(report);
      }
      foot.appendChild(tools);
    };
    // Reply: quote a message above the box. Cancel takes it away again.
    var replyBar = document.getElementById('reply-box');
    var replyInput = document.getElementById('reply-to-input');
    document.addEventListener('click', function (ev) {
      var start = ev.target.closest && ev.target.closest('[data-reply-to]');
      if (start && replyBar && replyInput) {
        ev.preventDefault();
        replyInput.value = start.getAttribute('data-reply-to');
        document.getElementById('reply-to-who').textContent = start.getAttribute('data-reply-who');
        document.getElementById('reply-to-snippet').textContent = start.getAttribute('data-reply-text');
        replyBar.hidden = false;
        var box = document.querySelector('form.reply textarea[name="body"]');
        if (box) box.focus();
        return;
      }
      if (ev.target.closest && ev.target.closest('#reply-to-cancel') && replyBar && replyInput) {
        ev.preventDefault();
        replyInput.value = '';
        replyBar.hidden = true;
      }
    });
    // Delete and react without leaving the page.
    var messageAction = function (form, extra) {
      var data = new FormData(form);
      Object.keys(extra || {}).forEach(function (k) { data.set(k, extra[k]); });
      return fetch('message-action', { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json().then(function (json) { if (!r.ok) throw new Error(json.error || 'That didn’t work.'); return json; }); });
    };
    document.addEventListener('submit', function (ev) {
      var form = ev.target;
      if (!messageThread || !messageThread.contains(form)) return;
      var row = form.closest('.bubble');
      if (form.hasAttribute('data-delete-message')) {
        ev.preventDefault();
        messageAction(form).then(function () { markDeleted(row); }).catch(function (err) { window.alert(err.message); });
      } else if (form.classList.contains('react-options')) {
        ev.preventDefault();
        var choice = ev.submitter ? ev.submitter.value : '';
        messageAction(form, { reaction: choice }).then(function (json) {
          renderReactionChips(row.querySelector('[data-reactions-for]'), json.reactions || {});
          var menu = form.closest('details');
          if (menu) menu.open = false;
        }).catch(function () { /* left as it was */ });
      }
    });
    // "+" in the React menu: the full emoji picker, and the chosen one is sent as the reaction.
    document.addEventListener('click', function (ev) {
      var more = ev.target.closest && ev.target.closest('[data-react-more]');
      if (!more || !messageThread || !window.eeEmojiPicker) return;
      ev.preventDefault();
      var form = more.closest('form');
      var row = more.closest('.bubble');
      window.eeEmojiPicker.popover(more, function (emoji) {
        messageAction(form, { reaction: emoji }).then(function (json) {
          renderReactionChips(row.querySelector('[data-reactions-for]'), json.reactions || {});
          var menu = form.closest('details');
          if (menu) menu.open = false;
        }).catch(function () { /* left as it was */ });
      });
    });
    // Opening a conversation: jump to where the new messages start, or to the newest.
    if (messageThread) {
      var divider = document.getElementById('new-messages');
      if (divider) {
        messageThread.scrollTop += divider.getBoundingClientRect().top - messageThread.getBoundingClientRect().top - 8;
      } else if (!window.location.hash) {
        messageThread.scrollTop = messageThread.scrollHeight;
      }
    }

    var renderMessages = function (data) {
      if (messageThread) applyChanges(data.changes);
      if (!data.messages.length) return;
      // Their message arrived, so they've finished typing.
      var fromThem = data.messages.some(function (m) { return m.sender_id !== Number(messageThread.dataset.userId); });
      var indicator = document.getElementById('typing-indicator');
      if (fromThem && indicator) indicator.hidden = true;
      var nearBottom = messageThread.scrollHeight - messageThread.scrollTop - messageThread.clientHeight < 120;
      var placeholder = messageThread.querySelector('.empty');
      if (placeholder) placeholder.remove();
      data.messages.forEach(function (message) {
        var previous = messageThread.querySelector('#latest');
        if (previous) previous.removeAttribute('id');
        var row = document.createElement('li');
        row.className = 'bubble' + (message.sender_id === Number(messageThread.dataset.userId) ? ' mine' : ' theirs');
        row.id = 'latest';
        row.dataset.messageId = String(message.id);
        var mine = message.sender_id === Number(messageThread.dataset.userId);
        var meta = document.createElement('div');
        meta.className = 'bubble-meta';
        meta.textContent = (mine ? 'You' : messageThread.dataset.otherName) + ' · ' + message.time;
        var anchor = document.createElement('span');
        anchor.className = 'message-anchor';
        anchor.id = 'message-' + message.id;
        row.appendChild(anchor);
        if (message.deleted) {
          row.classList.add('is-deleted');
          var gone = document.createElement('div');
          gone.className = 'bubble-body bubble-deleted';
          gone.textContent = message.hidden ? 'Hidden by a moderator' : (mine ? 'You deleted this message' : 'Message deleted');
          row.appendChild(gone);
          row.appendChild(meta);
          messageThread.appendChild(row);
          messageThread.dataset.lastId = String(message.id);
          return;
        }
        if (message.reply) {
          var quote = document.createElement('a');
          quote.className = 'bubble-quote';
          quote.href = '#message-' + message.reply.id;
          var who = document.createElement('strong');
          who.textContent = (message.reply.mine ? 'You' : messageThread.dataset.otherName) + ':';
          quote.appendChild(who);
          quote.appendChild(document.createTextNode(' ' + message.reply.text));
          row.appendChild(quote);
        }
        if (message.body !== '') {
          var body = document.createElement('div');
          body.className = 'bubble-body';
          body.textContent = message.body;
          row.appendChild(body);
        }
        var photos = renderMessagePhotos(message.photos, mine ? 'you' : messageThread.dataset.otherName);
        if (photos) row.appendChild(photos);
        var refs = renderMessageRefs(message.refs);
        if (refs) row.appendChild(refs);
        // One line under the message: who sent it and when, then the icons (as messages.php draws it).
        var foot = document.createElement('div');
        foot.className = 'bubble-foot';
        foot.appendChild(meta);
        row.appendChild(foot);
        if (messageThread.dataset.blocked !== '1') buildMessageTools(row, message, mine, foot);
        if (message.warning) {
          var warn = document.createElement('p');
          warn.className = 'message-warning';
          warn.setAttribute('role', 'note');
          warn.textContent = '\u26A0 ' + message.warning;
          row.appendChild(warn);
        }
        messageThread.appendChild(row);
        messageThread.dataset.lastId = String(message.id);
      });
      if (nearBottom) {
        var latest = messageThread.querySelector('#latest');
        if (latest) latest.scrollIntoView({ block: 'end', behavior: 'smooth' });
      }
    };
    var polling = false;
    var pollMessages = function () {
      if (polling || document.hidden) return;
      polling = true;
      var payload = new URLSearchParams({ csrf: csrf });
      if (messageInbox && messageInbox.dataset.view) payload.set('view', messageInbox.dataset.view);
      if (messageInbox && messageInbox.dataset.sort) payload.set('sort', messageInbox.dataset.sort); // keep the chosen order
      if (messageThread) {
        payload.set('listing', messageThread.dataset.listingId);
        payload.set('with', messageThread.dataset.withId);
        payload.set('after', messageThread.dataset.lastId);
      }
      fetch('messages-poll', {
        method: 'POST',
        headers: { 'Accept': 'application/json' },
        body: payload,
        cache: 'no-store',
        credentials: 'same-origin'
      }).then(function (response) {
        return response.json().then(function (data) {
          if (!response.ok) throw new Error(data.error || 'Could not check for new messages.');
          return data;
        });
      }).then(function (data) {
        if (messageThread) {
          renderMessages(data);
          updateItemStatus(data.item_status);
        }
        if (messageThread) renderProposals(data.proposals || []);
        // Offers changed elsewhere (e.g. the other person answered): offer a refresh rather than
        // reloading straight away, so a half-typed message isn't lost.
        var offerPanel = document.getElementById('offers');
        if (offerPanel && typeof data.offers_snapshot === 'string'
            && data.offers_snapshot !== offerPanel.getAttribute('data-offers-snapshot')) {
          var notice = document.getElementById('offer-updated');
          if (notice) notice.hidden = false;
        }
        if (messageInbox) renderInbox(data);
        updateUnreadBadge(data.unread_count);
        if (pollStatus) pollStatus.hidden = true;
      }).catch(function () {
        if (pollStatus) {
          pollStatus.textContent = 'Could not check for new messages. Will try again in 30 seconds.';
          pollStatus.hidden = false;
        }
      }).then(function () {
        polling = false;
      });
    };
    window.setInterval(pollMessages, 30000);

    // "Kit is typing…": while typing here, say so every few seconds (typing.php); while the
    // conversation is open and on screen, check whether they're typing. When they stop, their
    // message has probably arrived, so look for it straight away instead of waiting 30 seconds.
    var typingIndicator = document.getElementById('typing-indicator');
    var replyBox = document.querySelector('form.reply textarea[name="body"]');
    if (messageThread && typingIndicator) {
      var typingPost = function (action) {
        return fetch('typing', {
          method: 'POST',
          headers: { 'Accept': 'application/json' },
          body: new URLSearchParams({ action: action, csrf: csrf, listing: messageThread.dataset.listingId, with: messageThread.dataset.withId }),
          cache: 'no-store',
          credentials: 'same-origin'
        }).then(function (r) { return r.ok ? r.json() : null; });
      };
      var lastTypingSent = 0;
      if (replyBox) {
        replyBox.addEventListener('input', function () {
          var now = Date.now();
          if (replyBox.value.trim() === '' || now - lastTypingSent < 4000) return;
          lastTypingSent = now;
          typingPost('start').catch(function () { /* offline */ });
        });
      }
      var showTyping = function (on) {
        var was = !typingIndicator.hidden;
        typingIndicator.hidden = !on;
        if (was && !on) pollMessages(); // they've stopped: their message is probably there
      };
      var checking = false;
      window.setInterval(function () {
        if (document.hidden || checking) return;
        checking = true;
        typingPost('check').then(function (data) {
          if (data) showTyping(!!data.typing);
        }).catch(function () { /* offline: try again shortly */ }).then(function () { checking = false; });
      }, 4000);
    }
  }

  // ---------- Passkeys (WebAuthn) ----------
  var b64urlToBuf = function (s) {
    s = s.replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) s += '=';
    var bin = atob(s), bytes = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    return bytes.buffer;
  };
  var bufToB64url = function (buf) {
    var bytes = new Uint8Array(buf), s = '';
    for (var i = 0; i < bytes.length; i++) s += String.fromCharCode(bytes[i]);
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  };
  var passkeyApi = function (action, csrf, extra) {
    var fields = { action: action, csrf: csrf };
    for (var k in (extra || {})) fields[k] = extra[k];
    return fetch('passkey', {
      method: 'POST', body: new URLSearchParams(fields), credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (res) {
      return res.json().catch(function () { return { error: 'Something went wrong. Please try again.' }; })
        .then(function (data) {
          if (!res.ok || data.error) {
            var err = new Error(data.error || 'Something went wrong. Please try again.');
            err.redirect = data.redirect;
            throw err;
          }
          return data;
        });
    });
  };
  var passkeyMessage = function (err) {
    if (err && err.name === 'NotAllowedError') return 'The passkey request was cancelled or timed out. Please try again.';
    if (err && err.name === 'InvalidStateError') return 'This device already has a passkey for your account.';
    if (err && err.name === 'SecurityError') return 'Passkeys can\'t be used on this address. An admin should check the site address setting.';
    return (err && err.message) || 'Something went wrong. Please try again.';
  };
  var credIds = function (list) {
    (list || []).forEach(function (c) { c.id = b64urlToBuf(c.id); });
  };
  var hasPasskeys = !!(window.PublicKeyCredential && navigator.credentials);
  // Go to a page, reloading even when only the #part differs from the current address
  // (browsers otherwise just scroll, so the page and its messages wouldn't refresh).
  var goTo = function (url) {
    var target = new URL(url, window.location.href);
    if (target.pathname === window.location.pathname && target.search === window.location.search) {
      window.location.hash = target.hash;
      window.location.reload();
    } else {
      window.location.href = target.href;
    }
  };

  // Signing in with a passkey (login page) or using one as the second step.
  var signin = document.getElementById('passkey-signin');
  if (signin && hasPasskeys) {
    var mode = signin.getAttribute('data-mode');
    var csrf = signin.getAttribute('data-csrf');
    var goBtn = document.getElementById('passkey-go');
    var errBox = document.getElementById('passkey-error');
    signin.hidden = false;
    goBtn.addEventListener('click', function () {
      errBox.hidden = true;
      goBtn.disabled = true;
      passkeyApi(mode + '-options', csrf).then(function (opts) {
        opts.challenge = b64urlToBuf(opts.challenge);
        credIds(opts.allowCredentials);
        return navigator.credentials.get({ publicKey: opts });
      }).then(function (cred) {
        var r = cred.response;
        return passkeyApi(mode, csrf, {
          next: signin.getAttribute('data-next') || '',
          credential: JSON.stringify({
            id: cred.id,
            clientDataJSON: bufToB64url(r.clientDataJSON),
            authenticatorData: bufToB64url(r.authenticatorData),
            signature: bufToB64url(r.signature),
            userHandle: r.userHandle ? bufToB64url(r.userHandle) : ''
          })
        });
      }).then(function (data) {
        goTo(data.redirect);
      }).catch(function (err) {
        if (err && err.redirect) { goTo(err.redirect); return; }
        errBox.textContent = passkeyMessage(err);
        errBox.hidden = false;
        goBtn.disabled = false;
      });
    });
  }

  // Adding a passkey on the account page.
  var addBox = document.getElementById('passkey-add');
  if (addBox) {
    if (!hasPasskeys) {
      var unsupported = document.getElementById('passkey-unsupported');
      if (unsupported) unsupported.hidden = false;
    } else {
      var addCsrf = addBox.getAttribute('data-csrf');
      var addBtn = document.getElementById('passkey-add-go');
      var addErr = document.getElementById('passkey-add-error');
      var nameInput = document.getElementById('passkey-name');
      var passwordInput = document.getElementById('passkey-password');
      addBox.hidden = false;
      addBtn.addEventListener('click', function () {
        addErr.hidden = true;
        if (passwordInput && passwordInput.value === '') {
          addErr.textContent = 'Enter your current password to add a passkey.';
          addErr.hidden = false;
          passwordInput.focus();
          return;
        }
        addBtn.disabled = true;
        passkeyApi('register-options', addCsrf, {
          current_password: passwordInput ? passwordInput.value : ''
        }).then(function (opts) {
          if (passwordInput) passwordInput.value = '';
          opts.challenge = b64urlToBuf(opts.challenge);
          opts.user.id = b64urlToBuf(opts.user.id);
          credIds(opts.excludeCredentials);
          return navigator.credentials.create({ publicKey: opts });
        }).then(function (cred) {
          var r = cred.response;
          return passkeyApi('register', addCsrf, {
            name: nameInput.value,
            credential: JSON.stringify({
              id: cred.id,
              clientDataJSON: bufToB64url(r.clientDataJSON),
              attestationObject: bufToB64url(r.attestationObject),
              transports: r.getTransports ? r.getTransports() : []
            })
          });
        }).then(function (data) {
          window.location.hash = new URL(data.redirect, window.location.href).hash;
          window.location.reload();
        }).catch(function (err) {
          addErr.textContent = passkeyMessage(err);
          addErr.hidden = false;
          addBtn.disabled = false;
        });
      });
    }
  }

  // Browse category menus: click (or hover, with a mouse) to open a category's
  // subcategories; one open at a time; click outside or press Esc to close.
  var catMenus = document.querySelectorAll('.cat-menu');
  if (catMenus.length) {
    var canHover = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    var closeOthers = function (keep) {
      catMenus.forEach(function (m) { if (m !== keep) m.open = false; });
    };
    catMenus.forEach(function (menu) {
      menu.addEventListener('toggle', function () { if (menu.open) closeOthers(menu); });
      if (canHover) {
        var timer;
        var openedByHover = false;
        menu.addEventListener('mouseenter', function () {
          clearTimeout(timer);
          closeOthers(menu);
          if (!menu.open) { menu.open = true; openedByHover = true; }
        });
        menu.addEventListener('mouseleave', function () {
          timer = setTimeout(function () { menu.open = false; openedByHover = false; }, 200);
        });
        // A click right after hovering open would otherwise close it straight away.
        menu.querySelector('summary').addEventListener('click', function (ev) {
          if (openedByHover) { ev.preventDefault(); openedByHover = false; }
        });
      }
    });
    document.addEventListener('click', function (ev) {
      catMenus.forEach(function (m) { if (m.open && !m.contains(ev.target)) m.open = false; });
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Escape') return;
      catMenus.forEach(function (m) {
        if (m.open) { m.open = false; m.querySelector('summary').focus(); }
      });
    });
  }

  // Browse filter pills: one panel open at a time; choosing an option applies it;
  // click outside or press Esc to close; empty filters are left out of the address.
  var filterForm = document.getElementById('browse-filters');
  if (filterForm) {
    var pills = filterForm.querySelectorAll('.filter-pill');
    pills.forEach(function (pill) {
      pill.addEventListener('toggle', function () {
        if (!pill.open) return;
        pills.forEach(function (other) { if (other !== pill) other.open = false; });
        var first = pill.querySelector('.filter-panel input:not([type=hidden]), .filter-panel select, .filter-panel a');
        if (first) first.focus();
      });
    });
    document.addEventListener('click', function (ev) {
      pills.forEach(function (pill) { if (pill.open && !pill.contains(ev.target)) pill.open = false; });
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Escape') return;
      pills.forEach(function (pill) {
        if (pill.open) { pill.open = false; pill.querySelector('summary').focus(); }
      });
    });
    filterForm.addEventListener('change', function (ev) {
      if (ev.target.hasAttribute && ev.target.hasAttribute('data-autosubmit')) {
        if (filterForm.requestSubmit) filterForm.requestSubmit(); else filterForm.submit();
      }
    });
    filterForm.addEventListener('submit', function () {
      filterForm.querySelectorAll('input, select').forEach(function (field) {
        if ((field.type === 'radio' || field.type === 'checkbox') ? !field.checked : field.value === '') field.disabled = true;
      });
    });
  }

  var offerRefresh = document.getElementById('offer-refresh');
  if (offerRefresh) {
    offerRefresh.addEventListener('click', function (ev) {
      ev.preventDefault();
      window.location.hash = 'offers';
      window.location.reload();
    });
  }

  // Size pickers: "Other…" reveals a text box, and in forms with a category, only the
  // size lists that fit that category are offered (e.g. footwear sizes for Shoes).
  document.querySelectorAll('[data-size-picker]').forEach(function (picker) {
    var select = picker.querySelector('[data-size-select]');
    var other = picker.querySelector('.size-other');
    if (!select || !other) return;
    var syncOther = function () {
      other.hidden = select.value !== '__other';
      if (!other.hidden && document.activeElement === select) other.focus();
    };
    select.addEventListener('change', syncOther);
    syncOther();
  });
  document.querySelectorAll('form[data-size-types]').forEach(function (form) {
    var map = {};
    try { map = JSON.parse(form.getAttribute('data-size-types') || '{}'); } catch (e) {}
    var categorySelect = form.querySelector('select[name="category"]');
    if (!categorySelect) return;
    var syncSizes = function () {
      var cat = (categorySelect.value || '').split('/')[0];
      var types = map[cat] || [];
      form.querySelectorAll('[data-size-select] optgroup').forEach(function (group) {
        var show = types.indexOf(group.getAttribute('data-size-type')) !== -1;
        group.hidden = !show;
        group.disabled = !show;
      });
      form.querySelectorAll('[data-size-select]').forEach(function (select) {
        var chosen = select.options[select.selectedIndex];
        if (chosen && chosen.parentNode && chosen.parentNode.disabled) select.value = '';
      });
    };
    categorySelect.addEventListener('change', syncSizes);
    syncSizes();
  });

  // Favourite hearts: toggle instantly without reloading. Every heart or button for the
  // same listing on the page updates together. Falls back to a normal form submit.
  var setFavourite = function (listingId, on) {
    document.querySelectorAll('[data-favourite-listing="' + listingId + '"]').forEach(function (btn) {
      // Keep the favourite count in step (only when the state actually changes).
      var count = btn.querySelector('.heart-count');
      if (count && btn.classList.contains('is-on') !== on) {
        var n = (parseInt(count.textContent, 10) || 0) + (on ? 1 : -1);
        count.textContent = n > 0 ? String(n) : '';
      }
      btn.classList.toggle('is-on', on);
      btn.value = on ? 'remove_listing' : 'save_listing';
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      if (btn.hasAttribute('data-label-on')) {
        btn.textContent = btn.getAttribute(on ? 'data-label-on' : 'data-label-off');
      } else {
        btn.setAttribute('aria-label', on ? 'Remove from favourites' : 'Add to favourites');
        btn.title = on ? 'Remove from favourites' : 'Favourite';
      }
    });
  };
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form.classList || !form.classList.contains('heart-form') || !window.fetch || !window.FormData) return;
    var btn = ev.submitter || form.querySelector('[data-favourite-listing]');
    if (!btn || !btn.hasAttribute('data-favourite-listing')) return;
    ev.preventDefault();
    var listingId = btn.getAttribute('data-favourite-listing');
    var wantOn = btn.value === 'save_listing';
    var data = new FormData(form);
    data.set('action', btn.value);
    data.set('ajax', '1');
    setFavourite(listingId, wantOn); // show it straight away
    btn.disabled = true;
    fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (res) { return res.json(); })
      .then(function (json) {
        btn.disabled = false;
        if (json && json.ok) {
          setFavourite(listingId, !!json.favourite);
          if (!json.favourite) {
            var savedGrid = form.closest('.saved-items-grid');
            var card = form.closest('.card-wrap');
            if (savedGrid && card) {
              card.remove();
              if (!savedGrid.querySelector('.card-wrap')) {
                savedGrid.hidden = true;
                var emptySaved = document.getElementById('saved-favourites-empty');
                if (emptySaved) emptySaved.hidden = false;
              }
            }
          }
        } else {
          setFavourite(listingId, !wantOn);
          if (json && json.error) btn.title = json.error;
        }
      })
      .catch(function () {
        // Not JSON (e.g. the session ended): do it the ordinary way instead.
        btn.disabled = false;
        setFavourite(listingId, !wantOn);
        var hidden = document.createElement('input');
        hidden.type = 'hidden'; hidden.name = 'action'; hidden.value = btn.value === 'save_listing' ? 'save_listing' : 'remove_listing';
        form.appendChild(hidden);
        form.submit();
      });
  });

  // Listing form: close the "View drafts" menu when clicking elsewhere or pressing Esc.
  var draftsMenu = document.querySelector('.drafts-menu');
  if (draftsMenu) {
    document.addEventListener('click', function (ev) {
      if (draftsMenu.open && !draftsMenu.contains(ev.target)) draftsMenu.open = false;
    });
    draftsMenu.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && draftsMenu.open) {
        ev.stopPropagation(); // closing the menu doesn't count towards the double-Esc quick exit
        draftsMenu.open = false;
        draftsMenu.querySelector('summary').focus();
      }
    });
  }

  // Notes that apply to some categories only (the lift rules on the wanted form).
  document.querySelectorAll('[data-show-for-category]').forEach(function (note) {
    var select = note.closest('form') && note.closest('form').querySelector('select[name="category"]');
    if (!select) return;
    var values = note.getAttribute('data-show-for-category').split(',');
    var sync = function () { note.hidden = values.indexOf(select.value) === -1; };
    select.addEventListener('change', sync);
    sync();
  });

  // Listing form: only show the "meet around" box when the option is ticked.
  var showArea = document.getElementById('show_area');
  var areaField = document.getElementById('area-field');
  if (showArea && areaField) {
    var syncArea = function () { areaField.hidden = !showArea.checked; };
    showArea.addEventListener('change', syncArea);
    syncArea();
  }

  // Admin tables: label each cell with its column heading, so on phones (where rows
  // become stacked cards) every value still says what it is.
  document.querySelectorAll('.admin-page .list-table').forEach(function (table) {
    var headings = Array.prototype.map.call(table.querySelectorAll('thead th'), function (th) {
      return th.textContent.trim();
    });
    table.querySelectorAll('tbody tr').forEach(function (row) {
      Array.prototype.forEach.call(row.children, function (cell, i) {
        if (!cell.hasAttribute('colspan') && headings[i] !== undefined) cell.setAttribute('data-label', headings[i]);
      });
    });
  });

  // Confirmation for destructive forms.
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      if (!window.confirm(form.getAttribute('data-confirm'))) ev.preventDefault();
    });
  });
  // ...and for single destructive buttons in a form that does other things too.
  document.addEventListener('submit', function (ev) {
    var btn = ev.submitter;
    if (btn && btn.hasAttribute('data-confirm') && !window.confirm(btn.getAttribute('data-confirm'))) ev.preventDefault();
  });

  // My Listings: tick several listings, then mark them sold, renew or delete them together.
  var bulkForm = document.getElementById('bulk-form');
  if (bulkForm) {
    var bulkItems = Array.prototype.slice.call(document.querySelectorAll('input[data-bulk-item]'));
    var bulkAll = document.getElementById('bulk-select-all');
    var bulkCount = document.getElementById('bulk-count');
    var bulkButtons = bulkForm.querySelectorAll('.bulk-buttons button');
    var bulkUpdate = function () {
      var n = bulkItems.filter(function (box) { return box.checked; }).length;
      bulkCount.textContent = n ? n + (n === 1 ? ' listing' : ' listings') + ' selected' : 'Tick listings below to change several at once.';
      bulkForm.classList.toggle('has-selection', n > 0);
      Array.prototype.forEach.call(bulkButtons, function (b) { b.disabled = n === 0; });
      bulkAll.checked = n > 0 && n === bulkItems.length;
      bulkAll.indeterminate = n > 0 && n < bulkItems.length;
      bulkItems.forEach(function (box) {
        var card = box.closest('.my-listing-card');
        if (card) card.classList.toggle('is-selected', box.checked);
      });
    };
    bulkAll.closest('label').hidden = false;
    bulkAll.addEventListener('change', function () {
      bulkItems.forEach(function (box) { box.checked = bulkAll.checked; });
      bulkUpdate();
    });
    bulkItems.forEach(function (box) { box.addEventListener('change', bulkUpdate); });
    bulkUpdate();
  }

  // Admin events form: show only the schedule fields that apply.
  var meetupForm = document.getElementById('meetup-form');
  if (meetupForm) {
    var syncSchedule = function () {
      var picked = meetupForm.querySelector('input[name="kind"]:checked');
      var isEvent = !picked || picked.value === 'event';
      var rule = document.getElementById('m-repeat-rule').value;
      document.getElementById('meetup-schedule').hidden = !isEvent;
      document.getElementById('schedule-once').hidden = rule !== 'none';
      document.getElementById('schedule-repeat').hidden = rule === 'none';
      document.getElementById('m-week-field').hidden = rule !== 'monthly';
    };
    meetupForm.addEventListener('change', syncSchedule);
    syncSchedule();
  }

  // Listing page gallery: clicking a thumbnail shows it as the main photo.
  var main = document.getElementById('gallery-main');
  if (main) {
    document.querySelectorAll('.gallery .thumbs .thumb').forEach(function (thumb) {
      thumb.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopPropagation(); // swap the main photo rather than opening the viewer
        // The medium copy (and full size for sharp screens); the viewer still opens the full photo.
        if (thumb.getAttribute('data-srcset')) main.srcset = thumb.getAttribute('data-srcset');
        else main.removeAttribute('srcset');
        main.src = thumb.getAttribute('data-medium') || thumb.href;
        main.alt = thumb.getAttribute('data-alt');
        document.getElementById('gallery-link').href = thumb.href;
        document.querySelectorAll('.gallery .thumbs .thumb').forEach(function (t) { t.classList.remove('is-current'); });
        thumb.classList.add('is-current');
      });
    });
  }

  // Photo viewer (lightbox). Opens from links marked data-lightbox="group" (every
  // link in a group becomes one set to step through) and from any image in the
  // page content that isn't already inside a link or button. Without JavaScript
  // the links still open the photo itself.
  var lightbox = null;
  var lbItems = [];
  var lbIndex = 0;
  var lbOpener = null;

  var zoomableImage = function (img) {
    return img.tagName === 'IMG' && img.closest('#main') && !img.closest('a, button, label, dialog, [data-no-lightbox]');
  };

  var showLightboxItem = function (i) {
    lbIndex = (i + lbItems.length) % lbItems.length;
    var item = lbItems[lbIndex];
    var img = lightbox.querySelector('.lightbox-img');
    img.src = item.src;
    img.alt = item.alt;
    lightbox.querySelector('.lightbox-caption').textContent = item.alt;
    lightbox.querySelector('.lightbox-caption').hidden = item.alt === '';
    var many = lbItems.length > 1;
    lightbox.querySelector('.lightbox-prev').hidden = !many;
    lightbox.querySelector('.lightbox-next').hidden = !many;
    lightbox.querySelector('.lightbox-count').textContent = many ? 'Photo ' + (lbIndex + 1) + ' of ' + lbItems.length : '';
  };

  var buildLightbox = function () {
    lightbox = document.createElement('dialog');
    lightbox.className = 'lightbox';
    lightbox.setAttribute('aria-label', 'Photo viewer');
    lightbox.innerHTML =
      '<figure class="lightbox-figure"><img class="lightbox-img" alt=""><figcaption class="lightbox-caption"></figcaption></figure>' +
      '<p class="lightbox-count" aria-live="polite"></p>' +
      '<button type="button" class="lightbox-button lightbox-prev" aria-label="Previous photo"><span aria-hidden="true">‹</span></button>' +
      '<button type="button" class="lightbox-button lightbox-next" aria-label="Next photo"><span aria-hidden="true">›</span></button>' +
      '<button type="button" class="lightbox-button lightbox-close" aria-label="Close photo viewer"><span aria-hidden="true">×</span></button>';
    document.body.appendChild(lightbox);
    lightbox.querySelector('.lightbox-close').addEventListener('click', function () { lightbox.close(); });
    lightbox.querySelector('.lightbox-prev').addEventListener('click', function () { showLightboxItem(lbIndex - 1); });
    lightbox.querySelector('.lightbox-next').addEventListener('click', function () { showLightboxItem(lbIndex + 1); });
    // Clicking the dark backdrop (anything that isn't the photo or a button) closes it.
    lightbox.addEventListener('click', function (ev) {
      if (ev.target === lightbox || ev.target.classList.contains('lightbox-figure')) lightbox.close();
    });
    lightbox.addEventListener('keydown', function (ev) {
      if (lbItems.length < 2) return;
      if (ev.key === 'ArrowLeft') { ev.preventDefault(); showLightboxItem(lbIndex - 1); }
      if (ev.key === 'ArrowRight') { ev.preventDefault(); showLightboxItem(lbIndex + 1); }
    });
    // Swipe left or right on touch screens.
    var touchX = null;
    lightbox.addEventListener('touchstart', function (ev) { touchX = ev.touches.length === 1 ? ev.touches[0].clientX : null; }, { passive: true });
    lightbox.addEventListener('touchend', function (ev) {
      if (touchX === null || lbItems.length < 2) return;
      var dx = ev.changedTouches[0].clientX - touchX;
      if (Math.abs(dx) > 50) showLightboxItem(lbIndex + (dx < 0 ? 1 : -1));
      touchX = null;
    });
    lightbox.addEventListener('close', function () {
      if (lightbox.open) return; // the close event arrives late; it was reopened in the meantime
      document.documentElement.classList.remove('lightbox-open');
      lightbox.querySelector('.lightbox-img').removeAttribute('src');
      if (lbOpener && document.contains(lbOpener)) lbOpener.focus();
    });
  };

  var openLightbox = function (items, index, opener) {
    if (!items.length) return;
    if (!lightbox) buildLightbox();
    if (typeof lightbox.showModal !== 'function') {
      window.location.href = items[index].src; // very old browsers: just open the photo
      return;
    }
    lbItems = items;
    lbOpener = opener;
    showLightboxItem(index);
    document.documentElement.classList.add('lightbox-open');
    lightbox.showModal();
    lightbox.querySelector('.lightbox-close').focus();
  };

  var openFromTrigger = function (el) {
    if (el.tagName === 'A') {
      var group = el.getAttribute('data-lightbox');
      // A photo can be linked twice (the main photo and its thumbnail). The last link
      // decides its place, so the set follows the thumbnail order.
      var links = Array.prototype.filter.call(document.querySelectorAll('a[data-lightbox]'), function (a) {
        return a.getAttribute('data-lightbox') === group;
      });
      var items = [];
      var seen = {};
      for (var i = links.length - 1; i >= 0; i--) {
        var a = links[i];
        if (a.href in seen) continue;
        var img = a.querySelector('img');
        seen[a.href] = true;
        items.unshift({ src: a.href, alt: a.getAttribute('data-alt') || (img ? img.alt : '') });
      }
      var start = 0;
      items.forEach(function (item, n) { if (item.src === el.href) start = n; });
      openLightbox(items, start, el);
    } else {
      openLightbox([{ src: el.currentSrc || el.src, alt: el.alt }], 0, el);
    }
  };

  document.addEventListener('click', function (ev) {
    if (ev.defaultPrevented || ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
    var link = ev.target.closest ? ev.target.closest('a[data-lightbox]') : null;
    if (link) {
      ev.preventDefault();
      openFromTrigger(link);
    } else if (zoomableImage(ev.target)) {
      openFromTrigger(ev.target);
    }
  });

  // Standalone images: show they can be enlarged and let keyboard users open them.
  document.querySelectorAll('#main img').forEach(function (img) {
    if (!zoomableImage(img)) return;
    img.classList.add('zoomable');
    img.tabIndex = 0;
    img.setAttribute('role', 'button');
    img.setAttribute('aria-label', 'Enlarge photo' + (img.alt ? ': ' + img.alt : ''));
    img.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') {
        ev.preventDefault();
        openFromTrigger(img);
      }
    });
  });
  document.querySelectorAll('a[data-lightbox]').forEach(function (a) {
    if (!(main && a.closest('.gallery .thumbs'))) a.classList.add('zoomable'); // listing thumbnails swap the main photo instead
  });

  // Listing form: warn before submitting more photos than allowed.
  var photoInput = document.getElementById('photos');
  if (photoInput) {
    photoInput.addEventListener('change', function () {
      var max = parseInt(photoInput.getAttribute('data-max'), 10);
      var n = photoInput.files.length;
      var note = document.getElementById('photos-note');
      if (n > max) {
        note.textContent = 'You\'ve picked ' + n + ' photos, but only ' + Math.max(max, 0) + ' more can be added. Remove some or pick fewer.';
        note.className = 'field-error';
      } else {
        note.textContent = n ? n + (n === 1 ? ' photo' : ' photos') + ' selected.' : '';
        note.className = 'hint';
      }
      buildNewPhotoAlts();
    });
  }

  // Listing form: the dashed photo area. Hide the plain file picker behind the
  // "Upload photos" button, and let photos be dropped onto the area.
  var photoDrop = document.getElementById('photo-drop');
  if (photoDrop && photoInput) {
    photoDrop.classList.add('is-enhanced');
    var dragDepth = 0;
    var hasFiles = function (ev) {
      var types = ev.dataTransfer && ev.dataTransfer.types;
      return !!types && Array.prototype.indexOf.call(types, 'Files') !== -1;
    };
    photoDrop.addEventListener('dragenter', function (ev) {
      if (!hasFiles(ev)) return;
      ev.preventDefault();
      dragDepth++;
      photoDrop.classList.add('is-dragging');
    });
    photoDrop.addEventListener('dragover', function (ev) {
      if (!hasFiles(ev)) return;
      ev.preventDefault();
      ev.dataTransfer.dropEffect = 'copy';
    });
    photoDrop.addEventListener('dragleave', function () {
      dragDepth = Math.max(0, dragDepth - 1);
      if (!dragDepth) photoDrop.classList.remove('is-dragging');
    });
    photoDrop.addEventListener('drop', function (ev) {
      if (!hasFiles(ev)) return;
      ev.preventDefault();
      dragDepth = 0;
      photoDrop.classList.remove('is-dragging');
      var accepted = (photoInput.getAttribute('accept') || '').split(',');
      var picked = Array.prototype.filter.call(ev.dataTransfer.files, function (file) {
        return accepted.indexOf(file.type) !== -1;
      });
      if (!picked.length || typeof DataTransfer === 'undefined') return;
      var list = new DataTransfer();
      picked.forEach(function (file) { list.items.add(file); });
      photoInput.files = list.files;
      photoInput.dispatchEvent(new Event('change', { bubbles: true }));
    });
  }

  // A "Describe this photo" box for each newly picked photo, with a small preview so
  // it's clear which is which. The boxes are sent in the same order as the files.
  function buildNewPhotoAlts() {
    var box = document.getElementById('new-photo-alts');
    if (!box || !photoInput) return;
    var previous = Array.prototype.map.call(box.querySelectorAll('input'), function (i) { return i.value; });
    box.textContent = '';
    var files = Array.prototype.slice.call(photoInput.files || []);
    box.hidden = files.length === 0;
    files.forEach(function (file, i) {
      var tile = document.createElement('div');
      tile.className = 'photo-tile';
      var img = document.createElement('img');
      img.alt = '';
      img.setAttribute('data-no-lightbox', '');
      if (window.FileReader && file.size < 15 * 1024 * 1024 && /^image\//.test(file.type)) {
        var reader = new FileReader();
        reader.onload = function () { img.src = reader.result; };
        reader.readAsDataURL(file);
      }
      var label = document.createElement('label');
      label.htmlFor = 'new-photo-alt-' + i;
      label.className = 'photo-alt-label';
      label.textContent = 'Describe new photo ' + (i + 1) + ' (' + file.name + ') ';
      var hint = document.createElement('span');
      hint.className = 'hint';
      hint.textContent = 'optional';
      label.appendChild(hint);
      var input = document.createElement('input');
      input.id = 'new-photo-alt-' + i;
      input.name = 'new_photo_alt[]';
      input.maxLength = 250;
      input.placeholder = 'e.g. Front view, laid flat';
      input.value = previous[i] || '';
      tile.appendChild(img);
      tile.appendChild(label);
      tile.appendChild(input);
      tile.eeFile = file;
      box.appendChild(tile);
    });
    if (canReorderNew && files.length > 1) {
      Array.prototype.forEach.call(box.children, function (tile) {
        var position = document.createElement('p');
        position.className = 'photo-position';
        position.innerHTML = '<span class="photo-position-text"></span>';
        var move = document.createElement('div');
        move.className = 'photo-move';
        [['up', '\u2191', 'earlier'], ['down', '\u2193', 'later']].forEach(function (m) {
          var b = document.createElement('button');
          b.type = 'button';
          b.className = 'button small ghost';
          b.setAttribute('data-move-new', m[0]);
          b.textContent = m[1];
          b.setAttribute('data-word', m[2]);
          move.appendChild(b);
        });
        tile.insertBefore(move, tile.querySelector('label'));
        tile.insertBefore(position, move);
        addDragHandle(tile);
      });
    }
    renumberNewPhotos();
  }
  var canReorderNew = (function () {
    try { return !!new DataTransfer().items; } catch (e) { return false; }
  })();
  // Labels and ids follow the order on screen, and the picker's files are put in the same order,
  // so each description still goes with its photo and the first is the cover on a new listing.
  function renumberNewPhotos() {
    var box = document.getElementById('new-photo-alts');
    if (!box) return;
    var tiles = box.querySelectorAll('.photo-tile');
    var isCover = !document.getElementById('photo-manager');
    Array.prototype.forEach.call(tiles, function (tile, i) {
      var n = i + 1;
      var text = tile.querySelector('.photo-position-text');
      if (text) text.textContent = 'New photo ' + n + (isCover && i === 0 ? ' (cover)' : '');
      tile.querySelectorAll('[data-move-new]').forEach(function (b) {
        var up = b.getAttribute('data-move-new') === 'up';
        b.disabled = up ? i === 0 : i === tiles.length - 1;
        b.setAttribute('aria-label', 'Move new photo ' + n + ' ' + b.getAttribute('data-word'));
      });
      var label = tile.querySelector('label');
      var input = tile.querySelector('input');
      if (label && input && tile.eeFile) {
        input.id = 'new-photo-alt-' + i;
        label.htmlFor = input.id;
        label.firstChild.textContent = 'Describe new photo ' + n + ' (' + tile.eeFile.name + ') ';
      }
    });
  }
  function syncNewPhotoFiles(movedTile) {
    var box = document.getElementById('new-photo-alts');
    if (!box || !photoInput || !canReorderNew) return;
    var list = new DataTransfer();
    box.querySelectorAll('.photo-tile').forEach(function (tile) { if (tile.eeFile) list.items.add(tile.eeFile); });
    photoInput.files = list.files;
    renumberNewPhotos();
    var tiles = Array.prototype.slice.call(box.querySelectorAll('.photo-tile'));
    var note = document.getElementById('photos-note');
    var position = tiles.indexOf(movedTile) + 1;
    if (note) note.textContent = 'Moved to position ' + position + ' of the new photos'
      + (position === 1 && !document.getElementById('photo-manager') ? ', the cover photo.' : '.');
  }
  var newPhotoBox = document.getElementById('new-photo-alts');
  if (newPhotoBox && canReorderNew) {
    makeSortable(newPhotoBox, syncNewPhotoFiles);
    newPhotoBox.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-move-new]');
      if (!btn) return;
      var tile = btn.closest('.photo-tile');
      if (btn.getAttribute('data-move-new') === 'up' && tile.previousElementSibling) {
        newPhotoBox.insertBefore(tile, tile.previousElementSibling);
      } else if (btn.getAttribute('data-move-new') === 'down' && tile.nextElementSibling) {
        newPhotoBox.insertBefore(tile.nextElementSibling, tile);
      } else {
        return;
      }
      syncNewPhotoFiles(tile);
      (btn.disabled ? tile.querySelector('[data-move-new]:not([disabled])') : btn).focus();
    });
  }

  // Drafts: forms marked data-draft="key" keep a copy of what's typed in this browser's
  // storage, so a dropped connection or a closed tab doesn't lose a long listing. Photos
  // can't be kept. The key includes the member's id, so other accounts on a shared device
  // never see it; drafts are removed after publishing (the server asks via a
  // <meta name="clear-drafts">), on logging out, and after 14 days.
  var DRAFT_PREFIX = 'ee-draft:';
  var DRAFT_DAYS = 14;
  var storage = null;
  try {
    storage = window.localStorage;
    storage.getItem('x');
  } catch (e) {
    storage = null;
  }
  var clearAllDrafts = function () {
    if (!storage) return;
    try {
      for (var i = storage.length - 1; i >= 0; i--) {
        var k = storage.key(i);
        if (k && k.indexOf(DRAFT_PREFIX) === 0) storage.removeItem(k);
      }
    } catch (e) { /* storage unavailable */ }
  };
  if (storage) {
    var clearMeta = document.querySelector('meta[name="clear-drafts"]');
    if (clearMeta) {
      clearMeta.getAttribute('content').split(' ').forEach(function (key) {
        if (key) { try { storage.removeItem(DRAFT_PREFIX + key); } catch (e) { /* ignore */ } }
      });
    }
    // Forget old drafts.
    try {
      for (var d = storage.length - 1; d >= 0; d--) {
        var dk = storage.key(d);
        if (!dk || dk.indexOf(DRAFT_PREFIX) !== 0) continue;
        var saved = JSON.parse(storage.getItem(dk) || '{}');
        if (!saved.at || Date.now() - saved.at > DRAFT_DAYS * 86400000) storage.removeItem(dk);
      }
    } catch (e) { /* ignore */ }
    document.querySelectorAll('form[action="logout"]').forEach(function (f) {
      f.addEventListener('submit', clearAllDrafts);
    });
  }
  document.querySelectorAll('form[data-draft]').forEach(function (draftForm) {
    if (!storage) return;
    var key = DRAFT_PREFIX + draftForm.getAttribute('data-draft');
    var skip = function (el) {
      return !el.name || el.disabled || el.name === 'csrf' || el.name === 'new_photo_alt[]' || el.name === 'message_photo_alt[]'
        || ['file', 'password', 'hidden', 'submit', 'button'].indexOf(el.type) !== -1;
    };
    var collect = function () {
      var fields = {};
      Array.prototype.forEach.call(draftForm.elements, function (el) {
        if (skip(el)) return;
        if (el.type === 'checkbox') {
          fields[el.name] = fields[el.name] || [];
          if (el.checked) fields[el.name].push(el.value);
        } else if (el.type === 'radio') {
          if (el.checked) fields[el.name] = el.value;
        } else if (el.tagName === 'SELECT' && el.multiple) {
          fields[el.name] = Array.prototype.filter.call(el.options, function (o) { return o.selected; }).map(function (o) { return o.value; });
        } else {
          fields[el.name] = el.value;
        }
      });
      return fields;
    };
    // What the page looked like once its own scripts had set it up (they run after this),
    // so opening a form and leaving without typing doesn't count as a draft.
    var initial = null;
    setTimeout(function () { if (initial === null) initial = JSON.stringify(collect()); }, 0);
    var timer = null;
    var save = function () {
      clearTimeout(timer);
      if (initial === null) return;
      var fields = collect();
      var json = JSON.stringify(fields);
      try {
        if (json === initial) {
          storage.removeItem(key); // nothing changed from the page as loaded
        } else {
          storage.setItem(key, JSON.stringify({ at: Date.now(), fields: fields }));
        }
      } catch (e) { /* storage full or blocked */ }
    };
    var later = function () { clearTimeout(timer); timer = setTimeout(save, 600); };
    draftForm.addEventListener('input', later);
    draftForm.addEventListener('change', later);
    window.addEventListener('pagehide', save);

    if (!draftForm.hasAttribute('data-draft-restore')) return; // the server re-showed the form with its own values
    var draft = null;
    try { draft = JSON.parse(storage.getItem(key) || 'null'); } catch (e) { draft = null; }
    if (!draft || !draft.fields) return;
    Object.keys(draft.fields).forEach(function (name) {
      var value = draft.fields[name];
      Array.prototype.forEach.call(draftForm.elements, function (el) {
        if (el.name !== name || skip(el)) return;
        if (el.type === 'checkbox') {
          el.checked = Array.isArray(value) && value.indexOf(el.value) !== -1;
        } else if (el.type === 'radio') {
          el.checked = el.value === value;
        } else if (el.tagName === 'SELECT' && el.multiple) {
          Array.prototype.forEach.call(el.options, function (o) { o.selected = Array.isArray(value) && value.indexOf(o.value) !== -1; });
        } else if (typeof value === 'string') {
          el.value = value;
        }
      });
    });
    // Let the form's own scripts catch up (category rules, size lists, charity box...).
    Array.prototype.forEach.call(draftForm.querySelectorAll('select, input[type="radio"]:checked, input[type="checkbox"]'), function (el) {
      el.dispatchEvent(new Event('change', { bubbles: true }));
    });
    var notice = document.createElement('div');
    notice.className = 'flash flash-info draft-notice';
    notice.setAttribute('role', 'status');
    var when = new Date(draft.at);
    notice.appendChild(document.createTextNode('We\'ve brought back what you were typing on '
      + when.toLocaleDateString() + ' at ' + when.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
      + '. Photos aren\'t kept, so add them again. '));
    var discard = document.createElement('button');
    discard.type = 'button';
    discard.className = 'button small ghost';
    discard.textContent = 'Start again';
    discard.addEventListener('click', function () {
      try { storage.removeItem(key); } catch (e) { /* ignore */ }
      window.location.reload();
    });
    notice.appendChild(discard);
    draftForm.parentNode.insertBefore(notice, draftForm);
    initial = ''; // the restored copy counts as changed, so it keeps being saved
  });

  // Announcements: dismiss without reloading (the server remembers it in a cookie, so the
  // plain form still works without JavaScript).
  document.querySelectorAll('form.announcement-dismiss').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
      var id = f.querySelector('input[name="id"]').value;
      var match = document.cookie.match(/(?:^|;\s*)dismissed_notices=([^;]*)/);
      var ids = match ? decodeURIComponent(match[1]).split('.').filter(Boolean) : [];
      if (ids.indexOf(id) === -1) ids.unshift(id);
      var secure = window.location.protocol === 'https:' ? '; Secure' : '';
      document.cookie = 'dismissed_notices=' + ids.slice(0, 20).join('.') + '; path=/; max-age=31536000; SameSite=Lax' + secure;
      ev.preventDefault();
      var box = f.closest('.announcement');
      if (box) box.remove();
      var main = document.getElementById('main');
      if (main) main.focus();
    });
  });

  // Browser and installed-mobile-app push notifications.
  var pushBox = document.getElementById('push-settings');
  if (pushBox) {
    var pushStatus = document.getElementById('push-status');
    var pushEnable = document.getElementById('push-enable');
    var pushDisable = document.getElementById('push-disable');
    var pushCsrf = pushBox.getAttribute('data-csrf');
    var publicKey = pushBox.getAttribute('data-public-key');
    var pushCanDeliver = pushBox.getAttribute('data-can-deliver') === '1' && !!publicKey;
    var iosDevice = /iphone|ipad|ipod/i.test(navigator.userAgent);
    var installed = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
      || navigator.standalone === true;
    var setPushStatus = function (message) {
      pushStatus.textContent = message;
    };
    var androidDevice = /android/i.test(navigator.userAgent);
    var braveBrowser = !!navigator.brave;
    var firefoxBrowser = /firefox|fxios/i.test(navigator.userAgent);
    // Turns the browser's own error into what to do about it. "Registration failed - push service
    // error" (an AbortError) means the browser couldn't reach its push service: Brave has it off by
    // default, and Chrome-based browsers can't use it without Google Play services (on some Android
    // phones) or Google's keys (some Chromium builds). Firefox uses Mozilla's own service instead.
    var pushErrorMessage = function (error) {
      var name = error && error.name;
      if (name === 'NotAllowedError') {
        return 'Notifications are blocked for this site. Allow them in your browser\'s site settings, then try again.';
      }
      if (name === 'AbortError' || /push service/i.test((error && error.message) || '')) {
        if (braveBrowser) {
          return 'Brave has push switched off. In Brave, go to Settings → Privacy and security, turn on “Use Google services for push messaging”, restart Brave, then try again.';
        }
        if (androidDevice && !firefoxBrowser) {
          return 'This browser couldn\'t reach its push service. On Android, push in Chrome, Samsung Internet, Edge and Opera needs Google Play services. If your phone doesn\'t have them, or this keeps happening, use Firefox for Android instead.';
        }
        return 'This browser couldn\'t reach its push service. Check you\'re online and try again. Some browsers (such as Chromium builds without Google services) can\'t use push at all; Firefox, Chrome or Edge will work.';
      }
      if (name === 'InvalidStateError') {
        return 'This browser has an old push subscription. Use “Turn off push on this device” (or clear this site\'s data), then enable it again.';
      }
      return (error && error.message) || 'Could not enable push notifications. Please try again.';
    };
    var postPush = function (action, subscription) {
      var fields = new URLSearchParams({ action: action, csrf: pushCsrf });
      if (subscription) fields.set('subscription', JSON.stringify(subscription));
      if (action === 'unsubscribe' && subscription) fields.set('endpoint', subscription.endpoint);
      return fetch('push-subscription', {
        method: 'POST',
        body: fields,
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
        cache: 'no-store'
      }).then(function (response) {
        return response.json().catch(function () { return {}; }).then(function (data) {
          if (!response.ok || data.error) throw new Error(data.error || 'Could not update push notifications.');
          return data;
        });
      });
    };
    if (iosDevice && !installed) {
      pushEnable.hidden = true;
      setPushStatus('On iPhone or iPad, add this site to your Home Screen, open it there, then enable push.');
    } else if (!window.isSecureContext || !('serviceWorker' in navigator)
      || !('PushManager' in window) || !('Notification' in window)) {
      pushEnable.hidden = true;
      setPushStatus('This browser does not support push notifications here. Try a current browser over HTTPS.');
    } else {
      var pushRegistration = null;
      // The worker lives in js/ but is registered for the whole site (the server sends
      // Service-Worker-Allowed). It only handles push, so if that header is missing the
      // folder's own scope works too.
      var registerWorker = function () {
        return navigator.serviceWorker.register('js/service-worker.js', { scope: './' }).catch(function () {
          return navigator.serviceWorker.register('js/service-worker.js');
        });
      };
      registerWorker().then(function (registration) {
        pushRegistration = registration;
        return registration.pushManager.getSubscription();
      }).then(function (subscription) {
        if (subscription) {
          return postPush('subscribe', subscription.toJSON()).then(function () {
            pushEnable.hidden = true;
            pushDisable.hidden = false;
            setPushStatus(pushCanDeliver ? 'Push is enabled on this device.' : 'This device is subscribed, but push delivery is unavailable. Contact the site administrator or turn it off.');
          }).catch(function () {
            setPushStatus('A browser subscription exists but could not be synced. Use Enable push to retry.');
          });
        } else if (Notification.permission === 'denied') {
          setPushStatus('Push permission is blocked in this browser. Change its notification settings to enable it.');
        }
      }).catch(function () {
        setPushStatus('Could not set up push notifications. Please try again later.');
      });
      pushEnable.addEventListener('click', function () {
        pushEnable.disabled = true;
        setPushStatus('Setting up push notifications…');
        var permission = Notification.permission === 'granted'
          ? Promise.resolve('granted') : Notification.requestPermission();
        permission.then(function (result) {
          if (result !== 'granted') throw new Error('Allow notifications in your browser to enable push.');
          return registerWorker();
        }).then(function (registration) {
          pushRegistration = registration;
          return registration.pushManager.getSubscription().then(function (subscription) {
            return subscription || registration.pushManager.subscribe({
              userVisibleOnly: true,
              applicationServerKey: b64urlToBuf(publicKey)
            });
          });
        }).then(function (subscription) {
          return postPush('subscribe', subscription.toJSON()).then(function () {
            pushEnable.hidden = true;
            pushDisable.hidden = false;
            setPushStatus('Push is enabled on this device.');
          });
        }).catch(function (error) {
          setPushStatus(pushErrorMessage(error));
        }).then(function () {
          pushEnable.disabled = false;
        });
      });
      pushDisable.addEventListener('click', function () {
        pushDisable.disabled = true;
        setPushStatus('Turning off push on this device…');
        var getRegistration = pushRegistration
          ? Promise.resolve(pushRegistration) : navigator.serviceWorker.ready;
        getRegistration.then(function (registration) {
          return registration.pushManager.getSubscription().then(function (subscription) {
            if (!subscription) return null;
            return postPush('unsubscribe', subscription.toJSON()).then(function () {
              return subscription.unsubscribe();
            });
          });
        }).then(function () {
          pushDisable.hidden = true;
          pushEnable.hidden = false;
          setPushStatus('Push is turned off on this device.');
        }).catch(function (error) {
          setPushStatus(error.message || 'Could not turn off push notifications. Please try again.');
        }).then(function () {
          pushDisable.disabled = false;
        });
      });
    }
  }

  // Notifications dropdown: the bell opens the latest notifications (loaded when opened,
  // so ordinary pages don't do the work). Each one opens through the same form as the
  // Notifications page, which marks it read. Without JavaScript the bell is a link to that page.
  var notifyToggle = document.getElementById('notify-toggle');
  var notifyPanel = document.getElementById('notify-panel');
  if (notifyToggle && notifyPanel) {
    var notifyList = document.getElementById('notify-list');
    var notifyBadge = document.getElementById('notify-badge');
    var notifyMarkAll = document.getElementById('notify-mark-all');
    var notifyCsrf = notifyPanel.getAttribute('data-csrf');
    var notifyMessage = function (text, withLink) {
      notifyList.textContent = '';
      var p = document.createElement('p');
      p.className = 'hint notify-empty';
      p.textContent = text;
      if (withLink) {
        var a = document.createElement('a');
        a.href = 'notifications';
        a.textContent = 'Open the notifications page';
        p.appendChild(document.createTextNode(' '));
        p.appendChild(a);
      }
      notifyList.appendChild(p);
    };
    var setUnread = function (count) {
      notifyBadge.textContent = String(count);
      notifyBadge.hidden = count <= 0;
      notifyMarkAll.hidden = count <= 0;
      notifyToggle.setAttribute('aria-label', 'Notifications' + (count > 0 ? ' (' + count + ' unread)' : ''));
      if (!fromTabCount) document.dispatchEvent(new CustomEvent('ee-unread', { detail: { notifications: count } }));
    };
    var fromTabCount = false;
    document.addEventListener('ee-unread-poll', function (ev) {
      fromTabCount = true;
      setUnread(ev.detail.notifications);
      fromTabCount = false;
    });
    var hiddenInput = function (form, name, value) {
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = name;
      input.value = value;
      form.appendChild(input);
    };
    var renderNotifications = function (items) {
      if (!items.length) {
        notifyMessage('No notifications yet. Messages, listing updates and account news will appear here.', false);
        return;
      }
      notifyList.textContent = '';
      var list = document.createElement('ol');
      list.className = 'notify-items';
      items.forEach(function (item) {
        var li = document.createElement('li');
        li.className = 'notify-item' + (item.unread ? ' is-unread' : '');
        var form = document.createElement('form');
        form.method = 'post';
        form.action = 'notifications';
        hiddenInput(form, 'csrf', notifyCsrf);
        hiddenInput(form, 'action', 'open');
        hiddenInput(form, 'id', String(item.id));
        var button = document.createElement('button');
        button.type = 'submit';
        button.className = 'notify-open';
        var title = document.createElement('strong');
        title.textContent = item.title;
        button.appendChild(title);
        if (item.unread) {
          var marker = document.createElement('span');
          marker.className = 'notify-dot';
          marker.setAttribute('aria-hidden', 'true');
          button.appendChild(marker);
          var srNew = document.createElement('span');
          srNew.className = 'sr-only';
          srNew.textContent = ' (new)';
          title.appendChild(srNew);
        }
        var body = document.createElement('span');
        body.className = 'notify-body';
        body.textContent = item.body;
        var time = document.createElement('span');
        time.className = 'meta';
        time.textContent = item.time;
        button.appendChild(body);
        button.appendChild(time);
        form.appendChild(button);
        li.appendChild(form);
        list.appendChild(li);
      });
      notifyList.appendChild(list);
    };
    var loadNotifications = function () {
      notifyMessage('Loading…', false);
      fetch('notifications?format=json', {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
        cache: 'no-store'
      }).then(function (response) {
        if (!response.ok) throw new Error('failed');
        return response.json();
      }).then(function (data) {
        setUnread(data.unread || 0);
        renderNotifications(data.notifications || []);
      }).catch(function () {
        notifyMessage('Couldn\'t load your notifications just now.', true);
      });
    };
    var openNotify = function () {
      notifyPanel.hidden = false;
      notifyToggle.setAttribute('aria-expanded', 'true');
      notifyPanel.setAttribute('tabindex', '-1');
      notifyPanel.focus();
      loadNotifications();
    };
    var closeNotify = function (returnFocus) {
      if (notifyPanel.hidden) return;
      notifyPanel.hidden = true;
      notifyToggle.setAttribute('aria-expanded', 'false');
      if (returnFocus) notifyToggle.focus();
    };
    notifyToggle.addEventListener('click', function (ev) {
      if (ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.button === 1) return; // opening the page in a new tab
      ev.preventDefault();
      if (notifyPanel.hidden) openNotify(); else closeNotify(true);
    });
    document.addEventListener('click', function (ev) {
      if (!notifyPanel.hidden && !notifyPanel.contains(ev.target) && !notifyToggle.contains(ev.target)) closeNotify(false);
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !notifyPanel.hidden) closeNotify(true);
    });
    // Leaving the dropdown with Tab closes it, so it never hides what comes next.
    notifyPanel.addEventListener('focusout', function (ev) {
      if (ev.relatedTarget && !notifyPanel.contains(ev.relatedTarget) && ev.relatedTarget !== notifyToggle) closeNotify(false);
    });
    notifyMarkAll.addEventListener('click', function () {
      notifyMarkAll.disabled = true;
      fetch('notifications', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
        body: new URLSearchParams({ csrf: notifyCsrf, action: 'mark_all_read', ajax: '1' }),
        cache: 'no-store'
      }).then(function (response) {
        return response.json().then(function (data) {
          if (!response.ok || data.error) throw new Error(data.error || 'failed');
          return data;
        });
      }).then(function () {
        setUnread(0);
        notifyList.querySelectorAll('.notify-item.is-unread').forEach(function (li) {
          li.classList.remove('is-unread');
          li.querySelectorAll('.notify-dot, .sr-only').forEach(function (el) { el.remove(); });
        });
        notifyPanel.focus();
      }).catch(function (error) {
        notifyMessage(error.message && error.message !== 'failed' ? error.message : 'Couldn\'t mark them as read. Please try again.', true);
      }).then(function () {
        notifyMarkAll.disabled = false;
      });
    });
  }

  // Things a member can fold away and have remembered on their account (data-preference = the
  // setting's name in preference.php), such as the quick replies: same on every device.
  document.querySelectorAll('details[data-preference]').forEach(function (box) {
    box.addEventListener('toggle', function () {
      var tokenInput = document.querySelector('input[name="csrf"]');
      if (!tokenInput || !window.fetch) return;
      fetch('preference', {
        method: 'POST',
        headers: { 'Accept': 'application/json' },
        body: new URLSearchParams({ csrf: tokenInput.value, name: box.getAttribute('data-preference'), value: box.open ? '0' : '1' }),
        credentials: 'same-origin'
      }).catch(function () { /* offline: it just isn't remembered this time */ });
    });
  });

  // Quick replies: with JavaScript, a tap puts the text in the message box to check (and
  // edit, e.g. the day) before sending. Without it, the button sends the text straight away.
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest ? ev.target.closest('.quick-reply') : null;
    if (!btn) return;
    var box = btn.form && btn.form.querySelector('textarea[name="body"]');
    if (!box) return;
    ev.preventDefault();
    var text = btn.getAttribute('data-text') || btn.textContent;
    box.value = box.value.trim() === '' ? text : box.value.replace(/\s+$/, '') + '\n' + text;
    box.focus();
    box.setSelectionRange(box.value.length, box.value.length);
    box.dispatchEvent(new Event('input', { bubbles: true }));
  });

  // Photo order on the edit form: the arrows move a photo straight away (saved with the
  // listing). Without JavaScript they submit the form, which saves with that photo moved.
  var photoManager = document.getElementById('photo-manager');
  if (photoManager) {
    var orderStatus = document.getElementById('photo-order-status');
    var renumber = function () {
      var tiles = photoManager.querySelectorAll('.photo-tile');
      Array.prototype.forEach.call(tiles, function (tile, i) {
        var text = tile.querySelector('.photo-position-text');
        if (text) text.textContent = 'Photo ' + (i + 1) + (i === 0 ? ' (cover)' : '');
        var up = tile.querySelector('[data-move="up"]');
        var down = tile.querySelector('[data-move="down"]');
        if (up) { up.disabled = i === 0; up.setAttribute('aria-label', 'Move photo ' + (i + 1) + ' earlier'); }
        if (down) { down.disabled = i === tiles.length - 1; down.setAttribute('aria-label', 'Move photo ' + (i + 1) + ' later'); }
      });
    };
    photoManager.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-move]');
      if (!btn) return;
      ev.preventDefault();
      var tile = btn.closest('.photo-tile');
      var dir = btn.getAttribute('data-move');
      if (dir === 'up' && tile.previousElementSibling) {
        photoManager.insertBefore(tile, tile.previousElementSibling);
      } else if (dir === 'down' && tile.nextElementSibling) {
        photoManager.insertBefore(tile.nextElementSibling, tile);
      } else {
        return;
      }
      renumber();
      var position = Array.prototype.indexOf.call(photoManager.querySelectorAll('.photo-tile'), tile) + 1;
      if (orderStatus) orderStatus.textContent = 'Moved to position ' + position + (position === 1 ? ', the cover photo' : '') + '. Save to keep this order.';
      var focusTarget = btn.disabled ? tile.querySelector('[data-move]:not([disabled])') : btn;
      if (focusTarget) focusTarget.focus();
      draftNudge(btn.form);
    });
    // ...and photos can be dragged into place (by the handle, or by the photo with a mouse).
    photoManager.querySelectorAll('.photo-tile').forEach(function (tile) { addDragHandle(tile); });
    makeSortable(photoManager, function (tile) {
      renumber();
      var position = Array.prototype.indexOf.call(photoManager.querySelectorAll('.photo-tile'), tile) + 1;
      if (orderStatus) orderStatus.textContent = 'Moved to position ' + position + (position === 1 ? ', the cover photo' : '') + '. Save to keep this order.';
      draftNudge(photoManager.closest('form'));
    });
    var hint = document.getElementById('photos-heading');
    if (hint) hint.textContent = 'The first photo is the cover. Drag photos, or use the arrows, to change the order.';
  }

  // Dragging photo tiles into a new order, with a mouse, finger or pen. The handle is for
  // touch (it doesn't scroll the page); with a mouse the photo itself can be dragged too.
  // Keyboard and screen reader users have the arrow buttons, so the handle is hidden from them.
  function addDragHandle(tile) {
    var handle = document.createElement('span');
    handle.className = 'photo-drag';
    handle.setAttribute('aria-hidden', 'true');
    handle.title = 'Drag to move';
    handle.textContent = '\u2807\u2807 Drag';
    tile.insertBefore(handle, tile.firstChild);
    var img = tile.querySelector('img');
    if (img) img.draggable = false;
  }
  function makeSortable(container, onMoved) {
    var dragging = null;
    var pointerId = null;
    var startX = 0;
    var startY = 0;
    var started = false;
    var lastSwap = null;
    container.addEventListener('pointerdown', function (ev) {
      var grip = ev.target.closest('.photo-drag, img');
      if (!grip || ev.button !== 0 || (grip.tagName === 'IMG' && ev.pointerType !== 'mouse')) return;
      var tile = grip.closest('.photo-tile');
      if (!tile || tile.parentNode !== container) return;
      dragging = tile;
      pointerId = ev.pointerId;
      startX = ev.clientX;
      startY = ev.clientY;
      started = false;
      lastSwap = null;
      try { grip.setPointerCapture(pointerId); } catch (e) { /* older browsers */ }
      ev.preventDefault();
    });
    container.addEventListener('pointermove', function (ev) {
      if (!dragging || ev.pointerId !== pointerId) return;
      if (!started) {
        if (Math.abs(ev.clientX - startX) + Math.abs(ev.clientY - startY) < 6) return;
        started = true;
        dragging.classList.add('is-dragging');
        container.classList.add('is-sorting');
      }
      var over = document.elementFromPoint(ev.clientX, ev.clientY);
      var target = over && over.closest('.photo-tile');
      if (!target || target.parentNode !== container) return;
      if (target === dragging) { lastSwap = null; return; }
      if (target === lastSwap) return; // tiles of different heights: don't flick back and forth
      var tiles = Array.prototype.slice.call(container.children);
      container.insertBefore(dragging, tiles.indexOf(dragging) < tiles.indexOf(target) ? target.nextSibling : target);
      lastSwap = target;
    });
    var end = function (ev) {
      if (!dragging || ev.pointerId !== pointerId) return;
      var tile = dragging;
      dragging = null;
      tile.classList.remove('is-dragging');
      container.classList.remove('is-sorting');
      if (started) onMoved(tile);
    };
    container.addEventListener('pointerup', end);
    container.addEventListener('pointercancel', end);
  }
  function draftNudge(f) { if (f) f.dispatchEvent(new Event('change', { bubbles: true })); }

  // Event flyers: a print button (the browser's own Print works too).
  var printFlyer = document.getElementById('print-flyer');
  if (printFlyer) {
    printFlyer.hidden = false;
    printFlyer.addEventListener('click', function () { window.print(); });
  }

  // Quick reasons in the admin Review tab: a tap fills the reason box, ready to edit.
  document.querySelectorAll('.quick-reasons').forEach(function (group) {
    var box = document.getElementById(group.getAttribute('data-for'));
    if (!box) return;
    group.hidden = false;
    group.addEventListener('click', function (ev) {
      var btn = ev.target.closest('button[data-text]');
      if (!btn) return;
      ev.preventDefault();
      ev.stopPropagation(); // not a quick reply in a message form
      box.value = btn.getAttribute('data-text');
      box.focus();
      box.setSelectionRange(box.value.length, box.value.length);
    });
  });

  // Rotating photos on the edit form: show the turn straight away (it's saved with the listing).
  document.querySelectorAll('select[data-rotate-photo]').forEach(function (select) {
    var img = select.closest('.photo-tile') && select.closest('.photo-tile').querySelector('img');
    var sync = function () {
      if (!img) return;
      img.classList.remove('rotate-90', 'rotate-180', 'rotate-270');
      if (select.value !== '0') img.classList.add('rotate-' + select.value);
    };
    select.addEventListener('change', sync);
    sync();
  });

  // Form errors that screen readers can hear. Each error (from field_error()) is linked to
  // the field just before it: the field gets aria-invalid and aria-describedby, so its error
  // is read out with it. Every error is also listed in a summary at the top of its form,
  // with links to the fields, and focus moves to the summary when the page loads.
  // Errors that already announce themselves (role="alert") are left alone.
  (function () {
    var controlSel = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]), select, textarea';
    var counter = 0;
    var ensureId = function (el, prefix) {
      if (!el.id) el.id = prefix + '-' + (++counter);
      return el.id;
    };
    var fieldBefore = function (err) {
      var node = err;
      for (var depth = 0; node && depth < 4; depth++) {
        for (var sib = node.previousElementSibling; sib; sib = sib.previousElementSibling) {
          var controls = sib.matches(controlSel) ? [sib] : sib.querySelectorAll(controlSel);
          if (controls.length) return controls[controls.length - 1];
        }
        var parent = node.parentElement;
        if (!parent || parent.tagName === 'FORM') return null;
        if (parent.tagName === 'FIELDSET') return parent; // an error at the top of a group of choices
        node = parent;
      }
      return null;
    };
    var fieldAfter = function (err) {
      var scope = err.closest('form') || document;
      var all = Array.prototype.slice.call(scope.querySelectorAll(controlSel));
      for (var i = 0; i < all.length; i++) {
        if (err.compareDocumentPosition(all[i]) & Node.DOCUMENT_POSITION_FOLLOWING) return all[i];
      }
      return null;
    };
    var summaries = [];
    var byForm = [];
    document.querySelectorAll('.field-error').forEach(function (err) {
      if (err.getAttribute('role') === 'alert' || err.closest('[role="alert"]')) return;
      ensureId(err, 'field-error');
      var target = fieldBefore(err) || fieldAfter(err);
      if (target && target.matches('input[type="radio"], input[type="checkbox"]') && target.closest('fieldset')) {
        target = target.closest('fieldset');
      }
      var focusable = target;
      if (target) {
        var described = (target.getAttribute('aria-describedby') || '').split(' ').filter(Boolean);
        if (described.indexOf(err.id) === -1) described.push(err.id);
        target.setAttribute('aria-describedby', described.join(' '));
        if (target.tagName === 'FIELDSET') {
          focusable = target.querySelector(controlSel);
        } else {
          target.setAttribute('aria-invalid', 'true');
        }
      }
      var formEl = err.closest('form');
      var group = null;
      byForm.forEach(function (g) { if (g.form === formEl) group = g; });
      if (!group) {
        group = { form: formEl, items: [] };
        byForm.push(group);
      }
      group.items.push({ text: err.textContent.replace(/^\s*Error:\s*/, '').trim(), field: focusable });
    });
    // The server already put a summary at the top of the page (add_error_summary()): make its links
    // move to the fields, and use it rather than adding another.
    var serverSummary = document.querySelector('.error-summary[data-server-summary]');
    if (serverSummary) {
      var fieldsByError = {};
      document.querySelectorAll('.field-error[id]').forEach(function (err) {
        var target = fieldBefore(err) || fieldAfter(err);
        if (target && target.tagName === 'FIELDSET') target = target.querySelector(controlSel);
        if (target) fieldsByError[err.id] = target;
      });
      serverSummary.querySelectorAll('a[href^="#"]').forEach(function (a) {
        var field = fieldsByError[a.getAttribute('href').slice(1)];
        if (!field) return;
        a.addEventListener('click', function (ev) {
          ev.preventDefault();
          field.focus();
          if (field.scrollIntoView) field.scrollIntoView({ block: 'center' });
        });
      });
      byForm = [];
      summaries.push(serverSummary);
    }
    byForm.forEach(function (group) {
      if (!group.form) return;
      var box = document.createElement('div');
      box.className = 'error-summary';
      box.setAttribute('role', 'alert');
      box.tabIndex = -1;
      var heading = document.createElement('h2');
      heading.textContent = group.items.length === 1 ? 'There\'s a problem' : 'There are ' + group.items.length + ' problems';
      box.appendChild(heading);
      var list = document.createElement('ul');
      group.items.forEach(function (item) {
        var li = document.createElement('li');
        if (item.field) {
          var a = document.createElement('a');
          a.href = '#' + ensureId(item.field, 'field');
          a.textContent = item.text;
          a.addEventListener('click', function (ev) {
            ev.preventDefault();
            item.field.focus();
            if (item.field.scrollIntoView) item.field.scrollIntoView({ block: 'center' });
          });
          li.appendChild(a);
        } else {
          li.textContent = item.text;
        }
        list.appendChild(li);
      });
      box.appendChild(list);
      group.form.insertBefore(box, group.form.firstChild);
      summaries.push(box);
    });
    if (summaries.length) {
      summaries[0].focus();
      if (summaries[0].scrollIntoView) summaries[0].scrollIntoView({ block: 'start' });
    }
  })();

  var form = document.getElementById('listing-form');
  if (!form) return;

  var rules = JSON.parse(form.getAttribute('data-rules') || '{}');
  var $ = function (id) { return document.getElementById(id); };
  var category = $('category');
  var condition = $('item_condition');
  var detailFieldset = $('category-details');
  var detailFields = form.querySelectorAll('.detail-field');

  function kind() {
    var checked = form.querySelector('input[name="kind"]:checked');
    return checked ? checked.value : '';
  }

  function update() {
    var r = rules[category.value] || {};
    var service = !!r.service;
    var k = service ? 'time' : kind();

    $('hint-new-only').hidden = !r.new_only;
    $('hint-washed').hidden = !r.washed;
    $('hint-service').hidden = !service;
    if ($('hint-lift')) $('hint-lift').hidden = !r.lift;
    if ($('lift-field')) $('lift-field').hidden = !r.lift;

    $('kind-field').hidden = service;
    $('condition-field').hidden = service;
    $('size-field').hidden = service;
    $('washed-field').hidden = !r.washed;
    $('price-field').hidden = k !== 'sell';
    $('swap-field').hidden = !(k === 'swap' || k === 'time') || !!r.lift; // lifts: nothing in return
    $('swap-label').textContent = service ? 'What would you like in return?' : 'What would you swap it for?';

    var selected = category.value.split('/');
    var hasDetails = false;
    Array.prototype.forEach.call(detailFields, function (field) {
      var applies = field.getAttribute('data-category') === selected[0];
      var subcategories = field.getAttribute('data-subcategories');
      if (subcategories) {
        applies = applies && subcategories.split(',').indexOf(selected[1]) !== -1;
      }
      field.hidden = !applies;
      hasDetails = hasDetails || applies;
    });
    detailFieldset.hidden = !hasDetails;

    if (r.new_only) condition.value = 'new';
    Array.prototype.forEach.call(condition.options, function (opt) {
      opt.disabled = !!r.new_only && opt.value !== '' && opt.value !== 'new';
    });
  }

  // Charity donation question: show the extra fields only when they apply,
  // and show what the donation works out as.
  var charityBox = $('charity-box');
  if (charityBox) {
    var syncCharity = function () {
      var picked = charityBox.querySelector('input[name="charity_choice"]:checked');
      var choice = picked ? picked.value : '';
      var giving = choice !== '' && choice !== '0';
      $('charity-details').hidden = !giving;
      $('charity-other-field').hidden = choice !== 'other';

      var pct = choice === 'other' ? parseInt($('charity_other').value, 10) : parseInt(choice, 10);
      var price = parseFloat(($('price').value || '').replace(/[^0-9.]/g, ''));
      var note = '';
      if (giving && pct >= 1 && pct <= 100 && price > 0) {
        var amount = Math.round(price * pct) / 100;
        var cur = charityBox.getAttribute('data-currency') || '';
        note = 'That\'s ' + cur + amount.toFixed(amount % 1 ? 2 : 0) + ' of the ' + cur + price.toFixed(price % 1 ? 2 : 0) + ' price.';
      }
      $('charity-amount').textContent = note;
    };
    charityBox.addEventListener('change', syncCharity);
    $('charity_other').addEventListener('input', syncCharity);
    $('price').addEventListener('input', syncCharity);
    syncCharity();
  }

  category.addEventListener('change', update);
  form.querySelectorAll('input[name="kind"]').forEach(function (el) {
    el.addEventListener('change', update);
  });
  update();
})();

/* Photos are made smaller on the device before uploading: phone cameras take 5-10 MB pictures,
   which are slow (and often fail) on mobile data, and the server shrinks them to 1600px anyway.
   Only JPEG and still WebP photos over about 1 MB are changed; PNGs (which may be see-through),
   GIFs and animations are sent as they are. The copy also leaves out hidden details such as
   location. Without JavaScript, or if anything goes wrong, the original photo is sent. */
(function () {
  if (!window.DataTransfer || !window.FileReader || !HTMLCanvasElement.prototype.toBlob
      || !(window.CSS && CSS.supports && CSS.supports('image-orientation', 'from-image'))) return; // browsers that draw photos the right way up
  try { new DataTransfer(); } catch (e) { return; }
  var MAX_EDGE = 2000;      // a little over the server's 1600px, so it has room to do the final resize
  var QUALITY = 0.86;
  var MIN_BYTES = 1024 * 1024;

  var readAs = function (file, how) {
    return new Promise(function (resolve, reject) {
      var reader = new FileReader();
      reader.onload = function () { resolve(reader.result); };
      reader.onerror = reject;
      reader['readAs' + how](file);
    });
  };
  // Animated WebP files have an "ANIM" chunk near the start.
  var isAnimatedWebp = function (file) {
    return readAs(file.slice(0, 8192), 'ArrayBuffer').then(function (buf) {
      var b = new Uint8Array(buf);
      for (var i = 12; i < b.length - 4; i++) {
        if (b[i] === 0x41 && b[i + 1] === 0x4E && b[i + 2] === 0x49 && b[i + 3] === 0x4D) return true;
      }
      return false;
    });
  };
  var shrink = function (file) {
    if (!/^image\/(jpeg|webp)$/.test(file.type) || file.size < MIN_BYTES) return Promise.resolve(file);
    return (file.type === 'image/webp' ? isAnimatedWebp(file) : Promise.resolve(false)).then(function (animated) {
      if (animated) return file;
      return readAs(file, 'DataURL').then(function (url) {
        return new Promise(function (resolve, reject) {
          var img = new Image();
          img.onload = function () { resolve(img); };
          img.onerror = reject;
          img.src = url;
        });
      }).then(function (img) {
        var w = img.naturalWidth;
        var h = img.naturalHeight;
        var scale = Math.min(1, MAX_EDGE / Math.max(w, h));
        var canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(w * scale));
        canvas.height = Math.max(1, Math.round(h * scale));
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        return new Promise(function (resolve) { canvas.toBlob(resolve, file.type, QUALITY); });
      }).then(function (blob) {
        // Keep the original if the browser couldn't make the same kind of file, or it isn't smaller.
        if (!blob || blob.type !== file.type || blob.size >= file.size) return file;
        return new File([blob], file.name, { type: file.type, lastModified: file.lastModified });
      });
    }).catch(function () { return file; });
  };

  var replaying = false;
  document.addEventListener('change', function (ev) {
    var input = ev.target;
    if (replaying || !input.matches || !input.matches('form input[type="file"][accept*="image/jpeg"]') || !input.files || !input.files.length) return;
    var form = input.form;
    var originals = Array.prototype.slice.call(input.files);
    var job = Promise.all(originals.map(shrink)).then(function (files) {
      if (input.files.length !== originals.length || !files.some(function (f, i) { return f !== originals[i]; })) return;
      if (Array.prototype.some.call(input.files, function (f, i) { return f !== originals[i]; })) return; // picked again meanwhile
      var list = new DataTransfer();
      files.forEach(function (f) { list.items.add(f); });
      input.files = list.files;
      replaying = true; // let the form's own code (counts, previews) see the smaller files
      try { input.dispatchEvent(new Event('change', { bubbles: true })); } finally { replaying = false; }
    });
    var pending = (form.eePhotoJobs || []).concat(job);
    form.eePhotoJobs = pending;
    job.then(function () {
      form.eePhotoJobs = (form.eePhotoJobs || []).filter(function (j) { return j !== job; });
    });
  });
  // Pressed save while photos were still being made smaller: wait, then send.
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form.eePhotoJobs || !form.eePhotoJobs.length || !form.requestSubmit) return;
    ev.preventDefault();
    ev.stopImmediatePropagation();
    var submitter = ev.submitter;
    if (submitter) submitter.disabled = true;
    Promise.all(form.eePhotoJobs).then(function () {
      form.eePhotoJobs = [];
      if (submitter) submitter.disabled = false;
      form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
    });
  }, true);
})();

/* Unread count in the tab: "(2) Browse · Euphoria Exchange" when messages or notifications are
   waiting, kept up to date about once a minute (and straight away on coming back to the tab).
   The check reads the session without refreshing it, so an open tab never keeps an idle sign-in
   going; it uses the browser's own fetch, so the idle sign-out warning isn't fooled either. */
(function () {
  var body = document.body;
  var initial = body.getAttribute('data-unread');
  if (!initial || !window.fetch) return;
  var plainFetch = window.fetch.bind(window); // captured before the session code wraps fetch
  var parts = initial.split(',');
  var counts = { messages: parseInt(parts[0], 10) || 0, notifications: parseInt(parts[1], 10) || 0 };
  var base = document.title.replace(/^\(\d+\)\s+/, '');
  var timer = null;
  var render = function () {
    if (body.style.display === 'none') return; // Quick exit is under way
    var n = counts.messages + counts.notifications;
    document.title = (n > 0 ? '(' + (n > 99 ? '99+' : n) + ') ' : '') + base;
  };
  var messagesBadge = function (count) {
    var link = document.querySelector('.main-nav a[href="messages"], a.icon-nav[href="messages"]');
    if (!link) return;
    var badge = link.querySelector('.badge');
    if (count > 0) {
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'badge';
        link.appendChild(badge);
      }
      badge.textContent = String(count);
    } else if (badge) {
      badge.remove();
    }
  };
  // The Messages page and the notifications menu report changes they make (reading a thread, say).
  document.addEventListener('ee-unread', function (ev) {
    if (typeof ev.detail.messages === 'number') counts.messages = ev.detail.messages;
    if (typeof ev.detail.notifications === 'number') counts.notifications = ev.detail.notifications;
    render();
  });
  var check = function () {
    plainFetch('unread-count', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data) return;
        if (!data.signed_in) {
          counts.messages = counts.notifications = 0;
          render();
          clearInterval(timer);
          return;
        }
        counts.messages = data.messages | 0;
        counts.notifications = data.notifications | 0;
        messagesBadge(counts.messages);
        document.dispatchEvent(new CustomEvent('ee-unread-poll', { detail: { notifications: counts.notifications } }));
        render();
      })
      .catch(function () { /* offline: try again next time */ });
  };
  timer = setInterval(check, 60000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) check(); });
  window.addEventListener('pageshow', function (ev) { if (ev.persisted) check(); }); // back from another page
})();

/* Share a listing: the phone's own share sheet, or copy the link on a computer. */
(function () {
  document.querySelectorAll('.share-button').forEach(function (btn) {
    var row = btn.closest('.share-row');
    var status = row && row.querySelector('.share-status');
    var url = btn.getAttribute('data-share-url') || window.location.href;
    var touch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
    var canShare = touch && navigator.share && (!navigator.canShare || navigator.canShare({ url: url }));
    var canCopy = navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext;
    if (!row || (!canShare && !canCopy)) return;
    row.hidden = false;
    if (!canShare) btn.lastChild.textContent = 'Copy link';
    var timer = null;
    var say = function (text) {
      status.textContent = text;
      clearTimeout(timer);
      timer = setTimeout(function () { status.textContent = ''; }, 4000);
    };
    var copy = function () {
      navigator.clipboard.writeText(url).then(function () {
        say('Link copied');
      }, function () {
        say('Couldn’t copy the link. You can copy it from the address bar.');
      });
    };
    btn.addEventListener('click', function () {
      if (!canShare) { copy(); return; }
      navigator.share({ title: btn.getAttribute('data-share-title') || document.title, url: url }).catch(function (err) {
        if (err && err.name !== 'AbortError' && canCopy) copy(); // closing the share sheet isn't an error
      });
    });
  });
})();

/* Folding sections (Getting started, Recently viewed): <details> does the folding; this remembers
   which are folded on this device, in a cookie so the page arrives already folded next time. */
(function () {
  var boxes = document.querySelectorAll('details[data-collapsible]');
  if (!boxes.length) return;
  var read = function () {
    var m = document.cookie.match(/(?:^|;\s*)collapsed=([^;]*)/);
    return m ? decodeURIComponent(m[1]).split(',').filter(Boolean) : [];
  };
  Array.prototype.forEach.call(boxes, function (box) {
    box.addEventListener('toggle', function () {
      var key = box.getAttribute('data-collapsible');
      var folded = read().filter(function (k) { return k !== key; });
      if (!box.open) folded.push(key);
      var secure = window.location.protocol === 'https:' ? '; Secure' : '';
      document.cookie = 'collapsed=' + encodeURIComponent(folded.join(',')) + '; path=/; max-age=31536000; SameSite=Lax' + secure;
    });
  });
})();

/* Offline: the service worker shows a friendly page instead of the browser's error, and keeps
   recently opened conversations readable on this device (see js/service-worker.js). The saved
   copies are removed on logging out, on Quick exit, when a different member signs in on this
   device, and on any page loaded while signed out (such as after an idle sign-out). */
(function () {
  var clearSaved = function () {
    try { if (window.caches) caches.delete('ee-pages'); } catch (e) { /* not available */ }
    if (navigator.serviceWorker && navigator.serviceWorker.controller) navigator.serviceWorker.controller.postMessage('ee-clear-pages');
  };
  window.eeClearSavedPages = clearSaved;
  document.querySelectorAll('form[action="logout"]').forEach(function (f) { f.addEventListener('submit', clearSaved); });
  if (navigator.onLine !== false && !document.querySelector('.offline-banner')) {
    var owner = document.body.getAttribute('data-cache-owner') || '';
    var known = null;
    try { known = window.localStorage.getItem('ee-cache-owner'); } catch (e) { /* storage unavailable */ }
    if (owner === '' || (known && known !== owner) || document.body.hasAttribute('data-offline-off')) clearSaved();
    try {
      if (owner) window.localStorage.setItem('ee-cache-owner', owner); else window.localStorage.removeItem('ee-cache-owner');
    } catch (e) { /* storage unavailable */ }
  }
  if (window.isSecureContext && 'serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('js/service-worker.js', { scope: './' }).catch(function () { /* push still registers it itself */ });
    });
  }
})();

/* "Back to results" on listing pages: back to the Browse page (filters, page number) a listing was
   opened from, at the same scroll position. The server adds the link when the listing was opened
   straight from Browse; this keeps it while hopping between listings ("More like this"), and
   remembers where on the page you were. Kept only for this tab (sessionStorage). */
(function () {
  var KEY = 'ee-browse-return';
  var read = function () {
    try { return JSON.parse(window.sessionStorage.getItem(KEY) || 'null'); } catch (e) { return null; }
  };
  var write = function (data) {
    try { window.sessionStorage.setItem(KEY, JSON.stringify(data)); } catch (e) { /* storage unavailable */ }
  };
  // The same Browse page, however its address was written (parameter order, encoding).
  var norm = function (href) {
    try {
      var u = new URL(href, window.location.href);
      var pairs = [];
      u.searchParams.forEach(function (v, k) { if (k !== 'new' || v) pairs.push([k, v]); });
      pairs.sort(function (a, b) { return a[0] < b[0] ? -1 : a[0] > b[0] ? 1 : (a[1] < b[1] ? -1 : 1); });
      return u.pathname.replace(/(index(\.php)?)$/, '') + '?' + new URLSearchParams(pairs).toString();
    } catch (e) { return href; }
  };
  if (document.querySelector('section.results#listings')) {
    var here = './' + window.location.search;
    document.addEventListener('click', function (ev) {
      var a = ev.target.closest && ev.target.closest('a[href^="listing?id="]');
      if (a) write({ url: here, y: Math.round(window.scrollY) });
    });
    var saved = read();
    if (saved && saved.restore && norm(saved.url) === norm(here)) {
      saved.restore = false;
      write(saved);
      if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
      window.scrollTo(0, saved.y || 0);
    }
  }
  var back = document.getElementById('back-to-results');
  if (!back) return;
  var row = back.parentNode;
  var data = read();
  var fromListing = /[?&]id=\d+/.test(document.referrer) && /\/listing(\.php)?\?/.test(document.referrer);
  if (row.hidden && data && fromListing) {
    back.href = data.url;
    row.hidden = false;
  }
  back.addEventListener('click', function (ev) {
    // Straight back from Browse: the browser's own Back puts everything exactly as it was.
    if (document.referrer && norm(document.referrer) === norm(back.href) && window.history.length > 1) {
      ev.preventDefault();
      window.history.back();
      return;
    }
    var d = read();
    if (d && norm(d.url) === norm(back.getAttribute('href'))) {
      d.restore = true;
      write(d);
    }
  });
})();

/* "Listing removed. Undo": the bar fades after half a minute (Undo still works for a few minutes
   on the server). It waits while the pointer is over it or it has keyboard focus. */
(function () {
  var bar = document.querySelector('[data-undo-bar]');
  if (!bar) return;
  var left = 30;
  var held = false;
  var hold = function () { held = true; };
  var release = function () { held = bar.matches(':hover') || bar.contains(document.activeElement); };
  ['mouseenter', 'focusin'].forEach(function (t) { bar.addEventListener(t, hold); });
  ['mouseleave', 'focusout'].forEach(function (t) { bar.addEventListener(t, function () { setTimeout(release, 0); }); });
  var timer = setInterval(function () {
    if (held || document.hidden) return;
    left -= 1;
    if (left <= 0) {
      clearInterval(timer);
      bar.hidden = true;
    }
  }, 1000);
})();

/* Conversation toolbar menus ("Sold to…", "More"): <details>, so they open without JavaScript;
   this closes one on Esc (back to its button), on a click outside, or when the other one opens. */
(function () {
  var menus = Array.prototype.slice.call(document.querySelectorAll('.tb-menu'));
  if (!menus.length) return;
  menus.forEach(function (menu) {
    menu.addEventListener('toggle', function () {
      if (menu.open) menus.forEach(function (other) { if (other !== menu) other.open = false; });
    });
  });
  document.addEventListener('click', function (ev) {
    menus.forEach(function (menu) { if (menu.open && !menu.contains(ev.target)) menu.open = false; });
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') return;
    menus.forEach(function (menu) {
      if (!menu.open) return;
      menu.open = false;
      menu.querySelector('summary').focus();
    });
  });
})();

/* Emoji picker: used by the message box (inserts at the cursor) and by reactions ("+" in the React
   menu). The list (js/emoji-data.js, from Unicode's emoji list) only loads the first time it opens.
   Search by name, jump to a category, and recently used ones come first (kept on this device). */
(function () {
  var dataPromise = null;
  var load = function () {
    if (window.EE_EMOJI) return Promise.resolve(window.EE_EMOJI);
    if (!dataPromise) {
      dataPromise = new Promise(function (resolve, reject) {
        var script = document.createElement('script');
        // The page gives the list's address with a ?v= that changes with the file, so browsers never keep an old list.
        var meta = document.querySelector('meta[name="ee-emoji-data"]');
        script.src = meta ? meta.getAttribute('content') : 'js/emoji-data.js';
        script.onload = function () { if (window.EE_EMOJI) resolve(window.EE_EMOJI); else reject(new Error('no data')); };
        script.onerror = function () { dataPromise = null; reject(new Error('not loaded')); };
        document.head.appendChild(script);
      });
    }
    return dataPromise;
  };
  // How often each emoji has been picked on this device, for "Frequently used".
  var FREQUENT_KEY = 'ee-emoji-frequent';
  var TONE_KEY = 'ee-emoji-tone';
  var frequent = function () {
    try {
      var counts = JSON.parse(window.localStorage.getItem(FREQUENT_KEY) || '{}');
      return Object.keys(counts).sort(function (a, b) { return counts[b] - counts[a]; }).slice(0, 18);
    } catch (e) { return []; }
  };
  var remember = function (emoji) {
    try {
      var counts = JSON.parse(window.localStorage.getItem(FREQUENT_KEY) || '{}');
      counts[emoji] = (counts[emoji] || 0) + 1;
      var keep = Object.keys(counts).sort(function (a, b) { return counts[b] - counts[a]; }).slice(0, 60);
      var trimmed = {};
      keep.forEach(function (k) { trimmed[k] = counts[k]; });
      window.localStorage.setItem(FREQUENT_KEY, JSON.stringify(trimmed));
    } catch (e) { /* storage unavailable */ }
  };
  var savedTone = function () {
    try { return Math.max(0, Math.min(5, parseInt(window.localStorage.getItem(TONE_KEY) || '0', 10) || 0)); } catch (e) { return 0; }
  };
  var TONE_NAMES = ['Default', 'Light', 'Medium-light', 'Medium', 'Medium-dark', 'Dark'];
  var TONE_SWATCHES = ['#ffcc4d', '#f7dece', '#f3d2a2', '#d5ab88', '#af7e57', '#7c533e'];
  // An emoji that can take a skin tone, in the chosen one (the variation selector makes way for the tone).
  var withTone = function (item, tone) {
    return item[2] && tone ? item[0].replace(/\uFE0F/g, '') + String.fromCodePoint(0x1F3FA + tone) : item[0];
  };
  // Simple line icons for the categories (like the emoji themselves, they're decorative).
  var ICONS = {
    'Frequently used': '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'Smileys & People': '<circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 0 0 7 0M9 9.5h.01M15 9.5h.01"/>',
    'Animals & Nature': '<ellipse cx="12" cy="16.5" rx="4.5" ry="3.5"/><circle cx="6.5" cy="11" r="1.7"/><circle cx="17.5" cy="11" r="1.7"/><circle cx="9.5" cy="6.8" r="1.7"/><circle cx="14.5" cy="6.8" r="1.7"/>',
    'Food & Drink': '<path d="M4 10a8 5 0 0 1 16 0zM4 14h16M5 17h14a2 2 0 0 1-2 3H7a2 2 0 0 1-2-3z"/>',
    'Activities': '<circle cx="12" cy="12" r="9"/><path d="M3.5 9.5c4 1 13 1 17 0M3.5 14.5c4-1 13-1 17 0M12 3c-3 4-3 14 0 18"/>',
    'Travel & Places': '<path d="M5 16v-4l2-5h10l2 5v4zM5 16v2M19 16v2M5 12h14M8 14h.01M16 14h.01"/>',
    'Objects': '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2.1h5c0-.9.4-1.6 1-2.1A6 6 0 0 0 12 3z"/>',
    'Symbols': '<path d="M5 9h14M4 15h14M10 4 8 20M16 4l-2 16"/>',
    'Flags': '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>'
  };
  var icon = function (name) {
    return '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="20" height="20">' + (ICONS[name] || ICONS.Symbols) + '</svg>';
  };
  var build = function (box, onPick) {
    box.textContent = '';
    box.classList.add('emoji-picker');
    var tabs = document.createElement('div');
    tabs.className = 'emoji-tabs';
    tabs.setAttribute('role', 'toolbar');
    tabs.setAttribute('aria-label', 'Emoji categories');
    var searchWrap = document.createElement('div');
    searchWrap.className = 'emoji-search-wrap';
    searchWrap.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="18" height="18"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>';
    var search = document.createElement('input');
    search.type = 'search';
    search.className = 'emoji-search';
    search.placeholder = 'Search';
    search.setAttribute('aria-label', 'Search emoji');
    search.autocomplete = 'off';
    searchWrap.appendChild(search);
    var grid = document.createElement('div');
    grid.className = 'emoji-grid';
    grid.textContent = 'Loading…';
    var foot = document.createElement('div');
    foot.className = 'emoji-foot';
    var previewFace = document.createElement('span');
    previewFace.className = 'emoji-preview-face';
    previewFace.setAttribute('aria-hidden', 'true');
    previewFace.textContent = '☝️';
    var previewName = document.createElement('span');
    previewName.className = 'emoji-preview-name';
    previewName.textContent = 'Pick an emoji…';
    var toneButton = document.createElement('button');
    toneButton.type = 'button';
    toneButton.className = 'emoji-tone';
    toneButton.setAttribute('aria-haspopup', 'true');
    toneButton.setAttribute('aria-expanded', 'false');
    var toneMenu = document.createElement('div');
    toneMenu.className = 'emoji-tone-menu';
    toneMenu.hidden = true;
    foot.appendChild(previewFace);
    foot.appendChild(previewName);
    foot.appendChild(toneButton);
    foot.appendChild(toneMenu);
    box.appendChild(tabs);
    box.appendChild(searchWrap);
    box.appendChild(grid);
    box.appendChild(foot);
    var tone = savedTone();
    var showTone = function () {
      toneButton.style.background = TONE_SWATCHES[tone];
      toneButton.setAttribute('aria-label', 'Skin tone: ' + TONE_NAMES[tone]);
      toneButton.title = 'Skin tone: ' + TONE_NAMES[tone];
    };
    showTone();
    load().then(function (groups) {
      var render = function (query) {
        var q = query.trim().toLowerCase();
        var sections = [];
        if (q === '') {
          var often = frequent();
          if (often.length) sections.push(['Frequently used', often.map(function (e) { return [e, '']; })]);
          sections = sections.concat(groups);
        } else {
          var hits = [];
          groups.forEach(function (g) { g[1].forEach(function (item) { if (item[1].indexOf(q) !== -1) hits.push(item); }); });
          sections.push(['Search results', hits.slice(0, 240)]);
        }
        grid.textContent = '';
        if (q !== '' && !sections[0][1].length) {
          var none = document.createElement('p');
          none.className = 'emoji-none';
          none.textContent = 'No emoji found.';
          grid.appendChild(none);
          return;
        }
        sections.forEach(function (section) {
          var heading = document.createElement('p');
          heading.className = 'emoji-group';
          heading.textContent = section[0];
          heading.setAttribute('data-group', section[0]);
          grid.appendChild(heading);
          var items = document.createElement('div');
          items.className = 'emoji-items';
          section[1].forEach(function (item) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'emoji-option';
            var face = withTone(item, tone);
            b.textContent = face;
            b.setAttribute('data-emoji', face);
            b.setAttribute('data-name', item[1] || '');
            b.setAttribute('aria-label', item[1] || face);
            items.appendChild(b);
          });
          grid.appendChild(items);
        });
        markTab();
      };
      // The category under the top of the list is the highlighted one.
      var markTab = function () {
        var current = null;
        Array.prototype.forEach.call(grid.querySelectorAll('.emoji-group'), function (h) {
          if (h.offsetTop - grid.offsetTop <= grid.scrollTop + 6) current = h.getAttribute('data-group');
        });
        Array.prototype.forEach.call(tabs.children, function (t) {
          var on = t.getAttribute('data-group') === current;
          t.classList.toggle('is-current', on);
          t.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
      };
      var tabNames = (frequent().length ? ['Frequently used'] : []).concat(groups.map(function (g) { return g[0]; }));
      tabs.textContent = '';
      tabNames.forEach(function (name) {
        var tab = document.createElement('button');
        tab.type = 'button';
        tab.className = 'emoji-tab';
        tab.innerHTML = icon(name);
        tab.title = name;
        tab.setAttribute('aria-label', name);
        tab.setAttribute('data-group', name);
        tab.addEventListener('click', function () {
          if (search.value !== '') { search.value = ''; render(''); }
          var h = grid.querySelector('.emoji-group[data-group="' + name + '"]');
          if (h) grid.scrollTop = h.offsetTop - grid.offsetTop;
          markTab();
        });
        tabs.appendChild(tab);
      });
      TONE_SWATCHES.forEach(function (colour, n) {
        var swatch = document.createElement('button');
        swatch.type = 'button';
        swatch.className = 'emoji-tone-swatch';
        swatch.style.background = colour;
        swatch.setAttribute('aria-label', TONE_NAMES[n] + ' skin tone');
        swatch.title = TONE_NAMES[n];
        swatch.addEventListener('click', function () {
          tone = n;
          try { window.localStorage.setItem(TONE_KEY, String(n)); } catch (e) { /* storage unavailable */ }
          showTone();
          toneMenu.hidden = true;
          toneButton.setAttribute('aria-expanded', 'false');
          var at = grid.scrollTop;
          render(search.value);
          grid.scrollTop = at;
          toneButton.focus();
        });
        toneMenu.appendChild(swatch);
      });
      render('');
      search.addEventListener('input', function () { render(search.value); grid.scrollTop = 0; });
      grid.addEventListener('scroll', markTab);
    }).catch(function () { grid.textContent = 'Emoji couldn’t be loaded just now.'; });
    toneButton.addEventListener('click', function () {
      toneMenu.hidden = !toneMenu.hidden;
      toneButton.setAttribute('aria-expanded', toneMenu.hidden ? 'false' : 'true');
    });
    // The bar at the bottom shows the emoji under the pointer (or keyboard focus), large, with its name.
    var preview = function (ev) {
      var b = ev.target.closest && ev.target.closest('.emoji-option');
      if (!b) return;
      previewFace.textContent = b.getAttribute('data-emoji');
      previewName.textContent = b.getAttribute('data-name') || 'Frequently used';
    };
    grid.addEventListener('mouseover', preview);
    grid.addEventListener('focusin', preview);
    grid.addEventListener('click', function (ev) {
      var b = ev.target.closest('.emoji-option');
      if (!b) return;
      var emoji = b.getAttribute('data-emoji');
      remember(emoji);
      onPick(emoji);
    });
    search.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') ev.preventDefault(); });
    setTimeout(function () { search.focus(); }, 0);
  };
  // A floating picker next to a button (for reactions).
  var pop = null;
  var closePop = function () { if (pop) { pop.remove(); pop = null; } };
  window.eeEmojiPicker = {
    build: build,
    popover: function (anchor, onPick) {
      closePop();
      pop = document.createElement('div');
      pop.className = 'emoji-popover';
      pop.setAttribute('role', 'dialog');
      pop.setAttribute('aria-label', 'Choose an emoji');
      document.body.appendChild(pop);
      var r = anchor.getBoundingClientRect();
      var width = Math.min(360, window.innerWidth - 16);
      var top = r.bottom + 6;
      if (top + 440 > window.innerHeight) top = Math.max(8, r.top - 446);
      pop.style.width = width + 'px';
      pop.style.left = Math.max(8, Math.min(r.left, window.innerWidth - width - 8)) + 'px';
      pop.style.top = top + 'px';
      build(pop, function (emoji) { closePop(); onPick(emoji); anchor.focus(); });
    },
    close: closePop
  };
  document.addEventListener('click', function (ev) {
    if (pop && !pop.contains(ev.target) && !(ev.target.closest && ev.target.closest('[data-react-more]'))) closePop();
  });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && pop) closePop(); });
  window.addEventListener('resize', closePop);
  // The "+" buttons in React menus need this, so they're shown now.
  document.querySelectorAll('[data-react-more][hidden]').forEach(function (b) { b.hidden = false; });
})();

/* The message box, like other messaging apps: photo and GIF buttons, emoji inside the box, a round
   send button, and Ctrl+Enter (⌘+Enter on a Mac) to send. Only one panel is open at a time.
   Without JavaScript the photo panel still opens from its own heading. */
(function () {
  var form = document.querySelector('form.reply');
  var box = form && form.querySelector('textarea[name="body"]');
  if (!form || !box) return;
  var send = form.querySelector('.composer-send');
  var panels = {};
  window.eeComposer = {
    register: function (name, close) { panels[name] = close; },
    closeOthers: function (name) { Object.keys(panels).forEach(function (k) { if (k !== name) panels[k](); }); }
  };
  form.classList.add('composer-js');
  var photoToggle = document.getElementById('photo-toggle');
  var photoPanel = document.getElementById('photo-panel');
  if (photoToggle && photoPanel) {
    photoToggle.hidden = false;
    var setPhotos = function (on) {
      if (on) window.eeComposer.closeOthers('photo');
      photoPanel.open = on;
      photoToggle.setAttribute('aria-expanded', on ? 'true' : 'false');
    };
    photoToggle.addEventListener('click', function () { setPhotos(!photoPanel.open); });
    window.eeComposer.register('photo', function () { setPhotos(false); });
    if (photoPanel.open) photoToggle.setAttribute('aria-expanded', 'true');
    var count = document.getElementById('photo-count');
    photoPanel.addEventListener('change', function () {
      var n = Array.prototype.filter.call(photoPanel.querySelectorAll('input[type="file"]'), function (i) { return i.files && i.files.length; }).length;
      count.textContent = n ? String(n) : '';
      count.hidden = !n;
    });
  }
  var emojiToggle = document.getElementById('emoji-toggle');
  var emojiPanel = document.getElementById('emoji-panel');
  if (emojiToggle && emojiPanel && window.eeEmojiPicker) {
    emojiToggle.hidden = false;
    var built = false;
    var insert = function (emoji) {
      var start = typeof box.selectionStart === 'number' ? box.selectionStart : box.value.length;
      var end = typeof box.selectionEnd === 'number' ? box.selectionEnd : box.value.length;
      box.value = box.value.slice(0, start) + emoji + box.value.slice(end);
      var at = start + emoji.length;
      box.focus();
      box.setSelectionRange(at, at);
      box.dispatchEvent(new Event('input', { bubbles: true }));
    };
    var setEmoji = function (on) {
      if (on) window.eeComposer.closeOthers('emoji');
      emojiPanel.hidden = !on;
      emojiToggle.setAttribute('aria-expanded', on ? 'true' : 'false');
      if (on && !built) { built = true; window.eeEmojiPicker.build(emojiPanel, insert); }
    };
    emojiToggle.addEventListener('click', function () { setEmoji(emojiPanel.hidden); });
    window.eeComposer.register('emoji', function () { setEmoji(false); });
    // Once an emoji is picked, moving the pointer off the panel puts it away (you can still pick
    // several in a row while you stay on it). Clicking or tabbing anywhere else always does.
    var picked = false;
    emojiPanel.addEventListener('click', function (ev) { if (ev.target.closest('.emoji-option')) picked = true; });
    emojiPanel.addEventListener('mouseleave', function () { if (picked) { picked = false; setEmoji(false); } });
    emojiToggle.addEventListener('click', function () { picked = false; });
  }
  // Clicking or tabbing outside an open picker (emoji or GIFs) closes it.
  var outside = function (target) {
    return !target.closest('.composer-panel, #emoji-toggle, #gif-toggle, .emoji-popover');
  };
  document.addEventListener('click', function (ev) {
    if (outside(ev.target) && form.querySelector('.composer-panel:not([hidden])')) window.eeComposer.closeOthers('photo');
  });
  document.addEventListener('focusin', function (ev) {
    if (outside(ev.target) && ev.target !== box && form.querySelector('.composer-panel:not([hidden])')) window.eeComposer.closeOthers('photo');
  });
  box.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) {
      ev.preventDefault();
      if (form.requestSubmit) form.requestSubmit(send); else form.submit();
    }
  });
  // The box grows with the message, up to about six lines.
  var grow = function () {
    box.style.height = 'auto';
    box.style.height = Math.min(box.scrollHeight, 160) + 'px';
  };
  box.addEventListener('input', grow);
  grow();
  if (/Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent)) {
    var key = document.querySelector('#composer-hint kbd');
    if (key) key.textContent = '⌘';
    if (send) send.title = 'Send (⌘+Enter)';
  }
  form.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') return;
    if (form.querySelector('.composer-panel:not([hidden])') || (photoPanel && photoPanel.open)) {
      ev.stopPropagation();
      window.eeComposer.closeOthers('');
      box.focus();
    }
  });
})();

/* GIF picker in conversations (lib/community/gif_lib.php): search GIPHY through this site, pick one,
   and it's sent with the message like a photo. Searches go as POSTs; previews come from this site. */
(function () {
  var picker = document.querySelector('[data-gif-picker]');
  if (!picker || !window.fetch) return;
  var form = picker.closest('form');
  var toggle = document.getElementById('gif-toggle');
  var panel = document.getElementById('gif-panel');
  var search = document.getElementById('gif-q');
  var results = document.getElementById('gif-results');
  var idInput = document.getElementById('gif-id');
  var titleInput = document.getElementById('gif-title');
  var chosen = document.getElementById('gif-chosen');
  var token = form && form.querySelector('input[name="csrf"]');
  var timer = null;
  var loaded = false;
  picker.hidden = false;
  toggle.hidden = false;
  var show = function (gifs, message) {
    results.textContent = '';
    if (message) {
      var p = document.createElement('p');
      p.className = 'hint';
      p.textContent = message;
      results.appendChild(p);
      return;
    }
    gifs.forEach(function (gif) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'gif-option';
      b.setAttribute('data-gif', gif.id);
      b.setAttribute('data-title', gif.title || '');
      var img = document.createElement('img');
      img.src = 'gif-preview?id=' + encodeURIComponent(gif.id);
      img.alt = gif.title || 'GIF';
      img.loading = 'lazy';
      b.appendChild(img);
      results.appendChild(b);
    });
    if (!gifs.length) show([], 'No GIFs found. Try another word.');
  };
  var find = function (q) {
    show([], 'Looking…');
    fetch('gif-search', {
      method: 'POST',
      headers: { 'Accept': 'application/json' },
      body: new URLSearchParams({ csrf: token ? token.value : '', q: q }),
      credentials: 'same-origin'
    }).then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || ''); return d; }); })
      .then(function (d) { show(d.gifs || []); })
      .catch(function (err) { show([], err.message || 'GIFs couldn’t be loaded just now.'); });
  };
  var open = function (on) {
    if (on && window.eeComposer) window.eeComposer.closeOthers('gif');
    panel.hidden = !on;
    toggle.setAttribute('aria-expanded', on ? 'true' : 'false');
    if (on) {
      if (!loaded) { loaded = true; find(''); } // trending to start with
      search.focus();
    }
  };
  toggle.addEventListener('click', function () { open(panel.hidden); });
  if (window.eeComposer) window.eeComposer.register('gif', function () { open(false); });
  search.addEventListener('input', function () {
    clearTimeout(timer);
    timer = setTimeout(function () { find(search.value.trim()); }, 400);
  });
  search.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); clearTimeout(timer); find(search.value.trim()); } // not "send"
    if (ev.key === 'Escape') { ev.stopPropagation(); open(false); toggle.focus(); }
  });
  results.addEventListener('click', function (ev) {
    var b = ev.target.closest('.gif-option');
    if (!b) return;
    idInput.value = b.getAttribute('data-gif');
    titleInput.value = b.getAttribute('data-title');
    var img = document.getElementById('gif-chosen-img');
    img.src = 'gif-preview?id=' + encodeURIComponent(idInput.value);
    img.alt = titleInput.value || 'GIF';
    document.getElementById('gif-chosen-title').textContent = titleInput.value ? 'GIF: ' + titleInput.value : 'GIF chosen';
    chosen.hidden = false;
    open(false);
    toggle.focus();
  });
  document.getElementById('gif-remove').addEventListener('click', function () {
    idInput.value = '';
    titleInput.value = '';
    chosen.hidden = true;
    toggle.focus();
  });
})();

/* Messages: the sort dropdown applies as soon as a new order is picked (its button is for no JavaScript). */
(function () {
  var select = document.getElementById('inbox-sort');
  if (!select) return;
  var go = select.form.querySelector('.inbox-sort-go');
  if (go) go.hidden = true;
  select.addEventListener('change', function () { select.form.submit(); });
})();

/* Browse filter lists: typing in the box under a list (brand, colour...) narrows the list. */
(function () {
  document.querySelectorAll('[data-facet-filter]').forEach(function (input) {
    var list = document.getElementById(input.getAttribute('data-facet-filter'));
    if (!list) return;
    var none = list.querySelector('.facet-none');
    var update = function () {
      var term = input.value.trim().toLowerCase();
      var shown = 0;
      list.querySelectorAll('[data-facet-label]').forEach(function (link) {
        var match = term === '' || link.getAttribute('data-facet-label').indexOf(term) !== -1;
        link.parentNode.hidden = !match;
        if (match) shown++;
      });
      if (none) none.hidden = shown > 0;
    };
    input.addEventListener('input', update);
  });
})();

/* Listing form: a short checklist of what helps a listing get found (a photo, size, brand, colour,
   a fuller description), ticked off as the form is filled in. Advice only; nothing is required. */
(function () {
  var form = document.getElementById('listing-form');
  var box = document.getElementById('listing-tips');
  var list = document.getElementById('listing-tips-list');
  if (!form || !box || !list) return;
  var keys = function (attr) { return (box.getAttribute(attr) || '').split(',').filter(Boolean); };
  var brandKeys = keys('data-brand-keys');
  var colourKeys = keys('data-colour-keys');
  var visible = function (el) { return el && !el.closest('[hidden]'); };
  // The detail boxes for these keys that apply to the chosen category: null if none do,
  // otherwise whether any has been filled in.
  var detailState = function (detailKeys) {
    var shown = false;
    var filled = false;
    detailKeys.forEach(function (key) {
      var input = form.querySelector('[name="details[' + key + ']"]');
      if (visible(input)) {
        shown = true;
        if (input.value.trim() !== '') filled = true;
      }
    });
    return shown ? filled : null;
  };
  var photoCount = function () {
    var kept = form.querySelectorAll('#photo-manager .photo-tile').length
      - form.querySelectorAll('input[name="remove_photos[]"]:checked').length;
    var picker = document.getElementById('photos');
    return kept + (picker && picker.files ? picker.files.length : 0);
  };
  var update = function () {
    var tips = [];
    tips.push({ done: photoCount() > 0, text: 'Add a photo. Listings with photos get far more messages.' });
    var sizeField = document.getElementById('size-field');
    if (visible(sizeField)) {
      var select = sizeField.querySelector('select');
      var other = sizeField.querySelector('.size-other');
      var size = select ? select.value : '';
      var hasSize = size !== '' && (size !== select.options[select.options.length - 1].value || (other && other.value.trim() !== ''));
      tips.push({ done: hasSize, text: 'Add a size, so it shows up for people filtering by size or using “Might fit me”.' });
    }
    var brand = detailState(brandKeys);
    if (brand !== null) tips.push({ done: brand, text: 'Add the brand or maker. People can pick brands from a list on Browse.' });
    var colour = detailState(colourKeys);
    if (colour !== null) tips.push({ done: colour, text: 'Add the colour, so it appears when people filter by colour.' });
    var description = document.getElementById('description');
    if (description) tips.push({ done: description.value.trim().length >= 60, text: 'Say a bit more in the description: fit, flaws, why you\'re letting it go.' });

    list.textContent = '';
    tips.forEach(function (tip) {
      var li = document.createElement('li');
      li.className = tip.done ? 'is-done' : '';
      var label = document.createElement('span');
      label.textContent = tip.text;
      li.appendChild(label);
      if (!tip.done) {
        var sr = document.createElement('span');
        sr.className = 'sr-only';
        sr.textContent = ' (not done yet)';
        label.appendChild(sr);
      } else {
        var srDone = document.createElement('span');
        srDone.className = 'sr-only';
        srDone.textContent = ' (done)';
        label.appendChild(srDone);
      }
      list.appendChild(li);
    });
    box.hidden = tips.length === 0;
  };
  // After the form's own handlers have shown or hidden the fields for the chosen category.
  var later = function () { setTimeout(update, 0); };
  form.addEventListener('input', later);
  form.addEventListener('change', later);
  update();
})();

/* Search suggestions: as people type in a search box, matching categories, brands (with how many
   listings each finds) and listing titles appear underneath (search-suggest.php). Arrow keys move
   through them, Enter opens one, Esc closes the list. Without JavaScript the boxes just search. */
(function () {
  if (!window.fetch || !window.URLSearchParams) return;
  var ICONS = {
    category: '<svg aria-hidden="true" viewBox="0 0 24 24"><rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><rect x="13" y="13" width="7" height="7" rx="1.5"/></svg>',
    brand: '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1.5"/></svg>',
    listing: '<svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>'
  };
  var highlight = function (el, text, query) {
    var i = text.toLowerCase().indexOf(query.toLowerCase());
    if (i < 0 || !query) { el.textContent = text; return; }
    el.appendChild(document.createTextNode(text.slice(0, i)));
    var mark = document.createElement('mark');
    mark.textContent = text.slice(i, i + query.length);
    el.appendChild(mark);
    el.appendChild(document.createTextNode(text.slice(i + query.length)));
  };
  document.querySelectorAll('input.browse-search-input').forEach(function (input, n) {
    var wrap = input.closest('.browse-search');
    if (!wrap) return;
    var listId = 'search-suggest-' + n;
    var list = document.createElement('ul');
    list.className = 'search-suggest';
    list.id = listId;
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', 'Search suggestions');
    list.hidden = true;
    var status = document.createElement('p');
    status.className = 'sr-only';
    status.setAttribute('aria-live', 'polite');
    wrap.appendChild(list);
    wrap.appendChild(status);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', listId);

    var items = [];
    var active = -1;
    var timer = null;
    var controller = null;
    var lastQuery = '';
    var close = function () {
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      setActive(-1);
    };
    var open = function () {
      if (!items.length) return;
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    };
    var setActive = function (i) {
      active = i;
      items.forEach(function (li, j) {
        li.classList.toggle('is-active', j === i);
        li.setAttribute('aria-selected', j === i ? 'true' : 'false');
      });
      if (i >= 0 && items[i]) {
        input.setAttribute('aria-activedescendant', items[i].id);
        if (items[i].scrollIntoView) items[i].scrollIntoView({ block: 'nearest' });
      } else {
        input.removeAttribute('aria-activedescendant');
      }
    };
    var render = function (suggestions, query) {
      list.textContent = '';
      items = [];
      active = -1;
      suggestions.forEach(function (s, i) {
        var li = document.createElement('li');
        li.id = listId + '-' + i;
        li.className = 'search-suggest-item search-suggest-' + s.type;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        var link = document.createElement('a');
        link.href = s.url;
        link.tabIndex = -1;
        var icon = document.createElement('span');
        icon.className = 'search-suggest-icon';
        icon.innerHTML = ICONS[s.type] || ICONS.listing;
        var text = document.createElement('span');
        text.className = 'search-suggest-text';
        var label = document.createElement('span');
        label.className = 'search-suggest-label';
        highlight(label, s.label, query);
        var hint = document.createElement('span');
        hint.className = 'search-suggest-hint';
        hint.textContent = s.hint;
        text.appendChild(label);
        text.appendChild(hint);
        link.appendChild(icon);
        link.appendChild(text);
        if (s.count !== null && s.count !== undefined) {
          var count = document.createElement('span');
          count.className = 'count';
          count.textContent = s.count;
          count.setAttribute('aria-label', s.count + (s.count === 1 ? ' listing' : ' listings'));
          link.appendChild(count);
        }
        li.appendChild(link);
        list.appendChild(li);
        items.push(li);
      });
      status.textContent = items.length ? items.length + (items.length === 1 ? ' suggestion' : ' suggestions') + '. Use the arrow keys to choose.' : '';
      if (items.length && document.activeElement === input) open(); else close();
    };
    var fetchSuggestions = function (query) {
      if (controller) controller.abort();
      controller = window.AbortController ? new AbortController() : null;
      fetch('search-suggest', {
        method: 'POST',
        body: new URLSearchParams({ q: query }),
        headers: { 'Accept': 'application/json' },
        credentials: 'same-origin',
        signal: controller ? controller.signal : undefined
      }).then(function (response) {
        return response.ok ? response.json() : { suggestions: [] };
      }).then(function (data) {
        if (query === lastQuery) render(data.suggestions || [], query);
      }).catch(function () { /* offline or cancelled: leave the box as it is */ });
    };
    input.addEventListener('input', function () {
      var query = input.value.trim();
      lastQuery = query;
      clearTimeout(timer);
      if (query.length < 2) {
        render([], query);
        return;
      }
      timer = setTimeout(function () { fetchSuggestions(query); }, 150);
    });
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        if (!items.length) return;
        ev.preventDefault();
        open();
        var step = ev.key === 'ArrowDown' ? 1 : -1;
        var next = active + step;
        if (next >= items.length) next = -1; // past the end: back to what was typed
        if (next < -1) next = items.length - 1;
        setActive(next);
      } else if (ev.key === 'Enter' && !list.hidden && active >= 0) {
        ev.preventDefault();
        window.location.href = items[active].querySelector('a').href;
      } else if (ev.key === 'Escape' && !list.hidden) {
        ev.preventDefault();
        ev.stopPropagation(); // close just the list, not the dropdown it's in (or Quick exit)
        close();
      }
    });
    input.addEventListener('focus', function () {
      if (input.value.trim() === lastQuery) open();
    });
    input.addEventListener('blur', function () {
      setTimeout(close, 150); // long enough for a click on a suggestion to land
    });
    list.addEventListener('mousedown', function (ev) { ev.preventDefault(); }); // keep the box focused
  });
})();

/* Recently viewed: the last few listings opened in this browser, shown on Browse. Only listing
   ids are kept, in this browser's storage; recently-viewed.php turns them into cards (leaving out
   anything sold or hidden since). Cleared on logging out, on Quick exit, and with "Clear". */
(function () {
  var KEY = 'ee-recently-viewed';
  var LIMIT = 12;
  var store = null;
  try {
    store = window.localStorage;
    store.getItem(KEY);
  } catch (e) {
    store = null;
  }
  if (!store) return;
  var read = function () {
    try {
      var ids = JSON.parse(store.getItem(KEY) || '[]');
      return Array.isArray(ids) ? ids.filter(function (id) { return typeof id === 'number' && id > 0; }) : [];
    } catch (e) {
      return [];
    }
  };
  var write = function (ids) {
    try {
      if (ids.length) store.setItem(KEY, JSON.stringify(ids.slice(0, LIMIT)));
      else store.removeItem(KEY);
    } catch (e) { /* storage full or unavailable */ }
  };
  var viewed = document.querySelector('[data-recently-viewed]');
  if (viewed) {
    var id = parseInt(viewed.getAttribute('data-recently-viewed'), 10);
    if (id > 0) write([id].concat(read().filter(function (other) { return other !== id; })));
  }
  document.querySelectorAll('form[action="logout"]').forEach(function (f) {
    f.addEventListener('submit', function () { write([]); });
  });

  var section = document.getElementById('recently-viewed');
  var list = document.getElementById('recently-viewed-list');
  if (!section || !list || !window.fetch) return;
  var ids = read();
  if (!ids.length) return;
  fetch('recently-viewed', {
    method: 'POST',
    body: new URLSearchParams({ ids: ids.join(',') }),
    headers: { 'Accept': 'application/json' },
    credentials: 'same-origin'
  }).then(function (response) {
    return response.ok ? response.json() : null;
  }).then(function (data) {
    if (!data || !Array.isArray(data.ids)) return;
    write(data.ids); // forget listings that have gone
    if (!data.html) return;
    list.innerHTML = data.html; // cards built by the site itself
    section.hidden = false;
  }).catch(function () { /* offline: leave the row hidden */ });
  var clear = document.getElementById('recently-viewed-clear');
  if (clear) {
    clear.addEventListener('click', function () {
      write([]);
      list.textContent = '';
      section.hidden = true;
      var results = document.getElementById('listings');
      if (results) results.focus();
    });
  }
})();

/* The search dropdown under the magnifier in the header. Without JavaScript the icon links to Browse. */
(function () {
  var toggle = document.getElementById('search-toggle');
  var panel = document.getElementById('search-panel');
  if (!toggle || !panel) return;
  var input = panel.querySelector('input[type="search"]');
  var open = function () {
    panel.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    if (input) { input.focus(); input.select(); }
  };
  var close = function (returnFocus) {
    if (panel.hidden) return;
    panel.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    if (returnFocus) toggle.focus();
  };
  toggle.addEventListener('click', function (ev) {
    if (ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.button === 1) return; // opening the page in a new tab
    ev.preventDefault();
    if (panel.hidden) open(); else close(true);
  });
  document.addEventListener('click', function (ev) {
    if (!panel.hidden && !panel.contains(ev.target) && !toggle.contains(ev.target)) close(false);
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && !panel.hidden) close(true);
  });
  // Leaving the dropdown with Tab closes it, so it never hides what comes next.
  panel.addEventListener('focusout', function (ev) {
    if (ev.relatedTarget && !panel.contains(ev.relatedTarget) && ev.relatedTarget !== toggle) close(false);
  });
})();

/* The account menu under the profile icon. Without JavaScript the icon is a plain link to the Account page. */
(function () {
  var toggle = document.getElementById('account-toggle');
  var panel = document.getElementById('account-panel');
  if (!toggle || !panel) return;
  var open = function (moveFocus) {
    panel.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    var first = panel.querySelector('a');
    if (moveFocus && first) first.focus();
  };
  var openedByHover = false;
  var close = function (returnFocus) {
    if (panel.hidden) return;
    openedByHover = false;
    panel.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    if (returnFocus) toggle.focus();
  };
  toggle.addEventListener('click', function (ev) {
    if (ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.button === 1) return; // opening the page in a new tab
    ev.preventDefault();
    // A click after hovering keeps the menu open (rather than closing what hovering just opened).
    if (panel.hidden || openedByHover) {
      openedByHover = false;
      open(true);
    } else {
      close(true);
    }
  });
  // With a mouse, it also opens when the pointer rests on the icon, and closes shortly after
  // the pointer leaves both the icon and the menu (the delay lets it cross the gap between them).
  var menu = toggle.parentNode;
  var hoverTimer = null;
  if (window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
    menu.addEventListener('mouseenter', function () {
      clearTimeout(hoverTimer);
      if (panel.hidden) {
        openedByHover = true;
        open(false);
      }
    });
    menu.addEventListener('mouseleave', function () {
      clearTimeout(hoverTimer);
      hoverTimer = setTimeout(function () {
        if (!panel.contains(document.activeElement)) close(false);
      }, 250);
    });
  }
  document.addEventListener('click', function (ev) {
    if (!panel.hidden && !panel.contains(ev.target) && !toggle.contains(ev.target)) close(false);
  });
  document.addEventListener('keydown', function (ev) {
    if (panel.hidden) return;
    if (ev.key === 'Escape') {
      close(true);
      return;
    }
    // Up and down arrows move between the links.
    if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
      var links = Array.prototype.slice.call(panel.querySelectorAll('a'));
      var i = links.indexOf(document.activeElement);
      if (i === -1) return;
      ev.preventDefault();
      links[(i + (ev.key === 'ArrowDown' ? 1 : links.length - 1)) % links.length].focus();
    }
  });
  // Leaving the menu with Tab closes it, so it never hides what comes next.
  panel.addEventListener('focusout', function (ev) {
    if (ev.relatedTarget && !panel.contains(ev.relatedTarget) && ev.relatedTarget !== toggle) close(false);
  });
})();

/* Area boxes: as people type, suggest places from the site's own list (place-search.php, which
   searches UK place names kept on this site, so nothing goes to another service). Without
   JavaScript the boxes still offer the suggestions already in the page. */
(function () {
  var list = document.getElementById('area-suggestions');
  if (!list || !window.fetch) return;
  var original = Array.prototype.map.call(list.options, function (o) { return o.value; });
  var timer = null;
  var controller = null;
  var lastQuery = '';
  var fill = function (values) {
    list.textContent = '';
    values.forEach(function (value) {
      var option = document.createElement('option');
      option.value = value;
      list.appendChild(option);
    });
  };
  var search = function (query) {
    if (controller) controller.abort();
    controller = window.AbortController ? new AbortController() : null;
    var body = new URLSearchParams({ q: query });
    fetch('place-search', {
      method: 'POST',
      body: body,
      headers: { 'Accept': 'application/json' },
      credentials: 'same-origin',
      signal: controller ? controller.signal : undefined
    }).then(function (response) {
      return response.ok ? response.json() : { places: [] };
    }).then(function (data) {
      if (query === lastQuery) fill(data.places && data.places.length ? data.places : original);
    }).catch(function () { /* offline or cancelled: keep what's there */ });
  };
  document.addEventListener('input', function (ev) {
    var box = ev.target;
    if (!box || box.getAttribute('list') !== 'area-suggestions') return;
    var query = box.value.trim();
    lastQuery = query;
    clearTimeout(timer);
    if (query.length < 2) {
      fill(original);
      return;
    }
    timer = setTimeout(function () { search(query); }, 200);
  });
})();

/* Help icons: tap or click to keep a note open (hovering and focusing show it through CSS), Esc or a
   click elsewhere closes it, and a note near the edge of the screen is moved back into view. */
(function () {
  var tips = document.querySelectorAll('.help-tip');
  if (!tips.length) return;
  var place = function (tip) {
    var bubble = tip.querySelector('.help-tip-bubble');
    if (!bubble) return;
    tip.style.setProperty('--tip-shift', '0px');
    var rect = bubble.getBoundingClientRect();
    if (!rect.width) return;
    var overRight = rect.right - (document.documentElement.clientWidth - 16);
    var overLeft = 16 - rect.left;
    if (overRight > 0) tip.style.setProperty('--tip-shift', (-overRight) + 'px');
    else if (overLeft > 0) tip.style.setProperty('--tip-shift', overLeft + 'px');
  };
  var closeAll = function (except) {
    Array.prototype.forEach.call(tips, function (tip) {
      if (tip === except) return;
      tip.classList.remove('is-open');
      var button = tip.querySelector('.help-tip-button');
      if (button) button.setAttribute('aria-expanded', 'false');
    });
  };
  Array.prototype.forEach.call(tips, function (tip) {
    var button = tip.querySelector('.help-tip-button');
    if (!button) return;
    var show = function () {
      tip.classList.remove('is-dismissed');
      // Measured once it's showing (after this event, when CSS has applied).
      window.requestAnimationFrame(function () { place(tip); });
    };
    tip.addEventListener('mouseenter', show);
    tip.addEventListener('focusin', show);
    tip.addEventListener('mouseleave', function () { tip.classList.remove('is-dismissed'); });
    button.addEventListener('click', function (ev) {
      ev.preventDefault();
      var open = !tip.classList.contains('is-open');
      closeAll(tip);
      tip.classList.toggle('is-open', open);
      tip.classList.remove('is-dismissed');
      button.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) show();
    });
  });
  document.addEventListener('click', function (ev) {
    if (!ev.target.closest || !ev.target.closest('.help-tip')) closeAll(null);
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') return;
    Array.prototype.forEach.call(tips, function (tip) {
      if (tip.classList.contains('is-open') || tip.matches(':hover') || tip.contains(document.activeElement)) {
        tip.classList.add('is-dismissed');
      }
    });
    closeAll(null);
  });
})();

/* Hide photos until tapped (Accessibility option): the first tap or click on a hidden photo shows
   it (and, in a listing's gallery or a message, the photos with it) instead of opening it. */
(function () {
  var root = document.documentElement;
  var groupFor = function (el) {
    return el.closest('.gallery') || el.closest('.message-photos') || el.closest('.card-photo');
  };
  document.addEventListener('click', function (ev) {
    if (!root.classList.contains('a11y-hidephotos') || !ev.target.closest) return;
    var spot = ev.target.closest('.card-photo, .listing-photo, .thumb, .message-photos a');
    if (!spot || spot.classList.contains('no-photo')) return;
    var group = groupFor(spot);
    if (!group || group.classList.contains('photo-revealed')) return;
    ev.preventDefault();
    ev.stopPropagation();
    group.classList.add('photo-revealed');
  }, true); // before the photo viewer opens
})();

/* Always show help text (Accessibility option): each help note is shown under its heading as
   ordinary text, instead of behind the "?". Switching the option off puts them back. */
(function () {
  var root = document.documentElement;
  var apply = function () {
    var on = root.classList.contains('a11y-helptext');
    document.querySelectorAll('.help-inline').forEach(function (p) { p.remove(); });
    document.querySelectorAll('.help-tip').forEach(function (tip) {
      tip.hidden = false;
      if (!on) return;
      var bubble = tip.querySelector('.help-tip-bubble');
      var heading = tip.closest('h1, h2, h3, h4, legend');
      if (!bubble || !heading) return;
      var p = document.createElement('p');
      p.className = 'help-inline';
      p.innerHTML = bubble.innerHTML; // our own server-escaped text and link
      heading.insertAdjacentElement('afterend', p);
      tip.hidden = true;
    });
  };
  apply();
  document.addEventListener('a11y-change', apply);
})();

/* Read aloud (Accessibility option): buttons that read a listing, a received message or a help page
   aloud with the device's own voice (speechSynthesis), so nothing is sent anywhere. */
(function () {
  if (!('speechSynthesis' in window) || !window.SpeechSynthesisUtterance) return;
  var root = document.documentElement;
  var speaking = null;
  var icon = '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M11 5L6 9H3v6h3l5 4z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13"/></svg>';
  var stop = function () {
    window.speechSynthesis.cancel();
    if (speaking) speaking.querySelector('.read-aloud-label').textContent = speaking.getAttribute('data-label');
    speaking = null;
  };
  var makeButton = function (label, getText, small) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'read-aloud button ghost small';
    b.setAttribute('data-label', label);
    b.innerHTML = icon + '<span class="read-aloud-label"></span>';
    b.querySelector('.read-aloud-label').textContent = label;
    b.addEventListener('click', function () {
      if (speaking === b) { stop(); return; }
      stop();
      var u = new SpeechSynthesisUtterance(getText());
      u.lang = document.documentElement.lang || 'en-GB';
      u.onend = u.onerror = function () { if (speaking === b) stop(); };
      speaking = b;
      b.querySelector('.read-aloud-label').textContent = 'Stop reading';
      window.speechSynthesis.speak(u);
    });
    return b;
  };
  var textOf = function (el) { return el ? el.innerText.replace(/\s+/g, ' ').trim() : ''; };
  var addButtons = function (scope) {
    if (!root.classList.contains('a11y-readaloud')) return;
    // A listing: its title, price, details and description.
    var listing = scope.querySelector ? scope.querySelector('article.listing') : null;
    if (listing && !listing.querySelector('.read-aloud')) {
      var title = listing.querySelector('h1');
      if (title) title.insertAdjacentElement('afterend', makeButton('Read this listing aloud', function () {
        var info = listing.querySelector('.listing-info') || listing;
        return textOf(info).replace(/Read this listing aloud|Stop reading/g, '');
      }));
    }
    // Help, Easy Read and other text pages.
    var prose = scope.querySelector ? scope.querySelector('.policy') : null;
    if (prose && !prose.querySelector('.read-aloud')) {
      var h1 = prose.querySelector('h1');
      if (h1) h1.insertAdjacentElement('afterend', makeButton('Read this page aloud', function () {
        return textOf(prose).replace(/Read this page aloud|Stop reading/g, '');
      }));
    }
    // Messages from the other person.
    (scope.querySelectorAll ? scope.querySelectorAll('.bubble.theirs') : []).forEach(function (bubble) {
      if (bubble.querySelector('.read-aloud')) return;
      var body = bubble.querySelector('.bubble-body');
      var meta = bubble.querySelector('.bubble-meta');
      if (!body && !bubble.querySelector('.message-photos')) return;
      var b = makeButton('Read aloud', function () {
        var alts = Array.prototype.map.call(bubble.querySelectorAll('.message-photos img'), function (img) { return img.alt; });
        return [textOf(meta), textOf(body)].concat(alts).filter(Boolean).join('. ');
      }, true);
      bubble.appendChild(b);
    });
  };
  var removeButtons = function () {
    stop();
    document.querySelectorAll('.read-aloud').forEach(function (b) { b.remove(); });
  };
  addButtons(document);
  document.addEventListener('a11y-change', function () {
    if (root.classList.contains('a11y-readaloud')) addButtons(document); else removeButtons();
  });
  // New messages arriving while the page is open get a button too.
  var thread = document.getElementById('message-thread');
  if (thread && window.MutationObserver) {
    new MutationObserver(function () { addButtons(thread); }).observe(thread, { childList: true });
  }
  window.addEventListener('pagehide', stop);
})();

/* Signed out for being idle: PHP ends a session after a while without a page load. While someone
   is busy on a page (typing a long message, say) it's quietly kept going; if they've been idle,
   they're warned two minutes before, with a button to stay signed in (WCAG 2.2.1). */
(function () {
  var seconds = parseInt(document.body.getAttribute('data-session-seconds') || '0', 10);
  if (!seconds || !window.fetch) return;
  var lastServer = Date.now();
  var lastActivity = 0;
  var box = null;
  var keepEvery = Math.min(seconds / 3, 300) * 1000;       // while active, refresh this often
  var warnAt = Math.max(seconds - 120, seconds * 0.75) * 1000;
  ['keydown', 'input', 'pointerdown', 'wheel', 'touchstart'].forEach(function (type) {
    document.addEventListener(type, function () { lastActivity = Date.now(); }, { passive: true, capture: true });
  });
  var hideBox = function () { if (box) { box.remove(); box = null; } };
  // Any request to the site (checking for new messages, place suggestions...) also keeps the session going.
  var siteFetch = window.fetch;
  window.fetch = function (resource) {
    var sameSite = typeof resource !== 'string' || !/^[a-z]+:\/\//i.test(resource) || resource.indexOf(location.origin) === 0;
    return siteFetch.apply(this, arguments).then(function (response) {
      if (sameSite && response.ok) lastServer = Date.now();
      return response;
    });
  };
  var ping = function () {
    return siteFetch('session-ping', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data.signed_in) {
          lastServer = Date.now();
          hideBox();
        } else {
          showBox(true);
        }
      })
      .catch(function () { /* offline: try again on the next check */ });
  };
  var showBox = function (ended) {
    if (box && box.getAttribute('data-ended') === (ended ? '1' : '0')) return;
    hideBox();
    box = document.createElement('div');
    box.className = 'session-warning';
    box.setAttribute('role', 'alert');
    box.setAttribute('data-ended', ended ? '1' : '0');
    var p = document.createElement('p');
    p.textContent = ended
      ? 'You were signed out because nothing happened for a while. Anything you were typing in a message or listing is kept on this device.'
      : 'You\'ll be signed out soon because nothing has happened for a while.';
    box.appendChild(p);
    if (ended) {
      var a = document.createElement('a');
      a.className = 'button small';
      a.href = 'login?next=' + encodeURIComponent((location.pathname.split('/').pop() || '') + location.search);
      a.textContent = 'Log in again';
      box.appendChild(a);
    } else {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'button small';
      b.textContent = 'Stay signed in';
      b.addEventListener('click', function () { lastActivity = Date.now(); ping(); });
      box.appendChild(b);
    }
    document.body.appendChild(box);
  };
  setInterval(function () {
    var idleFor = Date.now() - lastServer;
    if (lastActivity > lastServer && idleFor > keepEvery) {
      ping();
    } else if (idleFor > seconds * 1000) {
      showBox(true);
    } else if (idleFor > warnAt) {
      showBox(false);
    }
  }, 15000);
})();
