<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\ProcessControl;

/**
 * The immutable result of a dispatched event: either the reason it was skipped as a whole or an entry per handler.
 */
final class ProcessControlDispatchResult
{
	public const SKIP_FLAG_OFF = 'flag_off';
	public const SKIP_NO_SUBSCRIBERS = 'no_subscribers';

	/**
	 * @param list<ProcessControlDispatchEntry> $entries
	 */
	public function __construct(
		private readonly array $entries = [],
		private readonly ?string $skipReason = null,
	)
	{
	}

	public static function skipped(string $reason): self
	{
		return new self(skipReason: $reason);
	}

	public function getSkipReason(): ?string
	{
		return $this->skipReason;
	}

	/**
	 * @return list<ProcessControlDispatchEntry>
	 */
	public function getEntries(): array
	{
		return $this->entries;
	}

	/**
	 * Whether the starter of some handler threw. A handler the starter created no run for is not a failure: the
	 * conditions of its node refuse an event with a text as well ({@see hasNotStartedWithErrors()}).
	 */
	public function hasFailures(): bool
	{
		foreach ($this->entries as $entry)
		{
			if ($entry->status === ProcessControlDispatchStatus::Failed)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the starter created no run for some handler and told why: the conditions of the node or an error of
	 * the start, the texts in the errors of the entry.
	 */
	public function hasNotStartedWithErrors(): bool
	{
		foreach ($this->entries as $entry)
		{
			if ($entry->status === ProcessControlDispatchStatus::NotStarted && !empty($entry->errors))
			{
				return true;
			}
		}

		return false;
	}
}
