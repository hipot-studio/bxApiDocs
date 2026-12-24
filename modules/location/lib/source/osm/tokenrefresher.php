<?php

namespace Bitrix\Location\Source\Osm;

/**
 * Decides how to replace a token rejected by the OSM gateway.
 * @internal
 */
final class TokenRefresher
{
	private \Closure $loadStoredToken;
	private \Closure $hasLicenseIssues;
	private \Closure $requestToken;
	private \Closure $saveToken;
	private TokenRefreshThrottle $throttle;

	/**
	 * @param \Closure $loadStoredToken Returns the stored token that is not expired, or null: fn(): ?Token.
	 * @param \Closure $hasLicenseIssues fn(): bool.
	 * @param \Closure $requestToken Requests a new token from the gateway: fn(): ?Token.
	 * @param \Closure $saveToken Stores a new token: fn(Token $token): void.
	 * @param TokenRefreshThrottle $throttle
	 */
	public function __construct(
		\Closure $loadStoredToken,
		\Closure $hasLicenseIssues,
		\Closure $requestToken,
		\Closure $saveToken,
		TokenRefreshThrottle $throttle,
	)
	{
		$this->loadStoredToken = $loadStoredToken;
		$this->hasLicenseIssues = $hasLicenseIssues;
		$this->requestToken = $requestToken;
		$this->saveToken = $saveToken;
		$this->throttle = $throttle;
	}

	/**
	 * Returns a token to replace the rejected one, or null if there is none yet.
	 *
	 * @param string $rejectedToken
	 * @return Token|null
	 */
	public function refresh(string $rejectedToken): ?Token
	{
		if ($rejectedToken === '')
		{
			return null;
		}

		/** @var Token|null $storedToken */
		$storedToken = ($this->loadStoredToken)();
		if (
			$storedToken
			&& $storedToken->getToken() !== ''
			&& $storedToken->getToken() !== $rejectedToken
		)
		{
			return $storedToken;
		}

		if (($this->hasLicenseIssues)() || !$this->throttle->tryAcquire())
		{
			return null;
		}

		/** @var Token|null $newToken */
		$newToken = ($this->requestToken)();
		if (!$newToken)
		{
			return null;
		}

		($this->saveToken)($newToken);

		return $newToken;
	}
}
