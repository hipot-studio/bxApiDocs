<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\RelationToMany;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping\RecordDtoMapper;
use Bitrix\Timeman\V2\Public\Dto\Record\Record;

class RecordDto extends Dto
{
	#[Sortable]
	public ?int $id;

	#[Filterable, Sortable]
	public ?int $userId;

	#[Filterable, Sortable]
	public ?DateTime $startTime;

	#[Sortable]
	public ?DateTime $endTime;

	#[Sortable]
	public ?int $duration;

	public ?int $breakLength;

	public ?RecordStateDto $state;

	public ?bool $isApproved;

	#[RelationToMany('id', 'recordId', ['order' => ['id' => 'asc']])]
	#[ElementType(RecordCommentDto::class)]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORD_COMMENTS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORD_COMMENTS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public DtoCollection $comments;

	public static function fromEntity(Record $record): self
	{
		return (new RecordDtoMapper())->mapOne($record);
	}
}
