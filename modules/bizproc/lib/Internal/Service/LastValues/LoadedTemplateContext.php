<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\LastValues;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Config\LastValues;
use Bitrix\Bizproc\Internal\Entity\Workflow\LastValuesContext;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;

final class LoadedTemplateContext
{
	public static function loadRow(int $templateId, array $extraSelect = []): ?array
	{
		$select = ['TEMPLATE', 'VARIABLES', 'PARAMETERS', ...$extraSelect];
		if ((new LastValues())->isEarlyCaptureEnabled())
		{
			$select = [...$select, 'MODIFIED', 'CONSTANTS', 'TYPE'];
		}
		// The legacy list facade formats MODIFIED as text; the runtime needs the timestamp of this exact row.
		$row = WorkflowTemplateTable::getList([
			'select' => $select, 'filter' => ['=ID' => $templateId], 'limit' => 1,
		])->fetch();
		if (!$row)
		{
			return null;
		}
		$row['ID'] = $templateId;

		return $row;
	}

	public static function attach(\CBPActivity $root, array $loadedRow): void
	{
		if (($loadedRow['TYPE'] ?? null) !== WorkflowTemplateType::Nodes->value)
		{
			return;
		}
		$version = TriggerContextResolver::describeVersion($loadedRow);
		if ($version !== null)
		{
			$root->setLastValuesContext(new LastValuesContext(
				(int)$loadedRow['ID'], $version['modified']->getTimestamp(), $version['executableHash'],
			));
		}
	}
}
