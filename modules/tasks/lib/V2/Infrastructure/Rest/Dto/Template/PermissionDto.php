<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Tasks\V2\Internal\Entity\Template\Permission;

class PermissionDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PERMISSION_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PERMISSION_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $id;

	#[Editable]
	#[Required]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PERMISSION_ACCESS_CODE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PERMISSION_ACCESS_CODE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $accessCode;

	#[Editable]
	#[Required]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PERMISSION_PERMISSION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PERMISSION_PERMISSION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $permission;

	public static function fromEntity(?Permission $permission, ?Request $request = null): ?self
	{
		if (!$permission)
		{
			return null;
		}
		$select = $request?->select?->getList() ?? [];
		$dto = new self();
		if (empty($select) || in_array('id', $select, true))
		{
			$dto->id = $permission->id;
		}
		if (empty($select) || in_array('accessCode', $select, true))
		{
			$dto->accessCode = $permission->accessCode;
		}
		if (empty($select) || in_array('permission', $select, true))
		{
			$dto->permission = $permission->permissionType?->value;
		}

		return $dto;
	}
}
