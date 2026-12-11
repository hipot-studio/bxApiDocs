<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template;

use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use CRestServer;

class OperationFailedException extends TemplateRestException
{
	protected const STATUS = CRestServer::STATUS_INTERNAL;

	public function __construct()
	{
		parent::__construct();
	}

	protected function getMessagePhraseCode(): string
	{
		return 'TASKS_V2_REST_EXCEPTION_TEMPLATE_OPERATION_FAILED';
	}
}
