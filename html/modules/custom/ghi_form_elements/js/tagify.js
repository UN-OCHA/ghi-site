/**
 * @file
 * Tagify presentation for Drupal references and remote-content elements.
 */
(function (Drupal, once, $, Sortable) {
  'use strict';

  const escape = (value) => Drupal.checkPlain(String(value ?? ''));
  const encode = (value) => /[,\"]/.test(value) ? `"${value.replace(/"/g, '""')}"` : value;
  const metadata = (data) => {
    const groups = (data.metadata || []).map((group) => `<span class="ghi-tagify__metadata-group"><span class="ghi-tagify__metadata-label">${escape(group.label)}:</span> ${group.values.map((value) => `<span class="${group.chips ? 'ghi-tagify__badge' : 'ghi-tagify__detail'}">${escape(value)}</span>`).join(group.chips ? ' ' : ', ')}</span>`);
    return groups.length ? `<span class="ghi-tagify__metadata">${groups.join('<span aria-hidden="true"> · </span>')}</span>` : '';
  };
  const content = (data) => `<span class="ghi-tagify__title tagify__tag-text">${data.protected ? `<span aria-label="${escape(Drupal.t('Protected'))}">🔒</span> ` : ''}${escape(data.title || data.label || data.value)}</span>${metadata(data)}`;

  Drupal.behaviors.ghiTagify = {
    attach(context) {
      once('ghi-tagify', '[data-ghi-tagify]', context).forEach((original) => {
        const config = JSON.parse(original.dataset.ghiTagify);
        const initialItems = config.items.map((item) => ({ ...item }));
        const locked = Boolean(original.matches(':disabled') || original.readOnly);
        let replacement;
        const input = document.createElement('input');
        input.id = `${original.id}-tagify`;
        input.className = 'ghi-tagify__transport';
        input.placeholder = original.placeholder || Drupal.t('Search to select');
        input.disabled = original.disabled;
        input.readOnly = Boolean(original.readOnly);
        original.after(input);
        const tagify = new Tagify(input, {
          mode: config.multiple ? null : 'select',
          tagTextProp: 'title',
          maxTags: config.cardinality > 0 ? config.cardinality : Infinity,
          enforceWhitelist: !config.create,
          editTags: false,
          addTagOnBlur: false,
          addTagOn: ['enter'],
          pasteAsTags: false,
          autoComplete: { enabled: false },
          delimiters: null,
          backspace: false,
          readonly: locked,
          a11y: { focusableTags: true },
          whitelist: config.items,
          dropdown: {
            enabled: 1,
            maxItems: 100,
            searchKeys: ['searchBy'],
            mapValueTo: 'title',
            // Drupal's selection handler already filters and ranks matches.
            fuzzySearch: false,
            highlightFirst: true,
            closeOnSelect: true,
            classname: 'ghi-tagify-dropdown'
          },
          templates: {
            tag(data) {
              return `<tag ${this.getAttributes(data)} contenteditable="false" spellcheck="false" tabindex="0" class="tagify__tag ghi-tagify__tag"><x class="tagify__tag__removeBtn" role="button" tabindex="-1" aria-label="${escape(Drupal.t('Remove @title', { '@title': data.title || data.value }))}"></x><div class="ghi-tagify__content">${content(data)}</div></tag>`;
            },
            dropdownItem(data) {
              return `<div ${this.getAttributes(data)} class="tagify__dropdown__item ghi-tagify__suggestion" tabindex="0" role="option">${content(data)}</div>`;
            }
          },
          transformTag(data) {
            data.title = data.title || data.label || data.value;
            if (config.fixedIds.includes(String(data.entity_id || data.value))) {
              data.readonly = true;
            }
            else {
              delete data.readonly;
            }
          }
        });
        tagify.DOM.scope.classList.add('ghi-tagify');
        // Tagify cached animation durations before our scope styles applied.
        tagify.getCSSVars();
        tagify.DOM.scope.setAttribute('role', 'group');
        if (locked) {
          tagify.DOM.scope.setAttribute('aria-disabled', 'true');
        }
        tagify.DOM.input.setAttribute('role', 'combobox');
        tagify.DOM.input.setAttribute('aria-expanded', 'false');
        tagify.DOM.input.setAttribute('aria-controls', `${input.id}-listbox`);
        tagify.DOM.dropdown.id = `${input.id}-listbox`;
        tagify.DOM.dropdown.removeAttribute('aria-labelledby');
        tagify.DOM.dropdown.setAttribute('aria-label', Drupal.t('Suggestions'));
        if (original.classList.contains('error') || original.getAttribute('aria-invalid') === 'true') {
          tagify.DOM.scope.classList.add('error');
          tagify.DOM.input.setAttribute('aria-invalid', 'true');
        }
        tagify.DOM.scope.classList.toggle('ghi-tagify--single', !config.multiple);
        tagify.DOM.scope.classList.toggle('ghi-tagify--locked', locked);
        const label = original.labels && original.labels[0];
        const focusInput = () => replacement && !replacement.editing ? replacement.focus() : tagify.DOM.input.focus();
        if (label) {
          label.id = label.id || `${original.id}-label`;
          tagify.DOM.input.setAttribute('aria-labelledby', label.id);
          label.htmlFor = input.id;
          label.addEventListener('click', focusInput);
          if (locked) {
            tagify.DOM.scope.setAttribute('aria-labelledby', label.id);
          }
        }
        tagify.DOM.input.setAttribute('aria-required', original.required ? 'true' : 'false');
        if (original.getAttribute('aria-describedby')) {
          tagify.DOM.input.setAttribute('aria-describedby', original.getAttribute('aria-describedby'));
        }
        // The named Drupal element remains the only submitted value. Keeping it
        // intact also preserves #states selectors and disabled-value handling.
        original.hidden = true;
        original.required = false;
        tagify.addTags(config.items);
        input.hidden = true;
        const descriptionId = `${original.id}--description`;
        const fieldDescription = document.getElementById(descriptionId);
        const description = config.hideDescriptionWhenSelected ? fieldDescription : null;
        const describedBy = (original.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
        const descriptionHidden = description && description.hidden;
        const updateDescription = (searchVisible = true) => {
          if (!description) {
            return;
          }
          description.hidden = descriptionHidden || !searchVisible || Boolean(tagify.value.length);
          // Remove only the hidden search instruction from the accessible
          // description; validation messages and other help remain associated.
          const ids = describedBy.filter((id) => !description.hidden || id !== descriptionId);
          [original, tagify.DOM.input].forEach((element) => {
            if (ids.length) {
              element.setAttribute('aria-describedby', ids.join(' '));
            }
            else {
              element.removeAttribute('aria-describedby');
            }
          });
        };
        updateDescription();
        let controller;
        let request = 0;
        let destroyed = false;
        let notifyTimer;
        let cancelChange;
        const sync = (notify = false, commit = false) => {
          const values = tagify.value;
          updateDescription(!replacement || replacement.editing);
          // A replacement is only a candidate until its explicit confirmation.
          // All other form actions must continue submitting the active value.
          if (replacement && !commit) {
            replacement.update();
            return;
          }
          if (cancelChange) {
            cancelChange.hidden = Boolean(values.length);
          }
          original.value = config.transport === 'json'
            ? JSON.stringify(values.map((item) => item.entity_id ? { entity_id: item.entity_id, value: item.value } : { value: item.value }))
            : values.map((item) => {
              if (item.reference) {
                return item.reference;
              }
              const value = item.entity_id ? `${item.title} (${item.entity_id})` : item.value;
              return config.multiple ? encode(value) : value;
            }).join(', ');
          if (notify) {
            clearTimeout(notifyTimer);
            notifyTimer = setTimeout(() => {
              original.dispatchEvent(new Event('input', { bubbles: true }));
              original.dispatchEvent(new Event('change', { bubbles: true }));
              $(original).trigger('autocompleteclose');
            }, 0);
          }
        };
        const resetSearch = () => {
          request += 1;
          if (controller) {
            controller.abort();
          }
          tagify.loading(false);
          tagify.dropdown.hide();
          tagify.whitelist = [];
          tagify.suggestedListItems = [];
          tagify.state.autoCompleteData = null;
          tagify.input.set.call(tagify, '');
          tagify.postUpdate();
          tagify.DOM.input.setAttribute('aria-expanded', 'false');
          status.textContent = '';
        };
        const search = Drupal.debounce(async (query) => {
          if (locked || destroyed || !query.trim() || !tagify.state.hasFocus || tagify.state.inputText !== query) {
            return;
          }
          if (controller) {
            controller.abort();
          }
          const generation = ++request;
          const path = original.dataset.autocompletePath || original.dataset.autocompleteUrl;
          if (!path) {
            return;
          }
          const url = new URL(path, window.location.origin);
          url.searchParams.set('q', query);
          url.searchParams.set('selected', tagify.value.map((item) => item.entity_id).filter(Boolean).join(','));
          controller = new AbortController();
          tagify.loading(true);
          try {
            const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'application/json' } });
            if (!response.ok) {
              throw new Error('Autocomplete request failed');
            }
            const matches = await response.json();
            if (generation !== request || destroyed || !tagify.state.hasFocus || tagify.state.inputText !== query) {
              return;
            }
            tagify.whitelist = matches.map((match) => match.tagify ? { ...match.tagify, reference: match.value } : { value: String(match.entity_id), entity_id: String(match.entity_id), title: match.label, metadata: [] });
            // Let the server match country, year and other metadata as well as
            // titles. Tagify must not filter those valid server results again.
            tagify.whitelist.forEach((item) => { item.searchBy = query; });
            tagify.loading(false);
            tagify.dropdown.show(query);
            if (!matches.length) {
              status.textContent = config.create ? Drupal.t('No matches. Press Enter to create this tag.') : Drupal.t('No matching suggestions.');
            }
          }
          catch (error) {
            if (error.name !== 'AbortError' && generation === request && !destroyed) {
              tagify.whitelist = [];
              tagify.dropdown.hide();
              status.textContent = Drupal.t('Suggestions could not be loaded. Please try again.');
            }
          }
          finally {
            if (generation === request && !destroyed) {
              tagify.loading(false);
            }
          }
        }, 250);
        const status = document.createElement('span');
        status.className = 'visually-hidden';
        status.setAttribute('role', 'status');
        tagify.DOM.scope.after(status);
        if (!config.replacement && config.restoreSelection && !config.multiple && !locked && initialItems.length) {
          cancelChange = document.createElement('button');
          cancelChange.type = 'button';
          cancelChange.className = 'button button--small ghi-tagify__cancel-change';
          cancelChange.textContent = Drupal.t('Cancel change');
          cancelChange.hidden = true;
          cancelChange.addEventListener('click', () => {
            resetSearch();
            // Clearing also clears the whitelist. Restore the original valid
            // items before asking Tagify to validate and display them again.
            tagify.whitelist = initialItems;
            tagify.addTags(initialItems);
            sync(true);
            tagify.getTagElms()[0].focus();
            status.textContent = Drupal.t('Previous selection restored.');
          });
          // Field help must stay directly below its input, ahead of actions.
          (fieldDescription || status).after(cancelChange);
        }
        tagify.on('blur', resetSearch);
        tagify.on('input', (event) => {
          status.textContent = '';
          // Invalidate a pending response immediately, before the next debounce.
          request += 1;
          if (controller) {
            controller.abort();
          }
          tagify.whitelist = [];
          tagify.dropdown.hide();
          tagify.loading(false);
          if (event.detail.value.trim()) {
            search(event.detail.value);
          }
        });
        tagify.on('focus', () => {
          if (!tagify.state.inputText.trim()) {
            resetSearch();
          }
        });
        // Tab navigates away; Escape cancels the draft. Intercept these before
        // Tagify's dropdown handler can complete a suggestion or add a tag.
        const onDraftKeyDown = (event) => {
          if (event.key === 'Escape' && !tagify.state.inputText && !tagify.state.dropdown.visible) {
            return;
          }
          if (event.key === 'Tab' || event.key === 'Escape') {
            if (event.key === 'Escape') {
              event.preventDefault();
            }
            event.stopImmediatePropagation();
            resetSearch();
          }
        };
        tagify.DOM.input.addEventListener('keydown', onDraftKeyDown, true);
        tagify.on('add remove', () => {
          resetSearch();
          sync(true);
        });
        tagify.on('remove', () => {
          if (!config.multiple && !locked && !destroyed) {
            tagify.DOM.input.focus();
          }
        });
        tagify.on('dropdown:hide', () => {
          tagify.DOM.input.setAttribute('aria-expanded', 'false');
        });
        tagify.on('dropdown:show', () => {
          tagify.DOM.input.setAttribute('aria-expanded', 'true');
          status.textContent = Drupal.t('@count suggestions available. Use the arrow keys to choose.', { '@count': tagify.suggestedListItems.length });
        });
        // Tagify provides remove buttons and keyboard selection. Explicit Delete
        // on a focused chip makes removal available without a pointing device.
        tagify.DOM.scope.addEventListener('keydown', (event) => {
          const tag = event.target.closest('tag');
          if (tag && !locked && event.key === 'Delete') {
            event.preventDefault();
            tagify.removeTags(tag);
            tagify.DOM.input.focus();
          }
        });
        const form = original.form;
        const onSubmit = () => sync();
        if (form) {
          form.addEventListener('submit', onSubmit);
        }
        if (config.replacement && !config.multiple && !locked) {
          replacement = Drupal.ghiTagifyReplacement({ original, tagify, config, initialItems, fieldDescription, status, content, sync, resetSearch, updateDescription });
        }
        let sortable;
        if (config.multiple && !locked && !config.fixedIds.length) {
          sortable = Sortable.create(tagify.DOM.scope, {
            draggable: '.tagify__tag',
            onEnd() {
              tagify.updateValueByDOMTags();
              sync(true);
            }
          });
        }
        original.ghiTagify = {
          tagify,
          destroy() {
            destroyed = true;
            request += 1;
            clearTimeout(notifyTimer);
            if (controller) {
              controller.abort();
            }
            if (sortable) {
              sortable.destroy();
            }
            if (form) {
              form.removeEventListener('submit', onSubmit);
            }
            if (label) {
              label.removeEventListener('click', focusInput);
              label.htmlFor = original.id;
            }
            tagify.DOM.input.removeEventListener('keydown', onDraftKeyDown, true);
            status.remove();
            if (replacement) {
              replacement.destroy();
            }
            if (cancelChange) {
              cancelChange.remove();
            }
            if (description) {
              description.hidden = descriptionHidden;
              if (describedBy.length) {
                original.setAttribute('aria-describedby', describedBy.join(' '));
              }
              else {
                original.removeAttribute('aria-describedby');
              }
            }
            tagify.destroy();
            input.remove();
          }
        };
      });
    },
    detach(context, settings, trigger) {
      if (trigger === 'unload') {
        once.remove('ghi-tagify', '[data-ghi-tagify]', context).forEach((input) => {
          if (input.ghiTagify) {
            input.ghiTagify.destroy();
            delete input.ghiTagify;
          }
        });
      }
    }
  };
})(Drupal, once, jQuery, Sortable);
