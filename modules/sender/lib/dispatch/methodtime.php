<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2012 Bitrix
 */
namespace Bitrix\Sender\Dispatch;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sender\Entity;

Loc::loadMessages(__FILE__);

class MethodTime implements iMethod
{
	/** @var DateTime $dateTime Date. */
	protected $dateTime;

	/** @var Entity\Letter $letter Letter. */
	private $letter;

	/**
	 * Constructor.
	 *
	 * @param Entity\Letter $letter Letter.
	 */
	public function __construct(Entity\Letter $letter)
	{
		$this->letter = $letter;
	}

	/**
	 * Parse the send time the user entered in his own time zone.
	 *
	 * @param string|null $value Date and time in the culture format.
	 * @return DateTime|null Server time, or null when the value is not a date.
	 */
	public static function createDateTimeFromUserTime(?string $value): ?DateTime
	{
		if (!DateTime::isCorrect($value))
		{
			return null;
		}

		if (!\CTimeZone::Enabled())
		{
			return new DateTime($value);
		}

		$userTimeZone = self::getUserTimeZone();
		if ($userTimeZone)
		{
			// parsed in the zone of the user, the time is right on both sides of a DST switch of either zone
			return DateTime::createFromTimestamp((new DateTime($value, null, $userTimeZone))->getTimestamp());
		}

		// the zone is not known by name: the offset is taken for the send moment, not for now.
		// The moment is not known before the offset, so the offset for the entered wall clock read
		// as server time gives it first, and the offset for that moment is the one to apply.
		$time = new DateTime($value);
		$wallClock = $time->getTimestamp();
		$offset = \CTimeZone::GetOffset(null, false, $time);
		$offset = \CTimeZone::GetOffset(null, false, DateTime::createFromTimestamp($wallClock - $offset));

		return DateTime::createFromTimestamp($wallClock - $offset);
	}

	/**
	 * Time zone of the current user as \CTimeZone::GetOffset resolves it.
	 */
	private static function getUserTimeZone(): ?\DateTimeZone
	{
		global $USER;

		$name = '';
		if (is_object($USER))
		{
			$name = (string)$USER->GetParam('TIME_ZONE');
			if ($name === '' && \CTimeZone::IsAutoTimeZone($USER->GetParam('AUTO_TIME_ZONE')))
			{
				$name = (string)\CTimeZone::getTzCookie();
			}
		}

		if ($name === '')
		{
			$name = Option::get('main', 'default_time_zone', '');
		}

		if ($name === '')
		{
			return null;
		}

		try
		{
			return new \DateTimeZone($name);
		}
		catch (\Exception)
		{
			return null;
		}
	}

	/**
	 * Apply method.
	 *
	 * @param DateTime $dateTime Date.
	 */
	public function setDateTime(DateTime $dateTime)
	{
		$this->dateTime = $dateTime;
	}

	/**
	 * Apply method.
	 *
	 * @return DateTime
	 */
	public function getDateTime()
	{
		return $this->dateTime;
	}

	/**
	 * Apply method.
	 *
	 * @return void
	 */
	public function apply()
	{
		$this->letter->plan($this->dateTime);
	}

	/**
	 * Revoke method.
	 *
	 * @return void
	 */
	public function revoke()
	{
		if (!$this->letter->getState()->isReady())
		{
			$this->letter->getState()->ready();
		}
	}

	/**
	 * Get code.
	 *
	 * @return string
	 */
	public function getCode()
	{
		return Method::TIME;
	}
}