<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;

class OAuthRecoveryAnalytics
{
	private \Closure $transport;
	private \Closure $enabled;

	public function __construct(?callable $transport = null, ?callable $enabled = null)
	{
		$this->transport = \Closure::fromCallable($transport ?? $this->sendDefault(...));
		$this->enabled = \Closure::fromCallable($enabled ?? static fn(): bool =>
			ModuleManager::isModuleInstalled('bitrix24') || Option::get('ui', 'ui_analytics_collect_data', 'N') === 'Y');
	}

	public function send(string $eventKey, array $data): void
	{
		try
		{
			if (!($this->enabled)() || !$this->isAllowed($data))
			{
				return;
			}
			($this->transport)([
				'event' => $data['event'],
				'tool' => 'mail',
				'category' => $data['category'],
				'userId' => 0,
				'userAgent' => '',
				'host' => '',
				'dbname' => '',
				'p1' => $data['episodeKey'],
				'p2' => hash('sha256', $eventKey),
				'p3' => $data['provider'],
				'p4' => $data['role'],
				'p5' => $data['action'],
			]);
		}
		catch (\Throwable)
		{
		}
	}

	private function sendDefault(array $envelope): void
	{
		(new AnalyticsEvent($envelope['event'], $envelope['tool'], $envelope['category']))
			->setUserId(0)
			->setUserAgent('')
			->setHost('')
			->setDbName('')
			->setP1($envelope['p1'])
			->setP2($envelope['p2'])
			->setP3($envelope['p3'])
			->setP4($envelope['p4'])
			->setP5($envelope['p5'])
			->send()
		;
	}

	private function isAllowed(array $data): bool
	{
		$allowlists = [
			'category' => ['temporary', 'reconnect', 'restriction', 'unknown'],
			'provider' => ['office365', 'google', 'yandex', 'mailru', 'liveid', 'unknown'],
			'role' => ['owner', 'admin'],
			'action' => ['reconnect', 'help', 'list', 'manage', 'none'],
			'event' => ['impression', 'click', 'recovery', 'success'],
		];
		if (!is_string($data['episodeKey'] ?? null)
			|| preg_match('/^[a-f0-9]{32}$/D', $data['episodeKey']) !== 1)
		{
			return false;
		}
		foreach ($allowlists as $field => $values)
		{
			if (!in_array($data[$field] ?? null, $values, true))
			{
				return false;
			}
		}

		return true;
	}
}
