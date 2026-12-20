<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Bizproc;

use Bitrix\Bizproc\Starter\Constraint\BPDesignerConstraint;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;

class AppEventStarter
{
	public const BIZPROC_UNAVAILABLE = 'BIZPROC_UNAVAILABLE';
	public const TARIFF_RESTRICTED = 'TARIFF_RESTRICTED';

	private const TRIGGER_CODE = 'VibecodeconnectorAppEventTrigger';
	private const RULES_MISMATCH = 'VIBECODECONNECTOR_APP_EVENT_RULES_MISMATCH';
	private const AUTHOR_REFUSAL = 'authorRefusal';

	public function refusal(): ?string
	{
		if (!Loader::includeModule('bizproc'))
		{
			return self::BIZPROC_UNAVAILABLE;
		}

		if (!ServiceLocator::getInstance()->get(BPDesignerConstraint::class)->isSatisfied())
		{
			return self::TARIFF_RESTRICTED;
		}

		return null;
	}

	public function start(int $ownerId, int $catalogItemId, mixed $data): Result
	{
		$result = new Result();
		try
		{
			$starter = $this->createStarter();
			$starter->addEvent(
				self::TRIGGER_CODE,
				[],
				['Data' => $data, 'CatalogItemId' => $catalogItemId],
				\CBPDocumentEventType::Trigger,
				$ownerId,
				selectionKey: (string)$catalogItemId,
			);
		}
		catch (SystemException $failure)
		{
			return $result->setData(['accepted' => false])->addError(new Error(
				sprintf('App event of catalog item %d: the start could not be prepared', $catalogItemId),
				customData: $failure,
			));
		}

		try
		{
			$started = $starter->setDelay(0)->start();
		}
		catch (SystemException $failure)
		{
			return $result->setData(['accepted' => true])->addError(new Error(
				sprintf('App event of catalog item %d: the start failed, its outcome is unknown', $catalogItemId),
				customData: $failure,
			));
		}

		$failures = array_filter(
			$started->getErrors(),
			static fn(Error $error): bool => $error->getCode() !== self::RULES_MISMATCH,
		);
		foreach ($started->getErrors() as $error)
		{
			$refusal = $error->getCustomData();
			if (
				$error->getCode() === self::RULES_MISMATCH
				&& is_array($refusal)
				&& isset($refusal[self::AUTHOR_REFUSAL])
			)
			{
				// the controller logs custom data of an error as the previous exception, so the report carries none
				$result->addError(new Error(sprintf(
					'App event of catalog item %d: template %d is refused: %s',
					$catalogItemId,
					$refusal['templateId'],
					$refusal[self::AUTHOR_REFUSAL],
				)));
			}
		}
		if (!$started->getWorkflowIds())
		{
			return $result->setData(['accepted' => !$failures]);
		}

		$result->setData(['accepted' => true]);
		if ($failures)
		{
			$result->addError(new Error(sprintf(
				'App event of catalog item %d started a part of the processes, the others failed: %s',
				$catalogItemId,
				implode('; ', array_map(
					static fn(Error $error): string => $error->getCode() . ' ' . $error->getMessage(),
					$failures,
				)),
			)));
		}

		return $result;
	}

	protected function createStarter(): Starter
	{
		return Starter::getByScenario(Scenario::onEvent);
	}
}
