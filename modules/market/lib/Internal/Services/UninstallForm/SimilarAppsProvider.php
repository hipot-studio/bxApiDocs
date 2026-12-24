<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Services\UninstallForm;

use Bitrix\Market\Application\Installed;
use Bitrix\Market\Internal\Services\AiSearch\AiEngine;
use Bitrix\Market\Rest\Actions;
use Bitrix\Market\Rest\Transport;

final class SimilarAppsProvider
{
	public const LIMIT = 6;

	public function getSimilar(string $appCode): array
	{
		try
		{
			$response = Transport::instance()->batch(
				[
					Actions::METHOD_AI_SEARCH_SIMILAR => [
						Actions::METHOD_AI_SEARCH_SIMILAR,
						['app_code' => $appCode, 'limit' => self::LIMIT],
					],
				],
				AiEngine::AI_SOCKET_TIMEOUT,
				AiEngine::AI_STREAM_TIMEOUT,
			);
		}
		catch (\Throwable)
		{
			return [];
		}

		return array_values(
			array_filter(
				$response[Actions::METHOD_AI_SEARCH_SIMILAR]['items'] ?? [],
				static fn(array $item): bool => (Installed::getByCode($item['app_code'])['ACTIVE'] ?? null) !== 'Y',
			),
		);
	}
}
