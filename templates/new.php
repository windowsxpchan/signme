<?php
/** @var array $_ */
use OCA\SignMe\Service\View;
$u = $_['urls'];
?>
<script type="application/json" id="signme-config"><?php print_unescaped(View::json(['createUrl' => $u->linkToRoute('signme.page.create')])); ?></script>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head"><h2>Request signatures</h2><a class="btn" href="<?php p($u->linkToRoute('signme.page.index', ['view' => 'sent'])); ?>">Cancel</a></div>
  <div id="new-status" class="flash" hidden></div>
  <div class="choose">
    <div class="card">
      <h3>Choose a PDF from your Files</h3>
      <p class="muted small">Your most recently changed PDFs. The signed copy is saved next to the original when you can write to that folder.</p>
      <?php if ($_['pdfs']): ?>
        <input type="search" id="pdf-filter" class="pdf-filter" placeholder="Filter by name">
        <ul class="pdf-list">
          <?php foreach ($_['pdfs'] as $f): ?>
            <li><button type="button" data-file-id="<?php p((string) $f['id']); ?>"><?php p($f['name']); ?><span><?php $dir = trim(substr($f['path'], 0, (int) strrpos($f['path'], '/')), '/'); p($dir === '' ? 'Home' : $dir); ?> · <?php p(\OCP\Util::humanFileSize((int) $f['size'])); ?></span></button></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="muted">No PDFs in your Files yet.</p>
      <?php endif; ?>
    </div>
    <div class="card">
      <h3>Or upload one</h3>
      <p class="muted small">PDF up to 25 MB. Uploaded documents are kept by SignMe and do not appear in your Files until they are signed.</p>
      <label class="dropzone" id="dropzone">
        <input type="file" id="file-input" accept="application/pdf,.pdf">
        <b>Drop a PDF here</b><br><span class="muted">or click to choose a file</span>
      </label>
    </div>
  </div>
</div>
</div>
