<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Template;

use Bitrix\Bizproc\Public\Entity\Template\NodesInstaller;

/**
 * Puts the phrases of a system node template in place at install time. A value that is the placeholder
 * alone becomes the phrase as it is. A placeholder inside a longer value - a literal of an expression,
 * a JSON of blocks - becomes the phrase prepared by {@see NodesInstaller::prepareEmbeddedMessage()}.
 */
final class NodeMessageResolver
{
	private const WRAPPER = '###';
	private const EMBEDDED_PLACEHOLDER = '/###([A-Z][A-Z0-9_]*)###/';

	/**
	 * @param array<string, string> $messages phrases of the template language by code
	 */
	public function resolve(array $template, array $messages, NodesInstaller $installer): array
	{
		array_walk_recursive($template, function (&$item) use ($messages, $installer): void {
			if (is_string($item))
			{
				$item = $this->resolveString($item, $messages, $installer);
			}
		});

		return $template;
	}

	private function resolveString(string $value, array $messages, NodesInstaller $installer): string
	{
		$wholeCode = $this->getWholePlaceholderCode($value);
		if ($wholeCode !== null)
		{
			return $installer->prepareMessage($wholeCode, $messages[$wholeCode] ?? $wholeCode);
		}

		if (!str_contains($value, self::WRAPPER))
		{
			return $value;
		}

		return preg_replace_callback(
			self::EMBEDDED_PLACEHOLDER,
			static fn(array $match): string => $installer->prepareEmbeddedMessage(
				$match[1],
				$messages[$match[1]] ?? $match[1],
			),
			$value,
		);
	}

	private function getWholePlaceholderCode(string $value): ?string
	{
		if (!str_starts_with($value, self::WRAPPER) || !str_ends_with($value, self::WRAPPER))
		{
			return null;
		}

		$code = substr($value, strlen(self::WRAPPER), -strlen(self::WRAPPER));

		return str_contains($code, self::WRAPPER) ? null : $code;
	}
}
