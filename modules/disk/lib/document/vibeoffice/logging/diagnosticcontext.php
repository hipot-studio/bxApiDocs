<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Logging;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Main\Security\Sign\TimeSigner;
use Bitrix\Main\UuidGenerator;

final class DiagnosticContext
{
	public const OPEN_ERROR_TRACE_PARAMETER = 'disk_vo_open_error_trace';

	private const MAX_DOCUMENT_KEY_BYTES = 128;
	private const DOCUMENT_HASH_DOMAIN = "disk.vibeoffice.document.v1\0";
	private const GENERATION_HASH_DOMAIN = "disk.vibeoffice.generation.v1\0";
	private const OPEN_ERROR_TRACE_SALT = 'disk.vo.open_error_trace.v1.';

	public static function sessionMode(DocumentSession $session): ?string
	{
		try
		{
			return match ($session->getType())
			{
				DocumentSession::TYPE_VIEW => 'view',
				DocumentSession::TYPE_EDIT => 'edit',
				default => null,
			};
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public static function documentCorrelationId(?string $key): ?string
	{
		return self::correlationId($key, self::DOCUMENT_HASH_DOMAIN, 'vod1_');
	}

	public static function generationCorrelationId(?string $generation): ?string
	{
		return self::correlationId($generation, self::GENERATION_HASH_DOMAIN, 'vog1_');
	}

	private static function correlationId(?string $key, string $domain, string $prefix): ?string
	{
		if ($key === null || $key === '' || strlen($key) > self::MAX_DOCUMENT_KEY_BYTES)
		{
			return null;
		}

		try
		{
			return $prefix . hash('sha256', $domain . $key);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public static function createTraceId(): ?string
	{
		try
		{
			return UuidGenerator::generateV4();
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public static function signOpenErrorTrace(?string $traceId, int $userId): ?string
	{
		if ($traceId === null)
		{
			return null;
		}

		try
		{
			return (new TimeSigner())->sign($traceId, '+5 minutes', self::OPEN_ERROR_TRACE_SALT . $userId);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public static function readOpenErrorTrace(mixed $token, int $userId): ?string
	{
		if (!is_string($token) || $token === '' || strlen($token) > 256)
		{
			return null;
		}

		try
		{
			$traceId = (new TimeSigner())->unsign($token, self::OPEN_ERROR_TRACE_SALT . $userId);

			return self::isTraceId($traceId) ? $traceId : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public static function isTraceId(string $traceId): bool
	{
		return preg_match('/\A(?:[a-f0-9]{32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\z/', $traceId) === 1;
	}
}
