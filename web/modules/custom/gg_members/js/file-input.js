/**
 * @file
 * The member form's document uploads in Greek: the browser's own
 * "Choose Files / No file chosen" is replaced by a "Επιλογή αρχείου"
 * button and the chosen file's name. The real file input stays (hidden), so
 * uploading works exactly as before.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.ggMembersFileInput = {
    attach: function (context) {
      once('gg-members-file-input', '.gm-memberform input[type="file"], .gg-members-grade-form input[type="file"]', context).forEach(function (input) {
        // Already has a file: offer another; none yet: say so.
        var widget = input.closest('.form-managed-file');
        var hasFiles = !!(widget && widget.classList.contains('has-value'));
        var button = document.createElement('label');
        button.className = 'gm-file-btn';
        button.setAttribute('for', input.id);
        button.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5M4 20h16"/></svg>' + (hasFiles ? Drupal.t('Προσθήκη αρχείου') : Drupal.t('Επιλογή αρχείου'));
        var name = document.createElement('span');
        name.className = 'gm-file-name';
        name.textContent = hasFiles ? '' : Drupal.t('Δεν έχει ανέβει αρχείο');
        input.classList.add('gm-file-native');
        input.insertAdjacentElement('afterend', name);
        input.insertAdjacentElement('afterend', button);
        // Keyboard: the hidden input still takes focus; show it on the button.
        input.addEventListener('focus', function () { button.classList.add('is-focus'); });
        input.addEventListener('blur', function () { button.classList.remove('is-focus'); });
        input.addEventListener('change', function () {
          var files = Array.prototype.map.call(input.files || [], function (f) { return f.name; });
          name.textContent = files.length ? files.join(', ') : (hasFiles ? '' : Drupal.t('Δεν έχει ανέβει αρχείο'));
          name.classList.toggle('is-chosen', files.length > 0);
          if (files.length) {
            button.textContent = Drupal.t('Ανεβαίνει…');
          }
        });
      });
    },
  };
})(Drupal, once);
