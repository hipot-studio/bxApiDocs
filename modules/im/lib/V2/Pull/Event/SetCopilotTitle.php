<?php

declare(strict_types = 1);

namespace Bitrix\Im\V2\Pull\Event;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\Copilot\CopilotTitle;
use Bitrix\Im\V2\Common\ContextCustomer;
use Bitrix\Im\V2\Pull\EventType;

class SetCopilotTitle extends BaseChatEvent
{
	use ContextCustomer;
	use DialogIdFiller;

	public function __construct(Chat $chat, private ?string $name = null, private ?bool $isDefault = null)
	{
		parent::__construct($chat);
	}

	protected function getBasePullParamsInternal(): array
	{
		$title = new CopilotTitle($this->chat->getChatId());

		return [
			'chatId' => $this->chat->getId(),
			'dialogId' => $this->getBaseDialogId(),
			'titleIsCustom' => $title->isCustom(),
			'titleIsDefault' => $title->isDefaultMarked(),
			...($this->name !== null ? ['name' => $this->name] : []),
			...($this->isDefault !== null ? ['isDefault' => $this->isDefault] : []),
		];
	}

	protected function getType(): EventType
	{
		return EventType::SetCopilotTitle;
	}

	protected function getRecipients(): array
	{
		return $this->chat->getRelations()->filterActive()->getUserIds();
	}

	public function shouldSendToOnlySpecificRecipients(): bool
	{
		return false;
	}

	public function shouldSendImmediately(): bool
	{
		return true;
	}
}
