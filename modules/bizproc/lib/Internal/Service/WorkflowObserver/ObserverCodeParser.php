<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowObserver;

/**
 * Parses the codes of the observers API strictly by the forms of the BRIEF (ADR § 3 «Коды»), unlike
 * \CBPHelper::extractUsers(), which takes any case of the prefixes, a trailing garbage and an unknown string.
 *
 * @internal
 */
final class ObserverCodeParser
{
	private const USER_PREFIX = 'user_';
	private const GROUP_PREFIX = 'group_';
	private const DOCUMENT_OBJECT = 'Document';

	private const EXPLICIT_GROUP_PATTERN = '/^(u|iu|su)([0-9]+)$/iD';
	private const NUMBERED_GROUP_PATTERN = '/^(g|d|dr|hr|hrr)([0-9]+)$/iD';
	private const SOCNET_GROUP_PATTERN = '/^sg([0-9]+)(_[aek])?$/iD';
	private const ALL_USERS_GROUP = 'ua';

	/** @var array<string, true>|null lower case role keys of the document type, read on the first role candidate */
	private ?array $roles = null;

	/**
	 * @param array $codes list of codes; a duplicate is collapsed
	 * @param array $documentType complex document type of the process, its roles are valid codes
	 * @return array{codes: list<ObserverCode>, invalid: list<string>} the invalid codes as strings, each once
	 */
	public function parse(array $codes, array $documentType): array
	{
		$this->roles = null;

		$parsed = [];
		$invalid = [];
		foreach ($codes as $code)
		{
			$observerCode = is_string($code) ? $this->parseString($code, $documentType) : null;
			if ($observerCode === null)
			{
				$representation = self::represent($code);
				$invalid[$representation] = $representation;

				continue;
			}

			$parsed[$observerCode->code] ??= $observerCode;
		}

		return [
			'codes' => array_values($parsed),
			'invalid' => array_values($invalid),
		];
	}

	private function parseString(string $code, array $documentType): ?ObserverCode
	{
		if ($code === '')
		{
			return null;
		}

		if (str_starts_with($code, self::USER_PREFIX))
		{
			return self::parseUser(substr($code, strlen(self::USER_PREFIX)));
		}

		if (str_starts_with($code, self::GROUP_PREFIX))
		{
			return self::parseGroup(substr($code, strlen(self::GROUP_PREFIX)));
		}

		if (\CBPActivity::isExpression($code))
		{
			$expression = \CBPActivity::parseExpression($code);

			return ($expression !== null && $expression['object'] === self::DOCUMENT_OBJECT)
				? new ObserverCode($code, false, null)
				: null;
		}

		$role = mb_strtolower($code);

		return isset($this->getRoles($documentType)[$role]) ? new ObserverCode($role, false, null) : null;
	}

	private static function parseUser(string $id): ?ObserverCode
	{
		$userId = self::parsePositiveId($id);

		return $userId === null ? null : new ObserverCode(self::USER_PREFIX . $userId, true, $userId);
	}

	private static function parseGroup(string $tail): ?ObserverCode
	{
		$tail = strtolower($tail);

		if ($tail === self::ALL_USERS_GROUP)
		{
			return new ObserverCode(self::GROUP_PREFIX . $tail, false, null);
		}

		if (preg_match(self::EXPLICIT_GROUP_PATTERN, $tail, $match))
		{
			$userId = self::parsePositiveId($match[2]);

			return $userId === null
				? null
				: new ObserverCode(self::GROUP_PREFIX . $match[1] . $userId, true, $userId);
		}

		if (preg_match(self::NUMBERED_GROUP_PATTERN, $tail, $match))
		{
			$id = self::parsePositiveId($match[2]);

			return $id === null ? null : new ObserverCode(self::GROUP_PREFIX . $match[1] . $id, false, null);
		}

		if (preg_match(self::SOCNET_GROUP_PATTERN, $tail, $match))
		{
			$id = self::parsePositiveId($match[1]);

			return $id === null
				? null
				: new ObserverCode(self::GROUP_PREFIX . 'sg' . $id . ($match[2] ?? ''), false, null);
		}

		return null;
	}

	private static function parsePositiveId(string $id): ?int
	{
		if (!preg_match('/^[0-9]+$/D', $id))
		{
			return null;
		}

		$id = (int)$id;

		return $id > 0 ? $id : null;
	}

	/** @return array<string, true> */
	private function getRoles(array $documentType): array
	{
		if ($this->roles !== null)
		{
			return $this->roles;
		}

		$this->roles = [];
		if (count($documentType) < 3 || in_array('', array_map('strval', $documentType), true))
		{
			// the template of the process is gone: its document type declares no roles
			return $this->roles;
		}

		$groups = \CBPRuntime::getRuntime()->getDocumentService()->getAllowableUserGroups($documentType);
		foreach (array_keys((array)$groups) as $role)
		{
			$role = mb_strtolower((string)$role);
			if ($role !== '')
			{
				$this->roles[$role] = true;
			}
		}

		return $this->roles;
	}

	private static function represent(mixed $code): string
	{
		return match (true)
		{
			is_string($code) => $code,
			is_bool($code) => $code ? 'true' : 'false',
			is_int($code), is_float($code) => (string)$code,
			default => get_debug_type($code),
		};
	}
}
