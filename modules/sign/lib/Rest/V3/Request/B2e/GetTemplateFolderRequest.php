<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Request\B2e;

use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Sign\Rest\V3\Request\SignRestRequest;

/**
 * Input of sign.b2e.template.folder.get: the bundle identifier only, so select is refused
 * instead of being silently ignored.
 */
final class GetTemplateFolderRequest extends SignRestRequest
{
	#[PositiveNumber]
	public int $id;
}
