<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\OfficesOnboarding;

use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\PortalStage;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\PortalStageStorage;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\StageService;

class EnsureStarted
{
	private StageService $stageService;
	private PortalStageStorage $storage;

	public function __construct(?StageService $stageService = null, ?PortalStageStorage $storage = null)
	{
		$this->stageService = $stageService ?? new StageService();
		$this->storage = $storage ?? new PortalStageStorage();
	}

	public function execute(): void
	{
		if ($this->storage->read()->stage !== PortalStage::NONE)
		{
			return;
		}

		$this->stageService->startIfAdmitted();
	}
}
