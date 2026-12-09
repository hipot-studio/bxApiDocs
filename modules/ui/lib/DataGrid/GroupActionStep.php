<?php

namespace Bitrix\UI\DataGrid;

/**
 * One step of a group action: how far it has got and what it has changed.
 */
final class GroupActionStep
{
	/**
	 * @param int $processed the rows done by this step and the ones before it, failed ones included
	 * @param string|null $cursor handed back with the next step; none once the action is finished
	 * @param Row[] $rows the rows the step has changed, with the columns the client shows
	 * @param bool $reload the list itself has changed, as after a deletion: the client loads the page
	 *   again once the action ends or the user stops it
	 * @param string[] $errors messages for the user about the rows the step has failed on
	 * @param int $failed the rows failed by this step and the ones before it; the messages are capped
	 * @param array<int|string> $ids the checked rows this step has taken, done or failed
	 */
	public function __construct(
		public readonly int $processed,
		public readonly int $total,
		public readonly bool $finished,
		public readonly ?string $cursor = null,
		public readonly array $rows = [],
		public readonly bool $reload = false,
		public readonly ?string $message = null,
		public readonly array $errors = [],
		public readonly int $failed = 0,
		public readonly array $ids = [],
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'processed' => $this->processed,
			'total' => $this->total,
			'finished' => $this->finished,
		];

		if (!$this->finished && $this->cursor !== null)
		{
			$result['cursor'] = $this->cursor;
		}

		if (!empty($this->rows))
		{
			$result['rows'] = array_map(static fn(Row $row) => $row->toArray(), $this->rows);
		}

		if ($this->reload)
		{
			$result['reload'] = true;
		}

		if ($this->message !== null && $this->message !== '')
		{
			$result['message'] = $this->message;
		}

		if (!empty($this->errors))
		{
			$result['errors'] = array_values($this->errors);
		}

		if ($this->failed > 0)
		{
			$result['failed'] = $this->failed;
		}

		if (!empty($this->ids))
		{
			$result['ids'] = array_values($this->ids);
		}

		return $result;
	}
}
