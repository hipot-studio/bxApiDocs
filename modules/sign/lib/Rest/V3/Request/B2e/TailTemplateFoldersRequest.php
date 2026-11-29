<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Request\B2e;

use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Rest\V3\Exception\InvalidPaginationException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Sign\Rest\V3\Request\SignRestRequest;

/**
 * Input of sign.b2e.template.folder.tail: an optional cursor of the core form.
 *
 * The cursor is parsed here rather than by CursorStructure of the core: that one refuses the digit string
 * value TailResponse answers with, and lets through a negative limit, a descending order and any field.
 * A limit above the maximum is cut by the operation, not refused.
 */
final class TailTemplateFoldersRequest extends SignRestRequest
{
	private const CURSOR_FIELD = 'id';
	private const CURSOR_ORDER = 'ASC';
	private const DEFAULT_LIMIT = 50;

	/**
	 * @var array{field?: string, value?: int|string, order?: string, limit?: int|string}|null
	 */
	public ?array $cursor = null;

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): static
	{
		$request = parent::create($httpRequest, $dtoClass, $options);

		if ($request->cursor !== null)
		{
			$request->checkCursor();
		}

		return $request;
	}

	public function getAfterId(): int
	{
		return (int)($this->cursor['value'] ?? 0);
	}

	public function getLimit(): int
	{
		return (int)($this->cursor['limit'] ?? self::DEFAULT_LIMIT);
	}

	protected static function getNestedShapes(): array
	{
		return [
			'cursor' => ['field' => 'string', 'value' => 'int', 'order' => 'string', 'limit' => 'int'],
		];
	}

	private function checkCursor(): void
	{
		$errors = [];

		if (($this->cursor['field'] ?? null) !== self::CURSOR_FIELD)
		{
			$errors[] = new Error('The cursor field must be id', 'cursor.field');
		}

		if (!isset($this->cursor['value']) || (int)$this->cursor['value'] < 0)
		{
			$errors[] = new Error('A cursor value of 0 or greater is expected', 'cursor.value');
		}

		$order = $this->cursor['order'] ?? self::CURSOR_ORDER;
		if (strtoupper($order) !== self::CURSOR_ORDER)
		{
			$errors[] = new Error('Only the ASC cursor order is supported', 'cursor.order');
		}

		if ($errors !== [])
		{
			throw new RequestValidationException($errors);
		}

		if ($this->getLimit() < 1)
		{
			// the parameter is named instead of its value: refusals do not echo the request
			throw new InvalidPaginationException('cursor.limit');
		}
	}
}
