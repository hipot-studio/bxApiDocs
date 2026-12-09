<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\AiAgent;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Class AgentMemberTable
 *
 * A user of a launched AI agent copy. The pair TEMPLATE_ID + USER_ID is the key: a person takes part in a copy
 * once. STATE keeps the delayed removal of a member: the row waits in pending_revoke until the value is taken
 * out of the audience of the agent, and only then disappears. AUDIENCE_CONSTANT_IDS records the constants
 * where this membership inserted its value. A legacy IS_AUDIENCE_APPLIED flag alone proves no ownership.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> TEMPLATE_ID int mandatory
 * <li> USER_ID int mandatory
 * <li> STATE enum mandatory default active
 * <li> IS_AUDIENCE_APPLIED bool mandatory default N
 * <li> AUDIENCE_CONSTANT_IDS array optional; null means unknown legacy provenance
 * <li> CREATED_AT datetime mandatory default current datetime
 * <li> CREATED_BY int mandatory
 * <li> REVOKE_REQUESTED_AT datetime optional
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_AgentMember_Query query()
 * @method static EO_AgentMember_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_AgentMember_Result getById($id)
 * @method static EO_AgentMember_Result getList(array $parameters = [])
 * @method static EO_AgentMember_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\AiAgent\EO_AgentMember createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\AiAgent\EO_AgentMember_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\AiAgent\EO_AgentMember wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\AiAgent\EO_AgentMember_Collection wakeUpCollection($rows)
 */
class AgentMemberTable extends DataManager
{
	use AddInsertIgnoreTrait;
	use DeleteByFilterTrait;

	public const STATE_ACTIVE = 'active';
	public const STATE_PENDING_REVOKE = 'pending_revoke';

	/**
	 * @return list<string>
	 */
	public static function getStates(): array
	{
		return [
			self::STATE_ACTIVE,
			self::STATE_PENDING_REVOKE,
		];
	}

	public static function getTableName(): string
	{
		return 'b_bp_ai_agent_member';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('TEMPLATE_ID'))
				->configureRequired()
			,
			(new IntegerField('USER_ID'))
				->configureRequired()
			,
			(new EnumField('STATE'))
				->configureRequired()
				->configureValues(self::getStates())
				->configureDefaultValue(self::STATE_ACTIVE)
				->addValidator(new LengthValidator(1, 16))
			,
			(new BooleanField('IS_AUDIENCE_APPLIED'))
				->configureRequired()
				->configureValues('N', 'Y')
				->configureDefaultValue('N')
			,
			(new ArrayField('AUDIENCE_CONSTANT_IDS'))
				->configureNullable()
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
			(new IntegerField('CREATED_BY'))
				->configureRequired()
			,
			(new DatetimeField('REVOKE_REQUESTED_AT'))
				->configureNullable()
			,
		];
	}
}
