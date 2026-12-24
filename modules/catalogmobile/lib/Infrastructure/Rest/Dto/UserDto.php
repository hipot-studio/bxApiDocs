<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping\UserMapper;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Employee a document points at.
 *
 * Not bound to a store document on purpose: the lists of the layer name their employee the same way,
 * whereas the old layer folded the same fields differently under a name of its own in each list.
 *
 * The login of the employee is left out: no list of the layer shows it, and a public token of the scope
 * would otherwise read it off every document of the portal. Adding a field later is cheap; taking one
 * back is not.
 */
#[MappedBy(UserMapper::class)]
class UserDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $id;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $name;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_LAST_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_LAST_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $lastName;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_SECOND_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_SECOND_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $secondName;

	/** Id of the avatar file. The file itself is not read: a list has no use for its sizes. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_PHOTO_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_USER_PHOTO_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $photoId;
}
