<?php /** @var array $_ */ ?>
<div class="section signme signme-admin">
  <h2>SignMe</h2>
  <form id="signme-admin-form" data-url="<?php p($_['saveUrl']); ?>">
    <h3><?php p($l->t('Who can send documents for signature')); ?></h3>
    <p class="desc"><?php p($l->t('Leave all unticked to let everyone send. Anyone can always sign documents sent to them.')); ?></p>
    <div class="groups">
      <?php foreach ($_['groups'] as $g): ?>
        <label class="check"><input type="checkbox" name="sender" value="<?php p($g['id']); ?>" <?php if (in_array($g['id'], $_['senderGroups'], true)) p('checked'); ?>> <?php p($g['name']); ?></label>
      <?php endforeach; ?>
    </div>

    <h3><?php p($l->t('Who can oversee all envelopes')); ?></h3>
    <p class="desc"><?php p($l->t('Members of these groups see every envelope that has been sent in this Nextcloud, with its audit trail, and can remind signers or void envelopes. Administrators always can. Unsent drafts stay private.')); ?></p>
    <div class="groups">
      <?php foreach ($_['groups'] as $g): ?>
        <label class="check"><input type="checkbox" name="oversight" value="<?php p($g['id']); ?>" <?php if (in_array($g['id'], $_['oversightGroups'], true)) p('checked'); ?>> <?php p($g['name']); ?></label>
      <?php endforeach; ?>
    </div>

    <h3><?php p($l->t('Outside signers')); ?></h3>
    <label class="check"><input type="checkbox" id="signme-external" <?php if ($_['allowExternal']) p('checked'); ?>> <?php p($l->t('Allow sending to people without a Nextcloud account (they sign through a private email link)')); ?></label>
    <p class="desc"><?php p($l->t('Outside signers need working email: set up the mail server under "Basic settings".')); ?></p>

    <h3><?php p($l->t('Reminders and expiry')); ?></h3>
    <p class="desc"><?php p($l->t('Defaults for new envelopes. Senders can change them for each envelope.')); ?></p>
    <label class="small-label inline-select"><?php p($l->t('Remind people who haven\'t signed')); ?><select id="signme-remind"><option value="0" <?php if ($_['remindDays'] === 0) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(0)); ?></option><option value="1" <?php if ($_['remindDays'] === 1) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(1)); ?></option><option value="2" <?php if ($_['remindDays'] === 2) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(2)); ?></option><option value="3" <?php if ($_['remindDays'] === 3) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(3)); ?></option><option value="7" <?php if ($_['remindDays'] === 7) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::remindLabelL(7)); ?></option></select></label>
    <label class="small-label inline-select"><?php p($l->t('Requests expire')); ?><select id="signme-expire"><option value="0" <?php if ($_['expireDays'] === 0) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(0)); ?></option><option value="7" <?php if ($_['expireDays'] === 7) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(7)); ?></option><option value="14" <?php if ($_['expireDays'] === 14) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(14)); ?></option><option value="30" <?php if ($_['expireDays'] === 30) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(30)); ?></option><option value="60" <?php if ($_['expireDays'] === 60) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(60)); ?></option><option value="90" <?php if ($_['expireDays'] === 90) p('selected'); ?>><?php p(\OCA\SignMe\Service\ReminderService::expireLabelL(90)); ?></option></select></label>

    <p><button class="primary" type="submit"><?php p($l->t('Save')); ?></button> <span id="signme-admin-msg" class="muted"></span></p>
  </form>

  <div id="signme-seal" data-mode-url="<?php p($_['sealModeUrl']); ?>" data-upload-url="<?php p($_['sealUploadUrl']); ?>">
    <h3><?php p($l->t('Digital seal')); ?></h3>
    <p class="desc"><?php p($l->t('When everyone has signed, SignMe seals the finished PDF with a certificate-based digital signature. PDF readers such as Adobe Acrobat Reader then show who sealed it and warn if anything was changed afterwards.')); ?></p>
    <label class="check"><input type="radio" name="seal-mode" value="self" <?php if ($_['sealMode'] === 'self') p('checked'); ?>> <span><?php p($l->t('Self-signed certificate created on this server')); ?> <span class="muted"><?php p($l->t('(works out of the box; readers show the signer as "unknown" until they trust it)')); ?></span></span></label>
    <label class="check"><input type="radio" name="seal-mode" value="custom" <?php if ($_['sealMode'] === 'custom') p('checked'); ?> <?php if (!$_['customInfo']) p('disabled'); ?>> <span><?php p($l->t('Your own certificate')); ?> <span class="muted"><?php p($l->t('(upload below; a certificate from a trusted provider shows as valid in readers)')); ?></span></span></label>
    <label class="check"><input type="radio" name="seal-mode" value="off" <?php if ($_['sealMode'] === 'off') p('checked'); ?>> <span><?php p($l->t('Off')); ?> <span class="muted"><?php p($l->t('(signed PDFs are checked only on the Verify page)')); ?></span></span></label>

    <div class="seal-info card" id="signme-seal-info"<?php if (!$_['sealInfo']) p(' hidden'); ?>>
      <?php $i = $_['sealInfo'] ?? []; ?>
      <dl class="kv">
        <dt><?php p($l->t('Sealed by')); ?></dt><dd data-k="subject"><?php p($i['subject'] ?? ''); ?></dd>
        <dt><?php p($l->t('Issued by')); ?></dt><dd data-k="issuer"><?php p($i['issuer'] ?? ''); ?></dd>
        <dt><?php p($l->t('Valid')); ?></dt><dd data-k="valid"><?php p(($i['validFrom'] ?? '') . ' to ' . ($i['validTo'] ?? '')); ?></dd>
        <dt>SHA-256</dt><dd class="mono" data-k="fingerprint"><?php p($i['fingerprint'] ?? ''); ?></dd>
      </dl>
    </div>
    <p id="signme-seal-self"<?php if ($_['sealMode'] !== 'self') p(' hidden'); ?>><button type="button" id="signme-seal-regen"><?php p($l->t('Create a new self-signed certificate')); ?></button> <span class="muted"><?php p($l->t('Documents already sealed stay valid.')); ?></span></p>

    <h4><?php p($l->t('Trusted timestamp')); ?></h4>
    <form id="signme-tsa" class="seal-upload" data-url="<?php p($_['timestampUrl']); ?>">
      <label class="check"><input type="checkbox" id="signme-tsa-on" <?php if ($_['tsaUrl'] !== '') p('checked'); ?>> <span><?php p($l->t('Add an RFC 3161 trusted timestamp to the seal')); ?> <span class="muted"><?php p($l->t('(proves when a document was sealed, and keeps the seal valid after its certificate expires)')); ?></span></span></label>
      <label class="small-label"><?php p($l->t('Timestamp service')); ?><input type="url" id="signme-tsa-url" list="signme-tsa-list" value="<?php p($_['tsaUrl'] !== '' ? $_['tsaUrl'] : 'http://timestamp.digicert.com'); ?>"></label>
      <datalist id="signme-tsa-list"><option value="http://timestamp.digicert.com"><option value="http://timestamp.sectigo.com"><option value="https://freetsa.org/tsr"></datalist>
      <p class="desc"><?php p($l->t('Each time a document is sealed, SignMe sends only a SHA-256 fingerprint of the seal to this service, never the document. Saving sends one test request. If the service is down, documents are sealed without a timestamp and the audit trail says so.')); ?></p>
      <p><button type="submit"><?php p($l->t('Save')); ?></button></p>
    </form>

    <h4><?php p($l->t('Upload your own certificate')); ?></h4>
    <form id="signme-seal-upload" class="seal-upload">
      <label class="small-label"><?php p($l->t('Certificate file (.p12 or .pfx, with its private key)')); ?><input type="file" name="p12" accept=".p12,.pfx,application/x-pkcs12" required></label>
      <label class="small-label"><?php p($l->t('Password')); ?><input type="password" name="password" autocomplete="off"></label>
      <p><button type="submit"><?php p($l->t('Upload and use')); ?></button></p>
    </form>
    <p><span id="signme-seal-msg" class="muted" role="status"></span></p>
  </div>

  <div id="signme-brand" data-url="<?php p($_['brandUrl']); ?>" data-logo-url="<?php p($_['brandLogoUrl']); ?>" data-logo-delete-url="<?php p($_['brandLogoDeleteUrl']); ?>">
    <h3><?php p($l->t('Branding')); ?></h3>
    <p class="desc"><?php p($l->t('Shown to people signing through an email link or in person, in signing emails, and on the certificate of completion.')); ?></p>
    <form id="signme-brand-form" class="seal-upload">
      <label class="small-label"><?php p($l->t('Company name')); ?><input id="signme-brand-name" maxlength="100" value="<?php p($_['brand']['company']); ?>"></label>
      <label class="small-label"><?php p($l->t('Accent colour')); ?><input id="signme-brand-color" type="color" value="<?php p($_['brand']['color'] ?: '#0f766e'); ?>"></label>
      <p><button type="submit"><?php p($l->t('Save')); ?></button></p>
    </form>
    <h4><?php p($l->t('Logo')); ?></h4>
    <p><img id="signme-brand-logo" alt="" style="max-height:48px;max-width:240px"<?php if ($_['brand']['logoUrl']) { ?> src="<?php p($_['brand']['logoUrl']); ?>"<?php } else { p(' hidden'); } ?>></p>
    <form id="signme-brand-logo-form" class="seal-upload">
      <label class="small-label"><?php p($l->t('PNG or JPEG, up to 512 KB')); ?><input type="file" name="logo" accept="image/png,image/jpeg" required></label>
      <p><button type="submit"><?php p($l->t('Upload logo')); ?></button> <button type="button" id="signme-brand-logo-remove"<?php if (!$_['brand']['logoUrl']) p(' hidden'); ?>><?php p($l->t('Remove logo')); ?></button></p>
    </form>
    <p><span id="signme-brand-msg" class="muted" role="status"></span></p>
  </div>
</div>
