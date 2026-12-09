<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\BizprocDesigner\Internal\Service\TemplateEditAccess;

/**
 * Gate of the node settings operations of a Nodes template: the template right decides them, CreateWorkflow on
 * the document types involved never does. Any other template, and a request without a template, is left to
 * the existing code of the operation. The right itself is TemplateAccessService::canEditNodeSettings(), the
 * rule the bizproc core answers the same template by; the gate adds the strict mode and the grant. An operation
 * naming the activities it configures is admitted by the right only while each of them belongs to the Nodes
 * catalog (TemplateAccessService::canEditActivityNodeSettings()); otherwise it is left to its existing code too.
 */
class NodeSettingsAccess
{
	private TemplateAccessService $accessService;
	/** @var array<int, array> */
	private array $templateTypes = [];
	/** @var array<string, NodeSettingsDecision> */
	private array $decisions = [];

	public function __construct(?TemplateAccessService $accessService = null)
	{
		$this->accessService = $accessService ?? new TemplateAccessService();
	}

	/**
	 * @param string[] $activityTypes Types of the activities whose settings the operation reads or writes, as the
	 *   request names them; an empty type stands for an activity of no known type. None - the operation concerns
	 *   no activity of its own.
	 */
	public function decide(
		int $templateId,
		array $documentType,
		int $userId,
		NodeSettingsAccessMode $mode,
		array $activityTypes = [],
	): NodeSettingsDecision
	{
		if ($templateId <= 0)
		{
			return NodeSettingsDecision::notNodes();
		}

		$activityTypes = array_values(array_unique(array_map(strval(...), $activityTypes)));
		// A list naming one empty type differs from no list at all, so the types are not merely imploded.
		$key = implode('|', [
			$templateId,
			$userId,
			$mode->name,
			self::typeKey($documentType),
			serialize($activityTypes),
		]);

		return $this->decisions[$key] ??= $this->makeDecision(
			$templateId,
			$documentType,
			$userId,
			$mode,
			$activityTypes,
		);
	}

	/**
	 * @param string[] $activityTypes
	 */
	private function makeDecision(
		int $templateId,
		array $documentType,
		int $userId,
		NodeSettingsAccessMode $mode,
		array $activityTypes,
	): NodeSettingsDecision
	{
		$allowed = $this->canEditActivitiesNodeSettings($templateId, $documentType, $userId, $activityTypes);
		if ($allowed === null)
		{
			return NodeSettingsDecision::notNodes();
		}

		$templateType = $allowed ? $this->resolveTemplateType($templateId) : [];
		if (!$templateType)
		{
			return NodeSettingsDecision::refused();
		}

		if (!$documentType || self::typeKey($documentType) === self::typeKey($templateType))
		{
			return $this->grant($templateId, $templateType, $userId);
		}

		return $mode === NodeSettingsAccessMode::NodeDocument
			? $this->grant($templateId, $documentType, $userId)
			: NodeSettingsDecision::refused()
		;
	}

	/**
	 * The first answer other than a yes decides: a refusal of the template right, or an activity outside the
	 * Nodes catalog, which leaves the whole operation to its existing code.
	 *
	 * @param string[] $activityTypes
	 */
	private function canEditActivitiesNodeSettings(
		int $templateId,
		array $documentType,
		int $userId,
		array $activityTypes,
	): ?bool
	{
		if ($activityTypes === [])
		{
			return $this->canEditNodeSettings($templateId, $documentType, $userId);
		}

		foreach ($activityTypes as $activityType)
		{
			try
			{
				$allowed = $this->accessService->canEditActivityNodeSettings(
					$templateId,
					$activityType,
					$documentType,
					$userId,
				);
			}
			catch (\Throwable)
			{
				return false;
			}

			if ($allowed !== true)
			{
				return $allowed;
			}
		}

		return true;
	}

	private function canEditNodeSettings(int $templateId, array $documentType, int $userId): ?bool
	{
		try
		{
			return $this->accessService->canEditNodeSettings($templateId, $documentType, $userId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * The rule answers a yes or a no; the strict mode and the type of the grant need the type of the template.
	 */
	private function resolveTemplateType(int $templateId): array
	{
		if (!array_key_exists($templateId, $this->templateTypes))
		{
			try
			{
				$tpl = (new TemplateEditAccess($this->accessService))->resolve($templateId);
				$this->templateTypes[$templateId] = $tpl?->getDocumentComplexType() ?: [];
			}
			catch (\Throwable)
			{
				$this->templateTypes[$templateId] = [];
			}
		}

		return $this->templateTypes[$templateId];
	}

	/**
	 * A foreign type inside the admitted operation is answered by the same rule: the right is already checked,
	 * the rule adds the registration of the type as a document.
	 */
	private function grant(int $templateId, array $documentType, int $userId): NodeSettingsDecision
	{
		return NodeSettingsDecision::granted(
			new NodeSettingsGrant(
				$templateId,
				$documentType,
				fn(array $foreignType): bool => $this->canEditNodeSettings($templateId, $foreignType, $userId) === true,
			),
		);
	}

	private static function typeKey(array $documentType): string
	{
		return implode('|', array_map(strval(...), array_values($documentType)));
	}
}
