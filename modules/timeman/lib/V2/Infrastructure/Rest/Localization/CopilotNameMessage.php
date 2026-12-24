<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Localization;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

final class CopilotNameMessage extends LocalizableMessage
{
	public function __construct(string $code, string $phraseSrcFile)
	{
		$copilotName = Loader::includeModule('ui') ? (new CopilotNameService())->getCopilotName() : 'BitrixGPT';

		parent::__construct($code, ['#COPILOT_NAME#' => $copilotName], phraseSrcFile: $phraseSrcFile);
	}
}
