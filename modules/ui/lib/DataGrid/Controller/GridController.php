<?php

namespace Bitrix\UI\DataGrid\Controller;

use Bitrix\Main;
use Bitrix\UI\DataGrid\CellActionDataSource;
use Bitrix\UI\DataGrid\CompactFormat;
use Bitrix\UI\DataGrid\CreatableDataSource;
use Bitrix\UI\DataGrid\DataSource;
use Bitrix\UI\DataGrid\Draft;
use Bitrix\UI\DataGrid\EditableDataSource;
use Bitrix\UI\DataGrid\ErrorCode;
use Bitrix\UI\DataGrid\FieldLookup;
use Bitrix\UI\DataGrid\GroupAction;
use Bitrix\UI\DataGrid\GroupActionBatch;
use Bitrix\UI\DataGrid\GroupActionDataSource;
use Bitrix\UI\DataGrid\GroupMove;
use Bitrix\UI\DataGrid\GroupedDataSource;
use Bitrix\UI\DataGrid\GroupSelection;
use Bitrix\UI\DataGrid\InvalidValueException;
use Bitrix\UI\DataGrid\MovableDataSource;
use Bitrix\UI\DataGrid\MovableGroupsDataSource;
use Bitrix\UI\DataGrid\Query;
use Bitrix\UI\DataGrid\QueryAwareDataSource;
use Bitrix\UI\DataGrid\Row;
use Bitrix\UI\DataGrid\RowDataSource;
use Bitrix\UI\DataGrid\RowId;
use Bitrix\UI\DataGrid\RowMove;
use Bitrix\UI\DataGrid\SchemaLookupDataSource;
use Bitrix\UI\DataGrid\ValueNormalizer;

/**
 * Endpoint of a data grid: the schema of its columns, pages of typed rows, a single row,
 * changes of a single cell and steps of the actions on the selected rows. A module grid extends
 * it with its data source and its own access check.
 */
abstract class GridController extends Main\Engine\Controller
{
	abstract protected function getDataSource(): DataSource;

	public function configureActions(): array
	{
		$postOnly = [
			'+prefilters' => [
				new Main\Engine\ActionFilter\HttpMethod([Main\Engine\ActionFilter\HttpMethod::METHOD_POST]),
			],
		];

		// Reading writes nothing to the session: a client loads several pages at once, and a locked session
		// would serve them one after another.
		$readOnly = [
			'+prefilters' => [
				new Main\Engine\ActionFilter\CloseSession(),
			],
		];

		return [
			'schema' => $readOnly,
			'list' => $readOnly,
			'groups' => $readOnly,
			'row' => $readOnly,
			'update' => $postOnly,
			'create' => $postOnly,
			'cellAction' => $postOnly,
			'groupAction' => $postOnly,
			'move' => $postOnly,
			'moveGroup' => $postOnly,
		];
	}

	public function schemaAction(): array
	{
		return $this->getDataSource()->getSchema()->toArray();
	}

	/**
	 * @param array $query the page, its size, the sort and the columns the client shows
	 * @param array $params parameters of the page the grid is on
	 * @param int $format 2 for the rows of {@see CompactFormat}: a client that knows the schema expands them
	 */
	public function listAction(array $query = [], array $params = [], int $format = 1): ?array
	{
		$dataSource = $this->getDataSource();
		$fields = $this->getFields($dataSource);

		try
		{
			$gridQuery = Query::fromArray($query, $fields, $params);
		}
		catch (Main\ArgumentException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage(), ErrorCode::INVALID_QUERY));

			return null;
		}

		$page = $dataSource->fetch($gridQuery)->toArray();
		$page['rows'] = array_map(static fn(array $row) => self::limitValues($row, $gridQuery), $page['rows']);

		return $this->formatRows($page, $format, $fields);
	}

	/**
	 * A page of the groups of the rows of a query by its grouping, for a source that groups its rows.
	 *
	 * @param array $query the grouping, the page of the groups and its size, the sort and the columns of the list
	 * @param array $params parameters of the page the grid is on
	 */
	public function groupsAction(array $query = [], array $params = []): ?array
	{
		$dataSource = $this->getDataSource();
		if (!$dataSource instanceof GroupedDataSource)
		{
			$this->addError(new Main\Error(
				ValueNormalizer::message('UI_DATA_GRID_ACTION_NOT_SUPPORTED'),
				ErrorCode::ACTION_NOT_SUPPORTED,
			));

			return null;
		}

		try
		{
			$groupsQuery = Query::forGroups($query, $this->getFields($dataSource), $params);
		}
		catch (Main\ArgumentException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage(), ErrorCode::INVALID_QUERY));

			return null;
		}

		return $dataSource->fetchGroups($groupsQuery)->toArray();
	}

	/**
	 * @param array $columns the columns of the last list, the row comes with them only
	 */
	public function rowAction(string $id, array $columns = [], array $params = [], int $format = 1): ?array
	{
		$dataSource = $this->getDataSource();
		$rowQuery = $this->useQuery($dataSource, $columns, $params);
		if (!$dataSource instanceof RowDataSource)
		{
			$this->addError(new Main\Error(
				ValueNormalizer::message('UI_DATA_GRID_ACTION_NOT_SUPPORTED'),
				ErrorCode::ACTION_NOT_SUPPORTED,
			));

			return null;
		}

		$row = $dataSource->fetchRow(RowId::normalize($id));
		if ($row === null)
		{
			$this->addError(new Main\Error(ValueNormalizer::message('UI_DATA_GRID_ROW_NOT_FOUND'), ErrorCode::NOT_FOUND));

			return null;
		}

		return $this->formatRow(self::limitValues($row->toArray(), $rowQuery), $format, $dataSource);
	}

	/**
	 * @param mixed $value the new value of the cell in the form its type accepts
	 * @param array $columns the columns of the last list, the changed row comes with them only
	 */
	public function updateAction(
		string $id,
		string $fieldId,
		$value = null,
		array $columns = [],
		array $params = [],
		int $format = 1,
	): ?array
	{
		$dataSource = $this->getDataSource();
		$rowQuery = $this->useQuery($dataSource, $columns, $params);
		$field = $this->getFields($dataSource)->getField($fieldId);
		if (!$dataSource instanceof EditableDataSource || $field === null || !$field->editable)
		{
			$this->addError(new Main\Error(
				ValueNormalizer::message('UI_DATA_GRID_FIELD_NOT_EDITABLE'),
				ErrorCode::FIELD_NOT_EDITABLE,
				['fieldId' => $fieldId],
			));

			return null;
		}

		try
		{
			$normalizedValue = (new ValueNormalizer())->normalize($field, $value);
		}
		catch (InvalidValueException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage(), ErrorCode::INVALID_VALUE, ['fieldId' => $fieldId]));

			return null;
		}

		$result = $dataSource->update(RowId::normalize($id), $field, $normalizedValue);
		if (!$result->isSuccess() || $result->getRow() === null)
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->formatRow(self::limitValues($result->getRow()->toArray(), $rowQuery), $format, $dataSource);
	}

	/**
	 * Creates a row the user started in the grid, for a source that creates rows.
	 *
	 * @param array $values the values of the fields by their ids, in the forms their types accept
	 * @param array|null $group the group it is added to: the groupable column and the key of the group
	 * @param string|int|null $parentId the row it is a child of in the tree
	 * @param array $columns the columns of the last list, the row comes with them only
	 */
	public function createAction(
		array $values = [],
		?array $group = null,
		$parentId = null,
		array $columns = [],
		array $params = [],
		int $format = 1,
	): ?array
	{
		$dataSource = $this->getDataSource();
		$rowQuery = $this->useQuery($dataSource, $columns, $params);
		if (!$dataSource instanceof CreatableDataSource)
		{
			$this->addError(new Main\Error(
				ValueNormalizer::message('UI_DATA_GRID_ACTION_NOT_SUPPORTED'),
				ErrorCode::ACTION_NOT_SUPPORTED,
			));

			return null;
		}

		$parentId = is_string($parentId) || is_int($parentId) ? $parentId : null;
		$draft = $this->buildDraft($dataSource, $values, $group, $parentId);
		if ($draft === null)
		{
			return null;
		}

		$result = $dataSource->create($draft);
		if (!$result->isSuccess() || $result->getRow() === null)
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$answer = $this->formatRow(self::limitValues($result->getRow()->toArray(), $rowQuery), $format, $dataSource);

		return $answer + $result->getPlacement();
	}

	/**
	 * The draft out of client input: the values of the fields it knows, checked by their types, and a group of a
	 * groupable field only. Null, with the error added, for a value its field does not take.
	 */
	private function buildDraft(DataSource $dataSource, array $values, ?array $group, string|int|null $parentId): ?Draft
	{
		$fields = $this->getFields($dataSource);
		$normalizer = new ValueNormalizer();
		$normalized = [];
		foreach ($values as $fieldId => $value)
		{
			$field = $fields->getField((string)$fieldId);
			if ($field === null)
			{
				continue;
			}

			try
			{
				$normalized[$field->id] = $normalizer->normalize($field, $value);
			}
			catch (InvalidValueException $exception)
			{
				$this->addError(
					new Main\Error($exception->getMessage(), ErrorCode::INVALID_VALUE, ['fieldId' => $field->id]),
				);

				return null;
			}
		}

		$groupField = is_array($group) ? $fields->getField((string)($group['columnId'] ?? '')) : null;
		$groupKey = $group['key'] ?? null;
		$hasGroup = $groupField !== null && $groupField->groupable && (is_string($groupKey) || is_int($groupKey));

		return new Draft(
			$normalized,
			$hasGroup ? $groupField->id : null,
			$hasGroup ? (string)$groupKey : null,
			$parentId === null || $parentId === '' ? null : RowId::normalize($parentId),
		);
	}

	/**
	 * @param mixed $active the state the toggle should reach (Y/N or true/false), none to just run the action
	 */
	public function cellActionAction(
		string $id,
		string $columnId,
		string $actionId,
		$active = null,
		array $columns = [],
		array $params = [],
		int $format = 1,
	): ?array
	{
		$dataSource = $this->getDataSource();
		$rowQuery = $this->useQuery($dataSource, $columns, $params);
		if (!$dataSource instanceof CellActionDataSource || $this->getFields($dataSource)->getField($columnId) === null)
		{
			$this->addError(new Main\Error(
				ValueNormalizer::message('UI_DATA_GRID_ACTION_NOT_SUPPORTED'),
				ErrorCode::ACTION_NOT_SUPPORTED,
				['columnId' => $columnId, 'actionId' => $actionId],
			));

			return null;
		}

		$result = $dataSource->runCellAction(
			RowId::normalize($id),
			$columnId,
			$actionId,
			ValueNormalizer::parseFlag($active),
		);
		if (!$result->isSuccess() || $result->getRow() === null)
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->formatRow(self::limitValues($result->getRow()->toArray(), $rowQuery), $format, $dataSource);
	}

	/**
	 * Moves a row the user dragged, alone or with the block of the selected rows, to another place of the list,
	 * for a source that keeps the order of its rows. The answer has the rows the move changed.
	 *
	 * @param string|int|null $targetId the row the moved one goes next to, none for the start of its group or parent
	 * @param string|null $position before or after the target, after by default
	 * @param array|null $group the group it goes to: the groupable column and the key of the group
	 * @param string|int|null $parentId the row it goes under in the tree, none for the top of the tree
	 * @param mixed $tree Y for the rows of a tree: the parent is taken in a tree only
	 * @param array $ids the block of the selected rows moved with the row, in the order of the list
	 * @param array $columns the columns of the last list, the changed rows come with them only
	 */
	public function moveAction(
		string $id,
		$targetId = null,
		$position = null,
		?array $group = null,
		$parentId = null,
		$tree = null,
		array $ids = [],
		array $columns = [],
		array $params = [],
		int $format = 1,
	): ?array
	{
		$dataSource = $this->getDataSource();
		$rowQuery = $this->useQuery($dataSource, $columns, $params);
		if (!$dataSource instanceof MovableDataSource)
		{
			$this->addError(new Main\Error(
				ValueNormalizer::message('UI_DATA_GRID_ACTION_NOT_SUPPORTED'),
				ErrorCode::ACTION_NOT_SUPPORTED,
			));

			return null;
		}

		$fields = $this->getFields($dataSource);

		try
		{
			$move = RowMove::fromArray(
				[
					'id' => $id,
					'targetId' => $targetId,
					'position' => $position,
					'group' => $group,
					'parentId' => $parentId,
					'tree' => $tree,
					'ids' => $ids,
				],
				$fields,
			);
		}
		catch (Main\ArgumentException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage(), ErrorCode::INVALID_QUERY));

			return null;
		}

		$result = $dataSource->move($move);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$rows = array_map(
			static fn(Row $row) => self::limitValues($row->toArray(), $rowQuery),
			$result->getRows(),
		);

		return $this->formatRows(['rows' => $rows], $format, $fields);
	}

	/**
	 * Moves a group the user dragged to another place among the groups of a field, for a source that keeps
	 * the order of its groups.
	 *
	 * @param mixed $key the key of the moved group, '' for the rows without a value
	 * @param mixed $targetKey the key of the group the moved one goes next to, none for the first place
	 * @param string|null $position before or after the target, after by default
	 * @param array $params parameters of the page the grid is on
	 */
	public function moveGroupAction(
		string $columnId,
		$key = null,
		$targetKey = null,
		$position = null,
		array $params = [],
	): ?array
	{
		$dataSource = $this->getDataSource();
		$this->useQuery($dataSource, [], $params);
		if (!$dataSource instanceof MovableGroupsDataSource)
		{
			$this->addError(new Main\Error(
				ValueNormalizer::message('UI_DATA_GRID_ACTION_NOT_SUPPORTED'),
				ErrorCode::ACTION_NOT_SUPPORTED,
			));

			return null;
		}

		$data = ['columnId' => $columnId, 'key' => $key, 'position' => $position];
		if ($targetKey !== null)
		{
			$data['targetKey'] = $targetKey;
		}

		try
		{
			$move = GroupMove::fromArray($data, $this->getFields($dataSource));
		}
		catch (Main\ArgumentException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage(), ErrorCode::INVALID_QUERY));

			return null;
		}

		$result = $dataSource->moveGroup($move);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * A step of a group action of the schema. The client calls it again with the cursor
	 * of the step until the step is finished.
	 *
	 * @param array $selection `ids` of the checked rows, or `all` set to Y for all the rows of the current filter
	 * @param mixed $value the value of the control of the action
	 * @param mixed $cursor the cursor of the previous step, none for the first one
	 * @param array $columns the columns of the last list, the changed rows come with them only
	 */
	public function groupActionAction(
		string $actionId,
		array $selection = [],
		$value = null,
		$cursor = null,
		array $columns = [],
		array $params = [],
		int $format = 1,
	): ?array
	{
		$dataSource = $this->getDataSource();
		$rowQuery = $this->useQuery($dataSource, $columns, $params);
		$action = $this->getGroupAction($dataSource, $actionId);
		if (!$dataSource instanceof GroupActionDataSource || $action === null)
		{
			$this->addError(new Main\Error(
				ValueNormalizer::message('UI_DATA_GRID_ACTION_NOT_SUPPORTED'),
				ErrorCode::ACTION_NOT_SUPPORTED,
				['actionId' => $actionId],
			));

			return null;
		}

		try
		{
			$batch = new GroupActionBatch(
				GroupSelection::fromArray($selection),
				is_scalar($cursor) ? (string)$cursor : null,
			);
		}
		catch (Main\ArgumentException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage(), ErrorCode::INVALID_QUERY));

			return null;
		}

		try
		{
			$step = $dataSource->runGroupAction($action->id, $batch, $action->control?->normalize($value))->toArray();
			if (isset($step['rows']))
			{
				$step['rows'] = array_map(static fn(array $row) => self::limitValues($row, $rowQuery), $step['rows']);
				$step = $this->formatRows($step, $format, $this->getFields($dataSource));
			}

			return $step;
		}
		catch (InvalidValueException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage(), ErrorCode::INVALID_VALUE, ['actionId' => $actionId]));

			return null;
		}
	}

	/**
	 * @return Query|null the query the source takes; none for a source that does not take it
	 */
	private function useQuery(DataSource $dataSource, array $columns, array $params): ?Query
	{
		if (!$dataSource instanceof QueryAwareDataSource)
		{
			return null;
		}

		$query = Query::forRow($columns, $this->getFields($dataSource), $params);
		$dataSource->useQuery($query);

		return $query;
	}

	/**
	 * A row with the values of the columns of the query only: a source that builds all the columns
	 * of a row does not send them all to the client.
	 */
	private static function limitValues(array $row, ?Query $query): array
	{
		if ($query?->columns !== null && is_array($row['values'] ?? null))
		{
			$row['values'] = array_intersect_key($row['values'], array_flip($query->columns));
		}

		return $row;
	}

	/**
	 * The rows of an answer in the format the client asked for, see {@see CompactFormat}.
	 */
	private function formatRows(array $answer, int $format, FieldLookup $fields): array
	{
		if ($format !== CompactFormat::VERSION)
		{
			return $answer;
		}

		$compact = new CompactFormat($fields);
		$answer['rows'] = array_map(static fn(array $row) => $compact->compactRow($row), $answer['rows']);

		return $answer + $compact->getDictionaries();
	}

	private function formatRow(array $row, int $format, DataSource $dataSource): array
	{
		if ($format !== CompactFormat::VERSION)
		{
			return ['row' => $row];
		}

		$compact = new CompactFormat($this->getFields($dataSource));

		return ['row' => $compact->compactRow($row)] + $compact->getDictionaries();
	}

	/**
	 * The columns of the source; a source that finds them one by one spares the whole schema.
	 */
	private function getFields(DataSource $dataSource): FieldLookup
	{
		return $dataSource instanceof SchemaLookupDataSource ? $dataSource : $dataSource->getSchema();
	}

	private function getGroupAction(DataSource $dataSource, string $id): ?GroupAction
	{
		return $dataSource instanceof SchemaLookupDataSource
			? $dataSource->getGroupAction($id)
			: $dataSource->getSchema()->getGroupAction($id);
	}
}
