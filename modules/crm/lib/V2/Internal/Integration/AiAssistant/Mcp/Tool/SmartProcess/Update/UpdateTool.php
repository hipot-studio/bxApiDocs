<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\SmartProcess\Update;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\Properties\IntegerProperty;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\Properties\StringProperty;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\ToolDefinition;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Result\ToolResult;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Service\SmartProcessSettingsService;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractTool;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractToolDto;

final class UpdateTool extends AbstractTool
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
			name: 'update_smart_process',
			description: 'Updates attributes of a CRM smart process (dynamic type):'
				. ' its name and the address of its page in the workplace. Pass title, pageCode or both.'
				. ' Renaming keeps the address; changing pageCode changes the URL of the smart process page,'
				. ' so the old links stop working.'
				. ' Use search_dynamic_type to find the smartProcessId (ENTITY_TYPE_ID) first.',
		))
			->setProperties([
				(new IntegerProperty(
					'smartProcessId',
					'ENTITY_TYPE_ID of the smart process. Use search_dynamic_type to find it.',
				))
					->setIsRequired(true)
				,
				(new StringProperty(
					'title',
					'New name for the smart process. Required when pageCode is not passed.',
				))
					->setIsRequired(false)
					->setIsNullable(false)
				,
				(new StringProperty(
					'pageCode',
					'New address of the smart process page in its workplace: the last segment of its URL.'
						. ' Lowercase latin letters, digits and underscores, up to 255 characters,'
						. ' unique among the pages of the workplace. Allowed only for a smart process bound'
						. ' to a workplace. Omit it to keep the current address.',
				))
					->setIsRequired(false)
					->setIsNullable(false)
					->setMaxLength(UpdateToolDto::MAX_PAGE_CODE_LENGTH)
				,
			])
		;
	}

	protected function getArgsDtoClass(): string
	{
		return UpdateToolDto::class;
	}

	protected function internalExecute(AbstractToolDto $args): ToolResult
	{
		/** @var UpdateToolDto $args */
		$smartProcessId = $args->smartProcessId;

		$resolved = $this->settingsService->resolveUpdatableType((int)$smartProcessId, $args->getUserId());
		if ($resolved instanceof ToolResult)
		{
			return $resolved;
		}
		$type = $resolved;

		$result = $this->settingsService->updateTitleAndPage(
			$type,
			$args->title !== null ? trim($args->title) : null,
			$args->isPageCodeProvided() ? $args->pageCode : null,
		);
		if (!$result->isSuccess())
		{
			if (Address::hasAddressErrors($result))
			{
				// the error codes of the address tell the agent which value to fix
				return ToolResult::fail($result->getErrorCollection());
			}

			$messages = implode('; ', $result->getErrorMessages());

			return ToolResult::fail("Failed to update smart process: {$messages}");
		}

		$pageAddress = IntranetManager::getCustomSectionPageAddress((int)$type->getEntityTypeId());

		return ToolResult::success(
			smartProcessId: $type->getEntityTypeId(),
			title: (string)$type->getTitle(),
			pageCode: $pageAddress['code'],
			pageUrl: $pageAddress['url'],
		);
	}
}
