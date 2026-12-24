<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Mail\Access\MailActionDictionary;
use Bitrix\Mail\Access\MailboxAccessController;
use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Internal\Service\SourceGeneration\ActiveMailboxService;
use Bitrix\Mail\Internal\Service\SourceGeneration\MigrationActionGuard;
use Bitrix\Mail\Internals\Entity\MailboxDirectory;
use Bitrix\Mail\Internals\MailboxSourceGenerationTable;
use Bitrix\Mail\Internals\MailServiceInstaller;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Result;

/**
 * Whether a user may manage the folders of a mailbox. A refusal is an error of FolderErrorCode, so
 * the caller hands it to the client as is.
 */
final class FolderManagementPolicy
{
	private readonly \Closure $isFeatureEnabled;
	private readonly \Closure $loadMailbox;
	private readonly \Closure $canEditMailbox;
	private readonly \Closure $resolveService;
	private readonly \Closure $hasPreparingGeneration;
	private readonly \Closure $checkMigration;

	/**
	 * @param null|\Closure(): bool $isFeatureEnabled
	 * @param null|\Closure(int): ?array $loadMailbox mailbox id
	 * @param null|\Closure(int, int): bool $canEditMailbox user id, mailbox id
	 * @param null|\Closure(array): ?array $resolveService the mail service of the mailbox row
	 * @param null|\Closure(int): bool $hasPreparingGeneration mailbox id
	 * @param null|\Closure(int): Result $checkMigration mailbox id
	 */
	public function __construct(
		?\Closure $isFeatureEnabled = null,
		?\Closure $loadMailbox = null,
		?\Closure $canEditMailbox = null,
		?\Closure $resolveService = null,
		?\Closure $hasPreparingGeneration = null,
		?\Closure $checkMigration = null,
	)
	{
		$this->isFeatureEnabled = $isFeatureEnabled ?? Feature::isMail24FolderManagementAvailable(...);
		$this->loadMailbox = $loadMailbox ?? self::loadMailbox(...);
		$this->canEditMailbox = $canEditMailbox ?? self::canEditMailbox(...);
		$this->resolveService = $resolveService ?? ActiveMailboxService::resolve(...);
		$this->hasPreparingGeneration = $hasPreparingGeneration ?? self::hasPreparingGeneration(...);
		$this->checkMigration = $checkMigration ?? (new MigrationActionGuard())->check(...);
	}

	public function check(int $mailboxId, int $userId): Result
	{
		if (!($this->isFeatureEnabled)())
		{
			return $this->refuse(FolderErrorCode::FeatureDisabled);
		}

		$mailbox = $mailboxId > 0 ? ($this->loadMailbox)($mailboxId) : null;
		if ($mailbox === null || $userId <= 0 || !($this->canEditMailbox)($userId, $mailboxId))
		{
			return $this->refuse(FolderErrorCode::AccessDenied);
		}

		if (!$this->isMail24($mailbox))
		{
			return $this->refuse(FolderErrorCode::NotMail24);
		}

		if (($mailbox['ACTIVE'] ?? 'N') !== 'Y' || ($this->hasPreparingGeneration)($mailboxId))
		{
			return $this->refuse(FolderErrorCode::MailboxBlocked);
		}

		$migration = ($this->checkMigration)($mailboxId);
		if (!$migration->isSuccess())
		{
			return $this->refuse(FolderErrorCode::MailboxBlocked, ['cause' => $migration->getErrors()[0]->getCode()]);
		}

		return new Result();
	}

	/** System folders keep their names and places: the mail server and the clients rely on them. */
	public function checkDir(MailboxDirectory $dir): Result
	{
		if ($dir->isSystem() || strtoupper((string)$dir->getPath()) === 'INBOX')
		{
			return $this->refuse(FolderErrorCode::System);
		}

		return new Result();
	}

	/** Whether the mailbox is a Mail24 one, whoever asks. */
	public function isMail24Mailbox(int $mailboxId): bool
	{
		$mailbox = $mailboxId > 0 ? ($this->loadMailbox)($mailboxId) : null;

		return $mailbox !== null && $this->isMail24($mailbox);
	}

	private function isMail24(array $mailbox): bool
	{
		$service = ($this->resolveService)($mailbox);

		return $service !== null && ($service['NAME'] ?? null) === MailServiceInstaller::getMailhostService()['NAME'];
	}

	private function refuse(FolderErrorCode $code, array $customData = []): Result
	{
		return (new Result())->addError($code->toError($customData));
	}

	private static function loadMailbox(int $mailboxId): ?array
	{
		return MailboxTable::getList([
			'select' => ['ID', 'LID', 'ACTIVE', 'SERVICE_ID', 'ACTIVE_GENERATION_ID', 'USER_ID'],
			'filter' => ['=ID' => $mailboxId],
			'limit' => 1,
		])->fetch() ?: null;
	}

	private static function canEditMailbox(int $userId, int $mailboxId): bool
	{
		return MailboxAccessController::can($userId, MailActionDictionary::ACTION_MAILBOX_LIST_ITEM_EDIT, $mailboxId);
	}

	private static function hasPreparingGeneration(int $mailboxId): bool
	{
		return MailboxSourceGenerationTable::getCount([
			'=MAILBOX_ID' => $mailboxId,
			'=STATUS' => MailboxSourceGenerationTable::STATUS_PREPARING,
		]) > 0;
	}
}
