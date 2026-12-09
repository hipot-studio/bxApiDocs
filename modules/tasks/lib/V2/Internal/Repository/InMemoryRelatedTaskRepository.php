<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

class InMemoryRelatedTaskRepository implements RelatedTaskRepositoryInterface
{
	private readonly RelatedTaskRepository $relatedTaskRepository;

	private array $existenceCache = [];
	private array $cache = [];

	public function __construct(RelatedTaskRepository $relatedTaskRepository)
	{
		$this->relatedTaskRepository = $relatedTaskRepository;
	}

	public function getRelatedTaskIds(int $taskId): array
	{
		if (!isset($this->cache[$taskId]))
		{
			$ids = $this->relatedTaskRepository->getRelatedTaskIds($taskId);
			$this->cache[$taskId] = $ids;
			$this->existenceCache[$taskId] = !empty($ids);
		}

		return $this->cache[$taskId];
	}

	/**
	 * Read straight through: a save asks for the owned side once, while a cache of its own would
	 * have to be dropped from both ends of every link.
	 */
	public function getOwnedRelatedTaskIds(int $taskId): array
	{
		return $this->relatedTaskRepository->getOwnedRelatedTaskIds($taskId);
	}

	public function containsRelatedTasks(int $taskId): bool
	{
		if (!isset($this->existenceCache[$taskId]))
		{
			$this->existenceCache[$taskId] = $this->relatedTaskRepository->containsRelatedTasks($taskId);
		}

		return $this->existenceCache[$taskId];
	}

	public function save(int $taskId, array $relatedTaskIds, ?array $currentRelatedTaskIds = null): void
	{
		if (empty($relatedTaskIds))
		{
			return;
		}

		// The current set comes from the cache, so the inner repository does not read it again
		$currentRelatedTaskIds ??= $this->getRelatedTaskIds($taskId);

		$this->relatedTaskRepository->save($taskId, $relatedTaskIds, $currentRelatedTaskIds);

		$this->invalidate($taskId, $relatedTaskIds);
	}

	public function deleteByTaskId(int $taskId): void
	{
		$relatedTaskIds = $this->getRelatedTaskIds($taskId);

		$this->relatedTaskRepository->deleteByTaskId($taskId);

		$this->invalidate($taskId, $relatedTaskIds);
	}

	public function deleteByRelatedTaskIds(int $taskId, array $relatedTaskIds): void
	{
		// Nothing is removed for an empty set, and the cache the next write relies on stays warm
		if (empty($relatedTaskIds))
		{
			return;
		}

		$this->relatedTaskRepository->deleteByRelatedTaskIds($taskId, $relatedTaskIds);

		$this->invalidate($taskId, $relatedTaskIds);
	}

	public function deleteOwnedRelatedTaskIds(int $taskId, array $relatedTaskIds): void
	{
		if (empty($relatedTaskIds))
		{
			return;
		}

		$this->relatedTaskRepository->deleteOwnedRelatedTaskIds($taskId, $relatedTaskIds);

		$this->invalidate($taskId, $relatedTaskIds);
	}

	/**
	 * A link is undirected, so a write changes the answer for both of its ends: the counterpart
	 * kept in cache would otherwise report a stale existence flag within the same request, and
	 * the related tasks block of its card is drawn by exactly that flag.
	 */
	private function invalidate(int $taskId, array $relatedTaskIds): void
	{
		unset($this->existenceCache[$taskId], $this->cache[$taskId]);

		foreach ($relatedTaskIds as $relatedTaskId)
		{
			$relatedTaskId = (int)$relatedTaskId;

			unset($this->existenceCache[$relatedTaskId], $this->cache[$relatedTaskId]);
		}
	}
}
