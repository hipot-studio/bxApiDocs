<?php

declare(strict_types=1);

namespace Bitrix\AI\Service\RequestContext;

use Bitrix\AI\Context;
use Bitrix\AI\Public\Dto\ModeSnapshot;

/** Selects the existing wire identity expected by the usage classifier. */
final class OutboundFeature
{
	private const NUMERIC_CONTEXT_FEATURES = [
		'crm' => [
			'crm_call_assessment_settings_prompt',
			'crm_repeat_sale_segment_prompt',
			'crm_timeline_comment_editor',
			'crm_timeline_todo_editor_add_item',
			'crm_timeline_todo_editor_update_item',
		],
		'landing' => ['image_site'],
	];

	public static function fromContext(Context $context, ?ModeSnapshot $mode = null): string
	{
		$module = $context->getModuleId();
		$feature = $context->getFeatureCode();
		$contextId = $context->getContextId();

		if ($mode?->getMode() === ModeSnapshot::PERSONAL)
		{
			return match ($module . '.' . $contextId)
			{
				'landing.landing_site_copilot_text' => 'bitrixgpt.chat.landing_site_text',
				'landing.landing_site_copilot_image' => 'bitrixgpt.chat.landing_site_image',
				default => FeatureTag::fromContext($context)->value,
			};
		}

		if ($module === 'crm' && $contextId === 'generate_client_summary' && $feature === '')
		{
			return 'ai.crm.analyze_communication';
		}
		if ($mode?->isCompany() && $module === 'bizproc' && $contextId === 'ai_activity' && $feature === '')
		{
			// The billing classifier already recognizes the legacy label for this activity.
			return FeatureTag::fromContext(Context::getFake())->value;
		}

		if ($module === 'landing' && $feature === 'image_site'
			&& preg_match('/^image_site_settings_([1-9][0-9]*)$/D', $contextId, $matches) === 1)
		{
			return FeatureTag::fromContext(new Context('landing', 'image_site_' . $matches[1]))->value;
		}

		if (in_array($feature, self::NUMERIC_CONTEXT_FEATURES[$module] ?? [], true))
		{
			$pattern = '/^' . preg_quote($feature, '/') . '_[0-9]+$/D';
		}
		else
		{
			$pattern = match ($module . '.' . $feature) {
				'crm.uf_richtext' => '/^uf-[A-Za-z0-9_-]+$/D',
				'tasks.comments_task' => '/^comments_[0-9]+$/D',
				default => null,
			};
		}

		if ($pattern !== null && preg_match($pattern, $contextId) === 1)
		{
			return FeatureTag::fromContext(new Context($module, $contextId))->value;
		}

		return FeatureTag::fromContext($context)->value;
	}
}
