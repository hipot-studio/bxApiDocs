<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Approval;

use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\OneToMany;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * A set of approval rules belonging to one employee.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> OWNER_ID int mandatory
 * <li> NAME string(255) mandatory
 * <li> IS_ACTIVE bool optional default 'Y'
 * <li> CREATED_DATE datetime optional default current datetime
 * <li> MODIFIED datetime optional default current datetime
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RuleSet_Query query()
 * @method static EO_RuleSet_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RuleSet_Result getById($id)
 * @method static EO_RuleSet_Result getList(array $parameters = [])
 * @method static EO_RuleSet_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_RuleSet createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_RuleSet_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_RuleSet wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_RuleSet_Collection wakeUpCollection($rows)
 */
class RuleSetTable extends DataManager
{
	use ORM\Data\Internal\DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_approval_rule_set';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('OWNER_ID'))
				->configureRequired(),
			(new StringField('NAME'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 255)),
			(new BooleanField('IS_ACTIVE'))
				->configureStorageValues('N', 'Y')
				->configureDefaultValue(true),
			(new DatetimeField('CREATED_DATE'))
				->configureDefaultValue(static fn() => new DateTime()),
			(new DatetimeField('MODIFIED'))
				->configureDefaultValue(static fn() => new DateTime()),
			(new OneToMany('RULES', RuleTable::class, 'SET'))
				->configureJoinType('inner'),
			(new OneToMany('ASSIGNMENTS', RuleSetUserTable::class, 'SET'))
				->configureJoinType('inner'),
		];
	}
}
