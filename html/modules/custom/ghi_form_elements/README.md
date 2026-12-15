# HA selectors

`Helpers/TagifyIntegration.php` adds the HA Tagify presentation after Form API
processing. Core and custom remote elements retain their existing submitted
values, selection handlers and validators. The two taxonomy field widgets use
Drupal Tagify's JSON transport. The named original input remains responsible for
Drupal states and AJAX; the display input has no name. Disabled inputs retain
Drupal's normal default-value handling and cannot submit a replacement.

Searches and initial values share structured metadata. Node bundle labels are
omitted when a selector is restricted to one bundle. Metadata shares one
secondary row and wraps naturally on narrow screens. All display strings are
escaped by the templates. The outer autocomplete matcher adds metadata only
after the existing matchers have applied their restrictions. Custom link fields
continue to accept paths, anchors and external URLs through their original UI.
Article browsers, attachment tables and card previews keep their browsing,
ordering and preview controls; only their autocomplete filters are enhanced.
Native link autocompletes highlight their first suggestion for Enter selection;
Tab leaves the typed value intact, and URLs, paths and anchors remain supported.
Default node autocomplete searches match every word anywhere in the page title,
so `Afghanistan 2026` finds `Afghanistan Humanitarian Needs and Response Plan 2026`.
Configured Views and custom selection handlers retain their own search rules.

Content-space references and filters use native option widgets, matching the
team dropdowns. Completed, disabled wizard steps hide their input instructions;
current steps retain their descriptions.

Searches start only after typing. Enter or a suggestion click commits a value;
Enter may also create a new tag where the field permits it. Tab/blur discard an
uncommitted draft, and Escape cancels it. Clearing, cancelling and leaving a
field discard pending responses and cached suggestions. Completion displays
`title`, while reference IDs remain in the submitted transport.
Removing a single selection returns focus to the search input for its replacement.

## Deployment

Install dependencies and run the normal Drupal deployment/configuration import.
The exported configuration replaces the old widgets and uninstalls their module.
Its Composer dependency remains available during this rollout; remove that
package in a later change after this configuration has been deployed.

The JavaScript dependency is served locally from Composer's
`npm-asset/yaireo--tagify` package. No CDN is needed at runtime.
