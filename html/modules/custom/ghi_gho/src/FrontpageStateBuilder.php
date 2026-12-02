<?php

namespace Drupal\ghi_gho;

use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\ghi_gho\Form\HomepagePublicationForm;

/**
 * Explains the saved homepage settings independently of GHO publication.
 */
class FrontpageStateBuilder {

  use StringTranslationTrait;

  /**
   * Constructs the frontpage state builder.
   */
  public function __construct(private readonly HomepagePublication $homepagePublication, TranslationInterface $string_translation, private readonly FormBuilderInterface $formBuilder) {
    $this->setStringTranslation($string_translation);
  }

  /**
   * Builds container visibility controls and saved frontpage year information.
   */
  public function build(GhoYear $year, ?array $publication_form = NULL): array {
    $homepages = $this->homepagePublication->getHomepages();
    $homepage = $homepages[(int) $year->id()] ?? NULL;
    $block = $this->homepagePublication->getDefaultBlock();
    $published = array_filter($homepages, fn ($container) => $container->isPublished());
    // Match the Homepages block: use the configured year when published,
    // otherwise fall back to the newest published container, regardless of GHO.
    $displayed = $block ? (isset($published[$block['year']]) ? $block['year'] : array_key_first($published)) : NULL;
    $fallback = $block && $block['year'] && $displayed && $displayed !== $block['year'];
    $props = [
      'year' => (string) $year->label(),
      'container_status' => (string) ($homepage ? ($homepage->isPublished() ? $this->t('Published', [], ['context' => 'GHO publication']) : $this->t('Draft')) : $this->t('Not available')),
      'container_published' => $homepage?->isPublished() ?? FALSE,
      'container_description' => (string) ($homepage
        ? ($homepage->isPublished() ? $this->t('This year is available in the homepage year switcher.') : $this->t('This year is hidden from the homepage year switcher.'))
        : $this->t('No unique homepage container was found for @year.', ['@year' => $year->label()])),
      'configured_year' => (string) ($block ? ($block['year'] ?: $this->t('Latest published year')) : $this->t('Unavailable')),
      'displayed_year' => (string) ($block ? ($displayed ?: $this->t('No published homepage container')) : $this->t('Unavailable')),
      'fallback' => (bool) $fallback,
      'frontpage_description' => (string) ($block
        ? ($fallback ? $this->t('The configured year has no published homepage container. The frontpage displays the latest published year instead.') : $this->t('The frontpage uses the configured year if its homepage container is published; otherwise it uses the latest published year.'))
        : $this->t('A single Homepages block could not be identified on the configured frontpage. Check the frontpage layout.')),
    ];
    if ($homepage?->isPublished() && !$year->isPublished()) {
      $props['notice'] = (string) $this->t('The homepage container is published, but GHO @year is Draft. GHO figures remain hidden; editorial content and manually entered figures can still appear.', ['@year' => $year->label()]);
    }
    elseif ($homepage && !$homepage->isPublished() && $year->isPublished()) {
      $props['notice'] = (string) $this->t('GHO @year is published, but its homepage container is Draft. Eligible GHO figures are public; this year’s homepage remains hidden.', ['@year' => $year->label()]);
    }
    $build = [
      '#type' => 'component',
      '#component' => 'ghi_gho:frontpage-state',
      '#props' => $props,
      '#cache' => ['max-age' => 0],
    ];
    $build['#slots']['messages'] = ['#type' => 'status_messages'];
    if ($homepage?->access('update') && $homepage->get('status')->access('edit')) {
      // Reuse the rebuilt form after AJAX submission so rendering this panel
      // does not process the same POST a second time.
      $build['#slots']['container_actions'] = $publication_form ?? $this->formBuilder->getForm(HomepagePublicationForm::class, $year);
    }
    $build['#slots']['frontpage_actions']['view'] = [
      '#type' => 'link',
      '#title' => $this->t('View frontpage'),
      '#url' => Url::fromRoute('<front>'),
    ];
    return $build;
  }

}
