<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template;

use Bitrix\Rest\V3\Exception\SkipWriteToLogException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use CRestServer;

class NotFoundException extends TemplateRestException implements SkipWriteToLogException
{
	protected const STATUS = CRestServer::STATUS_NOT_FOUND;

	public function __construct(
		protected int|string $id,
	)
	{
		parent::__construct();
	}

	protected function getMessagePhraseCode(): string
	{
		return 'TASKS_V2_REST_EXCEPTION_TEMPLATE_NOT_FOUND';
	}

	protected function getMessagePhraseReplacement(): ?array
	{
		return [
			'#ID#' => $this->id,
		];
	}
}
