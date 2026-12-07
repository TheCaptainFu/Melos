/**
 * @file
 * Tabs on the member's profile: one section in view at a time, the rest a
 * tap away. The open tab is kept in the address (#pliromes etc.), so a
 * reload or the back button lands on the same one. Without JavaScript
 * every section simply shows, one under the other.
 */
(function () {
  'use strict';

  function init(root) {
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[role="tab"]'));
    var panels = tabs.map(function (tab) {
      return document.getElementById(tab.getAttribute('aria-controls'));
    });
    if (!tabs.length) {
      return;
    }
    root.classList.add('is-enhanced');

    function show(index, focus, remember) {
      tabs.forEach(function (tab, i) {
        var on = i === index;
        tab.setAttribute('aria-selected', on ? 'true' : 'false');
        tab.tabIndex = on ? 0 : -1;
        panels[i].hidden = !on;
      });
      if (focus) {
        tabs[index].focus();
      }
      if (remember && history.replaceState) {
        history.replaceState(null, '', '#' + tabs[index].getAttribute('data-hash'));
      }
    }

    tabs.forEach(function (tab, i) {
      tab.addEventListener('click', function () {
        show(i, false, true);
      });
      tab.addEventListener('keydown', function (e) {
        var next = null;
        if (e.key === 'ArrowRight') {
          next = (i + 1) % tabs.length;
        }
        else if (e.key === 'ArrowLeft') {
          next = (i - 1 + tabs.length) % tabs.length;
        }
        else if (e.key === 'Home') {
          next = 0;
        }
        else if (e.key === 'End') {
          next = tabs.length - 1;
        }
        if (next !== null) {
          e.preventDefault();
          show(next, true, true);
        }
      });
    });

    function fromHash() {
      var hash = location.hash.replace('#', '');
      var found = -1;
      tabs.forEach(function (tab, i) {
        if (tab.getAttribute('data-hash') === hash) {
          found = i;
        }
      });
      return found;
    }

    // Links to a tab elsewhere on the page (e.g. the balance → #pliromes).
    document.querySelectorAll('a[href^="#"]').forEach(function (link) {
      tabs.forEach(function (tab, i) {
        if (link.getAttribute('href') === '#' + tab.getAttribute('data-hash')) {
          link.addEventListener('click', function (e) {
            e.preventDefault();
            show(i, true, true);
          });
        }
      });
    });
    window.addEventListener('hashchange', function () {
      var i = fromHash();
      if (i >= 0) {
        show(i, false, false);
        root.scrollIntoView({ block: 'nearest' });
      }
    });

    show(Math.max(0, fromHash()), false, false);
  }

  function run() {
    document.querySelectorAll('[data-gm-tabs]').forEach(init);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  }
  else {
    run();
  }
})();
