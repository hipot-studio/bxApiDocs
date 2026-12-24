<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Limiter;

use Bitrix\AiAssistant\Core\Enum\LimitPeriod;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;

class QueryLimitManager
{
	private ?array $portalDataCache = null;
	private ?array $limitInfoCache = null;

	private QueryLimitConfig $queryLimitConfig;

	public function __construct(QueryLimitConfig $queryLimitConfig)
	{
		$this->queryLimitConfig = $queryLimitConfig;
	}

	public function getQueryLimitForPeriod(LimitPeriod $period): int
	{
		$periodKey = $period->value;

		if (!isset($this->limitInfoCache[$periodKey]))
		{
			$portalData = $this->getPortalData();
			$this->limitInfoCache[$periodKey] = $this->queryLimitConfig->getLimit(
				$period, $portalData['tariff'], $portalData['zone']
			);
		}

		return $this->limitInfoCache[$periodKey];
	}

	private function getPortalData(): array
	{
		return $this->portalDataCache ??= [
			'tariff' => PortalDetails::getLicenseType() ?? '',
			'zone' => PortalDetails::getPortalZone(),
		];
	}
}