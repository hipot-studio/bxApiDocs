<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Clients\OpenFingerprint;
use Bitrix\Disk\Document\Vibeoffice\Filters\EgressUrlSignatureCheck;
use Bitrix\Main\Web\Json;

/** @internal Server-only request snapshot; never part of an editor configuration. */
final class SharedOpenRequest
{
	public const CONTEXT_KEY = 'openRequestBodies';
	public const MAX_BODY_BYTES = 16_384;
	public const MAX_CONTEXT_BYTES = 60_000;
	public const MAX_ATTEMPTS = 64;

	public static function isValid(array $body): bool
	{
		return self::hasOnly($body, ['user', 'grant', 'document', 'editor', 'host_open_id', 'client'])
			&& self::hasOnly($body['user'] ?? null, ['id', 'name'])
			&& self::hasOnly($body['grant'] ?? null, ['mode', 'expires_at'])
			&& self::hasOnly($body['document'] ?? null, ['title', 'permissions', 'url', 'filetype', 'source_version'])
			&& self::hasOnly($body['document']['permissions'] ?? null, ['chat', 'download', 'print'])
			&& self::hasOnly($body['editor'] ?? null, ['lang', 'ui'])
			&& self::hasOnly($body['editor']['ui'] ?? null, ['shell', 'mode'])
			&& self::hasOnly($body['client'] ?? [], ['origin'])
			&& is_string($body['host_open_id'] ?? null)
			&& is_string($body['user']['id'] ?? null)
			&& ($body['grant']['mode'] ?? null) === 'edit'
			&& strlen(Json::encode($body)) <= self::MAX_BODY_BYTES;
	}

	public static function refreshSourceUrl(array $body, array $freshDocument, int $now): array
	{
		$document = $body['document'] ?? null;
		if (!is_array($document))
		{
			return $body;
		}

		$version = $document['source_version'] ?? null;
		$savedUrl = $document['url'] ?? null;
		$freshUrl = $freshDocument['url'] ?? null;
		if (
			!is_string($version)
			|| preg_match('/^[a-f0-9]{64}$/D', $version) !== 1
			|| ($freshDocument['source_version'] ?? null) !== $version
			|| !is_string($savedUrl) || $savedUrl === ''
			|| !is_string($freshUrl) || $freshUrl === ''
		)
		{
			return $body;
		}

		$savedExpires = self::sourceExpiry($savedUrl, $version);
		$freshExpires = self::sourceExpiry($freshUrl, $version);
		if ($savedExpires === null || $freshExpires === null || $freshExpires <= max($savedExpires, $now))
		{
			return $body;
		}

		$candidate = $body;
		$candidate['document']['url'] = $freshUrl;
		$savedRawBody = OpenFingerprint::encodeBody($body);
		$freshRawBody = OpenFingerprint::encodeBody($candidate);
		if ($savedRawBody === null || $freshRawBody === null)
		{
			return $body;
		}

		$savedMaskedBody = OpenFingerprint::maskRawBody($savedRawBody, $body);
		$freshMaskedBody = OpenFingerprint::maskRawBody($freshRawBody, $candidate);

		return $savedMaskedBody !== null && $savedMaskedBody === $freshMaskedBody ? $candidate : $body;
	}

	private static function sourceExpiry(string $url, string $version): ?int
	{
		$beforeFragment = explode('#', $url, 2)[0];
		$queryAt = strpos($beforeFragment, '?');
		if ($queryAt === false)
		{
			return null;
		}

		$names = [
			'sourceversion' => EgressUrlSignatureCheck::PARAM_SOURCE_VERSION,
			EgressUrlSignatureCheck::PARAM_EXPIRES => EgressUrlSignatureCheck::PARAM_EXPIRES,
			EgressUrlSignatureCheck::PARAM_SIGNATURE => EgressUrlSignatureCheck::PARAM_SIGNATURE,
		];
		$params = [];
		foreach (explode('&', substr($beforeFragment, $queryAt + 1)) as $pair)
		{
			$parts = explode('=', $pair, 2);
			$name = $parts[0];
			$normalized = strtolower(rawurldecode(str_replace('+', ' ', $name)));
			if (!isset($names[$normalized]))
			{
				continue;
			}
			if ($names[$normalized] !== $name || !isset($parts[1]) || isset($params[$name]))
			{
				return null;
			}
			$params[$name] = $parts[1];
		}

		$expires = $params[EgressUrlSignatureCheck::PARAM_EXPIRES] ?? '';
		if (
			($params[EgressUrlSignatureCheck::PARAM_SOURCE_VERSION] ?? null) !== $version
			|| ($params[EgressUrlSignatureCheck::PARAM_SIGNATURE] ?? '') === ''
			|| preg_match('/^[1-9][0-9]*$/D', $expires) !== 1
		)
		{
			return null;
		}

		$timestamp = (int)$expires;

		return (string)$timestamp === $expires ? $timestamp : null;
	}

	private static function hasOnly(mixed $value, array $keys): bool
	{
		return is_array($value) && array_diff(array_keys($value), $keys) === [];
	}
}
