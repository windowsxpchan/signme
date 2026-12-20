<?php
/** @var array $_ */
use OCA\SignMe\Service\View;
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json($_['config'])); ?></script>
<div id="app-content" class="signme">
<div class="signme-editor">
  <aside class="sidebar">
    <div class="side-section">
      <div class="steps"><span class="done">1 Choose</span><span class="cur">2 Prepare</span><span>3 Send</span></div>
      <label class="small-label">Document title<input id="doc-title" maxlength="200"></label>
    </div>

    <div class="side-section">
      <div class="side-head"><h3>Recipients</h3>
        <span class="row"><button type="button" class="btn sm" id="add-me">+ Me</button><button type="button" class="btn sm" id="add-recipient">+ Add</button></span></div>
      <label class="check"><input type="checkbox" id="sequential"> Sign in order</label>
      <div id="recipients"></div>
    </div>

    <div class="side-section">
      <h3>Fields</h3>
      <p class="muted small" id="palette-hint">Pick a field, then click on the document to place it for the highlighted recipient.</p>
      <div class="palette" id="palette">
        <button type="button" data-type="signature"><i>✍</i>Signature</button>
        <button type="button" data-type="initials"><i>AB</i>Initials</button>
        <button type="button" data-type="date"><i>📅</i>Date signed</button>
        <button type="button" data-type="name"><i>👤</i>Full name</button>
        <button type="button" data-type="text"><i>T</i>Text</button>
        <button type="button" data-type="checkbox"><i>☑</i>Checkbox</button>
      </div>
      <div id="field-props" class="props" hidden>
        <h4>Selected field</h4>
        <label class="small-label">Recipient<select id="prop-recipient"></select></label>
        <label class="check"><input type="checkbox" id="prop-required"> Required</label>
        <button type="button" class="btn sm danger" id="prop-delete">Delete field</button>
      </div>
    </div>

    <div class="side-section">
      <h3>Reminders and expiry</h3>
      <label class="small-label">Remind people who haven't signed<select id="remind-days"><option value="0"><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(0)); ?></option><option value="1"><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(1)); ?></option><option value="2"><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(2)); ?></option><option value="3"><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(3)); ?></option><option value="7"><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(7)); ?></option></select></label>
      <label class="small-label">Request expires<select id="expire-days"><option value="0"><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(0)); ?></option><option value="7"><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(7)); ?></option><option value="14"><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(14)); ?></option><option value="30"><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(30)); ?></option><option value="60"><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(60)); ?></option><option value="90"><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(90)); ?></option></select></label>
      <p class="muted small">Reminders go to whoever's turn it is, up to 10 times each. When a request expires, nobody can sign it any more.</p>
    </div>

    <div class="side-section">
      <label class="check"><input type="checkbox" id="protect"> Password-protect the signed PDF</label>
      <div id="protect-box" class="protect-box" hidden>
        <input type="password" id="protect-password" maxlength="127" autocomplete="new-password" aria-label="Password for the signed PDF">
        <p class="muted small">Everyone needs this password to open the signed PDF, including you. Share it with the signers yourself, for example by phone. SignMe can't show it again.</p>
      </div>
    </div>

    <div class="side-section">
      <label class="small-label">Message to recipients <span class="muted">(optional)</span><textarea id="message" rows="3" maxlength="2000" placeholder="Please review and sign at your earliest convenience."></textarea></label>
    </div>

    <div class="side-section" id="template-section">
      <h3>Template</h3>
      <p class="muted small" id="template-from" hidden></p>
      <div class="row">
        <button type="button" class="btn sm" id="tpl-update" hidden>Update template</button>
        <button type="button" class="btn sm" id="tpl-open">Save as template</button>
      </div>
      <div id="tpl-box" class="protect-box" hidden>
        <label class="small-label">Template name<input id="tpl-name" maxlength="200"></label>
        <label class="check"><input type="checkbox" id="tpl-keep"> Keep the people already chosen</label>
        <p class="muted small">Roles (like <i>Tenant</i>) are taken from the recipients above. Anyone not kept is chosen each time the template is used.</p>
        <div class="row"><button type="button" class="btn sm primary" id="tpl-save">Save template</button><button type="button" class="btn sm" id="tpl-cancel">Cancel</button></div>
      </div>
      <p class="muted small" id="tpl-state"></p>
    </div>

    <div class="side-actions">
      <span class="muted small" id="save-state"></span>
      <button type="button" class="btn" id="save-btn">Save draft</button>
      <button type="button" class="btn primary" id="send-btn">Send for signature</button>
    </div>
    <div class="side-foot"><button type="button" class="link danger small" id="delete-btn">Delete draft</button></div>
  </aside>

  <section class="viewer" id="viewer"><div class="loading">Loading document…</div></section>
</div>
</div>
