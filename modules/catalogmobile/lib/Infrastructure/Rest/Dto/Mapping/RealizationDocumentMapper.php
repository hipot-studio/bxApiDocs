<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Catalog\StoreDocumentTable;
use Bitrix\CatalogMobile\Infrastructure\Rest\DocumentStatus;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\ClientDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\MoneyDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\RealizationDocumentDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\UserDto;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Dto\DtoCollection;

Loc::loadMessages(__FILE__);

/**
 * Maps a row of the query over shipments onto the transport shape of a realization.
 *
 * An item expects the row as the service of the list leaves it: the columns of the shipment
 * (ID, ACCOUNT_NUMBER, DEDUCTED, EMP_DEDUCTED_ID, CURRENCY, DATE_INSERT, DATE_UPDATE), the fields of the
 * employee flattened by an alias of the select (RESPONSIBLE_ID, RESPONSIBLE_NAME,
 * RESPONSIBLE_LAST_NAME, RESPONSIBLE_SECOND_NAME, RESPONSIBLE_PERSONAL_PHOTO), and the two keys the service
 * gathers for the whole page at once - TOTAL and CLIENT.
 *
 * A key missing from the row gives an empty value rather than a missing field: the set of fields of the
 * answer is a matter of the request alone.
 */
final class RealizationDocumentMapper extends AbstractSelectiveMapper
{
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(RealizationDocumentDto::class);
		foreach ($items as $item)
		{
			$collection->add($this->mapRealization(is_array($item) ? $item : [], $fields));
		}

		return $collection;
	}

	private function mapRealization(array $row, array $fields): RealizationDocumentDto
	{
		$dto = new RealizationDocumentDto();

		$this->assign($dto, 'id', $fields, static fn(): int => (int)($row['ID'] ?? 0));
		$this->assign($dto, 'title', $fields, static fn(): string => self::mapTitle($row));
		// A realization is a shipment, not a store document, so the type never varies with the request.
		$this->assign($dto, 'docType', $fields, static fn(): string => StoreDocumentTable::TYPE_SALES_ORDERS);
		$this->assign(
			$dto,
			'accountNumber',
			$fields,
			static fn(): ?string => self::toNullableString($row['ACCOUNT_NUMBER'] ?? null),
		);
		$this->assign($dto, 'status', $fields, static fn(): string => self::mapStatus($row));
		$this->assign($dto, 'statusName', $fields, static fn(): string => self::mapStatusName($row));
		$this->assign($dto, 'total', $fields, fn(): MoneyDto => $this->mapTotal($row, $this->nestedFields('total', $fields)));
		$this->assign($dto, 'dateInsert', $fields, static fn(): ?DateTime => self::toDateTime($row['DATE_INSERT'] ?? null));
		$this->assign($dto, 'dateUpdate', $fields, static fn(): ?DateTime => self::toDateTime($row['DATE_UPDATE'] ?? null));
		$this->assign(
			$dto,
			'client',
			$fields,
			fn(): ?ClientDto => $this->mapClient($row, $this->nestedFields('client', $fields)),
		);
		$this->assign(
			$dto,
			'responsible',
			$fields,
			fn(): ?UserDto => $this->mapResponsible($row, $this->nestedFields('responsible', $fields)),
		);

		return $dto;
	}

	private static function mapTitle(array $row): string
	{
		return (string)Loc::getMessage(
			'CATALOGMOBILE_INFRASTRUCTURE_REST_DTO_MAPPING_REALIZATION_DOCUMENT_TITLE',
			['#ACCOUNT_NUMBER#' => (string)($row['ACCOUNT_NUMBER'] ?? '')],
		);
	}

	/**
	 * The state comes out of two fields at once: a shipment that was deducted and then rolled back keeps
	 * the employee who deducted it, and that trace is the only thing telling a cancelled shipment from one
	 * never shipped at all.
	 */
	private static function mapStatus(array $row): string
	{
		if (($row['DEDUCTED'] ?? null) === 'Y')
		{
			return DocumentStatus::CONDUCTED;
		}

		return empty($row['EMP_DEDUCTED_ID']) ? DocumentStatus::NOT_CONDUCTED : DocumentStatus::CANCELLED;
	}

	private static function mapStatusName(array $row): string
	{
		$phraseCodes = [
			DocumentStatus::CONDUCTED => 'CATALOGMOBILE_INFRASTRUCTURE_REST_DTO_MAPPING_REALIZATION_DOCUMENT_STATUS_SHIPPED',
			DocumentStatus::NOT_CONDUCTED => 'CATALOGMOBILE_INFRASTRUCTURE_REST_DTO_MAPPING_REALIZATION_DOCUMENT_STATUS_NOT_SHIPPED',
			DocumentStatus::CANCELLED => 'CATALOGMOBILE_INFRASTRUCTURE_REST_DTO_MAPPING_REALIZATION_DOCUMENT_STATUS_CANCELLED',
		];

		return (string)Loc::getMessage($phraseCodes[self::mapStatus($row)]);
	}

	/**
	 * The sum is the one the service counted over the items of the shipment; the field of the order it
	 * belongs to holds another number entirely and is not what the list has ever shown.
	 */
	private function mapTotal(array $row, array $fields): MoneyDto
	{
		$dto = new MoneyDto();

		$this->assign($dto, 'amount', $fields, static fn(): float => (float)($row['TOTAL'] ?? 0));
		$this->assign($dto, 'currency', $fields, static fn(): ?string => self::toNullableString($row['CURRENCY'] ?? null));

		return $dto;
	}

	private function mapClient(array $row, array $fields): ?ClientDto
	{
		$client = $row['CLIENT'] ?? null;
		if (!is_array($client))
		{
			return null;
		}

		$companyId = self::toNullableInt($client['COMPANY_ID'] ?? null);
		$contactIds = is_array($client['CONTACT_IDS'] ?? null) ? array_values($client['CONTACT_IDS']) : [];
		if ($companyId === null && $contactIds === [])
		{
			return null;
		}

		$dto = new ClientDto();

		$this->assign($dto, 'companyId', $fields, static fn(): ?int => $companyId);
		$this->assign($dto, 'contactIds', $fields, static fn(): array => $contactIds);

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
