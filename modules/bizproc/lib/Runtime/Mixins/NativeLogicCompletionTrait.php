<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Runtime\Mixins;

use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;

trait NativeLogicCompletionTrait
{
	protected function executeNativeLogic(ExecutionPayload $payload)
	{
		$status = $this->execute($payload);
		if ($status === \CBPActivityExecutionStatus::Closed)
		{
			$this->onNativeLogicCompleted();
		}

		return $status;
	}

	protected function onNativeLogicCompleted(): void
	{
	}
}
