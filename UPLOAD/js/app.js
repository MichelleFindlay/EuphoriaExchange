// Progressive enhancement only: every rule is also enforced on the server.
(function () {
  'use strict';

  // Quick exit: blank the page and replace it in the history with a neutral site,
  // so pressing Back doesn't come back here. Esc twice in a row does the same.
  var exitLink = document.getElementById('quick-exit');
  if (exitLink) {
    var exiting = false;
    var quickExit = function () {
      if (exiting) return;
      exiting = true;
      window.eeExiting = true; // so nothing (like an unsaved-changes question) can hold the exit up
      var url = exitLink.href;
      // Hide the page at once. The tidying up can't stop the exit, even where the browser refuses
      // it (Firefox throws on service workers in private windows or with cookies blocked).
      try { document.title = 'Weather'; document.body.style.display = 'none'; } catch (e) { /* carry on */ }
      try { window.localStorage.removeItem('ee-recently-viewed'); } catch (e) { /* storage unavailable */ }
      try { if (window.eeClearSavedPages) window.eeClearSavedPages(); } catch (e) { /* conversations kept for offline reading */ }
      // In Firefox, Esc is also the browser's Stop key: going straight from the key press gets the
      // new page cancelled by that same press. So go just after it, and again if it was stopped anyway.
      setTimeout(function () { window.location.replace(url); }, 0);
      setTimeout(function () { window.location.replace(url); }, 1200);
    };
    exitLink.addEventListener('click', function (ev) {
      ev.preventDefault();
      quickExit();
    });
    var lastEsc = 0;
    document.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Escape' && ev.key !== 'Esc' && ev.keyCode !== 27) return;
      if (ev.repeat || ev.isComposing) return; // a held key, or closing a typing (IME) box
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
      if (document.querySelector('dialog[open]')) return; // ...and the photo viewer and other pop-ups
      if (document.querySelector('.tb-menu[open]')) return; // ...and a conversation toolbar menu
      if (document.querySelector('.emoji-popover, .composer-panel:not([hidden])')) return; // ...and the emoji, GIF and photo panels
      var now = Date.now();
      if (now - lastEsc < 1000) {
        ev.preventDefault(); // not the browser's own Esc (Stop, in Firefox) as well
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

  // Phones: if the site name doesn't fit between the logo and the icons, show just the logo
  // (the name stays for screen readers). Without JavaScript the name is cut short with "…" instead.
  var brand = document.querySelector('.site-header .brand');
  var brandName = brand && brand.querySelector('.brand-name');
  if (brandName && !brandName.classList.contains('sr-only')) {
    var phone = window.matchMedia ? window.matchMedia('(max-width: 600px)') : null;
    var fitBrand = function () {
      brand.classList.remove('brand-name-clipped');
      if (!phone || !phone.matches) return;
      // Measured with the name showing: wider than its room means it's been cut short.
      if (brandName.scrollWidth > brandName.clientWidth + 1) brand.classList.add('brand-name-clipped');
    };
    var fitQueued = false;
    var queueFit = function () {
      if (fitQueued) return;
      fitQueued = true;
      window.requestAnimationFrame(function () { fitQueued = false; fitBrand(); });
    };
    fitBrand();
    window.addEventListener('resize', queueFit);
    window.addEventListener('load', queueFit); // the logo and fonts can change the room left
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(queueFit);
    // The header's icons can change after load (a badge appearing, the theme button showing).
    var headerInner = brand.parentElement;
    if (window.ResizeObserver && headerInner) {
      var lastHeaderWidth = -1;
      new window.ResizeObserver(function () {
        var w = headerInner.clientWidth;
        if (w !== lastHeaderWidth) { lastHeaderWidth = w; queueFit(); }
      }).observe(headerInner);
    }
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
      if (!state && item.reserved) state = ['reserved', item.reserved_text || 'This item is reserved right now. Your conversation remains available.'];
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
          item.feedback_given ? 1 : 0, item.can_give_feedback ? 1 : 0, item.has_card ? 1 : 0].join(':');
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
        summary.appendChild(document.createTextNode(item.dropoff ? ' offered to leave it by ' + item.starts_at + ' at ' : ' proposed ' + item.starts_at + ' at '));
        var location = document.createElement('strong');
        location.textContent = item.location;
        summary.appendChild(location);
        summary.appendChild(document.createTextNode(' '));
        summary.appendChild(status);
        card.appendChild(summary);
        if (item.meetup_name && !item.dropoff) {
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
        if (item.status === 'accepted' && !item.dropoff) { // same link as messages.php
          var calendarLink = document.createElement('a');
          calendarLink.className = 'button small ghost';
          calendarLink.href = 'meetup-plan-calendar?id=' + item.id;
          calendarLink.textContent = 'Add to calendar';
          card.appendChild(calendarLink);
        }
        if (item.has_card && (item.status === 'pending' || (item.dropoff && item.status === 'accepted'))) { // answered on its card in the chat, as messages.php
          var inChat = document.createElement('p');
          inChat.className = 'meta';
          var inChatLink = document.createElement('a');
          inChatLink.href = '#proposal-' + item.id;
          inChatLink.textContent = item.status === 'pending' && item.recipient_id === Number(panel.dataset.userId) ? 'Accept or decline it in the conversation' : 'See it in the conversation';
          inChat.appendChild(inChatLink);
          card.appendChild(inChat);
        } else if (item.status === 'pending' || item.status === 'accepted') {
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
    // The pin button on a conversation in the list (posts to conversation-action, then comes back here).
    var pinForm = function (item) {
      var form = document.createElement('form');
      form.method = 'post';
      form.action = 'conversation-action';
      form.className = 'inbox-pin';
      [['csrf', messageInbox.dataset.csrf], ['listing_id', item.listing_id], ['with_id', item.other_id],
        ['return', messageInbox.dataset.return || 'messages']].forEach(function (pair) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = pair[0];
        input.value = String(pair[1]);
        form.appendChild(input);
      });
      var button = document.createElement('button');
      button.className = 'inbox-pin-button' + (item.pinned ? ' is-on' : '');
      button.name = 'action';
      button.value = item.pinned ? 'unpin' : 'pin';
      button.setAttribute('aria-pressed', item.pinned ? 'true' : 'false');
      button.title = item.pinned ? 'Unpin' : 'Pin to the top';
      button.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="14" height="14"><path d="M9 3h6l-1 6 4 4H6l4-4-1-6zM12 13v8"/></svg>';
      var label = document.createElement('span');
      label.className = 'sr-only';
      label.textContent = (item.pinned ? 'Unpin' : 'Pin') + ' the conversation with ' + item.display_name;
      button.appendChild(label);
      form.appendChild(button);
      // Mark as read / unread (only something they sent can be unread), as inbox_read_svg() in messages.php.
      if (item.unread || item.sender_id !== Number(messageInbox.dataset.me)) {
        var read = document.createElement('button');
        read.className = 'inbox-pin-button inbox-read-button';
        read.name = 'action';
        read.value = item.unread ? 'read' : 'unread';
        read.title = item.unread ? 'Mark as read' : 'Mark as unread';
        read.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="14" height="14"><path d="'
          + (item.unread ? 'M3 10l9-6 9 6v10H3zM3 10l9 6 9-6' : 'M3 6h13M3 6v12h18v-7M3 6l9 7 4-3M19 7.5a2.5 2.5 0 1 0 0-.01') + '"/></svg>';
        var readLabel = document.createElement('span');
        readLabel.className = 'sr-only';
        readLabel.textContent = (item.unread ? 'Mark the conversation with ' + item.display_name + ' as read' : 'Mark the conversation with ' + item.display_name + ' as unread');
        read.appendChild(readLabel);
        form.appendChild(read);
      }
      return form;
    };
    var renderInbox = function (data) {
      var snapshot = data.threads.map(function (item) {
        return [item.listing_id, item.other_id, item.last_id, item.unread, item.status, item.reserved ? 1 : 0, item.pinned ? 1 : 0, item.muted ? 1 : 0].join(':');
      }).join('|');
      if (messageInbox.dataset.snapshot === snapshot) return;
      // Keep what's ticked (Select) across the redraw.
      var ticked = {};
      messageInbox.querySelectorAll('.inbox-check input:checked').forEach(function (box) { ticked[box.value] = true; });
      var listView = messageInbox.dataset.view;
      var listKeep = (listView === 'archived' || listView === 'snoozed' ? '&view=' + listView : '')
        + (messageInbox.dataset.filter ? '&filter=' + encodeURIComponent(messageInbox.dataset.filter) : '');
      while (messageInbox.firstChild) messageInbox.removeChild(messageInbox.firstChild);
      data.threads.forEach(function (item) {
        var row = document.createElement('li');
        var active = item.listing_id === Number(messageInbox.dataset.activeListingId)
          && item.other_id === Number(messageInbox.dataset.activeOtherId);
        row.className = (item.unread ? 'unread ' : '') + (active ? 'active ' : '') + (item.pinned ? 'pinned ' : '') + (item.muted ? 'muted' : '');
        row.dataset.listing = String(item.listing_id);
        row.dataset.with = String(item.other_id);
        // The tick box for Select, as render_message_inbox() draws it (part of the #inbox-bulk form).
        var check = document.createElement('label');
        check.className = 'inbox-check';
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.name = 'conv[]';
        box.setAttribute('form', 'inbox-bulk');
        box.value = item.listing_id + '-' + item.other_id;
        box.checked = !!ticked[box.value];
        var boxLabel = document.createElement('span');
        boxLabel.className = 'sr-only';
        boxLabel.textContent = 'Select the conversation with ' + item.display_name;
        check.appendChild(box);
        check.appendChild(boxLabel);
        row.appendChild(check);
        var link = document.createElement('a');
        link.href = 'messages?listing=' + item.listing_id + '&with=' + item.other_id + listKeep; // keep the folder/filter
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
        if (item.muted) { // same as mute_svg() in messages.php
          var muteMark = document.createElement('span');
          muteMark.className = 'mute-mark';
          muteMark.title = 'Muted';
          muteMark.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="14" height="14"><path d="M11 5 6 9H2v6h4l5 4zM23 9l-6 6M17 9l6 6"/></svg><span class="sr-only">(muted)</span>';
          who.appendChild(document.createTextNode(' '));
          who.appendChild(muteMark);
        }
        if (item.unread) {
          var badge = document.createElement('span');
          badge.className = 'badge' + (item.muted ? ' is-muted' : '');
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
        if (messageInbox.dataset.view !== 'archived') row.appendChild(pinForm(item)); // as render_message_inbox() draws it
        messageInbox.appendChild(row);
      });
      messageInbox.hidden = data.threads.length === 0;
      messageInbox.dataset.snapshot = snapshot;
      var empty = document.getElementById('messages-empty');
      if (empty) empty.hidden = data.threads.length !== 0;
      markInboxDrafts();
      updateBulkCount();
    };
    // "Draft: …" in place of the preview for a conversation with a reply typed but not sent
    // (the composer keeps it in this browser's storage; see the drafts code below). Not the
    // conversation that's open: its draft is right there in the box.
    var markInboxDrafts = function () {
      if (!messageInbox) return;
      var store = null;
      try { store = window.localStorage; } catch (e) { return; }
      var me = messageInbox.dataset.me;
      messageInbox.querySelectorAll('li[data-listing]').forEach(function (row) {
        if (row.classList.contains('active')) return;
        var preview = row.querySelector('.preview');
        if (!preview || preview.querySelector('.draft-mark')) return;
        var text = '';
        try {
          var saved = JSON.parse(store.getItem('ee-draft:message:' + me + ':l' + row.dataset.listing + 'w' + row.dataset.with) || 'null');
          text = saved && saved.fields && typeof saved.fields.body === 'string' ? saved.fields.body.replace(/\s+/g, ' ').trim() : '';
        } catch (e) { text = ''; }
        if (text === '') return;
        preview.textContent = '';
        var mark = document.createElement('span');
        mark.className = 'draft-mark';
        mark.textContent = 'Draft: ';
        preview.appendChild(mark);
        preview.appendChild(document.createTextNode(text.length > 80 ? text.slice(0, 79) + '\u2026' : text));
        row.classList.add('has-draft');
      });
    };
    // Select: tick several conversations, then Mark read / Archive them together (#inbox-bulk).
    var inboxBulkForm = document.getElementById('inbox-bulk');
    var updateBulkCount = function () {
      var count = document.getElementById('inbox-bulk-count');
      if (!count || !messageInbox) return;
      var n = messageInbox.querySelectorAll('.inbox-check input:checked').length;
      count.textContent = n === 0 ? 'Tick conversations' : n + (n === 1 ? ' conversation' : ' conversations') + ' selected';
      inboxBulkForm.classList.toggle('has-selection', n > 0);
      inboxBulkForm.querySelectorAll('button[name="action"]').forEach(function (b) { b.disabled = n === 0; });
    };
    if (messageInbox && inboxBulkForm) {
      var selectToggle = document.querySelector('.inbox-select-toggle');
      var setSelecting = function (on) {
        messageInbox.classList.toggle('is-selecting', on);
        inboxBulkForm.hidden = !on;
        if (selectToggle) {
          selectToggle.setAttribute('aria-pressed', on ? 'true' : 'false');
          var selectLabel = selectToggle.querySelector('.inbox-select-label');
          if (selectLabel) selectLabel.textContent = on ? 'Done' : 'Select';
        }
        if (!on) messageInbox.querySelectorAll('.inbox-check input:checked').forEach(function (b) { b.checked = false; });
        updateBulkCount();
      };
      if (selectToggle) {
        selectToggle.addEventListener('click', function (ev) {
          ev.preventDefault(); // no reload needed with JavaScript (the link is for without it)
          setSelecting(!messageInbox.classList.contains('is-selecting'));
        });
      }
      messageInbox.addEventListener('change', function (ev) {
        if (ev.target.closest && ev.target.closest('.inbox-check')) updateBulkCount();
      });
      // While selecting, tapping a conversation ticks it rather than opening it.
      messageInbox.addEventListener('click', function (ev) {
        if (!messageInbox.classList.contains('is-selecting')) return;
        var link = ev.target.closest && ev.target.closest('li > a');
        if (!link) return;
        ev.preventDefault();
        var tick = link.parentNode.querySelector('.inbox-check input');
        if (tick) { tick.checked = !tick.checked; updateBulkCount(); }
      });
      updateBulkCount();
    }
    // After the drafts code has tidied (it forgets a reply once it's sent).
    setTimeout(markInboxDrafts, 0);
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
      report: 'M5 21V4h11l-1 4h5l-2 6H5',
      star: 'M12 3l2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3 6.4 20.2l1.1-6.2L3 9.6l6.2-.9z'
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
      var star = document.createElement('form'); // star it to find again (render_star_tool() in PHP)
      star.method = 'post';
      star.action = 'message-action';
      star.className = 'inline star-form';
      hiddenFields(star, [['csrf', csrf], ['action', 'star'], ['message_id', String(message.id)]]);
      var starButton = document.createElement('button');
      starButton.type = 'submit';
      starButton.className = 'bubble-tool star-tool';
      starButton.setAttribute('aria-pressed', 'false');
      toolContent(starButton, 'star', 'Star this message');
      starButton.title = 'Star, to find it again';
      star.appendChild(starButton);
      tools.appendChild(star);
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
      } else if (form.classList.contains('star-form')) {
        ev.preventDefault();
        messageAction(form).then(function (json) {
          var on = !!json.starred;
          var button = form.querySelector('.star-tool');
          button.classList.toggle('is-on', on);
          button.setAttribute('aria-pressed', on ? 'true' : 'false');
          button.title = on ? 'Unstar' : 'Star, to find it again';
          var label = button.querySelector('.sr-only');
          if (label) label.textContent = on ? 'Unstar this message' : 'Star this message';
          if (row) row.classList.toggle('is-starred', on);
        }).catch(function () { /* left as it was */ });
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

    /* An offer card (built by the site: render_offer_card() in lib/listings/offer_lib.php). */
    var offerCardFrom = function (html) {
      var t = document.createElement('template');
      t.innerHTML = html; // the site's own escaped markup
      return t.content.firstElementChild || document.createElement('div');
    };
    /* Offer cards whose offer has moved on (accepted, declined, countered, withdrawn, expired) are
       replaced with their new state. Unchanged cards are left alone, so a half-typed price in
       "Suggest another price" isn't lost. */
    var updateOfferCards = function (cards) {
      document.querySelectorAll('.offer-card[data-offer-id]').forEach(function (card) {
        var fresh = cards[card.getAttribute('data-offer-id')];
        if (fresh && fresh.status !== card.getAttribute('data-offer-status')) {
          card.replaceWith(offerCardFrom(fresh.html));
        }
      });
    };
    /* Meet-up suggestion cards (render_proposal_card() in meetup_lib.php), the same way: one that's
       been accepted, declined or cancelled is swapped for its new state. */
    var updateProposalCards = function (cards) {
      document.querySelectorAll('.proposal-card[data-proposal-id]').forEach(function (card) {
        var fresh = cards[card.getAttribute('data-proposal-id')];
        if (fresh && fresh.status !== card.getAttribute('data-proposal-status')) {
          card.replaceWith(offerCardFrom(fresh.html));
        }
      });
    };
    // An event or place shared as a card (as render_meetup_card() in meetup_lib.php draws it).
    var renderMeetupCard = function (c) {
      var card = document.createElement('div');
      card.className = 'meetup-card' + (c.gone ? ' is-gone' : '');
      if (c.gone) {
        card.textContent = '📍 This event or place is no longer listed.';
        return card;
      }
      var pin = document.createElement('span');
      pin.className = 'meetup-card-pin';
      pin.setAttribute('aria-hidden', 'true');
      pin.textContent = '📍';
      card.appendChild(pin);
      var text = document.createElement('div');
      text.className = 'meetup-card-text';
      var name = document.createElement('p');
      name.className = 'meetup-card-name';
      var strong = document.createElement('strong');
      strong.textContent = c.name;
      var tag = document.createElement('span');
      tag.className = 'tag';
      tag.textContent = c.kind;
      name.appendChild(strong);
      name.appendChild(document.createTextNode(' '));
      name.appendChild(tag);
      text.appendChild(name);
      [['meetup-card-when', c.when], ['meetup-card-where', c.location]].forEach(function (line) {
        if (!line[1]) return;
        var p = document.createElement('p');
        p.className = line[0];
        p.textContent = line[1];
        text.appendChild(p);
      });
      var links = document.createElement('p');
      links.className = 'meetup-card-links';
      if (c.map) {
        var map = document.createElement('a');
        map.href = c.map;
        map.target = '_blank';
        map.rel = 'noopener noreferrer';
        map.setAttribute('data-direct', ''); // the site's own map link: no "leaving" warning
        map.textContent = 'Open map';
        var mapNote = document.createElement('span');
        mapNote.className = 'sr-only';
        mapNote.textContent = ' (opens OpenStreetMap in a new tab)';
        map.appendChild(mapNote);
        links.appendChild(map);
        links.appendChild(document.createTextNode(' · '));
      }
      var details = document.createElement('a');
      details.href = c.link;
      details.textContent = 'Details';
      links.appendChild(details);
      text.appendChild(links);
      card.appendChild(text);
      return card;
    };
    var renderMessages = function (data) {
      if (messageThread) applyChanges(data.changes);
      if (!data.messages.length) return;
      if (messageThread.dataset.starredOnly === '1') return; // showing starred ones only: new ones appear after Show all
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
        if (message.body !== '' && !message.card_only && !message.offer_html && !message.proposal_html) {
          var body = document.createElement('div');
          body.className = 'bubble-body';
          // Web addresses become links, as message_text_html() in PHP (other websites then go via the warning page).
          message.body.split(/(https?:\/\/[^\s<>"]+)/i).forEach(function (part, i) {
            if (i % 2 === 0) { if (part) body.appendChild(document.createTextNode(part)); return; }
            var m = part.match(/^([\s\S]*?)([.,!?;:)\]]*)$/);
            var a = document.createElement('a');
            a.href = m[1];
            a.target = '_blank';
            a.rel = 'nofollow noopener noreferrer';
            a.textContent = m[1];
            body.appendChild(a);
            if (m[2]) body.appendChild(document.createTextNode(m[2]));
          });
          row.appendChild(body);
        }
        if (message.offer_html) row.appendChild(offerCardFrom(message.offer_html));
        if (message.proposal_html) row.appendChild(offerCardFrom(message.proposal_html)); // a meet-up suggestion, answered here
        if (message.link_cards_html) row.appendChild(offerCardFrom(message.link_cards_html)); // listings linked in it
        if (message.meetup) row.appendChild(renderMeetupCard(message.meetup));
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
      if (messageInbox && messageInbox.dataset.filter) payload.set('filter', messageInbox.dataset.filter); // ...and filter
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
        if (data.offer_cards) updateOfferCards(data.offer_cards);
        if (data.proposal_cards) updateProposalCards(data.proposal_cards);
        var offerPanel = document.getElementById('offers');
        if (offerPanel && offerPanel.querySelector('.offer-list') && typeof data.offers_snapshot === 'string'
            && data.offers_snapshot !== offerPanel.getAttribute('data-offers-snapshot')) {
          var notice = document.getElementById('offer-updated');
          if (notice) notice.hidden = false;
        }
        // The list beside a conversation isn't in a conversation's answer (only the inbox page's).
        if (messageInbox && Array.isArray(data.threads)) renderInbox(data);
        updateUnreadBadge(data.unread_count);
        if (pollStatus) pollStatus.hidden = true;
      }).catch(function (err) {
        if (window.console && console.warn) console.warn('Message check failed:', err); // for anyone looking into it
        if (pollStatus) {
          pollStatus.textContent = 'Could not check for new messages. Will try again in 30 seconds.';
          pollStatus.hidden = false;
        }
      }).then(function () {
        polling = false;
      });
    };
    window.setInterval(pollMessages, 30000);

    // While a conversation is open and on screen, a small check every few seconds (typing.php):
    // is the other person typing ("Kit is typing…", if the site has it on), and is there a newer
    // message than the page has? If there is, it's fetched straight away, so new messages show
    // within seconds, however they were sent (typed, a quick reply, a photo, an offer), instead of
    // at the next 30-second check. While typing here, this member says so every few seconds.
    var typingIndicator = document.getElementById('typing-indicator');
    var replyBox = document.querySelector('form.reply textarea[name="body"]');
    if (messageThread) {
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
      if (replyBox && typingIndicator) {
        replyBox.addEventListener('input', function () {
          var now = Date.now();
          if (replyBox.value.trim() === '' || now - lastTypingSent < 4000) return;
          lastTypingSent = now;
          typingPost('start').catch(function () { /* offline */ });
        });
      }
      var showTyping = function (on) {
        if (!typingIndicator) return;
        var was = !typingIndicator.hidden;
        typingIndicator.hidden = !on;
        if (was && !on) pollMessages(); // they've stopped: their message is probably there
      };
      var checking = false;
      window.setInterval(function () {
        if (document.hidden || checking) return;
        checking = true;
        typingPost('check').then(function (data) {
          if (!data) return;
          showTyping(!!data.typing);
          // A message the page hasn't got yet (not while showing starred ones only: they wait for Show all).
          if (typeof data.latest === 'number' && data.latest > Number(messageThread.dataset.lastId || 0)
              && messageThread.dataset.starredOnly !== '1') {
            pollMessages();
          }
        }).catch(function () { /* offline: try again shortly */ }).then(function () { checking = false; });
      }, 4000);
    }
    // Back to the tab, or back online: check now rather than at the next 30-second check.
    document.addEventListener('visibilitychange', function () { if (!document.hidden) pollMessages(); });
    window.addEventListener('online', pollMessages);
    window.addEventListener('pageshow', function (ev) { if (ev.persisted) pollMessages(); });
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

  // Admin: "Use a passkey" to confirm it's you before a sensitive change (instead of the password).
  // In a form's own box, the box goes and Save is ready; in the box at the top, the page reloads.
  document.querySelectorAll('[data-reauth-passkey]').forEach(function (btn) {
    if (!hasPasskeys) return;
    btn.hidden = false;
    var errBox = btn.parentNode.querySelector('.reauth-passkey-error');
    btn.addEventListener('click', function () {
      var csrf = btn.getAttribute('data-csrf');
      if (errBox) errBox.hidden = true;
      btn.disabled = true;
      passkeyApi('reauth-options', csrf).then(function (opts) {
        opts.challenge = b64urlToBuf(opts.challenge);
        credIds(opts.allowCredentials);
        return navigator.credentials.get({ publicKey: opts });
      }).then(function (cred) {
        var r = cred.response;
        return passkeyApi('reauth', csrf, {
          credential: JSON.stringify({
            id: cred.id,
            clientDataJSON: bufToB64url(r.clientDataJSON),
            authenticatorData: bufToB64url(r.authenticatorData),
            signature: bufToB64url(r.signature),
            userHandle: r.userHandle ? bufToB64url(r.userHandle) : ''
          })
        });
      }).then(function (data) {
        // Confirmed for a while: every form on the page can save now.
        if (document.getElementById('admin-reauth')) document.getElementById('admin-reauth').hidden = true;
        document.querySelectorAll('.reauth-field').forEach(function (field) {
          var form = field.closest('form');
          var done = document.createElement('p');
          done.className = 'flash flash-success reauth-done';
          done.setAttribute('role', 'status');
          done.textContent = 'Confirmed with your passkey for ' + (data.minutes || 15) + ' minutes. You can save now.';
          field.parentNode.replaceChild(done, field);
          if (form) form.querySelectorAll('button[type=submit], button:not([type])').forEach(function (b) {
            if (b.form !== form) return; // e.g. a test message button that sends another form
            b.disabled = false;
            b.removeAttribute('aria-describedby');
          });
        });
      }).catch(function (err) {
        btn.disabled = false;
        if (errBox) { errBox.textContent = passkeyMessage(err); errBox.hidden = false; }
      });
    });
  });

  // Browse category menu: click (or hover, with a mouse) a section tab to open it; one open at
  // a time; click outside or press Esc to close. Inside, pointing at (or focusing) a category
  // shows its subcategories; on a touch screen the first tap shows them, a second opens it.
  var catMenus = document.querySelectorAll('.mega-tab');
  if (catMenus.length) {
    var canHover = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    catMenus.forEach(function (menu) {
      var catLinks = menu.querySelectorAll('.mega-cat');
      var showCat = function (link) {
        var slug = link.getAttribute('data-mega-cat');
        catLinks.forEach(function (other) { other.classList.toggle('is-active', other === link); });
        menu.querySelectorAll('.mega-subs').forEach(function (list) {
          list.hidden = list.getAttribute('data-mega-subs') !== slug;
        });
      };
      catLinks.forEach(function (link) {
        if (canHover) link.addEventListener('mouseenter', function () { showCat(link); });
        link.addEventListener('focus', function () { if (canHover) showCat(link); });
        link.addEventListener('click', function (ev) {
          if (!canHover && !link.classList.contains('is-active')) { ev.preventDefault(); showCat(link); }
        });
      });
    });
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
        if ((field.type === 'radio' || field.type === 'checkbox') ? !field.checked : field.value === '') {
          field.disabled = true;
          field.setAttribute('data-filter-off', '');
        }
      });
      // The new results are a new page: until it comes, the cards turn into grey placeholders.
      var results = document.getElementById('listings');
      if (results) { results.classList.add('is-loading'); results.setAttribute('aria-busy', 'true'); }
    });
    // Back to this page from the browser's cache: not loading any more, and the fields usable again.
    window.addEventListener('pageshow', function () {
      var results = document.getElementById('listings');
      if (results) { results.classList.remove('is-loading'); results.removeAttribute('aria-busy'); }
      filterForm.querySelectorAll('[data-filter-off]').forEach(function (field) { field.disabled = false; field.removeAttribute('data-filter-off'); });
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
    flagDuplicatePhotos();
  }
  // The same photo picked twice, or one that's already on the listing: a gentle note on its
  // tile with a button to take it out. Compared by fingerprint (SHA-256, where the browser can),
  // otherwise by name, size and date. The server leaves out any that still get through.
  var dupeCheck = 0;
  function photoFingerprint(file) {
    var fallback = 'f:' + file.name + ':' + file.size + ':' + file.lastModified;
    if (!window.crypto || !crypto.subtle || !file.arrayBuffer) return Promise.resolve([null, fallback]);
    return file.arrayBuffer().then(function (buf) { return crypto.subtle.digest('SHA-256', buf); }).then(function (digest) {
      var hex = Array.prototype.map.call(new Uint8Array(digest), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
      return [hex, fallback];
    }).catch(function () { return [null, fallback]; });
  }
  function flagDuplicatePhotos() {
    var box = document.getElementById('new-photo-alts');
    var note = document.getElementById('photo-dupes');
    if (!box || !note) return;
    var run = ++dupeCheck;
    var tiles = Array.prototype.slice.call(box.querySelectorAll('.photo-tile'));
    Promise.all(tiles.map(function (tile) { return tile.eeFile ? photoFingerprint(tile.eeFile) : Promise.resolve([null, null]); })).then(function (prints) {
      if (run !== dupeCheck) return; // picked again meanwhile
      var known = {};
      document.querySelectorAll('#photo-manager .photo-tile[data-hash]').forEach(function (t) {
        var removing = t.querySelector('input[name="remove_photos[]"]');
        if (!removing || !removing.checked) known[t.getAttribute('data-hash')] = 'on';
      });
      var count = 0;
      tiles.forEach(function (tile, i) {
        var old = tile.querySelector('.photo-dupe-flag');
        if (old) old.remove();
        var hash = prints[i][0];
        var other = prints[i][1];
        var already = (hash && known[hash]) || (other && known[other]);
        if (hash) known[hash] = known[hash] || 'new';
        if (other) known[other] = known[other] || 'new';
        if (!already) return;
        count++;
        var flag = document.createElement('p');
        flag.className = 'photo-dupe-flag';
        flag.textContent = already === 'on' ? 'This looks like a photo that\'s already on the listing. ' : 'You\'ve picked this photo twice. ';
        if (canReorderNew) {
          var drop = document.createElement('button');
          drop.type = 'button';
          drop.className = 'button small ghost';
          drop.textContent = 'Take it out';
          drop.addEventListener('click', function () {
            tile.remove();
            syncNewPhotoFiles(null);
            var left = box.querySelectorAll('.photo-tile').length;
            box.hidden = left === 0;
            flagDuplicatePhotos();
            var countNote = document.getElementById('photos-note');
            if (countNote) countNote.textContent = left ? left + (left === 1 ? ' photo' : ' photos') + ' selected.' : '';
          });
          flag.appendChild(drop);
        }
        tile.insertBefore(flag, tile.querySelector('label'));
      });
      note.hidden = count === 0;
      note.textContent = count === 0 ? '' : (count === 1 ? 'One photo looks like a copy' : count + ' photos look like copies')
        + '. Copies are left out when you save, so you can leave ' + (count === 1 ? 'it' : 'them') + ' or take ' + (count === 1 ? 'it' : 'them') + ' out now.';
    });
  }
  // Ticking "Remove" on a photo that's already there changes what counts as a copy.
  document.addEventListener('change', function (ev) {
    if (ev.target.matches && ev.target.matches('#photo-manager input[name="remove_photos[]"]')) flagDuplicatePhotos();
  });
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
      // Auto-save can turn a new listing into a saved draft, which gives the form a new key:
      // move to it, and forget the "new listing" copy (the server has it now).
      var currentKey = DRAFT_PREFIX + draftForm.getAttribute('data-draft');
      if (currentKey !== key) {
        try { storage.removeItem(key); } catch (e) { /* ignore */ }
        key = currentKey;
      }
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

  // Listing form auto-save (listing-autosave.php): new listings and drafts are saved quietly
  // as a draft about once a minute while they're being changed, and when the page is hidden.
  // Photos aren't sent; they upload when the form itself is saved.
  var autoForm = document.querySelector('form[data-autosave]');
  if (autoForm && window.fetch && window.FormData) {
    var autoStatus = document.getElementById('autosave-status');
    var autoUrl = autoForm.getAttribute('data-autosave');
    var draftId = parseInt(autoForm.getAttribute('data-draft-id'), 10) || 0;
    var autoDirty = false;
    var autoStopped = false;
    var autoPending = null;
    var autoTitle = autoForm.querySelector('#title');
    var setAutoStatus = function (text) { if (autoStatus) autoStatus.textContent = text; };
    var markDirty = function (ev) {
      if (ev.target && ev.target.type === 'file') return;
      autoDirty = true;
    };
    autoForm.addEventListener('input', markDirty);
    autoForm.addEventListener('change', markDirty);

    var autoBody = function () {
      var data = new FormData(autoForm);
      ['photos[]', 'new_photo_alt[]', 'move_photo', 'save_as', 'remove_photos[]', 'photo_rotate', 'photo_order[]'].forEach(function (n) { data.delete(n); });
      data.set('draft_id', String(draftId));
      return data;
    };
    var becameDraft = function (id) {
      draftId = id;
      autoForm.setAttribute('data-draft-id', String(id));
      // The form now saves (and publishes) that draft, rather than making another listing.
      autoForm.setAttribute('action', 'listing-form?id=' + id);
      var base = autoForm.getAttribute('data-draft-base');
      if (base) autoForm.setAttribute('data-draft', base + id);
      if (window.history && history.replaceState) history.replaceState(history.state, '', 'listing-form?id=' + id);
    };
    var autoSave = function (keepalive) {
      if (autoStopped || autoPending || !autoDirty) return autoPending;
      if (!autoTitle || autoTitle.value.trim().length < 3) return null; // a draft needs a title
      autoDirty = false;
      setAutoStatus('Saving draft…');
      autoPending = fetch(autoUrl, {
        method: 'POST', body: autoBody(), credentials: 'same-origin', keepalive: !!keepalive,
        headers: { Accept: 'application/json' }
      }).then(function (res) { return res.json(); }).then(function (json) {
        if (json && json.saved) {
          if (!draftId && json.id) becameDraft(json.id);
          var now = new Date();
          setAutoStatus('Draft saved at ' + now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) + '. Photos are added when you save.');
        } else if (json && json.stop) {
          autoStopped = true;
          setAutoStatus('');
        } else {
          setAutoStatus(json && json.error ? json.error : '');
        }
      }).catch(function () {
        autoDirty = true; // try again next time
        setAutoStatus('Couldn\'t save the draft just now. We\'ll try again.');
      }).then(function () { autoPending = null; });
      return autoPending;
    };
    var autoTimer = setInterval(function () { autoSave(false); }, 60000);
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') autoSave(true);
    });
    // Saving or publishing: wait for an auto-save that's on its way (so a new listing doesn't
    // become two), then send the form to the draft it created.
    var resubmitting = false;
    autoForm.addEventListener('submit', function (ev) {
      clearInterval(autoTimer);
      autoStopped = true;
      if (resubmitting || !autoPending) return;
      ev.preventDefault();
      var submitter = ev.submitter || null;
      autoPending.then(function () {
        resubmitting = true;
        if (autoForm.requestSubmit) autoForm.requestSubmit(submitter && submitter.form === autoForm ? submitter : undefined);
        else autoForm.submit();
      });
    }, true);
  }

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
        if (item.icon && item.icon.length === 2) { // the same icon as the Notifications page (NOTIFICATION_ICONS)
          var icon = document.createElement('span');
          icon.className = 'notify-icon notify-icon-' + String(item.icon[0]).replace(/[^a-z]/g, '');
          icon.setAttribute('aria-hidden', 'true');
          var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
          svg.setAttribute('viewBox', '0 0 24 24');
          svg.setAttribute('width', '18');
          svg.setAttribute('height', '18');
          svg.setAttribute('focusable', 'false');
          var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
          path.setAttribute('d', String(item.icon[1]));
          svg.appendChild(path);
          icon.appendChild(svg);
          button.appendChild(icon);
        }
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
        credentials: 'same-origin',
        keepalive: true // still saved if a message is sent (and the page reloads) straight after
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

  // Drop-offs: warn straight away when the "leave it by" day is one the chosen point is closed
  // (the server refuses it too). data-open-days is a bit for each day, Monday 1 … Sunday 64.
  var dropoffForm = document.querySelector('.dropoff-form');
  if (dropoffForm) {
    var dropoffDate = dropoffForm.querySelector('input[name="leave_by"]');
    var dropoffNote = document.getElementById('dropoff-closed');
    var dayNames = ['Sundays', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays'];
    var checkDropoffDay = function () {
      var point = dropoffForm.querySelector('input[name="dropoff_point"]:checked');
      var closed = '';
      if (point && dropoffDate && /^\d{4}-\d{2}-\d{2}$/.test(dropoffDate.value)) {
        var parts = dropoffDate.value.split('-');
        var weekday = new Date(+parts[0], +parts[1] - 1, +parts[2]).getDay(); // 0 = Sunday
        var bit = 1 << ((weekday + 6) % 7);
        var closedFrom = point.getAttribute('data-closed-from') || '';
        var closedUntil = point.getAttribute('data-closed-until') || '';
        if (closedFrom && closedUntil && dropoffDate.value >= closedFrom && dropoffDate.value <= closedUntil) {
          closed = point.getAttribute('data-name') + ' is ' + (point.getAttribute('data-closed') || 'closed then').replace(/^Closed/, 'closed') + '. Choose a day it\'s open.';
        } else if (!(parseInt(point.getAttribute('data-open-days') || '127', 10) & bit)) {
          closed = point.getAttribute('data-name') + ' is closed on ' + dayNames[weekday] + '. '
            + (point.getAttribute('data-hours') ? point.getAttribute('data-hours') + '. ' : '') + 'Choose a day it\'s open.';
        }
      }
      if (dropoffNote) {
        dropoffNote.textContent = closed;
        dropoffNote.hidden = closed === '';
      }
      if (dropoffDate) dropoffDate.setCustomValidity(closed);
    };
    dropoffForm.addEventListener('change', checkDropoffDay);
    if (dropoffDate) dropoffDate.addEventListener('input', checkDropoffDay);
  }

  // Tooltips (tip_label()): hover and focus show them with CSS. A tap toggles one; inside a link
  // (a card), the first tap only explains the label and the next one follows the link. Esc or a tap
  // anywhere else closes it.
  var closeTips = function (except) {
    document.querySelectorAll('[data-tip].is-open').forEach(function (tip) { if (tip !== except) tip.classList.remove('is-open'); });
  };
  document.addEventListener('click', function (event) {
    var tip = event.target.closest ? event.target.closest('[data-tip]') : null;
    if (!tip) { closeTips(null); return; }
    closeTips(tip);
    if (tip.closest('a') && !tip.classList.contains('is-open')) event.preventDefault();
    tip.classList.toggle('is-open');
  });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && document.querySelector('[data-tip].is-open')) {
      closeTips(null);
      event.stopPropagation(); // not the quick exit
    }
  }, true);

  // Wanted posts: show only the measurements that make sense for the chosen kind of clothing.
  document.querySelectorAll('fieldset[data-measure-follow]').forEach(function (field) {
    var select = document.getElementById(field.getAttribute('data-measure-follow'));
    if (!select) return;
    var map = {};
    try { map = JSON.parse(field.getAttribute('data-measure-for') || '{}'); } catch (e) {}
    var follow = function () {
      var keys = map[select.value] || [];
      field.hidden = keys.length === 0;
      field.querySelectorAll('[data-measure]').forEach(function (box) {
        box.hidden = keys.indexOf(box.getAttribute('data-measure')) === -1;
      });
    };
    select.addEventListener('change', follow);
    follow();
  });

  // Review tab: tick several listings, then approve or reject them together.
  var reviewBulk = document.querySelector('[data-review-bulk]');
  if (reviewBulk) {
    var reviewAll = reviewBulk.querySelector('[data-review-all]');
    var reviewCount = reviewBulk.querySelector('[data-review-count]');
    var reviewItems = function () { return Array.prototype.slice.call(document.querySelectorAll('[data-review-item]')); };
    var reviewUpdate = function () {
      var items = reviewItems();
      var ticked = items.filter(function (box) { return box.checked; }).length;
      reviewCount.textContent = ticked ? ticked + (ticked === 1 ? ' listing' : ' listings') + ' selected' : '';
      reviewBulk.classList.toggle('has-selection', ticked > 0);
      reviewAll.checked = ticked > 0 && ticked === items.length;
      reviewAll.indeterminate = ticked > 0 && ticked < items.length;
      reviewBulk.querySelectorAll('[data-review-needs]').forEach(function (button) { button.disabled = ticked === 0; });
    };
    reviewAll.addEventListener('change', function () {
      reviewItems().forEach(function (box) { box.checked = reviewAll.checked; });
      reviewUpdate();
    });
    document.addEventListener('change', function (event) {
      if (event.target.matches && event.target.matches('[data-review-item]')) reviewUpdate();
    });
    reviewBulk.addEventListener('submit', function (event) {
      var ticked = reviewItems().filter(function (box) { return box.checked; }).length;
      var rejecting = event.submitter && event.submitter.value === 'reject';
      if (rejecting && !window.confirm('Reject ' + ticked + (ticked === 1 ? ' listing' : ' listings') + '? Each lister will be sent your reason.')) {
        event.preventDefault();
      }
    });
    reviewUpdate();
  }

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

  // Keyboard shortcuts in the admin Review and Reports tabs (admin.php shows the hint, which is the
  // switch for this): j/k move between cards, then one key acts on the card that's selected.
  // Nothing happens while typing in a box, or with Ctrl, Alt or Cmd held. Esc is left alone (twice
  // in a row is the quick exit).
  var modHint = document.querySelector('.mod-keys-hint');
  if (modHint) {
    var modCards = Array.prototype.slice.call(document.querySelectorAll('.admin-page .review-card'));
    var modIndex = -1;
    var modSelect = function (i) {
      if (!modCards.length) return;
      modIndex = Math.max(0, Math.min(modCards.length - 1, i));
      modCards.forEach(function (card, n) { card.classList.toggle('is-selected', n === modIndex); });
      var card = modCards[modIndex];
      if (!card.hasAttribute('tabindex')) card.setAttribute('tabindex', '-1');
      card.focus({ preventScroll: true });
      card.scrollIntoView({ block: 'nearest', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    };
    var modButton = function (card, values) {
      for (var v = 0; v < values.length; v++) {
        var btn = card.querySelector('button[name="action"][value="' + values[v] + '"]');
        if (btn) return btn;
        var hidden = card.querySelector('form input[name="action"][value="' + values[v] + '"]');
        if (hidden && hidden.form && hidden.form.querySelector('button')) return hidden.form.querySelector('button');
      }
      return null;
    };
    var modFocus = function (field) {
      if (!field) return false;
      field.focus();
      if (field.setSelectionRange) field.setSelectionRange(field.value.length, field.value.length);
      return true;
    };
    modHint.hidden = !modCards.length;
    document.addEventListener('keydown', function (ev) {
      if (ev.ctrlKey || ev.metaKey || ev.altKey || ev.defaultPrevented) return;
      var t = ev.target;
      if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
      var key = ev.key;
      if (key === '?') {
        modHint.hidden = false;
        modHint.classList.add('is-flashed');
        setTimeout(function () { modHint.classList.remove('is-flashed'); }, 1500);
        ev.preventDefault();
        return;
      }
      if (key === 'j' || key === 'k') {
        // Start from the card the page was sent to (admin?tab=reports#report-12), or the first.
        if (modIndex < 0) {
          var fromHash = location.hash ? modCards.indexOf(document.getElementById(location.hash.slice(1))) : -1;
          modSelect(fromHash >= 0 ? fromHash : 0);
        } else {
          modSelect(modIndex + (key === 'j' ? 1 : -1));
        }
        ev.preventDefault();
        return;
      }
      if (modIndex < 0 || !modCards[modIndex]) return;
      var card = modCards[modIndex];
      var btn = null;
      if (key === 'a') btn = modButton(card, ['approve', 'approve_member', 'approve_bundle', 'approve_org']);
      else if (key === 'c') btn = modButton(card, ['claim_report']);
      else if (key === 'r') btn = modButton(card, ['resolve_report']);
      else if (key === 'd') {
        btn = modButton(card, ['dismiss_report']);
        if (btn && !window.confirm('Dismiss this report?')) { ev.preventDefault(); return; }
      } else if (key === 'n') {
        if (modFocus(card.querySelector('[data-mod-note]') || card.querySelector('textarea[name="team_note"]'))) ev.preventDefault();
        return;
      } else if (key === 'x') {
        if (modFocus(card.querySelector('.reject-form input[name="reason"]'))) ev.preventDefault();
        return;
      }
      if (btn) {
        ev.preventDefault();
        btn.click();
      }
    });
  }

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
    if ($('size-field')) $('size-field').hidden = service; // not on the book form
    // Measurements: only the ones that make sense for this kind of clothing (measure_lib.php).
    var measureField = $('measure-field');
    if (measureField) {
      var measureFor = JSON.parse(measureField.getAttribute('data-measure-for') || '{}');
      var wanted = measureFor[category.value] || [];
      measureField.hidden = wanted.length === 0;
      measureField.querySelectorAll('[data-measure]').forEach(function (box) {
        box.hidden = wanted.indexOf(box.getAttribute('data-measure')) === -1;
      });
    }
    if ($('washed-field')) $('washed-field').hidden = !r.washed;
    // Books (the Booknook): "To borrow", or for sale and borrowable too, for up to a chosen length.
    var lendOption = $('kind-lend-option');
    if (lendOption) {
      lendOption.hidden = !r.lendable;
      if (!r.lendable && k === 'lend') {
        var sell = form.querySelector('input[name="kind"][value="sell"]');
        if (sell) { sell.checked = true; k = 'sell'; }
      }
    }
    if ($('lend-field')) {
      var lendableBox = form.querySelector('input[name="lendable"]');
      $('lend-field').hidden = !r.lendable || !(k === 'sell' || k === 'lend');
      $('lendable-option').hidden = k !== 'sell';
      $('loan-length-field').hidden = !(k === 'lend' || (k === 'sell' && lendableBox && lendableBox.checked));
    }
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
  form.querySelectorAll('input[name="kind"], input[name="lendable"]').forEach(function (el) {
    el.addEventListener('change', update);
  });
  update();

  // "Look up this ISBN": title, author and cover from Open Library (via isbn-lookup.php, so only
  // the ISBN leaves the site). Fills in only what's still empty; the cover is the member's choice.
  var lookupButton = $('isbn-lookup-button');
  if (lookupButton && window.fetch) {
    var lookupBox = lookupButton.closest('.isbn-lookup');
    var isbnInput = lookupBox.parentNode.querySelector('input[name="details[isbn]"]');
    var status = lookupBox.querySelector('.isbn-lookup-status');
    var coverBox = lookupBox.querySelector('.isbn-cover');
    lookupBox.hidden = false;
    var fillIfEmpty = function (field, value) {
      if (field && value && field.value.trim() === '') {
        field.value = value;
        field.dispatchEvent(new Event('input', { bubbles: true }));
      }
    };
    lookupButton.addEventListener('click', function () {
      var isbn = (isbnInput.value || '').replace(/[^0-9Xx]/g, '');
      if (isbn.length !== 10 && isbn.length !== 13) {
        status.textContent = 'Type the 10 or 13 digit ISBN first.';
        isbnInput.focus();
        return;
      }
      status.textContent = 'Looking it up…';
      lookupButton.disabled = true;
      fetch(lookupButton.getAttribute('data-lookup') + '?isbn=' + encodeURIComponent(isbn), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (res) { return res.json(); })
        .then(function (book) {
          if (!book || !book.found) {
            status.textContent = (book && book.message) || 'We couldn\'t find that ISBN. Fill in the details yourself.';
            return;
          }
          fillIfEmpty(form.querySelector('[name="title"]'), book.title);
          fillIfEmpty(form.querySelector('.detail-field:not([hidden]) [name="details[author]"]'), book.author);
          fillIfEmpty(form.querySelector('.detail-field:not([hidden]) [name="details[edition]"]'), [book.publisher, book.year].filter(Boolean).join(', '));
          isbnInput.value = book.isbn;
          status.textContent = 'Found “' + book.title + '”' + (book.author ? ' by ' + book.author : '') + '. Check the details, and add the condition and a description.';
          coverBox.hidden = !book.cover;
          coverBox.querySelector('input[name="isbn_cover"]').value = book.cover || '';
          if (book.preview) coverBox.querySelector('img').src = book.preview; // through the site: pages only load the site's own images
        })
        .catch(function () { status.textContent = 'The lookup didn\'t work just now. Fill in the details yourself, or try again.'; })
        .then(function () { lookupButton.disabled = false; });
    });
  }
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

/* "Need a break?" on My Listings is folded away; a link to #pause opens it. */
(function () {
  var fold = document.querySelector('details.pause-fold');
  if (!fold) return;
  var openIfLinked = function () { if (window.location.hash === '#pause') fold.open = true; };
  openIfLinked();
  window.addEventListener('hashchange', openIfLinked);
})();

/* Admin forms whose changes need the admin's password: the save button is greyed out until
   something is typed in the form's password box. (Without JavaScript, the box is required anyway.) */
(function () {
  document.querySelectorAll('input[data-reauth-input]').forEach(function (box) {
    var form = box.form;
    if (!form) return;
    // Only this form's own buttons (not ones inside it that send another form, like test messages).
    var buttons = Array.prototype.filter.call(form.querySelectorAll('button[type=submit], button:not([type])'), function (b) { return b.form === form; });
    var note = document.getElementById(box.id + '-note');
    var update = function () {
      var empty = box.value === '';
      buttons.forEach(function (b) {
        b.disabled = empty;
        if (note) { if (empty) b.setAttribute('aria-describedby', note.id); else b.removeAttribute('aria-describedby'); }
      });
      if (note) note.hidden = !empty;
    };
    box.addEventListener('input', update);
    update();
  });
})();

/* Reserve: picking someone puts their default end in the "Until" box (the end of the day
   you've agreed to meet, or a few days ahead), unless you've already changed it yourself. */
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('[data-reserve-form]'), function (form) {
    var until = form.querySelector('input[name="reserve_until"]');
    var pick = form.querySelector('select[name="reserve_for"]');
    var typed = form.querySelector('input[name="reserve_for_username"]');
    if (!until) return;
    var touched = false;
    until.addEventListener('input', function () { touched = true; });
    function follow() {
      if (touched) return;
      var source = typed && typed.value.trim() !== '' ? typed : (pick ? pick.options[pick.selectedIndex] : null);
      if (source && source.getAttribute('data-until')) until.value = source.getAttribute('data-until');
    }
    if (pick) pick.addEventListener('change', follow);
    if (typed) typed.addEventListener('input', follow);
  });
})();

/* Account → Sizes: the "Chosen:" line at the top of each section, and each clothing tile's own
   line, keep up as sizes are pressed (bras: each band chosen with each cup chosen, as they're
   saved). One tile open at a time in each section. */
(function () {
  // What's chosen in a section or tile; withAuto adds the sizes set from UK ones.
  var chosenIn = function (scope, withAuto) {
    var values = function (selector) {
      return Array.prototype.map.call(scope.querySelectorAll(selector), function (input) { return input.value; });
    };
    var chosen = values(withAuto ? 'input[type=checkbox]:checked:not([name$="_band[]"]):not([name$="_cup[]"])'
      : 'input[type=checkbox]:checked:not([name$="_band[]"]):not([name$="_cup[]"]):not(:disabled), input[type=checkbox][data-was="1"]:disabled');
    var cups = values('input[name$="_cup[]"]:checked');
    values('input[name$="_band[]"]:checked').forEach(function (band) {
      cups.forEach(function (cup) { chosen.push('UK ' + band + cup); });
    });
    return chosen;
  };
  Array.prototype.forEach.call(document.querySelectorAll('[data-size-profile]'), function (box) {
    var line = box.querySelector('[data-size-chosen]');
    var other = box.querySelector('input[name$="_other"]');
    var tiles = Array.prototype.slice.call(box.querySelectorAll('[data-size-item]'));
    var boxes = Array.prototype.slice.call(box.querySelectorAll('input[type=checkbox]'));
    // Pressing a UK size ticks its equivalents (US, letter size, breast-form cup) and locks them,
    // marked "auto"; taking it off frees them again, as they were.
    var autoSet = function () {
      var from = {};
      var anyBand = !!box.querySelector('input[name$="_band[]"]:checked');
      boxes.forEach(function (cb) {
        if (!cb.checked || cb.disabled || !cb.hasAttribute('data-equiv')) return;
        if (/_cup\[\]$/.test(cb.name) && !anyBand) return; // a cup counts once there's a band
        cb.getAttribute('data-equiv').split('|').forEach(function (label) { if (!from[label]) from[label] = cb.value; });
      });
      boxes.forEach(function (cb) {
        var chip = cb.parentNode;
        var source = from[cb.value];
        var kept = chip.querySelector('input[type=hidden][data-kept]');
        if (source) {
          if (!cb.disabled) {
            cb.setAttribute('data-was', cb.checked ? '1' : '0');
            if (cb.checked && !kept) {
              kept = document.createElement('input');
              kept.type = 'hidden';
              kept.name = cb.name;
              kept.value = cb.value;
              kept.setAttribute('data-kept', '');
              chip.appendChild(kept);
            }
          }
          cb.checked = true;
          cb.disabled = true;
          chip.classList.add('is-auto');
          chip.title = 'Set from ' + source;
        } else if (cb.disabled && chip.classList.contains('is-auto')) {
          cb.disabled = false;
          cb.checked = cb.getAttribute('data-was') === '1';
          cb.removeAttribute('data-was');
          if (kept) chip.removeChild(kept);
          chip.classList.remove('is-auto');
          chip.removeAttribute('title');
        }
      });
    };
    var update = function () {
      autoSet();
      var chosen = chosenIn(box, false);
      if (other) {
        other.value.split(/[,;]+/).forEach(function (term) { term = term.trim(); if (term) chosen.push(term); });
      }
      if (line) line.textContent = chosen.length ? 'Chosen: ' + chosen.join(', ') : 'None chosen yet.';
      if (typeof dialogChosen === 'function') dialogChosen();
      tiles.forEach(function (tile) {
        var inTile = chosenIn(tile === openTile && dialog ? dialog : tile, true); // its sizes are in the pop-up while it's open
        if (other && tile.classList.contains('size-item-other')) { // "Anything else": what's typed
          inTile = other.value.split(/[,;]+/).map(function (t) { return t.trim(); }).filter(Boolean);
        }
        var text = tile.querySelector('[data-size-item-chosen]');
        if (text) text.textContent = inTile.join(', ');
        tile.classList.toggle('has-chosen', inTile.length > 0);
      });
    };
    // Tapping a tile asks for that one in a pop-up, so the tiles stay a tidy grid. (Without
    // JavaScript, or a browser without <dialog>, the tile opens in place instead.)
    var dialog = null;
    if (typeof HTMLDialogElement === 'function' && tiles.length) {
      dialog = document.createElement('dialog');
      dialog.className = 'size-dialog';
      dialog.innerHTML = '<div class="size-dialog-head"><span class="size-dialog-icon" aria-hidden="true"></span>'
        + '<h3 class="size-dialog-title"></h3><button type="button" class="size-dialog-close" aria-label="Close">\u00d7</button></div>'
        + '<p class="size-dialog-chosen" aria-live="polite"></p><div class="size-dialog-body"></div>'
        + '<div class="size-dialog-foot"><button type="button" class="button size-dialog-done">Done</button></div>';
      box.appendChild(dialog); // inside the form, so its tick boxes are saved with everything else
      var openTile = null;
      var dialogBody = dialog.querySelector('.size-dialog-body');
      var closeDialog = function () { if (dialog.open) dialog.close(); };
      dialog.querySelector('.size-dialog-close').addEventListener('click', closeDialog);
      dialog.querySelector('.size-dialog-done').addEventListener('click', closeDialog);
      dialog.addEventListener('click', function (ev) { if (ev.target === dialog) closeDialog(); }); // the backdrop
      // Enter in the "Anything else" box is Done (not saving, or the wizard's next step).
      dialog.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' && ev.target.tagName === 'INPUT') {
          ev.preventDefault();
          ev.stopPropagation();
          if (/_other$/.test(ev.target.name || '')) closeDialog(); // in a calculator, Enter just does nothing
        }
      });
      dialog.addEventListener('close', function () {
        if (!openTile) return;
        var content = dialogBody.firstElementChild;
        if (content) openTile.appendChild(content); // the sizes go back into their tile
        var summary = openTile.querySelector('summary');
        openTile = null;
        update();
        if (summary) summary.focus();
      });
      tiles.forEach(function (tile) {
        var summary = tile.querySelector('summary');
        summary.addEventListener('click', function (ev) {
          ev.preventDefault();
          var content = tile.querySelector('.size-item-body');
          if (!content) return;
          openTile = tile;
          dialog.querySelector('.size-dialog-title').textContent = tile.querySelector('.size-item-name').textContent;
          dialog.querySelector('.size-dialog-icon').innerHTML = tile.querySelector('.size-item-icon').innerHTML;
          dialogBody.appendChild(content);
          update();
          dialog.showModal();
        });
      });
    }
    var dialogChosen = function () {
      if (!dialog || !dialog.open) return;
      var line = dialog.querySelector('.size-dialog-chosen');
      if (openTile && openTile.classList.contains('size-item-other')) { line.textContent = ''; return; } // a text box: nothing to list
      var inDialog = chosenIn(dialog, true);
      line.textContent = inDialog.length ? 'Chosen: ' + inDialog.join(', ') : 'Nothing chosen yet.';
    };
    box.addEventListener('change', update);
    if (other) other.addEventListener('input', update);

    // "How to measure" calculators: measurements in, a size out, and a button to choose it.
    // (They have no names, so the measurements themselves are never sent or saved.)
    var choose = function (selector, label, result) {
      var target = box.querySelector(selector);
      if (!target) { result.textContent = 'That size isn\'t in the list, so use Anything else.'; return; }
      var use = document.createElement('button');
      use.type = 'button';
      use.className = 'button small';
      use.textContent = target.checked ? label + ' is chosen' : 'Choose ' + label;
      use.disabled = target.checked;
      use.addEventListener('click', function () {
        target.checked = true;
        target.dispatchEvent(new Event('change', { bubbles: true }));
        use.textContent = label + ' is chosen';
        use.disabled = true;
      });
      result.appendChild(use);
    };
    var number = function (input) { var n = parseFloat(String(input.value).replace(',', '.')); return isFinite(n) && n > 0 ? n : null; };
    var halfText = function (n) { return n % 1 === 0 ? String(n) : n.toFixed(1); };
    Array.prototype.forEach.call(box.querySelectorAll('[data-bra-calc]'), function (calc) {
      calc.hidden = false;
      var under = calc.querySelector('[data-calc-under]');
      var bust = calc.querySelector('[data-calc-bust]');
      var unit = calc.querySelector('[data-calc-unit]');
      var result = calc.querySelector('[data-calc-result]');
      var cups = ['AA', 'A', 'B', 'C', 'D', 'DD', 'E', 'F', 'FF', 'G', 'GG', 'H'];
      var work = function () {
        result.textContent = '';
        var u = number(under);
        var b = number(bust);
        if (u === null || b === null) return;
        var scale = unit.value === 'cm' ? 1 / 2.54 : 1;
        var band = Math.round(u * scale / 2) * 2;
        var over = Math.max(0, Math.round(b * scale - band));
        if (band < 24 || band > 60 || over >= cups.length) {
          result.textContent = 'That\'s outside the sizes listed here. A fitting will help, and you can type your size under Anything else.';
          return;
        }
        var cup = cups[over];
        result.textContent = 'About UK ' + band + cup + '. ';
        var bandBox = box.querySelector('input[name$="_band[]"][value="' + band + '"]');
        var cupBox = box.querySelector('input[name$="_cup[]"][value="' + cup + '"]');
        if (!bandBox || !cupBox) return;
        var use = document.createElement('button');
        use.type = 'button';
        use.className = 'button small';
        use.textContent = 'Choose ' + band + ' and ' + cup;
        use.addEventListener('click', function () {
          [bandBox, cupBox].forEach(function (cb) {
            if (!cb.checked) { cb.checked = true; cb.dispatchEvent(new Event('change', { bubbles: true })); }
          });
          use.textContent = band + ' and ' + cup + ' are chosen';
          use.disabled = true;
        });
        result.appendChild(use);
      };
      [under, bust, unit].forEach(function (el) { el.addEventListener('input', work); el.addEventListener('change', work); });
    });
    Array.prototype.forEach.call(box.querySelectorAll('[data-shoe-calc]'), function (calc) {
      calc.hidden = false;
      var foot = calc.querySelector('[data-calc-foot]');
      var result = calc.querySelector('[data-calc-result]');
      foot.addEventListener('input', function () {
        result.textContent = '';
        var cm = number(foot);
        if (cm === null) return;
        var uk = Math.round((cm - 19.75) / 0.85 * 2) / 2;
        if (uk < 1 || uk > 15) {
          result.textContent = 'That\'s outside the sizes listed here. Check the length is in centimetres.';
          return;
        }
        var label = 'UK ' + halfText(uk);
        result.textContent = 'About ' + label + '. ';
        choose('input[type=checkbox][value="' + label + '"]', label, result);
      });
    });
  });
})();

/* Account → Sizes: all on one page, with "Start sizing wizard" to go step by step instead:
   clothing, footwear, gear, then "Check and save" (a summary with Change buttons, and Save).
   Next says Skip while a step has nothing chosen; "Show all on one page" leaves the wizard.
   ?wizard=1 starts it straight away. Without JavaScript it's all one page. */
(function () {
  var form = document.querySelector('form[data-size-steps]');
  if (!form) return;
  var sections = Array.prototype.slice.call(form.querySelectorAll('[data-size-profile]'));
  var review = form.querySelector('[data-size-review]');
  var list = form.querySelector('[data-size-review-list]');
  var save = form.querySelector('[data-size-save]');
  if (!sections.length || !review || !list || !save) return;
  var steps = sections.concat([review]);
  var names = sections.map(function (s) {
    var legend = s.querySelector('legend');
    return legend ? legend.textContent.trim() : 'Sizes';
  }).concat(['Check and save']);
  var chosenText = function (section) {
    var line = section.querySelector('[data-size-chosen]');
    return line ? line.textContent.replace(/^Chosen:\s*/, '').trim() : '';
  };
  var hasChoice = function (section) {
    var other = section.querySelector('input[name$="_other"]');
    return !!section.querySelector('input[type=checkbox]:checked') || !!(other && other.value.trim());
  };
  var button = function (text, className) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = className;
    b.textContent = text;
    return b;
  };

  // The way in: a button above the sizes.
  var intro = document.createElement('div');
  intro.className = 'size-wizard-start';
  var startButton = button('Start sizing wizard', 'button');
  var startHint = document.createElement('span');
  startHint.className = 'hint';
  startHint.textContent = 'One kind of size at a time, then check everything before saving.';
  intro.appendChild(startButton);
  intro.appendChild(startHint);
  var tools = form.querySelector('[data-size-tools]'); // next to "How to measure", if it's there
  if (tools) tools.insertBefore(intro, tools.firstChild); else form.insertBefore(intro, sections[0]);

  var progress = document.createElement('ol');
  progress.className = 'size-steps-progress';
  progress.setAttribute('aria-label', 'Sizing wizard steps');
  names.forEach(function (name, n) {
    var li = document.createElement('li');
    li.textContent = name;
    progress.appendChild(li);
  });
  form.insertBefore(progress, sections[0]);

  var nav = document.createElement('div');
  nav.className = 'size-step-nav';
  var back = button('Back', 'button ghost');
  var next = button('Next', 'button');
  var leave = button('Show all on one page', 'button ghost size-wizard-leave');
  nav.appendChild(back);
  nav.appendChild(next);
  nav.appendChild(save);
  nav.appendChild(leave);
  form.appendChild(nav);

  var wizard = false;
  var current = 0;
  var fillReview = function () {
    list.textContent = '';
    sections.forEach(function (section, n) {
      var dt = document.createElement('dt');
      dt.textContent = names[n];
      var dd = document.createElement('dd');
      var text = chosenText(section);
      var span = document.createElement('span');
      span.textContent = text && text !== 'None chosen yet.' ? text : 'None chosen';
      var change = button('Change', 'button small ghost');
      change.setAttribute('aria-label', 'Change ' + names[n].toLowerCase());
      change.addEventListener('click', function () { show(n, true); });
      dd.appendChild(span);
      dd.appendChild(change);
      list.appendChild(dt);
      list.appendChild(dd);
    });
  };
  var label = function () {
    if (wizard && current < sections.length) next.textContent = hasChoice(sections[current]) ? 'Next' : 'Skip';
  };
  var focusOn = function (el) {
    if (!el) return;
    if (!el.hasAttribute('tabindex')) el.setAttribute('tabindex', '-1');
    el.focus();
    form.scrollIntoView({ block: 'start' });
  };
  var show = function (n, focus) {
    current = Math.max(0, Math.min(n, steps.length - 1));
    steps.forEach(function (step, k) { step.hidden = k !== current; });
    Array.prototype.forEach.call(progress.children, function (li, k) {
      li.classList.toggle('is-done', k < current);
      if (k === current) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
    });
    var last = current === steps.length - 1;
    if (last) fillReview();
    back.hidden = current === 0;
    next.hidden = last;
    save.hidden = !last;
    label();
    if (focus) focusOn(last ? review.querySelector('h3') : steps[current].querySelector('legend'));
  };
  var start = function (focus) {
    wizard = true;
    form.classList.add('is-wizard');
    intro.hidden = true;
    progress.hidden = false;
    leave.hidden = false;
    show(0, focus);
  };
  var stop = function () {
    wizard = false;
    form.classList.remove('is-wizard');
    intro.hidden = false;
    progress.hidden = true;
    sections.forEach(function (section) { section.hidden = false; });
    review.hidden = true;
    back.hidden = next.hidden = leave.hidden = true;
    save.hidden = false;
    focusOn(startButton);
  };
  startButton.addEventListener('click', function () { start(true); });
  leave.addEventListener('click', stop);
  back.addEventListener('click', function () { show(current - 1, true); });
  next.addEventListener('click', function () { show(current + 1, true); });
  form.addEventListener('change', label);
  form.addEventListener('input', label);
  // In the wizard, Enter in a text box moves on rather than saving half-way through.
  form.addEventListener('keydown', function (ev) {
    if (wizard && ev.key === 'Enter' && ev.target.tagName === 'INPUT' && current < steps.length - 1) {
      ev.preventDefault();
      show(current + 1, true);
    }
  });
  if (/[?&]wizard=1(&|$)/.test(window.location.search)) {
    start(false);
  } else {
    // All on one page to begin with.
    progress.hidden = true;
    back.hidden = next.hidden = leave.hidden = true;
  }
})();

/* Account → Sizes, "How to measure": a pop-up with a tab for each kind of clothing. Without
   JavaScript the button is a link to the same guide on the Help page. */
(function () {
  var opener = document.querySelector('[data-measure-open]');
  var dialog = document.querySelector('[data-measure-dialog]');
  if (!opener || !dialog || typeof dialog.showModal !== 'function') return;
  var tabs = Array.prototype.slice.call(dialog.querySelectorAll('[data-measure-tab]'));
  var select = function (tab, focus) {
    tabs.forEach(function (t) {
      var on = t === tab;
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
      var panel = document.getElementById(t.getAttribute('aria-controls'));
      if (panel) panel.hidden = !on;
    });
    if (focus) tab.focus();
  };
  tabs.forEach(function (tab, n) {
    tab.addEventListener('click', function () { select(tab, false); });
    tab.addEventListener('keydown', function (ev) {
      var next = null;
      if (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') next = tabs[(n + 1) % tabs.length];
      if (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') next = tabs[(n - 1 + tabs.length) % tabs.length];
      if (ev.key === 'Home') next = tabs[0];
      if (ev.key === 'End') next = tabs[tabs.length - 1];
      if (next) { ev.preventDefault(); select(next, true); }
    });
  });
  opener.addEventListener('click', function (ev) {
    ev.preventDefault();
    dialog.showModal();
  });
  Array.prototype.forEach.call(dialog.querySelectorAll('[data-measure-close]'), function (b) {
    b.addEventListener('click', function () { dialog.close(); });
  });
  dialog.addEventListener('click', function (ev) { if (ev.target === dialog) dialog.close(); }); // the backdrop
  dialog.addEventListener('close', function () { opener.focus(); });
})();

/* Profile QR code: closes on Escape or a click elsewhere; the link box selects itself for copying. */
(function () {
  var qr = document.querySelector('.profile-qr');
  if (!qr) return;
  document.addEventListener('click', function (ev) {
    if (qr.open && !qr.contains(ev.target)) qr.open = false;
  });
  qr.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && qr.open) { qr.open = false; qr.querySelector('summary').focus(); }
  });
  var linkBox = qr.querySelector('.profile-link-copy input');
  if (linkBox) linkBox.addEventListener('focus', function () { linkBox.select(); });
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
    try { if (window.caches) caches.delete('ee-pages').catch(function () { /* not available */ }); } catch (e) { /* not available */ }
    try { // Firefox throws here when service workers are off (private windows, cookies blocked)
      if (navigator.serviceWorker && navigator.serviceWorker.controller) navigator.serviceWorker.controller.postMessage('ee-clear-pages');
    } catch (e) { /* nothing saved, then */ }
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
  document.querySelectorAll('[data-undo-bar]').forEach(function (bar) {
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
  });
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
  var row = form.querySelector('.composer-row');
  // The photo and place panels float above the message box like the GIF picker, so the page
  // doesn't grow; each gets a title and a close button. (Without JavaScript they open in place.)
  var floatPanel = function (panel, title, onClose) {
    panel.classList.add('composer-float');
    if (row) row.insertBefore(panel, row.firstChild);
    var head = document.createElement('div');
    head.className = 'composer-float-head';
    var h = document.createElement('strong');
    h.textContent = title;
    var x = document.createElement('button');
    x.type = 'button';
    x.className = 'composer-float-close';
    x.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="18" height="18"><path d="M6 6l12 12M18 6 6 18"/></svg><span class="sr-only">Close</span>';
    x.addEventListener('click', function () { onClose(); box.focus(); });
    head.appendChild(h);
    head.appendChild(x);
    var summary = panel.querySelector('summary');
    panel.insertBefore(head, summary ? summary.nextSibling : panel.firstChild);
  };

  // Photos, step by step: 1. choose them (several at once; each goes into one of the photo
  // slots the server expects), 2. describe them, then add them to the message or send now.
  var photoToggle = document.getElementById('photo-toggle');
  var photoPanel = document.getElementById('photo-panel');
  if (photoToggle && photoPanel) {
    photoToggle.hidden = false;
    var setPhotos = function (on) {
      if (on) window.eeComposer.closeOthers('photo');
      photoPanel.open = on;
      photoToggle.setAttribute('aria-expanded', on ? 'true' : 'false');
      if (on) photoStep('choose');
    };
    floatPanel(photoPanel, 'Add photos', function () { setPhotos(false); });
    photoPanel.classList.add('photo-steps');
    var rows = Array.prototype.slice.call(photoPanel.querySelectorAll('.message-photo-row'));
    var fileOf = function (r) { return r.querySelector('input[type="file"]'); };
    var chosenRows = function () { return rows.filter(function (r) { var f = fileOf(r); return f.files && f.files.length; }); };
    var count = document.getElementById('photo-count');

    // Step 1: a "Choose photos" button (picks several) and the chosen ones as thumbnails.
    var choose = document.createElement('div');
    choose.className = 'photo-step photo-step-choose';
    var picker = document.createElement('input');
    picker.type = 'file';
    picker.multiple = true;
    picker.accept = 'image/jpeg,image/png,image/webp,image/gif';
    picker.className = 'sr-only';
    picker.tabIndex = -1;
    picker.setAttribute('aria-hidden', 'true');
    var pick = document.createElement('button');
    pick.type = 'button';
    pick.className = 'photo-pick';
    pick.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="28" height="28"><rect x="3" y="5" width="18" height="14" rx="3"/><circle cx="9" cy="10" r="1.6"/><path d="m21 15-4.5-4.5L8 19"/></svg><span class="photo-pick-text">Choose photos</span>';
    var thumbs = document.createElement('ul');
    thumbs.className = 'photo-thumbs';
    choose.appendChild(picker);
    choose.appendChild(pick);
    choose.appendChild(thumbs);
    // Step 2: each chosen photo's description (the rows' own inputs), shown with its thumbnail.
    var describe = document.createElement('div');
    describe.className = 'photo-step photo-step-describe';
    var describeHint = document.createElement('p');
    describeHint.className = 'hint';
    describeHint.textContent = 'Optional: a few words for people who use screen readers, e.g. “The care label, size 14”.';
    describe.appendChild(describeHint);
    rows.forEach(function (r) { describe.appendChild(r); });
    var nav = document.createElement('div');
    nav.className = 'photo-step-nav';
    nav.innerHTML = '<button type="button" class="button small ghost photo-back">Back</button><span class="photo-progress" aria-live="polite"></span>'
      + '<button type="button" class="button small photo-next">Next</button>'
      + '<button type="button" class="button small ghost photo-done">Add to message</button>'
      + '<button type="button" class="button small photo-send">Send now</button>';
    var intro = photoPanel.querySelector(':scope > .hint');
    photoPanel.appendChild(choose);
    photoPanel.appendChild(describe);
    photoPanel.appendChild(nav);
    if (intro) photoPanel.insertBefore(intro, choose);

    var readThumb = function (file, img) {
      if (!window.FileReader || !/^image\//.test(file.type)) return;
      var reader = new FileReader();
      reader.onload = function () { img.src = reader.result; }; // a data: address (the page only loads images from this site or data:)
      reader.readAsDataURL(file);
    };
    var refresh = function () {
      var chosen = chosenRows();
      count.textContent = chosen.length ? String(chosen.length) : '';
      count.hidden = !chosen.length;
      while (thumbs.firstChild) thumbs.removeChild(thumbs.firstChild);
      chosen.forEach(function (r, i) {
        var file = fileOf(r).files[0];
        var li = document.createElement('li');
        var img = document.createElement('img');
        img.alt = '';
        img.setAttribute('data-no-lightbox', '');
        readThumb(file, img);
        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'photo-thumb-remove';
        remove.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="14" height="14"><path d="M6 6l12 12M18 6 6 18"/></svg>';
        var label = document.createElement('span');
        label.className = 'sr-only';
        label.textContent = 'Remove photo ' + (i + 1) + ' (' + file.name + ')';
        remove.appendChild(label);
        remove.addEventListener('click', function () {
          fileOf(r).value = '';
          r.querySelector('input:not([type="file"])').value = '';
          refresh();
          pick.focus();
        });
        li.appendChild(img);
        li.appendChild(remove);
        thumbs.appendChild(li);
        // The thumbnail by its description too.
        var rowImg = r.querySelector('.photo-row-thumb');
        if (!rowImg) {
          rowImg = document.createElement('img');
          rowImg.className = 'photo-row-thumb';
          rowImg.alt = '';
          rowImg.setAttribute('data-no-lightbox', '');
          var legend = r.querySelector('legend');
          r.insertBefore(rowImg, legend ? legend.nextSibling : r.firstChild);
        }
        readThumb(file, rowImg);
      });
      rows.forEach(function (r) { r.classList.toggle('has-photo', chosen.indexOf(r) !== -1); });
      var full = chosen.length >= rows.length;
      pick.disabled = full;
      pick.querySelector('.photo-pick-text').textContent = full ? 'That’s the most for one message'
        : (chosen.length ? 'Add more photos' : 'Choose photos');
      updateNav();
    };
    var step = 'choose';
    var updateNav = function () {
      var some = chosenRows().length > 0;
      nav.querySelector('.photo-back').hidden = step === 'choose';
      nav.querySelector('.photo-next').hidden = step !== 'choose';
      nav.querySelector('.photo-next').disabled = !some;
      nav.querySelector('.photo-done').hidden = step === 'choose';
      nav.querySelector('.photo-send').hidden = step === 'choose';
      nav.querySelector('.photo-progress').textContent = 'Step ' + (step === 'choose' ? 1 : 2) + ' of 2';
    };
    var photoStep = function (name) {
      step = name;
      photoPanel.setAttribute('data-step', name);
      updateNav();
    };
    pick.addEventListener('click', function () {
      // Where the browser can't put several files into separate slots, choose one at a time.
      if (typeof DataTransfer !== 'function') {
        var empty = rows.filter(function (r) { var f = fileOf(r); return !(f.files && f.files.length); })[0];
        if (empty) fileOf(empty).click();
        return;
      }
      picker.click();
    });
    // Puts files (chosen, pasted or dropped) into the empty photo slots; returns how many fitted.
    var addFiles = function (files) {
      var added = 0;
      Array.prototype.forEach.call(files, function (file) {
        if (!/^image\//.test(file.type)) return;
        var empty = rows.filter(function (r) { var f = fileOf(r); return !(f.files && f.files.length); })[0];
        if (!empty) return;
        try {
          var dt = new DataTransfer();
          dt.items.add(file);
          fileOf(empty).files = dt.files;
          added++;
        } catch (e) { /* left for the one-at-a-time way */ }
      });
      refresh();
      return added;
    };
    picker.addEventListener('change', function () {
      addFiles(picker.files);
      picker.value = '';
    });
    // Paste a photo into the message box, or drop one on the message area: the photo steps
    // open with it already added.
    var takeImages = function (files) {
      if (typeof DataTransfer !== 'function') return false;
      var images = Array.prototype.filter.call(files || [], function (f) { return /^image\//.test(f.type); });
      if (!images.length) return false;
      addFiles(images); // if every slot is full, the panel says so
      setPhotos(true);
      return true;
    };
    box.addEventListener('paste', function (ev) {
      var files = ev.clipboardData && ev.clipboardData.files;
      if (files && files.length && takeImages(files)) ev.preventDefault(); // text still pastes as normal
    });
    var dropZone = form;
    var dragDepth = 0;
    var hasFiles = function (ev) {
      return ev.dataTransfer && Array.prototype.indexOf.call(ev.dataTransfer.types || [], 'Files') !== -1;
    };
    dropZone.addEventListener('dragenter', function (ev) {
      if (!hasFiles(ev)) return;
      dragDepth++;
      form.classList.add('is-dropping');
    });
    dropZone.addEventListener('dragover', function (ev) {
      if (!hasFiles(ev)) return;
      ev.preventDefault();
      ev.dataTransfer.dropEffect = 'copy';
    });
    dropZone.addEventListener('dragleave', function (ev) {
      if (!hasFiles(ev)) return;
      dragDepth = Math.max(0, dragDepth - 1);
      if (!dragDepth) form.classList.remove('is-dropping');
    });
    dropZone.addEventListener('drop', function (ev) {
      if (!hasFiles(ev)) return;
      ev.preventDefault();
      dragDepth = 0;
      form.classList.remove('is-dropping');
      takeImages(ev.dataTransfer.files);
    });
    rows.forEach(function (r) { fileOf(r).addEventListener('change', refresh); });
    nav.querySelector('.photo-next').addEventListener('click', function () {
      photoStep('describe');
      var first = chosenRows()[0];
      if (first) first.querySelector('input:not([type="file"])').focus();
    });
    nav.querySelector('.photo-back').addEventListener('click', function () { photoStep('choose'); pick.focus(); });
    nav.querySelector('.photo-done').addEventListener('click', function () { setPhotos(false); box.focus(); });
    nav.querySelector('.photo-send').addEventListener('click', function () {
      setPhotos(false);
      if (form.requestSubmit) form.requestSubmit(send); else form.submit();
    });
    photoToggle.addEventListener('click', function () { setPhotos(!photoPanel.open); });
    window.eeComposer.register('photo', function () { photoPanel.open = false; photoToggle.setAttribute('aria-expanded', 'false'); });
    if (photoPanel.open) { photoToggle.setAttribute('aria-expanded', 'true'); photoStep('choose'); }
    refresh();
  }
  // Share an event or place: the pin opens the list (each choice sends the message with a card).
  var placeToggle = document.getElementById('place-toggle');
  var placePanel = document.getElementById('place-panel');
  if (placeToggle && placePanel) {
    placeToggle.hidden = false;
    var setPlaces = function (on) {
      if (on) window.eeComposer.closeOthers('place');
      placePanel.open = on;
      placeToggle.setAttribute('aria-expanded', on ? 'true' : 'false');
    };
    floatPanel(placePanel, 'Share an event or place', function () { setPlaces(false); });
    placeToggle.addEventListener('click', function () { setPlaces(!placePanel.open); });
    window.eeComposer.register('place', function () { setPlaces(false); });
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
    return !target.closest('.composer-panel, .composer-float, #emoji-toggle, #gif-toggle, #photo-toggle, #place-toggle, .emoji-popover');
  };
  var anyOpen = function () {
    return form.querySelector('.composer-panel:not([hidden])') || (photoPanel && photoPanel.open) || (placePanel && placePanel.open);
  };
  // (Clicks on the page only: choosing files opens the system's picker, which isn't a click outside.)
  document.addEventListener('click', function (ev) {
    if (ev.target.isConnected && outside(ev.target) && anyOpen()) window.eeComposer.closeOthers('');
  });
  document.addEventListener('focusin', function (ev) {
    if (outside(ev.target) && ev.target !== box && anyOpen()) window.eeComposer.closeOthers('');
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
    if (form.querySelector('.composer-panel:not([hidden])') || (photoPanel && photoPanel.open) || (placePanel && placePanel.open)) {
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
  // A book (but not films and games) gets tips about books.
  var bookCategory = box.getAttribute('data-book-category') || '';
  var isBook = function () {
    var category = form.querySelector('[name="category"]');
    var value = category ? category.value : '';
    return bookCategory !== '' && value.indexOf(bookCategory + '/') === 0 && value !== bookCategory + '/films';
  };
  var update = function () {
    var tips = [];
    var book = isBook();
    tips.push({ done: photoCount() > 0, text: book
      ? 'Add a photo of the cover. Books with a cover stand out on the shelf.'
      : 'Add a photo. Listings with photos get far more messages.' });
    var sizeField = document.getElementById('size-field');
    if (visible(sizeField)) {
      var select = sizeField.querySelector('select');
      var other = sizeField.querySelector('.size-other');
      var size = select ? select.value : '';
      var hasSize = size !== '' && (size !== select.options[select.options.length - 1].value || (other && other.value.trim() !== ''));
      tips.push({ done: hasSize, text: 'Add a size, so it shows up for people filtering by size or using “Fits me”.' });
    }
    var brand = detailState(brandKeys);
    if (brand !== null) tips.push({ done: brand, text: book
      ? 'Add the author, so people searching for them find it.'
      : 'Add the brand or maker. People can pick brands from a list on Browse.' });
    if (book) {
      var isbn = detailState(['isbn']);
      if (isbn !== null) tips.push({ done: isbn, text: 'Add the ISBN, so people know exactly which edition it is.' });
    }
    var colour = detailState(colourKeys);
    if (colour !== null) tips.push({ done: colour, text: 'Add the colour, so it appears when people filter by colour.' });
    var description = document.getElementById('description');
    if (description) tips.push({ done: description.value.trim().length >= 60, text: book
      ? 'Say a bit more about your copy: its condition, any notes in the margins or wear, and why you loved it.'
      : 'Say a bit more in the description: fit, flaws, why you\'re letting it go.' });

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
      if (!suggestions.length) list.hidden = true;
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
    // While waiting, and nothing is showing yet, three grey placeholder rows hold the space.
    var showSuggestPlaceholders = function () {
      if (!list.hidden && items.length) return; // keep the last suggestions until the new ones come
      list.textContent = '';
      for (var p = 0; p < 3; p++) {
        var row = document.createElement('li');
        row.className = 'search-suggest-item suggest-skeleton';
        row.setAttribute('aria-hidden', 'true');
        row.innerHTML = '<span class="skeleton skeleton-icon"></span><span class="skeleton skeleton-line"></span>';
        list.appendChild(row);
      }
      if (document.activeElement === input) list.hidden = false;
    };
    var fetchSuggestions = function (query) {
      showSuggestPlaceholders();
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
      }).catch(function (error) {
        // offline: take the placeholders away (cancelled: a newer request is on its way)
        if (!error || error.name !== 'AbortError') render([], query);
      });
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
  // Grey placeholder cards hold the row's space while the cards load.
  var placeholders = '';
  for (var p = 0; p < Math.min(ids.length, 6); p++) {
    placeholders += '<div class="card-wrap card-skeleton" aria-hidden="true"><span class="skeleton skeleton-photo"></span>'
      + '<span class="skeleton skeleton-line"></span><span class="skeleton skeleton-line short"></span></div>';
  }
  list.innerHTML = placeholders;
  list.setAttribute('aria-busy', 'true');
  section.hidden = false;
  var noRecent = function () { list.textContent = ''; section.hidden = true; list.removeAttribute('aria-busy'); };
  fetch('recently-viewed', {
    method: 'POST',
    body: new URLSearchParams({ ids: ids.join(',') }),
    headers: { 'Accept': 'application/json' },
    credentials: 'same-origin'
  }).then(function (response) {
    return response.ok ? response.json() : null;
  }).then(function (data) {
    if (!data || !Array.isArray(data.ids)) { noRecent(); return; }
    write(data.ids); // forget listings that have gone
    if (!data.html) { noRecent(); return; }
    list.innerHTML = data.html; // cards built by the site itself
    list.removeAttribute('aria-busy');
    section.hidden = false;
  }).catch(noRecent); // offline: no row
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

/* "Meet up" in the conversation toolbar opens the meet-up plans in a popup, step by step:
   1. where (one of the site's events, or somewhere else), 2. when and where (somewhere else only),
   3. a note, with a summary, then send. Existing plans are shown first, with "Suggest a meet-up".
   Without JavaScript (or without <dialog>), the link goes to the section on the page, where the
   steps all show at once. */
(function () {
  var open = document.getElementById('meetup-open');
  var plans = document.getElementById('meetup-plans');
  var section = document.getElementById('meetup-proposals');
  if (!open || !plans || !section) return;
  var dialog = document.createElement('dialog');
  if (typeof dialog.showModal !== 'function') {
    open.addEventListener('click', function () { plans.open = true; });
    return;
  }
  dialog.className = 'meetup-dialog';
  dialog.setAttribute('aria-labelledby', 'meetup-plans-title');
  var close = document.createElement('button');
  close.type = 'button';
  close.className = 'meetup-dialog-close';
  close.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="20" height="20"><path d="M6 6l12 12M18 6 6 18"/></svg><span class="sr-only">Close</span>';
  dialog.appendChild(close);
  dialog.appendChild(section); // the same section (and ids), so live updates to the plans still work
  document.body.appendChild(dialog);
  plans.hidden = true;
  section.classList.add('is-stepped');
  open.setAttribute('role', 'button');
  open.setAttribute('aria-haspopup', 'dialog');

  var form = document.getElementById('meetup-proposal-form');
  var start = document.getElementById('meetup-start');
  var startWrap = start && start.parentNode;
  var steps = form ? Array.prototype.slice.call(form.querySelectorAll('.meetup-step')) : [];
  var summary = document.getElementById('meetup-summary');
  var nav = null;
  var current = -1;

  var chosen = function () {
    var radio = form && form.querySelector('input[name="meetup_id"]:checked');
    return radio ? radio : null;
  };
  var customChosen = function () {
    var radio = chosen();
    return !form.querySelector('input[name="meetup_id"]') || (radio && radio.value === '0');
  };
  // The steps that apply: "when and where" only for somewhere else.
  var activeSteps = function () {
    return steps.filter(function (step) { return step.dataset.customOnly !== '1' || customChosen(); });
  };
  var hasPlans = function () { return !!section.querySelector('.meetup-proposal'); };

  var setRequired = function () {
    ['proposal-time', 'proposal-location'].forEach(function (id) {
      var field = document.getElementById(id);
      if (field) field.required = !!customChosen();
    });
  };
  var fillSummary = function () {
    if (!summary) return;
    var radio = chosen();
    var text = '';
    if (radio && radio.value !== '0') {
      text = radio.getAttribute('data-summary') || '';
    } else {
      var when = document.getElementById('proposal-time');
      var where = document.getElementById('proposal-location');
      if (when && when.value) {
        var d = new Date(when.value);
        text = isNaN(d) ? when.value : d.toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
      }
      if (where && where.value.trim()) text += (text ? ', ' : '') + where.value.trim();
    }
    summary.textContent = text ? 'You’re suggesting: ' + text : '';
    summary.hidden = !text;
  };

  var buildNav = function () {
    nav = document.createElement('div');
    nav.className = 'meetup-step-nav';
    var back = document.createElement('button');
    back.type = 'button';
    back.className = 'button ghost meetup-back';
    back.textContent = 'Back';
    var progress = document.createElement('p');
    progress.className = 'meetup-progress';
    progress.setAttribute('aria-live', 'polite');
    var next = document.createElement('button');
    next.type = 'button';
    next.className = 'button meetup-next';
    next.textContent = 'Next';
    nav.appendChild(back);
    nav.appendChild(progress);
    nav.appendChild(next);
    form.appendChild(nav);
    back.addEventListener('click', function () {
      if (current > 0) showStep(current - 1);
      else if (hasPlans()) showPlans();
    });
    next.addEventListener('click', function () {
      var step = activeSteps()[current];
      var fields = step ? step.querySelectorAll('input, select, textarea') : [];
      for (var i = 0; i < fields.length; i++) {
        if (!fields[i].checkValidity()) { fields[i].reportValidity(); return; }
      }
      showStep(current + 1);
    });
  };

  var showStep = function (index) {
    if (!form) return;
    setRequired();
    var list = activeSteps();
    index = Math.max(0, Math.min(index, list.length - 1));
    current = index;
    section.dataset.view = 'steps';
    if (startWrap) startWrap.hidden = true;
    steps.forEach(function (step) { step.hidden = step !== list[index]; });
    if (!nav) buildNav();
    nav.querySelector('.meetup-back').hidden = index === 0 && !hasPlans();
    nav.querySelector('.meetup-next').hidden = index === list.length - 1;
    nav.querySelector('.meetup-progress').textContent = 'Step ' + (index + 1) + ' of ' + list.length;
    if (index === list.length - 1) fillSummary();
    var legend = list[index].querySelector('legend');
    if (legend) {
      legend.tabIndex = -1;
      legend.focus();
    }
  };
  var showPlans = function () {
    section.dataset.view = 'plans';
    steps.forEach(function (step) { step.hidden = true; });
    if (nav) nav.hidden = true;
    if (startWrap) startWrap.hidden = false;
    var title = document.getElementById('meetup-plans-title');
    if (title) title.focus();
  };
  if (start) start.addEventListener('click', function () { if (nav) nav.hidden = false; showStep(0); });
  if (form) {
    form.addEventListener('change', function (event) {
      if (event.target.name === 'meetup_id') setRequired();
    });
  }

  var show = function () {
    if (!dialog.open) dialog.showModal();
    open.classList.add('is-open');
    open.setAttribute('aria-expanded', 'true');
    if (hasPlans() || !form) {
      showPlans();
    } else {
      if (nav) nav.hidden = false;
      showStep(0);
    }
  };
  open.setAttribute('aria-expanded', 'false');
  open.addEventListener('click', function (event) {
    event.preventDefault();
    show();
  });
  close.addEventListener('click', function () { dialog.close(); });
  // A click on the dimmed background closes it too.
  dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
  dialog.addEventListener('close', function () {
    open.classList.remove('is-open');
    open.setAttribute('aria-expanded', 'false');
    open.focus();
  });
  // Esc closes the popup, not the whole site (the quick exit listens for Esc too).
  dialog.addEventListener('keydown', function (event) { if (event.key === 'Escape') event.stopPropagation(); });
  if (/^#meetup-(plans|proposals)$/.test(window.location.hash)) show();
})();

/* "Make an offer" in the conversation toolbar: the price box gets the cursor when it opens, and
   the listing page's "Make an offer" link (…#make-offer) opens it straight away. */
(function () {
  var menu = document.getElementById('make-offer');
  if (!menu) return;
  var input = document.getElementById('tb-offer-amount');
  menu.addEventListener('toggle', function () { if (menu.open && input) input.focus(); });
  if (window.location.hash === '#make-offer') {
    menu.open = true;
    menu.scrollIntoView({ block: 'nearest' });
  }
})();

// Search buttons (Messages, beside the filter chips; Browse, at the end of the category bar).
// Opening one puts the cursor in the box; Esc or a click elsewhere closes it (unless something new has been typed).
(function () {
  document.querySelectorAll('.message-search-toggle, .browse-search-toggle').forEach(function (toggle) {
    var box = toggle.querySelector('input[type=search]');
    toggle.addEventListener('toggle', function () {
      if (toggle.open && box) box.focus();
    });
    toggle.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Escape' || !toggle.open) return;
      ev.stopPropagation(); // not the quick-exit double Esc
      toggle.open = false;
      toggle.querySelector('summary').focus();
    });
    document.addEventListener('click', function (ev) {
      if (toggle.open && !toggle.contains(ev.target) && (!box || box.value.trim() === '' || box.value === box.defaultValue)) toggle.open = false;
    });
  });
})();

// Undo send: a message waits a few seconds in this browser before it goes, with an Undo button,
// so nothing reaches the other member (and nobody is notified) if it's taken back. Without
// JavaScript it sends straight away.
(function () {
  var form = document.querySelector('form.reply');
  var box = form && form.querySelector('textarea[name="body"]');
  if (!form || !box || !form.requestSubmit) return;
  var UNDO_SECONDS = 5;
  var passing = false;
  var pending = null;
  var hasContent = function (submitter) {
    if (submitter && submitter.name && submitter.value) return true; // a quick reply or "On my way"
    if (box.value.trim() !== '') return true;
    var gif = form.querySelector('input[name="gif_id"]');
    if (gif && gif.value) return true;
    return Array.prototype.some.call(form.querySelectorAll('input[type="file"]'), function (f) { return f.files && f.files.length; });
  };
  var cancel = function () {
    if (!pending) return;
    clearInterval(pending.timer);
    pending.bar.remove();
    form.classList.remove('is-sending-soon');
    pending = null;
  };
  document.addEventListener('submit', function (ev) {
    if (ev.target !== form || ev.defaultPrevented) return;
    if (passing) { passing = false; return; } // the countdown finished: send it
    if (pending) { ev.preventDefault(); return; } // already counting down
    var submitter = ev.submitter && ev.submitter.form === form ? ev.submitter : null;
    if (!hasContent(submitter)) return; // nothing to send: let the server say so
    ev.preventDefault();
    var left = UNDO_SECONDS;
    var bar = document.createElement('div');
    bar.className = 'undo-send';
    var text = document.createElement('span');
    text.setAttribute('role', 'status');
    var undo = document.createElement('button');
    undo.type = 'button';
    undo.className = 'button small';
    undo.textContent = 'Undo';
    var now = document.createElement('button');
    now.type = 'button';
    now.className = 'button small ghost';
    now.textContent = 'Send now';
    bar.appendChild(text);
    bar.appendChild(undo);
    bar.appendChild(now);
    var row = form.querySelector('.composer-row');
    form.insertBefore(bar, row || form.firstChild);
    form.classList.add('is-sending-soon');
    var go = function () {
      cancel();
      passing = true;
      form.requestSubmit(submitter || undefined);
    };
    var tick = function () {
      text.textContent = 'Sending in ' + left + '…';
      if (left-- <= 0) go();
    };
    pending = { bar: bar, timer: setInterval(tick, 1000) };
    text.textContent = 'Sending in ' + left + '…';
    left--;
    undo.addEventListener('click', function () {
      cancel();
      text.textContent = '';
      box.focus();
    });
    now.addEventListener('click', go);
  });
  // Esc in the message box while it's waiting: the same as Undo.
  box.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && pending) {
      ev.stopPropagation(); // not the quick-exit double Esc
      cancel();
    }
  });
})();

// Conversations: "Add a private note" in the More menu opens the note box here, no reload.
(function () {
  var note = document.getElementById('private-note');
  if (!note) return;
  var open = function () {
    note.hidden = false;
    note.open = true;
    var more = document.querySelector('.tb-more');
    if (more) more.open = false;
    note.scrollIntoView({ block: 'nearest' });
    var input = note.querySelector('textarea');
    if (input) input.focus();
  };
  document.addEventListener('click', function (ev) {
    var link = ev.target.closest && ev.target.closest('[data-open-note]');
    if (!link) return;
    ev.preventDefault();
    open();
  });
  if (note.open) {
    var input = note.querySelector('textarea');
    if (input) input.focus();
  }
  // Esc closes it (and hides it again if there's no note yet).
  note.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') return;
    ev.stopPropagation(); // not the quick-exit double Esc
    note.open = false;
    if (note.querySelector('.private-note-edit').textContent.trim() === 'Add') note.hidden = true;
  });
})();

// Links to other websites added after the page loaded (e.g. map links on meet-up cards that
// arrive while a conversation is open) go through the warning page too, as route_external_links()
// does for the page itself. Not the Exit site button, which must leave at once.
(function () {
  document.addEventListener('click', function (ev) {
    if (ev.defaultPrevented || ev.button !== 0) return;
    var link = ev.target.closest && ev.target.closest('a[href]');
    if (!link || link.id === 'quick-exit' || link.hasAttribute('data-direct')) return;
    var url;
    try { url = new URL(link.href, window.location.href); } catch (e) { return; }
    if ((url.protocol !== 'http:' && url.protocol !== 'https:') || url.hostname === window.location.hostname) return;
    ev.preventDefault();
    var warning = 'leaving?to=' + encodeURIComponent(url.href);
    if (link.target === '_blank' || ev.ctrlKey || ev.metaKey || ev.shiftKey) {
      window.open(warning, '_blank', 'noopener');
    } else {
      window.location.href = warning;
    }
  });
  // "Stay on the site" goes back to the page the link was on, when there is one.
  var back = document.querySelector('[data-leaving-back]');
  if (back && window.history.length > 1 && document.referrer.indexOf(window.location.origin) === 0) {
    back.addEventListener('click', function (ev) {
      ev.preventDefault();
      window.history.back();
    });
  }
})();

// Admin → Settings: warn before leaving a form with changes that haven't been saved, and say so
// beside its save button. Never in the way of the quick exit.
(function () {
  var forms = document.querySelectorAll('form[data-unsaved-warn]');
  if (!forms.length) return;
  var dirty = [];
  var leavingBySaving = false;
  var mark = function (form) {
    if (dirty.indexOf(form) !== -1) return;
    dirty.push(form);
    form.classList.add('is-unsaved');
    var save = form.querySelector('button[type="submit"]:not([form])');
    if (save && !form.querySelector('.unsaved-note')) {
      var note = document.createElement('p');
      note.className = 'unsaved-note';
      note.setAttribute('role', 'status');
      note.textContent = 'You have unsaved changes.';
      save.parentNode.insertBefore(note, save);
    }
  };
  forms.forEach(function (form) {
    var changed = function (ev) {
      var field = ev.target;
      if (!field || !field.name || field.hasAttribute('data-reauth-input') || field.type === 'hidden') return;
      mark(form);
    };
    form.addEventListener('input', changed);
    form.addEventListener('change', changed);
    form.addEventListener('submit', function (ev) {
      leavingBySaving = true;
      // ...unless something stopped this submit (a confirm box answered No): then it's still unsaved.
      setTimeout(function () { if (ev.defaultPrevented) leavingBySaving = false; }, 0);
    });
  });
  window.addEventListener('beforeunload', function (ev) {
    if (!dirty.length || leavingBySaving || window.eeExiting) return;
    ev.preventDefault();
    ev.returnValue = ''; // older browsers need this to ask; they show their own wording
    return '';
  });
})();

// Admin → Settings: the search box finds a setting as you type ("discord", "invite") and Enter
// goes to the first match. Without JavaScript, the same box searches on the server.
(function () {
  var box = document.querySelector('[data-settings-find-input]');
  var list = document.getElementById('settings-find-results');
  if (!box || !list) return;
  var items = Array.prototype.slice.call(list.querySelectorAll('li[data-find]'));
  var none = list.querySelector('[data-settings-find-none]');
  var filter = function () {
    var words = box.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
    var shown = 0;
    items.forEach(function (li) {
      var text = li.getAttribute('data-find');
      var match = words.length > 0 && words.every(function (w) { return text.indexOf(w) !== -1; });
      li.hidden = !match;
      if (match) shown++;
    });
    list.hidden = words.length === 0;
    if (none) none.hidden = words.length === 0 || shown > 0;
    return shown;
  };
  box.addEventListener('input', filter);
  box.form.addEventListener('submit', function (ev) {
    if (!filter()) { ev.preventDefault(); return; } // nothing matches: the message says so
    var first = items.filter(function (li) { return !li.hidden; })[0].querySelector('a');
    ev.preventDefault();
    window.location.href = first.href;
  });
})();

/* The Booknook (bookshelf.php): on touch screens there's no hover, so the first tap on a spine shows
   its card (cover, author, status) and the second opens the book. Tapping elsewhere, or Escape,
   closes it. With a mouse or keyboard, hover and focus show the card (CSS) and a click opens it. */
(function () {
  var shelves = document.querySelectorAll('.shelf-row');
  if (!shelves.length) return;
  var open = null;
  var close = function () {
    if (open) open.classList.remove('is-open');
    open = null;
  };
  var lastPointer = 'mouse';
  document.addEventListener('pointerdown', function (ev) { lastPointer = ev.pointerType || 'mouse'; }, true);
  Array.prototype.forEach.call(shelves, function (shelf) {
    shelf.addEventListener('click', function (ev) {
      var spine = ev.target.closest('.spine');
      if (!spine || lastPointer !== 'touch') return;
      var book = spine.closest('.shelf-book');
      if (book === open) return; // second tap: follow the link
      ev.preventDefault();
      close();
      book.classList.add('is-open');
      open = book;
    });
  });
  document.addEventListener('click', function (ev) {
    if (open && !ev.target.closest('.shelf-book.is-open')) close();
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') close();
  });
})();

/* The Booknook's cat (bookshelf_cat() in book_lib.php). Point at it and it half wakes; press and
   stroke its fur and it purrs (a soft purr, made here with Web Audio, starts only when you stroke
   it); tap its face and it wakes up and chomps, then settles back to sleep. Mouse, pen and touch. */
(function () {
  // Remembered on this device for the offline page (offline.html), which can't ask the server.
  var siteCat = document.documentElement.getAttribute('data-site-cat');
  try {
    if (siteCat === 'off') localStorage.setItem('ee-cat-off', '1');
    else if (siteCat === 'on') localStorage.removeItem('ee-cat-off');
  } catch (e) { /* storage blocked: the offline page just shows the cat */ }

  var cats = document.querySelectorAll('[data-cat]');
  if (!cats.length) return;
  var stillPlease = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // One gentle purr for the page: brown noise, low-passed, pulsing about 25 times a second.
  var audio = null;
  function purrSound(on) {
    var AC = window.AudioContext || window.webkitAudioContext;
    if (!AC) return;
    if (!audio) {
      if (!on) return;
      var ctx = new AC();
      var length = ctx.sampleRate * 2;
      var buffer = ctx.createBuffer(1, length, ctx.sampleRate);
      var data = buffer.getChannelData(0);
      var last = 0;
      for (var i = 0; i < length; i++) {
        last = (last + 0.02 * (Math.random() * 2 - 1)) / 1.02;
        data[i] = last * 3.5;
      }
      var noise = ctx.createBufferSource();
      noise.buffer = buffer;
      noise.loop = true;
      var filter = ctx.createBiquadFilter();
      filter.type = 'lowpass';
      filter.frequency.value = 220;
      var pulse = ctx.createGain();
      pulse.gain.value = 0.5;
      var lfo = ctx.createOscillator();
      lfo.frequency.value = 25;
      var lfoDepth = ctx.createGain();
      lfoDepth.gain.value = 0.5;
      lfo.connect(lfoDepth).connect(pulse.gain);
      var volume = ctx.createGain();
      volume.gain.value = 0;
      noise.connect(filter).connect(pulse).connect(volume).connect(ctx.destination);
      noise.start();
      lfo.start();
      audio = { ctx: ctx, volume: volume };
    }
    if (audio.ctx.state === 'suspended') audio.ctx.resume();
    audio.volume.gain.setTargetAtTime(on ? 0.35 : 0, audio.ctx.currentTime, on ? 0.12 : 0.25);
  }

  Array.prototype.forEach.call(cats, function (cat) {
    var face = cat.querySelector('[data-cat-face]');
    var stroking = false;
    var lastX = 0;
    var lastY = 0;
    var travelled = 0;
    var purrTimer = null;
    var wakeTimers = [];

    function awake() { return cat.classList.contains('is-awake'); }
    function stopPurring() {
      clearTimeout(purrTimer);
      cat.classList.remove('is-purring');
      purrSound(false);
    }
    function purr() {
      if (awake()) return;
      cat.classList.add('is-purring', 'is-peeking');
      purrSound(true);
      clearTimeout(purrTimer);
      purrTimer = setTimeout(stopPurring, 900); // stops soon after the stroking does
    }
    function wake() {
      stopPurring();
      wakeTimers.forEach(clearTimeout);
      cat.classList.remove('is-peeking', 'is-chomping');
      cat.classList.add('is-awake');
      wakeTimers = [
        setTimeout(function () { cat.classList.add('is-chomping'); }, 350),
        setTimeout(function () { cat.classList.remove('is-chomping'); }, 1700),
        setTimeout(function () { cat.classList.remove('is-awake'); }, 3600) // and back to sleep
      ];
    }

    cat.addEventListener('pointerenter', function () {
      if (!awake()) cat.classList.add('is-peeking');
    });
    // Point at its mouth and it licks the pointer.
    var mouth = cat.querySelector('[data-cat-mouth]');
    if (mouth) {
      mouth.addEventListener('pointerenter', function () { cat.classList.add('is-licking', 'is-peeking'); });
      mouth.addEventListener('pointerleave', function () { cat.classList.remove('is-licking'); });
    }
    // A cat inside a label (the outfit previews in admin → Settings): clicking it plays with the
    // cat, and doesn't tick or untick the box.
    if (cat.closest('label')) {
      cat.addEventListener('click', function (ev) { ev.preventDefault(); });
    }
    cat.addEventListener('pointerleave', function () {
      cat.classList.remove('is-licking');
      if (!stroking) cat.classList.remove('is-peeking');
    });
    // Tap its tail and it swishes it about for a moment.
    var tail = cat.querySelector('[data-cat-tail]');
    var flickTimer = null;
    function flick() {
      cat.classList.add('is-flicking', 'is-peeking');
      clearTimeout(flickTimer);
      flickTimer = setTimeout(function () { cat.classList.remove('is-flicking'); }, 1800);
    }

    // Rub an ear and it leans into your hand, eyes shut, purring.
    var rubbing = false;
    var rubTimer = null;
    function rubEar(side) {
      clearTimeout(rubTimer);
      cat.classList.remove('rub-left', 'rub-right');
      cat.classList.add('is-ear-rub', 'rub-' + side);
      purr();
    }
    function stopRub() {
      clearTimeout(rubTimer);
      rubTimer = setTimeout(function () { cat.classList.remove('is-ear-rub', 'rub-left', 'rub-right'); }, 1200);
    }

    cat.addEventListener('pointerdown', function (ev) {
      var ear = ev.target.closest ? ev.target.closest('[data-cat-ear]') : null;
      if (ear && cat.contains(ear) && !awake()) {
        ev.preventDefault();
        rubbing = true;
        rubEar(ear.getAttribute('data-cat-ear'));
        if (cat.setPointerCapture) cat.setPointerCapture(ev.pointerId);
        return;
      }
      if (face && face.contains(ev.target)) {
        ev.preventDefault();
        wake();
        return;
      }
      if (tail && tail.contains(ev.target)) {
        ev.preventDefault();
        flick();
        return;
      }
      stroking = true;
      travelled = 0;
      lastX = ev.clientX;
      lastY = ev.clientY;
      cat.classList.add('is-stroking', 'is-peeking');
      if (cat.setPointerCapture) cat.setPointerCapture(ev.pointerId);
    });
    cat.addEventListener('pointermove', function (ev) {
      if (rubbing) {
        purr(); // keeps purring while the rubbing goes on
        return;
      }
      if (!stroking) return;
      travelled += Math.abs(ev.clientX - lastX) + Math.abs(ev.clientY - lastY);
      lastX = ev.clientX;
      lastY = ev.clientY;
      if (travelled > 24) purr(); // a real stroke, not a wobble
    });
    function endStroke(ev) {
      if (rubbing) {
        rubbing = false;
        stopRub();
        return;
      }
      if (!stroking) return;
      stroking = false;
      cat.classList.remove('is-stroking');
      if (ev.type === 'pointercancel' || (ev.pointerType !== 'mouse')) cat.classList.remove('is-peeking');
    }
    cat.addEventListener('pointerup', endStroke);
    cat.addEventListener('pointercancel', endStroke);
    // A cat that says hello (a book just put on the shelf) wakes and chomps once.
    if (cat.hasAttribute('data-cat-greet') && !stillPlease) setTimeout(wake, 700);
  });

  // Leaving the page silences it.
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) purrSound(false);
  });
})();

/* Photo tidy-up: before uploading, each new photo on the listing form gets a "Tidy up" button that
   opens a small editor to brighten it, straighten it (a few degrees either way, zooming in so no
   corners are left empty) and crop it. Everything happens on the device; nothing is sent anywhere
   until the listing is saved, and then only the tidied copy. GIFs and animations are left alone.
   Without JavaScript (or a browser that can't do this) photos are sent as they are. */
(function () {
  var box = document.getElementById('new-photo-alts');
  var input = document.getElementById('photos');
  if (!box || !input || !window.HTMLDialogElement || !HTMLCanvasElement.prototype.toBlob || !window.DataTransfer) return;
  try { new DataTransfer(); } catch (e) { return; }
  var OUT_EDGE = 2000;   // like the shrinking before upload: the server makes the final 1600px copy
  var VIEW_EDGE = 640;   // the preview

  var dialog = document.createElement('dialog');
  dialog.className = 'photo-editor';
  dialog.setAttribute('aria-labelledby', 'photo-editor-title');
  dialog.innerHTML =
    '<form method="dialog" class="photo-editor-form">'
    + '<h2 id="photo-editor-title">Tidy up this photo</h2>'
    + '<canvas class="photo-editor-canvas" role="img" aria-label="Preview of the tidied photo"></canvas>'
    + '<div class="photo-editor-controls">'
    + '<div class="photo-editor-row"><label for="pe-bright">Brightness</label>'
    + '<input id="pe-bright" type="range" min="-50" max="50" step="1" value="0" aria-describedby="pe-bright-out">'
    + '<output id="pe-bright-out" for="pe-bright">0</output>'
    + '<button type="button" class="button small ghost" data-pe="auto">Auto</button></div>'
    + '<div class="photo-editor-row"><label for="pe-angle">Straighten</label>'
    + '<input id="pe-angle" type="range" min="-15" max="15" step="0.5" value="0" aria-describedby="pe-angle-out">'
    + '<output id="pe-angle-out" for="pe-angle">0°</output></div>'
    + '<fieldset class="photo-editor-crop"><legend>Crop</legend>'
    + ['top', 'bottom', 'left', 'right'].map(function (side) {
        return '<div class="photo-editor-row"><label for="pe-' + side + '">' + side.charAt(0).toUpperCase() + side.slice(1) + '</label>'
          + '<input id="pe-' + side + '" type="range" min="0" max="40" step="1" value="0" data-crop="' + side + '" aria-describedby="pe-' + side + '-out">'
          + '<output id="pe-' + side + '-out" for="pe-' + side + '">0%</output></div>';
      }).join('')
    + '<button type="button" class="button small ghost" data-pe="square">Make it square</button></fieldset>'
    + '</div>'
    + '<p class="hint">Only on this device: nothing is uploaded until you save the listing.</p>'
    + '<div class="photo-editor-actions">'
    + '<button type="button" class="button ghost" data-pe="reset">Start again</button>'
    + '<button type="button" class="button ghost" data-pe="cancel">Cancel</button>'
    + '<button type="button" class="button" data-pe="use">Use this photo</button>'
    + '</div></form>';
  document.body.appendChild(dialog);
  var canvas = dialog.querySelector('canvas');
  var $pe = function (id) { return dialog.querySelector('#pe-' + id); };
  var state = null; // {tile, file, img}

  var settings = function () {
    return {
      bright: +$pe('bright').value, angle: +$pe('angle').value,
      top: +$pe('top').value / 100, bottom: +$pe('bottom').value / 100, left: +$pe('left').value / 100, right: +$pe('right').value / 100
    };
  };
  // Brightness as a gentle curve (whites stay white): -50 … 50 maps to a gamma of 0.5 … 2.
  var lut = function (bright) {
    var g = Math.pow(2, bright / 50);
    var table = new Uint8ClampedArray(256);
    for (var i = 0; i < 256; i++) table[i] = Math.round(255 * Math.pow(i / 255, 1 / g));
    return table;
  };
  // Draws the photo, straightened and cropped, with its longest edge at most maxEdge.
  var render = function (target, maxEdge) {
    var s = settings();
    var img = state.img;
    var w = img.naturalWidth, h = img.naturalHeight;
    var rad = Math.abs(s.angle) * Math.PI / 180;
    // Zoom in just enough that the turned photo still fills its frame.
    var zoom = Math.max(Math.cos(rad) + Math.sin(rad) * h / w, Math.cos(rad) + Math.sin(rad) * w / h);
    var cropW = w * Math.max(0.1, 1 - s.left - s.right);
    var cropH = h * Math.max(0.1, 1 - s.top - s.bottom);
    var scale = Math.min(1, maxEdge / Math.max(cropW, cropH));
    target.width = Math.max(1, Math.round(cropW * scale));
    target.height = Math.max(1, Math.round(cropH * scale));
    var ctx = target.getContext('2d');
    ctx.save();
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, target.width, target.height);
    ctx.scale(scale, scale);
    // The crop's centre, measured on the photo, goes to the middle of the canvas.
    var cx = w * (s.left + (1 - s.left - s.right) / 2);
    var cy = h * (s.top + (1 - s.top - s.bottom) / 2);
    ctx.translate(cropW / 2, cropH / 2);
    ctx.rotate(s.angle * Math.PI / 180);
    ctx.scale(zoom, zoom);
    ctx.translate(w / 2 - cx, h / 2 - cy);
    ctx.drawImage(img, -w / 2, -h / 2, w, h);
    ctx.restore();
    if (s.bright !== 0) {
      var data = ctx.getImageData(0, 0, target.width, target.height);
      var table = lut(s.bright);
      var px = data.data;
      for (var i = 0; i < px.length; i += 4) {
        px[i] = table[px[i]]; px[i + 1] = table[px[i + 1]]; px[i + 2] = table[px[i + 2]];
      }
      ctx.putImageData(data, 0, 0);
    }
  };
  var update = function () {
    var s = settings();
    $pe('bright-out').textContent = (s.bright > 0 ? '+' : '') + s.bright;
    $pe('angle-out').textContent = (s.angle > 0 ? '+' : '') + s.angle + '°';
    ['top', 'bottom', 'left', 'right'].forEach(function (side) { $pe(side + '-out').textContent = $pe(side).value + '%'; });
    if (state) render(canvas, VIEW_EDGE);
  };
  var reset = function () {
    ['bright', 'angle', 'top', 'bottom', 'left', 'right'].forEach(function (id) { $pe(id).value = 0; });
    update();
  };
  // Auto: lift (or calm) the photo so its average brightness sits near the middle.
  var autoBright = function () {
    var probe = document.createElement('canvas');
    probe.width = 64; probe.height = 64;
    var pctx = probe.getContext('2d');
    pctx.drawImage(state.img, 0, 0, 64, 64);
    var px = pctx.getImageData(0, 0, 64, 64).data;
    var sum = 0;
    for (var i = 0; i < px.length; i += 4) sum += (0.2126 * px[i] + 0.7152 * px[i + 1] + 0.0722 * px[i + 2]) / 255;
    var mean = Math.min(0.95, Math.max(0.05, sum / (px.length / 4)));
    var g = Math.log(mean) / Math.log(0.5);          // the gamma that takes the mean to 0.5
    $pe('bright').value = Math.round(Math.max(-50, Math.min(50, 50 * Math.log(g) / Math.LN2)));
    update();
  };
  var square = function () {
    var w = state.img.naturalWidth, h = state.img.naturalHeight;
    var trim = Math.min(40, Math.round(Math.abs(w - h) / Math.max(w, h) * 50));
    $pe('top').value = $pe('bottom').value = h > w ? trim : 0;
    $pe('left').value = $pe('right').value = w > h ? trim : 0;
    update();
  };
  var close = function () {
    var tile = state && state.tile;
    state = null;
    if (dialog.open) dialog.close();
    var opener = tile && tile.querySelector('[data-tidy-photo]');
    if (opener) opener.focus();
  };
  var use = function () {
    var file = state.file;
    var type = /^image\/(png|webp)$/.test(file.type) ? file.type : 'image/jpeg';
    var out = document.createElement('canvas');
    render(out, OUT_EDGE);
    var tile = state.tile;
    out.toBlob(function (blob) {
      if (!blob) { close(); return; }
      var name = file.name.replace(/\.[^.]+$/, '') + (blob.type === 'image/png' ? '.png' : blob.type === 'image/webp' ? '.webp' : '.jpg');
      var tidied = new File([blob], name, { type: blob.type, lastModified: Date.now() });
      tile.eeFile = tidied;
      var list = new DataTransfer();
      box.querySelectorAll('.photo-tile').forEach(function (t) { if (t.eeFile) list.items.add(t.eeFile); });
      input.files = list.files;
      var preview = tile.querySelector('img');
      if (preview) {
        if (preview.dataset.objectUrl) URL.revokeObjectURL(preview.dataset.objectUrl);
        preview.dataset.objectUrl = URL.createObjectURL(tidied);
        preview.src = preview.dataset.objectUrl;
      }
      var opener = tile.querySelector('[data-tidy-photo]');
      if (opener) opener.textContent = 'Tidy up again';
      var note = document.getElementById('photos-note');
      if (note) note.textContent = 'Photo tidied. It will be uploaded like this when you save.';
      close();
    }, type, 0.88);
  };

  dialog.addEventListener('input', update);
  dialog.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-pe]');
    if (!btn || !state) return;
    var what = btn.getAttribute('data-pe');
    if (what === 'auto') autoBright();
    else if (what === 'square') square();
    else if (what === 'reset') reset();
    else if (what === 'cancel') close();
    else if (what === 'use') use();
  });
  // Esc closes the editor, not the whole site (the quick exit listens for Esc too).
  dialog.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') ev.stopPropagation(); });
  dialog.addEventListener('cancel', function (ev) { ev.preventDefault(); close(); });

  var open = function (tile) {
    var file = tile.eeFile;
    if (!file) return;
    var url = URL.createObjectURL(file);
    var img = new Image();
    img.onload = function () {
      state = { tile: tile, file: file, img: img };
      reset();
      dialog.showModal();
      $pe('bright').focus();
    };
    img.onerror = function () { URL.revokeObjectURL(url); };
    img.src = url;
  };
  // A button on each new photo that can be tidied (stills only; GIFs keep their animation).
  var addButtons = function () {
    box.querySelectorAll('.photo-tile').forEach(function (tile) {
      if (!tile.eeFile || tile.querySelector('[data-tidy-photo]') || !/^image\/(jpeg|png|webp)$/.test(tile.eeFile.type)) return;
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'button small ghost photo-tidy';
      btn.setAttribute('data-tidy-photo', '');
      btn.textContent = 'Tidy up';
      var label = tile.querySelector('label');
      tile.insertBefore(btn, label);
    });
    box.querySelectorAll('[data-tidy-photo]').forEach(function (btn, i) {
      btn.setAttribute('aria-label', btn.textContent + ': new photo ' + (i + 1));
    });
  };
  box.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-tidy-photo]');
    if (btn) open(btn.closest('.photo-tile'));
  });
  new MutationObserver(addButtons).observe(box, { childList: true });
  addButtons();
})();

/* Browse: more listings as you scroll, until there are no more. The page links stay without
   JavaScript. A "Show more" button does the same by keyboard (and is pressed for you as it comes
   into view). Going back to Browse from a listing puts the loaded listings and the scroll back. */
(function () {
  var pager = document.querySelector('[data-more-pages]');
  var grid = document.getElementById('browse-grid');
  if (!pager || !grid || !window.fetch) return;
  var status = document.getElementById('browse-more-status');
  var total = parseInt(pager.getAttribute('data-total') || '0', 10);
  var shown = parseInt(pager.getAttribute('data-shown') || '0', 10);
  var next = pager.getAttribute('data-next');
  var loading = false;
  var KEY = 'ee-browse-more';
  var here = location.pathname + location.search;
  var pages = []; // the extra pages fetched so far, so "back" can fetch them again
  // Only a path on this site (not "//elsewhere" or "javascript:") is ever fetched.
  var ownPath = function (u) { return typeof u === 'string' && u.charAt(0) === '/' && u.charAt(1) !== '/' && u.charAt(1) !== '\\'; };
  var fetchCards = function (u) {
    return fetch(u + (u.indexOf('?') === -1 ? '?' : '&') + 'format=cards', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) { return response.ok ? response.json() : Promise.reject(); });
  };

  pager.textContent = '';
  pager.classList.add('more-pager');
  var count = document.createElement('p');
  count.className = 'meta more-count';
  var button = document.createElement('button');
  button.type = 'button';
  button.className = 'button ghost more-button';
  pager.appendChild(count);
  pager.appendChild(button);

  var label = function (n) { return n + (n === 1 ? ' listing' : ' listings'); };
  var update = function () {
    count.textContent = next ? 'Showing ' + shown + ' of ' + label(total) : (total > 0 ? 'That\'s everything: ' + label(total) + '.' : '');
    button.hidden = !next;
    button.textContent = 'Show more listings';
  };

  var placeholders = function (n) {
    var html = '';
    for (var i = 0; i < n; i++) {
      html += '<div class="card-wrap card-skeleton" aria-hidden="true" data-more-skeleton><span class="skeleton skeleton-photo"></span>'
        + '<span class="skeleton skeleton-line"></span><span class="skeleton skeleton-line short"></span></div>';
    }
    return html;
  };

  var load = function (byHand) {
    if (!next || loading) return;
    loading = true;
    grid.setAttribute('aria-busy', 'true');
    grid.insertAdjacentHTML('beforeend', placeholders(Math.min(6, total - shown)));
    var url = next;
    fetchCards(url)
      .then(function (data) {
        pages.push(url);
        grid.querySelectorAll('[data-more-skeleton]').forEach(function (s) { s.remove(); });
        var before = grid.children.length;
        grid.insertAdjacentHTML('beforeend', data.html || ''); // cards built by the site itself
        shown = data.shown || grid.children.length;
        total = data.total || total;
        next = data.next || null;
        update();
        if (status) status.textContent = 'Showing ' + shown + ' of ' + label(total) + '.';
        // By keyboard: on to the first new listing, so nobody has to tab back down.
        if (byHand && grid.children[before]) {
          var first = grid.children[before].querySelector('a.card');
          if (first) first.focus();
        }
      })
      .catch(function () {
        grid.querySelectorAll('[data-more-skeleton]').forEach(function (s) { s.remove(); });
        button.hidden = false;
        button.textContent = 'Couldn\'t load more. Try again';
        if (watcher) watcher.disconnect(); // offline: wait for a tap rather than trying again and again
      })
      .then(function () {
        loading = false;
        grid.removeAttribute('aria-busy');
        // On a tall screen the new cards may not fill it: keep going while the end is still in view.
        if (next && watcher && button.textContent.indexOf('Show') === 0 && pager.getBoundingClientRect().top < window.innerHeight + 800) load(false);
      });
  };

  button.addEventListener('click', function () { load(true); });

  // Back from a listing: the listings already loaded and the place on the page, from this tab.
  // Only the page addresses are kept, never markup: the cards come from the site again.
  var saved = null;
  try {
    saved = JSON.parse(sessionStorage.getItem(KEY) || 'null');
    sessionStorage.removeItem(KEY);
  } catch (e) { /* storage unavailable */ }
  if (saved && saved.url === here && Date.now() - saved.at < 30 * 60 * 1000
      && Array.isArray(saved.pages) && saved.pages.length && saved.pages.length <= 50 && saved.pages.every(ownPath)) {
    loading = true;
    grid.setAttribute('aria-busy', 'true');
    saved.pages.reduce(function (chain, u) {
      return chain.then(function () {
        return fetchCards(u).then(function (data) {
          pages.push(u);
          grid.insertAdjacentHTML('beforeend', data.html || ''); // cards built by the site itself
          shown = data.shown || grid.children.length;
          total = data.total || total;
          next = data.next || null;
        });
      });
    }, Promise.resolve())
      .catch(function () { /* stop at what came back: the button carries on from there */ })
      .then(function () {
        loading = false;
        grid.removeAttribute('aria-busy');
        update();
        var y = parseInt(saved.y, 10);
        if (y > 0) requestAnimationFrame(function () { window.scrollTo(0, y); });
      });
  }
  window.addEventListener('pagehide', function () {
    if (!pages.length) return;
    try {
      sessionStorage.setItem(KEY, JSON.stringify({ url: here, at: Date.now(), y: window.scrollY, pages: pages }));
    } catch (e) { /* unavailable: back starts at the top */ }
  });

  update();
  var watcher = null;
  if ('IntersectionObserver' in window) {
    watcher = new IntersectionObserver(function (entries) {
      if (entries.some(function (entry) { return entry.isIntersecting; })) load(false);
    }, { rootMargin: '800px 0px' });
    watcher.observe(pager);
  }
})();

// The launch page's countdown (launch.php). Counts from the seconds left when the page was made,
// so a device with the wrong time still shows the right countdown.
(function () {
  'use strict';
  var box = document.querySelector('[data-countdown]');
  if (!box) return;
  var end = Date.now() + parseInt(box.getAttribute('data-countdown'), 10) * 1000;
  var units = [['days', 86400], ['hours', 3600], ['minutes', 60], ['seconds', 1]].map(function (unit) {
    var el = box.querySelector('[data-countdown-unit="' + unit[0] + '"]');
    el.hidden = false;
    return { name: unit[0], size: unit[1], number: el.querySelector('.countdown-number'), label: el.querySelector('.countdown-label') };
  });
  var timer = null;
  function tick() {
    var left = Math.max(0, Math.ceil((end - Date.now()) / 1000));
    var rest = left;
    units.forEach(function (unit) {
      var n = Math.floor(rest / unit.size);
      rest -= n * unit.size;
      unit.number.textContent = n;
      unit.label.textContent = n === 1 ? unit.name.slice(0, -1) : unit.name;
    });
    if (left === 0) {
      clearInterval(timer);
      // The page sends people on to the site once it's open. Spread out, so they don't all arrive at once.
      setTimeout(function () { window.location.href = 'launch'; }, 1000 + Math.random() * 4000);
    }
  }
  timer = setInterval(tick, 1000);
  tick();
})();
