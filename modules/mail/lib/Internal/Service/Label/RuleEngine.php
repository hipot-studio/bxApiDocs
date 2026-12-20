<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

use Bitrix\Mail\Helper\Label\LabelsFeature;
use Bitrix\Mail\Internal\Async\Message\ApplyLabelRulesMessage;
use Bitrix\Main\Application;
use Bitrix\Main\Event;

/**
 * Hands fresh incoming mail to the queue with the generation of the rules visible at arrival: the job
 * applies the rules written up to it, a rule committed later carries a higher generation.
 */
final class RuleEngine
{
	public static function onMailMessageNew(Event $event): void
	{
		try
		{
			self::enqueue($event);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	private static function enqueue(Event $event): void
	{
		if (!LabelsFeature::isEnabled())
		{
			return;
		}

		$message = $event->getParameter('message');
		if (!is_array($message) || !self::isIncoming($message))
		{
			return;
		}

		// Each delivery source owns its freshness boundary. Historical synchronization and re-reads must
		// report false; a source-confirmed new arrival reports true without trusting the sender's Date header.
		if (empty($event->getParameter('isFreshArrival')))
		{
			return;
		}

		$mailboxId = (int)($message['MAILBOX_ID'] ?? 0);
		$messageId = (int)($message['ID'] ?? 0);
		if ($mailboxId <= 0 || $messageId <= 0)
		{
			return;
		}

		// The generation is the arrival boundary. Before publishing, use the same bounded owner/access
		// lookup as the worker so rules of unrelated users do not create useless queue jobs.
		$counter = (new RuleGenerationCounter())->read();
		if (
			$counter['ruleCount'] <= 0
			|| !(new RuleApplier())->hasApplicableRules($mailboxId, $counter['generation'])
		)
		{
			return;
		}

		(new ApplyLabelRulesMessage(
			mailboxId: $mailboxId,
			messageId: $messageId,
			ruleGeneration: $counter['generation'],
		))->send('mail_label_rules');
	}

	/**
	 * @param array<string, mixed> $message
	 */
	private static function isIncoming(array $message): bool
	{
		return empty($message['IS_OUTCOME'])
			&& empty($message['IS_DRAFT'])
			&& empty($message['IS_SPAM'])
			&& empty($message['IS_TRASH'])
		;
	}
}
