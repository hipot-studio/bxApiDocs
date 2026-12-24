<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\External\AiNode\FileUploader\OutputUploaderController;
use Bitrix\AiAssistant\External\AiNode\Repository\FileOutputRepository;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Sign\TimeSigner;
use Bitrix\Main\Web\Json;
use Bitrix\UI\FileUploader\ChunkFactory;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\ConfigurationValidator;
use Bitrix\UI\FileUploader\FileData;
use Bitrix\UI\FileUploader\TempFile;
use Bitrix\UI\FileUploader\TempFileTable;
use Bitrix\UI\FileUploader\UploadResult;
use Bitrix\UI\FileUploader\Uploader;
use Throwable;

final class FileOutputUploadService
{
	public const ERROR_INVALID_REQUEST = 'FILE_OUTPUT_INVALID_REQUEST';
	public const ERROR_FORBIDDEN = 'FILE_OUTPUT_FORBIDDEN';
	public const ERROR_CONFLICT = 'FILE_OUTPUT_CONFLICT';
	public const ERROR_EXPIRED = 'FILE_OUTPUT_EXPIRED';
	public const ERROR_LIMIT = 'FILE_OUTPUT_LIMIT';
	public const ERROR_REJECTED = 'FILE_OUTPUT_REJECTED';
	public const ERROR_STORAGE = 'FILE_OUTPUT_STORAGE';

	private const RECEIPT_SALT = 'aiassistant.node.output.file.receipt';
	private const MAX_FILE_SIZE = 50 * 1024 * 1024;
	private const MAX_TOTAL_SIZE = 200 * 1024 * 1024;
	private const MAX_FILES = 10;

	public function __construct(
		private readonly FileOutputRepository $repository,
		private readonly TimeSigner $receiptSigner = new TimeSigner(),
	)
	{
		Loader::requireModule('ui');
	}

	public static function createDefaultPolicy(): array
	{
		Loader::requireModule('ui');

		$configuration = new Configuration();
		$uiMaxFileSize = $configuration->getMaxFileSize();
		$maxFileSize = $uiMaxFileSize === null
			? self::MAX_FILE_SIZE
			: min(self::MAX_FILE_SIZE, $uiMaxFileSize);
		$chunkMaxSize = Configuration::getChunkMaxSize();
		if ($chunkMaxSize <= 0)
		{
			$chunkMaxSize = $maxFileSize;
		}

		return [
			'minFileSize' => $configuration->getMinFileSize(),
			'maxFileSize' => $maxFileSize,
			'maxTotalSize' => self::MAX_TOTAL_SIZE,
			'maxFiles' => self::MAX_FILES,
			'maxChunkSize' => min($chunkMaxSize, $maxFileSize),
			'acceptOnlyImages' => $configuration->shouldAcceptOnlyImages(),
			'imageMinFileSize' => $configuration->getImageMinFileSize(),
			'imageMaxFileSize' => $configuration->getImageMaxFileSize(),
			'imageMinWidth' => $configuration->getImageMinWidth(),
			'imageMinHeight' => $configuration->getImageMinHeight(),
			'imageMaxWidth' => $configuration->getImageMaxWidth(),
			'imageMaxHeight' => $configuration->getImageMaxHeight(),
			'treatOversizeImageAsFile' => $configuration->shouldTreatOversizeImageAsFile(),
			'ignoreUnknownImageTypes' => $configuration->getIgnoreUnknownImageTypes(),
			'acceptedFileTypes' => $configuration->getAcceptedFileTypes(),
			'ignoredFileNames' => $configuration->getIgnoredFileNames(),
		];
	}

	public function prepare(array $request, array $authorization): Result
	{
		$runResult = $this->authorize((string)($request['runId'] ?? ''), $authorization);
		if (!$runResult->isSuccess())
		{
			return $runResult;
		}
		$run = $runResult->getData()['run'];
		$policy = $this->policyFromRun($run);

		try
		{
			$manifest = $this->repository->normalizeManifest($request['files'] ?? []);
		}
		catch (Throwable $exception)
		{
			return $this->failure(self::ERROR_INVALID_REQUEST, $exception->getMessage(), 400);
		}
		$validation = $this->validateManifestPolicy($manifest, $policy);
		if (!$validation->isSuccess())
		{
			return $validation;
		}

		$prepareResult = $this->repository->prepare(
			(string)$run['ID'],
			(int)$authorization['actorId'],
			$manifest,
		);
		if (!$prepareResult->isSuccess())
		{
			$message = implode('; ', $prepareResult->getErrorMessages());

			return $this->failure(
				str_contains($message, 'expired') ? self::ERROR_EXPIRED : self::ERROR_CONFLICT,
				$message,
				str_contains($message, 'expired') ? 410 : 409,
			);
		}

		$data = $prepareResult->getData();
		$files = [];
		foreach ($data['artifacts'] as $artifact)
		{
			$status = $this->buildArtifactStatus($data['run'], $artifact, $policy);
			if (!$status->isSuccess())
			{
				return $status;
			}
			$files[] = $status->getData();
		}

		return (new Result())->setData([
			'runId' => (string)$run['ID'],
			'batchId' => (string)$data['batchId'],
			'limits' => $policy,
			'files' => $files,
		]);
	}

	public function upload(HttpRequest $request, array $authorization): Result
	{
		$runId = (string)$request->getQuery('runId');
		$artifactId = strtolower((string)$request->getQuery('artifactId'));
		$runResult = $this->authorize($runId, $authorization);
		if (!$runResult->isSuccess())
		{
			return $runResult;
		}
		$run = $runResult->getData()['run'];
		$artifact = $this->repository->getArtifact($runId, $artifactId);
		if ($artifact === null || (string)$run['BATCH_ID'] === '')
		{
			return $this->failure(self::ERROR_INVALID_REQUEST, 'Unknown file output artifact.', 400);
		}
		$policy = $this->policyFromRun($run);
		$contentLength = $request->getHeader('Content-Length');
		if ($contentLength === null || (int)$contentLength < 0)
		{
			return $this->failure(self::ERROR_INVALID_REQUEST, 'Invalid upload content length.', 400);
		}
		if ((int)$contentLength > (int)$policy['maxChunkSize'])
		{
			return $this->failure(self::ERROR_LIMIT, 'Upload chunk is too large.', 413);
		}
		$decodedName = urldecode((string)$request->getHeader('X-Upload-Content-Name'));
		if ($decodedName !== (string)$artifact['NAME'])
		{
			return $this->failure(self::ERROR_INVALID_REQUEST, 'Upload filename does not match the manifest.', 400);
		}

		$controller = $this->createUploaderController($run, $artifact, $policy);
		$uploader = new Uploader($controller);
		$token = $this->restoreUploaderToken($uploader, (string)($artifact['TEMP_GUID'] ?? ''));
		$chunkResult = ChunkFactory::createFromRequest($request);
		if (!$chunkResult->isSuccess())
		{
			return $this->uploaderFailure($chunkResult);
		}

		$chunk = $chunkResult->getData()['chunk'];
		if ($token !== null && $chunk->isFirst())
		{
			$status = $uploader->getStatus($token);
			if (!$status->isSuccess())
			{
				return $this->uploaderFailure($status);
			}
			$endOffset = $chunk->getEndRange() ?? ($chunk->getSize() - 1);
			if ($status->isDone() || $status->getReceivedSize() > $endOffset)
			{
				return $this->buildArtifactStatus($run, $artifact, $policy);
			}

			return $this->failure(self::ERROR_CONFLICT, 'Upload offset conflicts with stored bytes.', 409);
		}
		if ($token === null && !$chunk->isFirst())
		{
			return $this->failure(self::ERROR_CONFLICT, 'Upload does not start at the expected offset.', 409);
		}

		$uploadResult = $uploader->upload($chunk, $token);
		if (!$uploadResult->isSuccess())
		{
			return $this->uploaderFailure($uploadResult);
		}

		$artifact = $this->repository->getArtifact($runId, $artifactId);
		if ($artifact === null)
		{
			return $this->failure(self::ERROR_STORAGE, 'Uploaded artifact state is unavailable.', 503);
		}

		return $this->buildArtifactStatus($run, $artifact, $policy);
	}

	public function status(array $request, array $authorization): Result
	{
		$runId = (string)($request['runId'] ?? '');
		$artifactId = strtolower((string)($request['artifactId'] ?? ''));
		$runResult = $this->authorize($runId, $authorization);
		if (!$runResult->isSuccess())
		{
			return $runResult;
		}
		$run = $runResult->getData()['run'];
		$artifact = $this->repository->getArtifact($runId, $artifactId);
		if ($artifact === null)
		{
			return $this->failure(self::ERROR_INVALID_REQUEST, 'Unknown file output artifact.', 400);
		}

		return $this->buildArtifactStatus($run, $artifact, $this->policyFromRun($run));
	}

	public function verifyReceipt(string $receipt): array
	{
		$data = Json::decode($this->receiptSigner->unsign($receipt, self::RECEIPT_SALT));
		if (!is_array($data))
		{
			throw new \InvalidArgumentException('Invalid file output receipt.');
		}

		return $data;
	}

	private function authorize(string $runId, array $authorization): Result
	{
		$run = $runId === '' ? null : $this->repository->getRun($runId);
		if (
			$run === null
			|| !hash_equals((string)($authorization['runId'] ?? ''), $runId)
			|| (int)($authorization['actorId'] ?? 0) !== (int)$run['ACTOR_ID']
			|| !hash_equals((string)$run['CAPABILITY_NONCE'], (string)($authorization['nonce'] ?? ''))
			|| (int)($authorization['deadlineAt'] ?? 0) !== (int)$run['DEADLINE_AT']
		)
		{
			return $this->failure(self::ERROR_FORBIDDEN, 'File output permission does not match the run.', 403);
		}
		if (
			(int)$run['DEADLINE_AT'] < time()
				|| in_array((string)$run['STATE'], [
					FileOutputRepository::RUN_FAILED,
					FileOutputRepository::RUN_CLAIMED,
			], true)
		)
		{
			return $this->failure(self::ERROR_EXPIRED, 'File output permission has expired.', 410);
		}

		return (new Result())->setData(['run' => $run]);
	}

	private function validateManifestPolicy(array $manifest, array $policy): Result
	{
		if (count($manifest) > (int)$policy['maxFiles'])
		{
			return $this->failure(self::ERROR_LIMIT, 'File output count exceeds the limit.', 413);
		}
		$totalSize = 0;
		$configuration = $this->createConfiguration($policy);
		$validator = new ConfigurationValidator($configuration);
		foreach ($manifest as $file)
		{
			$totalSize += $file['size'];
			$validation = $validator->validateFileData(
				new FileData($file['name'], $file['mimeType'], $file['size']),
			);
			if (!$validation->isSuccess())
			{
				return $this->failure(
					$this->hasSizeError($validation) ? self::ERROR_LIMIT : self::ERROR_REJECTED,
					implode('; ', $validation->getErrorMessages()),
					$this->hasSizeError($validation) ? 413 : 422,
				);
			}
		}
		if ($totalSize > (int)$policy['maxTotalSize'])
		{
			return $this->failure(self::ERROR_LIMIT, 'File output total size exceeds the limit.', 413);
		}

		return new Result();
	}

	private function buildArtifactStatus(array $run, array $artifact, array $policy): Result
	{
		$state = (string)$artifact['STATE'];
		if ($state === FileOutputRepository::ARTIFACT_FAILED)
		{
			return $this->failure(self::ERROR_REJECTED, 'Uploaded file did not pass validation.', 422);
		}

		$receivedBytes = 0;
		if ($state === FileOutputRepository::ARTIFACT_READY)
		{
			$receivedBytes = (int)$artifact['SIZE_BYTES'];
		}
		elseif ((string)($artifact['TEMP_GUID'] ?? '') !== '')
		{
			$controller = $this->createUploaderController($run, $artifact, $policy);
			$uploader = new Uploader($controller);
			$token = $this->restoreUploaderToken($uploader, (string)$artifact['TEMP_GUID']);
			if ($token === null)
			{
				return $this->failure(self::ERROR_STORAGE, 'Temporary upload state is unavailable.', 503);
			}
			$status = $uploader->getStatus($token);
			if (!$status->isSuccess())
			{
				return $this->uploaderFailure($status);
			}
			$receivedBytes = $status->getReceivedSize();
			if ($status->isDone() && $state === FileOutputRepository::ARTIFACT_UPLOADING)
			{
				$recoveryResult = new UploadResult();
				$recoveryResult->setFileInfo($status->getFileInfo());
				$controller->onUploadComplete($recoveryResult);
				if (!$recoveryResult->isSuccess())
				{
					return $this->failure(
						self::ERROR_REJECTED,
						implode('; ', $recoveryResult->getErrorMessages()),
						422,
					);
				}
				$artifact = $this->repository->getArtifact(
					(string)$run['ID'],
					(string)$artifact['ARTIFACT_ID'],
				);
				if ($artifact === null)
				{
					return $this->failure(self::ERROR_STORAGE, 'Uploaded artifact state is unavailable.', 503);
				}
				$state = (string)$artifact['STATE'];
			}
		}

		return (new Result())->setData([
			'artifactId' => (string)$artifact['ARTIFACT_ID'],
			'state' => $state,
			'receivedBytes' => $receivedBytes,
			'receipt' => $state === FileOutputRepository::ARTIFACT_READY
				? $this->createReceipt($run, $artifact)
				: null,
		]);
	}

	private function createReceipt(array $run, array $artifact): string
	{
		return $this->receiptSigner->sign(Json::encode([
			'runId' => (string)$run['ID'],
			'artifactId' => (string)$artifact['ARTIFACT_ID'],
			'batchId' => (string)$run['BATCH_ID'],
			'size' => (int)$artifact['SIZE_BYTES'],
			'sha256' => (string)$artifact['SHA256'],
		]), (int)$run['DEADLINE_AT'], self::RECEIPT_SALT);
	}

	private function createUploaderController(array $run, array $artifact, array $policy): OutputUploaderController
	{
		return new OutputUploaderController([
			'runId' => (string)$run['ID'],
			'artifactId' => (string)$artifact['ARTIFACT_ID'],
			'batchId' => (string)$run['BATCH_ID'],
			'policy' => $policy,
		], $this->repository);
	}

	private function restoreUploaderToken(Uploader $uploader, string $guid): ?string
	{
		if ($guid === '')
		{
			return null;
		}
		$tempFile = TempFileTable::query()
			->setSelect(['*'])
			->where('GUID', $guid)
			->setLimit(1)
			->fetchObject()
		;

		return $tempFile instanceof TempFile ? $uploader->generateToken($tempFile) : null;
	}

	private function policyFromRun(array $run): array
	{
		return array_replace(self::createDefaultPolicy(), $this->repository->decodePolicy($run));
	}

	private function createConfiguration(array $policy): Configuration
	{
		$configuration = new Configuration([
			'maxFileSize' => (int)$policy['maxFileSize'],
			'minFileSize' => (int)$policy['minFileSize'],
			'imageMinWidth' => (int)$policy['imageMinWidth'],
			'imageMinHeight' => (int)$policy['imageMinHeight'],
			'imageMaxWidth' => (int)$policy['imageMaxWidth'],
			'imageMaxHeight' => (int)$policy['imageMaxHeight'],
			'imageMaxFileSize' => $policy['imageMaxFileSize'],
			'imageMinFileSize' => (int)$policy['imageMinFileSize'],
			'ignoredFileNames' => (array)$policy['ignoredFileNames'],
			'ignoreUnknownImageTypes' => (bool)$policy['ignoreUnknownImageTypes'],
			'treatOversizeImageAsFile' => (bool)$policy['treatOversizeImageAsFile'],
		]);
		if ($policy['acceptOnlyImages'])
		{
			$configuration->setAcceptOnlyImages();
		}
		else
		{
			$configuration->setAcceptedFileTypes((array)$policy['acceptedFileTypes']);
		}

		return $configuration;
	}

	private function uploaderFailure(Result $result): Result
	{
		$message = implode('; ', $result->getErrorMessages());
		$lower = strtolower($message);
		if (str_contains($lower, 'size') || str_contains($lower, 'large') || str_contains($lower, 'quota'))
		{
			return $this->failure(self::ERROR_LIMIT, $message, 413);
		}

		return $this->failure(self::ERROR_REJECTED, $message, 422);
	}

	private function hasSizeError(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if (str_contains(strtolower((string)$error->getCode()), 'size'))
			{
				return true;
			}
		}

		return false;
	}

	private function failure(string $code, string $message, int $httpStatus): Result
	{
		return (new Result())->addError(new Error($message, $code, ['httpStatus' => $httpStatus]));
	}
}
