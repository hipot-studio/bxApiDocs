<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template;

use Bitrix\Rest\V3\Exception\SkipWriteToLogException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use CRestServer;

class FieldNotSupportedException extends TemplateRestException implements SkipWriteToLogException
{
	protected const STATUS = CRestServer::STATUS_WRONG_REQUEST;

	public function __construct(
		protected string $field,
	)
	{
		parent::__construct();
	}

	protected function getMessagePhraseCode(): string
	{
		return 'TASKS_V2_REST_EXCEPTION_TEMPLATE_FIELD_NOT_SUPPORTED';
	}

	protected function getMessagePhraseReplacement(): ?array
	{
		return [
			'#FIELD#' => $this->field,
		];
	}
}
