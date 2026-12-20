<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Main\Localization\Loc;

final class BoardTexts extends AbstractMetricTexts
{
	protected const PREFIX = 'boards';
	protected const WITH_MONTH = false;
	protected const DIVISOR = 1;

	protected function loadMessages(): void
	{
		Loc::loadMessages(__FILE__);
	}
}
