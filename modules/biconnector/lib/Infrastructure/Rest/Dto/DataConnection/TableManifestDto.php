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
final class TableManifestDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEMANIFEST_EXTERNALTABLEID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $externalTableId;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEMANIFEST_NAME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $name;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEMANIFEST_VERBOSENAME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $verboseName;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEMANIFEST_DESCRIPTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $description;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEMANIFEST_FORMATS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType(FormatManifestDto::class)]
	public DtoCollection $formats;

	protected function getExtraFields(): array
	{
		return [
			new DtoField(
				propertyName: 'fields',
				propertyType: DtoCollection::class,
				type: DtoField::DTO_FIELD_TYPE_DYNAMIC_FIELD,
				title: new LocalizableMessage(
					code: 'BICONNECTOR_DATA_CONNECTION_TABLEMANIFEST_FIELDS_TITLE',
					phraseSrcFile: __FILE__,
				),
				elementType: FieldManifestDto::class,
			),
		];
	}
}
