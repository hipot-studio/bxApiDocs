<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\ProcessControl;

/**
 * One process control trigger node of a handler template subscribed to a kind of event.
 */
final readonly class ProcessControlSubscription
{
	/**
	 * @param list<int> $sourceTemplateIds the watched templates, empty for the scope «any template»
	 * @param array|null $properties the properties of the published node (APPLY_RULES['Properties']) for the
	 *     prefilter of the event, null when unknown
	 */
	public function __construct(
		public int $handlerTemplateId,
		public string $triggerType,
		public string $triggerName,
		public ProcessControlEventKind $kind,
		public bool $isAnyScope,
		public array $sourceTemplateIds,
		public ?array $properties = null,
	)
	{
	}
}
