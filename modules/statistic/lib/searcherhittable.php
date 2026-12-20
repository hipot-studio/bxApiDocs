<?php

namespace Bitrix\Statistic;

use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Statistic\Internal\SearchEntityBase;

final class SearcherHitTable extends SearchEntityBase
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_stat_searcher_hit';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new DatetimeField('DATE_HIT'))
				->configureNullable()
			,
			(new IntegerField('SEARCHER_ID'))
				->configureDefaultValue(0)
			,
			(new TextField('URL')),
			(new StringField('URL_404'))
				->configureSize(1)
				->configureDefaultValue('N')
			,
			(new StringField('IP'))
				->configureSize(15)
				->configureNullable()
			,
			(new TextField('USER_AGENT'))
				->configureNullable()
			,
			(new IntegerField('HIT_KEEP_DAYS'))
				->configureNullable()
			,
			(new StringField('SITE_ID'))
				->configureSize(2)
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
