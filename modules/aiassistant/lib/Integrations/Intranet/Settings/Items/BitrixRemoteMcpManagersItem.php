<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings\Items;

use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Repository\FileRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\UserRepository;
use Bitrix\Main\Localization\Loc;

final class BitrixRemoteMcpManagersItem extends AudienceBlockItem
{
	public function __construct(UserRepository $userRepository, FileRepository $fileRepository)
	{
		parent::__construct(
			$userRepository,
			$fileRepository,
			RemoteMcpFeature::MANAGERS_OPTION_NAME,
			Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_ITEMS_BITRIX_REMOTE_MCP_MANAGERS_TITLE'),
		);
	}
}
