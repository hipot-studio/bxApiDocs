<?php

declare(strict_types=1);

namespace Bitrix\Call\Public\Provider\FollowUp;

/**
 * A module that gives the follow-ups of its own meetings to call.followup.list and call.followup.get.
 *
 * A module offers its source to {@see \Bitrix\Call\Public\Event\FollowUpSourcesCollectEvent}; call takes it when the
 * code has a range of call ids. An item is a follow-up in the form of call.followup (FollowUpDto as an array): the
 * keys of the select, nulls kept, the ids local - call shifts `callId` and `tracks[].callId` into the range itself.
 * The source applies its own access rules to the viewer it is given.
 */
interface FollowUpSource
{
	/**
	 * The code of the source; it never changes.
	 */
	public function code(): string;

	/**
	 * A page of the follow-ups of the period the viewer may see, in the order of the query, right behind
	 * `$query->after`.
	 *
	 * The page may be shorter than the limit, even empty, while the source has more: it then names the position it
	 * stopped at, and the next page starts right behind that position.
	 */
	public function list(FollowUpSourceQuery $query): FollowUpSourcePage;

	/**
	 * The follow-up $localId as an item, the keys by $select as call.followup.get gives them: null - the full form.
	 *
	 * @param list<string>|null $select paths of the `select` of call.followup
	 * @param string $mentionFormat `bb`, `html` or `none`, as in call.followup
	 * @return array<string, mixed>|null null when there is no such follow-up, it is not shown or the viewer has no
	 *     access to it
	 */
	public function get(
		int $localId,
		int $viewerId,
		bool $administrator,
		?array $select,
		string $mentionFormat,
	): ?array;
}
