<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Controller\Cowork;

use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\ConnectFailedException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\CoworkException;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\CoworkConnectService;

class Connector extends Controller
{
	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Csrf(),
		];
	}

	public function connectAction(CurrentUser $currentUser, string $expectedBaseUrl = ''): AjaxJson
	{
		try
		{
			$this->connect($currentUser, $expectedBaseUrl);
		}
		catch (CoworkException $exception)
		{
			return $this->failure($exception);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $this->failure(new ConnectFailedException($exception));
		}

		return AjaxJson::createSuccess();
	}

	protected function connect(CurrentUser $currentUser, string $expectedBaseUrl): void
	{
		ServiceLocator::getInstance()->get(CoworkConnectService::class)->connect($currentUser, $expectedBaseUrl);
	}

	private function failure(CoworkException $exception): AjaxJson
	{
		return AjaxJson::createError(
			new ErrorCollection([new Error($exception->getMessage(), $exception->getErrorCode())]),
		);
	}
}
