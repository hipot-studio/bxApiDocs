<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Provider\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\SummaryCollection;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryRepository;
use Bitrix\Intranet\Internal\Service\AnnualSummary\MetricCatalog;
use Bitrix\Intranet\Internal\Service\AnnualSummary\RegionThresholds;
use Bitrix\Intranet\Internal\Service\AnnualSummary\RegionThresholdsFactory;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Main\Application;

class GenerationUserProvider
{
	/** @return list<int> */
	public function getNextIds(int $lastId): array
	{
		return (new UserRepository())->findNextActiveRealUserIds($lastId);
	}

	public function getSummaries(int $userId): SummaryCollection
	{
		return (new AnnualSummaryRepository())->findByUserId($userId);
	}

	public function getThresholds(): RegionThresholds
	{
		return RegionThresholdsFactory::create((string)Application::getInstance()->getLicense()->getRegion());
	}

	public function getTop(SummaryCollection $summaries, RegionThresholds $thresholds): SummaryCollection
	{
		$catalog = new MetricCatalog();
		$ordersByCode = [];
		$thresholdsByCode = [];
		foreach ($summaries as $summary)
		{
			$code = $summary->getId();
			$order = $catalog->getOrder($code);
			$threshold = $thresholds->getThreshold($code);
			if ($order !== null && $threshold !== null)
			{
				$ordersByCode[$code] = $order;
				$thresholdsByCode[$code] = $threshold;
			}
		}

		return $summaries->withRanking($thresholdsByCode, $ordersByCode)->getTop(5);
	}
}
