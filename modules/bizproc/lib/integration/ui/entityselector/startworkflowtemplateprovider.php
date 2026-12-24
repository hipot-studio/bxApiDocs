<?php

namespace Bitrix\Bizproc\Integration\UI\EntitySelector;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplate_Collection;
use Bitrix\Bizproc\WorkflowTemplateTable;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

class StartWorkflowTemplateProvider extends TemplateProvider
{
	protected const ENTITY_ID = 'bizproc-start-workflow-template';

	public function __construct(array $options = [])
	{
		parent::__construct($options);
		$this->options['anyManualTrigger'] = ($options['anyManualTrigger'] ?? false) === true;
	}

	protected function getListingTemplateFilter(): ConditionTree
	{
		$filter = parent::getListingTemplateFilter();
		if ($this->options['anyManualTrigger'])
		{
			$filter->where('TYPE', WorkflowTemplateType::Nodes->value);
		}

		return $filter;
	}

	protected function filterTemplates(EO_WorkflowTemplate_Collection $templates): EO_WorkflowTemplate_Collection
	{
		$nodeDocumentTypes = [];
		foreach ($templates as $template)
		{
			if ($template->getType() === WorkflowTemplateType::Nodes->value)
			{
				$nodeDocumentTypes[(int)$template->getId()] = $template->getDocumentComplexType();
			}
		}

		$availabilityService = Container::instance()->getManualStartTemplateAvailabilityService();
		$availableNodeTemplateIds = $this->options['anyManualTrigger']
			? $availabilityService->getTemplateIdsWithManualTrigger(array_keys($nodeDocumentTypes))
			: $availabilityService->getAvailableTemplateIds($nodeDocumentTypes)
		;
		Collection::normalizeArrayValuesByInt($availableNodeTemplateIds, false);
		$availableNodeTemplateIdSet = array_fill_keys($availableNodeTemplateIds, true);
		foreach ($nodeDocumentTypes as $templateId => $documentType)
		{
			if (!isset($availableNodeTemplateIdSet[$templateId]))
			{
				$templates->removeByPrimary($templateId);
			}
		}

		return $templates;
	}

	protected function getComplexDocumentTypes(string $moduleId = ''): array
	{
		if ($this->complexDocumentTypesCache === null)
		{
			$complexDocumentTypes = [];
			if (!$this->options['anyManualTrigger'])
			{
				$legacyTemplates = WorkflowTemplateTable::query()
					->setDistinct()
					->setSelect(['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
					->where($this->getListingTemplateFilter())
					->where(
						Query::filter()
							->logic(ConditionTree::LOGIC_OR)
							->where('TYPE', '!=', WorkflowTemplateType::Nodes->value)
							->whereNull('TYPE'),
					)
					->exec()
				;
				while ($template = $legacyTemplates->fetch())
				{
					$documentType = [$template['MODULE_ID'], $template['ENTITY'], $template['DOCUMENT_TYPE']];
					$complexDocumentTypes[implode('|', $documentType)] = $documentType;
				}
			}

			$nodeQuery = WorkflowTemplateTable::query()
				->setDistinct()
				->setSelect(['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
				->where($this->getListingTemplateFilter())
				->where('TYPE', WorkflowTemplateType::Nodes->value)
			;
			$availabilityService = Container::instance()->getManualStartTemplateAvailabilityService();
			$nodeQuery = $this->options['anyManualTrigger']
				? $availabilityService->restrictToManualStart($nodeQuery)
				: $availabilityService->prepareDocumentTypeDiscoveryQuery($nodeQuery)
			;
			$nodeTemplates = $nodeQuery->exec();
			while ($template = $nodeTemplates->fetch())
			{
				$documentType = [$template['MODULE_ID'], $template['ENTITY'], $template['DOCUMENT_TYPE']];
				$complexDocumentTypes[implode('|', $documentType)] = $documentType;
			}

			$this->complexDocumentTypesCache = array_values($complexDocumentTypes);
		}

		if (!$moduleId)
		{
			return $this->complexDocumentTypesCache;
		}

		return array_filter(
			$this->complexDocumentTypesCache,
			static fn(array $documentType): bool => $documentType[0] === $moduleId,
		);
	}
}
