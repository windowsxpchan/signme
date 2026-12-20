<?php /** @var array $_ */ ?>
<div id="app-content" class="signme<?php p(!empty($_['public']) ? ' public signme-public' : ''); ?>">
  <div class="card center-card">
    <h2><?php p($_['title']); ?></h2>
    <p class="muted"><?php p($_['text']); ?></p>
    <?php if (empty($_['public'])): ?><p><a class="btn" href="<?php p($_['urls']->linkToRoute('signme.page.index')); ?>"><?php p($l->t('Back to Signatures')); ?></a></p><?php endif; ?>
  </div>
</div>
