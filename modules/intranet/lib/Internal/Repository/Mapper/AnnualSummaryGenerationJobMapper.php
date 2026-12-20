<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Repository\Mapper;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJob;
use Bitrix\Intranet\Internal\Model\AnnualSummaryGenerationBatchTable;
use Bitrix\Intranet\Internal\Model\EO_AnnualSummaryGenerationBatch;

final class AnnualSummaryGenerationJobMapper
{
	public function convertFromOrm(EO_AnnualSummaryGenerationBatch $model): GenerationJob
	{
		return new GenerationJob($model->getId(), $model->getUserId(), $model->getCardType(), $model->getStatus());
	}

	public function convertToOrm(GenerationJob $job): EO_AnnualSummaryGenerationBatch
	{
		return AnnualSummaryGenerationBatchTable::wakeUpObject($job->getId())->setStatus($job->getStatus());
	}
}
