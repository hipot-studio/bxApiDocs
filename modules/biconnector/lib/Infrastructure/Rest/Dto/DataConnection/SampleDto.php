<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\DtoField;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class SampleDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SAMPLE_TABLEID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $tableId;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SAMPLE_ROWS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType('array')]
	public array $rows;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SAMPLE_LIMITATIONS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public LimitationsDto $limitations;

	protected function getExtraFields(): array
	{
		return [
			new DtoField(
				propertyName: 'fields',
				propertyType: DtoCollection::class,
				type: DtoField::DTO_FIELD_TYPE_DYNAMIC_FIELD,
				title: new LocalizableMessage(
					code: 'BICONNECTOR_DATA_CONNECTION_SAMPLE_FIELDS_TITLE',
					phraseSrcFile: __FILE__,
				),
				elementType: SampleFieldDto::class,
			),
		];
	}
}
