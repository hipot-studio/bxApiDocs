<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/**
 * A section of the catalog. A cluster carries nothing but its name in every language, so its texts
 * live in one json column rather than in a table of their own.
 *
 * Records point at a cluster by CODE, and a cluster with no visible record is not returned at all.
 */
class RequestTemplateClusterTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_request_template_cluster';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new StringField('CODE'))
				->configureSize(100)
				->configureRequired(),
			(new IntegerField('SORT'))
				->configureRequired()
				->configureDefaultValue(500),
			// json: language -> title.
			(new TextField('TITLES'))
				->configureNullable(),
		];
	}
}
