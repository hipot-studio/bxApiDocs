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

/**
 * Class RunScanRefusalTable
 *
 * An access refusal of the pair "subscription - source template", one row per period of the refusal: the pair
 * is unique, so the refusal is logged once while the row lives ({@see addInsertIgnore()}), and the row is
 * closed when the right comes back. Source 0 is the refusal of the whole subscription.
 *
 * A pair whose right came back keeps its row for the catch-up: CATCHUP_STARTED is set, and the runs of the template
 * of the pair the cursor of the source walked past while the pair was refused are read again by that template, a
 * batch a pass, from the position CATCHUP_STARTED + CATCHUP_WORKFLOW_ID (the moment of the start of the last run
 * read and its id; no id - from the first run of the template). Such a row is no refusal.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> SUBSCRIPTION_ID int mandatory
 * <li> SOURCE_TEMPLATE_ID int optional default 0
 * <li> CODE string(64) mandatory - the code of the base
 * <li> REFUSED_AT datetime mandatory - the beginning of the period of the refusal
 * <li> CATCHUP_STARTED datetime optional - set: the row is a catch-up, the moment of its position
 * <li> CATCHUP_WORKFLOW_ID string(32) optional - the run of the position of the catch-up, none - the first one
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RunScanRefusal_Query query()
 * @method static EO_RunScanRefusal_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RunScanRefusal_Result getById($id)
 * @method static EO_RunScanRefusal_Result getList(array $parameters = [])
 * @method static EO_RunScanRefusal_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanRefusal createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanRefusal_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanRefusal wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\RunScan\EO_RunScanRefusal_Collection wakeUpCollection($rows)
 */
final class RunScanRefusalTable extends DataManager
{
	use DeleteByFilterTrait;
	use AddInsertIgnoreTrait;
	use UpdateByFilterTrait;

	public const WHOLE_SUBSCRIPTION = 0;
	public const CATCHUP_WORKFLOW_ID_LENGTH = 32;
	public const UNIQUE_KEY = ['SUBSCRIPTION_ID', 'SOURCE_TEMPLATE_ID'];
	/** The queue of catch-ups: the rows with CATCHUP_STARTED, read without the open refusals. */
	public const CATCHUP_INDEX = ['CATCHUP_STARTED', 'SUBSCRIPTION_ID'];

	public static function getTableName(): string
	{
		return 'b_bp_run_scan_refusal';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('SUBSCRIPTION_ID'))
				->configureRequired()
			,
			(new IntegerField('SOURCE_TEMPLATE_ID'))
				->configureDefaultValue(self::WHOLE_SUBSCRIPTION)
			,
			(new StringField('CODE'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 64))
			,
			(new DatetimeField('REFUSED_AT'))
				->configureRequired()
			,
			(new DatetimeField('CATCHUP_STARTED'))
				->configureNullable()
			,
			(new StringField('CATCHUP_WORKFLOW_ID'))
				->configureNullable()
				->addValidator(new LengthValidator(null, self::CATCHUP_WORKFLOW_ID_LENGTH))
			,
		];
	}

	protected static function getInsertIgnoreStrategy(): AddStrategy
	{
		return new InsertIgnore(static::getEntity(), self::UNIQUE_KEY);
	}
}
