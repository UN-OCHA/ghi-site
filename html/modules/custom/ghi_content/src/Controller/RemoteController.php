<?php

namespace Drupal\ghi_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\ghi_content\RemoteContent\RemoteArticleInterface;
use Drupal\ghi_content\RemoteContent\RemoteContentInterface;
use Drupal\ghi_content\RemoteContent\RemoteDocumentInterface;
use Drupal\ghi_content\RemoteSource\RemoteSourceInterface;
use Drupal\ghi_content\RemoteSource\RemoteSourceManager;
use Drupal\ghi_form_elements\Helpers\AutocompleteSuggestion;
use Drupal\ghi_form_elements\Helpers\TagifyIntegration;
use GuzzleHttp\Exception\ClientException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Returns responses for System routes.
 */
class RemoteController extends ControllerBase {

  /**
   * The remote source manager.
   *
   * @var \Drupal\ghi_content\RemoteSource\RemoteSourceManager
   */
  private $remoteSourceManager;

  /**
   * Public constructor.
   */
  public function __construct(RemoteSourceManager $remote_source_manager) {
    $this->remoteSourceManager = $remote_source_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('plugin.manager.remote_source')
    );
  }

  /**
   * Builds article autocomplete suggestions.
   */
  public function autocompleteArticle(RemoteSourceInterface $remote_source, Request $request) {

    $matches = [];
    $string = $request->query->get('q');
    if (empty($string)) {
      return new JsonResponse($matches);
    }

    try {
      $articles = $remote_source->searchArticlesByTitle($string);
    }
    catch (ClientException $e) {
      // Just catch it for the moment.
    }

    if (!empty($articles)) {
      $matches = array_map(function (RemoteArticleInterface $article) {
        return $this->buildAutocompleteMatch($article);
      }, $articles);
    }
    return new JsonResponse($matches);

  }

  /**
   * Builds document autocomplete suggestions.
   */
  public function autocompleteDocument(RemoteSourceInterface $remote_source, Request $request) {

    $matches = [];
    $string = $request->query->get('q');
    if (empty($string)) {
      return new JsonResponse($matches);
    }

    try {
      $documents = $remote_source->searchDocumentsByTitle($string);
    }
    catch (ClientException $e) {
      // Just catch it for the moment.
    }
    if (!empty($documents)) {
      $matches = array_map(function (RemoteDocumentInterface $document) {
        return $this->buildAutocompleteMatch($document);
      }, $documents);
    }
    return new JsonResponse($matches);

  }

  /**
   * Builds a suggestion with display-only tags and a title/ID reference value.
   *
   * @param \Drupal\ghi_content\RemoteContent\RemoteContentInterface $content
   *   The remote content to select.
   *
   * @return array
   *   The escaped suggestion label and reference value.
   */
  private function buildAutocompleteMatch(RemoteContentInterface $content): array {
    $title = $content->getTitle();
    $tags = array_unique(array_merge($content->getContentSpaceTags() ?? [], $content->getContentTags() ?? []));
    return [
      'value' => $title . ' (' . $content->getId() . ')',
      'tagify' => TagifyIntegration::remoteItem($content),
      'label' => (string) AutocompleteSuggestion::label($title, $tags ? [$this->t('Tags: @tags', ['@tags' => implode(', ', $tags)])] : []),
    ];
  }

  /**
   * List available remote sources.
   */
  public function listRemoteSources() {
    $remote_sources = $this->remoteSourceManager->getDefinitions();
    $header = [
      $this->t('Name'),
      $this->t('Description'),
      $this->t('Operations'),
    ];
    $rows = [];

    if (!empty($remote_sources)) {
      foreach ($remote_sources as $remote_source) {
        $rows[] = [
          $remote_source['label'],
          $remote_source['description'],
          Link::createFromRoute($this->t('Configure'), 'ghi_content.remote.settings', [
            'remote_source' => $remote_source['id'],
          ]),
        ];
      }
    }

    return [
      '#theme' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No remote sources are currently available'),
    ];
  }

}
