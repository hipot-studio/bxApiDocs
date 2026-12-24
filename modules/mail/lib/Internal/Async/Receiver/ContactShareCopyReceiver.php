<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Async\Receiver;

use Bitrix\Mail\Integration\HumanResources\NodeAccessCodeResolver;
use Bitrix\Mail\Integration\HumanResources\NodeMemberService;
use Bitrix\Mail\Internal\Async\Message\ContactShareCopyMessage;
use Bitrix\Mail\Internal\Service\AddressBook\ContactShareCopyService;
use Bitrix\Mail\Internal\Service\AddressBook\ContactShareCopySettings;
use Bitrix\Mail\Public\Service\AddressBook\ContactShareCopy;
use Bitrix\Main\Access\AccessCode;
use Bitrix\Main\Application;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Entity\ProcessingParam\DelayParam;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;

/**
 * Copies the owner's contacts to the users who got access to a shared mailbox. An access change is split into
 * a job per new user, departments counted by their current members; a job of a user copies one portion and
 * queues the next one. Unlike the access notifications it does not depend on the im module.
 *
 * The copy is paced per portal the way the recalculation is (ContactShareCopySettings): one job copies at a time
 * under a named lock, a step writes a few rows, and the next step of the portal waits the pause or the time
 * the rows take at the rate of the minute, longer after a long step. A job that finds the lock taken or comes
 * too early touches no book and is sent again later.
 */
class ContactShareCopyReceiver extends AbstractReceiver
{
	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof ContactShareCopyMessage)
		{
			throw new UnprocessableMessageException($message);
		}

		// Switching the flag off stops the copy; the next opening of the mailbox resumes it.
		if (!ContactShareCopy::isAvailable() || $message->mailboxId <= 0 || $message->ownerId <= 0)
		{
			return;
		}

		$settings = ContactShareCopySettings::read();
		if ((int)$message->userId > 0)
		{
			$this->copyPortion($message, $settings);

			return;
		}

		$this->splitByGrantedUsers($message, $settings);
	}

	private function copyPortion(ContactShareCopyMessage $message, ContactShareCopySettings $settings): void
	{
		$service = new ContactShareCopyService();
		$userId = (int)$message->userId;
		// The user may have opened the mailbox and got the copy before the job came.
		if ((int)$message->afterContactId <= 0 && $service->isCopied($userId, $message->mailboxId))
		{
			return;
		}

		$connection = Application::getConnection();
		if (!$connection->lock(ContactShareCopySettings::LOCK_NAME, 0))
		{
			$this->postpone($message);

			return;
		}

		try
		{
			if (ContactShareCopySettings::readNextAt() > time())
			{
				$this->postpone($message);

				return;
			}

			$startedAt = microtime(true);
			$portion = $service->copyPortion(
				$message->mailboxId,
				$message->ownerId,
				$userId,
				(int)$message->afterContactId,
				$settings->stepContacts(),
			);

			$wait = $settings->waitFor($portion['rows'], microtime(true) - $startedAt);
			ContactShareCopySettings::writeNextAt(time() + $wait);

			if ($portion['next'] !== null)
			{
				(new ContactShareCopyMessage(
					mailboxId: $message->mailboxId,
					ownerId: $message->ownerId,
					userId: $userId,
					afterContactId: $portion['next'],
				))->send(ContactShareCopy::QUEUE_ID, [self::delayParam($wait)]);
			}
		}
		finally
		{
			$connection->unlock(ContactShareCopySettings::LOCK_NAME);
		}
	}

	/**
	 * Sends the job again instead of failing it: a recoverable failure would spend the ttl of the message.
	 * It waits for the portal and a random share as much again, so the waiting jobs spread.
	 */
	private function postpone(ContactShareCopyMessage $message): void
	{
		$wait = max(1, ContactShareCopySettings::readNextAt() - time());
		$message->send(ContactShareCopy::QUEUE_ID, [self::delayParam($wait + random_int(0, $wait))]);
	}

	private static function delayParam(int $seconds): DelayParam
	{
		return DelayParam::delayFor(new \DateInterval('PT' . max(0, $seconds) . 'S'));
	}

	/**
	 * The job of the k-th user waits k times the time of writing one copy, so an access change does not queue
	 * a wave of jobs at once.
	 */
	private function splitByGrantedUsers(ContactShareCopyMessage $message, ContactShareCopySettings $settings): void
	{
		$grantedUserIds = array_diff(
			self::resolveAccessCodesToUserIds((array)$message->currentAccessCodes),
			self::resolveAccessCodesToUserIds((array)$message->previousAccessCodes),
		);

		$service = new ContactShareCopyService();
		$step = null;
		$position = 0;
		foreach ($grantedUserIds as $userId)
		{
			if ($userId === $message->ownerId)
			{
				continue;
			}

			// A copied contact also gets its link with the mailbox: two rows a contact.
			$step ??= $settings->waitFor(
				2 * min($service->countLinkedContacts($message->mailboxId, $message->ownerId), $settings->chunkRows),
			);
			$delay = $position * $step;
			(new ContactShareCopyMessage(
				mailboxId: $message->mailboxId,
				ownerId: $message->ownerId,
				userId: $userId,
			))->send(ContactShareCopy::QUEUE_ID, $delay > 0 ? [self::delayParam($delay)] : []);
			$service->markQueued($userId, $message->mailboxId);
			$position++;
		}
	}

	/**
	 * @param string[] $accessCodes
	 * @return int[]
	 */
	private static function resolveAccessCodesToUserIds(array $accessCodes): array
	{
		$userIds = [];
		$departmentCodes = [];
		$departmentWithSubCodes = [];

		foreach ($accessCodes as $code)
		{
			$code = (string)$code;
			if (preg_match('/' . AccessCode::AC_USER . '/', $code, $matches))
			{
				$userIds[] = (int)$matches[2];
			}
			elseif (preg_match('/' . AccessCode::AC_ALL_DEPARTMENT . '/', $code))
			{
				$departmentWithSubCodes[] = $code;
			}
			elseif (preg_match('/' . AccessCode::AC_DEPARTMENT . '/', $code))
			{
				$departmentCodes[] = $code;
			}
		}

		if ($departmentCodes)
		{
			$nodeIds = NodeAccessCodeResolver::resolveNodeIds($departmentCodes);
			if ($nodeIds)
			{
				array_push($userIds, ...NodeMemberService::getMemberIdsByDepartmentIds($nodeIds));
			}
		}

		if ($departmentWithSubCodes)
		{
			$nodeIds = NodeAccessCodeResolver::resolveNodeIds($departmentWithSubCodes);
			if ($nodeIds)
			{
				array_push($userIds, ...NodeMemberService::getMembersWithSubDepartments($nodeIds));
			}
		}

		$userIds = array_filter(array_map('intval', $userIds), static fn(int $id): bool => $id > 0);

		return array_values(array_unique($userIds));
	}
}
