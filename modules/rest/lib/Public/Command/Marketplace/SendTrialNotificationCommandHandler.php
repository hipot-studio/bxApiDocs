<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Marketplace;

use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\Integration\Market\Label;
use Bitrix\Rest\Internal\Entity\Portal\MarketSubscription;
use Bitrix\Rest\Internal\Integration\Bitrix24\IntegratorProvider;
use Bitrix\Rest\Internal\Integration\Im\SystemNotificationSender;
use Bitrix\Rest\Internal\Integration\UI\CopilotService;
use Bitrix\Rest\Internal\Service\Marketplace\TrialNotificationService;
use Bitrix\Rest\Marketplace\Url;

class SendTrialNotificationCommandHandler
{
	private const RECENT_USER_LIMIT = 25;

	public function __construct(
		private readonly MarketSubscription $subscription = new MarketSubscription(),
		private readonly TrialNotificationService $notificationService = new TrialNotificationService(),
		private readonly SystemNotificationSender $notifier = new SystemNotificationSender(),
	)
	{
	}

	/**
	 * Sends the current trial notification to real admins and recently active users.
	 *
	 * @param SendTrialNotificationCommand $command
	 * @return void
	 */
	public function __invoke(SendTrialNotificationCommand $command): void
	{
		if (!$this->subscription->isTrial() || !$this->subscription->isActive())
		{
			return;
		}
		$finalDate = $this->subscription->getFinalDateTimestamp();
		$isReminder = $command->type === SendTrialNotificationCommand::REMINDER;
		if ($finalDate === null || (!$isReminder && $this->notificationService->wasActivationSent()))
		{
			return;
		}
		if (!$isReminder)
		{
			$this->notificationService->markActivationSent();
			$this->notificationService->scheduleReminder($finalDate);
		}
		if (!$this->notifier->isAvailable())
		{
			return;
		}
		$renamedMarket = $this->isRenamedMarket();
		$suffix = $renamedMarket ? 'COPILOT_MARKETPLACE' : 'MARKETPLACE';
		$messageCode = 'REST_MARKET_TRIAL_NOTIFICATION_' . ($isReminder ? 'REMINDER_' : 'ACTIVATION_') . $suffix;
		$replacements = [
			'#COPILOT_NAME#' => $renamedMarket ? $this->getCopilotName() : '',
			'#BUY_URL#' => $isReminder ? $this->getBuyUrl() : '',
			'#DETAIL_URL#' => 'https://helpdesk.bitrix24.ru/open/19411366/',
		];
		if ($isReminder && $replacements['#BUY_URL#'] === '')
		{
			return;
		}
		$recipientIds = array_merge($this->fetchActiveRealAdminIds(), $this->fetchRecentlyActiveUserIds());
		if ($recipientIds === [])
		{
			return;
		}
		foreach (array_unique($recipientIds) as $recipientId)
		{
			$this->notifier->send(
				(int)$recipientId,
				$isReminder ? 'market_trial_reminder' : 'market_trial_activation',
				static function (?string $languageId = null) use ($messageCode, $replacements): string {
					$languageId = trim((string)$languageId);

					return (string)Loc::getMessage($messageCode, $replacements, $languageId !== '' ? $languageId : null);
				},
			);
		}
	}

	protected function fetchActiveRealAdminIds(): array
	{
		$adminIds = $this->fetchUserIds(
			['ACTIVE' => 'Y', 'IS_REAL_USER' => 'Y', 'GROUPS_ID' => [1]],
			['FIELDS' => ['ID']],
		);

		return array_values(array_diff($adminIds, $this->getIntegratorIds()));
	}

	protected function fetchRecentlyActiveUserIds(): array
	{
		return $this->fetchUserIds(
			['ACTIVE' => 'Y', 'IS_REAL_USER' => 'Y'],
			['FIELDS' => ['ID'], 'NAV_PARAMS' => ['nTopCount' => self::RECENT_USER_LIMIT]],
			'LAST_ACTIVITY_DATE',
			'DESC',
		);
	}

	protected function fetchUserIds(
		array $filter,
		array $parameters,
		string $sort = 'ID',
		string $order = 'ASC',
	): array
	{
		$users = \CUser::GetList($sort, $order, $filter, $parameters);
		$ids = [];
		while ($user = $users->Fetch())
		{
			$ids[] = (int)$user['ID'];
		}

		return $ids;
	}

	protected function getIntegratorIds(): array
	{
		return (new IntegratorProvider())->getIds();
	}

	protected function isRenamedMarket(): bool
	{
		return Label::isRenamedMarket();
	}

	protected function getCopilotName(): string
	{
		return CopilotService::getName();
	}

	protected function getBuyUrl(): string
	{
		return trim(Url::getSubscriptionBuyUrl());
	}
}
