<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
use OCA\SignMe\Service\View;
$u = $_['urls'];
$b = $_['batch'];
$s = $_['stats'];
$pct = $s['total'] ? round(100 * $s['completed'] / $s['total']) : 0;
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json($_['config'])); ?></script>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head">
    <div><h2><?php p($b['name']); ?></h2>
      <p class="muted"><?php p($l->t('Bulk send by %1$s, %2$s · each person signs as %3$s', [$_['owner'], View::date($b['created_at']), $b['role']])); ?></p></div>
    <div class="row">
      <a class="btn" href="<?php p($u->linkToRoute('signme.page.index', ['view' => 'bulk'])); ?>">← <?php p($l->t('All bulk sends')); ?></a>
      <a class="btn" href="<?php p($u->linkToRoute('signme.bulk.export', ['uid' => $b['uid']])); ?>"><?php p($l->t('Download CSV')); ?></a>
    </div>
  </div>
  <div id="bulk-status" class="flash" hidden></div>

  <div class="kpis" id="bulk-kpis">
    <div class="kpi"><b data-k="total"><?php p((string) $s['total']); ?></b><span><?php p($l->t('People')); ?></span></div>
    <div class="kpi"><b data-k="completed"><?php p((string) $s['completed']); ?></b><span><?php p($l->t('Completed')); ?></span></div>
    <div class="kpi"><b data-k="waiting"><?php p((string) $s['waiting']); ?></b><span><?php p($l->t('Waiting')); ?></span></div>
    <div class="kpi"><b data-k="declined"><?php p((string) ($s['declined'] + $s['voided'] + $s['expired'])); ?></b><span><?php p($l->t('Declined, voided or expired')); ?></span></div>
    <?php if ($s['queued'] || $b['status'] === 'running'): ?><div class="kpi"><b data-k="queued"><?php p((string) $s['queued']); ?></b><span><?php p($l->t('Still to send')); ?></span></div><?php endif; ?>
    <?php if ($s['failed']): ?><div class="kpi bad"><b data-k="failed"><?php p((string) $s['failed']); ?></b><span><?php p($l->t('Not sent')); ?></span></div><?php endif; ?>
  </div>
  <div class="progress wide"><i style="width:<?php p((string) $pct); ?>%"></i></div>
  <p class="muted small"><?php p($l->t('%s complete', [$pct . '%'])); ?><?php if ($b['status'] === 'running'): ?> · <span id="bulk-running"><?php p($l->t('Sending copies… this page updates by itself.')); ?></span><?php endif; ?></p>

  <?php if ($_['mine']): ?>
  <div class="row bulk-actions">
    <?php if ($s['waiting']): ?><button type="button" class="btn" id="bulk-remind"><?php p($l->t('Remind everyone who hasn\'t signed')); ?></button><?php endif; ?>
    <?php if ($s['failed']): ?><button type="button" class="btn" id="bulk-retry"><?php p($l->t('Try the unsent copies again')); ?></button><?php endif; ?>
    <?php if ($s['waiting'] || $s['queued']): ?><button type="button" class="btn danger" id="bulk-void"><?php p($l->t('Void all unsigned copies')); ?></button><?php endif; ?>
  </div>
  <?php endif; ?>

  <table class="list">
    <thead><tr><th><?php p($l->t('Person')); ?></th><th><?php p($l->t('Status')); ?></th><th><?php p($l->t('Opened')); ?></th><th><?php p($l->t('Signed')); ?></th></tr></thead>
    <tbody>
    <?php foreach ($_['rows'] as $r): $env = $r['envelope']; ?>
      <tr>
        <td data-label="<?php p($l->t('Person')); ?>">
          <?php if ($env): ?><a class="title" href="<?php p($u->linkToRoute('signme.page.show', ['uid' => $env['uid']])); ?>"><?php p($r['name']); ?></a><?php else: ?><b><?php p($r['name']); ?></b><?php endif; ?>
          <div class="muted small"><?php p($r['userId'] ? $l->t('Nextcloud user %s', [$r['userId']]) : $r['email']); ?></div></td>
        <td data-label="<?php p($l->t('Status')); ?>">
          <?php if ($r['state'] === 'queued'): ?><span class="badge"><?php p($l->t('Waiting to be sent')); ?></span>
          <?php elseif ($r['state'] === 'failed'): ?><span class="badge declined"><?php p($l->t('Not sent')); ?></span><div class="muted small"><?php p((string) $r['error']); ?></div>
          <?php elseif ($env): ?><?php print_unescaped(View::badge($env['status'])); ?>
          <?php else: ?><span class="badge voided"><?php p($l->t('Deleted')); ?></span><?php endif; ?>
        </td>
        <td data-label="<?php p($l->t('Opened')); ?>" class="muted small"><?php p($r['viewedAt'] ? View::date($r['viewedAt']) : '—'); ?></td>
        <td data-label="<?php p($l->t('Signed')); ?>" class="muted small"><?php p($r['signedAt'] ? View::date($r['signedAt']) : '—'); ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
</div>
