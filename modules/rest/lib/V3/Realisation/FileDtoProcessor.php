<?php

namespace Bitrix\Rest\V3\Realisation;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\SystemException;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\DtoField;
use Bitrix\Rest\V3\Dto\TypeHelper;
use Bitrix\Rest\V3\Exception\Validation\InvalidFileException;
use Bitrix\Rest\V3\Realisation\Dto\FileDto;
use Bitrix\UI\FileUploader\ChunkFactory;
use Bitrix\UI\FileUploader\FileDataFactory;
use Bitrix\UI\FileUploader\PendingFile;
use Bitrix\UI\FileUploader\PendingFileCollection;
use Bitrix\UI\FileUploader\TempFileTable;
use Bitrix\UI\FileUploader\Uploader;
use Bitrix\UI\FileUploader\UploaderController;
use Bitrix\UI\FileUploader\ConfigurationValidator;
use Bitrix\UI\FileUploader\UploaderError;

final class FileDtoProcessor
{
	public readonly Uploader $uploader;
	public readonly ConfigurationValidator $configurationValidator;

	/** @var array<string, int> upload token => file id */
	private array $pendingUploads = [];

	public function __construct(UploaderController $controller)
	{
		$this->uploader = new Uploader($controller);
		$this->configurationValidator = new ConfigurationValidator($controller->getConfiguration());
	}

	/**
	 * Releasing the processor makes its uploads persistent. A consumer that may still drop an upload
	 * settles it itself through the uploader and keeps the processor until then.
	 */
	public function __destruct()
	{
		if ($this->pendingUploads === [])
		{
			return;
		}

		try
		{
			$tokens = $this->getTemporaryUploadTokens();
			if ($tokens === [])
			{
				return;
			}

			$pendingFiles = $this->uploader->getPendingFiles($tokens);
			$pendingFiles->makePersistent();
			$this->logRefusedFiles($pendingFiles);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	public function processDto(Dto $dto): void
	{
		if ($dto instanceof FileDto)
		{
			$this->processFileDto($dto);
			return;
		}

		/** @var DtoField $field */
		foreach ($dto->getFields() as $field)
		{
			if (!$field->isInitialized())
			{
				continue;
			}

			if ($field->getValue() === null)
			{
				continue;
			}

			if ($field->getPropertyType() === DtoCollection::class)
			{
				foreach ($field->getValue() as $valueItem)
				{
					$this->processDto($valueItem);
				}
				continue;
			}

			if ($field->getPropertyType() instanceof FileDto)
			{
				$this->processFileDto($field->getValue());
				continue;
			}

			if (TypeHelper::isDto($field->getPropertyType()))
			{
				$this->processDto($field->getValue());
				continue;
			}
		}
	}

	protected function processFileDto(FileDto $dto): void
	{
		if (!isset($dto->upload))
		{
			return;
		}

		if ($dto->upload->getFields()['url']->isInitialized()) // upload by url
		{
			$fileDataResult = FileDataFactory::createFromUrl($dto->upload->url, $dto->upload->name);
			if (!$fileDataResult->isSuccess())
			{
				throw new InvalidFileException($fileDataResult->getErrors());
			}
			$fileData = $fileDataResult->getData()['fileData'] ?? null;
			if ($fileData === null)
			{
				throw new InvalidFileException([new Error('File data could not be retrieved from the provided URL.')]);
			}
			$fileDataValidationResult = $this->configurationValidator->validateFileData($fileData);
			if (!$fileDataValidationResult->isSuccess())
			{
				throw new InvalidFileException($fileDataValidationResult->getErrors());
			}
			$chunkResult = ChunkFactory::createFromUrl($dto->upload->url, $dto->upload->name);
		}
		else // upload by base64
		{
			$fileDataResult = FileDataFactory::createFromBase64($dto->upload->data, $dto->upload->name);
			if (!$fileDataResult->isSuccess())
			{
				throw new InvalidFileException($fileDataResult->getErrors());
			}
			$fileData = $fileDataResult->getData()['fileData'] ?? null;
			if ($fileData === null)
			{
				throw new InvalidFileException([new Error('File data could not be retrieved from the provided Base64.')]);
			}
			$fileDataValidationResult = $this->configurationValidator->validateFileData($fileData);
			if (!$fileDataValidationResult->isSuccess())
			{
				throw new InvalidFileException($fileDataValidationResult->getErrors());
			}
			$chunkResult = ChunkFactory::createFromBase64($dto->upload->data, $dto->upload->name);
		}
		if (!$chunkResult->isSuccess())
		{
			throw new InvalidFileException($chunkResult->getErrors());
		}
		$chunk = $chunkResult->getData()['chunk'] ?? null;
		if ($chunk === null)
		{
			throw new InvalidFileException([new Error('Chunk could not be retrieved')]);
		}

		$chunkValidateResult = $this->configurationValidator->validateChunk($chunk);
		if (!$chunkValidateResult->isSuccess())
		{
			throw new InvalidFileException($chunkValidateResult->getErrors());
		}

		$uploadResult = $this->uploader->upload($chunk);
		if (!$uploadResult->isSuccess())
		{
			throw new InvalidFileException($uploadResult->getErrors());
		}
		$dto->upload->setResult($uploadResult);
		$dto->id = $uploadResult->getFileInfo()->getFileId();
		$dto->url = $uploadResult->getFileInfo()->getDownloadUrl();
		$this->pendingUploads[$uploadResult->getToken()] = $uploadResult->getFileInfo()->getFileId();
	}

	/**
	 * A consumer may settle the uploads itself and keep the processor until then; one query drops those,
	 * since resolving a token costs a query of its own.
	 *
	 * @return list<string>
	 */
	private function getTemporaryUploadTokens(): array
	{
		$rows = TempFileTable::query()
			->setSelect(['FILE_ID'])
			->whereIn('FILE_ID', array_values($this->pendingUploads))
			->fetchAll()
		;
		$temporaryFileIds = array_fill_keys(array_map('intval', array_column($rows, 'FILE_ID')), true);

		$tokens = [];
		foreach ($this->pendingUploads as $token => $fileId)
		{
			if (isset($temporaryFileIds[$fileId]))
			{
				$tokens[] = (string)$token;
			}
		}

		return $tokens;
	}

	private function logRefusedFiles(PendingFileCollection $pendingFiles): void
	{
		/** @var PendingFile $pendingFile */
		foreach ($pendingFiles as $pendingFile)
		{
			foreach ($pendingFile->getErrors() as $error)
			{
				// The consumer has already made the upload persistent or removed it.
				if ($error->getCode() === UploaderError::UNKNOWN_TOKEN)
				{
					continue;
				}

				$fileId = $this->pendingUploads[$pendingFile->getId()];
				Application::getInstance()->getExceptionHandler()->writeToLog(
					new SystemException("Uploaded file {$fileId} was not made persistent: {$error->getCode()}."),
				);
			}
		}
	}
}