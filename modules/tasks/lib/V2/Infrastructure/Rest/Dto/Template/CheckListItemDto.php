<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Validation\Rule\Min;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\DiskFileDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\Template\CheckListItemDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\UserDto;
use Bitrix\Tasks\V2\Internal\Entity\CheckList\CheckListItem;

class CheckListItemDto extends Dto
{
	#[Editable(['save'])]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $id;

	#[Editable(['add', 'update', 'save'])]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_PARENTID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_PARENTID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $parentId;

	#[Editable(['add', 'update', 'save'])]
	#[Min(0)]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_SORTINDEX_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_SORTINDEX_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $sortIndex;

	#[Editable(['add', 'update', 'save'])]
	#[Required(['add'])]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_TITLE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_TITLE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $title;

	#[Editable(['add', 'update', 'save'])]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ISCOMPLETE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ISCOMPLETE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $isComplete;

	#[Editable(['add', 'update', 'save'])]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ISIMPORTANT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ISIMPORTANT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $isImportant;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_CREATORID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_CREATORID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $creatorId;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_TOGGLEDBYID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_TOGGLEDBYID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $toggledById;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_TOGGLEDDATE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_TOGGLEDDATE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DateTime $toggledDate;

	#[Editable(['add', 'update', 'save'])]
	#[ElementType(UserDto::class)]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ACCOMPLICES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ACCOMPLICES_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DtoCollection $accomplices;

	#[Editable(['add', 'update', 'save'])]
	#[ElementType(UserDto::class)]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_AUDITORS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_AUDITORS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DtoCollection $auditors;

	#[ElementType(DiskFileDto::class)]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ATTACHMENTS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_ATTACHMENTS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DtoCollection $attachments;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_COLLAPSED_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_CHECKLISTITEMDTO_COLLAPSED_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $collapsed;

	public static function fromEntity(?CheckListItem $item, ?Request $request = null): ?self
	{
		if (!$item)
		{
			return null;
		}

		return (new CheckListItemDtoMapper())->mapToDto($item, $request);
	}
}
