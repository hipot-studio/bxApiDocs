<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\ManualLaunch;

use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Main\UuidGenerator;

final readonly class LaunchSnapshot
{
	public const CONTRACT = 'crm-ai-manual-snapshot-v1';
	public const VERSION = 1;

	private function __construct(private array $data)
	{
	}

	public static function create(
		StepContext $context,
		string $entryKind,
		?int $scriptId,
		string $mode,
		LaunchPlan $plan,
	): self
	{
		$source = AccessGuard::sourceOwner($context);
		$target = $context->getManualTarget();
		$targetTypeId = $target?->getEntityTypeId() ?? $source?->getEntityTypeId();
		$targetId = $target?->getEntityId() ?? $source?->getEntityId();

		return new self([
			'contract' => self::CONTRACT,
			'version' => self::VERSION,
			'runId' => UuidGenerator::generateV4(),
			'origin' => 'manual',
			'initiatorId' => $context->getUserId(),
			'activityId' => AccessGuard::originalActivityId($context),
			'anchorId' => $context->getActivityId(),
			'provider' => $context->getActivityProvider(),
			'sourceOwner' => [$source?->getEntityTypeId(), $source?->getEntityId()],
			'target' => $target === null ? null : [$target->getEntityTypeId(), $target->getEntityId()],
			'targetOwner' => [
				(int)$context->getExtra('targetOwnerTypeId', $targetTypeId),
				(int)$context->getExtra('targetOwnerId', $targetId),
			],
			'requestedScenario' => $plan->requestedScenario,
			'effectiveScenario' => $plan->effectiveScenario,
			'entryKind' => $entryKind,
			'scriptSelectionMode' => $scriptId === null ? 'auto' : 'explicit',
			'scriptId' => $scriptId,
			'mode' => $mode,
			'approvedSteps' => $plan->getApprovedStepIds(),
			'reusableResults' => $plan->reusableResults,
			'settings' => $plan->settings,
			'admittedAt' => time(),
		]);
	}

	public static function fromArray(array $data): ?self
	{
		$keys = [
			'contract', 'version', 'runId', 'origin', 'initiatorId', 'activityId', 'anchorId', 'provider',
			'sourceOwner', 'target', 'targetOwner', 'requestedScenario', 'effectiveScenario', 'entryKind',
			'scriptSelectionMode', 'scriptId', 'mode', 'approvedSteps', 'reusableResults', 'settings', 'admittedAt',
		];
		if (array_diff($keys, array_keys($data)) !== [] || array_diff(array_keys($data), $keys) !== [])
		{
			return null;
		}
		if (
			$data['contract'] !== self::CONTRACT || $data['version'] !== self::VERSION || $data['origin'] !== 'manual'
			|| !is_string($data['runId'])
			|| preg_match(
				'/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',
				$data['runId'],
			) !== 1
			|| !in_array($data['entryKind'], [AccessGuard::ENTRY_TIMELINE, AccessGuard::ENTRY_ASSESSMENT], true)
			|| !in_array($data['mode'], ['launch', 'reassess'], true)
			|| !in_array($data['scriptSelectionMode'], ['auto', 'explicit'], true)
			|| !is_string($data['provider']) || $data['provider'] === ''
			|| !is_string($data['requestedScenario']) || $data['requestedScenario'] === ''
			|| !is_string($data['effectiveScenario']) || $data['effectiveScenario'] === ''
		)
		{
			return null;
		}
		foreach (['initiatorId', 'activityId', 'anchorId', 'admittedAt'] as $key)
		{
			if (!is_int($data[$key]) || $data[$key] <= 0)
			{
				return null;
			}
		}
		foreach (['sourceOwner', 'targetOwner'] as $key)
		{
			if (!self::isIdentifier($data[$key]))
			{
				return null;
			}
		}
		if ($data['target'] !== null && !self::isIdentifier($data['target']))
		{
			return null;
		}
		if (
			($data['scriptSelectionMode'] === 'auto' && $data['scriptId'] !== null)
			|| ($data['scriptSelectionMode'] === 'explicit' && (!is_int($data['scriptId']) || $data['scriptId'] <= 0))
			|| !is_array($data['approvedSteps']) || !array_is_list($data['approvedSteps'])
			|| $data['approvedSteps'] === [] || !is_array($data['reusableResults']) || !is_array($data['settings'])
		)
		{
			return null;
		}
		foreach ($data['approvedSteps'] as $step)
		{
			if (!is_int($step) || PermissionMap::operationForType($step) === null)
			{
				return null;
			}
		}
		if (count(array_unique($data['approvedSteps'])) !== count($data['approvedSteps']))
		{
			return null;
		}
		foreach ($data['reusableResults'] as $step => $reusable)
		{
			if (
				!in_array($step, $data['approvedSteps'], true) || !is_array($reusable)
				|| array_keys($reusable) !== ['jobId', 'fingerprint']
				|| !is_int($reusable['jobId']) || $reusable['jobId'] <= 0
				|| !is_string($reusable['fingerprint'])
				|| preg_match('/^[a-f0-9]{64}$/D', $reusable['fingerprint']) !== 1
			)
			{
				return null;
			}
		}
		$settings = $data['settings'];
		if (!isset($settings['permissions']) || !is_array($settings['permissions']))
		{
			return null;
		}
		foreach (PermissionMap::ORDER as $permission)
		{
			if (!isset($settings['permissions'][$permission]) || !is_bool($settings['permissions'][$permission]))
			{
				return null;
			}
		}
		foreach (['fillFieldsEntityAllowed', 'audioEngineConfigured', 'callScoringV2', 'scenarioEnabled'] as $key)
		{
			if (!isset($settings[$key]) || !is_bool($settings[$key]))
			{
				return null;
			}
		}

		return new self($data);
	}

	public function toArray(): array
	{
		return $this->data;
	}

	private static function isIdentifier(mixed $value): bool
	{
		return is_array($value) && array_is_list($value) && count($value) === 2
			&& is_int($value[0]) && $value[0] > 0 && is_int($value[1]) && $value[1] > 0
		;
	}
}
