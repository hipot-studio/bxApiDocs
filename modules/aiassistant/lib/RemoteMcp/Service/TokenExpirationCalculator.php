<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\Main\Type\DateTime;

/**
 * Service for calculating token expiration dates
 * Handles conversion between different expiration formats
 */
class TokenExpirationCalculator
{
	/**
	 * Calculate OAuth token expiration from expires_in seconds
	 * 
	 * @param int $expiresInSeconds Number of seconds until token expires
	 * @return DateTime Calculated expiration datetime
	 * @throws \InvalidArgumentException If expires_in is negative
	 */
	public function calculateOAuthExpiration(int $expiresInSeconds): DateTime
	{
		if ($expiresInSeconds < 0)
		{
			throw new \InvalidArgumentException('expires_in must be non-negative');
		}

		$now = new DateTime();
		$expirationTime = $now->getTimestamp() + $expiresInSeconds;
		
		return DateTime::createFromTimestamp($expirationTime);
	}

	/**
	 * Calculate API key expiration from datetime
	 * 
	 * @param DateTime $expirationDateTime The expiration datetime
	 * @return DateTime The expiration datetime (validated)
	 * @throws \InvalidArgumentException If datetime is in the past
	 */
	public function calculateApiKeyExpiration(DateTime $expirationDateTime): DateTime
	{
		$now = new DateTime();
		
		if ($expirationDateTime->getTimestamp() <= $now->getTimestamp())
		{
			throw new \InvalidArgumentException('API key expiration must be in the future');
		}

		return $expirationDateTime;
	}

	/**
	 * Check if token is expired
	 * 
	 * @param DateTime $expiresAt Token expiration datetime
	 * @return bool True if token is expired, false otherwise
	 */
	public function isTokenExpired(DateTime $expiresAt): bool
	{
		$now = new DateTime();
		return $expiresAt->getTimestamp() <= $now->getTimestamp();
	}

	/**
	 * Check if token expires within specified seconds
	 * 
	 * @param DateTime $expiresAt Token expiration datetime
	 * @param int $secondsAhead Number of seconds to check ahead
	 * @return bool True if token expires within the specified time
	 */
	public function isTokenExpiringSoon(DateTime $expiresAt, int $secondsAhead = 300): bool
	{
		$now = new DateTime();
		$threshold = $now->getTimestamp() + $secondsAhead;
		
		return $expiresAt->getTimestamp() <= $threshold;
	}

	/**
	 * Validate expires_in value for OAuth tokens
	 * 
	 * @param mixed $expiresIn The expires_in value to validate
	 * @return bool True if valid, false otherwise
	 */
	public function isValidExpiresIn($expiresIn): bool
	{
		return is_numeric($expiresIn) && (int)$expiresIn >= 0;
	}
}
