<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\V2\Public\Entity\Item\Interface\HasMultifieldsInterface;
use Bitrix\Crm\V2\Public\Provider\Item\AccessMode;
use Bitrix\Crm\V2\Public\Provider\Item\CompanyProvider;
use Bitrix\Crm\V2\Public\Provider\Item\ContactProvider;
use Bitrix\Crm\V2\Public\Provider\Item\Param\ItemFilter;
use Bitrix\Crm\V2\Public\Provider\Item\Param\ItemSelect;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

/**
 * Names of CRM clients, companies and contacts, and the search of the clients by name, read with the CRM permissions
 * of the user: a client the user cannot read does not come back at all.
 */
class ClientReader
{
	public const TYPE_COMPANY = 'company';
	public const TYPE_CONTACT = 'contact';
	public const ID_BATCH = 1000;

	private const COMPANY_SELECT = ['title'];
	private const CONTACT_SELECT = ['name', 'secondName', 'lastName'];
	private const LIKE_SPECIAL = ['\\', '%', '_'];
	private const LIKE_ESCAPED = ['\\\\', '\\%', '\\_'];

	/**
	 * Returns the names of the clients of one type that the user can read in CRM.
	 *
	 * @param int $userId
	 * @param string $type {@see self::TYPE_COMPANY} or {@see self::TYPE_CONTACT}; any other type has no clients
	 * @param int[] $ids
	 * @return array<int, string> client id => name; clients the user cannot read and clients that are gone are
	 *     absent
	 */
	public function names(int $userId, string $type, array $ids): array
	{
		$ids = $this->normalizeIds($ids);
		if ($ids === [] || !Loader::includeModule('crm'))
		{
			return [];
		}

		$provider = $this->provider($type);
		if ($provider === null)
		{
			return [];
		}

		$items = $provider
			->withAccessCheck($userId, AccessMode::Filter)
			->getByIds($ids, $type === self::TYPE_COMPANY ? self::COMPANY_SELECT : self::CONTACT_SELECT)
		;

		$names = [];
		foreach ($items as $item)
		{
			$names[(int)$item->getId()] = $item->getCaption();
		}

		return $names;
	}

	/**
	 * Finds among the given clients of one type those that the user can read in CRM and whose name may hold the text:
	 * a company whose title holds it, a contact with each word of it in the last name, the name or the second name.
	 * The database compares the case as LIKE does, and only the identifiers are read, row by row and in batches of
	 * {@see self::ID_BATCH} clients; a contact found by the words may still not hold the text in its full name, which
	 * {@see self::names()} gives.
	 *
	 * @param string $type {@see self::TYPE_COMPANY} or {@see self::TYPE_CONTACT}; any other type has no clients
	 * @param int[] $ids the clients to search among
	 * @return list<int> client ids, unordered
	 */
	public function idsByName(int $userId, string $type, string $text, array $ids): array
	{
		$text = trim($text);
		$ids = $this->normalizeIds($ids);
		if ($text === '' || $ids === [] || !Loader::includeModule('crm'))
		{
			return [];
		}

		[$provider, $fields, $words] = match ($type)
		{
			self::TYPE_COMPANY => [new CompanyProvider(), ['title'], [$text]],
			self::TYPE_CONTACT => [
				new ContactProvider(),
				['lastName', 'name', 'secondName'],
				preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [],
			],
			default => [null, [], []],
		};
		if ($provider === null || $words === [])
		{
			return [];
		}

		$provider = $provider->withAccessCheck($userId, AccessMode::Filter);
		$found = [];
		foreach (array_chunk($ids, self::ID_BATCH) as $chunk)
		{
			$filter = Query::filter()->whereIn('id', $chunk);
			foreach ($words as $word)
			{
				$pattern = '%' . str_replace(self::LIKE_SPECIAL, self::LIKE_ESCAPED, $word) . '%';
				$anyField = Query::filter();
				$anyField->logic(ConditionTree::LOGIC_OR);
				foreach ($fields as $field)
				{
					$anyField->whereLike($field, $pattern);
				}
				$filter->where($anyField);
			}

			$query = $provider->createIdQuery(new ItemFilter($filter));
			if ($query === null)
			{
				continue;
			}

			$rows = $query->exec();
			while ($row = $rows->fetch())
			{
				$found[(int)$row['ID']] = true;
			}
		}

		return array_keys($found);
	}

	/**
	 * @param array<int|string> $ids
	 * @return array<int, string>
	 */
	public function phones(int $userId, string $type, array $ids): array
	{
		$ids = $this->normalizeIds($ids);
		if ($ids === [] || !Loader::includeModule('crm'))
		{
			return [];
		}

		$provider = $this->provider($type);
		if ($provider === null)
		{
			return [];
		}

		$items = $provider
			->withAccessCheck($userId, AccessMode::Filter)
			->getByIds($ids, (new ItemSelect('id'))->withPhones())
		;

		$phones = [];
		foreach ($items as $item)
		{
			$phone = $item instanceof HasMultifieldsInterface ? $this->firstPhone($item) : null;
			if ($phone !== null)
			{
				$phones[(int)$item->getId()] = $phone;
			}
		}

		return $phones;
	}

	/**
	 * @param array<int|string> $ids
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));
	}

	private function provider(string $type): CompanyProvider|ContactProvider|null
	{
		return match ($type)
		{
			self::TYPE_COMPANY => new CompanyProvider(),
			self::TYPE_CONTACT => new ContactProvider(),
			default => null,
		};
	}

	private function firstPhone(HasMultifieldsInterface $item): ?string
	{
		foreach ($item->getPhones()?->getAll() ?? [] as $phone)
		{
			$value = trim($phone->getValue());
			if ($value !== '')
			{
				return $value;
			}
		}

		return null;
	}
}
