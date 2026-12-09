<?php

declare(strict_types=1);

namespace Bitrix\UI\Controller\RichTextDisk;

use Bitrix\Disk\File;
use Bitrix\Disk\Uf\Integration\DiskUploaderController;
use Bitrix\UI\RichText\Disk\ContextProviderResolver;
use Bitrix\UI\RichText\Disk\Proof;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Throwable;

final class Selection extends Controller
{
	public function configureActions(): array
	{
		return [
			'confirm' => [
				'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
			],
		];
	}

	public function confirmAction(string $signedScope, array $objectIds): ?array
	{
		$userId = (int)CurrentUser::get()->getId();
		if (!Loader::includeModule('disk'))
		{
			return $this->deny();
		}
		$resolved = (new ContextProviderResolver())->resolve($signedScope, $userId, time());
		if ($resolved === null || $objectIds === [] || count($objectIds) > Proof::MAX_OBJECTS)
		{
			return $this->deny();
		}

		$normalizedObjectIds = [];
		foreach ($objectIds as $objectId)
		{
			if (is_string($objectId) && preg_match('/^[1-9][0-9]*$/D', $objectId) === 1)
			{
				$objectId = filter_var($objectId, FILTER_VALIDATE_INT);
			}
			if (!is_int($objectId) || $objectId < 1)
			{
				return $this->deny();
			}
			$normalizedObjectIds[] = $objectId;
		}
		if (count(array_unique($normalizedObjectIds)) !== count($normalizedObjectIds))
		{
			return $this->deny();
		}

		try
		{
			$field = $resolved['provider']->getWritableField($resolved['claims']['identity'], $userId);
			if (!is_array($field) || ($field['USER_TYPE_ID'] ?? null) !== 'rich_text')
			{
				return $this->deny();
			}

			$settings = $field['SETTINGS'] ?? [];
			$maxSize = (int)($settings['MAX_ALLOWED_SIZE'] ?? 0);
			$extensions = $this->getAllowedExtensions($settings['EXTENSIONS'] ?? []);
			$filesById = [];
			foreach (File::loadBatchById($normalizedObjectIds, ['STORAGE']) as $file)
			{
				$filesById[$file->getId()] = $file;
			}
			foreach ($normalizedObjectIds as $objectId)
			{
				$file = $filesById[$objectId] ?? null;
				if (
					!$file instanceof File
					|| $file->isDeleted()
					|| $file->getStorage() === null
					|| !$file->canRead($file->getStorage()->getSecurityContext($userId))
					|| ($maxSize > 0 && $file->getSize() > $maxSize)
					|| ($extensions !== [] && !isset($extensions[mb_strtolower($file->getExtension())]))
				)
				{
					return $this->deny();
				}
			}

			$requestedIds = array_map(static fn(int $id): string => 'n' . $id, $normalizedObjectIds);
			$descriptors = DiskUploaderController::getFileInfo($requestedIds);
			$descriptorsById = [];
			foreach ($descriptors as $descriptor)
			{
				if (is_array($descriptor) && is_string($descriptor['serverFileId'] ?? null))
				{
					$descriptorsById[$descriptor['serverFileId']] = $descriptor;
				}
			}
			$files = [];
			foreach ($requestedIds as $id)
			{
				if (!isset($descriptorsById[$id]))
				{
					return $this->deny();
				}
				$files[] = $descriptorsById[$id];
			}

			$proof = (new Proof())->sign($signedScope, $userId, 'selected', $normalizedObjectIds, time());
			if ($proof === null)
			{
				return $this->deny();
			}

			return ['files' => $files, 'proof' => $proof];
		}
		catch (Throwable)
		{
			return $this->deny();
		}
	}

	private function getAllowedExtensions(mixed $extensions): array
	{
		if (!is_array($extensions))
		{
			$extensions = explode(',', (string)$extensions);
		}

		$allowed = [];
		foreach ($extensions as $key => $value)
		{
			$extension = $value === true ? $key : $value;
			if (is_string($extension) && trim($extension) !== '')
			{
				$allowed[mb_strtolower(ltrim(trim($extension), '.'))] = true;
			}
		}

		return $allowed;
	}

	private function deny(): null
	{
		$this->addError(new Error('Access denied'));

		return null;
	}
}
