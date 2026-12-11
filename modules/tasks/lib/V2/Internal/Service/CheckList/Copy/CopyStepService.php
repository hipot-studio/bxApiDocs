<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Copy;

use Bitrix\Disk\Uf\FileUserType;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Service\AttachmentCloneService;
use Bitrix\Tasks\V2\Internal\Repository\CheckListRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListIdService;

class CopyStepService
{
	public function __construct(
		private readonly CheckListRepositoryInterface $checkListRepository,
		private readonly CheckListIdService $checkListIdService,
		private readonly CopyTitleBuilder $titleBuilder,
		private readonly AttachmentCloneService $attachmentCloneService,
	)
	{

	}

	/**
	 * @throws CopyException
	 */
	public function prepare(
		array $items,
		CopySource $source,
		Entity\CheckList\Type $targetType,
		Entity\CheckList $existingTree,
		int $userId,
	): CopyPreparation
	{
		if (
			$source->type !== $targetType
			|| $source->entityId <= 0
			|| $source->checkListId <= 0
		)
		{
			throw CopyException::invalidRequest();
		}

		if (empty($items))
		{
			throw CopyException::invalidDraft();
		}

		$copiedKeys = $this->findCopiedNodeKeys($items);

		$sourceTree = $this->checkListRepository->getByEntity($source->entityId, $source->type);
		$sourceRoot = $sourceTree->findOneById($source->checkListId);

		if (!$sourceRoot instanceof Entity\CheckList\CheckListItem || ($sourceRoot->parentId ?? 0) !== 0)
		{
			throw CopyException::sourceNotFound();
		}

		$subtreeIds = $this->collectSubtreeIds($sourceTree, $source->checkListId);

		$rootKey = $this->resolveCopyRootKey($items, $copiedKeys, $source->checkListId);
		$this->assertParentsAreCopied($items, $copiedKeys, $rootKey);
		$this->assertIdentitiesAreUnique($items, $copiedKeys);

		$items = $this->applySourceOrigin($items, $copiedKeys, $rootKey, $sourceTree, $subtreeIds);

		[$items, $clones] = $this->cloneSourceAttachments($items, $copiedKeys, $rootKey, $userId);

		$items = $this->applyCopyTitle($items, $rootKey, $sourceRoot, $existingTree);

		return new CopyPreparation($items, $clones);
	}

	/**
	 * @param string[] $clones
	 */
	public function discardClones(array $clones, int $userId): void
	{
		if (empty($clones))
		{
			return;
		}

		$this->attachmentCloneService->deleteClones($clones, $userId);
	}

	/**
	 * @return array<int, int|string>
	 */
	private function findCopiedNodeKeys(array $items): array
	{
		$keys = [];
		foreach ($items as $key => $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			if (
				(int)($item['copiedId'] ?? 0) > 0
				&& $this->checkListIdService->isNew($item['id'] ?? null)
			)
			{
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * @return array<int, true>
	 */
	private function collectSubtreeIds(Entity\CheckList $sourceTree, int $rootId): array
	{
		$childIdsByParentId = [];
		foreach ($sourceTree as $item)
		{
			if ($item->id === null)
			{
				continue;
			}

			$childIdsByParentId[$item->parentId ?? 0][] = $item->id;
		}

		$ids = [$rootId => true];
		$queue = [$rootId];
		while (!empty($queue))
		{
			$parentId = array_shift($queue);

			foreach ($childIdsByParentId[$parentId] ?? [] as $childId)
			{
				if (isset($ids[$childId]))
				{
					continue;
				}

				$ids[$childId] = true;
				$queue[] = $childId;
			}
		}

		return $ids;
	}

	/**
	 * @param array<int, int|string> $copiedKeys
	 *
	 * @throws CopyException
	 */
	private function resolveCopyRootKey(array $items, array $copiedKeys, int $sourceCheckListId): int|string
	{
		$rootKeys = [];
		foreach ($copiedKeys as $key)
		{
			if ((int)($items[$key]['copiedId'] ?? 0) === $sourceCheckListId)
			{
				$rootKeys[] = $key;
			}
		}

		if (count($rootKeys) !== 1 || $this->hasParent($items[$rootKeys[0]]))
		{
			throw CopyException::invalidDraft();
		}

		return $rootKeys[0];
	}

	/**
	 * @param array<int, int|string> $copiedKeys
	 *
	 * @throws CopyException
	 */
	private function assertParentsAreCopied(array $items, array $copiedKeys, int|string $rootKey): void
	{
		$copiedNodeIds = [];
		foreach ($copiedKeys as $key)
		{
			$nodeId = $this->readReference($items[$key]['nodeId'] ?? null);
			if ($nodeId !== '')
			{
				$copiedNodeIds[$nodeId] = true;
			}
		}

		foreach ($copiedKeys as $key)
		{
			if ($key === $rootKey)
			{
				continue;
			}

			$parentNodeId = $this->readReference($items[$key]['parentNodeId'] ?? null);

			if (!isset($copiedNodeIds[$parentNodeId]))
			{
				throw CopyException::invalidDraft();
			}
		}
	}

	/**
	 * @param array<int, int|string> $copiedKeys
	 *
	 * @throws CopyException
	 */
	private function assertIdentitiesAreUnique(array $items, array $copiedKeys): void
	{
		$nodeIds = [];
		foreach ($items as $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			$nodeId = $this->readReference($item['nodeId'] ?? null);
			if ($nodeId === '')
			{
				continue;
			}

			if (isset($nodeIds[$nodeId]))
			{
				throw CopyException::invalidDraft();
			}

			$nodeIds[$nodeId] = true;
		}

		$copiedIds = [];
		foreach ($copiedKeys as $key)
		{
			$copiedId = (int)($items[$key]['copiedId'] ?? 0);

			if (isset($copiedIds[$copiedId]))
			{
				throw CopyException::invalidDraft();
			}

			$copiedIds[$copiedId] = true;
		}
	}

	/**
	 * @param array<int, int|string> $copiedKeys
	 * @param array<int, true> $subtreeIds
	 *
	 * @throws CopyException
	 */
	private function applySourceOrigin(
		array $items,
		array $copiedKeys,
		int|string $rootKey,
		Entity\CheckList $sourceTree,
		array $subtreeIds,
	): array
	{
		$sourceItemsById = $this->mapSourceItemsById($sourceTree);

		foreach ($copiedKeys as $key)
		{
			$copiedId = (int)($items[$key]['copiedId'] ?? 0);

			if (!isset($subtreeIds[$copiedId]))
			{
				throw CopyException::sourceChanged();
			}

			if ($key !== $rootKey && !$this->attachmentsBelongToSource($items[$key], $sourceItemsById[$copiedId] ?? null))
			{
				throw CopyException::sourceChanged();
			}

			if (is_array($items[$key]['attachments'] ?? null))
			{
				$items[$key]['attachments'] = $this->markNewFiles($items[$key]['attachments']);
			}

			$items[$key]['isComplete'] = false;
			unset($items[$key]['toggledBy'], $items[$key]['toggledDate']);
		}

		return $items;
	}

	/**
	 * The collection knows only a linear search, so the item the copy claims to come from is taken
	 * from the index built once for the whole loop.
	 *
	 * @return array<int, Entity\CheckList\CheckListItem>
	 */
	private function mapSourceItemsById(Entity\CheckList $sourceTree): array
	{
		$itemsById = [];
		foreach ($sourceTree as $item)
		{
			if ($item instanceof Entity\CheckList\CheckListItem && $item->id !== null)
			{
				$itemsById[$item->id] = $item;
			}
		}

		return $itemsById;
	}

	private function attachmentsBelongToSource(array $item, ?Entity\CheckList\CheckListItem $sourceItem): bool
	{
		$attachments = $item['attachments'] ?? null;

		if (!is_array($attachments) || empty($attachments))
		{
			return true;
		}

		$sourceAttachmentIds = [];
		if ($sourceItem !== null)
		{
			foreach ($sourceItem->attachments ?? [] as $sourceAttachment)
			{
				$sourceAttachmentIds[(int)$sourceAttachment->id] = true;
			}
		}

		foreach ($attachments as $attachment)
		{
			$attachmentId = $this->readAttachmentId($attachment);

			if ($attachmentId !== null && !isset($sourceAttachmentIds[$attachmentId]))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return positive-int|null
	 */
	private function readAttachmentId(mixed $attachment): ?int
	{
		if (!is_array($attachment))
		{
			return null;
		}

		$id = (int)($attachment['id'] ?? 0);

		return $id > 0 ? $id : null;
	}

	private function markNewFiles(array $attachments): array
	{
		foreach ($attachments as $key => $attachment)
		{
			if ($this->readAttachmentId($attachment) !== null)
			{
				continue;
			}

			$fileId = $this->readNewFileId($attachment);

			if ($fileId === null)
			{
				continue;
			}

			$attachments[$key] = [
				'id' => FileUserType::NEW_FILE_PREFIX . $fileId,
				'fileId' => $fileId,
			];
		}

		return $attachments;
	}

	/**
	 * @return numeric-string|null
	 */
	private function readNewFileId(mixed $attachment): ?string
	{
		if (is_array($attachment))
		{
			$value = $attachment['fileId'] ?? null;
			$value = is_string($value) || is_int($value) ? (string)$value : '';
		}
		elseif (is_string($attachment) && str_starts_with($attachment, FileUserType::NEW_FILE_PREFIX))
		{
			$value = $attachment;
		}
		else
		{
			return null;
		}

		if (str_starts_with($value, FileUserType::NEW_FILE_PREFIX))
		{
			$value = substr($value, strlen(FileUserType::NEW_FILE_PREFIX));
		}

		return preg_match('/^[1-9]\d*$/D', $value) === 1 ? $value : null;
	}

	/**
	 * @param array<int, int|string> $copiedKeys
	 *
	 * @return array{0: array, 1: string[]}
	 *
	 * @throws CopyException
	 */
	private function cloneSourceAttachments(array $items, array $copiedKeys, int|string $rootKey, int $userId): array
	{
		if (is_array($items[$rootKey]['attachments'] ?? null))
		{
			$items[$rootKey]['attachments'] = $this->dropStoredReferences($items[$rootKey]['attachments']);
		}

		$copiedKeys = array_filter($copiedKeys, static fn (int|string $key): bool => $key !== $rootKey);

		$references = $this->collectAttachmentReferences($items, $copiedKeys);

		if (empty($references))
		{
			return [$items, []];
		}

		$cloneResult = $this->attachmentCloneService->cloneAttachments($references, $userId);

		if ($cloneResult->failed)
		{
			// the preparation never leaves this method on the failure path, so the clones made so far
			// have no other owner to remove them
			$this->attachmentCloneService->deleteClones($cloneResult->created, $userId);

			throw CopyException::copyFailed();
		}

		foreach ($copiedKeys as $key)
		{
			if (!is_array($items[$key]['attachments'] ?? null))
			{
				continue;
			}

			$items[$key]['attachments'] = $this->replaceReferencesWithClones(
				$items[$key]['attachments'],
				$cloneResult->markers,
			);
		}

		return [$items, array_values($cloneResult->markers)];
	}

	private function dropStoredReferences(array $attachments): array
	{
		$result = [];

		foreach ($attachments as $attachment)
		{
			if ($this->readAttachmentId($attachment) === null)
			{
				$result[] = $attachment;
			}
		}

		return $result;
	}

	/**
	 * @param array<int, int|string> $copiedKeys
	 *
	 * @return int[]
	 */
	private function collectAttachmentReferences(array $items, array $copiedKeys): array
	{
		$references = [];

		foreach ($copiedKeys as $key)
		{
			foreach ((array)($items[$key]['attachments'] ?? []) as $attachment)
			{
				$attachmentId = $this->readAttachmentId($attachment);

				if ($attachmentId !== null)
				{
					$references[$attachmentId] = $attachmentId;
				}
			}
		}

		return array_values($references);
	}

	/**
	 * @param array<int|string, string> $clones
	 */
	private function replaceReferencesWithClones(array $attachments, array $clones): array
	{
		$result = [];

		foreach ($attachments as $attachment)
		{
			$attachmentId = $this->readAttachmentId($attachment);

			if ($attachmentId === null)
			{
				$result[] = $attachment;

				continue;
			}

			$marker = $clones[$attachmentId] ?? null;

			if (!is_string($marker))
			{
				continue;
			}

			$result[] = [
				'id' => $marker,
				'fileId' => substr($marker, strlen(FileUserType::NEW_FILE_PREFIX)),
			];
		}

		return $result;
	}

	private function applyCopyTitle(
		array $items,
		int|string $rootKey,
		Entity\CheckList\CheckListItem $sourceRoot,
		Entity\CheckList $existingTree,
	): array
	{
		if (trim($this->readTitle($items[$rootKey])) !== '')
		{
			return $items;
		}

		$items[$rootKey]['title'] = $this->titleBuilder->build(
			$sourceRoot->title,
			$this->collectTakenTitles($items, $rootKey, $existingTree),
		);

		return $items;
	}

	/**
	 * @return string[]
	 */
	private function collectTakenTitles(array $items, int|string $rootKey, Entity\CheckList $existingTree): array
	{
		$titles = [];

		foreach ($existingTree as $existingItem)
		{
			if (($existingItem->parentId ?? 0) === 0)
			{
				$titles[] = (string)$existingItem->title;
			}
		}

		foreach ($items as $key => $item)
		{
			if ($key === $rootKey || !is_array($item) || $this->hasParent($item))
			{
				continue;
			}

			$titles[] = $this->readTitle($item);
		}

		return $titles;
	}

	private function hasParent(array $item): bool
	{
		return $this->readReference($item['parentNodeId'] ?? null) !== ''
			|| $this->readReference($item['parentId'] ?? null) !== '';
	}

	private function readReference(mixed $value): string
	{
		if (!is_scalar($value))
		{
			return '';
		}

		$value = (string)$value;

		return $value === '0' ? '' : $value;
	}

	private function readTitle(array $item): string
	{
		$title = $item['title'] ?? null;

		return is_scalar($title) ? (string)$title : '';
	}
}
