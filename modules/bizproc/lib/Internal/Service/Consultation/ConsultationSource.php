<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Consultation;

/**
 * The page the consultation form is opened from. The value goes to the form as the source preset.
 */
enum ConsultationSource: string
{
	case AiAgents = 'bizproc.ai-agents';
	case UserProcesses = 'bizproc.user-processes';

	/**
	 * Each page has its own form id, so the client cache of loaded forms keeps the presets of the pages apart.
	 */
	public function getFormId(): string
	{
		return match ($this)
		{
			self::AiAgents => 'bizproc-ai-agents-consultation',
			self::UserProcesses => 'bizproc-user-processes-consultation',
		};
	}
}
