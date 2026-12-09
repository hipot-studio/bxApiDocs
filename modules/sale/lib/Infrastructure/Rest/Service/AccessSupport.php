<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Service;

use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Single place holding the access rules of the module for the Rest V3 layer.
 *
 * The rules repeat V1 verbatim: reading needs the `sale` module right other than denied,
 * writing needs it not lower than write. Order ownership is not checked, as in V1.
 */
final class AccessSupport
{
	private const RIGHT_DENIED = 'D';
	private const RIGHT_WRITE = 'W';

	private readonly \Closure $readModuleRight;

	/**
	 * @param (\Closure(): string)|null $readModuleRight Reads the `sale` module right of the current user.
	 */
	public function __construct(?\Closure $readModuleRight = null)
	{
		$this->readModuleRight = $readModuleRight ?? static function (): string {
			global $APPLICATION;

			return (string)$APPLICATION->GetGroupRight('sale');
		};
	}

	/** Reading a resource of the module. Parity with Controller::checkReadPermissionEntity(). */
	public function ensureModuleRead(): Result
	{
		return $this->ensureModuleRight(fn(string $right): bool => $right !== self::RIGHT_DENIED);
	}

	/** Writing a resource of the module. Parity with Controller::checkModifyPermissionEntity(). */
	public function ensureModuleModify(): Result
	{
		return $this->ensureModuleRight(fn(string $right): bool => $right >= self::RIGHT_WRITE);
	}

	/** Reading an order. */
	public function ensureOrderRead(): Result
	{
		return $this->ensureModuleRead();
	}

	/** Writing an order, including the exchange methods. */
	public function ensureOrderModify(): Result
	{
		return $this->ensureModuleModify();
	}

	/**
	 * @param callable(string): bool $isAllowed
	 */
	private function ensureModuleRight(callable $isAllowed): Result
	{
		$result = new Result();
		if (!$isAllowed((string)($this->readModuleRight)()))
		{
			$result->addError(new Error('Access denied', RestErrorCode::ACCESS_DENIED));
		}

		return $result;
	}
}
