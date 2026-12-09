<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Controller\VibecodePort\Catalog\Item;

use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Engine\Response;
use Bitrix\Vibecodeconnector\Infrastructure\Controller\VibecodePort\Base;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Release\ReleaseService;
use Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\Event\SendCatalogItemEventCommand;

class Event extends Base
{
	public function sendAction(
		int $catalogItemId = 0,
		string $idempotencyKey = '',
		string $data = '',
	): Response\AjaxJson
	{
		$log = Application::getInstance()->getExceptionHandler();
		try
		{
			$result = (new SendCatalogItemEventCommand(
				(string)($this->incomingServerIss ?? ''),
				$catalogItemId,
				$idempotencyKey,
				$data,
			))->run();
		}
		catch (\Throwable $exception)
		{
			$log->writeToLog($exception, ExceptionHandlerLog::CAUGHT_EXCEPTION);

			return Response\AjaxJson::createSuccess([
				'status' => ReleaseService::STATUS_RETRYABLE,
				'code' => 'START_FAILED',
				'message' => 'The processes have not been started',
			]);
		}

		foreach ($result->getErrors() as $error)
		{
			$log->writeToLog(
				new \RuntimeException($error->getMessage(), 0, $error->getCustomData()),
				ExceptionHandlerLog::CAUGHT_EXCEPTION,
			);
		}

		return Response\AjaxJson::createSuccess($result->getData());
	}
}
