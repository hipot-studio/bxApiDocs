<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\Tax;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Web\Uri;

final class TaxUrlProvider
{
	public static function withDefaults(array $parameters, string $kind): array
	{
		$prefix = 'PATH_TO_' . $kind . '_';
		$names = [$prefix . 'LIST', $prefix . 'ADD', $prefix . 'EDIT', $prefix . 'SHOW'];
		if (count(array_filter($names, static fn (string $name): bool =>
			is_string($parameters[$name] ?? null) && $parameters[$name] !== ''
		)) === count($names))
		{
			return $parameters;
		}

		$router = Container::getInstance()->getRouter();
		$idParameter = $kind === 'VAT' ? 'vat_id' : 'tax_id';
		$editUrl = $router->getTaxEditUrl();
		$showUrl = $router->getTaxShowUrl();
		$defaults = [
			'PATH_TO_' . $kind . '_LIST' => $router->getTaxGridUrl()?->getUri() ?? '',
			'PATH_TO_' . $kind . '_ADD' => $editUrl?->getUri() ?? '',
			'PATH_TO_' . $kind . '_EDIT' => self::withId($editUrl, $idParameter),
			'PATH_TO_' . $kind . '_SHOW' => self::withId($showUrl, $idParameter),
		];

		foreach ($defaults as $name => $default)
		{
			if (!is_string($parameters[$name] ?? null) || $parameters[$name] === '')
			{
				$parameters[$name] = $default;
			}
		}

		return $parameters;
	}

	private static function withId(?Uri $url, string $idParameter): string
	{
		if ($url === null)
		{
			return '';
		}

		$placeholder = '#' . $idParameter . '#';
		$template = (clone $url)->addParams([$idParameter => $placeholder])->getUri();

		return str_replace(rawurlencode($placeholder), $placeholder, $template);
	}
}
