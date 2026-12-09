<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

use Bitrix\Main\Type\DateTime;

/**
 * A published scanner node as its source sees it in a pass: the handler template and the name of the node, the
 * own conditions, the moment its idle time is counted from and the source templates whose runs it watches.
 */
final class RunScanSubscription
{
	/** @var list<int> */
	public readonly array $sourceTemplateIds;

	public readonly DateTime $countedFrom;

	/**
	 * @param array<int|string> $sourceTemplateIds the templates resolved by the scanner: the scope "any template"
	 * is already the list of the active ones, the templates the access was denied for are already removed
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $handlerTemplateId,
		public readonly string $triggerName,
		public readonly string $triggerType,
		public readonly RunScanConditions $conditions,
		array $sourceTemplateIds,
		DateTime $countedFrom,
	)
	{
		$this->sourceTemplateIds = array_values(array_unique(array_map('intval', $sourceTemplateIds)));
		$this->countedFrom = clone $countedFrom;
	}

	/**
	 * @param array<int|string> $sourceTemplateIds
	 */
	public function withSourceTemplateIds(array $sourceTemplateIds): self
	{
		return new self(
			$this->id,
			$this->handlerTemplateId,
			$this->triggerName,
			$this->triggerType,
			$this->conditions,
			$sourceTemplateIds,
			$this->countedFrom,
		);
	}
}
