<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2012 Bitrix
 */
namespace Bitrix\Sender\Integration\VoxImplant;

use Bitrix\Main\Entity;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type;
use Bitrix\Sender\Internals\Model\Posting\RecipientTable;

Loc::loadMessages(__FILE__);

/**
 * Class CallLogTable
 * @package Bitrix\Sender\Integration\VoxImplant
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_CallLog_Query query()
 * @method static EO_CallLog_Result getByPrimary($primary, array $parameters = array())
 * @method static EO_CallLog_Result getById($id)
 * @method static EO_CallLog_Result getList(array $parameters = array())
 * @method static EO_CallLog_Entity getEntity()
 * @method static \Bitrix\Sender\Integration\VoxImplant\EO_CallLog createObject($setDefaultValues = true)
 * @method static \Bitrix\Sender\Integration\VoxImplant\EO_CallLog_Collection createCollection()
 * @method static \Bitrix\Sender\Integration\VoxImplant\EO_CallLog wakeUpObject($row)
 * @method static \Bitrix\Sender\Integration\VoxImplant\EO_CallLog_Collection wakeUpCollection($rows)
 */
class CallLogTable extends Entity\DataManager
{
	public const MAX_CALL_TIMEOUT = 900;

	/**
	 * Get recipient id by call id.
	 *
	 * @return integer|null
	 */
	public static function getRecipientIdByCallId($callId)
	{
		$row = static::getRowById(array('CALL_ID' => $callId));
		return $row ? $row['RECIPIENT_ID'] : null;
	}

	/**
	 * Get count of calls that may still be in progress.
	 * The call timeout applies only to calls of the given message,
	 * calls of other messages are counted within the maximal timeout.
	 *
	 * @param int $callTimeout Seconds after start when a call without result is considered finished.
	 * @param string|null $messageId Message ID the call timeout belongs to.
	 * @return int
	 */
	public static function getActualCallCount(int $callTimeout = self::MAX_CALL_TIMEOUT, ?string $messageId = null)
	{
		$filter = array('>DATE_INSERT' => static::getFilterCurrentDate());
		if ($messageId && $callTimeout < self::MAX_CALL_TIMEOUT)
		{
			$filter[] = array(
				'LOGIC' => 'OR',
				'>DATE_INSERT' => static::getFilterCurrentDate($callTimeout),
				'!=RECIPIENT.POSTING.LETTER.MESSAGE_ID' => $messageId,
				'=RECIPIENT.POSTING.LETTER.MESSAGE_ID' => null,
			);
		}

		return static::getCount($filter);
	}

	protected static function getFilterCurrentDate(int $callTimeout = self::MAX_CALL_TIMEOUT)
	{
		$dateTime = new Type\DateTime();
		return $dateTime->add("-{$callTimeout} seconds");
	}

	/**
	 * Remove by call id.
	 *
	 * @param integer $callId Call ID.
	 * @return void
	 */
	public static function removeByCallId($callId = null)
	{
		$list = static::getList(array(
			'select' => array('CALL_ID', 'RECIPIENT_ID'),
			'filter' => array(
				'LOGIC' => 'OR',
				'=CALL_ID' => $callId,
				'<DATE_INSERT' => static::getFilterCurrentDate(),
			)
		));
		foreach ($list as $item)
		{
			static::delete($item);
		}
	}

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_sender_call_log';
	}

	/**
	 * Get map.
	 *
	 * @return array
	 */
	public static function getMap()
	{
		return array(
			'CALL_ID' => array(
				'data_type' => 'string',
				'primary' => true,
			),
			'RECIPIENT_ID' => array(
				'data_type' => 'integer',
				'primary' => true,
			),
			'DATE_INSERT' => array(
				'data_type' => 'datetime',
				'required' => true,
				'default_value' => new Type\DateTime(),
			),
			'RECIPIENT' => array(
				'data_type' => RecipientTable::class,
				'reference' => array('=this.RECIPIENT_ID' => 'ref.ID'),
			),
		);
	}
}