<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Approval;

use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;

/**
 * A rule set handed by a head to a subordinate. The pair set + user is the key: a set is handed to an
 * employee once, and the row outlives a lost subordination so the head can take it back themselves.
 *
 * Fields:
 * <ul>
 * <li> SET_ID int mandatory
 * <li> USER_ID int mandatory
 * <li> ASSIGNED_BY int mandatory
 * <li> ASSIGNED_DATE datetime optional default current datetime
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RuleSetUser_Query query()
 * @method static EO_RuleSetUser_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RuleSetUser_Result getById($id)
 * @method static EO_RuleSetUser_Result getList(array $parameters = [])
 * @method static EO_RuleSetUser_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_RuleSetUser createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_RuleSetUser_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_RuleSetUser wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_RuleSetUser_Collection wakeUpCollection($rows)
 */
class RuleSetUserTable extends DataManager
{
	use ORM\Data\Internal\DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_approval_rule_set_user';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('SET_ID'))
				->configurePrimary(),
			(new IntegerField('USER_ID'))
				->configurePrimary(),
			(new IntegerField('ASSIGNED_BY'))
				->configureRequired(),
			(new DatetimeField('ASSIGNED_DATE'))
				->configureDefaultValue(static fn() => new DateTime()),
			new Reference(
				'SET',
				RuleSetTable::class,
				Join::on('this.SET_ID', 'ref.ID'),
			),
		];
	}
}
