<?php

namespace Bitrix\Crm\AutomatedSolution;

use Bitrix\Crm\AutomatedSolution\Action\Add;
use Bitrix\Crm\AutomatedSolution\Action\BindTypeToAutomatedSolution;
use Bitrix\Crm\AutomatedSolution\Action\Delete;
use Bitrix\Crm\AutomatedSolution\Action\LegacySet;
use Bitrix\Crm\AutomatedSolution\Action\Read\Fetch;
use Bitrix\Crm\AutomatedSolution\Action\Read\FetchAdditionalBindings;
use Bitrix\Crm\AutomatedSolution\Action\Read\FetchBoundTypeIds;
use Bitrix\Crm\AutomatedSolution\Action\SetTypeAdditionalBindings;
use Bitrix\Crm\AutomatedSolution\Action\UnbindTypeFromAutomatedSolution;
use Bitrix\Crm\AutomatedSolution\Action\Update;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\AutomatedSolution\Support\CustomSectionsSnapshot;
use Bitrix\Crm\AutomatedSolution\Support\TypeFilter;
use Bitrix\Crm\AutomatedSolution\Support\TypeWorkspaces;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Integration\Intranet\CustomSection;
use Bitrix\Crm\Integration\Intranet\CustomSectionProvider;
use Bitrix\Crm\Integration\Intranet\SystemPageProvider\StartPage;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Model\Dynamic\Type;
use Bitrix\Crm\Security\Notification\EntityPermsNotificationTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class AutomatedSolutionManager
{
	public const MODULE_ID = 'crm';

	/** @var CustomSection[] | null $customSections */
	protected ?array $intranetCustomSections = null;

	protected ?array $automatedSolutions = null;
	protected ?array $automatedSolutionsForPermissions = null;
	protected ?array $automatedSolutionSourceIds = null;

	protected ?array $automatedSolutionsByCode = null;

	/** @var array[]|null rows of FetchAdditionalBindings */
	private ?array $additionalBindings = null;

	/**
	 * @param array $fields
	 *
	 * @return Result<array{fields: array}>
	 */
	public function addAutomatedSolution(array $fields): Result
	{
		$result = (new Add($fields))->execute();

		$this->cleanRuntimeCache();

		return $result;
	}

	/**
	 * @param int $id
	 * @param array $fields
	 *
	 * @return Result<array{fields: array}>
	 */
	public function updateAutomatedSolution(int $id, array $fields): Result
	{
		$currentFields = $this->getAutomatedSolution($id);
		if (!$currentFields)
		{
			return (new Result())->addError(ErrorCode::getNotFoundError());
		}

		$result = (new Update($id, $currentFields, $fields))->execute();

		$this->cleanRuntimeCache();

		return $result;
	}

	public function deleteAutomatedSolution(int $id): Result
	{
		$result = (new Delete($id))->execute();

		if ($result->isSuccess())
		{
			EntityPermsNotificationTable::deleteByAutomatedSolutionId($id);
		}

		$this->cleanRuntimeCache();

		return $result;
	}

	public function getAutomatedSolution(int $id): ?array
	{
		foreach ($this->getExistingAutomatedSolutions() as $solution)
		{
			if ((int)$solution['ID'] === $id)
			{
				return $solution;
			}
		}

		return null;
	}

	public function getAutomatedSolutionSourceId(int $id): ?int
	{
		if (!isset($this->automatedSolutionSourceIds))
		{
			$this->automatedSolutionSourceIds = [];

			$automatedSolutions = AutomatedSolutionTable::query()
				->setSelect(['ID', 'SOURCE_ID'])
				->exec()
			;
			while ($automatedSolution = $automatedSolutions->fetch())
			{
				$this->automatedSolutionSourceIds[(int)$automatedSolution['ID']] = (int)$automatedSolution['SOURCE_ID'];
			}
		}

		return $this->automatedSolutionSourceIds[$id] ?? null;
	}

	public function getAutomatedSolutionByIntranetCustomSectionId(int $intranetCustomSectionId): ?array
	{
		foreach ($this->getExistingAutomatedSolutions() as $solution)
		{
			if ((int)$solution['INTRANET_CUSTOM_SECTION_ID'] === $intranetCustomSectionId)
			{
				return $solution;
			}
		}

		return null;
	}

	public function getAutomatedSolutionByIntranetCode(string $code): ?array
	{
		if ($this->automatedSolutionsByCode === null)
		{
			$this->automatedSolutionsByCode = [];
			foreach ($this->getExistingAutomatedSolutions() as $solution)
			{
				$this->automatedSolutionsByCode[$solution['CODE']] = $solution;
			}
		}

		return $this->automatedSolutionsByCode[$code] ?? null;
	}

	/**
	 * @param Type[] $types
	 * @param int $automatedSolutionId
	 *
	 * @return Result
	 */
	public function setTypeBindingsInAutomatedSolution(array $types, int $automatedSolutionId): Result
	{
		[$typesToBind, $typesToUnbind] = $this->findTypesToBindAndUnbind($types, $automatedSolutionId);

		if (empty($typesToBind) && empty($typesToUnbind))
		{
			// nothing to change
			return new Result();
		}

		$overallResult = new Result();
		$userPermissions = Container::getInstance()->getUserPermissions();
		if (!empty($typesToBind) && !$userPermissions->automatedSolution()->canEdit())
		{
			$overallResult->addError(ErrorCode::getAccessDeniedError());

			return $overallResult;
		}
		if (!empty($typesToUnbind) && !$userPermissions->isCrmAdmin())
		{
			$overallResult->addError(ErrorCode::getAccessDeniedError());

			return $overallResult;
		}

		foreach ($typesToBind as $type)
		{
			$bindResult = (new BindTypeToAutomatedSolution($type, $automatedSolutionId))->execute();
			if ($bindResult->isSuccess())
			{
				$bindResult = $this->removePrimaryFromAdditional($type);
			}
			if (!$bindResult->isSuccess())
			{
				$overallResult->addErrors($bindResult->getErrors());
			}
		}

		foreach ($typesToUnbind as $type)
		{
			$unbindResult = $this->unbindOrPromoteAdditional($type, $automatedSolutionId);
			if (!$unbindResult->isSuccess())
			{
				$overallResult->addErrors($unbindResult->getErrors());
			}
		}

		$this->cleanRuntimeCache();
		Container::getInstance()->getRouter()->reInit();

		return $overallResult;
	}

	private function findTypesToBindAndUnbind(array $typesToSet, int $automatedSolutionId): array
	{
		$previousTypeIds = $this->getBoundTypeIds($automatedSolutionId);
		$currentTypeIds = array_map(fn(Type $type) => $type->getId(), $typesToSet);

		$typeIdsToBind = array_diff($currentTypeIds, $previousTypeIds);
		$typeIdsToUnbind = array_diff($previousTypeIds, $currentTypeIds);

		$map = Container::getInstance()->getDynamicTypesMap()->load([
			'isLoadStages' => false,
			'isLoadCategories' => false,
		]);

		return [
			$map->getBunchOfTypesByIds($typeIdsToBind),
			$map->getBunchOfTypesByIds($typeIdsToUnbind),
		];
	}

	/**
	 * @param array $pageFields with the key CUSTOM_SECTION_PAGE_CODE if the code of the page is set explicitly
	 */
	public function bindTypeToAutomatedSolution(Type $type, int $automatedSolutionId, array $pageFields = []): Result
	{
		$result = (new BindTypeToAutomatedSolution($type, $automatedSolutionId, $pageFields))->execute();
		if ($result->isSuccess())
		{
			$result->addErrors($this->removePrimaryFromAdditional($type)->getErrors());
		}

		$this->cleanRuntimeCache();

		if ($result->isSuccess())
		{
			Container::getInstance()->getRouter()->reInit();
		}

		return $result;
	}

	public function unbindTypeFromAutomatedSolution(Type $type, int $automatedSolutionId): Result
	{
		$result = $this->unbindOrPromoteAdditional($type, $automatedSolutionId);

		$this->cleanRuntimeCache();

		if ($result->isSuccess())
		{
			Container::getInstance()->getRouter()->reInit();
		}

		return $result;
	}

	/**
	 * Replaces the whole list of additional automated solutions of the type. Permissions are not touched,
	 * unless the type has no primary binding: then the first one becomes primary.
	 *
	 * @param Type $type
	 * @param int[] $automatedSolutionIds
	 *
	 * @return Result
	 */
	public function setTypeAdditionalAutomatedSolutions(Type $type, array $automatedSolutionIds): Result
	{
		$existingIds = array_map(
			static fn(array $solution): int => (int)$solution['ID'],
			$this->getExistingAutomatedSolutions(),
		);
		$unknownIds = array_diff(
			array_filter(array_map('intval', $automatedSolutionIds), static fn(int $id): bool => $id > 0),
			$existingIds,
		);
		if (!empty($unknownIds))
		{
			return (new Result())->addError(
				new Error(
					'Automated solutions not found: ' . implode(', ', $unknownIds),
					ErrorCode::INVALID_ARG_VALUE,
				),
			);
		}

		$isChanged = TypeWorkspaces::normalize($type->getCustomSectionId(), $automatedSolutionIds)
			!== TypeWorkspaces::normalize(
				$type->getCustomSectionId(),
				$this->fetchAdditionalAutomatedSolutionIds($type->getId()),
			)
		;

		$result = $this->setTypeWorkspaces($type, $type->getCustomSectionId(), $automatedSolutionIds);

		$this->cleanRuntimeCache();
		Container::getInstance()->getRouter()->reInit();
		if ($isChanged)
		{
			// additional bindings are stored by crm only, so intranet does not reset the menu by itself
			IntranetManager::clearLeftMenuCache();
		}

		return $result;
	}

	/**
	 * Replaces the whole set of types bound to the automated solution as additional ones.
	 * Removed types lose this binding, added ones get it at the end of their lists.
	 *
	 * @param Type[] $types
	 * @param int $automatedSolutionId
	 *
	 * @return Result
	 */
	public function setAdditionalTypeBindingsInAutomatedSolution(array $types, int $automatedSolutionId): Result
	{
		if (!$this->getAutomatedSolution($automatedSolutionId))
		{
			return (new Result())->addError(ErrorCode::getNotFoundError());
		}

		$overallResult = new Result();
		$typesToSet = [];
		foreach ($types as $type)
		{
			if ($type->getCustomSectionId() === $automatedSolutionId)
			{
				$overallResult->addError(
					new Error(
						"Type {$type->getId()} is bound to this automated solution as primary",
						ErrorCode::INVALID_ARG_VALUE,
					),
				);
			}
			$typesToSet[$type->getId()] = $type;
		}
		if (!$overallResult->isSuccess())
		{
			return $overallResult;
		}

		$previousTypeIds = $this->fetchAdditionalTypeIds($automatedSolutionId);
		$typeIdsToAdd = array_diff(array_keys($typesToSet), $previousTypeIds);
		$typeIdsToRemove = array_diff($previousTypeIds, array_keys($typesToSet));
		if (empty($typeIdsToAdd) && empty($typeIdsToRemove))
		{
			// nothing to change
			return $overallResult;
		}

		if (!Container::getInstance()->getUserPermissions()->automatedSolution()->canEdit())
		{
			return $overallResult->addError(ErrorCode::getAccessDeniedError());
		}

		foreach ($typeIdsToAdd as $typeId)
		{
			$type = $typesToSet[$typeId];
			$additionalIds = $this->fetchAdditionalAutomatedSolutionIds($typeId);
			$additionalIds[] = $automatedSolutionId;

			$setResult = $this->setTypeWorkspaces($type, $type->getCustomSectionId(), $additionalIds);
			$overallResult->addErrors($setResult->getErrors());
		}

		$typesToRemove = Container::getInstance()->getDynamicTypesMap()->load([
			'isLoadStages' => false,
			'isLoadCategories' => false,
		])->getBunchOfTypesByIds($typeIdsToRemove);
		foreach ($typesToRemove as $type)
		{
			$additionalIds = array_diff(
				$this->fetchAdditionalAutomatedSolutionIds($type->getId()),
				[$automatedSolutionId],
			);

			$setResult = $this->setTypeWorkspaces($type, $type->getCustomSectionId(), $additionalIds);
			$overallResult->addErrors($setResult->getErrors());
		}

		$this->cleanRuntimeCache();
		Container::getInstance()->getRouter()->reInit();
		// additional bindings are stored by crm only, so intranet does not reset the menu by itself
		IntranetManager::clearLeftMenuCache();

		return $overallResult;
	}

	/**
	 * Writes the normalized primary and additional bindings of the type.
	 * A changed primary binding is a transfer: one type save and one permissions erase.
	 *
	 * @param int[] $additionalIds
	 */
	private function setTypeWorkspaces(Type $type, ?int $primaryId, array $additionalIds): Result
	{
		$workspaces = TypeWorkspaces::normalize($primaryId, $additionalIds);

		$result = new Result();
		if ($workspaces['primary'] !== null && $workspaces['primary'] !== $type->getCustomSectionId())
		{
			$result = (new BindTypeToAutomatedSolution($type, $workspaces['primary']))->execute();
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		$setResult = (new SetTypeAdditionalBindings($type->getId(), $workspaces['additional']))->execute();

		return $result->addErrors($setResult->getErrors());
	}

	/**
	 * Unbinding the primary automated solution of a type with additional ones transfers it
	 * to the first additional one instead of moving the type back to CRM.
	 */
	private function unbindOrPromoteAdditional(Type $type, int $automatedSolutionId): Result
	{
		if ($type->getCustomSectionId() === $automatedSolutionId)
		{
			$additionalIds = $this->fetchAdditionalAutomatedSolutionIds($type->getId());
			if (!empty($additionalIds))
			{
				return $this->setTypeWorkspaces($type, null, $additionalIds);
			}
		}

		return (new UnbindTypeFromAutomatedSolution($type, $automatedSolutionId))->execute();
	}

	private function removePrimaryFromAdditional(Type $type): Result
	{
		$primaryId = $type->getCustomSectionId();
		$additionalIds = $this->fetchAdditionalAutomatedSolutionIds($type->getId());
		if ($primaryId === null || !in_array($primaryId, $additionalIds, true))
		{
			return new Result();
		}

		return (new SetTypeAdditionalBindings($type->getId(), array_diff($additionalIds, [$primaryId])))->execute();
	}

	/**
	 * Reads past the runtime cache, for the write paths.
	 *
	 * @return int[]
	 */
	private function fetchAdditionalAutomatedSolutionIds(int $typeId): array
	{
		$result = (new FetchAdditionalBindings(['=TYPE_ID' => $typeId]))->execute();

		return array_column($result->getData()['bindings'] ?? [], 'AUTOMATED_SOLUTION_ID');
	}

	/**
	 * Reads past the runtime cache, for the write paths.
	 *
	 * @return int[]
	 */
	private function fetchAdditionalTypeIds(int $automatedSolutionId): array
	{
		$result = (new FetchAdditionalBindings(['=AUTOMATED_SOLUTION_ID' => $automatedSolutionId]))->execute();

		return array_column($result->getData()['bindings'] ?? [], 'TYPE_ID');
	}

	public function getBoundTypeIds(int $automatedSolutionId): array
	{
		$map = $this->getBoundTypeIdsForMultipleAutomatedSolutions([$automatedSolutionId]);

		return $map[$automatedSolutionId];
	}

	public function isTypeBoundToAnyAutomatedSolution(Type $type): bool
	{
		return TypeFilter::isTypeBoundToAnyAutomatedSolution($type);
	}

	public function isTypeBoundToAnyAutomatedSolutionById(int $typeId): bool
	{
		$type = Container::getInstance()->getType($typeId);

		return $this->isTypeBoundToAnyAutomatedSolution($type);
	}

	/**
	 * @param int[] $automatedSolutionIds
	 *
	 * @return Array<int, int[]>
	 */
	public function getBoundTypeIdsForMultipleAutomatedSolutions(array $automatedSolutionIds): array
	{
		$result = (new FetchBoundTypeIds($automatedSolutionIds))->execute();

		if (!$result->isSuccess())
		{
			return [];
		}

		return $result->getData()['typeIdsMap'] ?? [];
	}

	/**
	 * @return int[] additional automated solutions of the type in their order
	 */
	public function getAdditionalAutomatedSolutionIds(int $typeId): array
	{
		$ids = [];
		foreach ($this->getAdditionalBindings() as $binding)
		{
			if ($binding['TYPE_ID'] === $typeId)
			{
				$ids[] = $binding['AUTOMATED_SOLUTION_ID'];
			}
		}

		return $ids;
	}

	/**
	 * @return int[] types bound to the automated solution as additional ones
	 */
	public function getAdditionalTypeIds(int $automatedSolutionId): array
	{
		return $this->getAdditionalTypeIdsForMultipleAutomatedSolutions([$automatedSolutionId])[$automatedSolutionId]
			?? []
		;
	}

	/**
	 * @param int[] $automatedSolutionIds
	 *
	 * @return array<int, int[]>
	 */
	public function getAdditionalTypeIdsForMultipleAutomatedSolutions(array $automatedSolutionIds): array
	{
		$map = [];
		foreach ($automatedSolutionIds as $automatedSolutionId)
		{
			$map[(int)$automatedSolutionId] = [];
		}

		foreach ($this->getAdditionalBindings() as $binding)
		{
			if (isset($map[$binding['AUTOMATED_SOLUTION_ID']]))
			{
				$map[$binding['AUTOMATED_SOLUTION_ID']][] = $binding['TYPE_ID'];
			}
		}

		return $map;
	}

	/**
	 * @return int[] entity type ids of the types bound to the intranet custom section as additional ones
	 */
	public function getAdditionalEntityTypeIdsByIntranetCustomSectionId(int $intranetCustomSectionId): array
	{
		$entityTypeIds = [];
		foreach ($this->getAdditionalBindings() as $binding)
		{
			if ($binding['INTRANET_CUSTOM_SECTION_ID'] === $intranetCustomSectionId)
			{
				$entityTypeIds[] = $binding['ENTITY_TYPE_ID'];
			}
		}

		return array_values(array_unique($entityTypeIds));
	}

	/**
	 * True if the intranet custom section is the primary or one of the additional workplaces of the entity type.
	 */
	public function isEntityTypeInIntranetCustomSection(int $entityTypeId, int $intranetCustomSectionId): bool
	{
		if (IntranetManager::getCustomSectionByEntityTypeId($entityTypeId)?->getId() === $intranetCustomSectionId)
		{
			return true;
		}

		return in_array(
			$entityTypeId,
			$this->getAdditionalEntityTypeIdsByIntranetCustomSectionId($intranetCustomSectionId),
			true,
		);
	}

	private function getAdditionalBindings(): array
	{
		if ($this->additionalBindings === null)
		{
			$result = (new FetchAdditionalBindings())->execute();

			$this->additionalBindings = $result->isSuccess() ? ($result->getData()['bindings'] ?? []) : [];
		}

		return $this->additionalBindings;
	}

	/**
	 * @deprecated
	 */
	public function setAutomatedSolutions(
		Type $type,
		array $fields,
		bool $checkLimits = true,
	): Result
	{
		$action = new LegacySet(
			$type,
			$fields,
			$this->getExistingAutomatedSolutions(),
			$this->getExistingIntranetCustomSections(),
			$checkLimits,
		);

		$result = $action->execute();
		if ($result->isSuccess())
		{
			$result->addErrors($this->removePrimaryFromAdditional($type)->getErrors());
		}

		$this->cleanRuntimeCache();

		if ($result->isSuccess())
		{
			Container::getInstance()->getRouter()->reInit();
		}

		return $result;
	}

	/**
	 * Whether saving the provided custom sections with the snapshot of the form adds, renames or deletes
	 * any existing workplace.
	 *
	 * @param array $provided provided custom sections, as the CUSTOM_SECTIONS field
	 * @param array<array{ID: int, TITLE: string}> $snapshot snapshot normalized by CustomSectionsSnapshot::normalize
	 */
	public function hasCustomSectionsSnapshotChanges(array $provided, array $snapshot): bool
	{
		$plan = CustomSectionsSnapshot::plan($provided, $snapshot, $this->getExistingWorkplaceCustomSectionIds());

		return !empty($plan['add']) || !empty($plan['update']) || !empty($plan['delete']);
	}

	/**
	 * @return int[] intranet custom section ids of the existing workplaces
	 */
	private function getExistingWorkplaceCustomSectionIds(): array
	{
		return array_keys(
			array_intersect_key($this->getExistingIntranetCustomSections(), $this->getExistingAutomatedSolutions()),
		);
	}

	/**
	 * @internal
	 * will be removed soon, after a complete transition to storage in CRM tables
	 *
	 * @return CustomSection[]
	 */
	public function getExistingIntranetCustomSections(): array
	{
		if (!isset($this->intranetCustomSections))
		{
			$customSections = IntranetManager::getCustomSections() ?? [];

			$result = [];
			foreach ($customSections as $customSection)
			{
				$result[$customSection->getId()] = $customSection;
			}

			$this->intranetCustomSections = $result;
		}

		return $this->intranetCustomSections;
	}

	public function getAutomatedSolutionsForPermissions(): array
	{
		if ($this->automatedSolutionsForPermissions === null)
		{
			$this->automatedSolutionsForPermissions = [];
			$result = AutomatedSolutionTable::getList(['select' => ['ID', 'TITLE']]);
			while ($solution = $result->fetchObject())
			{
				$this->automatedSolutionsForPermissions[$solution->getId()] = $solution->collectValues();
			}
		}

		return $this->automatedSolutionsForPermissions;
	}

	public function getExistingAutomatedSolutions(?int $sourceId = null): array
	{
		if (!isset($this->automatedSolutions))
		{
			$this->automatedSolutions = [];

			$result = (new Fetch())->execute();

			$automatedSolutions = $result->getData()['automatedSolutions'] ?? [];
			foreach ($automatedSolutions as $solution)
			{
				$this->automatedSolutions[$solution['INTRANET_CUSTOM_SECTION_ID']] = $solution;
			}
		}

		if ($sourceId === null)
		{
			return $this->automatedSolutions;
		}

		return array_filter($this->automatedSolutions, static fn($item) => $item['SOURCE_ID'] === $sourceId);
	}

	/**
	 * @return array<int, array{ID: int, TITLE: string, CODE: string, INTRANET_CUSTOM_SECTION_ID: int, SOURCE_ID: ?int, TYPE_IDS: int[]}>
	 */
	public function findAutomatedSolutions(
		?array $filter = null,
		?array $order = null,
		?int $offset = null,
		?int $limit = null,
	): array
	{
		$result = (new Fetch($filter, $order, $offset, $limit))->execute();

		return $result->getData()['automatedSolutions'] ?? [];
	}

	public function getAutomatedSolutionsFilteredByPermissions(?int $userId = null): array
	{
		$userPermissions = Container::getInstance()->getUserPermissions($userId);
		$result = [];
		foreach ($this->getExistingAutomatedSolutions() as $intranetCustomSectionId => $existingAutomatedSolution)
		{
			if ($userPermissions->automatedSolution()->isAutomatedSolutionAdmin($existingAutomatedSolution['ID']))
			{
				$result[$intranetCustomSectionId] = $existingAutomatedSolution;
			}
		}

		return $result;
	}

	private function cleanRuntimeCache(): void
	{
		$this->automatedSolutions = null;
		$this->automatedSolutionsForPermissions = null;
		$this->automatedSolutionSourceIds = null;
		$this->automatedSolutionsByCode = null;
		$this->intranetCustomSections = null;
		$this->additionalBindings = null;
		StartPage::clearRuntimeCache();
		if (IntranetManager::isCustomSectionsAvailable())
		{
			CustomSectionProvider::clearRuntimeCache();
		}
		IntranetManager::clearCustomSectionRuntimeCache();
	}

	public function hasImportedAutomatedSolutions(): bool
	{
		$result = (new Fetch(['SOURCE_ID' => AutomatedSolutionTable::SOURCE_MARKETPLACE], null, null, 1))->execute();

		return !empty($result->getData()['automatedSolutions']);
	}

	public function isAutomatedSolutionExists(mixed $automatedSolution): bool
	{
		if (!is_int($automatedSolution))
		{
			return false;
		}

		$result = (new Fetch(
			filter: [
				'ID' => $automatedSolution,
			],
			limit: 1,
		))
			->execute()
		;

		return !empty($result->getData()['automatedSolutions']);
	}
}
