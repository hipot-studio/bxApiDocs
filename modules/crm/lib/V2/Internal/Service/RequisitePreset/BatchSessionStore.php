<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\RequisitePreset;

use Bitrix\Main\Application;
use Bitrix\Main\Session\Handlers\NullSessionHandler;
use Bitrix\Main\Session\SessionInterface;

final class BatchSessionStore
{
	private const NAMESPACE = 'crm_requisite_preset_batch';
	private const TTL = 1800;

	public function __construct(private readonly ?SessionInterface $session = null)
	{
	}

	public function isAvailable(): bool
	{
		$session = $this->getSession();
		if ((defined('BX_SECURITY_SESSION_READONLY') && BX_SECURITY_SESSION_READONLY)
			|| (defined('BX_SECURITY_SESSION_VIRTUAL') && BX_SECURITY_SESSION_VIRTUAL)
			|| $session->getSessionHandler() instanceof NullSessionHandler)
		{
			return false;
		}
		if (!$session->isStarted() && !$session->isAccessible())
		{
			return false;
		}
		try
		{
			return $session->isStarted() || $session->start();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function load(int $userId, string $token): ?array
	{
		$this->purgeExpired();
		$session = $this->getSession();
		$states = $session->get(self::NAMESPACE) ?? [];
		$key = $this->key($userId, $token);
		if (!isset($states[$key]))
		{
			return null;
		}
		$states[$key]['updatedAt'] = time();
		$session->set(self::NAMESPACE, $states);

		return $states[$key];
	}

	public function save(int $userId, string $token, array $state): void
	{
		$this->purgeExpired();
		$session = $this->getSession();
		$states = $session->get(self::NAMESPACE) ?? [];
		$state['updatedAt'] = time();
		$states[$this->key($userId, $token)] = $state;
		$session->set(self::NAMESPACE, $states);
	}

	private function purgeExpired(): void
	{
		$session = $this->getSession();
		$states = $session->get(self::NAMESPACE) ?? [];
		if (!is_array($states))
		{
			$session->set(self::NAMESPACE, []);
			return;
		}
		$changed = false;
		foreach ($states as $key => $state)
		{
			if (!is_array($state) || (int)($state['updatedAt'] ?? 0) < time() - self::TTL)
			{
				unset($states[$key]);
				$changed = true;
			}
		}
		if ($changed)
		{
			$session->set(self::NAMESPACE, $states);
		}
	}

	private function key(int $userId, string $token): string
	{
		return $userId . ':' . $token;
	}

	private function getSession(): SessionInterface
	{
		return $this->session ?? Application::getInstance()->getSession();
	}
}
