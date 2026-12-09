<?php

namespace Bitrix\Recyclebin\Internals\Filter;

class DataPreparer
{
	public function __construct(private array $data)
	{

	}

	// A digits only query is also an entity number, which lives outside NAME.
	public function prepareSearchField(array &$filter): void
	{
		// The truthy check runs on the raw value: trimming first would extend the '0' case to '0 '.
		$search = (string)$this->getFieldData('FIND');
		if (!$search)
		{
			return;
		}

		$trimmed = trim($search);
		if ($trimmed === '')
		{
			// A whitespace only query keeps the name condition it had before: dropping it
			// would widen the grid, and the mass action with it, to the whole module.
			$filter['*%NAME'] = $search;

			return;
		}

		$search = $trimmed;

		// ctype extension is disabled on the cloud, PCRE is always available.
		if (preg_match('/^[0-9]+$/D', $search) === 1)
		{
			$filter[] = [
				'LOGIC' => 'OR',
				['*%NAME' => $search],
				['=ENTITY_ID' => $search],
			];

			return;
		}

		$filter['*%NAME'] = $search;
	}

	public function prepareFilterFields(array &$filter, array $fields): void
	{
		foreach ($fields as $item)
		{
			$type = $item['type'];
			$id = $item['id'];

			if ($type === 'date')
			{
				$this->prepareDateTypeField($filter, $id);
			}
			elseif ($type === 'number')
			{
				$this->prepareNumberTypeField($filter, $id);
			}
			elseif ($type === 'list')
			{
				$this->prepareListTypeField($filter, $id);
			}
			elseif ($type === 'entity_selector')
			{
				$this->prepareEntitySelectorTypeField($filter, $id);
			}
			else
			{
				$this->prepareDefaultTypeField($filter, $id);
			}
		}
	}

	private function prepareDefaultTypeField(array &$filter, string $id): void
	{
		$field = $this->getFieldData($id);
		if ($field)
		{
			$filter['%' . $id] = $field;
		}
	}

	private function prepareDateTypeField(array &$filter, string $id): void
	{
		if ($this->getFieldData($id . '_from'))
		{
			$filter['>=' . $id] = $this->getFieldData($id . '_from');
		}

		if ($this->getFieldData($id . '_to'))
		{
			$filter['<=' . $id] = $this->getFieldData($id . '_to');
		}
	}

	private function prepareNumberTypeField(array &$filter, string $id): void
	{
		if ($this->getFieldData($id . '_from'))
		{
			$filter['>=' . $id] = $this->getFieldData($id . '_from');
		}

		if ($this->getFieldData($id . '_to'))
		{
			$filter['<=' . $id] = $this->getFieldData($id . '_to');
		}

		if (
			array_key_exists('>=' . $id, $filter)
			&& array_key_exists('<=' . $id, $filter)
			&& $filter['>=' . $id] === $filter['<=' . $id])
		{
			$filter[$id] = $filter['>=' . $id];
			unset($filter['>=' . $id], $filter['<=' . $id]);
		}
	}

	private function prepareListTypeField(array &$filter, string $id): void
	{
		if ($this->getFieldData($id))
		{
			$filter['@' . $id] = $this->getFieldData($id);
		}
	}

	private function prepareEntitySelectorTypeField(array &$filter, string $id): void
	{
		$field = $this->getFieldData($id);
		if (!$field)
		{
			return;
		}

		// The dialog gives back ids, so nothing but ids goes into the condition.
		$filter[$id] = is_array($field) ? array_map('intval', $field) : (int)$field;
	}

	public function getFieldData($field, $default = null): mixed
	{
		return $this->data[$field] ?? $default;
	}
}
