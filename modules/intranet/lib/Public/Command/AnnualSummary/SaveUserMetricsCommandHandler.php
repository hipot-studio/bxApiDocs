<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\Summary;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryRepository;
use Bitrix\Intranet\Internal\Service\AnnualSummary\MetricCatalog;
use Bitrix\Intranet\Public\Service\AnnualSummary\AdminAccess;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Entity\EntityCollection;
use Bitrix\Main\ObjectNotFoundException;

final class SaveUserMetricsCommandHandler
{
	public function __invoke(SaveUserMetricsCommand $command): void
	{
		(new AdminAccess())->assertAllowed();
		if ($command->userId <= 0 || $command->userId > MetricCatalog::MAX_TOTAL)
		{
			throw new ArgumentException('User ID must be a positive int32.', 'userId');
		}
		if ((new UserRepository())->getUserById($command->userId) === null)
		{
			throw new ObjectNotFoundException('User is unavailable.');
		}

		$definitions = array_column((new MetricCatalog())->getEditorFields(), null, 'code');
		$summaries = [];
		foreach ($command->values as $code => $value)
		{
			if (!isset($definitions[$code]))
			{
				throw new ArgumentException('Unknown metric code.', 'values');
			}
			if ($value === null || $value === '')
			{
				continue;
			}

			$definition = $definitions[$code];
			$total = $this->parseTotal($value, $definition['min'], $definition['max']);
			$summaries[] = new Summary($command->userId, $code, $total);
		}

		if ($summaries !== [])
		{
			(new AnnualSummaryRepository())->saveCollection(new EntityCollection(...$summaries));
		}
	}

	private function parseTotal(mixed $value, int $minimum, int $maximum): int
	{
		if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			throw new ArgumentException('Metric value must be a decimal integer string.', 'values');
		}

		$normalized = ltrim($value, '0');
		$upperBound = (string)$maximum;
		if (
			strlen($normalized) > strlen($upperBound)
			|| (strlen($normalized) === strlen($upperBound) && strcmp($normalized, $upperBound) > 0)
		)
		{
			throw new ArgumentException('Metric value is out of range.', 'values');
		}

		$total = (int)$normalized;
		if ($total < $minimum)
		{
			throw new ArgumentException('Metric value is out of range.', 'values');
		}

		return $total;
	}
}
