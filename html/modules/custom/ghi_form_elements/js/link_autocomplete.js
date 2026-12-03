/**
 * @file
 * Consistent keyboard selection for native link autocompletes.
 */
(function (Drupal, once, $) {
  'use strict';

  const selector = 'input.form-autocomplete[data-autocomplete-first-character-denylist], input.form-autocomplete[data-autocomplete-first-character-blacklist]';
  const onKeyDown = (event) => {
    // Highlighting the first match must not make Tab commit it implicitly.
    if (event.key === 'Tab') {
      $(event.currentTarget).autocomplete('close');
    }
  };

  Drupal.behaviors.ghiLinkAutocomplete = {
    attach(context) {
      once('ghi-link-autocomplete', selector, context).forEach((input) => {
        $(input).autocomplete('option', 'autoFocus', true);
        input.addEventListener('keydown', onKeyDown, true);
      });
    },
    detach(context, settings, trigger) {
      if (trigger === 'unload') {
        once.remove('ghi-link-autocomplete', selector, context).forEach((input) => {
          input.removeEventListener('keydown', onKeyDown, true);
        });
      }
    }
  };
})(Drupal, once, jQuery);
