<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\CheckList\Exception\CheckListException;
use Bitrix\Tasks\CheckList\Template\TemplateCheckListFacade;
use Bitrix\Tasks\Control\Exception\TemplateNotFoundException;
use Bitrix\Tasks\Integration\Disk\Rest\Attachment;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemCycleException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemForeignEntityException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Logger;
use Bitrix\Tasks\V2\Internal\Repository\CheckListEntityRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\CheckListRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\CheckListMapper;
use Bitrix\Tasks\V2\Internal\Repository\Template\Select;
use Bitrix\Tasks\V2\Internal\Repository\Template\TemplateReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopyException;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopyPreparation;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopySource;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopyStepService;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Prepare\Save\CheckListEntityFieldService;
use Bitrix\Tasks\V2\Internal\Service\Consistency\PostCommitActionCollection;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateMutationService;
use Bitrix\Tasks\V2\Internal\Service\Trait\ApplicationErrorTrait;
use Bitrix\Tasks\V2\Internal\Service\UpdateTemplateService;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Throwable;

class CheckListTemplateService extends BaseCheckListService
{
	use ApplicationErrorTrait;

	private const NEW_FILE_PREFIX = 'n';

	public function __construct(
		private readonly CheckListRepositoryInterface $checkListRepository,
		private readonly CheckListEntityRepositoryInterface $checkListEntityRepository,
		private readonly TemplateReadRepositoryInterface $templateReadRepository,
		private readonly CheckListEntityFieldService $checkListEntityFieldService,
		private readonly TemplateCheckListFacade $checkListFacade,
		private readonly CheckListMapper $checkListMapper,
		private readonly CheckListIdService $checkListIdService,
		private readonly NodeIdGenerator $nodeIdGenerator,
		private readonly UpdateTemplateService $updateTemplateService,
		private readonly TemplateMutationService $templateMutationService,
		private readonly CopyStepService $copyStepService,
		CheckListProvider $checkListProvider,
		CheckListFacadeResolver $checkListFacadeResolver,
		Logger $logger,
	)
	{
		parent::__construct($checkListProvider, $checkListFacadeResolver, $logger);
	}

	public function complete(array $ids, int $userId, ?int $templateId = null): Entity\CheckList
	{
		return $this->changeTemplateItemsStatus($ids, $userId, true, $templateId);
	}

	public function renew(array $ids, int $userId, ?int $templateId = null): Entity\CheckList
	{
		return $this->changeTemplateItemsStatus($ids, $userId, false, $templateId);
	}

	/**
	 * @throws CopyException when the draft is rejected by the copy step or the write fails in copy mode.
	 */
	public function save(
		array $checkLists,
		int $templateId,
		int $userId,
		?CopySource $copySource = null,
		bool $resolveCurrentState = false,
	): Entity\Template
	{
		return $this->templateMutationService->execute(
			$templateId,
			function (PostCommitActionCollection $postCommitActions) use (
				$checkLists,
				$templateId,
				$userId,
				$copySource,
				$resolveCurrentState,
			): Entity\Template
			{
				$template = $this->getTemplate($templateId);

				if ($copySource !== null)
				{
					return $this->saveCopy(
						$checkLists,
						$copySource,
						$template,
						$templateId,
						$userId,
						$postCommitActions,
					);
				}

				$existingCheckList = null;

				if ($resolveCurrentState)
				{
					$existingCheckList = $this->getCheckList($templateId);
					$checkLists = $this->resolveCurrentSavePayload(
						$checkLists,
						$existingCheckList,
						$templateId,
					);
				}

				return $this->saveInternal(
					$checkLists,
					$templateId,
					$userId,
					$postCommitActions,
					$existingCheckList,
					$template,
					$resolveCurrentState,
				);
			},
		);
	}

	/**
	 * @throws CopyException
	 */
	private function saveCopy(
		array $checkLists,
		CopySource $copySource,
		Entity\Template $template,
		int $templateId,
		int $userId,
		PostCommitActionCollection $postCommitActions,
	): Entity\Template
	{
		$preparation = $this->prepareCopy($checkLists, $copySource, $templateId, $userId);

		try
		{
			$checkListsToUpdate = $this->buildNodes($preparation->items, $templateId);
		}
		catch (Throwable $exception)
		{
			// Nothing has been written yet, so the clones the copy step created are safe to drop.
			$this->copyStepService->discardClones($preparation->clones, $userId);

			throw CopyException::copyFailed($exception);
		}

		try
		{
			return $this->write($template, $templateId, $userId, $checkListsToUpdate, $postCommitActions);
		}
		catch (Throwable $exception)
		{
			// The template write has no transaction, so clones of partially written items stay attached (D-8).
			throw CopyException::copyFailed($exception);
		}
	}

	/**
	 * @throws CopyException
	 */
	private function prepareCopy(
		array $checkLists,
		CopySource $copySource,
		int $templateId,
		int $userId,
	): CopyPreparation
	{
		return $this->copyStepService->prepare(
			items: $checkLists,
			source: $copySource,
			targetType: Entity\CheckList\Type::Template,
			existingTree: $this->checkListRepository->getByEntity($templateId, Entity\CheckList\Type::Template),
			userId: $userId,
		);
	}

	private function saveInternal(
		array $checkLists,
		int $templateId,
		int $userId,
		PostCommitActionCollection $postCommitActions,
		?Entity\CheckList $existingCheckList = null,
		?Template $template = null,
		bool $strictAttachments = true,
	): Entity\Template
	{
		$template ??= $this->getTemplate($templateId);

		$checkLists = $strictAttachments
			? $this->canonicalizeAttachments($checkLists, $templateId, $existingCheckList)
			: $this->keepOmittedAttachments($checkLists, $templateId);
		$checkListsToUpdate = $this->buildNodes($checkLists, $templateId);

		return $this->write($template, $templateId, $userId, $checkListsToUpdate, $postCommitActions);
	}

	private function buildNodes(array $checkLists, int $templateId): array
	{
		$checkLists = $this->checkListEntityFieldService->prepare($checkLists, $templateId, Entity\CheckList\Type::Template);
		$this->assertValidGraph($checkLists);

		return $this->checkListMapper->mapToNodes($checkLists)->toArray();
	}

	private function write(
		Entity\Template $template,
		int $templateId,
		int $userId,
		array $checkListsToUpdate,
		PostCommitActionCollection $postCommitActions,
	): Entity\Template
	{
		$nodes = $this->checkListProvider->merge(
			entityId: $templateId,
			userId: $userId,
			checkLists: $checkListsToUpdate,
			type: Entity\CheckList\Type::Template,
		);

		if ($nodes === null)
		{
			throw new CheckListException($this->getApplicationError());
		}

		$accomplices = $this->mergeMembers($template->accomplices, $nodes->getAccomplices());
		$auditors = $this->mergeMembers($template->auditors, $nodes->getAuditors());

		$updatedTemplate = new Entity\Template(
			id: $templateId,
			checklist: $this->checkListMapper->mapToArray($nodes),
			accomplices: $accomplices,
			auditors: $auditors,
		);

		$config = new UpdateConfig(userId: $userId, postCommitActions: $postCommitActions);

		$this->updateTemplateService->update(template: $updatedTemplate, config: $config, useConsistency: false);

		return $updatedTemplate;
	}

	/**
	 * @throws ArgumentException when the title of the item to add is not set.
	 * @throws CheckListItemForeignEntityException when the parent of the item to add is not an item of the template.
	 * @throws CheckListNotFoundException when the added item cannot be identified after saving.
	 */
	public function addItem(Entity\CheckList\CheckListItem $item, int $templateId, int $userId): Entity\CheckList\CheckListItem
	{
		if ($item->title === null)
		{
			throw new ArgumentException('Title must be set');
		}

		return $this->templateMutationService->execute(
			$templateId,
			function (PostCommitActionCollection $postCommitActions) use ($item, $templateId, $userId): Entity\CheckList\CheckListItem
			{
				$existingCheckLists = $this->getCheckList($templateId);

				$parentId = $item->parentId ?? 0;
				$parent = $parentId === 0 ? null : $this->getItem($existingCheckLists, $parentId, $templateId);

				$siblings = $this->getSiblings($existingCheckLists, $parentId);
				$siblingSortIndexes = array_map(
					static fn (Entity\CheckList\CheckListItem $sibling): ?int => $sibling->sortIndex,
					$siblings,
				);
				$occupiedPosition = $item->sortIndex === null
					? false
					: array_search($item->sortIndex, $siblingSortIndexes, true)
				;

				$newItem = new Entity\CheckList\CheckListItem(
					nodeId: $this->nodeIdGenerator->generate($item->title . $parentId . $templateId),
					title: $item->title,
					creator: $item->creator,
					toggledBy: $item->toggledBy,
					toggledDate: $item->toggledDate,
					accomplices: $item->accomplices,
					auditors: $item->auditors,
					attachments: $item->attachments,
					isComplete: $item->isComplete,
					isImportant: $item->isImportant,
					parentId: $parentId,
					parentNodeId: $parent?->nodeId,
					sortIndex: $occupiedPosition === false
						? ($item->sortIndex ?? $this->getNextSortIndex($existingCheckLists, $parentId))
						: $occupiedPosition,
					actions: $item->actions,
					collapsed: $item->collapsed,
					expanded: $item->expanded,
				);

				$idsBefore = $existingCheckLists->getIds();

				$checkListsToSave = $this->buildCheckListsPayload($existingCheckLists);
				$checkListsToSave[] = $this->buildItemPayload($newItem);

				if ($occupiedPosition !== false)
				{
					foreach ($siblings as $index => $sibling)
					{
						$checkListsToSave[$sibling->id]['sortIndex'] = $index < $occupiedPosition ? $index : $index + 1;
					}
				}

				$this->saveInternal(
					checkLists: $checkListsToSave,
					templateId: $templateId,
					userId: $userId,
					postCommitActions: $postCommitActions,
					existingCheckList: $existingCheckLists,
				);

				if ($occupiedPosition !== false)
				{
					$this->restoreDenseSortIndexes($templateId, [$parentId]);
				}

				$addedCheckLists = $this->getCheckList($templateId);
				$addedIds = array_values(array_diff($addedCheckLists->getIds(), $idsBefore));

				if (count($addedIds) !== 1)
				{
					throw new CheckListNotFoundException();
				}

				return $this->getItem($addedCheckLists, $addedIds[0], $templateId);
			},
		);
	}

	/**
	 * @throws ArgumentException when the id of the item to update is not set.
	 * @throws CheckListItemForeignEntityException when the item or its target parent is not an item of the template.
	 * @throws CheckListItemCycleException when the target parent is the item itself or its descendant.
	 */
	public function updateItem(Entity\CheckList\CheckListItem $item, int $templateId, int $userId): Entity\Template
	{
		if ($item->id === null)
		{
			throw new ArgumentException('Id must be set');
		}

		return $this->templateMutationService->execute(
			$templateId,
			fn (PostCommitActionCollection $postCommitActions): Entity\Template => $this->updateItemInternal(
				$item,
				$templateId,
				$userId,
				$postCommitActions,
			),
		);
	}

	private function updateItemInternal(
		Entity\CheckList\CheckListItem $item,
		int $templateId,
		int $userId,
		PostCommitActionCollection $postCommitActions,
	): Entity\Template
	{
		$existingCheckLists = $this->getCheckList($templateId);

		$existingItem = $this->getItem($existingCheckLists, $item->id, $templateId);
		$positionChanged = $item->parentId !== null || $item->sortIndex !== null;
		$targetParentId = $item->parentId ?? ($existingItem->parentId ?? 0);
		$targetSortIndex = $item->sortIndex ?? ($existingItem->sortIndex ?? 0);

		$updatedItem = new Entity\CheckList\CheckListItem(
			id: $existingItem->id,
			nodeId: $item->nodeId ?? $existingItem->nodeId,
			title: $item->title ?? $existingItem->title,
			creator: $item->creator ?? $existingItem->creator,
			toggledBy: $item->toggledBy ?? $existingItem->toggledBy,
			toggledDate: $item->toggledDate ?? $existingItem->toggledDate,
			accomplices: $item->accomplices ?? $existingItem->accomplices,
			auditors: $item->auditors ?? $existingItem->auditors,
			attachments: $item->attachments ?? $existingItem->attachments,
			isComplete: $item->isComplete ?? $existingItem->isComplete,
			isImportant: $item->isImportant ?? $existingItem->isImportant,
			parentId: $targetParentId,
			parentNodeId: $item->parentNodeId ?? $existingItem->parentNodeId,
			sortIndex: $targetSortIndex,
			actions: $item->actions ?? $existingItem->actions,
			collapsed: $item->collapsed ?? $existingItem->collapsed,
			expanded: $item->expanded ?? $existingItem->expanded,
		);

		if ($positionChanged)
		{
			[$checkListsToSave, $touchedParentIds] = $this->buildPositionedPayload(
				$existingCheckLists,
				$existingItem,
				$targetParentId,
				$targetSortIndex,
				$templateId,
			);

			$position = array_intersect_key(
				$checkListsToSave[$item->id],
				[
					'parentId' => true,
					'parentNodeId' => true,
					'sortIndex' => true,
				],
			);
			$checkListsToSave[$item->id] = array_replace($this->buildItemPayload($updatedItem), $position);
		}
		else
		{
			$checkListsToSave = $this->buildCheckListsPayload($existingCheckLists);
			$checkListsToSave[$item->id] = $this->buildItemPayload($updatedItem);
			$touchedParentIds = [];
		}

		$template = $this->saveInternal(
			$checkListsToSave,
			$templateId,
			$userId,
			$postCommitActions,
			$existingCheckLists,
		);

		if ($touchedParentIds !== [])
		{
			$this->restoreDenseSortIndexes($templateId, $touchedParentIds);
		}

		return $template;
	}

	/**
	 * Deletes the item together with its whole subtree.
	 *
	 * @throws CheckListItemForeignEntityException when the item to delete is not an item of the template.
	 */
	public function deleteItem(int $id, int $templateId, int $userId): void
	{
		$this->templateMutationService->execute(
			$templateId,
			fn (PostCommitActionCollection $postCommitActions) => $this->deleteItemInternal(
				$id,
				$templateId,
				$userId,
				$postCommitActions,
			),
		);
	}

	private function deleteItemInternal(
		int $id,
		int $templateId,
		int $userId,
		PostCommitActionCollection $postCommitActions,
	): void
	{
		$existingCheckLists = $this->getCheckList($templateId);

		$item = $this->getItem($existingCheckLists, $id, $templateId);
		$sourceParentId = $item->parentId ?? 0;

		foreach ($this->getSubtreeIds($existingCheckLists, $id) as $idToDelete)
		{
			$existingCheckLists->remove($idToDelete);
		}

		$checkListsToSave = $this->buildCheckListsPayload($existingCheckLists);
		foreach ($this->getSiblings($existingCheckLists, $sourceParentId) as $index => $sibling)
		{
			$checkListsToSave[$sibling->id]['sortIndex'] = $index;
		}

		$this->saveInternal(
			$checkListsToSave,
			$templateId,
			$userId,
			$postCommitActions,
			$existingCheckLists,
		);
		$this->restoreDenseSortIndexes($templateId, [$sourceParentId]);
	}

	/**
	 * @param int $sortIndex Absolute position inside the target parent, out of range values are clamped to it.
	 *
	 * @throws CheckListItemForeignEntityException when the item or the target parent is not an item of the template.
	 * @throws CheckListItemCycleException when the target parent is the item itself or its descendant.
	 */
	public function moveItem(int $id, int $templateId, ?int $parentId, int $sortIndex, int $userId): Entity\Template
	{
		return $this->templateMutationService->execute(
			$templateId,
			fn (PostCommitActionCollection $postCommitActions): Entity\Template => $this->moveItemInternal(
				$id,
				$templateId,
				$parentId,
				$sortIndex,
				$userId,
				$postCommitActions,
			),
		);
	}

	private function moveItemInternal(
		int $id,
		int $templateId,
		?int $parentId,
		int $sortIndex,
		int $userId,
		PostCommitActionCollection $postCommitActions,
	): Entity\Template
	{
		$existingCheckLists = $this->getCheckList($templateId);

		$item = $this->getItem($existingCheckLists, $id, $templateId);

		$targetParentId = $parentId ?? 0;
		[$checkListsToSave, $touchedParentIds] = $this->buildPositionedPayload(
			$existingCheckLists,
			$item,
			$targetParentId,
			$sortIndex,
			$templateId,
		);

		$template = $this->saveInternal(
			$checkListsToSave,
			$templateId,
			$userId,
			$postCommitActions,
			$existingCheckLists,
		);

		$this->restoreDenseSortIndexes($templateId, $touchedParentIds);

		return $template;
	}

	/**
	 * Adds the files to the attachments of the item, keeping the ones it already has.
	 *
	 * @param array $fileIds Identifiers of the disk objects, with or without the `n` prefix.
	 *
	 * @throws CheckListItemForeignEntityException when the item is not an item of the template.
	 */
	public function attachFiles(int $id, int $templateId, array $fileIds, int $userId): Entity\Template
	{
		return $this->templateMutationService->executeStandalone(
			$templateId,
			function () use ($id, $templateId, $fileIds, $userId): Entity\Template
			{
				$checkList = $this->getCheckList($templateId);
				$item = $this->getItem($checkList, $id, $templateId);
				$currentAttachmentIds = $item->attachments?->getIds() ?? [];
				$values = $currentAttachmentIds;
				$attachedFileIds = [];
				foreach ($item->attachments?->getEntities() ?? [] as $attachment)
				{
					$attachedFileIds[(string)$attachment->fileId] = true;
				}

				foreach ($fileIds as $fileId)
				{
					$fileId = ltrim((string)$fileId, self::NEW_FILE_PREFIX);
					if ($fileId === '' || preg_match('/^[0-9]+$/D', $fileId) !== 1 || (int)$fileId <= 0)
					{
						throw new ArgumentException('Invalid disk file identifier.');
					}

					if (isset($attachedFileIds[$fileId]))
					{
						continue;
					}

					$values[] = self::NEW_FILE_PREFIX . $fileId;
					$attachedFileIds[$fileId] = true;
				}

				if ($values !== $currentAttachmentIds)
				{
					$this->replaceAttachments($id, $values, $userId);
				}

				return new Entity\Template(id: $templateId);
			},
		);
	}

	/**
	 * @param array $attachmentIds Identifiers of the attachments of the item, not of the disk objects behind them.
	 *
	 * @throws CheckListItemForeignEntityException when the item is not an item of the template or an attachment
	 *     does not belong to the item.
	 */
	public function detachFiles(int $id, int $templateId, array $attachmentIds, int $userId): Entity\Template
	{
		return $this->templateMutationService->executeStandalone(
			$templateId,
			function () use ($id, $templateId, $attachmentIds, $userId): Entity\Template
			{
				$checkList = $this->getCheckList($templateId);
				$item = $this->getItem($checkList, $id, $templateId);
				$currentAttachmentIds = $item->attachments?->getIds() ?? [];
				$attachmentIds = array_map('intval', $attachmentIds);

				if (array_diff($attachmentIds, $currentAttachmentIds) !== [])
				{
					throw new CheckListItemForeignEntityException($id, $templateId);
				}

				$remainingAttachmentIds = array_values(array_diff($currentAttachmentIds, $attachmentIds));

				$this->replaceAttachments(
					$id,
					$remainingAttachmentIds === [] ? [''] : $remainingAttachmentIds,
					$userId,
				);

				return new Entity\Template(id: $templateId);
			},
		);
	}

	/**
	 * Uploads the file to the disk and attaches it to the item the way the current api does it: the disk mechanism
	 * has no entry point which only saves the file, therefore the operation writes the user field itself instead of
	 * going through the template update pipeline.
	 *
	 * @return int Identifier of the created attachment.
	 *
	 * @throws CheckListItemForeignEntityException when the item is not an item of the template.
	 * @throws SystemException when the disk mechanism has not returned the identifier of the attachment.
	 */
	public function uploadAttachment(int $id, int $templateId, string $name, string $content, int $userId): int
	{
		return $this->templateMutationService->executeStandalone(
			$templateId,
			function () use ($id, $templateId, $name, $content, $userId): int
			{
				$this->assertItemBelongsToTemplate($id, $templateId);

				$attachmentId = Attachment::addWithCompensation(
					$id,
					[
						'NAME' => $name,
						'CONTENT' => $content,
					],
					[
						'USER_ID' => $userId,
						'ENTITY_ID' => TemplateCheckListFacade::$userFieldsEntityIdName,
						'FIELD_NAME' => 'UF_CHECKLIST_FILES',
					],
				);

				if (empty($attachmentId))
				{
					throw new SystemException('Attachment is not created');
				}

				return (int)$attachmentId;
			},
		);
	}

	/**
	 * @throws CheckListNotFoundException when there is no item with such id at all.
	 * @throws CheckListItemForeignEntityException when the item belongs to another template.
	 */
	public function assertItemBelongsToTemplate(int $id, int $templateId): void
	{
		$entityId = $this->checkListEntityRepository->getIdByCheckListId($id, Entity\CheckList\Type::Template);

		if ($entityId !== $templateId)
		{
			throw new CheckListItemForeignEntityException($id, $templateId);
		}
	}

	/**
	 * @param int[] $ids
	 *
	 * @throws CheckListItemForeignEntityException when any of the items is not an item of the template.
	 */
	public function assertItemsBelongToTemplate(array $ids, int $templateId): void
	{
		$templateItemIds = array_fill_keys(
			$this->checkListRepository->getIdsByEntity($templateId, Entity\CheckList\Type::Template),
			true,
		);

		foreach ($ids as $id)
		{
			$id = (int)$id;
			if (!isset($templateItemIds[$id]))
			{
				throw new CheckListItemForeignEntityException($id, $templateId);
			}
		}
	}

	protected function getEntity(int $entityId): ?Template
	{
		return $this->templateReadRepository->getById($entityId);
	}

	protected function getEntityType(): Entity\CheckList\Type
	{
		return Entity\CheckList\Type::Template;
	}

	protected function mergeMembers(UserCollection $templateUserCollection, array $nodeMembers): ?UserCollection
	{
		if (!$nodeMembers)
		{
			return null;
		}

		$members = array_unique(array_merge($nodeMembers, $templateUserCollection->getIds()));

		return UserCollection::mapFromIds($members);
	}

	private function getCheckList(int $templateId): Entity\CheckList
	{
		return $this->checkListRepository->getByEntity($templateId, Entity\CheckList\Type::Template);
	}

	private function getTemplate(int $templateId): Template
	{
		$template = $this->templateReadRepository->getById($templateId, new Select(members: true));

		if ($template === null)
		{
			throw new TemplateNotFoundException();
		}

		return $template;
	}

	private function changeTemplateItemsStatus(
		array $ids,
		int $userId,
		bool $isComplete,
		?int $templateId,
	): Entity\CheckList
	{
		Collection::normalizeArrayValuesByInt($ids, false);
		if ($ids === [])
		{
			throw new ArgumentException('IDs are required');
		}

		$templateId ??= $this->checkListEntityRepository->getIdByCheckListId(
			reset($ids),
			Entity\CheckList\Type::Template,
		);

		return $this->templateMutationService->execute(
			$templateId,
			function () use ($ids, $userId, $isComplete, $templateId): Entity\CheckList
			{
				$this->assertItemsBelongToTemplate($ids, $templateId);

				$facade = $this->checkListFacadeResolver->resolveByType($this->getEntityType());
				$result = $this->applyItemsStatusStrict(
					facade: $facade,
					ids: $ids,
					userId: $userId,
					isComplete: $isComplete,
					entityId: $templateId,
					entityItemsFields: $facade::getList([], ['ID' => $ids]),
					existingCheckList: $this->getCheckList($templateId),
				);

				if (!$result->isSuccess())
				{
					$this->logger->logWarning($result->getErrors());
					$message = implode('; ', $result->getErrorMessages());

					throw new CheckListException($message ?: 'Checklist item status is not updated.');
				}

				$newCheckList = $result->getCheckList();
				if ($newCheckList === null)
				{
					throw new CheckListException('Checklist item status is not updated.');
				}

				return $newCheckList;
			},
		);
	}

	/**
	 * @throws CheckListItemForeignEntityException
	 */
	private function getItem(
		Entity\CheckList $checkList,
		int $id,
		int $templateId,
	): Entity\CheckList\CheckListItem
	{
		$item = $checkList->findOneById($id);

		if (!$item instanceof Entity\CheckList\CheckListItem)
		{
			throw new CheckListItemForeignEntityException($id, $templateId);
		}

		return $item;
	}

	private function resolveCurrentSavePayload(
		array $checkLists,
		Entity\CheckList $existingCheckList,
		int $templateId,
	): array
	{
		$existingById = [];
		/** @var Entity\CheckList\CheckListItem $existingItem */
		foreach ($existingCheckList as $existingItem)
		{
			$existingById[$existingItem->id] = $existingItem;
		}

		$positions = [];
		$payload = [];

		foreach ($checkLists as $index => $checkList)
		{
			if (!is_array($checkList))
			{
				throw new ArgumentException("Check list item {$index} must be an array.");
			}

			$item = Entity\CheckList\CheckListItem::mapFromArray($checkList);
			$id = $this->checkListIdService->resolveId($checkList['id'] ?? null);
			$current = $id === null
				? null
				: ($existingById[$id] ?? throw new CheckListItemForeignEntityException($id, $templateId));

			$parentId = $item->parentId ?? $current?->parentId ?? 0;
			$parent = $parentId === 0
				? null
				: ($existingById[$parentId] ?? throw new CheckListItemForeignEntityException($parentId, $templateId));

			$title = $item->title ?? $current?->title;
			if ($title === null)
			{
				throw new ArgumentException('Title must be set');
			}

			$sortIndex = $item->sortIndex;
			if ($sortIndex === null)
			{
				$positions[$parentId] ??= 0;
				$sortIndex = $positions[$parentId]++;
			}

			$resolvedItem = new Entity\CheckList\CheckListItem(
				id: $id,
				nodeId: $current?->nodeId
					?? $item->nodeId
					?? $this->nodeIdGenerator->generate($title . $parentId . $templateId . $index),
				title: $title,
				accomplices: $item->accomplices ?? $current?->accomplices,
				auditors: $item->auditors ?? $current?->auditors,
				isComplete: $item->isComplete ?? $current?->isComplete,
				isImportant: $item->isImportant ?? $current?->isImportant,
				parentId: $parentId,
				parentNodeId: $parent?->nodeId ?? '0',
				sortIndex: $sortIndex,
			);

			$resolvedPayload = $resolvedItem->toArray();
			$resolvedPayload['attachments'] = $current === null
				? []
				: $this->buildAttachmentsPayload($current, $current->attachments?->getIds() ?? [], []);
			$payload[] = $resolvedPayload;
		}

		return $payload;
	}

	/**
	 * @throws CheckListItemCycleException
	 */
	private function assertValidGraph(array $checkLists): void
	{
		$keysById = [];
		$keysByNodeId = [];
		$itemsByKey = [];

		foreach ($checkLists as $checkList)
		{
			if (!is_array($checkList))
			{
				continue;
			}

			$id = $this->checkListIdService->resolveId($checkList['id'] ?? null) ?? 0;
			$nodeId = (string)($checkList['nodeId'] ?? '');
			$key = $nodeId !== '' ? 'node:' . $nodeId : ($id > 0 ? 'id:' . $id : null);

			if ($key === null)
			{
				continue;
			}

			if ($id > 0)
			{
				$keysById[$id] = $key;
			}
			if ($nodeId !== '')
			{
				$keysByNodeId[$nodeId] = $key;
			}

			$itemsByKey[$key] = $checkList;
		}

		$parents = [];
		foreach ($itemsByKey as $key => $checkList)
		{
			$parentId = $this->checkListIdService->resolveId($checkList['parentId'] ?? null) ?? 0;
			$parentNodeId = (string)($checkList['parentNodeId'] ?? '');

			$parentKey = null;
			if ($parentNodeId !== '' && $parentNodeId !== '0')
			{
				$parentKey = $keysByNodeId[$parentNodeId] ?? null;
			}
			elseif ($parentId > 0)
			{
				$parentKey = $keysById[$parentId] ?? null;
			}

			if ($parentKey !== null)
			{
				$parents[$key] = $parentKey;
			}
		}

		$checked = [];
		foreach (array_keys($parents) as $start)
		{
			$path = [];
			$cursor = $start;

			while (isset($parents[$cursor]))
			{
				if (isset($path[$cursor]))
				{
					$item = $itemsByKey[$cursor];

					throw new CheckListItemCycleException(
						$this->checkListIdService->resolveId($item['id'] ?? null) ?? 0,
						$this->checkListIdService->resolveId($item['parentId'] ?? null) ?? 0,
					);
				}

				if (isset($checked[$cursor]))
				{
					break;
				}

				$path[$cursor] = true;
				$cursor = $parents[$cursor];
			}

			$checked += $path;
		}
	}

	/**
	 * @throws CheckListItemCycleException
	 */
	private function assertNoCycle(Entity\CheckList $checkList, int $id, int $targetParentId): void
	{
		$cursor = $targetParentId;
		$visited = [];

		while ($cursor !== 0)
		{
			if ($cursor === $id || isset($visited[$cursor]))
			{
				throw new CheckListItemCycleException($id, $targetParentId);
			}
			$visited[$cursor] = true;

			$parent = $checkList->findOneById($cursor);

			$cursor = $parent instanceof Entity\CheckList\CheckListItem ? ($parent->parentId ?? 0) : 0;
		}
	}

	/**
	 * @return array{0: array, 1: int[]} Payload and identifiers of the parents whose order has changed.
	 */
	private function buildPositionedPayload(
		Entity\CheckList $checkList,
		Entity\CheckList\CheckListItem $item,
		int $targetParentId,
		int $sortIndex,
		int $templateId,
	): array
	{
		$targetParent = null;

		if ($targetParentId !== 0)
		{
			$targetParent = $this->getItem($checkList, $targetParentId, $templateId);
			$this->assertNoCycle($checkList, (int)$item->id, $targetParentId);
		}

		$sourceParentId = $item->parentId ?? 0;
		$payload = $this->buildCheckListsPayload($checkList);

		$payload[$item->id]['parentId'] = $targetParentId;
		$payload[$item->id]['parentNodeId'] = $targetParent?->nodeId;

		$targetSiblings = $this->getSiblings($checkList, $targetParentId, (int)$item->id);
		$position = min(max($sortIndex, 0), count($targetSiblings));
		array_splice($targetSiblings, $position, 0, [$item]);

		foreach ($targetSiblings as $index => $sibling)
		{
			$payload[$sibling->id]['sortIndex'] = $index;
		}

		if ($sourceParentId !== $targetParentId)
		{
			foreach ($this->getSiblings($checkList, $sourceParentId, (int)$item->id) as $index => $sibling)
			{
				$payload[$sibling->id]['sortIndex'] = $index;
			}
		}

		return [$payload, array_values(array_unique([$targetParentId, $sourceParentId]))];
	}

	/**
	 * The legacy merge writes back only the items whose sort index it has changed itself, and its own shift of
	 * the colliding siblings can move the rest, so the numbering it leaves inside a touched parent may have
	 * gaps. The order it leaves is the one of the payload, therefore the dense numbering promised by the
	 * operation is restored from that order.
	 */
	private function restoreDenseSortIndexes(int $templateId, array $parentIds): void
	{
		$checkList = $this->getCheckList($templateId);

		$misplacedSortIndexes = [];
		foreach (array_unique($parentIds) as $parentId)
		{
			foreach ($this->getSiblings($checkList, $parentId) as $index => $sibling)
			{
				if ($sibling->sortIndex !== $index)
				{
					$misplacedSortIndexes[$sibling->id] = $index;
				}
			}
		}

		if ($misplacedSortIndexes === [])
		{
			return;
		}

		$facade = $this->checkListFacadeResolver->resolveByType(Entity\CheckList\Type::Template);

		/** @var DataManager $dataClass */
		$dataClass = $facade::getCheckListDataController();

		$cases = [];
		foreach ($misplacedSortIndexes as $id => $sortIndex)
		{
			$cases[] = sprintf('WHEN %d THEN %d', (int)$id, $sortIndex);
		}

		$tableName = $dataClass::getTableName();
		$sortColumn = $dataClass::getSortColumnName();
		$ids = implode(', ', array_map('intval', array_keys($misplacedSortIndexes)));
		$sql = sprintf(
			'UPDATE %s SET %s = CASE ID %s END WHERE ID IN (%s) AND TEMPLATE_ID = %d',
			$tableName,
			$sortColumn,
			implode(' ', $cases),
			$ids,
			$templateId,
		);

		try
		{
			Application::getConnection()->queryExecute($sql);
		}
		catch (SqlQueryException $exception)
		{
			throw new CheckListException($exception->getMessage(), previous: $exception);
		}
	}

	/**
	 * @return Entity\CheckList\CheckListItem[] Items of the parent ordered by their current position.
	 */
	private function getSiblings(Entity\CheckList $checkList, int $parentId, int $excludedId = 0): array
	{
		$siblings = [];

		/** @var Entity\CheckList\CheckListItem $item */
		foreach ($checkList as $item)
		{
			if ($item->id === $excludedId || ($item->parentId ?? 0) !== $parentId)
			{
				continue;
			}

			$siblings[] = $item;
		}

		usort(
			$siblings,
			static fn (Entity\CheckList\CheckListItem $first, Entity\CheckList\CheckListItem $second): int => [$first->sortIndex, $first->id] <=> [$second->sortIndex, $second->id],
		);

		return $siblings;
	}

	private function getNextSortIndex(Entity\CheckList $checkList, int $parentId): int
	{
		$sortIndexes = [];

		/** @var Entity\CheckList\CheckListItem $item */
		foreach ($checkList as $item)
		{
			if (($item->parentId ?? 0) !== $parentId)
			{
				continue;
			}

			$sortIndexes[] = $item->sortIndex ?? 0;
		}

		return $sortIndexes === [] ? 0 : max($sortIndexes) + 1;
	}

	/**
	 * @return array Items of the check list in the form of the save payload, keyed by their identifiers.
	 */
	private function buildCheckListsPayload(Entity\CheckList $checkLists): array
	{
		$payload = [];

		/** @var Entity\CheckList\CheckListItem $checkList */
		foreach ($checkLists as $checkList)
		{
			$payload[$checkList->id] = $this->buildItemPayload($checkList);
		}

		return $payload;
	}

	private function buildItemPayload(Entity\CheckList\CheckListItem $item): array
	{
		$payload = $item->toArray();

		$payload['attachments'] = $this->buildAttachmentsPayload($item, $item->attachments?->getIds() ?? [], []);

		return $payload;
	}

	/**
	 * Every operation rewrites the whole list of the items, so the elements are given in the same form the items of
	 * the list already have, and the legacy field normalization turns them into its own map of attachments: the key
	 * of an existing attachment is its identifier, the key of a newly attached file is `n{fileId}`. The elements are
	 * keyed that way here as well, because the normalization drops the key an element stands on and writes the
	 * element back under the key it reads from the value: positional keys collide with the keys it writes, and the
	 * elements standing on them are lost. The rule holds for the attachments of every item of the payload, not only
	 * of the addressed one: an item whose attachments are given as they are loses them just the same, even though
	 * the operation does not address it.
	 *
	 * An attachment which has no identifier of its own is a file to attach rather than an attachment to keep.
	 *
	 * @param array<int, int|null> $keepAttachmentIds Identifiers of the attachments of the item to keep.
	 * @param array $newFileIds Identifiers of the disk objects to attach, with or without the `n` prefix.
	 */
	private function buildAttachmentsPayload(
		Entity\CheckList\CheckListItem $item,
		array $keepAttachmentIds,
		array $newFileIds,
	): array
	{
		$payload = [];
		$keepAttachmentIdSet = [];
		$keepNewAttachments = false;
		foreach ($keepAttachmentIds as $attachmentId)
		{
			if ($attachmentId === null)
			{
				$keepNewAttachments = true;

				continue;
			}

			$keepAttachmentIdSet[$attachmentId] = true;
		}

		/** @var Entity\Attachment $attachment */
		foreach ($item->attachments?->getEntities() ?? [] as $attachment)
		{
			if ($attachment->id === null)
			{
				if (!$keepNewAttachments)
				{
					continue;
				}

				$newFileIds[] = $attachment->fileId;

				continue;
			}
			if (!isset($keepAttachmentIdSet[$attachment->id]))
			{
				continue;
			}

			$payload[$attachment->id] = [
				'id' => $attachment->id,
				'fileId' => $attachment->fileId,
			];
		}

		foreach ($newFileIds as $fileId)
		{
			$fileId = (string)$fileId;

			if (!str_starts_with($fileId, self::NEW_FILE_PREFIX))
			{
				$fileId = self::NEW_FILE_PREFIX . $fileId;
			}

			$payload[$fileId] = [
				'id' => $fileId,
				'fileId' => $fileId,
			];
		}

		return $payload;
	}

	private function canonicalizeAttachments(
		array $checkLists,
		int $templateId,
		?Entity\CheckList $existingCheckList = null,
	): array
	{
		$containsExistingItems = false;
		foreach ($checkLists as $checkList)
		{
			if (
				is_array($checkList)
				&& !$this->checkListIdService->isNew($checkList['id'] ?? $checkList['ID'] ?? null)
			)
			{
				$containsExistingItems = true;

				break;
			}
		}

		$existingById = [];
		foreach ($containsExistingItems ? ($existingCheckList ?? $this->getCheckList($templateId)) : [] as $item)
		{
			$existingById[(int)$item->id] = $item;
		}

		foreach ($checkLists as &$checkList)
		{
			if (!is_array($checkList))
			{
				continue;
			}

			$hasAttachments = array_key_exists('attachments', $checkList) || array_key_exists('ATTACHMENTS', $checkList);
			$field = array_key_exists('ATTACHMENTS', $checkList) ? 'ATTACHMENTS' : 'attachments';
			$id = $this->checkListIdService->resolveId($checkList['id'] ?? $checkList['ID'] ?? null) ?? 0;
			$attachments = $checkList[$field] ?? [];

			if ($id <= 0)
			{
				if ($hasAttachments && !empty($attachments))
				{
					throw new ArgumentException('Checklist attachments must be changed through attachment actions.');
				}

				if ($hasAttachments)
				{
					$checkList[$field] = [];
				}

				continue;
			}

			$item = $existingById[$id] ?? throw new CheckListItemForeignEntityException($id, $templateId);
			$currentIds = array_map('intval', $item->attachments?->getIds() ?? []);
			$requestedIds = $hasAttachments
				? $this->extractAttachmentIds(is_array($attachments) ? $attachments : [])
				: $currentIds;
			sort($currentIds, SORT_NUMERIC);
			sort($requestedIds, SORT_NUMERIC);

			if ($currentIds !== $requestedIds)
			{
				throw new ArgumentException('Checklist attachments must be changed through attachment actions.');
			}

			$checkList[$field] = $this->buildAttachmentsPayload($item, $currentIds, []);
		}
		unset($checkList);

		return $checkLists;
	}

	private function keepOmittedAttachments(array $checkLists, int $templateId): array
	{
		$omittedIds = [];
		foreach ($checkLists as $index => $checkList)
		{
			if (
				!is_array($checkList)
				|| array_key_exists('attachments', $checkList)
				|| array_key_exists('ATTACHMENTS', $checkList)
			)
			{
				continue;
			}

			$id = $this->checkListIdService->resolveId($checkList['id'] ?? $checkList['ID'] ?? null) ?? 0;
			if ($id > 0)
			{
				$omittedIds[$index] = $id;
			}
		}

		if ($omittedIds === [])
		{
			return $checkLists;
		}

		$existingById = [];
		foreach ($this->getCheckList($templateId) as $item)
		{
			$existingById[(int)$item->id] = $item;
		}

		foreach ($omittedIds as $index => $id)
		{
			$item = $existingById[$id] ?? null;
			if ($item === null)
			{
				continue;
			}

			$currentIds = array_map('intval', $item->attachments?->getIds() ?? []);
			$checkLists[$index]['attachments'] = $this->buildAttachmentsPayload($item, $currentIds, []);
		}

		return $checkLists;
	}

	private function extractAttachmentIds(array $attachments): array
	{
		$ids = [];

		foreach ($attachments as $key => $attachment)
		{
			$id = null;
			if (is_array($attachment))
			{
				$id = $attachment['id'] ?? $attachment['ID'] ?? null;
			}
			elseif (is_int($key) && $key > 0)
			{
				$id = $key;
			}
			else
			{
				$id = $attachment;
			}

			if (!is_numeric($id) || (int)$id <= 0)
			{
				throw new ArgumentException('Checklist attachments must be changed through attachment actions.');
			}

			$ids[] = (int)$id;
		}

		$ids = array_values(array_unique($ids));

		return $ids;
	}

	private function replaceAttachments(int $itemId, array $values, int $userId): void
	{
		$isUpdated = Attachment::replace(
			$itemId,
			$values,
			[
				'USER_ID' => $userId,
				'ENTITY_ID' => TemplateCheckListFacade::$userFieldsEntityIdName,
				'FIELD_NAME' => 'UF_CHECKLIST_FILES',
			],
		);

		if (!$isUpdated)
		{
			throw new SystemException('Checklist attachments are not updated.');
		}
	}
}
