<?php

declare(strict_types=1);

namespace Bitrix\Mail\Controller;

use Bitrix\Intranet;
use Bitrix\Mail\Helper\Mailbox\OAuthNotificationProvider;
use Bitrix\Mail\Helper\Mailbox\OAuthNotificationService;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;

class OAuthNotification extends Base
{
	protected function getDefaultPreFilters(): array
	{
		$filters = [
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Authentication(),
			new ActionFilter\Csrf(),
		];
		if (Loader::includeModule('intranet'))
		{
			$filters[] = new Intranet\ActionFilter\IntranetUser();
		}

		return $filters;
	}

	public function decisionAction(?int $selectedMailboxId = null): array
	{
		return $this->createProvider()->getDecision(
			(int)$this->getCurrentUser()->getId(), $this->getSessionScope(), $this->getCurrentTime(),
			$selectedMailboxId,
		);
	}

	public function listAction(string $snapshotToken, ?int $afterId = null): ?array
	{
		try
		{
			$page = $this->createProvider()->getSnapshot(
				(int)$this->getCurrentUser()->getId(), $this->getSessionScope(),
				$snapshotToken, $afterId, $this->getCurrentTime(),
			);
			if (($page['actionUnavailable'] ?? false) === true)
			{
				$this->addError(new Error('OAuth snapshot action is unavailable.', 'OAUTH_ACTION_UNAVAILABLE'));

				return null;
			}

			return $page;
		}
		catch (\UnexpectedValueException)
		{
			$this->addError(new Error('OAuth snapshot is invalid.', 'OAUTH_SNAPSHOT_INVALID'));

			return null;
		}
	}

	public function claimImpressionAction(string $snapshotToken): ?array
	{
		try
		{
			return $this->createService()->claimImpression(
				(int)$this->getCurrentUser()->getId(), $this->getSessionScope(),
				$snapshotToken, $this->getCurrentTime(),
			);
		}
		catch (\UnexpectedValueException)
		{
			$this->addError(new Error('OAuth snapshot is invalid.', 'OAUTH_SNAPSHOT_INVALID'));

			return null;
		}
	}

	public function recordClickAction(string $snapshotToken, ?int $mailboxId = null): ?array
	{
		$result = $this->createService()->recordClick(
			(int)$this->getCurrentUser()->getId(), $this->getSessionScope(),
			$snapshotToken, $mailboxId, $this->getCurrentTime(),
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	protected function createProvider(): OAuthNotificationProvider
	{
		return new OAuthNotificationProvider();
	}

	protected function createService(): OAuthNotificationService
	{
		return new OAuthNotificationService($this->createProvider());
	}

	protected function getSessionScope(): string
	{
		return OAuthNotificationProvider::sessionScope();
	}

	protected function getCurrentTime(): int
	{
		return time();
	}
}
