<?php

namespace Bitrix\BIConnector\Superset\Dashboard\EmbeddedFilter;

use Bitrix\BIConnector\Integration\Superset\Model\Dashboard;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Filter\AppliedFilters;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Channel;
use Bitrix\BIConnector\Internal\Operation\Builder\Dashboard\GetFilterValuesOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderAvailabilityCheck;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderQuotaClass;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderQuotaGuard;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderRestLimiter;
use Bitrix\BIConnector\Superset\Dashboard\ReportSlice;
use Bitrix\Main\Result;

/** Data masks accepted by the same embedded filter controls as on the ordinary report page. */
final class ReportSliceFilters
{
	private const LOOKUP_TIMEOUT_SECONDS = 60;

	private readonly \Closure $accessibleValues;
	private readonly BuilderQuotaGuard $quotaGuard;

	public function __construct(
		private readonly Dashboard $dashboard,
		private readonly int $userId,
		?\Closure $accessibleValues = null,
		?BuilderQuotaGuard $quotaGuard = null,
	)
	{
		$this->accessibleValues = $accessibleValues ?? $this->getAccessibleValues(...);
		$this->quotaGuard = $quotaGuard ?? new BuilderRestLimiter();
	}

	public function restore(array $slice): Result
	{
		$controls = ReportSlice::nativeControls($slice, $this->dashboard->getNativeFiltersConfig());
		if ($controls === null)
		{
			return self::unrestorable();
		}

		foreach ($slice['appliedFilters'] as $filter)
		{
			if ($controls[$filter['name']]['filterType'] !== CurrentUser::getFilterType())
			{
				return $this->restoreWithQuota($slice, $controls);
			}
		}

		return $this->restoreMasks($slice, $controls);
	}

	private function restoreWithQuota(array $slice, array $controls): Result
	{
		$quota = $this->quotaGuard->acquire(
			$this->userId,
			'biconnector.report-slice',
			BuilderQuotaClass::Read,
			new class implements BuilderAvailabilityCheck {
				public function check(int $userId): Result
				{
					// The dashboard page has already checked access independently of REST availability.
					return new Result();
				}
			},
		);
		if (!$quota->isSuccess())
		{
			return $quota;
		}

		try
		{
			return $this->restoreMasks($slice, $controls);
		}
		finally
		{
			$this->quotaGuard->release($quota);
		}
	}

	private function restoreMasks(array $slice, array $controls): Result
	{
		$period = [['name' => 'period', 'value' => $slice['period']]];
		$extra = (new AppliedFilters($this->userId))->convertToSupersetExtraFormData($period);
		$range = $extra[0]['extraFormData']['time_range'];
		$periodId = $controls['period']['id'];
		$masks = [$periodId => self::mask($periodId, ['time_range' => $range], $range)];
		$deadline = hrtime(true) + self::LOOKUP_TIMEOUT_SECONDS * 1_000_000_000;
		foreach ($slice['appliedFilters'] as $filter)
		{
			$name = $filter['name'];
			$values = $filter['value'];
			$control = $controls[$name];
			$id = $control['id'];
			if ($control['filterType'] === CurrentUser::getFilterType())
			{
				$selection = (new CurrentUser($this->dashboard, $id))->resolveSelection($values, $control);
				if ($selection === null)
				{
					return self::unrestorable();
				}
				$values = $selection['value'];
				$state = $selection['state'];
			}
			else
			{
				$remainingSeconds = (int)floor(($deadline - hrtime(true)) / 1_000_000_000);
				if ($remainingSeconds < 1)
				{
					return Refusal::error(FailureCode::Unavailable, 'Timed out checking the saved filter values.');
				}
				if (($this->accessibleValues)($name, $values, $period, $slice['urlParams'], $remainingSeconds) === null)
				{
					return self::unrestorable();
				}
				$state = $values;
			}
			$masks[$id] = self::mask($id, ['filters' => [['col' => $name, 'op' => 'IN', 'val' => $values]]], $state);
		}

		return (new Result())->setData($masks);
	}

	private static function unrestorable(): Result
	{
		return Refusal::error(FailureCode::InvalidArgument, 'Could not restore the saved report filters.');
	}

	private function getAccessibleValues(
		string $column,
		array $values,
		array $period,
		array $urlParams,
		int $streamTimeout,
	): ?array
	{
		$operation = new GetFilterValuesOperation(
			loadedMetadata: $this->dashboard->getSupersetDashboardData(),
			streamTimeout: $streamTimeout,
		);
		$page = $operation->execute(
			$this->dashboard->getId(),
			$column,
			null,
			count($values),
			[...$period, ['name' => $column, 'value' => $values]],
			$urlParams,
			new Actor($this->userId, Channel::Web),
		);
		if (!$page->isSuccess())
		{
			return null;
		}

		$allowed = $page->getData()['values_for_filter'];
		foreach ($values as $value)
		{
			if (!in_array($value, $allowed, true))
			{
				return null;
			}
		}

		return $values;
	}

	private static function mask(string $id, array $extraFormData, mixed $value): string
	{
		$mask = ['extraFormData' => $extraFormData, 'filterState' => ['value' => $value], 'id' => $id];
		return rawurlencode(self::rison($id) . ':' . self::rison($mask));
	}

	private static function rison(mixed $value): string
	{
		if (is_array($value))
		{
			if (array_is_list($value))
			{
				return '!(' . implode(',', array_map(self::rison(...), $value)) . ')';
			}
			$pairs = [];
			foreach ($value as $key => $item)
			{
				$pairs[] = self::rison($key) . ':' . self::rison($item);
			}
			return '(' . implode(',', $pairs) . ')';
		}

		if (is_float($value))
		{
			// Seventeen significant digits round-trip a double. Rison uses lowercase exponents without a plus sign.
			return str_replace('e+', 'e', sprintf('%.17h', $value));
		}

		return is_string($value) ? "'" . strtr($value, ["'" => "!'", '!' => '!!']) . "'" : (string)$value;
	}
}
