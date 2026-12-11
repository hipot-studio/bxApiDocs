<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AutomatedSolution\Update;

use Bitrix\Crm\AutomatedSolution\AutomatedSolutionManager;
use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\Properties\IntegerProperty;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\Properties\StringProperty;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\InputScheme\ToolDefinition;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Response;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Result\ToolResult;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractTool;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractToolDto;

final class UpdateTool extends AbstractTool
{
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
			name: 'update_automated_solution',
			description: 'Updates attributes of a CRM automated solution (workplace): its name and its address.'
				. ' Pass title, code or both. Renaming keeps the address; changing code changes the URL'
				. ' of the workplace section, so the old links stop working.'
				. ' The url in the result is the relative path prefix of the workplace pages, not a page to open.'
				. ' Use search_automated_solution to find the automatedSolutionId first.',
		))
			->setProperties([
				(new IntegerProperty(
					'automatedSolutionId',
					'ID of the automated solution (workplace).'
						. ' Use search_automated_solution to find it.',
				))
					->setIsRequired(true)
				,
				(new StringProperty(
					'title',
					'New name for the automated solution. Required when code is not passed.',
				))
					->setIsRequired(false)
					->setIsNullable(false)
				,
				(new StringProperty(
					'code',
					'New address of the workplace: the last segment of its URL.'
						. ' Lowercase latin letters, digits and underscores, up to 255 characters,'
						. ' unique among all workplaces. Omit it to keep the current address.',
				))
					->setIsRequired(false)
					->setIsNullable(false)
					->setMaxLength(UpdateToolDto::MAX_CODE_LENGTH)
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
		$id = $args->automatedSolutionId;

		$canEdit = Container::getInstance()
			->getUserPermissions($args->getUserId())
			->automatedSolution()
			->canEdit($id)
		;
		if (!$canEdit)
		{
			return ToolResult::fail(
				"Access denied: you do not have permission to edit automated solution with ID={$id}.",
			);
		}

		/** @var AutomatedSolutionManager $manager */
		$manager = Container::getInstance()->getAutomatedSolutionManager();

		$fields = [];
		if ($args->title !== null)
		{
			$fields['TITLE'] = trim($args->title);
		}
		if ($args->isCodeProvided())
		{
			$fields[Address::FIELD_CODE] = $args->code;
		}

		$result = $manager->updateAutomatedSolution($id, $fields);
		if (!$result->isSuccess())
		{
			// the error codes of the address tell the agent which value to fix
			return ToolResult::fail($result->getErrorCollection());
		}

		$automatedSolution = Response\AutomatedSolution::tryFromArray($manager->getAutomatedSolution($id) ?? [])
			?->toArray()
		;

		return ToolResult::success(
			automatedSolutionId: $id,
			title: $automatedSolution['title'] ?? ($fields['TITLE'] ?? ''),
			code: $automatedSolution['code'] ?? null,
			url: $automatedSolution['url'] ?? null,
		);
	}
}
