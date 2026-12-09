<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Analytics;

use Bitrix\Bizproc\Exception\EmptyWorkflowInstanceException;
use Bitrix\Bizproc\Public\Service\Analytics\Dictionary;
use Bitrix\Main\DB;
use Throwable;

/**
 * The category of an error as the dictionary names it: the closed set of the task, not the classes of the
 * exceptions. Neither a limit nor a timeout has an exception of its own yet, so nothing resolves to them.
 */
final class ErrorCategoryResolver
{
	/**
	 * Returns the category of the error a workflow was terminated with: wrong arguments are a validation,
	 * a failure of the database or of the stored instance is a system one, any other exception is a failed
	 * action, and what is not an exception at all is unknown.
	 *
	 * @param Throwable $error
	 * @return string
	 */
	public static function categoryOf(Throwable $error): string
	{
		if ($error instanceof \CBPArgumentException)
		{
			return Dictionary::ERROR_VALIDATION;
		}

		if ($error instanceof DB\Exception || $error instanceof EmptyWorkflowInstanceException)
		{
			return Dictionary::ERROR_SYSTEM;
		}

		return $error instanceof \Exception ? Dictionary::ERROR_ACTION : Dictionary::ERROR_UNKNOWN;
	}

	/**
	 * Returns the category a node named if the dictionary knows it, and unknown otherwise.
	 *
	 * @param string|null $category
	 * @return string
	 */
	public static function normalize(?string $category): string
	{
		return in_array($category, Dictionary::errorCategories(), true) ? $category : Dictionary::ERROR_UNKNOWN;
	}
}
