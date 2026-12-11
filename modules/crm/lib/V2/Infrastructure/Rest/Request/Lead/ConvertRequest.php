<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Lead;

use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * `crm.lead.convert`: the lead, the entities to create or link and the values that override the mapped ones.
 *
 * The values are parsed by the controller: `entityTypeIds` and `fields` are checked against the targets,
 * `fields.<deal|contact|company>` against the DTO of `crm.<entity>.add`.
 */
final class ConvertRequest extends Request
{
	#[PositiveNumber]
	public int $id;

	/** @var int[]|null deal, contact and/or company; none - the scheme of the conversion settings */
	public ?array $entityTypeIds = null;

	public ?int $categoryId = null;

	public ?int $contactId = null;

	public ?int $companyId = null;

	/** @var array<string, array<string, mixed>>|null target code => fields in the format of its add method */
	public ?array $fields = null;

	/** create | skip */
	public ?string $userFieldsSync = null;
}
