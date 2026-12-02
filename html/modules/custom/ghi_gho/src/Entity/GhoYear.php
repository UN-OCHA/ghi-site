<?php

namespace Drupal\ghi_gho\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityPublishedTrait;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\RevisionableContentEntityBase;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A production-managed publication decision for one GHO year.
 */
#[ContentEntityType(
  id: 'gho_year',
  label: new TranslatableMarkup('GHO year'),
  label_collection: new TranslatableMarkup('GHO years'),
  label_singular: new TranslatableMarkup('GHO year'),
  label_plural: new TranslatableMarkup('GHO years'),
  handlers: [
    'list_builder' => 'Drupal\ghi_gho\GhoYearListBuilder',
    'view_builder' => 'Drupal\Core\Entity\EntityViewBuilder',
    'form' => ['add' => 'Drupal\ghi_gho\Form\GhoYearForm'],
    'route_provider' => [
      'html' => 'Drupal\ghi_gho\GhoYearRouteProvider',
      'revision' => 'Drupal\Core\Entity\Routing\RevisionHtmlRouteProvider',
    ],
  ],
  base_table: 'gho_year',
  revision_table: 'gho_year_revision',
  admin_permission: 'manage gho publication',
  entity_keys: [
    'id' => 'year',
    'label' => 'year',
    'uuid' => 'uuid',
    'revision' => 'revision_id',
    'published' => 'status',
  ],
  revision_metadata_keys: [
    'revision_user' => 'revision_uid',
    'revision_created' => 'revision_timestamp',
    'revision_log_message' => 'revision_log',
  ],
  links: [
    'collection' => '/admin/content/gho-years',
    'add-form' => '/admin/content/gho-years/add',
    'canonical' => '/admin/content/gho-years/{gho_year}',
    'version-history' => '/admin/content/gho-years/{gho_year}/revisions',
    'revision' => '/admin/content/gho-years/{gho_year}/revisions/{gho_year_revision}/view',
  ],
)]
class GhoYear extends RevisionableContentEntityBase implements EntityChangedInterface, EntityPublishedInterface {

  use EntityChangedTrait;
  use EntityPublishedTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);
    // The year itself is the primary key: duplicate years cannot be inserted,
    // including concurrent submissions that both pass form validation.
    $fields['year'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Year'))
      ->setRequired(TRUE)
      ->addPropertyConstraints('value', ['Range' => ['min' => 1900, 'max' => 9999]])
      ->setDisplayOptions('form', ['type' => 'number', 'weight' => 0])
      ->setDisplayOptions('view', ['label' => 'above', 'type' => 'number_integer', 'weight' => 0]);
    $fields['status'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Publication status'))
      ->setDefaultValue(FALSE)
      ->setRevisionable(TRUE);
    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'))
      ->setRevisionable(TRUE);
    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage) {
    if ((int) $this->id() < 1900 || (int) $this->id() > 9999) {
      throw new EntityStorageException('An explicit four-digit GHO year is required.');
    }
    if ($this->isNew() && (int) $this->id() < \Drupal::service('ghi_gho.year_range')->getMinimumYear()) {
      throw new EntityStorageException('A GHO year cannot precede the earliest homepage year.');
    }
    if (!$this->isNew() && (string) $this->getOriginal()?->id() !== (string) $this->id()) {
      throw new EntityStorageException('An existing GHO year cannot be renamed.');
    }
    // Every save retains the previous decision, including programmatic saves.
    $this->setNewRevision(TRUE);
    $this->setRevisionUserId(\Drupal::currentUser()->id());
    $this->setRevisionCreationTime(\Drupal::time()->getRequestTime());
    parent::preSave($storage);
  }

}
