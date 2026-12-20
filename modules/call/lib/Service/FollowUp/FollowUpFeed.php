<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\FollowUp;

use Bitrix\Call\DTO\FollowUp\FollowUpDto;
use Bitrix\Call\Public\Features\FollowUpSyncMergeFlag;
use Bitrix\Call\Public\Provider\FollowUp\FollowUpSource;
use Bitrix\Call\Public\Provider\FollowUp\FollowUpSourceQuery;
use Bitrix\Call\Service\FollowUpReader;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * call.followup.list and call.followup.get over the calls and the follow-ups of the source of Sync, in one keyset
 * order.
 *
 * The order is the start, to the microsecond, then the call id. A follow-up of a source is known by an id above every
 * call ({@see FollowUpSources}), so the order is total and the cursor keeps its form `{startDate, id}`: a cursor given
 * before the merge is a position of the same order. A page reads up to `limit` calls and asks the source for up to
 * `limit` follow-ups no further than the last call read; it gives what lies before both boundaries, so a page may be
 * short, even empty, while `hasMore` is true.
 *
 * With {@see FollowUpSyncMergeFlag} off, or with no source, the feed is the list of calls, and an id of a source is
 * no follow-up. A failure of the source is not hidden: what the source throws leaves the feed, a page without the
 * follow-ups of Sync is never given for a whole one. The flag is the switch that turns the source off.
 */
final class FollowUpFeed
{
	private const FIELD_START_DATE = 'startDate';
	private const MICROSECONDS_IN_SECOND = 1_000_000;

	public function __construct(
		private readonly FollowUpReader $reader = new FollowUpReader(),
		private readonly FollowUpSources $sources = new FollowUpSources(),
		private readonly FollowUpItemHydrator $hydrator = new FollowUpItemHydrator(),
	)
	{
	}

	/**
	 * Returns a page of the follow-ups of the calls and of the source of Sync, in the order of the request.
	 *
	 * The arguments are those of {@see FollowUpReader::list()}, validated by the caller, and the viewer the source
	 * applies its access rules to.
	 *
	 * @param array{paths: array<string, bool>, hasAi: bool, heavy: bool, metaOnly: bool} $normalizedSelect
	 *     output of {@see FollowUpReader::validateSelect()}
	 * @param int $participantFilter whose follow-ups, as call resolves it: 0 - everybody's, for an administrator
	 * @param array<string, string>|null $order e.g. ['startDate' => 'desc']
	 * @param array{limit?: int, afterCursor?: array{startDate: string, id: int}}|null $pagination
	 * @param int[]|null $chatIds null - every chat; while a source is listed, one chat at most: a source lists one
	 * @param bool $administrator the viewer reads the follow-ups of a source as an administrator of the portal: the
	 *     source lists those of $participantFilter then; for anybody else it lists the viewer's own
	 * @return array{items: DtoCollection, hasMore: bool, afterCursor: ?array{startDate: string, id: int}}
	 * @throws ArgumentException for more than one chat while a source is listed
	 * @throws SystemException for a page of the source that does not move on from the cursor
	 */
	public function list(
		array $normalizedSelect,
		DateTime $from,
		DateTime $to,
		int $participantFilter,
		?array $order,
		?array $pagination,
		string $mentionFormat,
		?array $chatIds,
		int $viewerId,
		bool $administrator,
	): array
	{
		$source = $this->findSource(FollowUpSources::SYNC);
		if ($source === null)
		{
			return $this->reader->list(
				$normalizedSelect,
				$from,
				$to,
				$participantFilter,
				$order,
				$pagination,
				$mentionFormat,
				$chatIds,
			);
		}

		$direction
			= $this->reader->validateOrder($order)->getData()['direction']
			?? FollowUpSourceQuery::DIRECTION_DESC;
		$sign = $direction === FollowUpSourceQuery::DIRECTION_ASC ? 1 : -1;
		$paging = $this->reader->validatePagination($pagination)->getData();
		$limit = $this->reader->clampLimit($normalizedSelect, $paging['limit'] ?? null);
		$after
			= isset($paging['afterCursor'])
				? $this->createPosition($paging['afterCursor']['startDate'], $paging['afterCursor']['id'])
				: null;
		$sourceChatIds = $this->normalizeChatIds($chatIds);

		$calls = $this->reader->list(
			$this->addStartDate($normalizedSelect),
			$from,
			$to,
			$participantFilter,
			$order,
			$pagination,
			$mentionFormat,
			$chatIds,
		);
		$candidates = [];
		foreach ($calls['items'] as $call)
		{
			$candidates[] = ['position' => $this->getCallPosition($call), 'call' => $call];
		}
		// The cursor of the calls is where their stream stops: the calls behind it are not read yet.
		$callBoundary
			= $calls['afterCursor'] !== null
				? $this->createPosition($calls['afterCursor']['startDate'], $calls['afterCursor']['id'])
				: null;

		$sourceBoundary = null;
		if ($sourceChatIds !== [])
		{
			// The source reads no further than the last call read: what lies beyond waits for the next page anyway.
			$read = $this->readSource(
				$source,
				new FollowUpSourceQuery(
					viewerId: $viewerId,
					administrator: $administrator,
					// The calls may follow the filter of an administrator while the source is read as by anybody:
					// it lists the viewer's own then.
					participantId: $administrator ? $participantFilter : $viewerId,
					from: $sign < 0 && $callBoundary !== null ? $this->trimFrom($from, $callBoundary) : $from,
					to: $sign > 0 && $callBoundary !== null ? $this->trimTo($to, $callBoundary) : $to,
					chatId: $sourceChatIds[0] ?? null,
					direction: $direction,
					limit: $limit,
					after: $after !== null ? $this->formatPosition($after, $this->getSourceBase()) : null,
					select: $this->getSourceSelect($normalizedSelect['paths']),
					mentionFormat: $this->reader->normalizeMentionFormat($mentionFormat),
				),
				$after,
				$sign,
			);
			array_push($candidates, ...$read['candidates']);
			$sourceBoundary = $read['boundary'];
		}

		$boundary = $this->getNearerBoundary($callBoundary, $sourceBoundary, $sign);
		$page = $this->merge($candidates, $boundary, $limit, $sign);
		$items = new DtoCollection(FollowUpDto::class);
		foreach ($page['given'] as $candidate)
		{
			$items->add($this->buildItem($candidate, $normalizedSelect['paths']));
		}

		return [
			'items' => $items,
			'hasMore' => $page['cursor'] !== null,
			'afterCursor' => $page['cursor'] !== null ? $this->formatPosition($page['cursor']) : null,
		];
	}

	/**
	 * Returns the follow-up of a source behind $callId, as call.followup.get gives a call.
	 *
	 * @param int $callId an id in the range of a source, {@see FollowUpSources::split()}
	 * @param array{paths: array<string, bool>, hasAi: bool, heavy: bool, metaOnly: bool}|null $normalizedSelect
	 *     output of {@see FollowUpReader::validateSelect()}; null - the full form
	 * @param bool $administrator the viewer reads the follow-ups of the source as an administrator of the portal
	 * @return FollowUpDto|null null with the flag off, with no source, or when the source has no such follow-up the
	 *     viewer may see
	 * @throws ArgumentOutOfRangeException for the id of a call
	 */
	public function get(
		int $callId,
		?array $normalizedSelect,
		string $mentionFormat,
		int $viewerId,
		bool $administrator,
	): ?FollowUpDto
	{
		$split = FollowUpSources::split($callId);
		if ($split === null)
		{
			throw new ArgumentOutOfRangeException('callId', FollowUpSources::SYNC_ID_BASE);
		}

		$source = $this->findSource($split['code']);
		if ($source === null)
		{
			return null;
		}

		$paths = $normalizedSelect['paths'] ?? null;
		$item = $source->get(
			$split['localId'],
			$viewerId,
			$administrator,
			$paths !== null ? $this->getSourceSelect($paths) : null,
			$this->reader->normalizeMentionFormat($mentionFormat),
		);
		if ($item === null)
		{
			return null;
		}
		$item['callId'] = $split['localId'];

		return $this->hydrator->toDto($item, $split['code'], $paths);
	}

	/**
	 * Whether the follow-ups of the range of $callId are given: the merge is on and a source of that range is there.
	 * Otherwise an id of the range is no follow-up's, the id of a missing call.
	 */
	public function hasSourceOf(int $callId): bool
	{
		$split = FollowUpSources::split($callId);

		return $split !== null && $this->findSource($split['code']) !== null;
	}

	private function findSource(string $code): ?FollowUpSource
	{
		return Feature::isEnabled(FollowUpSyncMergeFlag::class) ? $this->sources->find($code) : null;
	}

	/**
	 * Reads a page of the source as candidates of the merge and the position the source stopped at.
	 *
	 * @param array{us: int, id: int}|null $after
	 * @return array{candidates: list<array>, boundary: ?array{us: int, id: int}}
	 * @throws SystemException for a page with more that does not move on from $after
	 */
	private function readSource(FollowUpSource $source, FollowUpSourceQuery $query, ?array $after, int $sign): array
	{
		$base = $this->getSourceBase();
		$page = $source->list($query);

		$candidates = [];
		foreach ($page->entries as $entry)
		{
			$candidates[] = [
				'position' => $this->createPosition($entry['key']['startDate'], $base + $entry['key']['id']),
				'item' => $entry['item'],
				'localId' => $entry['key']['id'],
			];
		}

		$boundary = null;
		if ($page->hasMore)
		{
			$boundary = $this->createPosition($page->boundary['startDate'], $base + $page->boundary['id']);
			// Such a page would hand the client the same cursor forever.
			if ($after !== null && $this->compare($boundary, $after, $sign) <= 0)
			{
				throw new SystemException(
					'The follow-up source "' . $source->code() . '" has more but does not move on from the cursor',
				);
			}
		}

		return ['candidates' => $candidates, 'boundary' => $boundary];
	}

	/**
	 * Merges the candidates up to the boundary into a page of $limit at most.
	 *
	 * Behind the boundary a stream may have more not read yet. A short page moves on to the boundary: the candidates
	 * before it are given or are nobody's to see.
	 *
	 * @param array{us: int, id: int}|null $boundary
	 * @return array{given: list<array>, cursor: ?array{us: int, id: int}} cursor - null on the last page
	 */
	private function merge(array $candidates, ?array $boundary, int $limit, int $sign): array
	{
		if ($boundary !== null)
		{
			$candidates = array_filter(
				$candidates,
				fn (array $candidate): bool => $this->compare($candidate['position'], $boundary, $sign) <= 0,
			);
		}
		usort(
			$candidates,
			fn (array $a, array $b): int => $this->compare($a['position'], $b['position'], $sign),
		);
		$given = array_slice($candidates, 0, $limit);

		$cursor = null;
		if (count($given) === $limit && (count($candidates) > $limit || $boundary !== null))
		{
			$cursor = $given[$limit - 1]['position'];
		}
		elseif (count($given) < $limit)
		{
			$cursor = $boundary;
		}

		return ['given' => $given, 'cursor' => $cursor];
	}

	/**
	 * @param int[]|null $chatIds
	 * @return list<int>|null null - every chat; [] - no chat qualifies
	 * @throws ArgumentException for more than one chat
	 */
	private function normalizeChatIds(?array $chatIds): ?array
	{
		if ($chatIds === null)
		{
			return null;
		}

		$chats = [];
		foreach ($chatIds as $chatId)
		{
			if ((int)$chatId > 0)
			{
				$chats[(int)$chatId] = (int)$chatId;
			}
		}
		if (count($chats) > 1)
		{
			throw new ArgumentException('A follow-up source lists one chat at a time', 'chatIds');
		}

		return array_values($chats);
	}

	/**
	 * Returns the paths of the select to ask a source for: `source` is named by call.
	 *
	 * @param array<string, bool> $paths
	 * @return list<string>
	 */
	private function getSourceSelect(array $paths): array
	{
		unset($paths[FollowUpReader::FIELD_SOURCE]);

		$select = [];
		foreach (array_keys($paths) as $path)
		{
			$select[] = (string)$path;
		}

		return $select;
	}

	/**
	 * Adds the start of a call to the select: the order needs it, and it costs no query.
	 */
	private function addStartDate(array $normalizedSelect): array
	{
		$normalizedSelect['paths'][self::FIELD_START_DATE] = true;

		return $normalizedSelect;
	}

	/**
	 * @param array{position: array{us: int, id: int}, call?: FollowUpDto, item?: array, localId?: int} $candidate
	 * @param array<string, bool> $paths
	 */
	private function buildItem(array $candidate, array $paths): FollowUpDto
	{
		if (isset($candidate['call']))
		{
			$call = $candidate['call'];
			if (!isset($paths[self::FIELD_START_DATE]))
			{
				// The start was read for the order only: the item keeps the fields of the select.
				$call->startDate = null;
				$call->setExplicitFields($this->reader->topLevelPathKeys($paths));
			}

			return $call;
		}

		$item = $candidate['item'];
		$item['callId'] = $candidate['localId'];

		return $this->hydrator->toDto($item, FollowUpSources::SYNC, $paths);
	}

	private function getSourceBase(): int
	{
		return FollowUpSources::publicId(FollowUpSources::SYNC, 0);
	}

	/**
	 * @return array{us: int, id: int}
	 */
	private function getCallPosition(FollowUpDto $call): array
	{
		$start = \DateTimeImmutable::createFromFormat(DATE_ATOM, (string)$call->startDate);
		if ($start === false)
		{
			throw new SystemException('The call ' . $call->callId . ' has no start to order it by');
		}

		return $this->createPosition($start, (int)$call->callId);
	}

	/**
	 * Creates a position of the order: the start in microseconds and the call id.
	 *
	 * @param \DateTimeInterface|DateTime|string $start a string in {@see FollowUpSourceQuery::DATE_FORMAT}
	 * @return array{us: int, id: int}
	 */
	private function createPosition(\DateTimeInterface|DateTime|string $start, int $id): array
	{
		if (is_string($start))
		{
			$start = \DateTimeImmutable::createFromFormat(FollowUpSourceQuery::DATE_FORMAT, $start);
		}

		return [
			'us' => (int)$start->format('U') * self::MICROSECONDS_IN_SECOND + (int)$start->format('u'),
			'id' => $id,
		];
	}

	/**
	 * Formats the position as a cursor, `{startDate, id}`; with $base, as a position of the source of that range.
	 *
	 * @param array{us: int, id: int} $position
	 * @return array{startDate: string, id: int}
	 */
	private function formatPosition(array $position, int $base = 0): array
	{
		return [
			'startDate' => $this->createTime($position['us'])->format(FollowUpSourceQuery::DATE_FORMAT),
			'id' => $position['id'] - $base,
		];
	}

	/**
	 * Compares positions in the order of the walk, $sign of 1 ascending and -1 descending: below zero $a goes first.
	 */
	private function compare(array $a, array $b, int $sign): int
	{
		return $sign * ([$a['us'], $a['id']] <=> [$b['us'], $b['id']]);
	}

	/**
	 * Returns the boundary the walk meets first; null when neither is.
	 */
	private function getNearerBoundary(?array $a, ?array $b, int $sign): ?array
	{
		if ($a === null || $b === null)
		{
			return $a ?? $b;
		}

		return $this->compare($a, $b, $sign) <= 0 ? $a : $b;
	}

	private function trimFrom(DateTime $from, array $boundary): DateTime
	{
		return $boundary['us'] > $this->createPosition($from, 0)['us'] ? $this->createDate($boundary['us']) : $from;
	}

	private function trimTo(DateTime $to, array $boundary): DateTime
	{
		return $boundary['us'] < $this->createPosition($to, 0)['us'] ? $this->createDate($boundary['us']) : $to;
	}

	private function createDate(int $microseconds): DateTime
	{
		return DateTime::createFromPhp(\DateTime::createFromImmutable($this->createTime($microseconds)));
	}

	/**
	 * Creates the moment of $microseconds since the epoch, in UTC.
	 */
	private function createTime(int $microseconds): \DateTimeImmutable
	{
		$seconds = intdiv($microseconds, self::MICROSECONDS_IN_SECOND);
		$fraction = $microseconds % self::MICROSECONDS_IN_SECOND;
		if ($fraction < 0)
		{
			$seconds--;
			$fraction += self::MICROSECONDS_IN_SECOND;
		}

		return \DateTimeImmutable::createFromFormat('U u', sprintf('%d %06d', $seconds, $fraction));
	}
}
