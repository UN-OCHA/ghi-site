<?php

namespace Drupal\hpc_api\ApiObjects\Types;

use Drupal\hpc_api\ApiObjects\Type;

/**
 * Class for revision state objects.
 */
class RevisionState extends Type {

  public const REFERENCE_CODE_GHO = 'GHO';
  // The Data Store calls the revised GHO version "GHO Update".
  public const REFERENCE_CODE_GHO_REVISED = 'GHU';
  public const REFERENCE_CODE_PLAN_ORIGINAL = 'PLO';
  public const REFERENCE_CODE_PLAN_REVISED = 'PLR';

  /**
   * Fields required to identify revisions independently of their display names.
   */
  public const GRAPHQL_ITEMS = [...parent::GRAPHQL_ITEMS, 'ReferenceCode'];

  /**
   * Original revision state.
   */
  private const int PLAN_ORIGINAL = 1;

  /**
   * Current revision state.
   */
  private const int CURRENT = 2;

  /**
   * GHO revision state.
   */
  private const int GHO = 3;

  /**
   * Gets the stable revision reference code supplied by Fabric.
   */
  public function getReferenceCode(): ?string {
    return $this->getRawData()->ReferenceCode ?? NULL;
  }

  /**
   * Get the machine name of the revision state.
   *
   * @return string
   *   The machine name of the revision state.
   */
  public function getMachineName() {
    // Attachment value keys such as requirements_current are a legacy contract;
    // changing the API name from Current to PlanRevised must not rename them.
    return match ($this->id()) {
      self::PLAN_ORIGINAL => 'original',
      self::CURRENT => 'current',
      self::GHO => 'gho',
      default => 'invalid',
    };
  }

  /**
   * Check if this state represents the original plan revision.
   *
   * @return bool
   *   TRUE if this state represents the original plan revision.
   */
  public function isPlanOriginal() {
    return $this->id() == self::PLAN_ORIGINAL;
  }

  /**
   * Check if this state represents the current revision.
   *
   * @return bool
   *   TRUE if this state represents the current revision.
   */
  public function isCurrent() {
    return $this->id() == self::CURRENT;
  }

  /**
   * Check if this state represents the GHO revision.
   *
   * @return bool
   *   TRUE if this state represents the GHO revision.
   */
  public function isGho() {
    return $this->id() == self::GHO;
  }

}
