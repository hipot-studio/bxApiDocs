<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\SourceGeneration;

use Bitrix\Mail\Helper\Mailbox\ProblemMailboxStateService;
use Bitrix\Mail\Internal\Service\Mailbox\SettingsWriteCoordinator;
use Bitrix\Mail\Internals\MailboxSourceGenerationTable;
use Bitrix\Mail\Internals\Service\Mailbox\EmailNormalizer;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\MailServicesTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Puts the secrets of a repeated kit into the Mailhost generation that already serves the mailbox.
 *
 * Mailhost takes the app passwords of a mailbox back when its owner changes the password, and the mail
 * service issues a new one and hands the kit over again. The switch is long over by then, so the kit
 * changes nothing but the secrets: the generation keeps its source, its options and its stage, the
 * mailbox keeps its pointer, its service and the lock of its connection fields. The password is written
 * into the generation, its projection in the mailbox and the sender of the mailbox in one transaction,
 * and the problem status the revoked password brought is taken away after it.
 *
 * The new secrets are written only for the owner Mailhost named when it issued them: the identifier of
 * the user of the portal has to match the owner of the mailbox exactly. An owner not named, named as
 * nobody or named as somebody else leaves the mailbox as it was and refuses the kit for good, so that the
 * mail service asks the unclaimed password back. A kit no generation serving the mailbox can take is
 * refused for good the same way: its password is live at Mailhost and nobody else will ask it back.
 *
 * The caller holds the lock of the operation {@see OperationLock}.
 */
final class SwitchedSecretRotation
{
	public const ERROR_NOT_ROTATED = 'MAIL_SWITCHED_SECRET_NOT_ROTATED';
	public const ERROR_OWNER_UNCONFIRMED = 'MAIL_SWITCHED_SECRET_OWNER_UNCONFIRMED';
	public const ERROR_NOT_APPLICABLE = 'MAIL_SWITCHED_SECRET_NOT_APPLICABLE';

	private const MAILHOST_SERVICE_NAME = 'mailhost';

	public function __construct(
		private readonly Switcher $switcher = new Switcher(),
		private readonly SmtpSnapshotSwitcher $smtpSwitcher = new SmtpSnapshotSwitcher(),
		private readonly ProblemMailboxStateService $problemState = new ProblemMailboxStateService(),
		private readonly EmailNormalizer $emailNormalizer = new EmailNormalizer(),
	)
	{
	}

	/**
	 * @return Result Data: ['rotated' => bool]. A kit that brings the secrets already stored is a success
	 *     without a write; one with new secrets not for a serving Mailhost generation is refused for good.
	 */
	public function rotate(
		int $mailboxId,
		string $operationId,
		ConnectionSnapshot $snapshot,
		string $migratorService,
		?IssuedOwner $issuedOwner = null,
	): Result
	{
		$result = (new Result())->setData(['rotated' => false]);
		$issuedOwner ??= IssuedOwner::notStated();
		$accepted = $snapshot->toStorageFields();

		$generation = MailboxSourceGenerationTable::getList([
			'select' => ['ID', 'MAILBOX_ID', 'OPERATION_ID', 'STATUS', 'OPTIONS', ...ConnectionSnapshot::STORAGE_FIELDS],
			'filter' => ['=MAILBOX_ID' => $mailboxId, '=OPERATION_ID' => $operationId],
			'limit' => 1,
		])->fetch() ?: null;
		$mailbox = MailboxTable::getList([
			'select' => ['ID', 'USER_ID', 'SERVICE_ID', 'ACTIVE_GENERATION_ID'],
			'filter' => ['=ID' => $mailboxId],
			'limit' => 1,
		])->fetch() ?: null;

		// The secrets already stored are the ones in use, so they are never refused: refused, they would be
		// asked back from under the working connection.
		if ($generation !== null && !self::secretsDiffer($generation, $accepted))
		{
			return $result;
		}

		$refusal = $this->findRefusal($mailbox, $generation, $snapshot, $migratorService);
		if ($refusal !== null)
		{
			return $this->refuseTheKit($result, $refusal, $mailboxId, $operationId, (int)($generation['ID'] ?? 0));
		}

		if (!$issuedOwner->confirms((int)$mailbox['USER_ID']))
		{
			return $this->refuseTheOwner($result, $mailboxId, $operationId, (int)$generation['ID'], $issuedOwner);
		}

		$preparedSmtp = null;
		if ((string)$generation['SMTP_PASSWORD'] !== (string)$accepted['SMTP_PASSWORD'])
		{
			$prepared = $this->smtpSwitcher->prepare($snapshot);
			if (!$prepared->isSuccess())
			{
				return $this->refuse(
					$result,
					$accepted,
					implode('; ', $prepared->getErrorMessages()),
				);
			}

			$preparedSmtp = (array)($prepared->getData()['smtp'] ?? []);
		}

		$lock = $this->switcher->lockMailbox($mailboxId);
		if ($lock === null)
		{
			return $this->refuse(
				$result,
				$accepted,
				sprintf('The mailbox %u is busy with a synchronization', $mailboxId),
			);
		}

		try
		{
			$written = $this->writeUnderLock(
				$mailboxId,
				$operationId,
				$snapshot,
				$migratorService,
				$preparedSmtp,
				$issuedOwner,
			);
		}
		finally
		{
			$this->switcher->unlockMailbox($mailboxId, $lock);
		}

		if (($written->getData()['ownerUnconfirmed'] ?? false) === true)
		{
			return $this->refuseTheOwner($result, $mailboxId, $operationId, (int)$generation['ID'], $issuedOwner);
		}

		$lockedRefusal = $written->getData()['refusal'] ?? null;
		if (is_string($lockedRefusal))
		{
			return $this->refuseTheKit($result, $lockedRefusal, $mailboxId, $operationId, (int)$generation['ID']);
		}

		if (!$written->isSuccess())
		{
			return $this->refuse($result, $accepted, implode('; ', $written->getErrorMessages()));
		}

		if (!($written->getData()['rotated'] ?? false))
		{
			return $result;
		}

		$smtpChange = $written->getData()['smtpChange'] ?? null;
		if (is_array($smtpChange))
		{
			(new SettingsWriteCoordinator())->afterCommit([
				fn () => $this->smtpSwitcher->afterCommit($smtpChange, $mailboxId),
			]);
		}

		$this->resumeSynchronization($mailboxId);

		MigrationMetrics::journalOperation(
			'switched secret rotated',
			$mailboxId,
			$operationId,
			(int)$generation['ID'],
			MigrationStage::Switched->value,
		);

		return $result->setData(['rotated' => true]);
	}

	/**
	 * The transaction itself: the state is read again under the locks, since the pass of a migration or
	 * a later kit may have moved it since the read above. The owner of the mailbox is weighed again here
	 * for the same reason.
	 *
	 * @return Result Data: ['rotated' => bool, 'smtpChange' => array|null, 'ownerUnconfirmed' => bool,
	 *     'refusal' => string|null]
	 */
	private function writeUnderLock(
		int $mailboxId,
		string $operationId,
		ConnectionSnapshot $snapshot,
		string $migratorService,
		?array $preparedSmtp,
		IssuedOwner $issuedOwner,
	): Result
	{
		$result = (new Result())->setData(['rotated' => false, 'smtpChange' => null]);
		$connection = Application::getConnection();
		$accepted = $snapshot->toStorageFields();
		$connection->startTransaction();

		try
		{
			$coordinator = new SettingsWriteCoordinator();
			$locked = $coordinator->lockWithinTransaction($mailboxId, true, $operationId);
			if (!$locked->isSuccess())
			{
				$this->rollback($connection);

				return $result;
			}

			$state = $locked->getData();
			$mailbox = $state['mailbox'];
			$generation = $this->findLockedGeneration($state, $operationId);
			if ($generation !== null && !self::secretsDiffer($generation, $accepted))
			{
				$this->rollback($connection);

				return $result;
			}

			$refusal = $this->findRefusal($mailbox, $generation, $snapshot, $migratorService);
			if ($refusal !== null)
			{
				$this->rollback($connection);

				return $result->setData(['rotated' => false, 'smtpChange' => null, 'refusal' => $refusal]);
			}

			if (!$issuedOwner->confirms((int)$mailbox['USER_ID']))
			{
				$this->rollback($connection);

				return $result->setData(['rotated' => false, 'smtpChange' => null, 'ownerUnconfirmed' => true]);
			}

			$generationId = (int)$generation['ID'];
			$updated = MailboxSourceGenerationTable::update($generationId, [
				'PASSWORD' => $accepted['PASSWORD'],
				'SMTP_PASSWORD' => $accepted['SMTP_PASSWORD'],
				'REVISION' => (int)$generation['REVISION'] + 1,
			]);
			if (!$updated->isSuccess())
			{
				$this->rollback($connection);

				return $result->addErrors($updated->getErrors());
			}

			// The password only: the rest of the projection already carries this very generation.
			$projected = MailboxTable::update($mailboxId, ['PASSWORD' => $accepted['PASSWORD']]);
			if (!$projected->isSuccess())
			{
				$this->rollback($connection);

				return $result->addErrors($projected->getErrors());
			}

			$smtpChange = null;
			if ($preparedSmtp !== null)
			{
				$email = $this->emailNormalizer->normalize($snapshot->email());
				if ($email === null)
				{
					$this->rollback($connection);

					return $result->addError(new Error('A valid target mailbox address is expected'));
				}

				$coordinator->lockSendersWithinTransaction($mailboxId, $mailbox);
				$applied = $this->smtpSwitcher->applyWithinTransaction($mailboxId, $email, $mailbox, $preparedSmtp);
				if (!$applied->isSuccess())
				{
					$this->rollback($connection);

					return $result->addErrors($applied->getErrors());
				}

				$smtpChange = $applied->getData()['cacheChange'] ?? null;
			}

			$connection->commitTransaction();

			return $result->setData(['rotated' => true, 'smtpChange' => $smtpChange]);
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			return $result->addError(new Error($exception->getMessage()));
		}
	}

	/**
	 * The revoked password has put the mailbox into the problem status and its synchronization into a
	 * growing pause; with the new one both are taken back, so the next pass of the agent reaches it.
	 */
	private function resumeSynchronization(int $mailboxId): void
	{
		try
		{
			$this->problemState->clearConnectionProblem($mailboxId);

			$mailbox = MailboxTable::getList([
				'select' => ['OPTIONS'],
				'filter' => ['=ID' => $mailboxId],
				'limit' => 1,
			])->fetch();
			if ($mailbox)
			{
				MailboxTable::update($mailboxId, [
					'OPTIONS' => array_replace((array)$mailbox['OPTIONS'], [
						'sync_errors' => 0,
						'next_sync' => time(),
					]),
				]);
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	private function findRefusal(
		?array $mailbox,
		?array $generation,
		ConnectionSnapshot $snapshot,
		string $migratorService,
	): ?string
	{
		if ($mailbox === null || $generation === null)
		{
			return 'the generation is not found';
		}

		if ((string)$generation['STATUS'] !== MailboxSourceGenerationTable::STATUS_ACTIVE)
		{
			return 'the generation is not active';
		}

		if ((int)$mailbox['ACTIVE_GENERATION_ID'] !== (int)$generation['ID'])
		{
			return 'the generation does not serve the mailbox';
		}

		if (!$this->isServedByMailhost($mailbox, $generation))
		{
			return 'the mailbox is not served by Mailhost';
		}

		if (!$snapshot->hasSameIdentityAs($generation, $migratorService))
		{
			return 'the kit names another connection';
		}

		return null;
	}

	private function isServedByMailhost(array $mailbox, array $generation): bool
	{
		if (ActiveMailboxService::getUnboundServiceName($mailbox, $generation) === self::MAILHOST_SERVICE_NAME)
		{
			return true;
		}

		$serviceId = (int)($mailbox['SERVICE_ID'] ?? 0);
		if ($serviceId <= 0)
		{
			return false;
		}

		$service = MailServicesTable::getList([
			'select' => ['NAME'],
			'filter' => ['=ID' => $serviceId],
			'limit' => 1,
		])->fetch();

		return $service && (string)$service['NAME'] === self::MAILHOST_SERVICE_NAME;
	}

	private static function secretsDiffer(array $generation, array $accepted): bool
	{
		return (string)$generation['PASSWORD'] !== (string)$accepted['PASSWORD']
			|| (string)($generation['SMTP_PASSWORD'] ?? '') !== (string)$accepted['SMTP_PASSWORD']
		;
	}

	private function findLockedGeneration(array $state, string $operationId): ?array
	{
		foreach ($state['generations'] as $generation)
		{
			if ((string)$generation['OPERATION_ID'] !== $operationId)
			{
				continue;
			}

			foreach (['OPTIONS', 'PASSWORD', 'SMTP_PASSWORD'] as $field)
			{
				$generation[$field] = SettingsWriteCoordinator::decodeStoredField(
					MailboxSourceGenerationTable::class,
					$field,
					$generation[$field],
				);
			}

			return $generation;
		}

		return null;
	}

	private function refuse(Result $result, array $accepted, string $reason): Result
	{
		return $result->addError(new Error(
			MigrationMetrics::withoutSecretsOf(
				$accepted,
				'The secrets of the switched generation were not rotated: ' . $reason,
			),
			self::ERROR_NOT_ROTATED,
		));
	}

	private function refuseTheKit(
		Result $result,
		string $refusal,
		int $mailboxId,
		string $operationId,
		int $generationId,
	): Result
	{
		$this->journalRefusal($refusal, $mailboxId, $operationId, $generationId);

		return $result->addError(new Error(
			'The secrets of the switched generation were not rotated: ' . $refusal,
			self::ERROR_NOT_APPLICABLE,
		));
	}

	/**
	 * Neither the identifier named by the issue nor the owner of the mailbox is written anywhere: which of
	 * the three states the issue named is enough to tell what happened.
	 */
	private function refuseTheOwner(
		Result $result,
		int $mailboxId,
		string $operationId,
		int $generationId,
		IssuedOwner $issuedOwner,
	): Result
	{
		$named = match (true)
		{
			!$issuedOwner->isStated() => 'the issue named no owner',
			$issuedOwner->portalUserId() === null => 'the issue named the mailbox bound to nobody',
			default => 'the issue named another owner',
		};
		$this->journalRefusal($named, $mailboxId, $operationId, $generationId);

		return $result->addError(new Error(
			'The secrets of the switched generation were not rotated: ' . $named,
			self::ERROR_OWNER_UNCONFIRMED,
		));
	}

	private function journalRefusal(string $reason, int $mailboxId, string $operationId, int $generationId): void
	{
		MigrationMetrics::journalOperation(
			'switched secret not rotated',
			$mailboxId,
			$operationId,
			$generationId,
			MigrationStage::Switched->value,
			$reason,
		);
	}

	private function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (\Throwable)
		{
		}
	}
}
