<?php

namespace Bitrix\Crm\AutomatedSolution\Action;

use Bitrix\Crm\AutomatedSolution\AutomatedSolutionManager;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\AutomatedSolutionVibe;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Intranet\CustomSection\Entity\CustomSectionTable;
use Bitrix\Main\Result;

final class Add implements Action
{
	public function __construct(
		private readonly array $fields
	)
	{
	}

	public function execute(): Result
	{
		if (!IntranetManager::isCustomSectionsAvailable())
		{
			return new Result();
		}

		$overallResult = new Result();
		$isVibeRequested = Feature::enabled(AutomatedSolutionVibe::class)
			&& AutomatedSolutionVibe::normalizeValue($this->fields['IS_VIBE_ENABLED'] ?? false);

		// the generated code is taken under the same lock as an explicit one
		$saveResult = (new Address())->run(
			Address::getSectionsLockName(),
			Address::FIELD_CODE,
			$this->saveSection(...),
		);
		if (!$saveResult->isSuccess())
		{
			return $overallResult->addErrors($saveResult->getErrors());
		}

		$automatedSolution = $saveResult->getData()['automatedSolution'];

		if ($isVibeRequested)
		{
			$lifecycleResult = Container::getInstance()
				->getAutomatedSolutionVibeLifecycleService()
				->enable($automatedSolution->getId())
			;
			if (!$lifecycleResult->isSuccess())
			{
				$overallResult->addErrors($lifecycleResult->getErrors());
			}

			$automatedSolution = AutomatedSolutionTable::getById($automatedSolution->getId())->fetchObject();
		}

		IntranetManager::clearLeftMenuCache();

		$fields = $automatedSolution->collectValues();
		$fields['IS_VIBE_ENABLED'] = AutomatedSolutionVibe::normalizeValue($fields['IS_VIBE_ENABLED'] ?? false);
		$fields['TYPE_IDS'] = [];

		return $overallResult->setData(['fields' => $fields]);
	}

	private function saveSection(): Result
	{
		$sectionFields = [
			'TITLE' => $this->fields['TITLE'] ?? null,
			'MODULE_ID' => AutomatedSolutionManager::MODULE_ID,
		];

		if (Address::isProvided($this->fields, Address::FIELD_CODE))
		{
			$validationResult = Address::validateSection($this->fields[Address::FIELD_CODE]);
			if (!$validationResult->isSuccess())
			{
				return $validationResult;
			}

			$sectionFields['CODE'] = $this->fields[Address::FIELD_CODE];
		}

		$intranetSection = CustomSectionTable::createObject($sectionFields);
		$intranetResult = $intranetSection->save();
		if (!$intranetResult->isSuccess())
		{
			return (new Result())->addErrors($intranetResult->getErrors());
		}

		$automatedSolution = AutomatedSolutionTable::createObject([
			'TITLE' => $intranetSection->getTitle(),
			'CODE' => $intranetSection->getCode(),
			'INTRANET_CUSTOM_SECTION_ID' => $intranetSection->getId(),
			'IS_VIBE_ENABLED' => false,
			'DESCRIPTION' => $this->fields['DESCRIPTION'] ?? null,
		]);
		$crmResult = $automatedSolution->save();
		if (!$crmResult->isSuccess())
		{
			return (new Result())->addErrors($crmResult->getErrors());
		}

		return (new Result())->setData(['automatedSolution' => $automatedSolution]);
	}
}
