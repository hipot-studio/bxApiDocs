<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Dto\B2e;

use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The answer of a write of the legal data: the codes of the written fields and never their values.
 */
class LegalProfileDto extends Dto
{
	#[Title('Identifier of the user whose legal fields are written')]
	public int $userId;

	#[Title('Codes of the written fields; the values are not returned')]
	public array $updated;
}
