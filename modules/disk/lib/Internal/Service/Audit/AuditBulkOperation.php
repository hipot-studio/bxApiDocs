<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Audit;

use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Enum\Audit\AuditEventCode;
use Bitrix\Disk\Public\Event\Audit\AuditDomainEvent;
use Bitrix\Disk\Storage;
use Bitrix\Main\Result;

final class AuditBulkOperation
{
	private int $objectCount = 0;
	/** @var array<int, Storage> */
	private array $storages = [];

	private function __construct()
	{
	}

	public static function run(
		AuditEventCode $eventCode,
		int $userId,
		callable $callback,
		?int $destinationFolderId = null,
	): mixed
	{
		$context = AuditOperationContext::create(suppressObjectEvents: true);
		$operation = new self();
		try
		{
			return AuditOperationContextStack::runWithContext($context, static fn() => $callback($operation));
		}
		finally
		{
			if ($operation->objectCount > 0 && !AuditOperationContextStack::isAuditSkipped())
			{
				$operation->publish($eventCode, $userId, $context->operationId, $destinationFolderId);
			}
		}
	}

	public function addCompletedObjects(int $count = 1, ?Storage $storage = null): void
	{
		$this->objectCount += $count;
		if ($storage !== null)
		{
			$this->storages[(int)$storage->getId()] = $storage;
		}
	}

	private function publish(
		AuditEventCode $eventCode,
		int $userId,
		string $operationId,
		?int $destinationFolderId,
	): void
	{
		AuditCaptureService::runFailOpen(function () use (
			$eventCode,
			$userId,
			$operationId,
			$destinationFolderId,
		): Result {
			$storage = count($this->storages) === 1 ? reset($this->storages) : null;
			$event = new AuditDomainEvent(
				eventCode: $eventCode,
				operationId: $operationId,
				source: AuditDomainEvent::SOURCE_BULK_OPERATION,
				actionContext: (new AuditActionContextResolver())->resolveForWeb($userId),
				targetType: $destinationFolderId === null
					? AuditEventCodeRegistry::TARGET_BULK_OPERATION
					: AuditEventCodeRegistry::TARGET_FOLDER,
				targetId: $destinationFolderId === null ? $operationId : (string)$destinationFolderId,
				targetObject: $destinationFolderId === null ? null : Folder::loadById($destinationFolderId),
				details: ['objectCount' => $this->objectCount],
				objectSnapshot: $destinationFolderId === null && $storage !== null
					? (new AuditSnapshotBuilder())->buildStorageSnapshot($storage)
					: null,
			);
			$event->send();

			return new Result();
		});
	}
}
