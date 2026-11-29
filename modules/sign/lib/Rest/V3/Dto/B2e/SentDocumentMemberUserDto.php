<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Dto\B2e;

use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The person behind a member of a sent document.
 */
final class SentDocumentMemberUserDto extends Dto
{
	#[Title('Employee code in the HR integration, null when the member has no employee there')]
	public ?string $employeeCode = null;

	#[Title('Employee identifier in the HR integration, null when the member has no employee there')]
	public ?int $employeeId = null;

	#[Title('Portal user identifier')]
	public ?int $userId = null;
}
