<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Main\Localization\Loc;

final class TaskTexts extends AbstractMetricTexts
{
	protected const PREFIX = 'tasks';
	protected const WITH_MONTH = true;
	protected const DIVISOR = 1;

	protected function loadMessages(): void
	{
		Loc::loadMessages(__FILE__);
	}
}
