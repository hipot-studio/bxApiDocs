<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Facade;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;
use Bitrix\Main\Result;

class AnswerVersions extends Controller
{
	private Facade\AnswerVersions $facade;

	public function __construct(?Request $request = null, ?Facade\AnswerVersions $facade = null)
	{
		parent::__construct($request);
		$this->facade = $facade ?? ServiceLocator::getInstance()->get(Facade\AnswerVersions::class);
	}

	protected function getDefaultPreFilters(): array
	{
		return [...parent::getDefaultPreFilters(), new ActionFilter\CloseSession()];
	}

	public function configureActions(): array
	{
		$actions = [];
		foreach (['get', 'select', 'regenerate'] as $action)
		{
			$actions[$action] = [
				'-prefilters' => [ActionFilter\HttpMethod::class],
				'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
			];
		}

		return $actions;
	}

	public function getAction($chatId, $messageIds): ?array
	{
		$userId = $this->currentUserId();
		if ($userId === null)
		{
			return null;
		}
		$chatId = $this->positiveInt($chatId);
		if ($chatId === null || !is_array($messageIds))
		{
			return $this->reject('INVALID_ARGUMENT');
		}
		foreach ($messageIds as &$id)
		{
			$id = $this->positiveInt($id);
			if ($id === null)
			{
				return $this->reject('INVALID_ARGUMENT');
			}
		}
		unset($id);

		return $this->respond($this->facade->get($userId, $chatId, $messageIds));
	}

	public function selectAction($triggerMessageId, $version, $expectedRevision): ?array
	{
		$userId = $this->currentUserId();
		if ($userId === null)
		{
			return null;
		}
		$triggerMessageId = $this->positiveInt($triggerMessageId);
		$version = $this->positiveInt($version);
		$expectedRevision = $this->positiveInt($expectedRevision);
		if ($triggerMessageId === null || $expectedRevision === null)
		{
			return $this->reject('INVALID_ARGUMENT');
		}
		if (!in_array($version, [1, 2], true))
		{
			return $this->reject('INVALID_VERSION');
		}

		return $this->respond($this->facade->select($userId, $triggerMessageId, $version, $expectedRevision));
	}

	public function regenerateAction(
		$answerMessageId,
		$expectedRevision = null,
		$clientCapability = '',
	): ?array
	{
		$userId = $this->currentUserId();
		if ($userId === null)
		{
			return null;
		}
		$answerMessageId = $this->positiveInt($answerMessageId);
		$revision = $expectedRevision === null ? null : $this->positiveInt($expectedRevision);
		if ($answerMessageId === null || ($expectedRevision !== null && $revision === null))
		{
			return $this->reject('INVALID_ARGUMENT');
		}
		if (!is_string($clientCapability))
		{
			return $this->reject('CLIENT_UNSUPPORTED');
		}

		return $this->respond($this->facade->regenerate($userId, $answerMessageId, $revision, $clientCapability));
	}

	private function currentUserId(): ?int
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if ($userId <= 0)
		{
			$this->reject('ACCESS_DENIED');

			return null;
		}

		return $userId;
	}

	private function positiveInt(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value) === 1)
		{
			$value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		}

		return is_int($value) && $value > 0 ? $value : null;
	}

	private function respond(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$this->addLocalizedError((string)$error->getCode(), $error->getCustomData());
			}

			return null;
		}

		return $result->getData();
	}

	private function reject(string $code): ?array
	{
		$this->addLocalizedError($code);

		return null;
	}

	private function addLocalizedError(string $code, mixed $customData = null): void
	{
		Loc::loadMessages(__FILE__);
		$message = Loc::getMessage('AIASSISTANT_ANSWER_VERSIONS_' . $code)
			?? Loc::getMessage('AIASSISTANT_ANSWER_VERSIONS_STATE_UNAVAILABLE')
			?? 'Answer version request failed.';
		$this->addError(new Error($message, $code, $customData));
	}
}
