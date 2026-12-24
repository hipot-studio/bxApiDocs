<?php

declare(strict_types=1);

namespace Bitrix\AI\Service\RequestContext;

final class BizprocContext
{
	private const MAX_ID = '9223372036854775807';

	public function __construct(
		public readonly string $workflowId,
		public readonly ?string $initiatorId,
		public readonly string $nodeType,
		public readonly ?string $templateId = null,
		public readonly ?string $nodeId = null,
		public readonly ?string $feature = null,
		private readonly bool $companyQuota = false,
	)
	{
	}

	public function withCompanyQuota(): ?self
	{
		$scenario = match ($this->nodeType)
		{
			'agent_v1' => 'ai_agent_node_execute_v1_invoked',
			'agent_v2' => 'ai_agent_node_execute_v2_invoked',
			'search' => 'ai_search_node_invoked',
			default => null,
		};
		if ($scenario === null || $this->feature !== $scenario || !self::isPositiveId($this->templateId))
		{
			return null;
		}

		$billingFeature = $this->nodeType === 'search' ? 'ai.bizproc.agent_search' : 'ai.bizproc.agent';

		return new self(
			$this->workflowId,
			$this->initiatorId,
			$this->nodeType,
			$this->templateId,
			$this->nodeId,
			$billingFeature . '_' . $this->templateId,
			true,
		);
	}

	public function isCompanyQuota(): bool
	{
		return $this->companyQuota;
	}

	public function toArray(): array
	{
		return array_filter([
			'workflowId' => self::isPrintableId($this->workflowId) ? $this->workflowId : null,
			'initiatorId' => self::isPositiveId($this->initiatorId) ? $this->initiatorId : null,
			'nodeType' => in_array($this->nodeType, ['search', 'agent_v1', 'agent_v2'], true)
				? $this->nodeType : null,
			'templateId' => self::isPositiveId($this->templateId) ? $this->templateId : null,
			'nodeId' => self::isPrintableId($this->nodeId) ? $this->nodeId : null,
			'feature' => self::isFeature($this->feature) ? $this->feature : null,
		], static fn (?string $value): bool => $value !== null);
	}

	private static function isPrintableId(?string $value): bool
	{
		return $value !== null && preg_match('/^[\x20-\x7E]{1,64}$/D', $value) === 1;
	}

	private static function isFeature(?string $value): bool
	{
		return $value !== null && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $value) === 1;
	}

	private static function isPositiveId(?string $value): bool
	{
		return $value !== null
			&& preg_match('/^[1-9][0-9]{0,18}$/D', $value) === 1
			&& (strlen($value) < strlen(self::MAX_ID) || strcmp($value, self::MAX_ID) <= 0)
		;
	}
}
