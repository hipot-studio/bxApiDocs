<?php

namespace Bitrix\Crm\Component\EntityDetails\ClientContacts;

use Bitrix\Crm\Binding\OwnerBindingFilter;
use Bitrix\Main\Config\Option;
use CCrmOwnerType;

/**
 * The window of the block "Client": the first contacts of the card in the order of the block, and N.
 *
 * Cards with a primary contact: the primary first, then SORT of the binding, equal SORT - by ascending contact id.
 * The company has no primary contact: by ascending contact id.
 * The block works in the window mode only in a saved card with an active "Contacts" tab: the card puts
 * MODE_KEY = 'Y' into the context of the editor, and the save and the reload of the page follow it.
 * The size of the window is the option OPTION_NAME of crm, SIZE by default; it is not set up in the interface.
 */
final class ContactsWindow
{
	public const MODE_KEY = 'CLIENT_CONTACTS_WINDOW';
	public const OPTION_NAME = 'client_contacts_window_size';
	public const SIZE = 10;

	/**
	 * @param int[] $windowIds
	 */
	private function __construct(
		private readonly int $total,
		private readonly array $windowIds,
	)
	{
	}

	/**
	 * @param array $bindings Contact bindings in the EntityBinding format: CONTACT_ID, SORT, IS_PRIMARY.
	 * @param bool $ordersById The owner has no primary contact (the company): the order is by contact id only.
	 * @param int|null $size The size of the window, {@see self::getSize()} when null or not greater than 0.
	 */
	public static function fromBindings(array $bindings, bool $ordersById = false, ?int $size = null): self
	{
		$rows = [];
		foreach ($bindings as $binding)
		{
			if (!is_array($binding))
			{
				continue;
			}

			$contactId = (int)($binding['CONTACT_ID'] ?? $binding['ENTITY_ID'] ?? 0);
			if ($contactId <= 0 || isset($rows[$contactId]))
			{
				continue;
			}

			$rows[$contactId] = [
				'ID' => $contactId,
				'SORT' => (int)($binding['SORT'] ?? 0),
				'IS_PRIMARY' => self::isPrimary($binding['IS_PRIMARY'] ?? null),
			];
		}

		$rows = array_values($rows);
		usort(
			$rows,
			$ordersById
				? static fn(array $a, array $b): int => $a['ID'] <=> $b['ID']
				: static fn(array $a, array $b): int =>
					[$b['IS_PRIMARY'], $a['SORT'], $a['ID']] <=> [$a['IS_PRIMARY'], $b['SORT'], $b['ID']]
			,
		);

		$size = ($size !== null && $size > 0) ? $size : self::getSize();

		return new self(count($rows), array_column(array_slice($rows, 0, $size), 'ID'));
	}

	/**
	 * The size of the window: the option OPTION_NAME when it is an integer greater than 0, otherwise SIZE.
	 */
	public static function getSize(): int
	{
		$value = (string)Option::get('crm', self::OPTION_NAME, '');
		if (preg_match('/^\d+$/D', $value) && (int)$value > 0)
		{
			return (int)$value;
		}

		return self::SIZE;
	}

	/**
	 * The mode marker of a save or a reload is accepted for a saved card of a type with the "Contacts" tab.
	 * The feature flag is not asked again: the answers follow the mode the page was loaded in.
	 */
	public static function isModeRequested(int $ownerTypeId, int $ownerId, mixed $marker): bool
	{
		return $marker === 'Y'
			&& $ownerId > 0
			&& OwnerBindingFilter::isSupported(CCrmOwnerType::Contact, $ownerTypeId)
		;
	}

	public function getTotal(): int
	{
		return $this->total;
	}

	/**
	 * @return int[]
	 */
	public function getWindowIds(): array
	{
		return $this->windowIds;
	}

	/**
	 * @return array{ENABLED: true, TOTAL: int, IDS: int[]} CLIENT_INFO.CONTACTS_WINDOW
	 */
	public function toClientInfo(): array
	{
		return [
			'ENABLED' => true,
			'TOTAL' => $this->total,
			'IDS' => $this->windowIds,
		];
	}

	/**
	 * The legacy cards answer their AJAX requests through JsonCompatibleConverter, which turns scalars into strings.
	 * CLIENT_INFO.CONTACTS_WINDOW keeps its types: ENABLED is bool, TOTAL and IDS are integers.
	 *
	 * @param array $converted the converted answer
	 * @param array $source the answer before the conversion
	 */
	public static function keepClientInfoTypes(array $converted, array $source): array
	{
		$window = $source['ENTITY_DATA']['CLIENT_INFO']['CONTACTS_WINDOW'] ?? null;
		if (is_array($window) && is_array($converted['ENTITY_DATA']['CLIENT_INFO'] ?? null))
		{
			$converted['ENTITY_DATA']['CLIENT_INFO']['CONTACTS_WINDOW'] = [
				'ENABLED' => (bool)($window['ENABLED'] ?? false),
				'TOTAL' => (int)($window['TOTAL'] ?? 0),
				'IDS' => array_map('intval', array_values((array)($window['IDS'] ?? []))),
			];
		}

		return $converted;
	}

	private static function isPrimary(mixed $flag): bool
	{
		return in_array($flag, ['Y', true, 1, '1'], true);
	}
}
