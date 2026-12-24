<?php

declare(strict_types=1);

namespace Bitrix\Mail\Integration\MailService;

use Bitrix\Mail\Helper\Dto\MailboxConnect\MailboxConnectDTO;
use Bitrix\Mail\Helper\Enum\MailboxStatus;
use Bitrix\Mail\Helper\Mailbox\MailboxConnector;
use Bitrix\Mail\Helper\Mailbox\MailboxSyncManager;
use Bitrix\Mail\Helper\Mailbox\ProblemMailboxStateService;
use Bitrix\Mail\Internal\Service\Mailbox\MailboxDeletionRequestService;
use Bitrix\Mail\Internal\Service\Mailbox\MailboxEmailOccupancy;
use Bitrix\Mail\Internal\Service\Mailbox\MailboxEmailOccupancyService;
use Bitrix\Mail\Internal\Service\Mailbox\SettingsWriteCoordinator;
use Bitrix\Mail\Internal\Service\SourceGeneration\ConnectionSnapshot;
use Bitrix\Mail\Internal\Service\SourceGeneration\GenerationScope;
use Bitrix\Mail\Internal\Service\SourceGeneration\ConnectionSnapshotValidator;
use Bitrix\Mail\Internal\Service\SourceGeneration\IssuedOwner;
use Bitrix\Mail\Internal\Service\SourceGeneration\SmtpSnapshotSwitcher;
use Bitrix\Mail\Internal\Service\SourceGeneration\Switcher;
use Bitrix\Mail\Internals\MailboxDirectoryTable;
use Bitrix\Mail\Internals\MailboxSourceGenerationTable;
use Bitrix\Mail\Internals\MailEntityOptionsTable;
use Bitrix\Mail\MailboxDirectory;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\MailServicesTable;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Mail\Internal\SenderTable;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

/**
 * Puts a mailbox of our mail hosting into the mail of the portal by the kit the hosting issued for it:
 * the mailbox looks the way a moved one does - on the hosting service, with the issued password and the
 * fields of the connection locked by that service.
 */
final class HostedMailboxReceiver
{
	public const ERROR_CONTRACT_INVALID = 'MAIL_HOSTED_MAILBOX_CONTRACT_INVALID';
	public const ERROR_OWNER_INACTIVE = 'MAIL_HOSTED_MAILBOX_OWNER_INACTIVE';
	public const ERROR_ADDRESS_OCCUPIED = 'MAIL_HOSTED_MAILBOX_ADDRESS_OCCUPIED';
	public const ERROR_CONNECT_FAILED = 'MAIL_HOSTED_MAILBOX_CONNECT_FAILED';
	public const ERROR_NOT_FOUND = 'MAIL_HOSTED_MAILBOX_NOT_FOUND';
	public const ERROR_OWNER_CHANGED = 'MAIL_HOSTED_MAILBOX_OWNER_CHANGED';
	public const ERROR_NOT_ELIGIBLE = 'MAIL_HOSTED_MAILBOX_NOT_ELIGIBLE';
	public const ERROR_SWITCH_FAILED = 'MAIL_HOSTED_MAILBOX_SWITCH_FAILED';
	public const ERROR_OWNER_UNCONFIRMED = 'MAIL_HOSTED_MAILBOX_OWNER_UNCONFIRMED';

	private const SERVICE_NAME = 'mailhost';

	private readonly \Closure $connectorFactory;

	public function __construct(
		private readonly ConnectionSnapshotValidator $snapshotValidator = new ConnectionSnapshotValidator(),
		private readonly MailboxEmailOccupancyService $occupancy = new MailboxEmailOccupancyService(),
		private readonly SmtpSnapshotSwitcher $smtpSwitcher = new SmtpSnapshotSwitcher(),
		?\Closure $connectorFactory = null,
		private readonly Switcher $switcher = new Switcher(),
		private readonly ProblemMailboxStateService $problemState = new ProblemMailboxStateService(),
	)
	{
		$this->connectorFactory = $connectorFactory ?? static fn(): MailboxConnector => new MailboxConnector();
	}

	/**
	 * @return Result data ['mailboxId' => int] on success
	 */
	public function connect(HostedMailbox $mailbox): Result
	{
		$ownerId = $mailbox->ownerId();
		$snapshot = $this->validSnapshot($mailbox);
		if ($ownerId <= 0 || $snapshot === null)
		{
			return $this->refuse('A valid hosted mailbox contract is expected', self::ERROR_CONTRACT_INVALID);
		}

		$owner = $this->fetchActiveOwner($ownerId);
		if ($owner === null)
		{
			return $this->refuse('The owner of the mailbox is not an active user', self::ERROR_OWNER_INACTIVE);
		}

		$occupancy = $this->occupancy->checkOccupancy($snapshot->email(), $ownerId);
		if ($occupancy !== MailboxEmailOccupancy::Free)
		{
			return $this->refuseOccupied($occupancy === MailboxEmailOccupancy::OccupiedByRequester);
		}

		$site = $this->fetchSite((string)($owner['LID'] ?? ''));
		$serviceId = $site === null
			? 0
			: MailServicesTable::findImapServiceId((string)$site['LID'], self::SERVICE_NAME);
		if ($serviceId <= 0)
		{
			return $this->refuse('The hosting service is not installed on the site', self::ERROR_CONNECT_FAILED);
		}

		// Prepared before anything is stored: a kit whose outgoing point is unusable creates no mailbox
		$preparedSmtp = $this->smtpSwitcher->prepare($snapshot);
		if (!$preparedSmtp->isSuccess())
		{
			return $this->refuse('The outgoing point of the kit is not usable', self::ERROR_CONNECT_FAILED);
		}

		/** @var MailboxConnector $connector */
		$connector = ($this->connectorFactory)();
		$connected = $connector->connectHostedMailbox($this->connectDto($snapshot, $ownerId, $serviceId, $site));
		$mailboxId = (int)($connected['id'] ?? 0);
		$errorCodes = array_map(static fn(Error $error): string => (string)$error->getCode(), $connector->getErrors());
		if ($mailboxId <= 0 || $errorCodes !== [])
		{
			if ($mailboxId > 0)
			{
				(new MailboxDeletionRequestService())->request($mailboxId);
			}

			if (in_array(MailboxConnector::EXISTS_ERROR_KEY, $errorCodes, true))
			{
				return $this->refuseOccupied(true);
			}

			if (in_array(MailboxConnector::EXISTS_ON_PORTAL_ERROR_KEY, $errorCodes, true))
			{
				return $this->refuseOccupied(false);
			}

			return $this->refuse(
				'The mailbox is not connected: ' . implode(', ', $errorCodes),
				self::ERROR_CONNECT_FAILED,
			);
		}

		$sender = $this->applySmtp($mailboxId, $snapshot->email(), $preparedSmtp->getData()['smtp']);
		if (!$sender->isSuccess())
		{
			(new MailboxDeletionRequestService())->request($mailboxId);

			return $this->refuse('The outgoing mail of the mailbox is not set up', self::ERROR_CONNECT_FAILED);
		}

		return (new Result())->setData(['mailboxId' => $mailboxId]);
	}

	/**
	 * Moves a mailbox the owner connected by hand onto the hosting service and the issued credentials:
	 * the fields of the incoming connection and the sender of the outgoing mail change in one transaction
	 * under the lock of the mailbox, a refusal leaves the connection as it was.
	 */
	public function switchOver(
		int $mailboxId,
		int $ownerId,
		HostedMailbox $mailbox,
		?\Closure $sourceHostEligible = null,
	): Result
	{
		$snapshot = $this->validSnapshot($mailbox);
		if ($mailboxId <= 0 || $ownerId <= 0 || $snapshot === null)
		{
			return $this->refuse('A valid hosted mailbox contract is expected', self::ERROR_CONTRACT_INVALID);
		}

		$current = MailboxTable::getList([
			'select' => ['ID', 'LID'],
			'filter' => ['=ID' => $mailboxId],
			'limit' => 1,
		])->fetch();
		if (!$current)
		{
			return $this->refuse('The mailbox is not found', self::ERROR_NOT_FOUND);
		}

		$serviceId = MailServicesTable::findImapServiceId((string)$current['LID'], self::SERVICE_NAME);
		if ($serviceId <= 0)
		{
			return $this->refuse('The hosting service is not installed on the site', self::ERROR_SWITCH_FAILED);
		}

		$preparedSmtp = $this->smtpSwitcher->prepare($snapshot);
		if (!$preparedSmtp->isSuccess())
		{
			return $this->refuse('The outgoing point of the kit is not usable', self::ERROR_SWITCH_FAILED);
		}

		$lock = $this->switcher->lockMailbox($mailboxId);
		if ($lock === null)
		{
			return $this->refuse('The mailbox is busy with a synchronization', self::ERROR_SWITCH_FAILED);
		}

		$connection = Application::getConnection();
		$coordinator = new SettingsWriteCoordinator();
		$transactionStarted = false;
		try
		{
			$connection->startTransaction();
			$transactionStarted = true;

			$switched = $this->switchWithinTransaction(
				$coordinator,
				$mailboxId,
				$ownerId,
				$serviceId,
				$snapshot,
				$preparedSmtp->getData()['smtp'],
				$sourceHostEligible,
			);
			if (!$switched->isSuccess())
			{
				$transactionStarted = false;
				$this->rollback();

				return $switched;
			}

			$connection->commitTransaction();
			$transactionStarted = false;
		}
		catch (\Throwable)
		{
			if ($transactionStarted)
			{
				$this->rollback();
			}

			return $this->refuse('The switch of the mailbox failed', self::ERROR_SWITCH_FAILED);
		}
		finally
		{
			$this->switcher->unlockMailbox($mailboxId, $lock);
		}

		$change = $switched->getData()['cacheChange'];
		$coordinator->afterCommit([fn() => $this->smtpSwitcher->afterCommit($change, $mailboxId)]);

		return new Result();
	}

	/**
	 * Puts the new password Mailhost issued into a mailbox standing on the hosting service without a generation
	 * of it: one connected by a kit or moved there by switchOver(). The password of the mailbox and of its
	 * sender change in one transaction under the lock of the mailbox, and only for the owner Mailhost named
	 * when it issued them; the problem status the revoked password brought is taken away afterwards and the
	 * synchronization resumes.
	 *
	 * @return Result data ['rotated' => bool]: a kit bringing the secrets already stored is a success without
	 *     a write
	 */
	public function rotate(int $mailboxId, HostedMailbox $mailbox): Result
	{
		$result = (new Result())->setData(['rotated' => false]);
		$ownerId = $mailbox->ownerId();
		$snapshot = $this->validSnapshot($mailbox);
		if ($mailboxId <= 0 || $ownerId <= 0 || $snapshot === null)
		{
			return $this->refuse('A valid hosted mailbox contract is expected', self::ERROR_CONTRACT_INVALID);
		}

		$issuedOwner = $mailbox->isIssuedOwnerStated()
			? IssuedOwner::of($mailbox->issuedOwner())
			: IssuedOwner::notStated()
		;

		$current = MailboxTable::getList([
			'select' => ['ID', 'ACTIVE', 'USER_ID', 'SERVICE_ID', 'EMAIL', 'LOGIN', 'PASSWORD', 'ACTIVE_GENERATION_ID'],
			'filter' => ['=ID' => $mailboxId],
			'limit' => 1,
		])->fetch();
		if (!$current)
		{
			return $this->refuse('The mailbox is not found', self::ERROR_NOT_FOUND);
		}

		$senders = SenderTable::getList([
			'select' => ['ID', 'PARENT_ID', 'OPTIONS'],
			'filter' => ['=PARENT_MODULE_ID' => 'mail', '=PARENT_ID' => $mailboxId],
			'limit' => 2,
		])->fetchAll();
		$checked = $this->checkRotatable($current, $senders, $ownerId, $snapshot, $issuedOwner);
		if (!$checked->isSuccess() || ($checked->getData()['stored'] ?? false))
		{
			return $checked->isSuccess() ? $result : $checked;
		}

		$preparedSmtp = $this->smtpSwitcher->prepare($snapshot);
		if (!$preparedSmtp->isSuccess())
		{
			return $this->refuse('The outgoing point of the kit is not usable', self::ERROR_SWITCH_FAILED);
		}

		$lock = $this->switcher->lockMailbox($mailboxId);
		if ($lock === null)
		{
			return $this->refuse('The mailbox is busy with a synchronization', self::ERROR_SWITCH_FAILED);
		}

		$connection = Application::getConnection();
		$coordinator = new SettingsWriteCoordinator();
		$transactionStarted = false;
		try
		{
			$connection->startTransaction();
			$transactionStarted = true;

			$rotated = $this->rotateWithinTransaction(
				$coordinator,
				$mailboxId,
				$ownerId,
				$snapshot,
				$preparedSmtp->getData()['smtp'],
				$issuedOwner,
			);
			if (!$rotated->isSuccess() || !($rotated->getData()['rotated'] ?? false))
			{
				$transactionStarted = false;
				$this->rollback();

				return $rotated->isSuccess() ? $result : $rotated;
			}

			$connection->commitTransaction();
			$transactionStarted = false;
		}
		catch (\Throwable)
		{
			if ($transactionStarted)
			{
				$this->rollback();
			}

			return $this->refuse('The new password of the mailbox is not written', self::ERROR_SWITCH_FAILED);
		}
		finally
		{
			$this->switcher->unlockMailbox($mailboxId, $lock);
		}

		$change = $rotated->getData()['cacheChange'];
		$coordinator->afterCommit([fn() => $this->smtpSwitcher->afterCommit($change, $mailboxId)]);
		$this->resumeSynchronization($mailboxId);

		return $result->setData(['rotated' => true]);
	}

	/**
	 * Whether the mailbox finished a synchronization that went well. The status of the sync alone does not
	 * say it: mail writes a success at the start of every pass and at the creation of a mailbox, so a pass
	 * under way, the default and a first pass that never finished all read as one. Hence three more facts:
	 * the success was written by a pass (a moment past zero), the pass left the completed-state lock,
	 * and every folder taken into the sync has been synchronized at least once. A merely expired positive
	 * lock is not enough: the process may have died after updating folders and before recording its outcome.
	 */
	/**
	 * Whether the connect of a hosted mailbox went through to its outgoing point: connect() stores the mailbox
	 * first and the sender of the kit in a transaction of its own, so a process broken between the two leaves
	 * a mailbox with no SMTP of the kit.
	 */
	public function isConnectionComplete(int $mailboxId): bool
	{
		if ($mailboxId <= 0)
		{
			return false;
		}

		$senders = SenderTable::getList([
			'select' => ['ID', 'OPTIONS'],
			'filter' => ['=PARENT_MODULE_ID' => 'mail', '=PARENT_ID' => $mailboxId],
			'limit' => 2,
		])->fetchAll();
		$smtp = count($senders) === 1 ? ($senders[0]['OPTIONS']['smtp'] ?? null) : null;

		return is_array($smtp) && $smtp !== [];
	}

	/** Takes off a mailbox a broken connect left incomplete: deactivated at once, deleted by the agent later. */
	public function discardIncomplete(int $mailboxId): bool
	{
		return $mailboxId > 0
			&& !$this->isConnectionComplete($mailboxId)
			&& (new MailboxDeletionRequestService())->request($mailboxId)
		;
	}

	public function hasSucceededSync(int $mailboxId): bool
	{
		return $this->succeededSyncs([$mailboxId]) === [$mailboxId];
	}

	/**
	 * The mailboxes of the list whose synchronization finished well, by the rule of hasSucceededSync(),
	 * in a fixed number of queries for the whole list.
	 *
	 * @param list<int> $mailboxIds
	 * @return list<int> in the order of the list
	 */
	public function succeededSyncs(array $mailboxIds): array
	{
		$mailboxIds = array_values(array_unique(array_filter(
			array_map('intval', $mailboxIds),
			static fn(int $mailboxId): bool => $mailboxId > 0,
		)));
		if ($mailboxIds === [])
		{
			return [];
		}

		$unlocked = [];
		$mailboxes = MailboxTable::getList([
			'select' => ['ID', 'USER_ID', 'SYNC_LOCK'],
			'filter' => ['@ID' => $mailboxIds, '=ACTIVE' => MailboxStatus::Active->value],
		]);
		while ($mailbox = $mailboxes->fetch())
		{
			if ((int)$mailbox['USER_ID'] > 0 && (int)$mailbox['SYNC_LOCK'] < 0)
			{
				$unlocked[] = (int)$mailbox['ID'];
			}
		}
		if ($unlocked === [])
		{
			return [];
		}

		$options = MailEntityOptionsTable::getCachedMailboxesOptions(
			$unlocked,
			[MailEntityOptionsTable::SYNC_STATUS_PROPERTY_NAME],
		);
		$reported = array_values(array_filter($unlocked, static function (int $mailboxId) use ($options): bool {
			$syncStatus = $options[$mailboxId][MailEntityOptionsTable::SYNC_STATUS_PROPERTY_NAME] ?? null;
			$recordedAt = $syncStatus['DATE_INSERT'] ?? null;

			return isset($syncStatus['VALUE'])
				&& (bool)$syncStatus['VALUE']
				&& $recordedAt instanceof DateTime
				&& $recordedAt->getTimestamp() > 0
			;
		}));
		if ($reported === [])
		{
			return [];
		}

		$minSyncTimes = $this->minSyncTimes($reported);

		return array_values(array_filter(
			$mailboxIds,
			static fn(int $mailboxId): bool => ($minSyncTimes[$mailboxId] ?? 0) > 0,
		));
	}

	/**
	 * {@see MailboxDirectory::getMinSyncTime()} of each mailbox under the generations serving it, in one query
	 * grouped by mailbox and generation.
	 *
	 * @param list<int> $mailboxIds
	 * @return array<int, int>
	 */
	private function minSyncTimes(array $mailboxIds): array
	{
		$scopes = GenerationScope::servingMailboxes($mailboxIds);
		$rows = MailboxDirectoryTable::getList([
			'select' => ['MAILBOX_ID', 'GENERATION_ID', 'MIN_SYNC_TIME'],
			'filter' => ['@MAILBOX_ID' => $mailboxIds, '=IS_SYNC' => MailboxDirectoryTable::ACTIVE],
			'group' => ['MAILBOX_ID', 'GENERATION_ID'],
			'runtime' => [new ExpressionField('MIN_SYNC_TIME', 'MIN(COALESCE(%s, 0))', 'SYNC_TIME')],
		]);

		$minimums = [];
		while ($row = $rows->fetch())
		{
			$mailboxId = (int)$row['MAILBOX_ID'];
			if (!isset($scopes[$mailboxId]) || !$scopes[$mailboxId]->includes((int)$row['GENERATION_ID']))
			{
				continue;
			}

			$time = (int)$row['MIN_SYNC_TIME'];
			$minimums[$mailboxId] = isset($minimums[$mailboxId]) ? min($minimums[$mailboxId], $time) : $time;
		}

		return $minimums;
	}

	private function switchWithinTransaction(
		SettingsWriteCoordinator $coordinator,
		int $mailboxId,
		int $ownerId,
		int $serviceId,
		ConnectionSnapshot $snapshot,
		array $smtp,
		?\Closure $sourceHostEligible,
	): Result
	{
		$locked = $coordinator->lockWithinTransaction($mailboxId);
		if (!$locked->isSuccess())
		{
			return $this->refuse('The mailbox is not found', self::ERROR_NOT_FOUND);
		}

		$mailbox = $locked->getData()['mailbox'];
		$eligibility = $this->checkSwitchable($mailbox, $ownerId, $snapshot->email(), $sourceHostEligible);
		if (!$eligibility->isSuccess())
		{
			return $eligibility;
		}

		$coordinator->lockSendersWithinTransaction($mailboxId, $mailbox);

		$imap = $snapshot->imap();
		$projected = MailboxTable::update($mailboxId, [
			'SERVICE_ID' => $serviceId,
			'SERVER' => $imap['SERVER'],
			'PORT' => $imap['PORT'],
			'USE_TLS' => $imap['USE_TLS'],
			'LOGIN' => $imap['LOGIN'],
			'PASSWORD' => $imap['PASSWORD'],
		]);
		if (!$projected->isSuccess())
		{
			return $this->refuse('The connection of the mailbox is not written', self::ERROR_SWITCH_FAILED);
		}

		$applied = $this->smtpSwitcher->applyWithinTransaction($mailboxId, $snapshot->email(), $mailbox, $smtp);
		if (!$applied->isSuccess())
		{
			return $this->refuse('The outgoing mail of the mailbox is not written', self::ERROR_SWITCH_FAILED);
		}

		return $applied;
	}

	/**
	 * The state is read again under the locks: a synchronization, a switch or another kit may have moved it.
	 *
	 * @return Result data ['rotated' => bool, 'cacheChange' => array] on a write
	 */
	private function rotateWithinTransaction(
		SettingsWriteCoordinator $coordinator,
		int $mailboxId,
		int $ownerId,
		ConnectionSnapshot $snapshot,
		array $smtp,
		IssuedOwner $issuedOwner,
	): Result
	{
		$locked = $coordinator->lockWithinTransaction($mailboxId);
		if (!$locked->isSuccess())
		{
			return $this->refuse('The mailbox is not found', self::ERROR_NOT_FOUND);
		}

		$mailbox = $locked->getData()['mailbox'];
		$mailbox['PASSWORD'] = SettingsWriteCoordinator::decodeStoredField(
			MailboxTable::class,
			'PASSWORD',
			$mailbox['PASSWORD'],
		);
		$senders = array_values(array_filter(
			$coordinator->lockSendersWithinTransaction($mailboxId, $mailbox),
			static fn(array $sender): bool => (string)$sender['PARENT_MODULE_ID'] === 'mail'
				&& (int)$sender['PARENT_ID'] === $mailboxId,
		));
		$checked = $this->checkRotatable($mailbox, $senders, $ownerId, $snapshot, $issuedOwner);
		if (!$checked->isSuccess() || ($checked->getData()['stored'] ?? false))
		{
			return $checked->isSuccess() ? (new Result())->setData(['rotated' => false]) : $checked;
		}

		$projected = MailboxTable::update($mailboxId, ['PASSWORD' => $snapshot->imap()['PASSWORD']]);
		if (!$projected->isSuccess())
		{
			return $this->refuse('The password of the mailbox is not written', self::ERROR_SWITCH_FAILED);
		}

		$applied = $this->smtpSwitcher->applyWithinTransaction($mailboxId, $snapshot->email(), $mailbox, $smtp);
		if (!$applied->isSuccess())
		{
			return $this->refuse('The outgoing mail of the mailbox is not written', self::ERROR_SWITCH_FAILED);
		}

		return (new Result())->setData(['rotated' => true, 'cacheChange' => $applied->getData()['cacheChange']]);
	}

	/**
	 * A new password is written only into the mailbox the kit was issued for: active, on the hosting service
	 * and with no generation serving it, its address being its login and the address of the kit, and of the
	 * owner Mailhost named. The secrets already stored are never refused: refused, they would be asked back
	 * from under the working connection.
	 *
	 * @param list<array> $senders the senders of the mailbox with decoded options
	 * @return Result data ['stored' => bool]
	 */
	private function checkRotatable(
		array $mailbox,
		array $senders,
		int $ownerId,
		ConnectionSnapshot $snapshot,
		IssuedOwner $issuedOwner,
	): Result
	{
		if ((string)$mailbox['ACTIVE'] !== MailboxStatus::Active->value)
		{
			return $this->refuse('The mailbox is not active', self::ERROR_NOT_ELIGIBLE);
		}

		if (!$this->standsOnTheHostingService($mailbox) || $this->hasActiveGeneration($mailbox))
		{
			return $this->refuse('The mailbox is not on the hosting service by a kit', self::ERROR_NOT_ELIGIBLE);
		}

		$email = $snapshot->email();
		$address = $this->occupancy->normalizeEmail((string)$mailbox['EMAIL']);
		$login = mb_strtolower(trim((string)$mailbox['LOGIN']));
		if ($address !== $email || $login !== $email)
		{
			return $this->refuse('The mailbox is not connected by the address of the kit', self::ERROR_NOT_ELIGIBLE);
		}

		$smtpPassword = count($senders) === 1 ? ($senders[0]['OPTIONS']['smtp']['password'] ?? null) : null;
		if (
			(string)$mailbox['PASSWORD'] === (string)$snapshot->imap()['PASSWORD']
			&& is_string($smtpPassword)
			&& $smtpPassword === (string)$snapshot->smtp()['PASSWORD']
		)
		{
			return (new Result())->setData(['stored' => true]);
		}

		$userId = (int)$mailbox['USER_ID'];
		if ($userId !== $ownerId || !$issuedOwner->confirms($userId))
		{
			return $this->refuse('The issue did not name the owner of the mailbox', self::ERROR_OWNER_UNCONFIRMED);
		}

		return (new Result())->setData(['stored' => false]);
	}

	private function standsOnTheHostingService(array $mailbox): bool
	{
		$serviceId = (int)($mailbox['SERVICE_ID'] ?? 0);
		$service = $serviceId > 0 ? MailServicesTable::getById($serviceId)->fetch() : false;

		return $service
			&& (string)$service['NAME'] === self::SERVICE_NAME
			&& MailServicesTable::hasExternalCredentials($service)
		;
	}

	private function hasActiveGeneration(array $mailbox): bool
	{
		$generationId = (int)($mailbox['ACTIVE_GENERATION_ID'] ?? 0);

		return $generationId > 0 && (bool)MailboxSourceGenerationTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=ID' => $generationId,
				'=MAILBOX_ID' => (int)$mailbox['ID'],
				'=STATUS' => MailboxSourceGenerationTable::STATUS_ACTIVE,
			],
			'limit' => 1,
		])->fetch();
	}

	/**
	 * The revoked password has put the mailbox into the problem status and its synchronization into a growing
	 * pause; with the new one both are taken back, so the next pass of the agent reaches it.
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

	/**
	 * A mailbox is moved only while it is the one the kit was issued for: active, of the same owner, its
	 * address being its login, and not on the hosting already.
	 */
	private function checkSwitchable(
		array $mailbox,
		int $ownerId,
		string $email,
		?\Closure $sourceHostEligible,
	): Result
	{
		if ((string)$mailbox['ACTIVE'] !== MailboxStatus::Active->value)
		{
			return $this->refuse('The mailbox is not active', self::ERROR_NOT_ELIGIBLE);
		}

		if ((int)$mailbox['USER_ID'] !== $ownerId)
		{
			return $this->refuse('The mailbox belongs to another user', self::ERROR_OWNER_CHANGED);
		}

		$address = $this->occupancy->normalizeEmail((string)$mailbox['EMAIL']);
		$login = mb_strtolower(trim((string)$mailbox['LOGIN']));
		if ($address !== $email || $login !== $email)
		{
			return $this->refuse('The mailbox is not connected by its address', self::ERROR_NOT_ELIGIBLE);
		}

		if ($sourceHostEligible === null || !$sourceHostEligible((string)$mailbox['SERVER']))
		{
			return $this->refuse('The mailbox is not connected to an eligible source', self::ERROR_NOT_ELIGIBLE);
		}

		if ($this->isOnTheHosting($mailbox))
		{
			return $this->refuse('The mailbox is on the hosting already', self::ERROR_NOT_ELIGIBLE);
		}

		return new Result();
	}

	private function isOnTheHosting(array $mailbox): bool
	{
		$serviceId = (int)($mailbox['SERVICE_ID'] ?? 0);
		$service = $serviceId > 0 ? MailServicesTable::getById($serviceId)->fetch() : false;
		if ($service && MailServicesTable::hasExternalCredentials($service))
		{
			return true;
		}

		$generationId = (int)($mailbox['ACTIVE_GENERATION_ID'] ?? 0);
		if ($generationId <= 0)
		{
			return false;
		}

		return (bool)MailboxSourceGenerationTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=ID' => $generationId,
				'=MAILBOX_ID' => (int)$mailbox['ID'],
				'=STATUS' => MailboxSourceGenerationTable::STATUS_ACTIVE,
				'=SERVICE_NAME' => self::SERVICE_NAME,
			],
			'limit' => 1,
		])->fetch();
	}

	private function validSnapshot(HostedMailbox $mailbox): ?ConnectionSnapshot
	{
		$validated = $this->snapshotValidator->validate($mailbox->connectionSnapshot());
		$snapshot = $validated->isSuccess()
			? ($validated->getData()[ConnectionSnapshotValidator::RESULT_SNAPSHOT] ?? null)
			: null;
		if (!$snapshot instanceof ConnectionSnapshot)
		{
			return null;
		}

		// The login of the hosting is the address itself, and the connect form has no third mode of encryption
		if (
			mb_strtolower((string)$snapshot->imap()['LOGIN']) !== $snapshot->email()
			|| !in_array($snapshot->imap()['USE_TLS'], ['Y', 'N'], true)
		)
		{
			return null;
		}

		return $snapshot;
	}

	private function fetchActiveOwner(int $ownerId): ?array
	{
		return UserTable::getList([
			'select' => ['ID', 'LID'],
			'filter' => ['=ID' => $ownerId, '=ACTIVE' => 'Y'],
			'limit' => 1,
		])->fetch() ?: null;
	}

	/**
	 * The site of the owner, the default one when the owner names none: a background call has no
	 * current site of its own.
	 */
	private function fetchSite(string $siteId): ?array
	{
		$site = $siteId !== '' ? \CSite::GetByID($siteId)->Fetch() : false;
		if (!$site)
		{
			$defaultSiteId = (string)\CSite::GetDefSite();
			$site = $defaultSiteId !== '' ? \CSite::GetByID($defaultSiteId)->Fetch() : false;
		}

		return $site ?: null;
	}

	private function connectDto(
		ConnectionSnapshot $snapshot,
		int $ownerId,
		int $serviceId,
		array $site,
	): MailboxConnectDTO
	{
		$imap = $snapshot->imap();

		return new MailboxConnectDTO(
			email: $snapshot->email(),
			login: (string)$imap['LOGIN'],
			password: (string)$imap['PASSWORD'],
			serviceId: $serviceId,
			server: (string)$imap['SERVER'],
			port: (string)$imap['PORT'],
			ssl: $imap['USE_TLS'] === 'Y',
			storageOauthUid: '',
			syncAfterConnection: true,
			// The sender is written from the kit afterwards, the connect would dial the server for it
			useSmtp: false,
			mailboxName: $snapshot->email(),
			userIdToConnect: $ownerId,
			shareAccess: [],
			site: $site,
		);
	}

	private function applySmtp(int $mailboxId, string $email, array $smtp): Result
	{
		$connection = Application::getConnection();
		$coordinator = new SettingsWriteCoordinator();
		$transactionStarted = false;

		try
		{
			$connection->startTransaction();
			$transactionStarted = true;

			$locked = $coordinator->lockWithinTransaction($mailboxId);
			$applied = $locked->isSuccess()
				? $this->smtpSwitcher->applyWithinTransaction($mailboxId, $email, $locked->getData()['mailbox'], $smtp)
				: $locked;
			if (!$applied->isSuccess())
			{
				$transactionStarted = false;
				$this->rollback();

				return $applied;
			}

			$connection->commitTransaction();
			$transactionStarted = false;
		}
		catch (\Throwable $exception)
		{
			if ($transactionStarted)
			{
				$this->rollback();
			}

			return (new Result())->addError(new Error($exception->getMessage(), self::ERROR_CONNECT_FAILED));
		}

		$change = $applied->getData()['cacheChange'];
		$coordinator->afterCommit([fn() => $this->smtpSwitcher->afterCommit($change, $mailboxId)]);

		return $applied;
	}

	private function rollback(): void
	{
		try
		{
			Application::getConnection()->rollbackTransaction();
		}
		catch (\Throwable)
		{
			// A nested rollback reports itself by an exception after it has already rolled back
		}
	}

	private function refuseOccupied(bool $byOwner): Result
	{
		return (new Result())->addError(new Error(
			'The address is already connected on the portal',
			self::ERROR_ADDRESS_OCCUPIED,
			['occupiedByOwner' => $byOwner],
		));
	}

	private function refuse(string $message, string $code): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}
}
