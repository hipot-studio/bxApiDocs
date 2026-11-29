<?php

namespace Bitrix\Sign\Type\Protocol;

use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign\Type\ProviderCode;

/**
 * Kind of electronic signature shown in the signing protocol (ALG-02).
 */
enum SignatureKind: string
{
	case UNEP = 'unep';
	case UKEP = 'ukep';
	case PEP = 'pep';

	/** Column is empty: not a signing role, or an external provider outside wave 1. */
	case NONE = 'none';

	/**
	 * ALG-02. Pure function of provider × role; never derived from presence of a certificate serial.
	 *
	 * @param string|null $providerCode as stored on the document (portal SCREAMING or kebab)
	 * @param string|null $role Role::*
	 */
	public static function detect(?string $providerCode, ?string $role): self
	{
		if ($role === Role::REVIEWER || $role === Role::EDITOR)
		{
			return self::NONE;
		}

		$normalized = self::normalizeProviderCode($providerCode);
		if ($normalized === null)
		{
			return self::NONE;
		}

		if (self::isExternal($normalized))
		{
			return self::NONE;
		}

		if ($role === Role::ASSIGNEE)
		{
			return self::UKEP;
		}

		if ($role === Role::SIGNER)
		{
			return match ($normalized)
			{
				'goskey', 'goskey-lite' => self::UNEP,
				'ses-ru' => self::PEP,
				default => self::NONE,
			};
		}

		return self::NONE;
	}

	public function isBackedByCertificate(): bool
	{
		return $this === self::UNEP || $this === self::UKEP;
	}

	public function getLabelKey(): ?string
	{
		return match ($this)
		{
			self::UNEP => 'SIGN_PROTOCOL_KIND_UNEP',
			self::UKEP => 'SIGN_PROTOCOL_KIND_UKEP',
			self::PEP => 'SIGN_PROTOCOL_KIND_PEP',
			self::NONE => null,
		};
	}

	public function getLabel(?string $language = null): ?string
	{
		$key = $this->getLabelKey();
		if ($key === null)
		{
			return null;
		}

		Loc::loadMessages(__FILE__);

		return Loc::getMessage($key, null, $language);
	}

	private static function normalizeProviderCode(?string $providerCode): ?string
	{
		if ($providerCode === null || $providerCode === '')
		{
			return null;
		}

		$resolved = ProviderCode::createFromProviderLikeString($providerCode);
		if ($resolved === null)
		{
			$lower = mb_strtolower($providerCode);
			if (in_array($lower, ['external-taxcom', 'taxcom', 'external'], true))
			{
				return $lower === 'external' ? 'external' : 'taxcom';
			}

			return $lower;
		}

		return ProviderCode::toRepresentativeString($resolved) ?: null;
	}

	private static function isExternal(string $normalized): bool
	{
		return in_array($normalized, ['external', 'taxcom', 'external-taxcom'], true)
			|| $normalized === mb_strtolower(ProviderCode::EXTERNAL)
			|| $normalized === mb_strtolower(ProviderCode::TAXCOM)
		;
	}
}
