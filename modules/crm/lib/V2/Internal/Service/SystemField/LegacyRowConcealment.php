<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The cut of a row of a record before anything is assembled out of it for a reader: the caption of a result
 * of a search, the description and the image of an item of a selector, the heading put in place of an empty
 * title. One point for the surfaces that read a record by a query of their own and write the answer by hand.
 *
 * The keys are the ones of the legacy dictionary, which carries the aliases of a row as well, so the title of
 * the company of a deal goes together with its company. The values are emptied and the keys stay: the
 * assembly reads them directly.
 *
 * The answer is remembered for as long as the service of the availability keeps the memory it is derived
 * from, so a list costs one reading of the settings per pair of an entity type and a pipeline and none per
 * row. Administrators are released by the service of the availability; with the switch off nothing is closed
 * and the storage is not asked.
 *
 * @internal
 */
final class LegacyRowConcealment
{
	private const ALL_PIPELINES = 'all';

	/** @var array<string, array<string, true>> */
	private static array $closedRowKeysMemory = [];
	private static ?int $closedRowKeysGeneration = null;

	private const MODE_NOBODY = 'whole';
	private const MODE_EVERYBODY = 'everybody';

	/**
	 * Whom the builders running now build their texts for, the innermost last: nobody in particular
	 * ({@see self::forNoReader()}), everybody who listens ({@see self::forUnknownReader()}) or the one a message
	 * is addressed to ({@see self::forReader()}).
	 *
	 * @var list<int|string>
	 */
	private static array $headingModes = [];

	/** Whether something was found closed to the reader not known since {@see self::takeNoteOfEverybody()}. */
	private static bool $isClosedToEverybodyNoted = false;

	/**
	 * `null` for the pipeline means the record carries none and asks for the union over the pipelines of the
	 * entity type, which closes at least as much.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public function withoutClosedValues(array $row, int $entityTypeId, ?int $categoryId, int $readerId): array
	{
		foreach ($this->closedRowKeys($entityTypeId, $categoryId, $readerId) as $key => $isClosed)
		{
			if (array_key_exists($key, $row))
			{
				$row[$key] = '';
			}
		}

		return $row;
	}

	/**
	 * The rows of one entity type, every row cut by the pipeline it names itself.
	 *
	 * @param array<int|string, array<string, mixed>> $rows
	 * @return array<int|string, array<string, mixed>>
	 */
	public function withoutClosedValuesOfRows(
		array $rows,
		int $entityTypeId,
		int $readerId,
		string $categoryKey = 'CATEGORY_ID',
	): array
	{
		$this->readPipelines($entityTypeId, array_column($rows, $categoryKey), $readerId);
		foreach ($rows as $index => $row)
		{
			$categoryId = isset($row[$categoryKey]) ? (int)$row[$categoryKey] : null;
			$rows[$index] = $this->withoutClosedValues($row, $entityTypeId, $categoryId, $readerId);
		}

		return $rows;
	}

	/**
	 * The rules of the pipelines of the rows a loop is about to cut one by one, read at once
	 * ({@see AvailabilityService::readRulesOfPipelines()}): the rows of a page of different pipelines then cost one
	 * read of the rules, not one per pipeline met (review note 914200). `null` stands for every pipeline of the entity
	 * type, for a loop that does not know the pipelines of its rows before it cuts them;
	 * {@see self::withoutClosedValuesOfRows()} reads the pipelines of its rows by itself.
	 *
	 * @param array<int|string|null>|null $categoryIds
	 */
	public function readPipelines(int $entityTypeId, ?array $categoryIds, int $readerId): void
	{
		if (!EntityType::isValid($entityTypeId) || $categoryIds === [])
		{
			return;
		}

		ServiceLocator::getInstance()->get(AvailabilityService::class)->readRulesOfPipelines(
			EntityType::fromId($entityTypeId),
			$categoryIds,
			$readerId,
		);
	}

	/**
	 * @return array<string, true>
	 */
	public function closedRowKeys(int $entityTypeId, ?int $categoryId, int $readerId): array
	{
		if (!EntityType::isValid($entityTypeId))
		{
			return [];
		}

		$generation = AvailabilityService::memoryGeneration();
		if (self::$closedRowKeysGeneration !== $generation)
		{
			self::$closedRowKeysMemory = [];
			self::$closedRowKeysGeneration = $generation;
		}

		$isEnabled = (new SystemFieldFeature())->isAvailabilityEnabled();
		$key = $entityTypeId
			. '|' . ($categoryId ?? self::ALL_PIPELINES)
			. '|' . $readerId
			. '|' . ($isEnabled ? 'Y' : 'N')
		;
		if (!isset(self::$closedRowKeysMemory[$key]))
		{
			$closedNames = (new LegacySurfaceGuard())->unavailableNames(
				EntityType::fromId($entityTypeId),
				$categoryId === null ? null : [$categoryId],
				$readerId,
				NameDictionary::Legacy,
			);
			self::$closedRowKeysMemory[$key] = array_fill_keys($closedNames, true);
		}

		return self::$closedRowKeysMemory[$key];
	}

	/**
	 * The types of a multifield closed to the reader in one pipeline of the entity type, for a surface that
	 * reads the communications of its rows by a query of its own.
	 *
	 * @return array<string, true>
	 */
	public function closedMultifieldTypeIds(int $entityTypeId, ?int $categoryId, int $readerId): array
	{
		if (!EntityType::isValid($entityTypeId))
		{
			return [];
		}

		return array_fill_keys(
			ServiceLocator::getInstance()->get(MultifieldAvailability::class)->unavailableTypeIds(
				EntityType::fromId($entityTypeId),
				$categoryId === null ? null : [$categoryId],
				$readerId,
			),
			true,
		);
	}

	/**
	 * Whether a part of a heading is closed to the one the hit is served to. A heading is built for the current
	 * user wherever it is shown; a hit without a user (an agent, a console) and a text built inside
	 * {@see self::forNoReader()} have no reader, and nothing is closed to nobody: such a text is stored or
	 * sent, and a part cut out of it would be lost to everyone. A text built inside
	 * {@see self::forUnknownReader()} is read by everybody who listens: a part that carries a setting in any
	 * pipeline is closed in it, whoever serves the hit. A text built inside {@see self::forReader()} is read by
	 * the one named there and by nobody else. The innermost builder decides.
	 */
	public function isClosedInHeading(int $entityTypeId, ?int $categoryId, string $key): bool
	{
		$mode = self::headingMode();
		if ($mode === self::MODE_NOBODY)
		{
			return false;
		}

		if ($mode === self::MODE_EVERYBODY)
		{
			$isClosed = isset($this->closedRowKeys($entityTypeId, null, LegacyHistoryGuard::READER_UNKNOWN)[$key]);
			if ($isClosed)
			{
				self::noteClosedToEverybody();
			}

			return $isClosed;
		}

		$readerId = is_int($mode) ? $mode : (int)Container::getInstance()->getContext()->getUserId();
		if ($readerId <= 0)
		{
			return false;
		}

		return isset($this->closedRowKeys($entityTypeId, $categoryId, $readerId)[$key]);
	}

	/**
	 * What tells apart the headings one hit builds: the reader - the one of the hit or the one a message is
	 * addressed to, nobody inside {@see self::forNoReader()}, everybody inside {@see self::forUnknownReader()}.
	 * A memory of headings is keyed by it, so a whole heading is not handed to a reader and a cut one is not
	 * kept.
	 */
	public static function headingMemoryKey(): string
	{
		$mode = self::headingMode();

		return (string)($mode ?? (int)Container::getInstance()->getContext()->getUserId());
	}

	private static function headingMode(): int|string|null
	{
		return self::$headingModes === [] ? null : self::$headingModes[array_key_last(self::$headingModes)];
	}

	/**
	 * @template T
	 * @param \Closure(): T $build
	 * @return T
	 */
	private static function inHeadingMode(int|string $mode, \Closure $build): mixed
	{
		self::$headingModes[] = $mode;
		try
		{
			return $build();
		}
		finally
		{
			array_pop(self::$headingModes);
		}
	}

	/**
	 * Runs the builder of a text sent to one reader who is not the one the hit is served to - a notification of
	 * the responsible, of the one mentioned. Headings come out the way that reader sees them. An addressee
	 * without an identifier is not known: the text is built as for everybody.
	 *
	 * @template T
	 * @param \Closure(): T $build
	 * @return T
	 */
	public static function forReader(int $readerId, \Closure $build): mixed
	{
		return self::inHeadingMode($readerId > 0 ? $readerId : self::MODE_EVERYBODY, $build);
	}

	/**
	 * Runs the builder of a message everybody who listens reads - a push of the timeline. The one who serves the
	 * hit is its author and not its reader, so the headings come out without every part that carries a setting.
	 *
	 * @template T
	 * @param \Closure(): T $build
	 * @return T
	 */
	public static function forUnknownReader(\Closure $build): mixed
	{
		return self::inHeadingMode(self::MODE_EVERYBODY, $build);
	}

	/**
	 * Called where a message of everybody meets a field that carries a setting: what the message says of such
	 * a field is what the most restricted reader may see, and a reader the field is open to has to read the
	 * record anew, as itself.
	 */
	public static function noteClosedToEverybody(): void
	{
		self::$isClosedToEverybodyNoted = true;
	}

	/**
	 * Whether anything was noted since the last call - asked by the sender of a message once it is built, and
	 * by its builder before it starts, to drop what an earlier message left.
	 */
	public static function takeNoteOfEverybody(): bool
	{
		$isNoted = self::$isClosedToEverybodyNoted;
		self::$isClosedToEverybodyNoted = false;

		return $isNoted;
	}

	/**
	 * Runs the builder of a text that is kept or sent and not shown to the current user: the name of a record
	 * in the recycle bin, a line of the history, a notification of somebody else. Headings come out whole.
	 *
	 * @template T
	 * @param \Closure(): T $build
	 * @return T
	 */
	public static function forNoReader(\Closure $build): mixed
	{
		return self::inHeadingMode(self::MODE_NOBODY, $build);
	}
}
