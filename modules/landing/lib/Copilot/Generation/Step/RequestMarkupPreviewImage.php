<?php

declare(strict_types=1);

namespace Bitrix\Landing\Copilot\Generation\Step;

use Bitrix\Landing\Copilot\Connector\AI\Prompt;
use Bitrix\Landing\Copilot\Data\Site;
use Bitrix\Landing\Copilot\Generation\Scenario\MarkupSiteState;
use Bitrix\Landing\Copilot\Generation\Type\RequestQuotaDto;
use Bitrix\Landing\Markup\Moderation\PageTextExtractor;

class RequestMarkupPreviewImage extends RequestPreviewImage
{
	private const MAX_TOPIC_LENGTH = 300;
	private const WAIT_BUDGET_SECONDS = 60;

	public static function getRequestQuota(Site $siteData): ?RequestQuotaDto
	{
		return null;
	}

	public function isAsync(): bool
	{
		return false;
	}

	protected function isQuotaExhaustionFatal(): bool
	{
		return false;
	}

	protected function getWaitBudgetSeconds(): ?int
	{
		return self::WAIT_BUDGET_SECONDS;
	}

	protected function getPrompt(): Prompt
	{
		$package = (new MarkupSiteState($this->generation))->getPackageWithoutAssets();
		$lines = $package === null ? [] : (new PageTextExtractor())->extractCoverText($package);
		$topic = mb_substr(implode(' ', $lines), 0, self::MAX_TOPIC_LENGTH);

		return (new Prompt('Wide editorial website cover, no lettering or logos. Website topic: ' . $topic))
			->setMarkers(['format' => 'landscape']);
	}
}
