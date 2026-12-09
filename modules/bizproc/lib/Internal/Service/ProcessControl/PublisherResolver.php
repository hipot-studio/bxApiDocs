<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeEventType;
use Bitrix\Bizproc\Api\Enum\Template\TemplatePublicationType;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateChangeTable;
use Bitrix\Main\ORM\Fields\ExpressionField;

/**
 * The publisher of a handler template: the author of its last publication of the common version. A template
 * outside the journal, or published by no user, falls back to the author of its trigger rows - the user who wrote
 * its graph; a template whose rows were written before the author was stored falls back to the one who updated
 * it last, then to its owner.
 */
class PublisherResolver
{
	/**
	 * @param array<int, array{UPDATED_BY: ?int, USER_ID: ?int}> $templates template id => its authors
	 * @return array<int, int> template id => publisher id, 0 when there is none
	 */
	public function resolve(array $templates): array
	{
		if ($templates === [])
		{
			return [];
		}

		$templateIds = array_map('intval', array_keys($templates));
		$publishers = $this->findJournalPublishers($templateIds);

		$withoutJournal = array_values(array_diff($templateIds, array_keys($publishers)));
		$graphAuthors = $withoutJournal === [] ? [] : $this->findGraphAuthors($withoutJournal);

		$result = [];
		foreach ($templates as $templateId => $authors)
		{
			$templateId = (int)$templateId;
			$fallback = (int)($authors['UPDATED_BY'] ?? 0) ?: (int)($authors['USER_ID'] ?? 0);
			$result[$templateId] = $publishers[$templateId] ?? $graphAuthors[$templateId] ?? $fallback;
		}

		return $result;
	}

	/**
	 * One query for the whole batch. Every write of a graph by a user stores that user in all the trigger rows
	 * of the template, so the rows of one template agree; a row written by no user holds 0 and is skipped.
	 *
	 * @param list<int> $templateIds
	 * @return array<int, int> template id => the user who wrote its graph, only real users
	 */
	private function findGraphAuthors(array $templateIds): array
	{
		$rows
			= WorkflowTemplateTriggerTable::query()
				->registerRuntimeField(new ExpressionField('GRAPH_AUTHOR_ID', 'MAX(%s)', 'AUTHOR_ID'))
				->setSelect(['TEMPLATE_ID', 'GRAPH_AUTHOR_ID'])
				->whereIn('TEMPLATE_ID', $templateIds)
				->where('AUTHOR_ID', '>', 0)
				->setGroup(['TEMPLATE_ID'])
				->exec()
		;

		$authors = [];
		while ($row = $rows->fetch())
		{
			$authors[(int)$row['TEMPLATE_ID']] = (int)$row['GRAPH_AUTHOR_ID'];
		}

		return $authors;
	}

	/**
	 * One query for the whole batch: the latest common publication of every template is found by the index of
	 * the journal, then the authors of those rows are read.
	 *
	 * @param list<int> $templateIds
	 * @return array<int, int> template id => author of its latest common publication, only real users
	 */
	private function findJournalPublishers(array $templateIds): array
	{
		$latestPublications
			= WorkflowTemplateChangeTable::query()
				->registerRuntimeField(new ExpressionField('LATEST_ID', 'MAX(%s)', 'ID'))
				->setSelect(['LATEST_ID'])
				->whereIn('TEMPLATE_ID', $templateIds)
				->where('EVENT_TYPE', TemplateChangeEventType::Publication->value)
				->where('PUBLICATION_TYPE', TemplatePublicationType::Common->value)
				->setGroup(['TEMPLATE_ID'])
		;

		$rows
			= WorkflowTemplateChangeTable::query()
				->setSelect(['TEMPLATE_ID', 'USER_ID'])
				->whereIn('ID', $latestPublications)
				->exec()
		;

		$publishers = [];
		while ($row = $rows->fetch())
		{
			$userId = (int)$row['USER_ID'];
			if ($userId > 0)
			{
				$publishers[(int)$row['TEMPLATE_ID']] = $userId;
			}
		}

		return $publishers;
	}
}
