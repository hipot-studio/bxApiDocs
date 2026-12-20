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
	)
	{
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
