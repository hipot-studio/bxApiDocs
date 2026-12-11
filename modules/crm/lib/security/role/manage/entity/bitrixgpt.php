<?php

namespace Bitrix\Crm\Security\Role\Manage\Entity;

use Bitrix\Crm\Security\Role\Manage\DTO\EntityDTO;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\AssessCall;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\CreateActivity;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\FillFields;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\Summarize;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\Transcribe;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

Loc::loadMessages(__FILE__);

final class BitrixGpt implements PermissionEntity
{
	public const ENTITY_CODE = 'BITRIXGPT';

	public function make(): array
	{
		Loader::requireModule('ui');

		return [
			new EntityDTO(
				self::ENTITY_CODE,
				(string)Loc::getMessage('CRM_SECURITY_ROLE_ENTITY_BITRIXGPT', [
					'#COPILOT_NAME#' => (new CopilotNameService())->getCopilotName(),
				]),
				[],
				[
					new Transcribe(),
					new Summarize(),
					new FillFields(),
					new AssessCall(),
					new CreateActivity(),
				],
			),
		];
	}
}
