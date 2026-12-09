<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Mapper;

use Bitrix\Bizproc\Internal\Entity\Debugger\DebugTrace;
use Bitrix\Bizproc\Internal\Model\Debugger\DebugTraceTable;
use Bitrix\Bizproc\Internal\Model\Debugger\EO_DebugTrace;
use Bitrix\Bizproc\Internal\Service\Debugger\TraceValueNormalizer;
use Bitrix\Bizproc\Internal\Service\TestRun\IntentSanitizer;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;

final class DebugTraceOrmMapper
{
	/**
	 * @throws ArgumentException
	 */
	public function convertFromOrm(EO_DebugTrace $ormModel): DebugTrace
	{
		$context = Json::decode($ormModel->getContext());
		$storedData = $ormModel->getData();
		if (is_array($context))
		{
			unset($context[DebugTrace::PERSISTENCE_TOKEN_CONTEXT_KEY]);
		}

		return DebugTrace::mapFromArray([
			'id' => $ormModel->getId(),
			'debug_session_id' => $ormModel->getDebugSessionId(),
			'key' => $ormModel->getKey(),
			'type' => $ormModel->getType(),
			'message' => $ormModel->getMessage(),
			'data' => $storedData === null ? null : Json::decode($storedData),
			'context' => $context,
			'timestamp' => $ormModel->getTimestamp(),
		]);
	}

	/**
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public function convertToOrm(DebugTrace $entity): EO_DebugTrace
	{
		$ormModel = !$entity->isNew()
			? EO_DebugTrace::wakeUp($entity->getId())
			: DebugTraceTable::createObject();
		$normalizer = new TraceValueNormalizer();
		$sourceData = $entity->getData() ?? [];
		$data = $normalizer->normalizeMap($sourceData);
		$values = $sourceData['values'] ?? null;
		if ($values instanceof \stdClass && get_class($values) === \stdClass::class && get_object_vars($values) === [])
		{
			$data['values'] = $values;
		}
		$context = $entity->getContext() ?? [];
		$contextName = $context['name'] ?? null;
		$intent = IntentSanitizer::sanitize($context['intent'] ?? null);
		unset($context['intent']);
		$context = $normalizer->normalizeMap($context);
		if (is_string($contextName))
		{
			$context['name'] = $contextName;
		}
		if ($intent !== null)
		{
			$context['intent'] = $intent;
		}
		unset($context[DebugTrace::PERSISTENCE_TOKEN_CONTEXT_KEY]);
		if ($entity->getPersistenceToken() !== null)
		{
			$context = [DebugTrace::PERSISTENCE_TOKEN_CONTEXT_KEY => $entity->getPersistenceToken()] + $context;
		}

		$ormModel
			->setDebugSessionId($entity->getDebugSessionId())
			->setKey($entity->getKey())
			->setType($entity->getType()?->value)
			->setMessage($entity->getMessage())
			->setData(Json::encode($data))
			->setContext(Json::encode($context))
			->setTimestamp($entity->getTimestamp()?->getValue())
		;

		return $ormModel;
	}
}
