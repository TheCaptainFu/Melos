<?php

namespace Drupal\gg_members\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\gg_members\MemberManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Module settings: which calendar months aren't charged (e.g. the summer
 * when the academy is closed), globally and per class. Other modules add
 * their own sections (e.g. the fixed expenses, gg_members_expenses).
 */
class SettingsForm extends ConfigFormBase {

  protected MemberManager $memberManager;

  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->memberManager = $container->get('gg_members.manager');
    return $instance;
  }

  public function getFormId() {
    return 'gg_members_settings_form';
  }

  protected function getEditableConfigNames() {
    return ['gg_members.settings'];
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('gg_members.settings');

    $form['#attributes']['class'][] = 'gg-members-admin';
    $form['#attributes']['class'][] = 'gg-members-settings';
    $form['#attributes']['lang'] = 'el';
    $form['#attached']['library'][] = 'gg_members/admin';
    // The redesign's look: the member form's fields and buttons.
    $form['#attributes']['class'][] = 'gm';
    $form['#attributes']['class'][] = 'gm-memberform';
    $form['#attributes']['class'][] = 'gm-settingsform';
    $form['#attached']['library'][] = 'gg_members/ui';

    // 1. The classes: rename, reorder, add, remove (empty ones only).
    $this->buildClasses($form);

    // 2. Months without a fee.
    $form['general'] = self::section($this->t('Μήνες που δεν πληρώνουν'), $this->t('Τσεκάρετε τους μήνες που το τμήμα είναι κλειστό, π.χ. Ιούλιο και Αύγουστο. Αυτοί οι μήνες δεν χρεώνονται και δεν φαίνονται ως οφειλή, ούτε στους προηγούμενους χρόνους.'));
    $form['general']['free_months'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Για όλες τις τάξεις'),
      '#title_display' => 'invisible',
      '#options' => MemberManager::MONTH_NAMES,
      '#default_value' => $config->get('free_months') ?? [],
      '#prefix' => '<div class="gg-members-month-chips">',
      '#suffix' => '</div>',
    ];

    $overrides = [];
    foreach ($config->get('class_free_months') ?? [] as $override) {
      $overrides[(int) $override['tid']] = $override['months'] ?? [];
    }
    $classes = $this->memberManager->getClasses();
    if ($classes) {
      // Rarely needed, so tucked away — open by itself when it's in use.
      $form['general']['classes'] = [
        '#type' => 'details',
        '#title' => $this->t('Κάποια τάξη έχει διαφορετικό πρόγραμμα;'),
        '#open' => (bool) $overrides,
        '#attributes' => ['class' => ['gg-members-settings-details']],
        '#tree' => TRUE,
        '#parents' => ['classes'],
      ];
      $form['general']['classes']['intro'] = [
        '#markup' => '<p class="gg-members-legend">' . $this->t('Ανάψτε τον διακόπτη της τάξης και διαλέξτε τους δικούς της μήνες. Οι υπόλοιπες τάξεις ακολουθούν τους μήνες από πάνω.') . '</p>',
      ];
      foreach ($classes as $tid => $term) {
        // One card per class: a toggle switch, and the class's own months
        // underneath while it's on.
        $form['general']['classes'][$tid] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['gg-members-class-override']],
        ];
        $form['general']['classes'][$tid]['custom'] = [
          '#type' => 'checkbox',
          '#title' => $term->label(),
          '#default_value' => isset($overrides[$tid]),
          '#wrapper_attributes' => ['class' => ['gg-members-class-override__toggle']],
        ];
        $form['general']['classes'][$tid]['months'] = [
          '#type' => 'checkboxes',
          '#title' => $this->t('Μήνες χωρίς συνδρομή'),
          '#options' => MemberManager::MONTH_NAMES,
          '#default_value' => $overrides[$tid] ?? [],
          '#prefix' => '<div class="gg-members-month-chips">',
          '#suffix' => '</div>',
          '#states' => [
            'visible' => [':input[name="classes[' . $tid . '][custom]"]' => ['checked' => TRUE]],
          ],
        ];
      }
    }

    $form = parent::buildForm($form, $form_state);
    $form['actions']['#attributes']['class'][] = 'gg-members-settings-actions';
    $form['actions']['#attributes']['class'][] = 'gm-savebar';
    $form['actions']['submit']['#value'] = $this->t('Αποθήκευση ρυθμίσεων');
    // Removing a class that has members: say what happens, once.
    $form['actions']['submit']['#attributes']['onclick'] = 'var n=0;document.querySelectorAll("input[data-members]:checked").forEach(function(c){n+=+c.getAttribute("data-members")});'
      . 'return !n||confirm(' . json_encode((string) $this->t('Οι τάξεις που σβήνετε έχουν μέλη. Τα μέλη τους θα μείνουν χωρίς τάξη (δεν σβήνονται). Συνέχεια;')) . ');';
    return $form;
  }

  /**
   * The club's classes, managed here instead of in Drupal's own taxonomy
   * pages: one row per class (name, members, order, remove), and a field for
   * a new one.
   */
  protected function buildClasses(array &$form): void {
    $form['class_admin'] = self::section(
      $this->t('Τάξεις'),
      $this->t('Οι τάξεις του συλλόγου. Αλλάξτε ένα όνομα, σύρετε για να αλλάξει η σειρά, ή προσθέστε νέα. Αν σβήσετε τάξη με μέλη, τα μέλη μένουν χωρίς τάξη μέχρι να τους βάλετε νέα.')
    ) + ['#weight' => -40];
    $form['class_admin']['#attributes']['id'] = 'taxeis';

    $counts = $this->memberManager->classMemberCounts();
    $form['class_admin']['class_list'] = [
      '#type' => 'table',
      '#header' => [$this->t('Τάξη'), $this->t('Μέλη'), $this->t('Σειρά'), $this->t('Διαγραφή')],
      '#empty' => $this->t('Δεν υπάρχουν ακόμα τάξεις — προσθέστε την πρώτη από κάτω.'),
      '#tree' => TRUE,
      '#attributes' => ['class' => ['gg-members-class-table']],
      '#tabledrag' => [[
        'action' => 'order',
        'relationship' => 'sibling',
        'group' => 'gg-members-class-weight',
      ]],
    ];
    foreach ($this->memberManager->getClasses() as $tid => $term) {
      $count = $counts[$tid] ?? 0;
      $row = [
        '#attributes' => ['class' => ['draggable']],
        '#weight' => $term->getWeight(),
        'name' => [
          '#type' => 'textfield',
          '#title' => $this->t('Όνομα τάξης'),
          '#title_display' => 'invisible',
          '#default_value' => $term->label(),
          '#maxlength' => 255,
          '#size' => 30,
          '#required' => TRUE,
        ],
        'members' => [
          '#markup' => '<span class="gg-members-class-count">' . $this->formatPlural($count, '1 μέλος', '@count μέλη') . '</span>',
        ],
        'weight' => [
          '#type' => 'weight',
          '#title' => $this->t('Σειρά'),
          '#title_display' => 'invisible',
          '#default_value' => $term->getWeight(),
          '#delta' => 50,
          '#attributes' => ['class' => ['gg-members-class-weight']],
        ],
      ];
      // A class with members can go too: they're left without a class
      // (asked to confirm on save).
      $row['delete'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Διαγραφή'),
        '#title_display' => 'invisible',
        '#attributes' => ['data-members' => $count],
      ];
      $form['class_admin']['class_list'][$tid] = $row;
    }

    $form['class_admin']['new_class'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Νέα τάξη'),
      '#placeholder' => $this->t('π.χ. Παίδων (8-11)'),
      '#maxlength' => 255,
      '#size' => 30,
    ];
  }

  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);
    $names = [];
    foreach ((array) $form_state->getValue('class_list') as $tid => $row) {
      if (empty($row['delete'])) {
        $names[mb_strtolower(trim((string) $row['name']))] = $tid;
      }
    }
    if (count($names) < count(array_filter((array) $form_state->getValue('class_list'), fn($row) => empty($row['delete'])))) {
      $form_state->setErrorByName('class_list', $this->t('Δύο τάξεις έχουν το ίδιο όνομα.'));
    }
    $new = trim((string) $form_state->getValue('new_class'));
    if ($new !== '' && isset($names[mb_strtolower($new)])) {
      $form_state->setErrorByName('new_class', $this->t('Υπάρχει ήδη τάξη «@name».', ['@name' => $new]));
    }
  }

  /**
   * Saves the classes: names, order, removals (if still empty), the new one.
   */
  protected function saveClasses(FormStateInterface $form_state): void {
    $storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    $deleted = [];
    foreach ((array) $form_state->getValue('class_list') as $tid => $row) {
      $term = $storage->load($tid);
      if (!$term || $term->bundle() !== 'gg_members_class') {
        continue;
      }
      if (!empty($row['delete'])) {
        // Its members are left without a class (not deleted).
        $this->memberManager->clearClass((int) $tid);
        $term->delete();
        $deleted[] = (int) $tid;
        continue;
      }
      $name = trim((string) $row['name']);
      $weight = (int) $row['weight'];
      if ($name !== '' && ($name !== $term->label() || $weight !== (int) $term->getWeight())) {
        $term->setName($name)->setWeight($weight)->save();
      }
    }
    $new = trim((string) $form_state->getValue('new_class'));
    if ($new !== '') {
      $max = 0;
      foreach ((array) $form_state->getValue('class_list') as $row) {
        $max = max($max, (int) $row['weight']);
      }
      $storage->create(['vid' => 'gg_members_class', 'name' => $new, 'weight' => $max + 1])->save();
    }
    // A removed class's own months go with it.
    if ($deleted) {
      $config = $this->config('gg_members.settings');
      $config->set('class_free_months', array_values(array_filter(
        $config->get('class_free_months') ?? [],
        fn($override) => !in_array((int) $override['tid'], $deleted, TRUE)
      )))->save();
    }
  }

  /**
   * A settings section: a card with a title and one plain sentence on what
   * it's for. Public, for the sections other modules add.
   */
  public static function section($title, $text): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['gg-members-card', 'gg-members-settings-section']],
      'header' => [
        '#weight' => -100,
        '#markup' => Markup::create('<div class="gg-members-settings-section__header">'
          . '<h2>' . Html::escape($title) . '</h2><p>' . Html::escape($text) . '</p></div>'),
      ],
    ];
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->saveClasses($form_state);

    $overrides = [];
    foreach ((array) $form_state->getValue('classes') as $tid => $values) {
      if (!empty($values['custom'])) {
        $overrides[] = [
          'tid' => (int) $tid,
          'months' => self::checkedMonths($values['months'] ?? []),
        ];
      }
    }

    $this->config('gg_members.settings')
      ->set('free_months', self::checkedMonths($form_state->getValue('free_months')))
      ->set('class_free_months', $overrides)
      ->save();

    $this->messenger()->addStatus($this->t('Οι ρυθμίσεις αποθηκεύτηκαν.'));
  }

  /**
   * The ticked months of a month checkboxes value, as sorted integers.
   */
  protected static function checkedMonths($value): array {
    $months = array_map('intval', array_keys(array_filter((array) $value)));
    sort($months);
    return $months;
  }

}
