<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Im\Param;

use Bitrix\AiAssistant\Core\Dto\RepeatUsageContextDto;
use Bitrix\Im\V2\Message\Param;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

/**
 * Hidden snapshot of the usage attribution a repeat was made from. It is a JSON parameter, so the
 * value lives in PARAM_JSON and PARAM_VALUE stays empty.
 *
 * A snapshot that cannot be decoded must not look like a missing one - that would silently charge
 * the repeat to the wrong user - so the raw string is kept as the value and the DTO factory turns
 * it into an exception.
 */
final class RepeatUsageContextParam extends Param
{
	// Stored rows in b_im_message_param and the type declaration sent to im are keyed by these
	// literals, so a rename orphans every snapshot written before it.
	public const NAME = 'AI_ASSISTANT_REPEAT_USAGE_CONTEXT';
	public const VERSION_PARAM_NAME = 'AI_ASSISTANT_REPEAT_USAGE_CONTEXT_VERSION';

	protected ?string $type = Param::TYPE_JSON;

	/**
	 * @throws \UnexpectedValueException when the value is not a snapshot of the current version.
	 */
	public function setValue($value): self
	{
		if ($value === null)
		{
			return $this->unsetValue();
		}

		$this->value = RepeatUsageContextDto::fromMessageParamValue($value)->toMessageParamValue();
		$this->jsonValue = Json::encode($this->value);
		$this->markChanged();

		return $this;
	}

	public function saveValueFilter($value)
	{
		return '';
	}

	public function saveJsonFilter($value)
	{
		return $this->jsonValue;
	}

	public function loadJsonFilter($value)
	{
		if (empty($value))
		{
			return null;
		}

		try
		{
			$this->value = Json::decode($value);
		}
		catch (ArgumentException)
		{
			$this->value = $value;
		}

		return $value;
	}
}
