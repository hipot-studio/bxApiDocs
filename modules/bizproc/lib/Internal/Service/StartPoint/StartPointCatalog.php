<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

/**
 * The start points of the catalogue of the templates: the points of the column, the values of the filter and
 * the condition a selected value narrows the list by. The column and the filter classify the same tuples of
 * the registry by the same classifier, so a template is found by a value if and only if its column shows a
 * point of that section (AC-015).
 *
 * The values and the condition are made of the tuples of the user: the tuples of the catalogue (the new editor,
 * not system, active) of the templates the user may edit (TemplateScope), so a section of a template out of the
 * rights is neither offered nor selects (AC-008). The rights are read anew by every instance and never cached
 * (AC-013); the catalogue of the portal comes from the cache of StartPointRegistryReader::readCatalog().
 *
 * One instance serves one hit and computes the tuples of the user once. The registry is read by a constant number
 * of queries whatever the templates (AC-009): a cold load of the catalogue costs one or two, a warm one none,
 * the area restricted above the limits of the record one more; the column of the page costs one.
 */
final class StartPointCatalog
{
	private const TUPLE_SEPARATOR = "\0";

	/** @var list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}>|null */
	private ?array $userTuples = null;

	/** @var array<string, Point> */
	private array $points = [];

	/**
	 * @param int $userId the user the list of the templates is read for
	 * @param TemplateScope|null $scope the area of the user; null - read by TemplateScope::forUser() when needed
	 */
	public function __construct(
		private readonly int $userId,
		private readonly StartPointRegistryReader $reader = new StartPointRegistryReader(),
		private readonly StartPointClassifier $classifier = new StartPointClassifier(),
		private ?TemplateScope $scope = null,
	)
	{
	}

	/**
	 * The labels of the start points of every given template, without repeated points, ordered by the label of
	 * the section and then by the label of the point. A template without counted triggers gets an empty list.
	 *
	 * @param list<int> $templateIds
	 * @return array<int, list<string>>
	 */
	public function getPointsByTemplates(array $templateIds): array
	{
		$tuplesByTemplate = $this->reader->readByTemplates($templateIds);

		$result = [];
		foreach ($templateIds as $templateId)
		{
			if (is_numeric($templateId))
			{
				$result[(int)$templateId] = [];
			}
		}

		foreach ($tuplesByTemplate as $templateId => $tuples)
		{
			$points = [];
			foreach ($tuples as $tuple)
			{
				$point = $this->classify($tuple);
				$points[$point->pointId] ??= $point;
			}

			usort($points, self::comparePoints(...));
			$result[$templateId] = array_map(static fn(Point $point): string => $point->label, $points);
		}

		return $result;
	}

	/**
	 * The values of the filter: the sections the counted triggers of the templates the user may edit fall into,
	 * ordered by their labels. Empty when the user may edit no template of the catalogue.
	 *
	 * @return array<string, string> section key => label of the section
	 */
	public function getFilterItems(): array
	{
		$items = [];
		foreach ($this->getUserTuples() as $tuple)
		{
			$point = $this->classify($tuple);
			$items[$point->sectionKey] ??= $point->sectionLabel;
		}

		uasort($items, self::compareLabels(...));

		return $items;
	}

	/**
	 * The condition on the templates of the list for the selected section keys: the active templates having a row
	 * of the registry of any of the sections, joined by «or». The values are matched by the raw tuples of the user
	 * and never reach the document service or the file system; a key no tuple of the user falls into (out of the
	 * values, of a foreign format, a section emptied since) is false, and when every key is such the condition
	 * selects nothing. The area of the rights is applied to the list after the condition, as before.
	 *
	 * @param list<mixed> $keys
	 */
	public function buildTemplateCondition(array $keys): ConditionTree
	{
		$keys = array_flip(array_filter($keys, SectionKey::isWellFormed(...)));

		// A group is a document type in one spelling up to the case: the comparison of the database may ignore it.
		$groups = [];
		foreach ($this->getUserTuples() as $tuple)
		{
			$groupId = mb_strtolower(implode(
				self::TUPLE_SEPARATOR,
				[$tuple['MODULE_ID'], $tuple['ENTITY'], $tuple['DOCUMENT_TYPE']],
			));
			$isSelected = isset($keys[$this->classify($tuple)->sectionKey]);

			$groups[$groupId]['tuples'][] = $tuple;
			$groups[$groupId]['isWhole'] = ($groups[$groupId]['isWhole'] ?? true) && $isSelected;
			if ($isSelected)
			{
				$groups[$groupId]['selected'][] = $tuple;
			}
		}

		$sections = Query::filter()->logic(ConditionTree::LOGIC_OR);
		foreach ($groups as $group)
		{
			if (empty($group['selected']))
			{
				continue;
			}

			$isPseudoType = SectionKey::isPseudoType(
				$group['tuples'][0]['MODULE_ID'],
				$group['tuples'][0]['ENTITY'],
				$group['tuples'][0]['DOCUMENT_TYPE'],
			);
			$triggerTypes = ($group['isWhole'] && !$isPseudoType)
				? null
				: array_values(array_unique(array_column($group['selected'], 'TRIGGER_TYPE')))
			;

			foreach (self::spellings($group['tuples']) as [$moduleId, $entity, $documentType])
			{
				$section = Query::filter()
					->where('MODULE_ID', $moduleId)
					->where('ENTITY', $entity)
					->where('DOCUMENT_TYPE', $documentType)
				;
				if ($triggerTypes !== null)
				{
					$section->whereIn('TRIGGER_TYPE', $triggerTypes);
				}

				$sections->where($section);
			}
		}

		if (!$sections->hasConditions())
		{
			return Query::filter()->whereNull('ID');
		}

		// The activity is checked on the template of the list and not by a join inside the subquery: the join
		// makes MySQL drive the semi-join from a full scan of the templates with a temporary table and a filesort.
		return Query::filter()
			->where('ACTIVE', true)
			->whereIn(
				'ID',
				WorkflowTemplateTriggerTable::query()
					->setSelect(['TEMPLATE_ID'])
					->where($sections),
			)
		;
	}

	/**
	 * @return list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}>
	 */
	private function getUserTuples(): array
	{
		return $this->userTuples ??= $this->readUserTuples();
	}

	/**
	 * @return list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}>
	 */
	private function readUserTuples(): array
	{
		$scope = $this->scope ??= TemplateScope::forUser($this->userId);
		if ($scope->isNone())
		{
			return [];
		}

		$record = $this->reader->readCatalog();
		if ($scope->isAll())
		{
			return $record->tuples;
		}

		if ($record->isOverflow)
		{
			return $this->reader->readScopedTuples($scope);
		}

		$areaIds = array_flip($scope->getInlineIds() ?? self::readAreaIds($scope));
		if (!$areaIds)
		{
			return [];
		}

		$tuples = [];
		foreach ($record->tuples as $index => $tuple)
		{
			foreach ($record->templateIds[$index] ?? [] as $templateId)
			{
				if (isset($areaIds[$templateId]))
				{
					$tuples[] = $tuple;

					break;
				}
			}
		}

		return $tuples;
	}

	/** @return list<int> the IDs of the templates of the catalogue in the area */
	private static function readAreaIds(TemplateScope $scope): array
	{
		$ids = [];
		$rows = $scope->templateIdQuery()->exec();
		while ($row = $rows->fetch())
		{
			$ids[] = (int)$row['ID'];
		}

		return $ids;
	}

	private function classify(array $tuple): Point
	{
		$tupleId = implode(self::TUPLE_SEPARATOR, [
			$tuple['MODULE_ID'] ?? '',
			$tuple['ENTITY'] ?? '',
			$tuple['DOCUMENT_TYPE'] ?? '',
			$tuple['TRIGGER_TYPE'] ?? '',
		]);

		return $this->points[$tupleId] ??= $this->classifier->classify($tuple);
	}

	/**
	 * @param list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string}> $tuples
	 * @return list<array{0: string, 1: string, 2: string}> the distinct raw document types of the tuples
	 */
	private static function spellings(array $tuples): array
	{
		$spellings = [];
		foreach ($tuples as $tuple)
		{
			$spelling = [$tuple['MODULE_ID'], $tuple['ENTITY'], $tuple['DOCUMENT_TYPE']];
			$spellings[implode(self::TUPLE_SEPARATOR, $spelling)] = $spelling;
		}

		return array_values($spellings);
	}

	private static function comparePoints(Point $left, Point $right): int
	{
		return self::compareLabels($left->sectionLabel, $right->sectionLabel)
			?: self::compareLabels($left->label, $right->label)
		;
	}

	private static function compareLabels(string $left, string $right): int
	{
		return strcmp(mb_strtolower($left), mb_strtolower($right)) ?: strcmp($left, $right);
	}
}
