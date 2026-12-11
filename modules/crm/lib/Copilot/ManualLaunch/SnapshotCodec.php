<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\ManualLaunch;

use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Crm\Copilot\Pipeline\StepResultResolver;
use Bitrix\Crm\Integration\AI\JobRepository;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;

final class SnapshotCodec
{
	private const SALT = 'crm.ai.manual-launch.v1';
	private const MAX_ENVELOPE_LENGTH = 32768;

	public function __construct(private readonly Signer $signer = new Signer())
	{
	}

	public function seal(LaunchSnapshot $snapshot): string
	{
		return $this->signer->sign(Json::encode($snapshot->toArray()), self::SALT);
	}

	public function restore(string $envelope): Result
	{
		if ($envelope === '' || strlen($envelope) > self::MAX_ENVELOPE_LENGTH)
		{
			return Availability::result('', [Availability::UNSUPPORTED]);
		}
		try
		{
			$data = Json::decode($this->signer->unsign($envelope, self::SALT));
		}
		catch (BadSignatureException | ArgumentException)
		{
			return Availability::result('', [Availability::UNSUPPORTED]);
		}
		$snapshot = is_array($data) ? LaunchSnapshot::fromArray($data) : null;
		if ($snapshot === null)
		{
			return Availability::result('', [Availability::UNSUPPORTED]);
		}
		$result = new Result();
		$result->setData(['snapshot' => $snapshot]);

		return $result;
	}

	public function validateForStep(
		string $envelope,
		StepContext $context,
		string $operationClass,
		bool $beforeFirstDispatch = false,
	): Result
	{
		$result = $this->restore($envelope);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$snapshot = $result->getData()['snapshot'];
		$data = $snapshot->toArray();
		$context = (new LaunchPlanBuilder())->normalizeContext($context);
		$source = AccessGuard::sourceOwner($context);
		$target = $context->getManualTarget();
		$targetTypeId = $target?->getEntityTypeId() ?? $source?->getEntityTypeId();
		$targetId = $target?->getEntityId() ?? $source?->getEntityId();
		$scriptId = $context->getExtra('assessmentSettingsId');
		if (
			PermissionMap::forOperation($operationClass) === null
			|| !in_array($operationClass::TYPE_ID, $data['approvedSteps'], true)
			|| $context->getUserId() !== $data['initiatorId']
			|| AccessGuard::originalActivityId($context) !== $data['activityId']
			|| $context->getActivityId() !== $data['anchorId']
			|| $context->getActivityProvider() !== $data['provider']
			|| !in_array($context->getScenarioName(), [$data['requestedScenario'], $data['effectiveScenario']], true)
			|| [$source?->getEntityTypeId(), $source?->getEntityId()] !== $data['sourceOwner']
			|| ($target === null ? null : [$target->getEntityTypeId(), $target->getEntityId()]) !== $data['target']
			|| [
				(int)$context->getExtra('targetOwnerTypeId', $targetTypeId),
				(int)$context->getExtra('targetOwnerId', $targetId),
			] !== $data['targetOwner']
			|| ($data['scriptSelectionMode'] === 'explicit' && (int)$scriptId !== $data['scriptId'])
		)
		{
			return Availability::result($context->getScenarioName(), [Availability::UNSUPPORTED]);
		}
		if ($beforeFirstDispatch && !$this->reusableResultsMatch($context, $data['reusableResults']))
		{
			return Availability::result($context->getScenarioName(), [Availability::RESULT_CHANGED]);
		}

		return $result;
	}

	private function reusableResultsMatch(StepContext $context, array $reusableResults): bool
	{
		JobRepository::getInstance()->cleanRuntimeCache();
		$resolver = new StepResultResolver();
		foreach ($reusableResults as $typeId => $expected)
		{
			$operation = PermissionMap::operationForType($typeId);
			if ($operation === null)
			{
				return false;
			}
			$result = $resolver->resolve($operation, $context);
			if (
				$result === null || $result->isPending() || !$result->isSuccess()
				|| $result->getJobId() !== $expected['jobId']
				|| $operation::shouldRelaunch($result, $context)
				|| !$operation::canProceedToNextStep($result, $context)
				|| !hash_equals($expected['fingerprint'], LaunchPlanBuilder::fingerprint($result))
			)
			{
				return false;
			}
		}

		return true;
	}
}
