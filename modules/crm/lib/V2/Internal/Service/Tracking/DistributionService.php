<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tracking;

use Bitrix\Crm\V2\Internal\Entity\Tracking\CommunicationKind;
use Bitrix\Crm\V2\Internal\Entity\Tracking\SourceDistribution;
use Bitrix\Crm\V2\Internal\Entity\Tracking\SourceRecord;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingAccessDeniedException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingCallTariffException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingPointInvalidException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingSourceRefusedException;
use Bitrix\Crm\V2\Internal\Integration\Bitrix24\CallTrackingTariffGateway;
use Bitrix\Crm\V2\Internal\Repository\Tracking\DistributionRepository;
use Bitrix\Crm\V2\Internal\Repository\Tracking\SourceRepository;
use Bitrix\Crm\V2\Internal\Repository\Tracking\SourceWriteRepository;
use Bitrix\Main\SystemException;

/**
 * The distribution of the numbers and the emails of the pool over the active sources, as the screen
 * crm.tracking.pool keeps it in the fields PHONE and EMAIL of the sources.
 *
 * Unlike the screen, which rewrites every active source, a write replaces the passed kind of the passed sources
 * alone; the other kind and the other sources stay, the values of an archived one included. A source is an active
 * stored record. A value is normalized as the screen does it, and both the pool and the values of the sources are
 * normalized before they are compared: legacy stored some of them as typed. By the outcome of the request a value
 * is at one active source at most, so a value moves between two sources in one request; a value two sources not
 * passed already share does not block the others. A wrong request is refused and nothing is written.
 *
 * The write runs under the named lock of the distribution, so parallel requests of REST see each other's outcome,
 * and the call tracker is rebuilt after every write that succeeds, an unchanged one included, as the screen does.
 * The tariff of the call tracking is asked after the rights and before the input.
 *
 * @internal
 */
final class DistributionService
{
	/** The code of the named lock of the distribution; a removal from the pool runs under it too. */
	public const LOCK_CODE = 'distribution';
	private const PATH_ITEMS = 'items';
	private const KEY_SOURCE_ID = 'sourceId';
	private const KEY_VALUES = 'values';

	public function __construct(
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly CallTrackingTariffGateway $tariff = new CallTrackingTariffGateway(),
		private readonly PoolService $pool = new PoolService(),
		private readonly DistributionRepository $distribution = new DistributionRepository(),
		private readonly SourceRepository $sources = new SourceRepository(),
		private readonly SourceWriteCommit $commit = new SourceWriteCommit(),
		private readonly SourceWriteRepository $writer = new SourceWriteRepository(),
	)
	{
	}

	/**
	 * @return list<SourceDistribution> the page of the active records of the sources, by ID, each with its numbers
	 * and emails
	 * @throws TrackingAccessDeniedException
	 */
	public function list(int $userId, int $limit, int $offset): array
	{
		$this->access->assertCanRead($userId);

		return $this->distribution->listActive($limit, $offset);
	}

	/**
	 * @param array $items the items as passed: a list of `{sourceId: int, values: list<string>}`; empty values take
	 * the kind off the source
	 * @return list<SourceDistribution> the passed sources in the order of the request, both kinds after the write
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingCallTariffException the tariff of the portal has no call tracking
	 * @throws TrackingPointInvalidException a wrong request; nothing is written
	 * @throws TrackingSourceRefusedException Busy - a parallel request holds the lock of the distribution
	 * @throws SystemException
	 */
	public function set(int $userId, CommunicationKind $kind, array $items): array
	{
		$this->access->assertCanModify($userId);
		if (!$this->tariff->isAvailable())
		{
			throw new TrackingCallTariffException();
		}

		$passed = self::toPassedValues($kind, $items);

		return $this->commit->run(self::LOCK_CODE, fn(): array => $this->write($kind, $passed));
	}

	/**
	 * Runs under the lock and in the transaction: what is checked here stays so until the write is committed.
	 *
	 * @param list<array{int, list<string>}> $passed
	 * @return list<SourceDistribution>
	 * @throws TrackingPointInvalidException
	 * @throws SystemException
	 */
	private function write(CommunicationKind $kind, array $passed): array
	{
		$records = $this->readActiveRecords($passed);
		$this->assertInPool($kind, $passed);
		$this->assertHeldOnce($kind, $passed);

		foreach ($passed as [$sourceId, $values])
		{
			$this->writer->replaceField($sourceId, $kind->fieldCode(), $values);
		}

		return array_map(
			static fn(SourceRecord $record): SourceDistribution => new SourceDistribution(
				$record->id,
				$record->fields[CommunicationKind::Phone->fieldCode()] ?? [],
				$record->fields[CommunicationKind::Email->fieldCode()] ?? [],
			),
			$this->sources->withFields($records),
		);
	}

	/**
	 * Reads the records of the passed sources with one query, without their fields: they are read once, after the
	 * write.
	 *
	 * @param list<array{int, list<string>}> $passed
	 * @return list<SourceRecord> the records of the passed sources, in their order, without their fields
	 * @throws TrackingPointInvalidException the first source of the request without a record or an archived one
	 */
	private function readActiveRecords(array $passed): array
	{
		$stored = $this->sources->listByIdsWithoutFields(array_column($passed, 0));

		$records = [];
		foreach ($passed as $index => [$sourceId])
		{
			$record = $stored[$sourceId] ?? null;
			if ($record === null)
			{
				throw self::sourceRefused($index, 'CRM_V2_TRACKING_DISTRIBUTION_SOURCE_NOT_FOUND', $sourceId);
			}
			if (!$record->isActive)
			{
				throw self::sourceRefused($index, 'CRM_V2_TRACKING_DISTRIBUTION_SOURCE_ARCHIVED', $sourceId);
			}

			$records[] = $record;
		}

		return $records;
	}

	/**
	 * @param list<array{int, list<string>}> $passed
	 * @throws TrackingPointInvalidException
	 */
	private function assertInPool(CommunicationKind $kind, array $passed): void
	{
		$pool = [];
		foreach ($this->pool->values($kind) as $value)
		{
			$pool[$kind->normalize($value)] = true;
		}

		foreach ($passed as $index => [, $values])
		{
			foreach ($values as $value)
			{
				if (!isset($pool[$value]))
				{
					throw self::outOfPool($kind, $index, $value);
				}
			}
		}
	}

	/**
	 * By the outcome of the request a value is at one active source at most: the sources not passed keep their
	 * values, the passed ones take theirs. A value is refused at the later of the two sources that would hold it.
	 *
	 * @param list<array{int, list<string>}> $passed
	 * @throws TrackingPointInvalidException
	 */
	private function assertHeldOnce(CommunicationKind $kind, array $passed): void
	{
		$passedIds = array_fill_keys(array_column($passed, 0), true);

		$holders = [];
		foreach ($this->distribution->activeValues($kind) as $sourceId => $values)
		{
			if (isset($passedIds[$sourceId]))
			{
				continue;
			}
			foreach ($values as $value)
			{
				$holders[$kind->normalize($value)][$sourceId] = true;
			}
		}

		foreach ($passed as $index => [$sourceId, $values])
		{
			foreach ($values as $value)
			{
				$holderId = array_key_first($holders[$value] ?? []);
				if ($holderId !== null)
				{
					throw self::heldTwice($kind, $index, $value, $holderId);
				}
			}
			foreach ($values as $value)
			{
				$holders[$value][$sourceId] = true;
			}
		}
	}

	/**
	 * @return list<array{int, list<string>}> each passed source with its values normalized, each value once, in the
	 * order of the items
	 * @throws TrackingPointInvalidException
	 */
	private static function toPassedValues(CommunicationKind $kind, array $items): array
	{
		if ($items === [] || !array_is_list($items))
		{
			throw new TrackingPointInvalidException(self::PATH_ITEMS, 'CRM_V2_TRACKING_DISTRIBUTION_ITEMS_EMPTY');
		}

		$passed = [];
		$passedIds = [];
		foreach ($items as $index => $item)
		{
			$sourceId = is_array($item) ? ($item[self::KEY_SOURCE_ID] ?? null) : null;
			if (!is_int($sourceId) || $sourceId <= 0)
			{
				throw self::sourceIdInvalid($index);
			}
			if (isset($passedIds[$sourceId]))
			{
				throw self::sourceRefused($index, 'CRM_V2_TRACKING_DISTRIBUTION_SOURCE_REPEATED', $sourceId);
			}
			$passedIds[$sourceId] = true;

			$passed[] = [$sourceId, self::toValues($kind, $item[self::KEY_VALUES] ?? null, $index)];
		}

		return $passed;
	}

	/**
	 * @return list<string> the values normalized, each once, in the order passed
	 * @throws TrackingPointInvalidException not a list of strings or a wrong value
	 */
	private static function toValues(CommunicationKind $kind, mixed $values, int $index): array
	{
		if (!is_array($values) || !array_is_list($values))
		{
			throw self::valuesNotList($kind, $index);
		}

		$normalized = [];
		foreach ($values as $value)
		{
			if (!is_string($value))
			{
				throw self::valuesNotList($kind, $index);
			}

			$value = $kind->normalize($value);
			if (!$kind->isValid($value))
			{
				throw self::invalidValue($kind, $index);
			}
			$normalized[$value] = $value;
		}

		return array_values($normalized);
	}

	private static function sourceIdPath(int $index): string
	{
		return self::PATH_ITEMS . '.' . $index . '.' . self::KEY_SOURCE_ID;
	}

	private static function valuesPath(int $index): string
	{
		return self::PATH_ITEMS . '.' . $index . '.' . self::KEY_VALUES;
	}

	/**
	 * Created in this class, as every refusal of the distribution: the phrase is looked up in the language file of
	 * the class that creates the exception.
	 */
	private static function sourceIdInvalid(int $index): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(
			self::sourceIdPath($index),
			'CRM_V2_TRACKING_DISTRIBUTION_SOURCE_ID_INVALID',
		);
	}

	/** Created in this class, see {@see self::sourceIdInvalid()}. */
	private static function sourceRefused(int $index, string $phraseCode, int $sourceId): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(self::sourceIdPath($index), $phraseCode, ['#SOURCE_ID#' => $sourceId]);
	}

	/** Created in this class, see {@see self::sourceIdInvalid()}. */
	private static function valuesNotList(CommunicationKind $kind, int $index): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(
			self::valuesPath($index),
			match ($kind)
			{
				CommunicationKind::Phone => 'CRM_V2_TRACKING_DISTRIBUTION_PHONES_NOT_LIST',
				CommunicationKind::Email => 'CRM_V2_TRACKING_DISTRIBUTION_EMAILS_NOT_LIST',
			},
		);
	}

	/** Created in this class, see {@see self::sourceIdInvalid()}. */
	private static function invalidValue(CommunicationKind $kind, int $index): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(
			self::valuesPath($index),
			match ($kind)
			{
				CommunicationKind::Phone => 'CRM_V2_TRACKING_DISTRIBUTION_PHONE_INVALID',
				CommunicationKind::Email => 'CRM_V2_TRACKING_DISTRIBUTION_EMAIL_INVALID',
			},
		);
	}

	/** Created in this class, see {@see self::sourceIdInvalid()}. */
	private static function outOfPool(CommunicationKind $kind, int $index, string $value): TrackingPointInvalidException
	{
		return match ($kind)
		{
			CommunicationKind::Phone => new TrackingPointInvalidException(
				self::valuesPath($index),
				'CRM_V2_TRACKING_DISTRIBUTION_PHONE_NOT_IN_POOL',
				['#PHONE#' => $value],
			),
			CommunicationKind::Email => new TrackingPointInvalidException(
				self::valuesPath($index),
				'CRM_V2_TRACKING_DISTRIBUTION_EMAIL_NOT_IN_POOL',
				['#EMAIL#' => $value],
			),
		};
	}

	/** Created in this class, see {@see self::sourceIdInvalid()}. */
	private static function heldTwice(
		CommunicationKind $kind,
		int $index,
		string $value,
		int $holderId,
	): TrackingPointInvalidException
	{
		return match ($kind)
		{
			CommunicationKind::Phone => new TrackingPointInvalidException(
				self::valuesPath($index),
				'CRM_V2_TRACKING_DISTRIBUTION_PHONE_TAKEN',
				['#PHONE#' => $value, '#SOURCE_ID#' => $holderId],
			),
			CommunicationKind::Email => new TrackingPointInvalidException(
				self::valuesPath($index),
				'CRM_V2_TRACKING_DISTRIBUTION_EMAIL_TAKEN',
				['#EMAIL#' => $value, '#SOURCE_ID#' => $holderId],
			),
		};
	}
}
