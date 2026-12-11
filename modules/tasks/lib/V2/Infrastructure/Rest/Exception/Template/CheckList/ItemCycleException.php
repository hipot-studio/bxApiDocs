<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\CheckList;

use Bitrix\Rest\V3\Exception\SkipWriteToLogException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use CRestServer;

class ItemCycleException extends TemplateRestException implements SkipWriteToLogException
{
	protected const STATUS = CRestServer::STATUS_WRONG_REQUEST;

	public function __construct(
		protected int|string $id,
		protected int|string $parentId,
	)
	{
		parent::__construct();
	}

	protected function getMessagePhraseCode(): string
	{
		return 'TASKS_V2_REST_EXCEPTION_TEMPLATE_CHECKLIST_ITEM_CYCLE';
	}

	protected function getMessagePhraseReplacement(): ?array
	{
		return [
			'#ID#' => $this->id,
			'#PARENT_ID#' => $this->parentId,
		];
	}
}
