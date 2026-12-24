<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\StaffTrack\Dictionary\DeliveriesOnboardingMark;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Onboarding\ZoneAppearance;
use Bitrix\StaffTrack\Provider\OptionProvider;

/**
 * What of the onboarding of the deliveries section the user is still to see. Setting up and the wizard are offered
 * only while the portal has no zone and the map works.
 */
class OnboardingProvider
{
	public const SHOWN_VALUE = 'Y';

	public function __construct(private readonly int $userId)
	{
	}

	public function get(bool $isMapAvailable): OnboardingState
	{
		if ($this->userId <= 0 || !$this->isAvailable())
		{
			return OnboardingState::none();
		}

		$intro = !$this->isMarkShown(DeliveriesOnboardingMark::INTRO);

		return new OnboardingState(
			$intro,
			$intro && $isMapAvailable && !$this->hasZones(),
			!$intro && $isMapAvailable && $this->isWizardPending() && !$this->hasZones(),
			!$this->isMarkShown(DeliveriesOnboardingMark::DISTRIBUTE_AHA),
			!$this->isMarkShown(DeliveriesOnboardingMark::ISSUE_AHA),
			!$this->isMarkShown(DeliveriesOnboardingMark::MARKS_AHA),
			printAha: !$this->isMarkShown(DeliveriesOnboardingMark::PRINT_AHA),
			basesAha: !$this->isMarkShown(DeliveriesOnboardingMark::BASES_AHA),
		);
	}

	protected function isAvailable(): bool
	{
		return (new DeliveriesAvailabilityProvider())->isAvailable($this->userId);
	}

	protected function hasZones(): bool
	{
		return (new ZoneRepository())->hasAny();
	}

	protected function readOption(Option $option): ?string
	{
		return OptionProvider::getInstance()->getOption($this->userId, $option)?->getValue();
	}

	protected function zoneAppearedAt(): int
	{
		return (new ZoneAppearance())->lastAt();
	}

	/**
	 * A wizard pending since before the last zone appeared is not opened, even once every zone is deleted.
	 */
	private function isWizardPending(): bool
	{
		$pendingAt = (int)$this->readOption(Option::DELIVERIES_ONBOARDING_WIZARD_PENDING_AT);

		return $pendingAt > 0
			&& !$this->isShown(Option::DELIVERIES_ONBOARDING_WIZARD_CLOSED)
			&& $pendingAt > $this->zoneAppearedAt();
	}

	private function isMarkShown(DeliveriesOnboardingMark $mark): bool
	{
		return $this->isShown($mark->toOption());
	}

	private function isShown(Option $option): bool
	{
		return $this->readOption($option) === self::SHOWN_VALUE;
	}
}
