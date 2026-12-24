<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ToolSets\Mcp;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroup;
use Bitrix\Socialnetwork\V2\Internal\Integration\AiAssistant\Tool\FindProjectByNameTool;
use Bitrix\Socialnetwork\V2\Internal\Integration\AiAssistant\Tool\GetProjectForAnalysisTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\AddReminderTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\AddResultTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\CheckList\CreateCheckListItemTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\CheckList\CreateCheckListTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\CheckList\DeleteCheckListItemTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\CheckList\DeleteCheckListTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\CheckList\UpdateCheckListItemTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\CheckList\UpdateCheckListTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\GetChatMessagesTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\GetTaskHistoryTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Member\AddAccomplicesTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Member\AddAuditorsTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Member\AddCurrentUserAsAuditorTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Member\DeleteAccomplicesTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Member\DeleteAuditorsTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\ClearTaskDeadlineTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\CreateTaskTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\DeleteTaskTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\DetachTaskFromGroupTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\GetProjectTasksForAnalysisTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\GetTaskByIdTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\GetTaskForAnalysisTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\Recurrence\SetDailyTaskRecurrenceTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\Recurrence\SetMonthlyByMonthDaysTaskRecurrenceTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\Recurrence\SetMonthlyByWeekDaysTaskRecurrenceTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\Recurrence\SetWeeklyTaskRecurrenceTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\Recurrence\SetYearlyByMonthDaysTaskRecurrenceTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\Recurrence\SetYearlyByWeekDaysTaskRecurrenceTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\SearchTasksTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\Task\UpdateTaskTool;

final class TasksToolSet extends BaseToolSet
{
	public function getCode(): string
	{
		return 'mcp_tasks';
	}

	public function getProductGroup(): ?ProductGroup
	{
		return ProductGroup::Tasks;
	}

	public function getAdditionalRequiredModules(): array
	{
		return [
			'tasks',
			'socialnetwork',
		];
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Bitrix Tasks and Projects',
			'Tasks, checklists, reminders, recurrence and project context.',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		return new UsesToolsDto(
			tools: [
				# tasks
				CreateTaskTool::class,
				SearchTasksTool::class,
				GetTaskByIdTool::class,
				UpdateTaskTool::class,
				DeleteTaskTool::class,
				ClearTaskDeadlineTool::class,
				DetachTaskFromGroupTool::class,
				AddResultTool::class,
				AddReminderTool::class,
				GetTaskHistoryTool::class,
				GetTaskForAnalysisTool::class,
				GetChatMessagesTool::class,
				AddAccomplicesTool::class,
				AddAuditorsTool::class,
				AddCurrentUserAsAuditorTool::class,
				DeleteAccomplicesTool::class,
				DeleteAuditorsTool::class,
				CreateCheckListTool::class,
				CreateCheckListItemTool::class,
				UpdateCheckListTool::class,
				UpdateCheckListItemTool::class,
				DeleteCheckListTool::class,
				DeleteCheckListItemTool::class,
				SetDailyTaskRecurrenceTool::class,
				SetWeeklyTaskRecurrenceTool::class,
				SetMonthlyByMonthDaysTaskRecurrenceTool::class,
				SetMonthlyByWeekDaysTaskRecurrenceTool::class,
				SetYearlyByMonthDaysTaskRecurrenceTool::class,
				SetYearlyByWeekDaysTaskRecurrenceTool::class,
				GetProjectTasksForAnalysisTool::class,
				# socialnetwork
				GetProjectForAnalysisTool::class,
				FindProjectByNameTool::class,
			],
		);
	}

	// Product MCP scope: published to the external MCP catalog only, hidden from internal lists.
	public function canList(int $userId): bool
	{
		return false;
	}

	public function isVisibleInInternalIndex(): bool
	{
		return false;
	}
}
