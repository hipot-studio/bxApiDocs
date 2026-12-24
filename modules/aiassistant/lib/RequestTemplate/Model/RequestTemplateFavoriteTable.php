<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

/**
 * What a user marked as a favorite.
 *
 * The row is bound to TEMPLATE_KEY and not to the numeric ID of the record, because a reload of the
 * system set rewrites rows and keeps keys - a favorite bound to an ID would be lost by it. For the
 * same reason no relation to the record is declared here: the visible record is picked by
 * VisibilityScope, and a join by key would only hide the difference.
 */
class RequestTemplateFavoriteTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_request_template_favorite';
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
			(new DatetimeField('DATE_CREATE'))
				->configureRequired()
				->configureDefaultValue(static fn(): DateTime => new DateTime()),
		];
	}
}
