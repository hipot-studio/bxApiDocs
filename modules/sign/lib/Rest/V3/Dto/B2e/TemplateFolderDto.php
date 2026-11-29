<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Dto\B2e;

use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * A bundle of company templates the key owner may send documents by, one document per template.
 *
 * An item of sign.b2e.template.folder.tail leaves $templates unset, so the key is absent from its answer.
 */
final class TemplateFolderDto extends Dto
{
	#[Title('Bundle identifier to pass to sign.b2e.template.folder.get')]
	public int $id;

	#[Title('Bundle name')]
	public string $title;

	#[Title('CRM identifier of the company every template of the bundle sends documents on behalf of')]
	public int $companyId;

	#[Title('Name of the company every template of the bundle sends documents on behalf of')]
	public string $companyName;

	#[Title('Number of templates in the bundle')]
	public int $templateCount;

	/** @var DtoCollection<TemplateDto> */
	#[Title('Templates of the bundle in the form of sign.b2e.template.list, only in sign.b2e.template.folder.get')]
	#[ElementType(TemplateDto::class)]
	public DtoCollection $templates;
}
