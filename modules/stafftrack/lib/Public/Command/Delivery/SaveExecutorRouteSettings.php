<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RouteSettingsProvider;

final class SaveExecutorRouteSettings
{
	/**
	 * @param array<mixed> $executors Each item has driverId and the overrides for that executor.
	 */
	public function execute(int $serviceMinutes, int $reserve, string $mode, array $executors, string $version): Result
	{
		if (!DistributionSettingsRepository::isServiceMinutes($serviceMinutes))
		{
			return $this->invalid('serviceMinutes');
		}
		if (!DistributionSettingsRepository::isReserve($reserve))
		{
			return $this->invalid('reserve');
		}
		if (!DistributionSettingsRepository::isMode($mode))
		{
			return $this->invalid('mode');
		}

		$allowed = array_flip((new RouteSettingsProvider())->executorIds());
		$changes = [];
		foreach ($executors as $entry)
		{
			if (!is_array($entry) || !is_int($entry['driverId'] ?? null) || !isset($allowed[$entry['driverId']]))
			{
				return $this->invalid('executors');
			}

			$id = $entry['driverId'];
			$override = [];
			$personalMode = $entry['mode'] ?? null;
			if ($personalMode !== null)
			{
				if (!DistributionSettingsRepository::isMode($personalMode))
				{
					return $this->invalid('mode', $id);
				}
				$override['mode'] = $personalMode;
			}
			$personalMinutes = $entry['serviceMinutes'] ?? null;
			if ($personalMinutes !== null)
			{
				if (!is_int($personalMinutes) || !DistributionSettingsRepository::isServiceMinutes($personalMinutes))
				{
					return $this->invalid('serviceMinutes', $id);
				}
				$override['serviceMinutes'] = $personalMinutes;
			}

			$changes[$id] = $override;
		}

		if (!(new DistributionSettingsRepository())->saveExecutorSettings($serviceMinutes, $reserve, $mode, $changes, $version))
		{
			return (new Result())->addError(new Error('Route settings have changed', DeliveryErrorCode::ROUTE_SETTINGS_CHANGED));
		}

		return new Result();
	}

	private function invalid(string $field, ?int $driverId = null): Result
	{
		return (new Result())->addError(
			new Error('Invalid route settings', DeliveryErrorCode::FIELD_INVALID, [
				'field' => $field,
				'driverId' => $driverId,
			]),
		);
	}
}
