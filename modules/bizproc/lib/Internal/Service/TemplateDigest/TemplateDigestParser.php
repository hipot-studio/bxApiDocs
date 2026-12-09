<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateDigest;

use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Version\TemplateRevisionService;
use Bitrix\Bizproc\Internal\Service\SetupTemplate\SetupTemplateService;

/**
 * Derives the digest of a template body. The single parser for the stored digest, the fallback and the copy path.
 */
final class TemplateDigestParser
{
	/** Increase on any change of the parse result, so stored digests of the previous version are not trusted. */
	public const PARSER_VERSION = 1;

	private const IM_BOT_CREATE_BOT_ACTIVITY = 'ImBotCreateBotActivity';
	private const IM_BOT_CREATE_ACTIVITY_PARAM_BOT_CODE = 'botCode';

	public function __construct(
		private readonly TemplateRevisionService $revisionService = new TemplateRevisionService(),
		private readonly SetupTemplateService $setupTemplateService = new SetupTemplateService(),
	)
	{
	}

	/**
	 * @param string|null $revision Revision of this very body when the caller has calculated it already.
	 */
	public function parse(array $template, ?string $revision = null): TemplateDigest
	{
		if ($template === [])
		{
			return TemplateDigest::empty();
		}

		return new TemplateDigest(
			$this->collectBotCodes($template),
			$revision ?? $this->revisionService->calculateRevision($template),
			$this->setupTemplateService->collectActiveSetupConstantIds($template),
		);
	}

	/**
	 * Walks the activity list and the Children of every activity, the way TemplateBotUsageService does.
	 *
	 * @return list<mixed>
	 */
	private function collectBotCodes(array $activities): array
	{
		$codes = [];
		foreach ($activities as $activity)
		{
			if (!is_array($activity))
			{
				continue;
			}

			if (($activity['Type'] ?? null) === self::IM_BOT_CREATE_BOT_ACTIVITY)
			{
				$properties = is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [];
				$codes[] = $properties[self::IM_BOT_CREATE_ACTIVITY_PARAM_BOT_CODE] ?? null;
			}

			if (!empty($activity['Children']) && is_array($activity['Children']))
			{
				array_push($codes, ...$this->collectBotCodes($activity['Children']));
			}
		}

		return $codes;
	}
}
