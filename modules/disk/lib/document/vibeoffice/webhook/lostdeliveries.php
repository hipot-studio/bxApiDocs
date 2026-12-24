<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Webhook;

use Bitrix\Disk\Document\Vibeoffice\ConflictCopyService;
use Bitrix\Disk\Document\Vibeoffice\CopyOwner;
use Bitrix\Disk\Document\Vibeoffice\DocumentStateRepository;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\SaveRecoveryNotificationAgent;
use Bitrix\Disk\Document\Vibeoffice\SaveRecoveryReference;
use Bitrix\Disk\File;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Throwable;

final class LostDeliveries
{
	public function __construct(private readonly DocumentStateRepository $repository)
	{
	}

	public function settle(string $hostDocKey, array $lost): Result
	{
		return $this->repository->withDocumentLockOnly($hostDocKey, function () use ($hostDocKey, $lost): Result {
			$closedCount = 0;
			$copiedCount = 0;
			$oldestUnresolvedCopySeq = null;
			$state = $this->repository->getByKey($hostDocKey);
			$namespaces = ($state['HOST_DOC_KEY'] ?? null) === $hostDocKey && $this->repository->isInCurrentNamespace($state)
				? $this->repository->currentNamespaceValues() : null;
			if ($namespaces)
			{
				foreach ($this->openEntries($hostDocKey, $lost, $namespaces) as $entry)
				{
					$settled = $this->settleOne($hostDocKey, $entry, $namespaces);
					if (!$settled->isSuccess())
					{
						return $settled;
					}
					$data = $settled->getData();
					$closedCount += (int)($data['closed'] ?? false);
					$copiedCount += (int)($data['copied'] ?? false);
					if (($data['copyUnresolved'] ?? false) && ($oldestUnresolvedCopySeq === null
						|| $entry['snapshot_seq'] < $oldestUnresolvedCopySeq))
					{
						$oldestUnresolvedCopySeq = $entry['snapshot_seq'];
					}
				}
			}

			return (new Result())->setData([
				'closedCount' => $closedCount,
				'copiedCount' => $copiedCount,
				'oldestUnresolvedCopySeq' => $oldestUnresolvedCopySeq,
			]);
		});
	}

	/** Skip missing and already terminal deliveries before opening individual transactions. */
	private function openEntries(string $hostDocKey, array $lost, array $namespaces): \Generator
	{
		foreach (array_chunk($lost, 200) as $batch)
		{
			$entries = array_filter($batch, static fn($entry): bool =>
				is_array($entry) && is_int($entry['delivery_id'] ?? null) && $entry['delivery_id'] > 0
				&& is_int($entry['snapshot_seq'] ?? null) && $entry['snapshot_seq'] > 0);
			if (!$entries)
			{
				continue;
			}
			$rows = DeliveryTable::query()->setSelect(['DELIVERY_ID'])
				->where('HOST_DOC_KEY', $hostDocKey)->whereIn('NAMESPACE', $namespaces)
				->where('EVENT', WebhookProcessor::EVENT_SAVED)
				->whereIn('STATUS', [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED])
				->whereIn('DELIVERY_ID', array_unique(array_column($entries, 'delivery_id')))->fetchAll();
			$ids = array_column($rows, 'DELIVERY_ID', 'DELIVERY_ID');
			foreach ($entries as $entry)
			{
				if (isset($ids[$entry['delivery_id']]))
				{
					yield $entry;
				}
			}
		}
	}

	private function settleOne(string $hostDocKey, array $entry, array $namespaces): Result
	{
		$checkpoint = $this->repository->withLockedDocument($hostDocKey, function (array $state) use (
			$entry, $namespaces,
		): Result {
			$row = DocumentStateRepository::fetchForUpdate(DeliveryTable::query()->setSelect(['*'])
				->where('DELIVERY_ID', $entry['delivery_id'])->whereIn('NAMESPACE', $namespaces)
				->where('HOST_DOC_KEY', $state['HOST_DOC_KEY'])->where('SNAPSHOT_SEQ', $entry['snapshot_seq'])
				->where('EVENT', WebhookProcessor::EVENT_SAVED)
				->whereIn('STATUS', [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED])->setLimit(1));
			if (!$this->matchesOpenDelivery($state, $row, $entry))
			{
				return new Result();
			}
			if ($row['STATUS'] === DeliveryTable::STATUS_STAGED)
			{
				return (new Result())->setData(['stagedLedgerId' => (int)$row['ID']]);
			}

			return $this->close((int)$row['ID']);
		});
		if (!$checkpoint->isSuccess())
		{
			return $checkpoint;
		}
		$stagedLedgerId = $checkpoint->getData()['stagedLedgerId'] ?? null;
		if ($stagedLedgerId === null)
		{
			return $checkpoint;
		}

		// Roll back a failed copy on its own while keeping the document lock and the other settlements.
		$copyFailure = null;
		$copied = $this->repository->withLockedDocument($hostDocKey, function (array $state, ?File $file) use (
			$entry, $stagedLedgerId, &$copyFailure,
		): Result {
			$row = DocumentStateRepository::fetchForUpdate(DeliveryTable::query()->setSelect(['*'])
				->where('ID', $stagedLedgerId));
			if (!$this->matchesOpenDelivery($state, $row, $entry) || $row['STATUS'] !== DeliveryTable::STATUS_STAGED)
			{
				return new Result();
			}

			return $this->copyAndClose($state, $file, $row, $entry, $copyFailure);
		}, auditFileChanges: true);
		// The audit returns the mutation error itself only after a confirmed rollback.
		if ($copied !== $copyFailure || DocumentStateRepository::hasOpenTransaction())
		{
			return $copied;
		}
		try
		{
			LoggerProvider::get('disk.vibeoffice.webhook')->warning('vibeoffice webhook diagnostic', [
				'operation' => 'dispatch', 'code' => 'lost_delivery_copy_failed', 'delivery_id' => $entry['delivery_id'],
			]);
		}
		catch (Throwable)
		{
			// Diagnostics must not stop settlement of the other deliveries.
		}

		return (new Result())->setData(['copyUnresolved' => true]);
	}

	private function matchesOpenDelivery(array $state, ?array $row, array $entry): bool
	{
		return $row !== null && $row['EVENT'] === WebhookProcessor::EVENT_SAVED
			&& $row['HOST_DOC_KEY'] === $state['HOST_DOC_KEY']
			&& $row['SNAPSHOT_SEQ'] !== null && (int)$row['SNAPSHOT_SEQ'] === $entry['snapshot_seq']
			&& $this->repository->matchesDeliveryNamespace($state, $row)
			&& in_array($row['STATUS'], [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED], true)
			&& $row['REASON'] !== DeliveryTable::REASON_SAVE_RECOVERY
			&& !$this->repository->isDeliveryCoveredBySaveRecoveryCopy(
				$state, $row, SaveRecoveryReference::readCopyRecord($state),
			);
	}

	private function copyAndClose(array $state, ?File $file, array $row, array $entry, ?Result &$copyFailure): Result
	{
		$subject = is_array($entry['users'] ?? null) ? ($entry['users'][0] ?? null) : null;
		$ownerId = (new CopyOwner($this->repository))->resolveLastEditor(
			$state, $file, is_string($subject) ? $subject : null, null, null,
		);
		$fileId = (int)$row['STAGED_FILE_ID'];
		$staged = $fileId > 0 ? \CFile::GetFileArray($fileId) : false;
		if ($ownerId === null || !$staged)
		{
			return $copyFailure = $this->copyFailure();
		}
		$fileName = $file?->getName() ?? $staged['ORIGINAL_NAME'];
		$extension = $file?->getExtension() ?? pathinfo($fileName, PATHINFO_EXTENSION);
		$name = ConflictCopyService::getCopyName($fileName, $extension);
		$copy = (new ConflictCopyService())->save($name, $extension, $staged, $ownerId, null);
		if (!$copy->isSuccess())
		{
			return $copyFailure = $copy;
		}
		$resultFile = $copy->getData()['file'];
		if ((int)$resultFile->getFileId() !== $fileId)
		{
			return $copyFailure = $this->copyFailure();
		}
		if (!SaveRecoveryNotificationAgent::scheduleLostCopy(
			(int)$row['ID'], (int)$resultFile->getId(), (int)$state['OBJECT_ID'], $ownerId, $fileId,
		))
		{
			return $copyFailure = (new Result())->addError(new Error(
				'Could not schedule lost copy notification.', SaveRecoveryNotificationAgent::SCHEDULE_FAILED,
			));
		}

		$closed = $this->close((int)$row['ID'], copied: true);
		if (!$closed->isSuccess())
		{
			$copyFailure = $closed;
		}

		return $closed;
	}

	private function close(int $ledgerId, bool $copied = false): Result
	{
		$closed = DeliveryTable::update($ledgerId, [
			'STATUS' => DeliveryTable::STATUS_DONE,
			'OUTCOME' => DeliveryTable::OUTCOME_IGNORED,
			'REASON' => DeliveryTable::REASON_PLATFORM_LOST,
			'PROCESSED_TIME' => new DateTime(),
		] + ($copied ? ['STAGED_FILE_ID' => null] : []));

		return $closed->isSuccess() ? $closed->setData(['closed' => true, 'copied' => $copied]) : $closed;
	}

	private function copyFailure(): Result
	{
		return (new Result())->addError(new Error('Could not preserve a lost save.', 'vibeoffice_conflict_copy_failed'));
	}
}
