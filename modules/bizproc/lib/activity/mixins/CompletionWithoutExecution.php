<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Activity\Mixins;

use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;

trait CompletionWithoutExecution
{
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

	protected function writeOutputProperty(string $name, mixed $value): void
	{
		$this->arProperties[$name] = $value;
	}
}
