<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
use OCA\SignMe\Service\ReportService;
use OCA\SignMe\Service\Util;
$u = $_['urls'];
$r = $_['report'];
$ranges = ['30' => $l->t('Last 30 days'), '90' => $l->t('Last 90 days'), '365' => $l->t('Last 12 months'), 'all' => $l->t('All time')];
$link = fn(array $p) => $u->linkToRoute('signme.report.index', $p + ['range' => $_['range'], 'scope' => $_['scope']]);
$dur = fn($h) => ReportService::duration($h === null ? null : (float) $h);
$pct = fn($v) => $v === null ? '—' : $v . '%';
$max = max(1, ...array_map(fn($m) => max($m['sent'], $m['completed']), $r['monthly'] ?: [['sent' => 0, 'completed' => 0]]));
?>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head">
    <div><h2><?php p($l->t('Reports')); ?></h2>
      <p class="muted"><?php p($_['scope'] === 'all' ? $l->t('Envelopes sent by everyone, by when they were sent.') : $l->t('Envelopes you sent, by when they were sent.')); ?></p></div>
    <div class="row">
      <a class="btn" href="<?php p($u->linkToRoute('signme.page.index', ['view' => 'sent'])); ?>">← <?php p($l->t('Back to Signatures')); ?></a>
      <a class="btn" href="<?php p($u->linkToRoute('signme.report.export', ['range' => $_['range'], 'scope' => $_['scope']])); ?>"><?php p($l->t('Download CSV')); ?></a>
    </div>
  </div>

  <div class="filters">
    <?php foreach ($ranges as $k => $label): ?><a class="<?php p($_['range'] === (string) $k ? 'active' : ''); ?>" href="<?php p($link(['range' => (string) $k])); ?>"><?php p($label); ?></a><?php endforeach; ?>
    <?php if ($_['canOversee']): ?>
      <span class="sep"></span>
      <a class="<?php p($_['scope'] === 'mine' ? 'active' : ''); ?>" href="<?php p($link(['scope' => 'mine'])); ?>"><?php p($l->t('Mine')); ?></a>
      <a class="<?php p($_['scope'] === 'all' ? 'active' : ''); ?>" href="<?php p($link(['scope' => 'all'])); ?>"><?php p($l->t('Everyone')); ?></a>
    <?php endif; ?>
  </div>

  <?php if (!$r['sent']): ?>
    <div class="empty"><div class="big">📊</div><p><?php p($l->t('Nothing was sent in this period.')); ?></p></div>
  <?php else: ?>
  <div class="kpis">
    <div class="kpi"><b><?php p((string) $r['sent']); ?></b><span><?php p($l->t('Sent')); ?></span></div>
    <div class="kpi"><b><?php p((string) $r['completed']); ?></b><span><?php p($l->t('Completed')); ?></span></div>
    <div class="kpi"><b><?php p((string) $r['waiting']); ?></b><span><?php p($l->t('Waiting')); ?></span></div>
    <div class="kpi"><b><?php p($pct($r['completionRate'])); ?></b><span><?php p($l->t('Completion rate')); ?></span></div>
    <div class="kpi"><b><?php p($dur($r['medianHoursToComplete'])); ?></b><span><?php p($l->t('Typical time to complete')); ?></span></div>
    <div class="kpi"><b><?php p($dur($r['medianHoursToFirstView'])); ?></b><span><?php p($l->t('Typical time until opened')); ?></span></div>
  </div>
  <p class="muted small"><?php p($l->t('Completion rate counts finished envelopes only: completed out of completed, declined, voided and expired. Typical times are medians.')); ?>
    <?php p($l->t('Declined: %1$s · Voided: %2$s · Expired: %3$s · Sent in bulk: %4$s · Average time to complete: %5$s', [$r['declined'], $r['voided'], $r['expired'], $r['bulkSent'], $dur($r['averageHoursToComplete'])])); ?></p>

  <?php if (count($r['monthly']) > 1): ?>
  <div class="card">
    <h3><?php p($l->t('By month')); ?></h3>
    <div class="legend small"><span class="sw sent"></span> <?php p($l->t('Sent')); ?> <span class="sw done"></span> <?php p($l->t('Completed')); ?></div>
    <div class="bars" role="table">
      <?php foreach ($r['monthly'] as $m): ?>
        <div class="bar" role="row" title="<?php p($m['month'] . ': ' . $l->t('%1$s sent, %2$s completed', [$m['sent'], $m['completed']])); ?>">
          <div class="cols"><i class="sent" style="height:<?php p((string) round(100 * $m['sent'] / $max)); ?>%"></i><i class="done" style="height:<?php p((string) round(100 * $m['completed'] / $max)); ?>%"></i></div>
          <span class="small muted"><?php p($m['month']); ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php foreach (['bySender' => $l->t('By sender'), 'byTemplate' => $l->t('By template')] as $key => $heading):
      if (!$r[$key] || ($key === 'bySender' && $_['scope'] !== 'all')) continue; ?>
  <div class="card">
    <h3><?php p($heading); ?></h3>
    <table class="list">
      <thead><tr><th><?php p($key === 'bySender' ? $l->t('Sender') : $l->t('Template')); ?></th><th><?php p($l->t('Sent')); ?></th><th><?php p($l->t('Completed')); ?></th><th><?php p($l->t('Waiting')); ?></th><th><?php p($l->t('Completion rate')); ?></th><th><?php p($l->t('Typical time to complete')); ?></th></tr></thead>
      <tbody>
      <?php foreach ($r[$key] as $g): ?>
        <tr>
          <td data-label="<?php p($key === 'bySender' ? $l->t('Sender') : $l->t('Template')); ?>"><b><?php p($g['name'] ?? $g['key']); ?></b></td>
          <td data-label="<?php p($l->t('Sent')); ?>"><?php p((string) $g['sent']); ?></td>
          <td data-label="<?php p($l->t('Completed')); ?>"><?php p((string) $g['completed']); ?></td>
          <td data-label="<?php p($l->t('Waiting')); ?>"><?php p((string) $g['waiting']); ?></td>
          <td data-label="<?php p($l->t('Completion rate')); ?>"><?php p($pct($g['rate'])); ?></td>
          <td data-label="<?php p($l->t('Typical time to complete')); ?>"><?php p($dur($g['medianHours'])); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</div>
</div>
