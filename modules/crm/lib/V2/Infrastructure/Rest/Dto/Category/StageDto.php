<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Category;

use Bitrix\Crm\V2\Infrastructure\Rest\Validation\Rule\Length;
use Bitrix\Crm\V2\Infrastructure\Rest\Validation\Rule\NotEmpty;
use Bitrix\Crm\V2\Public\Entity\Category\StageSemantics;
use Bitrix\Main\Validation\Rule\InArray;
use Bitrix\Main\Validation\Rule\RegExp;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Attribute\TypeAlias;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The external contract of a stage of a category (pipeline).
 *
 * The same contract answers a read and carries a write of the single-stage methods. Unlike a
 * category, a stage looks the same whatever the entity type it belongs to, so there is no generator
 * behind this class: the routes of the family name it directly.
 *
 * `stageId` is always the whole identifier, the entity type prefix among it - `C2:NEW` for a Deal
 * category, `DT128_5:NEW` for a smart process one. The forms storage keeps inside itself
 * (`DEAL_STAGE_5`, an identifier without a prefix) are none of a client's business and never reach
 * here. It is read-only: which stage a write means is said by the identifier of the request rather
 * than by a field of it.
 *
 * `categoryId` says which category a stage is added to, and `0` is one of its real values - the
 * default category of Deal. It is not written on an update: a stage does not move between
 * categories, and the editable check of {@see \Bitrix\Rest\V3\Dto\DtoValidatorHelper} refuses an
 * update sending it.
 *
 * Nothing here is sortable and `categoryId` alone is filterable: the stage provider of the domain
 * reads the stages of one category in the order they stand in and takes neither a filter nor a sort,
 * so publishing either would promise what the scenario does not do. The category is the exception
 * because it is not a filter at all but the address of the set - the list of stages requires it
 * ({@see \Bitrix\Crm\V2\Infrastructure\Rest\Request\Category\Stage\ListStageRequest}), and a filter
 * is where the regulation puts the parent of a list.
 *
 * The name the documentation knows this contract by is spelled out rather than taken from the class.
 * Taken from the class it would be `bitrix.crm.category.stagedto` - the module, the namespace below
 * `Dto` and the short class name ({@see \Bitrix\Rest\V3\Dto\Dto::getTypeName()}); the alias keeps
 * `bitrix.crm.categorystagedto`, the name the contract has been published under. The stage of an item,
 * `Bitrix\Crm\V2\Infrastructure\Rest\Dto\Item\Common\Dictionary\StageDto`, is a different contract
 * altogether and is documented as `bitrix.crm.item.common.dictionary.stagedto`.
 */
#[Title('CRM pipeline stage')]
#[TypeAlias('CategoryStageDto')]
final class StageDto extends Dto
{
	/**
	 * The colour of a stage as the contract spells it, `#RRGGBB`, or none at all. A stage that has no
	 * colour reads as an empty string, so an empty string is what the contract must take back - and
	 * it is also the only way to ask for the stored colour to be dropped, since a missing field
	 * leaves it alone.
	 *
	 * The end of the string is `\z` rather than `$`: `$` also matches before a trailing newline, and
	 * `"#AABBCC\n"` is not the colour the contract spells out.
	 */
	public const COLOR_PATTERN = '/^(#[0-9A-Fa-f]{6})?\z/';

	/** The name of a stage is kept in `b_crm_status.NAME`. */
	public const NAME_MAX_LENGTH = 100;

	/** The semantics of a stage as the domain names them, never the letters storage keeps them in. */
	private const SEMANTICS = [
		StageSemantics::Process->value,
		StageSemantics::Success->value,
		StageSemantics::Failure->value,
	];

	public string $stageId;

	#[Editable(['add'])]
	#[Required(['add'])]
	#[Filterable]
	public int $categoryId;

	/**
	 * A name of nothing at all is a matter of the form of a request and is refused right here. A name
	 * of nothing but blanks is a matter of the domain, which trims before it looks and answers
	 * {@see \Bitrix\Crm\V2\Public\Entity\Category\CategoryError::FIELD_VALUE_NOT_ALLOWED} - hence
	 * `allowSpaces`, which stops this rule from trimming as well and swallowing that answer. And
	 * `allowZero`, because `"0"` is a name like any other while `empty()` says otherwise.
	 *
	 * A request that sends no name at all reaches neither rule: an uninitialised field is left alone
	 * ({@see \Bitrix\Rest\V3\Dto\DtoValidatorHelper::validate()}), so an update stays partial.
	 */
	#[Editable]
	#[Required(['add'])]
	#[NotEmpty(allowZero: true, allowSpaces: true)]
	#[Length(max: self::NAME_MAX_LENGTH)]
	public string $name;

	#[Editable]
	#[RegExp(self::COLOR_PATTERN)]
	public string $color;

	#[Editable]
	#[Length(max: \CCrmStatus::DESCRIPTION_MAX_LENGTH)]
	public string $description;

	#[Editable]
	#[InArray(self::SEMANTICS, strict: true, showValues: true)]
	public string $semantics;

	#[Editable]
	public int $sort;

	public bool $isSystem;
}
