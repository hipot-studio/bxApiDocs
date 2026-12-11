<?php

namespace Bitrix\Rest\V3\Schema;

use Bitrix\Main\SystemException;

/**
 * Log record of a module or controller that was left out of the REST V3 schema; the cause is kept as previous.
 */
final class SchemaIsolationException extends SystemException
{
	public const STAGE_CONFIGURATION = 'configuration';

	public const STAGE_MODULE = 'module';

	public const STAGE_SCHEMA_PROVIDER = 'schemaProvider';

	public const STAGE_CONTROLLER = 'controller';

	public const STAGE_EVENT_PROVIDER = 'eventProvider';

	public const STAGE_DTO_PREPARATION = 'dtoPreparation';

	public const STAGE_DOCUMENTATION = 'documentation';

	public function __construct(
		private readonly string $moduleId,
		private readonly string $stage,
		private readonly ?string $sourceClass,
		\Throwable $previous,
	)
	{
		$message = sprintf('REST V3 schema skipped module "%s" at stage "%s"', $moduleId, $stage);
		if ($sourceClass !== null)
		{
			$message .= sprintf(' (class "%s")', $sourceClass);
		}

		parent::__construct($message, 0, '', 0, $previous);
	}

	public function getModuleId(): string
	{
		return $this->moduleId;
	}

	public function getStage(): string
	{
		return $this->stage;
	}

	public function getSourceClass(): ?string
	{
		return $this->sourceClass;
	}
}
