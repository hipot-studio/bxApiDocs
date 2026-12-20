<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

interface MetricTextsInterface
{
	public function getVariantCodes(string $level, bool $withMonth): array;

	public function render(string $variantCode, int $total, ?int $month, ?int $monthCount): array;
}
