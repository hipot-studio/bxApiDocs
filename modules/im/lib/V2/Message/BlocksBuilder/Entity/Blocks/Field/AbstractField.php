<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Field;

use Bitrix\Im\V2\Message\BlocksBuilder\BuilderError;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Field\Buttons\Type;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\BlockType;
use Bitrix\Im\V2\Result;

abstract class AbstractField
{
	protected static array $instances = [];

	abstract public function validate(mixed $field, ?BlockType $blockType = null): Result;

	protected function __construct()
	{}

	public static function getInstance(): AbstractField
	{
		static::$instances[static::class] ??= new static();

		return static::$instances[static::class];
	}

	protected static function validateBoolValue(mixed $value): bool
	{
		if (is_bool($value))
		{
			return $value;
		}

		return in_array(mb_strtoupper((string)$value), ['Y', '1', 'TRUE'], true);
	}

	protected function isAllowedUrl(string $url): bool
	{
		return (bool)preg_match('~^(?:/(?!/)|https?://[^/?#]+)~i', $url);
	}

	/**
	 * @param Type[] $allowedTypes
	 */
	protected function resolveElementType(array $element, array $allowedTypes): ?Type
	{
		$type = Type::tryFrom((string)($element['type'] ?? ''));

		return in_array($type, $allowedTypes, true) ? $type : null;
	}

	protected function validateElementTarget(array $element, Type $type): Result
	{
		$result = new Result();

		if ($type === Type::LinkButton)
		{
			$url = $element['url'] ?? null;
			if (!is_string($url) || $url === '' || !$this->isAllowedUrl($url))
			{
				return $result->addError(new BuilderError(BuilderError::FOOTER_INVALID_URL));
			}

			return $result->setResult(['url' => $url]);
		}

		$actionId = $element['actionId'] ?? null;
		if (!is_string($actionId) || $actionId === '')
		{
			return $result->addError(new BuilderError(BuilderError::FOOTER_EMPTY_ACTION_ID));
		}

		return $result->setResult([
			'actionId' => $actionId,
			'actionParams' => is_array($element['actionParams'] ?? null) ? $element['actionParams'] : null,
		]);
	}
}
