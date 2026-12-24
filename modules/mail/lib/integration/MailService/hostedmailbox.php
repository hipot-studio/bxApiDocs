<?php

declare(strict_types=1);

namespace Bitrix\Mail\Integration\MailService;

/**
 * A mailbox of our mail hosting together with the kit it was issued: the address, the employee it
 * belongs to and the connection points in the shape {@see ReadyMailbox} carries them.
 */
final class HostedMailbox
{
	private bool $issuedOwnerStated = false;
	private ?string $issuedOwner = null;

	public function __construct(
		private readonly string $email,
		private readonly int $ownerId,
		private readonly array $imap,
		private readonly array $smtp,
	)
	{
	}

	public function email(): string
	{
		return $this->email;
	}

	public function ownerId(): int
	{
		return $this->ownerId;
	}

	/**
	 * The same kit with the owner Mailhost named in the answer of the issue: the identifier of the user of
	 * the portal as a string, or null where the mailbox was bound to nobody. A new password of a mailbox
	 * already in mail is applied only for the owner the kit names.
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

	public function __debugInfo(): array
	{
		return [
			'email' => $this->email,
			'ownerId' => $this->ownerId,
		];
	}
}
