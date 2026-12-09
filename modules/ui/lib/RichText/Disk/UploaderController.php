<?php

declare(strict_types=1);

namespace Bitrix\UI\RichText\Disk;

use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Storage;
use Bitrix\Disk\Uf\Integration\DiskUploaderController;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\UserField\Types\FileType;
use Bitrix\UI\FileUploader\CanUploadResult;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\ConfigurationValidator;
use Bitrix\UI\FileUploader\FileData;
use Bitrix\UI\FileUploader\RemoveResultCollection;
use Bitrix\UI\FileUploader\UploadRequest;
use Bitrix\UI\FileUploader\UploadResult;
use Throwable;

if (!Loader::includeModule('disk'))
{
	return;
}

class UploaderController extends DiskUploaderController
{
	private string $signedScope;
	private ?Folder $uploadFolder = null;
	private ?Storage $uploadStorage = null;
	private ?array $uploadField = null;
	private ?ContextProvider $provider = null;

	public function __construct(array $options)
	{
		$this->signedScope = is_string($options['signedScope'] ?? null) ? $options['signedScope'] : '';
		parent::__construct($options);
	}

	public function isAvailable(): bool
	{
		return parent::isAvailable() && $this->resolveUploadTarget() !== null;
	}

	public function getConfiguration(): Configuration
	{
		$configuration = parent::getConfiguration();
		if ($this->resolveUploadTarget() === null || $this->uploadField === null)
		{
			self::denyAllFiles($configuration);

			return $configuration;
		}

		try
		{
			$settings = FileType::prepareSettings($this->uploadField);
			$maxSize = (int)$settings['MAX_ALLOWED_SIZE'];
			$configuration->setMaxFileSize($maxSize > 0 ? $maxSize : null);
			$extensions = [];
			foreach (array_keys($settings['EXTENSIONS']) as $extension)
			{
				$extension = mb_strtolower(ltrim(trim((string)$extension), '.'));
				if ($extension !== '' && preg_match('/^[a-z0-9]+(?:\.[a-z0-9]+)*$/D', $extension) === 1)
				{
					$extensions[] = '.' . $extension;
				}
			}
			if ($settings['EXTENSIONS'] !== [] && $extensions === [])
			{
				self::denyAllFiles($configuration);

				return $configuration;
			}
			$configuration->setAcceptedFileTypes($extensions);
		}
		catch (Throwable)
		{
			self::denyAllFiles($configuration);
		}

		return $configuration;
	}

	private static function denyAllFiles(Configuration $configuration): void
	{
		$configuration->setMaxFileSize(0);
		$configuration->setAcceptedFileTypes(['.__ui_rich_text_denied__']);
	}

	public function canUpload(UploadRequest $uploadRequest = null): CanUploadResult|bool
	{
		$target = $this->resolveUploadTarget();
		if ($target === null || $this->provider === null)
		{
			return false;
		}

		if ($uploadRequest !== null)
		{
			$validation = (new ConfigurationValidator($this->getConfiguration()))->validateFileData(
				new FileData($uploadRequest->getName(), $uploadRequest->getContentType(), $uploadRequest->getSize()),
			);
			if (!$validation->isSuccess())
			{
				$refusal = new CanUploadResult();
				$refusal->addErrors($validation->getErrors());

				return $refusal;
			}
		}

		try
		{
			$invoked = false;
			$result = $this->provider->withUploadAccess(
				$target[0],
				$target[1],
				function () use ($uploadRequest, &$invoked): CanUploadResult|bool {
					if ($invoked)
					{
						return false;
					}
					$invoked = true;

					return parent::canUpload($uploadRequest);
				},
			);

			return $invoked && ($result instanceof CanUploadResult || is_bool($result)) ? $result : false;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public function onUploadComplete(UploadResult $uploadResult): void
	{
		$tempFile = $uploadResult->getTempFile();
		if ($tempFile === null)
		{
			$uploadResult->addError(new Error('Access denied'));

			return;
		}
		$validation = (new ConfigurationValidator($this->getConfiguration()))->validateFileData(
			new FileData($tempFile->getFilename(), $tempFile->getMimetype(), $tempFile->getSize()),
		);
		if (!$validation->isSuccess())
		{
			$uploadResult->addErrors($validation->getErrors());

			return;
		}
		$target = $this->resolveUploadTarget();
		if ($target === null || $this->provider === null)
		{
			$uploadResult->addError(new Error('Access denied'));

			return;
		}

		try
		{
			$invoked = false;
			$this->provider->withUploadAccess($target[0], $target[1], function () use ($uploadResult, &$invoked): void {
				if ($invoked)
				{
					throw new \LogicException('Upload operation has already run.');
				}
				$invoked = true;
				parent::onUploadComplete($uploadResult);
			});
			if (!$invoked)
			{
				$uploadResult->addError(new Error('Access denied'));

				return;
			}
		}
		catch (Throwable)
		{
			$uploadResult->addError(new Error('Access denied'));

			return;
		}

		$fileInfo = $uploadResult->getFileInfo();
		if ($fileInfo === null || !$uploadResult->isSuccess())
		{
			return;
		}
		$wireId = $fileInfo->getId();
		$proof = null;
		if (is_string($wireId) && preg_match('/^n([1-9][0-9]*)$/D', $wireId, $matches) === 1)
		{
			try
			{
				$proof = (new Proof())->sign(
					$this->signedScope,
					(int)CurrentUser::get()->getId(),
					'upload',
					[(int)$matches[1]],
					time(),
				);
			}
			catch (Throwable)
			{
			}
		}
		if ($proof !== null)
		{
			$file = File::loadById((int)$matches[1]);
			try
			{
				if ($file instanceof File && $this->provider->confirmUpload($file, (int)CurrentUser::get()->getId()))
				{
					$fileInfo->getCustomData()->set('uploadProof', $proof);

					return;
				}
			}
			catch (Throwable)
			{
			}
		}

		$cleanupToken = $fileInfo->getCustomData()->get('cleanupToken');
		$uploadResult->setFileInfo(null);
		$uploadResult->addError(new Error('Could not prove the uploaded file'));
		if (is_string($wireId) && is_string($cleanupToken))
		{
			try
			{
				(new static([
					'signedScope' => $this->signedScope,
					'cleanupTokens' => [$wireId => $cleanupToken],
				]))->remove([$wireId]);
			}
			catch (Throwable)
			{
			}
		}
	}

	public function canRemove(): bool
	{
		return $this->resolveUploadTarget() !== null;
	}

	public function remove(array $ids): RemoveResultCollection
	{
		return $this->resolveUploadTarget() === null ? new RemoveResultCollection() : parent::remove($ids);
	}

	protected function removeClaimedFiles(array $claimedFiles, int $currentUserId): void
	{
		$physicalIds = [];
		$target = $this->resolveUploadTarget();
		if ($target === null)
		{
			return;
		}
		foreach (array_keys($claimedFiles) as $objectId)
		{
			$file = File::loadById((int)$objectId);
			if (
				$file instanceof File
				&& $file->getStorage() instanceof Storage
				&& (int)$file->getStorage()->getId() === (int)$target[1]->getId()
			)
			{
				$physicalIds[(int)$objectId] = (int)$file->getFileId();
			}
		}

		try
		{
			parent::removeClaimedFiles($claimedFiles, $currentUserId);
		}
		finally
		{
			foreach ($physicalIds as $objectId => $fileId)
			{
				if (File::loadById($objectId) === null && \CFile::GetFileArray($fileId))
				{
					try
					{
						$this->provider?->onUploadedFileRemoved($objectId, $fileId);
					}
					catch (Throwable)
					{
					}
				}
			}
		}
	}

	protected function getFolderAndStorage(string $filename): array
	{
		return [$this->uploadFolder, $this->uploadStorage];
	}

	/** @return array{Folder, Storage}|null */
	private function resolveUploadTarget(): ?array
	{
		$this->uploadFolder = null;
		$this->uploadStorage = null;
		$this->uploadField = null;
		$this->provider = null;

		$userId = (int)CurrentUser::get()->getId();
		$resolved = (new ContextProviderResolver())->resolve($this->signedScope, $userId, time());
		if ($resolved === null)
		{
			return null;
		}

		try
		{
			$provider = $resolved['provider'];
			$identity = $resolved['claims']['identity'];
			$field = $provider->getWritableField($identity, $userId);
			$target = $provider->getUploadTarget($identity, $userId);
			$folder = $target['folder'] ?? null;
			$storage = $target['storage'] ?? null;
			if (
				!is_array($field)
				|| ($field['USER_TYPE_ID'] ?? null) !== 'rich_text'
				|| !$folder instanceof Folder
				|| !$storage instanceof Storage
				|| (int)$folder->getStorageId() !== (int)$storage->getId()
			)
			{
				return null;
			}

			$this->uploadFolder = $folder;
			$this->uploadStorage = $storage;
			$this->uploadField = $field;
			$this->provider = $provider;

			return [$folder, $storage];
		}
		catch (Throwable)
		{
			return null;
		}
	}
}
