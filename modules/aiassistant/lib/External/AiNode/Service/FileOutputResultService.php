<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\External\AiNode\Repository\FileOutputRepository;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\UI\FileUploader\TempFile;
use Bitrix\UI\FileUploader\TempFileTable;
use Closure;
use RuntimeException;
use Throwable;

final class FileOutputResultService
{
	private readonly FileOutputRepository $repository;
	private ?FileOutputUploadService $uploadService;
	private readonly Closure $runUpdater;
	private readonly Closure $fileLoader;
	private readonly Closure $tempFileLoader;
	private readonly Closure $hashLoader;
	private readonly Closure $fileDeleter;

	public function __construct(
		FileOutputRepository $repository,
		?FileOutputUploadService $uploadService = null,
		?callable $runUpdater = null,
		?callable $fileLoader = null,
		?callable $tempFileLoader = null,
		?callable $hashLoader = null,
		?callable $fileDeleter = null,
	)
	{
		$this->repository = $repository;
		$this->uploadService = $uploadService;
		$this->runUpdater = Closure::fromCallable(
			$runUpdater ?? fn(string $runId, array $fields): Result => $this->repository->updateRun($runId, $fields),
		);
		$this->fileLoader = Closure::fromCallable($fileLoader ?? static fn(int $fileId): array|false => \CFile::MakeFileArray($fileId));
		$this->tempFileLoader = Closure::fromCallable($tempFileLoader ?? static function (string $guid): ?TempFile {
			return TempFileTable::query()
				->setSelect(['*'])
				->where('GUID', $guid)
				->setLimit(1)
				->fetchObject()
			;
		});
		$this->hashLoader = Closure::fromCallable($hashLoader ?? static fn(string $path): string|false => hash_file('sha256', $path));
		$this->fileDeleter = Closure::fromCallable($fileDeleter ?? static fn(int $fileId) => \CFile::Delete($fileId));
	}

	public function prepareCallback(array $callback): Result
	{
		$runId = (string)($callback['uuid'] ?? '');
		try
		{
			$run = $runId === '' ? null : $this->repository->getRun($runId);
		}
		catch (Throwable $exception)
		{
			return isset($callback['fileOutput'])
				? $this->failure($exception->getMessage())
				: (new Result())->setData(['callback' => $callback, 'fileOutput' => false]);
		}
		if ($run === null)
		{
			if (isset($callback['fileOutput']))
			{
				return $this->failure('File output run is unavailable.');
			}

			return (new Result())->setData(['callback' => $callback, 'fileOutput' => false]);
		}

		return $this->withRunLockResult($runId, function () use ($runId, $callback): Result {
			$run = $this->repository->getRun($runId);
			if ($run === null)
			{
				return $this->failure('File output run is unavailable.');
			}

			try
			{
				$this->assertCallbackIdentity($run, $callback);
				$encodedCallback = $this->encodeCanonical($callback);
				$state = (string)$run['STATE'];
				if (in_array($state, [FileOutputRepository::RUN_READY, FileOutputRepository::RUN_CLAIMED], true))
				{
					if (!hash_equals((string)$run['RESULT_JSON'], $encodedCallback))
					{
						throw new RuntimeException('File output callback conflicts with the prepared result.');
					}
					if ($state === FileOutputRepository::RUN_READY && (int)$run['DEADLINE_AT'] < time())
					{
						throw new RuntimeException('File output run has expired before claim.');
					}

					return (new Result())->setData(['callback' => $this->decodeJson($run['RESULT_JSON']), 'fileOutput' => true]);
				}
				if ((int)$run['DEADLINE_AT'] < time())
				{
					throw new RuntimeException('File output run has expired.');
				}
				if (!in_array($state, [FileOutputRepository::RUN_UPLOADING, FileOutputRepository::RUN_PREPARING], true))
				{
					throw new RuntimeException('File output run cannot accept this callback.');
				}
				if (
					$state === FileOutputRepository::RUN_PREPARING
					&& !hash_equals((string)$run['RESULT_JSON'], $encodedCallback)
				)
				{
					throw new RuntimeException('File output callback conflicts with preparation in progress.');
				}

				$allowMissingTempFile = $state === FileOutputRepository::RUN_PREPARING;
				$artifacts = $this->validateCompleteSet($run, $callback['fileOutput'], $allowMissingTempFile);
				if ($state !== FileOutputRepository::RUN_PREPARING)
				{
					$this->updateRun($runId, [
						'STATE' => FileOutputRepository::RUN_PREPARING,
						'RESULT_JSON' => $encodedCallback,
					]);
				}
				foreach ($artifacts as $artifact)
				{
					$tempFile = ($this->tempFileLoader)((string)$artifact['TEMP_GUID']);
					if ($tempFile === null && $allowMissingTempFile)
					{
						continue;
					}
					if (!is_object($tempFile) || !method_exists($tempFile, 'makePersistent'))
					{
						throw new RuntimeException('File output temporary mapping is unavailable.');
					}
					$tempFile->makePersistent();
				}
				$this->updateRun($runId, ['STATE' => FileOutputRepository::RUN_READY]);

				return (new Result())->setData(['callback' => $callback, 'fileOutput' => true]);
			}
			catch (Throwable $exception)
			{
				$currentRun = $this->repository->getRun($runId);
				if ((string)($currentRun['STATE'] ?? '') !== FileOutputRepository::RUN_CLAIMED)
				{
					$this->failLocked($runId);
				}

				return $this->failure($exception->getMessage());
			}
		});
	}

	public function getClaimedActivityResult(
		string $runId,
		string $workflowId,
		string $activityName,
		int $actorId,
		callable $isCurrentActivity,
	): Result
	{
		return $this->withRunLockResult($runId, function () use (
			$runId,
			$workflowId,
			$activityName,
			$actorId,
			$isCurrentActivity,
		): Result {
			$run = $this->repository->getRun($runId);
			if (!$this->hasActivityIdentity($run, $workflowId, $activityName, $actorId) || !$isCurrentActivity())
			{
				return $this->failure('File output activity identity does not match the run.');
			}
			if ((string)$run['STATE'] !== FileOutputRepository::RUN_CLAIMED)
			{
				return (new Result())->setData(['claimed' => false, 'result' => null]);
			}

			return (new Result())->setData([
				'claimed' => true,
				'result' => $this->decodeJson($run['BP_RESULT_JSON']),
			]);
		});
	}

	public function claimForActivity(
		string $runId,
		string $workflowId,
		string $activityName,
		int $actorId,
		array $preparedResult,
		callable $isCurrentActivity,
	): Result
	{
		return $this->withRunLockResult($runId, function () use (
			$runId,
			$workflowId,
			$activityName,
			$actorId,
			$preparedResult,
			$isCurrentActivity,
		): Result {
			$run = $this->repository->getRun($runId);
			if (!$this->hasActivityIdentity($run, $workflowId, $activityName, $actorId) || !$isCurrentActivity())
			{
				return $this->failure('File output activity identity does not match the run.');
			}
			if ((string)$run['STATE'] === FileOutputRepository::RUN_CLAIMED)
			{
				return (new Result())->setData(['result' => $this->decodeJson($run['BP_RESULT_JSON'])]);
			}
			if ((string)$run['STATE'] !== FileOutputRepository::RUN_READY || (int)$run['DEADLINE_AT'] < time())
			{
				return $this->failure('File output run is not ready for the first claim.');
			}
			$artifacts = $this->repository->getArtifacts($runId);
			if ($artifacts === [] || array_filter(
				$artifacts,
				static fn(array $artifact): bool => (string)$artifact['STATE'] !== FileOutputRepository::ARTIFACT_READY || (int)$artifact['FILE_ID'] <= 0,
			) !== [])
			{
				return $this->failure('File output artifact set is incomplete.');
			}
			$preparedResult['generatedFiles'] = array_map(
				static fn(array $artifact): int => (int)$artifact['FILE_ID'],
				$artifacts,
			);
			$encoded = $this->encodeCanonical($preparedResult);
			try
			{
				$this->updateRun($runId, [
					'STATE' => FileOutputRepository::RUN_CLAIMED,
					'BP_RESULT_JSON' => $encoded,
				]);
			}
			catch (Throwable $exception)
			{
				return $this->failure($exception->getMessage());
			}

			return (new Result())->setData(['result' => $preparedResult]);
		});
	}

	public function failBeforeClaim(string $runId): Result
	{
		return $this->withRunLockResult($runId, function () use ($runId): Result {
			$run = $this->repository->getRun($runId);
			if ($run === null || (string)$run['STATE'] === FileOutputRepository::RUN_CLAIMED)
			{
				return new Result();
			}
			try
			{
				$this->failLocked($runId);
			}
			catch (Throwable $exception)
			{
				return $this->failure($exception->getMessage());
			}

			return new Result();
		});
	}

	private function validateCompleteSet(array $run, mixed $fileOutput, bool $allowMissingTempFile = false): array
	{
		if (
			!is_array($fileOutput)
			|| !is_array($fileOutput['files'] ?? null)
			|| !array_is_list($fileOutput['files'])
		)
		{
			throw new RuntimeException('Successful file output response is missing the complete file set.');
		}
		if (
			(string)($fileOutput['runId'] ?? '') !== (string)$run['ID']
			|| (string)($fileOutput['batchId'] ?? '') !== (string)$run['BATCH_ID']
		)
		{
			throw new RuntimeException('File output response identity does not match the run.');
		}
		$artifacts = $this->repository->getArtifacts((string)$run['ID']);
		if ($artifacts === [] || count($artifacts) !== count($fileOutput['files']))
		{
			throw new RuntimeException('File output response does not contain the complete artifact set.');
		}
		foreach ($artifacts as $position => $artifact)
		{
			$file = $fileOutput['files'][$position];
			if (
				!is_array($file)
				|| (string)($file['artifactId'] ?? '') !== (string)$artifact['ARTIFACT_ID']
				|| !is_string($file['receipt'] ?? null)
				|| $file['receipt'] === ''
				|| (string)$artifact['STATE'] !== FileOutputRepository::ARTIFACT_READY
				|| (int)$artifact['FILE_ID'] <= 0
			)
			{
				throw new RuntimeException('File output artifact is not ready.');
			}
			$receipt = $this->getUploadService()->verifyReceipt($file['receipt']);
			foreach (['runId', 'artifactId', 'batchId', 'size', 'sha256'] as $field)
			{
				$expected = match ($field)
				{
					'runId' => (string)$run['ID'],
					'artifactId' => (string)$artifact['ARTIFACT_ID'],
					'batchId' => (string)$run['BATCH_ID'],
					'size' => (int)$artifact['SIZE_BYTES'],
					'sha256' => (string)$artifact['SHA256'],
				};
				if (($receipt[$field] ?? null) !== $expected)
				{
					throw new RuntimeException('File output receipt does not match the artifact.');
				}
			}
			$tempFile = ($this->tempFileLoader)((string)$artifact['TEMP_GUID']);
			if (
				(!$allowMissingTempFile || $tempFile !== null)
				&& (!is_object($tempFile)
					|| !is_callable([$tempFile, 'getFileId'])
					|| !is_callable([$tempFile, 'getUploaded'])
					|| !$tempFile->getUploaded()
					|| (int)$tempFile->getFileId() !== (int)$artifact['FILE_ID'])
			)
			{
				throw new RuntimeException('File output temporary mapping does not match the artifact.');
			}
			$storedFile = ($this->fileLoader)((int)$artifact['FILE_ID']);
			$path = is_array($storedFile) ? (string)($storedFile['tmp_name'] ?? '') : '';
			if (
				$path === ''
				|| !is_file($path)
				|| filesize($path) !== (int)$artifact['SIZE_BYTES']
				|| !hash_equals((string)$artifact['SHA256'], (string)($this->hashLoader)($path))
			)
			{
				throw new RuntimeException('Stored file output content does not match the artifact.');
			}
		}

		return $artifacts;
	}

	private function assertCallbackIdentity(array $run, array $callback): void
	{
		if (
			(string)($callback['uuid'] ?? '') !== (string)$run['ID']
			|| !is_int($callback['userId'] ?? null)
			|| (int)$callback['userId'] !== (int)$run['ACTOR_ID']
		)
		{
			throw new RuntimeException('File output callback actor or run does not match.');
		}
	}

	private function hasActivityIdentity(?array $run, string $workflowId, string $activityName, int $actorId): bool
	{
		return $run !== null
			&& (string)$run['WORKFLOW_ID'] === $workflowId
			&& (string)$run['ACTIVITY_NAME'] === $activityName
			&& (int)$run['ACTOR_ID'] === $actorId;
	}

	private function failLocked(string $runId): void
	{
		$this->deleteArtifactsLocked($runId);
		$this->updateRun($runId, [
			'STATE' => FileOutputRepository::RUN_FAILED,
		]);
	}

	private function deleteArtifactsLocked(string $runId): void
	{
		foreach ($this->repository->getArtifacts($runId) as $artifact)
		{
			$fileId = (int)($artifact['FILE_ID'] ?? 0);
			$tempFile = null;
			try
			{
				$tempFile = ($this->tempFileLoader)((string)($artifact['TEMP_GUID'] ?? ''));
			}
			catch (Throwable)
			{
			}
			$tempFileId = is_object($tempFile) && is_callable([$tempFile, 'getFileId'])
				? (int)$tempFile->getFileId()
				: 0;
			if (
				is_object($tempFile)
				&& method_exists($tempFile, 'delete')
				&& ($fileId <= 0 || $tempFileId === $fileId)
			)
			{
				$tempFile->delete();
			}
			elseif ($fileId > 0)
			{
				($this->fileDeleter)($fileId);
			}
		}
	}

	private function updateRun(string $runId, array $fields): void
	{
		$result = ($this->runUpdater)($runId, $fields);
		if (!$result instanceof Result || !$result->isSuccess())
		{
			throw new RuntimeException(
					$result instanceof Result ? implode('; ', $result->getErrorMessages()) : 'File output state update failed.',
			);
		}
	}

	private function withRunLockResult(string $runId, Closure $callback): Result
	{
		try
		{
			$result = $this->repository->withRunLock($runId, $callback);

			return $result instanceof Result ? $result : $this->failure('Invalid file output operation result.');
		}
		catch (Throwable $exception)
		{
			return $this->failure($exception->getMessage());
		}
	}

	private function getUploadService(): FileOutputUploadService
	{
		return $this->uploadService ??= new FileOutputUploadService($this->repository);
	}

	private function decodeJson(mixed $encoded): array
	{
		$data = is_string($encoded) ? json_decode($encoded, true) : null;
		if (!is_array($data))
		{
			throw new RuntimeException('Stored file output result is invalid.');
		}

		return $data;
	}

	private function encodeCanonical(array $value): string
	{
		$this->sortAssociativeArrays($value);

		return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	private function sortAssociativeArrays(array &$value): void
	{
		if (!array_is_list($value))
		{
			ksort($value);
		}
		foreach ($value as &$item)
		{
			if (is_array($item))
			{
				$this->sortAssociativeArrays($item);
			}
		}
		unset($item);
	}

	private function failure(string $message): Result
	{
		return (new Result())->addError(new Error($message, 'FILE_OUTPUT_REJECTED'));
	}
}
