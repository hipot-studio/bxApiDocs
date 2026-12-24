<?php

namespace Bitrix\StaffTrack\Internal\Service\Office\AccessRequest;

final class AccessBulkActions
{
	public const APPROVE = 'approve';
	public const REJECT = 'reject';
	public const REVOKE = 'revoke';

	/**
	 * @return string[]
	 */
	public static function forRequest(bool $isOwn): array
	{
		return $isOwn ? [] : [self::APPROVE, self::REJECT];
	}

	/**
	 * @return string[]
	 */
	public static function forGrant(): array
	{
		return [self::REVOKE];
	}
}
