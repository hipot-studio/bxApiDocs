<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception;

use Bitrix\Rest\V3\Exception\AccessDeniedException;

final class RestAccessDeniedException extends AccessDeniedException
{
	public const EXTERNAL = 'EXTERNAL';

	private const PLATFORM_REGISTRY_CODE = 'BITRIX_REST_V3_EXCEPTION_ACCESSDENIEDEXCEPTION';
	private const PHRASE_PREFIX = 'STAFFTRACK_REST_ACCESS_DENIED_';

	public function __construct(private readonly string $reason)
	{
		parent::__construct();
	}

	public function getRegistryCode(): string
	{
		return self::PLATFORM_REGISTRY_CODE;
	}

	protected function getMessagePhraseCode(): string
	{
		return self::PHRASE_PREFIX . $this->reason;
	}
}
