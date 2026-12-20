<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Field;

use Bitrix\Im\V2\Message\BlocksBuilder\BuilderError;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Field\Buttons\Type;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\BlockType;
use Bitrix\Im\V2\Result;

class Action extends AbstractField
{
	private const ALLOWED_ELEMENT_TYPES = [
		Type::LinkButton,
	];

	public function validate(mixed $field, ?BlockType $blockType = null): Result
	{
		$result = new Result();

		if ($field === null || $blockType !== BlockType::Map)
		{
			return $result->setResult(null);
		}

		if (!is_array($field))
		{
			return $result->addError(new BuilderError(BuilderError::INVALID_ACTION_FIELD));
		}

		$type = $this->resolveElementType($field, self::ALLOWED_ELEMENT_TYPES);
		if ($type === null)
		{
			return $result->addError(new BuilderError(BuilderError::FOOTER_WRONG_ELEMENT_TYPE));
		}

		$targetResult = $this->validateElementTarget($field, $type);
		if (!$targetResult->isSuccess())
		{
			return $targetResult;
		}

		return $result->setResult(['type' => $type->value] + $targetResult->getResult());
	}
}
