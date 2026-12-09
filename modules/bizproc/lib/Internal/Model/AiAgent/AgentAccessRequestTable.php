<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\AiAgent;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Class AgentAccessRequestTable
 *
 * A request for access to a launched AI agent copy: one row per pair TEMPLATE_ID + USER_ID, the status lives
 * in it. Only pending and accepted hold the pair; a declined or closed request is turned back into pending by
 * the next request of the same pair. DECLINE_COUNT accumulates in the same row and stays a diagnostic: no
 * rule limits a request by the number of refusals.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> TEMPLATE_ID int mandatory
 * <li> USER_ID int mandatory
 * <li> STATUS enum mandatory
 * <li> DECLINE_COUNT int mandatory default 0
 * <li> IS_OUTCOME_NOTIFIED bool mandatory default Y for historical resolved requests
 * <li> CREATED_AT datetime mandatory default current datetime
 * <li> DECIDED_AT datetime optional
 * <li> DECIDED_BY int optional
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_AgentAccessRequest_Query query()
 * @method static EO_AgentAccessRequest_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_AgentAccessRequest_Result getById($id)
 * @method static EO_AgentAccessRequest_Result getList(array $parameters = [])
 * @method static EO_AgentAccessRequest_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\AiAgent\EO_AgentAccessRequest createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\AiAgent\EO_AgentAccessRequest_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\AiAgent\EO_AgentAccessRequest wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\AiAgent\EO_AgentAccessRequest_Collection wakeUpCollection($rows)
 */
class AgentAccessRequestTable extends DataManager
{
	use AddInsertIgnoreTrait;
	use DeleteByFilterTrait;

	public const STATUS_PENDING = 'pending';
	public const STATUS_ACCEPTED = 'accepted';
	public const STATUS_DECLINED = 'declined';
	public const STATUS_CLOSED = 'closed';

	/**
	 * @return list<string>
	 */
	public static function getStatuses(): array
	{
		return [
			self::STATUS_PENDING,
			self::STATUS_ACCEPTED,
			self::STATUS_DECLINED,
			self::STATUS_CLOSED,
		];
	}

	/**
	 * The statuses that hold the pair: while the request is in one of them, a new request of the same pair is
	 * not created.
	 *
	 * @return list<string>
	 */
	public static function getLockingStatuses(): array
	{
		return [
			self::STATUS_PENDING,
			self::STATUS_ACCEPTED,
		];
	}

	public static function getTableName(): string
	{
		return 'b_bp_ai_agent_access_request';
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
			(new EnumField('STATUS'))
				->configureRequired()
				->configureValues(self::getStatuses())
				->addValidator(new LengthValidator(1, 16))
			,
			(new IntegerField('DECLINE_COUNT'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new BooleanField('IS_OUTCOME_NOTIFIED'))
				->configureRequired()
				->configureValues('N', 'Y')
				->configureDefaultValue('Y')
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
			(new DatetimeField('DECIDED_AT'))
				->configureNullable()
			,
			(new IntegerField('DECIDED_BY'))
				->configureNullable()
			,
		];
	}
}
