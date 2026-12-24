<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Limiter;

use Bitrix\AiAssistant\Core\Enum\LimitPeriod;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Config\Option;

class QueryLimitConfig
{
	private const MODULE_ID = 'aiassistant';
	private const DAY_LIMIT_OPTION = 'query_day_limit';
	private const MONTH_LIMIT_OPTION = 'query_month_limit';
	private const DEFAULT_LIMIT = 500;

	/**
	 * @throws ArgumentException
	 */
	public function getLimit(LimitPeriod $period, string $tariff, string $zone = ''): int
	{
		$config = $this->getConfigFromSettings();
		$periodConfig = $config[$period->value] ?? [];
		$queryLimitOption = $this->getCurrentDayLimit();

		if ($queryLimitOption > 0)
		{
			return $queryLimitOption;
		}

		if ($zone !== '' && !empty($periodConfig['zones']) && is_array($periodConfig['zones']))
		{
			foreach ($periodConfig['zones'] as $zones => $limits)
			{
				$zoneList = array_map('trim', explode(',', $zones));
				if (isset($limits[$tariff]) && in_array($zone, $zoneList, true))
				{
					return $limits[$tariff];
				}
				if (isset($limits['default_limit']) && in_array($zone, $zoneList, true))
				{
					return $limits['default_limit'];
				}
			}
		}

		if (isset($config[$period->value]['default'][$tariff]))
		{
			return $config[$period->value]['default'][$tariff];
		}

		if (isset($config[$period->value]['default']['default_limit']))
		{
			return $config[$period->value]['default']['default_limit'];
		}

		return self::DEFAULT_LIMIT;
	}

	private function getConfigFromSettings(): array
	{
		$config = Configuration::getValue(self::MODULE_ID);
		$queryLimits = $config['query_limits'] ?? [];
		if (!is_array($queryLimits))
		{
			return [];
		}

		return $queryLimits;
	}

	private function getCurrentDayLimit(): int
	{
		$dayLimitOption = Option::get(self::MODULE_ID, self::DAY_LIMIT_OPTION, 0);
		if ($dayLimitOption)
		{
			[$day, $limitValue] = explode(':', $dayLimitOption);
			if ($day === date("Y-m-d"))
			{
				return (int)$limitValue;
			}

			$this->deleteCurrentDayLimit();
		}

		return 0;
	}

	public function setCurrentDayLimit(int $limitValue): void
	{
		Option::set(self::MODULE_ID, self::DAY_LIMIT_OPTION, implode(':', [date("Y-m-d"), $limitValue]));
	}

	private function deleteCurrentDayLimit(): void
	{
		Option::delete(self::MODULE_ID, ['name' => self::DAY_LIMIT_OPTION]);
	}


	private function getCurrentMonthLimit(): int
	{
		$monthLimitOption = Option::get(self::MODULE_ID, self::MONTH_LIMIT_OPTION, 0);
		if ($monthLimitOption)
		{
			[$month, $limitValue] = explode(':',$monthLimitOption);
			if ($month === date("Y-m"))
			{
				return (int)$limitValue;
			}

			$this->deleteCurrentMonthLimit();
		}

		return 0;
	}

	public function setCurrentMonthLimit(int $limitValue): void
	{
		Option::set(self::MODULE_ID, self::MONTH_LIMIT_OPTION, implode(':', [date("Y-m"), $limitValue]));
	}

	private function deleteCurrentMonthLimit(): void
	{
		Option::delete(self::MODULE_ID, ['name' => self::MONTH_LIMIT_OPTION]);
	}
}