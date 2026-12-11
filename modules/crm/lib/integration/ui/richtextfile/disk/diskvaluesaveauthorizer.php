<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\UI\RichText\Disk\Proof;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\UserField\Types\FileType;
use Throwable;

/** Authorizes active Disk nodes against the current CRM field and Disk state before a UF save. */
final class DiskValueSaveAuthorizer
{
	/** Only a server-owned cleanup of existing bindings may use this check. */
	public function validatesSavedCleanup(
		array $values,
		mixed $oldValues,
		int $entityTypeId,
		int $ufId,
		int $itemId,
	): bool
	{
		try
		{
			$claims = ['entityTypeId' => $entityTypeId, 'ufId' => $ufId, 'itemId' => $itemId];
			$validated = (new DiskValueValidator(
				fn(array $ids): array => $this->authorizeSaved($ids, $claims),
				static fn(array $ids): array => [],
			))->validate($values, $oldValues);

			return $validated->isValid && $validated->values === $values;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public function canWriteField(int $entityTypeId, int $ufId, ?int $itemId, int $userId, ?int $categoryId = null): bool
	{
		try
		{
			return $this->getWritableField([
				'entityTypeId' => $entityTypeId,
				'ufId' => $ufId,
				'itemId' => $itemId,
				'categoryId' => $categoryId,
			], $userId) !== null;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	/**
	 * @param list<string> $values
	 * @param list<array{origin: string, objectIds: list<int>, proof: string}> $proofs
	 * @param list<string> $trustedCopyIds Verified by the request-local DiskCopyIntent.
	 */
	public function validate(
		array $values,
		string $signedScope,
		array $proofs,
		int $userId,
		int $now,
		array $trustedCopyIds = [],
	): DiskValueValidationResult
	{
		$claims = (new UploadScope())->resolveForUser($signedScope, $userId, $now);
		if ($claims === null || !Loader::includeModule('disk'))
		{
			return DiskValueValidationResult::invalid('invalid-scope');
		}

		try
		{
			$field = $this->getWritableField($claims, $userId);
			if ($field === null)
			{
				return DiskValueValidationResult::invalid('access-denied');
			}

			$settings = FileType::prepareSettings($field);
			$validator = new DiskValueValidator(
				fn(array $ids): array => $this->authorizeSaved($ids, $claims),
				fn(array $ids): array => array_replace(
					$this->authorizeNew($ids, $proofs, $signedScope, $userId, $now, $settings),
					array_fill_keys(array_intersect($ids, $trustedCopyIds), 'upload'),
				),
			);

			return $validator->validate($values, $field['VALUE'] ?? null);
		}
		catch (Throwable)
		{
			return DiskValueValidationResult::invalid('authorization-failed');
		}
	}

	/** @param array{entityTypeId: int, ufId: int, itemId: ?int, categoryId?: ?int} $claims */
	private function getWritableField(array $claims, int $userId): ?array
	{
		$factory = Container::getInstance()->getFactory($claims['entityTypeId']);
		if ($factory === null)
		{
			return null;
		}

		$definition = null;
		foreach ($factory->getUserFields() as $userField)
		{
			if ((int)($userField['ID'] ?? 0) === $claims['ufId'])
			{
				$definition = $userField;
				break;
			}
		}
		if (
			$definition === null
			|| ($definition['USER_TYPE_ID'] ?? null) !== 'rich_text'
			|| VisibilityManager::getVisibleUserFields([$definition], $userId) === []
		)
		{
			return null;
		}

		$permissions = Container::getInstance()->getUserPermissions($userId)->item();
		if ($claims['itemId'] === null)
		{
			$item = $factory->createItem();
			if (($claims['categoryId'] ?? null) !== null)
			{
				$item->setCategoryId($claims['categoryId']);
			}
			if (!$permissions->canAddItem($item))
			{
				return null;
			}
			$definition['VALUE'] = null;
			return $definition;
		}

		$item = $factory->getItem($claims['itemId']);
		if ($item === null || !$permissions->canUpdateItemIdentifier(new ItemIdentifier(
			$claims['entityTypeId'],
			$claims['itemId'],
			$item->getCategoryIdForPermissions(),
		)))
		{
			return null;
		}

		foreach (Application::getUserTypeManager()->getUserFields(
			$factory->getUserFieldEntityId(),
			$claims['itemId'],
		) as $currentField)
		{
			if ((int)($currentField['ID'] ?? 0) === $claims['ufId'])
			{
				$definition['VALUE'] = $currentField['VALUE'] ?? null;
				return $definition;
			}
		}

		return null;
	}

	/** @param list<string> $ids @param array{entityTypeId: int, ufId: int, itemId: ?int} $claims */
	private function authorizeSaved(array $ids, array $claims): array
	{
		if ($claims['itemId'] === null)
		{
			return [];
		}

		$allowed = [];
		foreach (array_chunk(array_map('intval', $ids), 100) as $chunk)
		{
			foreach (AttachedObject::getModelList(['with' => ['OBJECT'], 'filter' => ['ID' => $chunk]]) as $attached)
			{
				if (
					$attached instanceof AttachedObject
					&& $attached->getModuleId() === 'crm'
					&& $attached->getEntityType() === Connector::class
					&& (string)$attached->getEntityId() === (string)$claims['itemId']
					&& !$attached->getVersionId()
					&& AttachmentContext::fromOwnerParameters($attached->getOwnerParameters())?->matches(
						$claims['entityTypeId'], $claims['ufId'],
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

		return $allowed;
	}

	/**
	 * @param list<string> $ids
	 * @param list<array{origin: string, objectIds: list<int>, proof: string}> $proofs
	 */
	private function authorizeNew(
		array $ids,
		array $proofs,
		string $signedScope,
		int $userId,
		int $now,
		array $settings,
	): array
	{
		if ((new Capability())->resolveMode(false, false) !== Capability::MODE_UPLOAD)
		{
			return [];
		}

		$requested = array_fill_keys($ids, true);
		$allowed = [];
		$verified = [];
		$fileIds = [];
		foreach ($proofs as $entry)
		{
			if (!is_array($entry) || !is_array($entry['objectIds'] ?? null) || !is_string($entry['proof'] ?? null))
			{
				continue;
			}
			$objectIds = $entry['objectIds'];
			if ($objectIds === [] || count($objectIds) > DiskValueValidator::MAX_OCCURRENCES)
			{
				continue;
			}
			foreach ($objectIds as $id)
			{
				if (!is_int($id) || $id < 1)
				{
					continue 2;
				}
			}
			$origin = $entry['origin'] ?? null;
			$valid = in_array($origin, ['selected', 'upload'], true)
				&& (new Proof())->verify($entry['proof'], $signedScope, $userId, $origin, $objectIds, $now);
			if (!$valid)
			{
				continue;
			}
			$verified[] = ['origin' => $origin, 'objectIds' => $objectIds];
			foreach ($objectIds as $objectId)
			{
				if (isset($requested['n' . $objectId]))
				{
					$fileIds[$objectId] = $objectId;
				}
			}
		}
		if ($fileIds === [])
		{
			return [];
		}

		$files = [];
		foreach (array_chunk(array_values($fileIds), 100) as $chunk)
		{
			foreach (File::loadBatchById($chunk, ['STORAGE']) as $file)
			{
				$files[(int)$file->getId()] = $file;
			}
		}
		$privateStorage = null;
		foreach ($verified as $entry)
		{
			if ($entry['origin'] === 'upload')
			{
				$privateStorage = (new PrivateStorage())->getStorage();
				break;
			}
		}

		foreach ($verified as $entry)
		{
			$origin = $entry['origin'];
			$objectIds = $entry['objectIds'];
			foreach ($objectIds as $objectId)
			{
				$key = 'n' . $objectId;
				if (!isset($requested[$key]))
				{
					continue;
				}
				$file = $files[$objectId] ?? null;
				if (!$file instanceof File || !$this->isAllowedFile($file, $settings))
				{
					continue;
				}
				if ($origin === 'selected')
				{
					$storage = $file->getStorage();
					if ($storage === null || !$file->canRead($storage->getSecurityContext($userId)))
					{
						continue;
					}
				}
				else
				{
					if (
						$privateStorage === null
						|| $file->getStorage() === null
						|| (int)$file->getStorage()->getId() !== (int)$privateStorage->getId()
					)
					{
						continue;
					}
				}
				$allowed[$key] = $origin;
			}
		}

		return $allowed;
	}

	private function isAllowedFile(File $file, array $settings): bool
	{
		if ($file->isDeleted())
		{
			return false;
		}
		$maxSize = (int)($settings['MAX_ALLOWED_SIZE'] ?? 0);
		if ($maxSize > 0 && $file->getSize() > $maxSize)
		{
			return false;
		}
		$extensions = $settings['EXTENSIONS'] ?? [];
		if (!is_array($extensions) || $extensions === [])
		{
			return true;
		}

		$fileExtension = mb_strtolower($file->getExtension());
		foreach (array_keys($extensions) as $extension)
		{
			if (mb_strtolower(ltrim(trim((string)$extension), '.')) === $fileExtension)
			{
				return true;
			}
		}

		return false;
	}
}
