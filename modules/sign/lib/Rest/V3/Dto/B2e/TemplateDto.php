<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Dto\B2e;

use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * A company template the key owner may send a document by: an item of sign.b2e.template.list.
 */
final class TemplateDto extends Dto
{
	#[Title('Template identifier to pass to sign.b2e.template.send')]
	public string $uid;

	#[Title('Template name')]
	public string $title;

	#[Title('CRM identifier of the company the document is sent on behalf of, null when the template names none')]
	public ?int $companyId = null;

	#[Title('Name of the company the document is sent on behalf of, null when the template names none')]
	public ?string $companyName = null;

	#[Title('Code of the regional document type, null when the template has none')]
	public ?string $regionDocumentType = null;
}
