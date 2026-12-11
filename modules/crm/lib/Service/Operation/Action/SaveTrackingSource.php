<?php

namespace Bitrix\Crm\Service\Operation\Action;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Operation\Action;
use Bitrix\Crm\Tracking;
use Bitrix\Main\Result;

/**
 * Writes the source of the end-to-end analytics of the item as the details card does. An empty, unknown or
 * archived source clears it. Runs once: a second call does nothing.
 */
final class SaveTrackingSource extends Action
{
	private bool $isProcessed = false;

	/**
	 * @param mixed $sourceId Source ID as the document of a business process passes it.
	 */
	public function __construct(private readonly mixed $sourceId)
	{
		parent::__construct();
	}

	public function process(Item $item): Result
	{
		if ($this->isProcessed)
		{
			return new Result();
		}

		Tracking\UI\Details::saveEntityData(
			$item->getEntityTypeId(),
			$item->getId(),
			[Tracking\UI\Details::SourceId => $this->sourceId],
			false,
		);
		$this->isProcessed = true;

		return new Result();
	}

	public function isProcessed(): bool
	{
		return $this->isProcessed;
	}
}
