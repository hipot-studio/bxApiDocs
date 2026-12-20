<?php

namespace Bitrix\Statistic;

use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Statistic\Internal\SearchEntityBase;

final class SearcherParamsTable extends SearchEntityBase
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_stat_searcher_params';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('SEARCHER_ID'))
				->configureDefaultValue(0)
			,
			(new StringField('DOMAIN'))
				->configureSize(255)
				->configureNullable()
			,
			(new StringField('VARIABLE'))
				->configureSize(255)
				->configureNullable()
			,
			(new StringField('CHAR_SET'))
				->configureSize(255)
				->configureNullable()
			,
			// LEFT join: SEARCHER_ID defaults to 0 and may not point to an existing searcher.
			(new Reference(
				'SEARCHER',
				SearcherTable::class,
				Join::on('this.SEARCHER_ID', 'ref.ID')
			)),
		];
	}
}
