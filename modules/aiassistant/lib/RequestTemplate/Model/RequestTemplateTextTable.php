<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Query\Join;

/**
 * One language of a catalog record. Texts are kept apart from the record so that search runs as a
 * single LIKE over system and personal records alike, without unpacking json in PHP.
 *
 * A personal record stores its text here too, as a row of the language it was written in.
 */
class RequestTemplateTextTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_request_template_text';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('TEMPLATE_ID'))
				->configureRequired(),
			(new StringField('LANGUAGE_ID'))
				->configureSize(2)
				->configureRequired(),
			// The width of the title is the one the contract states.
			(new StringField('TITLE'))
				->configureSize(70)
				->configureNullable(),
			// No configureSize(): a size truncates the value silently instead of validating it.
			(new TextField('INSTRUCTION'))
				->configureNullable(),
			(new Reference(
				'TEMPLATE',
				RequestTemplateTable::class,
				Join::on('this.TEMPLATE_ID', 'ref.ID'),
			))
				->configureJoinType(Join::TYPE_LEFT),
		];
	}
}
