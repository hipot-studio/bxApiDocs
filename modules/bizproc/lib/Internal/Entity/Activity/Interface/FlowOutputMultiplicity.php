<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\Interface;

interface FlowOutputMultiplicity
{
	/** Number of admissions through the selected output of the completed execution. */
	public function getOutputMultiplicity(): int;
	/** @return list<\Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload> */
	public function getOutputFrames(): array;
}
