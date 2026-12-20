<?php
/** @var array $_ */
use OCA\SignMe\Service\View;
$env = $_['env'];
$owner = $_['owner'];
$r = $_['r'];
$public = !empty($_['public']);
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json($_['config'])); ?></script>
<div id="app-content" class="signme signme-signing<?php p($public ? ' public' : ''); ?>">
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
      <p><b><?php p($l->t('Electronic Record and Signature Disclosure.')); ?></b> <?php p($l->t('By continuing you agree that you will receive this document electronically and that your electronic signature, made by drawing or typing your name, is the legal equivalent of your handwritten signature on this document.')); ?></p>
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
</div>
