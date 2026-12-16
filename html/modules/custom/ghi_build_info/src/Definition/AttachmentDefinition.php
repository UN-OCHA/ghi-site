<?php

namespace Drupal\ghi_build_info\Definition;

/**
 * Immutable inspection model shared by legacy and ActivityInfo adapters.
 */
final class AttachmentDefinition {

  /**
   * Constructs an attachment definition from normalized metadata.
   *
   * @param array $data
   *   Shared field metadata and attachment type/applicability.
   * @param array $identifiers
   *   Private legacy aliases/indexes mapped to candidate field keys.
   */
  public function __construct(private readonly array $data, private readonly array $identifiers = []) {}

  /**
   * Returns the source-scoped definition ID.
   */
  public function id(): string {
    return $this->data['id'];
  }

  /**
   * Returns the source label.
   */
  public function label(): string {
    return $this->data['label'];
  }

  /**
   * Returns all permitted fields, including explicitly unavailable bindings.
   */
  public function getFields(): array {
    return $this->data['fields'];
  }

  /**
   * Returns usable selector options, independently of whether values exist.
   */
  public function getFieldOptions(?string $phase = NULL): array {
    $fields = array_filter($this->getFields(), fn (array $field) => $field['available'] && ($phase === NULL || $field['phase'] === $phase));
    return array_column($fields, 'label', 'key');
  }

  /**
   * Resolves a field key, legacy metric alias, or preserved legacy index.
   */
  public function resolveField(mixed $identifier): ?array {
    if (!is_string($identifier) && !is_int($identifier)) {
      return NULL;
    }
    foreach ($this->getFields() as $field) {
      if ($field['key'] === $identifier) {
        return $field;
      }
    }
    $alias = is_int($identifier) || ctype_digit($identifier) ? (string) (int) $identifier : $identifier;
    $keys = array_values(array_unique($this->identifiers[$alias] ?? []));
    $fields = array_column($this->getFields(), NULL, 'key');
    return count($keys) === 1 ? ($fields[$keys[0]] ?? NULL) : NULL;
  }

  /**
   * Returns a serializable array, never a persisted PHP object graph.
   */
  public function toArray(): array {
    return $this->data;
  }

}
