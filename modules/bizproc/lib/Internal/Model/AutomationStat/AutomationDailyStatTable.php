<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\AutomationStat;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * Class AutomationDailyStatTable
 *
 * Daily buckets of automation runs: one row per template and portal day, STARTED_CNT holding the
 * number of starts. The pair TEMPLATE_ID + STAT_DATE is the primary key, so a start increments an
 * existing bucket instead of adding a row per run. FAILED_CNT is reserved for the error rate and
 * stays zero until it is written.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_AutomationDailyStat_Query query()
 * @method static EO_AutomationDailyStat_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_AutomationDailyStat_Result getById($id)
 * @method static EO_AutomationDailyStat_Result getList(array $parameters = [])
 * @method static EO_AutomationDailyStat_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\AutomationStat\EO_AutomationDailyStat createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\AutomationStat\EO_AutomationDailyStat_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\AutomationStat\EO_AutomationDailyStat wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\AutomationStat\EO_AutomationDailyStat_Collection wakeUpCollection($rows)
 */
final class AutomationDailyStatTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_workflow_automation_stat';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('TEMPLATE_ID'))
				->configurePrimary()
			,
			(new DateField('STAT_DATE'))
				->configurePrimary()
			,
			(new IntegerField('STARTED_CNT'))
				->configureDefaultValue(0)
			,
			(new IntegerField('FAILED_CNT'))
				->configureDefaultValue(0)
			,
		];
	}
}
