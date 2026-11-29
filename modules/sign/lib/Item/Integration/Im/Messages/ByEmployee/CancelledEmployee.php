<?php

namespace Bitrix\Sign\Item\Integration\Im\Messages\ByEmployee;

use Bitrix\Sign\Contract\Chat\Message\HasReason;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Item\Integration\Im\Message;
use Bitrix\Sign\Service\Container;

class CancelledEmployee extends Message\ByEmployee implements HasReason
{
	public function __construct(
		int $fromUser,
		int $toUser,
		private readonly string $reason,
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
		return 'byEmployeeCancelledEmployee';
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getFallbackText(): string
	{
		return $this->getLocalizedFallbackMessage(
			'SIGN_CALLBACK_CHAT_BY_EMPLOYEE_CANCELLED_EMPLOYEE',
			[
				'#DOC_NAME#' => $this->getDocumentName($this->getDocument()),
				'#SIGN_URL#' => $this->getLink(),
				'#REASON#' => Container::instance()->getMessageTextSanitizer()->toSafeBBCode($this->reason),
			]
		);
	}
}
