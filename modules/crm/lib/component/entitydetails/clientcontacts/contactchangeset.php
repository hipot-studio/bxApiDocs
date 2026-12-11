<?php

namespace Bitrix\Crm\Component\EntityDetails\ClientContacts;

/**
 * The explicit changes of the contacts of the block "Client" sent with a save in the mode of the window:
 * CLIENT_DATA.CONTACT_CHANGES = {"removed": [int], "added": [int | "new:<i>"], "companyChange": null | {"mode":
 * "all" | "window", "contactIds": [int], "windowIds": [int]}}.
 * "new:<i>" is the contact created from the item i of CLIENT_DATA.CONTACT_DATA, see withCreated().
 * Garbage and not positive ids are dropped.
 */
final class ContactChangeSet
{
	public const CLIENT_DATA_KEY = 'CONTACT_CHANGES';

	public const COMPANY_CHANGE_ALL = 'all';
	public const COMPANY_CHANGE_WINDOW = 'window';

	private const NEW_CONTACT_PREFIX = 'new:';

	/**
	 * @param int[] $removedIds
	 * @param array<int, int|string> $added contact ids and not resolved references "new:<i>" in the order of addition
	 * @param array{mode: string, contactIds: int[], windowIds: int[]}|null $companyChange
	 */
	private function __construct(
		private readonly array $removedIds,
		private readonly array $added,
		private readonly ?array $companyChange,
	)
	{
	}

	public static function tryFromClientData(array $clientData): ?self
	{
		$changes = $clientData[self::CLIENT_DATA_KEY] ?? null;
		if (!is_array($changes))
		{
			return null;
		}

		$added = [];
		foreach ((array)($changes['added'] ?? []) as $value)
		{
			$id = self::normalizeId($value);
			if ($id !== null)
			{
				$added[] = $id;

				continue;
			}

			$dataIndex = self::parseNewContactIndex($value);
			if ($dataIndex !== null)
			{
				$added[] = self::NEW_CONTACT_PREFIX . $dataIndex;
			}
		}

		return new self(
			self::normalizeIds($changes['removed'] ?? []),
			array_values(array_unique($added)),
			self::parseCompanyChange($changes['companyChange'] ?? null),
		);
	}

	/**
	 * @param array<int, int> $idsByDataIndex ids of the contacts created from CONTACT_DATA by the index of the item
	 */
	public function withCreated(array $idsByDataIndex): self
	{
		$added = [];
		foreach ($this->added as $value)
		{
			if (is_int($value))
			{
				$added[] = $value;

				continue;
			}

			$dataIndex = (int)substr($value, strlen(self::NEW_CONTACT_PREFIX));
			$createdId = self::normalizeId($idsByDataIndex[$dataIndex] ?? null);
			$added[] = $createdId ?? $value;
		}

		return new self($this->removedIds, array_values(array_unique($added)), $this->companyChange);
	}

	/**
	 * @return int[]
	 */
	public function getRemovedIds(): array
	{
		return $this->removedIds;
	}

	/**
	 * @return int[] the added contacts in the order of addition; the created ones not resolved yet are skipped
	 */
	public function getAddedIds(): array
	{
		return array_values(array_filter($this->added, 'is_int'));
	}

	/**
	 * @return array{mode: string, contactIds: int[], windowIds: int[]}|null
	 */
	public function getCompanyChange(): ?array
	{
		return $this->companyChange;
	}

	private static function parseCompanyChange(mixed $value): ?array
	{
		if (!is_array($value))
		{
			return null;
		}

		$mode = $value['mode'] ?? null;
		if ($mode !== self::COMPANY_CHANGE_ALL && $mode !== self::COMPANY_CHANGE_WINDOW)
		{
			return null;
		}

		return [
			'mode' => $mode,
			'contactIds' => self::normalizeIds($value['contactIds'] ?? []),
			'windowIds' => self::normalizeIds($value['windowIds'] ?? []),
		];
	}

	/**
	 * @return int[]
	 */
	private static function normalizeIds(mixed $values): array
	{
		if (!is_array($values))
		{
			return [];
		}

		$ids = [];
		foreach ($values as $value)
		{
			$id = self::normalizeId($value);
			if ($id !== null)
			{
				$ids[] = $id;
			}
		}

		return array_values(array_unique($ids));
	}

	private static function normalizeId(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^\d+$/', $value))
		{
			$value = (int)$value;
		}

		return is_int($value) && $value > 0 ? $value : null;
	}

	private static function parseNewContactIndex(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^' . self::NEW_CONTACT_PREFIX . '(\d+)$/', $value, $matches))
		{
			return (int)$matches[1];
		}

		return null;
	}
}
