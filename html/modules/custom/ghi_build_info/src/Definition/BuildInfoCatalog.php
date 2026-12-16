<?php

namespace Drupal\ghi_build_info\Definition;

/**
 * Reusable field sets, separate attachment contexts, and shared calendars.
 */
final class BuildInfoCatalog {

  /**
   * The request-local definitions.
   *
   * @var \Drupal\ghi_build_info\Definition\AttachmentDefinition[]
   */
  private readonly array $definitions;

  /**
   * Constructs a catalog from normalized, serializable metadata.
   */
  public function __construct(private readonly array $data, private readonly array $debug = [], array $identifiers = []) {
    $definitions = [];
    foreach ($data['definitions'] as $definition) {
      $definitions[$definition['id']] = new AttachmentDefinition($definition, $identifiers[$definition['id']] ?? []);
    }
    $this->definitions = $definitions;
  }

  /**
   * Returns field sets without duplicating them for calendar/breakdown changes.
   */
  public function getDefinitions(): array {
    return $this->definitions;
  }

  /**
   * Returns the source-scoped definition or NULL.
   */
  public function getDefinition(string $id): ?AttachmentDefinition {
    return $this->definitions[$id] ?? NULL;
  }

  /**
   * Returns attachment contexts for one field set, or all contexts.
   */
  public function getContexts(?string $definition_id = NULL): array {
    return array_filter($this->data['contexts'] ?? [], fn (array $context) => $definition_id === NULL || $context['definition_id'] === $definition_id);
  }

  /**
   * Returns one context without exposing source model selections or bindings.
   */
  public function getContext(string $id): ?array {
    return $this->data['contexts'][$id] ?? NULL;
  }

  /**
   * Resolves shared calendars, optionally for just one selected field.
   */
  public function getCalendars(string $context_id, ?string $field_key = NULL): array {
    $context = $this->getContext($context_id);
    if (!$context) {
      return [];
    }
    $assignments = $field_key === NULL ? $context['field_calendars'] : [$context['field_calendars'][$field_key] ?? NULL];
    $keys = array_merge([], ...array_filter(array_values($assignments), 'is_array'));
    return array_intersect_key($this->data['calendars'] ?? [], array_flip($keys));
  }

  /**
   * Returns opt-in source evidence, separate from the consumer projection.
   */
  public function getDebugInfo(?string $definition_id = NULL): array {
    if ($definition_id === NULL) {
      return $this->debug;
    }
    $debug = $this->debug;
    unset($debug['source_snapshot']);
    $ids = $debug['definition_sources'][$definition_id] ?? [];
    $debug['source_catalog']['definitions'] = array_values(array_filter(
      $debug['source_catalog']['definitions'] ?? [],
      fn (array $profile) => in_array($profile['id'], $ids, TRUE),
    ));
    return $debug;
  }

  /**
   * Returns the normalized catalog as a serializable array.
   */
  public function toArray(): array {
    return $this->data;
  }

}
