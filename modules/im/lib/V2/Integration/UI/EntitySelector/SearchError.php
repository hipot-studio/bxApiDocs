<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

use Bitrix\Im\V2\Error;
use Bitrix\Main\Localization\Loc;

class SearchError extends Error
{
	public const
		SEARCH_QUERY_TOO_SHORT = 'SEARCH_QUERY_TOO_SHORT',
		SEARCH_CONTEXT_CHAT_ACCESS_DENIED = 'SEARCH_CONTEXT_CHAT_ACCESS_DENIED',
		SEARCH_INPUT_INVALID = 'SEARCH_INPUT_INVALID',
		SEARCH_INPUT_TOO_LARGE = 'SEARCH_INPUT_TOO_LARGE',
		SEARCH_ENTITY_NOT_ALLOWED = 'SEARCH_ENTITY_NOT_ALLOWED',
		SEARCH_UNAVAILABLE = 'SEARCH_UNAVAILABLE';

	private const MESSAGE_PREFIX = 'IM_ENTITY_SELECTOR_SEARCH_ERROR_';

	public function __construct(string $code, ...$args)
	{
		// The base constructor publishes the first string arguments as the message and the
		// description. Both stay the static phrases of this class.
		$customData = [];
		if ($args !== [])
		{
			$last = $args[array_key_last($args)];
			if (is_array($last))
			{
				$customData = $last;
			}
		}

		parent::__construct($code, $customData);
	}

	protected function loadErrorMessage($code, $replacements): string
	{
		return $this->loadStaticPhrase((string)$code);
	}

	protected function loadErrorDescription($code, $replacements): string
	{
		return $this->loadStaticPhrase((string)$code . '_DESC');
	}

	private function loadStaticPhrase(string $suffix): string
	{
		// Placeholders are not applied: they would copy caller input into the phrase.
		return Loc::getMessage(self::MESSAGE_PREFIX . $suffix) ?: '';
	}
}
