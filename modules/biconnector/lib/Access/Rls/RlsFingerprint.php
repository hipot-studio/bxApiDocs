<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\Main\Config\Option;

/**
 * Fingerprint of a row condition: equal conditions give equal fingerprints whatever the order of their parts.
 *
 * Every part of the canon is length-prefixed, so no two different conditions glue into the same string.
 * The collation and the flat form do not take part: they change how a condition is applied, not which rows pass.
 * Employees of a department condition do not take part either: the condition is the set of departments.
 * A value condition takes part with the values it was expanded to: departments of an employee rule are read
 * into employees, or their names, for each request, so a change of the members changes the fingerprint.
 * A link condition takes part with the link and the canon of the condition of the parent; its tag never starts
 * the canon of a value condition, which begins with a length.
 * The fingerprint is signed with the portal secret; a valid secret is never replaced, a new one changes every
 * fingerprint.
 */
final class RlsFingerprint
{
	public const OPTION_NAME = '~row_fp_secret';

	private const VERSION = "rowfp:v1\0";
	private const LINK_TAG = "\x01link";
	private const MODULE_ID = 'biconnector';
	private const SECRET_BYTES = 32;

	public static function buildCanon(RlsConditionCollection $collection): string
	{
		$conjunctions = [];
		foreach ($collection->getConjunctions() as $conjunction)
		{
			$conditions = array_map(self::buildConditionCanon(...), $conjunction);

			$conjunctions[] = self::buildSetCanon($conditions);
		}

		return self::buildSetCanon($conjunctions);
	}

	public function canSign(): bool
	{
		return $this->getSecret() !== null;
	}

	/**
	 * @return string|null Lowercase hex HMAC-SHA256, null while the portal has no secret.
	 */
	public function sign(RlsConditionCollection $collection): ?string
	{
		$secret = $this->getSecret();
		if ($secret === null)
		{
			return null;
		}

		return hash_hmac('sha256', self::VERSION . self::buildCanon($collection), $secret);
	}

	/**
	 * Creates the secret when there is none; a valid secret is never replaced.
	 *
	 * @return bool True when the portal has a secret.
	 */
	public function ensureSecret(): bool
	{
		if ($this->getSecret() !== null)
		{
			return true;
		}

		try
		{
			Option::set(self::MODULE_ID, self::OPTION_NAME, bin2hex(random_bytes(self::SECRET_BYTES)));
		}
		catch (\Exception)
		{
			return false;
		}

		return $this->getSecret() !== null;
	}

	/**
	 * @return string|null Lowercase hex of 64 characters, null while there is no valid secret.
	 */
	private function getSecret(): ?string
	{
		$secret = (string)Option::get(self::MODULE_ID, self::OPTION_NAME, '');

		return preg_match('/^[0-9a-f]{64}$/', $secret) === 1 ? $secret : null;
	}

	private static function buildConditionCanon(RlsCondition|RlsLinkCondition $condition): string
	{
		if ($condition instanceof RlsLinkCondition)
		{
			return self::LINK_TAG
				. self::prefixWithLength($condition->fieldCode)
				. self::prefixWithLength($condition->parentTableCode)
				. self::prefixWithLength($condition->parentFieldCode)
				. self::buildCanon($condition->parent)
			;
		}

		$values = $condition->compareMode === RlsCondition::MODE_DEPARTMENT
			? array_map('strval', $condition->nodeIds)
			: $condition->values
		;

		$canon = self::prefixWithLength($condition->fieldCode)
			. self::prefixWithLength($condition->fieldType)
			. self::prefixWithLength($condition->compareMode)
			. self::prefixWithLength($condition->ownerField ?? '')
			. self::prefixWithLength($condition->op)
			. self::prefixWithLength($condition->case)
			. self::prefixWithLength((string)count($values))
		;
		foreach ($values as $value)
		{
			$canon .= self::prefixWithLength($value);
		}

		return $canon;
	}

	/**
	 * @param string[] $canons
	 */
	private static function buildSetCanon(array $canons): string
	{
		$canons = array_unique($canons);
		sort($canons, SORT_STRING);

		return self::prefixWithLength((string)count($canons)) . implode('', $canons);
	}

	// the length keeps neighbouring values apart: ['a,b'] and ['a', 'b'] never give one canon
	private static function prefixWithLength(string $value): string
	{
		return strlen($value) . ':' . $value;
	}
}
