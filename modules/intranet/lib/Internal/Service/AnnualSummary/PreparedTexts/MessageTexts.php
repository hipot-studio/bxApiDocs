<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Main\Localization\Loc;

final class MessageTexts extends AbstractMetricTexts
{
	protected const PREFIX = 'chats';
	protected const WITH_MONTH = true;
	protected const WITH_MONTH_PREPOSITION = true;
	protected const DIVISOR = 1;

	protected function loadMessages(): void
	{
		Loc::loadMessages(__FILE__);
	}
}
