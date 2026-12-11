<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The old mobile web of CRM (`/mobile/crm/`, the components `mobile.crm.*` of the module mobile) without the system
 * fields closed to the reader - the cards of a deal, a lead, a contact and a company in the view and in the form, the
 * list of the deals, the list a record is chosen from and the list of the communications of a record.
 *
 * Those pages write their fields by hand: a card is a list of descriptors of `main.interface.form` named by the
 * legacy names of the fields, a list is a row of the legacy query, so a closed field is cut here by the keys the
 * legacy surfaces are cut by ({@see LegacySurfaceGuard::closedRowKeys()}: the legacy names, the aliases of the row
 * and the columns of the legacy lists). A closed field is not drawn at all - neither its value nor its line; the
 * fields of the user are never among the closed ones and stay as they are.
 *
 * The form of a card sends back what it drew, and it draws no closed field; the script of the form also sends the
 * client it keeps aside the form (`CONTACT_ID`, `COMPANY_ID`). The input of a stored record is therefore taken
 * without the closed fields ({@see self::withoutClosedInput()}), so that the stored value stays and a value the
 * reader has not seen is neither wiped nor replaced.
 *
 * Administrators and a portal with the switch off are released by the guard itself; a hit without a user is
 * not a page of this web and closes nothing.
 *
 * @internal
 */
final class LegacyMobileWebConcealment
{
	/** The arrays the forms send the multifields in: of a lead, of a contact and of a company. */
	private const MULTIFIELD_INPUTS = ['LFM', 'CONFM', 'COMFM'];

	/**
	 * The inputs of a form that write a field under a name of their own, and the columns of the list of the deals
	 * the list names in its own way.
	 *
	 * @var array<string, string> input or column => legacy name of the field
	 */
	private const OWN_NAMES = [
		// The list of the deals shows the client by the side of the binding.
		'CONTACT' => 'CONTACT_ID',
		'COMPANY' => 'COMPANY_ID',
		// The form of a deal: the location, a contact made right in the form and the requisites of the client.
		'LOC_CITY' => 'LOCATION_ID',
		'NEW_CONTACT_ID' => 'CONTACT_ID',
		'CONTACT_REQUISITE_ID' => 'CONTACT_ID',
		'CONTACT_BANK_DETAIL_ID' => 'CONTACT_ID',
		'COMPANY_REQUISITE_ID' => 'COMPANY_ID',
		'COMPANY_BANK_DETAIL_ID' => 'COMPANY_ID',
		// The form of a contact: a company made right in the form.
		'NEW_COMPANY_TITLE' => 'COMPANY_ID',
		// The deletion of a picture sent by the form of a contact and of a company.
		'PHOTO_del' => 'PHOTO',
		'LOGO_del' => 'LOGO',
	];

	private readonly int $readerId;
	private readonly LegacySurfaceGuard $guard;
	private readonly LegacyRowConcealment $rows;

	/** @var array<string, array<string, true>> */
	private array $closedKeys = [];

	public function __construct(?int $readerId = null, ?LegacySurfaceGuard $guard = null)
	{
		$this->readerId = $readerId ?? (int)Container::getInstance()->getContext()->getUserId();
		$this->guard = $guard ?? new LegacySurfaceGuard();
		$this->rows = new LegacyRowConcealment();
	}

	/**
	 * The keys closed to the reader in one pipeline of the entity type: the legacy names, the aliases of the row and
	 * the columns of the lists, each with its raw spelling behind a tilde, and the inputs and the columns of this web
	 * that name a closed field in their own way. `null` for the pipeline asks for the union over the pipelines of the
	 * entity type - the scope of a list that shows them all.
	 *
	 * @return array<string, true>
	 */
	public function closedKeys(int $entityTypeId, ?int $categoryId): array
	{
		if ($this->readerId <= 0 || !EntityType::isValid($entityTypeId))
		{
			return [];
		}

		$memoryKey = $entityTypeId . '|' . ($categoryId ?? 'all');
		if (isset($this->closedKeys[$memoryKey]))
		{
			return $this->closedKeys[$memoryKey];
		}

		$closed = $this->guard->closedRowKeys(
			EntityType::fromId($entityTypeId),
			$categoryId === null ? null : [$categoryId],
			$this->readerId,
		);
		foreach (self::OWN_NAMES as $ownName => $legacyName)
		{
			if (isset($closed[$legacyName]))
			{
				$closed[$ownName] = true;
				$closed['~' . $ownName] = true;
			}
		}

		return $this->closedKeys[$memoryKey] = $closed;
	}

	/** Whether anything at all is closed to the reader in the entity type, whatever the pipeline. */
	public function closesAnything(int $entityTypeId): bool
	{
		return $this->closedKeys($entityTypeId, null) !== [];
	}

	/** Whether a field, an input or a column is closed to the reader in one pipeline of the entity type. */
	public function isClosed(string $key, int $entityTypeId, ?int $categoryId): bool
	{
		return isset($this->closedKeys($entityTypeId, $categoryId)[$key]);
	}

	/**
	 * The descriptors of a card (`main.interface.form`) without the closed fields; the order of the rest is kept. The
	 * card lays its descriptors out in the sections of the layout of the reader ({@see \CCrmMobileHelper::
	 * prepareUserFields()}), each holding its own under `fields`; a section left with nothing is not drawn, the way
	 * the layout draws none.
	 *
	 * @param array<int, array<string, mixed>> $formFields
	 * @return array<int, array<string, mixed>>
	 */
	public function withoutClosedFormFields(array $formFields, int $entityTypeId, ?int $categoryId): array
	{
		$closed = $this->closedKeys($entityTypeId, $categoryId);

		return $closed === [] ? $formFields : self::withoutClosedDescriptors($formFields, $closed);
	}

	/**
	 * @param array<int, mixed> $descriptors
	 * @param array<string, true> $closed
	 * @return array<int, mixed>
	 */
	private static function withoutClosedDescriptors(array $descriptors, array $closed): array
	{
		$result = [];
		foreach ($descriptors as $descriptor)
		{
			if (!is_array($descriptor))
			{
				$result[] = $descriptor;
				continue;
			}

			if (isset($descriptor['fields']) && is_array($descriptor['fields']))
			{
				$descriptor['fields'] = self::withoutClosedDescriptors($descriptor['fields'], $closed);
				if ($descriptor['fields'] !== [])
				{
					$result[] = $descriptor;
				}
				continue;
			}

			if (!isset($closed[(string)($descriptor['id'] ?? '')]))
			{
				$result[] = $descriptor;
			}
		}

		return $result;
	}

	/**
	 * A row of a record with the values of the closed fields emptied and the keys kept - for a row that is
	 * assembled further by code reading its keys directly.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public function withEmptiedClosedValues(array $row, int $entityTypeId, ?int $categoryId): array
	{
		$closed = $this->closedKeys($entityTypeId, $categoryId);
		foreach ($closed as $key => $isClosed)
		{
			if (array_key_exists($key, $row))
			{
				$row[$key] = '';
			}
		}

		return self::withoutClosedMultifieldValues($row, $closed);
	}

	/**
	 * A row of a record, or the values of a card, without the keys of the closed fields.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public function withoutClosedKeys(array $row, int $entityTypeId, ?int $categoryId): array
	{
		$closed = $this->closedKeys($entityTypeId, $categoryId);

		return $closed === [] ? $row : self::withoutClosedMultifieldValues(array_diff_key($row, $closed), $closed);
	}

	/**
	 * The multifields a card carries in its values (`FM`, by the type) without the closed types.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, true> $closed
	 * @return array<string, mixed>
	 */
	private static function withoutClosedMultifieldValues(array $row, array $closed): array
	{
		if (isset($row['FM']) && is_array($row['FM']) && $closed !== [])
		{
			$row['FM'] = array_diff_key($row['FM'], $closed);
		}

		return $row;
	}

	/**
	 * Names of the fields of a list - the columns, the keys of the sorting, the conditions of the filter - without the
	 * closed ones, compared regardless of the case; a list keyed by the name keeps its keys, a list of descriptors is
	 * told by `id` and keeps its order.
	 *
	 * @param array<int|string, mixed> $names
	 * @return array<int|string, mixed>
	 */
	public function withoutClosedNames(array $names, int $entityTypeId): array
	{
		$closed = $this->closedKeys($entityTypeId, null);
		if ($closed === [])
		{
			return $names;
		}

		$result = [];
		foreach ($names as $key => $name)
		{
			$id = is_array($name) ? (string)($name['id'] ?? $key) : (string)$name;
			if (!isset($closed[mb_strtoupper($id)]))
			{
				$result[$key] = $name;
			}
		}

		return array_is_list($names) ? array_values($result) : $result;
	}

	/**
	 * What a form sends for a stored record without the closed fields, so the stored values stay: the inputs named by
	 * a closed field, the inputs that write it under a name of their own and the values of a closed type of a
	 * multifield. The same goes for the files of a form ({@see $_FILES}).
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function withoutClosedInput(array $input, int $entityTypeId, ?int $categoryId): array
	{
		$closed = $this->closedKeys($entityTypeId, $categoryId);
		if ($closed === [])
		{
			return $input;
		}

		$input = array_diff_key($input, $closed);
		foreach (self::MULTIFIELD_INPUTS as $multifieldInput)
		{
			if (isset($input[$multifieldInput]) && is_array($input[$multifieldInput]))
			{
				$input[$multifieldInput] = array_diff_key($input[$multifieldInput], $closed);
			}
		}

		return $input;
	}

	/**
	 * A row of a record shown inside another one - the client of a deal, the companies of a contact, the contacts of a
	 * company - with the values closed to the reader in its own pipeline emptied, the way the client block of a card
	 * of CRM shows it ({@see \CCrmEntitySelectorHelper::PrepareEntityInfo()}). The row names its pipeline by
	 * `CATEGORY_ID`; a row without one is cut by the union over the pipelines.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public function withEmptiedClosedValuesOfHolder(array $row, int $entityTypeId): array
	{
		if ($this->readerId <= 0)
		{
			return $row;
		}

		$categoryId = isset($row['CATEGORY_ID']) ? (int)$row['CATEGORY_ID'] : null;

		return $this->rows->withoutClosedValues($row, $entityTypeId, $categoryId, $this->readerId);
	}

	/**
	 * The rules of the pipelines of the rows of a list, read at once before the rows are cut one by one
	 * ({@see LegacyRowConcealment::readPipelines()}).
	 *
	 * @param array<int|string|null> $categoryIds
	 */
	public function readPipelines(int $entityTypeId, array $categoryIds): void
	{
		if ($this->readerId > 0)
		{
			$this->rows->readPipelines($entityTypeId, $categoryIds, $this->readerId);
		}
	}

	/**
	 * The types of a multifield closed to the reader in one pipeline of the entity type.
	 *
	 * @return array<string, true>
	 */
	public function closedMultifieldTypeIds(int $entityTypeId, ?int $categoryId): array
	{
		if ($this->readerId <= 0)
		{
			return [];
		}

		return $this->rows->closedMultifieldTypeIds($entityTypeId, $categoryId, $this->readerId);
	}

	/**
	 * The types of a multifield closed to the reader in each of the records, every record by its own pipeline.
	 *
	 * @param int[] $elementIds
	 * @return array<int, array<string, true>> elementId => typeIds; a record nothing is closed in is absent
	 */
	public function closedMultifieldTypeIdsByElement(int $entityTypeId, array $elementIds): array
	{
		if ($this->readerId <= 0 || !EntityType::isValid($entityTypeId) || $elementIds === [])
		{
			return [];
		}

		$byElement = ServiceLocator::getInstance()->get(MultifieldAvailability::class)->unavailableTypeIdsByElement(
			EntityType::fromId($entityTypeId),
			$elementIds,
			$this->readerId,
		);

		return array_map(static fn (array $typeIds): array => array_fill_keys($typeIds, true), $byElement);
	}
}
