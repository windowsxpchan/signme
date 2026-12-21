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
            <?php if (!empty($r['in_person'])): ?><span class="chip"><?php p($l->t('In person')); ?></span><?php endif; ?>
            <?php if (!empty($r['access_code'])): ?><span class="chip"><?php p($l->t('Access code')); ?></span><?php endif; ?>
            <?php if ((int) ($r['access_failures'] ?? 0) >= \OCA\SignMe\Service\EnvelopeService::MAX_ACCESS_FAILURES): ?><span class="chip warn"><?php p($l->t('Locked: too many wrong codes')); ?></span><?php endif; ?>
            <?php if ((string) ($r['role'] ?? '') !== ''): ?><span class="muted small"> · <?php p($r['role']); ?></span><?php endif; ?>
            <div class="muted small"><?php p($r['email'] ?: $r['user_id']); ?><?php if ($env['sequential']): ?> · <?php p($l->t('order %s', [$r['routing_order']])); ?><?php endif; ?></div>
            <?php if ($r['status'] === 'signed'): ?><div class="muted small"><?php p($l->t('Signed %s', [View::time($r['signed_at'])])); ?></div><?php endif; ?>
            <?php if ($r['status'] === 'declined' && $r['decline_reason']): ?><div class="muted small"><?php p($l->t('Reason: %s', [$r['decline_reason']])); ?></div><?php endif; ?>
            <?php if (isset($_['sigs'][$r['id']])): ?><div class="sig-box"><?php print_unescaped(SignatureData::svg($_['sigs'][$r['id']], 160, 46)); ?></div><?php endif; ?>
            <?php if (!empty($_['attachments'][(int) $r['id']])): ?>
              <ul class="attach-list">
              <?php foreach ($_['attachments'][(int) $r['id']] as $a): ?>
                <li>📎 <a href="<?php p($a['url']); ?>"><?php p($a['name']); ?></a> <span class="muted small">(<?php p(\OCP\Util::humanFileSize((int) $a['size'])); ?>)</span></li>
              <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
          <div class="row">
            <?php print_unescaped(View::badge($r['status'], true)); ?>
            <?php if (isset($_['hostUrls'][(int) $r['id']])): ?>
              <a class="btn sm primary" href="<?php p($_['hostUrls'][(int) $r['id']]); ?>"><?php p($l->t('Start in-person signing')); ?></a>
            <?php endif; ?>
            <?php if ($_['canManage'] && $env['status'] === 'sent' && in_array($r['status'], ['created', 'sent', 'viewed'], true)): ?>
              <button type="button" class="btn sm" data-reassign="<?php p($u->linkToRoute('signme.page.reassign', ['uid' => $uid, 'rid' => (int) $r['id']])); ?>" data-name="<?php p($r['name']); ?>"><?php p($l->t('Change')); ?></button>
            <?php endif; ?>
            <?php if ($_['canManage'] && $env['status'] === 'sent' && in_array($r['status'], ['sent', 'viewed'], true) && empty($r['in_person']) && (int) $r['access_failures'] < \OCA\SignMe\Service\EnvelopeService::MAX_ACCESS_FAILURES): ?>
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
      <dt><?php p($l->t('Passing on')); ?></dt><dd><?php p(!empty($env['allow_reassign']) ? $l->t('Signers may pass their request to someone else') : $l->t('Only the sender can change signers')); ?></dd>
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
  <?php if ($_['canManage'] && $env['status'] === 'sent'): ?>
  <script type="application/json" id="signme-reassign-config"><?php print_unescaped(View::json($_['reassignConfig'])); ?></script>
  <div class="modal" id="reassign-modal" hidden>
    <div class="modal-card">
      <h2 id="reassign-title"><?php p($l->t('Change signer')); ?></h2>
      <p class="muted"><?php p($l->t('The new person starts afresh with their own link. Anything the previous person filled in is cleared.')); ?></p>
      <div class="seg"><button type="button" data-kind="user" class="active"><?php p($l->t('Nextcloud user')); ?></button><button type="button" data-kind="ext"><?php p($l->t('Someone else')); ?></button></div>
      <div data-pane="user">
        <label><?php p($l->t('Search Nextcloud users')); ?> <input id="ra-search" autocomplete="off"></label>
        <div class="suggest" id="ra-suggest"></div>
        <div class="muted small" id="ra-picked"></div>
      </div>
      <div data-pane="ext" hidden>
        <label><?php p($l->t('Name')); ?> <input id="ra-name" maxlength="120" autocomplete="off"></label>
        <label><?php p($l->t('Email')); ?> <input id="ra-email" type="email" maxlength="254" autocomplete="off"></label>
        <label class="check"><input type="checkbox" id="ra-inperson"> <?php p($l->t('Signs in person on my device')); ?></label>
        <label class="check"><input type="checkbox" id="ra-usecode"> <?php p($l->t('Require an access code')); ?></label>
        <input id="ra-code" type="text" maxlength="64" hidden autocomplete="off" placeholder="<?php p($l->t('Access code (4 to 64 characters; leave empty to keep the current one)')); ?>">
      </div>
      <label><?php p($l->t('Reason (recorded in the audit trail)')); ?> <textarea id="ra-reason" rows="2" maxlength="1000"></textarea></label>
      <div class="row end">
        <button type="button" class="btn" id="ra-cancel"><?php p($l->t('Cancel')); ?></button>
        <button type="button" class="btn primary" id="ra-ok"><?php p($l->t('Change signer')); ?></button>
      </div>
    </div>
  </div>
  <?php endif; ?>
  <p><a href="<?php p($u->linkToRoute('signme.page.index', ['view' => $_['isOwner'] ? 'sent' : ($_['canManage'] ? 'all' : 'inbox')])); ?>">← <?php p($l->t('Back to Signatures')); ?></a></p>
</div>
</div>
