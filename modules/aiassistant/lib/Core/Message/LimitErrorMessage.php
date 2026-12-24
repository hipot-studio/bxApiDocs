<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message;

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;

class LimitErrorMessage extends ErrorMessage
{
	public function __construct(
		string $content,
		$errorCode,
		$replayMessageId = null,
		$showRepeatButton = false,
		string $langId = 'en',
		bool $showSupportButton = false
	)
	{
		parent::__construct($content, $errorCode, $replayMessageId, $showRepeatButton, $langId);
		Loc::loadLanguageFile(
			Application::getDocumentRoot()
			. '/bitrix/modules/aiassistant/lib/Core/Service/Command/ShowSupportMessage.php',
			$langId
		);
		if ($showSupportButton)
		{
			$this->addButton(
				Loc::getMessage('AIASSISTANT_GO_TO_SUPPORT_CHAT', null, $langId),
				'',
				null,
				'extendLimitRequest',
			);
		}
	}

}