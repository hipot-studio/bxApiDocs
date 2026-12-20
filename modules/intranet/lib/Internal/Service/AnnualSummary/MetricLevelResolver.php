<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\MetricThreshold;
use Bitrix\Main\ArgumentException;

final class MetricLevelResolver
{
	public const LEVEL_NAMES = ['Старт', 'Хороший', 'Турбо', 'Турбо макс'];

	public function resolve(int $total, MetricThreshold $threshold): string
	{
		$minimum = $threshold->getMin();
		$maximum = $threshold->getMax();
		if ($total < $minimum)
		{
			throw new ArgumentException('Annual summary metric is below the minimum for a card.');
		}
		if ($maximum <= $minimum)
		{
			throw new ArgumentException('Annual summary metric threshold is invalid.');
		}
		if ($total > $maximum)
		{
			return self::LEVEL_NAMES[3];
		}
		$index = min(2, intdiv(($total - $minimum) * 3, $maximum - $minimum));

		return self::LEVEL_NAMES[$index];
	}
}
