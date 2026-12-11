<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

class DiskFileDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $id;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_OBJECT_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_OBJECT_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $objectId;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $name;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_TYPE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_TYPE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $type;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_SIZE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_SIZE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $size;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_WIDTH_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_WIDTH_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $width;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_HEIGHT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_HEIGHT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $height;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_IS_IMAGE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_IS_IMAGE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?bool $isImage;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_IS_VIDEO_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_IS_VIDEO_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?bool $isVideo;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_DOWNLOAD_URL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_DOWNLOAD_URL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $downloadUrl;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_PREVIEW_URL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_PREVIEW_URL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $previewUrl;

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_OWNER_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_DTO_DISK_FILE_OWNER_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $ownerId;
}
