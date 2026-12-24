<?php

namespace Bitrix\StaffTrack\Internal\Integration\HumanResources\Service;

use Bitrix\HumanResources\Public\Service\Container as HrContainer;
use Bitrix\HumanResources\Public\Service\NodeSettingsService as HrNodeSettingsService;
use Bitrix\HumanResources\Type\NodeSettingsType;
use Bitrix\Main\Loader;

final class NodeSettingsService
{
	public function isAutoCheckInEnabled(int $userId): bool
	{
		$service = $this->getHrService();
		if ($service === null)
		{
			return false;
		}

		return $this->isOptionEnabled($service, $userId, NodeSettingsType::AutoCheckin);
	}

	public function isAutoCheckInEnabledInSettings(int $userId): bool
	{
		$service = $this->getHrService();
		if ($service === null)
		{
			return false;
		}

		return $this->isOptionEnabledInSettings($service, $userId, NodeSettingsType::AutoCheckin);
	}

	public function canChangeAutoCheckIn(int $userId): bool
	{
		$service = $this->getHrService();
		if ($service === null)
		{
			return false;
		}

		return $this->canChangeOption($service, $userId, NodeSettingsType::AutoCheckin);
	}

	public function enableAutoCheckIn(int $userId): void
	{
		$this->getHrService()?->setAutoCheckinForMyManagedDepartments($userId, true);
	}

	public function disableAutoCheckIn(int $userId): void
	{
		$this->getHrService()?->setAutoCheckinForMyManagedDepartments($userId, false);
	}

	/**
	 * The automatic start of the work day is on for the employee: one department he is a member of, in any role,
	 * has it on - the head of a department included.
	 */
	public function isDayAutoStartEnabled(int $userId): bool
	{
		$service = $this->getDayStartHrService();
		if ($service === null)
		{
			return false;
		}

		return $this->isOptionEnabled($service, $userId, NodeSettingsType::DayAutoStart);
	}

	/**
	 * The start of the work day only from an office is on for the employee, by the same rule as the automatic start.
	 */
	public function isOfficeOnlyStartEnabled(int $userId): bool
	{
		$service = $this->getDayStartHrService();
		if ($service === null)
		{
			return false;
		}

		return $this->isOptionEnabled($service, $userId, NodeSettingsType::OfficeOnlyDayStart);
	}

	/**
	 * The moment the automatic start was switched on for the employee: the earliest write of the setting on among
	 * the departments he is a member of. A head who writes the setting again moves the moment forward.
	 *
	 * @return int|null timestamp, null while the setting is off in every department of the employee
	 */
	public function getDayAutoStartEnabledSince(int $userId): ?int
	{
		$enabledSince = $this->getDayStartHrService()?->getBooleanSettingEnabledSinceForMyDepartments(
			$userId,
			NodeSettingsType::DayAutoStart,
		);

		return $enabledSince?->getTimestamp();
	}

	/**
	 * The state of the switch of the automatic start as the user sees it: a head sees it on only while every
	 * department he manages has it on, anybody else - as it works for him.
	 */
	public function isDayAutoStartEnabledInSettings(int $userId): bool
	{
		$service = $this->getDayStartHrService();
		if ($service === null)
		{
			return false;
		}

		return $this->isOptionEnabledInSettings($service, $userId, NodeSettingsType::DayAutoStart);
	}

	public function isOfficeOnlyStartEnabledInSettings(int $userId): bool
	{
		$service = $this->getDayStartHrService();
		if ($service === null)
		{
			return false;
		}

		return $this->isOptionEnabledInSettings($service, $userId, NodeSettingsType::OfficeOnlyDayStart);
	}

	/**
	 * Both settings of the start of the day are written into the departments the user heads or deputizes, so one
	 * answer covers both switches.
	 */
	public function canChangeDayStartSettings(int $userId): bool
	{
		$service = $this->getDayStartHrService();
		if ($service === null)
		{
			return false;
		}

		return $this->canChangeOption($service, $userId, NodeSettingsType::DayAutoStart);
	}

	public function enableDayAutoStart(int $userId): void
	{
		$this->getDayStartHrService()?->setDayAutoStartForMyManagedDepartments($userId, true);
	}

	public function disableDayAutoStart(int $userId): void
	{
		$this->getDayStartHrService()?->setDayAutoStartForMyManagedDepartments($userId, false);
	}

	public function enableOfficeOnlyStart(int $userId): void
	{
		$this->getDayStartHrService()?->setOfficeOnlyDayStartForMyManagedDepartments($userId, true);
	}

	public function disableOfficeOnlyStart(int $userId): void
	{
		$this->getDayStartHrService()?->setOfficeOnlyDayStartForMyManagedDepartments($userId, false);
	}

	private function isOptionEnabled(HrNodeSettingsService $service, int $userId, NodeSettingsType $type): bool
	{
		foreach ($this->loadMyDepartments($service, $userId, $type) as $bucket)
		{
			if (self::anyTrue($bucket))
			{
				return true;
			}
		}

		return false;
	}

	private function isOptionEnabledInSettings(HrNodeSettingsService $service, int $userId, NodeSettingsType $type): bool
	{
		$managed = $this->loadManagedDepartments($service, $userId, $type);
		if (!empty($managed))
		{
			return self::allTrue($managed);
		}

		foreach ($this->loadMyDepartments($service, $userId, $type) as $bucket)
		{
			if (self::anyTrue($bucket))
			{
				return true;
			}
		}

		return false;
	}

	private function canChangeOption(HrNodeSettingsService $service, int $userId, NodeSettingsType $type): bool
	{
		return !empty($this->loadManagedDepartments($service, $userId, $type));
	}

	private function loadManagedDepartments(HrNodeSettingsService $service, int $userId, NodeSettingsType $type): array
	{
		return match ($type)
		{
			NodeSettingsType::AutoCheckin => $service->getAutoCheckinSettingsForManagedDepartments($userId),
			NodeSettingsType::DayAutoStart => $service->getDayAutoStartSettingsForManagedDepartments($userId),
			NodeSettingsType::OfficeOnlyDayStart => $service->getOfficeOnlyDayStartSettingsForManagedDepartments(
				$userId,
			),
			default => [],
		};
	}

	private function loadMyDepartments(HrNodeSettingsService $service, int $userId, NodeSettingsType $type): array
	{
		return match ($type)
		{
			NodeSettingsType::AutoCheckin => $service->getAutoCheckinSettingsForMyDepartments($userId),
			NodeSettingsType::DayAutoStart => $service->getDayAutoStartSettingsForMyDepartments($userId),
			NodeSettingsType::OfficeOnlyDayStart => $service->getOfficeOnlyDayStartSettingsForMyDepartments($userId),
			default => [],
		};
	}

	private function getHrService(): ?HrNodeSettingsService
	{
		if (!Loader::includeModule('humanresources'))
		{
			return null;
		}

		return HrContainer::getNodeSettingsService();
	}

	/**
	 * The settings of the start of the day came to humanresources later than this module may be updated: the one
	 * before them is answered as a structure with both settings off, and nothing is written to it. The types of the
	 * settings came in the same version, so they are not reached on it either.
	 */
	private function getDayStartHrService(): ?HrNodeSettingsService
	{
		$service = $this->getHrService();
		if ($service === null)
		{
			return null;
		}

		// @phpstan-ignore function.alreadyNarrowedType (the humanresources of the portal may predate the method)
		return method_exists($service, 'getBooleanSettingEnabledSinceForMyDepartments') ? $service : null;
	}

	private static function anyTrue(array $values): bool
	{
		return in_array(true, $values, true);
	}

	private static function allTrue(array $values): bool
	{
		return !in_array(false, $values, true) && !in_array(null, $values, true);
	}
}
