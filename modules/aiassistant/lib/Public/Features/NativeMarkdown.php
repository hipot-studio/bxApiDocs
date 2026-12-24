<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Public\Features;

use Bitrix\AI\Analytics\ReleaseTrackedFlag;
use Bitrix\Main\Config\Option;

final class NativeMarkdown extends ReleaseTrackedFlag
{
	protected function getReleaseId(): string
	{
		return 'nativeMarkdownEnabled';
	}

	public function enabledByDefault(): bool
	{
		return Option::get('aiassistant', 'native_markdown_enabled', 'N') === 'Y';
	}
}
