<?php

namespace Bitrix\Sign\Item\MyDocumentsGrid;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Type\MyDocumentsGrid\ActorRole;
use Bitrix\Sign\Type\MyDocumentsGrid\FilterStatus;

class MyDocumentsFilter
{
	/**
	 * @param ActorRole|null $role
	 * @param list<int> $initiators
	 * @param list<int> $editors
	 * @param list<int> $reviewers
	 * @param list<int> $signers
	 * @param list<int> $assignees
	 * @param list<int> $companies
	 * @param list<FilterStatus> $statuses
	 * @param DateTime|null $dateModifyFrom
	 * @param DateTime|null $dateModifyTo
	 * @param string $text
	 * @param list<int> $assigneesOrSigners
	 */
	public function __construct(
		public readonly ?ActorRole $role = null,
		public readonly array $initiators = [],
		public readonly array $editors = [],
		public readonly array $reviewers = [],
		public readonly array $signers = [],
		public readonly array $assignees = [],
		public readonly array $companies = [],
		public readonly array $statuses = [],
		public readonly ?DateTime $dateModifyFrom = null,
		public readonly ?DateTime $dateModifyTo = null,
		public readonly string $text = '',
		public readonly array $assigneesOrSigners = [],
	)
	{}

	public function isEmpty(): bool
	{
		return $this->role === null
			&& empty($this->initiators)
			&& empty($this->editors)
			&& empty($this->reviewers)
			&& empty($this->signers)
			&& empty($this->assignees)
			&& empty($this->companies)
			&& empty($this->statuses)
			&& empty($this->dateModifyFrom)
			&& empty($this->dateModifyTo)
			&& empty($this->text)
			&& empty($this->assigneesOrSigners)
		;
	}

	public function isNeedActionFeatureSort(): bool
	{
		foreach ($this->statuses as $status)
		{
			if ($status === FilterStatus::NEED_ACTION)
			{
				// we dont need slow sort if only status need action visible
				return count($this->statuses) > 1;
			}

			if ($status === FilterStatus::IN_PROGRESS)
			{
				return true;
			}
		}

		return false;
	}

	public function isFilterOnlyNeedAction(): bool
	{
		return $this->role === null
			&& empty($this->initiators)
			&& empty($this->editors)
			&& empty($this->reviewers)
			&& empty($this->signers)
			&& empty($this->assignees)
			&& empty($this->companies)
			&& empty($this->dateModifyFrom)
			&& empty($this->dateModifyTo)
			&& empty($this->text)
			&& empty($this->assigneesOrSigners)
			&& count($this->statuses) === 1
			&& ($this->statuses[0] ?? null) === FilterStatus::NEED_ACTION
			;
	}

	public function containsHandedOut(): bool
	{
		return in_array(FilterStatus::HANDED_OUT, $this->statuses, true);
	}

	public function isOnlyHandedOut(): bool
	{
		return $this->role === null
			&& empty($this->initiators)
			&& empty($this->editors)
			&& empty($this->reviewers)
			&& empty($this->signers)
			&& empty($this->assignees)
			&& empty($this->companies)
			&& empty($this->dateModifyFrom)
			&& empty($this->dateModifyTo)
			&& empty($this->text)
			&& empty($this->assigneesOrSigners)
			&& count($this->statuses) === 1
			&& ($this->statuses[0] ?? null) === FilterStatus::HANDED_OUT
		;
	}

	/**
	 * Fields a handed-out document has no value for: the employee holds no role in it, and it has no
	 * editor, reviewer or signer.
	 */
	public function hasFieldsUndefinedForHandedOut(): bool
	{
		return $this->role !== null
			|| !empty($this->editors)
			|| !empty($this->reviewers)
			|| !empty($this->signers)
			|| !empty($this->assigneesOrSigners)
		;
	}

	public function withoutStatus(FilterStatus $status): self
	{
		if (!in_array($status, $this->statuses, true))
		{
			return $this;
		}

		return new self(
			role: $this->role,
			initiators: $this->initiators,
			editors: $this->editors,
			reviewers: $this->reviewers,
			signers: $this->signers,
			assignees: $this->assignees,
			companies: $this->companies,
			statuses: array_values(array_filter(
				$this->statuses,
				static fn (FilterStatus $item): bool => $item !== $status,
			)),
			dateModifyFrom: $this->dateModifyFrom,
			dateModifyTo: $this->dateModifyTo,
			text: $this->text,
			assigneesOrSigners: $this->assigneesOrSigners,
		);
	}

	/**
	 * A stable identity of the filter content, fit to key a memoization map. Two filters built with the
	 * same set of values give the same key regardless of id list order; any field left out here would
	 * make the memoized count of one filter silently answer for another one - the completeness of the
	 * list below is covered by {@see \Bitrix\Sign\Tests\Item\MyDocumentsGrid\MyDocumentsFilterCacheKeyTest}.
	 *
	 * `text` is raw user input and can carry bytes that are not valid UTF-8. Substituting them keeps
	 * the key a key: a bare json_encode() would return `false` there, and the `(string)` cast of it
	 * would collapse every such filter onto one and the same empty string. Nothing else in the list
	 * can fail encoding, and if anything ever does, throwing is the only safe answer - a key that
	 * silently stands for a different filter is exactly what this method must not produce.
	 */
	public function getCacheKey(): string
	{
		return json_encode([
			'role' => $this->role?->value,
			'initiators' => $this->sortedIds($this->initiators),
			'editors' => $this->sortedIds($this->editors),
			'reviewers' => $this->sortedIds($this->reviewers),
			'signers' => $this->sortedIds($this->signers),
			'assignees' => $this->sortedIds($this->assignees),
			'companies' => $this->sortedIds($this->companies),
			'statuses' => $this->sortedStatuses(),
			'dateModifyFrom' => $this->dateModifyFrom?->getTimestamp(),
			'dateModifyTo' => $this->dateModifyTo?->getTimestamp(),
			'text' => $this->text,
			'assigneesOrSigners' => $this->sortedIds($this->assigneesOrSigners),
		], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
	}

	/**
	 * @param list<int> $ids
	 * @return list<int>
	 */
	private function sortedIds(array $ids): array
	{
		sort($ids, SORT_NUMERIC);

		return $ids;
	}

	/**
	 * @return list<string>
	 */
	private function sortedStatuses(): array
	{
		$values = array_map(static fn (FilterStatus $status): string => $status->value, $this->statuses);
		sort($values, SORT_STRING);

		return $values;
	}
}
