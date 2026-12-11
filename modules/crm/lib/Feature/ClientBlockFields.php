<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

/**
 * The new "Client" block of the item cards: the fields of the block and the editing of the client.
 */
final class ClientBlockFields extends AbstractCrmFlag
{
	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_FEATURE_CLIENT_BLOCK_FIELDS_NAME');
	}

	public function enabledByDefault(): bool
	{
		return false;
	}

	/**
	 * The block is merged in parts while hidden: a GET link without sessid must not switch it on for a live portal.
	 */
	public function allowSwitchBySecretLink(): bool
	{
		return false;
	}
}
