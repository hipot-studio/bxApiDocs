<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Models\DocumentStateTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\File;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Type\Callback;
use Throwable;

final class SaveRecoveryNotificationAgent
{
	public const SCHEDULE_FAILED = 'vibeoffice_save_recovery_notification_queue_failed';
	private const RETRY_INTERVAL = 60;

	public static function schedule(int $stateId): bool
	{
		return self::enqueue(self::callback($stateId));
	}

	public static function scheduleMissingCopy(int $ledgerId, int $originalId, int $ownerId, int $fileId): bool
	{
		return self::enqueue(new Callback([self::class, 'runMissingCopy'], [$ledgerId, $originalId, $ownerId, $fileId]));
	}

	public static function scheduleLostCopy(int $ledgerId, int $copyId, int $originalId, int $ownerId, int $fileId): bool
	{
		return self::enqueue(new Callback(
			[self::class, 'runLostCopy'], [$ledgerId, $copyId, $originalId, $ownerId, $fileId],
		));
	}

	private static function enqueue(Callback $callback): bool
	{
		global $DB;
		if ($DB->getConnection() !== Application::getConnection() || !DocumentStateRepository::hasOpenTransaction())
		{
			return false;
		}

		return (bool)\CAgent::AddAgent($callback, 'disk', 'N', self::RETRY_INTERVAL, existError: false);
	}

	public static function runLostCopy(int $ledgerId, int $copyId, int $originalId, int $ownerId, int $fileId): ?Callback
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		$retry = new Callback([self::class, 'runLostCopy'], [$ledgerId, $copyId, $originalId, $ownerId, $fileId]);
		try
		{
			return SaveRecoveryLock::tryRun(
				'disk_vo_lost_copy_notification_' . $ledgerId,
				'disk_vo_notification_worker',
				static function () use ($copyId, $originalId, $ownerId, $fileId, $retry): ?Callback {
					$copy = File::loadById($copyId);
					if (!$copy || (int)$copy->getFileId() !== $fileId
						|| self::notifyCopy($copy, $ownerId, $originalId, CopyReason::Undelivered))
					{
						return null;
					}
					self::logFailure(null);

					return $retry;
				},
				$retry,
			);
		}
		catch (Throwable $exception)
		{
			self::logFailure(null, $exception);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return $retry;
	}

	public static function runMissingCopy(int $ledgerId, int $originalId, int $ownerId, int $fileId): ?Callback
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		$retry = new Callback([self::class, 'runMissingCopy'], [$ledgerId, $originalId, $ownerId, $fileId]);
		$deliveryId = null;
		try
		{
			return SaveRecoveryLock::tryRun(
				'disk_vo_missing_copy_notification_' . $ledgerId,
				'disk_vo_notification_worker',
				static function () use ($ledgerId, $originalId, $ownerId, $fileId, $retry, &$deliveryId): ?Callback {
					$delivery = DeliveryTable::getById($ledgerId)->fetch();
					if (!$delivery)
					{
						return null;
					}
					$deliveryId = (int)$delivery['DELIVERY_ID'];
					$receipt = MissingDocumentCopy::readStoredReceipt($delivery);
					$copy = isset($receipt['copy']) ? File::loadById($receipt['copy']['objectId']) : null;
					if (!$copy || (int)$copy->getFileId() !== $fileId
						|| self::notifyCopy($copy, $ownerId, $originalId, CopyReason::OriginalDeleted))
					{
						return null;
					}
					self::logFailure($deliveryId);

					return $retry;
				},
				$retry,
			);
		}
		catch (Throwable $exception)
		{
			self::logFailure($deliveryId, $exception);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return $retry;
	}

	public static function run(int $stateId): ?Callback
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		$retry = self::callback($stateId);
		$deliveryId = null;
		try
		{
			return SaveRecoveryLock::tryRun(
				'disk_vo_copy_notification_' . $stateId,
				'disk_vo_notification_worker',
				static function () use ($stateId, $retry, &$deliveryId): ?Callback {
					$state = DocumentStateTable::getById($stateId)->fetch();
					if (!$state || (int)$state['EDIT_FENCE_STATE'] !== 2
						|| !HostDocumentKey::matchesSharedEditScope($state, $state['HOST_DOC_KEY']))
					{
						return null;
					}
					$record = SaveRecoveryReference::readCopyRecord($state);
					$deliveryId = $record['receipt']['delivery_id'] ?? null;
					if ($record === null || self::notify($record))
					{
						return null;
					}
					self::logFailure($deliveryId);

					return $retry;
				},
				$retry,
			);
		}
		catch (Throwable $exception)
		{
			self::logFailure($deliveryId, $exception);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return $retry;
	}

	private static function notify(array $record): bool
	{
		$receipt = $record['receipt'];
		$ownerId = $record['ownerId'];
		$copy = File::loadById($receipt['object_id']);
		if (!$copy || (int)$copy->getFileId() !== $record['fileId']
			|| (int)$copy->getGlobalContentVersion() !== $receipt['content_version'])
		{
			return true;
		}
		$originalId = $receipt['original_object_id'];
		$reason = is_string($record['copyReason'] ?? null) ? CopyReason::tryFrom($record['copyReason']) : null;

		return self::notifyCopy($copy, $ownerId, $originalId, $reason ?? CopyReason::Undelivered);
	}

	private static function notifyCopy(File $copy, int $ownerId, int $originalId, CopyReason $reason): bool
	{
		if ($copy->isDeleted() || (int)$copy->getCreatedBy() !== $ownerId
			|| !$copy->canRead($copy->getStorage()->getSecurityContext($ownerId)))
		{
			return true;
		}
		$useIm = ModuleManager::isModuleInstalled('im');
		if ($useIm && !Loader::includeModule('im'))
		{
			return false;
		}
		if ($useIm && self::notificationExists($copy, $ownerId))
		{
			return true;
		}
		$result = (new ConflictNotifier())->notify(
			$reason === CopyReason::OriginalDeleted ? null : File::loadById($originalId),
			$copy, $ownerId, $reason, originalObjectId: $originalId,
		);

		return !$useIm || $result->isSuccess();
	}

	private static function notificationExists(File $copy, int $ownerId): bool
	{
		return (bool)MessageTable::query()->setSelect(['ID'])
			->where('NOTIFY_TAG', ConflictNotifier::getNotificationTag($copy, $ownerId))
			->where('NOTIFY_MODULE', 'disk')
			->where('AUTHOR_ID', $ownerId)
			->setLimit(1)->fetch()
		;
	}

	private static function callback(int $stateId): Callback
	{
		return new Callback([self::class, 'run'], [$stateId]);
	}

	private static function logFailure(?int $deliveryId, ?Throwable $exception = null): void
	{
		LoggerProvider::get('disk.vibeoffice.state')->warning('vibeoffice state', [
			'operation' => 'save_recovery',
			'code' => 'save_recovery_notify_failed',
			'stage' => 'notification_failed',
			'delivery_id' => $deliveryId,
			'exception_class' => $exception === null ? null : $exception::class,
		]);
	}
}
