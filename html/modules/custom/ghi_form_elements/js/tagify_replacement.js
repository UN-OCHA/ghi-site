/**
 * @file
 * Opt-in, cancelable replacement of single remote-content references.
 */
(function (Drupal) {
  'use strict';

  Drupal.ghiTagifyReplacement = ({ original, tagify, config, initialItems, fieldDescription, status, content, sync, resetSearch, updateDescription }) => {
    const settings = config.replacement;
    const form = original.form;
    const external = form && Array.from(form.querySelectorAll('[data-ghi-tagify-confirm]')).find((button) => button.dataset.ghiTagifyConfirm === original.name);
    let active = initialItems.map((item) => ({ ...item }));
    let editing = !active.length;
    const current = document.createElement('div');
    current.className = 'ghi-tagify__current';
    current.setAttribute('role', 'group');
    const labelledBy = tagify.DOM.input.getAttribute('aria-labelledby');
    if (labelledBy) {
      current.setAttribute('aria-labelledby', labelledBy);
    }
    tagify.DOM.scope.before(current);
    const currentLabel = document.createElement('span');
    currentLabel.className = 'ghi-tagify__current-label';
    currentLabel.textContent = settings.currentLabel;
    const currentContent = document.createElement('div');
    current.append(currentLabel, currentContent);
    const actions = document.createElement('div');
    actions.className = 'ghi-tagify__replacement-actions';
    actions.dataset.ghiTagifyReplacement = original.name;
    (fieldDescription || status).after(actions);
    const button = (label) => {
      const element = document.createElement('button');
      element.type = 'button';
      element.className = 'button';
      element.textContent = label;
      actions.append(element);
      return element;
    };
    const replace = button(settings.replaceLabel);
    replace.setAttribute('aria-controls', tagify.DOM.scope.id = `${original.id}-replacement`);
    const confirm = external || button(settings.confirmLabel);
    let confirmationPosition;
    if (external && settings.confirm === 'select') {
      // Keep local actions inside the field, directly after its help. Outer
      // composite/form-item margins otherwise create a gap above the buttons.
      confirmationPosition = document.createComment('remote-selection-confirmation');
      external.before(confirmationPosition);
      actions.append(external);
    }
    const cancel = button(Drupal.t('Cancel'));
    const isCurrent = () => active.length && tagify.value.length && String(active[0].value) === String(tagify.value[0].value);
    const cancelEditing = () => {
      editing = false;
      resetSearch();
      tagify.loadOriginalValues('');
      update();
      replace.focus();
    };
    const update = () => {
      if (editing && isCurrent()) {
        cancelEditing();
        return;
      }
      current.hidden = !active.length;
      currentLabel.hidden = !editing;
      currentContent.innerHTML = active.length ? content(active[0]) : '';
      tagify.DOM.scope.hidden = !editing;
      replace.hidden = editing || !active.length;
      replace.setAttribute('aria-expanded', editing ? 'true' : 'false');
      cancel.hidden = !editing || !active.length;
      if (settings.confirm !== 'next') {
        confirm.hidden = !editing || !tagify.value.length;
      }
      updateDescription(editing);
    };
    const commit = () => {
      if (!editing || !tagify.value.length) {
        return;
      }
      sync(true, true);
      active = tagify.value.map((item) => ({ ...item }));
      editing = false;
    };
    replace.addEventListener('click', () => {
      editing = true;
      resetSearch();
      // Loading an empty draft avoids a delayed remove event clearing newly
      // typed text after focus has already moved into the search field.
      tagify.loadOriginalValues('');
      update();
      tagify.DOM.input.focus();
    });
    cancel.addEventListener('click', cancelEditing);
    const confirmExternal = (event) => {
      if (event.target !== external || event.type === 'keypress' && !['Enter', ' '].includes(event.key)) {
        return;
      }
      // Drupal AJAX buttons usually serialize on mousedown, including synthetic
      // mousedown from keyboard activation. Commit before its handler runs.
      commit();
    };
    const events = ['mousedown', 'click', 'keypress'];
    if (external) {
      events.forEach((event) => form.addEventListener(event, confirmExternal, true));
    }
    else {
      confirm.addEventListener('click', () => {
        commit();
        resetSearch();
        tagify.loadOriginalValues('');
        update();
        replace.focus();
      });
    }
    update();
    return {
      update,
      get editing() { return editing; },
      focus() { replace.focus(); },
      destroy() {
        if (external) {
          events.forEach((event) => form.removeEventListener(event, confirmExternal, true));
          if (settings.confirm === 'select') {
            confirmationPosition.replaceWith(external);
            external.hidden = false;
          }
        }
        current.remove();
        actions.remove();
      }
    };
  };
})(Drupal);
