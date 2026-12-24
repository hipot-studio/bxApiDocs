<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Catalog\StoreDocumentTable;
use Bitrix\CatalogMobile\Infrastructure\Rest\DocumentStatus;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\MoneyDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\StoreDocumentDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\UserDto;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * Maps a row of the query over store documents onto its transport shape.
 *
 * An item expects the row as the query of the list returns it, with the fields of the employee flattened
 * by an alias of the select:
 * ID, TITLE, DOC_TYPE, DOC_NUMBER, STATUS, WAS_CANCELLED, TOTAL, CURRENCY, DATE_CREATE, DATE_MODIFY,
 * DATE_DOCUMENT, CONTRACTOR_ID, RESPONSIBLE_ID, RESPONSIBLE_NAME, RESPONSIBLE_LAST_NAME,
 * RESPONSIBLE_SECOND_NAME, RESPONSIBLE_PERSONAL_PHOTO.
 *
 * A key missing from the row gives an empty value rather than a missing field: the set of fields of the
 * answer is a matter of the request alone.
 */
final class StoreDocumentMapper extends AbstractSelectiveMapper
{
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(StoreDocumentDto::class);
		foreach ($items as $item)
		{
			$collection->add($this->mapDocument(is_array($item) ? $item : [], $fields));
		}

		return $collection;
	}

	private function mapDocument(array $row, array $fields): StoreDocumentDto
	{
		$dto = new StoreDocumentDto();

		$this->assign($dto, 'id', $fields, static fn(): int => (int)($row['ID'] ?? 0));
		$this->assign($dto, 'title', $fields, static fn(): ?string => self::mapTitle($row));
		$this->assign($dto, 'docType', $fields, static fn(): string => (string)($row['DOC_TYPE'] ?? ''));
		$this->assign($dto, 'docNumber', $fields, static fn(): ?string => self::toNullableString($row['DOC_NUMBER'] ?? null));
		$this->assign($dto, 'status', $fields, static fn(): string => self::mapStatus($row));
		$this->assign($dto, 'total', $fields, fn(): MoneyDto => $this->mapTotal($row, $this->nestedFields('total', $fields)));
		$this->assign($dto, 'dateCreate', $fields, static fn(): ?DateTime => self::toDateTime($row['DATE_CREATE'] ?? null));
		$this->assign($dto, 'dateModify', $fields, static fn(): ?DateTime => self::toDateTime($row['DATE_MODIFY'] ?? null));
		$this->assign($dto, 'dateDocument', $fields, static fn(): ?DateTime => self::toDateTime($row['DATE_DOCUMENT'] ?? null));
		$this->assign($dto, 'contractorId', $fields, static fn(): ?int => self::toNullableInt($row['CONTRACTOR_ID'] ?? null));
		$this->assign(
			$dto,
			'responsible',
			$fields,
			fn(): ?UserDto => $this->mapResponsible($row, $this->nestedFields('responsible', $fields)),
		);

		return $dto;
	}

	/**
	 * A document with no title of its own is named after its type, the way the list of the old layer named it.
	 */
	private static function mapTitle(array $row): ?string
	{
		$title = self::toNullableString($row['TITLE'] ?? null);
		if ($title !== null && $title !== '')
		{
			return $title;
		}

		$documentType = (string)($row['DOC_TYPE'] ?? '');

		return self::toNullableString(StoreDocumentTable::getTypeList(true)[$documentType] ?? null);
	}

	/**
	 * The state comes out of two fields at once: a document is cancelled while it stays unconducted, and
	 * conducting it again clears the trace of the cancellation.
	 */
	private static function mapStatus(array $row): string
	{
		if (($row['STATUS'] ?? null) === 'Y')
		{
			return DocumentStatus::CONDUCTED;
		}

		return ($row['WAS_CANCELLED'] ?? null) === 'Y' ? DocumentStatus::CANCELLED : DocumentStatus::NOT_CONDUCTED;
	}

	private function mapTotal(array $row, array $fields): MoneyDto
	{
		$dto = new MoneyDto();

		$this->assign($dto, 'amount', $fields, static fn(): float => (float)($row['TOTAL'] ?? 0));
		$this->assign($dto, 'currency', $fields, static fn(): ?string => self::toNullableString($row['CURRENCY'] ?? null));

		return $dto;
	}

	private function mapResponsible(array $row, array $fields): ?UserDto
	{
		$userId = self::toNullableInt($row['RESPONSIBLE_ID'] ?? null);
		if ($userId === null || $userId <= 0)
		{
			return null;
		}

		return $this->resolveNested(
			UserDto::class,
			[
				'ID' => $userId,
				'NAME' => $row['RESPONSIBLE_NAME'] ?? null,
				'LAST_NAME' => $row['RESPONSIBLE_LAST_NAME'] ?? null,
				'SECOND_NAME' => $row['RESPONSIBLE_SECOND_NAME'] ?? null,
				'PERSONAL_PHOTO' => $row['RESPONSIBLE_PERSONAL_PHOTO'] ?? null,
			],
			$fields,
		);
	}
}
