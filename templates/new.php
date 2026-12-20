<?php
/** @var array $_ */
use OCA\SignMe\Service\View;
$u = $_['urls'];
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json(['createUrl' => $u->linkToRoute('signme.page.create'), 'useUrl' => $_['useUrl']])); ?></script>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head"><h2><?php p($l->t('Request signatures')); ?></h2><a class="btn" href="<?php p($u->linkToRoute('signme.page.index', ['view' => 'sent'])); ?>"><?php p($l->t('Cancel')); ?></a></div>
  <div id="new-status" class="flash" hidden></div>
  <form id="pdf-password" class="flash info pw-form" hidden autocomplete="off">
    <p><b><?php p($l->t('This PDF is password-protected.')); ?></b> <?php p($l->t('Enter its password to continue. SignMe uses it once to make an unlocked working copy for signing and does not store it.')); ?></p>
    <div class="row">
      <input type="password" id="pdf-password-input" placeholder="<?php p($l->t('PDF password')); ?>" aria-label="<?php p($l->t('PDF password')); ?>" maxlength="127" required>
      <button type="submit" class="btn primary"><?php p($l->t('Unlock')); ?></button>
      <button type="button" class="btn" id="pdf-password-cancel"><?php p($l->t('Cancel')); ?></button>
    </div>
    <p class="muted small" id="pdf-password-msg" hidden></p>
  </form>
  <?php if ($_['templates']): ?>
  <div class="card new-templates">
    <h3><?php p($l->t('Start from a template')); ?></h3>
    <p class="muted small"><?php p($l->t('The document, fields and settings are filled in. You choose who signs.')); ?></p>
    <div class="tpl-pick">
      <?php foreach ($_['templates'] as $t): ?>
        <button type="button" class="btn use-template" data-uid="<?php p($t['uid']); ?>" title="<?php p(implode(', ', $t['roles'])); ?>"><?php p($t['name']); ?></button>
      <?php endforeach; ?>
      <a class="btn" href="<?php p($u->linkToRoute('signme.page.index', ['view' => 'templates'])); ?>"><?php p($l->t('Manage templates')); ?></a>
    </div>
  </div>
  <?php endif; ?>
  <div class="choose">
    <div class="card">
      <h3><?php p($l->t('Choose a PDF from your Files')); ?></h3>
      <p class="muted small"><?php p($l->t('Your most recently changed PDFs. The signed copy is saved next to the original when you can write to that folder.')); ?></p>
      <?php if ($_['pdfs']): ?>
        <input type="search" id="pdf-filter" class="pdf-filter" placeholder="<?php p($l->t('Filter by name')); ?>">
        <ul class="pdf-list">
          <?php foreach ($_['pdfs'] as $f): ?>
            <li><button type="button" data-file-id="<?php p((string) $f['id']); ?>"><?php p($f['name']); ?><span><?php $dir = trim(substr($f['path'], 0, (int) strrpos($f['path'], '/')), '/'); p($dir === '' ? 'Home' : $dir); ?> · <?php p(\OCP\Util::humanFileSize((int) $f['size'])); ?></span></button></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="muted"><?php p($l->t('No PDFs in your Files yet.')); ?></p>
      <?php endif; ?>
    </div>
    <div class="card">
      <h3><?php p($l->t('Or upload one')); ?></h3>
      <p class="muted small"><?php p($l->t('PDF up to 25 MB. Uploaded documents are kept by SignMe and do not appear in your Files until they are signed.')); ?></p>
      <label class="dropzone" id="dropzone">
        <input type="file" id="file-input" accept="application/pdf,.pdf">
        <b><?php p($l->t('Drop a PDF here')); ?></b><br><span class="muted"><?php p($l->t('or click to choose a file')); ?></span>
      </label>
    </div>
  </div>
</div>
</div>
