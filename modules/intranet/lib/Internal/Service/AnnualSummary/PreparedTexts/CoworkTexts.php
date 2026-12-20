<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Main\Localization\Loc;

final class CoworkTexts extends AbstractMetricTexts
{
	protected const PREFIX = 'cowork';
	protected const WITH_MONTH = false;
	protected const DIVISOR = 60;

	protected function loadMessages(): void
	{
		Loc::loadMessages(__FILE__);
	}
}
