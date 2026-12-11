<?php

namespace Bitrix\Crm\AutomatedSolution\Action;

use Bitrix\Crm\AutomatedSolution\AutomatedSolutionManager;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\AutomatedSolution\Support\IntranetQueries;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Model\Dynamic\Type;
use Bitrix\Intranet\CustomSection\Entity\CustomSectionPageTable;
use Bitrix\Intranet\CustomSection\Entity\EO_CustomSectionPage;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Result;

final class BindTypeToAutomatedSolution implements Action
{
	private const MODULE_ID = AutomatedSolutionManager::MODULE_ID;

	/**
	 * @param array $pageFields with the key CUSTOM_SECTION_PAGE_CODE if the code of the page is set explicitly
	 */
	public function __construct(
		private readonly Type $type,
		private readonly int $automatedSolutionId,
		private readonly array $pageFields = [],
	)
	{
	}

	public function execute(): Result
	{
		$isSameSection = $this->type->getCustomSectionId() === $this->automatedSolutionId;
		$isPageCodeProvided = Address::isProvided($this->pageFields, Address::FIELD_PAGE_CODE);
		if ($isSameSection && !$isPageCodeProvided)
		{
			// nothing to change
			return new Result();
		}

		if (!IntranetManager::isCustomSectionsAvailable())
		{
			return new Result();
		}

		$intranetCustomSectionId = $this->getIntranetCustomSectionId();
		if ($intranetCustomSectionId <= 0)
		{
			return (new Result())->addError(
				new Error(
					'Intranet custom section id for this automated solution is not found. Possible DB data inconsistency',
					0,
					[
						'automatedSolutionId' => $this->automatedSolutionId,
					]
				)
			);
		}

		$page = IntranetQueries::getPageByEntityTypeId($this->type->getEntityTypeId());
		if (
			$isSameSection
			&& $page?->getCustomSectionId() === $intranetCustomSectionId
			&& $page->getCode() === $this->pageFields[Address::FIELD_PAGE_CODE]
		)
		{
			// the same address, nothing to change
			return new Result();
		}

		// the generated code of a moved page is taken under the same lock as an explicit one
		return (new Address())->run(
			Address::getPagesLockName($intranetCustomSectionId),
			Address::FIELD_PAGE_CODE,
			fn(): Result => $this->save($intranetCustomSectionId, $page, $isSameSection, $isPageCodeProvided),
		);
	}

	private function save(
		int $intranetCustomSectionId,
		?EO_CustomSectionPage $page,
		bool $isSameSection,
		bool $isPageCodeProvided,
	): Result
	{
		$pageCode = '';
		if ($isPageCodeProvided)
		{
			$validationResult = Address::validatePage(
				$this->pageFields[Address::FIELD_PAGE_CODE],
				$intranetCustomSectionId,
				$page?->getId(),
			);
			if (!$validationResult->isSuccess())
			{
				return $validationResult;
			}

			$pageCode = $this->pageFields[Address::FIELD_PAGE_CODE];
		}

		// a new address in the same section is not a move: the type and its permissions are not touched
		if ($isSameSection && $page?->getCustomSectionId() === $intranetCustomSectionId)
		{
			return $page->setCode($pageCode)->save();
		}

		$intranetUpdateResult = $this->updateIntranetPage($intranetCustomSectionId, $page, $pageCode);
		if (!$intranetUpdateResult->isSuccess())
		{
			return (new Result())->addErrors($intranetUpdateResult->getErrors());
		}

		$typeUpdateResult = $this->type
			->setCustomSectionId($this->automatedSolutionId)
			->save()
		;
		if (!$typeUpdateResult->isSuccess())
		{
			return (new Result())->addErrors($typeUpdateResult->getErrors());
		}

		return (new Result())->setData(['isCustomSectionChanged' => true]);
	}

	private function updateIntranetPage(
		int $intranetCustomSectionId,
		?EO_CustomSectionPage $page,
		string $pageCode,
	): Result
	{
		// actualize all data, an empty code provokes its generation
		$fields = [
			'TITLE' => $this->type->getTitle(),
			'CODE' => $pageCode,
			'MODULE_ID' => self::MODULE_ID,
			'CUSTOM_SECTION_ID' => $intranetCustomSectionId,
			'SETTINGS' => $this->getPageSettingsValue(),
			'SORT' => $page?->getSort() ?: $this->calculateSortForNewPage($intranetCustomSectionId),
		];

		if ($page === null)
		{
			return CustomSectionPageTable::add($fields);
		}

		// the array API passes an unchanged TITLE to the ORM event, so the code is generated from it, not randomly
		return CustomSectionPageTable::update($page->getId(), $fields);
	}

	private function getIntranetCustomSectionId(): ?int
	{
		return AutomatedSolutionTable::query()
			->setSelect(['INTRANET_CUSTOM_SECTION_ID'])
			->where('ID', $this->automatedSolutionId)
			->fetchObject()
			?->getIntranetCustomSectionId()
		;
	}

	private function getPageSettingsValue(): string
	{
		return IntranetManager::preparePageSettingsForItemsList($this->type->getEntityTypeId());
	}

	private function calculateSortForNewPage(int $intranetCustomSectionId): int
	{
		$row = CustomSectionPageTable::query()
			->setSelect([new ExpressionField('MAX_SORT', 'MAX(%s)', 'SORT')])
			->where('MODULE_ID', self::MODULE_ID)
			->where('CUSTOM_SECTION_ID', $intranetCustomSectionId)
			->fetch()
		;

		if (isset($row['MAX_SORT']))
		{
			// a newly added page should be displayed last
			return $row['MAX_SORT'] + 100;
		}

		// it seems it's the first page in section
		return 100;
	}
}
