<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Main\ArgumentException;

final class PreparedTextsCatalog
{
	private const METRICS = [
		'crm.closed_deals' => CrmTexts::class,
		'tasks.completed_tasks' => TaskTexts::class,
		'im.sent_messages' => MessageTexts::class,
		'disk.created_boards' => BoardTexts::class,
		'bizproc.started_workflows' => WorkflowTexts::class,
		'socialnetwork.created_ai_projects' => ProjectTexts::class,
		'tasks.created_audio_tasks' => AudioTaskTexts::class,
		'stafftrack.checkins' => CheckInTexts::class,
		'note.created_collections' => KnowledgeTexts::class,
		'call.calls_count' => CallTexts::class,
		'ai.chat_requests_total' => AiTexts::class,
		'im.received_reactions' => ReactionTexts::class,
		'vibecodeconnector.cowork_active_minutes' => CoworkTexts::class,
	];

	public function __construct(private readonly ?string $language = null)
	{
	}

	public function getMetric(string $metricCode): MetricTextsInterface
	{
		$class = self::METRICS[$metricCode] ?? null;
		if ($class === null)
		{
			throw new ArgumentException('Unknown annual summary metric.');
		}

		return new $class($this->language);
	}
}
