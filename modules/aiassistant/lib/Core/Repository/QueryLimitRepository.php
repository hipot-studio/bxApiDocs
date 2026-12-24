<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Repository;

use Bitrix\AiAssistant\Core\Enum\LimitPeriod;
use Bitrix\AiAssistant\Core\Limiter\QueryLimiter;
use Bitrix\AiAssistant\Core\Model\QueryUsageTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ObjectException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

class QueryLimitRepository
{
	/**
	 * @throws \Exception
	 */
	public function recordQuery(int $userId, LimitPeriod $period): void
	{
		$dateTime = new DateTime();
		QueryUsageTable::merge([
				'USER_ID' => $userId,
				'USAGE_PERIOD' => $this->getUsagePeriodCode($period, $dateTime),
				'DATE_MODIFY' => $dateTime,
				'USAGE_COUNT' => 1,
			],[
				'DATE_MODIFY' => $dateTime,
				'USAGE_COUNT' => new SqlExpression('?#.?# + 1', QueryUsageTable::getTableName(), 'USAGE_COUNT')
			],
			['USER_ID', 'USAGE_PERIOD']
		);
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectException
	 * @throws SystemException
	 */
	public function getQueryCountForPeriod(LimitPeriod $period, int $userId): int
	{
		$periodCode = $this->getUsagePeriodCode($period, new DateTime());

		$result = QueryUsageTable::query()
			->setSelect(['CNT'])
			->registerRuntimeField('CNT', [
				'data_type' => 'integer',
				'expression' => ['SUM(USAGE_COUNT)']
			])
			->where('USER_ID', '=', $userId)
			->where('USAGE_PERIOD', '=', $periodCode)
			->fetch()
		;

		return (int)($result['CNT'] ?? 0);
	}

	/**
	 * @throws ArgumentException
	 */
	private function getUsagePeriodCode(LimitPeriod $period, DateTime $date): string
	{
		return match ($period) {
			LimitPeriod::Day => $date->format('Y-m-d'),
			LimitPeriod::Month => $date->format('Y-m'),
		};
	}
}