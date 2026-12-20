<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\SummaryCollection;

final class MonthlyMetricData
{
	private const CODES = [
		'crm.closed_deals' => ['crm.closed_deals.best_month', 'crm.closed_deals.best_month_total'],
		'tasks.completed_tasks' => ['tasks.most_productive_month', 'tasks.most_productive_month_completed_tasks'],
		'im.sent_messages' => ['im.most_active_month', 'im.most_active_month_messages'],
		'ai.chat_requests_total' => ['ai.chat_requests_peak_month', 'ai.chat_requests_peak_month_total'],
	];

	public static function get(string $metric, SummaryCollection $summaries): array
	{
		if (!isset(self::CODES[$metric]))
		{
			return [null, null];
		}
		[$monthCode, $countCode] = self::CODES[$metric];
		$month = $summaries->getById($monthCode)?->getTotal();
		$count = $summaries->getById($countCode)?->getTotal();
		$total = $summaries->getById($metric)?->getTotal();
		if ($month === null || $month < 1 || $month > 12
			|| $count === null || $count < 0 || $total === null || $count > $total)
		{
			return [null, null];
		}

		return [$month, $count];
	}
}
