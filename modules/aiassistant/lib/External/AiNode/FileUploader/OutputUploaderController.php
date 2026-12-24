<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\FileUploader;

use Bitrix\AiAssistant\External\AiNode\Repository\FileOutputRepository;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\MimeType;
use Bitrix\UI\FileUploader\CanUploadResult;
use Bitrix\UI\FileUploader\CommitOptions;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\Contracts\CustomFingerprint;
use Bitrix\UI\FileUploader\FileOwnershipCollection;
use Bitrix\UI\FileUploader\UploaderController;
use Bitrix\UI\FileUploader\UploadRequest;
use Bitrix\UI\FileUploader\UploadResult;

final class OutputUploaderController extends UploaderController implements CustomFingerprint
{
	private const STORED_NAME_SUFFIX = '.download';
	private const MAX_FILENAME_BYTES = 255;
	private const BROWSER_ACTIVE_EXTENSIONS = [
		'css', 'cjs', 'htm', 'html', 'js', 'mjs', 'shtml', 'svg', 'svgz', 'xht', 'xhtml', 'xml', 'xsl', 'xslt',
	];
	private const BROWSER_ACTIVE_MIME_TYPES = [
		'application/ecmascript',
		'application/javascript',
		'application/x-javascript',
		'application/xhtml+xml',
		'application/xml',
		'application/xslt+xml',
		'image/svg+xml',
		'text/css',
		'text/ecmascript',
		'text/html',
		'text/javascript',
		'text/xml',
		'text/xsl',
	];

	private readonly FileOutputRepository $repository;
	private readonly OutputFileValidator $fileValidator;

	public function __construct(
		array $options,
		FileOutputRepository $repository,
		?OutputFileValidator $fileValidator = null,
	)
	{
		$this->repository = $repository;
		$this->fileValidator = $fileValidator ?? new OutputFileValidator();
		parent::__construct($this->normalizeOptions($options));
	}

	public function isAvailable(): bool
	{
		return true;
	}

	public function getConfiguration(): Configuration
	{
		$policy = $this->options['policy'];
		$configuration = new Configuration([
			'maxFileSize' => $policy['maxFileSize'],
			'minFileSize' => $policy['minFileSize'],
			'imageMinWidth' => $policy['imageMinWidth'],
			'imageMinHeight' => $policy['imageMinHeight'],
			'imageMaxWidth' => $policy['imageMaxWidth'],
			'imageMaxHeight' => $policy['imageMaxHeight'],
			'imageMaxFileSize' => $policy['imageMaxFileSize'],
			'imageMinFileSize' => $policy['imageMinFileSize'],
			'ignoredFileNames' => $policy['ignoredFileNames'],
			'ignoreUnknownImageTypes' => $policy['ignoreUnknownImageTypes'],
			'treatOversizeImageAsFile' => $policy['treatOversizeImageAsFile'],
		]);
		if ($policy['acceptOnlyImages'])
		{
			$configuration->setAcceptOnlyImages();
		}
		else
		{
			$configuration->setAcceptedFileTypes($policy['acceptedFileTypes']);
		}

		return $configuration;
	}

	public function getCommitOptions(): CommitOptions
	{
		return new CommitOptions([
			'moduleId' => 'aiassistant',
			'savePath' => 'aiassistant/bizproc_generated',
			'skipExtension' => true,
		]);
	}

	public function canUpload(?UploadRequest $uploadRequest = null): bool|CanUploadResult
	{
		$artifact = $this->repository->getArtifact($this->options['runId'], $this->options['artifactId']);
		$run = $this->repository->getRun($this->options['runId']);
		if (
			$artifact === null
			|| $run === null
			|| (string)$run['BATCH_ID'] !== $this->options['batchId']
			|| (int)$run['DEADLINE_AT'] < time()
			|| !in_array((string)$artifact['STATE'], [
				FileOutputRepository::ARTIFACT_RESERVED,
				FileOutputRepository::ARTIFACT_UPLOADING,
			], true)
		)
		{
			return false;
		}

		if (
			$uploadRequest !== null
			&& (
				$uploadRequest->getName() !== (string)$artifact['NAME']
				|| $uploadRequest->getContentType() !== (string)$artifact['MIME_TYPE']
			)
		)
		{
			return CanUploadResult::reject();
		}

		return true;
	}

	public function canView(): bool
	{
		return false;
	}

	public function verifyFileOwner(FileOwnershipCollection $files): void
	{
	}

	public function canRemove(): bool
	{
		return false;
	}

	public function onUploadStart(UploadResult $uploadResult): void
	{
		$tempFile = $uploadResult->getTempFile();
		if ($tempFile === null)
		{
			$uploadResult->addError(new Error('Temporary file mapping is unavailable.'));

			return;
		}
		if ($this->isBrowserActive($tempFile->getFilename(), $tempFile->getMimetype()))
		{
			$tempFile->setFilename(
				mb_strcut(
					$tempFile->getFilename(),
					0,
					self::MAX_FILENAME_BYTES - strlen(self::STORED_NAME_SUFFIX),
					'UTF-8',
				) . self::STORED_NAME_SUFFIX,
			);
			$saveResult = $tempFile->save();
			if (!$saveResult->isSuccess())
			{
				$uploadResult->addErrors($saveResult->getErrors());

				return;
			}
		}

		$result = $this->repository->setArtifactTempGuid(
			$this->options['runId'],
			$this->options['artifactId'],
			$this->options['batchId'],
			(string)$tempFile->getGuid(),
		);
		if (!$result->isSuccess())
		{
			$uploadResult->addErrors($result->getErrors());
		}
	}

	public function onUploadComplete(UploadResult $uploadResult): void
	{
		$fileId = $uploadResult->getFileInfo()?->getFileId() ?? 0;
		$file = $fileId > 0 ? \CFile::MakeFileArray($fileId) : null;
		$path = is_array($file) ? (string)($file['tmp_name'] ?? '') : '';
		$artifact = $this->repository->getArtifact($this->options['runId'], $this->options['artifactId']);
		$validation = $artifact === null
			? (new Result())->addError(new Error('Uploaded file manifest is unavailable.'))
			: $this->fileValidator->validate($artifact, $path, $this->getConfiguration());
		if (!$validation->isSuccess())
		{
			$this->repository->markArtifactFailed(
				$this->options['runId'],
				$this->options['artifactId'],
				$this->options['batchId'],
				$fileId > 0 ? $fileId : null,
			);
			$uploadResult->addErrors($validation->getErrors());

			return;
		}

		$result = $this->repository->markArtifactReady(
			$this->options['runId'],
			$this->options['artifactId'],
			$this->options['batchId'],
			$fileId,
		);
		if (!$result->isSuccess())
		{
			$uploadResult->addErrors($result->getErrors());
		}
	}

	public function getFingerprint(): string
	{
		return hash('sha256', implode("\0", [
			'aiassistant.node.file.output',
			$this->options['runId'],
			$this->options['artifactId'],
			$this->options['batchId'],
		]));
	}

	private function isBrowserActive(string $filename, string $mimeType): bool
	{
		return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::BROWSER_ACTIVE_EXTENSIONS, true)
			|| in_array(MimeType::normalize($mimeType), self::BROWSER_ACTIVE_MIME_TYPES, true);
	}

	private function normalizeOptions(array $options): array
	{
		$normalized = [
			'runId' => (string)($options['runId'] ?? ''),
			'artifactId' => (string)($options['artifactId'] ?? ''),
			'batchId' => (string)($options['batchId'] ?? ''),
			'policy' => is_array($options['policy'] ?? null) ? $options['policy'] : [],
		];
		if (
			$normalized['runId'] === ''
			|| preg_match('/^[a-f0-9]{64}$/D', $normalized['artifactId']) !== 1
			|| preg_match('/^[a-f0-9]{64}$/D', $normalized['batchId']) !== 1
			|| $normalized['policy'] === []
		)
		{
			throw new \InvalidArgumentException('Invalid file output uploader options.');
		}

		return $normalized;
	}
}
