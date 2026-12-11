<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Exception\Tracking;

use Bitrix\Main\IO\Path;
use Bitrix\Main\Localization\LocalizableMessage;
use RuntimeException;

/**
 * A value of a point of tracking - a site, a value of the pool, a distribution or a setting - is refused before
 * anything is written.
 *
 * Unlike {@see TrackingValidationException}, the path names the input whole: `fields.address`, `value`,
 * `items.0.values`. The phrase of the refusal belongs to the language file of the class that created the
 * exception, so each service keeps the texts of its own checks.
 *
 * @internal
 */
final class TrackingPointInvalidException extends RuntimeException
{
	/**
	 * @param string $path the refused input, the whole path of it in the request
	 * @param string $phraseCode the phrase in the language file of the class creating the exception
	 * @param array<string, string|int|float> $replace
	 */
	public function __construct(
		public readonly string $path,
		public readonly string $phraseCode,
		public readonly array $replace = [],
	)
	{
		parent::__construct(sprintf('Tracking point input `%s` is invalid: %s.', $path, $phraseCode));
	}

	public function getLocalizableMessage(): LocalizableMessage
	{
		return new LocalizableMessage($this->phraseCode, $this->replace, null, Path::normalize($this->getFile()));
	}
}
