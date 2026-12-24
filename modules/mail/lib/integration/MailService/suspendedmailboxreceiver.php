<?php

declare(strict_types=1);

namespace Bitrix\Mail\Integration\MailService;

use Bitrix\Mail\Helper\Enum\MailboxStatus;
use Bitrix\Mail\Helper\Mailbox\MailboxGridButtonCounterRefreshService;
use Bitrix\Mail\Helper\Mailbox\ProblemMailboxStateService;
use Bitrix\Mail\Internal\Service\SourceGeneration\ActiveMailboxService;
use Bitrix\Mail\Internals\MailboxSourceGenerationTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\MailServicesTable;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Takes the news of the mail service that Mailhost has suspended a mailbox and taken its app passwords
 * back without issuing new ones.
 *
 * The synchronization would find it out by itself, but only after three failed passes spread over
 * hours; the mailbox is shown as not working right away instead. Only a mailbox Mailhost serves is
 * marked - by a generation of a switch, or standing on the hosting service itself without one, the way
 * a mailbox connected by a kit does: the news of a mailbox served by another source says nothing about it.
 */
final class SuspendedMailboxReceiver
{
	public const ERROR_MAILBOX_NOT_FOUND = 'MAIL_SUSPENDED_MAILBOX_NOT_FOUND';

	private const MAILHOST_SERVICE_NAME = 'mailhost';

	public function __construct(
		private readonly ProblemMailboxStateService $problemState = new ProblemMailboxStateService(),
		private readonly MailboxGridButtonCounterRefreshService $gridRefresh = new MailboxGridButtonCounterRefreshService(),
	)
	{
	}

	/**
	 * @return Result Data: ['marked' => bool]
	 */
	public function accept(int $mailboxId): Result
	{
		$result = (new Result())->setData(['marked' => false]);

		$mailbox = $mailboxId > 0
			? MailboxTable::getList([
				'select' => ['ID', 'LID', 'ACTIVE', 'USER_ID', 'SERVICE_ID', 'ACTIVE_GENERATION_ID'],
				'filter' => ['=ID' => $mailboxId],
				'limit' => 1,
			])->fetch()
			: false
		;
		if (!$mailbox || (string)$mailbox['ACTIVE'] !== MailboxStatus::Active->value)
		{
			return $result->addError(new Error(
				'The mailbox is not found among the active ones',
				self::ERROR_MAILBOX_NOT_FOUND,
			));
		}

		if (!$this->isServedByMailhost($mailbox))
		{
			return $result;
		}

		$transition = $this->problemState->markConnectionUnavailable($mailboxId);

		$ownerId = (int)$mailbox['USER_ID'];
		if ($transition['stateChanged'] && $ownerId > 0)
		{
			$this->gridRefresh->sendToUsers([$ownerId]);
		}

		return $result->setData(['marked' => true]);
	}

	private function isServedByMailhost(array $mailbox): bool
	{
		$generationId = (int)$mailbox['ACTIVE_GENERATION_ID'];
		if ($generationId <= 0)
		{
			return $this->standsOnTheHostingService((int)$mailbox['SERVICE_ID']);
		}

		$generation = MailboxSourceGenerationTable::getList([
			'select' => ['ID', 'STATUS'],
			'filter' => ['=ID' => $generationId, '=MAILBOX_ID' => (int)$mailbox['ID']],
			'limit' => 1,
		])->fetch();
		if (!$generation || (string)$generation['STATUS'] !== MailboxSourceGenerationTable::STATUS_ACTIVE)
		{
			return false;
		}

		$service = ActiveMailboxService::resolve($mailbox);

		return (string)($service['NAME'] ?? '') === self::MAILHOST_SERVICE_NAME;
	}

	private function standsOnTheHostingService(int $serviceId): bool
	{
		$service = $serviceId > 0 ? MailServicesTable::getById($serviceId)->fetch() : false;

		return $service
			&& (string)$service['NAME'] === self::MAILHOST_SERVICE_NAME
			&& MailServicesTable::hasExternalCredentials($service)
		;
	}
}
