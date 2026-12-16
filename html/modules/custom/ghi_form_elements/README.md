# HA selectors

`Helpers/TagifyIntegration.php` adds the HA Tagify presentation after Form API
processing. Core and custom remote elements retain their existing submitted
values, selection handlers and validators. The two taxonomy field widgets use
Drupal Tagify's JSON transport. The named original input remains responsible for
Drupal states and AJAX; the display input has no name. Disabled inputs retain
Drupal's normal default-value handling and cannot submit a replacement.
Remote article/document elements share `ghi_content/Element/RemoteContentAutocompleteBase.php`
for defaults, title/reference transport, route setup and validation. Their public
element IDs and callback methods remain available; ID parsing uses core's
`EntityAutocomplete` API. Help visibility and ARIA associations are managed by
`js/tagify.js`, including opt-in replacement fields and AJAX reattachment.

Searches and initial values share structured metadata. Node bundle labels are
omitted when a selector is restricted to one bundle. Metadata shares one
secondary row and wraps naturally on narrow screens. All display strings are
escaped by the templates. The outer autocomplete matcher adds metadata only
after the existing matchers have applied their restrictions. Custom link fields
continue to accept paths, anchors and external URLs through their original UI.
Suggestion metadata additionally excludes entities whose labels cannot be
viewed. Restricted placeholders remain available for existing stored references.
Article browsers, attachment tables and card previews keep their browsing,
ordering and preview controls; only their autocomplete filters are enhanced.
Native link autocompletes highlight their first suggestion for Enter selection;
Tab leaves the typed value intact, and URLs, paths and anchors remain supported.
Menu-link widgets target nodes only and exclude the `homepage` bundle before
matching/limiting suggestions. Page templates and other entity types are not
offered by this widget. Other entity-reference fields retain their bundle rules.
Default node autocomplete searches match every word anywhere in the page title,
so `Afghanistan 2026` finds `Afghanistan Humanitarian Needs and Response Plan 2026`.
Views-based entity-reference searches require each word in any configured search
field, before sorting and limiting results. Plan words can match name, short
name, year or country, including different countries of a multi-country Plan.
Explicit match operators and reference-validation restrictions are retained.
Remote article/document searches require every word in the title. HA queries CM
once using the longest word, then filters the complete accessible response;
tags remain display metadata rather than additional searchable fields.

Content-space references and filters use native option widgets, matching the
team dropdowns. Completed, disabled wizard steps hide their input instructions;
current steps retain their descriptions.

Searches start only after typing. Enter or a suggestion click commits a value;
Enter may also create a new tag where the field permits it. Tab/blur discard an
uncommitted draft, and Escape cancels it. Clearing, cancelling and leaving a
field discard pending responses and cached suggestions. Completion displays
`title`, while reference IDs remain in the submitted transport.
Removing a single selection returns focus to the search input for its replacement.
Remote article/document search instructions are hidden while a value is selected,
including locked defaults, and restored on clearing. Other descriptions remain.
Set `#ghi_tagify_hide_description_when_selected` to `FALSE` for persistent guidance
on a remote-content field.
Clearing an existing editable remote selection exposes `Cancel change`, which
restores its original reference and metadata, discards the draft and invalidates
pending responses without leaving the form.
Field help stays below its input and before local actions.

## Explicit remote replacements

`#ghi_tagify_replacement` opts a single remote article/document selector into a
current-value card with **Replace article/document** and a separate search draft.
It is enabled in Paragraph, Document chapter and Document components and in the
article/document creation wizards. Locked fields retain their existing display
and restrictions. Other references, tags, filters and browsers keep their UI.

- `TRUE` adds an inline **Select this article/document** confirmation (Document).
- `['confirm' => 'select']` reuses the component's existing AJAX confirmation.
- `['confirm' => 'next']` confirms through the wizard's existing **Next** button.

External confirmation buttons identify their field using
`data-ghi-tagify-confirm="FIELD_INPUT_NAME"`. The named original input keeps the
active reference while Tagify holds a candidate. Confirmation updates that input
before Drupal AJAX serializes it, including keyboard activation. Tabs, Preview,
Update and other rebuilds submit the active reference instead of an unconfirmed
candidate. Cancel discards the draft, aborts searches and returns focus to Replace.
Selecting the current value again closes the draft without a redundant action.
Initial empty fields start searchable; existing values start with their card.

Paragraph/Document chapter additionally invalidate their dependent choice after
successful validation of a changed source/ID pair. An explicit NULL in submitted,
stored and temporary values prevents an old paragraph/chapter ID from returning
through the block configuration fallback. Cancel and unchanged references leave
the dependent choice intact. The saved block/page is still updated only through
the existing component and page save actions.

## Deployment

Install dependencies and run the normal Drupal deployment/configuration import.
The exported configuration replaces the old widgets and uninstalls their module.
Its Composer dependency remains available during this rollout; remove that
package in a later change after this configuration has been deployed.

The JavaScript dependency is served locally from Composer's
`npm-asset/yaireo--tagify` package. No CDN is needed at runtime.
