<?php

namespace Bitrix\Timeman\Model\Report;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Fields;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\DateTime;

class FullReportTable extends DataManager
{
	private const CREATION_LOCK_CONNECTION = 'timeman_full_report_lock';
	private const CREATION_LOCK_TIMEOUT = 5;

	public const REPORT_TYPE_RECORD_REPORT = 'REPORT';
	public const REPORT_TYPE_RECORD_AI_REPORT = 'AI_REPORT';
	public const REPORT_TYPE_RECORD_ROBOT_REPORT = 'ROBOT_REPORT';

	public static function getTableName()
	{
		return 'b_timeman_report_full';
	}

	public static function buildDraftPeriodCondition(int $dateFrom, int $dateTo): string
	{
		$helper = static::getEntity()->getConnection()->getSqlHelper();
		$from = $helper->convertToDbDateTime(DateTime::createFromTimestamp($dateFrom));
		$to = $helper->convertToDbDateTime(DateTime::createFromTimestamp($dateTo));

		return "(ACTIVE <> 'Y' OR ACTIVE IS NULL) AND DATE_FROM = {$from} AND DATE_TO = {$to}";
	}

	/**
	 * @template T
	 * @param \Closure(): T $create
	 * @return T|null
	 */
	public static function withCreationLock(int $userId, \Closure $create): mixed
	{
		$pool = Application::getInstance()->getConnectionPool();
		// MySQL 5.6 supports one named lock per connection.
		/** @var Connection $connection */
		$connection = $pool->getConnection(self::CREATION_LOCK_CONNECTION)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::CREATION_LOCK_CONNECTION);
		$name = 'timeman:full-report-create:' . $userId;
		if (!static::withPrimaryReads(static fn () => $connection->lock($name, self::CREATION_LOCK_TIMEOUT)))
		{
			return null;
		}

		try
		{
			return $create();
		}
		finally
		{
			static::withPrimaryReads(static fn () => $connection->unlock($name));
		}
	}

	/**
	 * @template T
	 * @param \Closure(): T $read
	 * @return T
	 */
	public static function withPrimaryReads(\Closure $read): mixed
	{
		// The pool only records modified tables outside master-only mode.
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $read();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public static function getMap()
	{
		return [
			(new Fields\IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true),

			(new Fields\DatetimeField('TIMESTAMP_X')),
			(new Fields\BooleanField('ACTIVE'))
				->configureValues('N', 'Y')
				->configureDefaultValue('Y'),

			(new Fields\IntegerField('USER_ID'))
				->configureDefaultValue(0),

			(new Fields\DatetimeField('REPORT_DATE')),
			(new Fields\DatetimeField('DATE_FROM')),
			(new Fields\DatetimeField('DATE_TO')),

			(new Fields\TextField('TASKS')),
			(new Fields\TextField('EVENTS')),
			(new Fields\TextField('FILES')),
			(new Fields\TextField('REPORT', self::getEmojiModifiers())),
			(new Fields\TextField('REPORT_EXTENDED', self::getEmojiModifiers())),
			(new Fields\StringField('TYPE'))
				->configureDefaultValue(self::REPORT_TYPE_RECORD_REPORT),
			(new Fields\TextField('PLANS', self::getEmojiModifiers())),

			(new Fields\StringField('MARK'))
				->addValidator(new Fields\Validators\LengthValidator(null, 1))
				->configureDefaultValue('N'),

			(new Fields\StringField('APPROVE'))
				->addValidator(new Fields\Validators\LengthValidator(null, 1))
				->configureDefaultValue('N'),

			(new Fields\DatetimeField('APPROVE_DATE')),
			(new Fields\IntegerField('APPROVER'))
				->configureDefaultValue(0),

			(new Fields\IntegerField('FORUM_TOPIC_ID'))
				->configureDefaultValue(0),
		];
	}

	private static function getEmojiModifiers(): array
	{
		return [
			'save_data_modification' => [Emoji::class, 'getSaveModificator'],
			'fetch_data_modification' => [Emoji::class, 'getFetchModificator'],
		];
	}
}

