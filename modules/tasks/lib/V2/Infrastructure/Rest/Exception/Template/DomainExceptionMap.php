<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template;

use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\CheckList\ItemCycleException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;

class DomainExceptionMap
{
	private const MAP = [
		'TEMPLATE_NOT_FOUND' => NotFoundException::class,
		'CHECKLIST_ITEM_NOT_FOUND' => NotFoundException::class,
		'CHECKLIST_ITEM_FOREIGN_ENTITY' => NotFoundException::class,
		'CHECKLIST_ITEM_CYCLE' => ItemCycleException::class,
		'CHECKLIST_MERGE_FAILED' => OperationFailedException::class,
		'ATTACHMENT_UPLOAD_FAILED' => OperationFailedException::class,
		'TEMPLATE_RELATION_CONFLICT' => RelationConflictException::class,
		'TEMPLATE_REPLICATION_PARAMETERS_NOT_CONFIGURED' => ReplicationParametersNotConfiguredException::class,
	];

	/**
	 * @return class-string<TemplateRestException>|null
	 */
	public static function resolve(int|string $code): ?string
	{
		return self::MAP[$code] ?? null;
	}
}
