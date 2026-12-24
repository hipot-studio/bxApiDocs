<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\Bizproc;

use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockEditService;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\PilotEditorStateService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;

final class PublishedActivityReader
{
	public static function find(int $templateId, string $name): array
	{
		// A draft can still contain properties supplied by the editor. Use the published baseline.
		$scheme = (new PilotEditorStateService())->getEditorState($templateId)->executableFields['TEMPLATE']
			?? WorkflowTemplateTable::getByPrimary($templateId, ['select' => ['TEMPLATE']])->fetch()['TEMPLATE']
			?? [];
		$host = \CBPWorkflowTemplateLoader::findActivityByName($scheme, $name);
		if (!is_array($host))
		{
			try
			{
				$host = (new TemplateBlockEditService())->findInnerActivity($scheme, $name);
			}
			catch (\Bitrix\Main\ArgumentException)
			{
				return [];
			}
		}

		return is_array($host) ? $host : [];
	}
}
