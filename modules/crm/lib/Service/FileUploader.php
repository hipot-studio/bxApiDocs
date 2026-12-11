<?php

namespace Bitrix\Crm\Service;

use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Field;
use Bitrix\Crm\Service\Operation\TransactionWrapper;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\UI\FileInputUtility;
use Bitrix\Main\UserField\File\ManualUploadRegistry;
use Bitrix\UI;

class FileUploader
{
	public const PHOTO_STAGE_SESSION_KEY = 'CRM_PERSON_PHOTO_UPLOADS';
	public const PHOTO_ADOPTION_SESSION_KEY = 'CRM_PERSON_PHOTO_ADOPTIONS';

	protected $files = [];
	/** @var array<string, array<int, bool>> */
	protected array $registeredSystemFileIds = [];
	protected bool $deferPersistentDeletions = false;
	/** @var array<int, int> */
	protected array $deferredPersistentDeletions = [];
	/** @var array<int, array<int, int>> */
	protected array $deferredPersistentDeletionFrames = [];
	/** @var \CFile */
	protected $cfile = \CFile::class;

	public function __construct()
	{
		$this->registerShutdownFunction();
	}

	protected function registerShutdownFunction(): void
	{
		register_shutdown_function([$this, 'deleteTemporaryFiles']);
	}

	/**
	 * Check whether is bFileId references is a valid file for $field
	 *
	 * @param Field $field
	 * @param int $bFileId
	 * @param bool $requireCrmModule
	 * @return Result
	 */
	final public function checkFileById(Field $field, int $bFileId, bool $requireCrmModule = true): Result
	{
		$fileData = null;
		$fileDBRow = null;
		if ($bFileId > 0)
		{
			$fileData = $this->cfile::MakeFileArray($bFileId);
			$fileDBRow = $this->cfile::GetFileArray($bFileId);
		}

		if (empty($fileData) || empty($fileDBRow))
		{
			return (new Result())->addError(new Error('File not found', ErrorCode::FILE_NOT_FOUND));
		}

		$moduleId = $fileDBRow['MODULE_ID'] ?? null;
		if ($requireCrmModule && $moduleId !== 'crm')
		{
			return (new Result())->addError(new Error('File should be bound to CRM module', 'WRONG_FILE_MODULE_ID'));
		}

		return $this->checkFile($field, $fileData);
	}

	/**
	 * Check whether is $fileData is a valid file description for $field
	 *
	 * @param Field $field
	 * @param array $fileData
	 * @return Result
	 */
	final public function checkFile(Field $field, array $fileData): Result
	{
		$result = new Result();

		if ($field->getValueType() === Field::VALUE_TYPE_IMAGE)
		{
			$errors = $this->cfile::CheckImageFile($fileData);

			if (!empty($errors))
			{
				$result->addError(new Error($errors));
			}
		}

		return $result;
	}

	/**
	 * Saves new file with $fileData for $field permanently.
	 *
	 * @param Field $field
	 * @param array $fileData
	 * @return int|null
	 */
	public function saveFilePersistently(Field $field, array $fileData): ?int
	{
		return $this->saveFile($field, $fileData);
	}

	/**
	 * Saves new file with $fileData for $field.
	 * If during the hit this file is not bind to any \Bitrix\Crm\Item it will be deleted.
	 *
	 * @param Field $field
	 * @param array $fileData
	 * @return int|null
	 */
	public function saveFileTemporary(Field $field, array $fileData): ?int
	{
		$fileId = $this->saveFile($field, $fileData);
		if ($fileId) // fileId can be null if only old file was deleted and new file is not set
		{
			$this->markFileAsTemporary($fileId);
		}

		return $fileId;
	}

	/**
	 * Mark $fileId as temporary file that should be deleted if not bound to any \Bitrix\Crm\Item during the hit.
	 */
	public function markFileAsTemporary(int $fileId): void
	{
		if ($fileId > 0)
		{
			$this->files[$fileId] = $fileId;
		}
	}

	/**
	 * Whether this hit still owns the file as a temporary upload.
	 *
	 * @param int $fileId
	 * @return bool
	 */
	public function isTemporaryFile(int $fileId): bool
	{
		return isset($this->files[$fileId]);
	}

	protected function saveFile(Field $field, array $fileData): ?int
	{
		$fileData = $this->sanitizeFileData($fileData);
		if (empty($fileData['name']))
		{
			return null;
		}
		if ($field instanceof Field\Photo && $field->isDiskManaged() && !TransactionWrapper::canRunPhotoRoot())
		{
			throw new InvalidOperationException('PHOTO_STORAGE_FAILED');
		}

		$fileData['MODULE_ID'] = 'crm';

		$fileId = $this->cfile::SaveFile($fileData, 'crm');

		if (is_numeric($fileId) && (int)$fileId > 0)
		{
			$fileId = (int)$fileId;

			$this->registerFileId($field, $fileId);

			return $fileId;
		}

		return null;
	}

	/**
	 * Removes instructions that can modify an existing file during upload.
	 *
	 * @param array $fileData
	 * @return array
	 */
	public function sanitizeFileData(array $fileData): array
	{
		unset($fileData['del'], $fileData['old_file']);

		return $fileData;
	}

	/**
	 * Register $fileId for $field.
	 *
	 * @param Field $field
	 * @param int $fileId
	 * @return void
	 */
	public function registerFileId(Field $field, int $fileId): void
	{
		if (!$field->isUserField())
		{
			$this->registeredSystemFileIds[$field->getName()][$fileId] = true;

			return;
		}

		ManualUploadRegistry::getInstance()->registerFile($field->getUserField(), $fileId);
	}

	/**
	 * Checks whether a system field file was registered during this hit.
	 *
	 * @param Field $field
	 * @param int $fileId
	 * @return bool
	 */
	public function isFileRegistered(Field $field, int $fileId): bool
	{
		return !$field->isUserField() && isset($this->registeredSystemFileIds[$field->getName()][$fileId]);
	}

	/** Removes only the exact system-file registration owned by a completed preparation. */
	public function unregisterSystemFileId(Field $field, int $fileId): void
	{
		if (!$field->isUserField())
		{
			unset($this->registeredSystemFileIds[$field->getName()][$fileId]);
		}
	}

	/**
	 * Checks whether the file was registered or accepted by the field uploader.
	 *
	 * @param Field $field
	 * @param int $fileId
	 * @return bool
	 */
	public function canBindFile(Field $field, int $fileId): bool
	{
		if ($field instanceof Field\Photo && $field->isDiskManaged())
		{
			return false;
		}
		if ($this->isFileRegistered($field, $fileId))
		{
			return true;
		}

		$fileInputUtility = FileInputUtility::instance();

		return $fileInputUtility->isAccessible()
			&& in_array(
				$fileId,
				$fileInputUtility->checkFiles(mb_strtolower($field->getName()) . '_uploader', [$fileId]),
				true,
			);
	}

	/** Adopts an authorized native pending source without consuming its PHOTO reservation. */
	public function adoptNativePhoto(string $nativeToken, string $uploadToken, array $context): Result
	{
		$authorization = (new PersonPhotoUploadToken())->verify($uploadToken, $context);
		if (!$authorization->isSuccess() || !Loader::includeModule('ui'))
		{
			return $this->photoStageDenied();
		}
		$options = ['uploadToken' => $uploadToken, 'context' => $context];
		$controller = new PersonPhotoTemporaryUploaderController($options);
		if ($controller->getOptions() !== $options)
		{
			return $this->photoStageDenied();
		}
		try
		{
			$pending = (new UI\FileUploader\Uploader($controller))->getPendingFiles([$nativeToken])->get($nativeToken);
		}
		catch (BadSignatureException)
		{
			return $this->photoStageDenied();
		}
		$fileId = $pending?->getFileId();
		if (!is_int($fileId) || $fileId <= 0)
		{
			return $this->photoStageDenied();
		}
		$file = \CFile::MakeFileArray($fileId);
		$path = is_array($file) ? ($file['tmp_name'] ?? '') : '';
		$size = is_string($path) && is_file($path) && is_readable($path) ? filesize($path) : false;
		if ($size === false || $size <= 0 || $size > 3145728
			|| (string)\CFile::CheckImageFile($file, 3145728) !== '')
		{
			return $this->photoStageDenied();
		}
		$data = $authorization->getData();
		$session = Application::getInstance()->getSession();
		$adoptions = $session->get(self::PHOTO_ADOPTION_SESSION_KEY) ?? [];
		foreach ($adoptions as $key => $adoption)
		{
			if (($adoption['expiresAt'] ?? 0) <= time())
			{
				unset($adoptions[$key]);
			}
		}
		$key = hash('sha256', $nativeToken);
		$adoption = ['fileId' => $fileId, 'controlId' => $data['controlId'], 'expiresAt' => $data['expiresAt']];
		if (isset($adoptions[$key]))
		{
			$stage = $this->verifyPhotoStage(
				$uploadToken, $context, $fileId, $data,
			);
			if ($adoptions[$key] !== $adoption || !$stage->isSuccess()
				|| ($stage->getData()['stage']['nativeToken'] ?? null) !== $nativeToken
				|| ($stage->getData()['stage']['nativeOptions'] ?? null) !== $options)
			{
				return $this->photoStageDenied();
			}
		}
		else
		{
			$stages = $session->get(self::PHOTO_STAGE_SESSION_KEY) ?? [];
			$stages[$context['cid']][$fileId] = [
				'tokenHash' => hash('sha256', $uploadToken),
				'controlId' => $data['controlId'],
				'draftKey' => $data['draftKey'],
				'expiresAt' => $data['expiresAt'],
				'nativeToken' => $nativeToken,
				'nativeOptions' => $options,
			];
			$session->set(self::PHOTO_STAGE_SESSION_KEY, $stages);
			$adoptions[$key] = $adoption;
		}
		$session->set(self::PHOTO_ADOPTION_SESSION_KEY, $adoptions);

		return (new Result())->setData([
			'fileId' => $fileId,
			'uploadToken' => $uploadToken,
			'context' => $context,
			'stagedPreviewUrl' => '/bitrix/services/main/ajax.php?' . http_build_query([
				'action' => 'crm.personphotoupload.stagedPreview',
				'uploadToken' => $uploadToken, 'context' => $context, 'fileId' => $fileId,
			]),
		]);
	}

	/** Checks one exact adopted stage against its signed context and native pending receipt. */
	public function verifyPhotoStage(string $token, array $context, mixed $id, array $target): Result
	{
		if (is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1 && (string)(int)$id === $id)
		{
			$id = (int)$id;
		}
		if (!is_int($id) || $id <= 0)
		{
			return $this->photoStageDenied();
		}
		$stages = \Bitrix\Main\Application::getInstance()->getSession()->get(self::PHOTO_STAGE_SESSION_KEY) ?? [];
		$stage = $stages[$context['cid'] ?? ''][$id] ?? null;
		if (!is_array($stage))
		{
			return $this->photoStageDenied();
		}

		return $this->verifyPhotoStageRecord($token, $context, $id, $target, $stage);
	}

	/** Restores only the original still-valid reservation, without replacing another stage. */
	public function restorePhotoStage(string $token, array $context, int $id, array $target, array $stage): bool
	{
		if (!$this->verifyPhotoStageRecord($token, $context, $id, $target, $stage)->isSuccess())
		{
			return false;
		}
		$session = \Bitrix\Main\Application::getInstance()->getSession();
		$stages = $session->get(self::PHOTO_STAGE_SESSION_KEY) ?? [];
		$current = $stages[$context['cid']][$id] ?? null;
		if ($current !== null && $current !== $stage)
		{
			return false;
		}
		$stages[$context['cid']][$id] = $stage;
		$session->set(self::PHOTO_STAGE_SESSION_KEY, $stages);

		return true;
	}

	/** Resolves a server-only native receipt and requires its exact positive source file. */
	public function getPhotoPendingFile(array $stage, int $fileId): ?UI\FileUploader\PendingFile
	{
		$token = $stage['nativeToken'] ?? null;
		$options = $stage['nativeOptions'] ?? null;
		if ($fileId <= 0 || !is_string($token) || $token === '' || !is_array($options) || $options === []
			|| !Loader::includeModule('ui'))
		{
			return null;
		}
		$controller = new PersonPhotoTemporaryUploaderController($options);
		if ($controller->getOptions() !== $options)
		{
			return null;
		}
		$pending = (new UI\FileUploader\Uploader($controller))->getPendingFiles([$token])->get($token);

		return $pending !== null && $pending->getFileId() === $fileId ? $pending : null;
	}

	private function verifyPhotoStageRecord(string $token, array $context, int $id, array $target, array $stage): Result
	{
		$authorization = (new PersonPhotoUploadToken())->verify($token, $context, $target);
		if (!$authorization->isSuccess())
		{
			return $authorization;
		}
		$data = $authorization->getData();
		if (
			($stage['tokenHash'] ?? null) !== hash('sha256', $token)
			|| ($stage['controlId'] ?? null) !== $data['controlId']
			|| ($stage['draftKey'] ?? null) !== $data['draftKey']
			|| ($stage['expiresAt'] ?? null) !== $data['expiresAt']
			|| $this->getPhotoPendingFile($stage, $id) === null
		)
		{
			return $this->photoStageDenied();
		}
		$factory = Container::getInstance()->getFactory($data['entityTypeId']);
		$field = $factory?->getFieldsCollection()->getField('PHOTO');
		if (!$field instanceof Field\Photo || !$field->isDiskManaged())
		{
			return $this->photoStageDenied();
		}
		$check = $this->checkFileById($field, $id);
		if (!$check->isSuccess())
		{
			return $check;
		}

		return (new Result())->setData(['fileId' => $id, 'target' => $data, 'stage' => $stage]);
	}

	private function photoStageDenied(): Result
	{
		return (new Result())->addError(new Error('PHOTO_FILE_NOT_ALLOWED', 'PHOTO_FILE_NOT_ALLOWED'));
	}

	/**
	 * Checks whether an existing file belongs to the CRM module.
	 *
	 * @param int $fileId
	 * @return bool
	 */
	public function isCrmModuleFile(int $fileId): bool
	{
		$file = $this->cfile::GetFileArray($fileId);

		return ($file['MODULE_ID'] ?? null) === 'crm';
	}

	/**
	 * Mark $fileId as successfully bind to some \Bitrix\Crm\Item
	 *
	 * @param int $fileId
	 * @return $this
	 */
	public function markFileAsPersistent(int $fileId): self
	{
		unset($this->files[$fileId]);

		return $this;
	}

	public function beginDeferredPersistentDeletions(): self
	{
		$this->deferredPersistentDeletionFrames[] = [];
		$this->deferPersistentDeletions = true;

		return $this;
	}

	public function commitDeferredPersistentDeletions(): self
	{
		$frame = array_pop($this->deferredPersistentDeletionFrames) ?? [];
		if ($this->deferredPersistentDeletionFrames !== [])
		{
			$parentFrameKey = array_key_last($this->deferredPersistentDeletionFrames);
			$this->deferredPersistentDeletionFrames[$parentFrameKey] += $frame;
			$this->deferredPersistentDeletions = $this->deferredPersistentDeletionFrames[0] ?? [];
			$this->deferPersistentDeletions = true;

			return $this;
		}

		$this->deferredPersistentDeletions = [];
		$this->deferPersistentDeletions = false;

		foreach ($frame as $fileId)
		{
			try
			{
				$this->cfile::Delete($fileId);
			}
			catch (\Throwable)
			{
				$this->markFileAsTemporary($fileId);
			}
		}

		return $this;
	}

	public function rollbackDeferredPersistentDeletions(): self
	{
		array_pop($this->deferredPersistentDeletionFrames);
		$this->deferredPersistentDeletions = $this->deferredPersistentDeletionFrames[0] ?? [];
		$this->deferPersistentDeletions = $this->deferredPersistentDeletionFrames !== [];

		return $this;
	}

	/**
	 * Delete all not bound files.
	 *
	 * @return $this
	 */
	public function deleteTemporaryFiles(): self
	{
		foreach ($this->files as $fileId)
		{
			try
			{
				$this->cfile::Delete($fileId);
				unset($this->files[$fileId]);
			}
			catch (\Throwable)
			{
			}
		}

		return $this;
	}

	/**
	 * Deletes a registered temporary file.
	 *
	 * @param int $fileId
	 * @return bool
	 */
	public function deleteTemporaryFile(int $fileId): bool
	{
		if (!isset($this->files[$fileId]))
		{
			return false;
		}

		$this->deleteFilePersistently($fileId);
		unset($this->files[$fileId]);

		return true;
	}

	final public function deleteFilePersistently(int $fileId): self
	{
		if ($this->deferPersistentDeletions)
		{
			$frameKey = array_key_last($this->deferredPersistentDeletionFrames);
			$this->deferredPersistentDeletionFrames[$frameKey][$fileId] = $fileId;
			$this->deferredPersistentDeletions = $this->deferredPersistentDeletionFrames[0] ?? [];

			return $this;
		}

		$this->cfile::Delete($fileId);

		return $this;
	}

	/**
	 * Returns site-relative path to a file with id $fileId. If file not found, returns null.
	 *
	 * @param int $fileId
	 * @return string|null
	 */
	final public function getFilePath(int $fileId): ?string
	{
		$path = $this->cfile::GetPath($fileId);

		return is_string($path) ? $path : null;
	}
}
