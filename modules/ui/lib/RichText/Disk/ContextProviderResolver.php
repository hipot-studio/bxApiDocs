<?php

declare(strict_types=1);

namespace Bitrix\UI\RichText\Disk;

use Bitrix\Main\Loader;
use Throwable;

final class ContextProviderResolver
{
	/** @return array{claims: array, provider: ContextProvider}|null */
	public function resolve(string $signedScope, int $userId, int $now): ?array
	{
		$claims = (new SignedScope())->resolveForUser($signedScope, $userId, $now);
		if ($claims === null)
		{
			return null;
		}
		$moduleId = $claims['moduleId'];
		$providerClass = $claims['providerClass'];

		try
		{
			if (!Loader::includeModule($moduleId) || !is_subclass_of($providerClass, ContextProvider::class))
			{
				return null;
			}

			return ['claims' => $claims, 'provider' => new $providerClass()];
		}
		catch (Throwable)
		{
			return null;
		}
	}
}
