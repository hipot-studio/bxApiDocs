<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Binds already authorized new Disk objects before the CRM user field is written. */
final class DiskValueCommitter
{
	private readonly Closure $attach;
	private readonly Closure $detach;

	public function __construct(?Closure $attach = null, ?Closure $detach = null)
	{
		$this->attach = $attach ?? $this->attachFile(...);
		$this->detach = $detach ?? $this->detachFile(...);
	}

	public function bind(
		DiskValueValidationResult $validated,
		int $entityTypeId,
		int $ufId,
		int $itemId,
		int $userId,
		bool $trustedCopy = false,
	): DiskValueCommitResult
	{
		if (
			!$validated->isValid
			|| $entityTypeId < 1
			|| $ufId < 1
			|| $itemId < 1
			|| $userId < 0
			|| ($userId === 0 && !$trustedCopy)
		)
		{
			throw new InvalidArgumentException('Invalid CRM file binding context.');
		}

		$attachedIds = [];
		$replacements = [];
		try
		{
			$validated = $this->refreshSavedBindings($validated, $entityTypeId, $ufId, $itemId);
			foreach ($validated->activeIds as $id)
			{
				if (!str_starts_with($id, 'n'))
				{
					continue;
				}
				$origin = $validated->newOrigins[$id] ?? null;
				if (!in_array($origin, ['upload', 'selected'], true))
				{
					throw new InvalidArgumentException('A new file has no verified origin.');
				}
				$binding = ($this->attach)((int)substr($id, 1), $origin, $entityTypeId, $ufId, $itemId, $userId);
				if (
					!is_array($binding)
					|| !is_int($binding['id'] ?? null)
					|| $binding['id'] < 1
					|| !is_bool($binding['created'] ?? null)
				)
				{
					throw new RuntimeException('Could not create a CRM file binding.');
				}
				if ($binding['created'])
				{
					$attachedIds[] = $binding['id'];
				}
				$replacements[$id] = $binding['id'];
			}

			$values = [];
			foreach ($validated->values as $value)
			{
				$values[] = DiskValueParser::parseCached($value)->rewriteFileIds($replacements);
			}

			return new DiskValueCommitResult($values, $attachedIds, $this->detach);
		}
		catch (Throwable $exception)
		{
			try
			{
				(new DiskValueCommitResult([], $attachedIds, $this->detach))->rollback();
			}
			catch (Throwable)
			{
				throw new RuntimeException('Could not compensate failed CRM file binding.', 0, $exception);
			}

			throw $exception;
		}
	}

	private function refreshSavedBindings(
		DiskValueValidationResult $validated,
		int $entityTypeId,
		int $ufId,
		int $itemId,
	): DiskValueValidationResult
	{
		$savedIds = array_values(array_filter(
			$validated->activeIds,
			static fn(string $id): bool => !str_starts_with($id, 'n'),
		));
		if ($savedIds === [])
		{
			return $validated;
		}

		$allowed = [];
		foreach (array_chunk(array_map('intval', $savedIds), 100) as $chunk)
		{
			foreach (AttachedObject::getModelList(['with' => ['OBJECT'], 'filter' => ['ID' => $chunk]]) as $attached)
			{
				if (
					$attached instanceof AttachedObject
					&& $attached->getModuleId() === 'crm'
					&& $attached->getEntityType() === Connector::class
					&& (string)$attached->getEntityId() === (string)$itemId
					&& !$attached->getVersionId()
					&& AttachmentContext::fromOwnerParameters($attached->getOwnerParameters())?->matches(
						$entityTypeId, $ufId,
					)
					&& $attached->getObject() instanceof File
					&& (
						!$attached->getObject()->isDeleted()
						|| AttachmentContext::fromOwnerParameters($attached->getOwnerParameters())?->origin === 'selected'
					)
				)
				{
					$allowed[(string)$attached->getId()] = true;
				}
			}
		}

		return (new DiskValueValidator(
			static fn(array $ids): array => array_intersect_key($allowed, array_flip($ids)),
			static fn(array $ids): array => array_intersect_key($validated->newOrigins, array_flip($ids)),
		))->validate($validated->values, $validated->values);
	}

	private function attachFile(
		int $objectId,
		string $origin,
		int $entityTypeId,
		int $ufId,
		int $itemId,
		int $userId,
	): ?array
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}
		$file = File::loadById($objectId);
		$context = AttachmentContext::forField($entityTypeId, $ufId, $origin === 'selected' ? 'selected' : null);
		if (!$file instanceof File || $file->isDeleted() || $context === null)
		{
			return null;
		}
		$storage = $file->getStorage();
		if ($storage === null)
		{
			return null;
		}
		if ($origin === 'selected' && !$file->canRead($storage->getSecurityContext($userId)))
		{
			return null;
		}
		if ($origin === 'upload' && (int)$storage->getId() !== (int)(new PrivateStorage())->getStorage()?->getId())
		{
			return null;
		}

		foreach (AttachedObject::getModelList([
			'filter' => [
				'=MODULE_ID' => 'crm',
				'=ENTITY_TYPE' => Connector::class,
				'=ENTITY_ID' => (string)$itemId,
				'=OBJECT_ID' => $objectId,
			],
		]) as $existing)
		{
			$existingContext = $existing instanceof AttachedObject
				? AttachmentContext::fromOwnerParameters($existing->getOwnerParameters())
				: null;
			if (
				$existingContext?->matches($entityTypeId, $ufId)
				&& $existingContext->origin === $context->origin
				&& !$existing->getVersionId()
			)
			{
				return ['id' => (int)$existing->getId(), 'created' => false];
			}
		}

		$connection = Application::getConnection();
		$lockName = DiskAbandonedUploadCleanupAgent::lockName($objectId);
		if (!$connection->lock($lockName, 10))
		{
			return null;
		}
		try
		{
			$file = File::loadById($objectId);
			if (!$file instanceof File || $file->isDeleted())
			{
				return null;
			}
			$attached = $file->attachToEntity(
				['id' => $itemId, 'type' => 'crm_rich_text_disk'],
				[
					'isEditable' => false,
					'allowEdit' => false,
					'createdBy' => $userId,
					'ownerParameters' => $context->toOwnerParameters(),
				],
			);
		}
		finally
		{
			$connection->unlock($lockName);
		}

		return $attached instanceof AttachedObject
			? ['id' => (int)$attached->getId(), 'created' => true]
			: null;
	}

	private function detachFile(int $attachedId): bool
	{
		$attached = AttachedObject::loadById($attachedId);

		return $attached === null || (new DiskAttachmentDetacher())->detach($attached);
	}
}
