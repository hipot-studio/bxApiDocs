<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/**
 * How often and how recently a user launched a record. One row per user and key; the "recent" and
 * "frequent" sections of the catalog are read from it.
 *
 * Bound to TEMPLATE_KEY and carrying no relation to the record, for the reason given in
 * {@see RequestTemplateFavoriteTable}.
 */
class RequestTemplateUsageTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_request_template_usage';
	}

	/**
	 * Rows are rewritten on every launch and read on every opening of the catalog, so caching
	 * would only make each launch clean the entity cache directory.
	 */
	public static function isCacheable(): bool
	{
		return false;
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('USER_ID'))
				->configureRequired(),
			(new StringField('TEMPLATE_KEY'))
				->configureSize(100)
				->configureRequired(),
			// All-time counter, kept for analytics; the sections read the marks below.
			(new IntegerField('RUN_COUNT'))
				->configureRequired()
				->configureDefaultValue(0),
			// Every run mark of the thirty day window, json. No configureSize(): a size truncates
			// the value silently instead of validating it.
			(new TextField('RUNS_RECENT'))
				->configureNullable(),
			(new DatetimeField('LAST_RUN_AT'))
				->configureNullable(),
		];
	}
}
