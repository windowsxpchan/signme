<?php
/** @var array $_ */
$env = $_['env'];
$owner = $_['owner'];
?>
<div id="app-content" class="signme public signme-public" style="<?php p(\OCA\SignMe\Service\View::brandStyle($_['brand'] ?? null)); ?>">
  <?php print_unescaped($this->inc('brand_head', ['brand' => $_['brand']])); ?>
  <div class="card center-card">
    <div class="icon">🔒</div>
    <h2><?php p($l->t('Enter your access code')); ?></h2>
    <?php if ($_['locked']): ?>
      <p class="muted"><?php p($l->t('Too many wrong access codes were entered, so this request is locked. Ask %s to unlock it or send it again.', [$owner['name']])); ?></p>
    <?php else: ?>
      <p class="muted"><?php p($l->t('%1$s protected "%2$s" with an access code. They will have given it to you separately, for example by phone.', [$owner['name'], $env['title']])); ?></p>
      <?php if ($_['error']): ?><div class="flash err"><?php p($_['error']); ?></div><?php endif; ?>
      <form method="post" action="<?php p($_['action']); ?>" class="stack">
        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
        <input name="code" type="password" autocomplete="one-time-code" required maxlength="64" autofocus aria-label="<?php p($l->t('Access code')); ?>" placeholder="<?php p($l->t('Access code')); ?>">
        <button class="btn primary" type="submit"><?php p($l->t('Continue')); ?></button>
      </form>
    <?php endif; ?>
  </div>
</div>
