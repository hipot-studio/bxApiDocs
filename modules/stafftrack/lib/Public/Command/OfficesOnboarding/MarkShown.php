<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\OfficesOnboarding;

use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\OfficesOnboardingMark;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesOnboardingProvider;
use Bitrix\StaffTrack\Service\OptionService;

class MarkShown
{
	private OptionService $optionService;
	private OptionProvider $optionProvider;

	public function __construct(?OptionService $optionService = null, ?OptionProvider $optionProvider = null)
	{
		$this->optionService = $optionService ?? OptionService::getInstance();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
	}

	public function execute(int $userId, OfficesOnboardingMark $mark): Result
	{
		if ($userId <= 0)
		{
			return (new Result())->setData(['marked' => false]);
		}

		$marked = $this->optionService->insertIfAbsent(
			$userId,
			$mark->toOption(),
			OfficesOnboardingProvider::SHOWN_VALUE,
		);
		$this->optionProvider->invalidateCache($userId);

		return (new Result())->setData(['marked' => $marked]);
	}
}
