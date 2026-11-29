<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Im\V2\Chat;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;

final class ImVoteResumeEventHandler extends ImVoteStopEventHandler
{
	protected function getMessageText(int $userId, Chat $chat): ?string
	{
		Loc::loadMessages(__FILE__);
		$user = UserTable::getRow(['select' => ['PERSONAL_GENDER'], 'filter' => ['=ID' => $userId]]);

		return Loc::getMessage(
			($user['PERSONAL_GENDER'] ?? '') === 'F'
				? 'VOTE_INTEGRATION_IM_EVENT_HANDLER_MESSAGE_RESUME_F'
				: 'VOTE_INTEGRATION_IM_EVENT_HANDLER_MESSAGE_RESUME',
			[
				'#MESSAGE_ID#' => $this->getSourceMessageId(),
				'#USER_ID#' => $userId,
				'#DIALOG_ID#' => $chat->getDialogContextId(),
			],
		);
	}
}
