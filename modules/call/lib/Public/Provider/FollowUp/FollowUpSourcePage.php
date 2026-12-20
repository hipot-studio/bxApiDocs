<?php

declare(strict_types=1);

namespace Bitrix\Call\Public\Provider\FollowUp;

use Bitrix\Main\ArgumentException;

/**
 * A page a source answers {@see FollowUpSource::list()} with; positions as in {@see FollowUpSourceQuery}.
 */
final class FollowUpSourcePage
{
	/** @var list<array{key: array{startDate: string, id: int}, item: array<string, mixed>}> */
	public readonly array $entries;
	public readonly bool $hasMore;
	/** @var array{startDate: string, id: int}|null */
	public readonly ?array $boundary;

	/**
	 * @param list<array{key: array{startDate: string, id: int}, item: array<string, mixed>}> $entries the follow-ups
	 *     in the order of the query, each with its position under `key`
	 * @param array{startDate: string, id: int}|null $boundary the position the source stopped at, the next page
	 *     starts right behind it. Required while the source has more; a page without more has none
	 * @throws ArgumentException for an entry without a position or an item, or a page with more without a boundary
	 */
	public function __construct(array $entries, bool $hasMore, ?array $boundary)
	{
		foreach ($entries as $entry)
		{
			if (
				!is_array($entry)
				|| !FollowUpSourceQuery::isPosition($entry['key'] ?? null)
				|| !is_array($entry['item'] ?? null)
			)
			{
				throw new ArgumentException('Each entry is {key: {startDate, id}, item: array}', 'entries');
			}
		}
		if ($hasMore && !FollowUpSourceQuery::isPosition($boundary))
		{
			throw new ArgumentException('A page with more needs its boundary {startDate, id}', 'boundary');
		}

		$this->entries = array_values($entries);
		$this->hasMore = $hasMore;
		$this->boundary = $hasMore ? $boundary : null;
	}
}
