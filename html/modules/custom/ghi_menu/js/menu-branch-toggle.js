/**
 * @file
 * Applies an Enabled checkbox's state to its descendants before saving.
 */

(function (Drupal, once) {
  'use strict';

  const checkboxSelector = 'input[type="checkbox"][name$="[enabled]"]';

  /**
   * Recognizes Space by physical key or layout-dependent character.
   */
  function isSpaceKey(event) {
    return event.code === 'Space' || event.key === ' ' || event.key === '\u00a0' || event.key === 'Spacebar';
  }

  /**
   * Finds descendants using core's current tabledrag hierarchy.
   *
   * Creating a row without decoration leaves the active drag operation alone.
   * Reading the live indentation also includes moves that have not been saved.
   */
  function getDescendants(element) {
    const TableDragRow = Drupal.tableDrag.prototype.row;
    return new TableDragRow(element, 'mouse', true, 0, false).children;
  }

  /**
   * Copies the checkbox's current state without changing the saved menu.
   */
  function applyToDescendants(checkbox) {
    getDescendants(checkbox.closest('tr')).forEach((child) => {
      const input = child.querySelector(checkboxSelector);
      if (!input || input.disabled || input.checked === checkbox.checked) {
        return;
      }
      input.checked = checkbox.checked;
      input.dispatchEvent(new Event('change', {bubbles: true}));
    });
  }

  Drupal.behaviors.menuBranchToggle = {
    attach(context) {
      once('menu-branch-toggle', 'table[data-menu-branch-toggle]', context).forEach((table) => {
        const help = document.createElement('p');
        help.id = `${table.id}-branch-toggle-help`;
        help.className = 'description';
        help.textContent = Drupal.t('Alt/Option-click an Enabled checkbox, or focus it and press Alt/Option-Space, to toggle it and all descendants together.');
        table.before(help);

        table.querySelectorAll(checkboxSelector).forEach((checkbox) => {
          const descriptions = checkbox.getAttribute('aria-describedby') || '';
          checkbox.setAttribute('aria-describedby', `${descriptions} ${help.id}`.trim());
        });

        table.addEventListener('click', (event) => {
          const checkbox = event.target;
          if (!event.altKey || !checkbox.matches(checkboxSelector) || checkbox.disabled) {
            return;
          }

          applyToDescendants(checkbox);
        });

        let spaceCheckbox = null;
        table.addEventListener('keydown', (event) => {
          const checkbox = event.target;
          if (!isSpaceKey(event) || !checkbox.matches(checkboxSelector) || checkbox.disabled || (!event.altKey && spaceCheckbox !== checkbox)) {
            return;
          }
          event.preventDefault();
          if (event.repeat || spaceCheckbox === checkbox) {
            return;
          }
          spaceCheckbox = checkbox;
          // Native activation preserves the checkbox's input/change events.
          checkbox.click();
          applyToDescendants(checkbox);
        });
        table.addEventListener('keyup', (event) => {
          if (isSpaceKey(event) && spaceCheckbox === event.target) {
            // Suppress release activation even if Alt was released first.
            event.preventDefault();
            spaceCheckbox = null;
          }
        });
        table.addEventListener('focusout', (event) => {
          if (spaceCheckbox === event.target) {
            spaceCheckbox = null;
          }
        });
      });
    }
  };
})(Drupal, once);
