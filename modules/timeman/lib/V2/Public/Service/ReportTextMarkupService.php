<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Service;

use Bitrix\Timeman\V2\Internal\DI\Container;

/**
 * Restores the markup of a work report edited as plain text, for the modules that save a report on their own.
 */
final class ReportTextMarkupService
{
	/**
	 * Returns the text with the markup of its untouched lines taken from the base.
	 *
	 * @param string $baseReportText the marked up text the plain text was made of
	 * @param string $reportText the plain text as the person left it
	 * @return string
	 */
	public function restoreMarkup(string $baseReportText, string $reportText): string
	{
		return Container::getInstance()->getReportTextMarkupMerger()->merge($baseReportText, $reportText);
	}
}
