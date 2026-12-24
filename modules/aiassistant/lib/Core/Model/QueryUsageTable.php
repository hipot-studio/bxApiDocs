<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\MergeTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;

/**
 * Class QueryUsageTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_QueryUsage_Query query()
 * @method static EO_QueryUsage_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_QueryUsage_Result getById($id)
 * @method static EO_QueryUsage_Result getList(array $parameters = [])
 * @method static EO_QueryUsage_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Core\Model\EO_QueryUsage createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Core\Model\EO_QueryUsage wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection wakeUpCollection($rows)
 */
class QueryUsageTable extends DataManager
{
	use DeleteByFilterTrait, MergeTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_query_usage';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('USER_ID'))
				->configureRequired(),
			(new StringField('USAGE_PERIOD'))
				->configureRequired(),
			(new IntegerField('USAGE_COUNT'))
				->configureRequired(),
			(new DatetimeField('DATE_MODIFY'))
				->configureRequired(),
		];
	}
}