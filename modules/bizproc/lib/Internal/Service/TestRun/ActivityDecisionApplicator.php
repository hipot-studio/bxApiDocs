<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\BaseType;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;
use Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision;
use Bitrix\Bizproc\Public\Provider\TestRun\NodeSettingsProvider;
use Bitrix\Bizproc\Public\Service\TestRun\SavedRunStorage;
use Bitrix\Main\Localization\Loc;

final class ActivityDecisionApplicator
{
	public const REASON_SKIP = 'test_run_side_effect';
	public const REASON_PIN = 'test_run_pin';
	public const REASON_SUBSTITUTE = 'test_run_substitute';

	/**
	 * The record of a node the plan of a protected test run decided on. A skipped or pinned node is completed here
	 * and carries its status; a substituted node gets its test values and is left to the engine to execute.
	 * The block of what the node would have done is taken off the live node before it is completed, and off the
	 * test values for a substitution.
	 *
	 * @return array{
	 *     status: int|null,
	 *     decision: 'skipped'|'pinned'|'substituted',
	 *     reason: string,
	 *     reasonCode: string|null,
	 *     port: int|null,
	 *     intent: array|null,
	 * }|null
	 */
	public static function apply(
		\CBPActivity $activity,
		?ExecutionPayload $payload = null,
	): ?array
	{
		$decision = self::resolveDecision($activity);
		if ($decision !== null && $activity instanceof \CBPTaskNode && !self::isAllowedTaskDecision($decision))
		{
			throw new \InvalidArgumentException(Loc::getMessage('BIZPROC_TEST_RUN_UNSAFE_TASK_DECISION') ?? '');
		}

		if ($decision?->action === ActivityDecision::ACTION_SKIP)
		{
			$intent = (new SideEffectIntentBuilder())->build($activity);

			return self::record(
				$decision,
				'skipped',
				self::REASON_SKIP,
				$intent,
				$activity->completeWithoutExecution($payload ?? new ExecutionPayload(), [], $decision->outputTypes),
			);
		}

		if ($decision?->action === ActivityDecision::ACTION_PIN)
		{
			$intent = (new SideEffectIntentBuilder())->build($activity);
			$status = $activity->completeWithoutExecution(
				$payload ?? new ExecutionPayload(),
				self::internalizePinnedValues($decision->outputValues, $decision->outputTypes),
				$decision->outputTypes,
				$decision->portId,
			);

			return self::record($decision, 'pinned', self::REASON_PIN, $intent, $status, $activity->getOutputPortId());
		}

		if ($decision?->action === ActivityDecision::ACTION_SUBSTITUTE)
		{
			$activity->replacePropertiesForTest($decision->propertyOverlay);

			return self::record(
				$decision,
				'substituted',
				self::REASON_SUBSTITUTE,
				(new SideEffectIntentBuilder())->build($activity),
			);
		}

		return null;
	}

	public static function isSubstitution(\CBPActivity $activity): bool
	{
		return self::resolveDecision($activity)?->action === ActivityDecision::ACTION_SUBSTITUTE;
	}

	/**
	 * Keeps on the root what an executed node of a test run returned, for the pin form of its owner to start from
	 * ({@see self::saveCapturedOutputs()}). The values never reach the traces or the status of the run.
	 */
	public static function captureOutputs(\CBPActivity $activity): void
	{
		$context = $activity->getTestRunContext();
		if (
			$activity->parent === null
			|| $activity->executionResult !== \CBPActivityExecutionResult::Succeeded
			|| $context === null
			|| $context->isLegacy()
		)
		{
			return;
		}

		try
		{
			$properties = [];
			foreach ($activity->getRawPropertyNames() as $name)
			{
				$properties[$name] = $activity->getRawPropertyValue($name);
			}

			$runtime = \CBPRuntime::getRuntime();
			$returns = $runtime->getActivityReturnProperties([
				'Type' => $activity->getType(),
				'Properties' => $properties,
			]);
			$type = strtolower($activity->getType());
			$outputs = $activity->getTestRunOutputs();
			$outputs[(new ActivityPathResolver())->keyForActivity($activity)] = [
				'type' => $type,
				'schema' => self::outputsSchemaOf($type, $runtime->getActivityDescription($activity->getType())),
				'values' => array_filter(array_intersect_key($properties, $returns), self::isPlainValue(...)),
			];
			$activity->setTestRunOutputs($outputs);
		}
		catch (\Throwable)
		{
			// as in NodeDataCollector::captureOutputs(): what a run returned is a convenience, it never breaks the run
		}
	}

	/**
	 * Called on the final save of a completed instance, while its root still carries the captured outputs and its
	 * own test run session is the current one ({@see \CBPWorkflow::save()}).
	 */
	public static function saveCapturedOutputs(\CBPActivity $rootActivity): void
	{
		$context = $rootActivity->getTestRunContext();
		if ($context?->ownerId === null || $context->isLegacy() || !NodeSettingsProvider::isPinEnabled())
		{
			return;
		}

		try
		{
			$session = \CBPRuntime::getRuntime()->getDebugSessionService()?->findDebugSession();
			if (
				$session?->isTestRun() !== true
				|| $session->getWorkflowId() !== (string)$rootActivity->getWorkflowInstanceId()
				|| $session->getUserId() !== $context->ownerId
			)
			{
				return;
			}

			(new SavedRunStorage())->saveLastOutputs(
				$context->ownerId,
				(int)$session->getTemplateId(),
				(int)$session->getId(),
				$rootActivity->getTestRunOutputs(),
			);
		}
		catch (\Throwable)
		{
			// the instance is already saved as completed; the pin form just starts without these outputs
		}
	}

	/** The type is lowered: the runtime names the class of a node, the draft keeps the code it was added by. */
	public static function outputsSchemaOf(string $type, ?array $description): string
	{
		return (new SafetyPolicy())->settingsSchemaOf(strtolower($type), $description['SIDE_EFFECT'] ?? null);
	}

	/**
	 * A pinned chain of employees comes as a list, a step per element (C-USER-ITERATOR-PIN): the node gets it as
	 * the value of its type, so a reader walks the same steps as after a real run. The other values stay as given.
	 */
	private static function internalizePinnedValues(array $values, array $types): array
	{
		foreach ($values as $name => $value)
		{
			if (($types[$name]['Type'] ?? null) === FieldType::USER_ITERATOR)
			{
				$values[$name] = BaseType\UserIterator::internalizeValueSingle(
					new FieldType($types[$name], [], BaseType\UserIterator::class),
					'TestRun',
					$value,
				);
			}
		}

		return $values;
	}

	private static function isPlainValue(mixed $value): bool
	{
		if (!is_array($value))
		{
			return $value === null || is_scalar($value);
		}

		foreach ($value as $item)
		{
			if (!self::isPlainValue($item))
			{
				return false;
			}
		}

		return true;
	}

	private static function record(
		ActivityDecision $decision,
		string $outcome,
		string $reason,
		?array $intent,
		?int $status = null,
		?int $port = null,
	): array
	{
		return [
			'status' => $status,
			'decision' => $outcome,
			'reason' => $reason,
			'reasonCode' => DecisionReason::codeOf($decision->reason),
			'port' => $port,
			'intent' => $intent,
		];
	}

	/**
	 * A task is never skipped and runs for real only by the choice of the author in the node modes;
	 * its test values keep it with the owner of the run.
	 */
	private static function isAllowedTaskDecision(ActivityDecision $decision): bool
	{
		return match ($decision->action)
		{
			ActivityDecision::ACTION_SKIP => false,
			ActivityDecision::ACTION_EXECUTE => NodeModePolicy::isEnabled(),
			ActivityDecision::ACTION_SUBSTITUTE => (new SafetyPolicy())->isSafeTaskOverlay($decision->propertyOverlay),
			default => true,
		};
	}

	private static function resolveDecision(\CBPActivity $activity): ?ActivityDecision
	{
		if ($activity->parent === null)
		{
			return null;
		}

		$context = $activity->getTestRunContext();
		if ($context === null || $context->isLegacy())
		{
			return null;
		}

		$path = (new ActivityPathResolver())->resolve($activity);
		$decision = $context->findDecision($path);
		if (
			$decision !== null
			&& !in_array(
				$decision->action,
				[
					ActivityDecision::ACTION_EXECUTE,
					ActivityDecision::ACTION_SKIP,
					ActivityDecision::ACTION_SUBSTITUTE,
					ActivityDecision::ACTION_PIN,
				],
				true,
			)
		)
		{
			$decision = null;
		}

		return $decision ?? ActivityDecision::skip(
			$path,
			$context->isSupportedPlan() ? 'activity is absent from plan' : 'unsupported plan version',
		);
	}
}
