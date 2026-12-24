<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Error;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\Model\OfficeModel;
use Bitrix\StaffTrack\Access\OfficeAccessController;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Internal\Integration\Disk\Office\UploadController;
use Bitrix\StaffTrack\Internal\Repository\OfficePhotoRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\PhotoService;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\ConfigurationValidator;
use Bitrix\UI\FileUploader\FileData;
use CFile;

class AddPhotoFromFile
{
	private const UPLOAD_SUBDIR = 'stafftrack/office_photo';
	private const MIME_LINE_LENGTH = 76;

	protected OfficeRepository $officeRepository;
	protected OfficePhotoRepository $officePhotoRepository;
	protected PhotoService $photoService;

	public function __construct(protected readonly int $userId)
	{
		$this->init();
	}

	protected function init(): void
	{
		$this->officeRepository = new OfficeRepository();
		$this->officePhotoRepository = new OfficePhotoRepository();
		$this->photoService = new PhotoService();
	}

	public function execute(int $officeId, string $fileName, string $base64): Result
	{
		$result = new Result();

		if ($officeId <= 0 || $this->officeRepository->getById($officeId) === null)
		{
			return $result->addError(new Error('Office not found', OfficeErrorCode::NOT_FOUND));
		}

		if (!$this->hasUpdateAccess($officeId))
		{
			return $result->addError(
				new Error('Access to the office directory denied', OfficeErrorCode::ACCESS_DENIED),
			);
		}

		if (!Loader::includeModule('ui'))
		{
			return $result->addError($this->getSaveFailedError());
		}

		$file = $this->readImage($fileName, $base64);
		if ($file === null)
		{
			return $result->addError($this->getInvalidFileError());
		}

		if ($this->officePhotoRepository->countByOfficeId($officeId) >= PhotoService::MAX_PHOTOS)
		{
			return $result->addError(new Error(
				'An office holds no more than ' . PhotoService::MAX_PHOTOS . ' photos',
				OfficeErrorCode::PHOTO_LIMIT_REACHED,
			));
		}

		return $this->store($officeId, $file);
	}

	protected function hasUpdateAccess(int $officeId): bool
	{
		return OfficeAccessController::getInstance($this->userId)
			->check(OfficeAction::UPDATE, OfficeModel::createFromId($officeId))
		;
	}

	private function getUploadConfiguration(): Configuration
	{
		return (new UploadController([]))->getConfiguration();
	}

	/**
	 * @return array{name: string, type: string, content: string}|null
	 */
	private function readImage(string $fileName, string $base64): ?array
	{
		$configuration = $this->getUploadConfiguration();
		if ($this->exceedsEncodedLimit($base64, (int)$configuration->getMaxFileSize()))
		{
			return null;
		}

		$name = trim(Path::getName(str_replace('\\', '/', $fileName)));
		$content = base64_decode($base64, true);
		if ($name === '' || $content === false || $content === '')
		{
			return null;
		}

		$imageInfo = @getimagesizefromstring($content);
		if ($imageInfo === false || empty($imageInfo['mime']))
		{
			return null;
		}

		$type = (string)$imageInfo['mime'];
		if (!CFile::IsImage($name, $type))
		{
			return null;
		}

		$fileData = new FileData($name, $type, strlen($content));
		if (!(new ConfigurationValidator($configuration))->validateFileData($fileData)->isSuccess())
		{
			return null;
		}

		$fileData->setWidth((int)$imageInfo[0]);
		$fileData->setHeight((int)$imageInfo[1]);
		if (!$configuration->validateImage($fileData)->isSuccess())
		{
			return null;
		}

		return [
			'name' => $name,
			'type' => $type,
			'content' => $content,
		];
	}

	private function exceedsEncodedLimit(string $base64, int $maxFileSize): bool
	{
		if ($maxFileSize <= 0)
		{
			return false;
		}

		$maxEncodedLength = (int)ceil($maxFileSize / 3) * 4;
		$maxLineBreaksLength = (int)ceil($maxEncodedLength / self::MIME_LINE_LENGTH) * 2;

		return strlen($base64) > $maxEncodedLength + $maxLineBreaksLength;
	}

	/**
	 * @param array{name: string, type: string, content: string} $file
	 */
	private function store(int $officeId, array $file): Result
	{
		$result = new Result();

		try
		{
			$fileId = $this->saveFile($file);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure(__FUNCTION__, $this->describeThrowable($exception));

			return $result->addError($this->getSaveFailedError());
		}

		if ($fileId <= 0)
		{
			return $result->addError($this->getSaveFailedError());
		}

		try
		{
			$addResult = $this->photoService->addStoredFile($officeId, $fileId, $this->userId);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure(__FUNCTION__, $this->describeThrowable($exception));

			return $result->addError($this->getSaveFailedError());
		}

		if (!$addResult->isSuccess())
		{
			$this->deleteFile($fileId);

			return $result->addErrors($addResult->getErrors());
		}

		return $result->setData(['photos' => $addResult->getData()['photos']]);
	}

	/**
	 * @param array{name: string, type: string, content: string} $file
	 */
	protected function saveFile(array $file): int
	{
		return (int)CFile::SaveFile(
			[
				'name' => $file['name'],
				'type' => $file['type'],
				'size' => strlen($file['content']),
				'content' => $file['content'],
				'MODULE_ID' => 'stafftrack',
			],
			self::UPLOAD_SUBDIR,
		);
	}

	private function deleteFile(int $fileId): void
	{
		if ($fileId <= 0)
		{
			return;
		}

		try
		{
			CFile::Delete($fileId);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure(__FUNCTION__, $this->describeThrowable($exception));
		}
	}

	private function getInvalidFileError(): Error
	{
		return new Error(
			'The photo must be an image file of an accepted type and size',
			OfficeErrorCode::INVALID_PHOTO_FILE,
		);
	}

	private function getSaveFailedError(): Error
	{
		return new Error('Failed to save the photos of the office', PhotoService::ERROR_SAVE_FAILED);
	}

	private function describeThrowable(\Throwable $exception): string
	{
		return $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine();
	}

	private function logFailure(string $operation, string $reason): void
	{
		AddMessage2Log(static::class . '::' . $operation . ' failed: ' . $reason, 'stafftrack');
	}
}
