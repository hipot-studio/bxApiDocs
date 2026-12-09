<?php

namespace Bitrix\UI\DataGrid;

/**
 * A row of a page. Read-only cells and the options of a row only tell the client what to offer:
 * the data source checks a change of a cell on its own anyway.
 */
final class Row
{
	/**
	 * @param array<string, Counter> $counters counters by column id
	 * @param array<string, CellAction[]> $actions cell actions by column id
	 * @param array<string, bool> $quickActions false takes the quick action of the column away from the row
	 * @param array<string, bool> $editableCells false makes a cell of an editable column read-only in the row
	 * @param array<string, string[]> $options ids of the options the editor of an enum or stage column offers in the row
	 */
	public function __construct(
		public readonly int|string $id,
		public readonly array $values,
		public readonly bool $editable = false,
		public readonly array $counters = [],
		public readonly array $actions = [],
		public readonly array $quickActions = [],
		public readonly array $editableCells = [],
		public readonly array $options = [],
		/** The children of the row in a tree, such as the subtasks of a task; null for a row of a list. */
		public readonly ?int $childCount = null,
		/** The row looks switched off, as a line that is turned off: its values are muted, it works as any other. */
		public readonly bool $muted = false,
		/**
		 * false leaves the row without a checkbox, as when the user may not change it: a click and the selection
		 * of the page do not take it. The selection of all the rows or of whole groups comes to a group action as
		 * a filter, not as ids: the source skips such rows itself, as it checks the rights to them anyway.
		 */
		public readonly bool $selectable = true,
		/**
		 * Data of the row for the client that no column shows, such as its state and the rights to it for its menu:
		 * it is not cut to the columns asked for. It goes to the browser as it is, with every row of every page:
		 * keep it small, of what the user may see, never a secret. Keys are names; values go through JSON.
		 *
		 * @var array<string, mixed>
		 */
		public readonly array $meta = [],
	)
	{
	}

	/**
	 * The row without the quick action of a column, as when the user may not run it here.
	 */
	public function withoutQuickAction(string $columnId): self
	{
		return new self(
			$this->id,
			$this->values,
			$this->editable,
			$this->counters,
			$this->actions,
			[$columnId => false] + $this->quickActions,
			$this->editableCells,
			$this->options,
			$this->childCount,
			$this->muted,
			$this->selectable,
			$this->meta,
		);
	}

	/**
	 * The row with a cell the user may not change, though the column and the row are editable.
	 */
	public function withReadOnlyCell(string $columnId): self
	{
		return new self(
			$this->id,
			$this->values,
			$this->editable,
			$this->counters,
			$this->actions,
			$this->quickActions,
			array_replace($this->editableCells, [$columnId => false]),
			$this->options,
			$this->childCount,
			$this->muted,
			$this->selectable,
			$this->meta,
		);
	}

	/**
	 * The row with the options of a column it allows, such as the statuses a task may move to.
	 *
	 * @param string[] $optionIds
	 */
	public function withOptions(string $columnId, array $optionIds): self
	{
		return new self(
			$this->id,
			$this->values,
			$this->editable,
			$this->counters,
			$this->actions,
			$this->quickActions,
			$this->editableCells,
			array_replace($this->options, [$columnId => $optionIds]),
			$this->childCount,
			$this->muted,
			$this->selectable,
			$this->meta,
		);
	}

	/**
	 * The row with the count of its children in a tree.
	 */
	public function withChildCount(int $childCount): self
	{
		return new self(
			$this->id,
			$this->values,
			$this->editable,
			$this->counters,
			$this->actions,
			$this->quickActions,
			$this->editableCells,
			$this->options,
			max(0, $childCount),
			$this->muted,
			$this->selectable,
			$this->meta,
		);
	}

	/**
	 * The row switched off, or on again.
	 */
	public function withMuted(bool $muted = true): self
	{
		return new self(
			$this->id,
			$this->values,
			$this->editable,
			$this->counters,
			$this->actions,
			$this->quickActions,
			$this->editableCells,
			$this->options,
			$this->childCount,
			$muted,
			$this->selectable,
			$this->meta,
		);
	}

	/**
	 * The row the user may not select, as when they may not change it.
	 */
	public function withoutSelection(): self
	{
		return new self(
			$this->id,
			$this->values,
			$this->editable,
			$this->counters,
			$this->actions,
			$this->quickActions,
			$this->editableCells,
			$this->options,
			$this->childCount,
			$this->muted,
			false,
			$this->meta,
		);
	}

	/**
	 * The row with more data for the client, over the data of the same keys it has; see {@see Row::$meta}.
	 *
	 * @param array<string, mixed> $meta
	 */
	public function withMeta(array $meta): self
	{
		return new self(
			$this->id,
			$this->values,
			$this->editable,
			$this->counters,
			$this->actions,
			$this->quickActions,
			$this->editableCells,
			$this->options,
			$this->childCount,
			$this->muted,
			$this->selectable,
			array_replace($this->meta, $meta),
		);
	}

	public function toArray(): array
	{
		$result = [
			'id' => $this->id,
			'values' => $this->values,
			'editable' => $this->editable,
		];

		if (!empty($this->counters))
		{
			$result['counters'] = array_map(static fn(Counter $counter) => $counter->toArray(), $this->counters);
		}

		if (!empty($this->actions))
		{
			$result['actions'] = array_map(
				static fn(array $actions) => array_map(static fn(CellAction $action) => $action->toArray(), $actions),
				$this->actions,
			);
		}

		if (!empty($this->quickActions))
		{
			$result['quickActions'] = array_map('boolval', $this->quickActions);
		}

		if (!empty($this->editableCells))
		{
			$result['editableCells'] = array_map('boolval', $this->editableCells);
		}

		if ($this->childCount !== null)
		{
			$result['childCount'] = $this->childCount;
		}

		if (!empty($this->options))
		{
			$result['options'] = array_map(
				static fn(array $optionIds) => array_values(array_map('strval', $optionIds)),
				$this->options,
			);
		}

		if ($this->muted)
		{
			$result['muted'] = true;
		}

		if (!$this->selectable)
		{
			$result['selectable'] = false;
		}

		if (!empty($this->meta))
		{
			// An object even for keys PHP takes for numbers: a list would lose them.
			$result['meta'] = (object)$this->meta;
		}

		return $result;
	}
}
