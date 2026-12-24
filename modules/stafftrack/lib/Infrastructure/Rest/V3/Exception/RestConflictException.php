<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception;

use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class RestConflictException extends RestException implements SkipWriteToLogException
{
	protected const STATUS = \CRestServer::STATUS_CONFLICT;

	private const MODULE_PREFIX = 'STAFFTRACK_';
	private const PHRASE_PREFIX = 'STAFFTRACK_REST_CONFLICT_';

	public function __construct(private readonly string $registryCode)
	{
		parent::__construct();
	}

	public function getRegistryCode(): string
	{
		return $this->registryCode;
	}

	protected function getMessagePhraseCode(): string
	{
		$suffix = str_starts_with($this->registryCode, self::MODULE_PREFIX)
			? substr($this->registryCode, strlen(self::MODULE_PREFIX))
			: $this->registryCode
		;

		return self::PHRASE_PREFIX . $suffix;
	}
}
