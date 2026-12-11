<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template;

use Bitrix\Rest\V3\Exception\SkipWriteToLogException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use CRestServer;

class ReplicationParametersNotConfiguredException extends TemplateRestException implements SkipWriteToLogException
{
	protected const STATUS = CRestServer::STATUS_WRONG_REQUEST;

	protected function getMessagePhraseCode(): string
	{
		return 'TASKS_V2_REST_EXCEPTION_TEMPLATE_REPLICATION_PARAMETERS_NOT_CONFIGURED';
	}
}
