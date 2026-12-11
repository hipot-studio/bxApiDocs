<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\ManualLaunch;

final readonly class LaunchPlan
{
	public function __construct(
		public string $requestedScenario,
		public string $effectiveScenario,
		public array $steps,
		public array $requiredPermissions,
		public array $reusableResults,
		public array $pendingStepIds,
		public array $settings,
		public bool $supported,
	)
	{
	}

	public function getApprovedStepIds(): array
	{
		return array_values(array_unique(array_map(static fn(string $step): int => $step::TYPE_ID, $this->steps)));
	}
}
