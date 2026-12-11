<?php

declare(strict_types=1);

namespace Bitrix\Booking\Integration\BizProc\NodeFilter;

use Bitrix\Bizproc\Public\Activity\Interface\FilterResultPropertyResolver as FilterResultPropertyResolverInterface;
use Bitrix\Bizproc\Public\Activity\Interface\FixedDocumentComplexActivity;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;

final class FilterResultPropertyResolver implements FilterResultPropertyResolverInterface
{
	public function supports(\CBPActivity $activity): bool
	{
		$documentType = $activity instanceof FixedDocumentComplexActivity
			? $activity::getDocumentTypeForNodeAction()
			: $activity->getDocumentType()
		;

		return ($documentType[0] ?? null) === BookingDocument::MODULE_ID;
	}

	public function resolveProperties(\CBPActivity $activity): array
	{
		return Resolver::resolveDocuments($activity);
	}
}
