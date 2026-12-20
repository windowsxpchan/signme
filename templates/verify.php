<?php
/** @var array $_ */
use OCA\SignMe\Service\Util;
$res = $_['result'];
$public = !empty($_['public']);
?>
<div id="app-content" class="signme<?php p($public ? ' public signme-public' : ''); ?>">
<div class="signme-page" style="max-width:760px;margin:0 auto">
  <div class="page-head"><h2><?php p($l->t('Verify a signed document')); ?></h2></div>
  <p class="muted"><?php p($l->t('Upload a PDF to check that it is a completed document from this Nextcloud and that nothing in it has changed since it was signed. The file is compared by its SHA-256 fingerprint and is not stored.')); ?></p>

  <?php if (!empty($_['error'])): ?><div class="flash err"><?php p($_['error']); ?></div><?php endif; ?>

  <?php if ($res): ?>
    <div class="card verify-result <?php p($res['result']); ?>">
      <?php if ($res['result'] === 'genuine'): $e = $res['envelope']; ?>
        <h3>✔ <?php p($l->t('Genuine signed document')); ?></h3>
        <p><?php p($l->t('"%1$s" was completed on %2$s and has not been changed since.', [$e['title'], \OCA\SignMe\Service\View::time($e['completed_at'])])); ?></p>
        <dl class="kv">
          <dt><?php p($l->t('Sender')); ?></dt><dd><?php p($res['owner']['name']); ?></dd>
          <?php foreach ($res['recipients'] as $r): ?><dt><?php p($l->t('Signer')); ?></dt><dd><?php p($l->t('%1$s · signed %2$s', [$r['name'], \OCA\SignMe\Service\View::time($r['signed_at'])])); ?></dd><?php endforeach; ?>
          <dt><?php p($l->t('Envelope ID')); ?></dt><dd class="mono"><?php p($e['uid']); ?></dd>
          <dt><?php p($l->t('Audit trail')); ?></dt><dd><?php p($res['chainOk'] ? '✔ ' . $l->t('Intact') : '✖ ' . $l->t('Integrity check failed')); ?></dd>
          <dt><?php p($l->t('Digital seal')); ?></dt><dd><?php p($res['seal'] ? ($res['seal']['ok'] ? '✔ ' : '✖ ') . $res['seal']['text'] : $l->t('None (sealing was off when this document was completed)')); ?></dd>
        </dl>
      <?php elseif ($res['result'] === 'original'): ?>
        <h3><?php p($l->t('Unsigned original')); ?></h3>
        <p><?php p($l->t('This is the original upload of "%s", before anyone signed. Ask for the signed copy.', [$res['envelope']['title']])); ?></p>
      <?php else: ?>
        <h3>✖ <?php p($l->t('No match')); ?></h3>
        <p><?php p($l->t('This file is not a completed document from this Nextcloud, or it has been changed after signing (even re-saving a PDF changes it).')); ?></p>
        <?php if ($res['seal']): ?><p><b><?php p($l->t('Digital signature found:')); ?></b> <?php p($res['seal']['text']); ?></p><?php endif; ?>
      <?php endif; ?>
      <p class="mono muted"><?php p(($_['fileName'] ?? '') . ' · SHA-256 ' . $res['sha256']); ?></p>
    </div>
  <?php endif; ?>

  <form class="card" method="post" enctype="multipart/form-data" action="<?php p($_['postUrl']); ?>">
    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
    <label class="small-label"><?php p($l->t('PDF to check')); ?><input type="file" name="file" accept="application/pdf,.pdf" required></label>
    <p><button class="btn primary" type="submit"><?php p($l->t('Verify document')); ?></button></p>
  </form>
</div>
</div>
