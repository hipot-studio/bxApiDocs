<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\OfficesOnboarding;

use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\PortalStage;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\PortalStageStorage;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesOnboardingProvider;
use Bitrix\StaffTrack\Service\OptionService;

class MarkOfficesVisited
{
	private OptionService $optionService;
	private OptionProvider $optionProvider;
	private PortalStageStorage $storage;

	public function __construct(
		?OptionService $optionService = null,
		?OptionProvider $optionProvider = null,
		?PortalStageStorage $storage = null,
	)
	{
		$this->optionService = $optionService ?? OptionService::getInstance();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
		$this->storage = $storage ?? new PortalStageStorage();
	}

	public function execute(int $userId): void
	{
		if ($userId <= 0 || $this->storage->read()->stage !== PortalStage::STAGE2)
		{
			return;
		}

		$this->optionService->insertIfAbsent(
			$userId,
			Option::OFFICES_ONBOARDING_OFFICES_VISITED,
			OfficesOnboardingProvider::SHOWN_VALUE,
		);
		$this->optionProvider->invalidateCache($userId);
	}
}
