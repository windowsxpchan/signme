<?php
/** @var array $_ Shared brand header for pages signers see; include with $brand set. */
$brand = $_['brand'] ?? null;
if ($brand && ($brand['company'] !== '' || $brand['logoUrl'])): ?>
<div class="brand-head" style="<?php p(\OCA\SignMe\Service\View::brandStyle($brand)); ?>">
  <?php if ($brand['logoUrl']): ?><img src="<?php p($brand['logoUrl']); ?>" alt="<?php p($brand['company']); ?>"><?php endif; ?>
  <?php if ($brand['company'] !== '' && !$brand['logoUrl']): ?><b><?php p($brand['company']); ?></b><?php endif; ?>
</div>
<?php endif;
