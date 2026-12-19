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

    <p><button class="primary" type="submit">Save</button> <span id="signme-admin-msg" class="muted"></span></p>
  </form>
</div>
