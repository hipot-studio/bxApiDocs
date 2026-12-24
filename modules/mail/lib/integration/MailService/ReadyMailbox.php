<?php

declare(strict_types=1);

namespace Bitrix\Mail\Integration\MailService;

final class ReadyMailbox
{
	private bool $issuedOwnerStated = false;
	private ?string $issuedOwner = null;

	public function __construct(
		private readonly string $operationId,
		private readonly int $mailboxId,
		private readonly string $email,
		private readonly array $imap,
		private readonly array $smtp,
		private readonly string $migratorService = '',
	)
	{
	}

	public function operationId(): string
	{
		return $this->operationId;
	}

	public function mailboxId(): int
	{
		return $this->mailboxId;
	}

	public function migratorService(): string
	{
		return $this->migratorService;
	}

	/**
	 * The same kit with the owner Mailhost named in the answer of the issue: the identifier of the user of
	 * the portal as a string, or null where the mailbox was bound to nobody. A kit of a switched mailbox
	 * applies new secrets only for the owner it names.
	 */
	public function withIssuedOwner(?string $portalUserId): self
	{
		$kit = clone $this;
		$kit->issuedOwnerStated = true;
		$kit->issuedOwner = $portalUserId;

		return $kit;
	}

	public function isIssuedOwnerStated(): bool
	{
		return $this->issuedOwnerStated;
	}

	public function issuedOwner(): ?string
	{
		return $this->issuedOwner;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function connectionSnapshot(): array
	{
		return [
			'email' => $this->email,
			'imap' => $this->imap,
			'smtp' => $this->smtp,
		];
	}
}
