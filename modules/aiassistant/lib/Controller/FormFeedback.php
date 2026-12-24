<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\FormFeedbackDto;
use Bitrix\AiAssistant\Core\Dto\FormFeedbackScoreDto;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\FormFeedback\FormFeedbackRateLimiter;
use Bitrix\AiAssistant\Core\Service\FormFeedback\FormFeedbackScoreService;
use Bitrix\AiAssistant\Core\Service\FormFeedback\FormFeedbackValuesSanitizer;
use Bitrix\AiAssistant\Core\Service\MessageFeedback\LangfuseTraceId;
use Bitrix\AiAssistant\Core\Service\MessageFeedback\MessageVoteService;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Validation\Engine\AutoWire\ValidationParameter;

class FormFeedback extends Controller
{
	public function submitAction(FormFeedbackDto $dto): ?array
	{
		if (!Feature::getInstance()->isFormFeedbackEnabled())
		{
			$this->addError(new Error('Form feedback is disabled', 'disabled'));

			return null;
		}

		$userId = $this->resolveCurrentUserId();
		if (!$this->getRateLimiter()->allow($userId))
		{
			$this->addError(new Error('Too many requests', 'throttled'));

			return null;
		}

		$values = $this->getValuesSanitizer()->sanitize($dto->values);
		if ($values === null || $values === [])
		{
			$this->addError(new Error('Form values exceed allowed limits', 'invalid_values'));

			return null;
		}

		$authorId = $this->resolveAccessibleMessageAuthorId($dto->messageId, $dto->chatId, $userId);
		if ($authorId === null)
		{
			$this->addError(new Error('Message is not accessible', 'access'));

			return null;
		}

		if (!$this->isAiBotAuthor($authorId))
		{
			$this->addError(new Error('Message author is not an AI bot', 'not_bot_message'));

			return null;
		}

		$traceId = $this->getMessageParamsRepository()->getMessageParams($dto->messageId)[LangfuseTraceId::PARAM_NAME] ?? null;
		if (!LangfuseTraceId::isValid($traceId))
		{
			$this->addError(new Error('Trace is not available for the message', 'no_trace'));

			return null;
		}

		$this->getFormFeedbackScoreService()->schedule(new FormFeedbackScoreDto(
			traceId: $traceId,
			messageId: $dto->messageId,
			resultId: $dto->resultId,
			formId: $dto->formId,
			formSec: $dto->formSec,
			values: $values,
			userId: $userId,
		));

		return ['accepted' => true];
	}

	public function getAutoWiredParameters(): array
	{
		return [
			new ValidationParameter(
				FormFeedbackDto::class,
				function (): FormFeedbackDto {
					return FormFeedbackDto::createFromRequest($this->getRequest());
				}
			),
		];
	}

	protected function resolveCurrentUserId(): int
	{
		return User::getCurrentUserId();
	}

	protected function resolveAccessibleMessageAuthorId(int $messageId, int $chatId, int $userId): ?int
	{
		if ($userId <= 0 || $messageId <= 0 || $chatId <= 0 || !Loader::includeModule('im'))
		{
			return null;
		}

		$message = new \Bitrix\Im\V2\Message($messageId);
		if ((int)$message->getId() <= 0 || !$message->checkAccess($userId)->isSuccess())
		{
			return null;
		}

		if ((int)$message->getChatId() !== $chatId)
		{
			return null;
		}

		$authorId = (int)$message->getAuthorId();

		return $authorId > 0 ? $authorId : null;
	}

	protected function isAiBotAuthor(int $authorId): bool
	{
		return MessageVoteService::resolveBotCode($authorId) !== null;
	}

	protected function getRateLimiter(): FormFeedbackRateLimiter
	{
		return new FormFeedbackRateLimiter();
	}

	protected function getValuesSanitizer(): FormFeedbackValuesSanitizer
	{
		return new FormFeedbackValuesSanitizer();
	}

	protected function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	protected function getFormFeedbackScoreService(): FormFeedbackScoreService
	{
		return ServiceLocator::getInstance()->get(FormFeedbackScoreService::class);
	}
}
