/**
 * @file
 * Messages on the program's pages (css/messages.css): a Greek title in
 * place of Drupal's English one, a close button, and «Έγινε!» fading away
 * by itself after a few seconds. Errors and warnings stay until closed.
 */
(function (Drupal, once) {
  'use strict';

  var TITLES = {
    status: 'Έγινε!',
    error: 'Κάτι δεν πήγε καλά',
    warning: 'Προσοχή'
  };
  var STAY_MS = 6000;

  function close(message) {
    message.classList.add('is-leaving');
    setTimeout(function () {
      var list = message.closest('[data-drupal-messages]');
      message.remove();
      if (list && !list.querySelector('.messages')) {
        list.querySelector('.messages-list__wrapper') && list.querySelector('.messages-list__wrapper').remove();
      }
    }, 300);
  }

  Drupal.behaviors.ggMembersMessages = {
    attach: function (context) {
      once('gg-members-message', '[data-drupal-messages] .messages', context).forEach(function (message) {
        var type = message.classList.contains('messages--error') ? 'error'
          : (message.classList.contains('messages--warning') ? 'warning' : 'status');
        var title = message.querySelector('.messages__title');
        if (title) {
          title.textContent = TITLES[type];
        }

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'messages__close';
        button.setAttribute('aria-label', 'Κλείσιμο');
        button.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
        button.addEventListener('click', function () {
          close(message);
        });
        message.appendChild(button);

        if (type === 'status') {
          var timer = setTimeout(function () { close(message); }, STAY_MS);
          // Held while the pointer is on it, to read it in peace.
          message.addEventListener('mouseenter', function () { clearTimeout(timer); });
          message.addEventListener('mouseleave', function () {
            timer = setTimeout(function () { close(message); }, 2500);
          });
        }
      });
    }
  };
})(Drupal, once);
