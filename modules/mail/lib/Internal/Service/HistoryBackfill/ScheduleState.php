<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

use Bitrix\Main\ArgumentException;

/**
 * Stored schedule of the stretched start: the anchor, the mark «portal without mailboxes», W of the anchor and the
 * history of recalculations of W and pauses, kept until the portal starts.
 */
final class ScheduleState implements \JsonSerializable
{
	public const VERSION = 1;

	/**
	 * @param list<array{0: int, 1: int}> $recalcs moments of recalculation and W seen, seconds
	 * @param list<array{0: int, 1: ?int}> $pauses pauses until the start; an open one has no end
	 */
	public function __construct(
		public readonly int $anchor,
		public readonly bool $noMailboxes,
		public readonly int $wAnchor,
		public readonly array $recalcs = [],
		public readonly array $pauses = [],
		public readonly bool $started = false,
	)
	{
	}

	/**
	 * @throws ArgumentException
	 */
	public static function fromArray(array $data): self
	{
		if (
			!isset($data['anchor'], $data['wAnchor'])
			|| !is_numeric($data['anchor'])
			|| !is_numeric($data['wAnchor'])
		)
		{
			throw new ArgumentException('The schedule has no anchor or W of the anchor.');
		}

		$recalcs = [];
		foreach ((array)($data['recalcs'] ?? []) as $recalc)
		{
			$recalcs[] = [(int)($recalc[0] ?? 0), (int)($recalc[1] ?? 0)];
		}

		$pauses = [];
		foreach ((array)($data['pauses'] ?? []) as $pause)
		{
			$to = $pause[1] ?? null;
			$pauses[] = [(int)($pause[0] ?? 0), $to === null ? null : (int)$to];
		}

		return new self(
			anchor: (int)$data['anchor'],
			noMailboxes: (bool)($data['noMailboxes'] ?? false),
			wAnchor: (int)$data['wAnchor'],
			recalcs: $recalcs,
			pauses: $pauses,
			started: (bool)($data['started'] ?? false),
		);
	}

	public static function fromJson(string $json): ?self
	{
		try
		{
			$data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);

			return is_array($data) ? self::fromArray($data) : null;
		}
		catch (\JsonException|ArgumentException)
		{
			return null;
		}
	}

	public function toArray(): array
	{
		return [
			'v' => self::VERSION,
			'anchor' => $this->anchor,
			'noMailboxes' => $this->noMailboxes,
			'wAnchor' => $this->wAnchor,
			'recalcs' => $this->recalcs,
			'pauses' => $this->pauses,
			'started' => $this->started,
		];
	}

	public function toJson(): string
	{
		return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}

	/** W the schedule acts by now: the last recalculated one, or W of the anchor. */
	public function actingWindow(): int
	{
		$last = $this->lastRecalc();

		return $last === null ? $this->wAnchor : $last[1];
	}

	/** @return array{0: int, 1: int}|null */
	public function lastRecalc(): ?array
	{
		return $this->recalcs === [] ? null : $this->recalcs[array_key_last($this->recalcs)];
	}
}
