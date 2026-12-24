<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformSource;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookEventPolicy;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;
use Throwable;

final class MissingDocumentCopy
{
	public const ERROR_PRESERVATION_FAILED = 'vibeoffice_missing_copy_failed';
	private const PERMIT_KIND = 'missing_copy';

	public function __construct(
		private readonly DocumentStateRepository $repository,
		private readonly PlatformSource $source,
		private readonly SavedFileDownloader $downloader,
		private readonly SavedSnapshotHasher $hasher,
	)
	{
	}

	/** The caller holds the delivery lock and negotiated the saved-apply acknowledgement. */
	public function preserve(array $delivery, array $payload): Result
	{
		if (!self::matchesRefusal($delivery, $payload))
		{
			return new Result();
		}
		$receipt = self::readReceipt($delivery, $payload);
		if ($receipt !== [])
		{
			return (new Result())->setData($receipt);
		}
		if (DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock())
		{
			return $this->failure();
		}
		$key = $delivery['HOST_DOC_KEY'];
		$state = $this->repository->getByKey($key);
		if (!$state || ObjectTable::getById((int)$state['OBJECT_ID'])->fetch())
		{
			// A file_missing refusal can also refer to the platform snapshot while the original still exists.
			return new Result();
		}
		if (!DeliveryTable::getEntity()->hasField('SAVE_RECOVERY_PERMIT')
			|| !$this->repository->matchesDeliveryNamespace($state, $delivery)
			|| !self::canStoreReceipt($delivery, $state))
		{
			return $this->failure();
		}

		$extension = $payload['filetype'] ?? '';
		$owner = new CopyOwner($this->repository);
		$name = (string)Loc::getMessage('DISK_VIBEOFFICE_MISSING_COPY_NAME');
		$stagedFileId = (int)$delivery['STAGED_FILE_ID'];
		$newFileId = 0;
		$staged = null;
		$sha256 = null;
		$copyAttempted = false;
		$write = null;
		$result = null;
		try
		{
			if ($this->resolveOwner($owner, $state, $payload) !== null)
			{
				if ($name === '' || !is_string($extension)
					|| ($extension !== '' && preg_match('/^[a-zA-Z0-9]+$/D', $extension) !== 1))
				{
					return $this->failure();
				}
				$staged = $stagedFileId > 0 ? \CFile::GetFileArray($stagedFileId) : false;
				$hash = $staged ? $this->hasher->hash($stagedFileId) : null;
				if (!$hash?->isSuccess())
				{
					// The staging row can outlive its bytes. Keep its reference while downloading a fresh copy.
					$newFileId = $this->stage($payload, $extension === '' ? $name : "$name.$extension");
					$staged = $newFileId > 0 ? \CFile::GetFileArray($newFileId) : false;
					$hash = $staged ? $this->hasher->hash($newFileId) : null;
				}
				if (!$hash?->isSuccess())
				{
					return $this->failure();
				}
				$sha256 = $hash->getData()['sha256'];
			}
			$result = $this->repository->withLockedDocument($key, function (array $locked) use (
				$delivery, $payload, $owner, $name, $extension, $staged, $stagedFileId, $sha256, &$copyAttempted, &$write,
			): Result {
				$objectId = (int)$locked['OBJECT_ID'];
				if ($objectId <= 0 || DocumentStateRepository::fetchForUpdate(
					ObjectTable::query()->setSelect(['ID'])->where('ID', $objectId),
				) !== null)
				{
					return new Result();
				}
				$current = DocumentStateRepository::fetchForUpdate(
					DeliveryTable::query()->setSelect(['*'])->where('ID', (int)$delivery['ID']),
				);
				if (!$current || !self::matchesRefusal($current, $payload)
					|| !$this->repository->matchesDeliveryNamespace($locked, $current)
					|| ($current['SAVE_RECOVERY_PERMIT'] ?? null) !== ($delivery['SAVE_RECOVERY_PERMIT'] ?? null)
					|| !self::canStoreReceipt($current, $locked))
				{
					return $this->failure();
				}
				$ownerId = $this->resolveOwner($owner, $locked, $payload);
				if ($ownerId === null)
				{
					return $this->storeReceipt((int)$current['ID'], ['ownerUnresolved' => true]);
				}
				if (!$staged || $sha256 === null || (int)$current['STAGED_FILE_ID'] !== $stagedFileId)
				{
					return $this->failure();
				}
				$copyAttempted = true;
				$saved = (new ConflictCopyService())->save($name, $extension, $staged, $ownerId, null);
				if (!$saved->isSuccess())
				{
					return $write = $this->failure();
				}
				$copy = $saved->getData()['file'];
				$fileId = (int)$staged['ID'];
				if ((int)$copy->getFileId() !== $fileId || !SaveRecoveryNotificationAgent::scheduleMissingCopy(
					(int)$current['ID'], $objectId, $ownerId, $fileId,
				))
				{
					return $write = $this->failure();
				}

				return $write = $this->storeReceipt((int)$current['ID'], [
					'objectId' => (int)$copy->getId(), 'sha256' => $sha256,
				]);
			}, auditFileChanges: true);

			return $result->isSuccess() ? $result : $this->failure();
		}
		catch (Throwable)
		{
			return $this->failure();
		}
		finally
		{
			// An unknown commit can have attached these bytes to the copy. Leave them in storage in that case.
			if ($newFileId > 0 && (!$copyAttempted || ($write !== null && $write === $result && !$write->isSuccess())))
			{
				try
				{
					\CFile::Delete($newFileId);
				}
				catch (Throwable)
				{
					// Cleanup of an unreferenced blob must not change an already committed receipt.
				}
			}
		}
	}

	public static function readReceipt(array $delivery, array $payload): array
	{
		return self::matchesRefusal($delivery, $payload)
			? self::readStoredReceipt($delivery) : [];
	}

	public static function readStoredReceipt(array $delivery): array
	{
		$record = json_decode((string)($delivery['SAVE_RECOVERY_PERMIT'] ?? ''), true);
		if (($record['kind'] ?? null) !== self::PERMIT_KIND)
		{
			return [];
		}
		if (is_int($record['objectId'] ?? null) && $record['objectId'] > 0 && is_string($record['sha256'] ?? null)
			&& preg_match('/^[a-f0-9]{64}$/D', $record['sha256']) === 1 && !array_key_exists('ownerUnresolved', $record))
		{
			return ['copy' => ['objectId' => $record['objectId'], 'sha256' => $record['sha256']]];
		}

		return ($record['ownerUnresolved'] ?? null) === true
			&& !array_key_exists('objectId', $record) && !array_key_exists('sha256', $record)
			? ['ownerUnresolved' => true] : [];
	}

	private static function matchesRefusal(array $delivery, array $payload): bool
	{
		return ($payload['source'] ?? null) === 'save' && !array_key_exists('save_recovery_id', $payload)
			&& in_array($delivery['SOURCE'] ?? null, [null, '', 'save'], true)
			&& $delivery['EVENT'] === WebhookProcessor::EVENT_SAVED && $delivery['STATUS'] === DeliveryTable::STATUS_DONE
			&& $delivery['OUTCOME'] === DeliveryTable::OUTCOME_REFUSED && $delivery['REASON'] === 'file_missing'
			&& empty($delivery['RESULT_OBJECT_ID']) && empty($delivery['RESULT_VERSION_ID'])
			&& $delivery['HOST_DOC_KEY'] === ($payload['host_doc_key'] ?? null)
			&& (int)$delivery['SNAPSHOT_SEQ'] > 0
			&& (int)$delivery['SNAPSHOT_SEQ'] === ($payload['snapshot_seq'] ?? null);
	}

	private function resolveOwner(CopyOwner $owner, array $state, array $payload): ?int
	{
		$placement = (new WebhookEventPolicy())->classify(WebhookProcessor::EVENT_SAVED, $payload)->getData();
		if (!($placement['identityKnown'] ?? false) || $placement['legacy'])
		{
			return null;
		}
		$subject = is_array($payload['users'] ?? null) ? ($payload['users'][0] ?? null) : null;

		return $owner->resolveLastEditor(
			$state, null, is_string($subject) ? $subject : null, $placement['editorKey'], $placement['rev'],
			includeLaterPlacements: $placement['newerRoomsContainSnapshot'],
			departingNamespace: $this->source->departing ? $this->source->namespace : null,
		);
	}

	private static function canStoreReceipt(array $delivery, array $state): bool
	{
		$raw = $delivery['SAVE_RECOVERY_PERMIT'] ?? '';
		if ($raw === '')
		{
			return true;
		}
		if (SaveRecoveryReference::readCopyRecord($state) !== null)
		{
			return false;
		}
		if (DeliveryTable::readRedeliveryId($delivery) !== null)
		{
			return true;
		}
		$permit = json_decode($raw, true);
		$until = $permit['copyUntilMs'] ?? null;

		// Only a standalone, expired SaveRecovery reservation can be replaced by a webhook receipt.
		return is_array($permit) && array_keys($permit) === ['copyUntilMs']
			&& is_int($until) && $until > 0 && $until <= (int)floor(microtime(true) * 1000);
	}

	private function stage(array $payload, string $name): int
	{
		$url = $payload['file_url'] ?? null;
		if (!is_string($url) || !$this->source->allowsFileUrl($url))
		{
			return 0;
		}
		$download = $this->downloader->download($url);
		if (!$download->isSuccess())
		{
			return 0;
		}
		$tmp = $download->getData()['file'];
		try
		{
			$file = \CFile::MakeFileArray($tmp);
			if (!is_array($file) || empty($file['tmp_name']))
			{
				return 0;
			}
			$file['MODULE_ID'] = Driver::INTERNAL_MODULE_ID;
			$file['name'] = $name;
			$file['type'] = TypeFile::normalizeMimeType($file['type'], $name);

			return (int)\CFile::SaveFile($file, Driver::INTERNAL_MODULE_ID, true, true);
		}
		finally
		{
			unlink($tmp);
		}
	}

	private function storeReceipt(int $ledgerId, array $record): Result
	{
		$permit = Json::encode(['kind' => self::PERMIT_KIND] + $record);

		return DeliveryTable::update($ledgerId, ['SAVE_RECOVERY_PERMIT' => $permit])
			->setData(self::readStoredReceipt(['SAVE_RECOVERY_PERMIT' => $permit]) + ['stored' => true]);
	}

	private function failure(): Result
	{
		return (new Result())->addError(new Error('Could not preserve the saved document.', self::ERROR_PRESERVATION_FAILED));
	}
}
