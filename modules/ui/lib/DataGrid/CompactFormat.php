<?php

namespace Bitrix\UI\DataGrid;

/**
 * Format 2 of the rows the controller answers with, for a client that asks for it: what repeats over
 * the rows goes once in the dictionaries of the answer.
 * - An enum cell is the id of its option: of the option of the column in the schema, or of one
 *   in `options` of the answer, by column, when the schema has no option of that id.
 * - A person of a user, users, avatars or two lines cell is the id of one in `users` of the answer.
 * - A cell action is a pair of its place in `cellActions` of the answer and its state.
 * A value unlike the one the dictionary has for its id already stays as it is. Custom cells keep
 * their values: only their client components know them.
 */
final class CompactFormat
{
	public const VERSION = 2;

	/** @var array<string, Field|null> */
	private array $fields = [];
	/** @var array<int, array> */
	private array $users = [];
	/** @var array<string, array<string, array>> */
	private array $options = [];
	/** @var array<string, int> */
	private array $actionIndex = [];
	/** @var list<array> */
	private array $actions = [];

	public function __construct(private readonly FieldLookup $schema)
	{
	}

	/**
	 * @param array $row as Row::toArray() gives it
	 */
	public function compactRow(array $row): array
	{
		if (is_array($row['values'] ?? null))
		{
			foreach ($row['values'] as $columnId => $value)
			{
				$field = $this->getField((string)$columnId);
				if ($field !== null && is_array($value))
				{
					$row['values'][$columnId] = $this->compactValue($field, $value);
				}
			}
		}

		if (is_array($row['actions'] ?? null))
		{
			$row['actions'] = array_map(
				fn(array $actions) => array_map(fn(array $action) => $this->compactAction($action), $actions),
				$row['actions'],
			);
		}

		return $row;
	}

	/**
	 * The format and the dictionaries of the rows compacted so far, to go with them in the answer.
	 */
	public function getDictionaries(): array
	{
		$result = ['format' => self::VERSION];
		if (!empty($this->users))
		{
			$result['users'] = array_values($this->users);
		}

		if (!empty($this->options))
		{
			// An object even for column ids PHP takes for numbers: a list would lose them.
			$result['options'] = (object)array_map('array_values', $this->options);
		}

		if (!empty($this->actions))
		{
			$result['cellActions'] = $this->actions;
		}

		return $result;
	}

	private function getField(string $columnId): ?Field
	{
		if (!array_key_exists($columnId, $this->fields))
		{
			$this->fields[$columnId] = $this->schema->getField($columnId);
		}

		return $this->fields[$columnId];
	}

	private function compactValue(Field $field, array $value): mixed
	{
		return match ($field->type)
		{
			CellType::Enum => array_is_list($value)
				? array_map(fn($option) => is_array($option) ? $this->compactOption($field, $option) : $option, $value)
				: $this->compactOption($field, $value),
			CellType::User, CellType::Users => array_is_list($value) ? $this->compactUsers($value) : $this->compactUser($value),
			CellType::Avatars => $this->compactUserLists($value, ['heads', 'members']),
			CellType::TwoLines => $this->compactUserLists($value, ['users']),
			default => $value,
		};
	}

	private function compactOption(Field $field, array $option): array|string
	{
		if (!isset($option['id']) || !is_scalar($option['id']))
		{
			return $option;
		}

		$id = (string)$option['id'];
		// The id of an option of the schema means that option: one of a row unlike it stays whole, so that the
		// rows with the option of the schema keep theirs.
		$schemaOption = $field->getOption($id)?->toArray();
		if ($schemaOption !== null)
		{
			return $schemaOption === $option ? $id : $option;
		}

		$known = $this->options[$field->id][$id] ?? null;
		if ($known === null)
		{
			$this->options[$field->id][$id] = $option;

			return $id;
		}

		return $known === $option ? $id : $option;
	}

	private function compactUser(mixed $user): mixed
	{
		if (!is_array($user) || !is_int($user['id'] ?? null))
		{
			return $user;
		}

		$known = $this->users[$user['id']] ?? null;
		if ($known === null)
		{
			$this->users[$user['id']] = $user;

			return $user['id'];
		}

		return $known === $user ? $user['id'] : $user;
	}

	private function compactUsers(array $users): array
	{
		return array_map(fn($user) => $this->compactUser($user), $users);
	}

	/**
	 * @param string[] $keys the lists of people in the value
	 */
	private function compactUserLists(array $value, array $keys): array
	{
		foreach ($keys as $key)
		{
			if (is_array($value[$key] ?? null) && array_is_list($value[$key]))
			{
				$value[$key] = $this->compactUsers($value[$key]);
			}
		}

		return $value;
	}

	private function compactAction(array $action): array
	{
		$active = (bool)($action['active'] ?? false);
		unset($action['active']);
		$key = serialize($action);
		if (!isset($this->actionIndex[$key]))
		{
			$this->actionIndex[$key] = count($this->actions);
			$this->actions[] = $action;
		}

		return [$this->actionIndex[$key], $active];
	}
}
