<?php

namespace Bitrix\Main\Mail\Smtp;

use Bitrix\Main;
use Bitrix\Mail;

class Config
{

	/**
	 * Sender name
	 *
	 * @var string|null
	 */
	protected $from;

	/**
	 * Server host
	 *
	 * @var string|null
	 */
	protected $host;

	/**
	 * Server port
	 *
	 * @var int|null
	 */
	protected $port;

	/**
	 * Server protocol
	 *
	 * @var string|null
	 */
	protected $protocol;

	/**
	 * Auth login
	 *
	 * @var string|null
	 */
	protected $login;

	/**
	 * Auth password, can be oauth meta build value
	 *
	 * @var string|null
	 */
	protected $password;

	/**
	 * Is password value oauth meta build
	 *
	 * @var bool
	 */
	protected bool $isOauth = false;

	protected bool $hasOAuthAccessToken = false;
	protected bool $requirePublicEndpoint = false;

	protected ?CloudOAuthRefreshData $cloudOAuthRefreshData = null;

	public function __construct(?array $params = null)
	{
		if (!empty($params))
		{
			foreach ($params as $name => $value)
			{
				$setter = sprintf('set%s', $name);
				if (is_callable(array($this, $setter)))
					$this->$setter($value);
			}
		}
	}

	public function setFrom($from)
	{
		$this->from = $from;
		return $this;
	}

	public function setHost($host)
	{
		$this->host = $host;
		return $this;
	}

	/** @internal */
	public function setRequirePublicEndpoint(bool $required): self
	{
		$this->requirePublicEndpoint = $required;

		return $this;
	}

	public function setPort($port)
	{
		$this->port = (int) $port;
		return $this;
	}

	public function setProtocol($protocol)
	{
		$this->protocol = $protocol;
		return $this;
	}

	public function setLogin($login)
	{
		$this->login = $login;
		return $this;
	}

	public function setPassword($password)
	{
		$this->password = $password;
		$this->hasOAuthAccessToken = false;
		return $this;
	}

	/** @internal */
	public function setOAuthAccessToken(string $token): self
	{
		$this->setPassword($token);
		$this->hasOAuthAccessToken = true;
		return $this;
	}

	/**
	 * Set is OAuth flag
	 *
	 * @param mixed $isOauth Value
	 *
	 * @return $this
	 */
	public function setIsOauth($isOauth): self
	{
		$this->isOauth = (bool)$isOauth;
		return $this;
	}

	public function getFrom()
	{
		return $this->from;
	}

	public function getHost()
	{
		return $this->host;
	}

	public function getPort()
	{
		return $this->port;
	}

	public function getProtocol()
	{
		return $this->protocol;
	}

	public function getLogin()
	{
		return $this->login;
	}

	public function getPassword()
	{
		return $this->password;
	}

	/**
	 * Is password value OAuth meta build
	 *
	 * @return bool
	 */
	public function getIsOauth(): bool
	{
		return $this->isOauth;
	}

	public function getCloudOAuthRefreshData(): ?CloudOAuthRefreshData
	{
		return $this->cloudOAuthRefreshData;
	}

	public function setCloudOAuthRefreshData(?CloudOAuthRefreshData $data): static
	{
		$this->cloudOAuthRefreshData = $data;

		return $this;
	}

	public static function canCheck()
	{
		return Main\Loader::includeModule('mail') && class_exists('Bitrix\Mail\Smtp');
	}

	public function check(
		&$error = null,
		?Main\ErrorCollection &$errors = null,
		?AuthCheckResult &$observed = null
	)
	{
		$error = null;
		$errors = null;
		$observed = AuthCheckResult::Unknown;

		if (!$this->canCheck())
		{
			return null;
		}

		$client = $this->isHostAllowedByName() ? $this->createAuthCheckClient() : null;
		if ($client === null || !$this->isPinnedEndpointAllowed($client))
		{
			$error = 'SMTP server address is invalid';
			$errors = new Main\ErrorCollection([new Main\Error($error)]);
			return false;
		}

		$authenticated = $client->authenticate($error);
		if (enum_exists(Mail\Smtp\AuthOutcome::class) && method_exists($client, 'getLastAuthOutcome'))
		{
			$observed = match ($client->getLastAuthOutcome())
			{
				Mail\Smtp\AuthOutcome::Success => AuthCheckResult::Success,
				Mail\Smtp\AuthOutcome::Failure => AuthCheckResult::Failure,
				default => AuthCheckResult::Unknown,
			};
		}
		if ($authenticated && $observed === AuthCheckResult::Failure)
		{
			$observed = AuthCheckResult::Unknown;
		}
		elseif (!$authenticated && $observed === AuthCheckResult::Success)
		{
			$observed = AuthCheckResult::Unknown;
		}
		if (!$authenticated)
		{
			$errors = $client->getErrors();
			return false;
		}

		return true;
	}

	/**
	 * Returns the proven result of a bounded SMTP AUTH check.
	 *
	 * @param int $timeoutSeconds Total network I/O budget in seconds; system DNS resolution may outlive it.
	 * @return AuthCheckResult
	 */
	public function checkAuthOutcome(int $timeoutSeconds = 2): AuthCheckResult
	{
		if (!$this->canCheck()
			|| !enum_exists(Mail\Smtp\AuthOutcome::class)
			|| !method_exists(Mail\Smtp::class, 'authenticateOutcome'))
		{
			return AuthCheckResult::Unknown;
		}

		try
		{
			if (!$this->isHostAllowedByName())
			{
				return AuthCheckResult::Unknown;
			}

			$client = $this->createAuthCheckClient();
			if (!$this->isPinnedEndpointAllowed($client))
			{
				return AuthCheckResult::Unknown;
			}

			if ($this->isOauth && $this->hasOAuthAccessToken && method_exists($client, 'setOAuthAccessToken'))
			{
				$client->setOAuthAccessToken($this->password);
			}
			return match ($client->authenticateOutcome($timeoutSeconds))
			{
				Mail\Smtp\AuthOutcome::Success => AuthCheckResult::Success,
				Mail\Smtp\AuthOutcome::Failure => AuthCheckResult::Failure,
				default => AuthCheckResult::Unknown,
			};
		}
		catch (\Throwable)
		{
			return AuthCheckResult::Unknown;
		}
	}

	/*
	 * In the cloud an ordinary sender is checked by the single address of the name before any connection.
	 * A mailbox sender is checked by its client instead: it resolves every address of the server and pins
	 * the connection to them, so an early lookup would only repeat it and reject a server that has IPv6 alone.
	 */
	private function isHostAllowedByName(): bool
	{
		return $this->requirePublicEndpoint
			|| !$this->isCloudInstallation()
			|| !Main\Web\IpAddress::createByName($this->host)->isPrivate()
		;
	}

	// A client of a mail module released before the policy does not report it and gets the check by name.
	private function isPinnedEndpointAllowed(Mail\Smtp $client): bool
	{
		if (!$this->requirePublicEndpoint)
		{
			return true;
		}

		$accepted = method_exists($client, 'isPublicEndpointAccepted') ? $client->isPublicEndpointAccepted() : null;

		return $accepted
			?? (!$this->isCloudInstallation() || !Main\Web\IpAddress::createByName($this->host)->isPrivate());
	}

	protected function isCloudInstallation(): bool
	{
		return Main\ModuleManager::isModuleInstalled('bitrix24');
	}

	protected function createAuthCheckClient(): Mail\Smtp
	{
		$client = new Mail\Smtp(
			$this->host,
			$this->port,
			('smtps' === $this->protocol || ('smtp' !== $this->protocol && 465 === $this->port)),
			true,
			$this->login,
			$this->password,
			null,
			null,
			$this->requirePublicEndpoint,
		);
		if (method_exists($client, 'setIsOauth'))
		{
			$client->setIsOauth($this->getIsOauth());
		}

		return $client;
	}

}
