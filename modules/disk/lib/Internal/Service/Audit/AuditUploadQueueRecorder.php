<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Audit;

use Bitrix\Disk\Internal\Entity\Audit\AuditContext;
use Bitrix\Disk\Internal\Entity\Audit\AuditEvent;
use Bitrix\Disk\Internal\Entity\Audit\AuditInitiator;
use Bitrix\Disk\Internal\Entity\Audit\AuditMessage;
use Bitrix\Disk\Internal\Entity\Audit\AuditSubject;
use Bitrix\Disk\Internal\Entity\Audit\AuditTarget;
use Bitrix\Disk\Internal\Enum\Audit\AuditEventCode;
use Bitrix\Disk\Internal\Enum\DockedUpload\ItemStatus;
use Bitrix\Disk\Internal\Enum\DockedUpload\ItemType;
use Bitrix\Disk\Internal\Model\DockedUploadItemTable;
use Bitrix\Disk\Internal\Model\DockedUploadQueueTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

final class AuditUploadQueueRecorder
{
	private const SOURCE = 'disk.audit.upload';
	private const QUEUE_BATCH_SIZE = 500;

	public static function recordQueued(int $queueId, int $userId): void
	{
		self::publish(self::prepareBatch([$queueId], $userId, AuditEventCode::UploadQueued)[0] ?? null);
	}

	public static function recordFinished(int $queueId, int $userId, string $closeReason): void
	{
		self::publish(self::prepareFinished($queueId, $userId, $closeReason));
	}

	/** @param int[] $queueIds */
	public static function recordFinishedBatch(array $queueIds, int $userId, string $closeReason): void
	{
		foreach (array_chunk($queueIds, self::QUEUE_BATCH_SIZE) as $batch)
		{
			foreach (self::prepareBatch($batch, $userId, AuditEventCode::UploadFinished, $closeReason) as $message)
			{
				self::publish($message);
			}
		}
	}

	public static function prepareFinished(int $queueId, int $userId, string $closeReason): ?AuditMessage
	{
		return self::prepareBatch([$queueId], $userId, AuditEventCode::UploadFinished, $closeReason)[0] ?? null;
	}

	public static function publish(?AuditMessage $message): void
	{
		if ($message === null)
		{
			return;
		}

		AuditCaptureService::runFailOpen(static function () use ($message): Result {
			$capture = ServiceLocator::getInstance()->get(AuditCaptureService::class);

			return $capture->capture($message, AuditEventCodeRegistry::getAllowedDetailKeys($message->eventCode));
		});
	}

	/**
	 * @param int[] $queueIds
	 * @return list<AuditMessage>
	 */
	private static function prepareBatch(
		array $queueIds,
		int $userId,
		AuditEventCode $code,
		?string $closeReason = null,
	): array
	{
		$queues = [];
		AuditCaptureService::runFailOpen(static function () use ($queueIds, &$queues): Result {
			$availability = ServiceLocator::getInstance()->get(AuditAvailabilityService::class);
			if ($availability->canCollect())
			{
				$queues = self::readQueueAuditData($queueIds);
			}

			return new Result();
		});

		$messages = [];
		foreach ($queues as $queueId => $queue)
		{
			AuditCaptureService::runFailOpen(static function () use (
				$queueId, $queue, $userId, $code, $closeReason, &$messages,
			): Result {
				$details = ['queueId' => (string)$queueId];
				if ($closeReason !== null)
				{
					$details['closeReason'] = $closeReason;
					$committedFileCount = $queue['committedFileCount'];
					$details += $committedFileCount > 0
						? (new AuditUploadQueueSummaryReader())->read($queueId)
						: ['committedFileCount' => 0, 'totalSizeBytes' => 0, 'sizeIncomplete' => false];
					if ($details['committedFileCount'] < $committedFileCount)
					{
						$details['committedFileCount'] = $committedFileCount;
						$details['sizeIncomplete'] = true;
					}
				}

				$messages[] = self::buildMessage(
					(string)$queueId,
					$queue['createTime'],
					$userId,
					$code,
					$details,
					$queue['storageId'],
				);

				return new Result();
			});
		}

		return $messages;
	}

	/**
	 * @param int[] $queueIds
	 * @return array<int, array{createTime: DateTime, storageId: ?int, committedFileCount: int}>
	 */
	private static function readQueueAuditData(array $queueIds): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$file = ItemType::File->value;
			$committed = ItemStatus::Committed->value;
			$rows = DockedUploadQueueTable::query()
				->registerRuntimeField(new Reference('ITEM', DockedUploadItemTable::class, Join::on('this.ID', 'ref.QUEUE_ID')))
				->registerRuntimeField(new ExpressionField('MIN_STORAGE_ID', 'MIN(COALESCE(%s, 0))', ['ITEM.STORAGE_ID']))
				->registerRuntimeField(new ExpressionField('MAX_STORAGE_ID', 'MAX(%s)', ['ITEM.STORAGE_ID']))
				->registerRuntimeField(new ExpressionField(
					'COMMITTED_FILES',
					"COUNT(CASE WHEN %s = '{$file}' AND %s = '{$committed}' THEN 1 END)",
					['ITEM.ITEM_TYPE', 'ITEM.STATUS'],
				))
				->setSelect(['ID', 'CREATE_TIME', 'MIN_STORAGE_ID', 'MAX_STORAGE_ID', 'COMMITTED_FILES'])
				->whereIn('ID', $queueIds)
				->fetchAll()
			;

			$queues = [];
			foreach ($rows as $row)
			{
				$minStorageId = (int)$row['MIN_STORAGE_ID'];
				$queues[(int)$row['ID']] = [
					'createTime' => $row['CREATE_TIME'],
					'storageId' => $minStorageId > 0 && $minStorageId === (int)$row['MAX_STORAGE_ID'] ? $minStorageId : null,
					'committedFileCount' => (int)$row['COMMITTED_FILES'],
				];
			}

			return $queues;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private static function buildMessage(
		string $queueId,
		DateTime $createTime,
		int $userId,
		AuditEventCode $code,
		array $details,
		?int $storageId,
	): AuditMessage
	{
		$operationId = 'upload-queue:' . $queueId . ':' . $createTime->getTimestamp();
		$idempotencyKey = (new AuditIdempotencyKeyBuilder())->build(
			source: self::SOURCE,
			operationId: $operationId,
			eventCode: $code->value,
			targetType: AuditTarget::TYPE_UPLOAD_QUEUE,
			targetId: $queueId,
		);
		// Employee names are resolved when the audit log is read.
		$contextResolver = new AuditActionContextResolver(userNameResolver: static fn(): ?string => null);
		$context = ($details['closeReason'] ?? null) === 'expired'
			? $contextResolver->resolveForSystemActor($userId)
			: $contextResolver->resolveForWeb($userId)
		;

		return new AuditMessage(
			idempotencyKey: $idempotencyKey,
			event: new AuditEvent(
				source: self::SOURCE,
				operationId: $operationId,
				eventCode: $code->value,
				occurredAt: new DateTime(),
				storageId: $storageId,
			),
			initiator: new AuditInitiator(
				type: $context->initiatorType,
				id: $context->initiatorId,
				name: $context->initiatorName,
				ip: $context->ip,
			),
			channel: $context->channel,
			context: new AuditContext($context->contextType),
			target: new AuditTarget(
				type: AuditTarget::TYPE_UPLOAD_QUEUE,
				id: $queueId,
				name: 'Upload queue',
				nameSearch: 'upload queue',
			),
			subject: new AuditSubject(),
			details: $details,
		);
	}
}
