<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tracking;

use Bitrix\Crm\V2\Internal\Entity\Tracking\CommunicationKind;
use Bitrix\Crm\V2\Internal\Entity\Tracking\PoolItem;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingAccessDeniedException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingPointInvalidException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingSourceRefusedException;
use Bitrix\Crm\V2\Internal\Integration\Voximplant\TelephonyLineGateway;
use Bitrix\Crm\V2\Internal\Repository\Tracking\DistributionRepository;
use Bitrix\Crm\V2\Internal\Repository\Tracking\PoolRepository;
use Bitrix\Main\SystemException;

/**
 * The pool of the numbers and the emails the distribution gives to the sources, as the screen crm.tracking.pool
 * shows it: the numbers of the inbound lines of the telephony first, in its order, then the own numbers by ID, each
 * with its use, then the own emails by ID. Unlike the screen, a value is listed once: a number of two lines, or a
 * line the screen also wrote as an own row, is one line.
 *
 * A value is normalized as the screen does it, but a wrong one is refused rather than ignored, and an added one over
 * 50 characters is refused rather than cut. Adding a value that is in the pool already, a line included, writes
 * nothing. Removing a line or a value an active source holds is refused, a value out of the pool is removed without
 * a change. The call tracker is not rebuilt: it reads the values of the sources, not the pool.
 *
 * A removal checks the distribution and removes the value under the named lock of the distribution and in one
 * transaction, so a parallel distribution of REST cannot give the value to a source in between.
 *
 * @internal
 */
final class PoolService
{
	private const PATH_ADD = 'fields.value';
	private const PATH_REMOVE = 'value';
	private const MAX_VALUE_LENGTH = 50;

	public function __construct(
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly PoolRepository $pool = new PoolRepository(),
		private readonly TelephonyLineGateway $lines = new TelephonyLineGateway(),
		private readonly DistributionRepository $distribution = new DistributionRepository(),
		private readonly SourceWriteCommit $commit = new SourceWriteCommit(),
	)
	{
	}

	/**
	 * @param CommunicationKind|null $kind null - the numbers, then the emails
	 * @return list<PoolItem> the page of the pool
	 * @throws TrackingAccessDeniedException
	 */
	public function list(int $userId, ?CommunicationKind $kind, int $limit, int $offset): array
	{
		$this->access->assertCanRead($userId);

		$entries = [];
		foreach ($kind === null ? CommunicationKind::cases() : [$kind] as $listedKind)
		{
			foreach ($this->readEntries($listedKind) as [$value, $isLine])
			{
				$entries[] = [$listedKind, $value, $isLine];
			}
		}

		return array_map(
			fn(array $entry): PoolItem => $this->toItem(...$entry),
			array_slice($entries, max($offset, 0), max($limit, 0)),
		);
	}

	/**
	 * The length is that of the normalized value: VALUE keeps at most 50 characters. Only an add checks it, a value
	 * over it is out of the pool for a removal.
	 *
	 * @return PoolItem the value as the pool keeps it
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingPointInvalidException a wrong value, a value over 50 characters after the normalization
	 * @throws SystemException
	 */
	public function add(int $userId, CommunicationKind $kind, string $value): PoolItem
	{
		$this->access->assertCanModify($userId);

		$value = self::toValidValue($kind, $value, self::PATH_ADD);
		if (mb_strlen($value) > self::MAX_VALUE_LENGTH)
		{
			throw self::valueTooLong();
		}
		$isLine = $this->isLine($kind, $value);
		if (!$isLine && !$this->pool->has($kind, $value))
		{
			$this->pool->add($kind, $value);
		}

		return $this->toItem($kind, $value, $isLine);
	}

	/**
	 * The value is checked and removed under the lock of the distribution, without a rebuild of the call tracker.
	 *
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingPointInvalidException a wrong value, a line, a value of an active source
	 * @throws TrackingSourceRefusedException Busy - a parallel request holds the lock of the distribution
	 * @throws SystemException
	 */
	public function remove(int $userId, CommunicationKind $kind, string $value): void
	{
		$this->access->assertCanModify($userId);

		$value = self::toValidValue($kind, $value, self::PATH_REMOVE);
		if ($this->isLine($kind, $value))
		{
			throw self::lineNotRemovable($value);
		}

		$this->commit->run(
			DistributionService::LOCK_CODE,
			fn() => $this->removeUndistributed($kind, $value),
			changesTracker: false,
		);
	}

	/**
	 * The values of the pool the distribution may give to the sources, without a check of the rights: the
	 * distribution checks them itself.
	 *
	 * @return list<string> the values of the kind, each once, in the order of the list
	 */
	public function values(CommunicationKind $kind): array
	{
		return array_map(static fn(array $entry): string => $entry[0], $this->readEntries($kind));
	}

	/**
	 * @return list<array{string, bool}> the values of the kind, each once, with whether it is a line
	 */
	private function readEntries(CommunicationKind $kind): array
	{
		$lines = $kind === CommunicationKind::Phone ? $this->lines->listInboundNumbers() : [];

		$entries = [];
		$listed = [];
		foreach ([[$lines, true], [$this->pool->listValues($kind), false]] as [$values, $isLine])
		{
			foreach ($values as $value)
			{
				if (!isset($listed[$value]))
				{
					$listed[$value] = true;
					$entries[] = [$value, $isLine];
				}
			}
		}

		return $entries;
	}

	private function toItem(CommunicationKind $kind, string $value, bool $isLine): PoolItem
	{
		$isUsed = $kind === CommunicationKind::Phone ? $this->pool->isUsed($value) : null;

		return new PoolItem($kind, $value, $isLine, $isUsed);
	}

	private function isLine(CommunicationKind $kind, string $value): bool
	{
		return $kind === CommunicationKind::Phone && in_array($value, $this->lines->listInboundNumbers(), true);
	}

	/**
	 * Runs under the lock of the distribution and in the transaction: what is checked here stays so until the
	 * removal is committed.
	 *
	 * @throws TrackingPointInvalidException a value of an active source
	 * @throws SystemException
	 */
	private function removeUndistributed(CommunicationKind $kind, string $value): void
	{
		if ($this->isDistributed($kind, $value))
		{
			throw self::distributedNotRemovable($kind, $value);
		}

		$this->pool->remove($kind, $value);
	}

	/**
	 * Whether an active source holds the value; the values of an archived one are not distributed.
	 */
	private function isDistributed(CommunicationKind $kind, string $value): bool
	{
		foreach ($this->distribution->activeValues($kind) as $values)
		{
			foreach ($values as $distributed)
			{
				if ($kind->normalize($distributed) === $value)
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @return string the normalized value
	 * @throws TrackingPointInvalidException
	 */
	private static function toValidValue(CommunicationKind $kind, string $value, string $path): string
	{
		$value = $kind->normalize($value);
		if (!$kind->isValid($value))
		{
			throw self::invalidValue($kind, $path);
		}

		return $value;
	}

	/**
	 * Created in this class, as every refusal of the pool: the phrase is looked up in the language file of the
	 * class that creates the exception.
	 */
	private static function invalidValue(CommunicationKind $kind, string $path): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(
			$path,
			match ($kind)
			{
				CommunicationKind::Phone => 'CRM_V2_TRACKING_POOL_PHONE_INVALID',
				CommunicationKind::Email => 'CRM_V2_TRACKING_POOL_EMAIL_INVALID',
			},
		);
	}

	/** Created in this class, see {@see self::invalidValue()}. */
	private static function valueTooLong(): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(
			self::PATH_ADD,
			'CRM_V2_TRACKING_POOL_VALUE_TOO_LONG',
			['#MAX#' => self::MAX_VALUE_LENGTH],
		);
	}

	/** Created in this class, see {@see self::invalidValue()}. */
	private static function lineNotRemovable(string $phone): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(
			self::PATH_REMOVE,
			'CRM_V2_TRACKING_POOL_LINE_NOT_REMOVABLE',
			['#PHONE#' => $phone],
		);
	}

	/** Created in this class, see {@see self::invalidValue()}. */
	private static function distributedNotRemovable(
		CommunicationKind $kind,
		string $value,
	): TrackingPointInvalidException
	{
		return match ($kind)
		{
			CommunicationKind::Phone => new TrackingPointInvalidException(
				self::PATH_REMOVE,
				'CRM_V2_TRACKING_POOL_PHONE_DISTRIBUTED',
				['#PHONE#' => $value],
			),
			CommunicationKind::Email => new TrackingPointInvalidException(
				self::PATH_REMOVE,
				'CRM_V2_TRACKING_POOL_EMAIL_DISTRIBUTED',
				['#EMAIL#' => $value],
			),
		};
	}
}
