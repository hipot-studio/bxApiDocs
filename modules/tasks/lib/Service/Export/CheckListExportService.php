<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Service\Export;

use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\Entity\Query;
use Bitrix\Main\Entity\Query\Join;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Web\Uri;
use Bitrix\Tasks\Internals\Task\CheckListTable;
use Bitrix\Tasks\Internals\Task\CheckListTreeTable;

Loc::loadMessages(__FILE__);

class CheckListExportService
{
	private const BATCH_SIZE = 100;
	private const MAX_VISIBLE_CHARACTERS = 32_767;
	private const MAX_LINE_BREAKS = 253;
	private const MAX_INPUT_ITEMS_PER_TASK = self::MAX_LINE_BREAKS + 2;
	private const MAX_INPUT_CHARACTERS_PER_TASK = self::MAX_VISIBLE_CHARACTERS * 2;
	private const TITLE_BATCH_SIZE = 300;
	private const MAX_BB_CODE_TOKENS = 1_024;
	private const MAX_STORED_TITLE_CHARACTERS_PER_VISIBLE_CHARACTER = 10;
	private const EMOJI_TOKEN_TAIL_LENGTH
		= self::MAX_STORED_TITLE_CHARACTERS_PER_VISIBLE_CHARACTER - 1;
	private const MAX_STORED_INPUT_CHARACTERS_PER_TASK = self::MAX_INPUT_CHARACTERS_PER_TASK
		* self::MAX_STORED_TITLE_CHARACTERS_PER_VISIBLE_CHARACTER;
	private const ROOT_TITLE_OVERFLOW_RESERVE = 5;
	private const INDENT_WIDTH = 4;
	private const BB_CODE_PATTERN = '/\[(\/)?([A-Z][A-Z0-9]*)(?:=([^\]]*))?\]/iu';

	public function build(array $taskIds): array
	{
		$taskIds = $this->normalizeTaskIds($taskIds);
		$result = array_fill_keys($taskIds, []);

		foreach (array_chunk($taskIds, self::BATCH_SIZE) as $taskIdChunk)
		{
			[$itemsByTask, $truncatedTaskIds, $incompleteTitleTaskIds] = $this->loadItems($taskIdChunk);
			$overflowRootNodesByTask = $this->loadOverflowRootNodes(array_keys($truncatedTaskIds));
			$directEdges = $this->loadDirectEdges(array_keys($itemsByTask));

			foreach ($taskIdChunk as $taskId)
			{
				if (isset($truncatedTaskIds[$taskId]))
				{
					$nodes = $overflowRootNodesByTask[$taskId] ?? [];
					$result[$taskId] = $this->renderOverflowRootNodes($nodes);

					continue;
				}

				$nodes = $itemsByTask[$taskId] ?? [];
				if ($nodes === [])
				{
					continue;
				}

				$roots = $this->buildTree($nodes, $directEdges);
				$this->calculateParentStates($roots, $nodes);
				$mustAppendMarker = isset($incompleteTitleTaskIds[$taskId]);
				$lines = $this->renderWithLimits(
					$roots,
					$nodes,
					$mustAppendMarker,
				);
				$result[$taskId] = $mustAppendMarker
					? $this->restoreFirstRootBeforeMarker($lines, $roots, $nodes)
					: $lines;
			}
		}

		return $result;
	}

	private function renderOverflowRootNodes(array $nodes): array
	{
		if ($nodes === [])
		{
			return [$this->createMarker()];
		}

		$lines = $this->renderWithLimits(array_keys($nodes), $nodes, true);
		if (count($lines) !== 1 || ($lines[0]['type'] ?? null) !== 'marker')
		{
			return $lines;
		}

		$firstNode = reset($nodes);

		return $this->forceVisibleMarker([], [[
			'type' => 'root',
			'depth' => 0,
			'text' => $this->protectFormula($firstNode['text']),
		]]);
	}

	private function restoreFirstRootBeforeMarker(array $lines, array $roots, array $nodes): array
	{
		if (count($lines) !== 1 || ($lines[0]['type'] ?? null) !== 'marker')
		{
			return $lines;
		}

		$firstRootId = $roots[0] ?? null;
		$firstNode = $firstRootId === null ? null : ($nodes[$firstRootId] ?? null);
		if ($firstNode === null)
		{
			return $lines;
		}

		return $this->forceVisibleMarker([], [[
			'type' => 'root',
			'depth' => 0,
			'text' => $this->protectFormula($firstNode['text']),
		]]);
	}

	private function normalizeTaskIds(array $taskIds): array
	{
		$result = [];

		foreach ($taskIds as $taskId)
		{
			$taskId = (int)$taskId;
			if ($taskId > 0)
			{
				$result[$taskId] = $taskId;
			}
		}

		return array_values($result);
	}

	private function loadItems(array $taskIds): array
	{
		if ($taskIds === [])
		{
			return [[], [], []];
		}

		$itemStats = $this->loadItemStats($taskIds);
		$allowedTaskIds = [];
		$truncatedTaskIds = [];

		foreach ($taskIds as $taskId)
		{
			$stats = $itemStats[$taskId] ?? null;
			if ($stats === null)
			{
				continue;
			}

			if ($stats['itemCount'] > self::MAX_INPUT_ITEMS_PER_TASK)
			{
				$truncatedTaskIds[$taskId] = true;

				continue;
			}

			$allowedTaskIds[] = $taskId;
		}

		if ($allowedTaskIds === [])
		{
			return [[], $truncatedTaskIds, []];
		}

		$titleLengthsByTask = $this->loadTitleLengths($allowedTaskIds);
		$materializedTaskIds = [];

		foreach ($allowedTaskIds as $taskId)
		{
			if (($titleLengthsByTask[$taskId] ?? 0) > self::MAX_INPUT_CHARACTERS_PER_TASK)
			{
				$truncatedTaskIds[$taskId] = true;

				continue;
			}

			$materializedTaskIds[] = $taskId;
		}

		if ($materializedTaskIds === [])
		{
			return [[], $truncatedTaskIds, []];
		}

		$itemsByTask = [];
		$incompleteTitleTaskIds = [];
		$query = CheckListTable::query()
			->setSelect([
				'ID',
				'TASK_ID',
				'TITLE',
				'SORT_INDEX',
				'IS_COMPLETE',
			])
			->whereIn('TASK_ID', $materializedTaskIds)
		;

		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$taskId = (int)$row['TASK_ID'];
			$id = (int)$row['ID'];
			$title = (string)$row['TITLE'];
			$text = $this->normalizeTitle($title);
			if (
				$this->getVisibleTextLength($text) > self::MAX_VISIBLE_CHARACTERS
				|| preg_match('//u', $title) !== 1
			)
			{
				$incompleteTitleTaskIds[$taskId] = true;
			}
			$itemsByTask[$taskId][$id] = [
				'id' => $id,
				'text' => $text,
				'sortIndex' => (int)$row['SORT_INDEX'],
				'isComplete' => $row['IS_COMPLETE'] === 'Y',
				'children' => [],
			];
		}

		return [$itemsByTask, $truncatedTaskIds, $incompleteTitleTaskIds];
	}

	private function loadOverflowRootNodes(array $taskIds): array
	{
		if ($taskIds === [])
		{
			return [];
		}

		$states = [];
		foreach ($this->loadOverflowRootRows($taskIds) as $taskId => $rootRows)
		{
			$states[$taskId] = [
				'rootRows' => array_values($rootRows),
				'position' => 0,
				'nodes' => [],
				'visibleLength' => $this->getVisibleTextLength($this->createMarker()['text']),
				'lineBreakCount' => 0,
				'isFinished' => false,
			];
		}

		while (true)
		{
			$plans = [];
			$titleLimitsById = [];

			foreach ($states as $taskId => $state)
			{
				if ($state['isFinished'] || !isset($state['rootRows'][$state['position']]))
				{
					continue;
				}

				$rowsToLoad = $this->selectOverflowRootRowsWithinBudget(
					$state['rootRows'],
					$state['position'],
					count($state['nodes']),
					$state['visibleLength'],
					$state['lineBreakCount'],
				);
				$titleLimit = $this->getOverflowRootTitleLimit();

				if ($rowsToLoad === [])
				{
					$availableTitleLength = $this->getAvailableOverflowRootTitleLength(
						count($state['nodes']),
						$state['visibleLength'],
						$state['lineBreakCount'],
					);
					if ($availableTitleLength === null || $availableTitleLength < 0)
					{
						$states[$taskId]['isFinished'] = true;

						continue;
					}

					$rowsToLoad = [$state['rootRows'][$state['position']]];
					$titleLimit = min(
						$this->getOverflowRootTitleLimit() + 1,
						$availableTitleLength + 1,
					);
				}

				$plans[$taskId] = $rowsToLoad;
				foreach ($rowsToLoad as $row)
				{
					$titleLimitsById[(int)$row['ID']] = $titleLimit;
				}
			}

			if ($plans === [])
			{
				break;
			}
			$rootTitles = $this->loadTitlePrefixes($titleLimitsById);

			foreach ($plans as $taskId => $rowsToLoad)
			{
				$state = &$states[$taskId];

				foreach ($rowsToLoad as $row)
				{
					$rootId = (int)$row['ID'];
					$rootTitle = $rootTitles[$rootId] ?? null;
					$state['position']++;

					if ($rootTitle === null)
					{
						continue;
					}

					$candidateState = $this->getOverflowRootCandidateState(
						count($state['nodes']),
						$state['visibleLength'],
						$state['lineBreakCount'],
						$this->getTextLength($rootTitle),
					);
					if ($candidateState === null)
					{
						if ($state['nodes'] === [])
						{
							$this->appendOverflowRootNode($state['nodes'], $row, $rootTitle);
						}

						$state['isFinished'] = true;

						break;
					}

					$this->appendOverflowRootNode($state['nodes'], $row, $rootTitle);
					$state['visibleLength'] = $candidateState['visibleLength'];
					$state['lineBreakCount'] = $candidateState['lineBreakCount'];
				}

				unset($state);
			}
		}

		$titleLimitsById = [];
		foreach ($states as $state)
		{
			if ($state['nodes'] !== [] || !isset($state['rootRows'][0]))
			{
				continue;
			}

			$titleLimitsById[(int)$state['rootRows'][0]['ID']] = $this->getOverflowRootTitleLimit();
		}
		$rootTitles = $this->loadTitlePrefixes($titleLimitsById);

		foreach ($states as &$state)
		{
			if ($state['nodes'] !== [] || !isset($state['rootRows'][0]))
			{
				continue;
			}

			$row = $state['rootRows'][0];
			$rootTitle = $rootTitles[(int)$row['ID']] ?? null;
			if ($rootTitle !== null)
			{
				$this->appendOverflowRootNode($state['nodes'], $row, $rootTitle);
			}
		}
		unset($state);

		return array_filter(
			array_map(
				static fn (array $state): array => $state['nodes'],
				$states,
			),
		);
	}

	private function loadOverflowRootRows(array $taskIds): array
	{
		$rootRowsByTask = [];
		$sqlHelper = CheckListTable::getEntity()->getConnection()->getSqlHelper();

		foreach (array_chunk($taskIds, self::BATCH_SIZE) as $taskIdChunk)
		{
			$unionQuery = null;

			foreach ($taskIdChunk as $taskId)
			{
				$query = new Query(CheckListTable::getEntity());
				$query->setSelect([
					'ID',
					'TASK_ID',
					'SORT_INDEX',
					new ExpressionField('TITLE_LENGTH', $sqlHelper->getLengthFunction('TITLE')),
				]);
				$query->setFilter([
					'=TASK_ID' => $taskId,
					'=PARENT.CHILD_ID' => null,
				]);
				$query->setOrder([
					'SORT_INDEX' => 'ASC',
					'ID' => 'ASC',
				]);
				$query->setLimit(self::MAX_LINE_BREAKS);
				$this->registerRootAntiJoin($query);

				if ($unionQuery === null)
				{
					$unionQuery = $query;

					continue;
				}

				$unionQuery->unionAll($query);
			}

			if ($unionQuery === null)
			{
				continue;
			}

			$rows = $unionQuery->exec();
			while ($row = $rows->fetch())
			{
				$taskId = (int)$row['TASK_ID'];
				$rootRowsByTask[$taskId][(int)$row['ID']] = $row;
			}
		}

		foreach ($rootRowsByTask as &$rootRows)
		{
			uasort(
				$rootRows,
				fn (array $left, array $right): int => [
					(int)$left['SORT_INDEX'],
					(int)$left['ID'],
				] <=> [
					(int)$right['SORT_INDEX'],
					(int)$right['ID'],
				],
			);
		}
		unset($rootRows);

		return $rootRowsByTask;
	}

	private function registerRootAntiJoin(Query $query): void
	{
		$query->registerRuntimeField('', new ReferenceField(
			'PARENT',
			CheckListTreeTable::getEntity(),
			Join::on('this.ID', 'ref.CHILD_ID')->where('ref.LEVEL', 1),
			['join_type' => 'LEFT'],
		));
	}

	private function selectOverflowRootRowsWithinBudget(
		array $rootRows,
		int $startPosition,
		int $selectedRootCount,
		int $visibleLength,
		int $lineBreakCount,
	): array
	{
		$selectedRootRows = [];

		for ($position = $startPosition; isset($rootRows[$position]); $position++)
		{
			$row = $rootRows[$position];
			$candidateState = $this->getOverflowRootCandidateState(
				$selectedRootCount + count($selectedRootRows),
				$visibleLength,
				$lineBreakCount,
				(int)$row['TITLE_LENGTH'],
			);
			if ($candidateState === null)
			{
				break;
			}

			$selectedRootRows[] = $row;
			$visibleLength = $candidateState['visibleLength'];
			$lineBreakCount = $candidateState['lineBreakCount'];
		}

		return $selectedRootRows;
	}

	private function getOverflowRootCandidateState(
		int $selectedRootCount,
		int $visibleLength,
		int $lineBreakCount,
		int $titleLength,
	): ?array
	{
		$availableTitleLength = $this->getAvailableOverflowRootTitleLength(
			$selectedRootCount,
			$visibleLength,
			$lineBreakCount,
		);
		$titleLength = min($titleLength, $this->getOverflowRootTitleLimit());

		if ($availableTitleLength === null || $titleLength > $availableTitleLength)
		{
			return null;
		}

		$candidateLineBreakCount = $this->getOverflowRootLineBreakCount($selectedRootCount + 1);

		return [
			'visibleLength' => $visibleLength
				+ self::ROOT_TITLE_OVERFLOW_RESERVE
				+ $titleLength
				+ ($candidateLineBreakCount - $lineBreakCount),
			'lineBreakCount' => $candidateLineBreakCount,
		];
	}

	private function getAvailableOverflowRootTitleLength(
		int $selectedRootCount,
		int $visibleLength,
		int $lineBreakCount,
	): ?int
	{
		$candidateLineBreakCount = $this->getOverflowRootLineBreakCount($selectedRootCount + 1);
		if ($candidateLineBreakCount > self::MAX_LINE_BREAKS)
		{
			return null;
		}

		return self::MAX_VISIBLE_CHARACTERS
			- $visibleLength
			- self::ROOT_TITLE_OVERFLOW_RESERVE
			- ($candidateLineBreakCount - $lineBreakCount);
	}

	private function appendOverflowRootNode(array &$nodes, array $row, string $rootTitle): void
	{
		$rootId = (int)$row['ID'];

		$nodes[$rootId] = [
			'id' => $rootId,
			'text' => $this->normalizeTitle($this->truncateText(
				$rootTitle,
				$this->getOverflowRootTitleLimit(),
			)),
			'sortIndex' => (int)$row['SORT_INDEX'],
			'isComplete' => false,
			'children' => [],
		];
	}

	private function loadTitlePrefixes(array $titleLimitsById): array
	{
		$rootTitles = [];

		foreach (array_chunk(array_keys($titleLimitsById), self::TITLE_BATCH_SIZE) as $rootIdChunk)
		{
			$sqlHelper = CheckListTable::getEntity()->getConnection()->getSqlHelper();
			$query = new Query(CheckListTable::getEntity());
			$query->setSelect([
				'ID',
				new ExpressionField(
					'TITLE',
					$sqlHelper->getSubstrFunction(
						'TITLE',
						1,
						$this->getStoredTitleReadLengthCaseExpression(
							$rootIdChunk,
							$titleLimitsById,
						),
					),
					['ID'],
				),
			]);
			$query->setFilter(['@ID' => $rootIdChunk]);

			$rows = $query->exec();
			while ($row = $rows->fetch())
			{
				$rootId = (int)$row['ID'];
				$rootTitles[$rootId] = $this->decodeTitlePrefix(
					(string)$row['TITLE'],
					(int)$titleLimitsById[$rootId],
				);
			}
		}

		return $rootTitles;
	}

	private function getStoredTitleReadLengthCaseExpression(
		array $rootIdChunk,
		array $titleLimitsById,
	): string
	{
		$whenExpressions = [];

		foreach ($rootIdChunk as $rootId)
		{
			$whenExpressions[] = sprintf(
				'WHEN %d THEN %d',
				(int)$rootId,
				$this->getStoredTitleReadLength((int)$titleLimitsById[$rootId]),
			);
		}

		return 'CASE %s ' . implode(' ', $whenExpressions) . ' END';
	}

	private function getOverflowRootTitleLimit(): int
	{
		return max(
			0,
			self::MAX_VISIBLE_CHARACTERS
				- $this->getVisibleTextLength($this->createMarker()['text'])
				- self::ROOT_TITLE_OVERFLOW_RESERVE
				- 1,
		);
	}

	private function loadItemStats(array $taskIds): array
	{
		$itemStats = [];

		foreach (array_chunk($taskIds, self::BATCH_SIZE) as $taskIdChunk)
		{
			$unionQuery = null;

			foreach ($taskIdChunk as $taskId)
			{
				$query = new Query(CheckListTable::getEntity());
				$query->setSelect(['TASK_ID']);
				$query->setFilter(['=TASK_ID' => $taskId]);
				$query->setLimit(self::MAX_INPUT_ITEMS_PER_TASK + 1);

				if ($unionQuery === null)
				{
					$unionQuery = $query;

					continue;
				}

				$unionQuery->unionAll($query);
			}

			if ($unionQuery === null)
			{
				continue;
			}

			$rows = $unionQuery->exec();
			while ($row = $rows->fetch())
			{
				$taskId = (int)$row['TASK_ID'];
				$itemStats[$taskId]['itemCount'] = ($itemStats[$taskId]['itemCount'] ?? 0) + 1;
			}
		}

		return $itemStats;
	}

	private function loadTitleLengths(array $taskIds): array
	{
		$titleLengthsByTask = [];
		$sqlHelper = CheckListTable::getEntity()->getConnection()->getSqlHelper();
		$query = new Query(CheckListTable::getEntity());
		$query->setSelect([
			'TASK_ID',
			new ExpressionField('TITLE_LENGTH', sprintf('SUM(%s)', $sqlHelper->getLengthFunction('TITLE'))),
		]);
		$query->setFilter(['@TASK_ID' => $taskIds]);
		$query->setGroup(['TASK_ID']);

		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$titleLengthsByTask[(int)$row['TASK_ID']] = (int)$row['TITLE_LENGTH'];
		}

		$taskIdsWithVisibleTitleLengths = [];

		foreach ($titleLengthsByTask as $taskId => $titleLength)
		{
			if ($titleLength > self::MAX_STORED_INPUT_CHARACTERS_PER_TASK)
			{
				$titleLengthsByTask[$taskId] = self::MAX_INPUT_CHARACTERS_PER_TASK + 1;

				continue;
			}

			if ($titleLength > self::MAX_INPUT_CHARACTERS_PER_TASK)
			{
				$taskIdsWithVisibleTitleLengths[] = $taskId;
			}
		}
		$visibleTitleLengthsByTask = $this->loadVisibleTitleLengths($taskIdsWithVisibleTitleLengths);

		foreach ($visibleTitleLengthsByTask as $taskId => $titleLength)
		{
			$titleLengthsByTask[$taskId] = $titleLength;
		}

		return $titleLengthsByTask;
	}

	private function loadVisibleTitleLengths(array $taskIds): array
	{
		if ($taskIds === [])
		{
			return [];
		}

		$titleLengthsByTask = array_fill_keys($taskIds, 0);
		$titleLengthLimit = self::MAX_INPUT_CHARACTERS_PER_TASK + 1;

		foreach (array_chunk($taskIds, self::BATCH_SIZE) as $taskIdChunk)
		{
			$sqlHelper = CheckListTable::getEntity()->getConnection()->getSqlHelper();
			$query = new Query(CheckListTable::getEntity());
			$query->setSelect([
				'TASK_ID',
				new ExpressionField(
					'TITLE',
					$sqlHelper->getSubstrFunction(
						'TITLE',
						1,
						$this->getStoredTitleReadLength($titleLengthLimit),
					),
				),
			]);
			$query->setFilter(['@TASK_ID' => $taskIdChunk]);

			$rows = $query->exec();
			while ($row = $rows->fetch())
			{
				$taskId = (int)$row['TASK_ID'];
				if ($titleLengthsByTask[$taskId] > self::MAX_INPUT_CHARACTERS_PER_TASK)
				{
					continue;
				}

				$titleLengthsByTask[$taskId] += mb_strlen($this->decodeTitlePrefix(
					(string)$row['TITLE'],
					$titleLengthLimit,
				));
			}
		}

		return $titleLengthsByTask;
	}

	private function getStoredTitlePrefixLength(int $visibleTitleLimit): int
	{
		return $visibleTitleLimit * self::MAX_STORED_TITLE_CHARACTERS_PER_VISIBLE_CHARACTER;
	}

	private function getStoredTitleReadLength(int $visibleTitleLimit): int
	{
		return $this->getStoredTitlePrefixLength($visibleTitleLimit) + self::EMOJI_TOKEN_TAIL_LENGTH;
	}

	private function decodeTitlePrefix(
		string $storedTitle,
		int $visibleTitleLimit,
	): string
	{
		$storedTitleLimit = $this->getStoredTitlePrefixLength($visibleTitleLimit);
		if (mb_strlen($storedTitle) > $storedTitleLimit)
		{
			$storedPrefix = mb_substr($storedTitle, 0, $storedTitleLimit);
			if (preg_match('/(:[a-f0-9]{0,8})$/i', $storedPrefix, $matches) === 1)
			{
				$tokenStart = $storedTitleLimit - mb_strlen($matches[1]);
				$token = mb_substr(
					$storedTitle,
					$tokenStart,
					self::MAX_STORED_TITLE_CHARACTERS_PER_VISIBLE_CHARACTER,
				);
				if (preg_match('/^:[a-f0-9]{8}:$/i', $token) === 1)
				{
					$storedPrefix = mb_substr(
						$storedTitle,
						0,
						$tokenStart + self::MAX_STORED_TITLE_CHARACTERS_PER_VISIBLE_CHARACTER,
					);
				}
			}

			$storedTitle = $storedPrefix;
		}

		return mb_substr((string)Emoji::decode($storedTitle), 0, $visibleTitleLimit);
	}

	private function loadDirectEdges(array $taskIds): array
	{
		if ($taskIds === [])
		{
			return [];
		}

		$parentIdsByChild = [];
		$query = CheckListTable::query()
			->setSelect([
				'PARENT_ID' => 'TREE_BY_CHILD.PARENT_ID',
				'CHILD_ID' => 'TREE_BY_CHILD.CHILD_ID',
			])
			->whereIn('TASK_ID', $taskIds)
			->where('TREE_BY_CHILD.LEVEL', 1)
		;

		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$parentIdsByChild[(int)$row['CHILD_ID']][] = (int)$row['PARENT_ID'];
		}

		return $parentIdsByChild;
	}

	private function buildTree(array &$nodes, array $directEdges): array
	{
		$parentByChild = [];

		foreach (array_keys($nodes) as $childId)
		{
			foreach ($directEdges[$childId] ?? [] as $parentId)
			{
				if ($parentId === $childId || !isset($nodes[$parentId]))
				{
					continue;
				}

				$nodes[$parentId]['children'][] = $childId;
				$parentByChild[$childId] = $parentId;

				break;
			}
		}

		foreach ($nodes as &$node)
		{
			usort(
				$node['children'],
				fn (int $leftId, int $rightId): int => $this->compareNodes(
					$nodes[$leftId],
					$nodes[$rightId],
				),
			);
		}
		unset($node);

		$roots = array_values(array_filter(
			array_keys($nodes),
			static fn (int $id): bool => !isset($parentByChild[$id]),
		));
		usort(
			$roots,
			fn (int $leftId, int $rightId): int => $this->compareNodes(
				$nodes[$leftId],
				$nodes[$rightId],
			),
		);

		return $roots;
	}

	private function compareNodes(array $left, array $right): int
	{
		return [$left['sortIndex'], $left['id']] <=> [$right['sortIndex'], $right['id']];
	}

	private function calculateParentStates(array $roots, array &$nodes): void
	{
		$calculated = [];
		$visiting = [];

		foreach ($roots as $rootId)
		{
			$stack = [[$rootId, false]];

			while ($stack !== [])
			{
				[$nodeId, $childrenProcessed] = array_pop($stack);
				if (isset($calculated[$nodeId]))
				{
					continue;
				}

				if ($childrenProcessed)
				{
					$children = $nodes[$nodeId]['children'];
					if ($children !== [])
					{
						$childrenCount = count($children);
						$completedChildren = 0;

						foreach ($children as $childId)
						{
							if ($nodes[$childId]['isComplete'])
							{
								$completedChildren++;
							}
						}

						$nodes[$nodeId]['isComplete'] = $completedChildren === $childrenCount;
					}

					unset($visiting[$nodeId]);
					$calculated[$nodeId] = true;

					continue;
				}

				if (isset($visiting[$nodeId]))
				{
					$calculated[$nodeId] = true;

					continue;
				}

				$visiting[$nodeId] = true;
				$stack[] = [$nodeId, true];

				foreach (array_reverse($nodes[$nodeId]['children']) as $childId)
				{
					if (!isset($calculated[$childId]) && !isset($visiting[$childId]))
					{
						$stack[] = [$childId, false];
					}
				}
			}
		}
	}

	private function renderWithLimits(
		array $roots,
		array $nodes,
		bool $mustAppendMarker = false,
	): array
	{
		$allLines = [];
		$visited = [];
		$stack = [];

		foreach (array_reverse($roots) as $rootId)
		{
			$stack[] = [$rootId, 0, true];
		}

		while ($stack !== [])
		{
			[$nodeId, $depth, $isRoot] = array_pop($stack);
			if (isset($visited[$nodeId]))
			{
				continue;
			}

			$visited[$nodeId] = true;
			$node = $nodes[$nodeId];
			$text = $isRoot
				? $this->protectFormula($node['text'])
				: '- ' . ($node['isComplete'] ? '[x] ' : '[ ] ') . $node['text'];

			$allLines[] = [
				'type' => $isRoot ? 'root' : 'item',
				'depth' => $depth,
				'text' => $text,
			];

			foreach (array_reverse($node['children']) as $childId)
			{
				$stack[] = [$childId, $depth + 1, false];
			}
		}

		if ($allLines === [])
		{
			return [];
		}

		$maxDepth = max(array_column($allLines, 'depth'));
		if ($mustAppendMarker && $maxDepth === 0)
		{
			return $this->renderFirstLevelWithMarker($this->addSeparators($allLines));
		}

		$acceptedLines = [];

		for ($depth = 0; $depth <= $maxDepth; $depth++)
		{
			$candidate = $this->addSeparators(array_values(array_filter(
				$allLines,
				static fn (array $line): bool => $line['depth'] <= $depth,
			)));
			$hasRemainingDepths = $mustAppendMarker || $depth < $maxDepth;

			if ($this->fits($candidate, $hasRemainingDepths))
			{
				$acceptedLines = $candidate;

				continue;
			}

			if ($depth === 0)
			{
				return $this->renderFirstLevelWithMarker($candidate);
			}

			return $this->forceVisibleMarker($acceptedLines, $candidate);
		}

		return $mustAppendMarker
			? $this->forceVisibleMarker($acceptedLines, $this->addSeparators($allLines))
			: $acceptedLines;
	}

	private function addSeparators(array $lines): array
	{
		$result = [];
		$lineCount = count($lines);

		for ($index = 0; $index < $lineCount; $index++)
		{
			$line = $lines[$index];
			if ($line['type'] === 'root' && $result !== []
				&& $result[array_key_last($result)]['type'] !== 'separator')
			{
				$result[] = $this->createSeparator();
			}

			$result[] = $line;
		}

		return $result;
	}

	private function renderFirstLevelWithMarker(array $lines): array
	{
		$acceptedLines = [];
		$acceptedVisibleLength = 0;
		$markerReservedLength = $this->getVisibleTextLength($this->createMarker()['text']) + 1;

		foreach ($lines as $line)
		{
			$lineBreakLength = $acceptedLines === [] ? 0 : 1;
			$candidateVisibleLength = $acceptedVisibleLength
				+ $lineBreakLength
				+ $this->getVisibleTextLength($line['text'])
				+ $this->getIndentWidth((int)$line['depth']);
			$candidateLineBreakCount = count($acceptedLines);

			if (
				$candidateVisibleLength + $markerReservedLength <= self::MAX_VISIBLE_CHARACTERS
				&& $candidateLineBreakCount + 1 <= self::MAX_LINE_BREAKS
			)
			{
				$acceptedLines[] = $line;
				$acceptedVisibleLength = $candidateVisibleLength;

				continue;
			}

			return $this->forceVisibleMarker($acceptedLines, [$line]);
		}

		return $this->forceVisibleMarker($acceptedLines, $lines);
	}

	private function fits(array $lines, bool $reserveMarker): bool
	{
		if ($reserveMarker)
		{
			$lines[] = $this->createMarker();
		}

		return $this->getVisibleLength($lines) <= self::MAX_VISIBLE_CHARACTERS
			&& $this->getLineBreakCount($lines) <= self::MAX_LINE_BREAKS;
	}

	private function forceVisibleMarker(array $acceptedLines, array $candidate): array
	{
		$marker = $this->createMarker();
		if ($acceptedLines !== [])
		{
			$acceptedLines[] = $marker;

			return $acceptedLines;
		}

		$firstLine = $candidate[0] ?? null;
		if ($firstLine === null)
		{
			return [$marker];
		}

		$availableTextLength = self::MAX_VISIBLE_CHARACTERS
			- $this->getVisibleTextLength($marker['text'])
			- 1
			- $this->getIndentWidth((int)$firstLine['depth']);
		$firstLine['text'] = $this->truncateHtml($firstLine['text'], max(0, $availableTextLength));

		return [$firstLine, $marker];
	}

	private function createMarker(): array
	{
		return [
			'type' => 'marker',
			'depth' => 0,
			'text' => '> ' . (string)Loc::getMessage('TASKS_CHECK_LIST_EXPORT_MARKER'),
		];
	}

	private function createSeparator(): array
	{
		return [
			'type' => 'separator',
			'depth' => 0,
			'text' => '',
		];
	}

	private function getOverflowRootLineBreakCount(int $rootCount): int
	{
		return $rootCount > 0 ? ($rootCount * 2) - 1 : 0;
	}

	private function getIndentWidth(int $depth): int
	{
		return max(0, $depth - 1) * self::INDENT_WIDTH;
	}

	private function getVisibleLength(array $lines): int
	{
		$length = $this->getLineBreakCount($lines);

		foreach ($lines as $line)
		{
			$length += $this->getVisibleTextLength($line['text']);
			$length += $this->getIndentWidth((int)$line['depth']);
		}

		return $length;
	}

	private function getLineBreakCount(array $lines): int
	{
		return max(0, count($lines) - 1);
	}

	private function normalizeTitle(string $title): string
	{
		$title = strip_tags($this->decodeHtmlEntities($title));
		$title = strip_tags($this->decodeHtmlEntities($title));

		$title = $this->normalizeBbCodeMarkup($title);
		$title = preg_replace('/\s+/u', ' ', $title) ?? $title;

		return trim($title);
	}

	private function normalizeBbCodeMarkup(string $text): string
	{
		$frames = [[
			'name' => '',
			'attribute' => '',
			'content' => '',
			'hasIncorrectNesting' => false,
		]];
		$offset = 0;
		$searchOffset = 0;
		$tokenCount = 0;

		while (true)
		{
			$matchResult = preg_match(
				self::BB_CODE_PATTERN,
				$text,
				$matches,
				PREG_OFFSET_CAPTURE,
				$searchOffset,
			);
			if ($matchResult === false)
			{
				return $this->escapeHtml($text);
			}
			if ($matchResult === 0)
			{
				break;
			}

			$tokenCount++;
			if ($tokenCount > self::MAX_BB_CODE_TOKENS)
			{
				return $this->escapeHtml(
					preg_replace(self::BB_CODE_PATTERN, '', $text) ?? $text,
				);
			}

			[$token, $tokenOffset] = $matches[0];
			$frameKey = array_key_last($frames);
			$frames[$frameKey]['content'] .= $this->escapeHtml(
				substr($text, $offset, $tokenOffset - $offset),
			);
			$isClosing = ($matches[1][1] ?? -1) !== -1;
			$name = strtoupper($matches[2][0]);
			$attributeMatch = $matches[3] ?? ['', -1];
			$attribute = $attributeMatch[1] === -1 ? '' : $attributeMatch[0];

			if ($isClosing)
			{
				if (count($frames) > 1 && $frames[$frameKey]['name'] === $name)
				{
					$frame = array_pop($frames);
					$frames[array_key_last($frames)]['content'] .= $this->renderBbCodeFrame($frame);
				}
				else
				{
					$this->markIncorrectlyNestedFrames($frames, $name);
				}
			}
			elseif ($this->isSupportedBbCode($name))
			{
				$frames[] = [
					'name' => $name,
					'attribute' => $attribute,
					'content' => '',
					'hasIncorrectNesting' => false,
				];
			}

			$offset = $tokenOffset + strlen($token);
			$searchOffset = $offset;
		}

		$frames[array_key_last($frames)]['content'] .= $this->escapeHtml(substr($text, $offset));
		while (count($frames) > 1)
		{
			$frame = array_pop($frames);
			$frames[array_key_last($frames)]['content'] .= $frame['content'];
		}

		return $frames[0]['content'];
	}

	private function isSupportedBbCode(string $name): bool
	{
		return in_array($name, ['B', 'I', 'S', 'STRIKE', 'U', 'URL', 'IMG'], true);
	}

	private function markIncorrectlyNestedFrames(array &$frames, string $name): void
	{
		for ($index = count($frames) - 2; $index > 0; $index--)
		{
			if ($frames[$index]['name'] !== $name)
			{
				continue;
			}

			for ($incorrectIndex = $index; $incorrectIndex < count($frames); $incorrectIndex++)
			{
				$frames[$incorrectIndex]['hasIncorrectNesting'] = true;
			}

			return;
		}
	}

	private function renderBbCodeFrame(array $frame): string
	{
		$content = $frame['content'];

		return match ($frame['name']) {
			'B' => '<strong>' . $content . '</strong>',
			'I' => '<em>' . $content . '</em>',
			'S', 'STRIKE' => '<s>' . $content . '</s>',
			'U' => '<u>' . $content . '</u>',
			'URL' => $this->normalizeUrlMarkup($frame['attribute'], $content),
			'IMG' => $frame['hasIncorrectNesting'] ? $content : '',
			default => $content,
		};
	}

	private function normalizeUrlMarkup(string $urlAttribute, string $label): string
	{
		$urlAttribute = $this->normalizeTextFragment($urlAttribute);
		$label = strip_tags($label, '<strong><em><s><u>');
		$visibleLabel = $this->normalizeTextFragment(htmlspecialchars_decode(strip_tags($label), ENT_QUOTES));
		$url = $urlAttribute !== '' ? $urlAttribute : $visibleLabel;

		if ($visibleLabel === '' || $visibleLabel === $url)
		{
			return $this->isAllowedUrl($url)
				? $this->renderUrlLink($url, $this->escapeHtml($url))
				: $this->escapeHtml($url);
		}

		if (!$this->isAllowedUrl($url))
		{
			return $label . ' (' . $this->escapeHtml($url) . ')';
		}

		return $this->renderUrlLink($url, $label) . ' (' . $this->escapeHtml($url) . ')';
	}

	private function isAllowedUrl(string $url): bool
	{
		if ($url === '' || preg_match('/[\s"\'{}<>]/u', $url) === 1)
		{
			return false;
		}

		$uri = new Uri($url);
		$scheme = strtolower($uri->getScheme());
		$host = trim(strtolower((string)parse_url($url, PHP_URL_HOST)), '[]');
		$isIpAddress = filter_var($host, FILTER_VALIDATE_IP) !== false;
		$isDomainName = preg_match(
			'/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)'
			. '(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/iD',
			$host,
		) === 1;

		return ($scheme === 'http' || $scheme === 'https')
			&& ($isIpAddress || $isDomainName);
	}

	private function renderUrlLink(string $url, string $labelHtml): string
	{
		return '<a href="' . $this->escapeHtml($url) . '">' . $labelHtml . '</a>';
	}

	private function protectFormula(string $html): string
	{
		$text = ltrim($this->getVisibleText($html));

		return preg_match('/^[=+\-@]/u', $text) === 1 ? '&#39;' . $html : $html;
	}

	private function truncateHtml(string $html, int $length): string
	{
		$visibleText = $this->getVisibleText($html);
		if ($this->getVisibleTextLength($html) <= $length)
		{
			return $html;
		}

		return $this->escapeHtml($this->truncateText($visibleText, $length));
	}

	private function truncateText(string $text, int $length): string
	{
		$textLength = mb_strlen($text);
		if ($textLength === 0 && $text !== '')
		{
			return substr($text, 0, $length);
		}

		$left = 0;
		$right = min($textLength, $length);
		while ($left < $right)
		{
			$middle = (int)ceil(($left + $right) / 2);
			if ($this->getTextLength(mb_substr($text, 0, $middle)) <= $length)
			{
				$left = $middle;
			}
			else
			{
				$right = $middle - 1;
			}
		}

		return mb_substr($text, 0, $left);
	}

	private function getVisibleText(string $html): string
	{
		$text = strip_tags($html);
		if (!str_contains($text, '&'))
		{
			return $text;
		}

		$decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return $decoded === '' && $text !== '' ? $text : $decoded;
	}

	private function getVisibleTextLength(string $html): int
	{
		return $this->getTextLength($this->getVisibleText($html));
	}

	private function getTextLength(string $text): int
	{
		$length = mb_strlen($text);
		if ($length === 0 && $text !== '')
		{
			return strlen($text);
		}

		$astralCharacterCount = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $text);

		return $length + ($astralCharacterCount === false ? 0 : $astralCharacterCount);
	}

	private function escapeHtml(string $text): string
	{
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
	}

	private function normalizeTextFragment(string $text): string
	{
		$text = strip_tags($this->decodeHtmlEntities($text));
		$text = preg_replace('/\s+/u', ' ', $text) ?? $text;

		return trim($text);
	}

	private function decodeHtmlEntities(string $text): string
	{
		for ($iteration = 0; $iteration < 3; $iteration++)
		{
			$decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			if ($decoded === $text)
			{
				break;
			}

			$text = $decoded;
		}

		return $text;
	}
}
