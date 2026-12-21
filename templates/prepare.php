<?php
/** @var array $_ */
use OCA\SignMe\Service\View;
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json($_['config'])); ?></script>
<div id="app-content" class="signme">
<div class="signme-editor">
  <aside class="sidebar">
    <div class="side-section">
      <div class="steps"><span class="done"><?php p($l->t('1 Choose')); ?></span><span class="cur"><?php p($l->t('2 Prepare')); ?></span><span><?php p($l->t('3 Send')); ?></span></div>
      <label class="small-label"><?php p($l->t('Document title')); ?><input id="doc-title" maxlength="200"></label>
    </div>

    <div class="side-section">
      <div class="side-head"><h3><?php p($l->t('Recipients')); ?></h3>
        <span class="row"><button type="button" class="btn sm" id="add-me"><?php p($l->t('+ Me')); ?></button><button type="button" class="btn sm" id="add-recipient"><?php p($l->t('+ Add')); ?></button></span></div>
      <label class="check"><input type="checkbox" id="sequential"> <?php p($l->t('Sign in order')); ?></label>
      <label class="check"><input type="checkbox" id="allow-reassign"> <?php p($l->t('Let signers pass their request to someone else')); ?></label>
      <div id="recipients"></div>
    </div>

    <div class="side-section">
      <h3><?php p($l->t('Fields')); ?></h3>
      <p class="muted small" id="palette-hint"><?php p($l->t('Pick a field, then click on the document to place it for the highlighted recipient.')); ?></p>
      <div class="palette" id="palette">
        <button type="button" data-type="signature"><i>✍</i><?php p($l->t('Signature')); ?></button>
        <button type="button" data-type="initials"><i>AB</i><?php p($l->t('Initials')); ?></button>
        <button type="button" data-type="date"><i>📅</i><?php p($l->t('Date signed')); ?></button>
        <button type="button" data-type="name"><i>👤</i><?php p($l->t('Full name')); ?></button>
        <button type="button" data-type="text"><i>T</i><?php p($l->t('Text')); ?></button>
        <button type="button" data-type="checkbox"><i>☑</i><?php p($l->t('Checkbox')); ?></button>
        <button type="button" data-type="dropdown"><i>▾</i><?php p($l->t('Dropdown')); ?></button>
        <button type="button" data-type="radio"><i>◉</i><?php p($l->t('Option button')); ?></button>
        <button type="button" data-type="attachment"><i>📎</i><?php p($l->t('Attachment')); ?></button>
      </div>
      <div id="field-props" class="props" hidden>
        <h4><?php p($l->t('Selected field')); ?></h4>
        <label class="small-label"><?php p($l->t('Recipient')); ?><select id="prop-recipient"></select></label>
        <label class="check"><input type="checkbox" id="prop-required"> <?php p($l->t('Required')); ?></label>
        <label class="small-label" id="prop-label-box"><?php p($l->t('Label shown to the signer')); ?><input id="prop-label" maxlength="100"></label>
        <label class="small-label opt-list" id="prop-choices-box"><?php p($l->t('Choices, one per line')); ?><textarea id="prop-choices" maxlength="5000"></textarea></label>
        <div id="prop-radio-box">
          <label class="small-label"><?php p($l->t('Group')); ?><input id="prop-group" maxlength="40" list="prop-groups"></label>
          <datalist id="prop-groups"></datalist>
          <label class="small-label"><?php p($l->t('Value of this option')); ?><input id="prop-value" maxlength="100"></label>
          <p class="muted small"><?php p($l->t('Option buttons with the same group work together: the signer picks one.')); ?></p>
        </div>
        <div id="prop-cond-box">
          <label class="small-label"><?php p($l->t('Show only when')); ?><select id="prop-cond-field"></select></label>
          <label class="small-label" id="prop-cond-eq-box"><?php p($l->t('is')); ?><select id="prop-cond-eq"></select></label>
        </div>
        <button type="button" class="btn sm danger" id="prop-delete"><?php p($l->t('Delete field')); ?></button>
      </div>
    </div>

    <div class="side-section">
      <h3><?php p($l->t('Reminders and expiry')); ?></h3>
      <label class="small-label"><?php p($l->t('Remind people who haven\'t signed')); ?><select id="remind-days"><option value="0"><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(0)); ?></option><option value="1"><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(1)); ?></option><option value="2"><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(2)); ?></option><option value="3"><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(3)); ?></option><option value="7"><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(7)); ?></option></select></label>
      <label class="small-label"><?php p($l->t('Request expires')); ?><select id="expire-days"><option value="0"><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(0)); ?></option><option value="7"><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(7)); ?></option><option value="14"><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(14)); ?></option><option value="30"><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(30)); ?></option><option value="60"><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(60)); ?></option><option value="90"><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(90)); ?></option></select></label>
      <p class="muted small"><?php p($l->t('Reminders go to whoever\'s turn it is, up to 10 times each. When a request expires, nobody can sign it any more.')); ?></p>
    </div>

    <div class="side-section">
      <label class="check"><input type="checkbox" id="protect"> <?php p($l->t('Password-protect the signed PDF')); ?></label>
      <div id="protect-box" class="protect-box" hidden>
        <input type="password" id="protect-password" maxlength="127" autocomplete="new-password" aria-label="<?php p($l->t('Password for the signed PDF')); ?>">
        <p class="muted small"><?php p($l->t('Everyone needs this password to open the signed PDF, including you. Share it with the signers yourself, for example by phone. SignMe can\'t show it again.')); ?></p>
      </div>
    </div>

    <div class="side-section">
      <label class="small-label"><?php p($l->t('Message to recipients')); ?> <span class="muted"><?php p($l->t('(optional)')); ?></span><textarea id="message" rows="3" maxlength="2000" placeholder="<?php p($l->t('Please review and sign at your earliest convenience.')); ?>"></textarea></label>
    </div>

    <div class="side-section" id="template-section">
      <h3><?php p($l->t('Template')); ?></h3>
      <p class="muted small" id="template-from" hidden></p>
      <div class="row">
        <button type="button" class="btn sm" id="tpl-update" hidden><?php p($l->t('Update template')); ?></button>
        <button type="button" class="btn sm" id="tpl-open"><?php p($l->t('Save as template')); ?></button>
      </div>
      <div id="tpl-box" class="protect-box" hidden>
        <label class="small-label"><?php p($l->t('Template name')); ?><input id="tpl-name" maxlength="200"></label>
        <label class="check"><input type="checkbox" id="tpl-keep"> <?php p($l->t('Keep the people already chosen')); ?></label>
        <p class="muted small"><?php p($l->t('Roles (like Tenant) are taken from the recipients above. Anyone not kept is chosen each time the template is used.')); ?></p>
        <div class="row"><button type="button" class="btn sm primary" id="tpl-save"><?php p($l->t('Save template')); ?></button><button type="button" class="btn sm" id="tpl-cancel"><?php p($l->t('Cancel')); ?></button></div>
      </div>
      <p class="muted small" id="tpl-state"></p>
    </div>

    <div class="side-actions">
      <span class="muted small" id="save-state"></span>
      <button type="button" class="btn" id="save-btn"><?php p($l->t('Save draft')); ?></button>
      <button type="button" class="btn primary" id="send-btn"><?php p($l->t('Send for signature')); ?></button>
    </div>
    <div class="side-foot"><button type="button" class="link danger small" id="delete-btn"><?php p($l->t('Delete draft')); ?></button></div>
  </aside>

  <section class="viewer" id="viewer"><div class="loading"><?php p($l->t('Loading document…')); ?></div></section>
</div>
</div>
