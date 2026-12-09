<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\RunScan;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Class RunScanSourceStateTable
 *
 * The state of a source of the run scanner, one row per type of a scanner node: the queue of the source is walked
 * round by one cursor for every subscription of the type. No row - the queue is walked from its head.
 *
 * Fields:
 * <ul>
 * <li> TRIGGER_TYPE string(128) mandatory - the type of the scanner node, the source
 * <li> CURSOR_REFERENCE_AT datetime optional - the cursor of the queue: the moment the last candidate the passes got
 * past is counted from; the cursor is set by all three CURSOR_* fields, none of them - the head of the queue
 * <li> CURSOR_WORKFLOW_ID string(32) optional - the cursor of the queue: the run of that candidate
 * <li> CURSOR_EPISODE_KEY string(64) optional - the cursor of the queue: the key of the episode of that candidate
 * <li> CIRCLE_STARTED_AT datetime optional - the start of the circle of the queue the cursor is in
 * <li> CIRCLE_DUE bool optional default 'N' - a new circle is due at the end of the queue
 * <li> LAST_PASS_AT datetime optional - the moment of the last pass that read the source
 * <li> WINDOW_COST_MS int optional default 0 - the estimate of the time a window of the queue takes: the most costly
 * of the last windows
 * <li> CIRCLE_SECONDS int optional default 0 - the length of the last circle of the queue, up to four recheck periods:
 * the deferrals of the source live max(the recheck period, it)
 * <li> BAND_POSITIONS text optional - JSON, the threshold of a band in seconds => the position the band is read up to;
 * "windowCosts" => the costs of the last windows of the queue, ms, the oldest first
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RunScanSourceState_Query query()
 * @method static EO_RunScanSourceState_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RunScanSourceState_Result getById($id)
 * @method static EO_RunScanSourceState_Result getList(array $parameters = [])
 * @method static EO_RunScanSourceState_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanSourceState createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanSourceState_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanSourceState wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanSourceState_Collection wakeUpCollection($rows)
 */
final class RunScanSourceStateTable extends DataManager
{
	use DeleteByFilterTrait;
	use AddMergeTrait;

	public const CURSOR_WORKFLOW_ID_LENGTH = 32;
	public const CURSOR_EPISODE_KEY_LENGTH = RunScanMarkTable::EPISODE_KEY_LENGTH;

	public static function getTableName(): string
	{
		return 'b_bp_run_scan_source';
	}

	public static function getMap(): array
	{
		return [
			(new StringField('TRIGGER_TYPE'))
				->configurePrimary()
				->addValidator(new LengthValidator(1, RunScanSubscriptionTable::TRIGGER_TYPE_LENGTH))
			,
			(new DatetimeField('CURSOR_REFERENCE_AT'))
				->configureNullable()
			,
			(new StringField('CURSOR_WORKFLOW_ID'))
				->configureNullable()
				->addValidator(new LengthValidator(null, self::CURSOR_WORKFLOW_ID_LENGTH))
			,
			(new StringField('CURSOR_EPISODE_KEY'))
				->configureNullable()
				->addValidator(new LengthValidator(null, self::CURSOR_EPISODE_KEY_LENGTH))
			,
			(new DatetimeField('CIRCLE_STARTED_AT'))
				->configureNullable()
			,
			(new BooleanField('CIRCLE_DUE'))
				->configureStorageValues('N', 'Y')
				->configureDefaultValue(false)
			,
			(new DatetimeField('LAST_PASS_AT'))
				->configureNullable()
			,
			(new IntegerField('WINDOW_COST_MS'))
				->configureDefaultValue(0)
			,
			(new IntegerField('CIRCLE_SECONDS'))
				->configureDefaultValue(0)
			,
			(new TextField('BAND_POSITIONS'))
				->configureNullable()
			,
		];
	}
}
