<?php

namespace Drupal\gg_members\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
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
    $form['#attributes']['class'][] = 'gm-payments';
    $form['#attributes']['lang'] = 'el';
    $form['#attached']['library'][] = 'gg_members/admin';
    $form['#attached']['library'][] = 'gg_members/ui';

    $form['member_id'] = ['#type' => 'value', '#value' => $member];

    $back = MemberManager::backFromRequest();
    $stats = $this->memberManager->getMemberStats($member);
    $ledger = $this->memberManager->getLedger($member);
    $unpaidMonths = MemberManager::openMonths($ledger);

    $form['top'] = [
      '#markup' => Markup::create($this->topBarMarkup($member, $back)),
      '#cache' => ['contexts' => ['url.query_args:back']],
    ];
    $form['hero'] = [
      '#markup' => Markup::create($this->heroMarkup($record, $stats, $unpaidMonths, $this->memberManager->getFeeHistory($member))),
    ];

    $form['columns'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gm-columns', 'gm-columns--payments']],
    ];
    $form['columns']['pay'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gm-panel', 'gm-pay']],
      'title' => ['#markup' => '<h3 class="gm-panel__title">' . $this->t('Καταχώρηση πληρωμής') . '</h3>'],
    ];
    $form['columns']['history'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gm-panel', 'gm-history']],
    ];

    $payableMonths = $this->memberManager->getPayableMonths($member);

    if (!$payableMonths) {
      // Every month from enrollment through MONTHS_AHEAD months ahead is
      // already settled — nothing legitimate left to record right now.
      $form['columns']['pay']['empty'] = [
        '#markup' => '<p class="gm-muted-text">' . $this->formatPlural(MemberManager::MONTHS_AHEAD, 'Δεν υπάρχει μήνας προς πληρωμή αυτή τη στιγμή — όλοι οι μήνες μέχρι και 1 μήνα μπροστά είναι ήδη εξοφλημένοι.', 'Δεν υπάρχει μήνας προς πληρωμή αυτή τη στιγμή — όλοι οι μήνες μέχρι και @count μήνες μπροστά είναι ήδη εξοφλημένοι.') . '</p>',
      ];
      $this->buildHistory($form['columns']['history'], $member);
      return $form;
    }

    $form['#attributes']['class'][] = 'gg-members-payment-form';
    $form['#attached']['library'][] = 'gg_members/payment_form';

    // Each month a tile: the month, what's left on it, and whether it's
    // overdue (before this month) or already partly paid.
    $currentMonth = (new \DateTimeImmutable('first day of this month'))->format('Y-m');
    $options = [];
    foreach ($payableMonths as $month => $entry) {
      $note = '';
      if ($entry['paid'] > 0) {
        $note = (string) $this->t('υπόλοιπο από @due€', ['@due' => MemberManager::formatMoney($entry['due'])]);
      }
      elseif ($month < $currentMonth) {
        $note = (string) $this->t('καθυστερεί');
      }
      elseif ($month > $currentMonth) {
        $note = (string) $this->t('προπληρωμή');
      }
      $options[$month] = Markup::create(
        '<span class="gm-pick__month">' . Html::escape(MemberManager::formatMonth($month)) . '</span>'
        . '<span class="gm-pick__amount">' . Html::escape(MemberManager::formatMoney($entry['remaining'])) . '€</span>'
        . ($note !== '' ? '<span class="gm-pick__note' . ($month < $currentMonth && $entry['paid'] <= 0 ? ' is-late' : '') . '">' . Html::escape($note) . '</span>' : '')
      );
    }
    $firstMonth = array_key_first($payableMonths);

    $form['columns']['pay']['months'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Ποιους μήνες πληρώνει;'),
      '#description' => $this->t('Διάλεξε έναν ή περισσότερους. Αν το ποσό δεν φτάνει για όλους, ο τελευταίος μένει με υπόλοιπο.'),
      '#attributes' => ['class' => ['gm-picks']],
      '#options' => $options,
      '#default_value' => [$firstMonth],
      '#required' => TRUE,
    ];
    foreach ($payableMonths as $month => $entry) {
      // Read by payment-form.js to keep the amount in step with the ticks.
      $form['columns']['pay']['months'][$month]['#attributes']['data-remaining'] = number_format($entry['remaining'], 2, '.', '');
    }

    $form['columns']['pay']['row'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gm-pay__row']],
    ];
    $form['columns']['pay']['row']['amount'] = [
      '#type' => 'number',
      '#title' => $this->t('Ποσό (€)'),
      '#description' => $this->t('Μπαίνει μόνο του. Βάλε μικρότερο για μερική πληρωμή.'),
      '#field_suffix' => '€',
      '#step' => 0.01,
      '#min' => 0.01,
      '#required' => TRUE,
      '#default_value' => number_format($payableMonths[$firstMonth]['remaining'], 2, '.', ''),
    ];
    $form['columns']['pay']['row']['payment_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Ημερομηνία πληρωμής'),
      '#required' => TRUE,
      '#default_value' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
    ];
    $form['columns']['pay']['notes'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Σημειώσεις'),
      '#placeholder' => $this->t('π.χ. μετρητά, τράπεζα…'),
      '#maxlength' => 255,
    ];

    $form['columns']['pay']['actions'] = ['#type' => 'actions'];
    $form['columns']['pay']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Καταχώρηση πληρωμής'),
      '#attributes' => ['class' => ['gm-btn', 'gm-btn--primary', 'gm-btn--block']],
    ];

    $this->buildHistory($form['columns']['history'], $member);

    return $form;
  }

  /**
   * "‹ Όλα τα μέλη" on the left, the member's profile on the right.
   */
  protected function topBarMarkup(int $memberId, ?string $back): string {
    $list = MemberManager::listUrl($back)->toString();
    $profile = MemberManager::withBack(Url::fromRoute('gg_members.member_view', ['member' => $memberId]), $back)->toString();
    $edit = MemberManager::withBack(Url::fromRoute('gg_members.member_edit', ['member' => $memberId]), $back)->toString();
    return '<div class="gm-topbar">'
      . '<a href="' . Html::escape($list) . '" class="gm-back"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>' . $this->t('Όλα τα μέλη') . '</a>'
      . '<div class="gm-topbar__actions">'
      . '<a href="' . Html::escape($edit) . '" class="gm-btn gm-btn--ghost">' . $this->t('Επεξεργασία') . '</a>'
      . '<a href="' . Html::escape($profile) . '" class="gm-btn gm-btn--ghost"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6.5 8-6.5s8 2.5 8 6.5"/></svg>' . $this->t('Προφίλ μέλους') . '</a>'
      . '</div></div>';
  }

  /**
   * Who, their fee, what they've paid, and where they stand.
   */
  protected function heroMarkup(\stdClass $record, array $stats, array $unpaidMonths, array $fees): string {
    $name = (string) $record->name;
    $feeLine = (string) $this->t('Συνδρομή @fee€ τον μήνα', ['@fee' => MemberManager::formatMoney($record->monthly_fee)]);
    $changes = '';
    if (count($fees) > 1) {
      $parts = [];
      foreach ($fees as $from => $fee) {
        $parts[] = MemberManager::formatMoney($fee) . '€ ' . $this->t('από') . ' ' . MemberManager::formatMonth($from);
      }
      $changes = '<span class="gm-hero__sub">' . $this->t('Αλλαγές: @changes', ['@changes' => implode(' · ', $parts)]) . '</span>';
    }
    $last = $stats['last_payment_date'] ? \DateTimeImmutable::createFromFormat('Y-m-d', $stats['last_payment_date']) : FALSE;
    $facts = '<div class="gm-hero__facts">'
      . '<span><strong>' . number_format($stats['total_paid'], 2, ',', '.') . '€</strong> ' . $this->t('σύνολο') . '</span>'
      . '<span><strong>' . (int) $stats['payment_count'] . '</strong> ' . ($stats['payment_count'] == 1 ? $this->t('πληρωμή') : $this->t('πληρωμές')) . '</span>'
      . '<span>' . $this->t('Τελευταία') . ' <strong>' . ($last ? $last->format('d/m/Y') : $this->t('καμία')) . '</strong></span>'
      . '</div>';

    if ($unpaidMonths) {
      $tags = '';
      foreach ($unpaidMonths as $month => $entry) {
        $tags .= '<span class="gm-tag gm-tag--red">' . Html::escape(MemberManager::formatLedgerMonth($month, $entry)) . '</span>';
      }
      $balance = '<div class="gm-balance gm-balance--owes">'
        . '<span class="gm-balance__label">' . $this->t('Οφειλή') . '</span>'
        . '<span class="gm-balance__amount">' . MemberManager::formatMoney(MemberManager::outstanding($unpaidMonths)) . '€</span>'
        . '<span class="gm-balance__months">' . $tags . '</span>'
        . '</div>';
    }
    else {
      $balance = '<div class="gm-balance gm-balance--ok">'
        . '<span class="gm-balance__label">' . $this->t('Οφειλή') . '</span>'
        . '<span class="gm-balance__amount">' . $this->t('Ενήμερος') . '</span>'
        . '<span class="gm-balance__note">' . $this->t('Καμία εκκρεμότητα') . '</span>'
        . '</div>';
    }

    return '<section class="gm-hero">'
      . '<div class="gm-hero__who">'
      . '<span class="gm-avatar gm-avatar--xl gm-avatar--' . MemberManager::tone($name) . '" aria-hidden="true">' . Html::escape(MemberManager::initials($name)) . '</span>'
      . '<div class="gm-hero__text">'
      . '<h2 class="gm-hero__name">' . Html::escape($name) . '</h2>'
      . '<span class="gm-hero__sub gm-hero__sub--strong">' . Html::escape($feeLine) . '</span>'
      . $changes
      . $facts
      . '</div></div>'
      . $balance
      . '</section>';
  }

  /**
   * Adds a read-only table of past payments, with removal.
   */
  protected function buildHistory(array &$panel, int $memberId): void {
    $fullHistory = $this->memberManager->getPaymentHistory($memberId);

    $panel['head'] = [
      '#markup' => Markup::create('<div class="gm-panel__head"><h3 class="gm-panel__title">' . $this->t('Ιστορικό πληρωμών') . '</h3>'
        . ($fullHistory ? '<span class="gm-count">' . count($fullHistory) . '</span>' : '') . '</div>'),
    ];
    $form = &$panel;
    $form['history'] = [];

    if (!$fullHistory) {
      $form['history']['empty'] = [
        '#markup' => '<p class="gm-muted-text">' . $this->t('Δεν υπάρχουν καταχωρημένες πληρωμές ακόμα.') . '</p>',
      ];
      return;
    }

    $pagerManager = \Drupal::service('pager.manager');
    $pager = $pagerManager->createPager(count($fullHistory), 8);
    $page = $pager->getCurrentPage();
    $history = array_slice($fullHistory, $page * 8, 8);

    $form['history']['table'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['gm-paylist']],
      '#header' => [$this->t('Μήνας'), $this->t('Ποσό'), $this->t('Πληρώθηκε'), ''],
    ];

    foreach ($history as $payment) {
      $id = (int) $payment->id;
      $paid = \DateTimeImmutable::createFromFormat('Y-m-d', (string) $payment->payment_date);
      $form['history']['table'][$id]['month'] = [
        '#markup' => Markup::create('<span class="gm-paylist__month">' . Html::escape(MemberManager::formatMonth($payment->month_covered)) . '</span>'
          . ($payment->notes ? '<span class="gm-paylist__note">' . Html::escape($payment->notes) . '</span>' : '')),
      ];
      $form['history']['table'][$id]['amount'] = ['#markup' => Markup::create('<span class="gm-paylist__amount">' . MemberManager::formatMoney($payment->amount) . '€</span>')];
      $form['history']['table'][$id]['date'] = ['#markup' => $paid ? $paid->format('d/m/Y') : Html::escape((string) $payment->payment_date)];
      $form['history']['table'][$id]['remove'] = [
        '#type' => 'submit',
        '#value' => $this->t('Αφαίρεση'),
        '#attributes' => [
          'class' => ['gm-remove'],
          'title' => $this->t('Αφαίρεση πληρωμής'),
          'onclick' => 'return confirm(' . json_encode((string) $this->t('Να αφαιρεθεί αυτή η πληρωμή;')) . ');',
        ],
        '#name' => 'remove_payment_' . $id,
        '#payment_id' => $id,
        '#limit_validation_errors' => [['member_id']],
        '#validate' => [],
        '#submit' => ['::removePayment'],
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
