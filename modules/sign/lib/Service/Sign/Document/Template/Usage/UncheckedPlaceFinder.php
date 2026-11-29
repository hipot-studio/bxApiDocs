<?php

namespace Bitrix\Sign\Service\Sign\Document\Template\Usage;

use Bitrix\Sign\Contract\Document\TemplateUsagePlaceFinderInterface;
use Bitrix\Sign\Result\Service\Sign\Document\Template\UsagePlaceSearchResult;

/**
 * Stands behind the port while the search itself is not implemented: answers that the places were
 * not checked, which keeps an empty list from meaning "the template is used nowhere". The client of
 * this increment shows the folder only and does not read the flag yet.
 */
final class UncheckedPlaceFinder implements TemplateUsagePlaceFinderInterface
{
	public function findByTemplateUid(string $templateUid, int $limit): UsagePlaceSearchResult
	{
		return UsagePlaceSearchResult::createUnchecked();
	}
}
