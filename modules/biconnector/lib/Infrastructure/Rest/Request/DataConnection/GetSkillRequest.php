<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection;

use Bitrix\Rest\V3\Interaction\Request\Request;

final class GetSkillRequest extends Request
{
	public ?string $section = null;

	public string $language;
}
