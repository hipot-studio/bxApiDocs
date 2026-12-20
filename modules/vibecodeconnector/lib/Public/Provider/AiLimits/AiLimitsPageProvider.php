<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider\AiLimits;

use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Integration\Intranet\CompanySubscriptionProvider;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AdminNotificationPolicy;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AdminNotificationState;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\OnboardingState;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\ResetAvailability;
use Bitrix\Vibecodeconnector\Internal\Service\Balance\PurchaseUrlProvider;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\AiLimitsView;
use Bitrix\Vibecodeconnector\Public\Provider\VibeBalanceProvider;
use Bitrix\Vibecodeconnector\Public\Service\AiLimits\AiLimitsAccessService;

class AiLimitsPageProvider
{
	public function __construct(
		private readonly OnboardingState $onboardingState = new OnboardingState(),
		private readonly AiLimitsAccessService $accessService = new AiLimitsAccessService(),
		private readonly AiLimitsViewProvider $viewProvider = new AiLimitsViewProvider(),
		private readonly VibeBalanceProvider $balanceProvider = new VibeBalanceProvider(),
		private readonly CompanySubscriptionProvider $subscriptionProvider = new CompanySubscriptionProvider(),
	)
	{
	}

	protected function view(int $actor, string $scope, bool $refresh = false): AiLimitsView
	{
		return $scope === 'personal'
			? $this->viewProvider->forCurrentUser($actor, $refresh)
			: $this->viewProvider->forCompany($actor, $refresh);
	}

	protected function balance(): array
	{
		return $this->balanceProvider->getForCurrentUser()->toArray();
	}

	protected function companyBilling(): array
	{
		$billing = $this->subscriptionProvider->getForCurrentUser();
		$billing['vibeBalance'] = ['isAvailable' => false];
		try
		{
			if ($this->balanceProvider->canViewBalance())
			{
				$billing['vibeBalance'] = $this->balance();
			}
		}
		catch (\Throwable)
		{
			// Balance failure must not hide the subscription actions.
		}

		return $billing;
	}

	protected function onboardingSeen(int $actor): ?bool
	{
		return $this->onboardingState->read($actor);
	}

	public function personal(bool $refresh = false): AiLimitsView
	{
		return $this->load($this->accessService->authorizePersonal(), refresh: $refresh);
	}

	public function company(): AiLimitsView
	{
		return $this->load($this->accessService->authorizeCompany());
	}

	public function companyPage(bool $refresh = false): array
	{
		$access = $this->accessService->authorizeCompany();
		$view = $this->load($access, false, $refresh)->toArray();
		try
		{
			$view['companyBilling'] = $this->companyBilling();
		}
		catch (\Throwable)
		{
			// Billing must not prevent reading independent AI quotas.
			$view['companyBilling'] = null;
		}

		$view['adminNotification'] = null;
		if ((new AdminNotificationPolicy())->isAvailable($view))
		{
			try
			{
				$availableAt = (new AdminNotificationState())->getAvailableAt($access['actorId']);
				$view['adminNotification'] = [
					'sent' => $availableAt !== null,
					'requestId' => null,
					'availableAt' => $availableAt === null ? null : DateTime::createFromTimestamp($availableAt)
						->setTimeZone(new \DateTimeZone('UTC'))->format('c'),
				];
				$view['actions']['request'] = $availableAt === null;
			}
			catch (\Throwable)
			{
				// Notification storage must not prevent reading quotas or billing.
			}
		}

		return $view;
	}

	private function load(array $access, bool $withBalance = true, bool $refresh = false): AiLimitsView
	{
		$scope = $access['scope'];
		$view = $this->view($access['actorId'], $scope, $refresh);
		$isAdmin = ($access['isAdmin'] ?? false) === true;
		$canViewBalance = $scope === 'company' && $isAdmin;
		$charge = $scope === 'personal' && $view->availability === 'fresh'
			? array_intersect_key($view->presentation, array_flip(['nextChargeAt', 'billingActualAt']))
			: []
		;
		$presentation = array_replace(AiLimitsView::EMPTY_PRESENTATION, $charge);
		$links = ['purchase' => null, 'upgrade' => null, 'manage' => null, 'topup' => null, 'settings' => null];
		$actions = [
			'reset' => ($scope === 'personal' || $isAdmin)
				&& (new ResetAvailability())->canReset($view->availability, $view->reset),
			'purchase' => false, 'request' => false, 'manage' => false,
		];
		$ui = [
			'eligible' => true,
			'isAdmin' => $isAdmin,
			'canPay' => ($access['canPay'] ?? false) === true,
			'canViewBalance' => $canViewBalance,
			'canManage' => false,
			'canConfigure' => false,
			'onboarding' => [
				'eligible' => $canViewBalance,
				'seen' => $canViewBalance ? $this->onboardingSeen($access['actorId']) : null,
			],
		];
		if ($canViewBalance && $withBalance)
		{
			$this->addBalance($presentation, $links);
		}

		return $view->withPageContext($actions, $links, $presentation, $ui);
	}

	private function addBalance(array &$presentation, array &$links): void
	{
		try
		{
			$balance = $this->balance();
			$amount = $balance['balance'] ?? null;
			$fetchedAt = $balance['lastFetchedAt'] ?? null;
			$now = (new DateTime())->getTimestamp();
			if (
				($balance['isAvailable'] ?? false) !== true
				|| !is_string($amount)
				|| preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $amount) !== 1
				|| !is_int($fetchedAt)
				|| $fetchedAt <= 0
				|| $fetchedAt > $now
				|| $now - $fetchedAt > 300
			)
			{
				return;
			}
			$presentation['balance'] = ['amount' => $amount, 'unit' => 'VIBE'];
			$presentation['balanceActualAt'] = DateTime::createFromTimestamp($fetchedAt)
				->setTimeZone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
			$purchaseUrl = $balance['purchaseUrl'] ?? null;
			if (
				($balance['action'] ?? null) === 'purchase'
				&& is_string($purchaseUrl)
				&& $purchaseUrl === (new PurchaseUrlProvider())->getUrl()
			)
			{
				$links['topup'] = $purchaseUrl;
			}
		}
		catch (\Throwable)
		{
			// Balance is independent of the limits snapshot and must not prevent its display.
		}
	}
}
