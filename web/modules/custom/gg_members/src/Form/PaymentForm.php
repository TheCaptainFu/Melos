<?php

namespace Drupal\gg_members\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\gg_members\MemberManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Records a payment for one member and lists their payment history.
 */
class PaymentForm extends FormBase {

  protected \stdClass $member;

  public function __construct(protected MemberManager $memberManager) {}

  public static function create(ContainerInterface $container) {
    return new static($container->get('gg_members.manager'));
  }

  public function getFormId() {
    return 'gg_members_payment_form';
  }

  /**
   * Title callback for the route.
   */
  public function title(int $member): string {
    $record = $this->memberManager->getMember($member);
    return $record ? (string) $this->t('Πληρωμές: @name', ['@name' => $record->name]) : (string) $this->t('Πληρωμές');
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?int $member = NULL) {
    $record = $member ? $this->memberManager->getMember($member) : NULL;
    if (!$record) {
      throw new NotFoundHttpException();
    }
    $this->member = $record;

    $form['#attributes']['class'][] = 'gg-members-admin';
    $form['#attributes']['class'][] = 'gm';
    $form['#attributes']['class'][] = 'gm-payform';
    $form['#attached']['library'][] = 'gg_members/admin';
    $form['#attached']['library'][] = 'gg_members/ui';

    $form['back'] = MemberManager::backLinks($member);

    $form['member_id'] = ['#type' => 'value', '#value' => $member];

    $stats = $this->memberManager->getMemberStats($member);
    $form['stats'] = [
      '#markup' => $this->buildStatsMarkup($stats),
    ];

    $ledger = $this->memberManager->getLedger($member);
    $unpaidMonths = MemberManager::openMonths($ledger);

    $intro = (string) $this->t('Μηνιαία συνδρομή: @fee€.', ['@fee' => MemberManager::formatMoney($record->monthly_fee)]);
    $fees = $this->memberManager->getFeeHistory($member);
    if (count($fees) > 1) {
      $changes = [];
      foreach ($fees as $from => $fee) {
        $changes[] = $this->t('@fee€ από @month', ['@fee' => MemberManager::formatMoney($fee), '@month' => MemberManager::formatMonth($from)]);
      }
      $intro .= ' ' . $this->t('Αλλαγές συνδρομής: @changes.', ['@changes' => implode(', ', $changes)]);
    }
    $form['intro'] = [
      '#markup' => '<p class="gg-members-legend">' . Html::escape($intro) . '</p>',
    ];

    if ($unpaidMonths) {
      $form['unpaid'] = [
        '#markup' => '<div class="gg-members-unpaid-banner">'
          . '<strong>' . $this->formatPlural(count($unpaidMonths), 'Χρωστάει 1 μήνα (@total€):', 'Χρωστάει @count μήνες (@total€):', [
            '@total' => MemberManager::formatMoney(MemberManager::outstanding($unpaidMonths)),
          ]) . '</strong> '
          . Html::escape(implode(', ', array_map([MemberManager::class, 'formatLedgerMonth'], array_keys($unpaidMonths), $unpaidMonths)))
          . '</div>',
      ];
    }
    else {
      $form['unpaid'] = [
        '#markup' => '<div class="gg-members-unpaid-banner gg-members-unpaid-banner--clear">' . $this->t('Ενήμερος — καμία εκκρεμότητα.') . '</div>',
      ];
    }

    $payableMonths = $this->memberManager->getPayableMonths($member);

    $form['payment'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Καταχώρηση πληρωμής'),
      '#attributes' => ['class' => ['gg-members-fieldset']],
    ];

    if (!$payableMonths) {
      // Every month from enrollment through MONTHS_AHEAD months ahead is
      // already settled — nothing legitimate left to record right now.
      $form['payment']['empty'] = [
        '#markup' => '<p class="gg-members-legend">' . $this->formatPlural(MemberManager::MONTHS_AHEAD, 'Δεν υπάρχει μήνας προς πληρωμή αυτή τη στιγμή — όλοι οι μήνες μέχρι και 1 μήνα μπροστά είναι ήδη εξοφλημένοι.', 'Δεν υπάρχει μήνας προς πληρωμή αυτή τη στιγμή — όλοι οι μήνες μέχρι και @count μήνες μπροστά είναι ήδη εξοφλημένοι.') . '</p>',
      ];
      $this->buildHistory($form, $member);
      return $form;
    }

    $form['#attributes']['class'][] = 'gg-members-payment-form';
    $form['#attached']['library'][] = 'gg_members/payment_form';

    // Each month a card: the month, what's left on it, and a word when
    // it's late or partly paid.
    $currentMonth = (new \DateTimeImmutable('first day of this month'))->format('Y-m');
    $options = [];
    foreach ($payableMonths as $month => $entry) {
      $note = '';
      $late = FALSE;
      if ($entry['paid'] > 0) {
        $note = (string) $this->t('υπόλοιπο από @due€', ['@due' => MemberManager::formatMoney($entry['due'])]);
      }
      elseif ($month < $currentMonth) {
        $note = (string) $this->t('καθυστερεί');
        $late = TRUE;
      }
      $options[$month] = Markup::create(
        '<span class="gm-month__name">' . Html::escape(MemberManager::formatMonth($month)) . '</span>'
        . '<span class="gm-month__amount">' . Html::escape(MemberManager::formatMoney($entry['remaining'])) . '€'
        . ($note !== '' ? ' <span class="gm-month__note' . ($late ? ' is-late' : '') . '">· ' . Html::escape($note) . '</span>' : '')
        . '</span>'
      );
    }
    $firstMonth = array_key_first($payableMonths);

    $form['payment']['months'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Μήνες'),
      '#description' => $this->t('Διάλεξε έναν ή περισσότερους μήνες· το ποσό συμπληρώνεται μόνο του. Για μερική πληρωμή βάλε μικρότερο ποσό — ο τελευταίος μήνας μένει με υπόλοιπο.'),
      '#options' => $options,
      '#default_value' => [$firstMonth],
      '#required' => TRUE,
    ];
    foreach ($payableMonths as $month => $entry) {
      // Read by payment-form.js to keep the amount in step with the ticks.
      $form['payment']['months'][$month]['#attributes']['data-remaining'] = number_format($entry['remaining'], 2, '.', '');
    }

    $form['payment']['amount'] = [
      '#type' => 'number',
      '#title' => $this->t('Ποσό (€)'),
      '#step' => 0.01,
      // The browser's own check; the server's is validateForm(), in Greek
      // (#min would answer in Drupal's English).
      '#attributes' => ['min' => '0.01'],
      '#required' => TRUE,
      '#default_value' => number_format($payableMonths[$firstMonth]['remaining'], 2, '.', ''),
    ];
    $form['payment']['payment_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Ημερομηνία πληρωμής'),
      '#required' => TRUE,
      '#default_value' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
    ];
    $form['payment']['notes'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Σημειώσεις'),
      '#maxlength' => 255,
    ];

    // In the payment's own card, not below the history.
    $form['payment']['actions'] = ['#type' => 'actions'];
    $form['payment']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Καταχώρηση πληρωμής'),
      '#button_type' => 'primary',
    ];

    $this->buildHistory($form, $member);

    return $form;
  }

  /**
   * Builds the per-member stats bar (same visual style as the dashboard's
   * roster-wide one, scoped to just this member).
   */
  protected function buildStatsMarkup(array $stats): string {
    $lastPayment = $stats['last_payment_date'] ? self::dmy($stats['last_payment_date']) : (string) $this->t('Καμία ακόμα');

    $items = [
      [number_format($stats['total_paid'], 2, ',', '.') . '€', $this->t('Σύνολο πληρωμών')],
      [(string) $stats['payment_count'], $this->t('Αριθμός πληρωμών')],
      [$lastPayment, $this->t('Τελευταία πληρωμή')],
    ];

    $html = '<div class="gg-members-stats">';
    foreach ($items as [$value, $label]) {
      $html .= '<div class="gg-members-stat">'
        . '<span class="gg-members-stat__value">' . Html::escape($value) . '</span>'
        . '<span class="gg-members-stat__label">' . Html::escape($label) . '</span>'
        . '</div>';
    }
    $html .= '</div>';

    return $html;
  }

  /**
   * Adds a read-only table of past payments, with removal.
   */
  protected function buildHistory(array &$form, int $memberId): void {
    $fullHistory = $this->memberManager->getPaymentHistory($memberId);

    $form['history'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Ιστορικό πληρωμών'),
      '#attributes' => ['class' => ['gg-members-fieldset']],
    ];

    if (!$fullHistory) {
      $form['history']['empty'] = [
        '#markup' => '<p class="gg-members-legend">' . $this->t('Δεν υπάρχουν καταχωρημένες πληρωμές ακόμα.') . '</p>',
      ];
      return;
    }

    $pagerManager = \Drupal::service('pager.manager');
    $pager = $pagerManager->createPager(count($fullHistory), 5);
    $page = $pager->getCurrentPage();
    $history = array_slice($fullHistory, $page * 5, 5);

    $form['history']['table'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['gg-members-table']],
      '#header' => [$this->t('Μήνας'), $this->t('Ποσό'), $this->t('Ημ/νία πληρωμής'), $this->t('Σημειώσεις'), ''],
      '#prefix' => '<div class="gg-members-table-scroll">',
      '#suffix' => '</div>',
    ];

    foreach ($history as $payment) {
      $id = (int) $payment->id;
      $form['history']['table'][$id]['month'] = ['#markup' => MemberManager::formatMonth($payment->month_covered)];
      $form['history']['table'][$id]['amount'] = ['#markup' => MemberManager::formatMoney($payment->amount) . '€'];
      $form['history']['table'][$id]['date'] = ['#markup' => self::dmy($payment->payment_date)];
      $form['history']['table'][$id]['notes'] = ['#markup' => $payment->notes ? Html::escape($payment->notes) : ''];
      $form['history']['table'][$id]['remove'] = [
        '#type' => 'submit',
        '#value' => $this->t('Αφαίρεση'),
        '#name' => 'remove_payment_' . $id,
        '#payment_id' => $id,
        '#limit_validation_errors' => [['member_id']],
        '#validate' => [],
        '#submit' => ['::removePayment'],
        '#attributes' => [
          'class' => ['gm-remove'],
          'onclick' => 'return confirm(' . json_encode((string) $this->t('Είστε σίγουρος ότι θέλετε να αφαιρέσετε την πληρωμή «@month — @amount€»;', [
            '@month' => MemberManager::formatMonth($payment->month_covered),
            '@amount' => MemberManager::formatMoney($payment->amount),
          ]), JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) . ');',
        ],
      ];
    }

    $form['history']['pager'] = ['#type' => 'pager'];
  }

  public function validateForm(array &$form, FormStateInterface $form_state) {
    $amount = $form_state->getValue('amount');
    if ($amount === '' || $amount === NULL || (float) $amount <= 0) {
      $form_state->setErrorByName('amount', $this->t('Παρακαλώ βάλε έγκυρο ποσό.'));
      return;
    }

    $months = array_keys(array_filter((array) $form_state->getValue('months')));
    if (!$months) {
      return;
    }

    // The checkboxes only list payable months, but check again server-side —
    // they could be stale if this tab was left open while a payment was
    // recorded elsewhere in the meantime.
    $memberId = (int) $form_state->getValue('member_id');
    $payable = $this->memberManager->getPayableMonths($memberId);
    $total = 0.0;
    foreach ($months as $month) {
      if (!isset($payable[$month])) {
        $form_state->setErrorByName('months', $this->t('Ο μήνας @month είναι ήδη εξοφλημένος ή δεν είναι έγκυρος για καταχώρηση πληρωμής.', ['@month' => MemberManager::formatMonth($month)]));
        return;
      }
      $total += $payable[$month]['remaining'];
    }

    if (round((float) $amount, 2) > round($total, 2)) {
      $form_state->setErrorByName('amount', $this->t('Το ποσό (@amount€) είναι μεγαλύτερο από το υπόλοιπο των μηνών που τσέκαρες (@total€).', [
        '@amount' => MemberManager::formatMoney($amount),
        '@total' => MemberManager::formatMoney($total),
      ]));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $memberId = (int) $form_state->getValue('member_id');

    $recorded = $this->memberManager->recordPayments(
      $memberId,
      array_keys(array_filter((array) $form_state->getValue('months'))),
      (float) $form_state->getValue('amount'),
      $form_state->getValue('payment_date'),
      trim((string) $form_state->getValue('notes')),
    );

    $parts = [];
    foreach ($recorded as $month => $share) {
      $parts[] = MemberManager::formatMonth($month) . ': ' . MemberManager::formatMoney($share) . '€';
    }
    $this->messenger()->addStatus($this->t('Η πληρωμή καταχωρήθηκε (@months).', ['@months' => implode(', ', $parts)]));
    $form_state->setRedirectUrl($this->paymentsUrl($memberId));
  }

  public function removePayment(array &$form, FormStateInterface $form_state) {
    $memberId = (int) $form_state->getValue('member_id');
    $id = (int) $form_state->getTriggeringElement()['#payment_id'];

    $this->memberManager->deletePayment($id, $memberId);
    $this->messenger()->addStatus($this->t('Η πληρωμή αφαιρέθηκε.'));
    $form_state->setRedirectUrl($this->paymentsUrl($memberId));
  }

  /**
   * 2026-12-04 → 04/12/2026, as on the profile.
   */
  protected static function dmy(string $date): string {
    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
    return $parsed ? $parsed->format('d/m/Y') : $date;
  }

  /**
   * This member's payments page, keeping the ?back= roster URL so the
   * "← Όλα τα μέλη" button still returns to the right roster page.
   */
  protected function paymentsUrl(int $memberId): \Drupal\Core\Url {
    return MemberManager::withBack(
      \Drupal\Core\Url::fromRoute('gg_members.payments', ['member' => $memberId]),
      MemberManager::backFromRequest()
    );
  }

}
