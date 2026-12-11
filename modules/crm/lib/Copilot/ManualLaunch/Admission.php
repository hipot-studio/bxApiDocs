<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\ManualLaunch;

use Bitrix\Crm\Feature\BitrixGptPermissions;
use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Result;

final class Admission
{
	public function __construct(
		private readonly LaunchPlanBuilder $planBuilder = new LaunchPlanBuilder(),
		private readonly AccessGuard $accessGuard = new AccessGuard(),
		private readonly SnapshotCodec $snapshotCodec = new SnapshotCodec(),
	)
	{
	}

	public function inspect(StepContext $context, string $entryKind, ?int $scriptId, string $mode): Result
	{
		return $this->calculate($context, $entryKind, $scriptId, $mode, false);
	}

	public function admit(StepContext $context, string $entryKind, ?int $scriptId, string $mode): Result
	{
		return $this->calculate($context, $entryKind, $scriptId, $mode, true);
	}

	private function calculate(
		StepContext $context,
		string $entryKind,
		?int $scriptId,
		string $mode,
		bool $seal,
	): Result
	{
		$scenario = $context->getScenarioName();
		if (!$this->accessGuard->canRead($context))
		{
			return Availability::result($scenario, [Availability::READ_DENIED]);
		}
		$context = $this->planBuilder->normalizeContext($context)->withExtra('assessmentSettingsId', $scriptId);
		$plan = $this->planBuilder->build($context, $entryKind, $scriptId, $mode);
		$reasons = $this->accessGuard->reasons($context, $entryKind, $plan);
		$permissions = Container::getInstance()->getUserPermissions($context->getUserId())->bitrixGpt();
		$missing = [];
		foreach ($plan->requiredPermissions as $permission)
		{
			if (!$permissions->canRun($permission))
			{
				$missing[] = PermissionMap::describe($permission);
			}
		}
		if ($missing !== [])
		{
			$reasons[] = Availability::PERMISSIONS_REQUIRED;
		}
		$result = Availability::result($scenario, $reasons, $missing);
		$result->setData($result->getData() + ['plan' => $plan]);
		if ($seal && $result->isSuccess() && Feature::isEnabled(BitrixGptPermissions::class))
		{
			$snapshot = LaunchSnapshot::create($context, $entryKind, $scriptId, $mode, $plan);
			$result->setData($result->getData() + [
				'snapshot' => $this->snapshotCodec->seal($snapshot),
			]);
		}

		return $result;
	}
}
