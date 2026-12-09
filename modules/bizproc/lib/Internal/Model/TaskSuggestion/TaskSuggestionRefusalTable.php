<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\TaskSuggestion;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class TaskSuggestionRefusalTable
 *
 * The mark a user leaves by refusing the offer of the similar tasks: one row per user and type of
 * task, the pair held unique by the database. The whole state of the offer is derived from the two
 * stored numbers - the pause from LAST_REFUSED_AT, the disabled state from REFUSAL_COUNT - and there
 * is no column of state beside them, so returning the offers is the deletion of the row and nothing
 * else can disagree with it.
 *
 * The table is bound to no other one: b_bp_task and b_bp_task_user are written through CBPTaskService
 * only, and a mark outliving the task it was left over is harmless - the type of task, not the task,
 * is what it names.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_TaskSuggestionRefusal_Query query()
 * @method static EO_TaskSuggestionRefusal_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_TaskSuggestionRefusal_Result getById($id)
 * @method static EO_TaskSuggestionRefusal_Result getList(array $parameters = [])
 * @method static EO_TaskSuggestionRefusal_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\TaskSuggestion\EO_TaskSuggestionRefusal createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\TaskSuggestion\EO_TaskSuggestionRefusal_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\TaskSuggestion\EO_TaskSuggestionRefusal wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\TaskSuggestion\EO_TaskSuggestionRefusal_Collection wakeUpCollection($rows)
 */
final class TaskSuggestionRefusalTable extends DataManager
{
	use DeleteByFilterTrait;

	/**
	 * The count of refusals a mark turns the offers of its type off at. The only reading of the stored
	 * counter shared by everyone who asks it: the policy of the offer answers "disabled" by it, and the
	 * cleanup passes such a mark by.
	 */
	public const DISABLING_REFUSAL_COUNT = 2;

	/** The width of the similarity hash of TaskSimilarityHasher. */
	public const TYPE_KEY_LENGTH = 32;

	public static function getTableName(): string
	{
		return 'b_bp_task_suggestion_refusal';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('USER_ID'))
				->configureRequired()
			,
			(new StringField('TYPE_KEY'))
				->configureRequired()
				->configureSize(self::TYPE_KEY_LENGTH)
			,
			(new IntegerField('REFUSAL_COUNT'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new DatetimeField('LAST_REFUSED_AT'))
				->configureRequired()
			,
		];
	}
}
