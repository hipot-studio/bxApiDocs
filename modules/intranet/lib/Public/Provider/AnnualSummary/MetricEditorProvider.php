<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Provider\AnnualSummary;

use Bitrix\Intranet\Internal\Repository\AnnualSummaryRepository;
use Bitrix\Intranet\Internal\Service\AnnualSummary\MetricCatalog;
use Bitrix\Intranet\Public\Dto\AnnualSummary\MetricEditorData;
use Bitrix\Intranet\Public\Service\AnnualSummary\AdminAccess;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectNotFoundException;

final class MetricEditorProvider
{
	public function getByUserId(int $userId): MetricEditorData
	{
		(new AdminAccess())->assertAllowed();
		if ($userId <= 0 || $userId > MetricCatalog::MAX_TOTAL)
		{
			throw new ArgumentException('User ID must be a positive int32.', 'userId');
		}

		$user = (new UserRepository())->getUserById($userId);
		if ($user === null)
		{
			throw new ObjectNotFoundException('User is unavailable.');
		}

		$summaries = (new AnnualSummaryRepository())->findByUserId($userId)->getByCodeMap();
		$fields = [];
		foreach ((new MetricCatalog())->getEditorFields() as $field)
		{
			$field['value'] = ($summaries[$field['code']] ?? null)?->getTotal();
			$fields[] = $field;
		}

		return new MetricEditorData(
			[
				'id' => $userId,
				'name' => $user->getFormattedName(true, false),
			],
			$fields,
		);
	}
}
