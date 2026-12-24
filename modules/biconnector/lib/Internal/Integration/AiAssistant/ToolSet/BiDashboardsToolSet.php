<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Definition\ToolSet\Contract\ToolProviderDefinitionInterface;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Operation\AgentOperationsDescription;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\ApplyDashboardLayoutTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\GetDashboardLayoutTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\CreateDashboardTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\DeleteDashboardTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\GetBiGuideTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\GetChartDataTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\GetDashboardMetaTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\GetFilterValuesTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\SearchDashboardParametersTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\ListDashboardsTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\PublishDashboardTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\SetDashboardContentTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\UnpublishDashboardTool;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\UpdateDashboardMetadataTool;

use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\GetDashboardPlacementTool;

use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\ListDashboardPlacementOptionsTool;

use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\SetDashboardPlacementTool;

final class BiDashboardsToolSet extends BaseToolSet implements ToolProviderDefinitionInterface
{
	use BuilderPairToolProvider;

	public function getCode(): string
	{
		return 'bi_dashboards';
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		$preamble = 'Tools for working with BI Constructor dashboards (Apache Superset) — saved reports '
			. 'built over tasks, deals, calls and other entities. '
			. 'Prefer these tools for any analytical or reporting question about an entity across '
			. 'many records — summaries, top/bottom-N, distributions, anomalies, trends over time, '
			. 'and group-by aggregates over a period (e.g. "how many tasks did the team close this '
			. 'year") — and for analytical follow-ups even when the entity changes (e.g. "now the '
			. 'same for deals"). '
			. 'Before creating a dashboard, call list_dashboard_placement_options without dashboardId. '
			. 'If the user has not named a group and several editable groups are available, '
			. 'show the choices and ask which group to use. '
			. 'If the user does not choose a group after that, omit groupIds to use only the system CRM group. '
			. 'If the user chooses a group, clarify ambiguous names, '
			. 'then pass the chosen editable group IDs to create_dashboard. '
			. 'If the options tool is unavailable, ask for the ID of the group explicitly chosen by the user; '
			. 'do not guess an ID from its name. '
			. 'Never select all editable groups by default. '
			. 'Destructive operations require explicit two-step user confirmation. '
			. 'Not for creating or editing CRM entities, acting on one specific record, or '
			. 'managing access — those stay with the entity-specific tools.';

		return new DefinitionMetadataDto(
			'BI Dashboards',
			$preamble . (new AgentOperationsDescription())->getForToolSet($this->getCode()),
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		return new UsesToolsDto([
			ListDashboardsTool::class,
			SearchDashboardParametersTool::class,
			GetDashboardMetaTool::class,
			GetChartDataTool::class,
			GetFilterValuesTool::class,
			CreateDashboardTool::class,
			UpdateDashboardMetadataTool::class,
			SetDashboardContentTool::class,
			PublishDashboardTool::class,
			UnpublishDashboardTool::class,
			DeleteDashboardTool::class,
			GetDashboardLayoutTool::class,
			ApplyDashboardLayoutTool::class,
			GetDashboardPlacementTool::class,
			ListDashboardPlacementOptionsTool::class,
			SetDashboardPlacementTool::class,
			GetBiGuideTool::class,
		]);
	}

	public function getAdditionalRequiredModules(): array
	{
		return ['biconnector'];
	}
}
