<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2012 Bitrix
 */
namespace Bitrix\Sender;

use Bitrix\Main;
use Bitrix\Main\DB\Exception;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Type;
use Bitrix\Sender\Dispatch\MethodSchedule;
use Bitrix\Sender\Dispatch\ScheduleClock;
use Bitrix\Sender\Entity;
use Bitrix\Sender\Internals\Model;

class MailingManager
{
	private const MAX_SCHEDULED_START_ATTEMPTS = 3;

	/* @var Exception $error */
	protected static $error = null;

	/**
	 * @return Exception
	 */
	public static function getErrors()
	{
		return static::$error;
	}

	/**
	 * @return string
	 * @deprecated
	 */
	public static function getAgentNamePeriod()
	{
		return Runtime\ReiteratedJob::getAgentName();
	}

	/**
	 * @param $mailingChainId
	 * @return string
	 * @deprecated
	 */
	public static function getAgentName($mailingChainId)
	{
		return Runtime\SenderJob::getAgentName($mailingChainId);
	}

	/**
	 * @param null $mailingId
	 * @param null $mailingChainId
	 * @throws \Bitrix\Main\ArgumentException
	 * @deprecated
	 */
	public static function actualizeAgent($mailingId = null, $mailingChainId = null)
	{
		(new Runtime\SenderJob())
			->withCampaignId($mailingId)
			->withLetterId($mailingChainId)
			->actualize();

		(new Runtime\ReiteratedJob())->actualize();
	}

	protected static function checkOnBeforeChainSend($letterId)
	{
		$event = new Main\Event('sender', 'onBeforeChainSend', ['LETTER_ID' => $letterId]);
		$event->send();
		foreach ($event->getResults() as $eventResult)
		{
			if (
				$eventResult->getType() === Main\EventResult::ERROR
				|| $eventResult->getParameters()
				&& isset($eventResult->getParameters()['ALLOW_SEND'])
				&& $eventResult->getParameters()['ALLOW_SEND'] === false
			)
			{
				return false;
			}
		}

		return true;
	}
	/**
	 * Send letter from the per-letter agent or the sender cron loop.
	 *
	 * @param integer $letterId Letter ID.
	 * @param int|null $scheduledAt Timestamp carried by a scheduled agent.
	 * @param int $rejectedStarts Number of rejected transitions for that schedule.
	 *
	 * @return string
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function chainSend($letterId, ?int $scheduledAt = null, int $rejectedStarts = 0)
	{
		static::$error = null;

		$letter = Model\LetterTable::getRowById($letterId);
		if (
			$scheduledAt !== null
			&& (
				($letter['AUTO_SEND_TIME'] ?? null)?->getTimestamp() !== $scheduledAt
				|| (
					$letter['STATUS'] === Model\LetterTable::STATUS_SEND
					&& Runtime\SenderJob::hasSendingAgent((int)$letterId)
				)
			)
		)
		{
			return '';
		}
		if($letter && $letter['STATUS'] === Model\LetterTable::STATUS_PLAN)
		{
			$sendTime = $letter['AUTO_SEND_TIME'];
			if ($sendTime !== null && $sendTime->getTimestamp() > time())
			{
				return '';
			}

			if ($scheduledAt !== null && $rejectedStarts >= self::MAX_SCHEDULED_START_ATTEMPTS)
			{
				return static::finishFailedScheduledStart((int)$letterId, $sendTime)
					? ''
					: Runtime\SenderJob::getScheduledAgentName((int)$letterId, $scheduledAt, $rejectedStarts)
				;
			}

			$fields = ['STATUS' => Model\LetterTable::STATUS_SEND];
			if (PostingTable::isNotStarted((int)$letter['POSTING_ID']))
			{
				$fields['WAITING_RECIPIENT'] = 'Y';
			}
			$updateResult = Model\LetterTable::update($letterId, $fields);
			if (!$updateResult->isSuccess())
			{
				$errorCodes = array_map(
					static fn(Main\Error $error): string => (string)$error->getCode(),
					$updateResult->getErrors(),
				);
				if ($scheduledAt === null && !Runtime\Env::isSenderJobCron())
				{
					// A queued legacy callback can outlive its agent when the plan is replaced.
					if (Runtime\SenderJob::hasScheduledAgent((int)$letterId))
					{
						return '';
					}
					if (Runtime\SenderJob::getRunningAgent((int)$letterId) !== null)
					{
						$scheduledAt = $sendTime?->getTimestamp();
					}
				}

				if ($scheduledAt !== null && ++$rejectedStarts < self::MAX_SCHEDULED_START_ATTEMPTS)
				{
					return Runtime\SenderJob::getScheduledAgentName((int)$letterId, $scheduledAt, $rejectedStarts);
				}
				if (!static::finishFailedScheduledStart((int)$letterId, $sendTime, $errorCodes) && $scheduledAt !== null)
				{
					return Runtime\SenderJob::getScheduledAgentName((int)$letterId, $scheduledAt, $rejectedStarts);
				}
				return '';
			}

			$letter = Model\LetterTable::getRowById($letterId);
		}
		if(!$letter || !in_array($letter['STATUS'], [
			Model\LetterTable::STATUS_SEND
			]))
		{
			return "";
		}

		if(!static::checkOnBeforeChainSend($letterId))
		{
			return Runtime\SenderJob::getAgentName($letterId);
		}

		$postingSendStatus = '';
		if(!empty($letter['POSTING_ID']))
		{
			try
			{
				$postingSendStatus = PostingManager::send(
					$letter['POSTING_ID'],
					Runtime\Env::getJobExecutionTimeout(),
					Runtime\Env::getJobExecutionItemLimit()
				);
			}
			catch (\Throwable $e)
			{
				static::$error = $e;

				$postingSendStatus = PostingManager::SEND_RESULT_ERROR;
			}
		}

		if(
			in_array($postingSendStatus, [PostingManager::SEND_RESULT_CONTINUE, PostingManager::SEND_RESULT_ERROR], true)
		)
		{
			return Runtime\SenderJob::getAgentName($letterId);
		}


		if ($postingSendStatus === PostingManager::SEND_RESULT_WAIT)
		{
			Model\LetterTable::update($letterId, array('STATUS' => Model\LetterTable::STATUS_WAIT));
			return "";
		}

		if ($postingSendStatus === PostingManager::SEND_RESULT_BLOCKED)
		{
			Model\LetterTable::update(
				$letterId,
				[
					'STATUS' => Model\LetterTable::STATUS_READY,
					'ERROR_MESSAGE' => (string)PostingManager::getSendErrorMessage(),
				]
			);

			return '';
		}


		if (
			$postingSendStatus === PostingManager::SEND_RESULT_WAITING_RECIPIENT
			|| \Bitrix\Sender\PostingRecipientTable::hasUnprocessed($letter['POSTING_ID'])
		)
		{
			return Runtime\SenderJob::getAgentName($letterId);
		}

		if ($letter['REITERATE'] !== 'Y')
		{
			Model\LetterTable::update($letterId, array('STATUS' => Model\LetterTable::STATUS_END));
			return "";
		}

		if($letter['IS_TRIGGER'] == 'Y')
		{
			$postingDb = PostingTable::getList(array(
				'select' => array('ID', 'DATE_CREATE'),
				'filter' => array(
					'STATUS' => PostingTable::STATUS_NEW,
					'MAILING_CHAIN_ID' => $letter['ID']
				),
				'order' => array('DATE_CREATE' => 'ASC'),
				'limit' => 1
			));
			if($posting = $postingDb->fetch())
			{
				$dateCreate = $posting['DATE_CREATE'];
				/** @var Type\DateTime $dateCreate|null */
				$updateFields = [
					'STATUS' => Model\LetterTable::STATUS_SEND,
					'AUTO_SEND_TIME' => $dateCreate ? $dateCreate->add($letter['TIME_SHIFT'].' minutes') : null,
					'POSTING_ID' => $posting['ID']
				];
				Model\LetterTable::update($letterId, $updateFields);
			}
			else
			{
				$letterInstance = new Entity\Letter();
				$letterInstance->loadByArray($letter);
				$letterInstance->wait();
			}
		}
		else
		{
			$finished = MailingChainTable::updateReiteratedSchedule(
				(int)$letterId,
				[MailingChainTable::STATUS_SEND],
				static function (array $current) use ($letter) {
					if ((int)$current['POSTING_ID'] !== (int)$letter['POSTING_ID'])
					{
						return null;
					}

					$letterInstance = new Entity\Letter();
					$letterInstance->loadByArray($current + $letter);

					if ($letterInstance->wait() && !$letterInstance->hasErrors())
					{
						return true;
					}

					return static::wasStoppedByChannel((int)$letter['ID'], $letterInstance->getErrorCollection());
				},
			);
			if ($finished !== true)
			{
				return $finished === false ? Runtime\SenderJob::getAgentName($letterId) : '';
			}
		}

		$eventData = array(
			'MAILING_CHAIN' => $letter
		);
		$event = new \Bitrix\Main\Event('sender', 'OnAfterMailingChainSend', array($eventData));
		$event->send();

		return "";
	}

	private static function finishFailedScheduledStart(
		int $letterId,
		?Type\DateTime $sendTime,
		array $errorCodes = [],
	): bool
	{
		$log = Main\Application::getInstance()->getExceptionHandler();
		$failure = new Main\SystemException(sprintf(
			'Scheduled letter %d automatic start ended (%s)',
			$letterId,
			$errorCodes ? implode(', ', $errorCodes) : 'start attempts exhausted',
		));
		try
		{
			Model\LetterTable::resetRejectedPlan($letterId, $sendTime);

			return true;
		}
		catch (Main\DB\SqlQueryException $exception)
		{
			$log->writeToLog($exception);

			return false;
		}
		finally
		{
			$log->writeToLog($failure);
		}
	}

	/**
	 *
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function checkSend()
	{
		if(\COption::GetOptionString("sender", "auto_method") !== 'cron')
			return;

		$mailingChainDb = MailingChainTable::getList(array(
			'select' => array('ID'),
			'filter' => array(
				'=STATUS' => array(
					MailingChainTable::STATUS_SEND,
					MailingChainTable::STATUS_PLAN,
					),
				'=MAILING.ACTIVE' => 'Y',
				'<=AUTO_SEND_TIME' => new Type\DateTime(),
			)
		));

		while ($mailingChain = $mailingChainDb->fetch())
		{
			$event = new Event('sender', 'onBeforeMailingChainSend', [
				'chain' => $mailingChain,
			]);
			$event->send();
			foreach ($event->getResults() as $eventResult)
			{
				if ($eventResult->getType() === EventResult::ERROR)
				{
					continue 2;
				}
			}

			static::chainSend($mailingChain['ID']);
		}
	}

	/**
	 * Check period letters.
	 *
	 * @param bool $isAgentExec Is agent exec.
	 * @return string
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public static function checkPeriod($isAgentExec = true)
	{
		$isAgentExecInSetting = !Runtime\Env::isReiteratedJobCron();
		if(($isAgentExec && !$isAgentExecInSetting) || (!$isAgentExec && $isAgentExecInSetting))
		{
				return "";
		}

		$dateTodayPhp = new \DateTime();
		$datetimeToday = Type\DateTime::createFromPhp(clone $dateTodayPhp);
		$dateToday = clone $dateTodayPhp;
		$dateToday = Type\Date::createFromPhp($dateToday->setTime(0,0,0));
		$dateTomorrow = clone $dateTodayPhp;
		$dateTomorrow = Type\Date::createFromPhp($dateTomorrow->setTime(0,0,0))->add('1 DAY');
		$arDateFilter = array($dateToday, $dateTomorrow);

		$chainDb = MailingChainTable::getList(array(
			'select' => array(
				'ID', 'LAST_EXECUTED', 'POSTING_ID', 'AUTO_SEND_TIME',
				'MONTHS_OF_YEAR', 'DAYS_OF_MONTH', 'DAYS_OF_WEEK', 'TIMES_OF_DAY',
				'CREATED_BY', 'MESSAGE_CODE',
			),
			'filter' => array(
				'=REITERATE' => 'Y',
				'=MAILING.ACTIVE' => 'Y',
				'=IS_TRIGGER' => 'N',
				'=STATUS' => MailingChainTable::STATUS_WAIT,
				//'!><LAST_EXECUTED' => $arDateFilter,
			)
		));
		$mailingChains = $chainDb->fetchAll();
		$isBoxPortal = Integration\Bitrix24\Service::isPortal() && !Integration\Bitrix24\Service::isCloud();
		$authorClocks = ScheduleClock::createForUsers(array_column($mailingChains, 'CREATED_BY'));
		foreach ($mailingChains as $arMailingChain)
		{
			$authorClock = $authorClocks[(int)$arMailingChain['CREATED_BY']];

			$userDayStart = static::getUserDayStart($dateTodayPhp, $authorClock);
			$lastExecuted = $arMailingChain['LAST_EXECUTED'];
			/* @var \Bitrix\Main\Type\DateTime $lastExecuted*/
			if($lastExecuted && $lastExecuted->getTimestamp() >= $userDayStart)
			{
				continue;
			}

			$event = new Event('sender', 'onBeforeMailingPeriodChainSend', [
				'chain' => $arMailingChain,
			]);
			$event->send();
			foreach ($event->getResults() as $eventResult)
			{
				if ($eventResult->getType() === EventResult::ERROR)
				{
					continue 2;
				}
			}

			$timeOfExecute = static::getDateExecute(
				$dateTodayPhp,
				$arMailingChain["DAYS_OF_MONTH"],
				$arMailingChain["DAYS_OF_WEEK"],
				$arMailingChain["TIMES_OF_DAY"],
				$arMailingChain["MONTHS_OF_YEAR"],
				$authorClock
			);

			$waitForSlot = $isBoxPortal && $arMailingChain['MESSAGE_CODE'] === Message\Adapter::CODE_MAIL;
			if (
				!$timeOfExecute
				|| ($waitForSlot && $timeOfExecute > $dateTodayPhp)
				|| static::isPlannedLater($arMailingChain['AUTO_SEND_TIME'], $timeOfExecute, $datetimeToday)
			)
			{
				continue;
			}

			$letterId = (int)$arMailingChain['ID'];
			$nextDayStart = static::getUserDayStart((clone $dateTodayPhp)->modify('+1 day'), $authorClock);
			$result = MailingChainTable::updateWaitingSchedule(
				$letterId,
				static fn() => static::startPeriodicPosting(
					$letterId, $datetimeToday, $timeOfExecute, $userDayStart, $nextDayStart,
				),
				$arMailingChain,
			);
			if ($result === false)
			{
				return '';
			}
		}

		(new Runtime\ReiteratedJob())->actualize();
		return '';
	}

	private static function startPeriodicPosting(
		int $letterId,
		Type\DateTime $datetimeToday,
		\DateTime $timeOfExecute,
		int $userDayStart,
		int $nextDayStart
	): bool
	{
		$arUpdateMailChain = array('LAST_EXECUTED' => $datetimeToday);

		$postingDb = PostingTable::getList(array(
			'select' => array('ID', 'STATUS'),
			'filter' => array(
				'=MAILING_CHAIN_ID' => $letterId,
				'><DATE_CREATE' => [
					Type\DateTime::createFromTimestamp($userDayStart),
					Type\DateTime::createFromTimestamp($nextDayStart),
				],
			)
		));
		$arPosting = $postingDb->fetch();
		$isPostingNew = true;
		if(!$arPosting)
		{
			$postingId = MailingChainTable::initPosting($letterId);
		}
		else
		{
			$postingId = $arPosting['ID'];
			$arUpdateMailChain['POSTING_ID'] = $postingId;
			$isPostingNew = $arPosting['STATUS'] === PostingTable::STATUS_NEW;
		}

		if (!$postingId)
		{
			return false;
		}

		$arUpdateMailChain['STATUS'] = MailingChainTable::STATUS_SEND;
		$arUpdateMailChain['AUTO_SEND_TIME'] = Type\DateTime::createFromPhp($timeOfExecute);
		if ($isPostingNew)
		{
			$arUpdateMailChain['WAITING_RECIPIENT'] = 'Y';
		}

		$result = Model\LetterTable::update($letterId, $arUpdateMailChain);
		if ($result->isSuccess())
		{
			return true;
		}

		return static::wasStoppedByChannel($letterId, $result->getErrorCollection());
	}

	private static function wasStoppedByChannel(int $letterId, Main\ErrorCollection $errors): bool
	{
		if (!$errors->getErrorByCode('FEATURE_NOT_AVAILABLE'))
		{
			return false;
		}

		// The channel check may have stopped this letter while rejecting its transition to a working state.
		$row = Model\LetterTable::getRow(['select' => ['STATUS'], 'filter' => ['=ID' => $letterId]]);

		return ($row['STATUS'] ?? null) === Model\LetterTable::STATUS_CANCEL;
	}

	/**
	 * A letter saved after today's schedule slot is planned for the next slot
	 * and must not start in today's slot that has already passed.
	 *
	 * @param Type\DateTime|null $plannedTime
	 * @param \DateTime $timeOfExecute
	 * @param Type\DateTime $now
	 * @return bool
	 */
	protected static function isPlannedLater(
		?Type\DateTime $plannedTime,
		\DateTime $timeOfExecute,
		Type\DateTime $now
	): bool
	{
		if (!$plannedTime)
		{
			return false;
		}

		$plannedTimestamp = $plannedTime->getTimestamp();

		return $plannedTimestamp > $now->getTimestamp()
			&& $plannedTimestamp > $timeOfExecute->getTimestamp();
	}

	/**
	 * @param \DateTime $date
	 * @param string|null $daysOfMonth
	 * @param string|null $dayOfWeek
	 * @param string|null $timesOfDay
	 * @param string|null $monthsOfYear
	 * @param ScheduleClock|int $timeOffset Clock of the schedule author or its fixed offset from the server one.
	 * @return \DateTime|null
	 */
	protected static function getDateExecute(
		\DateTime $date,
		?string $daysOfMonth = '',
		?string $dayOfWeek = '',
		?string $timesOfDay = '',
		?string $monthsOfYear = '',
		ScheduleClock|int $timeOffset = 0
	)
	{
		$clock = static::getScheduleClock($timeOffset);
		$wallClock = $clock->getWallClock($date->getTimestamp());

		$timeOfExecute = null;

		$months = MethodSchedule::parseMonthsOfYear($monthsOfYear);
		$arDay = MethodSchedule::parseDaysOfMonth($daysOfMonth);
		$arWeek = MethodSchedule::parseDaysOfWeek($dayOfWeek);
		$arTime = MethodSchedule::parseTimesOfDay($timesOfDay);

		if(!$arTime)
			$arTime = array(0,0);

		$day = $wallClock->format('j');
		$week = $wallClock->format('N');
		$month = $wallClock->format('n');

		if( (!$arDay || in_array($day, $arDay)) && (!$arWeek || in_array($week, $arWeek)) && (!$months || in_array($month, $months)) )
		{
			$slot = $wallClock->setTime((int)$arTime[0], (int)$arTime[1]);
			$timeOfExecute = (clone $date)->setTimestamp($clock->getTimestamp($slot));
		}

		return $timeOfExecute;
	}

	/**
	 * Get server timestamp of the midnight of the schedule author day.
	 *
	 * @param \DateTime $date Server time.
	 * @param ScheduleClock|int $timeOffset Clock of the author or its fixed offset from the server one.
	 * @return int
	 */
	protected static function getUserDayStart(\DateTime $date, ScheduleClock|int $timeOffset): int
	{
		$clock = static::getScheduleClock($timeOffset);

		return $clock->getTimestamp($clock->getWallClock($date->getTimestamp())->setTime(0, 0));
	}

	private static function getScheduleClock(ScheduleClock|int $timeOffset): ScheduleClock
	{
		return $timeOffset instanceof ScheduleClock ? $timeOffset : ScheduleClock::createByOffset($timeOffset);
	}
}
