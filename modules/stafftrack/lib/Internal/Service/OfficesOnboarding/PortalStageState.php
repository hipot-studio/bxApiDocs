<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

final readonly class PortalStageState
{
	/**
	 * @param int[] $stage1Recipients
	 */
	public function __construct(
		public PortalStage $stage,
		public int $stage1At,
		public int $stage2At,
		public array $stage1Recipients,
		public int $firstOfficeAt,
		public int $transitionDueAt,
	)
	{
	}
}
