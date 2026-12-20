<?php
/** @var array $_ */
$env = $_['env'];
$owner = $_['owner'];
$public = !empty($_['public']);
$states = [
    'signed' => ['✅', 'All done!', 'You have signed "' . $env['title'] . '". ' . ($public ? 'We will email you a copy once everyone has signed.' : 'You will be notified when everyone has signed, and a copy will be saved to your Files.')],
    'completed' => ['✅', 'Completed', 'Everyone has signed "' . $env['title'] . '".' . ($public ? ' Check your email for the download link.' : ' A copy is in your Files, in "Signed documents".')
        . (!empty($env['output_password']) ? ' The signed PDF is password-protected: ask the sender for the password.' : '')],
    'declined' => ['⛔', 'Declined', 'Signing of "' . $env['title'] . '" was declined, so the envelope was cancelled.'],
    'voided' => ['⛔', 'Voided', $owner['name'] . ' has voided "' . $env['title'] . '". No further action is needed.'],
    'expired' => ['⌛', 'Expired', 'The request to sign "' . $env['title'] . '" has expired. If you still need to sign it, ask ' . $owner['name'] . ' to send it again.'],
    'waiting' => ['⏳', 'Not your turn yet', 'This document is signed in order. You will be notified when it is your turn to sign "' . $env['title'] . '".'],
];
[$icon, $title, $text] = $states[$_['state']] ?? $states['waiting'];
?>
<div id="app-content" class="signme<?php p($public ? ' public signme-public' : ''); ?>">
  <div class="card center-card">
    <div class="icon"><?php p($icon); ?></div>
    <h2><?php p($title); ?></h2>
    <p class="muted"><?php p($text); ?></p>
    <?php if (!$public && $_['showUrl']): ?><p><a class="btn" href="<?php p($_['showUrl']); ?>">View envelope</a></p><?php endif; ?>
  </div>
</div>
