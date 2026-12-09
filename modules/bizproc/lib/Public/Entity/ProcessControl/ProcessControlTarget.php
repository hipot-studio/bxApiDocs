<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\ProcessControl;

/**
 * Address of one subscribed node: the handler template and the name of the trigger node in it.
 */
final readonly class ProcessControlTarget
{
	public function __construct(
		public int $handlerTemplateId,
		public string $triggerName,
	)
	{
	}
}
