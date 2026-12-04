<?php

namespace Drupal\ghi_form_elements\Helpers;

use Drupal\Component\Render\FormattableMarkup;

/**
 * Builds escaped title-first labels shared by content selectors.
 */
final class AutocompleteSuggestion {

  /**
   * Builds display-only suggestion markup.
   *
   * @param string $title
   *   The content title.
   * @param array $metadata
   *   Optional secondary context, such as translated tag or type labels.
   *
   * @return \Drupal\Component\Render\FormattableMarkup
   *   Escaped HTML for Drupal's autocomplete suggestion renderer.
   */
  public static function label(string $title, array $metadata = []): FormattableMarkup {
    $title = new FormattableMarkup('<span class="ghi-autocomplete-suggestion__title">@title</span>', ['@title' => $title]);
    $arguments = [];
    foreach (array_values($metadata) as $index => $item) {
      $arguments['@item' . $index] = $item;
    }
    $metadata = $metadata ? new FormattableMarkup(' <span class="ghi-autocomplete-suggestion__metadata">' . implode(' · ', array_keys($arguments)) . '</span>', $arguments) : '';
    return new FormattableMarkup('<span class="ghi-autocomplete-suggestion">@title@metadata</span>', [
      '@title' => $title,
      '@metadata' => $metadata,
    ]);
  }

}
