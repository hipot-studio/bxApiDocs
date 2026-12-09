<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\RunScan;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Class RunScanSubscriptionTable
 *
 * A published scanner node of a handler template: one row per node, the pair HANDLER_TEMPLATE_ID +
 * TRIGGER_NAME held unique by the database. The row keeps what the scanner needs of the node and nothing the
 * base already knows (sources, publisher): the own conditions of the node, the moment its idle time is counted
 * from and its turn in the round of the deliveries. The cursor of the queue belongs to the source
 * ({@see RunScanSourceStateTable}). Turning the node off deletes the row, so turning it on again gives a new ID.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> HANDLER_TEMPLATE_ID int mandatory
 * <li> TRIGGER_NAME string(128) mandatory
 * <li> TRIGGER_TYPE string(128) mandatory
 * <li> THRESHOLD_SECONDS int mandatory - N of the node
 * <li> PARAMS array optional - the own conditions of the source
 * <li> COUNTED_FROM datetime mandatory - runs are not counted idle before it
 * <li> SERVED_AT datetime optional - the last pass the subscription had its share in
 * <li> DENIED_HASH string(32) optional - the hash of the decision of the base on the access its open refusals were
 *   brought in line with; none - they are read
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RunScanSubscription_Query query()
 * @method static EO_RunScanSubscription_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RunScanSubscription_Result getById($id)
 * @method static EO_RunScanSubscription_Result getList(array $parameters = [])
 * @method static EO_RunScanSubscription_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanSubscription createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanSubscription_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanSubscription wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanSubscription_Collection wakeUpCollection($rows)
 */
final class RunScanSubscriptionTable extends DataManager
{
	use DeleteByFilterTrait;

	public const TRIGGER_NAME_LENGTH = 128;
	public const TRIGGER_TYPE_LENGTH = 128;
	public const DENIED_HASH_LENGTH = 32;

	public static function getTableName(): string
	{
		return 'b_bp_run_scan_subscription';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('HANDLER_TEMPLATE_ID'))
				->configureRequired()
			,
			(new StringField('TRIGGER_NAME'))
				->configureRequired()
				->addValidator(new LengthValidator(1, self::TRIGGER_NAME_LENGTH))
			,
			(new StringField('TRIGGER_TYPE'))
				->configureRequired()
				->addValidator(new LengthValidator(1, self::TRIGGER_TYPE_LENGTH))
			,
			(new IntegerField('THRESHOLD_SECONDS'))
				->configureRequired()
			,
			(new ArrayField('PARAMS'))
				->configureSerializationJson()
				->configureNullable()
			,
			(new DatetimeField('COUNTED_FROM'))
				->configureRequired()
			,
			(new DatetimeField('SERVED_AT'))
				->configureNullable()
			,
			(new StringField('DENIED_HASH'))
				->configureNullable()
				->addValidator(new LengthValidator(null, self::DENIED_HASH_LENGTH))
			,
		];
	}
}
