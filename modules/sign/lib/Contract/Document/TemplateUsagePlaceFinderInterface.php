<?php

namespace Bitrix\Sign\Contract\Document;

use Bitrix\Sign\Result\Service\Sign\Document\Template\UsagePlaceSearchResult;

/**
 * Port of the search for places where a template is occupied in processes. Behind it either our
 * own lookup with a time budget or a service of the bizproc module can stand: the implementation
 * is replaced without a release of the feature itself.
 */
interface TemplateUsagePlaceFinderInterface
{
	public function findByTemplateUid(string $templateUid, int $limit): UsagePlaceSearchResult;
}
