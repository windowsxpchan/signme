<?php
/** @var array $_ */
use OCA\SignMe\Service\View;
use OCA\SignMe\Service\Util;
$u = $_['urls'];
$tab = function (string $view, string $label, ?int $count = null) use ($u, $_) {
    $cls = $_['view'] === $view ? ' class="active"' : '';
    $c = $count ? '<span class="count">' . (int) $count . '</span>' : '';
    return '<a' . $cls . ' href="' . Util::h($u->linkToRoute('signme.page.index', ['view' => $view])) . '">' . Util::h($label) . $c . '</a>';
};
$filters = ['' => 'All', 'sent' => 'Waiting', 'completed' => 'Completed', 'declined' => 'Declined', 'voided' => 'Voided', 'expired' => 'Expired'];
?>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head">
    <h2>Signatures</h2>
    <div class="row">
      <a class="btn" href="<?php p($u->linkToRoute('signme.verify.form')); ?>">Verify a document</a>
      <?php if ($_['canSend']): ?><a class="btn primary" href="<?php p($u->linkToRoute('signme.page.newForm')); ?>">+ Request signatures</a><?php endif; ?>
    </div>
  </div>

  <nav class="tabs">
    <?php print_unescaped($tab('inbox', 'For me to sign', $_['waiting'])); ?>
    <?php if ($_['canSend'] || $_['view'] === 'sent'): ?><?php print_unescaped($tab('sent', 'Sent')); ?><?php print_unescaped($tab('drafts', 'Drafts', $_['draftCount'])); ?><?php endif; ?>
    <?php if ($_['canSend']): ?><?php print_unescaped($tab('templates', 'Templates')); ?><?php endif; ?>
    <?php if ($_['canOversee']): ?><?php print_unescaped($tab('all', 'Everyone\'s envelopes')); ?><?php endif; ?>
  </nav>

  <?php if (in_array($_['view'], ['sent', 'all'], true)): ?>
    <div class="filters">
      <?php foreach ($filters as $k => $label): ?>
        <a class="<?php p($_['status'] === $k ? 'active' : ''); ?>" href="<?php p($u->linkToRoute('signme.page.index', ['view' => $_['view'], 'status' => $k])); ?>"><?php p($label); ?></a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($_['view'] === 'templates'): ?>
    <script type="application/json" id="signme-config"><?php print_unescaped(View::json($_['templateConfig'])); ?></script>
    <div id="tpl-status" class="flash" hidden></div>
    <?php if (!$_['templates']): ?>
      <div class="empty">
        <div class="big">📄</div>
        <p>No templates yet.</p>
        <p class="muted">Prepare a document as usual, then choose <b>Save as template</b> in the sidebar. Give each recipient a role, like <i>Tenant</i> or <i>Landlord</i>, to fill in each time.</p>
      </div>
    <?php else: ?>
      <div class="tpl-list">
      <?php foreach ($_['templates'] as $t): ?>
        <div class="tpl-card" data-uid="<?php p($t['uid']); ?>">
          <div class="tpl-head">
            <div>
              <h3><?php p($t['name']); ?></h3>
              <div class="muted small"><?php p($t['pages'] . ' page' . ($t['pages'] === 1 ? '' : 's') . ' · ' . $t['fieldCount'] . ' field' . ($t['fieldCount'] === 1 ? '' : 's') . ' · updated ' . View::date($t['updated'])); ?>
                <?php if (!$t['mine']): ?> · shared by <?php p($t['owner']); ?><?php elseif ($t['shareGroups']): ?> · shared with <?php p(implode(', ', $t['shareGroupNames'])); ?><?php endif; ?></div>
              <div class="roles"><?php foreach ($t['roles'] as $r): ?><span class="badge"><?php p($r); ?></span><?php endforeach; ?></div>
            </div>
            <button type="button" class="btn primary tpl-use">Use template</button>
          </div>
          <?php if ($t['mine']): ?>
          <details>
            <summary>Rename, share or delete</summary>
            <form class="tpl-manage">
              <label class="small-label">Name<input name="name" maxlength="200" value="<?php p($t['name']); ?>" required></label>
              <?php if ($_['shareGroups']): ?>
                <div><b class="small">Share with groups</b> <span class="muted small">(members can use it, only you can change it)</span>
                  <div class="groups"><?php foreach ($_['shareGroups'] as $g): ?>
                    <label class="check"><input type="checkbox" name="groups" value="<?php p($g['id']); ?>" <?php if (in_array($g['id'], $t['shareGroups'], true)) p('checked'); ?>> <?php p($g['name']); ?></label>
                  <?php endforeach; ?></div>
                </div>
              <?php endif; ?>
              <p class="muted small">To change the document or its fields, use the template, adjust the draft, then choose <b>Update template</b> in the sidebar.</p>
              <div class="row"><button type="submit" class="btn">Save</button><button type="button" class="btn danger tpl-delete">Delete template</button></div>
            </form>
          </details>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php elseif (!$_['list']): ?>
    <div class="empty">
      <div class="big">✍</div>
      <?php if ($_['view'] === 'inbox'): ?>
        <p>Nothing has been sent to you for signature yet.</p>
      <?php elseif ($_['view'] === 'drafts'): ?>
        <p>No drafts.</p>
      <?php else: ?>
        <p>No envelopes here yet.</p>
      <?php endif; ?>
      <?php if ($_['canSend'] && $_['view'] !== 'inbox'): ?>
        <p class="muted">Choose <b>Request signatures</b> above, or open a PDF in Files and pick <b>Request signatures</b> from its menu.</p>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <table class="list">
      <thead><tr><th>Document</th><th><?php p($_['view'] === 'inbox' ? 'From' : 'Recipients'); ?></th><th>Status</th><th>Created</th></tr></thead>
      <tbody>
      <?php foreach ($_['list'] as $row): $e = $row['env'];
          if ($_['view'] === 'inbox' && in_array($row['myStatus'], ['sent', 'viewed'], true) && $e['status'] === 'sent') {
              $link = $u->linkToRoute('signme.sign.userPage', ['rid' => $row['rid']]);
          } elseif ($e['status'] === 'draft') {
              $link = $u->linkToRoute('signme.page.prepare', ['uid' => $e['uid']]);
          } else {
              $link = $u->linkToRoute('signme.page.show', ['uid' => $e['uid']]);
          } ?>
        <tr>
          <td data-label="Document"><a class="title" href="<?php p($link); ?>"><?php p($e['title']); ?></a>
            <?php if ($_['view'] === 'all' && $e['owner_uid']): ?><div class="muted small">Sent by <?php p($row['owner']); ?></div><?php endif; ?></td>
          <td data-label="<?php p($_['view'] === 'inbox' ? 'From' : 'Recipients'); ?>">
            <?php if ($_['view'] === 'inbox'): ?><?php p($row['owner']); ?>
            <?php else: ?><span class="muted small"><?php p($row['names'] ?: '—'); ?></span><?php endif; ?></td>
          <td data-label="Status">
            <?php if ($_['view'] === 'inbox' && in_array($row['myStatus'], ['sent', 'viewed'], true) && $e['status'] === 'sent'): ?>
              <span class="badge action">Needs your signature</span>
            <?php else: ?>
              <?php print_unescaped(View::badge($e['status'])); ?>
            <?php endif; ?>
            <?php if ($e['status'] === 'sent' && $row['total']): ?>
              <div class="progress"><i style="width:<?php p((string) round(100 * $row['signed'] / $row['total'])); ?>%"></i></div>
              <span class="muted small"><?php p($row['signed'] . ' of ' . $row['total'] . ' signed'); ?></span>
            <?php endif; ?>
          </td>
          <td data-label="Created" class="muted small"><?php p(View::date($e['created_at'])); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
</div>
