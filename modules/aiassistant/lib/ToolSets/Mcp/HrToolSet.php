<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ToolSets\Mcp;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroup;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\CompanyStructure\GetTotalEmployeeCountTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\CompanyStructure\GetTotalNodeCountTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\CompanyStructure\SearchEmployeeTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentAddMembersTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentChangeParentTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentCreateTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentEditEmployeesTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentEditTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentGetChildrenTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentGetCommunicationsTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentListTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentMoveEmployeesTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentRemoveEmployeeTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentSaveCommunicationsTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentSearchTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\DepartmentShowTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\GetMultiDepartmentEmployeesTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Department\GetSubordinatesCountTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamAddMembersTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamChangeParentTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamCreateTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamEditEmployeesTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamEditTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamGetChildrenTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamGetCommunicationsTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamListTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamMoveEmployeesTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamRemoveEmployeeTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamSaveCommunicationsTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamSearchTool;
use Bitrix\HumanResources\Integration\AiAssistant\Tools\Team\TeamShowTool;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\Department\SearchDepartmentsTool;

final class HrToolSet extends BaseToolSet
{
	public function getCode(): string
	{
		return 'mcp_hr';
	}

	public function getProductGroup(): ?ProductGroup
	{
		return ProductGroup::Hr;
	}

	public function getAdditionalRequiredModules(): array
	{
		return [
			'humanresources',
			'intranet',
		];
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Bitrix Company Structure',
			'Departments, teams and company structure: reading and editing.',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		return new UsesToolsDto(
			tools: [
				# humanresources
				GetTotalEmployeeCountTool::class,
				GetTotalNodeCountTool::class,
				SearchEmployeeTool::class,
				DepartmentShowTool::class,
				DepartmentListTool::class,
				DepartmentSearchTool::class,
				DepartmentGetChildrenTool::class,
				DepartmentGetCommunicationsTool::class,
				DepartmentCreateTool::class,
				DepartmentEditTool::class,
				DepartmentChangeParentTool::class,
				DepartmentAddMembersTool::class,
				DepartmentEditEmployeesTool::class,
				DepartmentMoveEmployeesTool::class,
				DepartmentRemoveEmployeeTool::class,
				DepartmentSaveCommunicationsTool::class,
				GetMultiDepartmentEmployeesTool::class,
				GetSubordinatesCountTool::class,
				TeamShowTool::class,
				TeamListTool::class,
				TeamSearchTool::class,
				TeamGetChildrenTool::class,
				TeamGetCommunicationsTool::class,
				TeamCreateTool::class,
				TeamEditTool::class,
				TeamChangeParentTool::class,
				TeamAddMembersTool::class,
				TeamEditEmployeesTool::class,
				TeamMoveEmployeesTool::class,
				TeamRemoveEmployeeTool::class,
				TeamSaveCommunicationsTool::class,
				# intranet, shared with mcp_invitations
				SearchDepartmentsTool::class,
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
