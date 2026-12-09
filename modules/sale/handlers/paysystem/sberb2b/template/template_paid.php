<?php

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__DIR__ . '/template.php');

/** @var array $params */

$sum = (string)($params['SBERB2B_SUM_FORMATTED'] ?? '');

?>
<div class="mb-4 sale-paysystem-sberb2b">
	<div class="widget-payment-checkout-info"><?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_DESCRIPTION') ?></div>
	<?php if ($sum !== ''): ?>
		<div class="widget-payment-checkout-info">
			<?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_SUM', ['#SUM#' => $sum]) ?>
		</div>
	<?php endif; ?>
	<div class="widget-payment-checkout-info"><?= Loc::getMessage('SALE_HANDLERS_PAY_SYSTEM_SBERB2B_PAID') ?></div>
</div>
