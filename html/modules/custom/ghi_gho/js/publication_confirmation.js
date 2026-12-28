/**
 * @file
 * Explains the frontpage and menu year for the selected publication options.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.ghiGhoPublicationOutcome = {
    attach(context) {
      once('ghi-gho-publication-outcome', '[data-gho-publication-outcomes]', context).forEach((outcome) => {
        const form = outcome.closest('form');
        const outcomes = JSON.parse(outcome.dataset.ghoPublicationOutcomes);
        const fields = ['change_homepage_status', 'make_default', 'replacement_year'];
        const update = () => {
          const changeHomepage = Number(Boolean(form.elements.namedItem(fields[0])?.checked));
          const makeDefault = Number(Boolean(form.elements.namedItem(fields[1])?.checked));
          const replacement = form.elements.namedItem(fields[2])?.value || '';
          const message = outcomes[`${changeHomepage}|${makeDefault}|${replacement}`];
          if (message && outcome.textContent !== message) {
            outcome.textContent = message;
          }
        };
        form.addEventListener('change', (event) => {
          if (fields.includes(event.target.name)) {
            update();
          }
        });
        update();
      });
    },
  };
})(Drupal, once);
