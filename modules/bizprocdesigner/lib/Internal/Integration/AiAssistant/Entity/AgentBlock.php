<?php

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity;

use Bitrix\Main\Type\Contract\Arrayable;

final class AgentBlock implements Arrayable
{
	public function __construct(
		public readonly string $type,
		public readonly string $title,
		public readonly string $id,
		public readonly AgentSettingCollection $settings,
		public readonly ?string $description = null,
		public readonly ?string $presetId = null,
		/** Nested rules projection (DTO-01) for complex nodes; null for simple/operator nodes */
		public readonly ?AgentComplexRules $rules = null,
		/**
		 * Read-only projection of the block's output (return) properties, shape
		 * `[{id, name, type, multiple, default}]`. Emitted only on the reverse path (`template.get`) so the
		 * agent can build `{=<blockId>:<outputProperty>}` references - e.g. a complex sub-action `document`
		 * pointing at a source trigger's `ReturnDocument`. Empty for blocks that expose no outputs.
		 *
		 * Not consumed on the forward path (draft.add): {@see \Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\AgentBlockValidator}
		 * never reads it, so a naive re-send of the reverse output ignores the field.
		 *
		 * @var list<array{id: string, name: string, type: string, multiple: bool, default: mixed}>
		 */
		public readonly array $returnProperties = [],
		/**
		 * Ids of the blocks logically grouped by a frame overlay (DTO-01). Same field name on both
		 * directions: on the forward path (draft.add) the REST agent sets membership; on the reverse path
		 * (template.get) the server computes it. Empty for every non-frame block.
		 *
		 * @var list<string>
		 */
		public readonly array $memberBlockIds = [],
		/** Frame background/border colour name (DTO-01); null when the block carries no frame styling. */
		public readonly ?string $frameColorName = null,
		/** Frame free-text content in BBCode (DTO-01); null when the block carries no frame styling. */
		public readonly ?string $frameContent = null,
		/**
		 * Validator mark of a pool the agent adds under an id that no pool of the handed graph carries. Layout,
		 * converter and frame check build such a pool from {@see NewPoolTemplate} instead of a saved snapshot.
		 * Server-side only: never serialized back to the agent.
		 */
		public readonly bool $authoredPool = false,
		/**
		 * Read-only projection of the lanes of a pool ({@see PoolLanesView}), emitted only to the REST agent on the
		 * reverse path. The write path never applies it: the pool is carried over from its saved snapshot.
		 *
		 * @var list<array{id: string, title: string, activityIds: list<string>}>|null
		 */
		public readonly ?array $poolLanes = null,
		/**
		 * Whether a frame is folded into its header plate (DTO-01, optional). Emitted on the reverse path only for
		 * a collapsed frame; null - absent - is an expanded frame, as for any agent that does not know the field.
		 */
		public readonly ?bool $frameCollapsed = null,
		/**
		 * Stacking position of a frame (DTO-01, optional): negative below the nodes, positive above them. Emitted on
		 * the reverse path only when it differs from the default; null - absent - is the default
		 * ({@see \Bitrix\BizprocDesigner\Internal\Entity\FrameData::DEFAULT_Z_ORDER}).
		 */
		public readonly ?int $frameZOrder = null,
	) {}

	public function toArray(): array
	{
		$array = [
			'type' => $this->type,
			'title' => $this->title,
			'id' => $this->id,
			'settings' => $this->settings->toArray(),
			'description' => $this->description,
			'presetId' => $this->presetId,
		];

		if ($this->rules !== null)
		{
			$array['rules'] = $this->rules->toArray();
		}

		if ($this->returnProperties !== [])
		{
			$array['returnProperties'] = $this->returnProperties;
		}

		if ($this->memberBlockIds !== [])
		{
			$array['memberBlockIds'] = $this->memberBlockIds;
		}

		if ($this->frameColorName !== null)
		{
			$array['frameColorName'] = $this->frameColorName;
		}

		if ($this->frameContent !== null)
		{
			$array['frameContent'] = $this->frameContent;
		}

		if ($this->frameCollapsed !== null)
		{
			$array['frameCollapsed'] = $this->frameCollapsed;
		}

		if ($this->frameZOrder !== null)
		{
			$array['frameZOrder'] = $this->frameZOrder;
		}

		if ($this->poolLanes !== null)
		{
			$array[PoolLanesView::FIELD] = $this->poolLanes;
		}

		return $array;
	}
}
