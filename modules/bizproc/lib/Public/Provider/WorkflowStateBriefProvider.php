<?php

namespace Bitrix\Bizproc\Public\Provider;

use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;

/**
 * Brief workflow states of a set of documents for lists and exports: one query per call,
 * without permissions, instance data, state parameters and static cache.
 * Does not check access to the documents: the caller does.
 */
final class WorkflowStateBriefProvider
{
	/**
	 * @param string[] $documentIds
	 * @return array<string, array<string, array{
	 *     ID: string,
	 *     TEMPLATE_ID: string,
	 *     TEMPLATE_NAME: string,
	 *     STATE_NAME: string,
	 *     STATE_TITLE: string,
	 *     DOCUMENT_ID: string,
	 * }>> states by document id, then by workflow id; documents without workflows are absent
	 */
	public function getByDocuments(string $moduleId, string $entity, array $documentIds): array
	{
		$documentIds = array_values(array_unique(array_filter(
			array_map('strval', $documentIds),
			static fn(string $id) => $id !== '',
		)));

		if (empty($documentIds))
		{
			return [];
		}

		$rows = WorkflowStateTable::getList([
			'select' => [
				'ID',
				'DOCUMENT_ID',
				'WORKFLOW_TEMPLATE_ID',
				'STATE',
				'STATE_TITLE',
				'TEMPLATE_NAME' => 'TEMPLATE.NAME',
			],
			'filter' => [
				'=MODULE_ID' => $moduleId,
				'=ENTITY' => $entity,
				'@DOCUMENT_ID' => $documentIds,
			],
		]);

		$states = [];
		while ($row = $rows->fetch())
		{
			$documentId = (string)$row['DOCUMENT_ID'];
			$states[$documentId][$row['ID']] = [
				'ID' => $row['ID'],
				// same type as CBPStateService::getDocumentStates returns
				'TEMPLATE_ID' => (string)$row['WORKFLOW_TEMPLATE_ID'],
				'TEMPLATE_NAME' => (string)$row['TEMPLATE_NAME'],
				'STATE_NAME' => (string)$row['STATE'],
				'STATE_TITLE' => (string)$row['STATE_TITLE'],
				'DOCUMENT_ID' => $documentId,
			];
		}

		foreach ($states as &$documentStates)
		{
			ksort($documentStates, SORT_STRING);
		}
		unset($documentStates);

		return $states;
	}
}
