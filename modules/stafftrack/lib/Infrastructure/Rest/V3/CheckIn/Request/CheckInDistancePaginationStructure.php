<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Request;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\Structure;

final class CheckInDistancePaginationStructure extends Structure
{
	public const MAX_LIMIT = 10;

	private const FIELD = 'pagination';
	private const NON_NEGATIVE_INTEGER_PATTERN = '/^\d+$/';

	private function __construct(
		private readonly int $limit,
		private readonly int $offset,
	)
	{
	}

	public static function createDefault(): self
	{
		return new self(self::MAX_LIMIT, 0);
	}

	/**
	 * @throws RequestValidationException
	 */
	public static function create(mixed $value, string $dtoClass, Request $request): self
	{
		if (!is_array($value))
		{
			self::throwInvalid();
		}

		$limit = self::toNonNegativeInt($value['limit'] ?? self::MAX_LIMIT);
		$offset = self::toNonNegativeInt($value['offset'] ?? 0);
		$page = self::toNonNegativeInt($value['page'] ?? 0);
		if ($limit === null || $limit < 1 || $limit > self::MAX_LIMIT || $offset === null || $page === null)
		{
			self::throwInvalid();
		}

		if ($page - 1 > intdiv(PHP_INT_MAX, $limit))
		{
			self::throwInvalid();
		}

		return new self($limit, $page > 0 ? ($page - 1) * $limit : $offset);
	}

	public function getLimit(): int
	{
		return $this->limit;
	}

	public function getOffset(): int
	{
		return $this->offset;
	}

	/**
	 * @throws RequestValidationException
	 */
	private static function throwInvalid(): never
	{
		$message = Loc::getMessage('STAFFTRACK_REST_CHECK_IN_PAGINATION_INVALID', ['#MAX_LIMIT#' => self::MAX_LIMIT]);

		throw new RequestValidationException([new Error((string)$message, self::FIELD)]);
	}

	private static function toNonNegativeInt(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value >= 0 ? $value : null;
		}

		if (is_string($value) && preg_match(self::NON_NEGATIVE_INTEGER_PATTERN, $value) === 1)
		{
			$number = filter_var($value, FILTER_VALIDATE_INT);

			return $number === false ? null : $number;
		}

		return null;
	}
}
