<?php

namespace Bitrix\AI\SharePrompt\Components\Grid\Row\Action;

use Bitrix\AI\SharePrompt\Events\Enums\Status;
use Bitrix\AI\SharePrompt\Events\BaseAnalyticEvent;
use Bitrix\AI\Exception\ErrorCollectionException;
use Bitrix\AI\SharePrompt\Service\PromptAuthorship;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Grid\Row\Action\BaseAction;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Error;

abstract class BaseGridAction extends BaseAction
{
	protected BaseAnalyticEvent $event;

	public function processRequest(HttpRequest $request): ?Result
	{
		try
		{
			$result = $this->processRequestAction($request);
			if ($result)
			{
				$isSuccess = $result->isSuccess();
				$this->sendEvent($isSuccess);

				if (!$isSuccess)
				{
					return $result;
				}
			}

			return null;
		}
		catch (ErrorCollectionException $collectionException)
		{
			$this->logErrorFromCollection($collectionException);
			$this->sendEvent(false);

			return (new Result())
				->addError(
					new Error(Loc::getMessage('AI_COMPONENT_GRID_SHARE_PROMPT_ERROR_IN_ACTION'))
				);
		}
	}

	protected function sendEvent(bool $isSuccess): void
	{
		if (empty($this->event))
		{
			return;
		}
		$userId = (int)$this->getCurrentUser()->getId();

		if ($isSuccess)
		{
			$this->event->send(Status::SUCCESS, $userId);

			return;
		}

		$this->event->send(Status::ERROR, $userId);
	}

	protected function logErrorFromCollection(ErrorCollectionException $collectionException): void
	{
		$errors = [];
		foreach ($collectionException->getCollection() as $error)
		{
			if ($error instanceof Error)
			{
				$errors[] = $error->getMessage();
			}
		}

		$this->log(implode('; ', $errors));
	}

	public function processRequestAction(HttpRequest $request): ?Result
	{
		return null;
	}

	protected function isPromptEditable(array $rawFields): bool
	{
		return PromptAuthorship::canChange(
			(int)($rawFields['AUTHOR_ID'] ?? 0),
			(int)$this->getCurrentUser()->getId(),
		);
	}

	protected function getCurrentUser(): CurrentUser
	{
		return CurrentUser::get();
	}

	protected function log(string $message): void
	{
		AddMessage2Log($message);
	}
}
