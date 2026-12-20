<?php

namespace Bitrix\Call\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
use Bitrix\Main\ORM\Data\AddStrategy\Merge;
use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;

/**
 * Class CallUserLogTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_CallUserLog_Query query()
 * @method static EO_CallUserLog_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_CallUserLog_Result getById($id)
 * @method static EO_CallUserLog_Result getList(array $parameters = [])
 * @method static EO_CallUserLog_Entity getEntity()
 * @method static \Bitrix\Call\Model\EO_CallUserLog createObject($setDefaultValues = true)
 * @method static \Bitrix\Call\Model\EO_CallUserLog_Collection createCollection()
 * @method static \Bitrix\Call\Model\EO_CallUserLog wakeUpObject($row)
 * @method static \Bitrix\Call\Model\EO_CallUserLog_Collection wakeUpCollection($rows)
 */
class CallUserLogTable extends DataManager
{
	use AddMergeTrait;
	use DeleteByFilterTrait;
	public const STATUS_INITIATED = 'initiated';
	public const STATUS_ANSWERED = 'answered';
	public const STATUS_DECLINED = 'declined';
	public const STATUS_MISSED = 'missed';

	public const SOURCE_TYPE_CALL = 'call';
	public const SOURCE_TYPE_VOXIMPLANT = 'voximplant';

	public const DIRECTION_INCOMING = 'incoming';
	public const DIRECTION_OUTGOING = 'outgoing';

	protected static function getMergeStrategy(): AddStrategy
	{
		return new Merge(
			static::getEntity(),
			['SOURCE_TYPE', 'SOURCE_CALL_ID', 'USER_ID']
		);
	}

	public static function getTableName(): string
	{
		return 'b_call_userlog';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),

			(new StringField('SOURCE_TYPE'))
				->configureRequired()
				->configureSize(64),

			(new IntegerField('SOURCE_CALL_ID'))
				->configureRequired(),

			(new IntegerField('USER_ID'))
				->configureRequired(),

			(new StringField('STATUS'))
				->configureRequired()
				->configureSize(64),

			(new DatetimeField('STATUS_TIME'))
				->configureRequired()
				->configureDefaultValue(function()
				{
					return new DateTime();
				}),

			(new StringField('DIRECTION'))
				->configureSize(16)
				->configureNullable(),

			// Relations
			(new Reference(
				'USER',
				\Bitrix\Main\UserTable::class,
				Join::on('this.USER_ID', 'ref.ID')
			)),

			(new Reference(
				'IM_CALL',
				CallTable::class,
				Join::on('this.SOURCE_CALL_ID', 'ref.ID')
					->where('this.SOURCE_TYPE', self::SOURCE_TYPE_CALL)
			)),

			(new Reference(
				'VOXIMPLANT_STAT',
				\Bitrix\Voximplant\StatisticTable::class,
				Join::on('this.SOURCE_CALL_ID', 'ref.ID')
					->where('this.SOURCE_TYPE', self::SOURCE_TYPE_VOXIMPLANT)
			)),
		];
	}

	public static function addIndexRecord(\Bitrix\Call\Internals\CallLogIndex $index): void
	{
		if ($index->getCallLogId() === 0)
		{
			return;
		}

		$insertData = self::prepareParamsForIndex($index);

		try
		{
			CallUserLogIndexTable::add($insertData);
		}
		catch (\Bitrix\Main\DB\SqlQueryException)
		{
			self::updateIndexRecord($index);
		}
	}

	public static function updateIndexRecord(\Bitrix\Call\Internals\CallLogIndex $index): void
	{
		if ($index->getCallLogId() === 0)
		{
			return;
		}

		$updateData = self::prepareParamsForIndex($index);

		CallUserLogIndexTable::updateIndex(
			$index->getCallLogId(),
			'USERLOG_ID',
			$updateData
		);
	}

	/**
	 * The owner goes into the row twice, and the two are written together or not at all: the column is what the
	 * reader filters by, the term of OwnerTerm is what makes the owner a condition of the fulltext pass.
	 *
	 * The term is handed over raw, next to the rest of the content: the builder transforms everything it is given
	 * at once, so a term transformed beforehand would be transformed a second time. It rides the same call rather
	 * than one of its own because the builder measures whatever one call is given against the threshold of the
	 * portal and drops it whole, and a short term alone would go missing on a portal that raised that threshold. A
	 * row whose call left nothing to index is the one place the term travels alone.
	 *
	 * An index that names no owner writes neither, as the rows written before the column, and the search reads such a
	 * row as not filled. The pass that fills those rows ({@see \Bitrix\Call\Update\CallUserLogOwnerBackfill}) fills
	 * only the rows written before it is over: once it has finished, nothing attaches it again, and a row without an
	 * owner written later keeps the whole search on its slow shape. No writer of the module takes this path today:
	 * the journal names the user of its row as the owner of every index it writes.
	 */
	private static function prepareParamsForIndex(\Bitrix\Call\Internals\CallLogIndex $index): array
	{
		$content = self::generateSearchContent($index);
		$ownerId = $index->getOwnerId();
		if ($ownerId !== null)
		{
			$ownerTerm = \Bitrix\Call\Internals\OwnerTerm::raw($ownerId);
			$content = $content === '' ? $ownerTerm : $content . ' ' . $ownerTerm;
		}

		return [
			'USERLOG_ID' => $index->getCallLogId(),
			'USER_ID' => $ownerId,
			'SEARCH_CONTENT' => \Bitrix\Main\Search\MapBuilder::create()
				->addText($content)
				->build(),
			'SEARCH_TITLE' => \Bitrix\Main\Search\MapBuilder::create()->addText(self::generateSearchTitle($index))->build(),
		];
	}

	public static function generateSearchContent(\Bitrix\Call\Internals\CallLogIndex $index): string
	{
		$parts = [];

		if (!empty($index->getClearedTitle()))
		{
			$parts[] = $index->getClearedTitle();
		}

		$userNames = $index->getClearedUserNames();
		if (!empty($userNames))
		{
			$parts = array_merge($parts, $userNames);
		}

		$phoneNumbers = $index->getClearedPhoneNumbers();
		if (!empty($phoneNumbers))
		{
			$parts = array_merge($parts, $phoneNumbers);
		}

		return implode(' ', $parts);
	}

	public static function generateSearchTitle(\Bitrix\Call\Internals\CallLogIndex $index): string
	{
		$title = $index->getClearedTitle();
		if (!empty($title))
		{
			return $title;
		}

		$userNames = $index->getClearedUserNames();
		if (!empty($userNames))
		{
			return $userNames[0];
		}

		$phoneNumbers = $index->getClearedPhoneNumbers();
		if (!empty($phoneNumbers))
		{
			return $phoneNumbers[0];
		}

		return '';
	}
}
