<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/**
 * @internal
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_FilterUserOption_Query query()
 * @method static EO_FilterUserOption_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_FilterUserOption_Result getById($id)
 * @method static EO_FilterUserOption_Result getList(array $parameters = [])
 * @method static EO_FilterUserOption_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection wakeUpCollection($rows)
 */
final class FilterUserOptionTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_user_option';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			new IntegerField('USER_ID'),
			new StringField('CATEGORY'),
			new StringField('NAME'),
			new StringField('COMMON'),
			(new TextField('VALUE'))->configureNullable(),
		];
	}
}
