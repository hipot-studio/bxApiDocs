<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Tracking;

use Bitrix\Crm\Tracking\Internals\SiteTable;
use Bitrix\Crm\V2\Internal\Entity\Tracking\TrackingSite;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\SystemException;

/**
 * The external sites of the end-to-end analytics in the table the editor and the call tracker of legacy read:
 * the flags are Y/N, the numbers and the emails are serialized lists.
 *
 * The rows are read without the cache of the ORM and written through the ORM, so the cache the readers of legacy
 * keep is reset by every write. The static caches of SiteTable::getSiteIdByHost() and getHostBySiteId() are not
 * used: they would answer the state of the first read of the process.
 *
 * @internal
 */
final class SiteRepository
{
	private const SELECT = [
		'ID',
		'HOST',
		'ADDRESS',
		'ACTIVE',
		'IS_INSTALLED',
		'PHONES',
		'EMAILS',
		'REPLACE_TEXT',
		'ENRICH_TEXT',
		'RESOLVE_DUPLICATES',
	];

	/**
	 * @return list<TrackingSite> the page of the sites, active or not, by ID
	 */
	public function list(int $limit, int $offset): array
	{
		$rows =
			SiteTable::query()
				->setSelect(self::SELECT)
				->setOrder(['ID' => 'ASC'])
				->setLimit($limit)
				->setOffset($offset)
				->exec()
		;

		$sites = [];
		while ($row = $rows->fetch())
		{
			$sites[] = self::toSite($row);
		}

		return $sites;
	}

	public function get(int $id): ?TrackingSite
	{
		$row =
			SiteTable::query()
				->setSelect(self::SELECT)
				->where('ID', $id)
				->fetch()
		;

		return $row ? self::toSite($row) : null;
	}

	/**
	 * Whether another site has the host, active or not - the uniqueness the ORM checks on a write.
	 */
	public function isHostTaken(string $host, int $exceptId): bool
	{
		$row =
			SiteTable::query()
				->setSelect(['ID'])
				->where('HOST', $host)
				->whereNot('ID', $exceptId)
				->setLimit(1)
				->fetch()
		;

		return (bool)$row;
	}

	/**
	 * @param array<string, mixed> $row the values of the columns
	 * @return int the ID of the site
	 * @throws SystemException
	 */
	public function add(array $row): int
	{
		$result = SiteTable::add($row);
		self::assertWritten($result, 'add');

		return (int)$result->getId();
	}

	/**
	 * @param array<string, mixed> $row the values of the columns to change
	 * @throws SystemException
	 */
	public function update(int $id, array $row): void
	{
		self::assertWritten(SiteTable::update($id, $row), 'update');
	}

	/**
	 * @return bool false - there is no such site
	 * @throws SystemException
	 */
	public function delete(int $id): bool
	{
		$row =
			SiteTable::query()
				->setSelect(['ID'])
				->where('ID', $id)
				->fetch()
		;
		if (!$row)
		{
			return false;
		}

		self::assertWritten(SiteTable::delete($id), 'delete');

		return true;
	}

	/**
	 * @throws SystemException
	 */
	private static function assertWritten(Result $result, string $operation): void
	{
		if (!$result->isSuccess())
		{
			throw new SystemException(
				"Failed to {$operation} the external site of tracking: " . implode('; ', $result->getErrorMessages()),
			);
		}
	}

	private static function toSite(array $row): TrackingSite
	{
		return new TrackingSite(
			id: (int)$row['ID'],
			host: (string)$row['HOST'],
			address: (string)$row['ADDRESS'],
			isActive: self::isYes($row['ACTIVE']),
			isInstalled: self::isYes($row['IS_INSTALLED']),
			phones: self::toList($row['PHONES']),
			emails: self::toList($row['EMAILS']),
			replaceText: self::isYes($row['REPLACE_TEXT']),
			enrichText: self::isYes($row['ENRICH_TEXT']),
			resolveDuplicates: self::isYes($row['RESOLVE_DUPLICATES']),
		);
	}

	private static function isYes(mixed $value): bool
	{
		return $value === 'Y' || $value === true;
	}

	/**
	 * @return list<string> a stored list, or an empty one when nothing is stored
	 */
	private static function toList(mixed $value): array
	{
		return is_array($value) ? array_values(array_map('strval', $value)) : [];
	}
}
