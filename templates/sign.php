<?php
/** @var array $_ */
use OCA\SignMe\Service\View;
$env = $_['env'];
$owner = $_['owner'];
$r = $_['r'];
$public = !empty($_['public']);
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json($_['config'])); ?></script>
<div id="app-content" class="signme signme-signing<?php p($public ? ' public' : ''); ?>" style="<?php p(\OCA\SignMe\Service\View::brandStyle($_['brand'] ?? null)); ?>">
<?php if ($public && empty($_['hosted'])) print_unescaped($this->inc('brand_head', ['brand' => $_['brand']])); ?>
<?php if (!empty($_['hosted'])): ?>
  <div class="host-banner"><span>📱 <?php p($l->t('In-person signing: hand this device to %s. They review and sign here, then hand it back.', [$r['name']])); ?></span>
  <a class="btn sm" href="<?php p($_['urls']->linkToRoute('signme.page.show', ['uid' => $env['uid']])); ?>"><?php p($l->t('Back to the envelope')); ?></a></div>
<?php endif; ?>
<div class="sign-bar">
  <div class="sign-info">
    <b><?php p($env['title']); ?></b>
    <span class="muted small"><?php p($l->t('from %1$s · for %2$s', [$owner['name'], $r['name']])); ?></span>
  </div>
  <div class="sign-progress"><span id="progress-text"></span><div class="progress"><i id="progress-bar"></i></div></div>
  <div class="row">
    <button type="button" class="btn" id="next-btn"><?php p($l->t('Next field ↓')); ?></button>
    <button type="button" class="btn primary" id="finish-btn" disabled><?php p($l->t('Finish')); ?></button>
    <details class="menu">
      <summary class="btn" title="<?php p($l->t('More')); ?>">⋯</summary>
      <div class="menu-list">
        <a href="<?php p($_['config']['pdfUrl'] . '?download=1'); ?>"><?php p($l->t('Download PDF')); ?></a>
        <?php if (!empty($_['canReassign'])): ?><button type="button" id="reassign-open"><?php p($l->t('Pass to someone else')); ?></button><?php endif; ?>
        <button type="button" id="decline-open"><?php p($l->t('Decline to sign')); ?></button>
      </div>
    </details>
  </div>
</div>
<?php if ((string) $env['message'] !== ''): ?>
  <div class="sign-message"><b><?php p($owner['name']); ?>:</b> <?php print_unescaped(nl2br(\OCA\SignMe\Service\Util::h($env['message']))); ?></div>
<?php endif; ?>

<section class="viewer sign-viewer" id="viewer"><div class="loading"><?php p($l->t('Loading document…')); ?></div></section>

<div class="modal" id="consent-modal" hidden>
  <div class="modal-card">
    <h2><?php p($l->t('Review & sign electronically')); ?></h2>
    <p><?php p($l->t('%1$s has asked you to sign "%2$s".', [$owner['name'] . ($owner['email'] !== '' ? ' (' . $owner['email'] . ')' : ''), $env['title']])); ?></p>
    <div class="disclosure">
      <p><b><?php p($l->t('Electronic Record and Signature Disclosure.')); ?></b> <?php p($l->t('By continuing, you agree to receive this document electronically and to sign it by drawing or typing your name. You intend this electronic signature to have the same effect as your handwritten signature, as far as the law allows.')); ?></p>
      <p><?php p($l->t('You can download a copy of the document at any time before or after signing. You may decline to sign electronically by choosing "Decline to sign"; please then contact the sender to arrange another way to sign.')); ?></p>
      <p><?php p($l->t('Your IP address, browser details and the time of each action are recorded in the document\'s audit trail.')); ?></p>
    </div>
    <label class="check"><input type="checkbox" id="consent-check"> <?php p($l->t('I agree to use electronic records and signatures.')); ?></label>
    <div class="row end">
      <button type="button" class="btn" id="consent-decline"><?php p($l->t('Decline')); ?></button>
      <button type="button" class="btn primary" id="consent-ok" disabled><?php p($l->t('Continue')); ?></button>
    </div>
  </div>
</div>

<div class="modal" id="adopt-modal" hidden>
  <div class="modal-card wide">
    <h2 id="adopt-title"><?php p($l->t('Adopt your signature')); ?></h2>
    <div class="seg"><button type="button" data-mode="draw" class="active"><?php p($l->t('Draw')); ?></button><button type="button" data-mode="type"><?php p($l->t('Type')); ?></button></div>
    <div class="adopt-pane" data-pane="draw">
      <div class="pad-wrap"><canvas id="pad"></canvas><span class="pad-line"></span><span class="pad-hint" id="pad-hint"><?php p($l->t('Draw here with your mouse, finger or stylus')); ?></span></div>
      <div class="row between"><span class="muted small"><?php p($l->t('Tip: sign large; it will be scaled to fit.')); ?></span><button type="button" class="link" id="pad-clear"><?php p($l->t('Clear')); ?></button></div>
    </div>
    <div class="adopt-pane" data-pane="type" hidden>
      <input id="typed-input" maxlength="120" autocomplete="off">
      <div class="typed-preview signme-typed" id="typed-preview"></div>
    </div>
    <p class="muted small"><span id="adopt-agree"><?php p($l->t('By selecting "Adopt and sign", I agree that this mark is my electronic signature.')); ?></span></p>
    <div class="row end">
      <button type="button" class="btn" id="adopt-cancel"><?php p($l->t('Cancel')); ?></button>
      <button type="button" class="btn primary" id="adopt-ok"><?php p($l->t('Adopt and sign')); ?></button>
    </div>
  </div>
</div>

<div class="modal" id="decline-modal" hidden>
  <div class="modal-card">
    <h2><?php p($l->t('Decline to sign?')); ?></h2>
    <p class="muted"><?php p($l->t('The sender will be notified and the envelope will be cancelled for everyone.')); ?></p>
    <textarea id="decline-reason" rows="3" maxlength="1000" placeholder="<?php p($l->t('Reason (shared with the sender)')); ?>"></textarea>
    <div class="row end">
      <button type="button" class="btn" id="decline-cancel"><?php p($l->t('Back')); ?></button>
      <button type="button" class="btn danger" id="decline-ok"><?php p($l->t('Decline')); ?></button>
    </div>
  </div>
</div>

<?php if (!empty($_['canReassign'])): ?>
<div class="modal" id="reassign-modal" hidden>
  <div class="modal-card">
    <h2><?php p($l->t('Pass to someone else')); ?></h2>
    <p class="muted"><?php p($l->t('If someone else should sign this, for example a colleague who has authority, enter their details. They get their own link, and %s is told.', [$owner['name']])); ?></p>
    <label><?php p($l->t('Name')); ?> <input id="reassign-name" maxlength="120" autocomplete="off"></label>
    <label><?php p($l->t('Email')); ?> <input id="reassign-email" type="email" maxlength="254" autocomplete="off"></label>
    <label><?php p($l->t('Why are you passing it on?')); ?> <textarea id="reassign-reason" rows="3" maxlength="1000"></textarea></label>
    <div class="row end">
      <button type="button" class="btn" id="reassign-cancel"><?php p($l->t('Back')); ?></button>
      <button type="button" class="btn primary" id="reassign-ok"><?php p($l->t('Pass it on')); ?></button>
    </div>
  </div>
</div>
<?php endif; ?>
</div>
