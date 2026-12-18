<?php

namespace Drupal\gg_members\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\gg_members\MemberManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A new GUP/DAN grade for a member, with its certificate: shown in a pop-up
 * from the member form. Also removes one (the red button there).
 */
class GradeForm extends FormBase {

  public function __construct(protected MemberManager $memberManager) {}

  public static function create(ContainerInterface $container) {
    return new static($container->get('gg_members.manager'));
  }

  public function getFormId() {
    return 'gg_members_grade_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?int $member = NULL) {
    if (!$member || !$this->memberManager->getMember($member)) {
      throw new NotFoundHttpException();
    }
    $form['#prefix'] = '<div id="gg-members-grade-form">';
    $form['#suffix'] = '</div>';
    $form['#attributes']['class'][] = 'gg-members-grade-form';
    $form['#attached']['library'][] = 'gg_members/admin';
    // The Greek "Επιλογή αρχείου" button (js/file-input.js).
    $form['#attached']['library'][] = 'gg_members/ui';
    $form['member_id'] = ['#type' => 'value', '#value' => $member];
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -10];

    // The grades as buttons to tap: a row of GUP (10 → 1), a row of DAN.
    $gups = array_filter(MemberManager::gradeOptions(), fn($g) => str_ends_with($g, 'Gup'));
    $dans = array_filter(MemberManager::gradeOptions(), fn($g) => str_ends_with($g, 'Dan'));
    $form['grade'] = [
      '#type' => 'radios',
      '#title' => $this->t('Βαθμός'),
      '#options' => $gups + $dans,
      '#required' => TRUE,
      '#attributes' => ['class' => ['gg-grade-picker']],
      '#prefix' => '<div class="gg-grade-picker-wrap">',
      '#suffix' => '</div>',
    ];
    foreach (array_keys($dans) as $dan) {
      $form['grade'][$dan]['#wrapper_attributes']['class'][] = 'is-dan';
    }
    // Two blocks with a small heading each, GUP and DAN, side by side
    // where they fit.
    $form['grade']['10 Gup']['#prefix'] = '<div class="gg-grade-picker__block"><div class="gg-grade-picker__group">GUP</div><div class="gg-grade-picker__grid">';
    $form['grade']['1 Gup']['#suffix'] = '</div></div>';
    $form['grade']['1 Dan']['#prefix'] = '<div class="gg-grade-picker__block"><div class="gg-grade-picker__group">DAN</div><div class="gg-grade-picker__grid">';
    $form['grade']['9 Dan']['#suffix'] = '</div></div>';
    // A grade they already have can't be picked again.
    foreach ($this->memberManager->getGrades($member) as $had) {
      if (isset($form['grade']['#options'][$had->grade])) {
        $form['grade'][$had->grade]['#disabled'] = TRUE;
        $form['grade'][$had->grade]['#wrapper_attributes']['class'][] = 'is-taken';
        $form['grade'][$had->grade]['#wrapper_attributes']['title'] = $this->t('Το έχει ήδη');
      }
    }
    $form['file'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('Αρχείο (δίπλωμα)'),
      '#description' => $this->t('PDF, JPG ή PNG, έως 5 MB. Προαιρετικό.'),
      '#upload_location' => 'private://gg_members/grades',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'pdf jpg jpeg png'],
        'FileSizeLimit' => ['fileLimit' => 5 * 1024 * 1024],
      ],
      '#after_build' => [[MemberForm::class, 'translateFileButtons']],
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Αποθήκευση'),
      '#button_type' => 'primary',
      // In the pop-up: save without leaving it until it worked.
      '#ajax' => ['callback' => '::ajaxSubmit', 'wrapper' => 'gg-members-grade-form'],
    ];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state) {
    $grade = (string) $form_state->getValue('grade');
    foreach ($this->memberManager->getGrades((int) $form_state->getValue('member_id')) as $had) {
      if ($had->grade === $grade) {
        $form_state->setErrorByName('grade', $this->t('Το μέλος έχει ήδη τον βαθμό @grade.', ['@grade' => $grade]));
        return;
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $member = (int) $form_state->getValue('member_id');
    $fids = array_filter((array) $form_state->getValue('file'));
    $this->memberManager->addGrade($member, (string) $form_state->getValue('grade'), date('Y-m-d'), $fids ? (int) reset($fids) : NULL);
    $this->messenger()->addStatus($this->t('Ο βαθμός προστέθηκε.'));
    $form_state->setRedirectUrl($this->editUrl($member));
  }

  /**
   * The pop-up's answer: the form again with its errors, or back to the
   * member form, where the new grade now shows.
   */
  public function ajaxSubmit(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    if ($form_state->hasAnyErrors()) {
      $response->addCommand(new ReplaceCommand('#gg-members-grade-form', $form));
      return $response;
    }
    $response->addCommand(new RedirectCommand($this->editUrl((int) $form_state->getValue('member_id'))->toString()));
    return $response;
  }

  /**
   * Removes one grade (the red "Αφαίρεση" on the member form, after "Είστε
   * σίγουρος;"), then back to the member form.
   */
  public function remove(int $member, int $grade): RedirectResponse {
    $this->memberManager->removeGrade($member, $grade);
    $this->messenger()->addStatus($this->t('Ο βαθμός αφαιρέθηκε.'));
    return new RedirectResponse($this->editUrl($member)->toString());
  }

  /**
   * The member form, keeping the roster's ?back= so "Όλα τα μέλη" still
   * returns to the right page.
   */
  protected function editUrl(int $member): Url {
    return MemberManager::withBack(Url::fromRoute('gg_members.member_edit', ['member' => $member]), MemberManager::backFromRequest());
  }

}
