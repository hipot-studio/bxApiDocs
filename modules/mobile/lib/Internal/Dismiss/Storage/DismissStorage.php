<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Dismiss\Storage;

use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Mobile\Internal\Dismiss\DismissCode;

/**
 * The list of dismissed codes of a user, kept in a single \CUserOptions row: N dismissed elements
 * cost one row and one read after migration.
 *
 * A code is closed for good or until a moment, Unix seconds; an expired code reads as never closed.
 * The order of codes is the order of eviction, the terms are kept for dated codes only.
 */
class DismissStorage
{
	public const OPTION_CATEGORY = 'mobile';
	public const OPTION_NAME = 'dismissed';
	public const LEGACY_OPTION_CATEGORY = 'mobile_banner';
	public const MAX_CODES = 200;

	/** @var \Closure(): int the current moment in Unix seconds */
	private readonly \Closure $now;

	/**
	 * @param ConnectionPool $connectionPool the pool the connection routes its reads through
	 * @param (\Closure(): int)|null $now the current moment in Unix seconds, time() by default
	 */
	public function __construct(
		private readonly Connection $connection,
		private readonly ConnectionPool $connectionPool,
		?\Closure $now = null,
	)
	{
		$this->now = $now ?? static fn (): int => time();
	}

	/**
	 * @return string[] the codes closed at the current moment
	 */
	public function getCodes(int $userId): array
	{
		return $this->getState($userId)['codes'];
	}

	/**
	 * Expired codes are left out of the answer and stay in the option until the next write.
	 *
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}
	 */
	public function getState(int $userId): array
	{
		return $this->withoutExpired($this->readState($userId));
	}

	/**
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}
	 */
	private function readState(int $userId): array
	{
		$this->connectionPool->useMasterOnly(true);
		try
		{
			$read = $this->readStateAndLegacyPresence($userId);
		}
		finally
		{
			$this->connectionPool->useMasterOnly(false);
		}
		if (!$read['hasLegacy'])
		{
			return $read['state'] ?? self::emptyState();
		}

		return $this->withUserLock($userId, function () use ($userId): array {
			return $this->moveLegacyCodes($userId);
		});
	}

	/**
	 * @param int|null $until the moment the closure ends, Unix seconds; null closes the code for good
	 * @return string[]
	 */
	public function addCode(int $userId, string $code, ?int $until = null): array
	{
		return $this->addCodeState($userId, $code, $until)['codes'];
	}

	/**
	 * The last write wins: a repeated closure replaces the term and moves the code to the end of
	 * the eviction order. A term in the past is the business of the caller, it is not checked here.
	 *
	 * A write with an expected revision is conditional: under the same lock the revision of the list is
	 * compared with it, and a list another write has moved on from is left as it is.
	 *
	 * @param int|null $until the moment the closure ends, Unix seconds; null closes the code for good
	 * @param int|null $expectedRevision the revision the caller read the list at; null writes unconditionally
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}
	 * @throws DismissRevisionMismatchException when the list is not at the expected revision
	 */
	public function addCodeState(int $userId, string $code, ?int $until = null, ?int $expectedRevision = null): array
	{
		return $this->withUserLock($userId, function () use ($userId, $code, $until, $expectedRevision): array {
			$read = $this->readStateAndLegacyPresence($userId);
			$state = $this->withoutExpired(
				$read['state'] !== null && !$read['hasLegacy']
					? $read['state']
					: $this->moveLegacyCodes($userId),
			);
			if ($expectedRevision !== null && $state['revision'] !== $expectedRevision)
			{
				throw new DismissRevisionMismatchException('Dismissed codes are not at the expected revision.');
			}

			if ($until === null && in_array($code, $state['codes'], true) && !isset($state['until'][$code]))
			{
				return $state;
			}

			$codes = array_values(array_filter($state['codes'], static fn (string $kept): bool => $kept !== $code));
			$codes[] = $code;
			$terms = $state['until'];
			unset($terms[$code]);
			if ($until !== null)
			{
				$terms[$code] = $until;
			}

			return $this->save($userId, $codes, $terms, $state['revision'] + 1);
		});
	}

	/**
	 * @param string[] $codes
	 * @param array<array-key, int> $terms
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}
	 */
	private function save(int $userId, array $codes, array $terms, int $revision): array
	{
		$codes = $this->capToLimit($codes);
		$state = ['codes' => $codes, 'until' => $this->termsOf($codes, $terms), 'revision' => $revision];
		if (!\CUserOptions::SetOption(self::OPTION_CATEGORY, self::OPTION_NAME, $state, false, $userId))
		{
			throw new \RuntimeException('Could not save dismissed codes.');
		}

		return $state;
	}

	/**
	 * @param array{codes: string[], until: array<array-key, int>, revision: int} $state
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}
	 */
	private function withoutExpired(array $state): array
	{
		$now = ($this->now)();
		$codes = array_values(array_filter(
			$state['codes'],
			static fn (string $code): bool => !isset($state['until'][$code]) || $state['until'][$code] > $now,
		));

		return [
			'codes' => $codes,
			'until' => $this->termsOf($codes, $state['until']),
			'revision' => $state['revision'],
		];
	}

	/**
	 * Terms follow the order of the codes and exist only for codes in the list.
	 *
	 * @param string[] $codes
	 * @param mixed[] $terms
	 * @return array<array-key, int> a code of digits alone becomes an int key
	 */
	private function termsOf(array $codes, array $terms): array
	{
		$result = [];
		foreach ($codes as $code)
		{
			$term = $terms[$code] ?? null;
			if (is_int($term) && $term > 0)
			{
				$result[$code] = $term;
			}
		}

		return $result;
	}

	/**
	 * @template T of array
	 * @param callable(): T $action
	 * @return T
	 */
	private function withUserLock(int $userId, callable $action): array
	{
		$lockName = 'mobile:dismiss:' . $userId;
		if (!$this->connection->lock($lockName, 10))
		{
			throw new \RuntimeException('Could not lock dismissed codes for user.');
		}

		$this->connectionPool->useMasterOnly(true);
		try
		{
			return $action();
		}
		finally
		{
			try
			{
				$this->connection->unlock($lockName);
			}
			finally
			{
				$this->connectionPool->useMasterOnly(false);
			}
		}
	}

	/**
	 * Banner kept an option row per code in its own category. A late legacy row may appear after
	 * the list was created, so migration repeats whenever one is found. With no legacy row nothing is
	 * written: a missing list stays missing.
	 *
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}
	 */
	private function moveLegacyCodes(int $userId): array
	{
		$existing = $this->readStateAndLegacyPresence($userId)['state'];
		$rows = \CUserOptions::GetList(['ID' => 'ASC'], [
			'USER_ID' => $userId,
			'CATEGORY' => self::LEGACY_OPTION_CATEGORY,
			'COMMON' => 'N',
		]);

		// Expired codes free their places before the limit evicts a live one.
		$live = $existing !== null ? $this->withoutExpired($existing) : null;
		$codes = $live['codes'] ?? [];
		$seen = array_fill_keys($codes, true);
		$legacyIds = [];
		while ($row = $rows->Fetch())
		{
			$legacyIds[] = (int)$row['ID'];
			if (!unserialize($row['VALUE'], ['allowed_classes' => false]))
			{
				continue;
			}

			$code = DismissCode::normalize((string)$row['NAME']);
			if ($code !== null && !isset($seen[$code]))
			{
				$seen[$code] = true;
				$codes[] = $code;
			}
		}
		if ($legacyIds === [])
		{
			return $existing ?? self::emptyState();
		}

		$state = $this->save($userId, $codes, $live['until'] ?? [], ($existing['revision'] ?? 0) + 1);

		foreach (array_chunk($legacyIds, 500) as $ids)
		{
			$this->connection->queryExecute(
				'DELETE FROM b_user_option WHERE USER_ID = ' . $userId
				. " AND CATEGORY = '" . self::LEGACY_OPTION_CATEGORY . "' AND COMMON = 'N'"
				. ' AND ID IN (' . implode(',', $ids) . ')',
			);
		}

		// A name outside the code format invalidates both CUserOptions caches without touching a late code.
		$cacheKey = '~dismiss-cache-' . bin2hex(random_bytes(16));
		if (!\CUserOptions::DeleteOption(self::LEGACY_OPTION_CATEGORY, $cacheKey, false, $userId))
		{
			throw new \RuntimeException('Could not invalidate legacy dismissed codes cache.');
		}

		return $state;
	}

	/**
	 * A user who never closed a code has no row: the list reads empty at revision 0 and is stored with the
	 * first closure.
	 *
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}
	 */
	private static function emptyState(): array
	{
		return ['codes' => [], 'until' => [], 'revision' => 0];
	}

	/**
	 * @param string[] $codes
	 * @return string[]
	 */
	private function capToLimit(array $codes): array
	{
		return count($codes) > self::MAX_CODES ? array_slice($codes, -self::MAX_CODES) : $codes;
	}

	/**
	 * The option belongs to the user and main.UserOption.saveOptions lets them write it themselves,
	 * so the list is held to the contract of the reader as well as of the writer.
	 *
	 * @param mixed[] $stored
	 * @return string[]
	 */
	private function sanitize(array $stored): array
	{
		$codes = [];
		// Keyed lookup keeps the pass linear; the keys are not the result, since a numeric code would become an int.
		$seen = [];
		foreach ($stored as $value)
		{
			$code = is_string($value) ? DismissCode::normalize($value) : null;
			if ($code !== null && !isset($seen[$code]))
			{
				$seen[$code] = true;
				$codes[] = $code;
			}
		}

		return $this->capToLimit($codes);
	}

	/**
	 * \CUserOptions caches the whole category for an hour and a concurrent request cannot
	 * invalidate that copy, so a read-modify-write has to bypass it.
	 *
	 * @return array{state: array{codes: string[], until: array<array-key, int>, revision: int}|null, hasLegacy: bool}
	 */
	private function readStateAndLegacyPresence(int $userId): array
	{
		$rows = $this->connection->query(
			'SELECT UO.CATEGORY, UO.VALUE FROM b_user_option UO'
			. ' WHERE UO.USER_ID = ' . $userId . " AND UO.COMMON = 'N'"
			. " AND ((UO.CATEGORY = '" . self::OPTION_CATEGORY . "' AND UO.NAME = '" . self::OPTION_NAME . "')"
			. " OR UO.CATEGORY = '" . self::LEGACY_OPTION_CATEGORY . "')",
		);
		$state = null;
		$hasLegacy = false;
		while ($row = $rows->fetch())
		{
			if ($row['CATEGORY'] === self::LEGACY_OPTION_CATEGORY)
			{
				$hasLegacy = true;
				continue;
			}

			$state = $this->decode(unserialize($row['VALUE'], ['allowed_classes' => false]));
		}

		return ['state' => $state, 'hasLegacy' => $hasLegacy];
	}

	/**
	 * A state without terms, the early plain list and the list moved from banner keep every code
	 * for good, and so does an unusable term: closed is the safe side.
	 *
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}|null
	 */
	private function decode(mixed $stored): ?array
	{
		if (!is_array($stored))
		{
			return null;
		}

		if (array_key_exists('codes', $stored) && array_key_exists('revision', $stored))
		{
			$codes = $this->sanitize(is_array($stored['codes']) ? $stored['codes'] : []);

			return [
				'codes' => $codes,
				'until' => $this->termsOf($codes, is_array($stored['until'] ?? null) ? $stored['until'] : []),
				'revision' => is_int($stored['revision']) && $stored['revision'] >= 0 ? $stored['revision'] : 0,
			];
		}

		return ['codes' => $this->sanitize($stored), 'until' => [], 'revision' => 0];
	}
}
