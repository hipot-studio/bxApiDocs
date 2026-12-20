<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete;

use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\AbstractMicroserviceClient;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\VibecodeUserFields;

final class CatalogApplicationDeleteClient extends AbstractMicroserviceClient
{
	use VibecodeUserFields;

	public const TIMEOUT_SECONDS = 60;

	private const ACTION = 'catalog.application.delete';
	private const PROTOCOL_ERROR_CODE = 'PROTOCOL_ERROR';

	private bool $envelopeParsed = false;

	public function delete(int $catalogItemId, int $userId): CatalogApplicationDeleteReply
	{
		$this->envelopeParsed = false;

		try
		{
			$result = $this->performRequest(self::ACTION, [
				'catalog_item_id' => $catalogItemId,
				'user_id' => $userId,
			] + $this->buildVibecodeUserFields($userId));
		}
		catch (\Throwable)
		{
			return CatalogApplicationDeleteReply::unreadable();
		}

		if (!$this->envelopeParsed)
		{
			return CatalogApplicationDeleteReply::unreadable();
		}

		if ($result->isSuccess())
		{
			return CatalogApplicationDeleteReply::success($result->getData());
		}

		return CatalogApplicationDeleteReply::error($this->errorCodesOf($result));
	}

	public function getHttpClientParameters(): array
	{
		return array_replace(parent::getHttpClientParameters(), [
			'streamTimeout' => self::TIMEOUT_SECONDS,
		]);
	}

	protected function createAnswerForJsonResponse($queryResult, $response, $errors, $status): Result
	{
		$result = parent::createAnswerForJsonResponse($queryResult, $response, $errors, $status);

		$this->envelopeParsed = $queryResult
			&& (int)$status === 200
			&& !in_array(self::PROTOCOL_ERROR_CODE, $this->errorCodesOf($result), true)
		;

		return $result;
	}

	/**
	 * @return list<string>
	 */
	private function errorCodesOf(Result $result): array
	{
		return array_map(static fn ($error): string => (string)$error->getCode(), $result->getErrors());
	}
}
