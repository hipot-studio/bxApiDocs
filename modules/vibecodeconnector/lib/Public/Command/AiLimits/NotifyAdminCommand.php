<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\AiLimits;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Integration\Im\AiLimitsNotificationSender;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AdminNotificationPolicy;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AdminNotificationState;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\ResetAvailability;
use Bitrix\Vibecodeconnector\Internal\Service\Balance\AdminRecipientProvider;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsPageProvider;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsUrlProvider;

final class NotifyAdminCommand extends AbstractCommand
{
	public function __construct(
		private readonly string $requestId,
		private readonly AiLimitsPageProvider $pageProvider = new AiLimitsPageProvider(),
		private readonly AdminNotificationState $notificationState = new AdminNotificationState(),
		private readonly AdminRecipientProvider $recipients = new AdminRecipientProvider(),
		private readonly AiLimitsNotificationSender $sender = new AiLimitsNotificationSender(),
	)
	{
	}

	protected function execute(): Result
	{
		$result = new Result();
		if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di', $this->requestId) !== 1)
		{
			return $result->addError(new Error('Invalid request ID', 'BAD_PARAMS'));
		}
		try
		{
			$actorId = (int)CurrentUser::get()->getId();
			if ($actorId <= 0)
			{
				throw new AccessDeniedException();
			}
			$view = $this->pageProvider->companyPage();
			if (!(new AdminNotificationPolicy())->isAvailable($view))
			{
				throw new AccessDeniedException();
			}
		}
		catch (AccessDeniedException)
		{
			return $result->addError(new Error('Access denied', 'ACCESS_DENIED'));
		}

		try
		{
			if ($this->notificationState->getAvailableAt($actorId) === null)
			{
				$this->notifyAdmins($actorId, $view);
				$this->notificationState->markSent($actorId);
			}

			return $result->setData(['sent' => true]);
		}
		catch (\Throwable)
		{
			return $result->addError(new Error('Could not send notification', 'AI_LIMITS_NOTIFY_FAILED'));
		}
	}

	private function notifyAdmins(int $actorId, array $view): void
	{
		$recipientIds = $this->recipients->getAdminUserIds();
		$canReset = (new ResetAvailability())->canReset($view['availability'] ?? 'unavailable', $view['reset'] ?? null);
		$url = (new AiLimitsUrlProvider())->getCompanyUrl();
		$exhausted = $view['state'] === 'exhausted';
		$sent = false;
		foreach ($recipientIds as $recipientId)
		{
			try
			{
				if ($this->sender->send($actorId, $recipientId, $this->requestId, $exhausted, $canReset, $url))
				{
					$sent = true;
				}
			}
			catch (\Throwable)
			{
				// A delivery failure for one administrator must not stop the others.
				continue;
			}
		}

		if (!$sent)
		{
			throw new \RuntimeException('No administrator could be notified');
		}
	}
}
