<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Onboarding;

use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\OnboardingProvider;
use Bitrix\StaffTrack\Service\OptionService;

/**
 * Closes the onboarding wizard of the deliveries section for the user for good. The client repeats a close that
 * failed, so a repeat is a success as well.
 */
class CloseWizard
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
	 * @return Result data `closed` — false only for a user who is not logged in
	 */
	public function execute(): Result
	{
		if ($this->userId <= 0)
		{
			return (new Result())->setData(['closed' => false]);
		}

		$this->optionService->insertIfAbsent(
			$this->userId,
			Option::DELIVERIES_ONBOARDING_WIZARD_CLOSED,
			OnboardingProvider::SHOWN_VALUE,
		);
		$this->optionProvider->invalidateCache($this->userId);

		return (new Result())->setData(['closed' => true]);
	}
}
