<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2018 Bitrix
 */

namespace Bitrix\Sender\Runtime;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sender\Internals\Model\LetterTable;
use Bitrix\Sender\MailingManager;
use Bitrix\Sender\Message;

/**
 * Class RecipientBuilderJob
 * @package Bitrix\Sender\Runtime
 */
class RecipientBuilderJob extends Job
{
	/**
	 * Add agent to build
	 *
	 * @param int $groupStateId
	 *
	 * @return void
	 */
	public static function addEventAgent(int $postingId)
	{
		(new SegmentDataBuilderJob())->addAgent(
			static::getAgentName((int)$postingId),
			60,
			(new DateTime())->add('+60 seconds')
		);
	}

	/**
	 * Remove agent from DB
	 *
	 * @param int $groupStateId
	 *
	 * @return void
	 */
	public static function removeAgentFromDB(int $postingId)
	{
		(new SegmentDataBuilderJob())->removeAgent(
			static::getAgentName((int)$postingId)
		);
	}

	/**
	 * get recipient builder agent name
	 *
	 * @param int $groupStateId
	 *
	 * @return string
	 */
	public static function getAgentName(int $postingId)
	{
		return "\Bitrix\Sender\Runtime\RecipientBuilderJob::runAgent({$postingId});";
	}

	public static function runAgent(int $postingId)
	{
		$builder = new \Bitrix\Sender\Posting\Builder($postingId);

		if (!$builder->isResult())
		{
			return self::getAgentName($postingId);
		}

		if (Env::isSenderJobCron() || Env::getJobExecutionTimeout() <= 0)
		{
			return '';
		}

		$letter = LetterTable::query()->setSelect(['ID'])
			->where('POSTING_ID', $postingId)
			->where('MESSAGE_CODE', Message\iBase::CODE_SMS)
			->where('STATUS', LetterTable::STATUS_SEND)
			->where('WAITING_RECIPIENT', 'N')
			->where('IS_TRIGGER', 'N')->where('REITERATE', 'N')
			->where('CAMPAIGN.ACTIVE', 'Y')
			->where('AUTO_SEND_TIME', '<=', new DateTime())
			->setLimit(1)
			->fetch()
		;
		$letterId = (int)($letter['ID'] ?? 0);
		if ($letterId > 0)
		{
			MailingManager::chainSend($letterId);
		}

		return '';
	}
}
