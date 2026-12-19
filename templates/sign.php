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
    <span class="muted small">from <?php p($owner['name']); ?> · for <?php p($r['name']); ?></span>
  </div>
  <div class="sign-progress"><span id="progress-text"></span><div class="progress"><i id="progress-bar"></i></div></div>
  <div class="row">
    <button type="button" class="btn" id="next-btn">Next field ↓</button>
    <button type="button" class="btn primary" id="finish-btn" disabled>Finish</button>
    <details class="menu">
      <summary class="btn" title="More">⋯</summary>
      <div class="menu-list">
        <a href="<?php p($_['config']['pdfUrl'] . '?download=1'); ?>">Download PDF</a>
        <button type="button" id="decline-open">Decline to sign</button>
      </div>
    </details>
  </div>
</div>
<?php if ((string) $env['message'] !== ''): ?>
  <div class="sign-message"><b><?php p($owner['name']); ?>:</b> <?php print_unescaped(nl2br(\OCA\SignMe\Service\Util::h($env['message']))); ?></div>
<?php endif; ?>

<section class="viewer sign-viewer" id="viewer"><div class="loading">Loading document…</div></section>

<div class="modal" id="consent-modal" hidden>
  <div class="modal-card">
    <h2>Review &amp; sign electronically</h2>
    <p><?php p($owner['name']); ?><?php if ($owner['email'] !== ''): ?> (<?php p($owner['email']); ?>)<?php endif; ?> has asked you to sign <b><?php p($env['title']); ?></b>.</p>
    <div class="disclosure">
      <p><b>Electronic Record and Signature Disclosure.</b> By continuing you agree that you will receive this document electronically and that your electronic signature, made by drawing or typing your name, is the legal equivalent of your handwritten signature on this document.</p>
      <p>You can download a copy of the document at any time before or after signing. You may decline to sign electronically by choosing <i>Decline to sign</i>; please then contact the sender to arrange another way to sign.</p>
      <p>Your IP address, browser details and the time of each action are recorded in the document's audit trail.</p>
    </div>
    <label class="check"><input type="checkbox" id="consent-check"> I agree to use electronic records and signatures.</label>
    <div class="row end">
      <button type="button" class="btn" id="consent-decline">Decline</button>
      <button type="button" class="btn primary" id="consent-ok" disabled>Continue</button>
    </div>
  </div>
</div>

<div class="modal" id="adopt-modal" hidden>
  <div class="modal-card wide">
    <h2 id="adopt-title">Adopt your signature</h2>
    <div class="seg"><button type="button" data-mode="draw" class="active">Draw</button><button type="button" data-mode="type">Type</button></div>
    <div class="adopt-pane" data-pane="draw">
      <div class="pad-wrap"><canvas id="pad"></canvas><span class="pad-line"></span><span class="pad-hint" id="pad-hint">Draw here with your mouse, finger or stylus</span></div>
      <div class="row between"><span class="muted small">Tip: sign large; it will be scaled to fit.</span><button type="button" class="link" id="pad-clear">Clear</button></div>
    </div>
    <div class="adopt-pane" data-pane="type" hidden>
      <input id="typed-input" maxlength="120" autocomplete="off">
      <div class="typed-preview signme-typed" id="typed-preview"></div>
    </div>
    <p class="muted small">By selecting <i>Adopt and sign</i>, I agree that this mark is my electronic signature<span id="adopt-kind-note"></span>.</p>
    <div class="row end">
      <button type="button" class="btn" id="adopt-cancel">Cancel</button>
      <button type="button" class="btn primary" id="adopt-ok">Adopt and sign</button>
    </div>
  </div>
</div>

<div class="modal" id="decline-modal" hidden>
  <div class="modal-card">
    <h2>Decline to sign?</h2>
    <p class="muted">The sender will be notified and the envelope will be cancelled for everyone.</p>
    <textarea id="decline-reason" rows="3" maxlength="1000" placeholder="Reason (shared with the sender)"></textarea>
    <div class="row end">
      <button type="button" class="btn" id="decline-cancel">Back</button>
      <button type="button" class="btn danger" id="decline-ok">Decline</button>
    </div>
  </div>
</div>
</div>
