<?php

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Im\Message\Uuid;

/**
 * The claim of a poll publication on its templateId, kept in the message UUID table of im.
 */
final class ImVoteTemplateClaim
{
	private const STATE_UNTRACKED = 'untracked';
	private const STATE_OWNED = 'owned';
	private const STATE_PUBLISHED = 'published';
	private const STATE_BUSY = 'busy';

	private bool $released = false;

	private function __construct(
		private readonly string $state,
		private readonly ?Uuid $uuid = null,
		private readonly ?int $publishedMessageId = null,
	)
	{
	}

	/**
	 * Reserves the templateId for the publication or finds out who holds it.
	 *
	 * @param string|null $templateId
	 * @return self
	 */
	public static function claim(?string $templateId): self
	{
		if ($templateId === null || $templateId === '' || !Uuid::validate($templateId))
		{
			return new self(self::STATE_UNTRACKED);
		}

		$uuid = new Uuid($templateId);
		if ($uuid->add())
		{
			return new self(self::STATE_OWNED, $uuid);
		}

		$messageId = $uuid->getMessageId();
		if ($messageId !== null)
		{
			return new self(self::STATE_PUBLISHED, null, $messageId);
		}

		if ($uuid->updateIfExpired())
		{
			return new self(self::STATE_OWNED, $uuid);
		}

		return new self(self::STATE_BUSY);
	}

	public function isTracked(): bool
	{
		return $this->state !== self::STATE_UNTRACKED;
	}

	public function isOwned(): bool
	{
		return $this->state === self::STATE_OWNED;
	}

	public function isPublished(): bool
	{
		return $this->state === self::STATE_PUBLISHED;
	}

	public function isBusy(): bool
	{
		return $this->state === self::STATE_BUSY;
	}

	/**
	 * Returns the message of the templateId: the published one, or the one im has mapped to the owned reservation.
	 *
	 * @return int|null
	 */
	public function getMessageId(): ?int
	{
		if ($this->isPublished())
		{
			return $this->publishedMessageId;
		}

		if ($this->isOwned())
		{
			return $this->uuid->getMessageId();
		}

		return null;
	}

	/**
	 * Returns the fields of CIMMessenger::Add that hand the owned reservation over to im.
	 *
	 * @return array
	 */
	public function getSendFields(): array
	{
		if ($this->isOwned())
		{
			return ['MESSAGE_UUID_RESERVATION' => $this->uuid];
		}

		return [];
	}

	/**
	 * Removes the owned reservation unless im has mapped it to a message.
	 *
	 * @return void
	 */
	public function release(): void
	{
		if (!$this->isOwned() || $this->released)
		{
			return;
		}

		$this->released = true;
		$this->uuid->deleteIfPending();
	}
}
