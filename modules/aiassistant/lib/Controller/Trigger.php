<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Service\Exception\AccessDeniedException;
use Bitrix\AiAssistant\Trigger\Service\Exception\ExistingMessageSendFailedException;
use Bitrix\AiAssistant\Trigger\Service\Exception\InvalidRequestException;
use Bitrix\AiAssistant\Trigger\Service\Exception\InitialMessageSendFailedException;
use Bitrix\AiAssistant\Trigger\Service\Exception\TriggerInactiveException;
use Bitrix\AiAssistant\Trigger\Service\Exception\TriggerNotFoundException;
use Bitrix\AiAssistant\Trigger\Service\TriggerExecutor;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;

final class Trigger extends Controller
{
	private TriggerExecutor $executor;

	public function __construct(?TriggerExecutor $executor = null)
	{
		parent::__construct();
		$this->executor = $executor ?? ServiceLocator::getInstance()->get(TriggerExecutor::class);
	}

	public function executeAction(
		string $triggerCode,
		?string $entityId = null,
		?array $context = null,
	): ?array {
		try
		{
			$result = $this->executor->execute(
				triggerCode: $triggerCode,
				userId: (int)CurrentUser::get()->getId(),
				entityId: $entityId,
				context: ChatContextDto::fromArray($context ?? []),
			);

			return [
				'chatId' => $result->chatId,
				'isNew' => $result->isNew,
			];
		}
		catch (TriggerNotFoundException $e)
		{
			$this->addError(new Error($e->getMessage(), 'trigger_not_found'));
		}
		catch (TriggerInactiveException $e)
		{
			$this->addError(new Error($e->getMessage(), 'trigger_inactive'));
		}
		catch (AccessDeniedException $e)
		{
			$this->addError(new Error($e->getMessage(), 'forbidden_for_user'));
		}
		catch (InvalidRequestException $e)
		{
			$this->addError(new Error($e->getMessage(), $e->getErrorCode()));
		}
		catch (InitialMessageSendFailedException|ExistingMessageSendFailedException $e)
		{
			$this->addError(new Error($e->getMessage(), $e->getErrorCode()));
		}

		return null;
	}

	public function markClosedAction(string $triggerCode): ?array
	{
		try
		{
			$this->executor->markClosedByUser($triggerCode, (int)CurrentUser::get()->getId());

			return ['ok' => true];
		}
		catch (TriggerNotFoundException $e)
		{
			$this->addError(new Error($e->getMessage(), 'trigger_not_found'));

			return null;
		}
	}

	public function markClosedByProgressIdAction(int $triggerProgressId): ?array
	{
		try
		{
			$this->executor->markClosedByProgressId($triggerProgressId, (int)CurrentUser::get()->getId());

			return ['ok' => true];
		}
		catch (TriggerNotFoundException $e)
		{
			$this->addError(new Error($e->getMessage(), 'trigger_not_found'));

			return null;
		}
	}
}
