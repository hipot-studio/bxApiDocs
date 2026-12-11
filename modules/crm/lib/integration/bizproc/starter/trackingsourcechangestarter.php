<?php

namespace Bitrix\Crm\Integration\BizProc\Starter;

use Bitrix\Crm\Integration\BizProc\Starter\Dto\DocumentDto;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\RunDataDto;
use Bitrix\Crm\Tracking\EntityTrace;
use Bitrix\Crm\Tracking\UI\Details;

/**
 * The field change triggers of a tracking source written apart from the operation of the item: the source the
 * card shows is captured before the write and compared with the one after it.
 */
final class TrackingSourceChangeStarter
{
	private function __construct(
		private readonly int $entityTypeId,
		private readonly int $entityId,
		private readonly ?int $previousSourceId,
	)
	{}

	public static function captureBefore(int $entityTypeId, int $entityId): self
	{
		return new self($entityTypeId, $entityId, EntityTrace::getActualSourceId($entityTypeId, $entityId));
	}

	/**
	 * Runs only the field change triggers, once the source the card shows has really changed.
	 */
	public function runIfChanged(int $userId, string $scope, ?int $categoryId): Result
	{
		$actualSourceId = EntityTrace::getActualSourceId($this->entityTypeId, $this->entityId);
		if ($actualSourceId === $this->previousSourceId)
		{
			return new Result();
		}

		return (new CrmStarter(new DocumentDto($this->entityTypeId, $this->entityId)))->runOnFieldsChanged(
			new RunDataDto(
				actualFields: [Details::SourceId => $actualSourceId],
				previousFields: [Details::SourceId => $this->previousSourceId],
				userId: $userId,
				scope: $scope,
				categoryId: $categoryId,
			)
		);
	}
}
