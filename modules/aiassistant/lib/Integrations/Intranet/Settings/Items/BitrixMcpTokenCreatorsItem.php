<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings\Items;

use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Repository\FileRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\UserRepository;
use Bitrix\Main\Localization\Loc;

final class BitrixMcpTokenCreatorsItem extends AudienceBlockItem
{
	public function __construct(UserRepository $userRepository, FileRepository $fileRepository)
	{
		parent::__construct(
			$userRepository,
			$fileRepository,
			RemoteMcpFeature::TOKEN_CREATORS_OPTION_NAME,
			Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_ITEMS_BITRIX_MCP_TOKEN_CREATORS_TITLE'),
		);
	}
}
