<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto\AiLimits;

final class AiLimitsView
{
	public const EMPTY_PRESENTATION = [
		'proMonthlyPrice' => null,
		'proLimitMultiplier' => null,
		'nextChargeAt' => null,
		'nextChargeAmount' => null,
		'previousTier' => null,
		'balance' => null,
		'seatsCost30Days' => null,
		'billingActualAt' => null,
		'balanceActualAt' => null,
	];

	public function __construct(
		public readonly string $scope,
		public readonly string $availability,
		public readonly ?string $actualAt = null,
		public readonly ?int $version = null,
		public readonly ?string $tier = null,
		public readonly ?array $personalContext = null,
		public readonly ?array $subscription = null,
		public readonly array $windows = [],
		public readonly string $state = 'unavailable',
		public readonly ?string $recoveryAt = null,
		public readonly ?string $recoveryWindowId = null,
		public readonly ?array $reset = null,
		public readonly array $actions = ['reset' => false, 'purchase' => false, 'request' => false, 'manage' => false],
		public readonly array $links = [
			'purchase' => null, 'upgrade' => null, 'manage' => null, 'topup' => null, 'settings' => null,
		],
		public readonly array $presentation = self::EMPTY_PRESENTATION,
		public readonly array $ui = [
			'eligible' => false,
			'isAdmin' => false,
			'canPay' => false,
			'canViewBalance' => false,
			'canManage' => false,
			'canConfigure' => false,
			'onboarding' => ['eligible' => false, 'seen' => null],
		],
		public readonly ?string $receivedAt = null,
		public readonly ?string $refreshStatus = null,
		public readonly ?array $displayTier = null,
	)
	{
		if (!in_array($scope, ['personal', 'company'], true))
		{
			throw new \InvalidArgumentException('Invalid AI limits scope.');
		}
	}

	public static function fromProjection(array $fields): self
	{
		$fields['presentation'] = array_replace(self::EMPTY_PRESENTATION, $fields['presentation'] ?? []);

		return new self(...$fields);
	}

	public function withPageContext(array $actions, array $links, array $presentation, array $ui): self
	{
		return new self(
			scope: $this->scope,
			availability: $this->availability,
			actualAt: $this->actualAt,
			receivedAt: $this->receivedAt,
			version: $this->version,
			tier: $this->tier,
			personalContext: $this->personalContext,
			subscription: $this->subscription,
			windows: $this->windows,
			state: $this->state,
			recoveryAt: $this->recoveryAt,
			recoveryWindowId: $this->recoveryWindowId,
			reset: $this->reset,
			actions: $actions,
			links: $links,
			presentation: $presentation,
			ui: $ui,
			refreshStatus: $this->refreshStatus,
			displayTier: $this->displayTier,
		);
	}

	public function toArray(): array
	{
		return [
			'scope' => $this->scope,
			'availability' => $this->availability,
			'actualAt' => $this->actualAt,
			'receivedAt' => $this->receivedAt,
			'version' => $this->version,
			'tier' => $this->tier,
			'personalContext' => $this->personalContext,
			'subscription' => $this->subscription,
			'windows' => $this->windows,
			'state' => $this->state,
			'recoveryAt' => $this->recoveryAt,
			'recoveryWindowId' => $this->recoveryWindowId,
			'reset' => $this->reset,
			'actions' => $this->actions,
			'links' => $this->links,
			'presentation' => $this->presentation,
			'ui' => $this->ui,
		]
			+ ($this->refreshStatus !== null ? ['refreshStatus' => $this->refreshStatus] : [])
			+ ($this->displayTier !== null ? ['displayTier' => $this->displayTier] : [])
		;
	}
}
