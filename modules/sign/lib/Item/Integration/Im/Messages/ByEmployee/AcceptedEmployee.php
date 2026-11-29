<?php

namespace Bitrix\Sign\Item\Integration\Im\Messages\ByEmployee;

use Bitrix\Sign\Contract\Chat\Message\HasRecipient;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Item\Integration\Im\Message;

/**
 * The only message of an employee whose document is accepted without the company: the one who got
 * the document is the responsible of the template, who may be left out while the task is off.
 */
class AcceptedEmployee extends Message\ByEmployee implements HasRecipient
{
	public function __construct(
		int $fromUser,
		int $toUser,
		private readonly ?int $recipientUserId,
		private readonly ?string $recipientName,
		Document $document,
		string $link,
	)
	{
		parent::__construct($fromUser, $toUser);
		$this->document = $document;
		$this->link = $link;
	}

	public function getStageId(): string
	{
		return 'byEmployeeAcceptedEmployee';
	}

	public function getRecipientUserId(): int
	{
		return $this->hasRecipient() ? (int)$this->recipientUserId : 0;
	}

	public function getRecipientName(): string
	{
		return $this->hasRecipient() ? (string)$this->recipientName : '';
	}

	public function getFallbackText(): string
	{
		$replace = [
			'#DOC_NAME#' => $this->getDocumentName($this->getDocument()),
			'#SIGN_URL#' => $this->getLink(),
		];

		if (!$this->hasRecipient())
		{
			return $this->getLocalizedFallbackMessage('SIGN_CALLBACK_CHAT_BY_EMPLOYEE_ACCEPTED_EMPLOYEE_WITHOUT_RECIPIENT', $replace);
		}

		return $this->getLocalizedFallbackMessage(
			'SIGN_CALLBACK_CHAT_BY_EMPLOYEE_ACCEPTED_EMPLOYEE',
			$replace + ['#RECIPIENT_NAME#' => $this->recipientName],
		);
	}

	private function hasRecipient(): bool
	{
		return ($this->recipientUserId ?? 0) > 0 && trim((string)$this->recipientName) !== '';
	}
}
