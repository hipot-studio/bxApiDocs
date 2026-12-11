<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use RuntimeException;
use Throwable;

final class DiskSnapshotService
{
	public const VERSION = 2;

	public function create(array $field, array $values, int $userId, int $recyclebinId): Result
	{
		$result = new Result();
		$identity = $this->fieldIdentity($field);
		if (
			$identity === null
			|| $identity['sourceItemId'] < 1
			|| $userId < 0
			|| $recyclebinId < 1
			|| !Loader::includeModule('disk')
		)
		{
			return $result->addError(new Error('CRM Disk snapshot context is invalid.', 'CRM_RTF_SNAPSHOT_CONTEXT'));
		}

		$copies = [];
		$created = [];
		$replacements = [];
		$folder = null;
		$preparedValues = [];
		try
		{
			foreach ($values as $value)
			{
				if (!is_string($value))
				{
					throw new RuntimeException('CRM rich text snapshot value is invalid.');
				}
				$parsed = DiskValueParser::parseCached($value);
				foreach ($parsed->uniqueFileIds as $id)
				{
					if (isset($replacements[$id]) || preg_match('/^[1-9][0-9]*$/D', $id) !== 1)
					{
						continue;
					}
					$attached = AttachedObject::loadById((int)$id);
					if (!$this->isOwnedAttachment($attached, $identity))
					{
						continue;
					}
					$folder ??= (new PrivateStorage())->getOrCreateMonthFolder();
					if (!$folder instanceof Folder)
					{
						throw new RuntimeException('CRM Disk snapshot folder is unavailable.');
					}
					$copy = $attached->getObject()->copyTo($folder, $userId, true);
					if (!$copy instanceof File)
					{
						throw new RuntimeException('Could not copy CRM file content into the recycle bin.');
					}
					$created[] = (int)$copy->getId();
					$snapshotAttached = $copy->attachToEntity(
						['id' => $recyclebinId, 'type' => 'crm_rich_text_disk_snapshot'],
						[
							'isEditable' => false,
							'allowEdit' => false,
							'createdBy' => $userId,
							'ownerParameters' => AttachmentContext::forField(
								$identity['entityTypeId'], $identity['id'],
							)?->toOwnerParameters(),
						],
					);
					if (!$snapshotAttached instanceof AttachedObject)
					{
						throw new RuntimeException('Could not bind a CRM file copy to the recycle bin.');
					}
					$copies[(string)$snapshotAttached->getId()] = (int)$copy->getId();
					$replacements[$id] = (string)$snapshotAttached->getId();
				}
				$preparedValues[] = $this->rewrite($parsed, $replacements);
			}

			$snapshot = [
				'version' => self::VERSION,
				'recyclebinId' => $recyclebinId,
				'field' => $identity,
				'values' => $preparedValues,
				'copies' => $copies,
			];

			return $result->setData([
				'snapshot' => $snapshot,
				'value' => $identity['multiple'] ? $preparedValues : ($preparedValues[0] ?? ''),
				'createdObjectIds' => $created,
			]);
		}
		catch (Throwable)
		{
			$this->cleanupCreatedObjects($created, $userId);

			return $result->addError(new Error('Could not create a CRM Disk snapshot.', 'CRM_RTF_SNAPSHOT_FAILED'));
		}
	}

	public function prepareRestore(array $snapshot, array $actualField, int $userId): Result
	{
		$result = new Result();
		if (!$this->isValidSnapshot($snapshot) || $userId < 0 || !Loader::includeModule('disk'))
		{
			return $result->addError(new Error('CRM Disk snapshot is invalid.', 'CRM_RTF_SNAPSHOT_INVALID'));
		}

		$source = $snapshot['field'];
		$actual = $this->fieldIdentity($actualField);
		if (
			$actual === null
			|| $actual['id'] !== $source['id']
			|| $actual['entityId'] !== $source['entityId']
			|| $actual['fieldName'] !== $source['fieldName']
			|| $actual['multiple'] !== $source['multiple']
		)
		{
			return $result->setData(['skip' => true, 'snapshotObjectIds' => array_values($snapshot['copies'])]);
		}

		$folder = null;
		$created = [];
		$replacements = [];
		try
		{
			foreach ($snapshot['copies'] as $attachedId => $snapshotObjectId)
			{
				$file = $this->loadPrivateFile($snapshotObjectId);
				if ($file === null)
				{
					throw new RuntimeException('CRM Disk snapshot file is unavailable.');
				}
				$folder ??= (new PrivateStorage())->getOrCreateMonthFolder();
				if (!$folder instanceof Folder)
				{
					throw new RuntimeException('CRM Disk restore folder is unavailable.');
				}
				$copy = $file->copyTo($folder, $userId, true);
				if (!$copy instanceof File)
				{
					throw new RuntimeException('Could not copy a CRM file out of the recycle bin.');
				}
				$created[] = (int)$copy->getId();
				$replacements[(string)$attachedId] = 'n' . $copy->getId();
			}
			$values = [];
			foreach ($snapshot['values'] as $value)
			{
				$values[] = $this->rewrite(DiskValueParser::parseCached($value), $replacements);
			}
			return $result->setData([
				'skip' => false,
				'value' => $source['multiple'] ? $values : $values[0],
				'values' => $values,
				'createdObjectIds' => $created,
				'snapshotObjectIds' => array_values($snapshot['copies']),
			]);
		}
		catch (Throwable)
		{
			$this->cleanupCreatedObjects($created, $userId);

			return $result->addError(new Error('Could not prepare CRM Disk restore.', 'CRM_RTF_RESTORE_FAILED'));
		}
	}

	public function deleteObjects(array $objectIds, int $userId, bool $onlyUnbound = false): Result
	{
		$result = new Result();
		if (!Loader::includeModule('disk'))
		{
			return $result->addError(new Error('Disk is unavailable.', 'CRM_RTF_SNAPSHOT_DELETE'));
		}
		foreach (array_unique(array_map('intval', $objectIds)) as $objectId)
		{
			try
			{
				if ($onlyUnbound && AttachedObject::getModelList([
					'filter' => ['=OBJECT_ID' => $objectId],
					'limit' => 1,
				]) !== [])
				{
					continue;
				}
				$file = $this->loadPrivateFile($objectId);
				if ($file instanceof File)
				{
					// Disk removes its object row before CFile; keep the CFile ID for a retry if deletion stops between them.
					if (!DiskSnapshotCleanupAgent::schedulePhysicalFileCleanup($objectId, (int)$file->getFileId()))
					{
						$result->addError(new Error('Could not schedule CRM physical file cleanup.', 'CRM_RTF_SNAPSHOT_DELETE'));

						continue;
					}
					if (!$file->delete($userId))
					{
						$result->addError(new Error('Could not delete a CRM Disk snapshot file.', 'CRM_RTF_SNAPSHOT_DELETE'));
					}
				}
			}
			catch (Throwable)
			{
				$result->addError(new Error('Could not delete a CRM Disk snapshot file.', 'CRM_RTF_SNAPSHOT_DELETE'));
			}
		}

		return $result;
	}

	private function cleanupCreatedObjects(array $objectIds, int $userId): void
	{
		if ($objectIds !== [] && !$this->deleteObjects($objectIds, $userId)->isSuccess())
		{
			DiskSnapshotCleanupAgent::schedule($objectIds, $userId);
		}
	}

	public function isValidSnapshot(mixed $snapshot): bool
	{
		if (
			!is_array($snapshot)
			|| ($snapshot['version'] ?? null) !== self::VERSION
			|| !is_array($snapshot['field'] ?? null)
			|| !is_int($snapshot['recyclebinId'] ?? null)
			|| $snapshot['recyclebinId'] < 1
			|| !is_array($snapshot['values'] ?? null)
			|| !is_array($snapshot['copies'] ?? null)
			|| !array_is_list($snapshot['values'])
		)
		{
			return false;
		}
		$field = $snapshot['field'];
		if (
			!is_int($field['id'] ?? null) || $field['id'] < 1
			|| !is_int($field['entityTypeId'] ?? null) || $field['entityTypeId'] < 1
			|| !is_int($field['sourceItemId'] ?? null) || $field['sourceItemId'] < 1
			|| !is_string($field['entityId'] ?? null)
			|| !is_string($field['fieldName'] ?? null)
			|| !is_bool($field['multiple'] ?? null)
			|| (!$field['multiple'] && count($snapshot['values']) !== 1)
		)
		{
			return false;
		}
		$referenced = [];
		foreach ($snapshot['values'] as $value)
		{
			if (!is_string($value))
			{
				return false;
			}
			foreach (DiskValueParser::parseCached($value)->uniqueFileIds as $id)
			{
				$referenced[$id] = true;
			}
		}
		foreach ($snapshot['copies'] as $id => $objectId)
		{
			if (
				preg_match('/^[1-9][0-9]*$/D', (string)$id) !== 1
				|| !is_int($objectId) || $objectId < 1
				|| !isset($referenced[(string)$id])
			)
			{
				return false;
			}
		}

		return count($referenced) === count($snapshot['copies']);
	}

	private function fieldIdentity(array $field): ?array
	{
		$entityId = $field['ENTITY_ID'] ?? null;
		$ufId = (int)($field['ID'] ?? 0);
		if (!is_string($entityId) || $ufId < 1 || ($field['USER_TYPE_ID'] ?? null) !== 'rich_text')
		{
			return null;
		}
		$entityTypeId = (int)\CCrmOwnerType::ResolveIDByUFEntityID($entityId);
		if ($entityTypeId < 1)
		{
			return null;
		}
		return [
			'id' => $ufId,
			'entityId' => $entityId,
			'fieldName' => (string)($field['FIELD_NAME'] ?? ''),
			'multiple' => ($field['MULTIPLE'] ?? 'N') === 'Y',
			'entityTypeId' => $entityTypeId,
			'sourceItemId' => (int)($field['ENTITY_VALUE_ID'] ?? 0),
		];
	}

	private function isOwnedAttachment(mixed $attached, array $identity): bool
	{
		$context = $attached instanceof AttachedObject
			? AttachmentContext::fromOwnerParameters($attached->getOwnerParameters())
			: null;
		$file = $attached instanceof AttachedObject ? $attached->getObject() : null;

		return $attached instanceof AttachedObject
			&& $attached->getModuleId() === 'crm'
			&& $attached->getEntityType() === Connector::class
			&& (string)$attached->getEntityId() === (string)$identity['sourceItemId']
			&& $context?->matches(
				$identity['entityTypeId'], $identity['id'],
			)
			&& $file instanceof File
			&& (!$file->isDeleted() || $context->origin === 'selected');
	}

	private function loadPrivateFile(int $objectId): ?File
	{
		$storage = (new PrivateStorage())->getStorage();
		$file = File::loadById($objectId, ['STORAGE']);

		return $storage !== null && $file instanceof File && $file->getStorage()?->getId() === $storage->getId()
			? $file
			: null;
	}

	private function rewrite(DiskValueParseResult $parsed, array $replacements): string
	{
		$output = '';
		$offset = 0;
		foreach ($parsed->nodes as $node)
		{
			$output .= substr($parsed->value, $offset, $node->offset - $offset);
			if (isset($replacements[$node->fileId]))
			{
				[$idOffset, $idLength] = $node->getFileIdRange();
				$output .= substr($parsed->value, $node->offset, $idOffset - $node->offset);
				$output .= $replacements[$node->fileId] === true
					? substr($parsed->value, $idOffset, $idLength)
					: $replacements[$node->fileId];
				$output .= substr($parsed->value, $idOffset + $idLength, $node->offset + $node->length - $idOffset - $idLength);
			}
			else
			{
				$last = $output !== '' ? substr($output, -1) : '';
				$next = $parsed->value[$node->offset + $node->length] ?? '';
				if (
					$last !== ''
					&& $next !== ''
					&& preg_match('/^[\x09-\x0D\x20]$/D', $last) !== 1
					&& preg_match('/^[\x09-\x0D\x20]$/D', $next) !== 1
				)
				{
					$output .= ' ';
				}
			}
			$offset = $node->offset + $node->length;
		}

		return $output . substr($parsed->value, $offset);
	}
}
