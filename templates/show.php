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
      <div class="row"><?php print_unescaped(View::badge($env['status'])); ?><span class="muted small">Sent by <?php p($owner['name']); ?> · <?php p(Util::fmtTime($env['sent_at'])); ?></span></div>
    </div>
    <div class="row">
      <?php if ($_['signRid']): ?><a class="btn primary" href="<?php p($u->linkToRoute('signme.sign.userPage', ['rid' => $_['signRid']])); ?>">Review and sign</a><?php endif; ?>
      <?php if ($env['status'] === 'completed' && $env['final_sha256']): ?>
        <a class="btn primary" href="<?php p($u->linkToRoute('signme.page.file', ['uid' => $uid, 'which' => 'signed', 'download' => 1])); ?>">Download signed PDF</a>
        <?php if ($_['signedFileUrl']): ?><a class="btn" href="<?php p($_['signedFileUrl']); ?>">Show in Files</a><?php endif; ?>
      <?php endif; ?>
      <a class="btn" href="<?php p($u->linkToRoute('signme.page.file', ['uid' => $uid, 'which' => 'original', 'download' => 1])); ?>">Original</a>
      <?php if ($_['canManage'] && $env['status'] === 'sent'): ?><button type="button" class="btn danger" data-void="<?php p($u->linkToRoute('signme.page.void', ['uid' => $uid])); ?>">Void</button><?php endif; ?>
    </div>
  </div>

  <?php if ($_['canManage'] && !$_['isOwner']): ?>
    <div class="flash info">You can see this envelope because you oversee envelopes sent in this Nextcloud. Actions you take are recorded under your name.</div>
  <?php endif; ?>
  <?php if ($env['status'] === 'completed' && !$env['final_sha256'] && $_['canManage']): ?>
    <div class="flash err">Everyone signed, but the signed PDF could not be generated. <button type="button" class="link" data-seal="<?php p($u->linkToRoute('signme.page.seal', ['uid' => $uid])); ?>">Try again</button></div>
  <?php endif; ?>

  <div class="card">
    <h3>Recipients</h3>
    <ul class="recips">
      <?php foreach ($_['recipients'] as $r): ?>
        <li>
          <div>
            <b><?php p($r['name']); ?></b><?php if ($r['user_id']): ?><span class="chip">Nextcloud</span><?php endif; ?>
            <div class="muted small"><?php p($r['email'] ?: $r['user_id']); ?><?php if ($env['sequential']): ?> · order <?php p((string) $r['routing_order']); ?><?php endif; ?></div>
            <?php if ($r['status'] === 'signed'): ?><div class="muted small">Signed <?php p(Util::fmtTime($r['signed_at'])); ?></div><?php endif; ?>
            <?php if ($r['status'] === 'declined' && $r['decline_reason']): ?><div class="muted small">Reason: <?php p($r['decline_reason']); ?></div><?php endif; ?>
            <?php if (isset($_['sigs'][$r['id']])): ?><div class="sig-box"><?php print_unescaped(SignatureData::svg($_['sigs'][$r['id']], 160, 46)); ?></div><?php endif; ?>
          </div>
          <div class="row">
            <?php print_unescaped(View::badge($r['status'], true)); ?>
            <?php if ($_['canManage'] && $env['status'] === 'sent' && in_array($r['status'], ['sent', 'viewed'], true)): ?>
              <button type="button" class="btn sm" data-remind="<?php p($u->linkToRoute('signme.page.remind', ['uid' => $uid, 'rid' => (int) $r['id']])); ?>">Remind</button>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>

  <div class="card">
    <h3>Details</h3>
    <dl class="kv">
      <dt>Envelope ID</dt><dd class="mono"><?php p($uid); ?></dd>
      <dt>Original file</dt><dd><?php p($env['original_name']); ?> · <?php p((string) $env['page_count']); ?> page(s)</dd>
      <dt>Original SHA-256</dt><dd class="mono"><?php p($env['original_sha256']); ?></dd>
      <?php if ($env['final_sha256']): ?><dt>Signed PDF SHA-256</dt><dd class="mono"><?php p($env['final_sha256']); ?></dd><?php endif; ?>
      <?php if (!empty($env['upload_sha256'])): ?><dt>Uploaded file SHA-256</dt><dd class="mono"><?php p($env['upload_sha256']); ?> <span class="muted">(protected; unlocked for signing)</span></dd><?php endif; ?>
      <dt>Signing order</dt><dd><?php p($env['sequential'] ? 'Sequential' : 'Any order'); ?></dd>
      <?php if ($env['status'] !== 'draft'): ?>
      <dt>Reminders</dt><dd><?php p(\OCA\SignMe\Service\ReminderService::remindLabel((int) $env['remind_days'])); ?><?php if ($env['status'] === 'sent' && (int) $env['remind_days'] > 0): ?> <span class="muted">(automatic, to whoever hasn't signed yet)</span><?php endif; ?></dd>
      <dt>Expires</dt><dd><?php p(!empty($env['expires_at']) ? Util::fmtTime($env['expires_at']) : 'Never'); ?></dd>
      <?php endif; ?>
      <dt>Signed PDF</dt><dd><?php p(!empty($env['output_password']) ? 'Password-protected (AES-256) with the password chosen when sending' : 'Not password-protected'); ?></dd>
      <?php if ((string) $env['message'] !== ''): ?><dt>Message</dt><dd><?php p($env['message']); ?></dd><?php endif; ?>
      <dt>Audit trail</dt><dd><?php p($_['chainOk'] ? '✔ Intact (hash chain verified)' : '✖ The hash chain does not verify. The audit trail may have been altered.'); ?></dd>
    </dl>
  </div>

  <?php if ($_['canManage']): ?>
  <div class="card">
    <h3>Audit trail</h3>
    <table class="audit">
      <thead><tr><th>Time (UTC)</th><th>Event</th><th>Details</th><th>IP address</th></tr></thead>
      <tbody>
      <?php foreach ($_['events'] as $e): ?>
        <tr><td><?php p(gmdate('Y-m-d H:i:s', (int) strtotime($e['created_at']))); ?></td><td><b><?php p(AuditService::label($e['event'])); ?></b></td><td><?php p($e['detail']); ?></td><td><?php p($e['ip'] ?: '—'); ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <p><a href="<?php p($u->linkToRoute('signme.page.index', ['view' => $_['isOwner'] ? 'sent' : ($_['canManage'] ? 'all' : 'inbox')])); ?>">← Back to Signatures</a></p>
</div>
</div>
