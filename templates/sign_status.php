<?php
/** @var array $_ */
$env = $_['env'];
$owner = $_['owner'];
$public = !empty($_['public']);
$title = $env['title'];
$states = [
    'signed' => ['✅', $l->t('All done!'), $l->t('You have signed "%s".', [$title]) . ' ' . ($public ? $l->t('We will email you a copy once everyone has signed.') : $l->t('You will be notified when everyone has signed, and a copy will be saved to your Files.'))],
    'completed' => ['✅', $l->t('Completed'), $l->t('Everyone has signed "%s".', [$title]) . ' ' . ($public ? $l->t('Check your email for the download link.') : $l->t('A copy is in your Files, in "Signed documents".'))
        . (!empty($env['output_password']) ? ' ' . $l->t('The signed PDF is password-protected: ask the sender for the password.') : '')],
    'declined' => ['⛔', $l->t('Declined'), $l->t('Signing of "%s" was declined, so the envelope was cancelled.', [$title])],
    'voided' => ['⛔', $l->t('Voided'), $l->t('%1$s has voided "%2$s". No further action is needed.', [$owner['name'], $title])],
    'expired' => ['⌛', $l->t('Expired'), $l->t('The request to sign "%1$s" has expired. If you still need to sign it, ask %2$s to send it again.', [$title, $owner['name']])],
    'hosted' => ['✅', $l->t('Thank you!'), $l->t('%s has signed. Please hand the device back to the sender.', [$_['r']['name'] ?? ''])],
    'waiting' => ['⏳', $l->t('Not your turn yet'), $l->t('This document is signed in order. You will be notified when it is your turn to sign "%s".', [$title])],
];
[$icon, $title, $text] = $states[$_['state']] ?? $states['waiting'];
?>
<div id="app-content" class="signme<?php p($public ? ' public signme-public' : ''); ?>" style="<?php p($public ? \OCA\SignMe\Service\View::brandStyle($_['brand'] ?? null) : ''); ?>">
  <?php if ($public && $_['state'] !== 'hosted') print_unescaped($this->inc('brand_head', ['brand' => $_['brand'] ?? null])); ?>
  <div class="card center-card">
    <div class="icon"><?php p($icon); ?></div>
    <h2><?php p($title); ?></h2>
    <p class="muted"><?php p($text); ?></p>
    <?php if ($_['state'] === 'hosted' && $_['showUrl']): ?><p><a class="btn" href="<?php p($_['showUrl']); ?>"><?php p($l->t('Back to the envelope')); ?></a></p><?php endif; ?>
    <?php if (!$public && $_['showUrl']): ?><p><a class="btn" href="<?php p($_['showUrl']); ?>"><?php p($l->t('View envelope')); ?></a></p><?php endif; ?>
  </div>
</div>
