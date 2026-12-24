<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\NodeFilter;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Public\Service\NodeFilterCheck\Dto\CheckRequest;
use Bitrix\Bizproc\Public\Service\NodeFilterCheck\ErrorCode;
use Bitrix\Bizproc\Public\Service\NodeFilterCheck\NodeFilterCheckService;
use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockEditService;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\PilotEditorStateService;
use Bitrix\Bizproc\Workflow\Template\Fragment\ReferenceRewriter;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\BizprocDesigner\Internal\Service\WorkflowTemplate\EffectiveTemplateSnapshot;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Result;

/**
 * The check of one filter of the node form against the scheme open in the editor: what the selection of a run
 * would find, cut to what the user may read. The rights on the template are the business of the caller.
 */
final class FilterCheckService
{
	private const STATE_READY = 'ready';
	private const STATE_EMPTY = 'empty';

	public function __construct(
		private readonly NodeFilterCheckService $checkService = new NodeFilterCheckService(),
		private readonly FilterSettingsBuilder $settingsBuilder = new FilterSettingsBuilder(),
		private readonly NodeFilterMetadataReader $metadataReader = new NodeFilterMetadataReader(),
		private readonly FoundDocumentReader $documentReader = new FoundDocumentReader(),
		private readonly FoundItemsService $foundItemsService = new FoundItemsService(),
	)
	{
	}

	/**
	 * Data: `state`, `items` numbered from one along the readable ones, `hasMore`, `documentType` of
	 * the found items, `substitutions` of the conditions and `checkId` to ask the values of its items by.
	 */
	public function check(
		int $templateId,
		string $blockId,
		string $constructionId,
		array $activityData,
		?string $previousFilterId,
		int $userId,
		?string $definitionId = null,
	): Result
	{
		$templateRow = $this->findTemplateRow($templateId);
		if ($templateRow === null)
		{
			return (new Result())->addError(ErrorCode::TemplateNotFound->createError());
		}
		$templateDocumentType = [$templateRow['MODULE_ID'], $templateRow['ENTITY'], $templateRow['DOCUMENT_TYPE']];

		$templateFields = $this->readEditorScheme($templateId, $templateRow);
		$node = $definitionId === null
			? \CBPWorkflowTemplateLoader::findActivityByName($templateFields['TEMPLATE'], $blockId)
			: null
		;
		$nodeName = $blockId;
		if (!is_array($node))
		{
			$node = $this->findTemplateBlockNode($templateFields['TEMPLATE'], $blockId, $definitionId);
			// A derived name of a usage resolves to the node of its definition, which goes by another name and
			// may repeat a name of the graph: only the node opened in the block itself is checked.
			if (
				!is_array($node)
				|| ($node['Name'] ?? null) !== $blockId
				|| !is_array($templateFields['TEMPLATE'][0] ?? null)
			)
			{
				return (new Result())->addError(ErrorCode::NodeNotSaved->createError());
			}
			// A node of an opened template block is not a part of the graph the process is built of: it is
			// added to the root only for the check, the scheme itself is not written anywhere.
			$node = $this->aliasTemplateBlockNode($templateFields['TEMPLATE'], $node);
			$nodeName = $node['Name'];
			$templateFields['TEMPLATE'][0]['Children'][] = $node;
		}

		$filterSettings = $this->settingsBuilder->build($activityData, $constructionId, $previousFilterId);
		$contextKey = $activityData['Properties']['DynamicContextKey'] ?? null;
		$objectDocumentType = $filterSettings === null ? null : $this->resolveObjectDocumentType(
			(string)$activityData['Type'],
			(string)($node['Type'] ?? ''),
			$templateDocumentType,
			$filterSettings,
			is_string($contextKey) ? trim($contextKey) : '',
		);
		if ($objectDocumentType === null)
		{
			return (new Result())->addError(ErrorCode::SourceUnavailable->createError());
		}

		$result = $this->checkService->check(new CheckRequest(
			templateId: $templateId,
			templateFields: $templateFields,
			templateDocumentType: $templateDocumentType,
			nodeName: $nodeName,
			filterSettings: $filterSettings,
		));
		if (!$result->isSuccess())
		{
			return $result;
		}

		$documents = [];
		foreach ($result->getData()['documentIds'] as $rawDocumentId)
		{
			$document = $this->documentReader->read($rawDocumentId, $userId);
			if ($document !== null)
			{
				$documents[] = $document;
			}
		}

		$checkId = $this->foundItemsService->rememberCheckedDocuments(
			$templateId,
			$blockId,
			$filterSettings['id'],
			array_column($documents, 'documentId'),
		);

		$items = [];
		foreach ($documents as $index => $document)
		{
			$items[] = ['id' => (string)($index + 1), 'title' => $document['title'], 'url' => $document['url']];
		}

		return (new Result())->setData([
			'state' => $items === [] ? self::STATE_EMPTY : self::STATE_READY,
			'items' => $items,
			'hasMore' => false,
			'documentType' => $objectDocumentType,
			'substitutions' => $result->getData()['substitutions'],
			'checkId' => $checkId,
		]);
	}

	private function findTemplateRow(int $templateId): ?array
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$row = WorkflowTemplateTable::query()
			->setSelect([
				'ID',
				'MODULE_ID',
				'ENTITY',
				'DOCUMENT_TYPE',
				'TEMPLATE',
				'PARAMETERS',
				'VARIABLES',
				'CONSTANTS',
			])
			->where('ID', $templateId)
			->setLimit(1)
			->exec()
			->fetch()
		;

		return is_array($row) ? $row : null;
	}

	private function findTemplateBlockNode(array $template, string $blockId, ?string $definitionId): ?array
	{
		try
		{
			return (new TemplateBlockEditService())->findInnerActivity($template, $blockId, $definitionId);
		}
		catch (ArgumentException)
		{
			return null;
		}
	}

	private function aliasTemplateBlockNode(array $template, array $node): array
	{
		$occupiedNames = $this->collectOccupiedNames($template);
		$activities = ActivityUsageAnalyzer::collectTemplateActivities([$node]);
		foreach ($activities as $activity)
		{
			$occupiedNames[$activity['Name']] = true;
		}
		$nameMap = [];
		$sequence = 0;
		foreach ($activities as $activity)
		{
			do
			{
				$alias = 'FilterCheck_' . ++$sequence;
			}
			while (isset($occupiedNames[$alias]));
			$occupiedNames[$alias] = true;
			$nameMap[$activity['Name']] = $alias;
		}

		return (new ReferenceRewriter())->rewriteTemplateBlock([$node], [], $nameMap)['nodes'][0];
	}

	/** @return array<string, true> Root identities and the names the loader will materialize for usages. */
	private function collectOccupiedNames(array $template): array
	{
		$occupiedNames = [];
		$definitions = $template[0]['Properties']['TemplateBlocks'] ?? [];
		foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $activity)
		{
			$name = (string)($activity['Name'] ?? '');
			$occupiedNames[$name] = true;
			if (strtolower((string)($activity['Type'] ?? '')) !== 'nodesubworkflowactivity')
			{
				continue;
			}
			$definitionId = $activity['Properties']['DefinitionId'] ?? '';
			$children = $definitions[$definitionId]['Children'] ?? [];
			foreach (ActivityUsageAnalyzer::collectTemplateActivities($children) as $inner)
			{
				$occupiedNames[$name . '_' . $inner['Name']] = true;
			}
		}

		return $occupiedNames;
	}

	/**
	 * @return array{TEMPLATE: array, PARAMETERS: array, VARIABLES: array, CONSTANTS: array}
	 */
	private function readEditorScheme(int $templateId, array $templateRow): array
	{
		$draftRow = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		$pilotFields = $draftRow === null
			? ((new PilotEditorStateService())->getEditorState($templateId)->executableFields ?? [])
			: []
		;
		$fields = EffectiveTemplateSnapshot::fromSavedFields($templateRow, $draftRow, $pilotFields)->toLegacyFields();

		return [
			'TEMPLATE' => (array)($fields['TEMPLATE'] ?? []),
			'PARAMETERS' => (array)($fields['PARAMETERS'] ?? []),
			'VARIABLES' => (array)($fields['VARIABLES'] ?? []),
			'CONSTANTS' => (array)($fields['CONSTANTS'] ?? []),
		];
	}

	private function resolveObjectDocumentType(
		string $filterActivityType,
		string $nodeType,
		array $templateDocumentType,
		array $filterSettings,
		string $contextKey,
	): ?array
	{
		$nodeDocumentType = Container::instance()->getComplexActivityService()->getFixedDocumentTypeForNodeAction(
			$nodeType,
		);

		return $this->metadataReader->resolveObjectDocumentType(
			$filterActivityType,
			$nodeDocumentType ?? $templateDocumentType,
			$nodeType,
			$filterSettings,
			$contextKey,
		);
	}
}
