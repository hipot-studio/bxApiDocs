<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\FollowUp;

use Bitrix\Call\Public\Event\FollowUpSourcesCollectEvent;
use Bitrix\Call\Public\Provider\FollowUp\FollowUpSource;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentOutOfRangeException;

/**
 * The sources of follow-ups besides the calls, and the ranges of call ids they own.
 *
 * Outside, a follow-up of a source is known by the base of its range plus its local id. A base lies beyond any
 * b_call.ID, a signed 32-bit int, and far below 2^53, so the id never meets the id of a call and JS keeps it exact.
 */
final class FollowUpSources
{
	public const SYNC = 'sync';
	public const SYNC_ID_BASE = 10_000_000_000;

	private const ID_BASES = [
		self::SYNC => self::SYNC_ID_BASE,
	];

	/** @var array<string, FollowUpSource>|null by code; null until the sources are collected in this process */
	private static ?array $sources = null;

	/**
	 * The source of $code; null when no module gives it. The first lookup in a process sends
	 * {@see FollowUpSourcesCollectEvent}, the rest use what it collected.
	 */
	public function find(string $code): ?FollowUpSource
	{
		if (self::$sources === null)
		{
			$event = new FollowUpSourcesCollectEvent();
			$event->send();
			self::$sources = self::accept($event->getSources());
		}

		return self::$sources[$code] ?? null;
	}

	/**
	 * The call id the follow-up $localId of the source $code is known by outside.
	 *
	 * @throws ArgumentException for a code without a range of call ids or a negative local id
	 */
	public static function publicId(string $code, int $localId): int
	{
		$base = self::ID_BASES[$code] ?? null;
		if ($base === null)
		{
			throw new ArgumentException("The follow-up source \"{$code}\" has no range of call ids", 'code');
		}
		if ($localId < 0)
		{
			throw new ArgumentOutOfRangeException('localId', 0);
		}

		return $base + $localId;
	}

	/**
	 * The source and the local id behind $callId; null for an id below every range, the id of a call.
	 *
	 * @return array{code: string, localId: int}|null
	 */
	public static function split(int $callId): ?array
	{
		foreach (self::ID_BASES as $code => $base)
		{
			if ($callId >= $base)
			{
				return ['code' => $code, 'localId' => $callId - $base];
			}
		}

		return null;
	}

	/**
	 * A seam of tests: these sources serve the process instead of the event, taken by the same rules; null forgets
	 * them, and the next find() sends the event again.
	 *
	 * @param list<mixed>|null $sources
	 */
	public static function useInThisProcess(?array $sources): void
	{
		self::$sources = $sources === null ? null : self::accept($sources);
	}

	/**
	 * A source whose code has a range of call ids, the first of a code; the rest is skipped.
	 *
	 * @return array<string, FollowUpSource>
	 */
	private static function accept(array $candidates): array
	{
		$accepted = [];
		foreach ($candidates as $candidate)
		{
			if (!$candidate instanceof FollowUpSource)
			{
				continue;
			}

			$code = $candidate->code();
			if (isset(self::ID_BASES[$code]) && !isset($accepted[$code]))
			{
				$accepted[$code] = $candidate;
			}
		}

		return $accepted;
	}
}
