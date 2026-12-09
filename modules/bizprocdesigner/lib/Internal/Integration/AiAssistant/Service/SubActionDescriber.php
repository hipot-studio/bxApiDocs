<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service;

use Bitrix\Bizproc\Internal\Entity\Activity\Result\ActivityAiDescriptionResult;
use Bitrix\BizprocDesigner\Internal\Entity\SubActionDescription;
use Bitrix\Main\Result;

/**
 * Describes complex-node sub-actions: the single place the AI description of a sub-action is asked for
 * ({@see \Bitrix\Bizproc\Service\AiDescription::getActivityDescription}).
 *
 * Each pair of a code (case-insensitive) and an effective document type is read once per instance, so the number
 * of reads is a function of the distinct pairs asked for, not of how many times they are asked. The document type
 * is the node's effective one ({@see \Bitrix\BizprocDesigner\Internal\Service\Activity\NodeFilterAvailability}).
 *
 * Failure isolation: no document type, or a non-successful answer (an unresolvable or broken sub-action), yields
 * an empty description for that one sub-action; a failed pair is remembered like a described one.
 *
 * Not final: {@see self::readDescription()} is the seam the reads are counted through.
 */
class SubActionDescriber
{
	/** @var array<string, SubActionDescription> */
	private array $descriptions = [];

	public function describe(string $activityCode, ?array $documentType): SubActionDescription
	{
		if ($documentType === null)
		{
			return SubActionDescription::empty();
		}

		$key = mb_strtolower($activityCode) . '|' . implode(',', $documentType);

		return $this->descriptions[$key] ??= $this->buildDescription($activityCode, $documentType);
	}

	/**
	 * The single read of the description from the runtime of bizproc, kept apart from the memory above so that
	 * the reads can be counted: the runtime remembers descriptions itself, so they are unobservable from answers.
	 */
	protected function readDescription(string $activityCode, array $documentType): Result|ActivityAiDescriptionResult
	{
		return \CBPRuntime::getRuntime()
			->getAiDescriptionService()
			->getActivityDescription($activityCode, $documentType)
		;
	}

	private function buildDescription(string $activityCode, array $documentType): SubActionDescription
	{
		$result = $this->readDescription($activityCode, $documentType);

		if ($result instanceof ActivityAiDescriptionResult)
		{
			return SubActionDescription::fromResult($result);
		}

		return SubActionDescription::empty();
	}
}
