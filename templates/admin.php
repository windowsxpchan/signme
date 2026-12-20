<?php /** @var array $_ */ ?>
<div class="section signme signme-admin">
  <h2>SignMe</h2>
  <form id="signme-admin-form" data-url="<?php p($_['saveUrl']); ?>">
    <h3>Who can send documents for signature</h3>
    <p class="desc">Leave all unticked to let everyone send. Anyone can always sign documents sent to them.</p>
    <div class="groups">
      <?php foreach ($_['groups'] as $g): ?>
        <label class="check"><input type="checkbox" name="sender" value="<?php p($g['id']); ?>" <?php if (in_array($g['id'], $_['senderGroups'], true)) p('checked'); ?>> <?php p($g['name']); ?></label>
      <?php endforeach; ?>
    </div>

    <h3>Who can oversee all envelopes</h3>
    <p class="desc">Members of these groups see every envelope that has been sent in this Nextcloud, with its audit trail, and can remind signers or void envelopes. Administrators always can. Unsent drafts stay private.</p>
    <div class="groups">
      <?php foreach ($_['groups'] as $g): ?>
        <label class="check"><input type="checkbox" name="oversight" value="<?php p($g['id']); ?>" <?php if (in_array($g['id'], $_['oversightGroups'], true)) p('checked'); ?>> <?php p($g['name']); ?></label>
      <?php endforeach; ?>
    </div>

    <h3>Outside signers</h3>
    <label class="check"><input type="checkbox" id="signme-external" <?php if ($_['allowExternal']) p('checked'); ?>> Allow sending to people without a Nextcloud account (they sign through a private email link)</label>
    <p class="desc">Outside signers need working email: set up the mail server under <i>Basic settings</i>.</p>

    <h3>Reminders and expiry</h3>
    <p class="desc">Defaults for new envelopes. Senders can change them for each envelope.</p>
    <label class="small-label inline-select">Remind people who haven't signed<select id="signme-remind"><option value="0" <?php if ($_['remindDays'] === 0) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(0)); ?></option><option value="1" <?php if ($_['remindDays'] === 1) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(1)); ?></option><option value="2" <?php if ($_['remindDays'] === 2) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(2)); ?></option><option value="3" <?php if ($_['remindDays'] === 3) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(3)); ?></option><option value="7" <?php if ($_['remindDays'] === 7) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabel(7)); ?></option></select></label>
    <label class="small-label inline-select">Requests expire<select id="signme-expire"><option value="0" <?php if ($_['expireDays'] === 0) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(0)); ?></option><option value="7" <?php if ($_['expireDays'] === 7) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(7)); ?></option><option value="14" <?php if ($_['expireDays'] === 14) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(14)); ?></option><option value="30" <?php if ($_['expireDays'] === 30) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(30)); ?></option><option value="60" <?php if ($_['expireDays'] === 60) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(60)); ?></option><option value="90" <?php if ($_['expireDays'] === 90) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabel(90)); ?></option></select></label>

    <p><button class="primary" type="submit">Save</button> <span id="signme-admin-msg" class="muted"></span></p>
  </form>

  <div id="signme-seal" data-mode-url="<?php p($_['sealModeUrl']); ?>" data-upload-url="<?php p($_['sealUploadUrl']); ?>">
    <h3>Digital seal</h3>
    <p class="desc">When everyone has signed, SignMe seals the finished PDF with a certificate-based digital signature. PDF readers such as Adobe Acrobat Reader then show who sealed it and warn if anything was changed afterwards.</p>
    <label class="check"><input type="radio" name="seal-mode" value="self" <?php if ($_['sealMode'] === 'self') p('checked'); ?>> <span>Self-signed certificate created on this server <span class="muted">(works out of the box; readers show the signer as "unknown" until they trust it)</span></span></label>
    <label class="check"><input type="radio" name="seal-mode" value="custom" <?php if ($_['sealMode'] === 'custom') p('checked'); ?> <?php if (!$_['customInfo']) p('disabled'); ?>> <span>Your own certificate <span class="muted">(upload below; a certificate from a trusted provider shows as valid in readers)</span></span></label>
    <label class="check"><input type="radio" name="seal-mode" value="off" <?php if ($_['sealMode'] === 'off') p('checked'); ?>> <span>Off <span class="muted">(signed PDFs are checked only on the Verify page)</span></span></label>

    <div class="seal-info card" id="signme-seal-info"<?php if (!$_['sealInfo']) p(' hidden'); ?>>
      <?php $i = $_['sealInfo'] ?? []; ?>
      <dl class="kv">
        <dt>Sealed by</dt><dd data-k="subject"><?php p($i['subject'] ?? ''); ?></dd>
        <dt>Issued by</dt><dd data-k="issuer"><?php p($i['issuer'] ?? ''); ?></dd>
        <dt>Valid</dt><dd data-k="valid"><?php p(($i['validFrom'] ?? '') . ' to ' . ($i['validTo'] ?? '')); ?></dd>
        <dt>SHA-256</dt><dd class="mono" data-k="fingerprint"><?php p($i['fingerprint'] ?? ''); ?></dd>
      </dl>
    </div>
    <p id="signme-seal-self"<?php if ($_['sealMode'] !== 'self') p(' hidden'); ?>><button type="button" id="signme-seal-regen">Create a new self-signed certificate</button> <span class="muted">Documents already sealed stay valid.</span></p>

    <h4>Trusted timestamp</h4>
    <form id="signme-tsa" class="seal-upload" data-url="<?php p($_['timestampUrl']); ?>">
      <label class="check"><input type="checkbox" id="signme-tsa-on" <?php if ($_['tsaUrl'] !== '') p('checked'); ?>> <span>Add an RFC 3161 trusted timestamp to the seal <span class="muted">(proves when a document was sealed, and keeps the seal valid after its certificate expires)</span></span></label>
      <label class="small-label">Timestamp service<input type="url" id="signme-tsa-url" list="signme-tsa-list" value="<?php p($_['tsaUrl'] !== '' ? $_['tsaUrl'] : 'http://timestamp.digicert.com'); ?>"></label>
      <datalist id="signme-tsa-list"><option value="http://timestamp.digicert.com"><option value="http://timestamp.sectigo.com"><option value="https://freetsa.org/tsr"></datalist>
      <p class="desc">Each time a document is sealed, SignMe sends only a SHA-256 fingerprint of the seal to this service, never the document. Saving sends one test request. If the service is down, documents are sealed without a timestamp and the audit trail says so.</p>
      <p><button type="submit">Save</button></p>
    </form>

    <h4>Upload your own certificate</h4>
    <form id="signme-seal-upload" class="seal-upload">
      <label class="small-label">Certificate file (.p12 or .pfx, with its private key)<input type="file" name="p12" accept=".p12,.pfx,application/x-pkcs12" required></label>
      <label class="small-label">Password<input type="password" name="password" autocomplete="off"></label>
      <p><button type="submit">Upload and use</button></p>
    </form>
    <p><span id="signme-seal-msg" class="muted" role="status"></span></p>
  </div>
</div>
