<?php

namespace Bitrix\Crm\AutomatedSolution\Action;

use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\AutomatedSolution\Support\CustomSectionsSnapshot;
use Bitrix\Crm\AutomatedSolution\Support\IntranetQueries;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Integration\Intranet\CustomSection;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Model\Dynamic\Type;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class LegacySet implements Action
{
	/**
	 * @param Type $type
	 * @param array{
	 *     'CUSTOM_SECTION_ID': string | int | null,
	 *     'CUSTOM_SECTIONS': Array<array{
	 *         'ID': string | int,
	 *         'TITLE': string,
	 *     }>|null,
	 *     'CUSTOM_SECTIONS_SNAPSHOT': Array<array{
	 *         'ID': int,
	 *         'TITLE': string,
	 *     }>|null,
	 *     'IS_TYPE_TITLE_CHANGED': bool | null,
	 *     'CUSTOM_SECTION_PAGE_CODE': string | null,
	 * } $fields
	 * With CUSTOM_SECTIONS_SNAPSHOT the provided custom sections are applied against the snapshot
	 * ({@see CustomSectionsSnapshot::plan()}), without it they are the whole set of the workplaces.
	 * The result data: 'isCustomSectionChanged' and 'newCustomSectionIdsMap' (provided new id => intranet id).
	 * CUSTOM_SECTION_PAGE_CODE, if provided, is the address of the type page in the resulting workplace.
	 * @param Array<int, array> $exisingAutomatedSolutionsMap
	 * @param CustomSection[] $existingCustomSections
	 * @param bool $checkLimits
	 */
	public function __construct(
		private readonly Type $type,
		private readonly array $fields,
		private readonly array $exisingAutomatedSolutionsMap,
		private readonly array $existingCustomSections,
		private readonly bool $checkLimits = true,
	)
	{
	}

	public function execute(): Result
	{
		if (
			!array_key_exists('CUSTOM_SECTIONS', $this->fields)
			&& !array_key_exists('CUSTOM_SECTION_ID', $this->fields)
			&& !array_key_exists('IS_TYPE_TITLE_CHANGED', $this->fields)
			&& !Address::isProvided($this->fields, Address::FIELD_PAGE_CODE)
		)
		{
			return new Result();
		}

		if (Address::isProvided($this->fields, Address::FIELD_PAGE_CODE) && !$this->hasTargetCustomSection())
		{
			return Address::createPageWithoutSectionResult();
		}

		$overallResult = new Result();
		$newCustomSectionIdsMap = [];
		if (isset($this->fields['CUSTOM_SECTIONS']) && is_array($this->fields['CUSTOM_SECTIONS']))
		{
			$setResult = $this->setCustomSections($this->fields['CUSTOM_SECTIONS']);
			if (!$setResult->isSuccess())
			{
				$overallResult->addErrors($setResult->getErrors());
			}

			$newCustomSectionIdsMap = $setResult->getData()['newIdsMap'];
			if ($setResult->getData()['isCustomSectionChanged'] ?? false)
			{
				$overallResult->setData(['isCustomSectionChanged' => true]);
			}
		}

		if (array_key_exists('CUSTOM_SECTION_ID', $this->fields))
		{
			$bindingResult = $this->bindOrUnbindType($this->fields['CUSTOM_SECTION_ID'], $newCustomSectionIdsMap);
			if ($bindingResult->isSuccess() && ($bindingResult->getData()['isCustomSectionChanged'] ?? false))
			{
				$overallResult->setData(['isCustomSectionChanged' => true]);
			}
			elseif (!$bindingResult->isSuccess())
			{
				$overallResult->addErrors($bindingResult->getErrors());
			}
		}
		elseif (Address::isProvided($this->fields, Address::FIELD_PAGE_CODE))
		{
			$pageCodeResult = (new BindTypeToAutomatedSolution(
				$this->type,
				(int)$this->type->getCustomSectionId(),
				$this->getPageFields(),
			))->execute();
			$overallResult->addErrors($pageCodeResult->getErrors());
		}

		if ($this->shouldUpdatePageTitle($overallResult))
		{
			$updatePageResult = $this->updatePageTitle();
			if (!$updatePageResult->isSuccess())
			{
				$overallResult->addErrors($updatePageResult->getErrors());
			}
		}

		// ids of the sections added by this action, so that the caller can resolve 'new...' ids of the request
		$overallResult->setData($overallResult->getData() + ['newCustomSectionIdsMap' => $newCustomSectionIdsMap]);

		return $overallResult;
	}

	private function setCustomSections(array $providedCustomSections): Result
	{
		if (array_key_exists('CUSTOM_SECTIONS_SNAPSHOT', $this->fields))
		{
			$snapshot = CustomSectionsSnapshot::normalize($this->fields['CUSTOM_SECTIONS_SNAPSHOT']);
			if ($snapshot === null)
			{
				return (new Result())
					->addError(new Error('Custom sections snapshot is invalid', ErrorCode::INVALID_ARG_VALUE))
					->setData(['newIdsMap' => []])
				;
			}

			[$toAdd, $toUpdate, $toDelete] = $this->separateByOperationWithSnapshot($providedCustomSections, $snapshot);
		}
		else
		{
			[$toAdd, $toUpdate, $toDelete] = $this->separateByOperation($providedCustomSections);
		}

		$overallResult = new Result();
		$isCustomSectionChanged = false;

		$newIdsMap = [];
		foreach ($toAdd as $customSection)
		{
			$addLimitCheckResult = $this->checkAddLimit();
			if ($addLimitCheckResult->isSuccess())
			{
				$addResult = (new Add($this->withoutCode($customSection)))->execute();
				if ($addResult->isSuccess())
				{
					$newIdsMap[$customSection['ID']] = $addResult->getData()['fields']['INTRANET_CUSTOM_SECTION_ID'];
				}
				else
				{
					$overallResult->addErrors($addResult->getErrors());
				}
			}
			else
			{
				$overallResult->addErrors($addLimitCheckResult->getErrors());
			}
		}

		$overallResult->setData(['newIdsMap' => $newIdsMap]);

		foreach ($toUpdate as $customSection)
		{
			$automatedSolution = $this->getAutomatedSolutionByCustomSectionId($customSection['ID']);
			if ($automatedSolution)
			{
				$updateResult = (new Update(
					$automatedSolution['ID'],
					$automatedSolution,
					$this->withoutCode($customSection),
				))->execute();
				if (!$updateResult->isSuccess())
				{
					$overallResult->addErrors($updateResult->getErrors());
				}
				if ($updateResult->getData()['isCustomSectionChanged'] ?? false)
				{
					$isCustomSectionChanged = true;
				}
			}
		}

		if (!empty($toDelete))
		{
			// the deletion takes the lock of Vibe, so it waits for the release of the address lock
			$deleteResult = Address::runAfterRelease(fn(): Result => $this->deleteCustomSections($toDelete));
			if ($deleteResult !== null)
			{
				$overallResult->addErrors($deleteResult->getErrors());
				$isCustomSectionChanged = $isCustomSectionChanged || $deleteResult->getData()['isCustomSectionChanged'];
			}
		}

		return $overallResult->setData(
			$overallResult->getData() + ['isCustomSectionChanged' => $isCustomSectionChanged]
		);
	}

	// the legacy set keeps the addresses of the workplaces: an explicit CODE is not its input, a new one is generated
	private function withoutCode(array $customSection): array
	{
		unset($customSection[Address::FIELD_CODE]);

		return $customSection;
	}

	private function deleteCustomSections(array $toDelete): Result
	{
		$result = new Result();
		$isCustomSectionChanged = false;
		foreach ($toDelete as $customSection)
		{
			$automatedSolution = $this->getAutomatedSolutionByCustomSectionId($customSection['ID']);
			if ($automatedSolution)
			{
				$deleteResult = (new Delete($automatedSolution['ID']))->execute();
				if ($deleteResult->isSuccess() && $this->type->getCustomSectionId() === $automatedSolution['ID'])
				{
					$isCustomSectionChanged = true;
				}
				elseif (!$deleteResult->isSuccess())
				{
					$result->addErrors($deleteResult->getErrors());
				}
			}
		}

		// the deletion may run after the caller has dropped its caches
		IntranetManager::clearCustomSectionRuntimeCache();

		return $result->setData(['isCustomSectionChanged' => $isCustomSectionChanged]);
	}

	private function separateByOperation(array $providedCustomSections): array
	{
		$toAdd = [];
		$toUpdate = [];

		$providedIds = [];
		foreach ($providedCustomSections as $providedCustomSection)
		{
			if (
				!isset($providedCustomSection['ID'])
				|| (is_string($providedCustomSection['ID']) && str_starts_with($providedCustomSection['ID'], 'new'))
			)
			{
				$toAdd[] = $providedCustomSection;
			}
			elseif ((int)$providedCustomSection['ID'] > 0)
			{
				$toUpdate[] = $providedCustomSection;
				$providedIds[] = (int)$providedCustomSection['ID'];
			}
		}

		$toDelete = array_filter(
			$this->existingCustomSections,
			fn(CustomSection $section) => !in_array($section->getId(), $providedIds, true),
		);

		return [
			$toAdd,
			$toUpdate,
			array_map(fn(CustomSection $section) => $section->toArray(), $toDelete),
		];
	}

	private function separateByOperationWithSnapshot(array $providedCustomSections, array $snapshot): array
	{
		$existingIds = array_filter(
			array_map(fn(CustomSection $section) => $section->getId(), $this->existingCustomSections),
			fn(int $id) => $this->getAutomatedSolutionByCustomSectionId($id) !== null,
		);

		$plan = CustomSectionsSnapshot::plan($providedCustomSections, $snapshot, array_values($existingIds));

		return [
			$plan['add'],
			$plan['update'],
			array_map(static fn(int $id) => ['ID' => $id], $plan['delete']),
		];
	}

	private function checkAddLimit(): Result
	{
		if (!$this->checkLimits)
		{
			return new Result();
		}

		return RestrictionManager::getAutomatedSolutionLimitRestriction()->check();
	}

	private function getAutomatedSolutionByCustomSectionId(int $customSectionId): ?array
	{
		return $this->exisingAutomatedSolutionsMap[$customSectionId] ?? null;
	}

	private function bindOrUnbindType(mixed $customSectionIdToBind, array $newCustomSectionIdsMap): Result
	{
		if (is_string($customSectionIdToBind) && str_starts_with($customSectionIdToBind, 'new'))
		{
			if (!isset($newCustomSectionIdsMap[$customSectionIdToBind]))
			{
				//invalid new custom section id

				return new Result();
			}

			$customSectionIdToBind = $newCustomSectionIdsMap[$customSectionIdToBind];
		}

		if ((int)$customSectionIdToBind > 0)
		{
			return $this->bindTypeToCustomSection((int)$customSectionIdToBind);
		}

		return $this->unbindTypeFromItsCurrentCustomSection();
	}

	private function bindTypeToCustomSection(int $customSectionId): Result
	{
		// we cant read it from in-memory cache since it may have been added during this action
		$automatedSolutionId = AutomatedSolutionTable::query()
			->setSelect(['ID'])
			->where('INTRANET_CUSTOM_SECTION_ID', $customSectionId)
			->fetchObject()
			?->getId()
		;
		if (!$automatedSolutionId)
		{
			return new Result();
		}

		return (new BindTypeToAutomatedSolution($this->type, $automatedSolutionId, $this->getPageFields()))->execute();
	}

	private function getPageFields(): array
	{
		return array_intersect_key($this->fields, [Address::FIELD_PAGE_CODE => true]);
	}

	private function hasTargetCustomSection(): bool
	{
		if (!array_key_exists('CUSTOM_SECTION_ID', $this->fields))
		{
			return $this->type->getCustomSectionId() > 0;
		}

		$customSectionId = $this->fields['CUSTOM_SECTION_ID'];
		if (is_string($customSectionId) && str_starts_with($customSectionId, 'new'))
		{
			return true;
		}

		return is_scalar($customSectionId) && (int)$customSectionId > 0;
	}

	private function unbindTypeFromItsCurrentCustomSection(): Result
	{
		// type is not bound, nothing to do
		if ($this->type->getCustomSectionId() <= 0)
		{
			return new Result();
		}

		return (new UnbindTypeFromAutomatedSolution($this->type, $this->type->getCustomSectionId()))->execute();
	}

	private function shouldUpdatePageTitle(Result $overallResult): bool
	{
		$isTypeTitleChanged = $this->fields['IS_TYPE_TITLE_CHANGED'] ?? false;
		if ($isTypeTitleChanged !== true)
		{
			return false;
		}

		$isCustomSectionChanged = $overallResult->getData()['isCustomSectionChanged'] ?? false;
		if ($isCustomSectionChanged === true)
		{
			// title was already updated when type was rebound
			return false;
		}

		return true;
	}

	private function updatePageTitle(): Result
	{
		$page = IntranetQueries::getPageByEntityTypeId($this->type->getEntityTypeId());
		if (!$page)
		{
			return new Result();
		}

		// a renamed page keeps its CODE, so the saved links stay valid
		$page->setTitle($this->type->getTitle());

		return $page->save();
	}
}
