<?php

namespace Bitrix\Location\Common;

use Bitrix\Main\Engine\Action;
use Bitrix\Main\Error;

/**
 * Rejects a controller action whose arguments contain an invalid language identifier.
 */
trait LanguageIdCheckTrait
{
	protected function processBeforeAction(Action $action): bool
	{
		if (!parent::processBeforeAction($action))
		{
			return false;
		}

		if ($this->hasInvalidLanguageId($action->getArguments()))
		{
			$this->addError(new Error('Invalid language identifier', LanguageId::INVALID_ERROR_CODE));

			return false;
		}

		return true;
	}

	private function hasInvalidLanguageId(array $arguments): bool
	{
		$containers = [
			$arguments,
			$arguments['location'] ?? null,
			$arguments['address'] ?? null,
			$arguments['address']['location'] ?? null,
		];

		foreach ($containers as $container)
		{
			if (
				is_array($container)
				&& array_key_exists('languageId', $container)
				&& !LanguageId::isValid($container['languageId'])
			)
			{
				return true;
			}
		}

		return false;
	}
}
