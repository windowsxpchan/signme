<?php
/** @var array $_ */
use OCA\SignMe\Service\View;
$u = $_['urls'];
$base = $_['apiBase'];
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json(['createUrl' => $_['createUrl'],
    'testUrl' => $u->linkToRoute('signme.integration.test', ['id' => '__ID__']), 'deleteUrl' => $u->linkToRoute('signme.integration.delete', ['id' => '__ID__'])])); ?></script>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head">
    <div><h2><?php p($l->t('Integrations')); ?></h2><p class="muted"><?php p($l->t('Connect SignMe to other systems, such as HR or CRM tools.')); ?></p></div>
    <div class="row"><a class="btn" href="<?php p($u->linkToRoute('signme.page.index', ['view' => 'sent'])); ?>">← <?php p($l->t('Back to Signatures')); ?></a></div>
  </div>

  <div class="card">
    <h3><?php p($l->t('Webhooks')); ?></h3>
    <p class="muted"><?php p($l->t('SignMe sends a POST request with a JSON body to your address when something happens to an envelope you sent. Each request has an X-SignMe-Signature header: "sha256=" followed by the HMAC-SHA256 of the raw body, using the webhook\'s secret. Failed deliveries are retried twice.')); ?></p>
    <?php if ($_['hooks']): ?>
    <table class="webhooks">
      <thead><tr><th><?php p($l->t('Address')); ?></th><th><?php p($l->t('Events')); ?></th><th><?php p($l->t('Last delivery')); ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($_['hooks'] as $h): ?>
        <tr data-id="<?php p($h['id']); ?>">
          <td class="mono"><?php p($h['url']); ?></td>
          <td class="small"><?php p(implode(', ', $h['events'])); ?></td>
          <td class="small"><?php if ($h['lastAt']): ?><?php p(View::time($h['lastAt'])); ?> · <?php p($h['lastStatus'] ? 'HTTP ' . $h['lastStatus'] : $l->t('failed')); ?><?php if ($h['lastError']): ?><div class="muted"><?php p($h['lastError']); ?></div><?php endif; ?><?php else: ?><span class="muted"><?php p($l->t('Never')); ?></span><?php endif; ?></td>
          <td class="row"><button type="button" class="btn sm" data-test><?php p($l->t('Send test')); ?></button><button type="button" class="btn sm danger" data-delete><?php p($l->t('Delete')); ?></button></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    <h4><?php p($l->t('Add a webhook')); ?></h4>
    <form id="hook-form" class="stack">
      <label class="small-label"><?php p($l->t('Address (https:// recommended)')); ?><input id="hook-url" type="url" maxlength="500" required placeholder="https://example.com/signme-webhook"></label>
      <fieldset class="row wrap">
        <?php foreach ($_['events'] as $e): ?><label class="check"><input type="checkbox" name="events" value="<?php p($e); ?>" checked> <span class="mono small"><?php p($e); ?></span></label><?php endforeach; ?>
      </fieldset>
      <p><button class="btn primary" type="submit"><?php p($l->t('Add webhook')); ?></button></p>
    </form>
    <div id="hook-secret" hidden>
      <p><b><?php p($l->t('Copy the secret now: it will not be shown again.')); ?></b></p>
      <div class="secret-box" id="hook-secret-value"></div>
      <p><button type="button" class="btn" id="hook-done"><?php p($l->t('Done')); ?></button></p>
    </div>
  </div>

  <div class="card">
    <h3><?php p($l->t('REST API')); ?></h3>
    <p class="muted"><?php p($l->t('Create an app password under Personal settings → Security, then call the API with it. Every request runs as you, with the same permissions as here. Send the header OCS-APIRequest: true and, for JSON replies, Accept: application/json.')); ?> <a href="<?php p($_['appPasswordUrl']); ?>"><?php p($l->t('Create an app password')); ?></a></p>
    <dl class="kv">
      <dt>GET</dt><dd class="mono">/envelopes?scope=mine|inbox|all&amp;status=…&amp;limit=50&amp;offset=0</dd>
      <dt>GET</dt><dd class="mono">/envelopes/{id}</dd>
      <dt>POST</dt><dd class="mono">/envelopes</dd>
      <dt>POST</dt><dd class="mono">/envelopes/{id}/send</dd>
      <dt>POST</dt><dd class="mono">/envelopes/{id}/remind</dd>
      <dt>POST</dt><dd class="mono">/envelopes/{id}/void</dd>
      <dt>GET</dt><dd class="mono">/envelopes/{id}/document?which=signed|original</dd>
      <dt>GET</dt><dd class="mono">/envelopes/{id}/audit</dd>
      <dt>GET</dt><dd class="mono">/templates</dd>
      <dt>GET</dt><dd class="mono">/batches</dd>
      <dt>GET</dt><dd class="mono">/batches/{id}</dd>
      <dt>POST</dt><dd class="mono">/batches</dd>
      <dt>GET</dt><dd class="mono">/reports?range=30|90|365|all&amp;scope=mine|all</dd>
    </dl>
    <p class="muted small"><?php p($l->t('Base address')); ?>: <span class="mono"><?php p($base); ?></span></p>
    <h4><?php p($l->t('Example: send a template')); ?></h4>
<pre class="api">curl -u <?php p($_['me']); ?>:APP_PASSWORD -H "OCS-APIRequest: true" -H "Accept: application/json" \
  -H "Content-Type: application/json" -X POST <?php p($base); ?>/envelopes \
  -d '{"templateId": "TEMPLATE_ID", "send": true,
       "roles": {"Tenant": {"name": "Dana Client", "email": "dana@example.com"}}}'</pre>
    <h4><?php p($l->t('Example: a PDF from your Files')); ?></h4>
<pre class="api">{"fileId": 1234, "title": "Offer letter", "send": true,
 "recipients": [{"key": "a", "userId": "bob"}],
 "fields": [{"recipient": "a", "type": "signature", "page": 0, "x": 0.1, "y": 0.82, "w": 0.3, "h": 0.06},
            {"recipient": "a", "type": "date", "page": 0, "x": 0.6, "y": 0.84, "w": 0.2, "h": 0.03}]}</pre>
    <p class="muted small"><?php p($l->t('Positions are fractions of the page from its top-left corner, and pages count from 0. Field types: signature, initials, date, name, text, checkbox, dropdown, radio, attachment.')); ?></p>
  </div>
</div>
</div>
