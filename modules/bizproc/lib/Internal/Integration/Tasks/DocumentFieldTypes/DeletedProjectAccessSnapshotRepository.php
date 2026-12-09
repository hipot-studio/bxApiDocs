<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Tasks\DocumentFieldTypes;

use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DI\ServiceLocator;

class DeletedProjectAccessSnapshotRepository
{
	public const RETENTION_SECONDS = 30 * 24 * 60 * 60;

	private const FORMAT_VERSION = 1;
	private const MAX_VALUE_BYTES = 60000;
	private const MAX_BUCKETS = 65536;
	private const READ_BATCH_SIZE = 50;
	private const KEY_PREFIX = 'bizproc.deleted_project_access.v1.';

	private readonly StorageInterface $storage;
	private readonly \Closure $clock;

	public function __construct(?StorageInterface $storage = null, ?\Closure $clock = null)
	{
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
		$this->clock = $clock ?? static fn(): int => time();
	}

	public function save(int $projectId, array $userIds, array $siteIds, int $deletedAt): bool
	{
		$remainingSeconds = $deletedAt + self::RETENTION_SECONDS - ($this->clock)();
		if ($projectId <= 0 || $remainingSeconds <= 0)
		{
			return false;
		}

		$userIds = array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));
		$siteIds = array_values(array_unique(array_filter(
			$siteIds,
			static fn(mixed $siteId): bool => is_string($siteId) && $siteId !== '',
		)));
		if ($userIds === [] || $siteIds === [])
		{
			return false;
		}

		try
		{
			$generation = bin2hex(random_bytes(8));
			[$bucketCount, $parts] = $this->buildParts($projectId, $userIds, $deletedAt, $generation);
			$marker = [
				'version' => self::FORMAT_VERSION,
				'projectId' => $projectId,
				'deletedAt' => $deletedAt,
				'siteIds' => $siteIds,
				'bucketCount' => $bucketCount,
				'generation' => $generation,
				'complete' => true,
			];
			if (!$this->fitsStorage($marker))
			{
				return false;
			}

			$markerKey = $this->markerKey($projectId);
			if ($this->storage->get($markerKey) !== null && !$this->storage->delete($markerKey))
			{
				return false;
			}

			foreach ($parts as $bucket => $part)
			{
				if (!$this->storage->set($this->partKey($projectId, $generation, $bucket), $part, $remainingSeconds))
				{
					return false;
				}
			}

			return $this->storage->set($markerKey, $marker, $remainingSeconds);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function hasAccess(int $projectId, int $userId, string $siteId): bool
	{
		if ($projectId <= 0 || $userId <= 0 || $siteId === '')
		{
			return false;
		}

		try
		{
			$marker = $this->storage->get($this->markerKey($projectId));
			if (!$this->isValidMarker($marker, $projectId, $siteId))
			{
				return false;
			}

			$bucket = $this->bucketForUser($userId, $marker['bucketCount']);
			$part = $this->storage->get($this->partKey($projectId, $marker['generation'], $bucket));

			return $this->isValidMarker($marker, $projectId, $siteId)
				&& $this->isValidPart($part, $marker, $projectId, $bucket, $userId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/** @return array<int, bool> */
	public function hasAccessBatch(array $projectIds, int $userId, string $siteId): array
	{
		$access = [];
		foreach ($projectIds as $projectId)
		{
			if (is_int($projectId) && $projectId > 0)
			{
				$access[$projectId] = false;
			}
		}

		if ($access === [] || $userId <= 0 || $siteId === '')
		{
			return $access;
		}

		foreach (array_chunk(array_keys($access), self::READ_BATCH_SIZE) as $projectIdChunk)
		{
			try
			{
				$markerKeys = [];
				foreach ($projectIdChunk as $projectId)
				{
					$markerKeys[$projectId] = $this->markerKey($projectId);
				}

				$markers = $this->storage->getMultiple(array_values($markerKeys));
				$markers = is_array($markers) ? $markers : iterator_to_array($markers);
				$partContexts = [];
				foreach ($markerKeys as $projectId => $markerKey)
				{
					$marker = $markers[$markerKey] ?? null;
					if (!$this->isValidMarker($marker, $projectId, $siteId))
					{
						continue;
					}

					$bucket = $this->bucketForUser($userId, $marker['bucketCount']);
					$partContexts[$this->partKey($projectId, $marker['generation'], $bucket)] = [
						'projectId' => $projectId,
						'marker' => $marker,
						'bucket' => $bucket,
					];
				}

				if ($partContexts === [])
				{
					continue;
				}

				$parts = $this->storage->getMultiple(array_keys($partContexts));
				$parts = is_array($parts) ? $parts : iterator_to_array($parts);
				foreach ($partContexts as $partKey => $context)
				{
					$projectId = $context['projectId'];
					$marker = $context['marker'];
					$access[$projectId] = $this->isValidMarker($marker, $projectId, $siteId)
						&& $this->isValidPart($parts[$partKey] ?? null, $marker, $projectId, $context['bucket'], $userId);
				}
			}
			catch (\Throwable)
			{
				foreach ($projectIdChunk as $projectId)
				{
					$access[$projectId] = false;
				}
			}
		}

		return $access;
	}

	private function isValidMarker(mixed $marker, int $projectId, string $siteId): bool
	{
		return is_array($marker)
			&& ($marker['version'] ?? null) === self::FORMAT_VERSION
			&& ($marker['projectId'] ?? null) === $projectId
			&& ($marker['complete'] ?? null) === true
			&& is_int($marker['deletedAt'] ?? null)
			&& ($marker['deletedAt'] + self::RETENTION_SECONDS) > ($this->clock)()
			&& is_array($marker['siteIds'] ?? null)
			&& in_array($siteId, $marker['siteIds'], true)
			&& is_int($marker['bucketCount'] ?? null)
			&& $marker['bucketCount'] >= 1
			&& $marker['bucketCount'] <= self::MAX_BUCKETS
			&& is_string($marker['generation'] ?? null)
			&& preg_match('/^[0-9a-f]{16}$/D', $marker['generation']) === 1;
	}

	private function isValidPart(mixed $part, array $marker, int $projectId, int $bucket, int $userId): bool
	{
		return is_array($part)
			&& ($part['version'] ?? null) === self::FORMAT_VERSION
			&& ($part['projectId'] ?? null) === $projectId
			&& ($part['deletedAt'] ?? null) === $marker['deletedAt']
			&& ($part['bucket'] ?? null) === $bucket
			&& ($part['generation'] ?? null) === $marker['generation']
			&& is_array($part['members'] ?? null)
			&& in_array($userId, $part['members'], true);
	}

	private function buildParts(int $projectId, array $userIds, int $deletedAt, string $generation): array
	{
		for ($bucketCount = 1; $bucketCount <= self::MAX_BUCKETS; $bucketCount *= 2)
		{
			$buckets = [];
			foreach ($userIds as $userId)
			{
				$buckets[$this->bucketForUser($userId, $bucketCount)][] = $userId;
			}

			$parts = [];
			foreach ($buckets as $bucket => $members)
			{
				$part = [
					'version' => self::FORMAT_VERSION,
					'projectId' => $projectId,
					'deletedAt' => $deletedAt,
					'bucket' => $bucket,
					'generation' => $generation,
					'members' => $members,
				];
				if (!$this->fitsStorage($part))
				{
					continue 2;
				}

				$parts[$bucket] = $part;
			}

			return [$bucketCount, $parts];
		}

		throw new \LengthException('Project access snapshot exceeds storage limits');
	}

	private function fitsStorage(array $value): bool
	{
		return strlen(json_encode($value, JSON_THROW_ON_ERROR)) <= self::MAX_VALUE_BYTES;
	}

	private function bucketForUser(int $userId, int $bucketCount): int
	{
		return (int)sprintf('%u', crc32((string)$userId)) % $bucketCount;
	}

	private function markerKey(int $projectId): string
	{
		return self::KEY_PREFIX . $projectId . '.marker';
	}

	private function partKey(int $projectId, string $generation, int $bucket): string
	{
		return self::KEY_PREFIX . $projectId . '.part.' . $generation . '.' . $bucket;
	}
}
