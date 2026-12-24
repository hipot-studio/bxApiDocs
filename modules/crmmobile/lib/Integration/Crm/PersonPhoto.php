<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Integration\Crm;

use Bitrix\Crm\Field;
use Bitrix\Crm\Service\FileUploader;

final class PersonPhoto
{
	public static function isSupported(): bool
	{
		// @phpstan-ignore function.alreadyNarrowedType (the CRM of the portal may predate the native photo bridge)
		return method_exists(FileUploader::class, 'adoptNativePhoto');
	}

	public static function isDiskManaged(Field $field): bool
	{
		return $field instanceof Field\Photo
			// @phpstan-ignore function.alreadyNarrowedType (the CRM of the portal may predate managed photos)
			&& method_exists($field, 'isDiskManaged')
			&& $field->isDiskManaged();
	}
}
