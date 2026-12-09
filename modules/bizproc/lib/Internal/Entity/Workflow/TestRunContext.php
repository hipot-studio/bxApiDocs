<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Workflow;

/**
 * The mark of a test run of a template: the trigger node the developer started the run from and the outputs
 * filled in by hand instead of the event that never happened.
 *
 * It reaches the instance as an argument of the start of its own ({@see \CBPDocument::startWorkflow()},
 * {@see \CBPRuntime::createWorkflow()}) and never as a key of the workflow parameters: the parameters are
 * data of the instance - they come from a REST call and from the parameters the template declares - and data
 * must not turn an ordinary run into a test one.
 *
 * The context lives on the root activity ({@see \CBPActivity::getTestRunContext()}), so it is serialized
 * with the instance and comes back with it after a pause.
 */
final class TestRunContext
{
	public const PLAN_VERSION = 1;
	public readonly array $decisions;

	/**
	 * @param string $startNodeName Name of the trigger node the run was started from.
	 * @param array $values Outputs to publish for that node, keyed by the name of the output.
	 * @param array $types Field type descriptions of those outputs, keyed the same way.
	 */
	public function __construct(
		public readonly string $startNodeName,
		public readonly array $values = [],
		public readonly array $types = [],
		public readonly ?int $planVersion = null,
		public readonly ?int $ownerId = null,
		array $decisions = [],
	)
	{
		$this->decisions = array_map(
			static fn(mixed $decision): mixed => $decision instanceof
				\Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision
					? $decision->toArray()
					: $decision,
			$decisions,
		);
	}

	/**
	 * A copy with the given outputs put over the ones of this context; the start node, the types, the plan, the
	 * owner and the decisions stay as they are.
	 */
	public function withValues(array $values): self
	{
		return new self(
			$this->startNodeName,
			array_merge($this->values, $values),
			$this->types,
			$this->planVersion,
			$this->ownerId,
			$this->decisions,
		);
	}

	public function isStartNode(\CBPActivity $activity): bool
	{
		return $activity->getName() === $this->startNodeName;
	}

	public function isLegacy(): bool
	{
		return !isset($this->planVersion);
	}

	public function isSupportedPlan(): bool
	{
		return isset($this->planVersion) && $this->planVersion === self::PLAN_VERSION;
	}

	public function findDecision(array $path): ?\Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision
	{
		if (!$this->isSupportedPlan())
		{
			return null;
		}

		$decision = $this->decisions[
			\Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision::key($path)
		] ?? null;

		if ($decision instanceof \Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision)
		{
			return $decision;
		}

		return is_array($decision)
			? \Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision::fromArray($decision)
			: null;
	}
}
