<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Activity\Mixins;

use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;

trait CompletionWithoutExecution
{
	/** @var array<string, true> properties set by a test run, which must not fall back to the values of the template */
	private array $propertiesWithoutTemplateValue = [];

	/**
	 * Completes this pass without invoking the activity logic and continues its child flow.
	 */
	public function completeWithoutExecution(
		ExecutionPayload $payload,
		array $outputValues = [],
		array $outputTypes = [],
		?int $portId = null,
	): int
	{
		$this->clearNodeErrorMessage();
		$this->outputPortId = $portId ?? 0;
		$this->childFlowInputPort = $payload->getInputPort();

		foreach ($outputTypes as $name => $type)
		{
			$this->writeOutputProperty($name, null);
			$this->propertiesWithoutTemplateValue[$name] = true;
			$this->arPropertiesTypes[$name] = $type;
		}
		foreach ($outputValues as $name => $value)
		{
			$this->writeOutputProperty($name, $value);
		}

		return $this->startChildFlowOnce()
			? \CBPActivityExecutionStatus::Executing
			: \CBPActivityExecutionStatus::Closed;
	}

	/**
	 * Replaces the properties by the test values of the author; an empty value stays empty.
	 */
	public function replacePropertiesForTest(array $properties): void
	{
		foreach ($properties as $name => $value)
		{
			$this->arProperties[$name] = $value;
			$this->propertiesWithoutTemplateValue[$name] = true;
		}
	}

	protected function hasNoTemplateValue(string $name): bool
	{
		return isset($this->propertiesWithoutTemplateValue[$name]);
	}

	protected function writeOutputProperty(string $name, mixed $value): void
	{
		$this->arProperties[$name] = $value;
	}
}
