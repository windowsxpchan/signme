<?php
/** @var array $_ */
use OCA\SignMe\Service\AuditService;
use OCA\SignMe\Service\SignatureData;
use OCA\SignMe\Service\Util;
use OCA\SignMe\Service\View;
$u = $_['urls'];
$env = $_['env'];
$owner = $_['owner'];
$uid = $env['uid'];
?>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head">
    <div>
      <h2><?php p($env['title']); ?></h2>
      <div class="row"><?php print_unescaped(View::badge($env['status'])); ?><span class="muted small"><?php p($l->t('Sent by %1$s · %2$s', [$owner['name'], View::time($env['sent_at'])])); ?></span></div>
    </div>
    <div class="row">
      <?php if ($_['signRid']): ?><a class="btn primary" href="<?php p($u->linkToRoute('signme.sign.userPage', ['rid' => $_['signRid']])); ?>"><?php p($l->t('Review and sign')); ?></a><?php endif; ?>
      <?php if ($env['status'] === 'completed' && $env['final_sha256']): ?>
        <a class="btn primary" href="<?php p($u->linkToRoute('signme.page.file', ['uid' => $uid, 'which' => 'signed', 'download' => 1])); ?>"><?php p($l->t('Download signed PDF')); ?></a>
        <?php if ($_['signedFileUrl']): ?><a class="btn" href="<?php p($_['signedFileUrl']); ?>"><?php p($l->t('Show in Files')); ?></a><?php endif; ?>
      <?php endif; ?>
      <a class="btn" href="<?php p($u->linkToRoute('signme.page.file', ['uid' => $uid, 'which' => 'original', 'download' => 1])); ?>"><?php p($l->t('Original')); ?></a>
      <?php if ($_['canManage'] && $env['status'] === 'sent'): ?><button type="button" class="btn danger" data-void="<?php p($u->linkToRoute('signme.page.void', ['uid' => $uid])); ?>"><?php p($l->t('Void')); ?></button><?php endif; ?>
    </div>
  </div>

  <?php if ($_['canManage'] && !$_['isOwner']): ?>
    <div class="flash info"><?php p($l->t('You can see this envelope because you oversee envelopes sent in this Nextcloud. Actions you take are recorded under your name.')); ?></div>
  <?php endif; ?>
  <?php if ($env['status'] === 'completed' && !$env['final_sha256'] && $_['canManage']): ?>
    <div class="flash err"><?php p($l->t('Everyone signed, but the signed PDF could not be generated.')); ?> <button type="button" class="link" data-seal="<?php p($u->linkToRoute('signme.page.seal', ['uid' => $uid])); ?>"><?php p($l->t('Try again')); ?></button></div>
  <?php endif; ?>

  <div class="card">
    <h3><?php p($l->t('Recipients')); ?></h3>
    <ul class="recips">
      <?php foreach ($_['recipients'] as $r): ?>
        <li>
          <div>
            <b><?php p($r['name']); ?></b><?php if ($r['user_id']): ?><span class="chip">Nextcloud</span><?php endif; ?>
            <div class="muted small"><?php p($r['email'] ?: $r['user_id']); ?><?php if ($env['sequential']): ?> · <?php p($l->t('order %s', [$r['routing_order']])); ?><?php endif; ?></div>
            <?php if ($r['status'] === 'signed'): ?><div class="muted small"><?php p($l->t('Signed %s', [View::time($r['signed_at'])])); ?></div><?php endif; ?>
            <?php if ($r['status'] === 'declined' && $r['decline_reason']): ?><div class="muted small"><?php p($l->t('Reason: %s', [$r['decline_reason']])); ?></div><?php endif; ?>
            <?php if (isset($_['sigs'][$r['id']])): ?><div class="sig-box"><?php print_unescaped(SignatureData::svg($_['sigs'][$r['id']], 160, 46)); ?></div><?php endif; ?>
          </div>
          <div class="row">
            <?php print_unescaped(View::badge($r['status'], true)); ?>
            <?php if ($_['canManage'] && $env['status'] === 'sent' && in_array($r['status'], ['sent', 'viewed'], true)): ?>
              <button type="button" class="btn sm" data-remind="<?php p($u->linkToRoute('signme.page.remind', ['uid' => $uid, 'rid' => (int) $r['id']])); ?>"><?php p($l->t('Remind')); ?></button>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>

  <div class="card">
    <h3><?php p($l->t('Details')); ?></h3>
    <dl class="kv">
      <dt><?php p($l->t('Envelope ID')); ?></dt><dd class="mono"><?php p($uid); ?></dd>
      <dt><?php p($l->t('Original file')); ?></dt><dd><?php p($env['original_name']); ?> · <?php p($l->n('%n page', '%n pages', (int) $env['page_count'])); ?></dd>
      <dt><?php p($l->t('Original SHA-256')); ?></dt><dd class="mono"><?php p($env['original_sha256']); ?></dd>
      <?php if ($env['final_sha256']): ?><dt><?php p($l->t('Signed PDF SHA-256')); ?></dt><dd class="mono"><?php p($env['final_sha256']); ?></dd><?php endif; ?>
      <?php if (!empty($env['upload_sha256'])): ?><dt><?php p($l->t('Uploaded file SHA-256')); ?></dt><dd class="mono"><?php p($env['upload_sha256']); ?> <span class="muted"><?php p($l->t('(protected; unlocked for signing)')); ?></span></dd><?php endif; ?>
      <dt><?php p($l->t('Signing order')); ?></dt><dd><?php p($env['sequential'] ? $l->t('Sequential') : $l->t('Any order')); ?></dd>
      <?php if ($env['status'] !== 'draft'): ?>
      <dt><?php p($l->t('Reminders')); ?></dt><dd><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL((int) $env['remind_days'])); ?><?php if ($env['status'] === 'sent' && (int) $env['remind_days'] > 0): ?> <span class="muted"><?php p($l->t('(automatic, to whoever hasn\'t signed yet)')); ?></span><?php endif; ?></dd>
      <dt><?php p($l->t('Expires')); ?></dt><dd><?php p(!empty($env['expires_at']) ? View::time($env['expires_at']) : $l->t('Never')); ?></dd>
      <?php endif; ?>
      <dt><?php p($l->t('Signed PDF')); ?></dt><dd><?php p(!empty($env['output_password']) ? $l->t('Password-protected (AES-256) with the password chosen when sending') : $l->t('Not password-protected')); ?></dd>
      <?php if ((string) $env['message'] !== ''): ?><dt><?php p($l->t('Message')); ?></dt><dd><?php p($env['message']); ?></dd><?php endif; ?>
      <dt><?php p($l->t('Audit trail')); ?></dt><dd><?php p($_['chainOk'] ? '✔ ' . $l->t('Intact (hash chain verified)') : '✖ ' . $l->t('The hash chain does not verify. The audit trail may have been altered.')); ?></dd>
    </dl>
  </div>

  <?php if ($_['canManage']): ?>
  <div class="card">
    <h3><?php p($l->t('Audit trail')); ?></h3>
    <table class="audit">
      <thead><tr><th><?php p($l->t('Time (UTC)')); ?></th><th><?php p($l->t('Event')); ?></th><th><?php p($l->t('Details (as recorded)')); ?></th><th><?php p($l->t('IP address')); ?></th></tr></thead>
      <tbody>
      <?php foreach ($_['events'] as $e): ?>
        <tr><td><?php p(gmdate('Y-m-d H:i:s', (int) strtotime($e['created_at']))); ?></td><td><b><?php p(AuditService::labelL($e['event'])); ?></b></td><td><?php p($e['detail']); ?></td><td><?php p($e['ip'] ?: '—'); ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <p><a href="<?php p($u->linkToRoute('signme.page.index', ['view' => $_['isOwner'] ? 'sent' : ($_['canManage'] ? 'all' : 'inbox')])); ?>">← <?php p($l->t('Back to Signatures')); ?></a></p>
</div>
</div>
