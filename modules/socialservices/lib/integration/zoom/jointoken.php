<?php

namespace Bitrix\SocialServices\Integration\Zoom;

use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

final class JoinToken
{
	public const SALT = 'socialservices.zoom.join';

	private Signer $signer;

	public function __construct(?Signer $signer = null)
	{
		$this->signer = $signer ?? new Signer();
	}

	public function create(int $conferenceId, string $linkCode): string
	{
		return $this->signer->getSignature($this->getSignedValue($conferenceId, $linkCode), self::SALT);
	}

	public function isValid(int $conferenceId, mixed $linkCode, mixed $token): bool
	{
		if (!is_string($linkCode) || !is_string($token) || $linkCode === '' || $token === '')
		{
			return false;
		}

		if (!preg_match(JoinLink::NEW_CODE_PATTERN, $linkCode))
		{
			return false;
		}

		try
		{
			return $this->signer->validate($this->getSignedValue($conferenceId, $linkCode), $token, self::SALT);
		}
		catch (BadSignatureException)
		{
			return false;
		}
	}

	private function getSignedValue(int $conferenceId, string $linkCode): string
	{
		return $conferenceId . ':' . $linkCode;
	}
}
