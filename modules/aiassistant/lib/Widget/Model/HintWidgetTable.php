<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Widget\Model;

use Bitrix\Main\Entity\IntegerField;
use Bitrix\Main\Entity\StringField;
use Bitrix\Main\Entity\TextField;
use Bitrix\Main\Entity\BooleanField;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\Type\DateTime;

/**
 * Class HintWidgetTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_HintWidget_Query query()
 * @method static EO_HintWidget_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_HintWidget_Result getById($id)
 * @method static EO_HintWidget_Result getList(array $parameters = [])
 * @method static EO_HintWidget_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Widget\Model\EO_HintWidget createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Widget\Model\EO_HintWidget wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection wakeUpCollection($rows)
 */
class HintWidgetTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_widget_hint';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('USER_ID'))
				->configureRequired()
				->configurePrimary(),

			(new StringField('HINT_ID'))
				->configureDefaultValue(null),

			(new TextField('TITLE'))
				->configureDefaultValue(null),

			(new TextField('CONTENT'))
				->configureDefaultValue(null),

			(new TextField('MESSAGE'))
				->configureDefaultValue(null),

			(new BooleanField('SKIP_NOTIFY_MESSAGE'))
				->configureValues(0, 1)
				->configureDefaultValue(0),

			(new IntegerField('TRIGGER_PROGRESS_ID'))
				->configureDefaultValue(0),

			(new StringField('SCENARIO_ID'))
				->configureDefaultValue(''),

			(new TextField('CONTEXT'))
				->configureDefaultValue(null),

			(new ArrayField('BUTTONS'))
				->configureDefaultValue(null),

			(new IntegerField('TTL'))
				->configureRequired(),

			(new DatetimeField('CREATED_AT'))
				->configurePrimary()
				->configureDefaultValue(function () {
					return new DateTime();
				}),

			(new DatetimeField('EXPIRES_AT'))
				->configureDefaultValue(function () {
					return new DateTime();
				}),
		];
	}
}
