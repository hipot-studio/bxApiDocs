<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\SourceGeneration;

/**
 * The user of the portal Mailhost had the mailbox bound to when it issued the app password of a kit.
 *
 * Three states are kept apart and none is turned into another: the answer of the issue did not name the
 * owner at all, named nobody (null), or named a user by the decimal identifier the portal knows them by.
 * Only the last one can confirm an owner, and only by the exact same spelling.
 */
final class IssuedOwner
{
	private function __construct(
		private readonly bool $stated,
		private readonly ?string $portalUserId,
	)
	{
	}

	public static function notStated(): self
	{
		return new self(false, null);
	}

	public static function of(?string $portalUserId): self
	{
		return new self(true, $portalUserId);
	}

	public function isStated(): bool
	{
		return $this->stated;
	}

	public function portalUserId(): ?string
	{
		return $this->portalUserId;
	}

	public function confirms(int $userId): bool
	{
		return $this->stated && $userId > 0 && $this->portalUserId === (string)$userId;
	}
}
