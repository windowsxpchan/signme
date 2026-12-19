<?php
/** @var array $_ */
use OCA\SignMe\Service\Util;
$res = $_['result'];
$public = !empty($_['public']);
?>
<div id="app-content" class="signme<?php p($public ? ' public signme-public' : ''); ?>">
<div class="signme-page" style="max-width:760px;margin:0 auto">
  <div class="page-head"><h2>Verify a signed document</h2></div>
  <p class="muted">Upload a PDF to check that it is a completed document from this Nextcloud and that nothing in it has changed since it was signed. The file is compared by its SHA-256 fingerprint and is not stored.</p>

  <?php if (!empty($_['error'])): ?><div class="flash err"><?php p($_['error']); ?></div><?php endif; ?>

  <?php if ($res): ?>
    <div class="card verify-result <?php p($res['result']); ?>">
      <?php if ($res['result'] === 'genuine'): $e = $res['envelope']; ?>
        <h3>✔ Genuine signed document</h3>
        <p><b><?php p($e['title']); ?></b> was completed on <?php p(Util::fmtTime($e['completed_at'])); ?> and has not been changed since.</p>
        <dl class="kv">
          <dt>Sender</dt><dd><?php p($res['owner']['name']); ?></dd>
          <?php foreach ($res['recipients'] as $r): ?><dt>Signer</dt><dd><?php p($r['name']); ?> · signed <?php p(Util::fmtTime($r['signed_at'])); ?></dd><?php endforeach; ?>
          <dt>Envelope ID</dt><dd class="mono"><?php p($e['uid']); ?></dd>
          <dt>Audit trail</dt><dd><?php p($res['chainOk'] ? '✔ Intact' : '✖ Integrity check failed'); ?></dd>
          <dt>Digital seal</dt><dd><?php p($res['seal'] ? ($res['seal']['ok'] ? '✔ ' : '✖ ') . $res['seal']['text'] : 'None (sealing was off when this document was completed)'); ?></dd>
        </dl>
      <?php elseif ($res['result'] === 'original'): ?>
        <h3>Unsigned original</h3>
        <p>This is the original upload of <b><?php p($res['envelope']['title']); ?></b>, before anyone signed. Ask for the signed copy.</p>
      <?php else: ?>
        <h3>✖ No match</h3>
        <p>This file is not a completed document from this Nextcloud, or it has been changed after signing (even re-saving a PDF changes it).</p>
        <?php if ($res['seal']): ?><p><b>Digital signature found:</b> <?php p($res['seal']['text']); ?></p><?php endif; ?>
      <?php endif; ?>
      <p class="mono muted"><?php p(($_['fileName'] ?? '') . ' · SHA-256 ' . $res['sha256']); ?></p>
    </div>
  <?php endif; ?>

  <form class="card" method="post" enctype="multipart/form-data" action="<?php p($_['postUrl']); ?>">
    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
    <label class="small-label">PDF to check<input type="file" name="file" accept="application/pdf,.pdf" required></label>
    <p><button class="btn primary" type="submit">Verify document</button></p>
  </form>
</div>
</div>
