<?php

namespace Bitrix\UI\DataGrid;

final class Schema implements FieldLookup
{
	/** @var Field[] */
	private array $fields = [];
	/** @var GroupAction[] */
	private array $groupActions = [];

	public function __construct(Field ...$fields)
	{
		foreach ($fields as $field)
		{
			$this->fields[$field->id] = $field;
		}
	}

	/**
	 * The schema with the actions on the selected rows its data source runs, see {@see GroupActionDataSource}.
	 */
	public function withGroupActions(GroupAction ...$actions): self
	{
		$schema = clone $this;
		$schema->groupActions = [];
		foreach ($actions as $action)
		{
			$schema->groupActions[$action->id] = $action;
		}

		return $schema;
	}

	public function getGroupAction(string $id): ?GroupAction
	{
		return $this->groupActions[$id] ?? null;
	}

	/**
	 * @return GroupAction[]
	 */
	public function getGroupActions(): array
	{
		return array_values($this->groupActions);
	}

	public function getField(string $id): ?Field
	{
		return $this->fields[$id] ?? null;
	}

	/**
	 * @return Field[]
	 */
	public function getFields(): array
	{
		return array_values($this->fields);
	}

	public function toArray(): array
	{
		$result = [
			'columns' => array_map(static fn(Field $field) => $field->toArray(), $this->getFields()),
		];

		if (!empty($this->groupActions))
		{
			$result['groupActions'] = array_map(static fn(GroupAction $action) => $action->toArray(), $this->getGroupActions());
		}

		return $result;
	}
}
