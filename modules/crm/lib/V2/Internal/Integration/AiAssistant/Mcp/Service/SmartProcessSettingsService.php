<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Service;

use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\AutomatedSolution\Support\IntranetQueries;
use Bitrix\Crm\Model\Dynamic\Type;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Result\ToolResult;
use Bitrix\Main\Result;

/**
 * Shared logic for MCP tools that change settings of an existing smart process.
 *
 * Centralizes the prologue that every settings tool repeats: resolve the smart
 * process by ENTITY_TYPE_ID and verify that the current user is allowed to change
 * its settings.
 */
final class SmartProcessSettingsService
{
	/**
	 * Resolves a smart process by ENTITY_TYPE_ID and verifies that the user may
	 * change its settings: the process exists, the user has the update permission
	 * and changing settings is not blocked by the tariff plan.
	 *
	 * @return Type|ToolResult resolved type on success, or a failed ToolResult
	 *     describing the problem (not found / access denied / tariff restricted).
	 */
	public function resolveUpdatableType(int $entityTypeId, int $userId): Type|ToolResult
	{
		$type = Container::getInstance()->getTypeByEntityTypeId($entityTypeId);
		if ($type === null)
		{
			return ToolResult::fail(
				"Smart process with ENTITY_TYPE_ID={$entityTypeId} was not found.",
			);
		}

		$canUpdate = Container::getInstance()
			->getUserPermissions($userId)
			->dynamicType()
			->canUpdate($entityTypeId)
		;
		if (!$canUpdate)
		{
			return ToolResult::fail(
				"Access denied: you do not have permission to manage smart process"
					. " with ENTITY_TYPE_ID={$entityTypeId}.",
			);
		}

		$restriction = RestrictionManager::getDynamicTypesLimitRestriction();
		if ($restriction->isTypeSettingsRestricted($entityTypeId))
		{
			return ToolResult::fail($restriction->getUpdateTypeRestrictedError()->getMessage());
		}

		return $type;
	}

	/**
	 * Renames the type and changes the address of its page in one guarded scenario: an explicit address is checked
	 * under its lock before the type is saved, and the title of the page follows the title of the type.
	 */
	public function updateTitleAndPage(Type $type, ?string $title, ?string $pageCode): Result
	{
		return $this->runWithPageAddress(
			(int)$type->getCustomSectionId(),
			$pageCode,
			(int)$type->getEntityTypeId(),
			fn(): Result => $this->saveTitleAndPage($type, $title, $pageCode),
		);
	}

	/**
	 * Runs the writes of the type page under the address lock of the target workplace. An explicit code is checked
	 * under the lock before the operation, so a refused or busy address writes nothing. Without an explicit code
	 * the operation runs as is: the generated code is guarded by the binding itself.
	 *
	 * @param callable(): Result $operation
	 */
	public function runWithPageAddress(
		int $automatedSolutionId,
		?string $pageCode,
		?int $entityTypeId,
		callable $operation,
	): Result
	{
		if ($pageCode === null)
		{
			return $operation();
		}

		$automatedSolution = $automatedSolutionId > 0
			? Container::getInstance()->getAutomatedSolutionManager()->getAutomatedSolution($automatedSolutionId)
			: null
		;
		$intranetCustomSectionId = (int)($automatedSolution['INTRANET_CUSTOM_SECTION_ID'] ?? 0);
		if ($intranetCustomSectionId <= 0)
		{
			return Address::createPageWithoutSectionResult();
		}

		$owner = new Address();
		$acquireResult = $owner->acquire(
			Address::getPagesLockName($intranetCustomSectionId),
			Address::FIELD_PAGE_CODE,
		);
		if (!$acquireResult->isSuccess())
		{
			return $acquireResult;
		}

		try
		{
			$result = Address::validatePage(
				$pageCode,
				$intranetCustomSectionId,
				$entityTypeId > 0 ? IntranetQueries::getPageByEntityTypeId($entityTypeId)?->getId() : null,
			);
			if ($result->isSuccess())
			{
				$result = $operation();
			}
		}
		finally
		{
			$releaseResult = $owner->release();
		}

		return $result->addErrors($releaseResult->getErrors());
	}

	private function saveTitleAndPage(Type $type, ?string $title, ?string $pageCode): Result
	{
		if ($title !== null)
		{
			$type->setTitle($title);
		}

		$isTitleChanged = $type->isChanged('TITLE');
		if ($isTitleChanged)
		{
			$saveResult = $type->save();
			if (!$saveResult->isSuccess())
			{
				return (new Result())->addErrors($saveResult->getErrors());
			}
		}

		if (!$isTitleChanged && $pageCode === null)
		{
			return new Result();
		}

		$fields = ['IS_TYPE_TITLE_CHANGED' => $isTitleChanged];
		if ($pageCode !== null)
		{
			$fields[Address::FIELD_PAGE_CODE] = $pageCode;
		}

		return Container::getInstance()->getAutomatedSolutionManager()->setAutomatedSolutions($type, $fields);
	}
}
