<?php

declare(strict_types=1);

namespace Bitrix\AI\Limiter\Grant;

use Bitrix\AI\Facade\Bitrix24;
use Bitrix\AI\Model\MonthlyPoolGrantTable;
use Bitrix\Main\Type\DateTime;
use Closure;
use RuntimeException;

/**
 * Stores the grant of a monthly pool period.
 *
 * It takes no lock of its own: a write runs inside the lock of the shared monthly pool, which the caller
 * already holds (a nested lock releases the outer one on MySQL 5.6).
 */
class MonthlyPoolGrantRepository
{
	private readonly MonthlyPoolGrantRule $rule;
	private readonly Closure $licenseTypeProvider;

	/**
	 * @param class-string<MonthlyPoolGrantTable> $grantClass Data class of the grant table.
	 * @param Closure|null $licenseTypeProvider Returns the license type stored with a changed grant.
	 */
	public function __construct(
		private readonly string $grantClass = MonthlyPoolGrantTable::class,
		?Closure $licenseTypeProvider = null,
	)
	{
		$this->rule = new MonthlyPoolGrantRule();
		$this->licenseTypeProvider = $licenseTypeProvider
			?? static fn(): ?string => Bitrix24::getLicenseType();
	}

	public function find(string $period): ?MonthlyPoolGrant
	{
		$class = $this->grantClass;
		$row = $class::getByPrimary($period, ['select' => ['BASE', 'MAX_RANK']])->fetch();

		return $row ? new MonthlyPoolGrant((int)$row['BASE'], (int)$row['MAX_RANK']) : null;
	}

	/**
	 * Writes the grant of the period. Must run inside the lock of the shared monthly pool.
	 *
	 * @param string $period Period code, 'Y-m'.
	 * @param MonthlyPoolGrant $grant
	 * @param string|null $licenseType License type of the edition that reached the grant.
	 * @return void
	 * @throws RuntimeException If the grant is not written.
	 */
	public function save(string $period, MonthlyPoolGrant $grant, ?string $licenseType): void
	{
		$class = $this->grantClass;
		$fields = [
			'BASE' => $grant->base,
			'MAX_RANK' => $grant->maxRank,
			'LICENSE_TYPE' => $licenseType === null ? null : mb_substr($licenseType, 0, 64),
			'DATE_MODIFY' => new DateTime(),
		];

		// The pool lock serializes the writers, so the row cannot appear between the read and the insert.
		// An insert of a row that is there anyway fails on the primary key and aborts the write.
		$result = $class::getByPrimary($period, ['select' => ['PERIOD']])->fetch()
			? $class::update($period, $fields)
			: $class::add(['PERIOD' => $period] + $fields);

		if (!$result->isSuccess())
		{
			throw new RuntimeException('Unable to persist the monthly pool grant.');
		}
	}

	/**
	 * Returns the usage of the period to compare with the quota of the current edition.
	 *
	 * With $persist the changed grant is written, so the caller must hold the lock of the shared monthly pool;
	 * without it nothing is written.
	 *
	 * @param string $period Period code, 'Y-m'.
	 * @param int $rank Rank of the current edition.
	 * @param int $total Current pool total of the period.
	 * @param bool $persist Whether to write a changed grant.
	 * @return int
	 */
	public function effectiveUsage(string $period, int $rank, int $total, bool $persist): int
	{
		$row = $this->find($period);
		$grant = $this->rule->apply($row, $rank, $total);
		if ($persist && !$grant->equals($row))
		{
			$this->save($period, $grant, ($this->licenseTypeProvider)());
		}

		return $this->rule->effectiveUsage($grant, $rank, $total);
	}
}
