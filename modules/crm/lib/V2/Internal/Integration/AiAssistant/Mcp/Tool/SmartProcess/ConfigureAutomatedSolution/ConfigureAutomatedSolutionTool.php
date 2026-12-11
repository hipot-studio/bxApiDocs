<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\SmartProcess\ConfigureAutomatedSolution;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\AutomatedSolution\Support\TypeWorkspaces;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Model\Dynamic\Type;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\Properties\IntegerProperty;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\Properties\StringProperty;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\ToolDefinition;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Result\ToolResult;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Service\SmartProcessSettingsService;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractTool;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractToolDto;
use Bitrix\Main\Result;

final class ConfigureAutomatedSolutionTool extends AbstractTool
{
	private readonly SmartProcessSettingsService $settingsService;

	public function __construct(
		TracedLogger $tracedLogger,
		?SmartProcessSettingsService $settingsService = null,
	)
	{
		parent::__construct($tracedLogger);
		$this->settingsService = $settingsService ?? new SmartProcessSettingsService();
	}

	public function canList(int $userId): bool
	{
		return true;
	}

	public function canRun(int $userId): bool
	{
		return true;
	}

	protected function getDefinition(): ToolDefinition
	{
		return (new ToolDefinition(
			name: 'configure_smart_process_automated_solution',
			description: 'Binds or unbinds a CRM smart process to/from an automated solution (workplace).'
				. ' Changing the workplace recreates pipeline permissions;'
				. ' a smart process bound to another workplace is unbound from it automatically.'
				. ' Pass automatedSolutionId=0 to unbind: the smart process moves to the CRM section,'
				. ' or, if it has additional workplaces, to the first of them, which becomes its workplace.'
				. ' Pass pageCode to set the address of the smart process page in the resulting workplace;'
				. ' with the same automatedSolutionId it changes only the address.'
				. ' Use search_dynamic_type and search_automated_solution to find the IDs first.',
		))
			->setProperties([
				(new IntegerProperty(
					'smartProcessId',
					'ENTITY_TYPE_ID of the smart process. Use search_dynamic_type to find it.',
				))
					->setIsRequired(true)
				,
				(new IntegerProperty(
					'automatedSolutionId',
					'ID of the target automated solution (workplace).'
						. ' Use search_automated_solution to find it.'
						. ' Pass 0 to unbind the smart process from its current workplace'
						. ' (it will move to the CRM section, or to its first additional workplace if it has any).',
				))
					->setIsRequired(true)
				,
				(new StringProperty(
					'pageCode',
					'Optional address of the smart process page in the resulting workplace:'
						. ' the last segment of its URL. Lowercase latin letters, digits and underscores,'
						. ' up to 255 characters, unique among the pages of the workplace.'
						. ' Not allowed when the smart process moves to the CRM section.'
						. ' Omit it to keep the address, or to generate it on a move.',
				))
					->setIsRequired(false)
					->setIsNullable(false)
					->setMaxLength(ConfigureAutomatedSolutionToolDto::MAX_PAGE_CODE_LENGTH)
				,
			])
		;
	}

	protected function getArgsDtoClass(): string
	{
		return ConfigureAutomatedSolutionToolDto::class;
	}

	protected function internalExecute(AbstractToolDto $args): ToolResult
	{
		/** @var ConfigureAutomatedSolutionToolDto $args */
		$smartProcessId = $args->smartProcessId;
		$automatedSolutionId = $args->automatedSolutionId;
		$pageCode = $args->isPageCodeProvided() ? $args->pageCode : null;

		$type = Container::getInstance()->getTypeByEntityTypeId($smartProcessId);
		if ($type === null)
		{
			return ToolResult::fail(
				"Smart process with ENTITY_TYPE_ID={$smartProcessId} was not found.",
			);
		}

		$userPermissions = Container::getInstance()->getUserPermissions($args->getUserId());

		$canUpdate = $userPermissions->dynamicType()->canUpdate($smartProcessId);
		if (!$canUpdate)
		{
			return ToolResult::fail(
				"Access denied: you do not have permission to manage smart process"
					. " with ENTITY_TYPE_ID={$smartProcessId}.",
			);
		}

		$automatedSolutionManager = Container::getInstance()->getAutomatedSolutionManager();
		$currentAutomatedSolutionId = $type->getCustomSectionId();

		// A smart process whose current workplace was imported from the Marketplace
		// cannot have its workplace changed (mirrors the standard type controller guard).
		if ($currentAutomatedSolutionId > 0 && $currentAutomatedSolutionId !== $automatedSolutionId)
		{
			$currentSolution = $automatedSolutionManager->getAutomatedSolution($currentAutomatedSolutionId);
			if (
				$currentSolution !== null
				&& AutomatedSolutionTable::isImportedFromMarketplace((int)($currentSolution['SOURCE_ID'] ?? 0))
			)
			{
				return ToolResult::fail(
					"Access denied: the smart process is bound to a workplace imported from the"
						. " Marketplace; its workplace cannot be changed.",
				);
			}
		}

		if ($automatedSolutionId === 0)
		{
			// Unbind from current workplace
			if ($currentAutomatedSolutionId === null || $currentAutomatedSolutionId === 0)
			{
				if ($pageCode !== null)
				{
					// a smart process outside the workplaces has no page
					return ToolResult::fail(Address::createPageWithoutSectionResult()->getErrorCollection());
				}

				return ToolResult::success(
					smartProcessId: $smartProcessId,
					automatedSolutionId: null,
					message: 'Smart process is already not bound to any workplace. No changes made.',
				);
			}

			$canEditCurrentSolution = $userPermissions->automatedSolution()->canEdit($currentAutomatedSolutionId);
			if (!$canEditCurrentSolution)
			{
				return ToolResult::fail(
					"Access denied: you do not have permission to edit automated solution"
						. " with ID={$currentAutomatedSolutionId}.",
				);
			}

			// Unbinding the type with additional workplaces moves it to the first of them instead of CRM
			$promotedAutomatedSolutionId = TypeWorkspaces::normalize(
				null,
				$automatedSolutionManager->getAdditionalAutomatedSolutionIds((int)$type->getId()),
			)['primary'];
			if ($promotedAutomatedSolutionId !== null)
			{
				// The promoted workplace is changed and gets the type, as on binding to it
				if (!$userPermissions->automatedSolution()->canEdit($promotedAutomatedSolutionId))
				{
					return ToolResult::fail(
						"Access denied: you do not have permission to edit automated solution"
							. " with ID={$promotedAutomatedSolutionId}.",
					);
				}
				if (!$userPermissions->dynamicType()->canAdd($promotedAutomatedSolutionId))
				{
					return ToolResult::fail(
						"Access denied: you do not have permission to manage smart processes of automated solution"
							. " with ID={$promotedAutomatedSolutionId}.",
					);
				}
			}
			elseif (!$userPermissions->dynamicType()->canAdd(null))
			{
				// Unbinding moves the smart process into CRM, so the types right of CRM is needed as well.
				return ToolResult::fail(
					"Access denied: you do not have permission to manage smart processes of the CRM section.",
				);
			}

			if ($promotedAutomatedSolutionId === null && $pageCode !== null)
			{
				// the smart process moves to the CRM section, where it has no page
				return ToolResult::fail(Address::createPageWithoutSectionResult()->getErrorCollection());
			}

			// the address belongs to the page in the promoted workplace, which becomes primary
			$result = $this->settingsService->runWithPageAddress(
				(int)$promotedAutomatedSolutionId,
				$pageCode,
				$smartProcessId,
				fn(): Result => $this->unbind(
					$type,
					$currentAutomatedSolutionId,
					$promotedAutomatedSolutionId,
					$pageCode,
				),
			);
			if (!$result->isSuccess())
			{
				if (Address::hasAddressErrors($result))
				{
					return ToolResult::fail($result->getErrorCollection());
				}

				$messages = implode('; ', $result->getErrorMessages());

				return ToolResult::fail("Failed to unbind smart process from workplace: {$messages}");
			}

			$pageAddress = IntranetManager::getCustomSectionPageAddress($smartProcessId);
			if ($promotedAutomatedSolutionId !== null)
			{
				return ToolResult::success(
					smartProcessId: $smartProcessId,
					automatedSolutionId: $promotedAutomatedSolutionId,
					pageCode: $pageAddress['code'],
					pageUrl: $pageAddress['url'],
					message: 'Smart process successfully unbound from workplace and moved to its first additional'
						. " workplace with ID={$promotedAutomatedSolutionId}.",
				);
			}

			return ToolResult::success(
				smartProcessId: $smartProcessId,
				automatedSolutionId: null,
				pageCode: $pageAddress['code'],
				pageUrl: $pageAddress['url'],
				message: 'Smart process successfully unbound from workplace and moved to the CRM section.',
			);
		}

		// Bind to target workplace
		if ($currentAutomatedSolutionId === $automatedSolutionId)
		{
			if ($pageCode !== null)
			{
				// a new address in the same workplace is not a move: the binding and the permissions are kept
				return $this->bind($type, $smartProcessId, $automatedSolutionId, $pageCode);
			}

			return ToolResult::success(
				smartProcessId: $smartProcessId,
				automatedSolutionId: $automatedSolutionId,
				message: 'Smart process is already bound to this workplace. No changes made.',
			);
		}

		$targetSolution = $automatedSolutionManager->getAutomatedSolution($automatedSolutionId);
		if ($targetSolution === null)
		{
			return ToolResult::fail(
				"Automated solution with ID={$automatedSolutionId} was not found.",
			);
		}

		$canEditTargetSolution = $userPermissions->automatedSolution()->canEdit($automatedSolutionId);
		if (!$canEditTargetSolution)
		{
			return ToolResult::fail(
				"Access denied: you do not have permission to edit automated solution"
					. " with ID={$automatedSolutionId}.",
			);
		}

		// Rebinding detaches the smart process from its current workplace, so editing
		// the source workplace must be permitted too (the unbind path checks the same).
		if (
			$currentAutomatedSolutionId > 0
			&& !$userPermissions->automatedSolution()->canEdit($currentAutomatedSolutionId)
		)
		{
			return ToolResult::fail(
				"Access denied: you do not have permission to edit automated solution"
					. " with ID={$currentAutomatedSolutionId}.",
			);
		}

		// Binding moves the smart process into the target workplace, so the types right of that workplace
		// is needed as well.
		if (!$userPermissions->dynamicType()->canAdd($automatedSolutionId))
		{
			return ToolResult::fail(
				"Access denied: you do not have permission to manage smart processes of automated solution"
					. " with ID={$automatedSolutionId}.",
			);
		}

		return $this->bind($type, $smartProcessId, $automatedSolutionId, $pageCode);
	}

	private function bind(Type $type, int $smartProcessId, int $automatedSolutionId, ?string $pageCode): ToolResult
	{
		$result = $this->settingsService->runWithPageAddress(
			$automatedSolutionId,
			$pageCode,
			$smartProcessId,
			fn(): Result => Container::getInstance()->getAutomatedSolutionManager()->bindTypeToAutomatedSolution(
				$type,
				$automatedSolutionId,
				$pageCode === null ? [] : [Address::FIELD_PAGE_CODE => $pageCode],
			),
		);
		if (!$result->isSuccess())
		{
			if (Address::hasAddressErrors($result))
			{
				return ToolResult::fail($result->getErrorCollection());
			}

			$messages = implode('; ', $result->getErrorMessages());

			return ToolResult::fail("Failed to bind smart process to workplace: {$messages}");
		}

		$pageAddress = IntranetManager::getCustomSectionPageAddress($smartProcessId);

		return ToolResult::success(
			smartProcessId: $smartProcessId,
			automatedSolutionId: $automatedSolutionId,
			pageCode: $pageAddress['code'],
			pageUrl: $pageAddress['url'],
		);
	}

	private function unbind(
		Type $type,
		int $currentAutomatedSolutionId,
		?int $promotedAutomatedSolutionId,
		?string $pageCode,
	): Result
	{
		$manager = Container::getInstance()->getAutomatedSolutionManager();

		$result = $manager->unbindTypeFromAutomatedSolution($type, $currentAutomatedSolutionId);
		if (!$result->isSuccess() || $pageCode === null || $promotedAutomatedSolutionId === null)
		{
			return $result;
		}

		// the promotion generates the address of the moved page, then the explicit one replaces it in place
		return $manager->bindTypeToAutomatedSolution(
			$type,
			$promotedAutomatedSolutionId,
			[Address::FIELD_PAGE_CODE => $pageCode],
		);
	}
}
