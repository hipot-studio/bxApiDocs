<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Selection;

use Bitrix\Tasks\Control\Group\StageBoardContext;

final class StageSelectionResolverRegistry
{
	private StageSelectionResolver $projectPersonalResolver;
	private StageSelectionResolver $scrumResolver;

	public function __construct(
		?StageSelectionResolver $projectPersonalResolver = null,
		?StageSelectionResolver $scrumResolver = null,
	)
	{
		$this->projectPersonalResolver = $projectPersonalResolver ?? new ProjectPersonalStageSelectionResolver();
		$this->scrumResolver = $scrumResolver ?? new ScrumStageSelectionResolver();
	}

	public function get(string $boardMode): ?StageSelectionResolver
	{
		return match ($boardMode)
		{
			StageBoardContext::MODE_GROUP,
			StageBoardContext::MODE_PERSONAL => $this->projectPersonalResolver,
			StageBoardContext::MODE_SPRINT => $this->scrumResolver,
			default => null,
		};
	}
}
