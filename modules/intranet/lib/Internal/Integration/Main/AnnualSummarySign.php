<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Main;

use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

class AnnualSummarySign
{
	private const SIGNER_SALT = 'user_annual_summary_link';
	private const PUBLICATION_SIGNER_SALT = 'user_annual_summary_publication';

	private Signer $signer;

	public function __construct()
	{
		$this->signer = new Signer();
	}

	/**
	 * @throws ArgumentTypeException
	 */
	public function sign(mixed $value): string
	{
		return $this->signer->sign($value, self::SIGNER_SALT);
	}

	/**
	 * @throws ArgumentTypeException
	 * @throws BadSignatureException
	 */
	public function unsign(mixed $signedValue): string
	{
		return $this->signer->unsign($signedValue, self::SIGNER_SALT);
	}

	/**
	 * @throws BadSignatureException
	 */
	public function signPublication(int $ownerId, string $type): string
	{
		$payload = $ownerId . '.' . $type;
		$this->parsePublication($payload);

		return $this->signer->sign($payload, self::PUBLICATION_SIGNER_SALT);
	}

	/**
	 * @return array{ownerId: int, type: string}
	 * @throws BadSignatureException
	 */
	public function unsignPublication(string $token): array
	{
		return $this->parsePublication($this->signer->unsign($token, self::PUBLICATION_SIGNER_SALT));
	}

	/**
	 * @return array{ownerId: int, type: string}
	 * @throws BadSignatureException
	 */
	private function parsePublication(string $payload): array
	{
		[$owner, $type] = array_pad(explode('.', $payload, 2), 2, '');
		$ownerId = (int)$owner;

		if ($ownerId <= 0 || (string)$ownerId !== $owner || preg_match('/^[a-z0-9._]+$/D', $type) !== 1)
		{
			throw new BadSignatureException('Invalid annual summary publication payload');
		}

		return ['ownerId' => $ownerId, 'type' => $type];
	}
}
