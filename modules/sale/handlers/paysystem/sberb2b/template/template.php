<?php

use Bitrix\Main\Localization\Loc;

/** @var array $params */

$sum = (string)($params['SBERB2B_SUM_FORMATTED'] ?? '');
$linkUrl = (string)($params['SBERB2B_LINK_URL'] ?? '');
$qrImage = (string)($params['SBERB2B_QR_IMAGE'] ?? '');
$expiresDate = (string)($params['SBERB2B_EXPIRES_DATE'] ?? '');

?>
<style>
	<?php require __DIR__ . '/style.css'; ?>
</style>
<div class="mb-4 sale-paysystem-sberb2b">
	<div class="widget-payment-checkout-info"><?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_DESCRIPTION') ?></div>
	<?php if ($sum !== ''): ?>
		<div class="widget-payment-checkout-info">
			<?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_SUM', ['#SUM#' => $sum]) ?>
		</div>
	<?php endif; ?>
	<div class="widget-payment-checkout-info sale-paysystem-sberb2b__hint">
		<?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_HOW_TO_PAY') ?>
	</div>
	<?php if ($qrImage !== ''): ?>
		<div class="sale-paysystem-sberb2b__qr">
			<img
				class="sale-paysystem-sberb2b__qr-image"
				src="data:image/png;base64,<?= htmlspecialcharsbx($qrImage) ?>"
				alt="<?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_QR_ALT') ?>"
			>
		</div>
	<?php endif; ?>
	<?php if ($linkUrl !== '' && preg_match('#^https://#i', $linkUrl)): ?>
		<div class="sale-paysystem-sberb2b__link">
			<a class="ui-btn ui-btn-success" href="<?= htmlspecialcharsbx($linkUrl) ?>" target="_blank" rel="noopener">
				<?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_OPEN_LINK') ?>
			</a>
		</div>
	<?php endif; ?>
	<?php if ($expiresDate !== ''): ?>
		<div class="widget-payment-checkout-info">
			<?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_EXPIRES', ['#DATE#' => htmlspecialcharsbx($expiresDate)]) ?>
		</div>
	<?php endif; ?>
</div>
