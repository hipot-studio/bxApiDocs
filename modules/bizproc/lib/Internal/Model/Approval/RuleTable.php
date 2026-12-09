<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Approval;

use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\ORM\Query\Join;

/**
 * One rule of an approval rule set.
 *
 * GROUPS holds the ordered condition groups of the rule as JSON: a group belongs to exactly one rule and
 * is never read without it, so a table of its own would only add a join to every read of a set.
 * DOCUMENT_TYPE is empty for a rule that applies to a document of any type.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> SET_ID int mandatory
 * <li> SORT int optional default 10
 * <li> LOGIC string(3) mandatory - AND or OR over the groups
 * <li> OUTCOME string(10) mandatory - APPROVE, REJECT or MANUAL
 * <li> DOCUMENT_TYPE string(128) optional
 * <li> GROUPS array optional
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Rule_Query query()
 * @method static EO_Rule_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Rule_Result getById($id)
 * @method static EO_Rule_Result getList(array $parameters = [])
 * @method static EO_Rule_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_Rule createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_Rule_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_Rule wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_Rule_Collection wakeUpCollection($rows)
 */
class RuleTable extends DataManager
{
	use ORM\Data\Internal\DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_approval_rule';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('SET_ID'))
				->configureRequired(),
			(new IntegerField('SORT'))
				->configureDefaultValue(10),
			(new StringField('LOGIC'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 3)),
			(new StringField('OUTCOME'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 10)),
			(new StringField('DOCUMENT_TYPE'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 128)),
			(new ArrayField('GROUPS'))
				->configureSerializationJson()
				->configureNullable(),
			new Reference(
				'SET',
				RuleSetTable::class,
				Join::on('this.SET_ID', 'ref.ID'),
			),
		];
	}
}
