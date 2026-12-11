<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

final class RichTextFileAttachments extends AbstractCrmFlag
{
	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_FEATURE_RICH_TEXT_FILE_ATTACHMENTS_NAME');
	}

	public function enabledByDefault(): bool
	{
		return false;
	}

	public function allowSwitchBySecretLink(): bool
	{
		return false;
	}
}
