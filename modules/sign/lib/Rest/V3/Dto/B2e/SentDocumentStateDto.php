<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Dto\B2e;

use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The state of a sent document or of its member, as sign.b2e.document.get reports it.
 */
final class SentDocumentStateDto extends Dto
{
	#[Title('State code - branch on it, not on the name')]
	public string $code;

	#[Title('State name in the language of the answer')]
	public string $name;
}
