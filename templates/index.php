<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
use OCA\SignMe\Service\View;
use OCA\SignMe\Service\Util;
$u = $_['urls'];
$tab = function (string $view, string $label, ?int $count = null) use ($u, $_) {
    $cls = $_['view'] === $view ? ' class="active"' : '';
    $c = $count ? '<span class="count">' . (int) $count . '</span>' : '';
    return '<a' . $cls . ' href="' . Util::h($u->linkToRoute('signme.page.index', ['view' => $view])) . '">' . Util::h($label) . $c . '</a>';
};
$filters = ['' => $l->t('All'), 'sent' => $l->t('Waiting'), 'completed' => $l->t('Completed'), 'declined' => $l->t('Declined'), 'voided' => $l->t('Voided'), 'expired' => $l->t('Expired')];
$whoLabel = $_['view'] === 'inbox' ? $l->t('From') : $l->t('Recipients');
?>
<div id="app-content" class="signme">
<div class="signme-page">
  <div class="page-head">
    <h2><?php p($l->t('Signatures')); ?></h2>
    <div class="row">
      <?php if ($_['canSend'] || $_['canOversee']): ?><a class="btn" href="<?php p($u->linkToRoute('signme.report.index')); ?>"><?php p($l->t('Reports')); ?></a><?php endif; ?>
      <?php if ($_['canSend']): ?><a class="btn" href="<?php p($u->linkToRoute('signme.integration.index')); ?>"><?php p($l->t('Integrations')); ?></a><?php endif; ?>
      <a class="btn" href="<?php p($u->linkToRoute('signme.verify.form')); ?>"><?php p($l->t('Verify a document')); ?></a>
      <?php if ($_['canSend']): ?><a class="btn primary" href="<?php p($u->linkToRoute('signme.page.newForm')); ?>"><?php p($l->t('+ Request signatures')); ?></a><?php endif; ?>
    </div>
  </div>

  <nav class="tabs">
    <?php print_unescaped($tab('inbox', $l->t('For me to sign'), $_['waiting'])); ?>
    <?php if ($_['canSend'] || $_['view'] === 'sent'): ?><?php print_unescaped($tab('sent', $l->t('Sent'))); ?><?php print_unescaped($tab('drafts', $l->t('Drafts'), $_['draftCount'])); ?><?php endif; ?>
    <?php if ($_['canSend']): ?><?php print_unescaped($tab('templates', $l->t('Templates'))); ?><?php print_unescaped($tab('bulk', $l->t('Bulk sends'))); ?><?php endif; ?>
    <?php if ($_['canOversee']): ?><?php print_unescaped($tab('all', $l->t('Everyone\'s envelopes'))); ?><?php endif; ?>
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
        <p><?php p($l->t('No templates yet.')); ?></p>
        <p class="muted"><?php p($l->t('Prepare a document as usual, then choose "Save as template" in the sidebar. Give each recipient a role, like Tenant or Landlord, to fill in each time.')); ?></p>
      </div>
    <?php else: ?>
      <div class="tpl-list">
      <?php foreach ($_['templates'] as $t): ?>
        <div class="tpl-card" data-uid="<?php p($t['uid']); ?>">
          <div class="tpl-head">
            <div>
              <h3><?php p($t['name']); ?></h3>
              <div class="muted small"><?php p($l->n('%n page', '%n pages', $t['pages']) . ' · ' . $l->n('%n field', '%n fields', $t['fieldCount']) . ' · ' . $l->t('updated %s', [View::date($t['updated'])])); ?>
                <?php if (!$t['mine']): ?> · <?php p($l->t('shared by %s', [$t['owner']])); ?><?php elseif ($t['shareGroups']): ?> · <?php p($l->t('shared with %s', [implode(', ', $t['shareGroupNames'])])); ?><?php endif; ?></div>
              <div class="roles"><?php foreach ($t['roles'] as $r): ?><span class="badge"><?php p($r); ?></span><?php endforeach; ?></div>
            </div>
            <div class="row"><a class="btn tpl-bulk" href="<?php p(str_replace('__UID__', $t['uid'], $_['templateConfig']['bulkUrl'])); ?>"><?php p($l->t('Bulk send')); ?></a><button type="button" class="btn primary tpl-use"><?php p($l->t('Use template')); ?></button></div>
          </div>
          <?php if ($t['mine']): ?>
          <details>
            <summary><?php p($l->t('Rename, share or delete')); ?></summary>
            <form class="tpl-manage">
              <label class="small-label"><?php p($l->t('Name')); ?><input name="name" maxlength="200" value="<?php p($t['name']); ?>" required></label>
              <?php if ($_['shareGroups']): ?>
                <div><b class="small"><?php p($l->t('Share with groups')); ?></b> <span class="muted small"><?php p($l->t('(members can use it, only you can change it)')); ?></span>
                  <div class="groups"><?php foreach ($_['shareGroups'] as $g): ?>
                    <label class="check"><input type="checkbox" name="groups" value="<?php p($g['id']); ?>" <?php if (in_array($g['id'], $t['shareGroups'], true)) p('checked'); ?>> <?php p($g['name']); ?></label>
                  <?php endforeach; ?></div>
                </div>
              <?php endif; ?>
              <p class="muted small"><?php p($l->t('To change the document or its fields, use the template, adjust the draft, then choose "Update template" in the sidebar.')); ?></p>
              <div class="row"><button type="submit" class="btn"><?php p($l->t('Save')); ?></button><button type="button" class="btn danger tpl-delete"><?php p($l->t('Delete template')); ?></button></div>
            </form>
          </details>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php elseif ($_['view'] === 'bulk'): ?>
    <?php if (!$_['batches']): ?>
      <div class="empty">
        <div class="big">📨</div>
        <p><?php p($l->t('No bulk sends yet.')); ?></p>
        <p class="muted"><?php p($l->t('To send one document to many people, each with their own copy, open Templates and choose "Bulk send" on a template.')); ?></p>
      </div>
    <?php else: ?>
    <table class="list">
      <thead><tr><th><?php p($l->t('Bulk send')); ?></th><th><?php p($l->t('People')); ?></th><th><?php p($l->t('Status')); ?></th><th><?php p($l->t('Created')); ?></th></tr></thead>
      <tbody>
      <?php foreach ($_['batches'] as $row): $b = $row['batch']; $s = $row['stats']; ?>
        <tr>
          <td data-label="<?php p($l->t('Bulk send')); ?>"><a class="title" href="<?php p($u->linkToRoute('signme.bulk.show', ['uid' => $b['uid']])); ?>"><?php p($b['name']); ?></a>
            <div class="muted small"><?php p($l->t('Each person signs as %s', [$b['role']])); ?></div></td>
          <td data-label="<?php p($l->t('People')); ?>"><?php p((string) $s['total']); ?></td>
          <td data-label="<?php p($l->t('Status')); ?>">
            <?php if ($b['status'] === 'running'): ?><span class="badge sent"><?php p($l->t('Sending')); ?></span><?php endif; ?>
            <div class="progress"><i style="width:<?php p((string) ($s['total'] ? round(100 * $s['completed'] / $s['total']) : 0)); ?>%"></i></div>
            <span class="muted small"><?php p($l->t('%1$s of %2$s signed', [$s['completed'], $s['total']])); ?><?php if ($s['failed']): ?> · <?php p($l->n('%n not sent', '%n not sent', $s['failed'])); ?><?php endif; ?></span>
          </td>
          <td data-label="<?php p($l->t('Created')); ?>" class="muted small"><?php p(View::date($b['created_at'])); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  <?php elseif (!$_['list']): ?>
    <div class="empty">
      <div class="big">✍</div>
      <?php if ($_['view'] === 'inbox'): ?>
        <p><?php p($l->t('Nothing has been sent to you for signature yet.')); ?></p>
      <?php elseif ($_['view'] === 'drafts'): ?>
        <p><?php p($l->t('No drafts.')); ?></p>
      <?php else: ?>
        <p><?php p($l->t('No envelopes here yet.')); ?></p>
      <?php endif; ?>
      <?php if ($_['canSend'] && $_['view'] !== 'inbox'): ?>
        <p class="muted"><?php p($l->t('Choose "Request signatures" above, or open a PDF in Files and pick "Request signatures" from its menu.')); ?></p>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <table class="list">
      <thead><tr><th><?php p($l->t('Document')); ?></th><th><?php p($whoLabel); ?></th><th><?php p($l->t('Status')); ?></th><th><?php p($l->t('Created')); ?></th></tr></thead>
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
          <td data-label="<?php p($l->t('Document')); ?>"><a class="title" href="<?php p($link); ?>"><?php p($e['title']); ?></a>
            <?php if ($_['view'] === 'all' && $e['owner_uid']): ?><div class="muted small"><?php p($l->t('Sent by %s', [$row['owner']])); ?></div><?php endif; ?></td>
          <td data-label="<?php p($whoLabel); ?>">
            <?php if ($_['view'] === 'inbox'): ?><?php p($row['owner']); ?>
            <?php else: ?><span class="muted small"><?php p($row['names'] ?: '—'); ?></span><?php endif; ?></td>
          <td data-label="<?php p($l->t('Status')); ?>">
            <?php if ($_['view'] === 'inbox' && in_array($row['myStatus'], ['sent', 'viewed'], true) && $e['status'] === 'sent'): ?>
              <span class="badge action"><?php p($l->t('Needs your signature')); ?></span>
            <?php else: ?>
              <?php print_unescaped(View::badge($e['status'])); ?>
            <?php endif; ?>
            <?php if ($e['status'] === 'sent' && $row['total']): ?>
              <div class="progress"><i style="width:<?php p((string) round(100 * $row['signed'] / $row['total'])); ?>%"></i></div>
              <span class="muted small"><?php p($l->t('%1$s of %2$s signed', [$row['signed'], $row['total']])); ?></span>
            <?php endif; ?>
          </td>
          <td data-label="<?php p($l->t('Created')); ?>" class="muted small"><?php p(View::date($e['created_at'])); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
</div>
