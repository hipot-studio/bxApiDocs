<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\BaseTable;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BaseMode;

/**
 * The bases the zones send their drivers from. The repository neither validates nor opens a transaction: both belong
 * to the command that writes. It does not touch the zones that point at a base: {@see ZoneRepository} binds them.
 *
 * @phpstan-type StoredBase array{
 *     id: int,
 *     title: string,
 *     address: ?string,
 *     latitude: float,
 *     longitude: float,
 *     mode: BaseMode,
 * }
 */
class BaseRepository
{
	private const COLUMNS = ['ID', 'TITLE', 'ADDRESS', 'LATITUDE', 'LONGITUDE', 'MODE'];

	/**
	 * @return array<int, StoredBase> base id => base, by identifier
	 */
	public function listAll(): array
	{
		return $this->read(null);
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, StoredBase> base id => base; the unknown identifiers are left out
	 */
	public function byIds(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));

		return $ids === [] ? [] : $this->read($ids);
	}

	/**
	 * Lock the selected bases in primary-key order until the caller commits its transaction.
	 *
	 * @param list<int> $ids
	 * @return array<int, BaseMode> current mode by base id
	 */
	public function lockModes(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$query = BaseTable::query()
			->setSelect(['ID', 'MODE'])
			->whereIn('ID', $ids)
			->setOrder(['ID' => 'ASC'])
		;
		$rows = BaseTable::getEntity()->getConnection()->query($query->getQuery() . ' FOR UPDATE');
		$modes = [];
		while ($row = $rows->fetch())
		{
			$modes[(int)$row['ID']] = BaseMode::tryFrom((string)$row['MODE']) ?? BaseMode::Start;
		}

		return $modes;
	}

	/**
	 * @return int identifier of the base
	 * @throws PersistenceException
	 */
	public function add(
		string $title,
		?string $address,
		float $latitude,
		float $longitude,
		BaseMode $mode,
		int $createdBy,
	): int
	{
		$result = BaseTable::add([
			'TITLE' => $title,
			'ADDRESS' => $address,
			'LATITUDE' => $latitude,
			'LONGITUDE' => $longitude,
			'MODE' => $mode->value,
			'CREATED_BY' => $createdBy,
		]);
		$this->check($result, 'add the base');

		return (int)$result->getId();
	}

	/**
	 * Writes only the given fields; the others stay as stored.
	 *
	 * @param array{
	 *     title?: string,
	 *     address?: ?string,
	 *     latitude?: float,
	 *     longitude?: float,
	 *     mode?: BaseMode,
	 * } $fields
	 * @throws PersistenceException
	 */
	public function update(int $id, array $fields): void
	{
		$row = [];
		if (array_key_exists('title', $fields))
		{
			$row['TITLE'] = $fields['title'];
		}
		if (array_key_exists('address', $fields))
		{
			$row['ADDRESS'] = $fields['address'];
		}
		if (array_key_exists('latitude', $fields))
		{
			$row['LATITUDE'] = $fields['latitude'];
		}
		if (array_key_exists('longitude', $fields))
		{
			$row['LONGITUDE'] = $fields['longitude'];
		}
		if (array_key_exists('mode', $fields))
		{
			$row['MODE'] = $fields['mode']->value;
		}

		if ($row === [])
		{
			return;
		}

		$row['DATE_UPDATE'] = new DateTime();
		$this->check(BaseTable::update($id, $row), 'update the base ' . $id);
	}

	/**
	 * A base that is not stored is no error.
	 *
	 * @throws PersistenceException
	 */
	public function delete(int $id): void
	{
		$this->check(BaseTable::delete($id), 'delete the base ' . $id);
	}

	/**
	 * @param list<int>|null $ids null reads every base
	 * @return array<int, StoredBase>
	 */
	private function read(?array $ids): array
	{
		$query = BaseTable::query()->setSelect(self::COLUMNS)->setOrder(['ID' => 'ASC']);
		if ($ids !== null)
		{
			$query->whereIn('ID', $ids);
		}

		$bases = [];
		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$id = (int)$row['ID'];
			$bases[$id] = [
				'id' => $id,
				'title' => (string)$row['TITLE'],
				'address' => $row['ADDRESS'] === null ? null : (string)$row['ADDRESS'],
				'latitude' => (float)$row['LATITUDE'],
				'longitude' => (float)$row['LONGITUDE'],
				'mode' => BaseMode::tryFrom((string)$row['MODE']) ?? BaseMode::Start,
			];
		}

		return $bases;
	}

	/**
	 * @throws PersistenceException
	 */
	private function check(Result $result, string $action): void
	{
		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Cannot ' . $action . ': ' . implode('; ', $result->getErrorMessages()),
				errors: $result->getErrors(),
			);
		}
	}
}
