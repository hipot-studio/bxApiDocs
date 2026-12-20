<?php

namespace Bitrix\Statistic;

use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Statistic\Internal\SearchEntityBase;

final class SearcherDayTable extends SearchEntityBase
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_stat_searcher_day';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new DateField('DATE_STAT'))
				->configureNullable()
			,
			(new DatetimeField('DATE_LAST'))
				->configureNullable()
			,
			(new IntegerField('SEARCHER_ID'))
				->configureDefaultValue(0)
			,
			(new IntegerField('TOTAL_HITS'))
				->configureDefaultValue(0)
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
