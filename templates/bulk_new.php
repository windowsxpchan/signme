<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
use OCA\SignMe\Service\View;
$u = $_['urls'];
$t = $_['template'];
$listRoles = array_values(array_filter($_['roles'], fn($r) => !$r['inPerson']));
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json($_['config'] + ['checkUrl' => $u->linkToRoute('signme.bulk.check')])); ?></script>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head">
    <div><h2><?php p($l->t('Bulk send')); ?></h2>
      <p class="muted"><?php p($l->t('Send "%s" to many people at once. Each person gets their own copy to sign, and you can follow every copy separately.', [$t['name']])); ?></p></div>
    <div class="row"><a class="btn" href="<?php p($u->linkToRoute('signme.page.index', ['view' => 'templates'])); ?>">← <?php p($l->t('Back to templates')); ?></a></div>
  </div>
  <div id="bulk-status" class="flash" hidden></div>

  <?php if (!$listRoles): ?>
    <div class="card"><p><?php p($l->t('Every role in this template signs in person, so it cannot be sent in bulk.')); ?></p></div>
  <?php else: ?>
  <form id="bulk-form" class="bulk-form">
    <div class="card">
      <h3>1. <?php p($l->t('Who gets a copy')); ?></h3>
      <label class="small-label"><?php p($l->t('Each person on the list signs as')); ?>
        <select name="role" id="bulk-role">
          <?php foreach ($listRoles as $i => $r): ?><option value="<?php p($r['role']); ?>" <?php if ($i === 0) p('selected'); ?>><?php p($r['role']); ?></option><?php endforeach; ?>
        </select>
      </label>
      <div class="seg" role="radiogroup">
        <label class="check"><input type="radio" name="source" value="list" checked> <?php p($l->t('A list of people')); ?></label>
        <?php if ($_['groups']): ?><label class="check"><input type="radio" name="source" value="group"> <?php p($l->t('Everyone in a Nextcloud group')); ?></label><?php endif; ?>
      </div>
      <div id="src-list">
        <label class="small-label"><?php p($l->t('One person per line: name, email. An optional third column sets an access code for that person.')); ?>
          <textarea name="list" id="bulk-list" rows="8" spellcheck="false" placeholder="Jane Doe, jane@example.com&#10;John Roe, john@example.com, 4821"></textarea>
        </label>
        <div class="row"><label class="btn sm"><input type="file" id="bulk-file" accept=".csv,.txt,text/csv,text/plain" hidden> <?php p($l->t('Load a CSV file')); ?></label>
          <span class="muted small" id="bulk-count"></span></div>
        <p class="muted small"><?php p($l->t('People whose email address belongs to a Nextcloud account sign as that user. Up to %s people per bulk send.', [$_['max']])); ?>
          <?php if (!$_['allowExternal']): ?> <?php p($l->t('Your administrator only allows sending to Nextcloud users.')); ?><?php endif; ?></p>
        <ul class="bulk-errors" id="bulk-errors" hidden></ul>
      </div>
      <?php if ($_['groups']): ?>
      <div id="src-group" hidden>
        <label class="small-label"><?php p($l->t('Group')); ?>
          <select name="group" id="bulk-group"><?php foreach ($_['groups'] as $g): ?><option value="<?php p($g['id']); ?>"><?php p($g['name']); ?></option><?php endforeach; ?></select>
        </label>
        <p class="muted small"><?php p($l->t('Every enabled member except you gets a copy.')); ?></p>
      </div>
      <?php endif; ?>
    </div>

    <?php if (count($_['roles']) > 1): ?>
    <div class="card" id="bulk-others">
      <h3>2. <?php p($l->t('The other signers')); ?></h3>
      <p class="muted"><?php p($l->t('These people are the same in every copy.')); ?></p>
      <?php foreach ($_['roles'] as $r): ?>
        <div class="other-role" data-role="<?php p($r['role']); ?>">
          <b><?php p($r['role']); ?></b>
          <?php if ($r['saved']): ?><span class="muted small"><?php p($l->t('Saved in the template: %s. Fill in to use someone else.', [$r['saved']])); ?></span><?php endif; ?>
          <?php if ($r['inPerson']): ?><span class="muted small"><?php p($l->t('Signs in person.')); ?></span><?php endif; ?>
          <div class="row">
            <input type="text" class="o-name" maxlength="255" placeholder="<?php p($l->t('Name')); ?>">
            <input type="email" class="o-email" maxlength="255" placeholder="<?php p($l->t('Email address')); ?>">
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="card">
      <h3><?php p(count($_['roles']) > 1 ? '3. ' : '2. '); ?><?php p($l->t('Send')); ?></h3>
      <label class="small-label"><?php p($l->t('Name of this bulk send (only you see it)')); ?><input name="name" maxlength="200" placeholder="<?php p($t['name']); ?>"></label>
      <?php if ($_['protect']): ?>
        <label class="small-label"><?php p($l->t('Password for the signed PDFs')); ?><input name="protectPassword" type="password" minlength="6" maxlength="127" autocomplete="new-password" required></label>
        <p class="muted small"><?php p($l->t('This template password-protects the signed PDF. Every copy uses this password; share it with the signers separately.')); ?></p>
      <?php endif; ?>
      <p class="muted small"><?php p($l->t('The message, reminders, expiry and fields come from the template.')); ?></p>
      <p><button type="submit" class="btn primary" id="bulk-send"><?php p($l->t('Send copies')); ?></button></p>
    </div>
  </form>
  <?php endif; ?>
</div>
</div>
