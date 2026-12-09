<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto;

use Bitrix\Catalog\StoreTable;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\OrmEntity;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Realisation\Dto\FileDto;

#[OrmEntity(StoreTable::class)]
class StoreDto extends Dto
{
	public const IMAGE_ID_PROPERTY = 'imageId';

	public const IMAGE_URL_PROPERTY = 'imageUrl';

	#[Filterable, Sortable]
	public ?int $id;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $title;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?bool $active;

	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $address;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $description;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?float $gpsN;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?float $gpsS;

	public ?int $imageId;

	/**
	 * Has no storage column: kept out of the ORM select and filled by StoreService from imageId
	 * once the entity is mapped.
	 */
	public ?string $imageUrl;

	/**
	 * Write-only counterpart of imageId: carries the file content, so a client cannot name a file
	 * it does not own. Has no storage column and never appears in a response.
	 */
	#[Editable(['add', 'update'])]
	public ?FileDto $image;

	#[Filterable, Sortable]
	public ?DateTime $dateModify;

	#[Filterable, Sortable]
	public ?DateTime $dateCreate;

	#[Filterable, Sortable]
	public ?int $userId;

	#[Filterable, Sortable]
	public ?int $modifiedBy;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $phone;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $schedule;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $xmlId;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?int $sort;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $email;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?bool $issuingCenter;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $code;

	/**
	 * Store user fields are no part of the V3 surface: the old REST never returned them, and the write
	 * path cannot store them either, because CCatalogStore keeps only the columns of its own allow-list
	 * (catalog/general/store.php:60-91). StoreTable::getUfId() would otherwise put every UF_* of the
	 * portal on the schema, promising a field the request loses on the way to the domain; without them
	 * such a request is refused as an unknown field instead.
	 */
	public function issetUserFields(): bool
	{
		return false;
	}
}
