<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Main\Localization\Loc;

final class AiTexts extends AbstractMetricTexts
{
	protected const PREFIX = 'bgpt';
	protected const WITH_MONTH = true;
	protected const DIVISOR = 1;

	public function getVariantCodes(string $level, bool $withMonth): array
	{
		return array_values(array_filter(
			parent::getVariantCodes($level, $withMonth),
			static fn (string $code): bool => $code !== 'bgpt-turbo-max-066',
		));
	}

	protected function loadMessages(): void
	{
		Loc::loadMessages(__FILE__);
	}
}
