<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\RunScan;

use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\AddStrategy\InsertIgnore;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * Class RunScanMarkTable
 *
 * The marks the scanner leaves on runs, shared by every scanner node. The key SUBSCRIPTION_ID + WORKFLOW_ID +
 * MARK_KEY + KIND is unique, so a second mark of the same episode is not written ({@see addInsertIgnore()});
 * MARK_KEY is the hash of the type of the node and the key of the episode
 * ({@see \Bitrix\Bizproc\Internal\Repository\RunScan\RunScanMarkKey::hash()}), so the episodes of two sources never
 * share a mark. Subscription 0 is a mark of the run, not of a subscription:
 * - delivery: the firing of an episode for a subscription, STATE attempt (ATTEMPTS started, 1..3), delivered or
 *   failed;
 * - deferred: a legal wait of the run and its episode, with no subscription (0): shared by the subscriptions of the
 *   source that take it ({@see \Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanDeferringSource}),
 *   rechecked after a while counted from CREATED_AT;
 * - excluded: a property of the run itself (handler, child, test run, debug), with no subscription (0), no type and
 *   no episode, the reason in EXCLUSION_CODE.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> SUBSCRIPTION_ID int optional default 0
 * <li> TRIGGER_TYPE string(128) optional default ''
 * <li> WORKFLOW_ID string(32) mandatory
 * <li> EPISODE_KEY string(64) optional default '' - the episode as the source keys it
 * <li> MARK_KEY string(32) mandatory - the hash of TRIGGER_TYPE and EPISODE_KEY
 * <li> REFERENCE_AT datetime optional - the moment the source counts the episode from
 * <li> CREATED_AT datetime optional default current datetime
 * <li> KIND string(16) mandatory
 * <li> STATE string(16) optional default ''
 * <li> ATTEMPTS int optional default 0 - delivery attempts started
 * <li> EXCLUSION_CODE string(32) optional
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RunScanMark_Query query()
 * @method static EO_RunScanMark_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RunScanMark_Result getById($id)
 * @method static EO_RunScanMark_Result getList(array $parameters = [])
 * @method static EO_RunScanMark_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanMark createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanMark_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanMark wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanMark_Collection wakeUpCollection($rows)
 */
final class RunScanMarkTable extends DataManager
{
	use DeleteByFilterTrait;
	use AddInsertIgnoreTrait;
	// the transition of an attempt is taken by the write that matched it, never by a read before it
	use UpdateByFilterTrait;

	public const KIND_DELIVERY = 'delivery';
	public const KIND_DEFERRED = 'deferred';
	public const KIND_EXCLUDED = 'excluded';

	public const STATE_ATTEMPT = 'attempt';
	public const STATE_DELIVERED = 'delivered';
	public const STATE_FAILED = 'failed';

	public const NO_SUBSCRIPTION = 0;
	public const EPISODE_KEY_LENGTH = 64;
	public const MARK_KEY_LENGTH = 32;
	public const UNIQUE_KEY = ['SUBSCRIPTION_ID', 'WORKFLOW_ID', 'MARK_KEY', 'KIND'];
	/** The index the closing marks of a portion of runs are read from alone, with no row of the table. */
	public const CLOSING_INDEX = ['WORKFLOW_ID', 'KIND', 'SUBSCRIPTION_ID', 'STATE', 'MARK_KEY', 'CREATED_AT'];
	/** The index of the list of retries and of the deferrals of a source that expired within a circle. */
	public const SUBSCRIPTION_STATE_INDEX = ['SUBSCRIPTION_ID', 'KIND', 'STATE', 'CREATED_AT'];

	public static function getTableName(): string
	{
		return 'b_bp_run_scan_mark';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('SUBSCRIPTION_ID'))
				->configureDefaultValue(self::NO_SUBSCRIPTION)
			,
			(new StringField('TRIGGER_TYPE'))
				->configureDefaultValue('')
				->addValidator(new LengthValidator(null, RunScanSubscriptionTable::TRIGGER_TYPE_LENGTH))
			,
			(new StringField('WORKFLOW_ID'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 32))
			,
			(new StringField('EPISODE_KEY'))
				->configureDefaultValue('')
				->addValidator(new LengthValidator(null, self::EPISODE_KEY_LENGTH))
			,
			(new StringField('MARK_KEY'))
				->configureRequired()
				->addValidator(new LengthValidator(self::MARK_KEY_LENGTH, self::MARK_KEY_LENGTH))
			,
			(new DatetimeField('REFERENCE_AT'))
				->configureNullable()
			,
			(new DatetimeField('CREATED_AT'))
				->configureDefaultValue(static fn() => new DateTime())
			,
			(new StringField('KIND'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 16))
			,
			(new StringField('STATE'))
				->configureDefaultValue('')
				->addValidator(new LengthValidator(null, 16))
			,
			(new IntegerField('ATTEMPTS'))
				->configureDefaultValue(0)
			,
			(new StringField('EXCLUSION_CODE'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 32))
			,
		];
	}

	protected static function getInsertIgnoreStrategy(): AddStrategy
	{
		return new InsertIgnore(static::getEntity(), self::UNIQUE_KEY);
	}
}
