<?php

namespace Bitrix\Crm\Tour\Onboarding;

use Bitrix\Crm\Settings\Crm;
use Bitrix\Crm\Tour\Base;
use Bitrix\Crm\V2\Internal\Access\Duplicate\DuplicateSearchAccess;
use Bitrix\Crm\V2\Internal\Access\Duplicate\DuplicateSearchAvailability;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Throwable;

class DuplicateSearch extends Base
{
	protected const OPTION_NAME = 'duplicate-search-onboarding-aha';

	private const AHA_COHORT_END = '2026-11-01 00:00:00';
	private const SHOW_DEADLINE = '2026-12-31 23:59:59';
	private const EXPIRES_AT = '2027-01-01 00:00:00';
	private const LEGACY_ENTITY_TYPE_IDS = [1, 3, 4];

	private int $entityTypeId = 0;
	private ?array $state = null;
	private ?bool $enabled = null;
	private ?DateTime $userRegisteredAt = null;
	private bool $userDateRead = false;
	private ?int $portalCreatedTimestamp = null;
	private bool $portalDateRead = false;
	private ?DuplicateSearchAccess $access = null;

	public function setEntityTypeId(int $entityTypeId): self
	{
		$this->entityTypeId = $entityTypeId;
		$this->resetDecision();

		return $this;
	}

	public function isGoingToShow(): bool
	{
		if (!$this->isEnabled())
		{
			return false;
		}

		try
		{
			return !parent::isBuildComponentDisabled();
		}
		catch (Throwable)
		{
			return false;
		}
	}

	/** @return array{enabled: bool, ahaEligible: bool, ahaGroupKey: ?string, ahaSeen: bool, tourStarted: bool, ahaExpiresAt: int, serverNow: int} */
	public function buildConfig(): array
	{
		$enabled = $this->isEnabled();
		$ahaGroupKey = $this->getAhaGroupKey();
		$state = $this->readState();
		$enabled = $enabled && $state !== null;

		return [
			'enabled' => $enabled,
			'ahaEligible' => $enabled && $ahaGroupKey !== null && $this->isGoingToShow(),
			'ahaGroupKey' => $ahaGroupKey,
			'ahaSeen' => $state['ahaSeen'] ?? false,
			'tourStarted' => $state['tourStarted'] ?? false,
			'ahaExpiresAt' => $this->date(self::EXPIRES_AT)->getTimestamp() * 1000,
			'serverNow' => (new DateTime())->getTimestamp() * 1000,
		];
	}

	protected function canShow(): bool
	{
		if (!$this->isEnabled() || $this->entityTypeId <= 0)
		{
			return false;
		}

		$state = $this->readState();
		if ($state === null || $this->getAhaGroupKey() === null || $state['ahaSeen'])
		{
			return false;
		}

		$userId = $this->getCurrentUserId();
		if ($userId <= 0 || !$this->isUserInCohort($userId) || !$this->isPortalInCohort())
		{
			return false;
		}

		return $this->isAvailable($userId);
	}

	protected function isBuildComponentDisabled(): bool
	{
		return !$this->isGoingToShow();
	}

	protected function isUserSeenTour(): bool
	{
		return $this->readState()['ahaSeen'] ?? true;
	}

	protected function isNumberOfViewsExceeded(): bool
	{
		return $this->isUserSeenTour();
	}

	protected function getShowDeadline(): ?DateTime
	{
		return $this->date(self::SHOW_DEADLINE);
	}

	protected function getPortalMaxCreatedDate(): ?DateTime
	{
		return $this->date(self::AHA_COHORT_END);
	}

	protected function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	protected function getUserRegisterDate(int $userId): ?DateTime
	{
		$user = UserTable::query()
			->setSelect(['DATE_REGISTER'])
			->where('ID', $userId)
			->setLimit(1)
			->fetch()
		;

		$date = $user['DATE_REGISTER'] ?? null;

		return $date instanceof DateTime ? $date : null;
	}

	protected function getPortalCreatedTimestamp(): int
	{
		return Crm::getPortalCreatedTimestamp();
	}

	protected function isAvailable(int $userId): bool
	{
		if (in_array($this->entityTypeId, self::LEGACY_ENTITY_TYPE_IDS, true))
		{
			return false;
		}

		return $this->getAccess()->isAvailable($this->entityTypeId, $userId);
	}

	protected function isAhaEnabled(): bool
	{
		return (new DuplicateSearchAvailability())->isEnabled();
	}

	protected function readPersonalState(int $userId, string $ahaGroupKey): array
	{
		return (new DuplicateSearchState())->read($userId, $ahaGroupKey);
	}

	private function isEnabled(): bool
	{
		if ($this->enabled !== null)
		{
			return $this->enabled;
		}

		try
		{
			$userId = $this->getCurrentUserId();
			$this->enabled = $userId > 0
				&& $this->isAhaEnabled()
				&& !in_array($this->entityTypeId, self::LEGACY_ENTITY_TYPE_IDS, true)
				&& $this->isAvailable($userId)
			;
		}
		catch (Throwable)
		{
			$this->enabled = false;
		}

		return $this->enabled;
	}

	private function readState(): ?array
	{
		if ($this->state !== null)
		{
			return $this->state;
		}

		$userId = $this->getCurrentUserId();
		if ($userId <= 0)
		{
			return null;
		}

		try
		{
			$state = $this->readPersonalState($userId, $this->getAhaGroupKey() ?? '');
			if (!is_array($state) || !array_key_exists('ahaSeen', $state) || !array_key_exists('tourStarted', $state))
			{
				return null;
			}

			return $this->state = [
				'ahaSeen' => (bool)$state['ahaSeen'],
				'tourStarted' => (bool)$state['tourStarted'],
			];
		}
		catch (Throwable)
		{
			return null;
		}
	}

	private function isUserInCohort(int $userId): bool
	{
		try
		{
			if (!$this->userDateRead)
			{
				$this->userDateRead = true;
				$this->userRegisteredAt = $this->getUserRegisterDate($userId);
			}

			$date = $this->userRegisteredAt;
			return $date !== null && $date->getTimestamp() < $this->date(self::AHA_COHORT_END)->getTimestamp();
		}
		catch (Throwable)
		{
			return false;
		}
	}

	private function isPortalInCohort(): bool
	{
		try
		{
			if (!$this->portalDateRead)
			{
				$this->portalDateRead = true;
				$this->portalCreatedTimestamp = $this->getPortalCreatedTimestamp();
			}

			return $this->portalCreatedTimestamp > 0
				&& $this->portalCreatedTimestamp < $this->date(self::AHA_COHORT_END)->getTimestamp()
			;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	private function getAccess(): DuplicateSearchAccess
	{
		return $this->access ??= new DuplicateSearchAccess(new DuplicateSearchAvailability());
	}

	private function getAhaGroupKey(): ?string
	{
		return match (true)
		{
			$this->entityTypeId === \CCrmOwnerType::Deal => 'deal',
			$this->entityTypeId === \CCrmOwnerType::SmartInvoice => 'smartInvoice',
			$this->entityTypeId === \CCrmOwnerType::Quote => 'quote',
			\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId) => 'dynamic',
			default => null,
		};
	}

	private function date(string $date): DateTime
	{
		return new DateTime($date, 'Y-m-d H:i:s');
	}

	private function resetDecision(): void
	{
		$this->state = null;
		$this->enabled = null;
		$this->userRegisteredAt = null;
		$this->userDateRead = false;
		$this->portalCreatedTimestamp = null;
		$this->portalDateRead = false;
	}
}
