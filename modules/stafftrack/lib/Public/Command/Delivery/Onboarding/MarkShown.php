<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Onboarding;

use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\DeliveriesOnboardingMark;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\OnboardingProvider;
use Bitrix\StaffTrack\Service\OptionService;

/**
 * Marks an element of the onboarding of the deliveries section as shown to the user. The client repeats a mark
 * it has no answer for, so a mark that is already there is a success too, answered with `marked: false`.
 */
class MarkShown
{
	private readonly OptionService $optionService;
	private readonly OptionProvider $optionProvider;

	public function __construct(
		private readonly int $userId,
		?OptionService $optionService = null,
		?OptionProvider $optionProvider = null,
	)
	{
		$this->optionService = $optionService ?? OptionService::getInstance();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
	}

	/**
	 * The banner shown while the portal has no zone makes the wizard pending from that moment: it opens on the
	 * next entry, unless a zone appears first.
	 *
	 * @return Result data `marked` — whether the mark has been written by this call
	 */
	public function execute(DeliveriesOnboardingMark $mark): Result
	{
		if ($this->userId <= 0)
		{
			return (new Result())->setData(['marked' => false]);
		}

		$marked = $this->optionService->insertIfAbsent(
			$this->userId,
			$mark->toOption(),
			OnboardingProvider::SHOWN_VALUE,
		);

		if ($marked && $mark === DeliveriesOnboardingMark::INTRO && !$this->hasZones())
		{
			$this->optionService->insertIfAbsent(
				$this->userId,
				Option::DELIVERIES_ONBOARDING_WIZARD_PENDING_AT,
				(string)$this->now(),
			);
		}

		$this->optionProvider->invalidateCache($this->userId);

		return (new Result())->setData(['marked' => $marked]);
	}

	protected function hasZones(): bool
	{
		return (new ZoneRepository())->hasAny();
	}

	protected function now(): int
	{
		return time();
	}
}
