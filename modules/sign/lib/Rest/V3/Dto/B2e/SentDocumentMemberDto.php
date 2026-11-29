<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Dto\B2e;

use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * A member of a sent document, as sign.b2e.document.get reports it.
 */
final class SentDocumentMemberDto extends Dto
{
	#[Title('Member identifier')]
	public string $uid;

	#[Title('Member role: signer, assignee, reviewer or editor')]
	public string $role;

	#[Title('Number of the document party the member belongs to')]
	public int $party;

	#[Title('Person behind the member')]
	public SentDocumentMemberUserDto $user;

	#[Title('Signing state of the member')]
	public SentDocumentStateDto $state;
}
