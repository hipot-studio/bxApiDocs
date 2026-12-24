<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Im\ImBot;

final class RequestTemplateParser
{
	private const MAX_ID_LENGTH = 100;
	private const ID_PATTERN = '/^[A-Za-z0-9_-]+$/D';
	private const ALLOWED_TYPES = ['system', 'personal'];
	private const MAX_VERSION = 999999999;
	private const VERSION_PATTERN = '/^\d{1,9}$/D';

	/**
	 * Reads the request template triple out of the message `PARAMS`. The triple is authored by a
	 * client, so an unrecognised part discards the whole triple instead of travelling half-filled:
	 * a turn without a template is a plain message, which is the safe reading of a forged value.
	 *
	 * @return array{id: string, type: string, version: int}|null
	 */
	public function parse(array $params): ?array
	{
		$hasWholeTriple = array_key_exists(ImBot::PARAM_REQUEST_TEMPLATE_ID, $params)
			&& array_key_exists(ImBot::PARAM_REQUEST_TEMPLATE_TYPE, $params)
			&& array_key_exists(ImBot::PARAM_REQUEST_TEMPLATE_VERSION, $params)
		;
		if (!$hasWholeTriple)
		{
			return null;
		}

		$id = $this->normalizeId($params[ImBot::PARAM_REQUEST_TEMPLATE_ID]);
		if ($id === null)
		{
			return null;
		}

		$type = $params[ImBot::PARAM_REQUEST_TEMPLATE_TYPE];
		if (!is_string($type) || !in_array($type, self::ALLOWED_TYPES, true))
		{
			return null;
		}

		$version = $this->normalizeVersion($params[ImBot::PARAM_REQUEST_TEMPLATE_VERSION]);
		if ($version === null)
		{
			return null;
		}

		return ['id' => $id, 'type' => $type, 'version' => $version];
	}

	/**
	 * The single place where a parsed triple will later be checked against the template catalogue:
	 * that the version still exists and that the author may run it. Until the catalogue lands the
	 * triple passes through as it is. A `null` out of here means "run it as a plain message".
	 *
	 * @param array{id: string, type: string, version: int}|null $template
	 * @return array{id: string, type: string, version: int}|null
	 */
	public function confirm(?array $template): ?array
	{
		return $template;
	}

	/**
	 * The pattern ends with `D` for the same reason the version one does: a bare `$` also matches
	 * before a final newline. The trim below hides that today, so the anchor is what keeps the
	 * charset a charset once the order of the two ever changes.
	 */
	private function normalizeId(mixed $id): ?string
	{
		if (!is_string($id))
		{
			return null;
		}

		$id = trim($id);
		if ($id === '' || strlen($id) > self::MAX_ID_LENGTH)
		{
			return null;
		}

		return preg_match(self::ID_PATTERN, $id) === 1 ? $id : null;
	}

	/**
	 * The range is bounded on both sides and the pattern ends with `D`: an unbounded digit string
	 * saturates to `PHP_INT_MAX` on the cast and a trailing newline slips past a bare `$`, and both
	 * would travel on as a version the catalogue can never hold. The upper bound is the one the
	 * Marta side keeps, so a value either passes on both sides or on neither.
	 */
	private function normalizeVersion(mixed $version): ?int
	{
		if (!is_int($version) && !(is_string($version) && preg_match(self::VERSION_PATTERN, $version) === 1))
		{
			return null;
		}

		$version = (int)$version;

		return $version >= 1 && $version <= self::MAX_VERSION ? $version : null;
	}
}
