<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Web\Json;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class FileOutputRepository
{
	public const MAX_ARTIFACTS = 32;

	public const RUN_REGISTERED = 'registered';
	public const RUN_UPLOADING = 'uploading';
	public const RUN_PREPARING = 'preparing';
	public const RUN_READY = 'ready';
	public const RUN_CLAIMED = 'claimed';
	public const RUN_FAILED = 'failed';

	public const ARTIFACT_RESERVED = 'reserved';
	public const ARTIFACT_UPLOADING = 'uploading';
	public const ARTIFACT_READY = 'ready';
	public const ARTIFACT_FAILED = 'failed';

	private const LOCK_TIMEOUT = 5;
	private const STORAGE_KEY_PREFIX = 'aiassistant.node.file_output.';
	private const RETENTION_AFTER_DEADLINE = 3 * 24 * 60 * 60;

	private StorageInterface|Closure $storage;
	private ?Connection $connection;

	public function __construct(StorageInterface|Closure $storage, ?Connection $connection = null)
	{
		$this->storage = $storage;
		$this->connection = $connection;
	}

	public function register(
		string $runId,
		string $workflowId,
		string $activityName,
		int $actorId,
		int $deadlineAt,
		array $policy,
		?string $capabilityNonce = null,
	): Result
	{
		$this->validateRunIdentity($runId, $workflowId, $activityName, $actorId, $deadlineAt);
		$capabilityNonce ??= Random::getString(32, true);
		if (strlen($capabilityNonce) !== 32)
		{
			throw new InvalidArgumentException('Capability nonce must contain exactly 32 bytes.');
		}

		$now = time();
		$run = [
			'ID' => $runId,
			'WORKFLOW_ID' => $workflowId,
			'ACTIVITY_NAME' => $activityName,
			'ACTOR_ID' => $actorId,
			'CAPABILITY_NONCE' => $capabilityNonce,
			'DEADLINE_AT' => $deadlineAt,
			'STATE' => self::RUN_REGISTERED,
			'BATCH_ID' => null,
			'POLICY_JSON' => $this->encodeCanonical($policy),
			'RESULT_JSON' => null,
			'BP_RESULT_JSON' => null,
			'CREATED_AT' => $now,
			'UPDATED_AT' => $now,
		];

		return $this->withRunLock($runId, function () use ($run): Result {
			$result = new Result();
			$existing = $this->getRun((string)$run['ID']);
			if ($existing !== null)
			{
				if (!$this->isSameRegistration($existing, $run))
				{
					return $result->addError(new Error('File output run already exists with another identity.'));
				}

				return $result->setData(['run' => $existing]);
			}

			try
			{
				$this->saveState((string)$run['ID'], ['run' => $run, 'artifacts' => []]);
			}
			catch (Throwable $exception)
			{
				return $result->addError(new Error($exception->getMessage()));
			}

			return $result->setData(['run' => $run]);
		});
	}

	public function getRun(string $runId): ?array
	{
		return $this->getState($runId)['run'] ?? null;
	}

	public function getArtifact(string $runId, string $artifactId): ?array
	{
		return $this->getState($runId)['artifacts'][$artifactId] ?? null;
	}

	public function getArtifacts(string $runId): array
	{
		return $this->artifactsFromState($this->getState($runId));
	}

	public function prepare(string $runId, int $actorId, array $manifest): Result
	{
		$manifest = $this->normalizeManifest($manifest);
		$batchId = $this->buildBatchId($manifest);

		return $this->withRunLock($runId, function () use ($runId, $actorId, $manifest, $batchId): Result {
			$result = new Result();
			$state = $this->getState($runId);
			$run = $state['run'] ?? null;
			if ($run === null || (int)$run['ACTOR_ID'] !== $actorId)
			{
				return $result->addError(new Error('File output run is not available.'));
			}
			if ((int)$run['DEADLINE_AT'] < time())
			{
				return $result->addError(new Error('File output run has expired.'));
			}

			if ((string)$run['STATE'] !== self::RUN_REGISTERED)
			{
				if ((string)$run['BATCH_ID'] !== $batchId || !$this->isSameManifest($state, $manifest))
				{
					return $result->addError(new Error('File output manifest conflicts with the prepared batch.'));
				}

				return $result->setData([
					'run' => $run,
					'batchId' => $batchId,
					'artifacts' => $this->artifactsFromState($state),
				]);
			}

			$artifacts = [];
			foreach ($manifest as $position => $file)
			{
				$artifacts[$file['artifactId']] = [
					'RUN_ID' => $runId,
					'ARTIFACT_ID' => $file['artifactId'],
					'POSITION' => $position,
					'NAME' => $file['name'],
					'MIME_TYPE' => $file['mimeType'],
					'SIZE_BYTES' => $file['size'],
					'SHA256' => $file['sha256'],
					'TEMP_GUID' => null,
					'FILE_ID' => null,
					'STATE' => self::ARTIFACT_RESERVED,
				];
			}
			$state['artifacts'] = $artifacts;
			$state['run'] = array_replace($run, [
				'BATCH_ID' => $batchId,
				'STATE' => self::RUN_UPLOADING,
				'UPDATED_AT' => time(),
			]);

			try
			{
				$this->saveState($runId, $state);
			}
			catch (Throwable $exception)
			{
				return $result->addError(new Error($exception->getMessage()));
			}

			return $result->setData([
				'run' => $state['run'],
				'batchId' => $batchId,
				'artifacts' => $this->artifactsFromState($state),
			]);
		});
	}

	public function setArtifactTempGuid(string $runId, string $artifactId, string $batchId, string $tempGuid): Result
	{
		return $this->updateArtifact(
			$runId,
			$artifactId,
			$batchId,
			[
				'TEMP_GUID' => $tempGuid,
				'STATE' => self::ARTIFACT_UPLOADING,
			],
			[self::ARTIFACT_RESERVED, self::ARTIFACT_UPLOADING],
		);
	}

	public function markArtifactReady(
		string $runId,
		string $artifactId,
		string $batchId,
		int $fileId,
	): Result
	{
		return $this->updateArtifact(
			$runId,
			$artifactId,
			$batchId,
			[
				'FILE_ID' => $fileId,
				'STATE' => self::ARTIFACT_READY,
			],
			[self::ARTIFACT_UPLOADING, self::ARTIFACT_READY],
		);
	}

	public function markArtifactFailed(
		string $runId,
		string $artifactId,
		string $batchId,
		?int $fileId = null,
	): Result
	{
		$fields = ['STATE' => self::ARTIFACT_FAILED];
		if ($fileId !== null && $fileId > 0)
		{
			$fields['FILE_ID'] = $fileId;
		}

		return $this->updateArtifact(
			$runId,
			$artifactId,
			$batchId,
			$fields,
			[self::ARTIFACT_RESERVED, self::ARTIFACT_UPLOADING],
		);
	}

	public function updateRun(string $runId, array $fields): Result
	{
		$result = new Result();
		$state = $this->getState($runId);
		if (!isset($state['run']) || !is_array($state['run']))
		{
			return $result->addError(new Error('File output run is unavailable.'));
		}

		$state['run'] = array_replace($state['run'], $fields, ['UPDATED_AT' => time()]);
		try
		{
			$this->saveState($runId, $state);
		}
		catch (Throwable $exception)
		{
			return $result->addError(new Error($exception->getMessage()));
		}

		return $result->setData(['run' => $state['run']]);
	}

	public function delete(string $runId): bool
	{
		return $this->withRunLock(
			$runId,
			fn(): bool => $this->getStorage()->delete($this->storageKey($runId)),
		);
	}

	public function normalizeManifest(array $manifest): array
	{
		$count = count($manifest);
		if ($count < 1 || $count > self::MAX_ARTIFACTS || !array_is_list($manifest))
		{
			throw new InvalidArgumentException('File output manifest has an invalid number of artifacts.');
		}

		$normalized = [];
		$ids = [];
		foreach ($manifest as $file)
		{
			if (!is_array($file))
			{
				throw new InvalidArgumentException('File output manifest item must be an object.');
			}
			$name = (string)($file['name'] ?? '');
			$mimeType = (string)($file['mimeType'] ?? '');
			$size = $file['size'] ?? null;
			$sha256 = strtolower((string)($file['sha256'] ?? ''));
			$artifactId = strtolower((string)($file['artifactId'] ?? ''));
			if (
				$name === ''
				|| basename($name) !== $name
				|| strlen($name) > 255
				|| str_contains($name, "\0")
				|| $mimeType === ''
				|| strlen($mimeType) > 255
				|| !is_int($size)
				|| $size < 0
				|| preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1
				|| !hash_equals(hash('sha256', $sha256 . "\0" . $name), $artifactId)
				|| isset($ids[$artifactId])
			)
			{
				throw new InvalidArgumentException('File output manifest item is invalid.');
			}
			$ids[$artifactId] = true;
			$normalized[] = [
				'artifactId' => $artifactId,
				'name' => $name,
				'mimeType' => $mimeType,
				'size' => $size,
				'sha256' => $sha256,
			];
		}

		return $normalized;
	}

	public function buildBatchId(array $manifest): string
	{
		return hash('sha256', $this->encodeCanonical($manifest));
	}

	public function decodePolicy(array $run): array
	{
		$policy = Json::decode((string)($run['POLICY_JSON'] ?? ''));

		return is_array($policy) ? $policy : [];
	}

	public function withRunLock(string $runId, Closure $callback): mixed
	{
		return $this->withLock('run', $runId, $callback);
	}

	private function updateArtifact(
		string $runId,
		string $artifactId,
		string $batchId,
		array $fields,
		array $allowedStates,
	): Result
	{
		return $this->withRunLock($runId, function () use (
			$runId,
			$artifactId,
			$batchId,
			$fields,
			$allowedStates,
		): Result {
			$result = new Result();
			$state = $this->getState($runId);
			$run = $state['run'] ?? null;
			$artifact = $state['artifacts'][$artifactId] ?? null;
			if (
				$run === null
				|| $artifact === null
				|| (string)$run['BATCH_ID'] !== $batchId
				|| (string)$run['STATE'] !== self::RUN_UPLOADING
				|| !in_array((string)$artifact['STATE'], $allowedStates, true)
				|| !$this->hasSameStoredIdentity($artifact, $fields)
			)
			{
				return $result->addError(new Error('File output artifact state conflicts with the request.'));
			}

			$state['artifacts'][$artifactId] = array_replace($artifact, $fields);
			$state['run']['UPDATED_AT'] = time();
			try
			{
				$this->saveState($runId, $state);
			}
			catch (Throwable $exception)
			{
				return $result->addError(new Error($exception->getMessage()));
			}

			return $result->setData(['artifact' => $state['artifacts'][$artifactId]]);
		});
	}

	private function getState(string $runId): array
	{
		$state = $this->getStorage()->get($this->storageKey($runId));

		return is_array($state) ? $state : [];
	}

	private function saveState(string $runId, array $state): void
	{
		$deadlineAt = (int)($state['run']['DEADLINE_AT'] ?? time());
		$ttl = max(self::RETENTION_AFTER_DEADLINE, $deadlineAt - time() + self::RETENTION_AFTER_DEADLINE);
		if (!$this->getStorage()->set($this->storageKey($runId), $state, $ttl))
		{
			throw new RuntimeException('File output state could not be saved.');
		}
	}

	private function storageKey(string $runId): string
	{
		return self::STORAGE_KEY_PREFIX . $runId;
	}

	private function artifactsFromState(array $state): array
	{
		$artifacts = array_values($state['artifacts'] ?? []);
		usort($artifacts, static fn(array $left, array $right): int => (int)$left['POSITION'] <=> (int)$right['POSITION']);

		return $artifacts;
	}

	private function hasSameStoredIdentity(array $artifact, array $fields): bool
	{
		if (
			isset($fields['TEMP_GUID'])
			&& (string)($artifact['TEMP_GUID'] ?? '') !== ''
			&& !hash_equals((string)$artifact['TEMP_GUID'], (string)$fields['TEMP_GUID'])
		)
		{
			return false;
		}
		if (
			isset($fields['FILE_ID'])
			&& (int)($artifact['FILE_ID'] ?? 0) > 0
			&& (int)$artifact['FILE_ID'] !== (int)$fields['FILE_ID']
		)
		{
			return false;
		}

		return true;
	}

	private function withLock(string $scope, string $id, Closure $callback): mixed
	{
		$lockName = 'aiassistant.node.file.' . $scope . '.' . hash('sha256', $id);
		$connection = $this->getConnection();
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			throw new RuntimeException('File output state is busy.');
		}

		try
		{
			return $callback();
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function getConnection(): Connection
	{
		return $this->connection ??= Application::getConnection();
	}

	private function getStorage(): StorageInterface
	{
		return $this->storage instanceof Closure
			? $this->storage = ($this->storage)()
			: $this->storage;
	}

	private function isSameRegistration(array $run, array $fields): bool
	{
		foreach ([
			'ID',
			'WORKFLOW_ID',
			'ACTIVITY_NAME',
			'ACTOR_ID',
			'CAPABILITY_NONCE',
			'DEADLINE_AT',
			'POLICY_JSON',
		] as $field)
		{
			if ((string)($run[$field] ?? '') !== (string)$fields[$field])
			{
				return false;
			}
		}

		return true;
	}

	private function isSameManifest(array $state, array $manifest): bool
	{
		$artifacts = $this->artifactsFromState($state);
		if (count($artifacts) !== count($manifest))
		{
			return false;
		}
		foreach ($manifest as $position => $file)
		{
			$artifact = $artifacts[$position];
			if (
				(int)$artifact['POSITION'] !== $position
				|| (string)$artifact['ARTIFACT_ID'] !== $file['artifactId']
				|| (string)$artifact['NAME'] !== $file['name']
				|| (string)$artifact['MIME_TYPE'] !== $file['mimeType']
				|| (int)$artifact['SIZE_BYTES'] !== $file['size']
				|| (string)$artifact['SHA256'] !== $file['sha256']
			)
			{
				return false;
			}
		}

		return true;
	}

	private function validateRunIdentity(
		string $runId,
		string $workflowId,
		string $activityName,
		int $actorId,
		int $deadlineAt,
	): void
	{
		if (
			preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di', $runId) !== 1
			|| $workflowId === ''
			|| strlen($workflowId) > 64
			|| $activityName === ''
			|| strlen($activityName) > 128
			|| $actorId <= 0
			|| $deadlineAt <= 0
		)
		{
			throw new InvalidArgumentException('File output run identity is invalid.');
		}
	}

	private function encodeCanonical(array $value): string
	{
		$this->sortAssociativeArrays($value);

		return Json::encode($value);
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
}
