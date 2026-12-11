<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\QuickAccess\ScopeTokenService;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\DI\ServiceLocator;
use Closure;
use Throwable;

final class DiskPresentationProvider
{
	private readonly Closure $load;
	private readonly Closure $canRead;
	private readonly Closure $canDownload;
	private readonly Closure $currentUserId;
	private readonly Closure $grantQuickAccess;
	private readonly bool $usesNativeDownloadCheck;

	public function __construct(
		?Closure $load = null,
		?Closure $canRead = null,
		?Closure $currentUserId = null,
		?Closure $grantQuickAccess = null,
		?Closure $canDownload = null,
	)
	{
		$this->load = $load ?? static fn(array $ids): array => AttachedObject::getModelList([
			'with' => ['OBJECT'],
			'filter' => ['ID' => $ids],
		]);
		$this->canRead = $canRead ?? static fn(AttachedObject $attached, int $userId): bool =>
			$attached->canRead($userId);
		$this->canDownload = $canDownload ?? static fn(AttachedObject $attached, int $userId): bool =>
			$attached->canDownload($userId);
		$this->usesNativeDownloadCheck = $canDownload === null;
		$this->currentUserId = $currentUserId ?? static fn(): int => (int)CurrentUser::get()->getId();
		$this->grantQuickAccess = $grantQuickAccess ?? $this->grantQuickAccessNative(...);
	}

	/**
	 * @param array<int, array{itemId: int, ufId: int, fileIds: list<string>}> $requests
	 * @return array<int, array<string, array{name: string, image: bool, url: string}>>
	 */
	public function presentMany(int $entityTypeId, array $requests): array
	{
		if ($requests === [] || !Loader::includeModule('disk'))
		{
			return [];
		}

		$userId = ($this->currentUserId)();
		if ($userId < 1)
		{
			return [];
		}

		$ids = [];
		foreach ($requests as $request)
		{
			foreach ($request['fileIds'] as $id)
			{
				if (preg_match('/^[1-9][0-9]*$/D', $id) === 1)
				{
					$ids[$id] = (int)$id;
				}
			}
		}
		if ($ids === [])
		{
			return [];
		}

		$attachedById = [];
		try
		{
			foreach (array_chunk(array_values($ids), 100) as $chunk)
			{
				foreach (($this->load)($chunk) as $attached)
				{
					if ($attached instanceof AttachedObject)
					{
						$attachedById[(string)$attached->getId()] = $attached;
					}
				}
			}
		}
		catch (Throwable)
		{
			return [];
		}
		if ($this->usesNativeDownloadCheck)
		{
			try
			{
				$this->preloadDownloadAccess($attachedById);
			}
			catch (Throwable)
			{
				// Native attachment URLs still enforce access when download option preloading fails.
			}
		}

		return Connector::withReadBatch(
			fn(): array => $this->presentLoaded($entityTypeId, $requests, $userId, $attachedById),
			$this->preloadReadableIds($entityTypeId, $requests, $userId),
		);
	}

	private function preloadReadableIds(int $entityTypeId, array $requests, int $userId): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$fieldNames = [];
		$requestedItems = [];
		$cache = [];
		foreach ($requests as $request)
		{
			$itemId = (int)$request['itemId'];
			$ufId = (int)$request['ufId'];
			$requestedItems[$itemId] = true;
			$fieldNames[$ufId] = null;
			$cache[$userId . ':' . $entityTypeId . ':' . $itemId . ':' . $ufId] = [];
		}
		foreach ($factory->getUserFields() as $field)
		{
			$id = (int)($field['ID'] ?? 0);
			if (!array_key_exists($id, $fieldNames) || ($field['USER_TYPE_ID'] ?? null) !== 'rich_text'
				|| VisibilityManager::getVisibleUserFields([$field], $userId) === [])
			{
				continue;
			}
			$fieldNames[$id] = (string)$field['FIELD_NAME'];
		}

		$select = ['ID'];
		if ($factory->isCategoriesSupported())
		{
			$select[] = 'CATEGORY_ID';
		}
		foreach ($fieldNames as $fieldName)
		{
			if ($fieldName !== null && $fieldName !== '')
			{
				$select[] = $fieldName;
			}
		}
		$permissions = Container::getInstance()->getUserPermissions($userId)->item();
		try
		{
			foreach (array_chunk(array_keys($requestedItems), 100) as $ids)
			{
				$permissions->preloadPermissionAttributes($entityTypeId, $ids);
				foreach ($factory->getItems(['select' => $select, 'filter' => ['@ID' => $ids]]) as $item)
				{
					$itemId = (int)$item->getId();
					$identifier = new ItemIdentifier(
						$entityTypeId, $itemId, $item->getCategoryIdForPermissions(),
					);
					if (!$permissions->canReadItemIdentifier($identifier))
					{
						continue;
					}
					foreach ($fieldNames as $ufId => $fieldName)
					{
						if ($fieldName === null || $fieldName === '')
						{
							continue;
						}
						$values = $item->get($fieldName);
						$values = is_array($values) ? $values : [$values];
						$fileIds = [];
						foreach ($values as $value)
						{
							if (is_string($value))
							{
								foreach (DiskValueParser::parseCached($value)->uniqueFileIds as $id)
								{
									$fileIds[$id] = true;
								}
							}
						}
						$cache[$userId . ':' . $entityTypeId . ':' . $itemId . ':' . $ufId] = $fileIds;
					}
				}
			}
		}
		catch (Throwable)
		{
			return [];
		}

		return $cache;
	}

	private function presentLoaded(int $entityTypeId, array $requests, int $userId, array $attachedById): array
	{
		$result = [];
		$access = [];
		$downloadAccess = [];
		$quickAccessCandidates = [];
		foreach ($requests as $key => $request)
		{
			foreach ($request['fileIds'] as $id)
			{
				$attached = $attachedById[$id] ?? null;
				if ($attached === null)
				{
					continue;
				}

				$accessKey = $id . ':' . $request['itemId'] . ':' . $request['ufId'];
				if (!array_key_exists($accessKey, $access))
				{
					$access[$accessKey] = $this->isAllowed(
						$attached,
						$entityTypeId,
						$request['itemId'],
						$request['ufId'],
						$userId,
					);
				}
				if (!$access[$accessKey])
				{
					continue;
				}

				try
				{
					$file = $attached->getObject();
					$name = $file?->getName();
					if (!is_string($name) || $name === '')
					{
						continue;
					}

				$isImage = (int)$file->getTypeFile() === TypeFile::IMAGE;
				if (!array_key_exists($id, $downloadAccess))
				{
					$downloadAccess[$id] = ($this->canDownload)($attached, $userId) === true;
				}
				if ($downloadAccess[$id])
					{
						$quickAccessCandidates[$id] = $attached;
					}
					$result[$key][$id] = [
						'name' => $name,
						'image' => $isImage,
					];
				}
				catch (Throwable)
				{
					continue;
				}
			}
		}

		try
		{
			$quickAccess = ($this->grantQuickAccess)($quickAccessCandidates, $userId);
		}
		catch (Throwable)
		{
			$quickAccess = [];
		}
		foreach ($result as &$files)
		{
			foreach ($files as $id => &$descriptor)
			{
				$parameters = ['attachedId' => (int)$id];
				if (is_string($quickAccess[$id] ?? null) && $quickAccess[$id] !== '')
				{
					$parameters['_esd'] = $quickAccess[$id];
				}
				$descriptor['url'] = Driver::getInstance()->getUrlManager()->getUrlUfController(
					$descriptor['image'] ? 'show' : 'download',
					$parameters,
				);
			}
		}
		unset($files, $descriptor);

		return $result;
	}

	/** @param array<string, AttachedObject> $attachedById */
	private function preloadDownloadAccess(array $attachedById): void
	{
		$files = [];
		foreach ($attachedById as $attached)
		{
			$file = $attached->getObject();
			if ($file instanceof File)
			{
				$files[] = $file;
			}
		}
		if ($files !== [])
		{
			ServiceLocator::getInstance()->get(DownloadAccess::class)->preload($files);
		}
	}

	/** @param array<string, AttachedObject> $candidates @return array<string, string> */
	private function grantQuickAccessNative(array $candidates, int $userId): array
	{
		if ($candidates === [] || $userId < 1)
		{
			return [];
		}
		$service = ServiceLocator::getInstance()->get('disk.scopeTokenService');
		if (!$service instanceof ScopeTokenService)
		{
			return [];
		}
		$objectsWithScopes = [];
		foreach ($candidates as $id => $attached)
		{
			$scope = $service->getTokenScopeByAttachedObject($attached);
			if ($scope !== null)
			{
				$objectsWithScopes[$id] = [$attached, $scope];
			}
		}
		$grants = $service->grantAccessWithScopes($objectsWithScopes);
		$tokens = [];
		foreach ($grants as $id => $grant)
		{
			if (is_string($grant['encryptedScope'] ?? null))
			{
				$tokens[(string)$id] = $grant['encryptedScope'];
			}
		}

		return $tokens;
	}

	private function isAllowed(
		AttachedObject $attached,
		int $entityTypeId,
		int $itemId,
		int $ufId,
		int $userId,
	): bool
	{
		try
		{
			if (
				$attached->getModuleId() !== 'crm'
				|| $attached->getEntityType() !== Connector::class
				|| (string)$attached->getEntityId() !== (string)$itemId
				|| $attached->getVersionId()
				|| !AttachmentContext::fromOwnerParameters($attached->getOwnerParameters())?->matches(
					$entityTypeId,
					$ufId,
				)
			)
			{
				return false;
			}

			return ($this->canRead)($attached, $userId) === true;
		}
		catch (Throwable)
		{
			return false;
		}
	}
}
