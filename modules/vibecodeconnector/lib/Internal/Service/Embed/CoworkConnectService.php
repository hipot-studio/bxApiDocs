<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Embed;

use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\BoxConnectDisabledException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\ConnectCardStaleException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\ConnectFailedException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\ConnectInProgressException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\ConnectUnavailableException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\CoworkException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\DemoLicenceException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\MoveRequiresSettingsException;
use Bitrix\Vibecodeconnector\Internal\Exception\Cowork\PingFailedException;
use Bitrix\Vibecodeconnector\Internal\Exception\RegistrationFailedException;
use Bitrix\Vibecodeconnector\Internal\Service\Bot\BotService;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;
use Bitrix\Vibecodeconnector\Internal\Service\Registration\RegistrationService;

class CoworkConnectService
{
	private const LOCK_NAME = 'vibecodeconnector_cowork_connect';

	public function __construct(
		private readonly EmbedCreateGuard $guard,
		private readonly EmbedViewSwitch $views,
		private readonly CoworkConnectGate $gate,
		private readonly RegistrationService $registration,
		private readonly BaseEndpointProvider $endpoints,
	) {
	}

	public function connect(CurrentUser $user, string $expectedBaseUrl): void
	{
		$userId = (int)$user->getId();
		$this->assertConnectable($userId);

		if (!$this->lock())
		{
			throw new ConnectInProgressException();
		}

		try
		{
			$this->assertConnectable($userId);

			$baseUrl = $this->gate->baseUrl();
			if ($baseUrl !== $expectedBaseUrl)
			{
				throw new ConnectCardStaleException();
			}

			try
			{
				$pairing = $this->registration->register($baseUrl, fromCowork: true);
			}
			catch (RegistrationFailedException $exception)
			{
				throw $this->refusal($exception);
			}

			$this->endpoints->setBaseUrl($pairing->endpointUrl);
			$this->refreshBot();
		}
		finally
		{
			$this->unlock();
		}
	}

	private function assertConnectable(int $userId): void
	{
		if (
			!$this->guard->isAllowed(EmbedView::CoworkAdmin, $userId)
			|| !$this->views->isEnabled(EmbedView::CoworkAdmin)
			|| $this->gate->state(EmbedView::CoworkAdmin) !== CoworkConnectState::Connect
		)
		{
			throw new ConnectUnavailableException();
		}
	}

	private function refusal(RegistrationFailedException $exception): CoworkException
	{
		return match ($exception->getErrorCode())
		{
			'BOX_CONNECT_DISABLED' => new BoxConnectDisabledException($exception),
			'PING_FAILED' => new PingFailedException($exception),
			'BOX_DEMO_LICENCE' => new DemoLicenceException($exception),
			'MOVE_REQUIRES_SETTINGS' => new MoveRequiresSettingsException($exception),
			default => new ConnectFailedException($exception),
		};
	}

	protected function lock(): bool
	{
		return Application::getConnection()->lock(self::LOCK_NAME, 0);
	}

	protected function unlock(): void
	{
		Application::getConnection()->unlock(self::LOCK_NAME);
	}

	protected function refreshBot(): void
	{
		ServiceLocator::getInstance()->get(BotService::class)->refreshOutboundWebhook();
	}
}
