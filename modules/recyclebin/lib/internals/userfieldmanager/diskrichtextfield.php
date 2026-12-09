<?php

declare(strict_types=1);

namespace Bitrix\Recyclebin\Internals\UserFieldManager;

use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskCopyIntent;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskCopyPlan;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskSnapshotService;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskSnapshotCleanupAgent;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Recyclebin\Internals\User;

final class DiskRichTextField extends RichTextField
{
	private ?DiskCopyPlan $restoreIntent = null;
	private bool $restoreCleanupScheduled = false;

	public function prepareSnapshot(mixed $value, string $targetValueIdentity): Result
	{
		$multiple = ($this->userField['MULTIPLE'] ?? 'N') === 'Y';
		$values = $multiple ? $value : [$value];
		if (
			$targetValueIdentity === ''
			|| !is_array($values)
			|| count(array_filter($values, 'is_string')) !== count($values)
		)
		{
			return (new Result())->addError(new Error('CRM Disk snapshot values are invalid.'));
		}
		if (preg_match('/^recyclebin-([1-9][0-9]*)-([1-9][0-9]*)$/D', $targetValueIdentity, $matches) !== 1
			|| (int)$matches[2] !== (int)($this->userField['ID'] ?? 0))
		{
			return (new Result())->addError(new Error('CRM Disk snapshot target is invalid.'));
		}

		$result = (new DiskSnapshotService())->create(
			$this->userField, array_values($values), User::getCurrentUserId(), (int)$matches[1],
		);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();

		return $result->setData([
			'snapshot' => $data['snapshot'],
			'value' => $data['value'],
			self::SNAPSHOT_KEY => $data['snapshot'],
			'VALUE' => $data['value'],
			'createdFileIds' => $data['createdObjectIds'],
			'cleanupValues' => $data['createdObjectIds'],
		]);
	}

	public function deleteCreatedFiles(array $values): Result
	{
		return (new DiskSnapshotService())->deleteObjects($values, User::getCurrentUserId());
	}

	public function prepareRestore(mixed $snapshotData, mixed $actualUserField): Result
	{
		if (!is_array($snapshotData))
		{
			return (new Result())->addError(new Error('CRM Disk snapshot is invalid.'));
		}
		$userId = User::getCurrentUserId();
		$service = new DiskSnapshotService();
		if (!$service->isValidSnapshot($snapshotData))
		{
			return (new Result())->addError(new Error('CRM Disk snapshot is invalid.'));
		}
		$snapshotObjectIds = array_values($snapshotData['copies']);
		if ($snapshotObjectIds !== [])
		{
			$this->restoreCleanupScheduled = DiskSnapshotCleanupAgent::scheduleAfterRecyclebinRemoval(
				$snapshotObjectIds, $userId, $snapshotData['recyclebinId'],
			);
			if (!$this->restoreCleanupScheduled)
			{
				return (new Result())->addError(new Error('Could not schedule CRM Disk snapshot cleanup.'));
			}
		}
		$prepared = $service->prepareRestore(
			$snapshotData,
			is_array($actualUserField) ? $actualUserField : [],
			$userId,
		);
		if (!$prepared->isSuccess())
		{
			$this->cancelRestoreCleanup($snapshotData);

			return $prepared;
		}
		$data = $prepared->getData();
		if ($data['skip'])
		{
			return (new Result())->setData([
				'plan' => RichTextRestorePlan::skip($data['snapshotObjectIds']),
			]);
		}

		$created = $data['createdObjectIds'];
		$objectIds = [];
		foreach ($data['values'] as $value)
		{
			foreach (\Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskValueParser::parseCached($value)->uniqueFileIds as $id)
			{
				$objectIds[$id] = true;
			}
		}
		if ($objectIds !== [])
		{
			$this->restoreIntent = new DiskCopyPlan(
				$userId,
				$snapshotData['field']['entityTypeId'],
				[$snapshotData['field']['id'] => [
					'values' => $data['values'],
					'objectIds' => array_keys($objectIds),
				]],
				$created,
			);
			DiskCopyIntent::register($this->restoreIntent);
		}

		return (new Result())->setData([
			'plan' => RichTextRestorePlan::restore($data['value'], $created),
		]);
	}

	public function commitRestore(RichTextRestorePlan $plan): Result
	{
		$this->releaseIntent();
		$snapshot = $this->userField[self::SNAPSHOT_KEY] ?? null;
		if (!(new DiskSnapshotService())->isValidSnapshot($snapshot))
		{
			return (new Result())->addError(new Error('CRM Disk snapshot is invalid.'));
		}

		if ($this->restoreCleanupScheduled)
		{
			return new Result();
		}

		return $this->deleteSnapshotObjects(array_values($snapshot['copies']));
	}

	public function rollbackRestore(RichTextRestorePlan $plan): Result
	{
		$this->releaseIntent();
		$snapshot = $this->userField[self::SNAPSHOT_KEY] ?? null;
		$this->cancelRestoreCleanup($snapshot);

		return (new DiskSnapshotService())->deleteObjects($plan->registeredFileIds, User::getCurrentUserId(), true);
	}

	public function eraseSnapshot(mixed $snapshotData): Result
	{
		if (!(new DiskSnapshotService())->isValidSnapshot($snapshotData))
		{
			return (new Result())->addError(new Error('CRM Disk snapshot is invalid.'));
		}

		return $this->deleteSnapshotObjects(array_values($snapshotData['copies']));
	}

	private function deleteSnapshotObjects(array $objectIds): Result
	{
		$userId = User::getCurrentUserId();
		$result = (new DiskSnapshotService())->deleteObjects($objectIds, $userId);
		if ($result->isSuccess() || DiskSnapshotCleanupAgent::schedule($objectIds, $userId))
		{
			return new Result();
		}

		return $result;
	}

	private function releaseIntent(): void
	{
		if ($this->restoreIntent !== null)
		{
			DiskCopyIntent::unregister($this->restoreIntent);
			$this->restoreIntent = null;
		}
	}

	private function cancelRestoreCleanup(mixed $snapshot): void
	{
		if ($this->restoreCleanupScheduled && is_array($snapshot))
		{
			DiskSnapshotCleanupAgent::cancelAfterRecyclebinRemoval(
				array_values($snapshot['copies']), User::getCurrentUserId(), $snapshot['recyclebinId'],
			);
			$this->restoreCleanupScheduled = false;
		}
	}
}
