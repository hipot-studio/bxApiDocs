<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Postprocess;

final class ChatChartData
{
	public static function omitUnstableRows(array $result): array
	{
		foreach ($result['charts'] ?? [] as $index => $chart)
		{
			if (($chart['slice_stable'] ?? null) !== false)
			{
				continue;
			}

			// Descriptions include categories and numeric ranges sampled from the page.
			unset($chart['data'], $chart['column_descriptions']);
			foreach ($chart['stats'] ?? [] as $column => $stats)
			{
				if (is_array($stats))
				{
					unset($chart['stats'][$column]['slice']);
					if ($chart['stats'][$column] === [])
					{
						unset($chart['stats'][$column]);
					}
				}
			}
			if (($chart['stats'] ?? null) === [])
			{
				unset($chart['stats']);
			}

			$result['charts'][$index] = $chart;
		}

		return $result;
	}
}
