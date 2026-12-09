<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\ProcessControl;

/**
 * Whether the publisher of a handler may watch the sources of one subscription.
 */
final readonly class ProcessControlAccessDecision
{
	/**
	 * @param ?string $refusal a refusal code of the whole subscription
	 * @param list<int> $deniedSourceTemplateIds sources of the scope «list» the publisher may not edit
	 */
	public function __construct(
		public int $handlerTemplateId,
		public string $triggerName,
		public ?int $publisherId,
		public ?string $refusal,
		public array $deniedSourceTemplateIds = [],
	)
	{
	}

	public function isAllowedFor(int $sourceTemplateId): bool
	{
		return $this->refusal === null && !in_array($sourceTemplateId, $this->deniedSourceTemplateIds, true);
	}
}
