<?php

namespace Drupal\ghi_gho\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\ghi_gho\Entity\GhoYear;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides year titles and redirects the former standalone preview.
 */
class GhoYearController extends ControllerBase {

  /**
   * Builds a descriptive title for the year-management page.
   */
  public function title(GhoYear $gho_year) {
    return $this->t('GHO @year', ['@year' => $gho_year->label()]);
  }

  /**
   * Keeps existing preview links pointed at the merged management page.
   */
  public function redirectToOverview(GhoYear $gho_year, Request $request) {
    $query = $request->query->get('view') === 'publication' ? ['view' => 'publication'] : [];
    if ($query && $request->query->get('preview') === 'figures') {
      $query['preview'] = 'figures';
    }
    return $this->redirect('entity.gho_year.canonical', ['gho_year' => $gho_year->id()], ['query' => $query]);
  }

}
